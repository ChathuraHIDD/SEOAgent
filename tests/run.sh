#!/usr/bin/env bash
# Runs the offline test suite (no WordPress, no network, no API cost).
# Requires: cd seo-agent && composer install
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
PLUGIN="$ROOT/seo-agent"
find "$PLUGIN" -name '*.php' -not -path '*/vendor/*' -print0 | while IFS= read -r -d '' f; do php -l "$f" >/dev/null; done
echo "Lint OK"
php "$ROOT/tests/smoke.php" "$PLUGIN" | grep -v '^PASS  autoload'
php "$ROOT/tests/llm-request.php" "$PLUGIN"

# Standalone app (requires: cd app && composer install)
find "$ROOT/app/src" "$ROOT/app/public" "$ROOT/app/bin" -type f -print0 | while IFS= read -r -d '' f; do php -l "$f" >/dev/null; done
echo "App lint OK"
php "$ROOT/tests/app-smoke.php" | grep -v '^\['
