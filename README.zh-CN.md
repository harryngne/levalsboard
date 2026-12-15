<div align="center">

<img src="brand/banner-1800x600.png" alt="LevalsBoard Banner" width="100%" />

# LevalsBoard

**新一代高性能 VPN 与代理商业管理系统**  
*基于 Laravel 12 · FrankenPHP (Octane) · MySQL 8.0+ · Redis & Horizon · 实时 WebSocket 构建*

<p align="center">
  <a href="https://github.com/harryngne/levalsboard"><img src="https://img.shields.io/badge/版本-v2.62.0-6366f1?style=for-the-badge" alt="版本" /></a>
  <img src="https://img.shields.io/badge/PHP-8.4%20FrankenPHP-777bb4?style=for-the-badge&logo=php&logoColor=white" alt="PHP 8.4 FrankenPHP" />
  <img src="https://img.shields.io/badge/默认数据库-MySQL%208.0%2B-4479a1?style=for-the-badge&logo=mysql&logoColor=white" alt="MySQL 默认" />
  <img src="https://img.shields.io/badge/异步队列-Redis%20%2B%20Horizon-dc382d?style=for-the-badge&logo=redis&logoColor=white" alt="Redis Horizon" />
  <a href="https://github.com/harryngne/levals-node-dist"><img src="https://img.shields.io/badge/推荐节点后端-Levals--Node%20(Rust)-f97316?style=for-the-badge&logo=rust&logoColor=white" alt="Levals-Node" /></a>
</p>

<p align="center">
  <a href="https://t.me/ezloveru"><img src="https://img.shields.io/badge/技术支持-@ezloveru-26A5E4?style=flat-square&logo=telegram&logoColor=white" alt="Telegram 支持" /></a>
  <a href="https://t.me/levalsboard"><img src="https://img.shields.io/badge/官方交流群-@levalsboard-26A5E4?style=flat-square&logo=telegram&logoColor=white" alt="Telegram 交流群" /></a>
  <img src="https://img.shields.io/badge/多语言-Ti%E1%BA%BFng%20Vi%E1%BB%87t%20%7C%20English%20%7C%20%E7%AE%80%E4%BD%93%E4%B8%AD%E6%96%87-10b981?style=flat-square" alt="多语言" />
  <img src="https://img.shields.io/badge/部署方式-Docker%20%7C%20宝塔%20aaPanel%20%7C%201Panel-0ea5e9?style=flat-square&logo=docker&logoColor=white" alt="部署方式" />
</p>

<p align="center">
  <b>🌐 语言切换：</b>&ensp;
  <a href="README.md">🇬🇧 English</a>&ensp;·&ensp;
  <a href="README.vi.md">🇻🇳 Tiếng Việt</a>&ensp;·&ensp;
  <a href="README.zh-CN.md"><b>🇨🇳 简体中文</b></a>
</p>

<p align="center">
  <a href="#-项目简介-introduction">项目简介</a> ·
  <a href="#-核心特性汇总-features">核心特性</a> ·
  <a href="#-节点后端推荐与-xboard-node-兼容性对照">节点后端对照</a> ·
  <a href="#-快速开始-quick-start">快速开始</a> ·
  <a href="#-部署指南默认-mysql">部署指南</a> ·
  <a href="#-无缝迁移指南xboard--v2board--levalsboard">数据迁移</a> ·
  <a href="#-运维文档-documentation">运维文档</a> ·
  <a href="#-技术支持与社区">支持与社区</a>
</p>

</div>

---

## 📖 项目简介 (Introduction)

**LevalsBoard** 是专为高并发、全球化多币种运营与极简运维打造的新一代商业级代理面板。

不同于传统每次请求都需重新初始化框架的 PHP-FPM 架构，LevalsBoard 原生运行在 **FrankenPHP (Laravel Octane)** 常驻内存引擎之上，并通过单一守护入口 (`vpn.php`) 统一编排 **Octane HTTP 服务 (`:8110`)**、**Laravel Horizon 异步队列**、**定时调度器 (`vpn:tick`)** 与 **毫秒级节点同步 WebSocket 服务 (`:8112`)**。

