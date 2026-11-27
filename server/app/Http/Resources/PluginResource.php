<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Chuẩn hoá dữ liệu JSON trả về cho một mục Plugin trong API quản trị.
 */
class PluginResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $data = is_array($this->resource) ? $this->resource : (array)$this->resource->toArray();
        $isCore = (bool)($data['is_core'] ?? false);
        $isEnabled = (bool)($data['is_enabled'] ?? false);

        return [
            'code' => (string)($data['code'] ?? ''),
            'name' => (string)($data['name'] ?? ''),
            'version' => (string)($data['version'] ?? '1.0.0'),
            'local_version' => (string)($data['local_version'] ?? ($data['version'] ?? '1.0.0')),
            'latest_version' => (string)($data['latest_version'] ?? $data['local_version'] ?? ($data['version'] ?? '1.0.0')),
            'description' => (string)($data['description'] ?? ''),
            'author' => (string)($data['author'] ?? ''),
            'url' => (string)($data['url'] ?? ''),
            'type' => (string)($data['type'] ?? 'feature'),
            'source' => (string)($data['source'] ?? ($isCore ? 'plugins-core' : 'plugins')),
            'dir' => (string)($data['dir'] ?? ($isCore ? 'plugins-core' : 'plugins')),
            'is_core' => $isCore,
            'is_installed' => (bool)($data['is_installed'] ?? false),
            'is_enabled' => $isEnabled,
            'is_protected' => (bool)($data['is_protected'] ?? $isCore),
            'can_be_deleted' => (bool)($data['can_be_deleted'] ?? (!$isCore && !$isEnabled)),
            'need_upgrade' => (bool)($data['need_upgrade'] ?? false),
            'config' => $data['config'] ?? [],
            'values' => $data['values'] ?? [],
            'readme' => (string)($data['readme'] ?? ''),
            'themes_count' => (int)($data['themes_count'] ?? count(is_array($data['themes'] ?? null) ? $data['themes'] : [])),
            'themes' => array_values(is_array($data['themes'] ?? null) ? $data['themes'] : []),
        ];
    }
}
