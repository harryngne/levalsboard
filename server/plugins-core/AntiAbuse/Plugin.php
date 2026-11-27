<?php

declare(strict_types=1);

namespace Plugin\AntiAbuse;

use App\Services\Plugin\AbstractPlugin;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Plugin tích hợp sẵn: Chống lạm dụng đăng ký hàng loạt & dò mật khẩu.
 * Lắng nghe `user.register.before` và `user.login.before`, ngắt luồng bằng `intercept()` khi phát hiện vi phạm.
 */
class Plugin extends AbstractPlugin
{
    /**
     * Đăng ký các cổng kiểm duyệt trước khi đăng ký và trước khi đăng nhập.
     */
    public function boot(): void
    {
        $this->listen('user.register.before', [$this, 'checkBeforeRegister'], 5);
        $this->listen('user.login.before', [$this, 'checkBeforeLogin'], 5);
    }

    /**
     * Kiểm tra điều kiện chống lạm dụng trước khi cho phép đăng ký tài khoản mới.
     */
    public function checkBeforeRegister(mixed $payload = null, ?string $ip = null): void
    {
        $email = is_string($payload)
            ? trim($payload)
            : trim((string)(data_get($payload, 'email') ?? (function_exists('input') ? (input()['email'] ?? '') : request()->input('email', ''))));

        $clientIp = $ip ?: $this->resolveClientIp($payload);

        // 1. Kiểm tra danh sách đen IP / CIDR
        if ($clientIp !== '' && $this->isIpBlocked($clientIp)) {
            $this->denyRequest('Địa chỉ IP của bạn không được phép đăng ký tài khoản.', 403);
        }

        // 2. Kiểm tra bí danh dấu cộng (+alias) trong phần tên email
        if ($email !== '' && (bool)$this->getConfig('block_plus_alias', false)) {
            $localPart = explode('@', $email)[0] ?? '';
            if (str_contains($localPart, '+')) {
                $this->denyRequest('Không hỗ trợ đăng ký bằng địa chỉ email phụ chứa dấu cộng (+).', 422);
            }
        }

        // 3. Kiểm tra các mẫu Regex Email bị cấm
        if ($email !== '' && $this->isEmailMatchingBlockedPatterns($email)) {
            $this->denyRequest('Định dạng hoặc tên miền email này không được chấp nhận đăng ký.', 422);
        }

        // 4. Kiểm tra số lượng tài khoản đã tạo từ cùng IP trong 1 giờ gần nhất
        $maxPerHour = max(0, (int)$this->getConfig('max_reg_per_hour', 5));
        if ($maxPerHour > 0 && $clientIp !== '' && !in_array($clientIp, ['127.0.0.1', '::1'], true)) {
            $count = $this->countRecentRegistrationsByIp($clientIp);
            if ($count >= $maxPerHour) {
                $this->denyRequest('Quá giới hạn số lần đăng ký từ mạng của bạn trong 1 giờ qua. Vui lòng thử lại sau.', 429);
            }
        }
    }

    /**
     * Kiểm tra danh sách cấm IP và tốc độ thử đăng nhập trước khi xử lý xác thực.
     */
    public function checkBeforeLogin(mixed $payload = null, ?string $ip = null): void
    {
        $clientIp = $ip ?: $this->resolveClientIp($payload);
        if ($clientIp === '' || in_array($clientIp, ['127.0.0.1', '::1'], true)) {
            return;
        }

        if ($this->isIpBlocked($clientIp)) {
            $this->denyRequest('Địa chỉ IP của bạn đang nằm trong danh sách hạn chế truy cập.', 403);
        }

        $maxLogin10m = max(0, (int)$this->getConfig('max_login_attempts_10m', 30));
        if ($maxLogin10m > 0) {
            try {
                $bucket = 'plugin:anti_abuse:login:' . $clientIp . ':' . intdiv(time(), 600);
                Cache::add($bucket, 0, 660);
                $attempts = (int)Cache::increment($bucket);
                if ($attempts > $maxLogin10m) {
                    $this->denyRequest('Quá nhiều lần thử đăng nhập liên tiếp. Vui lòng đợi 10 phút.', 429);
                }
            } catch (Throwable) {
            }
        }
    }

