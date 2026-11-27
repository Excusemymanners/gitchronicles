#!/usr/bin/env bash
# GitChronicle public server: one-time setup of a fresh Ubuntu 24.04 VM (Oracle Always Free, arm64 or amd64).
# Run it on the VM as a sudo user:   sudo bash provision.sh --domain NAME.duckdns.org --email you@example.com
# It is idempotent: running it again repairs/updates the setup and never touches the .env or the database.
# It never reads, prints or stores a credential; the Gmail password and the sync token are typed by the owner
# into /srv/gitchronicle/shared/.env afterwards.
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
BASE=/srv/gitchronicle
APP_USER=gitchronicle
PHP_VERSION=8.5
DOMAIN="${DOMAIN:-}"
LE_EMAIL="${LE_EMAIL:-}"
WITH_TLS=1
SKIP_FIREWALL="${SKIP_FIREWALL:-0}"
SWAP_SIZE="${SWAP_SIZE:-2G}"
BACKUP_DIR="${BACKUP_DIR:-}"
BLOCK_DEVICE="${BLOCK_DEVICE:-}"

usage() {
    cat <<USAGE
Usage: sudo bash provision.sh --domain NAME [--email ADDRESS] [options]
  --domain NAME        public host name (e.g. gitchronicle.duckdns.org)
  --email ADDRESS      e-mail for Let's Encrypt expiry notices (required with HTTPS)
  --no-tls             plain HTTP only (local tests; never on the real server)
  --skip-firewall      do not touch ufw / iptables / fail2ban (containers)
  --block-device PATH  optional block volume (e.g. /dev/oracleoci/oraclevdb): formatted ONLY if it has no
                       filesystem, mounted on /mnt/backup and used for backups
  --backup-dir PATH    where nightly backups go (default /mnt/backup if mounted, else /var/backups/gitchronicle)
  --swap-size SIZE     swap file size (default 2G)
USAGE
}

while [ $# -gt 0 ]; do
    case "$1" in
        --domain) DOMAIN="${2:?}"; shift 2 ;;
        --email) LE_EMAIL="${2:?}"; shift 2 ;;
        --no-tls) WITH_TLS=0; shift ;;
        --skip-firewall) SKIP_FIREWALL=1; shift ;;
        --block-device) BLOCK_DEVICE="${2:?}"; shift 2 ;;
        --backup-dir) BACKUP_DIR="${2:?}"; shift 2 ;;
        --swap-size) SWAP_SIZE="${2:?}"; shift 2 ;;
        -h|--help) usage; exit 0 ;;
        *) echo "Unknown option: $1" >&2; usage >&2; exit 2 ;;
    esac
done

log() { printf '\n==> %s\n' "$*"; }
die() { printf 'ERROR: %s\n' "$*" >&2; exit 1; }

[ "$(id -u)" -eq 0 ] || die "run with sudo (sudo bash provision.sh ...)"
[ -n "$DOMAIN" ] || { usage >&2; die "--domain is required"; }
if [ "$WITH_TLS" = 1 ] && [ -z "$LE_EMAIL" ]; then die "--email is required for HTTPS (Let's Encrypt)"; fi
# shellcheck disable=SC1091
. /etc/os-release
[ "${ID:-}" = ubuntu ] && [ "${VERSION_ID:-}" = "24.04" ] || die "this script is written for Ubuntu 24.04 (found ${PRETTY_NAME:-unknown})"
[ -d "$HERE/files" ] && [ -d "$HERE/systemd" ] || die "run it from the copied deploy/oracle folder (files/ and systemd/ must be next to it)"

export DEBIAN_FRONTEND=noninteractive
APT=(apt-get -y -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold)

# ---------------------------------------------------------------- 1. system updates, unattended security upgrades
log "System updates and automatic security upgrades"
"${APT[@]}" update -qq
"${APT[@]}" upgrade -qq
"${APT[@]}" install -qq ca-certificates curl gnupg software-properties-common unattended-upgrades \
    sqlite3 unzip git rsync logrotate cron >/dev/null
cat >/etc/apt/apt.conf.d/20auto-upgrades <<'CONF'
APT::Periodic::Update-Package-Lists "1";
APT::Periodic::Unattended-Upgrade "1";
APT::Periodic::AutocleanInterval "7";
CONF

