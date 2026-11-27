<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\PxUser;

/**
 * Quan sát viên cho người dùng proxy (`PxUser`): phát sự kiện plugin và kích hoạt đồng bộ danh sách xuống node.
 */
class UserObserver
{
    /**
     * Xử lý sau khi một bản ghi `PxUser` được tạo mới hoặc cập nhật thành công.
     */
    public function saved(PxUser $user): void
    {
        if (function_exists('plugin_action')) {
            plugin_action('px_user.saved', $user);
        }

        if (function_exists('pxUsersTouched')) {
            pxUsersTouched();
        }
    }

    /**
     * Xử lý sau khi một bản ghi `PxUser` bị xoá khỏi cơ sở dữ liệu.
     */
    public function deleted(PxUser $user): void
    {
        if (function_exists('plugin_action')) {
            plugin_action('px_user.deleted', $user);
        }

        if (function_exists('pxUsersTouched')) {
            pxUsersTouched();
        }
    }
}
