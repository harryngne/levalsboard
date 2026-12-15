<?php
/*
 * 2.6.0 · Gửi email qua nhiều dịch vụ + hàng đợi email tích hợp (theo SSPanel-UIM: Services/Mail/* + email_queue + Cron::processEmailQueue —
 * viết lại, không dùng SDK nào: mọi dịch vụ gọi thẳng HTTPS bằng ptHttp, riêng SMTP dùng Symfony Mailer có sẵn).
 *
 * Dịch vụ: smtp · mailgun · sendgrid · postmark · resend · postal · brevo · mailchimp (Mandrill) · ses (Amazon SES v2, ký SigV4) · alibaba (DirectMail)
 * Hàng đợi: bảng pt_mail_queue. ptMail() ghi vào hàng đợi rồi gửi ngay sau khi trả lời (hoặc qua Horizon nếu bật);
 *  vpnTick (5 giây/lần) gửi nốt thư còn chờ, thử lại tối đa PT_MAIL_TRIES lần (1 → 5 → 15 → 60 phút), quá thì đánh dấu "failed" để admin xem / gửi lại.
 * Cài đặt: pt_mail_driver, pt_mail_key / pt_mail_secret (bí mật), pt_mail_domain, pt_mail_region; địa chỉ gửi vẫn là pt_smtp_from / pt_smtp_name.
 */

const PT_MAIL_TRIES = 5;

function ptMailDrivers(): array {
    // f: các ô cần điền (key, secret, domain, region) — nhãn hiển thị ở trang quản trị
    return [
        'smtp' => ['name' => 'SMTP', 'f' => []],
        'mailgun' => ['name' => 'Mailgun', 'f' => ['key' => 'API key', 'domain' => 'Tên miền gửi (vd mg.levals.org)', 'region' => 'Khu vực: us / eu']],
        'sendgrid' => ['name' => 'SendGrid', 'f' => ['key' => 'API key']],
        'postmark' => ['name' => 'Postmark', 'f' => ['key' => 'Server token', 'region' => 'Message stream (mặc định outbound)']],
        'resend' => ['name' => 'Resend', 'f' => ['key' => 'API key']],
        'postal' => ['name' => 'Postal', 'f' => ['key' => 'Server API key', 'domain' => 'Máy chủ Postal (vd postal.levals.org)']],
        'brevo' => ['name' => 'Brevo (Sendinblue)', 'f' => ['key' => 'API key']],
        'mailchimp' => ['name' => 'Mailchimp Transactional (Mandrill)', 'f' => ['key' => 'API key']],
        'ses' => ['name' => 'Amazon SES', 'f' => ['key' => 'Access key ID', 'secret' => 'Secret access key', 'region' => 'Region (vd ap-southeast-1)']],
        'alibaba' => ['name' => 'Alibaba Cloud DirectMail', 'f' => ['key' => 'AccessKey ID', 'secret' => 'AccessKey secret', 'region' => 'Region (cn-hangzhou / ap-southeast-1 / ap-southeast-2)']],
    ];
}
function ptMailDriver(): string { $d = ptCfg('pt_mail_driver') ?: 'smtp'; return isset(ptMailDrivers()[$d]) ? $d : 'smtp'; }

/** Đã đủ thông tin để gửi chưa (thay ptMailReady cũ chỉ biết SMTP) */
function ptMailConfigured(): bool {
    if (ptCfg('pt_smtp_from') === '') return false;
    $d = ptMailDriver();
    if ($d === 'smtp') return ptCfg('pt_smtp_host') !== '';
    foreach (array_keys(ptMailDrivers()[$d]['f']) as $k) {
        if (in_array($k, ['key', 'secret'], true) && ptCfg('pt_mail_' . $k) === '') return false;
        if ($k === 'domain' && ptCfg('pt_mail_domain') === '') return false;
    }
    return true;
}

