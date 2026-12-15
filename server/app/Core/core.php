<?php
/* Lõi chung trích tự động từ Levals (extract.php) — các hàm VPN cần. */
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
/** Người đang thao tác trong trang quản trị (user Levals, hoặc "khách:email" với admin cổng khách) */
function adminActor(): string { return (string)(me() ?: ($GLOBALS['ADMIN_ACTOR'] ?? '')); }
function requirePost(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('Sai phương thức.', 405);
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $token)) fail('Phiên làm việc đã hết hạn, hãy tải lại trang.', 403);
    checkOrigin();
}
/** MySQL-family: MySQL và MariaDB dùng chung giao thức, DSN (mysql:) và phương ngữ SQL (ON DUPLICATE KEY, INSERT IGNORE) */
function isMysql(): bool { global $CFG; return in_array($CFG['db_driver'], ['mysql', 'mariadb'], true); }
/** Danh sách mọi khoá cấu hình nhạy cảm trong bảng `settings` bắt buộc mã hoá tĩnh (Encryption at Rest) bằng APP_KEY */
function vpnSecretSettingKeys(): array {
    static $map = null;
    if ($map !== null) return $map;
    $keys = [
        'px_token', 'px_ssh_secret', 'px_ddns_key', 'px_ddns_secret', 'pt_tg_secret',
        'pt_captcha_secret', 'pt_tg_token', 'pt_smtp_pass', 'pt_mail_key', 'pt_mail_secret',
        'pt_jp_key', 'pt_jp_privkey', 'pt_ai_key', 'pt_ai_secret',
        'pt_discord_webhook', 'pt_slack_webhook', 'pt_discord_bot', 'pt_slack_bot', 'pt_oa_discord_secret',
        'pt_sepay_key', 'pt_casso_token', 'pt_pay2s_token', 'pt_np_key', 'pt_np_ipn',
        'pt_stripe_sk', 'pt_stripe_whsec', 'pt_epay_key', 'pt_cb_key', 'pt_cb_secret', 'pt_pp_secret',
        'pt_btcpay_key', 'pt_btcpay_whsec', 'pt_cp_ipn', 'pt_payos_key', 'pt_payos_checksum',
        'pt_oa_facebook_secret', 'pt_oa_twitter_secret', 'pt_oa_linkedin_secret', 'pt_oa_github_secret',
        'pt_oa_gitlab_secret', 'pt_oa_bitbucket_secret', 'pt_oa_slack_secret', 'vpn_ota_gh_token',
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
    $d = strtolower(trim((string)env('VPN_ADMIN_PATH', 'admin'), '/ '));
    return preg_match('/^[a-z0-9][a-z0-9-]{2,39}$/D', $d) ? $d : 'admin';
}
function adminPath(): string {
    static $memo = null; static $at = 0;
    if ($memo !== null && time() - $at < 5) return $memo;   // Octane: đọc lại sau vài giây để đổi đường dẫn có hiệu lực ngay ở mọi worker
    $p = '';
    try { $p = (string)setting('admin_path', ''); } catch (Throwable $e) {}
    $memo = preg_match('/^[a-z0-9][a-z0-9-]{2,39}$/D', $p) ? $p : adminPathDefault(); $at = time();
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
    return ['city' => $h('HTTP_CF_IPCITY'), 'region' => $h('HTTP_CF_REGION'), 'country' => preg_match('/^[A-Z]{2}$/D', $c) && !in_array($c, ['XX', 'T1'], true) ? $c : null];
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

/** Kiểm tra một địa chỉ IPv4 / IPv6 có phải IP công cộng hợp lệ (chặn loopback, RFC1918, link-local 169.254.169.254, CGNAT 100.64.0.0/10, ULA/IPv4-mapped) — chống SSRF */
function vpnIsSafePublicIp(string $ip): bool {
    $ip = trim($ip, '[] ');
    if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) return false;
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) return false;
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        $long = ip2long($ip);
        if ($long === false) return false;
        if (($long & 0xFFC00000) === 0x64400000) return false; // 100.64.0.0/10
        if (($long & 0xFFFE0000) === 0xC6120000) return false; // 198.18.0.0/15
        return true;
    }
    $bin = @inet_pton($ip);
    if ($bin === false || strlen($bin) !== 16) return false;
    if (substr($bin, 0, 12) === str_repeat("\x00", 10) . "\xff\xff" || substr($bin, 0, 12) === "\x00\x64\xff\x9b" . str_repeat("\x00", 8)) {
        $v4 = inet_ntop(substr($bin, 12, 4));
        return is_string($v4) && vpnIsSafePublicIp($v4);
    }
    $b0 = ord($bin[0]); $b1 = ord($bin[1]);
    if ($b0 === 0x00 || $b0 === 0xff) return false;
    if (($b0 & 0xfe) === 0xfc) return false; // fc00::/7
    if ($b0 === 0xfe && ($b1 & 0xc0) === 0x80) return false; // fe80::/10
    if ($b0 === 0x20 && $b1 === 0x01 && ord($bin[2]) === 0x0d && ord($bin[3]) === 0xb8) return false; // 2001:db8::/32
    return true;
}

