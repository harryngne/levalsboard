# Bảo mật LevalsBoard

Gồm 2 phần: việc người vận hành nên làm, và kết quả rà soát mã nguồn gần nhất.

> Đây là **rà soát nội bộ** trên mã nguồn, không phải kiểm định độc lập. Trước khi phục vụ số lượng khách lớn, nên thuê một bên ngoài kiểm thử xâm nhập.

## 1. Danh sách gia cố cho người vận hành

### Máy chủ panel
- [ ] Chỉ mở cổng 80, 443 và SSH. **Không** mở MySQL (3306), Redis (6379), Octane (8110), WebSocket (8112) ra Internet.
- [ ] SSH chỉ cho đăng nhập bằng khoá (`PasswordAuthentication no`), đổi cổng hoặc dùng fail2ban.
- [ ] Redis đặt mật khẩu (`REDIS_PASS`) và chỉ nghe `127.0.0.1`.
- [ ] Giữ `disable_functions` mặc định của aaPanel. Panel không cần `exec`, `shell_exec`, `proc_open`, `system`.
- [ ] Bật cập nhật bảo mật tự động của hệ điều hành (`unattended-upgrades`).
- [ ] Sao lưu CSDL mỗi ngày **ra máy khác** và thử khôi phục ít nhất một lần.

### Tài khoản quản trị
- [ ] Bật 2FA (TOTP hoặc Passkey) cho **mọi** tài khoản quản trị và nhân viên.
- [ ] Đổi đường dẫn quản trị khác `admin`. Bật danh sách IP được vào trang quản trị nếu IP của bạn cố định.
- [ ] Nhân viên chỉ được cấp quyền cần thiết. Lưu ý: quyền **nodes** xem được khoá chung của node.
- [ ] Token API (Quản trị → Bảo mật → Token) đặt hạn dùng, giới hạn IP, chỉ đọc nếu chỉ để giám sát.

### Node
- [ ] Mỗi node dùng **khoá riêng**: cài bằng **⋯ → Lệnh cài node** hoặc **Cài node 1 lệnh**, không dán khoá chung vào node.
- [ ] Lộ khoá chung thì đổi ngay ở **Quản lý node → Kết nối & đăng ký**, rồi cài lại các node đang dùng khoá chung.
- [ ] Link **Cài node 1 lệnh** chỉ dùng được một lần; đặt hạn ngắn (1–24 giờ), không gửi qua kênh công khai.
- [ ] Node chạy root để chỉnh mạng: chỉ cài node lên VPS riêng, không chung máy với panel.

### Cloudflare / tên miền
- [ ] Bật SSL **Full (strict)**, không dùng Flexible.
- [ ] Nếu đặt panel sau Cloudflare, chỉ cho phép IP Cloudflare vào cổng 443 của máy panel. Panel tự nhận IP thật của khách qua `CF-Connecting-IP`, và chỉ tin header này khi yêu cầu đến từ dải IP Cloudflare.
- [ ] Tách tên miền link đăng ký khỏi tên miền panel nếu muốn giấu trang quản trị.

### Thanh toán
- [ ] Mỗi cổng thanh toán dùng khoá webhook / chữ ký riêng, dán đúng URL webhook panel hiển thị.
- [ ] Sau khi bật cổng mới: nạp thử một khoản nhỏ, kiểm tra số dư chỉ cộng **một lần**.

### AI
- [ ] API key AI nên có hạn mức chi tiêu tháng ở phía nhà cung cấp.
- [ ] AI Autopilot để mức **An toàn** cho tới khi đã xem nhật ký vài tuần. Mức **Toàn quyền** có thể khởi động lại node, bật bảo trì và thuê VPS (giới hạn bởi "số VPS tối đa").
- [ ] Mọi hành động tự động đều có trong **Tự động hoá → nhật ký** và hoàn tác được.

## 2. Kết quả rà soát mã nguồn (v2.56.2, levals-node 0.64)