本仓库 (`harryngne/levalsboard`) 为**官方生产发行仓库 (Distribution Repository)**，由私有源码构建流水线自动编译、路由加密与混淆打包后推送。生产服务器无需安装 Node.js 或编译前端源码，即可一键完成部署与无感升级。

---

## 🖼️ 界面与架构预览 (Preview)

<div align="center">
  <img src="brand/og-1200x630.jpg" alt="LevalsBoard Preview" width="85%" />
</div>

```mermaid
flowchart LR
    subgraph Clients["🌍 全球访客与客户端"]
      U1["可视化落地页 & 客户端门户\n(自动识别 CNY / USD / VND)"]
      U2["Clash / Sing-box / Surge /\nShadowrocket / Quantumult X"]
    end

    subgraph Panel["⚡ LevalsBoard 核心 (单进程统一编排)"]
      OCT["FrankenPHP Octane (:8110)\n常驻内存工作池"]
      WS["WebSocket 推送 (:8112)\n秒级节点实时同步"]
      HZ["Laravel Horizon\nRedis 多队列并发"]
      DB[("MySQL 8.0+\n(默认主数据库)")]
      RD[("Redis 7+\n缓存 · 队列 · 限流")]
    end

    subgraph Nodes["🚀 边缘代理节点"]
      LN["🦀 Levals-Node-Dist (强烈推荐)\n纯 Rust 引擎 · 13 协议 · FullCone NAT"]
      XN["⚙️ Xboard-Node (兼容支持)\nGo · sing-box / xray"]
    end

    U1 -->|HTTPS| OCT
    U2 -->|拉取订阅| OCT
    OCT <--> DB
    OCT <--> RD
    HZ <--> RD
    HZ <--> DB
    WS <-->|"WSS /ws (< 1s)"| LN
    WS <-->|"WSS /ws (< 1s)"| XN
    OCT <-->|"UniProxy v1/v2 ETag"| LN
```

---

## 🧱 技术栈 (Tech Stack)

