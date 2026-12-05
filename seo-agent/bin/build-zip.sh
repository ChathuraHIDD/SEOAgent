#!/usr/bin/env bash
# Builds dist/seo-agent.zip – upload it in WordPress › Plugins › Add New › Upload Plugin.
# Requires PHP 8.1+ and Composer.
set -euo pipefail
PLUGIN_DIR="$(cd "$(dirname "$0")/.." && pwd)"
ROOT="$(cd "$PLUGIN_DIR/.." && pwd)"
BUILD="$(mktemp -d)"
trap 'rm -rf "$BUILD"' EXIT

mkdir -p "$BUILD/seo-agent"
rsync -a --exclude vendor --exclude bin --exclude composer.lock --exclude '.DS_Store' "$PLUGIN_DIR/" "$BUILD/seo-agent/"
composer install --working-dir="$BUILD/seo-agent" --no-dev --optimize-autoloader --no-interaction --quiet
rm -f "$BUILD/seo-agent/composer.lock"

mkdir -p "$ROOT/dist"
rm -f "$ROOT/dist/seo-agent.zip"
(cd "$BUILD" && zip -qr "$ROOT/dist/seo-agent.zip" seo-agent -x '*.DS_Store')
echo "Built $ROOT/dist/seo-agent.zip"
