<?php
/*
 * 2.5.0 · Đăng nhập bằng tài khoản ngoài (OAuth 2.0, luồng authorization code) — theo cách của ProxyPanel (đăng nhập / liên kết /
 * đăng ký qua Facebook, X, LinkedIn, GitHub, GitLab, Bitbucket, Slack), viết lại gọn cho cổng khách:
 *  - Một địa chỉ callback cho mỗi nhà cung cấp: <cổng khách>/oauth/{type}/callback — đăng nhập, liên kết, đăng ký đều đi qua đây
 *    (ProxyPanel tách /login /bind /register; ở đây ý định được ghi trong phiên cùng state nên chỉ cần khai báo một link).
 *  - state ngẫu nhiên 128-bit, dùng một lần, hết hạn 10 phút; PKCE S256 cho mọi nhà cung cấp hỗ trợ (X bắt buộc).
 *  - Tự liên kết với tài khoản có sẵn theo email CHỈ KHI nhà cung cấp xác nhận email đã xác minh.
 *  - Google (Google Identity Services), Apple, Telegram vẫn chạy theo cách cũ trong portal.php.
 * Bảng pt_oauth (migration 2026_11_16_000570). Client Secret là bí mật (PT_SECRETS) — trang quản trị chỉ trả về dạng che.
 */

const PT_OAUTH_TTL = 600;

/** Thông số từng nhà cung cấp: auth/token/user, scope, có PKCE không, cách gửi client secret */
function ptOauthDefs(): array {
    $gl = rtrim(ptCfg('pt_oa_gitlab_url') ?: 'https://gitlab.com', '/');
    return [
        'facebook' => ['name' => 'Facebook', 'auth' => 'https://www.facebook.com/v21.0/dialog/oauth', 'token' => 'https://graph.facebook.com/v21.0/oauth/access_token',
            'scope' => 'email public_profile', 'pkce' => false, 'basic' => false, 'console' => 'developers.facebook.com → My Apps → Facebook Login → Settings → Valid OAuth Redirect URIs'],
        'twitter' => ['name' => 'X (Twitter)', 'auth' => 'https://x.com/i/oauth2/authorize', 'token' => 'https://api.x.com/2/oauth2/token',
            'scope' => 'users.read tweet.read', 'pkce' => true, 'basic' => true, 'console' => 'developer.x.com → Project → App → User authentication settings (OAuth 2.0, Web App) → Callback URI'],
        'linkedin' => ['name' => 'LinkedIn', 'auth' => 'https://www.linkedin.com/oauth/v2/authorization', 'token' => 'https://www.linkedin.com/oauth/v2/accessToken',
            'scope' => 'openid profile email', 'pkce' => false, 'basic' => false, 'console' => 'linkedin.com/developers → App → Products: "Sign In with LinkedIn using OpenID Connect" → Auth → Authorized redirect URLs'],
        'github' => ['name' => 'GitHub', 'auth' => 'https://github.com/login/oauth/authorize', 'token' => 'https://github.com/login/oauth/access_token',
            'scope' => 'read:user user:email', 'pkce' => true, 'basic' => false, 'console' => 'github.com/settings/developers → OAuth Apps → Authorization callback URL'],
        'gitlab' => ['name' => 'GitLab', 'auth' => $gl . '/oauth/authorize', 'token' => $gl . '/oauth/token', 'base' => $gl,
            'scope' => 'read_user', 'pkce' => true, 'basic' => false, 'console' => 'GitLab → Preferences → Applications (scope read_user) → Redirect URI'],
        'bitbucket' => ['name' => 'Bitbucket', 'auth' => 'https://bitbucket.org/site/oauth2/authorize', 'token' => 'https://bitbucket.org/site/oauth2/access_token',
            'scope' => '', 'pkce' => false, 'basic' => true, 'console' => 'Bitbucket → Workspace settings → OAuth consumers (quyền Account: Email, Read) → Callback URL'],
        'discord' => ['name' => 'Discord', 'auth' => 'https://discord.com/oauth2/authorize', 'token' => 'https://discord.com/api/oauth2/token',
            'scope' => 'identify email', 'pkce' => true, 'basic' => false, 'console' => 'discord.com/developers/applications → OAuth2 → Redirects (bot token ở mục Bot dùng để nhắn khách)'],
        'slack' => ['name' => 'Slack', 'auth' => 'https://slack.com/openid/connect/authorize', 'token' => 'https://slack.com/api/openid.connect.token',
            'scope' => 'openid email profile', 'pkce' => false, 'basic' => false, 'console' => 'api.slack.com/apps → OAuth & Permissions → Redirect URLs (bật Sign in with Slack)'],
    ];
}
function ptOauthId(string $p): string { return trim(ptCfg('pt_oa_' . $p . '_id')); }
function ptOauthOn(string $p): bool {
    return isset(ptOauthDefs()[$p]) && ptCfg('pt_oa_' . $p . '_on') === '1' && ptOauthId($p) !== '' && ptCfg('pt_oa_' . $p . '_secret') !== '';
}
function ptOauthOrigin(): string { return preg_replace('#^(https?://[^/]+).*$#', '$1', ptBase()); }
function ptOauthCallback(string $p): string { return ptOauthOrigin() . '/oauth/' . $p . '/callback'; }
/** Nút đăng nhập cho trang khách (ptPublicCfg) */
function ptOauthPublic(): array {
    $o = [];
    foreach (ptOauthDefs() as $k => $d) if (ptOauthOn($k)) $o[] = ['id' => $k, 'name' => $d['name'], 'url' => ptOauthOrigin() . '/oauth/' . $k];
    return $o;
}
/** Cho trang quản trị: link callback cần khai báo + nơi lấy Client ID */
function ptOauthAdmin(): array {
    $o = [];
    foreach (ptOauthDefs() as $k => $d) $o[] = ['id' => $k, 'name' => $d['name'], 'callback' => ptOauthCallback($k), 'console' => $d['console'], 'ready' => ptOauthOn($k)];
    return $o;
}

