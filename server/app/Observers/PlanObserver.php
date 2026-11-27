<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\PtPlan;

/**
 * Quan sát viên cho gói cước dịch vụ (`PtPlan`).
 */
class PlanObserver
{
    /**
     * Phát sự kiện khi gói cước mới được tạo.
     */
    public function created(PtPlan $plan): void
    {
        if (function_exists('plugin_action')) {
            plugin_action('plan.created', $plan);
        }
    }

    /**
     * Phát sự kiện khi gói cước được cập nhật và tính lại lịch đặt lại lưu lượng nếu thay đổi phương thức.
     */
    public function updated(PtPlan $plan): void
    {
        if ($plan->wasChanged('reset_method') && function_exists('ptPlanResched')) {
            ptPlanResched((int) $plan->getKey());
        }

        if (function_exists('plugin_action')) {
            plugin_action('plan.updated', $plan);
        }
    }

    /**
     * Phát sự kiện khi gói cước bị xoá.
     */
    public function deleted(PtPlan $plan): void
    {
        if (function_exists('plugin_action')) {
            plugin_action('plan.deleted', $plan);
        }
    }
}
