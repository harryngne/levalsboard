# Thư mục Plugin mở rộng (`server/plugins/`)

Thư mục này chứa các plugin bên thứ ba được tải lên dưới dạng gói `.zip` từ **Trang quản trị → Hệ thống → Plugin & mở rộng** hoặc cài đặt qua CLI `php artisan plugin:manage`.

> Các plugin tích hợp sẵn của hệ thống nằm tại `server/plugins-core/` và được bảo vệ khỏi thao tác xoá.

---

## 1. Cấu trúc gói Plugin (`.zip`)

Mỗi plugin có mã định danh `code` khớp biểu thức `^[a-z][a-z0-9_]{1,48}$` (ví dụ `my_reward` → thư mục `MyReward`, namespace `Plugin\MyReward`):

```text
MyReward/
├── config.json          # Khai báo thông tin & lược đồ cấu hình (bắt buộc)
├── Plugin.php           # Lớp chính kế thừa App\Services\Plugin\AbstractPlugin (bắt buộc)
├── README.md            # Tài liệu hướng dẫn hiển thị ngay trong trang quản trị (khuyến nghị)
├── Controllers/         # Bộ điều khiển riêng kế thừa App\Http\Controllers\PluginController (tuỳ chọn)
├── routes/
│   ├── api.php          # Định tuyến API riêng (tuỳ chọn)
│   └── web.php          # Định tuyến Web riêng (tuỳ chọn)
├── resources/views/     # Giao diện Blade riêng (tuỳ chọn)
└── database/migrations/ # Migration CSDL riêng (tuỳ chọn)
```

---

## 2. Mẫu `config.json`

```json
{
    "name": "Plugin Thưởng Tuỳ Chỉnh",
    "code": "my_reward",
    "version": "1.0.0",
    "type": "feature",
    "author": "Your Name",
    "description": "Mô tả ngắn gọn chức năng của plugin.",
    "requires": {
        "php": "^8.2"
    },
    "config": {
        "api_secret": {
            "type": "password",
            "label": "Khoá bí mật API",
            "description": "Tự động mã hoá tĩnh bằng AES-256-GCM trong bảng v2_plugins.",
            "default": ""
        },
        "enabled_bonus": {
            "type": "boolean",
            "label": "Bật tính năng thưởng",
            "default": true
        }
    }
}
```

Các kiểu trường `config` được hỗ trợ: `string`, `text`, `textarea`, `number`, `boolean`, `select`, `password`, `json`.

---

## 3. Mẫu `Plugin.php`

```php
<?php

declare(strict_types=1);

namespace Plugin\MyReward;

use App\Services\Plugin\AbstractPlugin;

class Plugin extends AbstractPlugin
{
    public function boot(): void
    {
        $this->listen('user.register.after', function (mixed $user): void {
            // Xử lý sau khi người dùng đăng ký
        });

        $this->filter('portal.public_config', function (array $cfg): array {
            $cfg['custom_flag'] = (bool)$this->getConfig('enabled_bonus', true);
            return $cfg;
        });
    }
}
```

---

## 4. Đóng gói và tải lên `.zip`

```bash
zip -r my_reward.zip MyReward/
```

**Quy tắc an toàn khi tải lên:**
- Dung lượng tệp `.zip` tối đa **10 MB**
- Không chứa đường dẫn tương đối thoát thư mục (`..`), đường dẫn tuyệt đối mở đầu bằng `/`, liên kết tượng trưng (`symlink`), hoặc các tệp `.phar`, `.phtml`, `.htaccess`, `.user.ini`
- Toàn bộ tệp `.php` trong gói được kiểm tra cú pháp tự động (`php -l`) trước khi kích hoạt.
