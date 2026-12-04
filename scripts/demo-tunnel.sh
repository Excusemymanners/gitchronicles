#!/usr/bin/env bash
# Shows the running prototype to someone outside this computer (for example the thesis supervisor) through a free
# Cloudflare quick tunnel: no account, no domain, no open port. The link works only while this script runs and
# changes every time it starts. Stop it with Ctrl+C.
#
# Why not `composer run dev`: it serves the interface from Vite's dev server on localhost:5173, which a visitor's
# browser cannot reach. This script serves the built assets instead and runs the same workers and scheduler.
set -euo pipefail
cd "$(dirname "$0")/.."

CLOUDFLARED="$(command -v cloudflared || echo "$HOME/.local/bin/cloudflared")"
if [ ! -x "$CLOUDFLARED" ]; then
    echo "cloudflared is not installed. Install it for your user only:"
    echo "  curl -fsSL -o ~/.local/bin/cloudflared https://github.com/cloudflare/cloudflared/releases/latest/download/cloudflared-linux-amd64 && chmod +x ~/.local/bin/cloudflared"
    exit 1
fi
if ss -ltnH 2>/dev/null | awk '{print $4}' | grep -qE ':(8000)$'; then
    echo "Port 8000 is in use: stop 'composer run dev' (or the server) first, then run this script."
    exit 1
fi

# Built assets, not the Vite dev server.
rm -f public/hot
[ -f public/build/manifest.json ] || npm run build

# The tunnel reaches the app from 127.0.0.1 and says the visitor used HTTPS; trusting it makes the app build
# https:// links (otherwise the browser blocks the page's own assets as mixed content). Set here, not in .env,
# so the everyday local setup does not change.
export TRUSTED_PROXIES=127.0.0.1
export PHP_CLI_SERVER_WORKERS=4

trap 'kill 0 2>/dev/null' EXIT INT TERM
php artisan serve --host=127.0.0.1 --port=8000 --no-reload >storage/logs/demo-server.log 2>&1 &
php artisan queue:listen --tries=1 --timeout=0 >storage/logs/demo-queue.log 2>&1 &
php artisan queue:listen --queue="$(php artisan tinker --execute 'echo config("gitchronicle.media.queue");' 2>/dev/null | tail -1)" --tries=1 --timeout=0 >storage/logs/demo-media.log 2>&1 &
php artisan schedule:work >storage/logs/demo-schedule.log 2>&1 &

for _ in $(seq 1 30); do curl -s -o /dev/null --max-time 2 http://127.0.0.1:8000/up && break; sleep 1; done

echo "Starting the tunnel... (Ctrl+C stops everything)"
"$CLOUDFLARED" tunnel --no-autoupdate --url http://127.0.0.1:8000 2>&1 | tee storage/logs/demo-tunnel.log | while IFS= read -r line; do
    if [[ "$line" =~ (https://[a-z0-9-]+\.trycloudflare\.com) ]]; then
        echo
        echo "  Link for your visitor:  ${BASH_REMATCH[1]}"
        echo
    fi
done
