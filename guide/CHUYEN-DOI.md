# Chuyển từ Xboard / V2Board sang LevalsBoard

Lệnh `vpn:migrate-panel` đọc trực tiếp CSDL của panel cũ. Panel cũ **chỉ bị đọc, không bị sửa**. Làm đúng thứ tự dưới đây thì khách không phải nhập lại link đăng ký.

## Hỗ trợ những gì

| Panel nguồn | Hỗ trợ | Ghi chú |
| --- | --- | --- |
| Xboard (bản chính thức, nhánh dev/main) | ✅ | Bảng node gộp `v2_server`: **giữ nguyên ID node** |
| V2Board 1.7.3 / 1.7.4 / dev | ✅ | Bảng node tách `v2_server_*`: **ID node được đánh số lại** (xem bước 6) |
| SSPanel-UIM | ❌ | Cấu trúc khác hẳn; chưa có công cụ. Có thể chuyển khách bằng **Khách hàng → Tạo hàng loạt** + CSV, nhưng khách sẽ phải nhập link mới |
| Xboard chạy SQLite | ✅ | Dùng `--sqlite=/đường/dẫn/file.sqlite` |

## Được chuyển

- **Tài khoản khách**:
  - Email, mật khẩu (bcrypt, md5, sha256, md5salt, sha256salt). Mật khẩu kiểu cũ tự đổi sang bcrypt ở lần đăng nhập đầu.
  - Số dư, hoa hồng, Telegram ID.
  - UUID và token đăng ký, nên link đăng ký cũ vẫn chạy.
  - Hạn dùng, dung lượng đã dùng, giới hạn tốc độ và thiết bị.
- **Gói cước**: giá theo chu kỳ, tự quy đổi đơn vị tiền (xem `--currency`).
- **Nhóm máy chủ, luật định tuyến, node**: cấu hình giao thức được chuyển sang định dạng LevalsBoard.
- **Bán hàng**: đơn hàng **đã hoàn tất**, mã giảm giá, mã mời chưa dùng, lịch sử hoa hồng.
- **Hỗ trợ khách**: ticket kèm tin nhắn, thông báo, tài liệu hướng dẫn.
- **Cài đặt hệ thống**:
  - Khoá giao tiếp node (`server_token`), nên node cũ vẫn kết nối được.
  - Đường dẫn đăng ký (`subscribe_path`).
  - Tên dịch vụ.

## Không được chuyển (làm tay sau)

- Cấu hình cổng thanh toán, SMTP, bot Telegram, captcha: nhập lại trong **Cài đặt**.
- Đơn **chưa thanh toán / đã huỷ**, lịch sử lưu lượng theo ngày, nhật ký.
- Theme, plugin và mã tuỳ biến của panel cũ.
- Khách có UUID **trùng hoặc sai định dạng** sẽ được cấp UUID mới, nên khách đó phải cập nhật link. Lệnh có in số lượng.

## Các bước

### 1. Sao lưu panel cũ

```bash
mysqldump --single-transaction -u root -p xboard > /root/xboard-$(date +%F).sql
```

Chép file này sang máy khác trước khi làm tiếp.

### 2. Cài LevalsBoard mới

Cài theo [CAI-DAT.md](CAI-DAT.md) **nhưng chưa chuyển tên miền**. Có thể cài cùng máy với panel cũ (khác thư mục, khác cổng) hoặc máy mới. Nếu khác máy, cho phép máy mới đọc MySQL của máy cũ: mở cổng 3306 **chỉ cho IP máy mới**, rồi tạo user MySQL chỉ có quyền `SELECT`.

### 3. Chạy thử (không ghi gì)

Truyền mật khẩu CSDL nguồn qua biến môi trường `SRC_DB_PASSWORD`, không dùng `--password=`, để mật khẩu không hiện trong `ps` và lịch sử shell:

```bash
read -rsp 'Mật khẩu CSDL nguồn: ' SRC_DB_PASSWORD; echo; export SRC_DB_PASSWORD
bash /root/levalsboard-repo/deploy/migrate-panel.sh \
  --host=127.0.0.1 --port=3306 --database=xboard --username=xboard \
  --currency=VND --dry-run
```

