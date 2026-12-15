# Cài đặt LevalsBoard

Hướng dẫn từ máy chủ trống đến lúc khách đầu tiên dùng được VPN. Đọc theo thứ tự, mỗi bước có lệnh kiểm tra.

- Chuyển từ Xboard / V2Board: xem [CHUYEN-DOI.md](CHUYEN-DOI.md).
- Gia cố bảo mật sau khi cài: xem [BAO-MAT.md](BAO-MAT.md).

## 0. Chuẩn bị

| Hạng mục | Tối thiểu | Khuyến nghị |
| --- | --- | --- |
| Hệ điều hành | Ubuntu 22.04 / Debian 12 / Rocky 9 (x86_64 hoặc aarch64) | Ubuntu 24.04 LTS |
| Máy panel | 2 vCPU · 2 GB RAM | 4 GB RAM (MySQL + Redis + Horizon) |
| CSDL | MySQL 8.0 / MariaDB 10.4+ | MySQL 8.0 |
| Bộ nhớ đệm / hàng đợi | không bắt buộc | Redis 7 |
| Tên miền | 1 tên miền cho panel (vd `dash.ten-mien.com`) | tách riêng tên miền link đăng ký nếu muốn giấu panel |

Máy panel **không** phải máy node. Node VPN cài trên VPS riêng (bước 5).

Trước khi cài:

1. Trỏ bản ghi DNS `A` của tên miền panel về IP máy panel.
2. Mở cổng 80 và 443 trên tường lửa máy panel (và nhóm bảo mật của nhà cung cấp VPS).
3. Đăng nhập SSH bằng `root` (hoặc `sudo -i`).

## 1. Chọn cách cài

| Cách | Hợp với | Ghi chú |
| --- | --- | --- |
| **A. Docker Compose** | VPS trống, không dùng aaPanel | Có sẵn MySQL 8 + Redis 7, dễ chuyển máy |
| **B. aaPanel cài trực tiếp** | Đã dùng aaPanel cho web khác | Dùng MySQL / Redis / Nginx của aaPanel |
| **C. 1Panel** | Đã dùng 1Panel | Chạy Compose, OpenResty làm proxy |

Nếu phân vân, chọn **A**.

## 2A. Docker Compose

```bash
curl -fsSL https://get.docker.com | bash          # bỏ qua nếu đã có Docker
git clone https://github.com/harryngne/levalsboard.git /opt/levalsboard
cd /opt/levalsboard
cp .env.docker.example .env
nano .env
```

Trong `.env`, sửa tối thiểu:

| Biến | Giá trị |
| --- | --- |
| `APP_URL` | `https://dash.ten-mien.com` |
| `DB_PASSWORD`, `MYSQL_ROOT_PASSWORD` | mật khẩu ngẫu nhiên dài (vd `openssl rand -hex 24`) |
| `VPN_ADMIN_EMAIL` | email quản trị của bạn |

Khởi động và xem mật khẩu quản trị lần đầu:

```bash
docker compose up -d --build
docker logs levalsboard-app | head -n 40
```