/** Kiểm tra URL đích ra ngoài bắt buộc HTTPS công cộng và trả về mảng [host, port, ip] đã ghim chống DNS Rebinding */
function vpnAssertSafeExternalUrl(string $url): array {
    $u = @parse_url(trim($url));
    if (!is_array($u) || strtolower((string)($u['scheme'] ?? '')) !== 'https') {
        throw new \RuntimeException('URL gọi ra ngoài bắt buộc dùng giao thức HTTPS.');
    }
    if (isset($u['user']) || isset($u['pass'])) {
        throw new \RuntimeException('URL gọi ra ngoài không được nhúng thông tin đăng nhập.');
    }
    $host = strtolower(trim((string)($u['host'] ?? ''), '[] '));
    if ($host === '' || in_array($host, ['localhost', 'localhost.localdomain', 'ip6-localhost'], true) || str_ends_with($host, '.internal') || str_ends_with($host, '.local')) {
        throw new \RuntimeException('Máy chủ đích không hợp lệ hoặc thuộc mạng nội bộ.');
    }
    $port = isset($u['port']) ? (int)$u['port'] : 443;
    if ($port < 1 || $port > 65535) {
        throw new \RuntimeException('Cổng kết nối không hợp lệ.');
    }
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        if (!vpnIsSafePublicIp($host)) {
            throw new \RuntimeException('Bị chặn kết nối tới địa chỉ IP nội bộ / đặc biệt.');
        }
        return [$host, $port, $host];
    }
    $ips = [];
    foreach ((@dns_get_record($host, DNS_A | DNS_AAAA) ?: []) as $r) {
        if (!empty($r['ip'])) $ips[] = (string)$r['ip'];
        if (!empty($r['ipv6'])) $ips[] = (string)$r['ipv6'];
    }
    if (!$ips) {
        $v4s = @gethostbynamel($host);
        if (is_array($v4s)) foreach ($v4s as $ip) $ips[] = (string)$ip;
    }
    $ips = array_values(array_unique($ips));
    if (!$ips) {
        throw new \RuntimeException('Không phân giải được tên miền đích: ' . $host);
    }
    foreach ($ips as $ip) {
        if (!vpnIsSafePublicIp($ip)) {
            throw new \RuntimeException('Tên miền ' . $host . ' trỏ về địa chỉ IP nội bộ bị cấm.');
        }
    }
    return [$host, $port, $ips[0]];
}

/** Kiểm tra host SMTP không trỏ vào loopback / metadata / mạng nội bộ */
function vpnAssertSafeSmtpHost(string $host): void {
    $clean = strtolower(trim($host, '[] '));
    if ($clean === '' || preg_match('/[\s\/\\\\@#?]/', $clean)) {
        throw new \RuntimeException('Máy chủ SMTP không hợp lệ.');
    }
    if (in_array($clean, ['localhost', 'localhost.localdomain', 'ip6-localhost'], true) || str_ends_with($clean, '.internal') || str_ends_with($clean, '.local')) {
        throw new \RuntimeException('Máy chủ SMTP nội bộ không được phép.');
    }
    if (filter_var($clean, FILTER_VALIDATE_IP)) {
        if (!vpnIsSafePublicIp($clean)) {
            throw new \RuntimeException('Địa chỉ IP máy chủ SMTP nội bộ không được phép.');
        }
        return;
    }
    $ips = [];
    foreach ((@dns_get_record($clean, DNS_A | DNS_AAAA) ?: []) as $r) {
        if (!empty($r['ip'])) $ips[] = (string)$r['ip'];
        if (!empty($r['ipv6'])) $ips[] = (string)$r['ipv6'];
    }
    if (!$ips) {
        $v4s = @gethostbynamel($clean);
        if (is_array($v4s)) foreach ($v4s as $ip) $ips[] = (string)$ip;
    }
    foreach ($ips as $ip) {
        if (!vpnIsSafePublicIp($ip)) {
            throw new \RuntimeException('Tên miền SMTP trỏ về địa chỉ IP nội bộ không được phép.');
        }
    }
}