# ---------------------------------------------------------------- 2. application user and folders
log "User and folders"
id "$APP_USER" >/dev/null 2>&1 || useradd --system --create-home --home-dir "$BASE" --shell /usr/sbin/nologin "$APP_USER"
# $BASE and releases/ are traversable by the deploy user (it must read the `current` link); shared/ is private.
install -d -o "$APP_USER" -g "$APP_USER" -m 0755 "$BASE" "$BASE/releases"
install -d -o "$APP_USER" -g "$APP_USER" -m 0750 "$BASE/shared" "$BASE/shared/database" "$BASE/shared/storage"
for d in app/public app/private framework/cache/data framework/sessions framework/views logs; do
    install -d -o "$APP_USER" -g "$APP_USER" -m 0750 "$BASE/shared/storage/$d"
done
# nginx (www-data) reads public/storage files through the group; .env stays 0600 owner-only.
usermod -aG "$APP_USER" www-data
install -d -m 0755 /etc/gitchronicle

# ---------------------------------------------------------------- 3. PHP 8.5 + nginx + composer
log "PHP $PHP_VERSION (ondrej/php, supports arm64 and amd64) and nginx"
if ! apt-cache policy 2>/dev/null | grep -q 'ppa.launchpadcontent.net/ondrej/php'; then
    # The Launchpad API behind add-apt-repository is sometimes slow: try up to 4 times.
    for attempt in 1 2 3 4; do
        add-apt-repository -y ppa:ondrej/php >/dev/null && break
        [ "$attempt" = 4 ] && die "could not add the ondrej/php repository (network?)"
        sleep 10
    done
    "${APT[@]}" update -qq
fi
"${APT[@]}" install -qq nginx "php$PHP_VERSION-fpm" "php$PHP_VERSION-cli" "php$PHP_VERSION-sqlite3" \
    "php$PHP_VERSION-mbstring" "php$PHP_VERSION-xml" "php$PHP_VERSION-curl" "php$PHP_VERSION-zip" \
    "php$PHP_VERSION-intl" "php$PHP_VERSION-bcmath" >/dev/null   # opcache is built into PHP 8.5
update-alternatives --set php "/usr/bin/php$PHP_VERSION" >/dev/null 2>&1 || true

if ! command -v composer >/dev/null; then
    log "Composer (installer checked against the published SHA-384 signature)"
    tmp="$(mktemp -d)"
    curl -fsSL https://getcomposer.org/installer -o "$tmp/installer.php"
    expected="$(curl -fsSL https://composer.github.io/installer.sig)"
    actual="$(php -r "echo hash_file('sha384', '$tmp/installer.php');")"
    [ "$expected" = "$actual" ] || die "Composer installer signature mismatch"
    php "$tmp/installer.php" --quiet --install-dir=/usr/local/bin --filename=composer
    rm -rf "$tmp"
fi

# PHP settings: hidden version, body limits matching nginx, timeouts, opcache.
cat >"/etc/php/$PHP_VERSION/fpm/conf.d/90-gitchronicle.ini" <<'INI'
expose_php = Off
memory_limit = 256M
post_max_size = 40M
upload_max_filesize = 36M
max_execution_time = 60
max_input_time = 60
display_errors = Off
log_errors = On
session.cookie_httponly = 1
opcache.enable = 1
opcache.memory_consumption = 128
opcache.validate_timestamps = 1
opcache.revalidate_freq = 10
INI
cp "/etc/php/$PHP_VERSION/fpm/conf.d/90-gitchronicle.ini" "/etc/php/$PHP_VERSION/cli/conf.d/90-gitchronicle.ini"
sed -i '/^max_execution_time/d;/^max_input_time/d' "/etc/php/$PHP_VERSION/cli/conf.d/90-gitchronicle.ini"

