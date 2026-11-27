<?php
/*
 * 2.6.0 · Tích hợp mô hình ngôn ngữ lớn (theo SSPanel-UIM Services/LLM/* — viết lại, gọi thẳng HTTPS, không SDK):
 *  - Gợi ý trả lời ticket (admin + nhân viên): đọc hội thoại, gói của khách, tài liệu hướng dẫn liên quan → bản nháp để người duyệt sửa rồi gửi.
 *  - Viết tài liệu hướng dẫn (trang quản trị → Tài liệu): từ tiêu đề + ý chính → bài viết.
 * Nhà cung cấp: openai (và mọi dịch vụ tương thích OpenAI: DeepSeek, OpenRouter, Groq, xAI… qua pt_ai_base), anthropic, google (Gemini API),
 *  cloudflare (Workers AI), huggingface (Inference Providers), bedrock (AWS, ký SigV4).
 * Cài đặt: pt_ai_provider ('' = tắt), pt_ai_key / pt_ai_secret (bí mật), pt_ai_model, pt_ai_base, pt_ai_prompt.
 * Dữ liệu gửi đi: nội dung ticket + tên gói / lưu lượng / hạn của khách (KHÔNG gửi email, IP, số dư).
 */

function ptAiProviders(): array {
    return [
        'openai' => ['name' => 'OpenAI (và dịch vụ tương thích)', 'model' => 'gpt-4.1-mini', 'base' => 'Địa chỉ API (mặc định https://api.openai.com/v1 — đổi sang DeepSeek, OpenRouter, Groq…)', 'secret' => null],
        'anthropic' => ['name' => 'Anthropic (Claude)', 'model' => 'claude-sonnet-4-5', 'base' => null, 'secret' => null],
        'google' => ['name' => 'Google AI (Gemini)', 'model' => 'gemini-2.5-flash', 'base' => null, 'secret' => null],
        'cloudflare' => ['name' => 'Cloudflare Workers AI', 'model' => '@cf/meta/llama-3.3-70b-instruct-fp8-fast', 'base' => 'Account ID Cloudflare', 'secret' => null],
        'huggingface' => ['name' => 'Hugging Face', 'model' => 'meta-llama/Llama-3.3-70B-Instruct', 'base' => null, 'secret' => null],
        'bedrock' => ['name' => 'AWS Bedrock', 'model' => 'anthropic.claude-3-5-haiku-20241022-v1:0', 'base' => 'Region (vd us-east-1)', 'secret' => 'Secret access key'],
    ];
}
function ptAiOn(): bool {
    $p = ptCfg('pt_ai_provider'); $d = ptAiProviders()[$p] ?? null;
    if (!$d || ptCfg('pt_ai_key') === '') return false;
    if ($d['secret'] && ptCfg('pt_ai_secret') === '') return false;
    if ($p === 'cloudflare' && ptCfg('pt_ai_base') === '') return false;
    return true;
}
function ptAiModel(): string { return trim(ptCfg('pt_ai_model')) ?: (ptAiProviders()[ptCfg('pt_ai_provider')]['model'] ?? ''); }

/**
 * Gọi mô hình: $system = chỉ dẫn, $msgs = [['role' => 'user'|'assistant', 'content' => '…'], …] → câu trả lời (chữ).
 * Lỗi → RuntimeException kèm lý do của nhà cung cấp.
 */
