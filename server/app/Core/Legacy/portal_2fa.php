<?php
/* 2.3.0 · Xác minh 2 bước cho tài khoản (khách, nhân viên, admin):
 *   - Mã 6 số (TOTP, RFC 6238) từ Google Authenticator / 2FAS / 1Password…; chặn dùng lại cùng một mã
 *   - Passkey (WebAuthn, Face ID / Touch ID / khoá bảo mật) — thư viện lbuchs/webauthn
 *   - 10 mã khôi phục dùng một lần (lưu dạng băm)
 * Mọi cách đăng nhập (mật khẩu, link email, Google, Apple, Telegram, đặt lại mật khẩu) đi qua ptLogin → nếu tài khoản bật 2 bước
 * thì chưa tạo phiên, trả need_2fa và giữ "đăng nhập chờ" 5 phút trong phiên; pt_2fa_verify xác nhận rồi mới đăng nhập.
 * Chuyển phiên từ trang giới thiệu sang cổng khách không hỏi lại (đã xác minh ở trang giới thiệu). */

use lbuchs\WebAuthn\WebAuthn;
use lbuchs\WebAuthn\Binary\ByteBuffer;

const PT_2FA_PENDING_TTL = 300;

/* ---------- TOTP ---------- */
function ptB32Encode(string $bin): string {
    $map = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; $bits = ''; $out = '';
    foreach (str_split($bin) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    foreach (str_split($bits, 5) as $chunk) $out .= $map[bindec(str_pad($chunk, 5, '0'))];
    return $out;
}
function ptB32Decode(string $b32): string {
    $map = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; $bits = '';
    foreach (str_split(strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $b32))) as $c) $bits .= str_pad(decbin(strpos($map, $c)), 5, '0', STR_PAD_LEFT);
    $out = ''; foreach (str_split($bits, 8) as $byte) if (strlen($byte) === 8) $out .= chr(bindec($byte));
    return $out;
}
function ptTotpAt(string $secretBin, int $step): string {
    $h = hash_hmac('sha1', pack('N2', 0, $step), $secretBin, true);
    $o = ord($h[19]) & 0x0f;
    $n = ((ord($h[$o]) & 0x7f) << 24) | (ord($h[$o + 1]) << 16) | (ord($h[$o + 2]) << 8) | ord($h[$o + 3]);
    return str_pad((string)($n % 1000000), 6, '0', STR_PAD_LEFT);
}
/** Bước thời gian khớp mã (±1 bước = ±30 giây) hoặc null */
function ptTotpMatch(string $secretB32, string $code, int $after = 0): ?int {
    $code = preg_replace('/\D/', '', $code); if (strlen($code) !== 6) return null;
    $bin = ptB32Decode($secretB32); $now = intdiv(time(), 30);
    foreach ([0, -1, 1] as $d) { $s = $now + $d; if ($s > $after && hash_equals(ptTotpAt($bin, $s), $code)) return $s; }
    return null;
}
function ptTotpSecret(array $a): ?string {
    if (empty($a['totp_secret'])) return null;
    try { return \Illuminate\Support\Facades\Crypt::decryptString($a['totp_secret']); } catch (Throwable $e) { return null; }
}

/* ---------- mã khôi phục ---------- */
/** băm mã khôi phục bằng HMAC với khoá ứng dụng — lộ cơ sở dữ liệu vẫn không dò ngược được mã (mỗi mã chỉ ~40 bit) */
function ptRecoveryHash(string $code): string { return hash_hmac('sha256', $code, (string)config('app.key')); }
function ptRecoveryNew(int $acc): array {
    $codes = []; for ($i = 0; $i < 10; $i++) { $r = strtolower(ptB32Encode(random_bytes(5))); $codes[] = substr($r, 0, 4) . '-' . substr($r, 4, 4); }
    db()->prepare('UPDATE pt_accounts SET recovery_codes = ?, updated_at = ? WHERE id = ?')->execute([json_encode(array_map('ptRecoveryHash', $codes)), lnow(), $acc]);
    return $codes;
}
function ptRecoveryLeft(array $a): int { $l = json_decode((string)($a['recovery_codes'] ?? ''), true); return is_array($l) ? count($l) : 0; }
function ptRecoveryUse(array $a, string $code): bool {
    $code = strtolower(preg_replace('/[^a-z0-9]/i', '', $code)); if (strlen($code) !== 8) return false;
    $c = substr($code, 0, 4) . '-' . substr($code, 4, 4);
    $l = json_decode((string)($a['recovery_codes'] ?? ''), true); if (!is_array($l)) return false;
    $i = false; foreach ([ptRecoveryHash($c), hash('sha256', $c)] as $h) foreach ($l as $k => $v) if (is_string($v) && hash_equals($v, $h)) { $i = $k; break 2; }
    if ($i === false) return false;
    array_splice($l, $i, 1);
    db()->prepare('UPDATE pt_accounts SET recovery_codes = ? WHERE id = ?')->execute([json_encode(array_values($l)), $a['id']]);
    return true;
}

