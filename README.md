# php-usque-pool-keepalive (Docker)

zen-node `php-usque-pool` 的**互相保活**版本，专门给会休眠的面板（Blitz / prod.page 免费套餐）用。

- 镜像：`ghcr.io/2061969365/php-usque-pool-keepalive:latest`
- 架构：`linux/amd64`
- 基线：`php:8.4-fpm-bookworm` + nginx（并发、SSE 直通）
- 内置：`usque`（HTTP/2 over TCP）、`opencode2api v1.5.2-o2a.1`，固定 sha256 校验
- 新增：容器内 `keepalive` 循环，用浏览器请求头定时访问**对端节点**，两个节点互相把对方唤醒/保温

> 旧版 `php-usque-pool-docker` 保持不变；这个仓库是特殊版本。

## 原理

免费面板 30 分钟无“浏览器访问”就休眠，普通程序 ping 会被忽略。但带正常 Chrome UA + `Sec-Fetch-*` + client hints 的请求会被当作浏览器访问。容器里跑一个 curl 循环访问对端域名，两个节点就能互相保温。

注意：
- **首次**两个节点都睡着时，互相 curl 也救不了（容器没运行，循环也不在），需要先手动用浏览器打开任意一个；之后它们会互相叫醒。
- 保活间隔必须小于 30 分钟，默认 15 分钟。

## 快速开始（两个节点互相保活）

节点 A：

```bash
docker run -d --name php-a \
  -p 8080:8080 \
  -e NODE_TOKEN='A的口令' \
  -e KEEPALIVE_PEERS='https://b.uflash.prod.page/' \
  -v php-a-data:/data \
  ghcr.io/2061969365/php-usque-pool-keepalive:latest
```

节点 B：

```bash
docker run -d --name php-b \
  -p 8080:8080 \
  -e NODE_TOKEN='B的口令' \
  -e KEEPALIVE_PEERS='https://a.uflash.prod.page/' \
  -v php-b-data:/data \
  ghcr.io/2061969365/php-usque-pool-keepalive:latest
```

多个节点就填逗号分隔的列表：

```bash
-e KEEPALIVE_PEERS='https://b.prod.page/,https://c.prod.page/'
```

## 环境变量

| 变量 | 默认值 | 说明 |
| --- | --- | --- |
| `PORT` | `8080` | 对外监听端口 |
| `NODE_TOKEN` | 自动生成 | 管理接口 Bearer 口令 |
| `LOG_DIR` | `/data/.zen` | 数据、日志、隧道状态 |
| `USQUE_LIVE_TUNNELS` | `4` | 活跃隧道数（1–4） |
| `USQUE_POOL_SIZE` | `3` | 备用预热池大小（0–6） |
| `USQUE_HTTP2` | `1` | `1`=HTTP/2 over TCP；`0`=QUIC/UDP |
| `KEEPALIVE_PEERS` | 空 | 要保活的对端 URL，逗号/分号/空格分隔；为空则关闭循环 |
| `KEEPALIVE_INTERVAL_SEC` | `900` | 每轮间隔秒数，必须小于 1800 |
| `KEEPALIVE_UA` | Chrome 157 UA | 自定义保活 UA |

`KEEPALIVE_PEERS` 也可以写成 `KEEPALIVE_URLS`。

## 端口

| 端口 | 用途 |
| --- | --- |
| `8080` / `$PORT` | 对外：`/healthz`、`/health`、`/status`、`/v1/*`、`/log` |
| `18081` / `$ZEN_PORT` | 内部 opencode2api，仅 `127.0.0.1` |
| `18080+` / `$WARP_PORT` | 内部 usque 隧道，仅 `127.0.0.1` |

只需映射 `8080`。

## 接口

- `GET /healthz`：存活探针，同时触发懒启动
- `GET /health`：网关健康、出口 IP、隧道池
- `GET /status`：节点状态（不触发启动）
- `/v1/*`：OpenAI 兼容数据面（SSE 直通）
- `GET /log?tail=200`：日志（含 `[keepalive]` 行）

## 构建

```bash
docker build -t php-usque-pool-keepalive .
```

推送 `main` / `v*` 时 Actions 自动构建推送：

- `ghcr.io/2061969365/php-usque-pool-keepalive:latest`
- `ghcr.io/2061969365/php-usque-pool-keepalive:2026.12.16.1-keepalive`
- `ghcr.io/2061969365/php-usque-pool-keepalive:sha-xxxxxxx`

## 注意

- 首次部署或两边都休眠后，需要浏览器打开一次任意节点；之后靠互相 curl 保温。
- 如果面板判定失效，退回 Chromium+Xvfb 或升级 Pro。
- 默认管理口令不要用，务必设置 `NODE_TOKEN`。