| 层级 | 采用技术 | 说明 |
| :--- | :--- | :--- |
| **运行时与 HTTP 引擎** | **PHP 8.4 + FrankenPHP (Laravel Octane)** | 常驻内存 Worker 池，无需外部 PHP-FPM，响应延迟极低 |
| **后端核心框架** | **Laravel 12** | 现代化分层架构 (`Controllers`, `Services`, `Jobs`, `Observers`, `Protocols`, `Plugins`) |
| **主数据库 (默认)** | **MySQL 8.0+ / MariaDB 10.11+** | 默认 `utf8mb4`，ACID 事务与钱包行级锁 (`FOR UPDATE`) *(测试环境可选 SQLite)* |
| **缓存与异步队列** | **Redis 7+ & Laravel Horizon** | 独立队列池：`traffic_fetch`、`stat`、`user_alive_sync`、`order_handle`、`send_email`、`send_telegram`、`node_sync` |
| **实时节点同步** | **Workerman WebSocket (`:8112`)** | `< 1 秒` 实时推送用户/节点/路由变更 + UniProxy v1/v2 ETag/304 轮询兜底 |
| **前端单页应用** | **Vue 3 + TypeScript + Tailwind CSS v4** | 预编译混淆生产包，原生支持 **简体中文 · English · Tiếng Việt** |
| **首选节点后端** | **[Levals-Node-Dist](https://github.com/harryngne/levals-node-dist)** | 纯 Rust 单文件原生引擎，无需外部内核，支持 13 种协议与真 FullCone NAT |
| **兼容节点后端** | **Xboard-Node** | 完整兼容 UniProxy v1/v2 与 WebSocket (`sing-box` / `xray`) |

---

## ✨ 核心特性汇总 (Features)

### 🚀 节点、协议与高级分流
- **全系现代协议支持**：`VLESS`（抗量子 REALITY `X25519MLKEM768`、XTLS Vision、TLS）、`Trojan`、`VMess AEAD`、`Shadowsocks`（经典 AEAD 与 SIP022 `2022-blake3`）、`Hysteria 2`（端口跳跃 + Salamander）、`TUIC v5`、`AnyTLS v1/v2`（动态填充 + UoT）、`NaïveProxy`、`Mieru v3`、`SOCKS5`、`HTTP`，支持 `TCP`、`WS`、`gRPC`、`HTTPUpgrade`、`XHTTP / SplitHTTP`（H2/H3）。
- **真 UDP FullCone NAT 与面板实时嗅探开关**：全协议 RFC 3489 FullCone NAT，且支持在**后台网页直接开启/关闭节点流量嗅探 (`on` / `route_only` / `off`)**。
- **精细化限速与集群级 Redis 限制**：固定带宽限速 + **滑动窗口突发流量动态限速 (`dynamic_speed`)**、单用户 TCP 连接数限制、单节点 IP 限制及跨节点 Redis 全局设备/IP/TCP 限制。
- **可视化出站、WARP 与负载均衡 (Balancer)**：后台直接配置 `WireGuard / Cloudflare WARP`、`SOCKS5`、`HTTP`、`VLESS`、`VMess`、`Trojan`、`Hysteria2`、`TUIC`、`AnyTLS` 出站与多出站**负载均衡组**（`least-ping`、`round-robin`、`failover`、`random`、`ip-hash`）及防泄露 DNS 路由。
- **审计规则与白名单最高优先级 (`allow`)**：支持域名、关键词、正则、CIDR 与 BT 拦截，白名单规则自动置顶放行。
- **整机托管 (`Machine`)、中转节点与 17 家 DDNS**：单条安装命令自动接管主机下所有绑定节点，支持中转节点继承与时段倍率。
- **多客户端自定义订阅模板**：内置并支持在线可视化编辑 **Clash Meta (Mihomo)**、**Sing-box**、**Surge**、**Stash**、**Surfboard**、**Shadowrocket**、**Quantumult X**、**Loon** 等订阅配置。

### 💳 全球多币种定价与支付生态
- **按国家/语言自动切换显示货币 (`v2.16.0`)**：
  - **中国访客**自动展示 **人民币 CNY (`¥`)**，**美国及海外访客**自动展示 **美元 USD (`$`)**，**越南访客**自动展示 **越南盾 VND (`₫`)**，页面顶部随时可手动切换 10 种主流货币。
  - **单套餐独立计价货币与区域固定定价 (`prices_fx`)**：管理员可为任意套餐单独指定货币（如 `USD` / `CNY` / `VND`），或按区域设置规整固定价格（如 `$4.99` / `¥29.90`），无汇率舍入误差。
- **12+ 自动支付网关**：EPay 易支付（支付宝 / 微信支付）、Stripe、Apple Pay / Google Pay、PayPal、Coinbase Commerce、NOWPayments、BTCPay、CoinPayments、JangoPay (USDT/USDC)、VietQR / payOS 及人工审核收款。
- **内置发卡数字商店与增长体系**：支持销售独立数字商品自动发货、多级邀请返佣（1–5 级）、批量优惠券与礼品卡、VIP 消费等级折扣、每日签到领流量及子账号体系。

### 🧩 可视化定制、插件与队列监控
- **零代码落地页与门户主题编辑器**：后台直接修改落地页文案、模块开关、配色主题与自定义 CSS。
- **Xboard 风格插件系统 (`plugins` & `plugins-core`)**：支持在线安装、启停、配置扩展插件与 Hook 钩子。
- **内置 Laravel 队列 / Horizon 实时监控台**：直接在后台查看待处理、已完成、失败任务及异常堆栈，一键重试或清空失败队列。

---

## 🦀 节点后端推荐与 Xboard-Node 兼容性对照

### 🥇 首选推荐：[Levals-Node-Dist](https://github.com/harryngne/levals-node-dist) *(强烈推荐)*

**[Levals-Node](https://github.com/harryngne/levals-node-dist)** 是纯 **Rust** 编写的高性能原生节点后端，无需外部 `xray` 或 `sing-box` 内核，内存占用极低，完整支持 LevalsBoard 的全部高级特性：

```bash
bash <(curl -fsSL https://raw.githubusercontent.com/harryngne/levals-node-dist/main/install.sh) \
  --server-type levals \
  --api-host https://dash.example.com \
  --api-key YOUR_PANEL_API_KEY \
  --node-id 1 \
  --node-type vless \
  --levals-key YOUR_NODE_LICENSE_KEY
```

### 🥈 备选兼容：[Xboard-Node](https://github.com/cedar2025/Xboard-Node)

LevalsBoard 完整实现 **UniProxy v1/v2 REST (含 ETag/304)** 与 **WebSocket (`/ws`)** 协议，可直接接入 **Xboard-Node**（请在面板节点编辑页选择与节点端一致的 `sing-box` 或 `xray` 内核）。

### 📊 详细对比：在 LevalsBoard 上使用 `Xboard-Node` 支持与不支持的功能

| LevalsBoard 面板功能 | 🦀 Levals-Node-Dist (Rust) | ⚙️ Xboard-Node (Go) | 使用 Xboard-Node 时的明确说明 |
| :--- | :---: | :---: | :--- |
| **UniProxy v1/v2 接口与 ETag 缓存** | ✅ 完整支持 | ✅ 完整支持 | 直接兼容 (`api_host`, `api_key`, `node_id`, `node_type`) |
| **WebSocket 秒级实时同步 (`/ws`)** | ✅ 完整支持 | ✅ 完整支持 | `< 1 秒` 推送用户与节点变更 |
| **VLESS / VMess / Trojan / SS (AEAD & 2022)** | ✅ 完整支持 | ✅ 完整支持 | 两者均正常支持 |
| **Hysteria 2 / TUIC v5 / AnyTLS** | ✅ 完整支持 | ⚠️ 依赖内核 | Xboard-Node 必须使用 `sing-box` 内核 |
| **NaïveProxy 与 Mieru v3 协议** | ✅ 完整支持 | ❌ **不支持** | Xboard-Node 未实现该协议 |
| **抗量子 REALITY (`X25519MLKEM768`) & XHTTP** | ✅ 原生统一 | ⚠️ 部分支持 | 取决于底层 `xray` / `sing-box` 版本 |
| **全协议 RFC 3489 真 UDP FullCone NAT** | ✅ 完整支持 | ❌ **受限 / 丢包** | Xboard-Node 的 `xray` 内核开启 TUN 会丢弃 UDP 包 |
| **固定单用户限速 (`speed_limit`)** | ✅ 完整支持 | ✅ 完整支持 | 两者均支持 |
| **动态突发流量限速 (`dynamic_speed`)** | ✅ 完整支持 | ❌ **不支持** | 滑动窗口动态限速仅限 Levals-Node |
| **单用户 TCP 连接数限制 (`user_tcp_limit`) & 节点 IP 限制** | ✅ 完整支持 | ❌ **不支持** | Xboard-Node 会忽略此配置 |
| **跨节点 Redis 全局 IP / TCP / 设备数限制** | ✅ 完整支持 | ❌ **不支持** | Xboard-Node 仅支持周期上报在线 IP |
| **网页后台实时开关流量嗅探 (`Sniffing`)** | ✅ 实时映射 | ❌ **不支持** | 后台嗅探开关仅作用于 Levals-Node |
| **基础审计拦截规则 (`block`)** | ✅ 完整支持 | ✅ 完整支持 | 两者均支持 |
| **审计白名单置顶放行 (`allow`) & 面板封禁 IP 同步** | ✅ 完整支持 | ❌ **不支持** | 需使用 Levals-Node |
| **出站负载均衡组 (`balancer`)** | ✅ 完整支持 | ❌ **不支持** | `least-ping` / `failover` / `ip-hash` 仅限 Levals-Node |
| **原生免脚本 WireGuard/WARP + TLS/Reality/WS 出站共存** | ✅ 零辅助脚本 | ⚠️ **内核割裂** | Xboard-Node 的 `sing-box` 已移除 WireGuard 出站；`xray` 出站不支持 TLS/Reality/WS 且需额外配置 `xbn-kcfg` 定时脚本 |
| **整机多节点托管 (`machine_id`) & 单进程多节点** | ✅ 完整支持 | ❌ **不支持** | Xboard-Node 每节点需独立配置实例 |
| **多 IP 源进源出 (`auto_out_ip`) & PROXY Protocol v1/v2** | ✅ 完整支持 | ❌ **不支持** | 仅限 Levals-Node |
| **`O(1)` 多用户检索 & 防主动探测延迟惩罚 (Tarpit)** | ✅ 完整支持 | ❌ **不支持** | 防密码爆破探测仅限 Levals-Node |

---

## ⚡ 快速开始 (Quick Start)

### 系统要求

**PHP：** 最低 8.2（Laravel 12），推荐 **8.4**（内置 FrankenPHP / Octane 为 8.4）。

| 数据库 | 版本 | 状态 | 说明 |
|--------|------|------|------|
| **MySQL** | 8.0+（最低 5.7） | ✅ 推荐 | 生产默认 `DB_CONNECTION=mysql` |
| **MariaDB** | 10.4+（推荐 11.x） | ✅ 完整支持 | 兼容 MySQL，设 `VPN_DB=mariadb`，复用相同 `DB_*` |
| **SQLite** | 3.35+ | ✅ 支持 | 开发 / 单节点小型部署 |
| **PostgreSQL** | 13+ | 🧪 实验性 | Eloquent/迁移可移植；旧版原生 SQL 层仅 MySQL/SQLite，需移植与测试 |
| **SQL Server** | 2019+ | 🧪 实验性 | 同上，另需 `MERGE` upsert 与 `sqlsrv` 驱动（ODBC 18） |

**PHP 扩展：** 核心 `pdo`、`mbstring`、`openssl`、`ctype`、`curl`、`json`、`tokenizer`、`xml`、`dom`、`fileinfo`；功能 `bcmath`、`gd`、`zip`、`sodium`；按库：MySQL/MariaDB→`pdo_mysql`，SQLite→`pdo_sqlite`，PostgreSQL→`pdo_pgsql`，SQL Server→`pdo_sqlsrv`；Redis→`redis`（或内置 `predis/predis`，无需扩展）。

**disable_functions（安全加固）：** 面板**无需**任何危险 shell 函数，可沿用 aaPanel 默认加固的 `disable_functions`。备份用纯 PDO（不依赖 `mysqldump`），节点同步仅返回文本（脚本由节点自行执行），FrankenPHP/Octane 不需要 `pcntl`/`posix`。建议**保持禁用**：`passthru, shell_exec, system, proc_open, popen, proc_get_status, proc_terminate, pcntl_exec, putenv, symlink, link, dl, chroot, chgrp, chown`。**唯一例外：** `exec` 仅用于对上传插件执行 `php -l`（已用 `@exec` 包裹）；若不使用自定义插件，`exec` 也保持禁用即可。

### Docker Compose 一键启动（默认集成 MySQL 8.0 + Redis 7）

```bash
git clone https://github.com/harryngne/levalsboard.git /opt/levalsboard
cd /opt/levalsboard
cp .env.docker.example .env
nano .env   # 修改 APP_URL、DB_PASSWORD、MYSQL_ROOT_PASSWORD、VPN_ADMIN_EMAIL
docker compose up -d
```

查看首次自动生成的管理员密码：

```bash
docker logs levalsboard-app | head -n 40
```

---

## 🚀 部署指南（默认 MySQL）

### 1️⃣ Docker Compose 部署（原生 Linux VPS）
1. 安装 Docker：`curl -fsSL https://get.docker.com | bash`
2. 克隆仓库至 `/opt/levalsboard`，复制 `.env.docker.example` 为 `.env` 并填写域名与数据库密码。
3. 执行 `docker compose up -d --build` 启动 `levalsboard-app`、`levalsboard-mysql`、`levalsboard-redis`。
4. 使用 [`deploy/nginx-vpn.conf`](deploy/nginx-vpn.conf) 配置宿主机 Nginx 反向代理与 HTTPS（`/` 转发至 `127.0.0.1:8110`，`/ws` 转发至 `127.0.0.1:8112`）。

### 2️⃣ 宝塔国际版 aaPanel 原生部署（FrankenPHP + MySQL + Redis + Supervisor）
1. 在 **aaPanel → App Store** 安装 **Nginx**、**MySQL 8.0**、**Redis 7** 与 **Supervisor**（无需安装 PHP-FPM）。
2. 在 **Databases** 创建 MySQL 数据库 `levalsboard`（`utf8mb4`）。
3. 使用 `root` 执行一键安装命令：
   ```bash
   curl -fsSL https://raw.githubusercontent.com/harryngne/levalsboard/main/deploy/install.sh | \
     URL=https://dash.yourdomain.com \
     DB_NAME=levalsboard DB_USER=levalsboard DB_PASS='YourStrongDbPassword' \
     VPN_ADMIN_EMAIL=admin@yourdomain.com bash
   ```
4. 在 **Website → Add site** 添加纯静态站点（PHP = `Static`，根目录 `/www/wwwroot/levalsboard/server/public`），申请 Let's Encrypt 证书后，将 [`deploy/nginx-vpn.conf`](deploy/nginx-vpn.conf) 粘贴至 `#SSL-END` 下方保存即可。

> **运行时 — 默认 php-fpm，Octane 为可选：** 安装器**默认以 php-fpm 模式运行**（需系统 **PHP 8.2+/8.4 及上述扩展，开启 OPcache**）——站点选择真实 PHP 版本（勿选 "Static"），使用 [`deploy/nginx-vpn-fpm.conf`](deploy/nginx-vpn-fpm.conf) 并修改 `fastcgi_pass`。若需更高性能，使用 **`OCTANE=1`** 重新安装，改用自带的 **FrankenPHP（Laravel Octane）**（无需系统 PHP；使用 [`deploy/nginx-vpn.conf`](deploy/nginx-vpn.conf) 反代至 `127.0.0.1:8110`）。模式记录在 `.env` 的 `VPN_HTTP`（`fpm` 或 `octane`）；两种模式下 WebSocket、计划任务与队列都作为独立进程由单一 `vpn.php` 监管。

### 3️⃣ 1Panel 面板部署
1. 将本仓库克隆至 `/opt/1panel/docker/compose/levalsboard`，复制 `.env.docker.example` 为 `.env` 并修改参数，通过 `docker compose up -d --build`（或在 **1Panel → 容器 → 编排** 导入）启动服务。
2. 在 **1Panel → 网站 → 创建网站 → 反向代理**，代理地址填写 `http://127.0.0.1:8110`，开启 HTTPS，并在 OpenResty 配置文件中加入 [`deploy/nginx-vpn.conf`](deploy/nginx-vpn.conf) 里的 `location = /ws` 块转发至 `http://127.0.0.1:8112`。

### 4️⃣ aaPanel + Docker 混合部署
1. 在 **aaPanel → Docker** 安装 Docker 环境，克隆仓库至 `/www/dk_project/dk_app/levalsboard`，配置 `.env` 后执行 `docker compose up -d --build`。
2. 在 **aaPanel → Website** 新建 `Static` 站点并开启 SSL，在配置文件 `#SSL-END` 下方粘贴 [`deploy/nginx-vpn.conf`](deploy/nginx-vpn.conf) 反向代理至 `127.0.0.1:8110` 与 `127.0.0.1:8112`。

---

## 🔄 无缝迁移指南（Xboard & V2Board → LevalsBoard）

内置 `php artisan vpn:migrate-panel` 迁移命令，全面支持 **Xboard**、**Xboard dev**、**V2Board 1.7.4**、**V2Board 1.7.3** 与 **V2Board dev**：
- **100% 保留用户订阅 `token`、`uuid` 与 `subscribe_path`**（老用户客户端无需重新导入订阅链接）。
- **100% 保留登录密码**（兼容 `bcrypt`、`md5`、`sha256`、`md5salt`、`sha256salt`，下次登录自动平滑升级为 `bcrypt`）。
- **自动转换新旧节点表与价格表**（自动识别 Xboard 合并表 `v2_server` / JSON `prices` 以及 V2Board 拆分表 `v2_server_*`）。

```bash
# 1. 预览迁移统计 (--dry-run)
docker exec -it levalsboard-app frankenphp php-cli artisan vpn:migrate-panel \
  --host=172.17.0.1 --port=3306 \
  --database=xboard_db --username=xboard_user --password='OldDbPassword' \
  --currency=CNY --dry-run

# 2. 正式执行迁移 (--force；若为 V2Board 1.7.3/1.7.4 可附带 --server-token='旧通讯密钥')
docker exec -it levalsboard-app frankenphp php-cli artisan vpn:migrate-panel \
  --host=172.17.0.1 --port=3306 \
  --database=xboard_db --username=xboard_user --password='OldDbPassword' \
  --currency=CNY --server-token='YOUR_OLD_SERVER_TOKEN' --force
```

---

## 📚 运维文档 (Documentation)

> 📘 详细指南（越南语）：[安装](guide/CAI-DAT.md) · [从 Xboard / V2Board 迁移](guide/CHUYEN-DOI.md) · [安全加固与审查](guide/BAO-MAT.md)

```bash
# aaPanel 原生环境强制更新
bash /root/levalsboard-repo/deploy/autodeploy.sh --force

# Docker / 1Panel 环境升级
cd /opt/levalsboard && git pull && docker compose up -d --build

# 备份数据库 & 查看 Horizon 状态
docker exec -it levalsboard-app frankenphp php-cli artisan backup:database
docker exec -it levalsboard-app frankenphp php-cli artisan horizon:status
```

---

## ⚠️ 重要说明 (Important Notes)

1. **预编译发行包说明**：前端静态资源已加密编译在 `server/public/assets/` 中，请勿直接手动修改该目录下的文件（升级时会自动覆盖）。所有落地页内容、配色与自定义样式请在 **管理后台 → 外观 (Appearance)** 或 `server/plugins/` 插件目录中配置。
2. **生产环境请保持 MySQL + Redis**：强烈建议生产环境保持默认的 **MySQL 8.0+ 与 Redis 7+**，以保障高并发订单行锁、Horizon 队列和 WebSocket 实时推送稳定运行。
3. **Cloudflare 与 NTP 时间同步**：接入 Cloudflare 时请保持开启 **IP Geolocation (`CF-IPCountry`)** 与 **WebSockets**；面板与所有节点务必开启 NTP 时间同步。

---

## 🛠️ 维护声明 (Maintenance Notice)

`harryngne/levalsboard` 由私有核心工程仓库通过自动化测试与构建流水线持续同步发布，每次更新均包含幂等数据库迁移与健康检查自动回滚保护。若发现安全漏洞，请勿公开提交 Issue，请直接通过下方 Telegram 联系维护人员。

---

## 💬 技术支持与社区

- 👤 **官方技术支持联系人**：**[@ezloveru](https://t.me/ezloveru)** (`https://t.me/ezloveru`)
- 👥 **Telegram 官方讨论群**：**[@levalsboard](https://t.me/levalsboard)** (`https://t.me/levalsboard`)
- 🦀 **推荐 Rust 节点后端仓库**：**[harryngne/levals-node-dist](https://github.com/harryngne/levals-node-dist)**

---

## 🤝 参与贡献 (Contributing)

欢迎提交 Issue 反馈问题、分享自定义插件 (`plugins/`)、客户端订阅模板（Clash Mihomo / Sing-box / Surge / Loon / Quantumult X）或改进部署脚本与多语言文档。

---

## ⚖️ 免责声明 (Disclaimer)

**LevalsBoard** 仅作为网络基础设施管理软件，供企业内网互联、远程运维、学术研究及合法个人隐私保护使用。使用者与运营者须自行遵守服务器所在地及用户所在地的法律法规，开发者不对任何违规使用行为承担任何责任。

---

## ⭐ Star History

<div align="center">
  <a href="https://star-history.com/#harryngne/levalsboard&Date">
    <picture>
      <source media="(prefers-color-scheme: dark)" srcset="https://api.star-history.com/svg?repos=harryngne/levalsboard&type=Date&theme=dark" />
      <source media="(prefers-color-scheme: light)" srcset="https://api.star-history.com/svg?repos=harryngne/levalsboard&type=Date" />
      <img alt="Star History Chart" src="https://api.star-history.com/svg?repos=harryngne/levalsboard&type=Date" width="85%" />
    </picture>
  </a>
</div>
