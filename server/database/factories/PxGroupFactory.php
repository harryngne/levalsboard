<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

/** Nhóm quyền node (px_groups) */
class PxGroupFactory extends Factory
{
    public function definition(): array
    {
        return ['name' => $this->faker->randomElement(['Mặc định', 'VIP', 'Thử nghiệm']) . ' ' . $this->faker->unique()->numberBetween(1, 999), 'created_at' => now('UTC')->format('Y-m-d H:i:s')];
    }
}
