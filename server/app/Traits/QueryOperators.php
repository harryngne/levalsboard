<?php

declare(strict_types=1);

namespace App\Traits;

use Illuminate\Database\Eloquent\Builder;

/**
 * Trait hỗ trợ lọc truy vấn Eloquent động theo phong cách bộ lọc quản trị của Xboard.
 */
trait QueryOperators
{
    /**
     * Áp dụng danh sách điều kiện lọc lên đối tượng Eloquent Builder.
     * Hỗ trợ cả mảng kết hợp đơn giản ['status' => 'active'] và mảng cấu trúc Xboard [['key' => ..., 'condition' => ..., 'value' => ...]].
     *
     * @param Builder<\Illuminate\Database\Eloquent\Model> $query
     * @param array<int|string, mixed>                     $filters
     * @return Builder<\Illuminate\Database\Eloquent\Model>
     */
    public function applyFilters(Builder $query, array $filters): Builder
    {
        return self::applyQueryFilters($query, $filters);
    }

    /**
     * Local scope Eloquent giúp gọi trực tiếp Model::query()->filter($filters).
     *
     * @param Builder<\Illuminate\Database\Eloquent\Model> $query
     * @param array<int|string, mixed>                     $filters
     * @return Builder<\Illuminate\Database\Eloquent\Model>
     */
    public function scopeFilter(Builder $query, array $filters): Builder
    {
        return self::applyQueryFilters($query, $filters);
    }

    /**
     * Thực thi ánh xạ toán tử lọc an toàn lên Builder, chống tiêm SQL qua tên cột.
     *
     * @param Builder<\Illuminate\Database\Eloquent\Model> $query
     * @param array<int|string, mixed>                     $filters
     * @return Builder<\Illuminate\Database\Eloquent\Model>
     */
    public static function applyQueryFilters(Builder $query, array $filters): Builder
    {
        foreach ($filters as $fieldKey => $rule) {
            // Cấu trúc điều kiện chi tiết kiểu Xboard: ['key' => 'email', 'condition' => 'like', 'value' => 'abc']
            if (is_int($fieldKey) && is_array($rule)) {
                $col = (string) ($rule['key'] ?? $rule['field'] ?? '');
                $cond = strtolower(trim((string) ($rule['condition'] ?? $rule['op'] ?? '=')));
                $val = $rule['value'] ?? null;

                if (!self::isSafeFilterColumn($col)) {
                    continue;
                }

                self::applySingleOperator($query, $col, $cond, $val);
                continue;
            }

            // Cấu trúc mảng kết hợp rút gọn: ['status' => 'active', 'plan_id' => [1, 2]]
            if (is_string($fieldKey) && self::isSafeFilterColumn($fieldKey)) {
                if ($rule === null || $rule === '') {
                    continue;
                }
                if (is_array($rule) && array_key_exists('op', $rule)) {
                    self::applySingleOperator($query, $fieldKey, strtolower((string) $rule['op']), $rule['value'] ?? null);
                } elseif (is_array($rule)) {
                    $query->whereIn($fieldKey, array_values($rule));
                } else {
                    $query->where($fieldKey, '=', $rule);
                }
            }
        }

        return $query;
    }

    /**
     * Kiểm tra tên cột chỉ chứa chữ cái, chữ số, dấu gạch dưới và dấu chấm hợp lệ.
     */
    private static function isSafeFilterColumn(string $column): bool
    {
        return $column !== '' && preg_match('/^[a-zA-Z_][a-zA-Z0-9_.]*$/D', $column) === 1;
    }

    /**
     * Áp dụng một toán tử đơn lẻ lên câu truy vấn.
     *
     * @param Builder<\Illuminate\Database\Eloquent\Model> $query
     */
    private static function applySingleOperator(Builder $query, string $column, string $operator, mixed $value): void
    {
        match ($operator) {
            'like', '模糊', 'contains' => $query->where($column, 'LIKE', '%' . str_replace(['%', '_'], ['\\%', '\\_'], (string) $value) . '%'),
            'starts_with' => $query->where($column, 'LIKE', str_replace(['%', '_'], ['\\%', '\\_'], (string) $value) . '%'),
            'ends_with' => $query->where($column, 'LIKE', '%' . str_replace(['%', '_'], ['\\%', '\\_'], (string) $value)),
            '=', 'eq', '等于' => $query->where($column, '=', $value),
            '!=', '<>', 'neq', '不等于' => $query->where($column, '!=', $value),
            '>', 'gt' => $query->where($column, '>', $value),
            '>=', 'gte' => $query->where($column, '>=', $value),
            '<', 'lt' => $query->where($column, '<', $value),
            '<=', 'lte' => $query->where($column, '<=', $value),
            'in', '包含' => is_array($value)
                ? $query->whereIn($column, array_values($value))
                : $query->whereIn($column, array_filter(array_map('trim', explode(',', (string) $value)), static fn (string $v): bool => $v !== '')),
            'not_in', '不包含' => is_array($value)
                ? $query->whereNotIn($column, array_values($value))
                : $query->whereNotIn($column, array_filter(array_map('trim', explode(',', (string) $value)), static fn (string $v): bool => $v !== '')),
            'between' => is_array($value) && count($value) >= 2
                ? $query->whereBetween($column, [array_values($value)[0], array_values($value)[1]])
                : null,
            'null', 'is_null', '为空' => $query->whereNull($column),
            'not_null', 'is_not_null', '不为空' => $query->whereNotNull($column),
            default => $query->where($column, '=', $value),
        };
    }
}
