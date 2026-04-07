# TMDB Cross-Provider Merge

Merge VOD movies and TV series across multiple IPTV providers using TMDB IDs.
When the same content exists on multiple providers, this plugin creates failover
relationships so streams automatically fall back to alternative providers.

## Features

- **VOD Merge**: Groups VOD channels by TMDB ID and creates `ChannelFailover`
  records using the host's existing failover system.
- **Series Merge**: Groups series by TMDB ID, matches episodes by
  season + episode number, and creates episode failover records.
- **Auto-merge on sync**: Optionally runs after every playlist sync via the
  `playlist.synced` hook.
- **Manual actions**: Merge or unmerge VOD and series on demand from the plugin
  admin page.

## Requirements

- TMDB IDs must be present on your channels and series. These are populated
  automatically when:
  - Your provider supplies `tmdb_id` in its metadata.
  - TMDB auto-lookup is enabled in General Settings.
- At least two playlists with overlapping content.

## Settings

| Setting                        | Description                                                       |
|--------------------------------|-------------------------------------------------------------------|
| Auto-merge VOD on sync         | Run VOD merge automatically when a playlist finishes syncing.      |
| Auto-merge Series on sync      | Run series merge automatically when a playlist finishes syncing.   |
| Deactivate failover channels   | Disable VOD channels from failover providers after merging.        |
| Deactivate failover episodes   | Disable episodes from failover providers after merging.            |

## Actions

| Action          | Description                                                              |
|-----------------|--------------------------------------------------------------------------|
| Merge VOD       | Manually merge VOD channels by TMDB ID. Select a preferred playlist.     |
| Merge Series    | Manually merge series episodes by TMDB ID. Select a preferred playlist.  |
| Unmerge VOD     | Remove VOD failover relationships. Optionally reactivate channels.       |
| Unmerge Series  | Remove episode failover relationships. Optionally reactivate episodes.   |
| Health Check    | Display current merge statistics.                                        |

## How It Works

1. The plugin queries all VOD channels (or series) with a `tmdb_id` across the
   user's playlists.
2. Channels/series are grouped by their TMDB ID — entries with the same ID
   represent the same content from different providers.
3. A **master** is selected from the preferred (highest-priority) playlist.
4. All other entries become **failovers**, ordered by playlist priority.
5. If "deactivate failovers" is enabled, failover entries are disabled so only
   the master appears in output playlists.

## Database

The plugin creates one table:

- `plugin_tmdb_merge_episode_failovers` — stores episode-level failover
  relationships for series merge.

VOD merge uses the host's existing `channel_failovers` table.

## Changelog

### 1.0.0

- Initial release.
- VOD merge by TMDB ID.
- Series merge by TMDB ID with episode-level matching.
- Auto-merge on playlist sync via `playlist.synced` hook.
