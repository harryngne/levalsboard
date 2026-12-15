<div align="center">

<img src="brand/banner-1800x600.png" alt="LevalsBoard Banner" width="100%" />

# LevalsBoard

**Next-Generation High-Performance VPN & Proxy Management Panel**  
*Built on Laravel 12 · FrankenPHP (Octane) · MySQL 8.0+ · Redis & Horizon · Real-Time WebSocket*

<p align="center">
  <a href="https://github.com/harryngne/levalsboard"><img src="https://img.shields.io/badge/version-v2.62.0-6366f1?style=for-the-badge" alt="Version" /></a>
  <img src="https://img.shields.io/badge/PHP-8.4%20FrankenPHP-777bb4?style=for-the-badge&logo=php&logoColor=white" alt="PHP 8.4 FrankenPHP" />
  <img src="https://img.shields.io/badge/Database-MySQL%208.0%2B-4479a1?style=for-the-badge&logo=mysql&logoColor=white" alt="MySQL Default" />
  <img src="https://img.shields.io/badge/Queue-Redis%20%2B%20Horizon-dc382d?style=for-the-badge&logo=redis&logoColor=white" alt="Redis Horizon" />
  <a href="https://github.com/harryngne/levals-node-dist"><img src="https://img.shields.io/badge/Node%20Engine-Levals--Node%20(Rust)-f97316?style=for-the-badge&logo=rust&logoColor=white" alt="Levals-Node" /></a>
</p>

<p align="center">
  <a href="https://t.me/ezloveru"><img src="https://img.shields.io/badge/Support-@ezloveru-26A5E4?style=flat-square&logo=telegram&logoColor=white" alt="Telegram Support" /></a>
  <a href="https://t.me/levalsboard"><img src="https://img.shields.io/badge/Community-@levalsboard-26A5E4?style=flat-square&logo=telegram&logoColor=white" alt="Telegram Group" /></a>
  <img src="https://img.shields.io/badge/i18n-Ti%E1%BA%BFng%20Vi%E1%BB%87t%20%7C%20English%20%7C%20%E7%AE%80%E4%BD%93%E4%B8%AD%E6%96%87-10b981?style=flat-square" alt="Languages" />
  <img src="https://img.shields.io/badge/Deploy-Docker%20%7C%20aaPanel%20%7C%201Panel-0ea5e9?style=flat-square&logo=docker&logoColor=white" alt="Deploy" />
</p>

<p align="center">
  <b>🌐 Language:</b>&ensp;
  <a href="README.md"><b>🇬🇧 English</b></a>&ensp;·&ensp;
  <a href="README.vi.md">🇻🇳 Tiếng Việt</a>&ensp;·&ensp;
  <a href="README.zh-CN.md">🇨🇳 简体中文</a>
</p>

<p align="center">
  <a href="#-introduction">Introduction</a> ·
  <a href="#-features">Features</a> ·
  <a href="#-node-backends--xboard-node-compatibility">Node Backends</a> ·
  <a href="#-quick-start">Quick Start</a> ·
  <a href="#-deployment-guides-mysql-default">Deployment</a> ·
  <a href="#-migration-guide-xboard--v2board--levalsboard">Migrate</a> ·
  <a href="#-documentation">Docs</a> ·
  <a href="#-support--community">Community</a>
</p>

</div>

---

## 📖 Introduction

**LevalsBoard** is a modern, commercial-grade VPN & Proxy Management Panel engineered for speed, operational simplicity, and global scale.

Unlike traditional PHP-FPM panels that bootstrap the entire framework on every request, LevalsBoard runs on **FrankenPHP (Laravel Octane)** — keeping workers warm in RAM while a **single unified supervisor process (`vpn.php`)** orchestrates HTTP APIs, **Laravel Horizon** Redis queues, scheduled jobs, and a **real-time WebSocket server (`< 1s` push)** for node synchronization.

This repository (`harryngne/levalsboard`) is the **official production distribution repository** containing pre-built, route-encrypted, stealth-compiled frontend bundles and ready-to-run backend packages synced from our private build pipeline — giving operators 1-command deployment without requiring Node.js or frontend build toolchains on production servers.

---

## 🖼️ Preview

<div align="center">
  <img src="brand/og-1200x630.jpg" alt="LevalsBoard Preview" width="85%" />
</div>

