<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\PtOrder;

/**
 * Quan sát viên cho đơn mua / gia hạn gói cước (`PtOrder`).
 */
class OrderObserver
{
    /**
     * Phát sự kiện `order.created` tới các Plugin ngay khi đơn hàng mới được tạo.
     */
    public function created(PtOrder $order): void
    {
        if (function_exists('plugin_action')) {
            plugin_action('order.created', $order);
        }
    }

    /**
     * Phát sự kiện `order.updated` tới các Plugin khi trạng thái hoặc thông tin đơn hàng thay đổi.
     */
    public function updated(PtOrder $order): void
    {
        if (function_exists('plugin_action')) {
            plugin_action('order.updated', $order);
        }
    }

    /**
     * Phát sự kiện `order.deleted` khi đơn hàng bị xoá.
     */
    public function deleted(PtOrder $order): void
    {
        if (function_exists('plugin_action')) {
            plugin_action('order.deleted', $order);
        }
    }
}
