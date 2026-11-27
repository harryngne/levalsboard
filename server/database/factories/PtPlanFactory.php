<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

/** Gói dịch vụ (pt_plans). Giá lưu theo đơn vị nhỏ nhất của tiền tệ (VND = đồng) */
class PtPlanFactory extends Factory
{
    public function definition(): array
    {
        $gb = $this->faker->randomElement([50, 100, 200, 500]);
        $month = $gb * 500;
        $now = now('UTC')->format('Y-m-d H:i:s');
        return [
            'name' => 'Gói ' . $gb . 'GB', 'content' => $gb . ' GB mỗi tháng, mọi node',
            'transfer_gb' => $gb, 'speed_limit' => 0, 'device_limit' => $this->faker->randomElement([2, 3, 5]),
            'reset_method' => 'purchase', 'capacity' => 0,
            'price_month' => $month, 'price_quarter' => $month * 3 - 10000, 'price_year' => $month * 10,
            'show_plan' => 1, 'renew' => 1, 'sort' => 0,
            'created_at' => $now, 'updated_at' => $now,
        ];
    }

    public function hidden(): static { return $this->state(fn () => ['show_plan' => 0]); }
}