function ptAiChat(string $system, array $msgs, int $maxTokens = 1200): string {
    if (!ptAiOn()) throw new RuntimeException('Chưa cấu hình AI.');
    $p = ptCfg('pt_ai_provider'); $key = ptCfg('pt_ai_key'); $model = ptAiModel(); $base = trim(ptCfg('pt_ai_base'));
    // gộp các lượt liền nhau cùng vai (Anthropic / Gemini yêu cầu xen kẽ) và bắt đầu bằng user
    $m = [];
    foreach ($msgs as $x) {
        $r = ($x['role'] ?? 'user') === 'assistant' ? 'assistant' : 'user'; $c = trim((string)($x['content'] ?? '')); if ($c === '') continue;
        if ($m && end($m)['role'] === $r) $m[count($m) - 1]['content'] .= "\n\n" . $c; else $m[] = ['role' => $r, 'content' => $c];
    }
    if (!$m || $m[0]['role'] !== 'user') array_unshift($m, ['role' => 'user', 'content' => '(bắt đầu)']);
    if (end($m)['role'] !== 'user') $m[] = ['role' => 'user', 'content' => 'Hãy viết câu trả lời tiếp theo của nhân viên hỗ trợ.'];
    $J = fn(array $a) => json_encode($a, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $fail = function (array $r, string $who) {
        [$st, $raw, $j] = $r;
        $why = is_array($j) ? ($j['error']['message'] ?? $j['errors'][0]['message'] ?? $j['message'] ?? $j['Message'] ?? (is_string($j['error'] ?? null) ? $j['error'] : null) ?? json_encode($j, JSON_UNESCAPED_UNICODE)) : mb_substr((string)$raw, 0, 200);
        throw new RuntimeException($who . ' báo lỗi (HTTP ' . $st . '): ' . mb_substr((string)$why, 0, 300));
    };
    $oaiMsgs = array_merge([['role' => 'system', 'content' => $system]], $m);
    switch ($p) {
        case 'openai': case 'huggingface':
            $url = $p === 'huggingface' ? 'https://router.huggingface.co/v1/chat/completions' : rtrim($base ?: 'https://api.openai.com/v1', '/') . '/chat/completions';
            if (!str_starts_with($url, 'https://')) throw new RuntimeException('Địa chỉ API phải dùng https://');
            $r = ptHttp($url, 'POST', $J(['model' => $model, 'messages' => $oaiMsgs, 'max_completion_tokens' => $maxTokens]), ['Content-Type: application/json', 'Authorization: Bearer ' . $key], 60);
            if ($r[0] === 400 && str_contains((string)$r[1], 'max_completion_tokens'))   // dịch vụ tương thích cũ chỉ biết max_tokens
                $r = ptHttp($url, 'POST', $J(['model' => $model, 'messages' => $oaiMsgs, 'max_tokens' => $maxTokens]), ['Content-Type: application/json', 'Authorization: Bearer ' . $key], 60);
            $t = $r[2]['choices'][0]['message']['content'] ?? null; if ($r[0] !== 200 || !is_string($t)) $fail($r, $p === 'huggingface' ? 'Hugging Face' : 'OpenAI');
            return trim($t);
        case 'anthropic':
            $r = ptHttp('https://api.anthropic.com/v1/messages', 'POST', $J(['model' => $model, 'max_tokens' => $maxTokens, 'system' => $system, 'messages' => $m]),
                ['Content-Type: application/json', 'x-api-key: ' . $key, 'anthropic-version: 2023-06-01'], 60);
            if ($r[0] !== 200 || !isset($r[2]['content'])) $fail($r, 'Anthropic');
            return trim(implode('', array_map(fn($b) => ($b['type'] ?? '') === 'text' ? (string)$b['text'] : '', (array)$r[2]['content'])));
        case 'google':
            if (!preg_match('/^[\w.\-]+$/', $model)) throw new RuntimeException('Tên model không hợp lệ.');
            $r = ptHttp('https://generativelanguage.googleapis.com/v1beta/models/' . $model . ':generateContent', 'POST', $J(['systemInstruction' => ['parts' => [['text' => $system]]],
                'contents' => array_map(fn($x) => ['role' => $x['role'] === 'assistant' ? 'model' : 'user', 'parts' => [['text' => $x['content']]]], $m), 'generationConfig' => ['maxOutputTokens' => $maxTokens]]),
                ['Content-Type: application/json', 'x-goog-api-key: ' . $key], 60);
            $parts = $r[2]['candidates'][0]['content']['parts'] ?? null; if ($r[0] !== 200 || !is_array($parts)) $fail($r, 'Google AI');
            return trim(implode('', array_map(fn($x) => (string)($x['text'] ?? ''), $parts)));
        case 'cloudflare':
            if (!preg_match('/^[a-f0-9]{32}$/', $base)) throw new RuntimeException('Account ID Cloudflare không hợp lệ (32 ký tự hex).');
            if (!preg_match('#^@[\w.\-/]+$#', $model)) throw new RuntimeException('Tên model Workers AI phải bắt đầu bằng @ (vd @cf/meta/…).');
            $r = ptHttp('https://api.cloudflare.com/client/v4/accounts/' . $base . '/ai/run/' . $model, 'POST', $J(['messages' => $oaiMsgs, 'max_tokens' => $maxTokens]),
                ['Content-Type: application/json', 'Authorization: Bearer ' . $key], 60);
            $t = $r[2]['result']['response'] ?? null; if ($r[0] !== 200 || !is_string($t)) $fail($r, 'Cloudflare');
            return trim($t);
        case 'bedrock':
            $reg = $base ?: 'us-east-1'; if (!preg_match('/^[a-z]{2}(-[a-z]+)+-\d$/', $reg)) throw new RuntimeException('Region AWS không hợp lệ.');
            $url = "https://bedrock-runtime.$reg.amazonaws.com/model/" . rawurlencode($model) . '/converse';
            $body = $J(['system' => [['text' => $system]], 'messages' => array_map(fn($x) => ['role' => $x['role'], 'content' => [['text' => $x['content']]]], $m), 'inferenceConfig' => ['maxTokens' => $maxTokens]]);
            $r = ptHttp($url, 'POST', $body, ptAwsSign('POST', $url, $reg, 'bedrock', $body, $key, ptCfg('pt_ai_secret'), ['content-type' => 'application/json']), 60);
            $c = $r[2]['output']['message']['content'] ?? null; if ($r[0] !== 200 || !is_array($c)) $fail($r, 'AWS Bedrock');
            return trim(implode('', array_map(fn($x) => (string)($x['text'] ?? ''), $c)));
    }
    throw new RuntimeException('Nhà cung cấp AI không hợp lệ.');
}

/** Chỉ dẫn chung + lời dặn riêng của admin (pt_ai_prompt) */
function ptAiSystem(string $task): string {
    $s = 'Bạn làm việc cho dịch vụ VPN "' . (ptTitle() ?: 'VPN') . "\" (trang khách: " . ptBase() . ").\n" . $task;
    if (($x = trim(ptCfg('pt_ai_prompt'))) !== '') $s .= "\n\nLưu ý riêng của quản trị viên:\n" . mb_substr($x, 0, 3000);
    return $s;
}

/** Chọn tối đa $n tài liệu liên quan tới đoạn chữ (đếm từ khoá trùng — đủ dùng, không cần vector) */
function ptAiDocs(string $q, int $n = 4): array {
    try { $docs = db()->query('SELECT title, body FROM pt_docs WHERE show_doc = 1')->fetchAll(); } catch (Throwable $e) { return []; }
    $words = array_unique(array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($q)), fn($w) => mb_strlen($w) >= 3));
    if (!$words) return [];
    $scored = [];
    foreach ($docs as $d) {
        $t = mb_strtolower($d['title']); $b = mb_strtolower(mb_substr($d['body'], 0, 6000)); $sc = 0;
        foreach ($words as $w) { $sc += 3 * substr_count($t, $w) + min(5, substr_count($b, $w)); }
        if ($sc > 0) $scored[] = [$sc, $d];
    }
    usort($scored, fn($a, $b) => $b[0] <=> $a[0]);
    return array_map(fn($x) => $x[1], array_slice($scored, 0, $n));
}

