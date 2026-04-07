#!/usr/bin/env bash
#
# Package the TMDB Merge plugin into a .zip archive for distribution.
#
# Usage: bash scripts/package-plugin.sh
#
# Outputs:
#   tmdb-merge.zip
#   tmdb-merge.zip.sha256

set -euo pipefail

PLUGIN_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PLUGIN_ID="$(basename "$PLUGIN_DIR")"
OUTPUT_DIR="$PLUGIN_DIR"

cd "$PLUGIN_DIR/.."

zip -r "${OUTPUT_DIR}/${PLUGIN_ID}.zip" "$PLUGIN_ID/" \
    -x "${PLUGIN_ID}/${PLUGIN_ID}.zip" \
    -x "${PLUGIN_ID}/${PLUGIN_ID}.zip.sha256" \
    -x "${PLUGIN_ID}/.git/*"

sha256sum "${OUTPUT_DIR}/${PLUGIN_ID}.zip" | awk '{print $1}' > "${OUTPUT_DIR}/${PLUGIN_ID}.zip.sha256"

echo "Created: ${PLUGIN_ID}.zip"
echo "Checksum: $(cat "${OUTPUT_DIR}/${PLUGIN_ID}.zip.sha256")"
