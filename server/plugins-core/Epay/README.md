# EPay Payment Gateway (`epay`)

## Tiếng Việt
Plugin cổng thanh toán **EPay (易支付)** chuẩn tương thích Xboard:
- Triển khai đầy đủ hợp đồng `\App\Contracts\PaymentInterface` (`form`, `pay`, `notify`)
- Tự động thêm `epay` vào bộ lọc `available_payment_methods` khi đã điền đủ `url`, `pid`, `key`
- Xác thực chữ ký **MD5** an toàn chống tấn công thời gian (`hash_equals`) và mã hoá tĩnh khoá bí mật bằng AES-256-GCM.

## English
Xboard-compatible **EPay** payment plugin supporting Alipay, WeChat Pay, QQ Wallet, and USDT. Implements `PaymentInterface`, registers into `available_payment_methods`, and performs constant-time MD5 signature verification on payment webhooks.

## 中文说明
兼容 Xboard 规范的 **易支付 (EPay)** 支付网关插件，支持支付宝、微信支付、QQ 钱包及 USDT 通道。实现 `PaymentInterface` 标准接口，使用 `hash_equals` 安全校验 MD5 回调签名，并对商户密钥进行静态加密存储。
