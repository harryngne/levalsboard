<div align="center">

<img src="brand/banner-1800x600.png" alt="LevalsBoard Banner" width="100%" />

# LevalsBoard

**Hệ Thống Quản Trị VPN & Proxy Hiệu Năng Cao Thế Hệ Mới**  
*Vận hành trên Laravel 12 · FrankenPHP (Octane) · MySQL 8.0+ · Redis & Horizon · WebSocket Thời Gian Thực*

<p align="center">
  <a href="https://github.com/harryngne/levalsboard"><img src="https://img.shields.io/badge/phi%C3%AAn%20b%E1%BA%A3n-v2.62.0-6366f1?style=for-the-badge" alt="Phiên bản" /></a>
  <img src="https://img.shields.io/badge/PHP-8.4%20FrankenPHP-777bb4?style=for-the-badge&logo=php&logoColor=white" alt="PHP 8.4 FrankenPHP" />
  <img src="https://img.shields.io/badge/CSDL%20M%E1%BA%B7c%20%C4%90%E1%BB%8Bnh-MySQL%208.0%2B-4479a1?style=for-the-badge&logo=mysql&logoColor=white" alt="MySQL Mặc định" />
  <img src="https://img.shields.io/badge/H%C3%A0ng%20%C4%90%E1%BB%A3i-Redis%20%2B%20Horizon-dc382d?style=for-the-badge&logo=redis&logoColor=white" alt="Redis Horizon" />
  <a href="https://github.com/harryngne/levals-node-dist"><img src="https://img.shields.io/badge/Node%20Engine-Levals--Node%20(Rust)-f97316?style=for-the-badge&logo=rust&logoColor=white" alt="Levals-Node" /></a>
</p>

<p align="center">
  <a href="https://t.me/ezloveru"><img src="https://img.shields.io/badge/H%E1%BB%97%20tr%E1%BB%A3-@ezloveru-26A5E4?style=flat-square&logo=telegram&logoColor=white" alt="Người hỗ trợ" /></a>
  <a href="https://t.me/levalsboard"><img src="https://img.shields.io/badge/Nh%C3%B3m%20th%E1%BA%A3o%20lu%E1%BA%ADn-@levalsboard-26A5E4?style=flat-square&logo=telegram&logoColor=white" alt="Nhóm thảo luận" /></a>
  <img src="https://img.shields.io/badge/%C4%90a%20ng%C3%B4n%20ng%E1%BB%AF-Ti%E1%BA%BFng%20Vi%E1%BB%87t%20%7C%20English%20%7C%20%E7%AE%80%E4%BD%93%E4%B8%AD%E6%96%87-10b981?style=flat-square" alt="Đa ngôn ngữ" />
  <img src="https://img.shields.io/badge/Tri%E1%BB%83n%20khai-Docker%20%7C%20aaPanel%20%7C%201Panel-0ea5e9?style=flat-square&logo=docker&logoColor=white" alt="Triển khai" />
</p>

<p align="center">
  <b>🌐 Ngôn ngữ:</b>&ensp;
  <a href="README.md">🇬🇧 English</a>&ensp;·&ensp;
  <a href="README.vi.md"><b>🇻🇳 Tiếng Việt</b></a>&ensp;·&ensp;
  <a href="README.zh-CN.md">🇨🇳 简体中文</a>
</p>

<p align="center">
  <a href="#-giới-thiệu-introduction">Giới thiệu</a> ·
  <a href="#-tổng-hợp-tính-năng-features">Tính năng</a> ·
  <a href="#-backend-node--so-sánh-xboard-node">Backend Node</a> ·
  <a href="#-cài-đặt-nhanh-quick-start">Quick Start</a> ·
  <a href="#-hướng-dẫn-deploy-mặc-định-mysql">Hướng dẫn Deploy</a> ·
  <a href="#-chuyển-đổi-từ-xboard--v2board-sang-levalsboard">Migrate</a> ·
  <a href="#-tài-liệu-vận-hành-documentation">Tài liệu</a> ·
  <a href="#-hỗ-trợ--cộng-đồng">Hỗ trợ</a>
</p>

</div>

---

## 📖 Giới thiệu (Introduction)

**LevalsBoard** là nền tảng quản trị dịch vụ VPN & Proxy thương mại thế hệ mới, được thiết kế tối ưu cho tốc độ phản hồi cực nhanh, khả năng chịu tải lớn và bán hàng toàn cầu đa tiền tệ.

Khác với các panel PHP-FPM truyền thống phải khởi tạo lại framework ở từng request, LevalsBoard chạy trực tiếp trên **FrankenPHP (Laravel Octane)** — giữ worker thường trực trong RAM, đồng thời gom toàn bộ hệ thống (**HTTP Octane `:8110`**, **Laravel Horizon**, **Bộ lập lịch định kỳ `vpn:tick`**, và **Máy chủ WebSocket `:8112` đồng bộ node `< 1 giây`**) vào **một tiến trình quản lý duy nhất (`vpn.php`)**.

Kho lưu trữ này (`harryngne/levalsboard`) là **kho phân phối bản cài đặt chính thức (Distribution Repository)**: toàn bộ giao diện SPA đã được biên dịch sẵn, mã hoá bảng định tuyến và tối ưu chống dịch ngược từ kho mã nguồn phát triển riêng tư — giúp bạn cài đặt ngay chỉ bằng một lệnh mà không cần cài Node.js hay tự build giao diện trên VPS.

---

## 🖼️ Giao diện & Kiến trúc (Preview)

<div align="center">
  <img src="brand/og-1200x630.jpg" alt="LevalsBoard Preview" width="85%" />
</div>

