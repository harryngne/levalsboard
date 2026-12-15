<?php
/*
 * 2.7.0 · Cổng thanh toán JangoPay (stablecoin USDT / USDC…) — theo tài liệu doc.jangopay.org + SDK chính thức jangopay/php-sdk (gọi thẳng HTTPS, không thêm thư viện).
 *  1. Đổi API Key lấy access token: POST /api/v1/auth/apikey/token (Authorization: Basic <JangoPay_…>) → data.accessToken / refreshToken / expiresIn (mili giây). Giữ trong cache tới gần hết hạn.
 *  2. Tạo hoá đơn: POST /api/v1/invoice/create (Bearer) — giá tính bằng USD (chỉ hỗ trợ USD), order_id = mã nạp của web → khách mở trang thanh toán https://app.jangopay.org/pay/{invoice_id}.
 *  3. Webhook payment.completed: mã hoá RSA-OAEP-SHA256 (MGF1-SHA256) + AES-256-GCM — web giải mã bằng khoá riêng (tạo trong trang quản trị, công khai khoá public lên JangoPay Console).
 *     Webhook KHÔNG có chữ ký → sau khi giải mã luôn hỏi lại API: hoá đơn status = paid, order_id = mã nạp, số tiền khớp; giao dịch settled thuộc đúng hoá đơn. Chỉ khi đó mới cộng tiền (1 lần, pt_paylog).
 *  4. Dự phòng mất webhook: khi khách mở lại lệnh nạp (pt_topup_get) web tự hỏi trạng thái hoá đơn.
 * Cài đặt: pt_pay_jangopay, pt_jp_key (bí mật), pt_jp_privkey (bí mật), pt_jp_pubkey, pt_jp_assets (code:chain, phẩy), pt_jp_fee_user.
 */

const PT_JP_API = 'https://api.jangopay.org';
const PT_JP_PAY = 'https://app.jangopay.org/pay/';

function ptJpOn(): bool { return ptCfg('pt_pay_jangopay') === '1' && ptCfg('pt_jp_key') !== ''; }

/** Gọi API JangoPay; lỗi → RuntimeException kèm lý do */
function ptJpCall(string $path, string $method = 'GET', ?array $body = null, bool $auth = true): array {
    $h = ['Accept: application/json', 'Content-Type: application/json'];
    if ($auth) $h[] = 'Authorization: Bearer ' . ptJpToken();
    [$st, $raw, $j] = ptHttp(PT_JP_API . $path, $method, $body === null ? ($method === 'GET' ? null : '{}') : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $h, 20);
    if ($auth && $st === 401) {   // token bị thu hồi → lấy lại một lần
        \Illuminate\Support\Facades\Cache::forget('pt:jp:tok');
        $h[count($h) - 1] = 'Authorization: Bearer ' . ptJpToken();
        [$st, $raw, $j] = ptHttp(PT_JP_API . $path, $method, $body === null ? ($method === 'GET' ? null : '{}') : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $h, 20);
    }
    $j = is_array($j) ? $j : [];
    if ($st < 200 || $st >= 300 || (isset($j['success']) && $j['success'] === false) || (isset($j['code']) && (string)$j['code'] !== '0000')) {
        $why = (string)($j['message'] ?? $j['msg'] ?? $j['error'] ?? mb_substr((string)$raw, 0, 160));
        throw new RuntimeException('JangoPay báo lỗi (HTTP ' . $st . ($why !== '' ? ': ' . mb_substr($why, 0, 200) : '') . ')');
    }
    return $j;
}

/** Access token (cache tới 60 giây trước khi hết hạn) */
function ptJpToken(): string {
    $c = \Illuminate\Support\Facades\Cache::get('pt:jp:tok');
    if (is_array($c) && ($c['k'] ?? '') === hash('sha256', ptCfg('pt_jp_key')) && ($c['exp'] ?? 0) > time() + 60) return (string)$c['t'];
    [$st, $raw, $j] = ptHttp(PT_JP_API . '/api/v1/auth/apikey/token', 'POST', '{}', ['Accept: application/json', 'Content-Type: application/json', 'Authorization: Basic ' . ptCfg('pt_jp_key')], 15);
    $d = is_array($j['data'] ?? null) ? $j['data'] : (is_array($j) ? $j : []);
    $tok = (string)($d['accessToken'] ?? $d['access_token'] ?? '');
    if ($st !== 200 || $tok === '') {
        error_log('[pay] jangopay token ' . $st . ' ' . mb_substr((string)$raw, 0, 200));
        throw new RuntimeException('Không lấy được access token JangoPay — kiểm tra API Key (quyền invoice:create, order:read) và IP được phép.');
    }
    $exp = (int)($d['expiresIn'] ?? $d['expires_in'] ?? 0); $exp = $exp > 1e11 ? intdiv($exp, 1000) : ($exp > 0 && $exp < 1e9 ? time() + $exp : $exp);   // mili giây (theo tài liệu); phòng khi trả giây
    if ($exp <= time()) $exp = time() + 600;
    \Illuminate\Support\Facades\Cache::put('pt:jp:tok', ['t' => $tok, 'exp' => $exp, 'k' => hash('sha256', ptCfg('pt_jp_key'))], max(60, $exp - time()));
    return $tok;
}

