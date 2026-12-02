# ProtoKit · 多端代理协议订阅转换工坊

基于 **Laravel 13 + MySQL + Tailwind CSS v4 + Alpine.js** 构建的独立全栈（前后端不分离）现代极简科技风代理协议转换工具。

## 核心功能

- **浏览器专属 UUID 持久化**：首次访问自动生成 UUID 并长期保存在 `localStorage` 与 Cookie 中，下次打开自动识别身份，支持跨设备手动同步 UUID。
- **多格式智能解析**：支持批量输入 `ip:port:user:pass`、`socks5://user:pass@ip:port#备注`、`user:pass@ip:port`、`ip:port`、`[ipv6]:port`、`socks://base64(...)` 以及 `http://` 代理。
- **多客户端订阅与二维码切换**：一次提交即可在 **Clash / Mihomo、Shadowrocket（小火箭）、V2Ray / v2rayNG、Sing-box、Surge、Quantumult X、通用明文 URI** 之间自由切换，支持：
  - HTTP 订阅直链与一键复制
  - HTTP 直接下载配置文件
  - 客户端一键导入二维码 / 通用 HTTP 订阅二维码切换与 PNG 保存
  - 单节点二维码弹窗（方便小火箭 / v2rayNG 单节点扫码）
- **右侧历史记录抽屉**：展示当前用户的历史记录（标题、操作时间、节点数、剩余有效期），支持搜索、点击回看历史输入与订阅码、手动软删除。
- **7 天保留与自动软删除**：每条记录默认保留 7 天，超期后通过定时任务（容器内内置每小时执行 `conversions:prune-expired`）以及访问时实时检查双重保障软删除，超期记录既不可见也无法再拉取订阅。

## Docker 部署（支持 PHP 8.4 / PHP 8.5 一键切换）

### 1. 配置 `.env` 连接你的 MySQL

```bash
cp .env.example .env
```

修改 `.env` 中的数据库连接与站点 URL：

```env
APP_URL=https://your-domain.com
DB_CONNECTION=mysql
DB_HOST=127.0.0.1          # 若 MySQL 跑在宿主机，可填 host.docker.internal
DB_PORT=3306
DB_DATABASE=proto_kit
DB_USERNAME=your_user
DB_PASSWORD=your_password

PHP_VERSION=8.4            # 切换为 8.5 即可使用 PHP 8.5 + Nginx 镜像
APP_PORT=8080
AUTO_MIGRATE=true          # 容器启动时自动执行 php artisan migrate --force
```

如未生成 `APP_KEY`，可先运行：

```bash
docker run --rm protokit:php8.4 php artisan key:generate --show
```

并将输出结果写入 `.env` 的 `APP_KEY=`。

### 2. 构建并启动（PHP 8.4 + Nginx）

```bash
docker compose up -d --build
```

### 3. 一键切换为 PHP 8.5 + Nginx

方式一：修改 `.env` 中 `PHP_VERSION=8.5`，然后执行：

```bash
docker compose up -d --build
```

方式二：直接命令行覆盖：

```bash
PHP_VERSION=8.5 docker compose up -d --build
```

### 4. 本地测试（如需同时拉起内置 MySQL）

```bash
docker compose --profile with-mysql up -d --build
```

## 手动运维命令

```bash
# 手动执行数据库迁移
docker exec protokit-app php artisan migrate --force

# 手动触发过期记录软删除
docker exec protokit-app php artisan conversions:prune-expired
```

## GitHub Actions 独立工作流（CI → Build → CD）

仓库已拆分为 3 个独立工作流（使用官方 `ubuntu-latest` Runner）：

1. **CI**（`.github/workflows/ci.yml`）：`push` / `pull_request` 到 `main` 时自动执行 `composer validate --strict`、`./vendor/bin/pint --test`、Node 26 `npm ci && npm run build` 与 `php artisan test`。
2. **Build**（`.github/workflows/build.yml`）：`CI` 在 `main` 通过后自动触发，也支持在 Actions 的 **Build** 页面直接点击 **Run workflow** 手动重新构建（可选 PHP `8.4` / `8.5`），仅推送单一最新镜像 `ghcr.io/bwq-tech/proto-kit:latest`。
3. **CD**（`.github/workflows/cd.yml`）：`Build` 完成后自动触发，也支持手动单独触发重部署。绑定 `main` Environment，通过 SSH 上传 `docker-compose.prod.yml` 与 `.env`，拉取 `ghcr.io/bwq-tech/proto-kit:latest` 强制重建容器并校验 `/up` 健康接口。

### Secrets（配置在 `main` Environment 或 Repository Secrets）

| 名称 | 说明 |
| :--- | :--- |
| `ENV_FILE` | 生产环境完整 `.env` 内容（后续可无缝替换为 Infisical 导出） |
| `DEPLOY_HOST` | 远程服务器 IP 或域名（支持 `host:port` 格式） |
| `DEPLOY_USERNAME` | SSH 登录用户名 |
| `DEPLOY_SSH_PRI_KEY` | SSH 私钥内容 |

### 可选 Variables（Repository / Environment Variables）

| 名称 | 默认值 | 说明 |
| :--- | :--- | :--- |
| `DEPLOY_PATH` | `/data/httpd/proto-kit` | 远程服务器部署目录 |
| `DEPLOY_PORT` | `22` | SSH 端口 |
| `PHP_VERSION` | `8.4` | 默认构建镜像的 PHP 版本（`8.4` 或 `8.5`） |
