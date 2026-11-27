<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

/** Khách hàng cổng (pt_accounts). Mật khẩu mặc định: password */
class PtAccountFactory extends Factory
{
    public function definition(): array
    {
        $email = strtolower($this->faker->unique()->userName()) . random_int(10, 99) . '@example.com';
        $now = now('UTC')->format('Y-m-d H:i:s');
        return [
            'email' => $email, 'email_canon' => $email,
            'pass_hash' => password_hash('password', PASSWORD_DEFAULT),
            'balance' => $this->faker->randomElement([0, 0, 20000, 50000, 120000]),
            'role' => 'user', 'status' => 'active',
            'reg_ip' => $this->faker->ipv4(),
            'created_at' => $now, 'updated_at' => $now,
        ];
    }

    public function admin(): static { return $this->state(fn () => ['role' => 'admin']); }
    public function staff(): static { return $this->state(fn () => ['role' => 'staff']); }
    public function banned(): static { return $this->state(fn () => ['status' => 'banned', 'ban_reason' => 'Dữ liệu mẫu']); }
}