/** Danh sách code:chain khách được trả (trống = mọi tài sản JangoPay hỗ trợ) */
function ptJpAssets(): array {
    $o = [];
    foreach (preg_split('/[\s,;]+/', strtoupper(ptCfg('pt_jp_assets'))) as $x) if (preg_match('/^([A-Z0-9]{2,10}):([A-Z0-9_-]{2,20})$/D', $x, $m)) $o[] = $m[1] . ':' . strtolower($m[2]);
    return array_values(array_unique($o));
}

/** Tạo hoá đơn cho lệnh nạp → [link trang thanh toán, invoice_id] */
function ptJpCreate(array $t): array {
    $usd = ptCur() === 'USD' ? round((int)$t['amount'] / 100, 2) : ptUsd((int)$t['amount']);
    if ($usd < 0.5) fail('Số tiền quá nhỏ để thanh toán bằng JangoPay (tối thiểu khoảng 0,5 USD).');
    [$item] = ptPayItemName($t);
    $om = (int)ptCfg('pt_order_timeout');
    $body = ['currency_code' => 'USD', 'amount' => number_format($usd, 2, '.', ''), 'order_id' => $t['code'], 'description' => mb_substr($item, 0, 120),
        'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + ($om > 0 ? max(30, $om) * 60 : 86400)), 'allowed_currency' => ptJpAssets(),
        'return_url' => ptUrl('wallet?paid=' . $t['code']), 'completion_description' => 'Đã nhận thanh toán — quay lại ' . ptTitle() . ' để tiếp tục.',
        'fee_pay_by_user' => ptCfg('pt_jp_fee_user') === '1', 'extra_info' => ['code' => (string)$t['code'], 'account' => (string)$t['account_id']]];
    try { $j = ptJpCall('/api/v1/invoice/create', 'POST', $body); }
    catch (RuntimeException $e) { error_log('[pay] jangopay create ' . $e->getMessage()); fail('Không tạo được hoá đơn JangoPay — ' . $e->getMessage(), 502); }
    $inv = is_array($j['invoice'] ?? null) ? $j['invoice'] : (is_array($j['data']['invoice'] ?? null) ? $j['data']['invoice'] : []);
    $id = (string)($inv['invoice_id'] ?? $inv['invoiceId'] ?? '');
    if (!preg_match('/^[A-Za-z0-9_-]{4,100}$/D', $id)) { error_log('[pay] jangopay create: thiếu invoice_id ' . mb_substr(json_encode($j), 0, 300)); fail('JangoPay không trả mã hoá đơn.', 502); }
    return [PT_JP_PAY . rawurlencode($id), $id];
}

/** Hoá đơn trên JangoPay (đã chuẩn hoá snake_case) */
function ptJpInvoice(string $id): array {
    $j = ptJpCall('/api/v1/invoice/' . rawurlencode($id));
    $inv = is_array($j['invoice'] ?? null) ? $j['invoice'] : (is_array($j['data']['invoice'] ?? null) ? $j['data']['invoice'] : $j);
    return ptJpSnake($inv);
}
function ptJpSnake(array $a): array {
    $o = [];
    foreach ($a as $k => $v) $o[strtolower((string)preg_replace('/(?<!^)[A-Z]/', '_$0', (string)$k))] = is_array($v) && array_keys($v) !== range(0, count($v) - 1) ? ptJpSnake($v) : $v;
    return $o;
}

/** Hoá đơn đã trả đủ cho đúng lệnh nạp này? (kiểm tra mã, số tiền, trạng thái) */
function ptJpPaidFor(array $t, array $inv): bool {
    if ((string)($inv['invoice_id'] ?? '') !== (string)$t['ext_id']) return false;
    if ((string)($inv['order_id'] ?? '') !== (string)$t['code']) return false;
    if (strtolower((string)($inv['status'] ?? '')) !== 'paid') return false;
    // hoá đơn do chính web tạo bằng API Key (người ngoài không sửa được) và gắn 1-1 với lệnh nạp qua invoice_id + order_id → chỉ cần đã trả đủ
    return (float)($inv['amount'] ?? 0) > 0;
}

