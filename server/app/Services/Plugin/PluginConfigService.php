<?php

declare(strict_types=1);

namespace App\Services\Plugin;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Dịch vụ đọc lược đồ cấu hình từ config.json, giải mã/mã hoá trường nhạy cảm (type = password)
 * bằng vpnSealSecret/vpnOpenSecret và lưu trữ an toàn vào bảng v2_plugins.
 */
class PluginConfigService
{
    /** Các kiểu trường cấu hình hợp lệ được hỗ trợ trên giao diện quản trị */
    private const ALLOWED_TYPES = [
        'string',
        'text',
        'textarea',
        'number',
        'integer',
        'float',
        'boolean',
        'switch',
        'select',
        'password',
        'json',
    ];

    /**
     * Xác định đường dẫn thư mục vật lý của một plugin theo mã code.
     */
    public function resolvePluginDirectory(string $code): ?string
    {
        $studly = Str::studly($code);
        if ($studly === '' || str_contains($studly, '..') || str_contains($studly, '/')) {
            return null;
        }
        $corePath = base_path('plugins-core/' . $studly);
        if (is_dir($corePath)) {
            return $corePath;
        }
        $customPath = base_path('plugins/' . $studly);
        if (is_dir($customPath)) {
            return $customPath;
        }
        return null;
    }

