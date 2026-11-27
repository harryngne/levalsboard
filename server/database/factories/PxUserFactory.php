<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** Người dùng proxy (px_users) — uuid + token link đăng ký */
class PxUserFactory extends Factory
{
    public function definition(): array
    {
        $now = now('UTC')->format('Y-m-d H:i:s');
        return [
            'name' => $this->faker->unique()->userName(), 'uuid' => (string)Str::uuid(), 'token' => bin2hex(random_bytes(16)),
            'transfer_enable' => 100 * 1024 ** 3, 'expired_at' => now('UTC')->addMonth()->format('Y-m-d H:i:s'),
            'device_limit' => 2, 'speed_limit' => 0, 'enabled' => 1, 'created_at' => $now, 'updated_at' => $now,
        ];
    }
}