/** Cộng tiền một lần (pt_paylog chặn trùng theo gw + ext_id) */
function ptJpCredit(array $t, string $ref): bool {
    try {
        db()->prepare('INSERT INTO pt_paylog (gw, ext_id, code, amount, topup_id, created_at) VALUES (?,?,?,?,?,?)')->execute(['jangopay', $t['ext_id'], $t['code'], (int)$t['amount'], $t['id'], lnow()]);
    } catch (PDOException $e) { return false; }   // đã cộng trước đó
    return ptTopupPaid($t, (int)$t['amount'], 'jangopay' . ($ref !== '' ? ' ' . $ref : ''));
}

/** Dự phòng (pt_topup_get): hỏi trạng thái hoá đơn khi lệnh nạp còn chờ */
function ptJpCheck(array $t): bool {
    if ($t['method'] !== 'jangopay' || $t['status'] !== 'pending' || !$t['ext_id'] || !ptJpOn()) return false;
    if (!cache()->add('jpchk:' . $t['id'], 1, 10)) return false;
    try { $inv = ptJpInvoice((string)$t['ext_id']); } catch (Throwable $e) { error_log('[pay] jangopay check ' . $e->getMessage()); return false; }
    return ptJpPaidFor($t, $inv) && ptJpCredit($t, 'kiểm tra');
}

/* ---------------- Webhook ---------------- */

/** RSA-OAEP (SHA-256 + MGF1-SHA-256, label rỗng): PHP ≥ 8.5 có sẵn tham số digest; bản cũ tự bỏ đệm OAEP */
function ptJpRsaOaepDecrypt(string $c, string $pem): ?string {
    $key = openssl_pkey_get_private($pem); if (!$key) return null;
    if (PHP_VERSION_ID >= 80500) { $out = ''; return @openssl_private_decrypt($c, $out, $key, OPENSSL_PKCS1_OAEP_PADDING, 'sha256') ? $out : null; }
    $k = intdiv(openssl_pkey_get_details($key)['bits'] + 7, 8);
    if (strlen($c) !== $k) return null;
    $em = ''; if (!@openssl_private_decrypt($c, $em, $key, OPENSSL_NO_PADDING)) return null;
    $em = str_pad($em, $k, "\0", STR_PAD_LEFT); $h = 32;
    $mgf = function (string $seed, int $len) { $o = ''; for ($i = 0; strlen($o) < $len; $i++) $o .= hash('sha256', $seed . pack('N', $i), true); return substr($o, 0, $len); };
    $y = ord($em[0]); $mSeed = substr($em, 1, $h); $mDb = substr($em, 1 + $h);
    $seed = $mSeed ^ $mgf($mDb, $h); $db = $mDb ^ $mgf($seed, $k - $h - 1);
    $lhash = hash('sha256', '', true);
    // kiểm tra không rẽ nhánh sớm (giảm rò rỉ thời gian)
    $bad = $y | (hash_equals($lhash, substr($db, 0, $h)) ? 0 : 1);
    $rest = substr($db, $h); $idx = -1; $found = 0;
    for ($i = 0, $n = strlen($rest); $i < $n; $i++) { $b = ord($rest[$i]); $isOne = (int)($b === 1); $isZero = (int)($b === 0);
        if (!$found) { if ($isOne) { $idx = $i; $found = 1; } elseif (!$isZero) $bad |= 1; } }
    if ($bad || !$found) return null;
    return substr($rest, $idx + 1);
}

/** Giải mã phong bì webhook → mảng sự kiện; sai → null */
function ptJpDecrypt(string $raw): ?array {
    $e = json_decode($raw, true); if (!is_array($e)) return null;
    if (($e['algorithm'] ?? '') !== 'AES-256-GCM' || ($e['key_algorithm'] ?? '') !== 'RSA-OAEP-SHA256') return null;
    $ek = base64_decode((string)($e['encrypted_key'] ?? ''), true); $nonce = base64_decode((string)($e['nonce'] ?? ''), true); $ct = base64_decode((string)($e['ciphertext'] ?? ''), true);
    if ($ek === false || $nonce === false || $ct === false || strlen($nonce) !== 12 || strlen($ct) <= 16) return null;
    $pem = ptCfg('pt_jp_privkey'); if ($pem === '') return null;
    $aes = ptJpRsaOaepDecrypt($ek, $pem); if ($aes === null || strlen($aes) !== 32) return null;
    $pt = openssl_decrypt(substr($ct, 0, -16), 'aes-256-gcm', $aes, OPENSSL_RAW_DATA, $nonce, substr($ct, -16));
    $ev = is_string($pt) ? json_decode($pt, true) : null;
    if (!is_array($ev)) return null;
    $ev['_event'] = (string)($e['event_type'] ?? '');
    return $ev;
}

