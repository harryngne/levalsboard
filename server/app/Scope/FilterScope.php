<?php

declare(strict_types=1);

namespace App\Scope;

use App\Traits\QueryOperators;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Phạm vi truy vấn hỗ trợ lọc động theo tham số bộ lọc trên Eloquent Builder.
 */
class FilterScope implements Scope
{
    /**
     * Khởi tạo phạm vi với mảng điều kiện lọc mặc định (nếu có).
     *
     * @param array<int|string, mixed> $filters
     */
    public function __construct(private readonly array $filters = [])
    {
    }

    /**
     * Áp dụng danh sách điều kiện lọc sẵn có vào truy vấn.
     *
     * @param Builder<Model> $builder
     */
    public function apply(Builder $builder, Model $model): void
    {
        if ($this->filters !== []) {
            QueryOperators::applyQueryFilters($builder, $this->filters);
        }
    }

    /**
     * Mở rộng Builder với phương thức macro withFilters() tiện dụng.
     *
     * @param Builder<Model> $builder
     */
    public function extend(Builder $builder): void
    {
        $builder->macro('withFilters', static function (Builder $builder, array $filters): Builder {
            return QueryOperators::applyQueryFilters($builder, $filters);
        });
    }
}
