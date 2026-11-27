<?php
/* Lõi chung trích tự động từ Sweetgram (extract.php) — các hàm VPN cần. */
declare(strict_types=1);

/* ---- từ kernel.php ---- */
/** Việc chậm (gửi thông báo, tra tên địa điểm…) làm SAU khi đã trả lời trình duyệt — Laravel defer() (chạy được với Octane) */
/** 2.0 · Có hàng đợi Redis (Horizon) không — QUEUE_CONNECTION=redis. Không có thì việc nền chạy sau khi trả lời (deferAfter) như trước */
function vpnQueue(): bool { static $q = null; if (!empty($GLOBALS['__px_no_queue'])) return false; return $q ??= (config('queue.default') === 'redis'); }
/** Đưa job vào hàng đợi; Redis lỗi thì chạy $fallback sau khi trả lời để không mất việc */
function vpnDispatch(object $job, callable $fallback): void {
    if (vpnQueue()) { try { dispatch($job); return; } catch (\Throwable $e) { error_log('[vpn] hàng đợi lỗi, chạy trực tiếp: ' . $e->getMessage()); } }
    deferAfter($fallback);
}
function deferAfter(callable $f): void {
    \Illuminate\Support\defer(function () use ($f) {
        try { $f(); } catch (Throwable $e) { error_log('[vpn] sau phản hồi: ' . $e->getMessage()); }
    });
}
/** Trả JSON và dừng xử lý yêu cầu (ném ApiResponse — bộ điều khiển bắt lại; không dùng exit vì Octane giữ tiến trình sống) */
function out($data, int $code = 200): never {
    $res = new \Illuminate\Http\JsonResponse($data, $code, [], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE);
    $res->headers->set('Cache-Control', 'no-store');
    jsonGuard($res);
    throw new \App\Core\ApiResponse($res);
}
function fail(string $msg, int $code = 400): never { out(['error' => $msg], $code); }
/** JSON không bao giờ được trình duyệt hiểu là trang web: chặn chạy script dù dữ liệu có chứa thẻ HTML */
function jsonGuard(\Symfony\Component\HttpFoundation\Response $res): void {
    $res->headers->set('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'; sandbox");
    $res->headers->set('Cross-Origin-Resource-Policy', 'same-origin');
}
/** Thay cho session_write_close(): yêu cầu chỉ đọc (vd. long-poll) không ghi đè phiên khi kết thúc */
function session_write_close_compat(): void { \App\Core\SessionBag::readOnly(); }
function sessRegenerate(): void { \App\Core\SessionBag::regenerate(); }
function lnow(): string { return gmdate('Y-m-d H:i:s'); }
function iso(?string $t): ?string { return $t ? str_replace(' ', 'T', $t) . 'Z' : null; }
function fromIso(string $s): ?string { $t = strtotime($s); return $t ? gmdate('Y-m-d H:i:s', $t) : null; }
function input(): array {
    $rq = &rq();
    if (isset($rq['input'])) return $rq['input'];
    $req = request();
    $ct = (string)$req->headers->get('Content-Type', '');
    return $rq['input'] = stripos($ct, 'application/json') !== false
        ? (json_decode($req->getContent() ?: '[]', true) ?: [])
        : $req->request->all();
}
function lstr(string $key, int $max): string {
    $v = trim(mb_scrub((string)(input()[$key] ?? ''), 'UTF-8'));   // bỏ byte UTF-8 hỏng
    // Bỏ ký tự điều khiển và ký tự đảo chiều chữ (dùng để giả mạo tên / che giấu liên kết)
    $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{202A}-\x{202E}\x{2066}-\x{2069}\x{200E}\x{200F}]/u', '', $v) ?? '';
    return mb_substr($v, 0, $max);
}
function int_in(string $key): int { return (int)(input()[$key] ?? 0); }
/** Người đang thao tác trong trang quản trị (user Sweetgram, hoặc "khách:email" với admin cổng khách) */
function adminActor(): string { return (string)(me() ?: ($GLOBALS['ADMIN_ACTOR'] ?? '')); }
function requirePost(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('Sai phương thức.', 405);
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $token)) fail('Phiên làm việc đã hết hạn, hãy tải lại trang.', 403);
    checkOrigin();
}
function isMysql(): bool { global $CFG; return $CFG['db_driver'] === 'mysql'; }
/** Danh sách mọi khoá cấu hình nhạy cảm trong bảng `settings` bắt buộc mã hoá tĩnh (Encryption at Rest) bằng APP_KEY */
function vpnSecretSettingKeys(): array {
    static $map = null;
    if ($map !== null) return $map;
    $keys = [
        'px_token', 'px_ddns_key', 'px_ddns_secret', 'pt_tg_secret',
        'pt_captcha_secret', 'pt_tg_token', 'pt_smtp_pass', 'pt_mail_key', 'pt_mail_secret',
        'pt_jp_key', 'pt_jp_privkey', 'pt_ai_key', 'pt_ai_secret',
        'pt_discord_webhook', 'pt_slack_webhook', 'pt_discord_bot', 'pt_slack_bot', 'pt_oa_discord_secret',
        'pt_sepay_key', 'pt_casso_token', 'pt_pay2s_token', 'pt_np_key', 'pt_np_ipn',
        'pt_stripe_sk', 'pt_stripe_whsec', 'pt_epay_key', 'pt_cb_key', 'pt_cb_secret', 'pt_pp_secret',
        'pt_btcpay_key', 'pt_btcpay_whsec', 'pt_cp_ipn', 'pt_payos_key', 'pt_payos_checksum',
        'pt_oa_facebook_secret', 'pt_oa_twitter_secret', 'pt_oa_linkedin_secret', 'pt_oa_github_secret',
        'pt_oa_gitlab_secret', 'pt_oa_bitbucket_secret', 'pt_oa_slack_secret',
    ];
    if (defined('PT_SECRETS') && is_array(PT_SECRETS)) {
        foreach (PT_SECRETS as $k) $keys[] = $k;
    }
    return $map = array_fill_keys($keys, true);
}
function vpnIsSecretSetting(string $k): bool { return isset(vpnSecretSettingKeys()[$k]); }

