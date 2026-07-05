#!/usr/bin/env bash
#
# Assemble the installable plugin from source into ../output.
#
#   output/wp-cloner/     the plugin folder, ready to copy into wp-content/plugins
#   output/wp-cloner.zip  the same folder zipped for "Upload Plugin"
#
set -euo pipefail

SLUG="wp-cloner"
SRC_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
OUT_DIR="$(cd "$SRC_DIR/.." && pwd)/output"
BUILD_DIR="$OUT_DIR/$SLUG"

# Files and folders that ship inside the plugin.
INCLUDE=(
	"wp-cloner.php"
	"import.php"
	"uninstall.php"
	"readme.txt"
	"README.md"
	"LICENSE"
	"includes"
	"assets"
)

rm -rf "$BUILD_DIR" "$OUT_DIR/$SLUG.zip"
mkdir -p "$BUILD_DIR"

for item in "${INCLUDE[@]}"; do
	if [ -e "$SRC_DIR/$item" ]; then
		cp -R "$SRC_DIR/$item" "$BUILD_DIR/"
	fi
done

# Drop a silent index.php into every directory (defence in depth).
find "$BUILD_DIR" -type d -exec sh -c '[ -f "$1/index.php" ] || printf "%s\n" "<?php // Silence is golden." > "$1/index.php"' _ {} \;

( cd "$OUT_DIR" && zip -r -q "$SLUG.zip" "$SLUG" -x "*.DS_Store" )

echo "Built:"
echo "  $BUILD_DIR"
echo "  $OUT_DIR/$SLUG.zip"