```mermaid
flowchart LR
    subgraph Clients["🌍 Khách hàng & Ứng dụng"]
      U1["Trang Landing & Cổng khách SPA\n(Tự nhận VND / USD / CNY)"]
      U2["Clash / Sing-box / Surge /\nShadowrocket / Quantumult X"]
    end

    subgraph Panel["⚡ Lõi LevalsBoard (1 Tiến trình Hợp nhất)"]
      OCT["FrankenPHP Octane (:8110)\nWorker giữ sẵn trong RAM"]
      WS["WebSocket Push (:8112)\nĐồng bộ tức thì < 1s"]
      HZ["Laravel Horizon\nHàng đợi đa luồng"]
      DB[("MySQL 8.0+\n(CSDL Mặc định)")]
      RD[("Redis 7+\nCache · Queue · Giới hạn")]
    end

    subgraph Nodes["🚀 Máy chủ Node Proxy"]
      LN["🦀 Levals-Node-Dist (Khuyên dùng)\nRust Thuần · 13 Giao thức · FullCone NAT"]
      XN["⚙️ Xboard-Node (Tương thích)\nGo · sing-box / xray"]
    end

    U1 -->|HTTPS| OCT
    U2 -->|Tải link sub| OCT
    OCT <--> DB
    OCT <--> RD
    HZ <--> RD
    HZ <--> DB
    WS <-->|"WSS /ws (< 1s)"| LN
    WS <-->|"WSS /ws (< 1s)"| XN
    OCT <-->|"UniProxy v1/v2 ETag"| LN
```

| Phân khu | Điểm nổi bật |
| :--- | :--- |
| **🎨 Trang giới thiệu (Landing Builder)** | Chỉnh sửa trực quan tiêu đề Hero, quả cầu mạng 3D, khối tính năng, bảng giá đa tiền tệ, câu hỏi thường gặp (FAQ), CSS riêng và SEO JSON-LD ngay trong Admin. |
| **👤 Cổng khách hàng (Client Portal)** | Nhập cấu hình 1 chạm cho mọi nền tảng, quét QR, tự đổi giá `USD` / `CNY` / `VND` theo quốc gia, nạp ví VietQR / Thẻ quốc tế / Crypto / Alipay-WeChat, hạng thành viên VIP, điểm danh nhận GB, tài khoản con, Passkey & OAuth. |
| **🛠️ Trang quản trị (Admin Console)** | Giám sát node & bắt tay WireGuard thời gian thực, cấu hình Outbound / WARP / Cân bằng tải (Balancer), trình sửa mẫu cấu hình theo từng App, giám sát trực tiếp Laravel Job / Horizon, quản lý Plugin, phân quyền nhân viên & Trợ lý AI. |

---

## 🧱 Công nghệ sử dụng (Tech Stack)

