<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Khách hàng (bảng pt_accounts) — tương ứng App\Models\User (v2_user) của Xboard.
 * Phần proxy (uuid, lưu lượng, hạn dùng, giới hạn tốc độ / thiết bị) nằm ở px_users, nối qua px_user_id (→ pxUser()).
 * Logic app đọc ghi bằng PDO trong app/Core; model này dùng cho factory, seeder, tinker và báo cáo.
 *
 * @property int $id
 * @property string $email                email đã chuẩn hoá (normalizeEmail)
 * @property string|null $pass_hash       bcrypt; hoặc hash kiểu cũ khi pass_algo có giá trị
 * @property string|null $pass_algo       md5 | sha256 | md5salt | sha256salt (chuyển từ Xboard / V2Board) — đăng nhập đúng thì tự đổi sang bcrypt
 * @property string|null $pass_salt
 * @property int|null $px_user_id         người dùng proxy
 * @property int|null $plan_id            gói đang dùng
 * @property int $balance                 số dư (đơn vị nhỏ nhất của tiền tệ)
 * @property int $commission              hoa hồng chưa rút
 * @property int|null $comm_rate          tỉ lệ hoa hồng riêng (%), null = theo cài đặt chung
 * @property int $comm_type               0 = theo cài đặt chung, 1 = mọi đơn, 2 = chỉ đơn đầu (COMMISSION_TYPE_*)
 * @property int|null $discount           chiết khấu riêng (%)
 * @property int|null $invited_by         người mời
 * @property bool $auto_renew
 * @property bool $remind_expire
 * @property bool $remind_traffic
 * @property string|null $tg_id           Telegram ID
 * @property string $status               active | banned
 * @property string $role                 user | staff | admin
 * @property string|null $remarks         ghi chú của admin
 * @property string|null $last_login_at
 * @property string $created_at
 * @property string $updated_at
 *
 * @property-read PtAccount|null $inviter
 * @property-read PtPlan|null $plan
 * @property-read PxUser|null $pxUser
 */
class PtAccount extends Model
{
    use HasFactory;

    protected $table = 'pt_accounts';
    public $timestamps = false;
    protected $guarded = ['id'];
    protected $hidden = ['pass_hash', 'pass_salt'];
    protected $casts = [
        'balance' => 'integer', 'commission' => 'integer', 'comm_rate' => 'integer', 'comm_type' => 'integer', 'discount' => 'integer',
        'auto_renew' => 'boolean', 'remind_expire' => 'boolean', 'remind_traffic' => 'boolean', 'notify_login' => 'boolean',
    ];

    public const COMMISSION_TYPE_SYSTEM = 0;
    public const COMMISSION_TYPE_PERIOD = 1;
    public const COMMISSION_TYPE_ONETIME = 2;

    protected function email(): Attribute
    {
        return Attribute::make(set: fn (string $value) => self::normalizeEmail($value));
    }

    /** Chuẩn hoá email giống Xboard (dùng chung hàm ptEmailNorm của app) */
    public static function normalizeEmail(string $email): string
    {
        return function_exists('ptEmailNorm') ? ptEmailNorm($email) : mb_strtolower(trim($email), 'UTF-8');
    }

    public function scopeByEmail(Builder $query, string $email): Builder
    {
        return $query->where('email', self::normalizeEmail($email));
    }

    public function scopeActive(Builder $query): Builder { return $query->where('status', 'active'); }
    public function scopeAdmins(Builder $query): Builder { return $query->where('role', 'admin'); }

    public function inviter(): BelongsTo { return $this->belongsTo(self::class, 'invited_by'); }
    public function invitees(): HasMany { return $this->hasMany(self::class, 'invited_by'); }
    public function plan(): BelongsTo { return $this->belongsTo(PtPlan::class, 'plan_id'); }
    public function pxUser(): BelongsTo { return $this->belongsTo(PxUser::class, 'px_user_id'); }
    public function codes(): HasMany { return $this->hasMany(PtInvite::class, 'account_id'); }
    public function orders(): HasMany { return $this->hasMany(PtOrder::class, 'account_id'); }
    public function tickets(): HasMany { return $this->hasMany(PtTicket::class, 'account_id'); }

    public function isAdmin(): bool { return $this->role === 'admin'; }
    public function isStaff(): bool { return in_array($this->role, ['admin', 'staff'], true); }
    public function isBanned(): bool { return $this->status !== 'active'; }

    /** Đang dùng được dịch vụ: không bị khoá, có gói, chưa hết hạn */
    public function isActive(): bool
    {
        $u = $this->pxUser;
        return !$this->isBanned() && $this->plan_id !== null && $u !== null && (bool)$u->enabled
            && ($u->expired_at === null || strtotime($u->expired_at . ' UTC') > time());
    }

    /** Dùng được và còn lưu lượng */
    public function isAvailable(): bool { return $this->isActive() && ($this->pxUser?->getRemainingTraffic() ?? 0) > 0; }

    public function getTotalUsedTraffic(): int { return $this->pxUser?->getTotalUsedTraffic() ?? 0; }
    public function getRemainingTraffic(): int { return $this->pxUser?->getRemainingTraffic() ?? 0; }
    public function getTrafficUsagePercentage(): float { return $this->pxUser?->getTrafficUsagePercentage() ?? 0.0; }

    /** Link đăng ký (sub) — giống thuộc tính subscribe_url của Xboard */
    public function getSubscribeUrlAttribute(): ?string
    {
        $t = $this->pxUser?->token;
        return $t && function_exists('pxSubUrl') ? pxSubUrl($t) : null;
    }
}