/** Khoá 32 byte dẫn xuất bằng HKDF/HMAC-SHA256 từ APP_KEY (tách miền chuyên biệt cho mã hoá bảng settings) */
function vpnSettingsAeadKey(): ?string {
    $raw = '';
    try { if (function_exists('config')) $raw = (string)config('app.key', ''); } catch (Throwable $e) {}
    if ($raw === '') $raw = (string)env('APP_KEY', '');
    if ($raw === '') return null;
    if (str_starts_with($raw, 'base64:')) {
        $dec = base64_decode(substr($raw, 7), true);
        if (is_string($dec) && strlen($dec) >= 16) $raw = $dec;
    }
    return hash_hmac('sha256', 'levals-vpn:settings-aead:v1', $raw, true);
}

/** Mã hoá AEAD AES-256-GCM thành định dạng `enc:v1:<base64(iv12 . tag16 . ciphertext)>` */
function vpnSealSecret(string $plain): string {
    if ($plain === '' || str_starts_with($plain, 'enc:v1:')) return $plain;
    $key = vpnSettingsAeadKey();
    if ($key === null || !function_exists('openssl_encrypt')) return $plain;
    $iv = random_bytes(12);
    $tag = '';
    $ct = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, 'levals-settings-v1', 16);
    if ($ct === false || strlen($tag) !== 16) return $plain;
    return 'enc:v1:' . base64_encode($iv . $tag . $ct);
}

/** Giải mã trong suốt `enc:v1:...`; dữ liệu cũ chưa mã hoá được trả nguyên vẹn để tương thích ngược 100% */
function vpnOpenSecret(string $stored): string {
    if ($stored === '' || !str_starts_with($stored, 'enc:v1:')) return $stored;
    $key = vpnSettingsAeadKey();
    if ($key === null || !function_exists('openssl_decrypt')) return '';
    $bin = base64_decode(substr($stored, 7), true);
    if (!is_string($bin) || strlen($bin) < 28) return '';
    $iv = substr($bin, 0, 12);
    $tag = substr($bin, 12, 16);
    $ct = substr($bin, 28);
    $pt = openssl_decrypt($ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, 'levals-settings-v1');
    return is_string($pt) ? $pt : '';
}

function setting(string $k, ?string $default = null): ?string {
    $c = cacheGet('set:' . $k);
    if ($c !== null) return $c === "\0" ? $default : (string)$c;
    $s = db()->prepare('SELECT v FROM settings WHERE k = ?');
    $s->execute([$k]);
    $v = $s->fetchColumn();
    if ($v === false) {
        cacheAdd('set:' . $k, "\0", CACHE_SETTING_TTL);
        return $default;
    }
    $str = vpnOpenSecret((string)$v);
    cacheAdd('set:' . $k, $str, CACHE_SETTING_TTL);
    return $str;
}
function token(): string { return gmdate('YmdHis') . bin2hex(random_bytes(3)); }

