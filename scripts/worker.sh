#!/usr/bin/env bash
# The owner's computer as GitChronicle's worker without `composer run dev`: the two queues (default and media) and
# the scheduler (public:pull every 5 minutes: the requests of the public site, then processing, export, deploy and
# the "ready" message). Started at login by the user service scripts/worker-autostart.sh installs.
#
# Only one copy runs (a lock in storage/framework). While `composer run dev` (php artisan dev) or `composer run demo`
# is running, they already run the same queues and scheduler, so this script stops its own and starts them again
# when they end: the work is never done twice. Logs: storage/logs/worker-*.log.
set -u
cd "$(dirname "$0")/.." || exit 1

exec 9>storage/framework/worker.lock
if ! flock -n 9; then
    echo "Another GitChronicle worker is already running."
    exit 0
fi

LOGS=storage/logs
MEDIA_QUEUE=$(php artisan tinker --execute 'echo config("gitchronicle.media.queue");' 2>/dev/null | tail -1)
GROUPS_RUNNING=()

start() {
    setsid php artisan queue:listen --tries=1 --timeout=0 >>"$LOGS/worker-queue.log" 2>&1 &
    GROUPS_RUNNING+=($!)
    setsid php artisan queue:listen --queue="${MEDIA_QUEUE:-media}" --tries=1 --timeout=0 >>"$LOGS/worker-media.log" 2>&1 &
    GROUPS_RUNNING+=($!)
    setsid bash -c 'php artisan public:pull; exec php artisan schedule:work' >>"$LOGS/worker-schedule.log" 2>&1 &
    GROUPS_RUNNING+=($!)
}

stop() {
    for group in "${GROUPS_RUNNING[@]}"; do
        kill -TERM -- "-$group" 2>/dev/null
    done
    GROUPS_RUNNING=()
}

trap 'stop; exit 0' TERM INT

while true; do
    if pgrep -f 'artisan dev( |$)' >/dev/null || pgrep -f 'scripts/demo-tunnel.sh' >/dev/null; then
        if [ ${#GROUPS_RUNNING[@]} -gt 0 ]; then
            echo "$(date -Is) composer run dev/demo is running and does the work: pausing."
            stop
        fi
    elif [ ${#GROUPS_RUNNING[@]} -eq 0 ]; then
        echo "$(date -Is) starting the queues and the scheduler."
        start
    fi

    sleep 20 &
    wait $!
done
