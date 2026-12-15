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
    // 2.53: "models" = gợi ý có sẵn (id, nhãn) — admin chọn từ danh sách, hoặc bấm "Tải danh sách mới nhất" (ptAiListModels) để lấy trực tiếp từ nhà cung cấp
    return [
        'openai' => ['name' => 'OpenAI (và dịch vụ tương thích)', 'model' => 'gpt-5.4-mini', 'base' => 'Địa chỉ API (mặc định https://api.openai.com/v1 — đổi sang DeepSeek, OpenRouter, Groq…)', 'secret' => null,
            'models' => [['gpt-5.4-mini', 'GPT-5.4 mini — nhanh, rẻ'], ['gpt-5.4', 'GPT-5.4'], ['gpt-5.5', 'GPT-5.5 — mạnh nhất'], ['gpt-4.1-mini', 'GPT-4.1 mini (cũ)']]],
        'anthropic' => ['name' => 'Anthropic (Claude)', 'model' => 'claude-haiku-5-5', 'base' => null, 'secret' => null,
            'models' => [['claude-haiku-5-5', 'Claude Haiku 5.5 — nhanh, rẻ'], ['claude-sonnet-5-5', 'Claude Sonnet 5.5 — cân bằng'], ['claude-opus-5-5', 'Claude Opus 5.5 — mạnh nhất']]],
        'google' => ['name' => 'Google AI (Gemini)', 'model' => 'gemini-3.5-flash-lite', 'base' => null, 'secret' => null,
            'models' => [['gemini-3.5-flash-lite', 'Gemini 3.5 Flash-Lite — nhanh, rẻ'], ['gemini-3.1-flash-lite', 'Gemini 3.1 Flash-Lite'], ['gemini-3.5-flash', 'Gemini 3.5 Flash'], ['gemini-3.6-flash', 'Gemini 3.6 Flash'], ['gemini-3.7-flash', 'Gemini 3.7 Flash'], ['gemini-3.1-pro-preview', 'Gemini 3.1 Pro (preview)']]],
        'cloudflare' => ['name' => 'Cloudflare Workers AI', 'model' => '@cf/meta/llama-3.3-70b-instruct-fp8-fast', 'base' => 'Account ID Cloudflare', 'secret' => null,
            'models' => [['@cf/meta/llama-3.3-70b-instruct-fp8-fast', 'Llama 3.3 70B (nhanh)'], ['@cf/zai-org/glm-4.7-flash', 'GLM-4.7 Flash — đa ngôn ngữ'], ['@cf/qwen/qwen3-30b-a3b-fp8', 'Qwen3 30B'], ['@cf/meta/llama-4-scout-17b-16e-instruct', 'Llama 4 Scout']]],
        'huggingface' => ['name' => 'Hugging Face', 'model' => 'meta-llama/Llama-3.3-70B-Instruct', 'base' => null, 'secret' => null,
            'models' => [['meta-llama/Llama-3.3-70B-Instruct', 'Llama 3.3 70B'], ['openai/gpt-oss-120b', 'gpt-oss 120B'], ['openai/gpt-oss-20b', 'gpt-oss 20B']]],
        'bedrock' => ['name' => 'AWS Bedrock', 'model' => 'global.anthropic.claude-sonnet-5-5', 'base' => 'Region (vd us-east-1)', 'secret' => 'Secret access key',
            'models' => [['global.anthropic.claude-sonnet-5-5', 'Claude Sonnet 5.5 (global)'], ['us.anthropic.claude-sonnet-5-5', 'Claude Sonnet 5.5 (us)'], ['global.anthropic.claude-opus-5-5', 'Claude Opus 5.5 (global)']]],
    ];
}