| Tầng | Công nghệ | Vai trò |
| :--- | :--- | :--- |
| **Runtime & Web Application** | **PHP 8.4 + FrankenPHP (Laravel Octane)** | Xử lý HTTP tốc độ cao trong bộ nhớ RAM, không cần cài PHP-FPM rời |
| **Backend Framework** | **Laravel 12** | Kiến trúc phân tách sạch (`Controllers`, `Services`, `Jobs`, `Observers`, `Protocols`, `Plugins`) |
| **Cơ sở dữ liệu (Mặc định)** | **MySQL 8.0+ / MariaDB 10.11+** | Chuẩn `utf8mb4`, giao dịch ACID, khoá dòng chống trùng số dư (`FOR UPDATE`) *(có hỗ trợ SQLite khi test)* |
| **Bộ nhớ đệm & Hàng đợi** | **Redis 7+ & Laravel Horizon** | Xử lý nền theo nhóm riêng: `traffic_fetch`, `stat`, `user_alive_sync`, `order_handle`, `send_email`, `send_telegram`, `node_sync` |
| **Đồng bộ Node Thời gian thực** | **Workerman WebSocket (`:8112`)** | Đẩy người dùng, cấu hình, khoá tài khoản xuống node trong `< 1 giây` + dự phòng REST ETag/304 |
| **Giao diện Frontend** | **Vue 3 + TypeScript + Tailwind CSS v4** | Bản build đóng gói sẵn, mã hoá route, hỗ trợ đầy đủ **Tiếng Việt · English · 简体中文** |
| **Node Backend (#1 Khuyên dùng)** | **[Levals-Node-Dist](https://github.com/harryngne/levals-node-dist)** | Engine Rust thuần 1 file duy nhất — không phụ thuộc lõi ngoài, 13 giao thức, UDP FullCone NAT |
| **Node Backend (#2 Tương thích)** | **Xboard-Node** | Tương thích chuẩn UniProxy v1/v2 & WebSocket (`sing-box` / `xray`) |

---

## ✨ Tổng hợp tính năng (Features)

### 🚀 Hệ thống Node, Giao thức & Định tuyến
- **Đầy đủ 11+ giao thức hiện đại**: `VLESS` (REALITY hậu lượng tử `X25519MLKEM768`, XTLS Vision, TLS), `Trojan`, `VMess AEAD`, `Shadowsocks` (AEAD cổ điển & SIP022 `2022-blake3`), `Hysteria 2` (nhảy cổng + Salamander), `TUIC v5`, `AnyTLS v1/v2` (`padding_scheme` động + UoT), `NaïveProxy` (HTTP/2 TLS), `Mieru v3`, `SOCKS5`, `HTTP` trên nền `TCP`, `WS`, `gRPC`, `HTTPUpgrade`, `XHTTP / SplitHTTP` (HTTP/2 & HTTP/3).
- **UDP FullCone NAT & Bật/Tắt Sniffing từ Web**: Hỗ trợ RFC 3489 FullCone NAT cho game/gọi thoại và công tắc **bật/tắt Sniffing (`on` / `route_only` / `off`) trực tiếp trên giao diện quản trị**.
- **Giới hạn đa tầng (Cục bộ & Toàn cầu qua Redis)**: Giới hạn tốc độ cố định + **giới hạn tốc độ động theo lưu lượng tức thời (`dynamic_speed`)**, giới hạn kết nối TCP mỗi người dùng, giới hạn IP và giới hạn thiết bị toàn cụm qua Redis.
- **Outbound, Cloudflare WARP & Cân bằng tải (Balancer)**: Quản lý trực tiếp đường ra `WireGuard / WARP`, `SOCKS5`, `HTTP`, `VLESS`, `VMess`, `Trojan`, `Shadowsocks`, `Hysteria2`, `TUIC`, `AnyTLS` và nhóm cân bằng tải (`least-ping`, `round-robin`, `failover`, `random`, `ip-hash`), kèm định tuyến DNS chống rò rỉ.
- **Quy tắc Kiểm toán & Danh sách trắng (`Whitelist`)**: Chặn tên miền, từ khoá, biểu thức chính quy (`regexp:`), dải CIDR, BitTorrent hoặc đẩy sang outbound riêng; hỗ trợ quy tắc `allow` ưu tiên cao nhất.
- **Chế độ Máy chủ (`Machine`), Node Trung chuyển (`Transit`) & 17 dịch vụ DDNS**: Một lệnh cài tự động chạy mọi node gắn với VPS, hỗ trợ node relay chuyển tiếp và tự cập nhật IP động trên 17 nhà cung cấp DNS.
- **Mẫu cấu hình thông minh theo từng App**: Sinh cấu hình chuẩn và cho phép sửa mẫu trực tiếp cho **Clash Meta (Mihomo)**, **Sing-box**, **Surge** *(gồm cả mẫu Meta Verified ưu tiên `DIRECT` đầu dòng)*, **Stash**, **Surfboard**, **Shadowrocket**, **Quantumult X**, **Loon**, **SIP008**.

### 💳 Thương mại Đa tiền tệ & Cổng thanh toán Toàn cầu
- **Tự động chuyển đổi giá theo Quốc gia / Ngôn ngữ (`v2.16.0`)**:
  - Khách từ **Mỹ / quốc tế** tự động thấy giá **USD (`$`)**, khách từ **Trung Quốc** tự thấy **CNY (`¥`)**, khách từ **Việt Nam** thấy **VND (`₫`)** — kèm nút chọn lại đơn vị tiền tệ tức thì trên thanh đầu trang.
  - **Đặt Currency riêng cho từng gói & Giá đẹp cố định theo khu vực (`prices_fx`)**: Admin chỉnh được đơn vị tiền gốc của từng gói (`USD`, `CNY`, `VND`…) và đặt mức giá cố định cho từng thị trường (ví dụ gói `100.000 ₫` đặt cố định `$4.99` cho khách Mỹ, `¥29.90` cho khách Trung Quốc) không bị lệch số lẻ; riêng mã VietQR ngân hàng nội địa luôn giữ chuẩn số tiền `VND` để đối soát tự động 100%.
- **12+ Cổng thanh toán tự động**: VietQR (SePay, Casso, Pay2S), payOS, Stripe, Apple Pay / Google Pay, PayPal, EPay (Alipay / WeChat Pay), Coinbase Commerce, NOWPayments, BTCPay Server, CoinPayments, JangoPay (USDT/USDC) và chuyển khoản duyệt tay.
- **Cửa hàng sản phẩm số (Digital Shop)**: Bán kèm tài khoản, key phần mềm, dịch vụ số giao kho tự động 24/7.
- **Hệ sinh thái giữ chân khách & Tiếp thị liên kết**: Hoa hồng giới thiệu nhiều tầng (1–5 tầng), tạo mã giảm giá & thẻ quà tặng hàng loạt, cấp bậc thành viên VIP chiết khấu tự động, điểm danh nhận dung lượng mỗi ngày, chia sẻ gói qua tài khoản con.

### 🧩 Tuỳ biến Giao diện, Plugin & Vận hành
- **Chỉnh sửa Giao diện không cần sửa code**: Tuỳ biến toàn bộ chữ, bố cục trang Landing, màu sắc thương hiệu, giao diện Cổng khách và CSS riêng ngay trong mục **Giao diện (Appearance)**.
- **Hệ thống Plugin chuẩn Xboard (`plugins` & `plugins-core`)**: Cài đặt, bật/tắt, cấu hình plugin mở rộng cổng thanh toán, thông báo, tác vụ qua cơ chế Hook (`plugin_action`, `plugin_filter`).
- **Giám sát Laravel Job / Horizon trực tiếp trong Admin**: Xem hàng đợi chờ xử lý, việc vừa hoàn tất, chi tiết lỗi stacktrace, chạy lại (`retry`) hoặc xoá (`flush`) job lỗi ngay trên giao diện quản trị như Xboard.
- **Bảo mật, Đăng nhập hiện đại & Đa ngôn ngữ**: Hỗ trợ Passkey (`WebAuthn`), xác minh 2 bước TOTP + mã khôi phục, OAuth (`Google`, `Apple`, `Telegram`, `GitHub`, `Discord`, `GitLab`), mã hoá mọi khoá API/thanh toán ở tầng lưu trữ, phân quyền nhân viên RBAC, Trợ lý AI và giao diện đầy đủ **Tiếng Việt · English · 简体中文**.

---

## 🦀 Backend Node & So sánh Xboard-Node

### 🥇 Khuyên dùng số 1: [Levals-Node-Dist](https://github.com/harryngne/levals-node-dist) *(Khuyến nghị tối đa)*

**[Levals-Node](https://github.com/harryngne/levals-node-dist)** là backend node viết hoàn toàn bằng **Rust thuần**, không cần cài `xray` hay `sing-box` bên dưới, cực nhẹ RAM/CPU và mở khoá **100% tính năng nâng cao** của LevalsBoard.

```bash
bash <(curl -fsSL https://raw.githubusercontent.com/harryngne/levals-node-dist/main/install.sh) \
  --server-type levals \
  --api-host https://dash.example.com \
  --api-key YOUR_PANEL_API_KEY \
  --node-id 1 \
  --node-type vless \
  --levals-key YOUR_NODE_LICENSE_KEY
```

### 🥈 Lựa chọn thứ 2: [Xboard-Node](https://github.com/cedar2025/Xboard-Node) *(Tương thích)*

LevalsBoard tương thích hoàn toàn chuẩn **UniProxy v1/v2 REST (có ETag/304)** và **WebSocket (`/ws`)**, nên bạn vẫn có thể dùng **Xboard-Node** (nhớ chọn đúng nhân `sing-box` hoặc `xray` trong form sửa node trên web để khớp với nhân đã cài trên VPS node).

### 📊 Bảng đối chiếu chi tiết: Hỗ trợ & KHÔNG hỗ trợ khi dùng `Xboard-Node` với LevalsBoard

> [!IMPORTANT]
> Hãy xem kỹ bảng dưới đây nếu bạn dự định dùng `Xboard-Node`. Các tính năng đánh dấu ❌ là công nghệ xử lý tầng mạng riêng của `Levals-Node-Dist` nên **sẽ không có tác dụng** trên `Xboard-Node`.

| Tính năng trên LevalsBoard | 🦀 Levals-Node-Dist (Rust) | ⚙️ Xboard-Node (Go) | Ghi chú rõ ràng khi dùng Xboard-Node |
| :--- | :---: | :---: | :--- |
| **Giao tiếp UniProxy v1/v2 & ETag 304** | ✅ Đầy đủ | ✅ Đầy đủ | Tương thích trực tiếp (`api_host`, `api_key`, `node_id`, `node_type`) |
| **Đồng bộ tức thì qua WebSocket (`/ws`)** | ✅ Đầy đủ | ✅ Đầy đủ | Nhận cấu hình & danh sách khách mới trong `< 1 giây` |
| **VLESS / VMess / Trojan / Shadowsocks (AEAD & 2022)** | ✅ Đầy đủ | ✅ Đầy đủ | Hoạt động bình thường trên cả hai |
| **Hysteria 2 / TUIC v5 / AnyTLS** | ✅ Đầy đủ | ⚠️ Phụ thuộc nhân | Bắt buộc phải cài nhân `sing-box` trên Xboard-Node |
| **Giao thức `NaïveProxy` & `Mieru v3`** | ✅ Đầy đủ | ❌ **Không hỗ trợ** | Xboard-Node không có hai giao thức này |
| **REALITY hậu lượng tử (`X25519MLKEM768`) & XHTTP (H2/H3)** | ✅ Đồng nhất | ⚠️ Một phần | Phụ thuộc phiên bản nhân `xray` / `sing-box` bên dưới |
| **UDP FullCone NAT chuẩn RFC 3489 cho mọi giao thức** | ✅ Đầy đủ | ❌ **Hạn chế / Rơi gói** | Nhân `xray` bật TUN trên Xboard-Node làm rơi gói UDP; không có UoT FullCone đồng nhất |
| **Giới hạn tốc độ cố định mỗi khách (`speed_limit`)** | ✅ Đầy đủ | ✅ Đầy đủ | Hoạt động trên cả hai |
| **Giới hạn tốc độ động (`dynamic_speed`)** | ✅ Đầy đủ | ❌ **Không hỗ trợ** | Tự bóp băng thông khi xả lưu lượng lớn chỉ có trên Levals-Node |
| **Giới hạn kết nối TCP (`user_tcp_limit`) & IP mỗi node** | ✅ Đầy đủ | ❌ **Không hỗ trợ** | Xboard-Node bỏ qua thông số này |
| **Giới hạn IP / TCP / Thiết bị toàn cầu thời gian thực (Redis)** | ✅ Đầy đủ | ❌ **Không hỗ trợ** | Xboard-Node chỉ báo danh sách IP định kỳ về panel |
| **Bật / Tắt Sniffing trực tiếp từ giao diện Web** | ✅ Ánh xạ trực tiếp | ❌ **Không hỗ trợ** | Công tắc Sniffing trên web chỉ điều khiển Levals-Node |
| **Quy tắc chặn cơ bản (`block` tên miền, từ khoá, regex)** | ✅ Đầy đủ | ✅ Đầy đủ | Hoạt động trên cả hai |
| **Quy tắc Danh sách trắng (`allow`) & Chặn IP từ Panel** | ✅ Đầy đủ | ❌ **Không hỗ trợ** | Ưu tiên Whitelist & đồng bộ `px_ip_block` yêu cầu Levals-Node |
| **Nhóm Cân bằng tải Outbound (`balancer`)** | ✅ Đầy đủ | ❌ **Không hỗ trợ** | `least-ping`, `failover`, `ip-hash`… yêu cầu Levals-Node |
| **Dựng WireGuard / WARP tự động + Outbound TLS/Reality/WS** | ✅ Không cần script phụ | ⚠️ **Bị chia cắt** | `sing-box` của Xboard-Node đã xoá outbound WireGuard; còn `xray` không truyền TLS/Reality/WS cho outbound & cần cài thêm cron `xbn-kcfg` |
| **Chế độ Máy chủ (`machine_id`) & Đa node trong 1 tiến trình** | ✅ Đầy đủ | ❌ **Không hỗ trợ** | Xboard-Node phải cài cấu hình rời cho từng node |
| **Tự chọn IP ra trên máy nhiều IP (`auto_out_ip`) & PROXY Protocol** | ✅ Đầy đủ | ❌ **Không hỗ trợ** | Vào IP nào ra đúng IP đó & lấy IP thật của khách chỉ có trên Levals-Node |
| **Tra cứu AEAD `O(1)` & Chống dò mật khẩu sai (Tarpit)** | ✅ Đầy đủ | ❌ **Không hỗ trợ** | Tối ưu CPU đông khách & chống active probing trên SS/VMess |

---

## ⚡ Cài đặt nhanh (Quick Start)

### Yêu cầu hệ thống
- **Hệ điều hành**: Ubuntu 22.04 / 24.04 LTS, Debian 12+, Rocky / AlmaLinux 9+ (`x86_64` hoặc `aarch64`)
- **Cấu hình tối thiểu**: 2 vCPU · 2 GB RAM (khuyến nghị 4 GB RAM trở lên cho MySQL 8.0 + Redis + Horizon)
- **PHP**: tối thiểu 8.2 (Laravel 12) — **khuyến nghị 8.4** (runtime FrankenPHP / Octane đi kèm là 8.4)
- **Hàng đợi & Cache**: **Redis 7+** *(khuyến nghị bật để chạy Laravel Horizon)* — hoặc `predis/predis` thuần PHP đã kèm sẵn (không cần extension)

### Cơ sở dữ liệu hỗ trợ

| CSDL | Phiên bản | Trạng thái | Ghi chú |
|------|-----------|-----------|---------|
| **MySQL** | 8.0+ (tối thiểu 5.7) | ✅ Khuyến nghị | Mặc định production. `DB_CONNECTION=mysql` |
| **MariaDB** | 10.4+ (nên 11.x) | ✅ Hỗ trợ đầy đủ | Tương thích MySQL — đặt `VPN_DB=mariadb`, dùng chung `DB_*` |
| **SQLite** | 3.35+ | ✅ Hỗ trợ | Dev / cài nhỏ 1 node |
| **PostgreSQL** | 13+ | 🧪 Thử nghiệm | Eloquent & migration chạy được; tầng SQL thô cũ chỉ MySQL/SQLite — cần port + kiểm thử trước production |
| **SQL Server** | 2019+ | 🧪 Thử nghiệm | Như PostgreSQL, thêm upsert `MERGE` và driver `sqlsrv` (ODBC 18) |

### Extension PHP

| Nhóm | Extension |
|------|-----------|
| **Bắt buộc (lõi)** | `pdo` · `mbstring` · `openssl` · `ctype` · `curl` · `json` · `tokenizer` · `xml` · `dom` · `fileinfo` · `filter` · `hash` · `session` · `pcre` |
| **Tính năng app** | `bcmath` · `gd` · `zip` · `sodium` |
| **MySQL / MariaDB** | `pdo_mysql` |
| **SQLite** | `pdo_sqlite` · `sqlite3` |
| **PostgreSQL** | `pdo_pgsql` · `pgsql` |
| **SQL Server** | `pdo_sqlsrv` · `sqlsrv` (+ Microsoft ODBC Driver 18) |
| **Redis (tuỳ chọn)** | `redis` (phpredis) — *hoặc* `predis/predis` kèm sẵn (không cần extension) |

> **MySQL / MariaDB / SQLite** dùng được ngay cho production. **PostgreSQL / SQL Server** đã có kết nối trong `config/database.php` và chạy ở tầng Eloquent, nhưng tầng panel thủ tục chưa port xong → coi là thử nghiệm.

### disable_functions (gia cố bảo mật)

Panel **không cần** hàm shell nguy hiểm nào — chạy tốt với `disable_functions` mặc định (đã gia cố) của aaPanel. Backup dùng PDO thuần (không cần `mysqldump`), đồng bộ node chỉ trả text (node tự chạy script), FrankenPHP/Octane không cần `pcntl`/`posix`. Nên **giữ disable**:

```
passthru, shell_exec, system, proc_open, popen, proc_get_status, proc_terminate,
pcntl_exec, putenv, symlink, link, dl, chroot, chgrp, chown
```

**Ngoại lệ duy nhất:** `exec` chỉ dùng để chạy `php -l` kiểm tra code plugin được upload (đã bọc `@exec`). Không dùng plugin tùy biến thì cứ để `exec` disable; chỉ mở `exec` nếu muốn lint plugin.

### Khởi chạy trong 60 giây với Docker Compose (Đã kèm MySQL 8.0 + Redis 7)

```bash
git clone https://github.com/harryngne/levalsboard.git /opt/levalsboard
cd /opt/levalsboard
cp .env.docker.example .env
nano .env   # Điền APP_URL, DB_PASSWORD, MYSQL_ROOT_PASSWORD, VPN_ADMIN_EMAIL
docker compose up -d
```

Xem mật khẩu quản trị viên tự sinh lần đầu (nếu để trống `VPN_ADMIN_PASSWORD`):

```bash
docker logs levalsboard-app | head -n 40
```

---

## 🚀 Hướng dẫn Deploy (Mặc định MySQL)

### 1️⃣ Triển khai với Docker Compose (Máy chủ Linux thuần)

1. **Cài đặt Docker** (nếu chưa có):
   ```bash
   curl -fsSL https://get.docker.com | bash
   ```
2. **Tải mã & thiết lập biến môi trường**:
   ```bash
   git clone https://github.com/harryngne/levalsboard.git /opt/levalsboard
   cd /opt/levalsboard
   cp .env.docker.example .env
   nano .env
   ```
   Sửa `APP_URL=https://dash.ten-mien.com`, đặt mật khẩu mạnh cho `DB_PASSWORD`, `MYSQL_ROOT_PASSWORD` và điền `VPN_ADMIN_EMAIL`.
3. **Khởi động toàn bộ cụm dịch vụ (MySQL 8.0 + Redis 7 + FrankenPHP Octane + Horizon + WebSocket)**:
   ```bash
   docker compose up -d --build
   ```
4. **Cấu hình Nginx + SSL**: Trỏ Nginx của máy chủ dùng file [`deploy/nginx-vpn.conf`](deploy/nginx-vpn.conf) (chuyển tiếp `/` vào `127.0.0.1:8110` và `/ws` vào `127.0.0.1:8112`).

---

### 2️⃣ Triển khai trên aaPanel (Cài trực tiếp FrankenPHP + MySQL + Redis + Supervisor)

1. **Cài đặt dịch vụ nền trong aaPanel**:
   - Mở **aaPanel → App Store**, cài đặt:
     - **Nginx** (1.24+)
     - **MySQL 8.0** (hoặc MariaDB 10.11+)
     - **Redis 7**
     - **Supervisor**
   - *(Không cần cài PHP-FPM của aaPanel vì trình cài tự tải sẵn FrankenPHP 8.4 độc lập!)*
2. **Tạo Cơ sở dữ liệu MySQL**:
   - Vào **aaPanel → Databases → Add Database**:
     - Tên CSDL (`DB_NAME`): `levalsboard` (`utf8mb4`)
     - Người dùng (`DB_USER`): `levalsboard`
     - Mật khẩu (`DB_PASS`): `MatKhauManhCuaBan`
3. **Chạy lệnh cài 1 dòng qua SSH (quyền `root`)**:
   ```bash
   curl -fsSL https://raw.githubusercontent.com/harryngne/levalsboard/main/deploy/install.sh | \
     URL=https://dash.ten-mien.com \
     DB_NAME=levalsboard \
     DB_USER=levalsboard \
     DB_PASS='MatKhauManhCuaBan' \
     VPN_ADMIN_EMAIL=admin@ten-mien.com \
     bash
   ```
   *Trình cài sẽ tự kết nối MySQL, tự nhận diện Redis để bật **Laravel Horizon**, chạy migration, tạo tài khoản Admin, đăng ký daemon `levalsboard` vào Supervisor và bật tự cập nhật không gián đoạn.*
4. **Tạo Website & Bật HTTPS trong aaPanel**:
   - **Website → Add site**: Nhập `dash.ten-mien.com`, chọn PHP Version = **Static**, thư mục gốc `/www/wwwroot/levalsboard/server/public`.
   - **SSL → Let's Encrypt**: Xin chứng chỉ và bật **Force HTTPS**.
   - **Conf**: Dán toàn bộ nội dung [`deploy/nginx-vpn.conf`](deploy/nginx-vpn.conf) vào bên trong `server { ... }`, ngay dưới dòng `#SSL-END` → bấm **Save**.

> **Runtime — mặc định php-fpm, Octane là tuỳ chọn:** installer chạy **php-fpm mặc định** (cần **PHP 8.2+/8.4 + extension ở trên, bật OPcache**) — site chọn phiên bản PHP thật (không để "Static"), dùng [`deploy/nginx-vpn-fpm.conf`](deploy/nginx-vpn-fpm.conf) và sửa `fastcgi_pass`. Muốn hiệu năng cao hơn, cài lại với **`OCTANE=1`** để dùng **FrankenPHP (Octane)** tự chứa (không cần PHP hệ thống; dùng [`deploy/nginx-vpn.conf`](deploy/nginx-vpn.conf) proxy về `127.0.0.1:8110`). Chế độ lưu trong `.env` là `VPN_HTTP` (`fpm` hoặc `octane`); cả hai đều có WebSocket, scheduler, queue chạy tiến trình riêng dưới một bộ giám sát `vpn.php`.

---

### 3️⃣ Triển khai trên 1Panel (Container Compose + OpenResty)

1. **Tạo dự án Compose trên 1Panel**:
   - Mở Terminal của 1Panel (hoặc SSH):
     ```bash
     git clone https://github.com/harryngne/levalsboard.git /opt/1panel/docker/compose/levalsboard
     cd /opt/1panel/docker/compose/levalsboard
     cp .env.docker.example .env
     nano .env   # Đặt APP_URL, DB_PASSWORD, MYSQL_ROOT_PASSWORD, VPN_ADMIN_EMAIL
     docker compose up -d --build
     ```
   - Hoặc vào **1Panel → Containers → Compose → Create Compose**, trỏ tới thư mục `/opt/1panel/docker/compose/levalsboard` để quản lý trực tiếp trên giao diện 1Panel.
2. **Tạo Website Reverse Proxy trên 1Panel**:
   - Vào **1Panel → Websites → Create Website → Reverse Proxy**:
     - Tên miền: `dash.ten-mien.com`
     - Proxy Address: `http://127.0.0.1:8110`
   - Bật chứng chỉ SSL miễn phí ở mục **HTTPS**.
   - Vào **Configuration → Source Config (OpenResty)**, dán thêm khối `location = /ws { ... }` trong [`deploy/nginx-vpn.conf`](deploy/nginx-vpn.conf) (trỏ về `http://127.0.0.1:8112`) đặt phía trên `location /` để node đồng bộ WebSocket thời gian thực.

---

### 4️⃣ Triển khai với aaPanel + Docker (Chạy MySQL + Redis + App trong Docker, Nginx ngoài aaPanel)

1. **Bật Docker trong aaPanel**:
   - Vào menu **aaPanel → Docker** và cài đặt Docker + Docker Compose.
2. **Khởi chạy Stack LevalsBoard**:
   ```bash
   git clone https://github.com/harryngne/levalsboard.git /www/dk_project/dk_app/levalsboard
   cd /www/dk_project/dk_app/levalsboard
   cp .env.docker.example .env
   nano .env   # Chỉnh APP_URL, DB_PASSWORD, MYSQL_ROOT_PASSWORD, VPN_ADMIN_EMAIL
   docker compose up -d --build
   ```
   *(Có thể theo dõi trạng thái trực quan ngay trong **aaPanel → Docker → Compose**).*
3. **Trỏ tên miền qua Nginx của aaPanel**:
   - Vào **aaPanel → Website → Add site** → Tên miền `dash.ten-mien.com`, PHP = **Static**.
   - Bật **SSL Let's Encrypt** + **Force HTTPS**.
   - Vào **Conf**, xoá đoạn cache tĩnh `.js|.css` mặc định của aaPanel (vì file nằm trong container) và dán nội dung [`deploy/nginx-vpn.conf`](deploy/nginx-vpn.conf) ngay dưới `#SSL-END` → bấm **Save**.

---

## 🔄 Chuyển đổi từ Xboard & V2Board sang LevalsBoard

LevalsBoard tích hợp sẵn công cụ di chuyển dữ liệu giao dịch an toàn (`php artisan vpn:migrate-panel`), hỗ trợ trực tiếp tất cả phiên bản:

| Panel nguồn | Phiên bản / Nhánh | Cấu trúc bảng Node | Cấu trúc bảng Giá Gói | Hỗ trợ |
| :--- | :--- | :--- | :--- | :---: |
| **Xboard** | Các bản chính thức | Bảng gộp `v2_server` hoặc bảng tách `v2_server_*` | Cột `*_price` hoặc JSON `prices` | ✅ Toàn diện |
| **Xboard dev** | Nhánh `dev` / `main` mới nhất | Bảng gộp `v2_server` (`protocol_settings`) | Cột JSON `prices` (`monthly`, `yearly`…) | ✅ Toàn diện |
| **V2Board** | **1.7.4** | Tách bảng (`vmess`, `trojan`, `ss`, `vless`, `hysteria`) | Cột `*_price` (đơn vị xu `×100`) | ✅ Toàn diện |
| **V2Board** | **1.7.3** | Tách bảng (`vmess`, `trojan`, `shadowsocks`) | Cột `*_price` (đơn vị xu `×100`) | ✅ Toàn diện |
| **V2Board dev** | Nhánh `dev` / bản mod | Tách bảng + `tuic` / `anytls` | Cột `*_price` (đơn vị xu `×100`) | ✅ Toàn diện |

### ✨ Cam kết không gián đoạn cho khách đang dùng
1. **Giữ nguyên 100% Link đăng ký (Subscription URL)**: Bảo toàn toàn bộ `token`, `uuid` và đường dẫn `subscribe_path` — **khách hàng cũ KHÔNG cần nhập lại link vào Shadowrocket / Clash / Sing-box**.
2. **Giữ nguyên 100% Mật khẩu đăng nhập**: Hỗ trợ cả `bcrypt` lẫn các thuật toán băm cũ `md5`, `sha256`, `md5salt`, `sha256salt` (`pass_algo` / `pass_salt`); tự động nâng cấp lên `bcrypt` ngay lần khách đăng nhập kế tiếp.
3. **Giữ nguyên Khóa giao tiếp Node (`api_key` / `server_token`)**: Tự động lấy từ `v2_settings` của Xboard hoặc nhận qua tham số `--server-token=...` (với V2Board lưu trong `config/v2board.php`).
4. **Tự động chuẩn hoá đơn vị tiền tệ**: V2Board/Xboard lưu tiền nhân `100` (xu). Khi đặt `--currency=VND`, lệnh tự nhân `0.01` về đúng đồng chẵn; khi đặt `--currency=USD` hoặc `CNY`, lệnh giữ nguyên đơn vị cent/fen `1:1`.

### Bước 1 — Chạy kiểm thử xem trước (`--dry-run`)

**Trên aaPanel cài trực tiếp:**
```bash
bash /root/levalsboard-repo/deploy/migrate-panel.sh \
  --host=127.0.0.1 \
  --port=3306 \
  --database=ten_db_cu \
  --username=user_db_cu \
  --password='MatKhauDbCu' \
  --currency=VND \
  --dry-run
```

**Trên Docker Compose / 1Panel / aaPanel + Docker:**
```bash
docker exec -it levalsboard-app frankenphp php-cli artisan vpn:migrate-panel \
  --host=172.17.0.1 \
  --port=3306 \
  --database=ten_db_cu \
  --username=user_db_cu \
  --password='MatKhauDbCu' \
  --currency=VND \
  --dry-run
```
*(Nếu Xboard cũ chạy SQLite, chép file `.sqlite` vào `./data/storage/old.sqlite` rồi truyền `--sqlite=/app/server/storage/old.sqlite`).*

### Bước 2 — Thực thi chuyển dữ liệu chính thức (`--force`)

> [!TIP]
> Nếu chuyển từ **V2Board 1.7.3 / 1.7.4** (khoá node nằm trong file `config/v2board.php` mục `server_token`), hãy truyền thêm `--server-token='KHOA_CU_CUA_BAN'` để toàn bộ node cũ tự nhận diện mà không phải sửa `api_key`!

```bash
# Trên aaPanel cài trực tiếp:
bash /root/levalsboard-repo/deploy/migrate-panel.sh \
  --host=127.0.0.1 --port=3306 \
  --database=ten_db_cu --username=user_db_cu --password='MatKhauDbCu' \
  --currency=VND \
  --server-token='SERVER_TOKEN_CU_NEU_LA_V2BOARD' \
  --force

# Trên Docker / 1Panel / aaPanel + Docker:
docker exec -it levalsboard-app frankenphp php-cli artisan vpn:migrate-panel \
  --host=172.17.0.1 --port=3306 \
  --database=ten_db_cu --username=user_db_cu --password='MatKhauDbCu' \
  --currency=VND \
  --server-token='SERVER_TOKEN_CU_NEU_LA_V2BOARD' \
  --force
```

---

## 📚 Tài liệu vận hành (Documentation)

> 📘 Hướng dẫn chi tiết (tiếng Việt): [Cài đặt](guide/CAI-DAT.md) · [Chuyển từ Xboard / V2Board](guide/CHUYEN-DOI.md) · [Bảo mật & kết quả rà soát](guide/BAO-MAT.md)

### Các biến `.env` quan trọng

| Biến | Mặc định | Ý nghĩa |
| :--- | :--- | :--- |
| `APP_URL` | `https://dash.example.com` | Địa chỉ HTTPS chính của Cổng khách |
| `VPN_DB` | `mysql` | Hệ quản trị CSDL (`mysql` mặc định · `sqlite` tuỳ chọn) |
| `DB_HOST` / `DB_PORT` | `127.0.0.1` / `3306` | Địa chỉ MySQL (`mysql` nếu chạy trong Docker Compose) |
| `DB_DATABASE` / `DB_USERNAME` / `DB_PASSWORD` | `levalsboard` | Thông tin đăng nhập CSDL MySQL (`utf8mb4`) |
| `QUEUE_CONNECTION` / `CACHE_STORE` | `redis` | Bật hàng đợi **Laravel Horizon** & bộ nhớ đệm tốc độ cao |
| `VPN_PORT` | `8110` | Cổng nội bộ HTTP của FrankenPHP Octane |
| `VPN_WS_PORT` | `8112` | Cổng nội bộ máy chủ WebSocket đồng bộ node |
| `VPN_WORKERS` | `4` | Số tiến trình worker Octane giữ sẵn trong RAM |
| `VPN_ADMIN_PATH` | `admin` | Đường dẫn vào trang quản trị ban đầu (đổi được trong Admin) |

### Lệnh bảo trì & Sao lưu thường dùng

```bash
# Ép cập nhật bản mới ngay (aaPanel cài trực tiếp)
bash /root/levalsboard-repo/deploy/autodeploy.sh --force

# Cập nhật bản mới trên Docker Compose / 1Panel / aaPanel+Docker
cd /opt/levalsboard && git pull && docker compose up -d --build

# Sao lưu CSDL an toàn
docker exec -it levalsboard-app frankenphp php-cli artisan backup:database

# Kiểm tra trạng thái Laravel Horizon
docker exec -it levalsboard-app frankenphp php-cli artisan horizon:status

# Quản lý danh sách Plugin & Hook
docker exec -it levalsboard-app frankenphp php-cli artisan plugin:manage list
docker exec -it levalsboard-app frankenphp php-cli artisan hook:list
```

---

## ⚠️ Lưu ý quan trọng (Important Notes)

1. **Kiến trúc Bản cài đã đóng gói (Pre-built Distribution)**: `levalsboard` phân phối các gói JS/CSS đã biên dịch và bảo vệ sẵn trong `server/public/assets/`. **Không sửa trực tiếp các file trong `server/public/assets/`** vì mỗi lần cập nhật sẽ ghi đè lại. Hãy chỉnh sửa nội dung, bố cục, màu sắc và CSS riêng trong **Quản trị → Giao diện (Appearance)** hoặc viết **Plugin** trong `server/plugins/` để luôn giữ nguyên qua mọi bản cập nhật.
2. **Luôn ưu tiên MySQL 8.0+ & Redis 7+**: Khi vận hành thực tế có khách thanh toán và nhiều node, hãy giữ mặc định **MySQL + Redis** để cơ chế khoá dòng giao dịch ví (`FOR UPDATE`), Horizon và WebSocket đạt độ ổn định tối đa.
3. **Cloudflare, WebSocket & Tự động chuyển đổi tiền tệ**: Nếu bật đám mây vàng Cloudflare, hãy giữ bật **IP Geolocation (`CF-IPCountry`)** và **WebSockets** trong mục Network của Cloudflare để tính năng nhận diện giá `USD` / `CNY` / `VND` và kênh `/ws` hoạt động chuẩn xác.
4. **Đồng bộ giờ hệ thống (NTP)**: Đảm bảo máy chủ web và mọi VPS node luôn đồng bộ giờ chuẩn (`chrony` / `systemd-timesyncd`) để tránh lỗi xác thực `VLESS REALITY`, `VMess AEAD`, mã `2FA` và chữ ký Webhook thanh toán.

---

## 🛠️ Thông báo bảo trì (Maintenance Notice)

- **Kênh phát hành chính thức**: `harryngne/levalsboard` được đồng bộ tự động từ kho mã nguồn build gốc sau khi vượt qua kiểm tra kiểu TypeScript (`vue-tsc`), đóng gói Vite và kiểm thử migration.
- **Tương thích ngược CSDL**: Mọi bản cập nhật đều đi kèm migration tự động (`php artisan migrate --force`) và cơ chế tự lùi bản (`rollback`) trong `autodeploy.sh` nếu kiểm tra sức khoẻ `/up` không đạt `200 OK`.
- **Báo cáo lỗ hổng bảo mật**: Không đăng công khai các thông tin nhạy cảm lên Issues; vui lòng nhắn trực tiếp cho người hỗ trợ qua Telegram bên dưới.

---

## 💬 Hỗ trợ & Cộng đồng

Cần hỗ trợ cài đặt, chuyển dữ liệu từ Xboard / V2Board, tích hợp cổng thanh toán hoặc đăng ký giấy phép **Levals-Node**? Liên hệ ngay:

- 👤 **Người hỗ trợ trực tiếp**: **[@ezloveru](https://t.me/ezloveru)** (`https://t.me/ezloveru`)
- 👥 **Nhóm thảo luận chính thức**: **[@levalsboard](https://t.me/levalsboard)** (`https://t.me/levalsboard`)
- 🦀 **Kho cài đặt Backend Node khuyên dùng**: **[harryngne/levals-node-dist](https://github.com/harryngne/levals-node-dist)**

---

## 🤝 Đóng góp (Contributing)

Mọi đóng góp giúp hoàn thiện hệ sinh thái LevalsBoard đều được trân trọng:
1. **Báo lỗi & Đề xuất tính năng**: Tạo Issue kèm phiên bản (`cat server/VERSION`), môi trường cài đặt (Docker / aaPanel / 1Panel) và dòng log liên quan trong `storage/logs/`.
2. **Chia sẻ Plugin & Mẫu cấu hình App**: Đóng góp plugin mở rộng (`plugins/`) hoặc mẫu cấu hình Clash Mihomo, Sing-box, Surge, Loon, Quantumult X qua Pull Request hoặc trong nhóm [@levalsboard](https://t.me/levalsboard).
3. **Cải thiện kịch bản triển khai & Tài liệu**: Gửi PR cải tiến `Dockerfile`, `docker-compose.yml`, script trong `deploy/` hoặc bản dịch đa ngôn ngữ.

---

## ⚖️ Miễn trừ trách nhiệm (Disclaimer)

**LevalsBoard** là phần mềm quản trị hạ tầng mạng được phát triển phục vụ cho **các mục đích hợp pháp** như kết nối mạng nội bộ doanh nghiệp, vận hành hệ thống từ xa, nghiên cứu học thuật và bảo vệ quyền riêng tư cá nhân.

Người triển khai và vận hành hoàn toàn tự chịu trách nhiệm tuân thủ pháp luật tại quốc gia/khu vực đặt máy chủ cũng như nơi người dùng cư trú. Tác giả và nhóm phát triển **không chịu bất kỳ trách nhiệm pháp lý hay thiệt hại nào** phát sinh từ việc sử dụng sai mục đích phần mềm này.

---

## ⭐ Lịch sử Star (Star History)

<div align="center">
  <a href="https://star-history.com/#harryngne/levalsboard&Date">
    <picture>
      <source media="(prefers-color-scheme: dark)" srcset="https://api.star-history.com/svg?repos=harryngne/levalsboard&type=Date&theme=dark" />
      <source media="(prefers-color-scheme: light)" srcset="https://api.star-history.com/svg?repos=harryngne/levalsboard&type=Date" />
      <img alt="Star History Chart" src="https://api.star-history.com/svg?repos=harryngne/levalsboard&type=Date" width="85%" />
    </picture>
  </a>
</div>