    /**
     * Đối chiếu email với các dòng biểu thức chính quy hoặc đuôi tên miền bị chặn.
     */
    protected function isEmailMatchingBlockedPatterns(string $email): bool
    {
        $raw = (string)$this->getConfig('blocked_email_regex', '');
        if (trim($raw) === '') {
            return false;
        }

        $lines = preg_split('/\r?\n/', $raw) ?: [];
        foreach ($lines as $line) {
            $pattern = trim($line);
            if ($pattern === '' || str_starts_with($pattern, '#')) {
                continue;
            }

            // Nếu quản trị viên nhập sẵn dấu phân cách regex /.../i thì chạy trực tiếp, ngược lại bọc mẫu an toàn
            $isWrappedRegex = strlen($pattern) >= 3 && $pattern[0] === '/' && strrpos($pattern, '/') > 0;
            $regex = $isWrappedRegex ? $pattern : '/' . str_replace('/', '\/', $pattern) . '/i';

            if (@preg_match($regex, $email) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Kiểm tra một địa chỉ IP có khớp với danh sách IP đơn lẻ hoặc dải mạng CIDR bị chặn hay không.
     */
    public function isIpBlocked(string $ip): bool
    {
        $raw = (string)$this->getConfig('blocked_ips', '');
        if (trim($raw) === '') {
            return false;
        }

        $rules = preg_split('/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($rules as $rule) {
            $rule = trim($rule);
            if ($rule === '' || str_starts_with($rule, '#')) {
                continue;
            }
            if (!str_contains($rule, '/')) {
                if (strcasecmp($ip, $rule) === 0) {
                    return true;
                }
                continue;
            }
            if ($this->cidrMatch($ip, $rule)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Kiểm tra IP (IPv4 hoặc IPv6) nằm trong dải CIDR.
     */
    protected function cidrMatch(string $ip, string $cidr): bool
    {
        if (function_exists('ipInNet')) {
            return ipInNet($ip, $cidr);
        }

        $parts = explode('/', $cidr, 2);
        if (count($parts) !== 2 || !is_numeric($parts[1])) {
            return false;
        }

        $ipBin = @inet_pton($ip);
        $netBin = @inet_pton($parts[0]);
        if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) {
            return false;
        }

        $maxBits = strlen($ipBin) * 8;
        $prefixBits = max(0, min($maxBits, (int)$parts[1]));
        $fullBytes = intdiv($prefixBits, 8);
        $remBits = $prefixBits % 8;

        if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($netBin, 0, $fullBytes)) {
            return false;
        }
        if ($remBits === 0) {
            return true;
        }

        $mask = (0xff << (8 - $remBits)) & 0xff;
        return (ord($ipBin[$fullBytes]) & $mask) === (ord($netBin[$fullBytes]) & $mask);
    }

    /**
     * Đếm số tài khoản đã tạo từ cùng IP trong vòng 1 giờ qua (trong bảng `pt_accounts`).
     */
    protected function countRecentRegistrationsByIp(string $ip): int
    {
        try {
            if (!Schema::hasTable('pt_accounts')) {
                return 0;
            }
            $since = gmdate('Y-m-d H:i:s', time() - 3600);
            return (int)DB::table('pt_accounts')
                ->where('reg_ip', $ip)
                ->where('created_at', '>=', $since)
                ->count();
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * Lấy địa chỉ IP thực của khách từ payload truyền vào hoặc hàm hệ thống `clientIp()`.
     */
    protected function resolveClientIp(mixed $payload): string
    {
        $fromPayload = is_array($payload) || is_object($payload) ? (string)(data_get($payload, 'ip') ?? '') : '';
        if ($fromPayload !== '') {
            return $fromPayload;
        }
        if (function_exists('clientIp')) {
            return clientIp();
        }
        return (string)request()->ip();
    }

    /**
     * Ngắt yêu cầu hiện tại với thông báo tuỳ chỉnh và mã lỗi HTTP tương ứng.
     */
    protected function denyRequest(string $reason, int $status = 403): never
    {
        $custom = trim((string)$this->getConfig('reject_message', ''));
        $msg = $custom !== '' ? $custom : $reason;

        $response = new JsonResponse([
            'error' => [
                'code' => 'anti_abuse',
                'message' => $msg,
            ],
            'message' => $msg,
        ], $status);
        $response->setEncodingOptions(JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $this->intercept($response);
    }
}
