<?php
/*
 * 2.6.0 · Bot Discord + Slack (theo SSPanel-UIM Services/IM/{Discord,Slack}.php — viết lại, gọi thẳng HTTPS):
 *  - Báo quản trị (ticket mới, thanh toán…): mọi tin gửi cho admin qua Telegram (ptAdminTg) được gửi thêm vào webhook Discord / Slack nếu có.
 *  - Báo khách: khách liên kết Discord / Slack trong Hồ sơ (OAuth, portal_oauth.php) → ptNotify gửi tin nhắn riêng qua bot
 *    (Discord: bot token, khách phải chung ít nhất một server với bot; Slack: bot token có quyền chat:write, khách trong cùng workspace).
 *  Bí mật: pt_discord_webhook, pt_slack_webhook, pt_discord_bot, pt_slack_bot (chỉ trả về dạng che).
 */

function ptImDiscordHookOk(string $u): bool { return (bool)preg_match('#^https://(?:(?:ptb|canary)\.)?discord(?:app)?\.com/api/webhooks/\d{5,25}/[\w-]{20,120}$#D', $u); }
function ptImSlackHookOk(string $u): bool { return (bool)preg_match('#^https://hooks\.slack\.com/(?:services|workflows|triggers)/[\w/-]{10,200}$#D', $u); }