/** Lấy origin/host an toàn chống Host Header Injection (chỉ chấp nhận host đã cấu hình hoặc APP_URL) */
function vpnSafeOrigin(string $configuredHost = ''): string {
    $cfg = strtolower(preg_replace('#^https?://|/.*$#', '', trim($configuredHost)));
    if ($cfg !== '' && preg_match('/^[a-z0-9.-]+(:\d+)?$/D', $cfg)) {
        return 'https://' . $cfg;
    }
    $appUrl = rtrim(trim((string)env('APP_URL', '')), '/');
    $pu = $appUrl !== '' ? @parse_url($appUrl) : null;
    $appHost = is_array($pu) && !empty($pu['host']) ? strtolower($pu['host']) . (isset($pu['port']) ? ':' . (int)$pu['port'] : '') : '';
    $appScheme = is_array($pu) && !empty($pu['scheme']) ? strtolower($pu['scheme']) : 'https';
    $isPlaceholderApp = ($appHost === '' || in_array(explode(':', $appHost)[0], ['localhost', '127.0.0.1', 'example.com'], true));

    $allowed = [];
    if (!$isPlaceholderApp) $allowed[] = $appHost;
    try {
        foreach (['pt_host', 'px_panel_url'] as $sk) {
            $sh = strtolower(preg_replace('#^https?://|/.*$#', '', trim((string)setting($sk, ''))));
            if ($sh !== '' && preg_match('/^[a-z0-9.-]+(:\d+)?$/D', $sh)) $allowed[] = $sh;
        }
        foreach (preg_split('/[\s,]+/', strtolower((string)setting('px_sub_url', '') . ',' . (string)setting('pt_landing_hosts', ''))) as $lh) {
            $lh = trim(preg_replace('#^https?://|/.*$#', '', $lh));
            if ($lh !== '' && !str_contains($lh, '[') && preg_match('/^[a-z0-9.-]+(:\d+)?$/D', $lh)) $allowed[] = $lh;
        }
    } catch (\Throwable $e) {}
    $allowed = array_values(array_unique($allowed));

    $reqHost = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
    if ($reqHost !== '' && preg_match('/^[a-z0-9.-]+(:\d+)?$/D', $reqHost)) {
        if (in_array($reqHost, $allowed, true)) {
            $scheme = (($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') ? 'https' : 'http';
            return $scheme . '://' . $reqHost;
        }
        if (!$allowed && ($isPlaceholderApp || app()->runningUnitTests())) {
            $scheme = (($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') ? 'https' : 'http';
            return $scheme . '://' . $reqHost;
        }
    }
    if (!$isPlaceholderApp) {
        return $appScheme . '://' . $appHost;
    }
    if ($allowed) {
        return 'https://' . $allowed[0];
    }
    return $appHost !== '' ? ($appScheme . '://' . $appHost) : 'https://localhost';
}


/** Báo lỗi hệ thống (500) về Telegram admin — bỏ qua lỗi 4xx/điều khiển luồng, chống spam 1 lỗi/vị trí mỗi 10 phút */
function vpnAlertException(\Throwable $e): void {
    if ($e instanceof \App\Core\ApiResponse) return;
    if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface && $e->getStatusCode() < 500) return;
    foreach ([
        'Illuminate\\Validation\\ValidationException',
        'Illuminate\\Auth\\AuthenticationException',
        'Illuminate\\Auth\\Access\\AuthorizationException',
        'Illuminate\\Session\\TokenMismatchException',
        'Illuminate\\Database\\Eloquent\\ModelNotFoundException',
        'Symfony\\Component\\HttpKernel\\Exception\\NotFoundHttpException',
        'Symfony\\Component\\HttpKernel\\Exception\\MethodNotAllowedHttpException',
    ] as $cls) {
        if ($e instanceof $cls) return;
    }
    if (!function_exists('ptAdminTg')) return;
    try {
        $fp = 'tgerr:' . substr(sha1(get_class($e) . '|' . $e->getFile() . '|' . $e->getLine()), 0, 16);
        $cache = cache();
        if ($cache->get($fp)) return;      // đã báo gần đây → bỏ qua
        $cache->put($fp, 1, 600);          // 10 phút / 1 lỗi cùng vị trí
        $path = '';
        try { $path = (string)(request()?->path() ?? ''); } catch (\Throwable $_) {}
        $msg = "⚠️ Lỗi hệ thống (500)\n" . get_class($e)
            . "\n" . mb_substr((string)$e->getMessage(), 0, 300)
            . "\n📄 " . basename($e->getFile()) . ':' . $e->getLine()
            . ($path !== '' ? "\n🔗 /" . $path : '');
        ptAdminTg($msg);
    } catch (\Throwable $_) {}
}