```mermaid
flowchart LR
    subgraph Clients["🌍 Global Visitors & Apps"]
      U1["Browser Portal & Visual Landing\n(Auto USD / CNY / VND)"]
      U2["Clash / Sing-box / Surge /\nShadowrocket / Quantumult X"]
    end

    subgraph Panel["⚡ LevalsBoard Core (Single Unified Daemon)"]
      OCT["FrankenPHP Octane (:8110)\nIn-Memory Workers"]
      WS["WebSocket Push (:8112)\nSub-Second Sync"]
      HZ["Laravel Horizon\nAsync Queue Pools"]
      DB[("MySQL 8.0+\n(Default Primary DB)")]
      RD[("Redis 7+\nCache · Queue · Rate Limit")]
    end

    subgraph Nodes["🚀 Edge Proxy Nodes"]
      LN["🦀 Levals-Node-Dist (Recommended)\nPure Rust · 13 Protocols · FullCone NAT"]
      XN["⚙️ Xboard-Node (Compatible)\nGo · sing-box / xray"]
    end

    U1 -->|HTTPS| OCT
    U2 -->|Subscription Pull| OCT
    OCT <--> DB
    OCT <--> RD
    HZ <--> RD
    HZ <--> DB
    WS <-->|"WSS /ws (< 1s)"| LN
    WS <-->|"WSS /ws (< 1s)"| XN
    OCT <-->|"UniProxy v1/v2 ETag"| LN
```

| Interface Surface | Highlights |
| :--- | :--- |
| **🎨 Visual Landing Page** | Live-editable hero, 3D interactive globe, feature cards, multi-currency pricing table, FAQ accordion, custom CSS & SEO JSON-LD. |
| **👤 Customer Portal SPA** | One-click app import (iOS/Android/macOS/Windows/Linux), QR scanner, GeoIP multi-currency checkout, wallet & VietQR/Stripe/Crypto/EPay top-up, VIP rewards, daily check-in, sub-accounts, Passkey & OAuth login. |
| **🛠️ Admin Console SPA** | Real-time node & WireGuard handshake telemetry, visual outbound & load-balancer builder, per-app subscription template editor, live Laravel Horizon / Queue job monitor, plugin manager, staff RBAC & AI assistant. |

---

## 🧱 Tech Stack