# FPM pool: its own user and socket; the number of workers follows the RAM (about 80 MB per worker,
# half of the RAM for PHP, at least 4 and at most 20).
PHP_SOCK="/run/php/gitchronicle.sock"
mem_mb="$(awk '/MemTotal/ {print int($2/1024)}' /proc/meminfo)"
max_children=$(( mem_mb / 2 / 80 ))
[ "$max_children" -lt 4 ] && max_children=4
[ "$max_children" -gt 20 ] && max_children=20
log "php-fpm pool: ${mem_mb} MB RAM -> pm.max_children=$max_children"
cat >"/etc/php/$PHP_VERSION/fpm/pool.d/gitchronicle.conf" <<POOL
[gitchronicle]
user = $APP_USER
group = $APP_USER
listen = $PHP_SOCK
listen.owner = www-data
listen.group = www-data
listen.mode = 0660
pm = dynamic
pm.max_children = $max_children
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 3
pm.max_requests = 500
request_terminate_timeout = 120s
catch_workers_output = yes
clear_env = yes
POOL
rm -f "/etc/php/$PHP_VERSION/fpm/pool.d/www.conf"
systemctl enable --now "php$PHP_VERSION-fpm" >/dev/null 2>&1 || true
systemctl restart "php$PHP_VERSION-fpm"

# ---------------------------------------------------------------- 4. site settings (not secret) + nginx
log "nginx"

install -d /var/www/letsencrypt
sed "s#__PHP_SOCK__#$PHP_SOCK#g" "$HERE/files/nginx-app-snippet.conf" >/etc/nginx/snippets/gitchronicle-app.conf
cat >/etc/nginx/conf.d/00-gitchronicle-global.conf <<'CONF'
server_tokens off;
CONF

