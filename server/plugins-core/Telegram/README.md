# Telegram Admin Notifier (`telegram`)

## Tiếng Việt
Plugin gửi thông báo quản trị thời gian thực qua **Telegram Bot** (hỗ trợ nhóm nhiều chủ đề `message_thread_id`) và **Webhook JSON phụ** cho các sự kiện:
- `user.register.after`: Khách hàng đăng ký tài khoản mới
- `order.paid.after`: Thanh toán đơn hàng / nạp ví thành công
- `ticket.create.after` & `ticket.reply.user.after`: Tạo ticket mới hoặc khách phản hồi hỗ trợ

Nếu để trống `bot_token` và `chat_id`, plugin tự động tận dụng cấu hình Bot Telegram sẵn có của cổng khách hàng và đẩy qua hàng đợi `SendTelegramJob`.

## English
Real-time Telegram & custom JSON webhook notifications for administrators on new user registrations, paid orders, and support ticket updates. Supports multiple chat IDs, Telegram Forum Topics (`message_thread_id`), and customizable message templates.

## 中文说明
管理员实时 **Telegram 通知与自定义 Webhook** 插件。支持监听新用户注册 (`user.register.after`)、订单支付成功 (`order.paid.after`) 以及工单创建/回复 (`ticket.create.after`, `ticket.reply.user.after`)，支持多群组 ID、话题群 (`message_thread_id`) 与自定义消息模板。
