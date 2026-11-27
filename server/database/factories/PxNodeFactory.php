<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

/** Node Xboard-Node (px_nodes) — mặc định VLESS + Reality cổng 443 */
class PxNodeFactory extends Factory
{
    public function definition(): array
    {
        $now = now('UTC')->format('Y-m-d H:i:s');
        $cc = $this->faker->randomElement(['SG', 'JP', 'US', 'HK', 'VN']);
        return [
            'name' => $cc . ' ' . $this->faker->unique()->numberBetween(1, 99), 'country' => $cc,
            'type' => 'vless', 'host' => $this->faker->domainName(), 'port' => 443, 'server_port' => 443, 'rate' => 1,
            'tags' => '[]', 'group_ids' => '[]', 'route_ids' => '[]',
            'protocol_settings' => json_encode(['tls' => 2, 'flow' => 'xtls-rprx-vision', 'network' => 'tcp']),
            'show_node' => 1, 'sort' => 0, 'created_at' => $now, 'updated_at' => $now,
        ];
    }

    /** gắn vào các nhóm: ->inGroups([1, 2]) */
    public function inGroups(array $ids): static { return $this->state(fn () => ['group_ids' => json_encode(array_values(array_map('intval', $ids)))]); }
}