/* ---------- passkey ---------- */
/** Tên miền gắn passkey: phần tên miền chung của cổng khách và trang giới thiệu (vd dash.levals.org + levals.org → levals.org) */
function ptRpId(): string {
    $o = strtolower(trim(ptCfg('pt_passkey_rp'))); if ($o !== '') return $o;
    $h = ptHost() ?: strtolower(preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost')));
    $parts = explode('.', $h);
    return count($parts) > 2 && !filter_var($h, FILTER_VALIDATE_IP) ? implode('.', array_slice($parts, -2)) : $h;
}
function ptWebAuthn(): WebAuthn { return new WebAuthn(ptTitle() ?: 'VPN', ptRpId(), ['none', 'packed', 'apple', 'android-key', 'android-safetynet', 'fido-u2f', 'tpm'], true); }
function ptPasskeys(int $acc): array { $s = db()->prepare('SELECT * FROM pt_passkeys WHERE account_id = ? ORDER BY id'); $s->execute([$acc]); return $s->fetchAll(); }
function ptB64u(string $s): string { $s = strtr($s, '-_', '+/'); $p = strlen($s) % 4; return (string)base64_decode($s . ($p ? str_repeat('=', 4 - $p) : ''), true); }
/** Kiểm tra chữ ký passkey của tài khoản (dùng cho đăng nhập 2 bước) */
function ptPasskeyAssert(array $a, array $in, string $challenge): bool {
    $id = (string)($in['id'] ?? ''); if ($id === '') return false;
    $s = db()->prepare('SELECT * FROM pt_passkeys WHERE account_id = ? AND cred_id = ?'); $s->execute([$a['id'], $id]); $pk = $s->fetch();
    if (!$pk) return false;
    try {
        $w = ptWebAuthn();
        $w->processGet(ptB64u((string)($in['clientDataJSON'] ?? '')), ptB64u((string)($in['authenticatorData'] ?? '')), ptB64u((string)($in['signature'] ?? '')), $pk['public_key'], ByteBuffer::fromBase64Url($challenge), (int)$pk['sign_count'] ?: null, false);
        db()->prepare('UPDATE pt_passkeys SET sign_count = ?, last_used_at = ? WHERE id = ?')->execute([(int)($w->getSignatureCounter() ?? 0), lnow(), $pk['id']]);
        return true;
    } catch (Throwable $e) { error_log('[vpn] passkey ' . $e->getMessage()); return false; }
}

/* ---------- trạng thái + đăng nhập chờ ---------- */
function ptHas2fa(array $a): bool { return !empty($a['totp_on']) || (bool)ptPasskeys((int)$a['id']); }
function pt2faMethods(array $a): array { $m = []; if (!empty($a['totp_on'])) $m[] = 'totp'; if (ptPasskeys((int)$a['id'])) $m[] = 'passkey'; if (ptRecoveryLeft($a)) $m[] = 'recovery'; return $m; }
function pt2faOut(array $a): array {
    return ['totp' => !empty($a['totp_on']), 'recovery_left' => ptRecoveryLeft($a), 'rp' => ptRpId(),
        'passkeys' => array_map(fn($p) => ['id' => (int)$p['id'], 'name' => $p['name'] ?: 'Passkey', 'created_at' => iso($p['created_at']), 'last_used_at' => iso($p['last_used_at'])], ptPasskeys((int)$a['id']))];
}
/** Gọi đầu ptLogin: tài khoản bật 2 bước mà chưa xác minh → giữ đăng nhập chờ và trả need_2fa */
function pt2faGate(array $a, string $via, ?int $linkId): void {
    if (!empty($GLOBALS['pt_2fa_ok']) || $via === 'đăng ký' || $via === 'chuyển từ trang giới thiệu' || !ptHas2fa($a)) return;
    $_SESSION['pt_2fa'] = ['id' => (int)$a['id'], 'via' => $via, 'link' => $linkId, 'exp' => time() + PT_2FA_PENDING_TTL, 'tries' => 0,
        'remember' => !(array_key_exists('remember', input()) && empty(input()['remember']))];
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    out(['ok' => false, 'need_2fa' => true, 'methods' => pt2faMethods($a), 'csrf' => $_SESSION['csrf']]);
}
function pt2faPending(): array {
    $p = $_SESSION['pt_2fa'] ?? null;
    if (!is_array($p) || ($p['exp'] ?? 0) < time()) { unset($_SESSION['pt_2fa']); fail('Phiên xác minh đã hết hạn — đăng nhập lại.', 410); }
    $a = ptAcc((int)$p['id']); if (!$a) { unset($_SESSION['pt_2fa']); fail('Phiên xác minh đã hết hạn — đăng nhập lại.', 410); }
    return [$p, $a];
}
/** Xác nhận "là chính chủ" trước các thao tác nhạy cảm (tắt 2 bước / xoá passkey / tạo mã khôi phục / rút ví / chuyển tiền) — SEC-005 */
function pt2faProof(array $a, array $in): void {
    $hasTotp = !empty($a['totp_on']);
    $hasPk = (bool)ptPasskeys((int)$a['id']);

    // 1. Cho phép xác minh bằng chữ ký Passkey (thử thách dùng 1 lần trong $_SESSION['pt_proof']) nếu tài khoản đã đăng ký Passkey
    if ($hasPk && is_array($in['passkey'] ?? null)) {
        $p = $_SESSION['pt_proof'] ?? null;
        unset($_SESSION['pt_proof']);
        if (is_array($p) && ($p['id'] ?? 0) === (int)$a['id'] && ($p['exp'] ?? 0) >= time() && !empty($p['c']) && ptPasskeyAssert($a, $in['passkey'], (string)$p['c'])) {
            return;
        }
        fail('Passkey không hợp lệ hoặc đã hết thời gian chờ — thử lại.', 400);
    }

    // 2. Tài khoản bật TOTP: yêu cầu mã 6 số TOTP hoặc mã khôi phục (hoặc Passkey ở bước 1)
    if ($hasTotp) {
        $code = (string)($in['code'] ?? '');
        if ($code !== '' && ($sec = ptTotpSecret($a)) && ($st = ptTotpMatch($sec, $code, (int)$a['totp_last']))) { db()->prepare('UPDATE pt_accounts SET totp_last = ? WHERE id = ?')->execute([$st, $a['id']]); return; }
        if ($code !== '' && ptRecoveryUse($a, $code)) return;
        fail('Mã xác minh 2 bước không đúng.', 400);
    }

    // 3. Tài khoản chỉ bật Passkey (không bật TOTP): chấp nhận mã khôi phục hoặc mật khẩu (nếu có), tuyệt đối KHÔNG bỏ qua!
    if ($hasPk) {
        $code = (string)($in['code'] ?? '');
        if ($code !== '' && ptRecoveryUse($a, $code)) return;
        if ($a['pass_hash'] !== null && ($in['password'] ?? '') !== '' && ptPassCheck($a, (string)$in['password'])) return;
        fail('Hãy xác minh bằng Passkey, mã khôi phục hoặc mật khẩu.', 400);
    }

    // 4. Tài khoản có mật khẩu: bắt buộc kiểm tra mật khẩu hiện tại
    if ($a['pass_hash'] !== null) {
        if (!ptPassCheck($a, (string)($in['password'] ?? ''))) fail('Mật khẩu không đúng.', 400);
        return;
    }

    // 5. Tài khoản không mật khẩu (đăng nhập OAuth / Apple / Telegram / Magic Link) và chưa bật 2FA:
    //    Bắt buộc nhập mã OTP email ('security') HOẶC phiên đăng nhập vừa xác thực trong vòng 15 phút gần nhất!
    $code = trim((string)($in['code'] ?? ''));
    if ($code !== '') {
        ptOtpCheck((string)$a['email'], 'security', $code);
        return;
    }
    if (!empty($a['_sid'])) {
        $st = db()->prepare('SELECT created_at FROM pt_sessions WHERE id = ? AND account_id = ? AND revoked_at IS NULL');
        $st->execute([(int)$a['_sid'], (int)$a['id']]);
        $createdAt = (string)$st->fetchColumn();
        if ($createdAt !== '' && strtotime($createdAt . ' UTC') >= time() - 900) {
            return;
        }
    }
    fail('Phiên đăng nhập đã quá 15 phút trên tài khoản không mật khẩu — vui lòng đăng nhập lại hoặc đặt mật khẩu / bật xác minh 2 bước trước khi thực hiện thao tác nhạy cảm.', 403);
}

/** Điều phối các thao tác 2 bước (gọi từ switch cổng khách) */
function pt2faAction(string $action): never {
    $in = input();
    switch ($action) {
        case 'pt_2fa':
            out(pt2faOut(ptRequire()));
        case 'pt_2fa_proof_opts':
            $a = ptRequire(); requirePost(); ptRate('2fa:' . $a['id'], 20);
            $ids = array_map(fn($k) => ByteBuffer::fromBase64Url($k['cred_id']), ptPasskeys((int)$a['id']));
            if (!$ids) fail('Tài khoản chưa có passkey.');
            $w = ptWebAuthn(); $args = $w->getGetArgs($ids, 120, true, true, true, true, true, 'preferred');
            $_SESSION['pt_proof'] = ['id' => (int)$a['id'], 'c' => (string)json_decode(json_encode($w->getChallenge())), 'exp' => time() + 180];
            out(['options' => $args]);
        case 'pt_totp_setup':
            $a = ptRequire(); requirePost(); ptRate('2fa:' . $a['id'], 10);
            if (!empty($a['totp_on'])) fail('Ứng dụng xác minh đã được bật.');
            $sec = ptB32Encode(random_bytes(20)); $_SESSION['pt_totp_new'] = ['s' => $sec, 'exp' => time() + 900];
            $issuer = ptTitle() ?: 'VPN';
            out(['secret' => $sec, 'uri' => 'otpauth://totp/' . rawurlencode($issuer . ':' . $a['email']) . '?secret=' . $sec . '&issuer=' . rawurlencode($issuer) . '&digits=6&period=30']);
        case 'pt_totp_enable':
            $a = ptRequire(); requirePost(); ptRate('2fa:' . $a['id'], 10);
            $p = $_SESSION['pt_totp_new'] ?? null; if (!is_array($p) || $p['exp'] < time()) fail('Mã thiết lập đã hết hạn — bấm thiết lập lại.', 410);
            $st = ptTotpMatch($p['s'], (string)($in['code'] ?? '')); if (!$st) fail('Mã không đúng — kiểm tra giờ trên điện thoại và nhập mã đang hiện.', 400);
            db()->prepare('UPDATE pt_accounts SET totp_secret = ?, totp_on = 1, totp_last = ?, updated_at = ? WHERE id = ?')->execute([\Illuminate\Support\Facades\Crypt::encryptString($p['s']), $st, lnow(), $a['id']]);
            unset($_SESSION['pt_totp_new']);
            $codes = ptRecoveryLeft($a) ? null : ptRecoveryNew((int)$a['id']);
            ptNotify($a, 'system', 'Đã bật xác minh 2 bước', 'Từ giờ đăng nhập cần thêm mã 6 số từ ứng dụng xác minh. Không phải bạn? Đổi mật khẩu ngay.');
            if (($a['role'] ?? '') !== 'user') adminLog('2fa', 'bật ứng dụng xác minh · ' . $a['email']);
            if (function_exists('insSecEvent')) insSecEvent($a, 'totp_on');   // 2.52
            out(['ok' => true, 'codes' => $codes] + pt2faOut(ptAcc((int)$a['id'])));
        case 'pt_totp_disable':
            $a = ptRequire(); requirePost(); ptRate('2fa:' . $a['id'], 10);
            pt2faProof($a, $in);
            db()->prepare('UPDATE pt_accounts SET totp_secret = NULL, totp_on = 0, updated_at = ? WHERE id = ?')->execute([lnow(), $a['id']]);
            $a = ptAcc((int)$a['id']); if (!ptHas2fa($a)) db()->prepare('UPDATE pt_accounts SET recovery_codes = NULL WHERE id = ?')->execute([$a['id']]);
            ptNotify($a, 'system', 'Đã tắt ứng dụng xác minh', 'Đăng nhập không còn hỏi mã 6 số. Không phải bạn? Đổi mật khẩu ngay.');
            if (($a['role'] ?? '') !== 'user') adminLog('2fa', 'tắt ứng dụng xác minh · ' . $a['email']);
            if (function_exists('insSecEvent')) insSecEvent($a, 'totp_off');   // 2.52
            out(['ok' => true] + pt2faOut(ptAcc((int)$a['id'])));
        case 'pt_recovery_new':
            $a = ptRequire(); requirePost(); ptRate('2fa:' . $a['id'], 10);
            if (!ptHas2fa($a)) fail('Bật xác minh 2 bước trước.');
            pt2faProof($a, $in);
            if (function_exists('insSecEvent')) insSecEvent($a, 'recovery');   // 2.52
            out(['ok' => true, 'codes' => ptRecoveryNew((int)$a['id'])] + pt2faOut(ptAcc((int)$a['id'])));
        case 'pt_passkey_opts':
            $a = ptRequire(); requirePost(); ptRate('2fa:' . $a['id'], 20);
            $w = ptWebAuthn();
            $exclude = array_map(fn($p) => ByteBuffer::fromBase64Url($p['cred_id']), ptPasskeys((int)$a['id']));
            $args = $w->getCreateArgs(hash('sha256', 'pt' . $a['id'], true), $a['email'], $a['email'], 120, 'preferred', 'preferred', null, $exclude);
            $_SESSION['pt_pk_reg'] = ['c' => (string)json_decode(json_encode($w->getChallenge())), 'exp' => time() + 300];
            out(['options' => $args]);
        case 'pt_passkey_add':
            $a = ptRequire(); requirePost(); ptRate('2fa:' . $a['id'], 20);
            $p = $_SESSION['pt_pk_reg'] ?? null; unset($_SESSION['pt_pk_reg']);
            if (!is_array($p) || $p['exp'] < time()) fail('Đã hết thời gian — thử thêm passkey lại.', 410);
            if (count(ptPasskeys((int)$a['id'])) >= 10) fail('Mỗi tài khoản tối đa 10 passkey.');
            try {
                $d = ptWebAuthn()->processCreate(ptB64u((string)($in['clientDataJSON'] ?? '')), ptB64u((string)($in['attestationObject'] ?? '')), ByteBuffer::fromBase64Url($p['c']), false, true, false);
            } catch (Throwable $e) { fail('Không thêm được passkey: ' . $e->getMessage(), 400); }
            $cid = rtrim(strtr(base64_encode($d->credentialId), '+/', '-_'), '=');
            $name = mb_substr(trim((string)($in['name'] ?? '')) ?: deviceName(uaShort()), 0, 64);
            db()->prepare('INSERT INTO pt_passkeys (account_id, cred_id, public_key, sign_count, name, created_at) VALUES (?,?,?,?,?,?)')
                ->execute([$a['id'], $cid, $d->credentialPublicKey, (int)($d->signatureCounter ?? 0), $name, lnow()]);
            $codes = ptRecoveryLeft($a) ? null : ptRecoveryNew((int)$a['id']);
            ptNotify($a, 'system', 'Đã thêm passkey', 'Passkey "' . $name . '" có thể dùng để xác minh khi đăng nhập. Không phải bạn? Xoá passkey và đổi mật khẩu ngay.');
            if (($a['role'] ?? '') !== 'user') adminLog('2fa', 'thêm passkey ' . $name . ' · ' . $a['email']);
            if (function_exists('insSecEvent')) insSecEvent($a, 'passkey_add');   // 2.52
            out(['ok' => true, 'codes' => $codes] + pt2faOut(ptAcc((int)$a['id'])));
        case 'pt_passkey_del':
            $a = ptRequire(); requirePost(); ptRate('2fa:' . $a['id'], 10);
            pt2faProof($a, $in);
            db()->prepare('DELETE FROM pt_passkeys WHERE id = ? AND account_id = ?')->execute([int_in('id'), $a['id']]);
            $a = ptAcc((int)$a['id']); if (!ptHas2fa($a)) db()->prepare('UPDATE pt_accounts SET recovery_codes = NULL WHERE id = ?')->execute([$a['id']]);
            if (($a['role'] ?? '') !== 'user') adminLog('2fa', 'xoá passkey · ' . $a['email']);
            if (function_exists('insSecEvent')) insSecEvent($a, 'passkey_del');   // 2.52
            out(['ok' => true] + pt2faOut(ptAcc((int)$a['id'])));
        // ---- bước 2 khi đăng nhập ----
        case 'pt_2fa_opts':
            requirePost(); [$p, $a] = pt2faPending();
            $ids = array_map(fn($k) => ByteBuffer::fromBase64Url($k['cred_id']), ptPasskeys((int)$a['id']));
            if (!$ids) fail('Tài khoản chưa có passkey.');
            $w = ptWebAuthn(); $args = $w->getGetArgs($ids, 120, true, true, true, true, true, 'preferred');
            $p['c'] = (string)json_decode(json_encode($w->getChallenge())); $_SESSION['pt_2fa'] = $p;
            out(['options' => $args]);
        case 'pt_2fa_verify':
            requirePost(); [$p, $a] = pt2faPending(); ptRate('2fav:' . $a['id'], 10);
            if (($p['tries'] ?? 0) >= 6) { unset($_SESSION['pt_2fa']); fail('Sai quá nhiều lần — đăng nhập lại.', 429); }
            $ok = false;
            if (is_array($in['passkey'] ?? null)) {
                $ch = (string)($p['c'] ?? ''); unset($p['c']); $_SESSION['pt_2fa'] = $p;   // thử thách passkey chỉ dùng một lần
                $ok = $ch !== '' && ptPasskeyAssert($a, $in['passkey'], $ch);
            }
            else {
                $code = (string)($in['code'] ?? '');
                if (!empty($a['totp_on']) && ($sec = ptTotpSecret($a)) && ($st = ptTotpMatch($sec, $code, (int)$a['totp_last']))) { db()->prepare('UPDATE pt_accounts SET totp_last = ? WHERE id = ?')->execute([$st, $a['id']]); $ok = true; }
                elseif (ptRecoveryUse($a, $code)) { $ok = true; ptNotify($a, 'system', 'Đã dùng một mã khôi phục', 'Còn ' . max(0, ptRecoveryLeft(ptAcc((int)$a['id']))) . ' mã. Tạo bộ mã mới trong Tài khoản → Cài đặt bảo mật nếu sắp hết.'); }
            }
            if (!$ok) { $p['tries'] = ($p['tries'] ?? 0) + 1; $_SESSION['pt_2fa'] = $p; fail(is_array($in['passkey'] ?? null) ? 'Passkey không hợp lệ — thử lại hoặc dùng mã 6 số.' : 'Mã xác minh không đúng.', 400); }
            unset($_SESSION['pt_2fa']);
            if (empty($p['remember'])) config(['session.expire_on_close' => true]);
            $GLOBALS['pt_2fa_ok'] = true;
            ptLogin($a, $p['via'] . ' + xác minh 2 bước', $p['link'] ?? null);
    }
    fail('Thao tác không tồn tại.', 404);
}