/* ---- từ media.php ---- */
function sniff(string $path): string { return (string)((new finfo(FILEINFO_MIME_TYPE))->file($path) ?: ''); }
/** Kiểm tra một file trong $_FILES; trả về đường dẫn tạm hoặc null nếu không gửi. */
function uploaded(string $field, int $maxBytes): ?array {
    if (function_exists('tokenFile') && ($t = tokenFile($field))) {   // file lớn đã tải theo từng phần
        if ($t['size'] > $maxBytes) fail('File quá lớn (tối đa ' . round($maxBytes / 1048576) . 'MB).');
        return $t;
    }
    $f = request()->file($field);
    if (is_array($f)) $f = $f[0] ?? null;
    if (!$f) {
        return null;
    }
    $err = $f->getError();
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE)
        fail('File quá lớn so với giới hạn của server (upload_max_filesize / post_max_size).');
    if ($err !== UPLOAD_ERR_OK) fail('Tải file lên bị gián đoạn. Hãy thử lại.');
    $size = (int)$f->getSize();
    if ($size > $maxBytes) fail('File quá lớn (tối đa ' . round($maxBytes / 1048576) . 'MB).');
    $tmp = $f->getPathname();
    return ['tmp' => $tmp, 'mime' => sniff($tmp), 'size' => $size, 'name' => (string)$f->getClientOriginalName()];
}

/* ---- từ admin.php ---- */
/** Ghi nhật ký thao tác quản trị (không bao giờ ghi mật khẩu / token đầy đủ) */
function adminLog(string $action, string $detail = ''): void {
    try { db()->prepare('INSERT INTO admin_log (user, actor, action, detail, ip, at) VALUES (?,?,?,?,?,?)')->execute([mb_substr(adminActor(), 0, 16), adminActor(), $action, mb_substr($detail, 0, 300) ?: null, clientIp(), lnow()]); } catch (Throwable $e) {}
}
function adminPathDefault(): string {
    $d = strtolower(trim((string)env('VPN_ADMIN_PATH', env('LOCKET_ADMIN_PATH', 'admin')), '/ '));
    return preg_match('/^[a-z0-9][a-z0-9-]{2,39}$/', $d) ? $d : 'admin';
}
function adminPath(): string {
    static $memo = null; static $at = 0;
    if ($memo !== null && time() - $at < 5) return $memo;   // Octane: đọc lại sau vài giây để đổi đường dẫn có hiệu lực ngay ở mọi worker
    $p = '';
    try { $p = (string)setting('admin_path', ''); } catch (Throwable $e) {}
    $memo = preg_match('/^[a-z0-9][a-z0-9-]{2,39}$/', $p) ? $p : adminPathDefault(); $at = time();
    return $memo;
}

/* ---- từ security.php ---- */
const CF_NETS = ['173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20',
    '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
    '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32'];

