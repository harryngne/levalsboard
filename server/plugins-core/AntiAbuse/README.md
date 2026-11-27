# Anti-Abuse Guard (`anti_abuse`)

## Tiếng Việt
Plugin bảo vệ cổng đăng ký & đăng nhập trước hành vi tạo tài khoản rác tự động:
- Lắng nghe `user.register.before` & `user.login.before`
- Chặn mẫu địa chỉ email theo biểu thức chính quy (Regex) hoặc bí danh dấu cộng (`+tag`)
- Chặn địa chỉ IP đơn lẻ hoặc toàn bộ dải mạng IPv4/IPv6 CIDR
- Giới hạn số tài khoản được phép tạo trên mỗi địa chỉ IP trong mỗi giờ và giới hạn tốc độ thử đăng nhập.

## English
Authentication & registration anti-abuse shield hooking into `user.register.before` and `user.login.before`. Blocks custom email regexes, `+tag` email aliases, IPv4/IPv6 CIDR ranges, and enforces hourly registration rate limits per IP.

## 中文说明
注册与登录防滥用插件 (`anti_abuse`)：监听 `user.register.before` 与 `user.login.before` 钩子，支持自定义邮箱正则黑名单、拦截 `+` 别名邮箱、封禁 IP / IPv4 & IPv6 CIDR 网段，以及限制单 IP 每小时最大注册数量。
