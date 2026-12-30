# syntax=docker/dockerfile:1.7
#
# php-usque-pool — zen-node PHP-only deployment:
#   opencode2api + multi-tunnel usque MASQUE pool
# Self-contained linux/amd64 image:
#   - usque from zen-node-assets release v2026.12.02
#   - opencode2api from release o2a-gw-v1.5.2-mcp2
# Served by nginx + php-fpm (concurrent, SSE-friendly).

ARG ASSETS_BASE_URL=https://github.com/2061969365/zen-node-assets/releases/download/v2026.12.02
ARG O2A_TAR_URL=https://github.com/2061969365/zen-node-assets/releases/download/o2a-gw-v1.5.2-mcp2/opencode2api-v1.5.2-mcp2-linux-amd64.tar.gz

FROM debian:bookworm-slim AS assets
ARG ASSETS_BASE_URL
ARG O2A_TAR_URL
RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates curl \
    && rm -rf /var/lib/apt/lists/*
WORKDIR /out
RUN set -eux; \
    curl -fsSL "$ASSETS_BASE_URL/usque" -o usque; \
    echo "a3ad4dce52cc33825fd8bfab520bb2a03f80891b69920819aa391d6a42c6bf10  usque" | sha256sum -c -; \
    curl -fsSL "$O2A_TAR_URL" -o o2a.tar.gz; \
    echo "a2b52f81a8c62eed9795ce462f74e8ce3406915fa196ca48bbfc9d5c67a56d35  o2a.tar.gz" | sha256sum -c -; \
    tar -xzf o2a.tar.gz; \
    cp opencode2api_v1.5.2-mcp2_linux_amd64/opencode2api ./opencode2api; \
    echo "a8924f4311cde8761483b3e868002b8c19d36021c75bdac0b29c1cdcaaca1cb4  opencode2api" | sha256sum -c -; \
    chmod 0755 usque opencode2api

FROM php:8.4-fpm-bookworm
ENV PORT=8080 \
    LOG_DIR=/data/.zen
RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        ca-certificates nginx procps gettext-base tini curl \
    && rm -rf /var/lib/apt/lists/* \
    && php -m | grep -qi '^curl$'
RUN printf '[www]\nclear_env = no\nrequest_terminate_timeout = 0\n' > /usr/local/etc/php-fpm.d/zz-zen.conf \
    && printf 'max_execution_time=0\nmemory_limit=256M\noutput_buffering=Off\nzlib.output_compression=Off\n' > /usr/local/etc/php/conf.d/zz-zen.ini

WORKDIR /app
COPY index.php /app/index.php
COPY nginx.conf.template /etc/nginx/templates/default.conf.template
COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
COPY keepalive.sh /usr/local/bin/keepalive.sh
COPY --from=assets /out/usque /out/opencode2api /opt/zen-assets/

RUN rm -f /etc/nginx/sites-enabled/default /etc/nginx/conf.d/default.conf \
    && mkdir -p /data/.zen \
    && chown -R www-data:www-data /data \
    && chmod 0755 /usr/local/bin/docker-entrypoint.sh /usr/local/bin/keepalive.sh

EXPOSE 8080
VOLUME ["/data"]

HEALTHCHECK --interval=30s --timeout=5s --start-period=90s --retries=3 \
    CMD php -r '$p=getenv("PORT")?:"8080"; $r=@file_get_contents("http://127.0.0.1:$p/healthz"); exit($r===false?1:0);'

ENTRYPOINT ["/usr/bin/tini", "-g", "--", "/usr/local/bin/docker-entrypoint.sh"]
