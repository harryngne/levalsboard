<?php

declare(strict_types=1);

namespace App\Scope;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Phạm vi truy vấn tự động sắp xếp bản ghi theo cột thứ tự ưu tiên (mặc định là `sort` tăng dần).
 */
class SortedScope implements Scope
{
    /**
     * Khởi tạo phạm vi sắp xếp với tên cột và chiều sắp xếp.
     */
    public function __construct(
        private readonly string $column = 'sort',
        private readonly string $direction = 'asc'
    ) {
    }

    /**
     * Áp dụng mệnh đề ORDER BY mặc định nếu truy vấn chưa tự chỉ định thứ tự.
     *
     * @param Builder<Model> $builder
     */
    public function apply(Builder $builder, Model $model): void
    {
        if (!empty($builder->getQuery()->orders)) {
            return;
        }

        $col = method_exists($model, 'getSortColumn')
            ? (string) $model->getSortColumn()
            : $this->column;

        $dir = strtolower($this->direction) === 'desc' ? 'desc' : 'asc';
        $builder->orderBy($model->qualifyColumn($col), $dir);

        if ($model->getKeyName() !== '' && $model->getKeyName() !== $col) {
            $builder->orderBy($model->getQualifiedKeyName(), 'asc');
        }
    }

    /**
     * Mở rộng Builder với phương thức withoutSorting() để bỏ sắp xếp mặc định.
     *
     * @param Builder<Model> $builder
     */
    public function extend(Builder $builder): void
    {
        $builder->macro('withoutSorting', function (Builder $builder): Builder {
            return $builder->withoutGlobalScope($this);
        });
    }
}
