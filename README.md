# onenew

基于 [cedar2025/Xboard](https://github.com/cedar2025/Xboard) 的定制项目。保留原项目 MIT 许可证及版权声明；上游说明见 [README.upstream.md](README.upstream.md)。

- 管理端保留原版布局，合并落地链接解析，增加真实代理检测状态列，移除知识库、优惠券、礼品卡和工单菜单入口。
- 用户端沿用原 Luma 的 Vue 界面，统一使用本项目账号、套餐、订单、订阅和用量数据。
- 运行中的容器、服务和进程标签使用 onenew。数据库原表名、内部兼容协议及第三方版权信息保留。
- 管理端定制由独立源码和固定版本校验生成；Docker 使用固定上游镜像摘要叠加定制，不在构建时重新克隆移动分支。
- 用户管理的每日流量记录可点击，分别查看真实节点用量和已上报的域名元数据；不会补造历史明细。域名采集默认关闭，在详情页启用，需搭配本项目新增的节点采集扩展。
- 插件管理预装“订阅防共享”，可配置和启停；默认停用，启用后默认仅告警，可另选重置订阅或封禁。

完整部署、备份、节点与安全边界说明见 [部署说明](customizations/onenew/DEPLOY.md)。功能与验证边界见 [实施计划](customizations/onenew/PLAN.md)、[管理端说明](customizations/onenew/admin/README.md)、[检测后端说明](customizations/onenew/health/README.md)。

原 Luma 服务及数据库不会由本项目自动覆盖。先在独立目录/域名或 SSH 隧道验证，再安排切换；不应直接让两套面板操作同一个数据库。

## 面板快速部署（全新服务器）

环境要求：Debian + Docker + Docker Compose V2（建议 2 GiB+ 内存；公开源码不包含任何实际凭据或密钥）。

```bash
git clone https://github.com/chinahch/onenew.git /opt/onenew
cd /opt/onenew
cp compose.onenew.sample.yaml compose.yaml
umask 077
touch .env
mkdir -p data/database data/redis storage/logs storage/theme plugins
export ONENEW_REVISION="$(git rev-parse HEAD)"
docker compose build
```

修改管理员邮箱后执行一次初始化安装，并启动服务：

```bash
docker compose run --rm -T -e ADMIN_ACCOUNT='you@example.com' onenew php artisan onenew:install --no-interaction
docker compose up -d --wait
docker compose ps
```

- 默认仅监听 `127.0.0.1:7001`，可通过 `ssh -L 7001:127.0.0.1:7001 root@服务器IP` 临时访问，或配置 HTTPS 反向代理。
- 如需让节点从自建加速镜像下载安装包/二进制（而非默认地址），可在 `.env` 中配置：
  ```env
  ONENEW_RELEASE_BASE_URL=https://你的面板域名/dist
  ```
- 仅在临时需要公网直连 `7001` 时在 `.env` 添加 `ONENEW_BIND_IP=0.0.0.0` 并重建容器；生产环境建议始终走 HTTPS 反向代理。

## 反向代理配置（Nginx / OpenResty）

面板端口同时提供 HTTP 与 `/ws` WebSocket，反向代理必须保留协议升级头：

```nginx
location / {
    proxy_pass http://127.0.0.1:7001;
    proxy_http_version 1.1;
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "upgrade";
    proxy_read_timeout 75s;
}
```

> 若 `.env` 启用了 `ONENEW_RELEASE_BASE_URL=https://你的面板域名/dist`，请在反代中把 `/dist/` 单独映射到静态分发目录或 GitHub 回源镜像，避免落入上述 `location /`。

## 面板日常升级

- **Git 克隆部署目录（如 `/opt/onenew`）**：
  ```bash
  cd /opt/onenew
  sudo sh customizations/onenew/backup.sh
  git pull --ff-only
  export ONENEW_REVISION="$(git rev-parse HEAD)"
  docker compose up -d --build --wait
  ```
- **迁移归档恢复目录（无 `.git`，如 `/opt/onenew-xb-restored`）**：
  ```bash
  bash <(curl -fsSL https://get.timi.baby/panel/upgrade) --revision <40位提交SHA> --target /opt/onenew-xb-restored
  ```

## 换服务器迁移（带数据）

### 方式一：导出 `.onm` 迁移包 + 一键恢复（推荐）

1. 在旧面板 **系统设置 → 备份与恢复** 生成并下载加密 `.onm` 迁移包（保留账号、订阅、节点、落地、插件、主题及 `.env` 密钥）。
2. 将迁移包上传至新服务器 `/root/`；新服务器安装好 Docker 与 Docker Compose V2 后执行恢复（过程会交互提示输入迁移密码）：
   ```bash
   bash <(curl -fsSL 'https://get.timi.baby/panel/restore' || printf '\nexit 1\n') \
     --revision '<40位提交SHA>' \
     --package '/root/<迁移包文件名>.onm' \
     --target '/opt/onenew'
   ```
   > 如仓库为私有，需先在面板宿主机配置只读凭证 `/root/.config/onenew/github.token`（详情见 [私有分发说明](customizations/onenew/PRIVATE-DISTRIBUTION.md)）。若新机已部署官方 SQLite + 内置 Redis 的 Docker 面板，也可直接在面板 **系统设置 → 备份与恢复** 上传 `.onm` 覆盖恢复。

### 方式二：使用 `backup.sh` 快照整目录搬迁

1. 在旧机面板目录执行 `sudo sh customizations/onenew/backup.sh`，快照默认生成在 `/opt/onenew-backups`（包含 SQLite + WAL、Redis、`.env`、插件与主题）。
2. 将备份包传到新服务器空目录解压，核对源码与 `ONENEW_REVISION` 后执行 `docker compose build && docker compose up -d --wait`。

### 换机检查清单

- **宿主机配套**：除容器数据外，记得一并迁移 Nginx / OpenResty 反代配置、SSL 证书，以及（如有启用）`/dist/` 静态分发目录。
- **先验后切**：先通过 `ssh -L 7001:127.0.0.1:7001 root@新服务器IP` 或新机测试验证登录、订阅、节点状态，确认无误后再将面板域名 DNS 切至新服务器 IP。
- **节点无需重装**：沿用原面板域名切换 DNS 后，已有节点会自动重连新面板；清理旧机前建议保留旧实例一段时间以便随时回退。