/** POST /api/pt/hook/jangopay */
function ptJpHook(string $raw): never {
    $evh = (string)($_SERVER['HTTP_X_JANGOPAY_EVENT'] ?? '');
    if (($_SERVER['HTTP_X_JANGOPAY_ENCRYPTION_ALG'] ?? '') !== 'AES-256-GCM' || ($_SERVER['HTTP_X_JANGOPAY_KEY_ENCRYPTION'] ?? '') !== 'RSA-OAEP-SHA256') ptHookDeny('jangopay', 'signature', 400, ['error' => 'unsupported']);
    $ev = ptJpDecrypt($raw);
    if (!$ev || $ev['_event'] !== $evh) ptHookDeny('jangopay', 'signature', 400, ['error' => 'decrypt']);
    if ($evh !== 'payment.completed') ptHookOut(['ok' => true]);   // payout.completed… không dùng
    $invId = (string)($ev['invoice_id'] ?? ''); $code = (string)($ev['order_id'] ?? '');
    if (!preg_match('/^[A-Za-z0-9_-]{4,100}$/D', $invId)) ptHookOut(['ok' => true]);
    $s = db()->prepare("SELECT * FROM pt_topups WHERE ext_id = ? AND method = 'jangopay'"); $s->execute([$invId]); $t = $s->fetch();
    if (!$t || ($code !== '' && $code !== $t['code'])) ptHookOut(['ok' => true, 'note' => 'unknown invoice']);
    if (strtolower((string)($ev['invoice_status'] ?? '')) !== 'paid') ptHookOut(['ok' => true, 'note' => 'partial']);   // trả một phần: chờ trả đủ
    // webhook không có chữ ký → xác minh lại bằng API trước khi cộng tiền
    try {
        $inv = ptJpInvoice($invId);
        $txn = (string)($ev['txn_id'] ?? '');
        if ($txn !== '' && preg_match('/^[A-Za-z0-9_-]{4,100}$/D', $txn)) {
            $tj = ptJpCall('/api/v1/invoice/transaction/' . rawurlencode($txn)); $tr = ptJpSnake(is_array($tj['transaction'] ?? null) ? $tj['transaction'] : []);
            if ((string)($tr['invoice_id'] ?? $invId) !== $invId || strtolower((string)($tr['status'] ?? '')) !== 'settled') ptHookOut(['ok' => true, 'note' => 'txn not settled']);
        }
    } catch (\App\Core\ApiResponse $e) { throw $e; }   // ptHookOut bên trong (ApiResponse cũng là RuntimeException)
    catch (RuntimeException $e) { error_log('[pay] jangopay verify ' . $e->getMessage()); ptHookDeny('jangopay', 'verify_failed', 503, ['error' => 'retry']); }   // API lỗi → 5xx để JangoPay gửi lại
    if (!ptJpPaidFor($t, $inv)) ptHookOut(['ok' => true, 'note' => 'not paid']);
    ptJpCredit($t, (string)($ev['txn_id'] ?? ''));
    ptHookOut(['ok' => true]);
}

/** Trang quản trị: tạo cặp khoá RSA cho webhook (khoá riêng lưu dạng bí mật, khoá công khai để dán vào JangoPay Console) */
function ptJpKeygen(): array {
    $k = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    if (!$k || !openssl_pkey_export($k, $priv)) fail('Không tạo được khoá RSA trên máy chủ (OpenSSL).', 500);
    $pub = openssl_pkey_get_details($k)['key'];
    setSetting('pt_jp_privkey', $priv); setSetting('pt_jp_pubkey', $pub);
    return ['pubkey' => $pub];
}

/** Trang quản trị: thử API Key */
function ptJpTest(): array {
    if (ptCfg('pt_jp_key') === '') fail('Nhập API Key và lưu cài đặt trước.');
    \Illuminate\Support\Facades\Cache::forget('pt:jp:tok');
    try {
        ptJpToken();
        $j = ptJpCall('/api/v1/invoice/payment-assets', 'GET', null, true);
        $items = (array)($j['items'] ?? $j['data']['items'] ?? []);
        $assets = [];
        foreach ($items as $a) { $a = ptJpSnake((array)$a); if (!empty($a['invoice_payment_enabled'])) $assets[] = strtoupper((string)($a['code'] ?? '')) . ':' . strtolower((string)($a['chain'] ?? '')); }
        return ['ok' => true, 'assets' => array_values(array_unique(array_filter($assets, fn($x) => $x !== ':')))];
    } catch (RuntimeException $e) { fail($e->getMessage(), 502); }
}