Docker: `migrate-panel.sh` tự nhận container `levalsboard-app` và chuyển `SRC_DB_PASSWORD` vào container. Khi đó `--host` phải là địa chỉ máy chủ nhìn từ container, thường là `172.17.0.1`.

Đọc kỹ phần thống kê in ra: số khách, gói, node, đơn. Nếu số không khớp với panel cũ thì dừng lại và kiểm tra `--prefix` (mặc định `v2_`).

**Về tiền tệ:** Xboard / V2Board lưu tiền theo đơn vị xu (×100).

- `--currency=VND` (và JPY, KRW): tự nhân 0.01 để ra đồng chẵn.
- `--currency=USD` / `CNY` / `EUR`: giữ nguyên 1:1, vì LevalsBoard cũng lưu theo cent.
- Giá ra sai thì dùng `--money-scale=` để ép hệ số.

### 4. Ngừng bán trên panel cũ

Bật thông báo bảo trì, tắt đăng ký và thanh toán trên panel cũ. Việc này để không phát sinh đơn mới trong lúc chuyển. Node vẫn chạy bình thường.

### 5. Chuyển thật

```bash
bash /root/levalsboard-repo/deploy/migrate-panel.sh \
  --host=127.0.0.1 --port=3306 --database=xboard --username=xboard \
  --currency=VND --force
```

- `--force` **xoá dữ liệu khách / gói / node / đơn đang có trên LevalsBoard** rồi mới nhập. Chỉ dùng trên panel mới cài.
- V2Board lưu khoá node trong `config/v2board.php`: thêm `--server-token='khoá-cũ'`.
- Dữ liệu khách / gói / node / đơn nhập trong một giao dịch: lỗi giữa chừng thì phần này được hoàn tác. Chạy lại `--force` sau khi sửa lỗi.

### 6. Node

- **Xboard**: ID node và khoá giữ nguyên. Đổi `API_HOST` của node sang tên miền mới (hoặc giữ tên miền, xem bước 7), rồi khởi động lại node.
- **V2Board**: ID node **được đánh số lại** vì V2Board để mỗi loại node một bảng riêng, ID trùng nhau giữa các bảng. Trên LevalsBoard, mở **Máy chủ → Node**, đối chiếu theo **tên**, rồi sửa `NODE_ID` trên từng VPS node.
- Muốn có đầy đủ tính năng (né chặn, định tuyến tự học, kiểm duyệt UDP…), cài **levals-node** thay Xboard-Node bằng **⋯ → Lệnh cài node**. Lệnh này dùng khoá riêng của từng node.

### 7. Chuyển tên miền

Cách ít gián đoạn nhất là **giữ nguyên tên miền cũ**. Trỏ tên miền (hoặc đổi cấu hình Nginx) sang LevalsBoard: link đăng ký và `API_HOST` của node không phải đổi gì.

Nếu buộc phải dùng tên miền mới:

- Giữ tên miền cũ chuyển hướng 301 sang tên miền mới **ít nhất 30 ngày**. Ứng dụng VPN theo được chuyển hướng khi cập nhật đăng ký.
- Ở **Quản lý node → Kết nối & đăng ký**, mục **Tên miền cho link đăng ký**, đặt đúng tên miền mới.

### 8. Kiểm tra sau khi chuyển

| Kiểm tra | Cách làm |
| --- | --- |
| Đăng nhập | đăng nhập bằng 2–3 tài khoản khách thật (mật khẩu cũ) |
| Link đăng ký | dán link cũ của một khách vào trình duyệt: phải trả về cấu hình, không phải 404 |
| Số dư / hạn dùng | so 5 khách ngẫu nhiên giữa hai panel |
| Node | tất cả node **online**, lưu lượng khách tăng dần |
| Thanh toán | nạp thử số tiền nhỏ qua cổng thật |

### 9. Quay lại khi có sự cố

Panel cũ không bị sửa. Trỏ tên miền về panel cũ, bật lại bán hàng là xong. Lưu ý: dữ liệu phát sinh trên LevalsBoard sau khi chuyển (đơn mới, lưu lượng) sẽ không có ở panel cũ.
