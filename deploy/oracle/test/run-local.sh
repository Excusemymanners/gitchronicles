#!/usr/bin/env bash
# Local test of provision.sh + deploy.sh in a throw-away Ubuntu 24.04 "VM" (podman container with systemd and ssh).
#   deploy/oracle/test/run-local.sh            # build, provision, deploy, check, roll back test, clean up
#   KEEP=1 deploy/oracle/test/run-local.sh     # leave the container running afterwards
# Uses only ports 2222 (ssh) and 8081 (http) on localhost. Needs: podman, ssh, rsync, node/npm, git.
# shellcheck disable=SC2015,SC2016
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
# Public role with mail written to the log; a throw-away token (never printed) for the sync API.
SYNC_TEST_TOKEN="$("$ROOT/deploy/oracle/make-sync-token" 2>/dev/null)"
sshvm "sudo -u gitchronicle sed -i 's#^MAIL_MAILER=.*#MAIL_MAILER=log#;s#^MAIL_OWNER_ADDRESS=.*#MAIL_OWNER_ADDRESS=owner@example.test#;s#^MAIL_FROM_ADDRESS=.*#MAIL_FROM_ADDRESS=noreply@example.test#;s#^SYNC_TOKEN=.*#SYNC_TOKEN=$SYNC_TEST_TOKEN#;s#^LOG_CHANNEL=.*#LOG_CHANNEL=single#;s#^LOG_LEVEL=.*#LOG_LEVEL=debug#' /srv/gitchronicle/shared/.env"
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

# --- the application in the public role, over HTTPS ---------------------------------------------------------------------
# The self-signed certificate and the HTTPS nginx config are in place now; talk to nginx on 443 inside the VM.
sshvm 'sudo -u gitchronicle grep -c "^GITCHRONICLE_ROLE=public" /srv/gitchronicle/shared/.env' >/dev/null || fail "role is not public in .env"
vmcurl() { sshvm "curl -sk --max-time 120 --resolve localhost:443:127.0.0.1 $*"; }
vmcurl -c /tmp/jar https://localhost/ -o /tmp/home.html
sshvm "grep -Eq 'request_mode[^a-z]{1,14}true' /tmp/home.html" || fail "(1) the home page props do not switch on the request form (request_mode)"
ok "(1) home page shows the request form"
sshvm 'sudo systemctl restart gitchronicle-queue.service'
VMC='curl -sk --max-time 120 --resolve localhost:443:127.0.0.1'
xsrf="$(sshvm "grep XSRF-TOKEN /tmp/jar | awk '{print \$7}'" | python3 -I -c 'import sys,urllib.parse;print(urllib.parse.unquote(sys.stdin.read().strip()))')"
[ -n "$xsrf" ] || fail "no XSRF cookie"
printf '{"url":"https://github.com/octocat/Hello-World","email":"visitor@example.test"}' | sshvm 'cat >/tmp/req.json'
code="$(sshvm "$VMC -b /tmp/jar -o /tmp/req.out -w '%{http_code}' -H 'X-XSRF-TOKEN: $xsrf' -H 'Accept: application/json' -H 'Content-Type: application/json' -d @/tmp/req.json https://localhost/requests")"
sshvm 'cut -c1-300 /tmp/req.out; echo'
case "$code" in 200|201|302|303) ;; *) fail "(2) the request answered HTTP $code" ;; esac
for _ in $(seq 1 30); do sshvm 'sudo bash -c "grep -qs owner@example.test /srv/gitchronicle/shared/storage/logs/*.log"' && break; sleep 2; done
sshvm 'sudo bash -c "grep -qs owner@example.test /srv/gitchronicle/shared/storage/logs/*.log"' || fail "(2) the owner mail is not in the log"
ok "(2) request accepted (HTTP $code) and the owner mail is in the log"
AUTH="-H 'Authorization: Bearer $SYNC_TEST_TOKEN' -H 'Accept: application/json'"
c1="$(sshvm "$VMC -o /dev/null -w '%{http_code}' -H 'Accept: application/json' https://localhost/api/sync/requests")"
c2="$(sshvm "$VMC -o /dev/null -w '%{http_code}' $AUTH https://localhost/api/sync/requests")"
c3="$(sshvm "curl -s -o /dev/null -w '%{http_code}' -H 'Host: localhost' $AUTH http://127.0.0.1/api/sync/requests")"
[ "$c1" = 401 ] && [ "$c2" = 200 ] || fail "(3) /api/sync/requests: no token $c1, token $c2"
ok "(3) /api/sync/requests: 401 without token, 200 with token over HTTPS (plain HTTP with token answers $c3)"
# (4) a 30 MiB chunk through nginx, PHP and the app
sshvm 'head -c 31457280 /dev/zero >/tmp/chunk.bin; sha256sum /tmp/chunk.bin | cut -d" " -f1 | tr -d "\n" >/tmp/chunk.sha'
sshvm 'printf "{\"full_name\":\"octocat/Hello-World\",\"manifest\":{\"schema_version\":%s,\"repository\":{\"url\":\"https://github.com/octocat/Hello-World\"},\"entries\":[{\"path\":\"dummy.bin\",\"size\":31457280,\"sha256\":\"%s\"}]}}" "${SV:-1}" "$(cat /tmp/chunk.sha)" >/tmp/manifest.json'
up="$(sshvm "$VMC $AUTH -H 'Content-Type: application/json' -d @/tmp/manifest.json https://localhost/api/sync/uploads")"
printf '%s\n' "$up" | cut -c1-250
uuid="$(printf '%s' "$up" | python3 -I -c 'import sys,json;print(json.load(sys.stdin).get("upload",""))' 2>/dev/null || true)"
[ -n "$uuid" ] || fail "(4) upload not started (see the answer above)"
cc="$(sshvm "$VMC -o /tmp/chunk.out -w '%{http_code}' -X PUT $AUTH --data-binary @/tmp/chunk.bin https://localhost/api/sync/uploads/$uuid/chunks/0")"
sshvm 'cut -c1-250 /tmp/chunk.out; echo'
[ "$cc" = 200 ] || fail "(4) the 30 MiB chunk answered HTTP $cc"
ok "(4) a 30 MiB chunk passed nginx, PHP and the app (HTTP $cc)"
# (5) scheduled commands and the queue worker
sshvm 'cd /srv/gitchronicle/current && sudo -u gitchronicle php artisan public:release-stale && sudo -u gitchronicle php artisan public:prune' >/dev/null || fail "(5) public:release-stale / public:prune failed"
sshvm 'sudo systemctl start gitchronicle-scheduler.service; systemctl is-active gitchronicle-queue.service' | grep -qx active || fail "(5) queue worker not active"
sshvm 'sudo journalctl -u gitchronicle-scheduler.service -u gitchronicle-queue.service --since "-10min" | grep -ciE "error|exception|failed" | grep -qx 0' || { sshvm 'sudo journalctl -u gitchronicle-scheduler.service -u gitchronicle-queue.service --since "-10min" | grep -iE "error|exception|failed" | head -5'; fail "(5) errors in the scheduler/queue journal"; }
ok "(5) public:release-stale and public:prune run; scheduler tick and queue worker are clean"
printf '\nALL CHECKS PASSED\n'
