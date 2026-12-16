#!/bin/sh
set -eu

LOG_DIR="${LOG_DIR:-/data/.zen}"
PORT="${PORT:-8080}"
export LOG_DIR PORT

# The app resolves usque/opencode2api inside $LOG_DIR and verifies their
# sha256 against pinned values. Seed baked copies on first start so a fresh
# volume does not need to download them.
mkdir -p "$LOG_DIR"
if [ -d /opt/zen-assets ]; then
    for b in usque opencode2api; do
        if [ ! -s "$LOG_DIR/$b" ] && [ -s "/opt/zen-assets/$b" ]; then
            cp -f "/opt/zen-assets/$b" "$LOG_DIR/$b"
        fi
        [ -f "$LOG_DIR/$b" ] && chmod 0755 "$LOG_DIR/$b" || true
    done
fi

# Root entrypoint: make a mounted /data writable for the php-fpm worker.
chown -R www-data:www-data "$LOG_DIR" 2>/dev/null || true

envsubst '${PORT}' < /etc/nginx/templates/default.conf.template > /etc/nginx/conf.d/default.conf

# This template boots lazily on the first HTTP request (/healthz or /health).
# Kick it once from inside the container so a fresh pod comes up on its own,
# even when nothing external probes it yet.
(
    i=0
    while [ "$i" -lt 120 ]; do
        if php -r '$p=getenv("PORT")?:"8080"; $r=@file_get_contents("http://127.0.0.1:$p/healthz"); exit($r===false?1:0);'; then
            exit 0
        fi
        i=$((i + 1))
        sleep 1
    done
) &

# Mutual keep-alive against peer nodes on sleep-to-zero panels (optional).
if [ -n "${KEEPALIVE_PEERS:-${KEEPALIVE_URLS:-}}" ]; then
    /usr/local/bin/keepalive.sh &
fi

php-fpm -D
exec nginx -g 'daemon off;'
