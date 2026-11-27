#!/usr/bin/env bash
# GitChronicle: deploy to the public server. Run it on the OWNER'S computer, from anywhere inside the repository.
#
#   deploy/oracle/deploy.sh --host gitchronicle.duckdns.org --key ~/.ssh/oracle_gitchronicle
#
# What it does: builds the front-end assets locally, ships the committed code of one git ref (default: master)
# to a new release folder, installs PHP dependencies without dev packages on the server, backs up the database,
# runs the migrations, warms the caches, switches the `current` symlink atomically, restarts php-fpm and the
# queue worker, smoke-tests the site and returns to the previous release if the test fails. Keeps 3 releases.
# The .env and storage/ live in /srv/gitchronicle/shared and are never replaced.
# No credential is read or printed here: ssh uses your key; secrets stay in the server's .env.
# The remote commands are single-quoted on purpose: they must expand on the server, not here.
# shellcheck disable=SC2016,SC2029
set -euo pipefail

HOST="${DEPLOY_HOST:-}"
SSH_USER="${DEPLOY_USER:-ubuntu}"
SSH_PORT="${DEPLOY_PORT:-22}"
SSH_KEY="${DEPLOY_KEY:-}"
REF="${DEPLOY_REF:-master}"
KEEP_RELEASES=3
BASE=/srv/gitchronicle
SSH_EXTRA="${DEPLOY_SSH_OPTS:-}"
SKIP_BUILD=0

# Optional non-secret defaults (host, user, key path) kept next to this script and ignored by git.
CONF_FILE="$(dirname "${BASH_SOURCE[0]}")/deploy.conf"
# shellcheck disable=SC1090
[ -f "$CONF_FILE" ] && . "$CONF_FILE"
HOST="${DEPLOY_HOST:-$HOST}"

usage() {
    cat <<USAGE
Usage: deploy.sh --host HOST [--user ubuntu] [--port 22] [--key PATH] [--ref master] [--skip-build]
Defaults can also come from DEPLOY_HOST, DEPLOY_USER, DEPLOY_PORT, DEPLOY_KEY, DEPLOY_REF or deploy/oracle/deploy.conf.
USAGE
}
while [ $# -gt 0 ]; do
    case "$1" in
        --host) HOST="${2:?}"; shift 2 ;;
        --user) SSH_USER="${2:?}"; shift 2 ;;
        --port) SSH_PORT="${2:?}"; shift 2 ;;
        --key) SSH_KEY="${2:?}"; shift 2 ;;
        --ref) REF="${2:?}"; shift 2 ;;
        --skip-build) SKIP_BUILD=1; shift ;;
        -h|--help) usage; exit 0 ;;
        *) echo "Unknown option: $1" >&2; usage >&2; exit 2 ;;
    esac
done

log() { printf '\n==> %s\n' "$*"; }
die() { printf 'ERROR: %s\n' "$*" >&2; exit 1; }

[ -n "$HOST" ] || { usage >&2; die "--host is required"; }
for tool in git ssh rsync tar curl; do command -v "$tool" >/dev/null || die "$tool is not installed"; done
[ "$SKIP_BUILD" = 1 ] || for tool in node npm; do command -v "$tool" >/dev/null || die "$tool is not installed (needed to build the assets)"; done

REPO_ROOT="$(git rev-parse --show-toplevel)" || die "run it inside the GitChronicle repository"
cd "$REPO_ROOT"
git rev-parse --verify --quiet "$REF^{commit}" >/dev/null || die "git ref '$REF' does not exist"
COMMIT="$(git rev-parse --short "$REF")"
RELEASE="$(date +%Y%m%d-%H%M%S)-$COMMIT"

SSH_OPTS=(-p "$SSH_PORT" -o BatchMode=yes -o StrictHostKeyChecking=accept-new -o ConnectTimeout=15 -o ServerAliveInterval=15)
[ -n "$SSH_KEY" ] && SSH_OPTS+=(-i "$SSH_KEY" -o IdentitiesOnly=yes)
# shellcheck disable=SC2206
[ -n "$SSH_EXTRA" ] && SSH_OPTS+=($SSH_EXTRA)
remote() { ssh "${SSH_OPTS[@]}" "$SSH_USER@$HOST" "$@"; }
# Run one command on the server as the application user (owner of the release folders).
as_app() { remote "cd / && sudo -n -u gitchronicle $*"; }
# Run a script (stdin) on the server as the application user.
remote_app() { remote "cd / && sudo -n -u gitchronicle bash -s -- $*"; }

log "Checking the server ($SSH_USER@$HOST)"
remote 'test -d /srv/gitchronicle/releases && test -f /etc/gitchronicle/site.conf' \
    || die "the server is not provisioned (run provision.sh first) or ssh failed"

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
log "Exporting $REF ($COMMIT) from git"
git archive "$REF" | tar -x -C "$WORK"

