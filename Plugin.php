<?php

namespace AppLocalPlugins\TmdbMerge;

use App\Models\Channel;
use App\Models\ChannelFailover;
use App\Models\Episode;
use App\Models\Playlist;
use App\Models\Series;
use App\Models\User;
use App\Plugins\Contracts\ChannelProcessorPluginInterface;
use App\Plugins\Contracts\HookablePluginInterface;
use App\Plugins\Support\PluginActionResult;
use App\Plugins\Support\PluginExecutionContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class Plugin implements ChannelProcessorPluginInterface, HookablePluginInterface
{
    /**
     * Handle manual actions triggered from the plugin UI.
     */
    public function runAction(string $action, array $payload, PluginExecutionContext $context): PluginActionResult
    {
        return match ($action) {
            'merge_vod' => $this->mergeVod($payload, $context),
            'merge_series' => $this->mergeSeries($payload, $context),
            'unmerge_vod' => $this->unmergeVod($payload, $context),
            'unmerge_series' => $this->unmergeSeries($payload, $context),
            'health_check' => $this->healthCheck($context),
            default => PluginActionResult::failure("Unsupported action [{$action}]."),
        };
    }

    /**
     * Handle hooks dispatched by the host application.
     */
    public function runHook(string $hook, array $payload, PluginExecutionContext $context): PluginActionResult
    {
        if ($hook !== 'playlist.synced') {
            return PluginActionResult::success("Hook [{$hook}] ignored — not relevant.");
        }

        $playlistId = $payload['playlist_id'] ?? null;
        $userId = $payload['user_id'] ?? null;

        if (! $playlistId || ! $userId) {
            return PluginActionResult::failure('Missing playlist_id or user_id in hook payload.');
        }

        $user = User::find($userId);
        if (! $user) {
            return PluginActionResult::failure("User [{$userId}] not found.");
        }

        $settings = $context->settings;
        $vodEnabled = $settings['auto_merge_vod_on_sync'] ?? false;
        $seriesEnabled = $settings['auto_merge_series_on_sync'] ?? false;

        if (! $vodEnabled && ! $seriesEnabled) {
            return PluginActionResult::success('Auto-merge disabled — skipping.');
        }

        $context->info("Playlist synced (ID: {$playlistId}). Running auto-merge.", [
            'vod_enabled' => $vodEnabled,
            'series_enabled' => $seriesEnabled,
        ]);

        $deactivateChannels = $settings['deactivate_failover_channels'] ?? false;
        $deactivateEpisodes = $settings['deactivate_failover_episodes'] ?? false;
        $playlistIds = Playlist::where('user_id', $userId)->pluck('id')->toArray();
        $playlistPriority = array_flip($playlistIds);

        $vodMerged = 0;
        $seriesMerged = 0;

        if ($vodEnabled) {
            $context->heartbeat('Merging VOD channels by TMDB ID…');
            [$merged, $deactivated] = $this->doMergeVod(
                $user,
                $playlistIds,
                $playlistPriority,
                $deactivateChannels,
                forceRemerge: false,
            );
            $vodMerged = $merged;
            $context->info("VOD merge complete: {$merged} failovers created, {$deactivated} channels deactivated.");
        }

        if ($seriesEnabled) {
            $context->heartbeat('Merging series episodes by TMDB ID…');
            [$merged, $deactivated] = $this->doMergeSeries(
                $user,
                $playlistIds,
                $playlistPriority,
                $deactivateEpisodes,
                forceRemerge: false,
            );
            $seriesMerged = $merged;
            $context->info("Series merge complete: {$merged} episode failovers created, {$deactivated} episodes deactivated.");
        }

        return PluginActionResult::success("Auto-merge after sync complete.", [
            'vod_failovers_created' => $vodMerged,
            'series_failovers_created' => $seriesMerged,
        ]);
    }

    /**
     * Merge VOD channels by TMDB ID across all user playlists.
     */
    private function mergeVod(array $payload, PluginExecutionContext $context): PluginActionResult
    {
        $preferredPlaylistId = $payload['preferred_playlist_id'] ?? null;
        $forceRemerge = (bool) ($payload['force_remerge'] ?? false);
        $deactivateFailovers = (bool) ($payload['deactivate_failovers'] ?? false);

        if (! $preferredPlaylistId) {
            return PluginActionResult::failure('Preferred playlist is required.');
        }

        $playlist = Playlist::find($preferredPlaylistId);
        if (! $playlist) {
            return PluginActionResult::failure("Playlist [{$preferredPlaylistId}] not found.");
        }

        $user = $playlist->user;
        $playlistIds = Playlist::where('user_id', $user->id)->pluck('id')->toArray();

        // Put preferred playlist first for priority
        $playlistIds = array_unique(array_merge([$preferredPlaylistId], $playlistIds));
        $playlistPriority = array_flip($playlistIds);

        $context->info("Starting VOD merge by TMDB ID.", [
            'preferred_playlist' => $preferredPlaylistId,
            'playlist_count' => count($playlistIds),
            'force_remerge' => $forceRemerge,
        ]);

        if ($context->dryRun) {
            $count = $this->countVodMergeCandidates($user, $playlistIds);
            return PluginActionResult::success("Dry run — {$count} VOD channels with TMDB IDs found across playlists.", [
                'candidate_count' => $count,
            ]);
        }

        [$merged, $deactivated] = $this->doMergeVod(
            $user,
            $playlistIds,
            $playlistPriority,
            $deactivateFailovers,
            $forceRemerge,
            $context,
        );

        return PluginActionResult::success("VOD merge complete: {$merged} failovers created, {$deactivated} channels deactivated.", [
            'failovers_created' => $merged,
            'channels_deactivated' => $deactivated,
        ]);
    }

    /**
     * Merge series episodes by TMDB ID across all user playlists.
     */
    private function mergeSeries(array $payload, PluginExecutionContext $context): PluginActionResult
    {
        $preferredPlaylistId = $payload['preferred_playlist_id'] ?? null;
        $forceRemerge = (bool) ($payload['force_remerge'] ?? false);
        $deactivateFailovers = (bool) ($payload['deactivate_failovers'] ?? false);

        if (! $preferredPlaylistId) {
            return PluginActionResult::failure('Preferred playlist is required.');
        }

        $playlist = Playlist::find($preferredPlaylistId);
        if (! $playlist) {
            return PluginActionResult::failure("Playlist [{$preferredPlaylistId}] not found.");
        }

        $user = $playlist->user;
        $playlistIds = Playlist::where('user_id', $user->id)->pluck('id')->toArray();
        $playlistIds = array_unique(array_merge([$preferredPlaylistId], $playlistIds));
        $playlistPriority = array_flip($playlistIds);

        $context->info("Starting series merge by TMDB ID.", [
            'preferred_playlist' => $preferredPlaylistId,
            'playlist_count' => count($playlistIds),
            'force_remerge' => $forceRemerge,
        ]);

        if ($context->dryRun) {
            $count = $this->countSeriesMergeCandidates($user, $playlistIds);
            return PluginActionResult::success("Dry run — {$count} series with TMDB IDs found across playlists.", [
                'candidate_count' => $count,
            ]);
        }

        [$merged, $deactivated] = $this->doMergeSeries(
            $user,
            $playlistIds,
            $playlistPriority,
            $deactivateFailovers,
            $forceRemerge,
            $context,
        );

        return PluginActionResult::success("Series merge complete: {$merged} episode failovers created, {$deactivated} episodes deactivated.", [
            'failovers_created' => $merged,
            'episodes_deactivated' => $deactivated,
        ]);
    }

    /**
     * Remove VOD failover relationships created by TMDB merge.
     */
    private function unmergeVod(array $payload, PluginExecutionContext $context): PluginActionResult
    {
        $playlistId = $payload['playlist_id'] ?? null;
        $reactivate = (bool) ($payload['reactivate_channels'] ?? false);
        $userId = $context->user?->id;

        if (! $userId) {
            return PluginActionResult::failure('No user context available.');
        }

        $query = ChannelFailover::where('user_id', $userId);

        if ($playlistId) {
            $query->whereHas('channel', fn ($q) => $q->where('playlist_id', $playlistId)->where('is_vod', true));
            $context->info("Unmerging VOD failovers for playlist [{$playlistId}].");
        } else {
            $query->whereHas('channel', fn ($q) => $q->where('is_vod', true));
            $context->info("Unmerging all VOD failovers.");
        }

        $deleted = $query->delete();

        $reactivated = 0;
        if ($reactivate) {
            $channelQuery = Channel::where(['user_id' => $userId, 'enabled' => false, 'is_vod' => true]);
            if ($playlistId) {
                $channelQuery->where('playlist_id', $playlistId);
            }
            $reactivated = $channelQuery->update(['enabled' => true]);
        }

        return PluginActionResult::success("Unmerge complete: {$deleted} failover records removed, {$reactivated} channels reactivated.", [
            'deleted' => $deleted,
            'reactivated' => $reactivated,
        ]);
    }

    /**
     * Remove series episode failover relationships.
     */
    private function unmergeSeries(array $payload, PluginExecutionContext $context): PluginActionResult
    {
        $playlistId = $payload['playlist_id'] ?? null;
        $reactivate = (bool) ($payload['reactivate_episodes'] ?? false);
        $userId = $context->user?->id;

        if (! $userId) {
            return PluginActionResult::failure('No user context available.');
        }

        $query = DB::table('plugin_tmdb_merge_episode_failovers')->where('user_id', $userId);

        if ($playlistId) {
            $episodeIds = Episode::where('playlist_id', $playlistId)->pluck('id');
            $query->whereIn('episode_id', $episodeIds);
            $context->info("Unmerging series failovers for playlist [{$playlistId}].");
        } else {
            $context->info("Unmerging all series failovers.");
        }

        $deleted = $query->delete();

        $reactivated = 0;
        if ($reactivate) {
            $episodeQuery = Episode::where(['user_id' => $userId, 'enabled' => false]);
            if ($playlistId) {
                $episodeQuery->where('playlist_id', $playlistId);
            }
            $reactivated = $episodeQuery->update(['enabled' => true]);
        }

        return PluginActionResult::success("Unmerge complete: {$deleted} episode failover records removed, {$reactivated} episodes reactivated.", [
            'deleted' => $deleted,
            'reactivated' => $reactivated,
        ]);
    }

    /**
     * Report plugin health and statistics.
     */
    private function healthCheck(PluginExecutionContext $context): PluginActionResult
    {
        $userId = $context->user?->id;

        $vodFailovers = 0;
        $seriesFailovers = 0;

        if ($userId) {
            $vodFailovers = ChannelFailover::where('user_id', $userId)
                ->whereHas('channel', fn ($q) => $q->where('is_vod', true))
                ->count();

            $seriesFailovers = DB::table('plugin_tmdb_merge_episode_failovers')
                ->where('user_id', $userId)
                ->count();
        }

        return PluginActionResult::success('TMDB Merge plugin is healthy.', [
            'plugin_id' => 'tmdb-merge',
            'vod_failover_count' => $vodFailovers,
            'series_failover_count' => $seriesFailovers,
            'timestamp' => now()->toIso8601String(),
        ]);
    }

    /**
     * Execute the VOD merge logic.
     *
     * Groups VOD channels by TMDB ID across playlists, selects a master channel
     * from the preferred playlist, and creates ChannelFailover records.
     *
     * @param  array<int, int>  $playlistIds
     * @param  array<int, int>  $playlistPriority  Playlist ID => priority rank (lower = higher priority)
     * @return array{0: int, 1: int}  [failovers created, channels deactivated]
     */
    private function doMergeVod(
        User $user,
        array $playlistIds,
        array $playlistPriority,
        bool $deactivateFailovers,
        bool $forceRemerge,
        ?PluginExecutionContext $context = null,
    ): array {
        $processed = 0;
        $deactivatedCount = 0;

        // Get already-merged channel IDs (unless forcing remerge)
        $alreadyMergedIds = [];
        if (! $forceRemerge) {
            $alreadyMergedIds = ChannelFailover::where('user_id', $user->id)
                ->pluck('channel_id')
                ->merge(ChannelFailover::where('user_id', $user->id)->pluck('channel_failover_id'))
                ->unique()
                ->toArray();
        }

        // Get VOD channels with TMDB IDs
        $vodChannels = Channel::where([
            ['user_id', $user->id],
            ['can_merge', true],
            ['is_vod', true],
        ])
            ->whereNotNull('tmdb_id')
            ->whereIn('playlist_id', $playlistIds)
            ->when(! $forceRemerge && ! empty($alreadyMergedIds), function ($query) use ($alreadyMergedIds) {
                $query->whereNotIn('id', $alreadyMergedIds);
            })
            ->get();

        if ($vodChannels->count() < 2) {
            return [0, 0];
        }

        // Group by TMDB ID
        $groups = $vodChannels->groupBy('tmdb_id')->filter(fn ($g) => $g->count() > 1);
        $totalGroups = $groups->count();
        $groupIndex = 0;

        foreach ($groups as $tmdbId => $channelGroup) {
            $groupIndex++;

            if ($context) {
                $context->heartbeat("Processing TMDB group {$groupIndex}/{$totalGroups} (TMDB ID: {$tmdbId})…", progress: (int) (($groupIndex / $totalGroups) * 100));

                if ($context->cancellationRequested()) {
                    return [$processed, $deactivatedCount];
                }
            }

            $master = $this->selectMasterChannel($channelGroup, $playlistPriority);
            if (! $master) {
                continue;
            }

            if (! $master->enabled) {
                $master->update(['enabled' => true]);
            }

            $failoverChannels = $channelGroup->where('id', '!=', $master->id)
                ->sortBy(fn ($ch) => $playlistPriority[$ch->playlist_id] ?? 999);

            $sortOrder = 1;
            foreach ($failoverChannels as $failover) {
                ChannelFailover::updateOrCreate(
                    [
                        'channel_id' => $master->id,
                        'channel_failover_id' => $failover->id,
                    ],
                    [
                        'user_id' => $user->id,
                        'sort' => $sortOrder++,
                    ]
                );

                if ($deactivateFailovers && $failover->enabled) {
                    $failover->update(['enabled' => false]);
                    $deactivatedCount++;
                }

                $processed++;
            }
        }

        return [$processed, $deactivatedCount];
    }

    /**
     * Execute the series merge logic.
     *
     * Groups series by TMDB ID, then matches episodes by season + episode number,
     * creating episode failover records in the plugin-owned table.
     *
     * @param  array<int, int>  $playlistIds
     * @param  array<int, int>  $playlistPriority
     * @return array{0: int, 1: int}  [failovers created, episodes deactivated]
     */
    private function doMergeSeries(
        User $user,
        array $playlistIds,
        array $playlistPriority,
        bool $deactivateFailovers,
        bool $forceRemerge,
        ?PluginExecutionContext $context = null,
    ): array {
        $processed = 0;
        $deactivatedCount = 0;

        $allSeries = Series::where('user_id', $user->id)
            ->whereIn('playlist_id', $playlistIds)
            ->whereNotNull('tmdb_id')
            ->with(['episodes'])
            ->get();

        if ($allSeries->count() < 2) {
            return [0, 0];
        }

        $groups = $allSeries->groupBy('tmdb_id')->filter(fn ($g) => $g->count() > 1);
        $totalGroups = $groups->count();
        $groupIndex = 0;

        foreach ($groups as $tmdbId => $groupSeries) {
            $groupIndex++;

            if ($context) {
                $context->heartbeat("Processing series group {$groupIndex}/{$totalGroups} (TMDB ID: {$tmdbId})…", progress: (int) (($groupIndex / $totalGroups) * 100));

                if ($context->cancellationRequested()) {
                    return [$processed, $deactivatedCount];
                }
            }

            $masterSeries = $this->selectMasterSeries($groupSeries, $playlistPriority);
            if (! $masterSeries) {
                continue;
            }

            $failoverSeriesCollection = $groupSeries->where('id', '!=', $masterSeries->id);

            foreach ($failoverSeriesCollection as $failoverSeries) {
                foreach ($failoverSeries->episodes as $failoverEpisode) {
                    $masterEpisode = $masterSeries->episodes
                        ->where('season', $failoverEpisode->season)
                        ->where('episode_num', $failoverEpisode->episode_num)
                        ->first();

                    if (! $masterEpisode) {
                        continue;
                    }

                    // Skip if already linked (unless force remerge)
                    if (! $forceRemerge) {
                        $exists = DB::table('plugin_tmdb_merge_episode_failovers')
                            ->where('episode_id', $masterEpisode->id)
                            ->where('episode_failover_id', $failoverEpisode->id)
                            ->exists();

                        if ($exists) {
                            continue;
                        }
                    }

                    $maxSort = DB::table('plugin_tmdb_merge_episode_failovers')
                        ->where('episode_id', $masterEpisode->id)
                        ->max('sort') ?? 0;

                    DB::table('plugin_tmdb_merge_episode_failovers')->updateOrInsert(
                        [
                            'episode_id' => $masterEpisode->id,
                            'episode_failover_id' => $failoverEpisode->id,
                        ],
                        [
                            'user_id' => $user->id,
                            'sort' => $maxSort + 1,
                            'updated_at' => now(),
                            'created_at' => DB::raw('COALESCE(created_at, NOW())'),
                        ]
                    );

                    if ($deactivateFailovers && $failoverEpisode->enabled) {
                        $failoverEpisode->update(['enabled' => false]);
                        $deactivatedCount++;
                    }

                    $processed++;
                }
            }
        }

        return [$processed, $deactivatedCount];
    }

    /**
     * Select the master channel from a group based on playlist priority.
     *
     * @param  array<int, int>  $playlistPriority
     */
    private function selectMasterChannel(Collection $group, array $playlistPriority): ?Channel
    {
        return $group->sortBy(fn (Channel $ch) => $playlistPriority[$ch->playlist_id] ?? 999)->first();
    }

    /**
     * Select the master series from a group based on playlist priority.
     *
     * @param  array<int, int>  $playlistPriority
     */
    private function selectMasterSeries(Collection $group, array $playlistPriority): ?Series
    {
        return $group->sortBy(fn (Series $s) => $playlistPriority[$s->playlist_id] ?? 999)->first();
    }

    /**
     * Count VOD channels that are candidates for TMDB merge.
     *
     * @param  array<int, int>  $playlistIds
     */
    private function countVodMergeCandidates(User $user, array $playlistIds): int
    {
        return Channel::where([
            ['user_id', $user->id],
            ['can_merge', true],
            ['is_vod', true],
        ])
            ->whereNotNull('tmdb_id')
            ->whereIn('playlist_id', $playlistIds)
            ->count();
    }

    /**
     * Count series that are candidates for TMDB merge.
     *
     * @param  array<int, int>  $playlistIds
     */
    private function countSeriesMergeCandidates(User $user, array $playlistIds): int
    {
        return Series::where('user_id', $user->id)
            ->whereIn('playlist_id', $playlistIds)
            ->whereNotNull('tmdb_id')
            ->count();
    }
}