    /**
     * Đọc và giải mã file config.json của plugin.
     */
    public function readManifest(string $code): ?array
    {
        $dir = $this->resolvePluginDirectory($code);
        if ($dir === null || !is_file($dir . '/config.json')) {
            return null;
        }
        $raw = @file_get_contents($dir . '/config.json');
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Chuẩn hoá lược đồ các trường cấu hình từ config.json (hỗ trợ cả object key=>spec lẫn mảng danh sách).
     *
     * @return array<string, array{name: string, type: string, label: string, placeholder: string, description: string, default: mixed, options: array, required: bool}>
     */
    public function getNormalizedSchema(string $code, ?array $manifest = null): array
    {
        $manifest ??= $this->readManifest($code) ?? [];
        $rawConfig = $manifest['config'] ?? [];
        if (!is_array($rawConfig) || empty($rawConfig)) {
            return [];
        }

        $schema = [];
        foreach ($rawConfig as $key => $field) {
            if (!is_array($field)) {
                // Hỗ trợ khai báo rút gọn "key": "default_value"
                $fieldKey = is_string($key) ? $key : (string)$key;
                if ($fieldKey === '') {
                    continue;
                }
                $inferredType = is_bool($field) ? 'boolean' : (is_int($field) || is_float($field) ? 'number' : 'string');
                $schema[$fieldKey] = [
                    'name' => $fieldKey,
                    'type' => $inferredType,
                    'label' => Str::headline($fieldKey),
                    'placeholder' => '',
                    'description' => '',
                    'default' => $field,
                    'options' => [],
                    'required' => false,
                ];
                continue;
            }

            $fieldKey = is_int($key) ? (string)($field['name'] ?? $field['key'] ?? '') : (string)$key;
            if ($fieldKey === '') {
                continue;
            }

            $type = strtolower(trim((string)($field['type'] ?? 'string')));
            if (!in_array($type, self::ALLOWED_TYPES, true)) {
                $type = 'string';
            }

            $options = [];
            if (isset($field['options']) && is_array($field['options'])) {
                if (array_is_list($field['options'])) {
                    foreach ($field['options'] as $opt) {
                        if (is_array($opt)) {
                            $options[] = [
                                'label' => (string)($opt['label'] ?? $opt['value'] ?? ''),
                                'value' => $opt['value'] ?? ($opt['label'] ?? ''),
                            ];
                        } else {
                            $options[] = ['label' => (string)$opt, 'value' => $opt];
                        }
                    }
                } else {
                    foreach ($field['options'] as $optVal => $optLabel) {
                        $options[] = ['label' => (string)$optLabel, 'value' => $optVal];
                    }
                }
            }

            $schema[$fieldKey] = [
                'name' => $fieldKey,
                'type' => $type,
                'label' => (string)($field['label'] ?? Str::headline($fieldKey)),
                'placeholder' => (string)($field['placeholder'] ?? ''),
                'description' => (string)($field['description'] ?? $field['desc'] ?? ''),
                'default' => $field['default'] ?? $this->defaultForType($type),
                'options' => $options,
                'required' => (bool)($field['required'] ?? false),
            ];
        }

        return $schema;
    }

    /**
     * Trả về giá trị mặc định an toàn theo kiểu dữ liệu của trường cấu hình.
     */
    protected function defaultForType(string $type): mixed
    {
        return match ($type) {
            'boolean', 'switch' => false,
            'number', 'integer', 'float' => 0,
            'json' => [],
            default => '',
        };
    }

    /**
     * Đọc cấu hình thô đã lưu trong bảng v2_plugins cho một mã plugin.
     */
    protected function fetchSavedRawConfig(string $code): array
    {
        try {
            if (!Schema::hasTable('v2_plugins')) {
                return [];
            }
            if (class_exists(\App\Models\Plugin::class)) {
                $model = \App\Models\Plugin::query()->where('code', $code)->first();
                if (!$model) {
                    return [];
                }
                $raw = $model->getRawOriginal('config') ?? $model->config;
            } else {
                $raw = DB::table('v2_plugins')->where('code', $code)->value('config');
            }
            return $this->decodeDbConfig($raw);
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Giải mã cột config từ CSDL (hỗ trợ cả chuỗi JSON lẫn mảng đã cast qua Eloquent).
     */
    public function decodeDbConfig(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            return is_array($decoded) ? $decoded : [];
        }
        return [];
    }

    /**
     * Giải mã giá trị mật khẩu nếu được mã hoá tĩnh bằng vpnSealSecret.
     */
    protected function unsealIfNeeded(string $type, mixed $value): mixed
    {
        if ($type === 'password' && is_string($value) && $value !== '' && function_exists('vpnOpenSecret')) {
            return vpnOpenSecret($value);
        }
        return $value;
    }

    /**
     * Mã hoá giá trị mật khẩu trước khi ghi xuống CSDL bằng vpnSealSecret.
     */
    protected function sealIfNeeded(string $type, mixed $value): mixed
    {
        if ($type === 'password' && is_string($value) && $value !== '' && function_exists('vpnSealSecret')) {
            return vpnSealSecret($value);
        }
        return $value;
    }

    /**
     * Ép kiểu và làm sạch một giá trị cấu hình dựa theo định nghĩa kiểu của lược đồ.
     */
    protected function castValue(string $type, mixed $value, array $fieldSpec = []): mixed
    {
        return match ($type) {
            'boolean', 'switch' => filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (bool)$value,
            'integer' => is_numeric($value) ? (int)$value : (int)($fieldSpec['default'] ?? 0),
            'number', 'float' => is_numeric($value)
                ? (str_contains((string)$value, '.') ? (float)$value : (int)$value)
                : (is_numeric($fieldSpec['default'] ?? null) ? $fieldSpec['default'] : 0),
            'json' => is_array($value)
                ? $value
                : (is_string($value) && $value !== '' ? (json_decode($value, true) ?? []) : []),
            default => is_scalar($value) ? (string)$value : '',
        };
    }

    /**
     * Trả về lược đồ đầy đủ kèm giá trị hiện tại (phục vụ hiển thị form cấu hình trong Admin).
     *
     * @return array<string, array<string, mixed>>
     */
    public function getSchemaWithValues(string $code, ?array $manifest = null, mixed $rawDbConfig = null): array
    {
        $schema = $this->getNormalizedSchema($code, $manifest);
        $saved = $rawDbConfig !== null ? $this->decodeDbConfig($rawDbConfig) : $this->fetchSavedRawConfig($code);

        $result = [];
        foreach ($schema as $key => $spec) {
            $rawVal = array_key_exists($key, $saved) ? $saved[$key] : $spec['default'];
            $unsealed = $this->unsealIfNeeded($spec['type'], $rawVal);
            $val = $this->castValue($spec['type'], $unsealed, $spec);
            $result[$key] = $spec + ['value' => $val];
        }

        return $result;
    }

    /**
     * Trả về mảng phẳng [key => value] đã giải mã và ép kiểu để truyền vào AbstractPlugin::setConfig().
     *
     * @return array<string, mixed>
     */
    public function getResolvedValues(string $code, ?array $manifest = null, mixed $rawDbConfig = null): array
    {
        $withValues = $this->getSchemaWithValues($code, $manifest, $rawDbConfig);
        $resolved = [];
        foreach ($withValues as $key => $item) {
            $resolved[$key] = $item['value'];
        }

        // Giữ lại cả các khoá tuỳ biến bổ sung được lưu trong CSDL (nếu có)
        $saved = $rawDbConfig !== null ? $this->decodeDbConfig($rawDbConfig) : $this->fetchSavedRawConfig($code);
        foreach ($saved as $k => $v) {
            if (!array_key_exists((string)$k, $resolved)) {
                $resolved[(string)$k] = is_string($v) && str_starts_with($v, 'enc:v1:') && function_exists('vpnOpenSecret')
                    ? vpnOpenSecret($v)
                    : $v;
            }
        }

        return $resolved;
    }

    /**
     * Tạo chuỗi JSON mặc định ban đầu khi cài đặt mới một plugin (mã hoá các trường password mặc định nếu có).
     */
    public function buildDefaultStorageJson(string $code, ?array $manifest = null): string
    {
        $schema = $this->getNormalizedSchema($code, $manifest);
        $toStore = [];
        foreach ($schema as $key => $spec) {
            $casted = $this->castValue($spec['type'], $spec['default'], $spec);
            $toStore[$key] = $this->sealIfNeeded($spec['type'], $casted);
        }
        return json_encode($toStore, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
    }

    /**
     * Kiểm tra tính hợp lệ, mã hoá các trường bí mật và lưu cấu hình mới cho plugin vào bảng v2_plugins.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed> Mảng giá trị cấu hình đã lưu và giải quyết
     */
    public function updateConfig(string $code, array $values): array
    {
        if (!Schema::hasTable('v2_plugins')) {
            throw new RuntimeException('Bảng v2_plugins chưa được khởi tạo. Hãy chạy migrate trước.');
        }

        $manifest = $this->readManifest($code);
        if ($manifest === null) {
            throw new InvalidArgumentException("Không tìm thấy cấu hình gốc của plugin '{$code}'.");
        }

        $row = DB::table('v2_plugins')->where('code', $code)->first();
        if (!$row) {
            throw new RuntimeException("Plugin '{$code}' chưa được cài đặt.");
        }

        $schema = $this->getNormalizedSchema($code, $manifest);
        $existingSaved = $this->decodeDbConfig($row->config ?? null);
        $toStore = [];

        foreach ($schema as $key => $spec) {
            $hasIncoming = array_key_exists($key, $values);
            if ($hasIncoming) {
                $incoming = $values[$key];
                // Nếu giao diện gửi đối tượng { value: ... } thì trích lấy value
                if (is_array($incoming) && array_key_exists('value', $incoming) && $spec['type'] !== 'json') {
                    $incoming = $incoming['value'];
                }
                // Nếu là trường mật khẩu và người dùng gửi chuỗi mặt nạ '********' thì giữ nguyên mật khẩu cũ đã lưu
                if ($spec['type'] === 'password' && is_string($incoming) && preg_match('/^\*{6,}$/D', $incoming) && isset($existingSaved[$key])) {
                    $toStore[$key] = $existingSaved[$key];
                    continue;
                }
                $casted = $this->castValue($spec['type'], $incoming, $spec);
            } elseif (array_key_exists($key, $existingSaved)) {
                $unsealed = $this->unsealIfNeeded($spec['type'], $existingSaved[$key]);
                $casted = $this->castValue($spec['type'], $unsealed, $spec);
            } else {
                $casted = $this->castValue($spec['type'], $spec['default'], $spec);
            }

            // Kiểm tra trường bắt buộc
            if ($spec['required'] && ($casted === '' || $casted === null)) {
                throw new InvalidArgumentException("Trường '{$spec['label']}' không được để trống.");
            }

            // Kiểm tra giá trị hợp lệ nếu là kiểu select có danh sách options cố định
            if ($spec['type'] === 'select' && !empty($spec['options']) && $casted !== '') {
                $allowedValues = array_map(static fn(array $o) => (string)$o['value'], $spec['options']);
                if (!in_array((string)$casted, $allowedValues, true)) {
                    throw new InvalidArgumentException("Giá trị của '{$spec['label']}' không nằm trong danh sách cho phép.");
                }
            }

            $toStore[$key] = $this->sealIfNeeded($spec['type'], $casted);
        }

        $json = json_encode($toStore, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        $now = function_exists('lnow') ? lnow() : gmdate('Y-m-d H:i:s');

        DB::table('v2_plugins')->where('code', $code)->update([
            'config' => $json,
            'updated_at' => $now,
        ]);

        return $this->getResolvedValues($code, $manifest, $toStore);
    }
}
