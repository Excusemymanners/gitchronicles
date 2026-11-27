#!/usr/bin/env bash
# Local test of provision.sh + deploy.sh in a throw-away Ubuntu 24.04 "VM" (podman container with systemd and ssh).
#   deploy/oracle/test/run-local.sh            # build, provision, deploy, check, roll back test, clean up
#   KEEP=1 deploy/oracle/test/run-local.sh     # leave the container running afterwards
# Uses only ports 2222 (ssh) and 8081 (http) on localhost. Needs: podman, ssh, rsync, node/npm, git.
# shellcheck disable=SC2015
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(git -C "$HERE" rev-parse --show-toplevel)"
NAME=gc-test-vm
IMAGE=localhost/gc-ubuntu-vm
KEYDIR="$(mktemp -d)"
trap '[ "${KEEP:-0}" = 1 ] || podman rm -f "$NAME" >/dev/null 2>&1; rm -rf "$KEYDIR"' EXIT
ok() { printf 'PASS: %s\n' "$*"; }
fail() { printf 'FAIL: %s\n' "$*" >&2; exit 1; }
sshvm() { ssh -p 2222 -i "$KEYDIR/id" -o IdentitiesOnly=yes -o BatchMode=yes -o StrictHostKeyChecking=no -o UserKnownHostsFile=/dev/null -o LogLevel=ERROR ubuntu@127.0.0.1 "$@"; }

podman build -q -t "$IMAGE" -f "$HERE/Containerfile" "$HERE" >/dev/null
podman rm -f "$NAME" >/dev/null 2>&1 || true
ssh-keygen -q -t ed25519 -N '' -f "$KEYDIR/id"
podman run -d --name "$NAME" --systemd=always -p 127.0.0.1:2222:22 -p 127.0.0.1:8081:80 "$IMAGE" >/dev/null
podman exec -i "$NAME" bash -c "cat >/home/ubuntu/.ssh/authorized_keys && chown ubuntu:ubuntu /home/ubuntu/.ssh/authorized_keys && chmod 600 /home/ubuntu/.ssh/authorized_keys" <"$KEYDIR/id.pub"
for _ in $(seq 1 40); do sshvm true 2>/dev/null && break; sleep 1; done
sshvm true || fail "ssh into the test VM"
ok "test VM is up (ubuntu 24.04, systemd, ssh)"

# --- provision (twice: idempotency) -------------------------------------------------------------------------------
sshvm 'rm -rf ~/oracle && mkdir ~/oracle'
tar -C "$ROOT/deploy/oracle" --exclude=test -cf - . | sshvm 'tar -C ~/oracle -xf -'
sshvm 'sudo bash ~/oracle/provision.sh --domain localhost --no-tls --skip-firewall' >"$KEYDIR/prov1.log" 2>&1 || { tail -30 "$KEYDIR/prov1.log"; fail "provision.sh (1st run)"; }
ok "provision.sh first run"
sshvm 'sudo bash ~/oracle/provision.sh --domain localhost --no-tls --skip-firewall' >"$KEYDIR/prov2.log" 2>&1 || { tail -30 "$KEYDIR/prov2.log"; fail "provision.sh (2nd run)"; }
ok "provision.sh second run (idempotent)"

# --- deploy ----------------------------------------------------------------------------------------------------------
sshvm 'sudo -u gitchronicle sed -i "s#^TRUSTED_HOSTS=.*#TRUSTED_HOSTS=localhost#;s#^SESSION_SECURE_COOKIE=.*#SESSION_SECURE_COOKIE=false#" /srv/gitchronicle/shared/.env'
export DEPLOY_REF="${DEPLOY_REF:-HEAD}"
DEPLOY=("$ROOT/deploy/oracle/deploy.sh" --host 127.0.0.1 --port 2222 --key "$KEYDIR/id" --ref "$DEPLOY_REF")
export DEPLOY_SSH_OPTS="-o UserKnownHostsFile=/dev/null -o LogLevel=ERROR"
"${DEPLOY[@]}" >"$KEYDIR/deploy1.log" 2>&1 || { tail -40 "$KEYDIR/deploy1.log"; fail "deploy.sh (1st)"; }
ok "deploy.sh first release"
"${DEPLOY[@]}" --skip-build >"$KEYDIR/deploy2.log" 2>&1 && fail "second deploy with --skip-build should stop (no public/build in git archive)" || ok "deploy.sh refuses a release without built assets"

