#!/usr/bin/env bash
# Start the SEO Agent: dashboard on http://127.0.0.1:8787 and the 24/7 worker.
#   ./start.sh         start both
#   ./start.sh stop    stop both
set -euo pipefail
cd "$(dirname "$0")"

PORT="${PORT:-8787}"
DATA="${SEO_AGENT_DATA:-$PWD/data}"
mkdir -p "$DATA" && chmod 700 "$DATA"

stop() {
  for name in web worker; do
    if [[ -f "$DATA/$name.pid" ]]; then
      kill "$(cat "$DATA/$name.pid")" 2>/dev/null || true
      rm -f "$DATA/$name.pid"
    fi
  done
}

if [[ "${1:-}" == "stop" ]]; then
  stop
  echo "SEO Agent stopped."
  exit 0
fi

command -v php >/dev/null || { echo "PHP 8.1+ is required: https://www.php.net/downloads"; exit 1; }
php -r 'exit(PHP_VERSION_ID >= 80100 ? 0 : 1);' || { echo "PHP 8.1 or newer is required."; exit 1; }
MODULES="$(php -m)"
for ext in pdo_sqlite sodium dom curl; do
  grep -qix "$ext" <<< "$MODULES" || { echo "Missing PHP extension: $ext"; exit 1; }
done

if [[ ! -d vendor ]]; then
  command -v composer >/dev/null || { echo "Composer is required: https://getcomposer.org"; exit 1; }
  composer install --no-dev --no-interaction
fi

chmod +x bin/agent
stop

nohup php -S "127.0.0.1:$PORT" -t public > "$DATA/web.log" 2>&1 &
echo $! > "$DATA/web.pid"
nohup php bin/agent daemon > "$DATA/worker.log" 2>&1 &
echo $! > "$DATA/worker.pid"

sleep 1
echo "SEO Agent is running."
echo "  Dashboard: http://127.0.0.1:$PORT"
echo "  Stop with: ./start.sh stop"