### Đã xem
| Vùng | Kết quả |
| --- | --- |
| Đăng nhập khách / quản trị | Mật khẩu bcrypt; kiểu băm cũ của Xboard so sánh bằng `hash_equals` và tự nâng cấp; giới hạn tần suất theo IP và theo email; 2FA, Passkey |
| CSRF | Header `X-CSRF-Token` + kiểm tra `Sec-Fetch-Site` / `Origin` cho mọi yêu cầu ghi |
| API node (UniProxy, WebSocket) | Khoá so sánh bằng `hash_equals`; hỗ trợ khoá riêng từng node |
| Webhook thanh toán (SePay, Casso, Stripe, payOS, NOWPayments, Coinbase, BTCPay, MoMo, ZaloPay, EPay, CoinPayments…) | Xác minh chữ ký HMAC / khoá; Stripe, Casso chặn phát lại theo thời gian; BTCPay hỏi lại hoá đơn qua API |
| Webhook Telegram | Đường dẫn bí mật + header `X-Telegram-Bot-Api-Secret-Token`, so sánh `hash_equals` |
| SQL | Câu lệnh ghép chuỗi chỉ chứa số nguyên đã ép kiểu hoặc giá trị đã `quote()`; phần còn lại dùng tham số |
| XSS | Nội dung giàu định dạng đi qua bộ lọc thẻ / thuộc tính cho phép; trang có CSP dùng nonce; ảnh SVG phục vụ kèm CSP chặn script |
| Bí mật trong cài đặt | Trả về giao diện dạng `••••••`; đổi máy chủ SMTP / AI / thanh toán bắt nhập lại khoá |
| Tệp giao diện / plugin | Chặn `..`, symlink, kiểm tra `realpath` nằm trong thư mục gốc |
| Node (Rust) | Lệnh hệ thống không qua shell với tham số từ panel; đích chẩn đoán được kiểm tra (không cho bắt đầu bằng `-`) |
| AI | Autopilot chỉ chạy hành động trong danh sách cho phép theo mức, có giới hạn mỗi giờ và hoàn tác; ngữ cảnh Autopilot không chứa nội dung ticket của khách |

### Đã sửa trong bản này
| Mức | Vấn đề | Cách sửa |
| --- | --- | --- |
| Trung bình | **Cài node 1 lệnh** trả về **khoá chung** của mọi node và chép cả khoá riêng của node mẫu sang node mới. Ai có link cài (còn hạn, chưa dùng) sẽ lấy được khoá điều khiển mọi node | Node mới được cấp **khoá riêng ngẫu nhiên**; link chỉ trả khoá đó |
| Thấp | Panel tin số cổng node gửi lên khi tự né chặn / tự nhảy cổng. Node bị chiếm quyền có thể đẩy panel sang cổng bất kỳ (22, 25…) | Chỉ nhận cổng nằm trong danh sách cổng dự phòng đã cấu hình (cổng phổ biến, danh sách tự nhập, hoặc 20000–59999 khi chọn tự động) |
| Thấp | Tự đổi SNI REALITY tin tên miền node báo về | Chỉ đổi sang SNI nằm trong danh sách panel đã gửi node kiểm tra |
| Thấp | Ticket "Chuyển cho nhân viên" từ chat AI trên web chứa lịch sử do trình duyệt gửi lên; khách có thể chèn câu "trợ lý AI" giả | Ticket ghi rõ lịch sử do trình duyệt khách gửi lên, chưa kiểm chứng. Bản Telegram dùng lịch sử máy chủ lưu |
| Thấp | Lệnh chuyển đổi nhận mật khẩu CSDL nguồn qua `--password=`, lộ trong `ps` và lịch sử shell | Hỗ trợ biến môi trường `SRC_DB_PASSWORD`; tài liệu hướng dẫn dùng `read -rs` |

### Rủi ro còn lại (theo thiết kế, nên biết)
- **Khoá chung của node** vẫn dùng được cho node cài theo kiểu cũ (giống Xboard). Lộ một node dùng khoá chung là lộ quyền giả mạo mọi node. Nên chuyển dần sang khoá riêng.
- **Plugin** là mã PHP chạy trong panel. Chỉ cài plugin từ nguồn tin cậy: quản trị viên cài plugin tương đương có quyền chạy mã trên máy chủ.
- **AI và nội dung khách**: AI trả lời ticket / chat chỉ thấy dữ liệu của chính khách đó. Khách có thể "dụ" AI nói sai, nên việc về tiền luôn chuyển nhân viên và AI không có công cụ thay đổi tài khoản.
- **Xu điểm danh**: một người nhiều tài khoản có thể tích xu song song. Tốc độ mặc định rất chậm (~6 tháng / gói rẻ nhất). Bật **chấm điểm rủi ro** để thấy tài khoản trùng IP / thiết bị.
- **Lệnh cài qua `curl | bash`**: tin tưởng GitHub và đường truyền HTTPS. Môi trường yêu cầu cao có thể tải `install.sh` về, đọc kỹ rồi mới chạy.

## 3. Báo cáo lỗ hổng

Thấy lỗ hổng, đừng mở issue công khai. Hãy gửi riêng cho chủ dự án (Telegram / email trong trang GitHub) kèm cách tái hiện.