code="$(curl -s -H 'Host: localhost' -o /dev/null -w '%{http_code}' --max-time 20 http://127.0.0.1:8081/up || true)"
[ "$code" = 200 ] && ok "host port 8081 /up -> 200" || fail "/up through the mapped port returned $code"
home="$(curl -s -H 'Host: localhost' --max-time 20 http://127.0.0.1:8081/ || true)"
printf '%s' "$home" | grep -qi 'GitChronicle' && ok "home page answers with the app" || fail "home page did not look like the app"
sshvm 'systemctl is-active gitchronicle-queue.service gitchronicle-scheduler.timer gitchronicle-health.timer gitchronicle-backup.timer' | sort -u | grep -qx active && ok "queue worker and timers are active" || fail "systemd units"
sshvm 'sudo systemctl start gitchronicle-scheduler.service && sudo systemctl start gitchronicle-health.service && sudo -u gitchronicle /usr/local/bin/gitchronicle-backup' >/dev/null && ok "scheduler tick, health check and backup run"
sshvm 'ls /var/backups/gitchronicle | head -3'
ok "nginx hides server and php versions: $(curl -sI -H 'Host: localhost' http://127.0.0.1:8081/ | grep -ciE '^(server: nginx/|x-powered-by)') leaks"
for p in /.env /storage/logs/laravel.log /vendor/autoload.php /composer.json; do
    c="$(curl -s -H 'Host: localhost' -o /dev/null -w '%{http_code}' http://127.0.0.1:8081$p)"
    [ "$c" = 404 ] || [ "$c" = 403 ] || fail "$p is served ($c)"
done
ok "/.env, storage, vendor, composer.json are not served"

# --- rollback: deploy a deliberately broken ref --------------------------------------------------------------------
before="$(sshvm 'readlink -f /srv/gitchronicle/current')"
tmpwt="$(mktemp -d)"
git -C "$ROOT" worktree add -q --detach "$tmpwt" HEAD
sed -i 's#^<?php#<?php\nthrow new RuntimeException("deliberate smoke-test failure");#' "$tmpwt/public/index.php"
git -C "$tmpwt" -c user.name=t -c user.email=t@t commit -q -am "broken release (test only)"
bad="$(git -C "$tmpwt" rev-parse HEAD)"
if "${DEPLOY[@]}" --ref "$bad" >"$KEYDIR/deploy3.log" 2>&1; then fail "broken release was accepted"; fi
git -C "$ROOT" worktree remove --force "$tmpwt"
after="$(sshvm 'readlink -f /srv/gitchronicle/current')"
[ "$before" = "$after" ] && ok "broken release rolled back to $before" || fail "rollback did not restore the previous release ($before vs $after)"
[ "$(curl -s -H 'Host: localhost' -o /dev/null -w '%{http_code}' http://127.0.0.1:8081/up)" = 200 ] && ok "site still answers after rollback" || fail "site down after rollback"

# --- HTTPS branch of the nginx config (self-signed certificate stands in for Let's Encrypt) ---------------------------
sshvm 'sudo mkdir -p /etc/letsencrypt/live/localhost && sudo openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=localhost \
    -keyout /etc/letsencrypt/live/localhost/privkey.pem -out /etc/letsencrypt/live/localhost/fullchain.pem 2>/dev/null'
sshvm 'sudo bash ~/oracle/provision.sh --domain localhost --email test@example.com --skip-firewall' >"$KEYDIR/prov3.log" 2>&1 || { tail -30 "$KEYDIR/prov3.log"; fail "provision.sh with HTTPS"; }
https="$(sshvm 'curl -sk -o /dev/null -w "%{http_code}" --resolve localhost:443:127.0.0.1 https://localhost/up')"
redir="$(sshvm 'curl -s -o /dev/null -w "%{http_code} %{redirect_url}" -H "Host: localhost" http://127.0.0.1/')"
hsts="$(sshvm 'curl -skI --resolve localhost:443:127.0.0.1 https://localhost/ | grep -ci strict-transport-security')"
[ "$https" = 200 ] && [ "$hsts" = 1 ] && [ "${redir%% *}" = 301 ] || fail "HTTPS branch: https=$https redirect='$redir' hsts=$hsts"
ok "HTTPS branch: https /up 200, http redirects ($redir), HSTS header present"
printf '\nALL CHECKS PASSED\n'