write_nginx_site() {
    local main
    if [ "$WITH_TLS" = 1 ] && [ -f "/etc/letsencrypt/live/$DOMAIN/fullchain.pem" ]; then
        main=$(cat <<MAIN
server {
    listen 80;
    listen [::]:80;
    server_name $DOMAIN;
    location /.well-known/acme-challenge/ { root /var/www/letsencrypt; }
    location / { return 301 https://\$host\$request_uri; }
}
server {
    listen 443 ssl http2;
    listen [::]:443 ssl http2;
    server_name $DOMAIN;
    root $BASE/current/public;

    ssl_certificate /etc/letsencrypt/live/$DOMAIN/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/$DOMAIN/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_session_timeout 1d;
    ssl_session_cache shared:SSL:10m;
    ssl_session_tickets off;

    add_header Strict-Transport-Security "max-age=31536000" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Referrer-Policy "strict-origin-when-cross-origin" always;
    add_header X-Frame-Options "SAMEORIGIN" always;

    set \$gc_https on;
    include snippets/gitchronicle-app.conf;
}
MAIN
)
    elif [ "$WITH_TLS" = 1 ]; then
        # Certificate not issued yet: serve only the ACME challenge (and a plain message) on port 80.
        main=$(cat <<MAIN
server {
    listen 80;
    listen [::]:80;
    server_name $DOMAIN;
    location /.well-known/acme-challenge/ { root /var/www/letsencrypt; }
    location / { return 503 "GitChronicle: HTTPS is being set up.\\n"; }
}
MAIN
)
    else
        main=$(cat <<MAIN
server {
    listen 80 default_server;
    server_name $DOMAIN _;
    root $BASE/current/public;
    set \$gc_https off;
    include snippets/gitchronicle-app.conf;
}
MAIN
)
    fi
    # awk keeps the multi-line block intact (sed cannot replace with newlines safely).
    MAIN_BLOCK="$main" awk '{ if ($0 == "__MAIN_SERVERS__") print ENVIRON["MAIN_BLOCK"]; else print }' \
        "$HERE/files/nginx-site.conf" >/etc/nginx/sites-available/gitchronicle
    ln -sfn /etc/nginx/sites-available/gitchronicle /etc/nginx/sites-enabled/gitchronicle
    rm -f /etc/nginx/sites-enabled/default
    nginx -t
    systemctl enable nginx >/dev/null 2>&1 || true
    systemctl reload nginx 2>/dev/null || systemctl restart nginx
}

# nginx refuses to start when the loopback root does not exist yet; a placeholder release is enough.
if [ ! -e "$BASE/current" ]; then
    install -d -o "$APP_USER" -g "$APP_USER" "$BASE/releases/000-placeholder/public"
    printf 'GitChronicle is being installed.\n' >"$BASE/releases/000-placeholder/public/index.html"
    chown "$APP_USER:$APP_USER" "$BASE/releases/000-placeholder/public/index.html"
    ln -sfn "$BASE/releases/000-placeholder" "$BASE/current"
    chown -h "$APP_USER:$APP_USER" "$BASE/current"
fi
write_nginx_site

# ---------------------------------------------------------------- 5. HTTPS (free host name + certbot)
if [ "$WITH_TLS" = 1 ]; then
    log "HTTPS certificate for $DOMAIN (Let's Encrypt)"
    "${APT[@]}" install -qq certbot >/dev/null
    if [ ! -f "/etc/letsencrypt/live/$DOMAIN/fullchain.pem" ]; then
        certbot certonly --webroot -w /var/www/letsencrypt -d "$DOMAIN" --non-interactive --agree-tos \
            -m "$LE_EMAIL" --no-eff-email \
            || die "certificate not issued. Check: the name resolves to this VM's public IP (dig +short $DOMAIN) and ports 80/443 are open in the Oracle security list. Fix, then run this script again."
    fi
    write_nginx_site
    install -d /etc/letsencrypt/renewal-hooks/deploy
    cat >/etc/letsencrypt/renewal-hooks/deploy/reload-nginx.sh <<'HOOK'
#!/bin/sh
systemctl reload nginx
HOOK
    chmod 0755 /etc/letsencrypt/renewal-hooks/deploy/reload-nginx.sh
    systemctl enable --now certbot.timer >/dev/null 2>&1 || true
fi

# ---------------------------------------------------------------- 6. environment file (placeholders only)
if [ ! -f "$BASE/shared/.env" ]; then
    log "Creating $BASE/shared/.env from env.public.example (fill in the secrets yourself)"
    sed -e "s#__DOMAIN__#$DOMAIN#g" -e "s#__SCHEME__#$([ "$WITH_TLS" = 1 ] && echo https || echo http)#g" \
        "$HERE/env.public.example" >"$BASE/shared/.env"
fi
chown "$APP_USER:$APP_USER" "$BASE/shared/.env"
chmod 0600 "$BASE/shared/.env"
[ -f "$BASE/shared/database/database.sqlite" ] || install -o "$APP_USER" -g "$APP_USER" -m 0640 /dev/null "$BASE/shared/database/database.sqlite"

# ---------------------------------------------------------------- 7. systemd units, helpers, backups
log "systemd units, health check, backups"
install -m 0755 "$HERE/files/gitchronicle-backup" /usr/local/bin/gitchronicle-backup
install -m 0755 "$HERE/files/gitchronicle-health" /usr/local/bin/gitchronicle-health
for unit in "$HERE"/systemd/*; do
    sed "s#__PHP_VERSION__#$PHP_VERSION#g" "$unit" >"/etc/systemd/system/$(basename "$unit")"
done
systemctl daemon-reload
systemctl enable --now gitchronicle-scheduler.timer gitchronicle-health.timer gitchronicle-backup.timer >/dev/null 2>&1 || true
# The queue worker needs a release with artisan; deploy.sh enables it. Enable now so it starts on boot.
systemctl enable gitchronicle-queue.service >/dev/null 2>&1 || true

if [ -n "$BLOCK_DEVICE" ]; then
    log "Block volume $BLOCK_DEVICE for backups"
    [ -b "$(readlink -f "$BLOCK_DEVICE")" ] || die "$BLOCK_DEVICE is not a block device"
    if ! blkid "$BLOCK_DEVICE" >/dev/null 2>&1; then
        mkfs.ext4 -q -L gc-backup "$BLOCK_DEVICE"
    fi
    install -d /mnt/backup
    grep -q ' /mnt/backup ' /etc/fstab || echo "LABEL=gc-backup /mnt/backup ext4 defaults,nofail,_netdev 0 2" >>/etc/fstab
    mountpoint -q /mnt/backup || mount /mnt/backup
fi
if [ -z "$BACKUP_DIR" ]; then
    if mountpoint -q /mnt/backup; then BACKUP_DIR=/mnt/backup/gitchronicle; else BACKUP_DIR=/var/backups/gitchronicle; fi
fi
install -d -o "$APP_USER" -g "$APP_USER" -m 0750 "$BACKUP_DIR"
cat >/etc/gitchronicle/site.conf <<SITE
# Written by provision.sh; read by deploy.sh and the helper scripts. Nothing secret here.
DOMAIN=$DOMAIN
TLS=$WITH_TLS
PHP_VERSION=$PHP_VERSION
BACKUP_DIR=$BACKUP_DIR
SITE
chmod 0644 /etc/gitchronicle/site.conf

cat >/etc/logrotate.d/gitchronicle <<'LOGR'
/srv/gitchronicle/shared/storage/logs/*.log {
    weekly
    rotate 8
    compress
    delaycompress
    missingok
    notifempty
    copytruncate
}
LOGR
install -d /etc/systemd/journald.conf.d
printf '[Journal]\nSystemMaxUse=200M\n' >/etc/systemd/journald.conf.d/gitchronicle.conf
systemctl restart systemd-journald 2>/dev/null || true

# ---------------------------------------------------------------- 8. swap
if ! swapon --show --noheadings | grep -q .; then
    log "Swap file ($SWAP_SIZE)"
    if fallocate -l "$SWAP_SIZE" /swapfile 2>/dev/null && chmod 600 /swapfile && mkswap /swapfile >/dev/null && swapon /swapfile 2>/dev/null; then
        grep -q '^/swapfile' /etc/fstab || echo '/swapfile none swap sw 0 0' >>/etc/fstab
    else
        echo "Swap could not be enabled here (container?). Continuing."
        rm -f /swapfile
    fi
fi
printf 'vm.swappiness=10\n' >/etc/sysctl.d/90-gitchronicle.conf
sysctl -q -p /etc/sysctl.d/90-gitchronicle.conf 2>/dev/null || true

# ---------------------------------------------------------------- 9. SSH hardening (only when key login works)
log "SSH: keys only, no root login"
login_user="${SUDO_USER:-}"
login_home="$(getent passwd "${login_user:-nobody}" | cut -d: -f6)"
if [ -n "$login_user" ] && [ -s "$login_home/.ssh/authorized_keys" ]; then
    cat >/etc/ssh/sshd_config.d/00-gitchronicle.conf <<'SSHD'
# First match wins in sshd_config.d, so this file (00-) beats cloud-init's 50-cloud-init.conf.
PasswordAuthentication no
KbdInteractiveAuthentication no
PermitRootLogin no
PubkeyAuthentication yes
X11Forwarding no
MaxAuthTries 3
LoginGraceTime 30
SSHD
    if sshd -t; then systemctl reload ssh 2>/dev/null || systemctl reload sshd 2>/dev/null || true; else rm -f /etc/ssh/sshd_config.d/00-gitchronicle.conf; die "sshd config test failed; hardening removed"; fi
else
    echo "SKIPPED: $login_user has no ~/.ssh/authorized_keys, so password login stays as it is. Add your key, then run this script again."
fi

# ---------------------------------------------------------------- 10. firewalls + fail2ban
if [ "$SKIP_FIREWALL" = 1 ]; then
    log "Firewall and fail2ban skipped (--skip-firewall)"
else
    log "Firewall (ufw: 22, 80, 443) and fail2ban"
    "${APT[@]}" install -qq ufw fail2ban >/dev/null
    ufw --force reset >/dev/null
    ufw default deny incoming >/dev/null
    ufw default allow outgoing >/dev/null
    ufw allow 22/tcp >/dev/null
    ufw allow 80/tcp >/dev/null
    ufw allow 443/tcp >/dev/null
    ufw --force enable >/dev/null
    # Oracle's Ubuntu image ships iptables rules (saved in /etc/iptables/rules.v4) that REJECT everything but
    # SSH. They sit after ufw's chains, but they are removed so that ufw is the only VM firewall.
    if dpkg -s netfilter-persistent >/dev/null 2>&1; then
        systemctl disable --now netfilter-persistent >/dev/null 2>&1 || true
        "${APT[@]}" purge -qq netfilter-persistent iptables-persistent >/dev/null 2>&1 || true
    fi
    while iptables -D INPUT -j REJECT --reject-with icmp-host-prohibited 2>/dev/null; do :; done
    ufw reload >/dev/null
    cat >/etc/fail2ban/jail.d/gitchronicle.local <<'F2B'
[sshd]
enabled = true
maxretry = 4
findtime = 10m
bantime = 1h
F2B
    systemctl enable --now fail2ban >/dev/null 2>&1 || true
    systemctl restart fail2ban
    echo "Remember: Oracle has a SECOND firewall (the security list of the subnet): open 80 and 443 there too."
fi

log "Provisioning finished"
echo "Next: edit $BASE/shared/.env (sudo nano), then run deploy.sh from your computer."
