#!/bin/sh
set -eu

# Mutual keep-alive for sleep-to-zero panels (e.g. Blitz/prod.page).
# Free apps sleep after 30 minutes without a "browser visit"; a plain program
# ping is ignored, but a request carrying a normal Chrome UA + navigation
# headers counts as a visit and wakes the app. Point each node at the other
# node's public URL and they keep each other warm.
#
# KEEPALIVE_PEERS        comma/semicolon/space separated URLs (required)
# KEEPALIVE_INTERVAL_SEC seconds between rounds (default 900, keep < 1800)

PEERS="${KEEPALIVE_PEERS:-${KEEPALIVE_URLS:-}}"
if [ -z "$PEERS" ]; then
    echo "[keepalive] no peers configured; loop disabled"
    exit 0
fi

INTERVAL="${KEEPALIVE_INTERVAL_SEC:-900}"
case "$INTERVAL" in
    ''|*[!0-9]*) INTERVAL=900 ;;
esac
[ "$INTERVAL" -lt 60 ] && INTERVAL=60

UA="${KEEPALIVE_UA:-Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36}"

log() {
    echo "[keepalive] $(date -u +%Y-%m-%dT%H:%M:%SZ) $*"
}

log "starting: interval=${INTERVAL}s peers=$(printf '%s' "$PEERS" | tr ',;' '  ')"

while :; do
    for url in $(printf '%s' "$PEERS" | tr ',;' '  '); do
        case "$url" in
            http://*|https://*) ;;
            *) log "skip invalid url: $url"; continue ;;
        esac
        attempt=0
        while :; do
            attempt=$((attempt + 1))
            code=$(curl -sS -o /dev/null -m 30 --compressed \
                -A "$UA" \
                -H 'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8' \
                -H 'Accept-Language: en-US,en;q=0.9' \
                -H 'Sec-Fetch-Mode: navigate' \
                -H 'Sec-Fetch-Dest: document' \
                -H 'Sec-Fetch-Site: none' \
                -H 'Sec-Fetch-User: ?1' \
                -H 'Upgrade-Insecure-Requests: 1' \
                -H 'sec-ch-ua: "Google Chrome";v="157", "Chromium";v="157", "Not_A Brand";v="24"' \
                -H 'sec-ch-ua-mobile: ?0' \
                -H 'sec-ch-ua-platform: "Windows"' \
                -w '%{http_code}' \
                "$url" 2>/dev/null || true)
            [ -n "$code" ] || code=000
            case "$code" in
                2*|3*) break ;;
            esac
            [ "$attempt" -ge 3 ] && break
            sleep 10
        done
        log "$url -> $code (attempt $attempt)"
    done
    sleep "$INTERVAL"
done
