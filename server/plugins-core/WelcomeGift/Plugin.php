<?php

declare(strict_types=1);

namespace Plugin\WelcomeGift;

use App\Services\Plugin\AbstractPlugin;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Plugin tích hợp sẵn: Tặng tiền thưởng ví, cấp lưu lượng dùng thử và gửi thông báo chào mừng cho tài khoản mới.
 * Lắng nghe sự kiện: `user.register.after`.
 */
class Plugin extends AbstractPlugin
{
    /**
     * Đăng ký lắng nghe sự kiện sau khi khách hàng tạo tài khoản thành công.
     */
    public function boot(): void
    {
        $this->listen('user.register.after', [$this, 'grantWelcomePackage'], 25);
    }

    /**
     * Cấp quà tặng chào mừng cho người dùng vừa đăng ký (có kiểm tra chống cấp trùng lặp).
     */
    public function grantWelcomePackage(mixed $user): void
    {
        try {
            $accountId = (int)(is_numeric($user) ? $user : (data_get($user, 'id') ?? 0));
            if ($accountId <= 0) {
                return;
            }

            // Khoá chống chạy lặp trên cùng một tài khoản mới
            $idemKey = 'plugin:welcome_gift:granted:' . $accountId;
            if (!Cache::add($idemKey, 1, 86400)) {
                return;
            }

            $account = function_exists('ptAcc')
                ? ptAcc($accountId)
                : (array)(DB::table('pt_accounts')->where('id', $accountId)->first() ?? []);
            if (empty($account)) {
                return;
            }

            $now = function_exists('lnow') ? lnow() : gmdate('Y-m-d H:i:s');
            $bonusBalance = max(0, (int)$this->getConfig('bonus_balance', 0));
            $trialHours = max(0, (int)$this->getConfig('trial_hours', 0));
            $trialGb = max(0.0, (float)$this->getConfig('trial_gb', 0));

            // 1. Cộng tiền thưởng vào ví và ghi sổ cái pt_ledger
            if ($bonusBalance > 0) {
                if (function_exists('ptLedger')) {
                    ptLedger($accountId, $bonusBalance, 'bonus', 'Quà chào mừng thành viên mới (WelcomeGift)');
                } else {
                    DB::table('pt_accounts')->where('id', $accountId)->increment('balance', $bonusBalance, ['updated_at' => $now]);
                    $newBal = (int)DB::table('pt_accounts')->where('id', $accountId)->value('balance');
                    DB::table('pt_ledger')->insert([
                        'account_id' => $accountId,
                        'delta' => $bonusBalance,
                        'balance' => $newBal,
                        'kind' => 'bonus',
                        'note' => 'Quà chào mừng thành viên mới (WelcomeGift)',
                        'created_at' => $now,
                    ]);
                }
            }

            // 2. Cấp gói lưu lượng dùng thử nếu tài khoản chưa mua gói trả phí
            if ($trialHours > 0 && $trialGb > 0 && empty($account['plan_id'])) {
                $groupId = max(1, (int)$this->getConfig('trial_group_id', 1));
                $deviceLimit = max(0, (int)$this->getConfig('trial_device_limit', 2));
                $speedLimit = max(0, (int)$this->getConfig('trial_speed_limit', 100));
                $bytes = (int)round($trialGb * 1073741824);
                $expiredAt = gmdate('Y-m-d H:i:s', time() + $trialHours * 3600);

                if (function_exists('ptPxEnsure')) {
                    $pxUser = ptPxEnsure($account);
                    $pxId = (int)($pxUser['id'] ?? 0);
                } else {
                    $pxId = (int)($account['px_user_id'] ?? 0);
                    if ($pxId <= 0) {
                        $uuid = sprintf(
                            '%04x%04x-%04x-4%03x-%04x-%04x%04x%04x',
                            random_int(0, 0xffff),
                            random_int(0, 0xffff),
                            random_int(0, 0xffff),
                            random_int(0, 0x0fff),
                            random_int(0, 0x3fff) | 0x8000,
                            random_int(0, 0xffff),
                            random_int(0, 0xffff),
                            random_int(0, 0xffff)
                        );
                        $pxId = (int)DB::table('px_users')->insertGetId([
                            'name' => mb_substr((string)($account['email'] ?? 'user'), 0, 80),
                            'uuid' => $uuid,
                            'token' => bin2hex(random_bytes(16)),
                            'transfer_enable' => 0,
                            'expired_at' => $expiredAt,
                            'enabled' => 1,
                            'note' => 'welcome_gift #' . $accountId,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                        DB::table('pt_accounts')->where('id', $accountId)->update(['px_user_id' => $pxId]);
                    }
                }

                if ($pxId > 0) {
                    DB::table('px_users')->where('id', $pxId)->update([
                        'group_id' => $groupId,
                        'transfer_enable' => $bytes,
                        'expired_at' => $expiredAt,
                        'device_limit' => $deviceLimit,
                        'speed_limit' => $speedLimit,
                        'enabled' => 1,
                        'updated_at' => $now,
                    ]);
                    if (function_exists('pxUsersTouched')) {
                        pxUsersTouched();
                    }
                }
            }

            // 3. Ghi thông báo chào mừng vào bảng pt_notifs của khách hàng
            $noticeBody = trim((string)$this->getConfig('welcome_notice', ''));
            if ($noticeBody !== '') {
                $title = trim((string)$this->getConfig('welcome_title', '🎁 Quà chào mừng thành viên mới')) ?: 'Quà chào mừng';
                $bonusFormatted = function_exists('ptMoney') ? ptMoney($bonusBalance) : (string)$bonusBalance;
                $renderedBody = strtr($noticeBody, [
                    '{email}' => (string)($account['email'] ?? ''),
                    '{bonus}' => $bonusFormatted,
                    '{hours}' => (string)$trialHours,
                    '{gb}' => rtrim(rtrim(number_format($trialGb, 2, '.', ''), '0'), '.'),
                ]);

                DB::table('pt_notifs')->insert([
                    'account_id' => $accountId,
                    'kind' => 'gift',
                    'title' => mb_substr($title, 0, 160),
                    'body' => $renderedBody,
                    'read_at' => null,
                    'created_at' => $now,
                ]);
            }
        } catch (Throwable $e) {
            Log::warning('[Plugin\WelcomeGift] Lỗi khi cấp quà chào mừng: ' . $e->getMessage());
        }
    }
}
