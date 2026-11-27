# Subscription Customizer (`sub_customizer`)

## Tiếng Việt
Plugin can thiệp vào luồng xuất cấu hình đăng ký (`subscription.nodes`) và cấu hình công khai cổng khách (`portal.public_config`):
- Thêm các node thông tin tuỳ chỉnh (tên miền dự phòng, hạn dùng `{expire}`, dung lượng còn lại `{remaining_gb}`) ở đầu danh sách máy chủ trên mọi ứng dụng khách (Clash, Sing-box, Shadowrocket, Surge…)
- Tự động ẩn node bảo trì hoặc node có hệ số tính cước vượt ngưỡng cấu hình.

## English
Customizes client subscription outputs (`subscription.nodes`) and public portal configuration (`portal.public_config`). Prepends custom informational banner nodes with dynamic user placeholders (`{site}`, `{expire}`, `{remaining_gb}`) and filters nodes by keyword or traffic rate.

## 中文说明
订阅节点定制插件 (`sub_customizer`)：通过 `subscription.nodes` 与 `portal.public_config` 过滤器，支持在订阅列表顶部插入自定义信息节点（支持 `{site}`、`{expire}`、`{remaining_gb}` 变量），并按关键词或倍率过滤节点。