/** Tin HTML kiểu Telegram (<b>, <code>, <i>) → markdown Discord / mrkdwn Slack */
function ptImFormat(string $text, bool $html, string $to): string {
    if (!$html) return $text;
    $b = $to === 'slack' ? '*' : '**'; $i = '_';
    $t = preg_replace(['#</?b>#i', '#</?strong>#i', '#</?i>#i', '#</?em>#i', '#</?code>#i'], [$b, $b, $i, $i, '`'], $text);
    $t = preg_replace('#<a href="([^"]+)">(.*?)</a>#i', $to === 'slack' ? '<$1|$2>' : '[$2]($1)', $t);
    return html_entity_decode(strip_tags($t), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/** Báo admin qua webhook (gọi từ ptAdminTg) */
function ptImAdmin(string $text, bool $html = false): void {
    $d = ptCfg('pt_discord_webhook'); $s = ptCfg('pt_slack_webhook');
    if ($d === '' && $s === '') return;
    deferAfter(function () use ($d, $s, $text, $html) {
        if ($d !== '' && ptImDiscordHookOk($d)) ptImDiscordHook($d, ptImFormat($text, $html, 'discord'));
        if ($s !== '' && ptImSlackHookOk($s)) ptImSlackHook($s, ptImFormat($text, $html, 'slack'));
    });
}
function ptImDiscordHook(string $url, string $msg): array {
    // Discord giới hạn 2000 ký tự; tắt @everyone / @here
    return ptHttp($url, 'POST', json_encode(['content' => mb_substr($msg, 0, 1990), 'username' => mb_substr(ptTitle() ?: 'VPN', 0, 80), 'allowed_mentions' => ['parse' => []]], JSON_UNESCAPED_UNICODE),
        ['Content-Type: application/json'], 10);
}
function ptImSlackHook(string $url, string $msg): array {
    return ptHttp($url, 'POST', json_encode(['text' => mb_substr($msg, 0, 3900)], JSON_UNESCAPED_UNICODE), ['Content-Type: application/json'], 10);
}

/** Tin nhắn riêng qua bot Discord (mở kênh DM rồi gửi) */
function ptImDiscordDm(string $userId, string $msg): bool {
    $tok = ptCfg('pt_discord_bot'); if ($tok === '' || !preg_match('/^\d{5,25}$/D', $userId)) return false;
    $h = ['Content-Type: application/json', 'Authorization: Bot ' . $tok, 'User-Agent: DiscordBot (' . ptBase() . ', 2.6)'];
    $ch = \Illuminate\Support\Facades\Cache::get('pt:dcdm:' . $userId);
    if (!$ch) {
        [$st, , $j] = ptHttp('https://discord.com/api/v10/users/@me/channels', 'POST', json_encode(['recipient_id' => $userId]), $h, 10);
        if ($st !== 200 || empty($j['id'])) { error_log('[im] discord dm ' . $st . ' ' . json_encode($j)); return false; }
        $ch = (string)$j['id']; \Illuminate\Support\Facades\Cache::put('pt:dcdm:' . $userId, $ch, 86400);
    }
    [$st, , $j] = ptHttp('https://discord.com/api/v10/channels/' . rawurlencode($ch) . '/messages', 'POST',
        json_encode(['content' => mb_substr($msg, 0, 1990), 'allowed_mentions' => ['parse' => []]], JSON_UNESCAPED_UNICODE), $h, 10);
    if ($st !== 200) { \Illuminate\Support\Facades\Cache::forget('pt:dcdm:' . $userId); error_log('[im] discord send ' . $st . ' ' . json_encode($j)); }
    return $st === 200;
}
/** Tin nhắn riêng qua bot Slack (chat.postMessage tới user ID = mở DM với app) */
function ptImSlackDm(string $uid, string $msg): bool {
    $tok = ptCfg('pt_slack_bot'); if ($tok === '') return false;
    $user = str_contains($uid, ':') ? substr($uid, strpos($uid, ':') + 1) : $uid;   // pt_oauth lưu "team:user"
    if (!preg_match('/^[UW][A-Z0-9]{5,20}$/D', $user)) return false;
    [$st, , $j] = ptHttp('https://slack.com/api/chat.postMessage', 'POST', json_encode(['channel' => $user, 'text' => mb_substr($msg, 0, 3900)], JSON_UNESCAPED_UNICODE),
        ['Content-Type: application/json; charset=utf-8', 'Authorization: Bearer ' . $tok], 10);
    if ($st !== 200 || empty($j['ok'])) { error_log('[im] slack ' . $st . ' ' . json_encode($j)); return false; }
    return true;
}

/** Bot nào đang bật (để Hồ sơ khách hiện công tắc "nhận thông báo") */
function ptImBots(): array { return ['discord' => ptCfg('pt_discord_bot') !== '', 'slack' => ptCfg('pt_slack_bot') !== '']; }

/** Gửi thông báo cho khách qua Discord / Slack đã liên kết (gọi từ ptNotify) */
function ptImUser(array $a, string $text): void {
    $bots = ptImBots(); if (!$bots['discord'] && !$bots['slack']) return;
    try {
        $s = db()->prepare("SELECT provider, uid FROM pt_oauth WHERE account_id = ? AND notify = 1 AND provider IN ('discord','slack')"); $s->execute([$a['id']]);
        $rows = $s->fetchAll();
    } catch (Throwable $e) { return; }
    if (!$rows) return;
    deferAfter(function () use ($rows, $text, $bots) {
        foreach ($rows as $r) {
            if ($r['provider'] === 'discord' && $bots['discord']) ptImDiscordDm($r['uid'], $text);
            if ($r['provider'] === 'slack' && $bots['slack']) ptImSlackDm($r['uid'], $text);
        }
    });
}

/** Nút "Gửi thử" trong trang quản trị */
function ptImTest(string $kind): void {
    $msg = '✅ ' . (ptTitle() ?: 'VPN') . ' — thử gửi thông báo lúc ' . gmdate('H:i:s') . ' UTC. Cấu hình đã đúng.';
    switch ($kind) {
        case 'discord_webhook':
            $u = ptCfg('pt_discord_webhook'); if (!ptImDiscordHookOk($u)) fail('Chưa có webhook Discord hợp lệ (https://discord.com/api/webhooks/…). Lưu cài đặt trước khi thử.');
            [$st, $raw] = ptImDiscordHook($u, $msg); if ($st < 200 || $st >= 300) fail('Discord báo lỗi HTTP ' . $st . ': ' . mb_substr((string)$raw, 0, 200)); break;
        case 'slack_webhook':
            $u = ptCfg('pt_slack_webhook'); if (!ptImSlackHookOk($u)) fail('Chưa có webhook Slack hợp lệ (https://hooks.slack.com/…). Lưu cài đặt trước khi thử.');
            [$st, $raw] = ptImSlackHook($u, $msg); if ($st !== 200) fail('Slack báo lỗi HTTP ' . $st . ': ' . mb_substr((string)$raw, 0, 200)); break;
        case 'discord_bot': case 'slack_bot':
            $p = $kind === 'discord_bot' ? 'discord' : 'slack'; $me = ptMe();
            $s = db()->prepare('SELECT uid FROM pt_oauth WHERE account_id = ? AND provider = ?'); $s->execute([$me['id'] ?? 0, $p]); $uid = $s->fetchColumn();
            if (!$uid) fail('Tài khoản admin của bạn chưa liên kết ' . ucfirst($p) . ' (Hồ sơ → Bảo mật → Tài khoản liên kết).');
            if (!($p === 'discord' ? ptImDiscordDm((string)$uid, $msg) : ptImSlackDm((string)$uid, $msg)))
                fail($p === 'discord' ? 'Bot Discord không nhắn được — kiểm tra bot token và bạn có chung server với bot chưa.' : 'Bot Slack không nhắn được — kiểm tra bot token (quyền chat:write) và bạn ở cùng workspace.');
            break;
        default: fail('Loại không hợp lệ.');
    }
    out(['ok' => true]);
}