function ipInNet(string $ip, string $net): bool {
    [$base, $bits] = explode('/', $net); $a = @inet_pton($ip); $b = @inet_pton($base);
    if ($a === false || $b === false || strlen($a) !== strlen($b)) return false;
    $bits = (int)$bits; $full = intdiv($bits, 8); $rest = $bits % 8;
    if (substr($a, 0, $full) !== substr($b, 0, $full)) return false;
    if ($rest === 0) return true;
    $m = (0xff << (8 - $rest)) & 0xff;
    return (ord($a[$full]) & $m) === (ord($b[$full]) & $m);
}
function isLoopback(string $ip): bool { return $ip === '::1' || str_starts_with($ip, '127.') || $ip === '::ffff:127.0.0.1'; }
/** Địa chỉ đã kết nối trực tiếp tới máy chủ: sau nginx cùng máy (127.0.0.1) thì lấy X-Real-IP do nginx đặt */
function peerIp(): string {
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    if (isLoopback($ip) && !empty($_SERVER['HTTP_X_REAL_IP'])) $ip = trim((string)$_SERVER['HTTP_X_REAL_IP']);
    return $ip;
}
/** Yêu cầu đi qua Cloudflare thật (kiểm tra theo dải IP của Cloudflare, không tin header do người lạ tự gửi) */
function viaCloudflare(): bool {
    $rq = &rq();
    if (array_key_exists('viaCf', $rq)) return $rq['viaCf'];
    $p = peerIp();
    foreach (CF_NETS as $n) if (ipInNet($p, $n)) return $rq['viaCf'] = true;
    return $rq['viaCf'] = false;
}
function clientIp(): string {
    // Chỉ tin header khi đến từ proxy đáng tin: Cloudflare (đối chiếu dải IP) hoặc bật trust_proxy
    global $CFG;
    $ip = peerIp();
    if (viaCloudflare() && !empty($_SERVER['HTTP_CF_CONNECTING_IP'])) $ip = trim((string)$_SERVER['HTTP_CF_CONNECTING_IP']);
    elseif (!empty($CFG['trust_proxy']) && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) $ip = trim(explode(',', (string)$_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
    return substr($ip, 0, 64);
}
/** Vị trí gần đúng theo IP (Cloudflare → Rules → Managed Transforms → "Add visitor location headers") */
function clientPlace(): array {
    if (!viaCloudflare()) return ['city' => null, 'region' => null, 'country' => null];
    $h = fn($k) => ($v = trim(mb_scrub(rawurldecode((string)($_SERVER[$k] ?? '')), 'UTF-8'))) !== '' ? mb_substr($v, 0, 60) : null;
    $c = strtoupper((string)$h('HTTP_CF_IPCOUNTRY'));
    return ['city' => $h('HTTP_CF_IPCITY'), 'region' => $h('HTTP_CF_REGION'), 'country' => preg_match('/^[A-Z]{2}$/', $c) && !in_array($c, ['XX', 'T1'], true) ? $c : null];
}
function placeText(?string $city, ?string $region, ?string $country): string {
    $cn = $country ? (['VN' => 'Việt Nam', 'US' => 'Hoa Kỳ'][$country] ?? $country) : '';
    return implode(', ', array_filter([$city, $city && $region && $region !== $city ? $region : null, $cn])) ;
}
function uaShort(): string { return substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200); }
function deviceName(string $ua): string {
    $os = preg_match('/iPhone/i', $ua) ? 'iPhone' : (preg_match('/iPad/i', $ua) ? 'iPad' : (preg_match('/Android/i', $ua) ? 'Android' : (preg_match('/Mac OS X/i', $ua) ? 'Mac' : (preg_match('/Windows/i', $ua) ? 'Windows' : (preg_match('/Linux/i', $ua) ? 'Linux' : 'Thiết bị')))));
    $br = preg_match('/Edg\//', $ua) ? 'Edge' : (preg_match('/CriOS|Chrome\//', $ua) ? 'Chrome' : (preg_match('/FxiOS|Firefox\//', $ua) ? 'Firefox' : (preg_match('/Safari\//', $ua) ? 'Safari' : 'Trình duyệt')));
    return "$br trên $os";
}
/** Chặn yêu cầu POST gửi từ trang web khác (bổ sung cho mã CSRF) */
function checkOrigin(): void {
    $o = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($o === '' || $o === 'null') return;
    $host = parse_url($o, PHP_URL_HOST); $port = parse_url($o, PHP_URL_PORT);
    $h = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    $mine = strtolower((string)$host) . ($port ? ':' . $port : '');
    if ($mine !== $h && strtolower((string)$host) !== explode(':', $h)[0]) fail('Yêu cầu không hợp lệ.', 403);
}

/** 1.9.8 · Ngôn ngữ giao diện cho trang do máy chủ dựng (trang lỗi, API): ngôn ngữ người dùng đã chọn trong app
 *  (header X-Lang hoặc cookie ll_lang — đặt chung cho mọi tên miền con) → ngôn ngữ thiết bị (Accept-Language, theo thứ tự ưu tiên)
 *  → máy không phải tiếng Việt thì tiếng Anh (giống web/src/lib/i18n.ts). */
function uiLang($r = null): string {
    try { $r ??= request(); } catch (\Throwable $e) { return 'vi'; }
    if (!$r) return 'vi';
    foreach ([(string)$r->headers->get('X-Lang', ''), (string)$r->cookies->get('ll_lang', '')] as $x) {
        $x = strtolower(substr(trim($x), 0, 2));
        if ($x === 'vi' || $x === 'en' || $x === 'zh') return $x;
    }
    $al = (string)$r->headers->get('Accept-Language', '');
    if ($al === '') return 'vi';
    foreach ($r->getLanguages() as $l) {
        $l = strtolower(substr((string)$l, 0, 2));
        if ($l === 'vi' || $l === 'en' || $l === 'zh') return $l;
    }
    return 'en';
}
