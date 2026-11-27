<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\PtAccount;

/**
 * Quan sát viên cho tài khoản khách hàng (`PtAccount`): phát sự kiện vòng đời tới các Plugin (ví dụ: tặng quà chào mừng).
 */
class AccountObserver
{
    /**
     * Phát sự kiện sau khi tài khoản khách hàng mới được đăng ký / khởi tạo.
     */
    public function created(PtAccount $account): void
    {
        if (function_exists('plugin_action')) {
            plugin_action('user.register.after', $account);
        }
    }

    /**
     * Phát sự kiện sau khi thông tin tài khoản khách hàng được cập nhật.
     */
    public function updated(PtAccount $account): void
    {
        if (function_exists('plugin_action')) {
            plugin_action('user.updated', $account);
        }
    }

    /**
     * Phát sự kiện sau khi tài khoản khách hàng bị xoá.
     */
    public function deleted(PtAccount $account): void
    {
        if (function_exists('plugin_action')) {
            plugin_action('user.deleted', $account);
        }
    }
}