/** Bản nháp trả lời ticket */
function ptAiTicketDraft(int $id): string {
    $s = db()->prepare('SELECT * FROM pt_tickets WHERE id = ?'); $s->execute([$id]); $t = $s->fetch(); if (!$t) fail('Không có ticket này.', 404);
    $m = db()->prepare('SELECT admin, body FROM pt_ticket_msgs WHERE ticket_id = ? ORDER BY id'); $m->execute([$id]); $rows = $m->fetchAll();
    $msgs = []; $all = $t['subject'];
    foreach (array_slice($rows, -20) as $r) { $msgs[] = ['role' => $r['admin'] ? 'assistant' : 'user', 'content' => mb_substr($r['body'], 0, 4000)]; if (!$r['admin']) $all .= ' ' . $r['body']; }
    if ($msgs) $msgs[0]['content'] = 'Chủ đề ticket: ' . $t['subject'] . "\n\n" . $msgs[0]['content'];
    $ctx = '';
    if ($a = ptAcc((int)$t['account_id'])) {
        $st = ptState($a); $used = (int)($st['u'] ?? 0) + (int)($st['d'] ?? 0); $tot = (int)($st['transfer'] ?? 0);
        $ctx .= "\n\nThông tin khách (chỉ dùng khi liên quan, đừng nhắc lại nguyên văn):\n- Gói: " . ($st['plan']['name'] ?? 'chưa có gói')
            . "\n- Lưu lượng: đã dùng " . round($used / 1073741824, 2) . ' GB' . ($tot ? ' / ' . round($tot / 1073741824, 2) . ' GB' : ' (không giới hạn)')
            . "\n- Hết hạn: " . (!empty($st['expired_at']) ? gmdate('Y-m-d', strtotime($st['expired_at'])) : 'không hạn') . "\n- Tài khoản: " . ($a['status'] ?? 'active');
    }
    $docs = ptAiDocs($all);
    if ($docs) { $ctx .= "\n\nTài liệu hướng dẫn của dịch vụ (ưu tiên dựa vào đây):"; foreach ($docs as $d) $ctx .= "\n### " . $d['title'] . "\n" . mb_substr($d['body'], 0, 1800); }
    $sys = ptAiSystem("Nhiệm vụ: viết câu trả lời tiếp theo cho ticket hỗ trợ, thay mặt nhân viên.\n"
        . "- Trả lời bằng đúng ngôn ngữ khách đang dùng; giọng thân thiện, ngắn gọn, đi thẳng vào cách xử lý (các bước đánh số nếu cần).\n"
        . "- Chỉ dùng thông tin có trong hội thoại, thông tin khách và tài liệu bên dưới. Không bịa tính năng, giá, chính sách; không hứa hoàn tiền / tặng thêm. Thiếu thông tin thì hỏi lại khách.\n"
        . "- Viết văn bản thuần, không markdown, không lời chào ký tên dài dòng, không nhắc mình là AI." . $ctx);
    return ptAiChat($sys, $msgs, 900);
}

