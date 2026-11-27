<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Người dùng proxy (bảng px_users) — phần "node" của v2_user Xboard: uuid, token sub, lưu lượng (byte), hạn dùng, giới hạn.
 *
 * @property int $id
 * @property string $uuid
 * @property string $token
 * @property int|null $group_id
 * @property int $transfer_enable     tổng lưu lượng (byte), 0 = không giới hạn
 * @property int $u
 * @property int $d
 * @property int $addon               phần mua thêm trong kỳ (byte)
 * @property string|null $expired_at
 * @property int $speed_limit         Mbps, 0 = không giới hạn
 * @property int $device_limit        0 = không giới hạn
 * @property int $reset_day           ngày đặt lại lưu lượng (0 = không)
 * @property int $reset_month         0 = hằng tháng, 1–12 = hằng năm vào tháng đó
 * @property int $reset_count         số lần đã đặt lại
 * @property string|null $last_reset_at
 * @property bool $enabled
 */
class PxUser extends Model
{
    use HasFactory;

    protected $table = 'px_users';
    public $timestamps = false;
    protected $guarded = ['id'];
    protected $casts = ['enabled' => 'boolean', 'transfer_enable' => 'integer', 'u' => 'integer', 'd' => 'integer', 'addon' => 'integer', 'reset_count' => 'integer'];

    public function account(): HasOne { return $this->hasOne(PtAccount::class, 'px_user_id'); }
    public function group(): BelongsTo { return $this->belongsTo(PxGroup::class, 'group_id'); }
    public function stat(): HasMany { return $this->hasMany(PxStat::class, 'user_id'); }
    public function trafficResetLogs(): HasMany { return $this->hasMany(PxResetLog::class, 'user_id'); }

    public function getTotalUsedTraffic(): int { return (int)$this->u + (int)$this->d; }
    public function getRemainingTraffic(): int { return (int)$this->transfer_enable <= 0 ? PHP_INT_MAX : max(0, (int)$this->transfer_enable - $this->getTotalUsedTraffic()); }
    public function getTrafficUsagePercentage(): float { $t = (int)$this->transfer_enable; return $t <= 0 ? 0.0 : min(100, $this->getTotalUsedTraffic() / $t * 100); }

    /** Đến lúc đặt lại lưu lượng chưa (theo lịch của app) */
    public function shouldResetTraffic(): bool
    {
        if (!function_exists('pxNextReset') || !$this->reset_day) return false;
        $n = pxNextReset(['reset_day' => $this->reset_day, 'reset_month' => $this->reset_month, 'last_reset_at' => $this->last_reset_at]);
        return $n !== null && strtotime(str_replace(['T', 'Z'], [' ', ''], (string)$n) . ' UTC') <= time();
    }
}