| Layer | Technology | Role |
| :--- | :--- | :--- |
| **Application Runtime** | **PHP 8.4 + FrankenPHP (Laravel Octane)** | Persistent in-memory worker pool; zero PHP-FPM overhead |
| **Backend Framework** | **Laravel 12** | Clean modular architecture (`Controllers`, `Services`, `Jobs`, `Observers`, `Protocols`, `Plugins`) |
| **Primary Database** | **MySQL 8.0+ / MariaDB 10.11+ (Default)** | High-concurrency ACID transactions, row-level wallet locking (`FOR UPDATE`), `utf8mb4` *(SQLite optional for testing)* |
| **Cache & Async Queues** | **Redis 7+ & Laravel Horizon** | Dedicated pools for `traffic_fetch`, `stat`, `user_alive_sync`, `order_handle`, `send_email`, `send_telegram`, `node_sync` |
| **Real-Time Node Sync** | **Workerman WebSocket (`:8112`)** | Instant `< 1s` push of user/node/route updates + ETag/304 UniProxy v1/v2 fallback |
| **Frontend SPA** | **Vue 3 + TypeScript + Tailwind CSS v4** | Pre-compiled, route-obfuscated, zero-build production assets (`VI` / `EN` / `ZH`) |
| **Node Engine (#1)** | **[Levals-Node-Dist](https://github.com/harryngne/levals-node-dist)** | Pure Rust single-binary engine — zero external core, 13 protocols, RFC 3489 FullCone NAT |
| **Node Engine (#2)** | **Xboard-Node** | Compatible UniProxy v1/v2 + WebSocket agent (`sing-box` / `xray`) |

---

## ✨ Features

### 🚀 Node, Protocol & Traffic Engineering
- **11+ Protocols & Modern Transports**: `VLESS` (REALITY Post-Quantum `X25519MLKEM768`, XTLS Vision, TLS), `Trojan`, `VMess AEAD`, `Shadowsocks` (Classic AEAD & SIP022 `2022-blake3`), `Hysteria 2` (Port Hopping + Salamander), `TUIC v5`, `AnyTLS v1/v2` (Dynamic Padding + UoT), `NaïveProxy` (HTTP/2 TLS), `Mieru v3`, `SOCKS5`, and `HTTP` over `TCP`, `WS`, `gRPC`, `HTTPUpgrade`, and `XHTTP / SplitHTTP` (H2/H3).
- **True UDP FullCone NAT & Sniffing Control**: RFC 3489 FullCone NAT across all protocols and a **live Web UI toggle for Traffic Sniffing** (`on` / `route_only` / `off` globally or per node).
- **Granular Rate, Connection & Cluster Limits**: Fixed Mbps speed limit + **sliding-window Dynamic Speed Throttling**, per-user TCP connection limit, per-node IP limit, and cluster-wide Redis IP/TCP/Device enforcement.
- **Visual Outbound, WARP & Load Balancer**: Configure `WireGuard / Cloudflare WARP`, `SOCKS5`, `HTTP`, `VLESS`, `VMess`, `Trojan`, `Shadowsocks`, `Hysteria2`, `TUIC`, `AnyTLS`, and multi-outbound **Load Balancers** (`least-ping`, `round-robin`, `failover`, `random`, `ip-hash`) directly in the Admin UI, plus anti-leak per-node DNS routing.
- **Audit Rules & Whitelist Priority**: Block domains/keywords/regex/CIDRs or route specific traffic via designated outbounds, with highest-priority `allow` whitelist bypass.
- **Machine Mode, Transit Nodes & 17 DDNS Providers**: Bind multiple nodes to a single VPS (`machine_id`), configure relay/transit nodes (`parent_id`), time-window traffic multipliers (`rate_time_ranges`), and auto-update DNS across 17 providers (Cloudflare, DNSPod, Aliyun, Route53, Gcore, Hetzner, DigitalOcean, Porkbun, Namecheap, etc.).
- **Smart Client Subscription Engine**: Native format generators & editable templates for **Clash Meta (Mihomo)**, **Sing-box**, **Surge** *(including Meta Verified `DIRECT`-first profile)*, **Stash**, **Surfboard**, **Shadowrocket**, **Quantumult X**, **Loon**, and **SIP008**, with `?types=` & `?filter=` URL parameters.

### 💳 Global Multi-Currency Commerce & Growth
- **Automatic GeoIP & Language Multi-Currency (`v2.16.0`)**:
  - Visitors from the **US / International** automatically see **USD (`$`)**, visitors from **China** see **CNY (`¥`)**, and visitors from **Vietnam** see **VND (`₫`)** — with an instant manual currency switcher (`VND`, `USD`, `CNY`, `EUR`, `GBP`, `JPY`, `KRW`, `SGD`, `THB`, `IDR`).
  - **Per-Plan Currency & Fixed Regional Overrides (`prices_fx`)**: Set a plan's native currency in `USD` / `CNY` / `VND`, or define clean fixed regional prices (e.g. `100,000 ₫` in Vietnam, `$4.99` in the US, `¥29.90` in China) with zero rounding drift and exact VietQR domestic bank reconciliation.
- **12+ Automated Payment Gateways**: VietQR (SePay, Casso, Pay2S), payOS, Stripe, Apple Pay / Google Pay, PayPal, EPay (Alipay / WeChat Pay), Coinbase Commerce, NOWPayments, BTCPay Server, CoinPayments, JangoPay (USDT/USDC), plus manual bank/wallet review.
- **Built-in Digital Shop**: Sell standalone digital goods, accounts, or activation keys with automated stock delivery alongside VPN plans.
- **Retention & Affiliate Suite**: Multi-tier referral commissions (`level 1–5`), batch coupon & gift-card generators, VIP spend tiers with automatic discounts, daily traffic check-in rewards, and parent/sub-account balance sharing.

### 🧩 Visual Customization, Plugins & Operations
- **No-Code Appearance & Landing Builder**: Customize Landing Page copy, sections, colors, custom CSS, and Client Portal themes directly from **Admin → Appearance** without touching source files.
- **Xboard-Compatible Plugin Architecture**: Install, configure, enable/disable plugins via `plugins/` & `plugins-core/` with action/filter hooks (`plugin_action`, `plugin_filter`).
- **Live Laravel Queue & Horizon Inspector**: Monitor pending, reserved, completed, and failed jobs (`retry`, `flush`, `test job`, queue filtering) directly inside the Admin UI — just like Xboard.
- **Security & Authentication**: Passkey (`WebAuthn`), TOTP 2FA + recovery codes, OAuth (`Google`, `Apple`, `Telegram`, `GitHub`, `Discord`, `GitLab`), encrypted-at-rest API/payment secrets, Turnstile/reCAPTCHA, and full trilingual UI (**Tiếng Việt · English · 简体中文**).

---

## 🦀 Node Backends & Xboard-Node Compatibility

### 🥇 1st Recommendation: [Levals-Node-Dist](https://github.com/harryngne/levals-node-dist) *(Strongly Recommended)*

**[Levals-Node](https://github.com/harryngne/levals-node-dist)** is our purpose-built **pure Rust** proxy node engine. It requires **no external `xray` or `sing-box` binary**, consumes a fraction of RAM/CPU, and unlocks 100% of LevalsBoard's advanced networking, security, and routing capabilities.

```bash
bash <(curl -fsSL https://raw.githubusercontent.com/harryngne/levals-node-dist/main/install.sh) \
  --server-type levals \
  --api-host https://dash.example.com \
  --api-key YOUR_PANEL_API_KEY \
  --node-id 1 \
  --node-type vless \
  --levals-key YOUR_NODE_LICENSE_KEY
```

### 🥈 2nd Option: [Xboard-Node](https://github.com/cedar2025/Xboard-Node) *(Compatible)*

LevalsBoard implements full **UniProxy v1/v2 REST (with ETag/304)** and **WebSocket (`/ws`)** compatibility, so you can connect standard **Xboard-Node** instances seamlessly (select `sing-box` or `xray` kernel on the node form in LevalsBoard to match your installed Xboard-Node kernel).

### 📊 Feature Matrix: `Levals-Node-Dist` vs `Xboard-Node` on LevalsBoard

> [!IMPORTANT]
> Review the table below carefully before choosing `Xboard-Node`. Features marked ❌ are hardware/engine capabilities specific to `Levals-Node-Dist` and **will not take effect** on `Xboard-Node`.

| Capability on LevalsBoard | 🦀 Levals-Node-Dist (Rust) | ⚙️ Xboard-Node (Go) | Notes when using Xboard-Node |
| :--- | :---: | :---: | :--- |
| **UniProxy v1/v2 API & ETag Caching** | ✅ Full | ✅ Full | Drop-in compatible (`api_host`, `api_key`, `node_id`, `node_type`) |
| **Real-Time WebSocket Push (`/ws`)** | ✅ Full | ✅ Full | Sub-second config & user list push |
| **VLESS / VMess / Trojan / SS (AEAD & 2022)** | ✅ Full | ✅ Full | Supported on both |
| **Hysteria 2 / TUIC v5 / AnyTLS** | ✅ Full | ⚠️ Kernel-dependent | Requires `--kernel singbox` on Xboard-Node |
| **NaïveProxy (HTTP/2 TLS) & Mieru v3** | ✅ Full | ❌ **Not Supported** | Xboard-Node does not implement `naive` or `mieru` |
| **Post-Quantum REALITY (`X25519MLKEM768`) & XHTTP (H2/H3)** | ✅ Unified | ⚠️ Partial | Depends on underlying `xray` / `sing-box` build version |
| **True RFC 3489 UDP FullCone NAT (All Protocols + UoT)** | ✅ Full | ❌ **Limited / Drops** | Xboard-Node's `xray` kernel TUN drops UDP; no unified UoT FullCone |
| **Fixed Per-User Speed Limit (`speed_limit`)** | ✅ Full | ✅ Full | Enforced per user |
| **Dynamic Burst Speed Throttling (`dynamic_speed`)** | ✅ Full | ❌ **Not Supported** | Sliding-window MB/time auto-throttle is exclusive to Levals-Node |
| **Per-User TCP Limit (`user_tcp_limit`) & Node IP Limit** | ✅ Full | ❌ **Not Supported** | Ignored by Xboard-Node |
| **Global Cluster-Wide Redis IP / TCP / Device Limits** | ✅ Full | ❌ **Not Supported** | Xboard-Node only reports periodic `alive` IPs |
| **Web UI Traffic Sniffing Toggle (`on` / `route_only` / `off`)** | ✅ Live UI Sync | ❌ **Not Supported** | Manual sniffing state from Web UI only maps to Levals-Node |
| **Audit Block Rules (`domain`, `keyword`, `regex`, CIDR)** | ✅ Full | ✅ Full | Supported on both |
| **Audit Whitelist Bypass (`allow`) & Panel IP Blocklist** | ✅ Full | ❌ **Not Supported** | `allow` priority rules & `px_ip_block` sync require Levals-Node |
| **Outbound Load Balancer (`least-ping`, `failover`, `ip-hash`…)** | ✅ Full | ❌ **Not Supported** | `balancer` outbound groups require `native` Levals-Node |
| **Native Kernel WireGuard / WARP + TLS/WS Outbounds Together** | ✅ Zero-Script | ⚠️ **Split / Broken** | Xboard-Node `sing-box` dropped `wireguard` outbound; `xray` drops TLS/Reality/WS on outbounds & needs extra `xbn-kcfg` cron |
| **Machine Mode (`machine_id`) & Single-Process Multi-Node** | ✅ Full | ❌ **Not Supported** | Xboard-Node requires separate instance/config per node |
| **Multi-IP (`auto_out_ip`, `send_through`) & PROXY Protocol v1/v2** | ✅ Full | ❌ **Not Supported** | Inbound-IP → Outbound-IP matching & real IP header require Levals-Node |
| **`O(1)` AEAD Multi-User Lookup & Anti-Probing Tarpit** | ✅ Full | ❌ **Not Supported** | Protects SS AEAD / SS2022 / VMess against active password probing |

---

## ⚡ Quick Start

### Minimum Requirements
- **OS**: Ubuntu 22.04 / 24.04 LTS, Debian 12+, Rocky / AlmaLinux 9+ (`x86_64` or `aarch64`)
- **Hardware**: 2 vCPU · 2 GB RAM minimum (4 GB+ recommended for MySQL 8.0 + Redis + Horizon)
- **PHP**: 8.2 minimum (Laravel 12) — **8.4 recommended** (bundled FrankenPHP / Octane runtime is 8.4)
- **Cache / Queue**: **Redis 7+** *(strongly recommended for Laravel Horizon)* — or the bundled `predis/predis` (pure PHP, no extension)

### Database Support

| Database | Version | Status | Notes |
|----------|---------|--------|-------|
| **MySQL** | 8.0+ (5.7 min) | ✅ Recommended | Production default. `DB_CONNECTION=mysql` |
| **MariaDB** | 10.4+ (11.x recommended) | ✅ Fully supported | MySQL-compatible — set `VPN_DB=mariadb`, reuse the same `DB_*` env |
| **SQLite** | 3.35+ | ✅ Supported | Dev / small single-node installs |
| **PostgreSQL** | 13+ | 🧪 Experimental | Eloquent & migrations portable; the legacy raw-SQL layer is MySQL/SQLite-only — needs porting + testing before production |
| **SQL Server** | 2019+ | 🧪 Experimental | As PostgreSQL, plus `MERGE`-based upsert and the `sqlsrv` driver (Microsoft ODBC Driver 18) |

### PHP Extensions

| Scope | Extensions |
|-------|-----------|
| **Required (core)** | `pdo` · `mbstring` · `openssl` · `ctype` · `curl` · `json` · `tokenizer` · `xml` · `dom` · `fileinfo` · `filter` · `hash` · `session` · `pcre` |
| **App features** | `bcmath` · `gd` · `zip` · `sodium` |
| **MySQL / MariaDB** | `pdo_mysql` |
| **SQLite** | `pdo_sqlite` · `sqlite3` |
| **PostgreSQL** | `pdo_pgsql` · `pgsql` |
| **SQL Server** | `pdo_sqlsrv` · `sqlsrv` (+ Microsoft ODBC Driver 18) |
| **Redis (optional)** | `redis` (phpredis) — *or* use the bundled `predis/predis` (no extension needed) |

> **MySQL / MariaDB / SQLite** are production-ready today. **PostgreSQL / SQL Server** connections exist in `config/database.php` and work for the Eloquent layer, but the procedural panel layer is not yet fully ported — treat them as experimental.

### Disabled PHP functions (hardening)

The panel needs **no** dangerous shell functions — it runs fine with aaPanel's default hardened `disable_functions`. Backups use pure PDO (no `mysqldump` binary), node sync only serves text (nodes run the scripts themselves), and FrankenPHP/Octane needs no `pcntl`/`posix`. Keep these **disabled**:

```
passthru, shell_exec, system, proc_open, popen, proc_get_status, proc_terminate,
pcntl_exec, putenv, symlink, link, dl, chroot, chgrp, chown
```

**Only exception:** `exec` is used solely to run `php -l` on uploaded plugin code (wrapped in `@exec`). If you don't upload custom plugins, keep `exec` disabled too; allow `exec` only if you want plugin-lint validation.

### Fastest Launch (Docker Compose — MySQL + Redis Included)

```bash
git clone https://github.com/harryngne/levalsboard.git /opt/levalsboard
cd /opt/levalsboard
cp .env.docker.example .env
nano .env   # Set APP_URL, DB_PASSWORD, MYSQL_ROOT_PASSWORD, VPN_ADMIN_EMAIL
docker compose up -d
```

Check initial administrator password (if `VPN_ADMIN_PASSWORD` was left blank):

```bash
docker logs levalsboard-app | head -n 40
```

---

## 🚀 Deployment Guides (MySQL Default)

### 1️⃣ Docker Compose (Standalone Linux VPS)

1. **Install Docker & Compose plugin** (if not installed):
   ```bash
   curl -fsSL https://get.docker.com | bash
   ```
2. **Clone & configure `.env`**:
   ```bash
   git clone https://github.com/harryngne/levalsboard.git /opt/levalsboard
   cd /opt/levalsboard
   cp .env.docker.example .env
   ```
   Edit `.env` (`APP_URL=https://dash.yourdomain.com`, strong `DB_PASSWORD` & `MYSQL_ROOT_PASSWORD`, `VPN_ADMIN_EMAIL=admin@yourdomain.com`).
3. **Start the stack (MySQL 8.0 + Redis 7 + FrankenPHP Octane + Horizon + WebSocket)**:
   ```bash
   docker compose up -d --build
   ```
4. **Configure Nginx + HTTPS** on the host using [`deploy/nginx-vpn.conf`](deploy/nginx-vpn.conf) (proxies `/` → `127.0.0.1:8110` and `/ws` → `127.0.0.1:8112`).

---

### 2️⃣ aaPanel (Native FrankenPHP + MySQL + Redis + Supervisor)

1. **Install Services in aaPanel**:
   - Open **aaPanel → App Store** and install:
     - **Nginx** (1.24+)
     - **MySQL 8.0** (or MariaDB 10.11+)
     - **Redis 7**
     - **Supervisor** (Process Manager)
     - **PHP 8.2+ (8.4 recommended)** + the required extensions — the default install runs on **php-fpm**.
   - *(Prefer a zero-dependency runtime? Re-run the installer with `OCTANE=1` to bundle self-contained FrankenPHP 8.4 — then no system PHP/php-fpm is needed.)*
2. **Create MySQL Database**:
   - Go to **aaPanel → Databases → Add Database**:
     - Database Name: `levalsboard` (`utf8mb4`)
     - Username: `levalsboard`
     - Password: `YourStrongDbPassword`
3. **Run One-Line Installer via SSH (`root`)**:
   ```bash
   curl -fsSL https://raw.githubusercontent.com/harryngne/levalsboard/main/deploy/install.sh | \
     URL=https://dash.yourdomain.com \
     DB_NAME=levalsboard \
     DB_USER=levalsboard \
     DB_PASS='YourStrongDbPassword' \
     VPN_ADMIN_EMAIL=admin@yourdomain.com \
     bash
   ```
   *The installer verifies MySQL, auto-detects Redis to enable **Laravel Horizon**, runs migrations, creates the admin user, registers `levalsboard` in Supervisor, and configures zero-downtime auto-update.*
4. **Add Website & SSL in aaPanel**:
   - **Website → Add site**: Domain `dash.yourdomain.com`, **PHP Version = 8.4** (default php-fpm mode) — or **Static** if you installed with `OCTANE=1` — Root = `/www/wwwroot/levalsboard/server/public`.
   - **SSL → Let's Encrypt**: Apply & enable **Force HTTPS**.
   - **Conf**: Paste [`deploy/nginx-vpn-fpm.conf`](deploy/nginx-vpn-fpm.conf) (default php-fpm mode — fix its `fastcgi_pass`) **or** [`deploy/nginx-vpn.conf`](deploy/nginx-vpn.conf) (if installed with `OCTANE=1`) inside `server { ... }` right below `#SSL-END`, then **Save**.

> **Runtime — php-fpm by default, Octane optional:** the installer runs in **php-fpm mode by default** (needs system **PHP 8.2+/8.4 + the extensions above, OPcache on**) — set the site to a real PHP version (not "Static"), use [`deploy/nginx-vpn-fpm.conf`](deploy/nginx-vpn-fpm.conf) and fix its `fastcgi_pass`. For higher performance, re-run the installer with **`OCTANE=1`** to bundle self-contained **FrankenPHP (Laravel Octane)** instead (no system PHP needed; uses [`deploy/nginx-vpn.conf`](deploy/nginx-vpn.conf) proxying to `127.0.0.1:8110`). The mode is recorded as `VPN_HTTP` in `.env` (`fpm` or `octane`); either way the WebSocket, scheduler and queue run as separate processes under one `vpn.php` supervisor.

---

### 3️⃣ 1Panel (Docker Compose + OpenResty Reverse Proxy)

1. **Deploy Stack in 1Panel**:
   - SSH into your server (or open **1Panel → Terminal**):
     ```bash
     git clone https://github.com/harryngne/levalsboard.git /opt/1panel/docker/compose/levalsboard
     cd /opt/1panel/docker/compose/levalsboard
     cp .env.docker.example .env
     ```
   - Edit `.env` (`APP_URL`, `DB_PASSWORD`, `MYSQL_ROOT_PASSWORD`, `VPN_ADMIN_EMAIL`), or import `/opt/1panel/docker/compose/levalsboard/docker-compose.yml` under **1Panel → Containers → Compose → Create Compose**.
   - Start the Compose project (`docker compose up -d`). Verify `levalsboard-app`, `levalsboard-mysql`, and `levalsboard-redis` are `Healthy / Running`.
2. **Create Reverse Proxy Website in 1Panel**:
   - Go to **1Panel → Websites → Create Website → Reverse Proxy**:
     - Primary Domain: `dash.yourdomain.com`
     - Proxy Address: `http://127.0.0.1:8110`
   - Issue **ACME / Let's Encrypt SSL** under the site's **HTTPS** tab.
   - Open **Configuration → Source Config (OpenResty)** and add the `/ws` WebSocket block from [`deploy/nginx-vpn.conf`](deploy/nginx-vpn.conf) (`location = /ws { proxy_pass http://127.0.0.1:8112; ... }`) above `location /` so real-time node WebSocket sync works seamlessly.

---

### 4️⃣ aaPanel + Docker (Containerized MySQL + Redis + App behind aaPanel Nginx)

1. **Enable Docker in aaPanel**:
   - Open **aaPanel → Docker** (install Docker & Docker Compose when prompted).
2. **Launch LevalsBoard Compose Stack**:
   ```bash
   git clone https://github.com/harryngne/levalsboard.git /www/dk_project/dk_app/levalsboard
   cd /www/dk_project/dk_app/levalsboard
   cp .env.docker.example .env
   nano .env   # Configure APP_URL, DB_PASSWORD, MYSQL_ROOT_PASSWORD, VPN_ADMIN_EMAIL
   docker compose up -d --build
   ```
   *(You can also manage the stack visually in **aaPanel → Docker → Compose**).*
3. **Configure aaPanel Nginx Site + SSL**:
   - Go to **aaPanel → Website → Add site** → Domain `dash.yourdomain.com`, PHP = **Static**.
   - Issue **Let's Encrypt SSL** and enable **Force HTTPS**.
   - Open **Site → Conf**, remove default `.js/.css` static location rules that conflict with reverse proxying, and paste [`deploy/nginx-vpn.conf`](deploy/nginx-vpn.conf) right below `#SSL-END`. Save & reload Nginx.

---

## 🔄 Migration Guide (Xboard & V2Board → LevalsBoard)

LevalsBoard includes a built-in, transactional migration engine (`php artisan vpn:migrate-panel`) supporting **all major V2Board & Xboard branches**:

| Source Panel | Version / Branch | Node Schema | Plan Pricing Schema | Status |
| :--- | :--- | :--- | :--- | :---: |
| **Xboard** | Stable releases | Unified `v2_server` or split `v2_server_*` | `month_price`… or JSON `prices` | ✅ Full |
| **Xboard dev** | Latest `dev` / `main` | Unified `v2_server` (`protocol_settings`) | JSON `prices` (`monthly`, `yearly`…) | ✅ Full |
| **V2Board** | **1.7.4** | Split (`vmess`, `trojan`, `ss`, `vless`, `hysteria`) | Legacy `*_price` columns (cents) | ✅ Full |
| **V2Board** | **1.7.3** | Split (`vmess`, `trojan`, `shadowsocks`) | Legacy `*_price` columns (cents) | ✅ Full |
| **V2Board dev** | `dev` / custom forks | Split + `tuic` / `anytls` | Legacy `*_price` columns (cents) | ✅ Full |

### ✨ Zero-Friction Guarantees During Migration
1. **100% Subscription Link Preservation**: Every user's `token`, `uuid`, and `subscribe_path` are preserved — **existing users DO NOT need to re-import their Clash / Shadowrocket / Sing-box subscription URLs**.
2. **100% Password Preservation**: Supports `bcrypt` as well as legacy `md5`, `sha256`, `md5salt`, and `sha256salt` hashes (`pass_algo` / `pass_salt`), transparently upgrading hashes to `bcrypt` upon the user's next login.
3. **100% Node Communication Key Preservation**: Automatically imports `server_token` (`v2_settings`) or accepts `--server-token=...` (for V2Board `config/v2board.php`) so existing nodes stay connected.
4. **Automatic Currency Scaling**: V2Board/Xboard store balances and prices in `× 100` minor units. When `--currency=VND` (0 decimals), the migrator automatically applies `--money-scale=0.01`; when `--currency=USD` or `CNY` (2 decimals), it keeps `--money-scale=1` (`1:1` cents/fen).

### Step 1 — Preview Migration (`--dry-run`)

**On aaPanel (Native Install):**
```bash
bash /root/levalsboard-repo/deploy/migrate-panel.sh \
  --host=127.0.0.1 \
  --port=3306 \
  --database=v2board_or_xboard_db \
  --username=v2board_user \
  --password='OldDbPassword' \
  --currency=VND \
  --dry-run
```

**On Docker Compose / 1Panel / aaPanel + Docker:**
```bash
docker exec -it levalsboard-app frankenphp php-cli artisan vpn:migrate-panel \
  --host=172.17.0.1 \
  --port=3306 \
  --database=v2board_or_xboard_db \
  --username=v2board_user \
  --password='OldDbPassword' \
  --currency=USD \
  --dry-run
```
*(If your old Xboard used SQLite, mount the `.sqlite` file into `./data/storage/old.sqlite` and pass `--sqlite=/app/server/storage/old.sqlite` instead of `--database`).*

### Step 2 — Execute Full Migration (`--force`)

> [!TIP]
> Migrating from **V2Board 1.7.3 / 1.7.4** where `server_token` lives in `config/v2board.php` instead of the database? Pass `--server-token='YOUR_OLD_SERVER_TOKEN'` so existing nodes reconnect automatically!

```bash
# Native aaPanel:
bash /root/levalsboard-repo/deploy/migrate-panel.sh \
  --host=127.0.0.1 --port=3306 \
  --database=v2board_or_xboard_db --username=v2board_user --password='OldDbPassword' \
  --currency=VND \
  --server-token='YOUR_OLD_SERVER_TOKEN_IF_V2BOARD' \
  --force

# Docker / 1Panel / aaPanel+Docker:
docker exec -it levalsboard-app frankenphp php-cli artisan vpn:migrate-panel \
  --host=172.17.0.1 --port=3306 \
  --database=v2board_or_xboard_db --username=v2board_user --password='OldDbPassword' \
  --currency=USD \
  --server-token='YOUR_OLD_SERVER_TOKEN_IF_V2BOARD' \
  --force
```

---

## 📚 Documentation

> 📘 Step-by-step guides (Vietnamese): [Install](guide/CAI-DAT.md) · [Migrate from Xboard / V2Board](guide/CHUYEN-DOI.md) · [Security hardening & review](guide/BAO-MAT.md)

### Key `.env` Variables

| Variable | Default | Description |
| :--- | :--- | :--- |
| `APP_URL` | `https://dash.example.com` | Public HTTPS URL of your Client Portal |
| `VPN_DB` | `mysql` | Primary database driver (`mysql` default · `sqlite` optional) |
| `DB_HOST` / `DB_PORT` | `127.0.0.1` / `3306` | MySQL server address (`mysql` inside Docker Compose) |
| `DB_DATABASE` / `DB_USERNAME` / `DB_PASSWORD` | `levalsboard` | MySQL database credentials (`utf8mb4`) |
| `QUEUE_CONNECTION` / `CACHE_STORE` | `redis` | Enables **Laravel Horizon** & high-speed Redis caching |
| `VPN_PORT` | `8110` | Internal FrankenPHP Octane HTTP port |
| `VPN_WS_PORT` | `8112` | Internal Workerman WebSocket port for real-time node push |
| `VPN_WORKERS` | `4` | Number of persistent Octane worker processes |
| `VPN_ADMIN_PATH` | `admin` | Initial admin console URL path (changeable in Admin UI) |

### Useful CLI & Maintenance Commands

```bash
# Force update (Native aaPanel install)
bash /root/levalsboard-repo/deploy/autodeploy.sh --force

# Upgrade Docker Compose / 1Panel / aaPanel+Docker
cd /opt/levalsboard && git pull && docker compose up -d --build

# Create a database backup
docker exec -it levalsboard-app frankenphp php-cli artisan backup:database

# Check Laravel Horizon status
docker exec -it levalsboard-app frankenphp php-cli artisan horizon:status

# Manage plugins & inspect hooks
docker exec -it levalsboard-app frankenphp php-cli artisan plugin:manage list
docker exec -it levalsboard-app frankenphp php-cli artisan hook:list
```

---

## ⚠️ Important Notes

1. **Pre-Built Distribution Architecture**: `levalsboard` distributes pre-compiled, stealth-optimized frontend assets in `server/public/assets/`. **Do not edit files inside `server/public/assets/` manually**, as updates replace them. Use **Admin → Appearance** (Landing Builder, Portal Theme, Custom CSS) or the **Plugin System** (`server/plugins/`) for customizations that survive updates.
2. **MySQL + Redis Recommended for Production**: Always run **MySQL 8.0+** (`utf8mb4`) + **Redis 7+** in production so wallet locks (`FOR UPDATE`), Horizon worker pools, and WebSocket heartbeats operate at peak reliability.
3. **Cloudflare & GeoIP Multi-Currency**: If using Cloudflare CDN, keep **IP Geolocation (`CF-IPCountry`)** enabled (on by default in Cloudflare) and enable **WebSockets** in Cloudflare Network settings so `/ws` and automatic `USD` / `CNY` / `VND` currency detection work seamlessly.
4. **System Clock Synchronization (NTP)**: Ensure `chrony` or `systemd-timesyncd` is active on both the panel server and all nodes (critical for `VLESS REALITY`, `VMess AEAD`, `TOTP 2FA`, and payment webhook signatures).

---

## 🛠️ Maintenance Notice

- **Active Release Channel**: `harryngne/levalsboard` is actively maintained and receives automated production builds directly from the upstream `levals-vpn` engineering repository after passing TypeScript typechecks, Vite bundle verification, and database migration tests.
- **Zero-Breakage Schema Upgrades**: Every release ships idempotent forward database migrations (`php artisan migrate --force`) executed automatically by `entrypoint.sh` (Docker) and `autodeploy.sh` (aaPanel).
- **Security Reports**: Do not open public GitHub issues for sensitive security vulnerabilities — contact support directly via Telegram below.

---

## 💬 Support & Community

Need help with installation, panel migration, custom payment gateways, or **Levals-Node** licensing? Reach out anytime:

- 👤 **Direct Support / Contact**: **[@ezloveru](https://t.me/ezloveru)** (`https://t.me/ezloveru`)
- 👥 **Official Discussion Group**: **[@levalsboard](https://t.me/levalsboard)** (`https://t.me/levalsboard`)
- 🦀 **Recommended Node Backend**: **[harryngne/levals-node-dist](https://github.com/harryngne/levals-node-dist)**

---

## 🤝 Contributing

We welcome community contributions to the LevalsBoard ecosystem!
1. **Bug Reports & Feature Requests**: Open an issue with your LevalsBoard version (`cat server/VERSION`), deployment method (Docker / aaPanel / 1Panel), and relevant logs (`storage/logs/`).
2. **Plugins & Subscription Templates**: Share custom payment/notification plugins (`plugins/`) or client templates (Clash Mihomo, Sing-box, Surge, Loon, Quantumult X) via Pull Requests or in [@levalsboard](https://t.me/levalsboard).
3. **Deployment Improvements & Docs**: PRs improving `Dockerfile`, `docker-compose.yml`, `deploy/` scripts, or multilingual documentation (`EN` / `VI` / `ZH`) are always appreciated.

---

## ⚖️ Disclaimer

**LevalsBoard** is network infrastructure management software designed strictly for **lawful purposes**, including corporate intranet access, remote DevOps administration, academic research, and personal privacy protection.

Users and operators are solely responsible for complying with all applicable local, national, and international laws and regulations in the jurisdictions where their servers and clients operate. The authors and maintainers assume **no liability** for any misuse, unlawful deployment, or damages arising from the use of this software.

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