Cuối cùng cấu hình Nginx của máy chủ bằng [`deploy/nginx-vpn.conf`](../deploy/nginx-vpn.conf): `/` về `127.0.0.1:8110`, `/ws` về `127.0.0.1:8112`. Xin SSL (Let's Encrypt) cho tên miền panel.

## 2B. aaPanel cài trực tiếp

1. **App Store**: cài Nginx 1.24+, MySQL 8.0, Redis 7, Supervisor, và **PHP 8.4** (bật extension `fileinfo`, `redis`, `zip`, `bcmath`, `gmp`, `opcache`).
2. **Databases → Add database**: tên và user `levalsboard`, mật khẩu mạnh.
3. Chạy trình cài. Nhập mật khẩu CSDL bằng `read` để không lưu vào lịch sử shell:

```bash
read -rsp 'Mật khẩu CSDL: ' DB_PASS; echo; export DB_PASS
curl -fsSL https://raw.githubusercontent.com/harryngne/levalsboard/main/deploy/install.sh | \
  URL=https://dash.ten-mien.com DB_NAME=levalsboard DB_USER=levalsboard \
  VPN_ADMIN_EMAIL=admin@ten-mien.com bash
```

Trình cài làm các việc sau:

- tự nhận PHP hệ thống;
- chạy `composer install` và migration;
- tạo tài khoản quản trị;
- bật Horizon nếu thấy Redis;
- đăng ký tiến trình nền `levalsboard` vào Supervisor;
- bật tự cập nhật.

4. **Website → Add site** `dash.ten-mien.com`, thư mục gốc `/www/wwwroot/levalsboard/server/public`.
   - Chế độ mặc định (**php-fpm**): chọn PHP 8.4 (**không** để Static), dán [`deploy/nginx-vpn-fpm.conf`](../deploy/nginx-vpn-fpm.conf) vào Conf, sửa `fastcgi_pass` đúng socket PHP 8.4 của aaPanel.
   - Nếu cài với `OCTANE=1` (FrankenPHP, nhanh hơn): để PHP = **Static** và dán [`deploy/nginx-vpn.conf`](../deploy/nginx-vpn.conf).
5. **SSL → Let's Encrypt**, bật Force HTTPS.

## 2C. 1Panel

```bash
git clone https://github.com/harryngne/levalsboard.git /opt/1panel/docker/compose/levalsboard
cd /opt/1panel/docker/compose/levalsboard && cp .env.docker.example .env && nano .env
docker compose up -d --build
```

Tiếp theo trong 1Panel:

1. Vào **Websites → Reverse Proxy**, tạo site `dash.ten-mien.com` trỏ về `http://127.0.0.1:8110` và bật HTTPS.
2. Trong **Source Config**, thêm khối `location = /ws` từ `deploy/nginx-vpn.conf` (trỏ về `127.0.0.1:8112`). Đặt khối này phía trên `location /`.

## 3. Kiểm tra sau khi cài

| Kiểm tra | Lệnh / thao tác | Kết quả đúng |
| --- | --- | --- |
| Ứng dụng sống | `curl -s http://127.0.0.1:8110/up` (Octane / Docker) | `ok` |
| Trang khách | mở `https://dash.ten-mien.com` | thấy trang chủ / đăng nhập |
| Trang quản trị | `https://dash.ten-mien.com/admin` (đường dẫn trong `VPN_ADMIN_PATH`) | đăng nhập bằng email quản trị |
| Tiến trình nền | `supervisorctl status` hoặc `docker compose ps` | `levalsboard` RUNNING |
| Nhật ký | `server/storage/logs/` (`laravel.log`, `tick.log`) | không có lỗi lặp lại |

Nếu dùng **Cloudflare**, bật chế độ SSL **Full (strict)**. Bật thêm **Managed Transforms → Add visitor location headers** để panel biết quốc gia khách.

## 4. Cấu hình lần đầu trong trang quản trị

1. **Bảo mật tài khoản quản trị**: đổi mật khẩu, bật 2FA (TOTP hoặc Passkey), đổi đường dẫn quản trị khác `admin`.
2. **Cài đặt → Thông tin chung**: tên dịch vụ, logo, tiền tệ gốc (đổi sau khi đã có giao dịch sẽ rất phiền).
3. **Cài đặt → Thanh toán**: bật ít nhất một cổng (VietQR / Stripe / …). Dán đúng URL webhook mà trang hiển thị.
4. **Cài đặt → Email** (SMTP hoặc API) và **Telegram bot**: bấm **Gửi thử**.
5. **Máy chủ → Nhóm** và **Gói**: tạo gói đầu tiên, gán nhóm máy chủ.
6. **Trợ lý AI** (tuỳ chọn): nhập nhà cung cấp và API key, bấm **Thử kết nối**.

## 5. Thêm node đầu tiên

1. Thuê VPS node: 1 vCPU, 1 GB RAM là đủ cho vài trăm khách. Mở cổng của giao thức (vd 443).
2. Quản trị → **Máy chủ → Node → Thêm node**. Chọn giao thức (VLESS REALITY nếu chưa rõ), cổng, nhóm.
3. Trên node vừa tạo, bấm **⋯ → Lệnh cài node** và chạy lệnh đó trên VPS node (root). Lệnh dùng **khoá riêng của node**, không dùng khoá chung.
4. Hoặc dùng **Tự động hoá → Cài node 1 lệnh**: chọn node mẫu, tạo link dùng một lần, chạy trên VPS mới. Node tự đăng ký và tự nhận khoá riêng.
5. Sau khoảng 1 phút, node chuyển sang **online** ở Bảng điều khiển.

Kiểm tra cuối: tạo một tài khoản khách thử, mua gói (hoặc gán gói), nhập link đăng ký vào Shadowrocket / v2rayN / Clash Meta / sing-box và vào được mạng.

## 6. Hằng ngày

| Việc | Lệnh |
| --- | --- |
| Cập nhật ngay (aaPanel) | `bash /root/levalsboard-repo/deploy/autodeploy.sh --force` |
| Cập nhật (Docker) | `cd /opt/levalsboard && git pull && docker compose up -d --build` |
| Sao lưu CSDL | `php artisan backup:database` (Docker: `docker exec -it levalsboard-app frankenphp php-cli artisan backup:database`) |
| Trạng thái hàng đợi | `php artisan horizon:status` |

Sao lưu ra **máy khác** ít nhất mỗi ngày. Bản sao lưu nằm cùng máy sẽ mất cùng máy.

## 7. Lỗi thường gặp

| Triệu chứng | Nguyên nhân hay gặp | Cách xử lý |
| --- | --- | --- |
| Trang trắng sau khi cập nhật | trình duyệt giữ bản JS cũ | tải lại cứng (Ctrl+Shift+R); vẫn lỗi thì xem Console và báo lỗi |
| Lỗi 502 / 504 | PHP-FPM hoặc Octane chưa chạy | `supervisorctl status`; xem `laravel.log` |
| "Có lỗi xảy ra (424)" khi gọi AI / dịch vụ ngoài | dịch vụ ngoài lỗi hoặc hết hạn mức | xem chi tiết trong thông báo, kiểm tra API key |
| Node mãi offline | sai `API_HOST` / khoá, tường lửa chặn, giờ hệ thống lệch | `journalctl -u 'levals-node*' -n 50` trên node |
| Khách không cập nhật được link | Cloudflare chặn bot / thách đố JS | tạo Page Rule bỏ thử thách cho đường dẫn đăng ký |