if [ "$SKIP_BUILD" = 0 ]; then
    log "Building the assets on this computer (npm ci + vite build)"
    (cd "$WORK" && npm ci --no-audit --no-fund --loglevel=error && npm run build >/dev/null)
    rm -rf "$WORK/node_modules"
fi
[ -d "$WORK/public/build" ] || die "public/build is missing (the asset build failed or was skipped)"

log "Uploading release $RELEASE"
RSH="ssh ${SSH_OPTS[*]}"
rsync -az --delete --chmod=D755,F644 \
    --exclude='/node_modules' --exclude='/tests' --exclude='/docs' --exclude='/shots' --exclude='/.git*' \
    --exclude='/analyzer' --exclude='/deploy' --exclude='/plan tematic*' --exclude='/.env*' \
    -e "$RSH" --rsync-path='cd / && sudo -n -u gitchronicle mkdir -p /srv/gitchronicle/releases && sudo -n -u gitchronicle rsync' \
    "$WORK/" "$SSH_USER@$HOST:$BASE/releases/$RELEASE/" \
    || die "upload failed"

log "Preparing the release on the server (composer, backup, migrations, caches)"
remote_app "$RELEASE" <<'PREPARE'
set -euo pipefail
RELEASE="$1"
BASE=/srv/gitchronicle
cd "$BASE/releases/$RELEASE"
# Shared state lives outside the release.
rm -rf storage && ln -s "$BASE/shared/storage" storage
ln -sfn "$BASE/shared/.env" .env
mkdir -p bootstrap/cache
for d in app/public app/private framework/cache/data framework/sessions framework/views logs; do mkdir -p "$BASE/shared/storage/$d"; done
if ! grep -q '^APP_KEY=base64:' .env; then
    # First deploy only: the key is created on the server and never leaves it.
    key="base64:$(head -c 32 /dev/urandom | base64)"
    sed -i "s#^APP_KEY=.*#APP_KEY=$key#" .env
    echo "APP_KEY generated on the server."
fi
COMPOSER_NO_INTERACTION=1 composer install --no-dev --optimize-autoloader --no-progress --prefer-dist --quiet
ln -sfn "$BASE/shared/storage/app/public" public/storage
/usr/local/bin/gitchronicle-backup --pre-deploy
php artisan migrate --force --no-interaction
php artisan config:cache --no-interaction
php artisan route:cache --no-interaction
php artisan view:cache --no-interaction
php artisan event:cache --no-interaction
PREPARE

log "Switching to the new release"
PREVIOUS="$(remote "readlink -f $BASE/current" || true)"
as_app "bash -c 'ln -sfn $BASE/releases/$RELEASE $BASE/current.new && mv -Tf $BASE/current.new $BASE/current'"
remote 'source /etc/gitchronicle/site.conf && sudo -n systemctl reload "php${PHP_VERSION}-fpm" && sudo -n systemctl restart gitchronicle-queue.service'

log "Smoke test"
smoke() {
    remote 'source /etc/gitchronicle/site.conf
        for path in /up /; do
            code=$(curl -s -o /dev/null -w "%{http_code}" --max-time 20 -H "Host: $DOMAIN" "http://127.0.0.1:8088$path") || code=000
            echo "GET $path -> $code"
            [ "$code" = 200 ] || exit 1
        done
        systemctl is-active --quiet gitchronicle-queue.service || { echo "queue worker is not running"; exit 1; }'
}
sleep 2
if ! smoke; then
    log "SMOKE TEST FAILED, rolling back"
    if [ -n "$PREVIOUS" ] && [ "$PREVIOUS" != "$BASE/releases/$RELEASE" ]; then
        as_app "bash -c 'ln -sfn $PREVIOUS $BASE/current.new && mv -Tf $BASE/current.new $BASE/current'"
        remote 'source /etc/gitchronicle/site.conf && sudo -n systemctl reload "php${PHP_VERSION}-fpm" && sudo -n systemctl restart gitchronicle-queue.service' || true
        echo "Back on $PREVIOUS. The failed release stays in $BASE/releases/$RELEASE for inspection."
        echo "Note: migrations that already ran are NOT undone (they must stay backward compatible; backup: predeploy-*.tar.gz)."
    fi
    echo "Logs: ssh $SSH_USER@$HOST 'sudo tail -n 50 $BASE/shared/storage/logs/*.log'"
    exit 1
fi

log "Cleaning old releases (keeping $KEEP_RELEASES)"
as_app "bash -c 'cd $BASE/releases && ls -1dt */ | sed \"s#/##\" | grep -v ^000-placeholder\$ | tail -n +$((KEEP_RELEASES + 1)) | xargs -r rm -rf --'"

log "Done: $RELEASE is live."
remote 'source /etc/gitchronicle/site.conf; echo "Site: $( [ "$TLS" = 1 ] && echo https || echo http )://$DOMAIN"'