/** Gửi một thư ngay (đồng bộ) — ném lỗi kèm lý do của dịch vụ */
function ptMailDeliver(string $to, string $subject, string $text, string $html): void {
    $d = ptMailDriver(); $from = ptCfg('pt_smtp_from'); $name = ptCfg('pt_smtp_name') ?: ptTitle();
    $key = ptCfg('pt_mail_key'); $sec = ptCfg('pt_mail_secret'); $dom = trim(ptCfg('pt_mail_domain')); $reg = trim(ptCfg('pt_mail_region'));
    $json = fn(array $a) => json_encode($a, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $fromHdr = '"' . str_replace(['"', "\r", "\n"], '', $name) . '" <' . $from . '>';
    $chk = function (array $r, string $who, ?callable $okFn = null) {
        [$st, $raw, $j] = $r;
        if ($st >= 200 && $st < 300 && (!$okFn || $okFn($j))) return;
        $why = is_array($j) ? ($j['message'] ?? $j['Message'] ?? $j['error']['message'] ?? $j['errors'][0]['message'] ?? $j['data']['message'] ?? (is_string($j['error'] ?? null) ? $j['error'] : null) ?? json_encode($j, JSON_UNESCAPED_UNICODE)) : mb_substr((string)$raw, 0, 200);
        throw new RuntimeException($who . ' từ chối (HTTP ' . $st . '): ' . mb_substr((string)$why, 0, 300));
    };
    switch ($d) {
        case 'smtp':
            ptMailSmtp($to, $subject, $text, $html); return;
        case 'mailgun':
            $host = strtolower($reg) === 'eu' ? 'api.eu.mailgun.net' : 'api.mailgun.net';
            $chk(ptHttp("https://$host/v3/" . rawurlencode($dom) . '/messages', 'POST', http_build_query(['from' => $fromHdr, 'to' => $to, 'subject' => $subject, 'text' => $text, 'html' => $html]),
                ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'], 20, 'api:' . $key), 'Mailgun'); return;
        case 'sendgrid':
            $chk(ptHttp('https://api.sendgrid.com/v3/mail/send', 'POST', $json(['personalizations' => [['to' => [['email' => $to]]]], 'from' => ['email' => $from, 'name' => $name],
                'subject' => $subject, 'content' => [['type' => 'text/plain', 'value' => $text], ['type' => 'text/html', 'value' => $html]]]),
                ['Content-Type: application/json', 'Authorization: Bearer ' . $key], 20), 'SendGrid'); return;
        case 'postmark':
            $chk(ptHttp('https://api.postmarkapp.com/email', 'POST', $json(['From' => $fromHdr, 'To' => $to, 'Subject' => $subject, 'TextBody' => $text, 'HtmlBody' => $html, 'MessageStream' => $reg ?: 'outbound']),
                ['Content-Type: application/json', 'Accept: application/json', 'X-Postmark-Server-Token: ' . $key], 20), 'Postmark', fn($j) => (int)($j['ErrorCode'] ?? 0) === 0); return;
        case 'resend':
            $chk(ptHttp('https://api.resend.com/emails', 'POST', $json(['from' => $fromHdr, 'to' => [$to], 'subject' => $subject, 'text' => $text, 'html' => $html]),
                ['Content-Type: application/json', 'Authorization: Bearer ' . $key], 20), 'Resend'); return;
        case 'postal':
            $h = preg_replace('#^https?://#', '', rtrim($dom, '/'));
            if (!preg_match('/^[a-z0-9.-]+\.[a-z]{2,}(:\d+)?$/iD', $h)) throw new RuntimeException('Máy chủ Postal không hợp lệ.');
            $chk(ptHttp('https://' . $h . '/api/v1/send/message', 'POST', $json(['to' => [$to], 'from' => $fromHdr, 'subject' => $subject, 'plain_body' => $text, 'html_body' => $html]),
                ['Content-Type: application/json', 'X-Server-API-Key: ' . $key], 20), 'Postal', fn($j) => ($j['status'] ?? '') === 'success'); return;
        case 'brevo':
            $chk(ptHttp('https://api.brevo.com/v3/smtp/email', 'POST', $json(['sender' => ['name' => $name, 'email' => $from], 'to' => [['email' => $to]], 'subject' => $subject, 'htmlContent' => $html, 'textContent' => $text]),
                ['Content-Type: application/json', 'Accept: application/json', 'api-key: ' . $key], 20), 'Brevo'); return;
        case 'mailchimp':
            $chk(ptHttp('https://mandrillapp.com/api/1.0/messages/send', 'POST', $json(['key' => $key, 'message' => ['from_email' => $from, 'from_name' => $name, 'to' => [['email' => $to, 'type' => 'to']], 'subject' => $subject, 'text' => $text, 'html' => $html]]),
                ['Content-Type: application/json'], 20), 'Mailchimp', fn($j) => is_array($j) && isset($j[0]['status']) && in_array($j[0]['status'], ['sent', 'queued', 'scheduled'], true)); return;
        case 'ses':
            $r = $reg ?: 'us-east-1'; if (!preg_match('/^[a-z]{2}(-[a-z]+)+-\d$/D', $r)) throw new RuntimeException('Region SES không hợp lệ.');
            $url = "https://email.$r.amazonaws.com/v2/email/outbound-emails";
            $sesFrom = (preg_match('/[^\x20-\x7e]/', $name) ? '=?UTF-8?B?' . base64_encode($name) . '?=' : '"' . str_replace(['"', "\r", "\n"], '', $name) . '"') . ' <' . $from . '>';
            $body = $json(['FromEmailAddress' => $sesFrom, 'Destination' => ['ToAddresses' => [$to]], 'Content' => ['Simple' => ['Subject' => ['Data' => $subject, 'Charset' => 'UTF-8'],
                'Body' => ['Text' => ['Data' => $text, 'Charset' => 'UTF-8'], 'Html' => ['Data' => $html, 'Charset' => 'UTF-8']]]]]);
            $chk(ptHttp($url, 'POST', $body, ptAwsSign('POST', $url, $r, 'ses', $body, $key, $sec, ['content-type' => 'application/json']), 20), 'Amazon SES'); return;
        case 'alibaba':
            $r = $reg ?: 'cn-hangzhou'; if (!preg_match('/^[a-z]{2}-[a-z0-9-]+$/D', $r)) throw new RuntimeException('Region Alibaba không hợp lệ.');
            $host = $r === 'cn-hangzhou' ? 'dm.aliyuncs.com' : "dm.$r.aliyuncs.com";
            $p = ['Action' => 'SingleSendMail', 'AccountName' => $from, 'ReplyToAddress' => 'false', 'AddressType' => '1', 'ToAddress' => $to, 'FromAlias' => mb_substr($name, 0, 15),
                'Subject' => $subject, 'HtmlBody' => $html, 'TextBody' => $text, 'Format' => 'JSON', 'Version' => '2015-11-23', 'AccessKeyId' => $key, 'SignatureMethod' => 'HMAC-SHA1',
                'Timestamp' => gmdate('Y-m-d\TH:i:s\Z'), 'SignatureVersion' => '1.0', 'SignatureNonce' => bin2hex(random_bytes(12)), 'RegionId' => $r];
            $p['Signature'] = ptAliSign($p, $sec, 'POST');
            $chk(ptHttp("https://$host/", 'POST', http_build_query($p, '', '&', PHP_QUERY_RFC3986), ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'], 20), 'Alibaba DirectMail',
                fn($j) => !isset($j['Code'])); return;
    }
    throw new RuntimeException('Dịch vụ email không hợp lệ.');
}

function ptMailSmtp(string $to, string $subject, string $text, string $html): void {
    $smtpHost = ptCfg('pt_smtp_host');
    if ($smtpHost === '') throw new RuntimeException('Chưa cấu hình SMTP.');
    if (!app()->runningUnitTests() && !getenv('PT_HTTP_FAKE')) {
        vpnAssertSafeSmtpHost($smtpHost);
    }
    $enc = ptCfg('pt_smtp_enc'); $user = ptCfg('pt_smtp_user'); $pass = ptCfg('pt_smtp_pass');
    $auth = $user !== '' ? rawurlencode($user) . ':' . rawurlencode($pass) . '@' : '';
    $dsn = ($enc === 'ssl' ? 'smtps' : 'smtp') . '://' . $auth . $smtpHost . ':' . max(1, (int)ptCfg('pt_smtp_port')) . ($enc === 'none' ? '?auto_tls=false' : '');
    $tr = \Symfony\Component\Mailer\Transport::fromDsn($dsn);
    // 1.9.1: máy chủ SMTP không trả lời (cổng bị chặn…) thì bỏ sau 15 giây
    if ($tr instanceof \Symfony\Component\Mailer\Transport\Smtp\SmtpTransport && ($st = $tr->getStream()) instanceof \Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream) $st->setTimeout(15);
    (new \Symfony\Component\Mailer\Mailer($tr))->send((new \Symfony\Component\Mime\Email())->from(new \Symfony\Component\Mime\Address(ptCfg('pt_smtp_from'), ptCfg('pt_smtp_name') ?: ptTitle()))
        ->to($to)->subject($subject)->text($text)->html($html));
}

/** AWS Signature V4 (dùng cho SES và Bedrock) → danh sách header cho ptHttp */
function ptAwsSign(string $method, string $url, string $region, string $service, string $body, string $key, string $secret, array $extra = []): array {
    $u = parse_url($url); $host = $u['host']; $path = $u['path'] ?? '/'; $query = $u['query'] ?? '';
    $amz = gmdate('Ymd\THis\Z'); $day = substr($amz, 0, 8);
    $h = array_change_key_case($extra + ['host' => $host, 'x-amz-date' => $amz, 'x-amz-content-sha256' => hash('sha256', $body)]);
    ksort($h);
    $canonHeaders = ''; foreach ($h as $k => $v) $canonHeaders .= $k . ':' . trim((string)$v) . "\n";
    $signed = implode(';', array_keys($h));
    parse_str($query, $q); ksort($q); $cq = http_build_query($q, '', '&', PHP_QUERY_RFC3986);
    $cpath = implode('/', array_map(fn($s) => rawurlencode($s), explode('/', $path)));   // dịch vụ không phải S3: mã hoá lại đường dẫn đã mã hoá (vd model Bedrock có dấu :)
    $creq = implode("\n", [$method, $cpath, $cq, $canonHeaders, $signed, $h['x-amz-content-sha256']]);
    $scope = "$day/$region/$service/aws4_request";
    $sts = "AWS4-HMAC-SHA256\n$amz\n$scope\n" . hash('sha256', $creq);
    $k = hash_hmac('sha256', 'aws4_request', hash_hmac('sha256', $service, hash_hmac('sha256', $region, hash_hmac('sha256', $day, 'AWS4' . $secret, true), true), true), true);
    $sig = hash_hmac('sha256', $sts, $k);
    $out = ["Authorization: AWS4-HMAC-SHA256 Credential=$key/$scope, SignedHeaders=$signed, Signature=$sig"];
    foreach ($h as $k2 => $v) if ($k2 !== 'host') $out[] = $k2 . ': ' . $v;
    return $out;
}

/** Chữ ký Alibaba Cloud RPC (SignatureVersion 1.0, HMAC-SHA1) */
function ptAliSign(array $p, string $secret, string $method): string {
    ksort($p);
    $enc = fn($s) => str_replace(['+', '*', '%7E'], ['%20', '%2A', '~'], rawurlencode((string)$s));
    $canon = implode('&', array_map(fn($k, $v) => $enc($k) . '=' . $enc($v), array_keys($p), $p));
    return base64_encode(hash_hmac('sha1', $method . '&' . $enc('/') . '&' . $enc($canon), $secret . '&', true));
}

/* ---------------- Hàng đợi ---------------- */

/** Ghi thư vào hàng đợi, gửi ngay sau khi trả lời (khách không phải chờ). $prio: 0 = thư quan trọng (OTP…), 1 = gửi hàng loạt */
function ptMailEnqueue(string $to, string $subject, string $text, array $opt = [], int $prio = 0): int {
    db()->prepare('INSERT INTO pt_mail_queue (to_email, subject, body, opt, prio, status, attempts, next_at, created_at) VALUES (?,?,?,?,?,?,?,?,?)')
        ->execute([mb_substr($to, 0, 190), mb_substr($subject, 0, 250), $text, json_encode($opt, JSON_UNESCAPED_UNICODE), $prio, 'pending', 0, lnow(), lnow()]);
    $id = (int)db()->lastInsertId();
    if ($prio === 0) {
        $job = new \App\Jobs\SendEmailJob($to, $subject, $text, $opt, 'send_email', $id);
        vpnDispatch($job, fn() => ptMailQueueSend($id));
    }
    return $id;
}

/** Gửi một thư trong hàng đợi (giành quyền gửi bằng UPDATE … WHERE status — không gửi trùng khi nhiều tiến trình) */
function ptMailQueueSend(int $id): bool {
    $c = db()->prepare("UPDATE pt_mail_queue SET status = 'sending', locked_at = ? WHERE id = ? AND status = 'pending'"); $c->execute([lnow(), $id]);
    if ($c->rowCount() !== 1) return false;
    $s = db()->prepare('SELECT * FROM pt_mail_queue WHERE id = ?'); $s->execute([$id]); $m = $s->fetch(); if (!$m) return false;
    $opt = json_decode((string)$m['opt'], true) ?: [];
    try {
        if (!filter_var($m['to_email'], FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Địa chỉ email không hợp lệ.');
        ptMailDeliver($m['to_email'], $m['subject'], $m['body'], ptMailHtml($m['to_email'], $m['subject'], $m['body'], $opt));
        db()->prepare("UPDATE pt_mail_queue SET status = 'sent', attempts = attempts + 1, sent_at = ?, last_error = NULL WHERE id = ?")->execute([lnow(), $id]);
        return true;
    } catch (Throwable $e) {
        $n = (int)$m['attempts'] + 1; $err = mb_substr(ptSmtpReason($e->getMessage()), 0, 500);
        $dead = $n >= PT_MAIL_TRIES || str_contains($err, 'không hợp lệ');
        $wait = [1 => 60, 2 => 300, 3 => 900, 4 => 3600][$n] ?? 3600;
        db()->prepare('UPDATE pt_mail_queue SET status = ?, attempts = ?, last_error = ?, next_at = ? WHERE id = ?')
            ->execute([$dead ? 'failed' : 'pending', $n, $err, gmdate('Y-m-d H:i:s', time() + $wait), $id]);
        error_log('[mail] #' . $id . ' lần ' . $n . ': ' . $err);
        return false;
    }
}

/** vpnTick: gửi thư đến hạn (tối đa 25 thư / 20 giây mỗi lượt), mở khoá thư "đang gửi" bị treo, dọn thư đã gửi quá 30 ngày */
function ptMailQueueTick(): array {
    if (!ptMailConfigured()) return [];
    $lock = \Illuminate\Support\Facades\Cache::lock('pt:mailq', 60);
    if (!$lock->get()) return [];
    try {
        db()->prepare("UPDATE pt_mail_queue SET status = 'pending' WHERE status = 'sending' AND locked_at < ?")->execute([gmdate('Y-m-d H:i:s', time() - 300)]);
        $s = db()->prepare("SELECT id FROM pt_mail_queue WHERE status = 'pending' AND next_at <= ? ORDER BY prio, id LIMIT 25"); $s->execute([lnow()]);
        $t0 = microtime(true); $sent = 0;
        foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $id) { if (microtime(true) - $t0 > 20) break; if (ptMailQueueSend((int)$id)) $sent++; }
        if (random_int(1, 200) === 1) db()->prepare("DELETE FROM pt_mail_queue WHERE status = 'sent' AND created_at < ?")->execute([gmdate('Y-m-d H:i:s', time() - 30 * 86400)]);
        return $sent ? ["mail:$sent"] : [];
    } finally { $lock->release(); }
}

/** Trang quản trị: thống kê + thư lỗi / đang chờ gần nhất */
function ptMailQueueOut(): array {
    $c = []; foreach (db()->query('SELECT status, COUNT(*) n FROM pt_mail_queue GROUP BY status')->fetchAll() as $r) $c[$r['status']] = (int)$r['n'];
    $rows = db()->query("SELECT id, to_email, subject, status, attempts, last_error, created_at, sent_at, next_at FROM pt_mail_queue WHERE status <> 'sent' ORDER BY id DESC LIMIT 100")->fetchAll();
    $sent24 = db()->prepare("SELECT COUNT(*) FROM pt_mail_queue WHERE status = 'sent' AND sent_at >= ?"); $sent24->execute([gmdate('Y-m-d H:i:s', time() - 86400)]);
    return ['counts' => $c + ['pending' => 0, 'sending' => 0, 'failed' => 0, 'sent' => 0], 'sent24' => (int)$sent24->fetchColumn(),
        'items' => array_map(fn($r) => ['id' => (int)$r['id'], 'to' => $r['to_email'], 'subject' => $r['subject'], 'status' => $r['status'], 'attempts' => (int)$r['attempts'],
            'error' => $r['last_error'], 'at' => iso($r['created_at']), 'next' => iso($r['next_at'])], $rows)];
}