/** Viết tài liệu hướng dẫn */
function ptAiDoc(string $title, string $notes, string $lang): string {
    $sys = ptAiSystem("Nhiệm vụ: viết một bài hướng dẫn cho khách hàng hiển thị trong mục Tài liệu của trang khách.\n"
        . "- Ngôn ngữ: " . ($lang === 'en' ? 'tiếng Anh' : ($lang === 'zh' ? 'tiếng Trung giản thể' : 'tiếng Việt')) . ".\n"
        . "- Văn bản thuần (KHÔNG markdown: không #, **, bảng). Đoạn ngắn; các bước ghi \"1.\", \"2.\"…; ý phụ dùng \"• \". Liên kết ghi nguyên địa chỉ https://…\n"
        . "- Chính xác, thực tế; điều gì không chắc thì ghi chung chung hoặc bỏ qua, không bịa tên nút / giá.\n- Chỉ trả về nội dung bài, không lặp lại tiêu đề.");
    return ptAiChat($sys, [['role' => 'user', 'content' => 'Tiêu đề: ' . $title . ($notes !== '' ? "\n\nÝ chính cần có:\n" . $notes : '')]], 2500);
}

/** Thao tác HTTP: admin_pt_ai_* (trang quản trị) và pt_staff_ai_reply (nhân viên) */
function ptAiAction(string $action): never {
    requirePost();
    $rk = 'ai:' . (ptMe()['id'] ?? clientIp());
    if (!\App\Http\Controllers\RestController::rateOk('pt:' . $rk, 20)) fail('Dùng AI quá nhanh — đợi một phút.', 429);
    @set_time_limit(120); session_write_close_compat();
    try {
        switch ($action) {
            case 'admin_pt_ai_reply': case 'pt_staff_ai_reply':
                out(['text' => ptAiTicketDraft(int_in('id'))]);
            case 'admin_pt_ai_doc':
                $title = trim(lstr('title', 160)); if ($title === '') fail('Nhập tiêu đề trước.');
                out(['text' => ptAiDoc($title, trim(mb_substr((string)(input()['notes'] ?? ''), 0, 4000)), lstr('lang', 4))]);
            case 'admin_pt_ai_test':
                $t0 = microtime(true);
                $r = ptAiChat('Trả lời đúng một câu ngắn.', [['role' => 'user', 'content' => 'Chào bạn! Bạn là mô hình nào? Trả lời bằng tiếng Việt.']], 120);
                out(['text' => $r, 'ms' => (int)((microtime(true) - $t0) * 1000), 'model' => ptAiModel()]);
        }
    } catch (\App\Core\ApiResponse $e) { throw $e; }
    catch (RuntimeException $e) { error_log('[ai] ' . $e->getMessage()); fail($e->getMessage(), 502); }
    fail('Không có thao tác này.', 404);
}
