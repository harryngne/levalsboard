<?php

declare(strict_types=1);

namespace App\Scope;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Phạm vi truy vấn chỉ lấy các bản ghi đang kích hoạt / hiển thị.
 */
class ActiveScope implements Scope
{
    /**
     * Khởi tạo phạm vi với tên cột và giá trị kích hoạt tuỳ chỉnh.
     */
    public function __construct(
        private readonly string $column = 'enabled',
        private readonly mixed $activeValue = 1
    ) {
    }

    /**
     * Áp dụng điều kiện lọc bản ghi đang hoạt động vào câu truy vấn.
     *
     * @param Builder<Model> $builder
     */
    public function apply(Builder $builder, Model $model): void
    {
        $col = method_exists($model, 'getActiveColumn')
            ? (string) $model->getActiveColumn()
            : $this->column;

        $val = method_exists($model, 'getActiveValue')
            ? $model->getActiveValue()
            : $this->activeValue;

        $builder->where($model->qualifyColumn($col), '=', $val);
    }

    /**
     * Mở rộng Builder với phương thức withInactive() để bỏ qua phạm vi khi cần lấy toàn bộ bản ghi.
     *
     * @param Builder<Model> $builder
     */
    public function extend(Builder $builder): void
    {
        $builder->macro('withInactive', function (Builder $builder): Builder {
            return $builder->withoutGlobalScope($this);
        });
    }
}
