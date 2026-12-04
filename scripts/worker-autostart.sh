#!/usr/bin/env bash
# Starts GitChronicle's worker (scripts/worker.sh) every time the owner logs in, as a systemd user service:
#   bash scripts/worker-autostart.sh install     install and start it now
#   bash scripts/worker-autostart.sh uninstall   stop it and remove it
#   bash scripts/worker-autostart.sh status      is it running, and its last lines
set -eu
ROOT=$(cd "$(dirname "$0")/.." && pwd)
UNIT_DIR="${XDG_CONFIG_HOME:-$HOME/.config}/systemd/user"
UNIT="$UNIT_DIR/gitchronicle-worker.service"

case "${1:-status}" in
    install)
        mkdir -p "$UNIT_DIR"
        cat >"$UNIT" <<UNIT
[Unit]
Description=GitChronicle worker: requests of the public site, processing and publishing
After=network-online.target

[Service]
WorkingDirectory=$ROOT
ExecStart=/usr/bin/env bash $ROOT/scripts/worker.sh
Restart=on-failure
RestartSec=60
KillMode=control-group

[Install]
WantedBy=default.target
UNIT
        systemctl --user daemon-reload
        systemctl --user enable --now gitchronicle-worker.service
        echo "Installed: the worker starts at every login. Logs: $ROOT/storage/logs/worker-*.log"
        ;;
    uninstall)
        systemctl --user disable --now gitchronicle-worker.service 2>/dev/null || true
        rm -f "$UNIT"
        systemctl --user daemon-reload
        echo "Removed: the worker no longer starts at login."
        ;;
    status)
        systemctl --user --no-pager status gitchronicle-worker.service | head -12 || true
        ;;
    *)
        echo "Usage: $0 install | uninstall | status" >&2
        exit 2
        ;;
esac