function ptOauthRedirect(string $url): never {
    $r = new \Illuminate\Http\RedirectResponse($url);
    $r->headers->set('Cache-Control', 'no-store'); $r->headers->set('Referrer-Policy', 'no-referrer');
    throw new \App\Core\ApiResponse($r);
}
/** Lỗi trong luồng chuyển trang: ghi vào phiên rồi về trang đăng nhập (trang đọc lại qua pt_oauth_result) */
function ptOauthBack(string $msg, array $extra = [], ?string $to = null): never {
    $to ??= $GLOBALS['pt_oa_back'] ?? 'login';
    $_SESSION['pt_oa_msg'] = ['error' => $msg] + $extra + ['exp' => time() + 300];
    ptOauthRedirect(ptUrl($to . (str_contains($to, '?') ? '&' : '?') . 'oauth=1'));
}

/** Bước 1 — GET /oauth/{type}[?intent=bind|register&invite=…]: tạo state (+PKCE) rồi chuyển sang nhà cung cấp */
function ptOauthStart(string $p): never {
    $defs = ptOauthDefs(); if (!isset($defs[$p])) abort(404);
    if (!ptOn()) abort(404);
    $GLOBALS['pt_oa_back'] = ($_GET['intent'] ?? '') === 'bind' ? 'profile?tab=security' : 'login';   // Octane giữ biến toàn cục giữa các lượt → luôn đặt lại
    if (!\App\Http\Controllers\RestController::rateOk('pt:oa:' . clientIp(), 30)) ptOauthBack('Thao tác quá nhanh — đợi một phút rồi thử lại.');
    if (!ptOauthOn($p)) ptOauthBack('Cách đăng nhập này đang tắt.');
    $d = $defs[$p]; $intent = (string)($_GET['intent'] ?? 'login'); if (!in_array($intent, ['login', 'bind', 'register'], true)) $intent = 'login';
    $acc = null;
    if ($intent === 'bind') { $me = ptMe(); if (!$me) ptOauthBack('Bạn cần đăng nhập trước khi liên kết.'); $acc = (int)$me['id']; }
    $state = bin2hex(random_bytes(16)); $verifier = $d['pkce'] ? rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=') : null;
    $pend = array_filter((array)($_SESSION['pt_oa'] ?? []), fn($x) => is_array($x) && ($x['exp'] ?? 0) > time());
    $pend = array_slice($pend, -4, 4, true);   // tối đa 5 lượt đang chờ (nhiều tab)
    $pend[$state] = ['p' => $p, 'v' => $verifier, 'i' => $intent, 'acc' => $acc, 'inv' => mb_substr(strtoupper(trim((string)($_GET['invite'] ?? ''))), 0, 32),
        'next' => preg_match('#^[a-z][a-z0-9/_-]{0,40}$#D', (string)($_GET['next'] ?? '')) ? (string)$_GET['next'] : '', 'exp' => time() + PT_OAUTH_TTL];
    $_SESSION['pt_oa'] = $pend;
    $q = ['client_id' => ptOauthId($p), 'redirect_uri' => ptOauthCallback($p), 'response_type' => 'code', 'state' => $state];
    if ($d['scope'] !== '') $q['scope'] = $d['scope'];
    if ($verifier) { $q['code_challenge'] = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='); $q['code_challenge_method'] = 'S256'; }
    if ($p === 'bitbucket') unset($q['redirect_uri']);   // Bitbucket dùng Callback URL khai báo sẵn trong consumer
    ptOauthRedirect($d['auth'] . '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986));
}

/** Đổi code lấy access token */
function ptOauthToken(string $p, string $code, ?string $verifier): string {
    $d = ptOauthDefs()[$p]; $id = ptOauthId($p); $sec = ptCfg('pt_oa_' . $p . '_secret');
    $f = ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => ptOauthCallback($p)];
    if ($verifier) $f['code_verifier'] = $verifier;
    if ($p === 'bitbucket') unset($f['redirect_uri']);
    $userpwd = null;
    if ($d['basic']) { $userpwd = $id . ':' . $sec; if ($p === 'twitter') $f['client_id'] = $id; }
    else { $f['client_id'] = $id; $f['client_secret'] = $sec; }
    [$st, $raw, $j] = ptHttp($d['token'], 'POST', http_build_query($f), ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'], 15, $userpwd);
    $tok = is_array($j) ? (string)($j['access_token'] ?? '') : '';
    if ($tok === '' && is_string($raw) && str_contains($raw, 'access_token=')) { parse_str($raw, $kv); $tok = (string)($kv['access_token'] ?? ''); }   // GitHub cũ trả dạng form
    if ($st >= 400 || $tok === '' || (is_array($j) && isset($j['ok']) && !$j['ok'])) {
        error_log('[oauth] token ' . $p . ' ' . $st . ' ' . mb_substr(preg_replace('/"access_token"\s*:\s*"[^"]+"/', '"access_token":"…"', (string)$raw), 0, 300));
        ptOauthBack('Không xác thực được với ' . $d['name'] . ' — kiểm tra Client ID / Secret và link callback.');
    }
    return $tok;
}
/** GET JSON bằng access token */
function ptOauthGet(string $url, string $tok): ?array {
    [$st, , $j] = ptHttp($url, 'GET', null, ['Accept: application/json', 'Authorization: Bearer ' . $tok, 'User-Agent: ' . (ptTitle() ?: 'VPN') . '-oauth'], 12);
    return $st >= 200 && $st < 300 && is_array($j) ? $j : null;
}
/** Hồ sơ chuẩn hoá: uid (bắt buộc), name, email (chữ thường), verified (email đã xác minh bên nhà cung cấp) */
function ptOauthProfile(string $p, string $tok): array {
    $u = null; $email = ''; $verified = false; $uid = ''; $name = '';
    switch ($p) {
        case 'facebook':
            $proof = hash_hmac('sha256', $tok, ptCfg('pt_oa_facebook_secret'));
            $u = ptOauthGet('https://graph.facebook.com/v21.0/me?fields=id,name,email&appsecret_proof=' . $proof, $tok);
            $uid = (string)($u['id'] ?? ''); $name = (string)($u['name'] ?? ''); $email = (string)($u['email'] ?? ''); $verified = $email !== '';   // Graph chỉ trả email chính đã xác nhận
            break;
        case 'discord':
            $u = ptOauthGet('https://discord.com/api/users/@me', $tok);
            $uid = (string)($u['id'] ?? ''); $name = (string)(($u['global_name'] ?? '') ?: ($u['username'] ?? ''));
            $email = (string)($u['email'] ?? ''); $verified = $email !== '' && !empty($u['verified']);
            break;
        case 'twitter':
            $u = ptOauthGet('https://api.x.com/2/users/me', $tok)['data'] ?? null;
            $uid = (string)($u['id'] ?? ''); $name = (string)($u['name'] ?? '') ?: '@' . ($u['username'] ?? '');
            break;
        case 'linkedin': case 'slack':
            $u = ptOauthGet($p === 'linkedin' ? 'https://api.linkedin.com/v2/userinfo' : 'https://slack.com/api/openid.connect.userInfo', $tok);
            if ($p === 'slack' && is_array($u) && empty($u['ok'])) $u = null;
            $sub = (string)($u['sub'] ?? '');
            $uid = $p === 'slack' && $sub !== '' ? (string)($u['https://slack.com/team_id'] ?? '') . ':' . $sub : $sub;
            $name = (string)($u['name'] ?? ''); $email = (string)($u['email'] ?? '');
            $verified = $email !== '' && filter_var($u['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN);
            break;
        case 'github':
            $u = ptOauthGet('https://api.github.com/user', $tok);
            $uid = (string)($u['id'] ?? ''); $name = (string)(($u['name'] ?? '') ?: ($u['login'] ?? ''));
            foreach ((array)ptOauthGet('https://api.github.com/user/emails', $tok) as $e) if (is_array($e) && !empty($e['primary'])) { $email = (string)($e['email'] ?? ''); $verified = !empty($e['verified']); }
            break;
        case 'gitlab':
            $u = ptOauthGet(ptOauthDefs()['gitlab']['base'] . '/api/v4/user', $tok);
            $uid = (string)($u['id'] ?? ''); $name = (string)(($u['name'] ?? '') ?: ($u['username'] ?? ''));
            $email = (string)($u['email'] ?? ''); $verified = $email !== '' && !empty($u['confirmed_at']);
            break;
        case 'bitbucket':
            $u = ptOauthGet('https://api.bitbucket.org/2.0/user', $tok);
            $uid = (string)($u['uuid'] ?? ($u['account_id'] ?? '')); $name = (string)(($u['display_name'] ?? '') ?: ($u['nickname'] ?? ''));
            foreach ((array)(ptOauthGet('https://api.bitbucket.org/2.0/user/emails', $tok)['values'] ?? []) as $e) if (is_array($e) && !empty($e['is_primary'])) { $email = (string)($e['email'] ?? ''); $verified = !empty($e['is_confirmed']); }
            break;
    }
    if ($uid === '' || $uid === ':') { error_log('[oauth] profile ' . $p . ' trống'); ptOauthBack('Không đọc được thông tin tài khoản ' . ptOauthDefs()[$p]['name'] . '.'); }
    $email = strtolower(trim($email)); if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) { $email = ''; $verified = false; }
    return ['uid' => mb_substr($uid, 0, 191), 'name' => mb_substr(trim($name), 0, 120), 'email' => $email, 'verified' => $verified];
}

function ptOauthFind(string $p, string $uid): ?array {
    $s = db()->prepare('SELECT * FROM pt_oauth WHERE provider = ? AND uid = ?'); $s->execute([$p, $uid]); return $s->fetch() ?: null;
}
function ptOauthLink(int $acc, string $p, array $u): void {
    db()->prepare('DELETE FROM pt_oauth WHERE account_id = ? AND provider = ?')->execute([$acc, $p]);
    db()->prepare('INSERT INTO pt_oauth (account_id, provider, uid, name, email, created_at, last_used_at) VALUES (?,?,?,?,?,?,?)')
        ->execute([$acc, $p, $u['uid'], $u['name'] ?: null, $u['email'] ?: null, lnow(), lnow()]);
}
/** Chạy ptLogin (vốn trả JSON) trong luồng chuyển trang: đăng nhập xong → về trang chủ; cần 2 bước → trang đăng nhập hiện bước nhập mã */
function ptOauthLogin(array $a, string $via, string $next): never {
    try { ptLogin($a, $via); }
    catch (\App\Core\ApiResponse $e) {
        $j = json_decode((string)$e->response->getContent(), true) ?: [];
        if (!empty($j['ok'])) ptOauthRedirect(ptUrl($next ?: 'home'));
        if (!empty($j['need_2fa'])) ptOauthRedirect(ptUrl('login?oauth=1'));
        ptOauthBack((string)($j['error'] ?? 'Không đăng nhập được.'));
    }
}

/** Bước 2 — GET /oauth/{type}/callback?code=…&state=… */
function ptOauthCallbackRun(string $p): never {
    $defs = ptOauthDefs(); if (!isset($defs[$p]) || !ptOn()) abort(404);
    $GLOBALS['pt_oa_back'] = 'login';
    $state = (string)($_GET['state'] ?? ''); $pend = (array)($_SESSION['pt_oa'] ?? []);
    $c = preg_match('/^[a-f0-9]{32}$/D', $state) && isset($pend[$state]) && is_array($pend[$state]) ? $pend[$state] : null;
    if ($c) { unset($pend[$state]); $_SESSION['pt_oa'] = $pend; }   // state dùng một lần
    if (!$c || ($c['p'] ?? '') !== $p || ($c['exp'] ?? 0) < time()) ptOauthBack('Phiên đăng nhập đã hết hạn hoặc không hợp lệ — thử lại.');
    $back = $c['i'] === 'bind' ? 'profile?tab=security' : 'login'; $GLOBALS['pt_oa_back'] = $back;
    if (isset($_GET['error'])) ptOauthBack(($_GET['error'] ?? '') === 'access_denied' ? 'Bạn đã huỷ đăng nhập bằng ' . $defs[$p]['name'] . '.' : 'Không đăng nhập được bằng ' . $defs[$p]['name'] . '.', [], $back);
    if (!ptOauthOn($p)) ptOauthBack('Cách đăng nhập này đang tắt.', [], $back);
    if (!\App\Http\Controllers\RestController::rateOk('pt:oacb:' . clientIp(), 20)) ptOauthBack('Thao tác quá nhanh — đợi một phút rồi thử lại.', [], $back);
    $code = (string)($_GET['code'] ?? ''); if ($code === '' || strlen($code) > 2048) ptOauthBack('Thiếu mã xác thực từ ' . $defs[$p]['name'] . '.', [], $back);
    $u = ptOauthProfile($p, ptOauthToken($p, $code, $c['v'] ?? null));
    $name = $defs[$p]['name']; $link = ptOauthFind($p, $u['uid']);

    if ($c['i'] === 'bind') {   // liên kết vào tài khoản đang đăng nhập
        $me = ptMe(); if (!$me || (int)$me['id'] !== (int)$c['acc']) ptOauthBack('Phiên đăng nhập đã thay đổi — đăng nhập lại rồi liên kết.');
        if ($link && (int)$link['account_id'] !== (int)$me['id']) ptOauthBack('Tài khoản ' . $name . ' này đã liên kết với một tài khoản khác.', [], 'profile?tab=security');
        ptOauthLink((int)$me['id'], $p, $u);
        $_SESSION['pt_oa_msg'] = ['ok' => 'Đã liên kết ' . $name . '.', 'exp' => time() + 300];
        ptOauthRedirect(ptUrl('profile?tab=security&oauth=1'));
    }
    if ($link) {
        $a = ptAcc((int)$link['account_id']);
        if ($a) { db()->prepare('UPDATE pt_oauth SET last_used_at = ?, name = ?, email = ? WHERE id = ?')->execute([lnow(), $u['name'] ?: $link['name'], $u['email'] ?: $link['email'], $link['id']]); ptOauthLogin($a, $name, $c['next']); }
        db()->prepare('DELETE FROM pt_oauth WHERE id = ?')->execute([$link['id']]);   // tài khoản đã bị xoá
    }
    if ($u['email'] !== '' && ($a = ptAccByEmail($u['email']))) {
        if (!$u['verified']) ptOauthBack('Email ' . $u['email'] . ' đã có tài khoản nhưng ' . $name . ' chưa xác minh email này — đăng nhập bằng email rồi liên kết ' . $name . ' trong Hồ sơ.');
        ptOauthLink((int)$a['id'], $p, $u); ptOauthLogin($a, $name, $c['next']);
    }
    // tài khoản mới
    if ($u['email'] === '') ptOauthBack($name . ' không cho biết email — hãy đăng ký bằng email trước, rồi liên kết ' . $name . ' trong Hồ sơ.');
    if (!$u['verified']) ptOauthBack('Email của bạn bên ' . $name . ' chưa được xác minh — hãy xác minh email ở ' . $name . ' hoặc đăng ký bằng email.');
    if ($e = ptEmailOk($u['email'])) ptOauthBack($e);
    try { $a = ptCreate($u['email'], null, (string)($c['inv'] ?? '')); }
    catch (\App\Core\ApiResponse $e) {
        $j = json_decode((string)$e->response->getContent(), true) ?: [];
        ptOauthBack((string)($j['error'] ?? 'Không tạo được tài khoản.'), ($j['code'] ?? '') === 'need_invite' ? ['code' => 'need_invite', 'provider' => $p] : [], 'login' . (($j['code'] ?? '') === 'need_invite' ? '?mode=register' : ''));
    }
    ptOauthLink((int)$a['id'], $p, $u);
    ptOauthLogin($a, $name, $c['next']);
}

/** Các thao tác JSON của cổng khách */
function ptOauthAction(string $action): never {
    switch ($action) {
        case 'pt_oauth_result':   // trang đăng nhập / hồ sơ đọc kết quả sau khi chuyển về (lỗi, cần 2 bước, đã liên kết)
            $m = $_SESSION['pt_oa_msg'] ?? null; unset($_SESSION['pt_oa_msg']);
            $o = is_array($m) && ($m['exp'] ?? 0) > time() ? array_diff_key($m, ['exp' => 1]) : [];
            $p2 = $_SESSION['pt_2fa'] ?? null;
            if (!$o && is_array($p2) && ($p2['exp'] ?? 0) > time() && ($a = ptAcc((int)$p2['id']))) {
                if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
                $o = ['need_2fa' => true, 'methods' => pt2faMethods($a), 'csrf' => $_SESSION['csrf']];
            }
            out($o ?: ['none' => true]);
        case 'pt_oauth_list':
            $a = ptRequire();
            $s = db()->prepare('SELECT * FROM pt_oauth WHERE account_id = ?'); $s->execute([$a['id']]); $mine = [];
            foreach ($s->fetchAll() as $r) $mine[$r['provider']] = $r;
            $o = [];
            foreach (ptOauthDefs() as $k => $d) {
                $on = ptOauthOn($k); $l = $mine[$k] ?? null; if (!$on && !$l) continue;
                $o[] = ['id' => $k, 'name' => $d['name'], 'on' => $on, 'url' => $on ? ptOauthOrigin() . '/oauth/' . $k . '?intent=bind' : null,
                    'linked' => $l ? ['name' => $l['name'], 'email' => $l['email'], 'at' => iso($l['created_at'])] : null,
                    'im' => in_array($k, ['discord', 'slack'], true) && ptImBots()[$k], 'notify' => $l ? (bool)($l['notify'] ?? 1) : false];
            }
            out(['items' => $o]);
        case 'pt_oauth_notify':   // 2.6.0: bật/tắt nhận thông báo qua Discord / Slack đã liên kết
            $a = ptRequire(); requirePost(); ptRate('oan:' . $a['id'], 20);
            $p = (string)(input()['provider'] ?? ''); if (!in_array($p, ['discord', 'slack'], true)) fail('Nhà cung cấp không hợp lệ.');
            db()->prepare('UPDATE pt_oauth SET notify = ? WHERE account_id = ? AND provider = ?')->execute([!empty(input()['on']) ? 1 : 0, $a['id'], $p]);
            out(['ok' => true]);
        case 'pt_oauth_unlink':
            $a = ptRequire(); requirePost(); ptRate('oau:' . $a['id'], 10);
            $p = (string)(input()['provider'] ?? ''); if (!isset(ptOauthDefs()[$p])) fail('Nhà cung cấp không hợp lệ.');
            $n = db()->prepare('SELECT COUNT(*) FROM pt_oauth WHERE account_id = ? AND provider <> ?'); $n->execute([$a['id'], $p]);
            $other = (int)$n->fetchColumn() > 0 || !empty($a['pass_hash']) || !empty($a['google_sub']) || !empty($a['apple_sub']) || !empty($a['tg_id']) || (ptCfg('pt_magic_on') === '1' && ptMailReady());
            if (!$other) fail('Đây là cách đăng nhập duy nhất của bạn — hãy đặt mật khẩu trước khi huỷ liên kết.');
            db()->prepare('DELETE FROM pt_oauth WHERE account_id = ? AND provider = ?')->execute([$a['id'], $p]);
            out(['ok' => true]);
    }
    fail('Không có thao tác này.', 404);
}
