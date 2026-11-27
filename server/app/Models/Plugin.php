<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\HasPluginConfig;
use App\Traits\QueryOperators;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Thực thể Plugin mở rộng (bảng `v2_plugins`) tương thích kiến trúc Plugin của Xboard.
 *
 * @property int                        $id
 * @property string                     $code
 * @property string                     $name
 * @property string                     $version
 * @property string                     $type
 * @property bool                       $is_enabled
 * @property array<string, mixed>       $config
 * @property \Illuminate\Support\Carbon|string|null $installed_at
 * @property \Illuminate\Support\Carbon|string|null $created_at
 * @property \Illuminate\Support\Carbon|string|null $updated_at
 */
class Plugin extends Model
{
    use HasPluginConfig;
    use QueryOperators;

    public const TYPE_FEATURE = 'feature';
    public const TYPE_PAYMENT = 'payment';
    public const TYPE_AUTH = 'auth';
    public const TYPE_NOTIFY = 'notify';

    /**
     * Danh sách mã các plugin cốt lõi được bảo vệ (không cho phép xoá khỏi hệ thống).
     *
     * @var array<int, string>
     */
    public const PROTECTED_PLUGINS = [
        'telegram',
        'epay',
        'welcome_gift',
        'sub_customizer',
        'anti_abuse',
    ];

    protected $table = 'v2_plugins';

    protected $guarded = ['id'];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'is_enabled' => 'boolean',
        'installed_at' => 'datetime',
    ];

    /**
     * Kiểm tra plugin hiện tại có nằm trong danh sách plugin lõi được bảo vệ hay không.
     */
    public function isProtected(): bool
    {
        return in_array((string) $this->code, self::PROTECTED_PLUGINS, true);
    }

    /**
     * Phạm vi lọc các plugin đang được kích hoạt.
     *
     * @param Builder<self> $query
     * @return Builder<self>
     */
    public function scopeEnabled(Builder $query): Builder
    {
        return $query->where('is_enabled', true);
    }

    /**
     * Phạm vi lọc plugin theo phân loại (`feature`, `payment`, `auth`, `notify`).
     *
     * @param Builder<self> $query
     * @return Builder<self>
     */
    public function scopeOfType(Builder $query, string $type): Builder
    {
        return $query->where('type', $type);
    }
}
