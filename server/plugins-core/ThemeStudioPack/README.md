# Bộ Giao Diện Cao Cấp (Theme Studio Pack)

Plugin tích hợp sẵn **`theme_studio_pack`** bổ sung hai gói giao diện thiết kế tỉ mỉ cho cả **Cổng khách hàng (Portal)** lẫn **Trang giới thiệu (Landing)**:

1. **Midnight Obsidian Gold (`midnight_obsidian`)** — Sự kết hợp sang trọng giữa sắc vàng hổ phách kim loại (`#f59e0b` / `#fbbf24`) trên nền đá đen Obsidian (`#09090b`), phông chữ Plus Jakarta Sans sắc sảo và hiệu ứng kính mờ cao cấp.
2. **Sakura Frosted Glass (`sakura_glass`)** — Sắc hồng anh đào phối tím oải hương (`#f43f5e` / `#a855f7`) trên thẻ kính mờ bo tròn mềm mại, tích hợp sẵn thanh điều hướng nổi **Floating Dock** kiểu macOS.

---

## Cách đóng gói & phân phối Theme qua hệ thống Plugin

Bất kỳ Plugin nào trong `plugins-core/<TenPlugin>/` hoặc `plugins/<TenPlugin>/` đều có thể đính kèm một hoặc nhiều gói giao diện bên trong thư mục con `themes/`:

```text
plugins/MyCustomBrand/
├── config.json                     # Khai báo thông tin Plugin ("type": "theme")
├── Plugin.php                      # Lớp kế thừa AbstractPlugin
├── README.md
└── themes/
    └── my_signature_theme/
        ├── config.json             # Manifest của gói giao diện
        └── preview.svg             # Ảnh chụp màn hình xem trước (.png/.webp/.jpg/.svg)
```

### Cấu trúc tệp `themes/<ma_theme>/config.json`

```json
{
  "code": "my_signature_theme",
  "name": "My Signature Theme",
  "version": "1.0.0",
  "author": "Tên tác giả",
  "description": "Mô tả ngắn gọn về phong cách thiết kế.",
  "mode": "preset",
  "targets": ["portal", "landing"],
  "preview_colors": ["#f59e0b", "#fbbf24", "#09090b"],
  "configs": [
    {
      "field_name": "primary_color",
      "label": "Màu nhấn chính (#RRGGBB)",
      "field_type": "input",
      "default_value": "#f59e0b"
    }
  ],
  "portal_ui": {
    "preset": "amber",
    "accent": "#f59e0b",
    "accent_secondary": "#fbbf24",
    "font_family": "jakarta",
    "card_style": "glass",
    "nav_layout": "floating_dock"
  },
  "landing_cfg": {
    "theme": "amber",
    "hero_layout": "split",
    "hero_accent": "#f59e0b"
  }
}
```

### Cơ chế cài đặt & cập nhật tự động

- **Tự động phát hiện**: Ngay khi tải gói `.zip` của Plugin lên mục **Quản lý Plugin**, toàn bộ các giao diện bên trong `themes/` sẽ xuất hiện tức thì trong **Kho Giao Diện (Visual Studio)**.
- **Kích hoạt 1 chạm**: Nếu quản trị viên bấm **Kích hoạt** trên một giao diện mà Plugin cha chưa cài hoặc chưa bật, hệ thống sẽ tự động cài đặt và bật Plugin cha.
- **Đồng bộ khi nâng cấp**: Khi tải bản mới của Plugin lên và bấm **Nâng cấp**, `PluginManager` sẽ tự động làm mới cấu hình giao diện đang hoạt động mà không làm mất các liên kết hỗ trợ hay menu tuỳ chỉnh của quản trị viên.