/** 2.53: lấy danh sách model chat trực tiếp từ nhà cung cấp (dùng khoá đã lưu) → [[id, nhãn]] */
function ptAiListModels(): array {
    if (!ptAiOn()) throw new RuntimeException('Chọn nhà cung cấp và lưu API key trước.');
    $p = ptCfg('pt_ai_provider'); $key = ptCfg('pt_ai_key'); $base = trim(ptCfg('pt_ai_base'));
    $skip = '/(embed|tts|whisper|dall-?e|image|audio|realtime|moderation|transcri|speech|vision-only|rerank|live|veo|imagen|lyria|omni|banana|search-preview|computer-use|codex|sora)/i';
    $bad = function (array $r, string $who) { $j = $r[2]; $why = is_array($j) ? ($j['error']['message'] ?? $j['errors'][0]['message'] ?? $j['message'] ?? $j['Message'] ?? '') : '';
        throw new RuntimeException($who . ' không trả danh sách model (HTTP ' . $r[0] . ($why !== '' ? '): ' . mb_substr((string)$why, 0, 200) : ')')); };
    $out = [];
    switch ($p) {
        case 'openai': case 'huggingface':
            $url = $p === 'huggingface' ? 'https://router.huggingface.co/v1/models' : rtrim($base ?: 'https://api.openai.com/v1', '/') . '/models';
            if (!str_starts_with($url, 'https://')) throw new RuntimeException('Địa chỉ API phải dùng https://');
            $r = ptHttp($url, 'GET', null, ['Authorization: Bearer ' . $key], 20);
            if ($r[0] !== 200 || !is_array($r[2]['data'] ?? null)) $bad($r, $p === 'huggingface' ? 'Hugging Face' : 'OpenAI');
            foreach ($r[2]['data'] as $m) { $id = (string)($m['id'] ?? ''); if ($id !== '') $out[] = [$id, $id, (int)($m['created'] ?? 0)]; }
            break;
        case 'anthropic':
            $r = ptHttp('https://api.anthropic.com/v1/models?limit=100', 'GET', null, ['x-api-key: ' . $key, 'anthropic-version: 2023-06-01'], 20);
            if ($r[0] !== 200 || !is_array($r[2]['data'] ?? null)) $bad($r, 'Anthropic');
            foreach ($r[2]['data'] as $m) { $id = (string)($m['id'] ?? ''); if ($id !== '') $out[] = [$id, (string)($m['display_name'] ?? $id), (int)strtotime((string)($m['created_at'] ?? ''))]; }
            break;
        case 'google':
            $r = ptHttp('https://generativelanguage.googleapis.com/v1beta/models?pageSize=1000', 'GET', null, ['x-goog-api-key: ' . $key], 20);
            if ($r[0] !== 200 || !is_array($r[2]['models'] ?? null)) $bad($r, 'Google AI');
            foreach ($r[2]['models'] as $m) {
                if (!in_array('generateContent', (array)($m['supportedGenerationMethods'] ?? []), true)) continue;
                $id = preg_replace('#^models/#', '', (string)($m['name'] ?? '')); if ($id === '' || !str_starts_with($id, 'gemini')) continue;
                $out[] = [$id, (string)($m['displayName'] ?? $id), 0];
            }
            break;
        case 'cloudflare':
            if (!preg_match('/^[a-f0-9]{32}$/D', $base)) throw new RuntimeException('Account ID Cloudflare không hợp lệ (32 ký tự hex).');
            $r = ptHttp('https://api.cloudflare.com/client/v4/accounts/' . $base . '/ai/models/search?task=Text%20Generation&per_page=200', 'GET', null, ['Authorization: Bearer ' . $key], 20);
            if ($r[0] !== 200 || !is_array($r[2]['result'] ?? null)) $bad($r, 'Cloudflare');
            foreach ($r[2]['result'] as $m) { $id = (string)($m['name'] ?? ''); if (str_starts_with($id, '@')) $out[] = [$id, $id, 0]; }
            break;
        case 'bedrock':
            $reg = $base ?: 'us-east-1'; if (!preg_match('/^[a-z]{2}(-[a-z]+)+-\d$/D', $reg)) throw new RuntimeException('Region AWS không hợp lệ.');
            foreach (["https://bedrock.$reg.amazonaws.com/inference-profiles?maxResults=1000", "https://bedrock.$reg.amazonaws.com/foundation-models?byOutputModality=TEXT"] as $i => $url) {
                $r = ptHttp($url, 'GET', null, ptAwsSign('GET', $url, $reg, 'bedrock', '', $key, ptCfg('pt_ai_secret')), 20);
                if ($r[0] !== 200) { if ($i === 0) continue; if (!$out) $bad($r, 'AWS Bedrock'); break; }
                foreach ((array)($r[2]['inferenceProfileSummaries'] ?? []) as $m) { $id = (string)($m['inferenceProfileId'] ?? ''); if ($id !== '') $out[] = [$id, (string)($m['inferenceProfileName'] ?? $id), 1]; }
                foreach ((array)($r[2]['modelSummaries'] ?? []) as $m) {
                    if (!in_array('ON_DEMAND', (array)($m['inferenceTypesSupported'] ?? []), true)) continue;
                    $id = (string)($m['modelId'] ?? ''); if ($id !== '') $out[] = [$id, (string)($m['modelName'] ?? $id), 0];
                }
            }
            break;
        default: throw new RuntimeException('Nhà cung cấp AI không hợp lệ.');
    }
    $seen = []; $res = [];
    usort($out, fn($a, $b) => $b[2] <=> $a[2] ?: strcmp($a[0], $b[0]));   // mới nhất trước (nếu nhà cung cấp cho ngày tạo)
    foreach ($out as [$id, $label]) {
        if (isset($seen[$id]) || preg_match($skip, $id) || strlen($id) > 200) continue;
        $seen[$id] = 1; $res[] = [$id, mb_substr($label, 0, 120)];
        if (count($res) >= 300) break;
    }
    if (!$res) throw new RuntimeException('Nhà cung cấp không có model chat nào cho khoá này.');
    return $res;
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
            $r = ptHttp($url, 'POST', $J(['model' => $model, 'messages' => $oaiMsgs, 'max_completion_tokens' => $maxTokens + (preg_match('/^(o\d|gpt-5)/', $model) ? 8192 : 0)]), ['Content-Type: application/json', 'Authorization: Bearer ' . $key], 60);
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
            if (!preg_match('/^[\w.\-]+$/D', $model)) throw new RuntimeException('Tên model không hợp lệ.');
            $r = ptHttp('https://generativelanguage.googleapis.com/v1beta/models/' . $model . ':generateContent', 'POST', $J(['systemInstruction' => ['parts' => [['text' => $system]]],
                'contents' => array_map(fn($x) => ['role' => $x['role'] === 'assistant' ? 'model' : 'user', 'parts' => [['text' => $x['content']]]], $m), 'generationConfig' => ['maxOutputTokens' => $maxTokens + (preg_match('/^gemini-(2\.5|[3-9])/', $model) ? 8192 : 0)]]),
                ['Content-Type: application/json', 'x-goog-api-key: ' . $key], 60);
            $parts = $r[2]['candidates'][0]['content']['parts'] ?? null;
            if ($r[0] === 200 && !is_array($parts)) {   // 2.52.2: 200 nhưng không có nội dung (bị chặn an toàn / hết token) → nói rõ lý do
                $why = $r[2]['promptFeedback']['blockReason'] ?? $r[2]['candidates'][0]['finishReason'] ?? 'không có nội dung';
                throw new RuntimeException('Google AI không trả nội dung (' . $why . ').');
            }
            if ($r[0] !== 200 || !is_array($parts)) $fail($r, 'Google AI');
            $parts = array_filter($parts, fn($x) => empty($x['thought']));   // bỏ phần suy nghĩ nếu có
            return trim(implode('', array_map(fn($x) => (string)($x['text'] ?? ''), $parts)));
        case 'cloudflare':
            if (!preg_match('/^[a-f0-9]{32}$/D', $base)) throw new RuntimeException('Account ID Cloudflare không hợp lệ (32 ký tự hex).');
            if (!preg_match('#^@[\w.\-/]+$#D', $model)) throw new RuntimeException('Tên model Workers AI phải bắt đầu bằng @ (vd @cf/meta/…).');
            $r = ptHttp('https://api.cloudflare.com/client/v4/accounts/' . $base . '/ai/run/' . $model, 'POST', $J(['messages' => $oaiMsgs, 'max_tokens' => $maxTokens]),
                ['Content-Type: application/json', 'Authorization: Bearer ' . $key], 60);
            $t = $r[2]['result']['response'] ?? null; if ($r[0] !== 200 || !is_string($t)) $fail($r, 'Cloudflare');
            return trim($t);
        case 'bedrock':
            $reg = $base ?: 'us-east-1'; if (!preg_match('/^[a-z]{2}(-[a-z]+)+-\d$/D', $reg)) throw new RuntimeException('Region AWS không hợp lệ.');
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
    if (isset($a) && $a && function_exists('insTicketDiag')) $ctx .= insTicketDiag($a);   // 2.51: chẩn đoán tài khoản + máy chủ lúc này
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
            case 'admin_pt_ai_models':   // 2.53
                out(['models' => ptAiListModels(), 'provider' => ptCfg('pt_ai_provider')]);
            case 'admin_pt_ai_test':
                $t0 = microtime(true);
                $r = ptAiChat('Trả lời đúng một câu ngắn.', [['role' => 'user', 'content' => 'Chào bạn! Bạn là mô hình nào? Trả lời bằng tiếng Việt.']], 120);
                out(['text' => $r, 'ms' => (int)((microtime(true) - $t0) * 1000), 'model' => ptAiModel()]);
        }
    } catch (\App\Core\ApiResponse $e) { throw $e; }
    catch (RuntimeException $e) { error_log('[ai] ' . $e->getMessage()); fail($e->getMessage(), 502); }
    fail('Không có thao tác này.', 404);
}
