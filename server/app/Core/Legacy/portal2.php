<?php
/*
 * Bản 11.13 · Bổ sung cho cổng khách (cho đủ như Xboard):
 *  mã giảm giá, thẻ quà tặng / mã đổi, bot Telegram báo + trả lời cho admin, thống kê lưu lượng & danh sách node cho khách,
 *  thống kê doanh thu cho admin, chống lạm dụng đăng ký (giới hạn IP, gộp email Gmail, chặn email tạm), hoa hồng chờ N ngày + nhiều tầng,
 *  đăng nhập bằng link email, mẫu email, nhân viên hỗ trợ, cổng EPay / Coinbase Commerce / PayPal.
 * (Chế độ machine của Xboard-Node nằm trong proxy_machine.php)
 */
declare(strict_types=1);

const PT_DISPOSABLE = ['mailinator.com', '10minutemail.com', 'guerrillamail.com', 'guerrillamail.info', 'sharklasers.com', 'grr.la', 'yopmail.com', 'yopmail.fr', 'tempmail.com', 'temp-mail.org',
    'temp-mail.io', 'tempmail.net', 'throwawaymail.com', 'trashmail.com', 'trashmail.de', 'getnada.com', 'nada.email', 'dispostable.com', 'maildrop.cc', 'mintemail.com', 'mohmal.com',
    'fakeinbox.com', 'emailondeck.com', 'spamgourmet.com', 'mailnesia.com', 'mytemp.email', 'tempail.com', 'tempr.email', 'discard.email', 'moakt.com', 'tmail.ws', 'tmpmail.org',
    'tmpmail.net', 'burnermail.io', '1secmail.com', '1secmail.net', '1secmail.org', 'mail.tm', 'linshiyouxiang.net', 'emailfake.com', 'inboxkitten.com', 'mailpoof.com', 'spambox.us', 'cock.li'];

/* ---------- Giao diện trang đăng nhập (11.15) ---------- */
const PT_BG_PRESETS = ['soft', 'aurora', 'ocean', 'sunset', 'forest', 'midnight', 'mono'];   // 11.22: soft = nền sáng nhẹ (như theme Xboard)
function ptBgDir(): string { global $CFG; return rtrim((string)($CFG['upload_dir'] ?? storage_path('app/uploads')), '/') . '/portal'; }
function ptLook(): array {
    $bg = ptCfg('pt_auth_bg') ?: 'aurora';
    if (str_starts_with($bg, 'upload:')) $b = ['type' => 'image', 'url' => '/api/v1/portal/background?f=' . rawurlencode(substr($bg, 7))];
    elseif (str_starts_with($bg, 'url:')) $b = ['type' => 'image', 'url' => substr($bg, 4)];
    else $b = ['type' => 'preset', 'name' => in_array($bg, PT_BG_PRESETS, true) ? $bg : 'aurora'];
    return ['bg' => $b, 'tagline' => ptCfg('pt_auth_tagline'), 'features' => array_values(array_filter(array_map('trim', preg_split('/\r?\n/', ptCfg('pt_auth_features'))))), 'accent' => ptCfg('pt_accent') ?: null];
}

/* ---------- Thương hiệu & SEO (11.17) ----------
 * kind => [setting, MB tối đa, cạnh dài tối đa khi thu nhỏ]. Ảnh lưu trong ptBgDir() tên <kind>-<hex16>.<ext>. */
const PT_ASSETS = ['logo' => ['pt_logo', 4, 512], 'favicon' => ['pt_favicon', 2, 256], 'og' => ['pt_og_image', 6, 1200], 'mqr' => ['pt_manual_qr', 4, 900], 'banner' => ['pt_shop_banner', 6, 1800], 'prod' => ['', 5, 900]];
const PT_IMG_MIME = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'ico' => 'image/x-icon'];
function ptAssetUrl(string $kind): string {
    if (!isset(PT_ASSETS[$kind])) return '';
    $v = ptCfg(PT_ASSETS[$kind][0]);
    if (str_starts_with($v, 'upload:')) { $f = substr($v, 7); return '/api/v1/portal/asset?k=' . $kind . '&v=' . substr($f, -20, 8); }
    if (str_starts_with($v, 'url:')) {
        $u = substr($v, 4);
        // 2.3.1: ảnh có sẵn trong /brand/ của web → thêm ?v=<mã nội dung> để Cloudflare / trình duyệt lấy bản mới khi file đổi
        if (!str_contains($u, '?') && preg_match('#^(?:https?://[^/]+)?(/brand/[A-Za-z0-9._-]+)$#D', $u, $m) && is_file($f = public_path($m[1]))) $u .= '?v=' . substr(md5_file($f), 0, 8);
        return $u;
    }
    return '';
}
/** Xoá file ảnh đã tải lên của một setting (khi thay / bỏ) */
function ptAssetDrop(string $setting): void {
    $v = ptCfg($setting); $f = str_starts_with($v, 'upload:') ? substr($v, 7) : '';
    if ($f !== '' && preg_match('/^(logo|favicon|og|mqr|banner)-[a-f0-9]{16}\.(jpg|png|webp|ico)$/D', $f)) @unlink(ptBgDir() . '/' . $f);
}
/** Kiểm tra + lưu ảnh; thu nhỏ bằng GD nếu có (logo/favicon giữ nền trong suốt → PNG, ảnh chia sẻ → JPEG) */
function ptAssetSave(string $kind, array $up): string {
    $mime = $up['mime']; $ico = in_array($mime, ['image/x-icon', 'image/vnd.microsoft.icon'], true);
    if ($ico && $kind !== 'favicon') fail('File .ico chỉ dùng cho favicon.');
    $ext = $ico ? 'ico' : (['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null);
    if (!$ext) fail($kind === 'favicon' ? 'Chỉ nhận ảnh PNG, JPG, WEBP hoặc ICO.' : 'Chỉ nhận ảnh PNG, JPG hoặc WEBP.');
    $info = @getimagesize($up['tmp']); if (!$info && !$ico) fail('File không phải ảnh hợp lệ.');
    $dir = ptBgDir(); @mkdir($dir, 0775, true);
    $hex = bin2hex(random_bytes(8)); $max = PT_ASSETS[$kind][2];
    if (!$ico && function_exists('imagecreatefromstring') && ($src = @imagecreatefromstring((string)file_get_contents($up['tmp'])))) {
        $w = imagesx($src); $h = imagesy($src); $k = min(1, $max / max($w, $h)); $nw = max(1, (int)round($w * $k)); $nh = max(1, (int)round($h * $k));
        if ($kind === 'favicon' && $w !== $h) {   // favicon phải vuông: đặt giữa nền trong suốt
            $side = max($nw, $nh); $dst = imagecreatetruecolor($side, $side); imagealphablending($dst, false); imagesavealpha($dst, true);
            imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127)); imagealphablending($dst, true);
            imagecopyresampled($dst, $src, (int)(($side - $nw) / 2), (int)(($side - $nh) / 2), 0, 0, $nw, $nh, $w, $h);
        } else {
            $dst = imagecreatetruecolor($nw, $nh);
            if ($kind !== 'og') { imagealphablending($dst, false); imagesavealpha($dst, true); imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127)); }
            else imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        }
        $webp = in_array($kind, ['banner', 'prod'], true) && function_exists('imagewebp');   // 11.29: ảnh lớn (banner, sản phẩm) lưu webp cho nhẹ
        $ext = $kind === 'og' ? 'jpg' : ($webp ? 'webp' : 'png'); $name = "$kind-$hex.$ext";
        $ok = $kind === 'og' ? imagejpeg($dst, "$dir/$name", 86) : ($webp ? imagewebp($dst, "$dir/$name", 84) : imagepng($dst, "$dir/$name", 9));
        imagedestroy($src); imagedestroy($dst);
        if ($ok) return $name;
    }
    $name = "$kind-$hex.$ext";
    if (!@copy($up['tmp'], "$dir/$name")) fail('Không lưu được ảnh.', 500);
    return $name;
}
/**
 * Chèn SEO vào portal.html trước khi trả (cả bot không chạy JS cũng đọc được):
 *  - <title> = pt_seo_title (hoặc "Tên — mô tả ngắn"), description, keywords, robots, canonical, Open Graph / Twitter, favicon
 *  - JSON-LD: Organization + WebSite + bảng giá (Product/Offer) + câu hỏi thường gặp (FAQPage)
 *  - nội dung tĩnh trong #app (tiêu đề, mô tả, tính năng, bảng giá, hỏi đáp) — Vue thay thế khi chạy
 */
function ptSeoTitle(): string {
    $t = trim(ptCfg('pt_seo_title')); if ($t !== '') return $t;
    $name = ptTitle(); $tag = trim(ptCfg('pt_landing_title')) ?: trim(ptCfg('pt_auth_tagline'));
    $tag = trim(preg_replace('/\s+/', ' ', strtok($tag, "\n") ?: ''));
    return $tag !== '' && mb_strlen($name . $tag) < 62 ? $name . ' — ' . $tag : $name;
}
function ptSeoDesc(): string {
    $d = trim(ptCfg('pt_seo_desc')) ?: trim(ptCfg('pt_landing_sub')) ?: trim(ptCfg('pt_auth_tagline'));
    $d = trim(preg_replace('/\s+/', ' ', $d));
    return mb_strlen($d) > 170 ? rtrim(mb_substr($d, 0, 167)) . '…' : $d;
}
/** Trang mở khi bấm biểu tượng ứng dụng: đường dẫn hiện tại của cổng khách ("/" hoặc "/<đường dẫn cổng>") */
function ptPwaStart(string $p): string { return preg_match('#^/[A-Za-z0-9._-]{0,40}$#D', $p) ? $p : '/'; }
/** Levals AppShell™ (2.32): web app manifest của cổng khách */
function ptManifest(string $start): array {
    $start = ptPwaStart($start);
    $name = ptTitle() ?: 'Levals VPN';
    $logo = ptAssetUrl('logo');
    $icons = $logo !== ''
        ? [['src' => $logo, 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'], ['src' => '/icons/maskable-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable']]
        : [['src' => '/icons/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'], ['src' => '/icons/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'], ['src' => '/icons/maskable-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable']];
    return [
        'id' => $start, 'name' => $name, 'short_name' => mb_substr($name, 0, 12), 'description' => ptSeoDesc(),
        'lang' => 'vi', 'dir' => 'ltr', 'start_url' => $start . '?src=pwa', 'scope' => '/', 'display' => 'standalone',
        'background_color' => '#f5f6fa', 'theme_color' => '#f5f6fa', 'icons' => $icons,
    ];
}
function ptCanonical(string $origin): string {
    $land = ptLandingHosts()[0] ?? '';
    $host = strtolower(preg_replace('#^https?://|:\d+$#', '', $origin));
    if ($land !== '' && ($host === $land || $host === ptHost())) return 'https://' . $land . '/';   // có trang giới thiệu → mọi tên miền trỏ canonical về đó (tránh trùng nội dung)
    if (ptHost() !== '' && $host === ptHost()) return 'https://' . ptHost() . '/';
    return $origin . '/' . ptPath();
}
function ptPortalHtml(string $html, string $origin, string $start = '/'): string {
    $start = ptPwaStart($start);
    $e = fn(string $s) => htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $abs = fn(string $u) => $u === '' ? '' : (preg_match('#^https?://#', $u) ? $u : $origin . $u);
    $name = ptTitle(); $title = ptSeoTitle(); $desc = ptSeoDesc();
    $url = ptCanonical($origin);
    $index = ptCfg('pt_seo_index') !== '0';
    $fav = ptAssetUrl('favicon') ?: ptAssetUrl('logo'); $logo = $abs(ptAssetUrl('logo')); $og = $abs(ptAssetUrl('og') ?: ptAssetUrl('logo'));
    $t = [];
    if ($desc !== '') $t[] = '<meta name="description" content="' . $e($desc) . '">';
    if (ptCfg('pt_seo_keywords') !== '') $t[] = '<meta name="keywords" content="' . $e(ptCfg('pt_seo_keywords')) . '">';
    $t[] = '<meta name="robots" content="' . ($index ? 'index, follow, max-image-preview:large' : 'noindex, nofollow') . '">';
    $t[] = '<link rel="canonical" href="' . $e($url) . '">';
    $t[] = '<meta property="og:type" content="website">';
    $t[] = '<meta property="og:locale" content="vi_VN">';
    $t[] = '<meta property="og:site_name" content="' . $e($name) . '">';
    $t[] = '<meta property="og:title" content="' . $e($title) . '">';
    if ($desc !== '') $t[] = '<meta property="og:description" content="' . $e($desc) . '">';
    $t[] = '<meta property="og:url" content="' . $e($url) . '">';
    if ($og !== '') { $t[] = '<meta property="og:image" content="' . $e($og) . '">'; $t[] = '<meta property="og:image:alt" content="' . $e($name) . '">'; $t[] = '<meta name="twitter:image" content="' . $e($og) . '">'; }
    $t[] = '<meta name="twitter:card" content="' . ($og !== '' && ptAssetUrl('og') !== '' ? 'summary_large_image' : 'summary') . '">';
    $t[] = '<meta name="twitter:title" content="' . $e($title) . '">';
    if ($desc !== '') $t[] = '<meta name="twitter:description" content="' . $e($desc) . '">';
    if ($fav !== '') {
        $html = preg_replace('#<link rel="(?:alternate icon|icon|apple-touch-icon)"[^>]*>\s*#i', '', $html);
        $t[] = '<link rel="icon" href="' . $e($fav) . '">';
        $t[] = '<link rel="apple-touch-icon" href="' . $e($fav) . '">';
    }
    // Levals AppShell™ (2.32): cài cổng khách như ứng dụng (PWA) — manifest động theo tên / màu / logo thương hiệu
    $html = preg_replace('#<link rel="manifest"[^>]*>\s*#i', '', $html);
    $t[] = '<link rel="manifest" href="/manifest.webmanifest?start=' . rawurlencode($start) . '">';
    $t[] = '<meta name="mobile-web-app-capable" content="yes">';
    $t[] = '<meta name="apple-mobile-web-app-capable" content="yes">';
    $t[] = '<meta name="apple-mobile-web-app-status-bar-style" content="default">';
    $t[] = '<meta name="apple-mobile-web-app-title" content="' . $e(mb_substr($name, 0, 30)) . '">';
    // JSON-LD + nội dung tĩnh (chỉ khi cho phép lập chỉ mục)
    $pre = '';
    if ($index) {
        try { $L = ptLandingOut(); } catch (\Throwable $x) { $L = ['plans' => [], 'faq' => [], 'title' => '', 'sub' => '']; }
        $root = preg_replace('#/[^/]*$#', '/', $url);
        $graph = [
            ['@type' => 'Organization', '@id' => $root . '#org', 'name' => $name, 'url' => $root] + ($logo !== '' ? ['logo' => $logo] : []),
            ['@type' => 'WebSite', '@id' => $root . '#web', 'name' => $name, 'url' => $root, 'inLanguage' => 'vi', 'publisher' => ['@id' => $root . '#org']] + ($desc !== '' ? ['description' => $desc] : []),
        ];
        $dec = PT_DEC[ptCur()];
        $pn = ['month' => 'tháng', 'quarter' => '3 tháng', 'half_year' => '6 tháng', 'year' => 'năm', 'two_year' => '2 năm', 'three_year' => '3 năm', 'onetime' => 'mua một lần'];
        $plansHtml = '';
        foreach ($L['plans'] ?? [] as $p) {
            $offers = [];
            $oCur = isset($p['currency']) && isset(PT_DEC[$p['currency']]) ? $p['currency'] : ptCur();
            $oDec = PT_DEC[$oCur];
            $oPrices = ($p['currency_prices'][$oCur] ?? null) ?: ($p['prices'] ?? []);
            foreach ($oPrices as $k => $v) $offers[] = ['@type' => 'Offer', 'name' => $p['name'] . ' · ' . ($pn[$k] ?? $k), 'price' => number_format($v / (10 ** $oDec), $oDec, '.', ''), 'priceCurrency' => $oCur, 'availability' => !empty($p['sold_out']) ? 'https://schema.org/SoldOut' : 'https://schema.org/InStock', 'url' => $root];
            if (!$offers) continue;
            $feat = array_filter([$p['transfer_gb'] ? $p['transfer_gb'] . ' GB lưu lượng' : 'Không giới hạn lưu lượng', $p['device_limit'] ? $p['device_limit'] . ' thiết bị cùng lúc' : 'Không giới hạn thiết bị', $p['speed_limit'] ? 'Tối đa ' . $p['speed_limit'] . ' Mbps' : 'Không giới hạn tốc độ']);
            $graph[] = ['@type' => 'Product', 'name' => $name . ' ' . $p['name'], 'description' => implode(', ', $feat), 'brand' => ['@id' => $root . '#org'], 'offers' => $offers];
            $basePrices = !empty($p['prices']) ? $p['prices'] : $oPrices;
            if ($basePrices) {
                $min = min($basePrices); $mk = array_search($min, $basePrices, true);
                $plansHtml .= '<li><h3>' . $e((string)$p['name']) . '</h3><p>Từ ' . $e(ptMoney((int)$min)) . ' / ' . $e($pn[$mk] ?? (string)$mk) . ' · ' . $e(implode(' · ', $feat)) . '</p></li>';
            }
        }
        $faqList = array_values(array_filter($L['faq'] ?? [], fn($f) => is_array($f) && ($f['q'] ?? '') !== '' && ($f['a'] ?? '') !== ''));
        if ($faqList) $graph[] = ['@type' => 'FAQPage', 'mainEntity' => array_map(fn($f) => ['@type' => 'Question', 'name' => (string)$f['q'], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => (string)$f['a']]], $faqList)];
        $t[] = '<script type="application/ld+json">' . json_encode(['@context' => 'https://schema.org', '@graph' => $graph], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . '</script>';
        $feats = ptLook()['features'] ?? [];
        // ẩn khỏi mắt người (kiểu sr-only) nhưng vẫn có trong HTML cho bot / trình đọc màn hình — tránh nháy chữ trước khi giao diện tải xong
        $pre = '<div class="seo-pre" style="position:absolute;width:1px;height:1px;margin:-1px;padding:0;overflow:hidden;clip:rect(0 0 0 0);clip-path:inset(50%);white-space:nowrap;border:0">'
            . '<h1>' . $e(trim((string)($L['title'] ?? '')) ?: $title) . '</h1>'
            . ($desc !== '' ? '<p>' . $e(trim((string)($L['sub'] ?? '')) ?: $desc) . '</p>' : '')
            . ($feats ? '<ul>' . implode('', array_map(fn($f) => '<li>' . $e((string)$f) . '</li>', array_slice($feats, 0, 8))) . '</ul>' : '')
            . ($plansHtml !== '' ? '<h2>Bảng giá ' . $e($name) . '</h2><ul>' . $plansHtml . '</ul>' : '')
            . ($faqList ? '<h2>Câu hỏi thường gặp</h2>' . implode('', array_map(fn($f) => '<h3>' . $e((string)$f['q']) . '</h3><p>' . $e((string)$f['a']) . '</p>', array_slice($faqList, 0, 12))) : '')
            . '</div>';
    }
    $head = implode("\n", $t) . "\n</head>"; $tt = '<title>' . $e($title) . '</title>';
    $html = preg_replace_callback('#<title>[^<]*</title>#i', fn() => $tt, $html, 1);
    $html = preg_replace_callback('#</head>#i', fn() => $head, $html, 1);
    if ($pre !== '') $html = preg_replace_callback('#<div id="app">\s*</div>#i', fn() => '<div id="app">' . $pre . '</div>', $html, 1);
    return $html;
}

/* ---------- Lịch đặt lại lưu lượng (theo reset_traffic_method của Xboard) ----------
 * first = ngày 1 hằng tháng · purchase = hằng tháng vào ngày hết hạn · none = không đặt lại
 * year_first = 1/1 hằng năm · year_purchase = hằng năm vào ngày/tháng hết hạn · default = theo cài đặt chung pt_reset_default
 * Gói mua một lần ($exp === null): không có ngày hết hạn, không đặt lại định kỳ ([0, 0]).
 * Trả [reset_day, reset_month] (reset_month = 0 → hằng tháng). Ngày > 28 dồn về 28 để tháng nào cũng có. */
function ptResetSched(array $plan, ?string $exp): array {
    if ($exp === null || $exp === '') return [0, 0];
    $m = $plan['reset_method'] ?? 'purchase'; if ($m === 'default') $m = ptCfg('pt_reset_default') ?: 'purchase';
    $t = strtotime($exp . ' UTC');
    return match ($m) { 'first' => [1, 0], 'none' => [0, 0], 'year_first' => [1, 1], 'year_purchase' => [min(28, (int)gmdate('j', $t)), (int)gmdate('n', $t)], default => [min(28, (int)gmdate('j', $t)), 0] };
}
/** Admin đổi cách đặt lại của gói → áp ngay cho khách đang dùng gói */
function ptPlanResched(int $planId): void {
    $p = ptPlan($planId); if (!$p) return;
    $s = db()->prepare('SELECT u.id, u.expired_at FROM pt_accounts a JOIN px_users u ON u.id = a.px_user_id WHERE a.plan_id = ? AND a.last_period IS NOT NULL AND a.last_period <> \'onetime\' AND u.expired_at IS NOT NULL'); $s->execute([$planId]);
    foreach ($s->fetchAll() as $r) { [$d, $m] = ptResetSched($p, $r['expired_at']); db()->prepare('UPDATE px_users SET reset_day = ?, reset_month = ? WHERE id = ?')->execute([$d, $m, $r['id']]); }
}

/* ---------- Chống lạm dụng ---------- */
/** Email gốc: bỏ phần +nhãn; Gmail bỏ dấu chấm (a.b+x@gmail.com = ab@gmail.com) */
function ptCanon(string $e): string {
    $e = strtolower(trim($e)); if (!str_contains($e, '@')) return $e;
    [$l, $d] = explode('@', $e, 2); $l = explode('+', $l, 2)[0];
    if (in_array($d, ['gmail.com', 'googlemail.com'], true)) { $l = str_replace('.', '', $l); $d = 'gmail.com'; }
    return $l . '@' . $d;
}
function ptDisposable(string $e): bool {
    if (ptCfg('pt_block_disposable') !== '1') return false;
    $d = strtolower(substr(strrchr($e, '@') ?: '', 1));
    $extra = array_filter(array_map(fn($x) => strtolower(trim($x, " @\t")), explode(',', ptCfg('pt_block_domains'))));
    foreach (array_merge(PT_DISPOSABLE, $extra) as $b) if ($d === $b || str_ends_with($d, '.' . $b)) return true;
    return false;
}
/** Kiểm tra trước khi tạo tài khoản: trùng email gốc, quá số tài khoản / IP / 24 giờ */
function ptAbuseCheck(string $email): void {
    if (ptCfg('pt_gmail_canon') === '1') { $s = db()->prepare('SELECT COUNT(*) FROM pt_accounts WHERE email_canon = ?'); $s->execute([ptCanon($email)]); if ((int)$s->fetchColumn()) fail('Email này (hoặc biến thể của nó) đã có tài khoản.'); }
    $lim = (int)ptCfg('pt_reg_ip_limit');
    if ($lim > 0) { $s = db()->prepare('SELECT COUNT(*) FROM pt_accounts WHERE reg_ip = ? AND created_at > ?'); $s->execute([clientIp(), gmdate('Y-m-d H:i:s', time() - 86400)]);
        if ((int)$s->fetchColumn() >= $lim) fail('Mạng của bạn đã tạo quá nhiều tài khoản hôm nay — thử lại sau 24 giờ.', 429); }
}

/* ---------- Mẫu email ---------- */
/** 2.0.5 · Mẫu văn bản pháp lý mặc định (admin sửa ở Cài đặt → Pháp lý). Viết đúng những gì web thật sự làm — nên nhờ luật sư rà lại trước khi dùng chính thức.
 *  Định dạng: dòng bắt đầu "## " là tiêu đề mục, "- " là gạch đầu dòng. {site} {email} {host} được thay tự động. */
const PT_LEGAL_DEF = [
'terms' => "Các điều khoản này áp dụng khi bạn tạo tài khoản, mua gói hoặc sử dụng dịch vụ {site} tại {host}. Khi đăng ký hoặc thanh toán, bạn xác nhận đã đọc và đồng ý với các điều khoản dưới đây.

## 1. Dịch vụ
{site} cung cấp quyền truy cập máy chủ proxy / VPN theo gói (lưu lượng, thời hạn, số thiết bị) được mô tả trên trang Cửa hàng. Chúng tôi cố gắng duy trì dịch vụ ổn định nhưng không cam kết hoạt động liên tục 100%: máy chủ có thể tạm ngừng để bảo trì, do sự cố mạng hoặc do yếu tố ngoài tầm kiểm soát.

## 2. Tài khoản
- Bạn chịu trách nhiệm bảo mật mật khẩu và liên kết đăng ký của mình. Liên kết đăng ký có giá trị như mật khẩu — nếu bị lộ, hãy bấm \"Đổi liên kết\".
- Mỗi gói giới hạn số thiết bị dùng cùng lúc. Không bán lại hoặc chia sẻ tài khoản ngoài phạm vi gói.
- Thông tin đăng ký phải chính xác; bạn phải đủ tuổi để tự giao kết hợp đồng theo luật nơi bạn sống.

## 3. Sử dụng được phép
Bạn đồng ý không dùng dịch vụ để:
- vi phạm pháp luật Việt Nam hoặc pháp luật nơi máy chủ đặt;
- tấn công, quét, phát tán mã độc, thư rác hoặc gây quá tải cho hệ thống khác;
- xâm phạm quyền sở hữu trí tuệ, quyền riêng tư hoặc lừa đảo người khác.
Vi phạm có thể dẫn tới khoá tài khoản mà không hoàn tiền.

## 4. Thanh toán và hoàn tiền
- Giá hiển thị tại thời điểm mua là giá áp dụng. Tiền nạp vào ví dùng để mua hoặc gia hạn gói.
- Thanh toán qua VietQR, PayPal, thẻ… được xử lý bởi ngân hàng / đơn vị trung gian thanh toán; chúng tôi không lưu số thẻ.
- Gói đã kích hoạt và đã sử dụng không được hoàn tiền, trừ khi dịch vụ lỗi do chúng tôi và không khắc phục được trong thời gian hợp lý. Yêu cầu hoàn tiền gửi qua {email}.

## 5. Giới hạn trách nhiệm
Dịch vụ được cung cấp \"như hiện có\". Trong phạm vi pháp luật cho phép, {site} không chịu trách nhiệm cho thiệt hại gián tiếp phát sinh từ việc gián đoạn dịch vụ hoặc từ nội dung bạn truy cập qua dịch vụ. Tổng trách nhiệm (nếu có) không vượt quá số tiền bạn đã trả cho gói đang dùng.

## 6. Chấm dứt
Bạn có thể ngừng sử dụng bất cứ lúc nào. Chúng tôi có thể tạm khoá hoặc chấm dứt tài khoản vi phạm các điều khoản này.

## 7. Thay đổi điều khoản
Chúng tôi có thể cập nhật điều khoản; ngày cập nhật hiển thị ở đầu trang. Tiếp tục sử dụng sau khi cập nhật nghĩa là bạn đồng ý với bản mới.

## 8. Liên hệ
Mọi thắc mắc xin gửi tới {email}.",

'privacy' => "Chính sách này cho biết {site} thu thập dữ liệu gì, dùng vào việc gì và bạn có quyền gì với dữ liệu của mình.

## 1. Dữ liệu chúng tôi thu thập
- Tài khoản: địa chỉ email, mật khẩu (chỉ lưu dạng mã hoá một chiều), mã mời, tài khoản Google / Apple / Telegram nếu bạn đăng nhập bằng các dịch vụ đó.
- Gói và thanh toán: gói đã mua, lịch sử nạp tiền, số dư ví, mã giao dịch. Thông tin thẻ do đơn vị thanh toán (PayPal, Stripe…) xử lý, chúng tôi không nhận số thẻ.
- Sử dụng dịch vụ: tổng lưu lượng tải lên / tải xuống theo ngày, thời điểm dùng gần nhất, địa chỉ IP của thiết bị đang kết nối (để giới hạn số thiết bị theo gói).
- Bảo mật: địa chỉ IP và thời điểm khi đăng nhập, đăng ký, gửi yêu cầu tới máy chủ web (chống gian lận, chống dò mật khẩu).
- Hỗ trợ: nội dung yêu cầu hỗ trợ bạn gửi.

## 2. Những gì chúng tôi KHÔNG thu thập
Chúng tôi không ghi lại nội dung bạn truy cập, trang web bạn mở hay dữ liệu bạn gửi qua đường hầm VPN. Máy chủ chỉ đếm tổng lưu lượng để tính theo gói.

## 3. Mục đích sử dụng
- Cung cấp, duy trì và tính phí dịch vụ; gửi email mã xác minh, thông báo gói sắp hết hạn, hoá đơn.
- Bảo vệ hệ thống, phát hiện lạm dụng, xử lý khiếu nại.
- Thực hiện nghĩa vụ theo yêu cầu hợp pháp của cơ quan có thẩm quyền.
Chúng tôi không bán dữ liệu cá nhân.

## 4. Chia sẻ với bên thứ ba
Chỉ trong phạm vi cần thiết để vận hành: đơn vị thanh toán (ngân hàng, PayPal, Stripe…), dịch vụ gửi email, Cloudflare (bảo vệ và tăng tốc trang web, xác minh chống robot), Telegram (nếu bạn liên kết bot).

## 5. Lưu trữ và bảo mật
Dữ liệu lưu trên máy chủ do chúng tôi quản lý, truyền qua kết nối mã hoá (HTTPS). Dữ liệu tài khoản giữ trong thời gian tài khoản còn hoạt động; nhật ký bảo mật và thống kê lưu lượng chỉ giữ trong thời gian cần thiết cho mục đích nêu trên.

## 6. Quyền của bạn
Bạn có quyền xem, sửa thông tin tài khoản trong bảng điều khiển; yêu cầu bản sao hoặc xoá dữ liệu, rút lại sự đồng ý (theo Nghị định 13/2023/NĐ-CP về bảo vệ dữ liệu cá nhân và quy định liên quan). Gửi yêu cầu tới {email}.

## 7. Trẻ em
Dịch vụ không dành cho người chưa đủ tuổi tự giao kết hợp đồng theo luật nơi họ sống.

## 8. Thay đổi chính sách
Bản cập nhật sẽ được đăng tại trang này kèm ngày cập nhật.",

'cookies' => "Trang này giải thích {site} dùng cookie và bộ nhớ trình duyệt như thế nào. Bạn có thể đổi lựa chọn bất cứ lúc nào bằng nút \"Tuỳ chọn cookie\" ở cuối trang.

## 1. Cookie thiết yếu (luôn bật)
Cần để trang web hoạt động và an toàn — không thể tắt:
- Cookie phiên đăng nhập: giữ bạn đăng nhập, chống giả mạo yêu cầu (CSRF).
- sg_shell: dùng cho lớp bảo vệ mã nguồn của trang.
- Cookie của Cloudflare (ví dụ __cf_bm, cf_clearance) và Cloudflare Turnstile: chống robot, chống tấn công.

## 2. Cookie chức năng
Ghi nhớ lựa chọn của bạn để lần sau không phải chọn lại:
- ll_lang: ngôn ngữ bạn đã chọn (dùng chung cho các tên miền con của trang).
- Bộ nhớ trình duyệt (localStorage): ngôn ngữ, giao diện sáng / tối, lựa chọn cookie.
Tắt nhóm này thì trang vẫn chạy, chỉ là không ghi nhớ ngôn ngữ giữa các tên miền con.

## 3. Cookie phân tích và tiếp thị
Hiện {site} KHÔNG dùng cookie phân tích hay quảng cáo của bên thứ ba. Nếu sau này có, chúng tôi sẽ cập nhật trang này và chỉ bật khi bạn đồng ý.

## 4. Quản lý cookie
Ngoài nút \"Tuỳ chọn cookie\", bạn có thể xoá hoặc chặn cookie trong cài đặt trình duyệt. Chặn cookie thiết yếu sẽ khiến bạn không đăng nhập được.

## 5. Liên hệ
Thắc mắc về cookie xin gửi tới {email}.",
];

const PT_TPL_DEF = [
    'otp' => ['{code} là mã xác minh {site} của bạn', "Xin chào,\n\nĐây là mã xác minh để {purpose} tại {site}:\n\n{code}\n\nMã có hiệu lực trong 10 phút. Nếu bạn không yêu cầu, hãy bỏ qua email này — tài khoản của bạn vẫn an toàn."],
    'magic' => ['Liên kết đăng nhập {site}', "Xin chào,\n\nBấm nút bên dưới để đăng nhập {site}. Liên kết chỉ dùng được 1 lần, trong 15 phút.\n\n{link}\n\nNếu bạn không yêu cầu, hãy bỏ qua email này."],
    'notify' => ['{title}', "{body}\n\n{link}"],
];
function ptTpl(string $k, array $vars): array {
    $s = ptCfg("pt_tpl_{$k}_s") ?: PT_TPL_DEF[$k][0]; $b = ptCfg("pt_tpl_{$k}_b") ?: PT_TPL_DEF[$k][1];
    $vars += ['site' => ptTitle()]; $r = []; foreach ($vars as $kk => $v) $r['{' . $kk . '}'] = (string)$v;
    return [mb_substr(strtr($s, $r), 0, 200), strtr($b, $r)];
}

/* ---------- Telegram cho quản trị viên ---------- */
/** Chat nhận báo: Chat ID nhập tay + (như Xboard) tài khoản cổng khách vai trò admin đã liên kết Telegram; $staff = kèm nhân viên hỗ trợ */
function ptAdminChats(bool $staff = false): array {
    $ids = array_filter(array_map('trim', explode(',', ptCfg('pt_tg_admins'))), fn($x) => preg_match('/^-?\d{3,20}$/D', $x));
    try {
        $q = db()->query("SELECT tg_id FROM pt_accounts WHERE tg_id IS NOT NULL AND status = 'active' AND role IN ('admin'" . ($staff ? ",'staff'" : '') . ')');
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $t) $ids[] = (string)$t;
    } catch (\Throwable $e) {}
    return array_values(array_unique($ids));
}
function ptAdminTg(string $text, bool $staff = false, bool $html = false): void { foreach (ptAdminChats($staff) as $c) ptTgSend($c, $text, $html); ptImAdmin($text, $html); if (function_exists('insPushAdmin')) insPushAdmin($text, $html, $staff); }   // 2.6.0: + webhook Discord / Slack
function ptTgSend(?string $chat, string $text, bool $html = false): void {
    if (!$chat || ptCfg('pt_tg_token') === '') return;
    $b = ['chat_id' => $chat, 'text' => mb_substr($text, 0, 4000), 'disable_web_page_preview' => true]; if ($html) $b['parse_mode'] = 'HTML';
    ptTgQueue('sendMessage', $b);
}

/* ---------- 11.21 · Bot Telegram làm theo plugin Telegram của Xboard ----------
 * Khách: /start (lời chào sửa được), /bind <link đăng ký>, /traffic, /getlatesturl, /unbind; lệnh lạ → câu trợ giúp (chat riêng).
 * Admin + nhân viên (đã liên kết Telegram) nhận báo ticket / thanh toán; trả lời thẳng vào tin "📮 Nhắc ticket #…" = trả lời khách.
 * Duyệt yêu cầu vào nhóm: đã liên kết + gói còn dùng được → duyệt, không thì từ chối. Thêm (của mình): /stats /reply /close /myid /info. */
const PT_TG_CMDS = [
    ['command' => 'start', 'description' => 'Bắt đầu sử dụng'], ['command' => 'bind', 'description' => 'Liên kết tài khoản'],
    ['command' => 'traffic', 'description' => 'Xem lưu lượng'], ['command' => 'getlatesturl', 'description' => 'Lấy liên kết đăng ký'],
    ['command' => 'unbind', 'description' => 'Huỷ liên kết tài khoản'],
];
const PT_TG_DEF = [
    'pt_tg_start_title' => '🎉 Chào mừng bạn đến với bot {site}!',
    'pt_tg_start_desc' => "🤖 Mình là trợ lý riêng của bạn, có thể giúp:\n• Liên kết tài khoản {site}\n• Xem lưu lượng đã dùng\n• Lấy liên kết đăng ký mới nhất\n• Quản lý liên kết tài khoản",
    'pt_tg_start_bind' => "🔗 Hãy liên kết tài khoản trước:\n1. Đăng nhập {portal}\n2. Chép liên kết đăng ký\n3. Gửi /bind + liên kết đăng ký",
    'pt_tg_start_bound' => "📋 Lệnh dùng được:\n/traffic - Xem lưu lượng\n/getlatesturl - Lấy liên kết đăng ký\n/unbind - Huỷ liên kết",
    'pt_tg_start_cmds' => "📋 Lệnh dùng được:\n/bind [liên kết đăng ký] - Liên kết tài khoản",
    'pt_tg_start_footer' => '💡 Mẹo: mọi lệnh đều dùng trong chat riêng với bot',
    'pt_tg_help' => "Hãy dùng các lệnh sau:\n/bind - Liên kết tài khoản\n/traffic - Xem lưu lượng\n/getlatesturl - Lấy liên kết mới nhất",
];
function ptTgText(string $k): string {
    $v = ptCfg($k) ?: (PT_TG_DEF[$k] ?? '');
    return strtr(str_replace('\\n', "\n", $v), ['{site}' => ptTitle(), '{portal}' => ptUrl()]);
}
/** 11.29.1 (như Xboard): chỉ tài khoản cổng khách vai trò admin (/ staff) đã liên kết Telegram mới dùng được lệnh quản trị.
 *  Chat ID ở ô pt_tg_admins chỉ để NHẬN thông báo — trước đây nó cũng được dùng lệnh, nếu là nhóm thì cả nhóm gọi được /stats, /reply… */
function ptTgIsAdmin(string $chat, bool $staff = false): bool {
    if (!preg_match('/^\d{3,20}$/D', $chat)) return false;   // chat nhóm / kênh (ID âm) không bao giờ là quản trị
    $s = db()->prepare("SELECT COUNT(*) FROM pt_accounts WHERE tg_id = ? AND status = 'active' AND role IN ('admin'" . ($staff ? ",'staff'" : '') . ')'); $s->execute([$chat]);
    return (int)$s->fetchColumn() > 0;
}
function ptTgGb(int $b): string { return number_format($b / 1073741824, 2, '.', ''); }
function ptH(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8'); }

function ptTgBot(array $j): void {
    if (isset($j['chat_join_request']) && is_array($j['chat_join_request'])) { ptTgJoin($j['chat_join_request']); return; }
    if (isset($j['callback_query']) && is_array($j['callback_query'])) {
        if (($j['callback_query']['data'] ?? '') === 'aih' && function_exists('auTgCallback')) { auTgCallback($j['callback_query']); return; }   // 2.56: chuyển chat AI cho nhân viên
        if (function_exists('insTgCallback')) insTgCallback($j['callback_query']); return;   // 2.51: nút gia hạn
    }
    $msg = $j['message'] ?? null; if (!is_array($msg) || !isset($msg['text'])) return;
    $chat = (string)($msg['chat']['id'] ?? ''); if ($chat === '') return;
    $private = ($msg['chat']['type'] ?? '') === 'private';
    $text = trim((string)$msg['text']); $parts = preg_split('/\s+/u', $text) ?: [''];
    $cmd = strtolower((string)$parts[0]); $args = array_slice($parts, 1);
    if (str_contains($cmd, '@')) { [$c0, $bot] = explode('@', $cmd, 2); if (strcasecmp($bot, ltrim(ptCfg('pt_tg_bot'), '@')) === 0) $cmd = $c0; }
    $say = fn(string $t, bool $html = false) => ptTgSend($chat, $t, $html);
    $priv = function () use ($private, $say): bool { if (!$private) $say('Hãy dùng lệnh này trong chat riêng với bot'); return $private; };
    $find = db()->prepare('SELECT * FROM pt_accounts WHERE tg_id = ?'); $find->execute([$chat]); $a = $find->fetch() ?: null;
    $bound = function () use ($a, $say): ?array { if (!$a) $say('Bạn cần liên kết tài khoản trước — gửi /bind + liên kết đăng ký'); return $a; };

    // Trả lời vào tin báo ticket (như Xboard: regex "📮 … #ID" hoặc "Ticket ID: ID")
    $replyTo = (string)($msg['reply_to_message']['text'] ?? '');
    if ($replyTo !== '' && preg_match('/(📮.*?#T?|Ticket ID: ?|#T)(\d+)/u', $replyTo, $m)) {
        if (!ptTgIsAdmin($chat, true)) { $say('Chỉ quản trị viên / nhân viên mới trả lời ticket được.'); return; }
        $t = db()->prepare('SELECT * FROM pt_tickets WHERE id = ?'); $t->execute([(int)$m[2]]); $t = $t->fetch();
        if (!$t) { $say('Ticket không tồn tại'); return; }
        $who = $a ? ('staff:' . $a['email']) : 'telegram';
        ptTicketAnswer($t, $who, mb_substr($text, 0, 5000), false);
        $say("Đã trả lời ticket #{$t['id']}"); return;
    }
    if (ptTgIsAdmin($chat) && ($r = ptTgAdminCmd($chat, $text, $msg)) !== null) { $say($r); return; }

    switch ($cmd) {
    case '/start':
        if (isset($args[0]) && preg_match('/^\w{6,24}$/D', $args[0])) { ptTgBindCode($chat, $args[0], $msg); return; }   // liên kết bằng nút trong cổng khách
        $w = ptTgText('pt_tg_start_title') . "\n\n" . ptTgText('pt_tg_start_desc') . "\n\n";
        if ($a) $w .= "✅ Bạn đã liên kết tài khoản: {$a['email']}\n\n" . ptTgText('pt_tg_start_bound');
        else $w .= ptTgText('pt_tg_start_bind') . "\n\n" . ptTgText('pt_tg_start_cmds');
        if (ptCfg('pt_tg_group') !== '') $w .= "\n\n👥 Nhóm thảo luận: " . ptCfg('pt_tg_group');
        if (ptTgIsAdmin($chat)) $w .= "\n\n🛠 Lệnh quản trị: /stats · /reply ID nội dung · /close ID (hoặc trả lời thẳng vào tin báo ticket)";
        $w .= "\n\n" . ptTgText('pt_tg_start_footer');
        if (function_exists('tgaKeyboard') && $private && ($kb = tgaKeyboard())) { ptTgApi('sendMessage', ['chat_id' => $chat, 'text' => $w, 'disable_web_page_preview' => true, 'reply_markup' => $kb]); return; }   // 2.61: nút mở Mini App
        $say($w); return;
    case '/bind':
        if (!$priv()) return;
        $url = (string)($args[0] ?? ''); if ($url === '') { $say('Sai tham số — hãy gửi kèm liên kết đăng ký, ví dụ: /bind https://…/s/…'); return; }
        $tok = ''; $pu = parse_url($url);
        if (!empty($pu['query'])) { parse_str($pu['query'], $q); $tok = (string)($q['token'] ?? ''); }
        if ($tok === '' && !empty($pu['path'])) { $pp = explode('/', trim($pu['path'], '/')); $tok = (string)end($pp); }
        if (!preg_match('/^[a-f0-9]{32}$/D', $tok)) { $say('Liên kết đăng ký không hợp lệ'); return; }
        $q = db()->prepare('SELECT a.* FROM pt_accounts a JOIN px_users u ON u.id = a.px_user_id WHERE u.token = ?'); $q->execute([$tok]); $acc = $q->fetch();
        if (!$acc) { $say('Không tìm thấy tài khoản'); return; }
        if ($acc['tg_id'] && (string)$acc['tg_id'] !== $chat) { $say('Tài khoản này đã liên kết với một Telegram khác'); return; }
        db()->prepare('UPDATE pt_accounts SET tg_id = NULL, tg_name = NULL WHERE tg_id = ? AND id <> ?')->execute([$chat, $acc['id']]);
        db()->prepare('UPDATE pt_accounts SET tg_id = ?, tg_name = ? WHERE id = ?')->execute([$chat, ptTgName($msg), $acc['id']]);
        $say('Liên kết thành công'); return;
    case '/traffic':
        if (!$priv() || !($a = $bound())) return;
        $st = ptState($a); $used = (int)(($st['u'] ?? 0) + ($st['d'] ?? 0)); $tot = (int)($st['transfer'] ?? 0);
        $say(sprintf("📊 Tình hình sử dụng lưu lượng\n\nĐã dùng: %s GB\nTổng: %s\nCòn lại: %s\nTỉ lệ đã dùng: %.2f%%", ptTgGb($used), $tot ? ptTgGb($tot) . ' GB' : 'không giới hạn',
            $tot ? ptTgGb(max(0, $tot - $used)) . ' GB' : 'không giới hạn', $tot ? $used / $tot * 100 : 0)); return;
    case '/getlatesturl': case '/sub':
        if (!$priv() || !($a = $bound())) return;
        $st = ptState($a); $say($st['sub'] ? "🔗 Liên kết đăng ký của bạn:\n\n{$st['sub']}" : 'Bạn chưa có gói. ' . ptUrl('plans')); return;
    case '/unbind':
        if (!$priv() || !($a = $bound())) return;
        db()->prepare('UPDATE pt_accounts SET tg_id = NULL, tg_name = NULL WHERE id = ?')->execute([$a['id']]);
        $say('Huỷ liên kết thành công'); return;
    case '/info':
        if (!$priv() || !($a = $bound())) return;
        $st = ptState($a);
        $say("Tài khoản: {$a['email']}\nGói: " . ($st['plan']['name'] ?? '—') . "\nHết hạn: " . (!empty($st['expired_at']) ? gmdate('d/m/Y H:i', strtotime($st['expired_at'])) . ' UTC' : 'không giới hạn')
            . "\nĐã dùng: " . ptGb((int)(($st['u'] ?? 0) + ($st['d'] ?? 0))) . ' / ' . (!empty($st['transfer']) ? ptGb((int)$st['transfer']) : 'không giới hạn') . "\nSố dư: " . ptMoney((int)$a['balance'])); return;
    case '/renew':   // 2.51: gia hạn ngay trong Telegram (trừ số dư, có xác nhận)
        if (!$priv() || !($a = $bound())) return;
        if (!function_exists('insTgOn') || !insTgOn()) { $say('Gia hạn qua Telegram đang tắt — mở trang khách: ' . ptUrl('plans')); return; }
        [$t, $kb] = insTgRenewOffer($a);
        ptTgApi('sendMessage', ['chat_id' => $chat, 'text' => $t, 'disable_web_page_preview' => true, 'reply_markup' => ['inline_keyboard' => $kb]]); return;
    case '/myid':
        $say("Chat ID của bạn: $chat\n(dán vào ô \"Chat ID quản trị\" trong trang quản trị để nhận báo ticket, thanh toán)"); return;
    case '/help':
        $say(ptTgText('pt_tg_help')); return;
    }
    if ($private && $a && !str_starts_with($text, '/') && function_exists('auTgAi') && auTgAi($a, $chat, $text)) return;   // 2.56: AI trả lời khách đã liên kết
    if ($private && ptCfg('pt_tg_auto_reply') !== '0') $say(ptTgText('pt_tg_help'));   // lệnh lạ (như Xboard: chỉ chat riêng)
}
function ptTgName(array $msg): string { return mb_substr(trim(($msg['from']['first_name'] ?? '') . ' ' . ($msg['from']['last_name'] ?? '')), 0, 64) ?: (string)($msg['from']['username'] ?? ''); }
/** /start <mã> từ nút "Kết nối Telegram" trong cổng khách */
function ptTgBindCode(string $chat, string $code, array $msg): void {
    $b = db()->prepare('SELECT * FROM pt_tg_bind WHERE code = ? AND expires_at > ?'); $b->execute([$code, lnow()]); $row = $b->fetch();
    if (!$row) { ptTgSend($chat, 'Mã liên kết đã hết hạn. Vào ' . ptUrl('profile') . ' để lấy mã mới.'); return; }
    db()->prepare('UPDATE pt_accounts SET tg_id = NULL, tg_name = NULL WHERE tg_id = ?')->execute([$chat]);
    db()->prepare('UPDATE pt_accounts SET tg_id = ?, tg_name = ? WHERE id = ?')->execute([$chat, ptTgName($msg), $row['account_id']]);
    db()->prepare('DELETE FROM pt_tg_bind WHERE code = ?')->execute([$code]);
    $acc = ptAcc((int)$row['account_id']);
    ptTgSend($chat, "Liên kết thành công với tài khoản {$acc['email']}. Bạn sẽ nhận nhắc hết hạn, lưu lượng và thông báo ở đây.\n\n" . ptTgText('pt_tg_start_bound'));
}
/** Yêu cầu vào nhóm (như Xboard): đã liên kết + gói còn dùng được → duyệt, ngược lại từ chối */
function ptTgJoin(array $r): void {
    $chatId = $r['chat']['id'] ?? null; $uid = $r['from']['id'] ?? null; if (!$chatId || !$uid) return;
    $q = db()->prepare("SELECT * FROM pt_accounts WHERE tg_id = ? AND status = 'active'"); $q->execute([(string)$uid]); $a = $q->fetch();
    $ok = $a && ($u = ptPx($a)) && ptActive($u) && !($u['transfer_enable'] > 0 && $u['u'] + $u['d'] >= $u['transfer_enable']);
    ptTgApi($ok ? 'approveChatJoinRequest' : 'declineChatJoinRequest', ['chat_id' => $chatId, 'user_id' => $uid]);
}
/** Báo ticket cho admin + nhân viên (định dạng như Xboard) */
function ptTgTicketNotify(int $id, array $a, string $subject, string $body): void {
    if (ptCfg('pt_tg_notify_ticket') === '0') return;
    $st = ptState($a); $u = (int)($st['u'] ?? 0); $d = (int)($st['d'] ?? 0); $tot = (int)($st['transfer'] ?? 0);
    $m = "📮 <b>Nhắc ticket</b> #$id\n━━━━━━━━━━━━━━━━━━━━\n📧 Email: <code>" . ptH($a['email']) . "</code>\n📍 IP: <code>" . ptH(clientIp()) . "</code>\n";
    if (!empty($st['plan'])) {
        $m .= "📦 Gói: <code>" . ptH((string)$st['plan']['name']) . "</code>\n";
        $m .= "📊 Lưu lượng: <code>" . ($tot ? ptTgGb(max(0, $tot - $u - $d)) . 'G / ' . ptTgGb($tot) . 'G' : 'không giới hạn') . "</code> (còn lại/tổng)\n";
        $m .= "⬆️⬇️ Đã dùng: <code>" . ptTgGb($u) . 'G / ' . ptTgGb($d) . "G</code>\n";
        $m .= "⏰ Hết hạn: <code>" . (!empty($st['expired_at']) ? gmdate('Y-m-d H:i:s', strtotime($st['expired_at'])) : 'vĩnh viễn') . "</code>\n";
    } else $m .= "📦 Gói: <code>chưa mua gói nào</code>\n";
    $m .= "💰 Số dư: <code>" . ptH(ptMoney((int)$a['balance'])) . "</code>\n💸 Hoa hồng: <code>" . ptH(ptMoney((int)$a['commission'])) . "</code>\n━━━━━━━━━━━━━━━━━━━━\n";
    $m .= "📝 <b>Chủ đề</b>: <code>" . ptH($subject) . "</code>\n💬 <b>Nội dung</b>: <code>" . ptH(mb_substr($body, 0, 2500)) . "</code>";
    ptAdminTg($m, true, true);
}
/** Báo thanh toán thành công cho admin + nhân viên (định dạng như Xboard) */
function ptTgPayNotify(array $t, int $paid, string $gw): void {
    if (ptCfg('pt_tg_notify_pay') === '0') return;
    $ch = ['vietqr' => 'Chuyển khoản VietQR', 'manual' => 'Chuyển khoản (duyệt tay)', 'crypto' => 'Tiền mã hoá', 'stripe' => 'Thẻ (Stripe)', 'wallet' => 'Apple Pay / Google Pay', 'epay' => 'EPay', 'coinbase' => 'Coinbase', 'paypal' => 'PayPal', 'btcpay' => 'BTCPay', 'coinpay' => 'CoinPayments', 'payos' => 'payOS'][$t['method'] ?? ''] ?? (string)($t['method'] ?? '');
    ptAdminTg("💰 Đã nhận " . ptH(ptMoney($paid)) . "\n———————————————\nCổng thanh toán: " . ptH($gw) . "\nKênh thanh toán: " . ptH($ch) . "\nMã đơn: <code>" . ptH((string)$t['code']) . "</code>", true, true);
}

/* ---------- Mã giảm giá ---------- */
function ptCouponFind(string $code): ?array { $code = strtoupper(trim($code)); if ($code === '') return null; $s = db()->prepare('SELECT * FROM pt_coupons WHERE code = ?'); $s->execute([$code]); return $s->fetch() ?: null; }
/** Số tiền được giảm (đã kiểm điều kiện) — lỗi thì fail() với lý do */
function ptCouponDiscount(array $c, array $a, array $plan, string $period, int $price): int {
    if (!(int)$c['show_coupon']) fail('Mã giảm giá đã ngừng.');
    if (!empty($c['account_id']) && (int)$c['account_id'] !== (int)($a['id'] ?? 0)) fail('Mã giảm giá này dành riêng cho tài khoản khác.');   // 2.49: mã giữ chân
    if ($c['starts_at'] && strtotime($c['starts_at'] . ' UTC') > time()) fail('Mã giảm giá chưa tới ngày dùng.');
    if ($c['ends_at'] && strtotime($c['ends_at'] . ' UTC') < time()) fail('Mã giảm giá đã hết hạn.');
    if ((int)$c['max_uses'] > 0 && (int)$c['uses'] >= (int)$c['max_uses']) fail('Mã giảm giá đã hết lượt.');
    if ((int)$c['per_user'] > 0) { $s = db()->prepare('SELECT COUNT(*) FROM pt_coupon_uses WHERE coupon_id = ? AND account_id = ?'); $s->execute([$c['id'], $a['id']]); if ((int)$s->fetchColumn() >= (int)$c['per_user']) fail('Bạn đã dùng hết lượt của mã này.'); }
    $plans = array_filter(array_map('intval', explode(',', (string)$c['plan_ids']))); if ($plans && !in_array($plan['id'], $plans, true)) fail('Mã không áp dụng cho gói này.');
    $pers = array_filter(array_map('trim', explode(',', (string)$c['periods']))); if ($pers && !in_array($period, $pers, true)) fail('Mã không áp dụng cho chu kỳ này.');
    $d = (int)$c['percent'] > 0 ? (int)floor($price * min(100, (int)$c['percent']) / 100) : (int)$c['amount'];
    return max(0, min($price, $d));
}

/* ---------- Thẻ quà tặng / mã đổi ---------- */
function ptRedeem(array $a, string $code): string {
    $code = strtoupper(preg_replace('/[^A-Za-z0-9-]/', '', $code));
    $s = db()->prepare('SELECT * FROM pt_gifts WHERE code = ?'); $s->execute([$code]); $g = $s->fetch();
    if (!$g) fail('Mã không đúng.');
    if ($g['expires_at'] && strtotime($g['expires_at'] . ' UTC') < time()) fail('Mã đã hết hạn.');
    $u = db()->prepare('SELECT COUNT(*) FROM pt_gift_uses WHERE gift_id = ? AND account_id = ?'); $u->execute([$g['id'], $a['id']]); if ((int)$u->fetchColumn()) fail('Bạn đã dùng mã này rồi.');
    $px = ptPx($a); $active = ptActive($px) && $a['plan_id'];
    if (in_array($g['kind'], ['days', 'traffic'], true) && !$active) fail('Mã này chỉ dùng được khi bạn đang có gói — mua gói trước.');
    if ($g['kind'] === 'days' && !$px['expired_at']) fail('Gói của bạn đã là vĩnh viễn.');
    // giữ lượt trước (điều kiện uses < max_uses) để 2 người đổi cùng lúc không vượt số lượt
    $take = db()->prepare('UPDATE pt_gifts SET uses = uses + 1 WHERE id = ? AND (max_uses = 0 OR uses < max_uses)'); $take->execute([$g['id']]);
    if ($take->rowCount() !== 1) fail('Mã đã hết lượt.');
    db()->prepare('INSERT INTO pt_gift_uses (gift_id, account_id, created_at) VALUES (?,?,?)')->execute([$g['id'], $a['id'], lnow()]);
    switch ($g['kind']) {
        case 'balance': ptLedger((int)$a['id'], (int)$g['value'], 'gift', 'Mã quà tặng ' . $code); return 'Đã cộng ' . ptMoney((int)$g['value']) . ' vào ví.';
        case 'days':
            $t = new DateTimeImmutable(max($px['expired_at'], lnow()), new DateTimeZone('UTC'));
            db()->prepare('UPDATE px_users SET expired_at = ? WHERE id = ?')->execute([$t->modify('+' . (int)$g['value'] . ' day')->format('Y-m-d H:i:s'), $px['id']]);
            return 'Đã cộng ' . (int)$g['value'] . ' ngày vào gói.';
        case 'traffic':
            db()->prepare('UPDATE px_users SET transfer_enable = transfer_enable + ? WHERE id = ? AND transfer_enable > 0')->execute([(int)$g['value'] * 1073741824, $px['id']]);
            return 'Đã cộng ' . (int)$g['value'] . ' GB lưu lượng.';
        case 'plan':
            $p = ptPlan((int)$g['plan_id']); if (!$p) fail('Gói của mã này không còn.');
            try { ptBuy((int)$a['id'], $p['id'], (string)$g['period'], 'gift', null, true); }
            catch (\App\Core\ApiResponse $e) {   // không kích hoạt được → trả lại lượt
                db()->prepare('UPDATE pt_gifts SET uses = uses - 1 WHERE id = ?')->execute([$g['id']]);
                db()->prepare('DELETE FROM pt_gift_uses WHERE gift_id = ? AND account_id = ?')->execute([$g['id'], $a['id']]);
                throw $e;
            }
            return 'Đã kích hoạt ' . $p['name'] . ' (' . (['month' => '1 tháng', 'quarter' => '3 tháng', 'half_year' => '6 tháng', 'year' => '1 năm', 'two_year' => '2 năm', 'three_year' => '3 năm', 'onetime' => 'mua một lần'][$g['period']] ?? $g['period']) . ').';
    }
    fail('Mã không hợp lệ.');
}

/* ---------- Thống kê cho khách ---------- */
function ptTrafficStats(array $a): array {
    $days = []; for ($i = 29; $i >= 0; $i--) $days[gmdate('Y-m-d', time() - $i * 86400)] = ['u' => 0, 'd' => 0, 'reqs' => 0, 'reqs_udp' => 0];
    $nodes = []; $rc = function_exists('opsHasReqs') && opsHasReqs() ? ', s.reqs' : ', 0 AS reqs';   // 2.41: số request
    $rc .= function_exists('opsHasReqsUdp') && opsHasReqsUdp() ? ', s.reqs_udp' : ', 0 AS reqs_udp';   // 2.45: phần UDP
    if ($a['px_user_id']) {
        $s = db()->prepare('SELECT s.day, s.node_id, s.u, s.d' . $rc . ', n.name FROM px_stat s LEFT JOIN px_nodes n ON n.id = s.node_id WHERE s.user_id = ? AND s.day >= ?');
        $s->execute([$a['px_user_id'], array_key_first($days)]);
        foreach ($s->fetchAll() as $r) {
            $k = substr((string)$r['day'], 0, 10); if (isset($days[$k])) { $days[$k]['u'] += (int)$r['u']; $days[$k]['d'] += (int)$r['d']; $days[$k]['reqs'] += (int)$r['reqs']; $days[$k]['reqs_udp'] += (int)$r['reqs_udp']; }
            $nid = (int)$r['node_id']; $nodes[$nid] ??= ['name' => $r['name'] ?: ('#' . $nid), 'total' => 0]; $nodes[$nid]['total'] += (int)$r['u'] + (int)$r['d'];
        }
    }
    usort($nodes, fn($x, $y) => $y['total'] <=> $x['total']);
    // nhật ký kiểu Xboard (流量明细): mỗi ngày × node — tải lên / xuống thực, hệ số, tổng đã nhân hệ số (trừ vào gói)
    $logs = [];
    if ($a['px_user_id']) {
        $s = db()->prepare('SELECT s.day, s.node_id, s.u, s.d' . $rc . ', n.name, n.rate FROM px_stat s LEFT JOIN px_nodes n ON n.id = s.node_id WHERE s.user_id = ? ORDER BY s.day DESC, s.node_id LIMIT 300');
        $s->execute([$a['px_user_id']]);
        foreach ($s->fetchAll() as $r) {
            $rate = $r['rate'] !== null && (float)$r['rate'] > 0 ? (float)$r['rate'] : 1.0;
            $logs[] = ['day' => substr((string)$r['day'], 0, 10), 'node' => $r['name'] ?: ('#' . (int)$r['node_id']), 'rate' => $rate,
                'u' => (int)round((int)$r['u'] / $rate), 'd' => (int)round((int)$r['d'] / $rate), 'total' => (int)$r['u'] + (int)$r['d'], 'reqs' => (int)$r['reqs'], 'reqs_udp' => (int)$r['reqs_udp']];
        }
    }
    return ['days' => array_map(fn($k, $v) => ['day' => $k] + $v, array_keys($days), $days), 'nodes' => array_values($nodes), 'logs' => $logs];
}
function ptNodeList(array $a): array {
    $u = ptPx($a); if (!$u || !ptActive($u)) return [];
    $all = pxNodes(); $byId = array_column($all, null, 'id'); $win = max(300, 3 * pxIntervals()['pull_interval']); $out = [];
    foreach ($all as $n) {
        if (!$n['show']) continue;
        $r = pxResolve($n, $byId); if (!$r) continue;
        if ($r['group_ids'] && $u['group_id'] && !in_array((int)$u['group_id'], $r['group_ids'], true)) continue;   // gói "Mọi node" (không nhóm) thấy mọi node
        $src = $n['parent_id'] ? ($byId[$n['parent_id']] ?? $n) : $n;
        $seen = $src['last_check_at'] ? strtotime($src['last_check_at'] . ' UTC') : 0;
        $out[] = ['id' => $n['id'], 'name' => $n['name'], 'type' => $r['type'], 'tags' => $n['tags'], 'rate' => (float)$n['rate'], 'online' => $seen > time() - $win, 'users' => (int)($src['online'] ?? 0), 'country' => (string)($r['country'] ?? '')];
    }
    return $out;
}

/* ---------- Thống kê cho admin ---------- */
function ptAdminStats(): array {
    $from = gmdate('Y-m-d', time() - 29 * 86400); $days = [];
    for ($i = 29; $i >= 0; $i--) $days[gmdate('Y-m-d', time() - $i * 86400)] = ['topup' => 0, 'orders' => 0, 'sales' => 0, 'signups' => 0];
    $q = function (string $sql) use ($from) { $s = db()->prepare($sql); $s->execute([$from . ' 00:00:00']); return $s->fetchAll(); };
    foreach ($q("SELECT paid_at AS t, paid FROM pt_topups WHERE status = 'paid' AND paid_at >= ?") as $r) { $k = substr((string)$r['t'], 0, 10); if (isset($days[$k])) $days[$k]['topup'] += (int)$r['paid']; }
    foreach ($q('SELECT created_at AS t, paid FROM pt_orders WHERE created_at >= ?') as $r) { $k = substr((string)$r['t'], 0, 10); if (isset($days[$k])) { $days[$k]['orders']++; $days[$k]['sales'] += (int)$r['paid']; } }
    foreach ($q('SELECT created_at AS t FROM pt_accounts WHERE created_at >= ?') as $r) { $k = substr((string)$r['t'], 0, 10); if (isset($days[$k])) $days[$k]['signups']++; }
    $plans = $q('SELECT plan_name AS name, COUNT(*) AS n, COALESCE(SUM(paid),0) AS total FROM pt_orders WHERE created_at >= ? GROUP BY plan_name ORDER BY total DESC LIMIT 8');
    $methods = $q("SELECT method, COUNT(*) AS n, COALESCE(SUM(paid),0) AS total FROM pt_topups WHERE status = 'paid' AND paid_at >= ? GROUP BY method ORDER BY total DESC");
    return ['days' => array_map(fn($k, $v) => ['day' => $k] + $v, array_keys($days), $days),
        'plans' => array_map(fn($r) => ['name' => $r['name'], 'n' => (int)$r['n'], 'total' => (int)$r['total']], $plans),
        'methods' => array_map(fn($r) => ['method' => $r['method'], 'n' => (int)$r['n'], 'total' => (int)$r['total']], $methods)];
}

/* ---------- Cổng thanh toán thêm & quy đổi tỷ giá đa tiền tệ ---------- */
/** Tỷ giá dự phòng theo 1 USD khi máy chủ chưa nối được API tỷ giá bên ngoài */
const PT_USD_FALLBACK = [
    'USD' => 1.0, 'VND' => 25000.0, 'CNY' => 7.20, 'EUR' => 0.92, 'GBP' => 0.79,
    'JPY' => 150.0, 'KRW' => 1380.0, 'IDR' => 15800.0, 'THB' => 34.5, 'SGD' => 1.34,
];
/** Tải bảng tỷ giá toàn cầu theo 1 USD (open.er-api.com, nhớ 6 giờ, lưu bản gần nhất vào pt_fx_map_last) */
function ptUsdRatesMap(bool $forceRefresh = false): array {
    $def = PT_USD_FALLBACK;
    $def['VND'] = max(1.0, (float)ptCfg('pt_usd_rate') ?: 25000.0);
    if ($forceRefresh) {
        cache()->forget('pt_fx_all');
        foreach (array_keys(PT_DEC) as $ck) cache()->forget('pt_fx:' . $ck);
    }
    $fetch = function () use ($def): array {
        [$st, , $j] = ptHttp('https://open.er-api.com/v6/latest/USD', 'GET', null, ['Accept: application/json'], 8);
        if ($st === 200 && ($j['result'] ?? '') === 'success' && is_array($j['rates'] ?? null)) {
            $rates = ['USD' => 1.0];
            foreach (array_keys(PT_DEC) as $k) {
                if ($k === 'USD') continue;
                $v = (float)($j['rates'][$k] ?? 0);
                if ($v > 0) $rates[$k] = $v;
            }
            if (count($rates) > 1) {
                $at = gmdate('c');
                setSetting('pt_fx_map_last', json_encode(['rates' => $rates, 'at' => $at]));
                $c = ptCur();
                if ($c !== 'USD' && !empty($rates[$c])) setSetting('pt_fx_last', json_encode(['cur' => $c, 'rate' => $rates[$c], 'at' => $at]));
                return $rates + $def;
            }
        }
        $saved = json_decode((string)setting('pt_fx_map_last', ''), true);
        if (is_array($saved['rates'] ?? null) && $saved['rates']) return $saved['rates'] + $def;
        $last = json_decode((string)setting('pt_fx_last', ''), true);
        if (!empty($last['cur']) && (float)($last['rate'] ?? 0) > 0) $def[(string)$last['cur']] = (float)$last['rate'];
        return $def;
    };
    return $forceRefresh ? (function () use ($fetch) { $m = $fetch(); cache()->put('pt_fx_all', $m, 21600); return $m; })() : cache()->remember('pt_fx_all', 21600, $fetch);
}
/** Số đơn vị lớn (major unit) của tiền gốc hệ thống (ptCur) ứng với 1 đơn vị lớn của $cur */
function ptBasePerMajor(string $cur): float {
    $base = ptCur();
    $cur = strtoupper(trim($cur));
    if ($cur === '' || $cur === $base || !isset(PT_DEC[$cur])) return 1.0;
    if (ptCfg('pt_rate_auto') !== '1') {
        $usdRate = max(0.000001, (float)ptCfg('pt_usd_rate') ?: 25000.0);
        $cnyRate = max(0.000001, (float)(ptCfg('pt_cny_rate') !== '' ? ptCfg('pt_cny_rate') : ptCfg('pt_epay_rate')) ?: 3500.0);
        if ($cur === 'USD' && $base !== 'USD') return $usdRate;
        if ($cur === 'CNY' && $base !== 'CNY') return $cnyRate;
        if ($base === 'USD' && $cur === 'VND') return 1.0 / $usdRate;
        if ($base === 'CNY' && $cur === 'VND') return 1.0 / $cnyRate;
    }
    $map = ptUsdRatesMap();
    $basePerUsd = max(0.000001, (float)($map[$base] ?? 1.0));
    $curPerUsd = max(0.000001, (float)($map[$cur] ?? 1.0));
    return $basePerUsd / $curPerUsd;
}
/** Bảng hệ số quy đổi cho mọi tiền tệ hỗ trợ: { CUR => số major của ptCur() trên 1 major CUR } */
function ptFxRatesOut(): array {
    $out = [];
    foreach (array_keys(PT_DEC) as $k) $out[$k] = round(ptBasePerMajor($k), 8);
    return $out;
}
/** Đổi số tiền đơn vị nhỏ nhất (minor unit) từ $fromCur sang $toCur */
function ptConvertMinor(int $minor, string $fromCur, string $toCur): int {
    $fromCur = strtoupper(trim($fromCur)); $toCur = strtoupper(trim($toCur));
    if ($minor === 0 || $fromCur === $toCur || !isset(PT_DEC[$fromCur]) || !isset(PT_DEC[$toCur])) return $minor;
    $majorFrom = $minor / (10 ** PT_DEC[$fromCur]);
    $majorBase = $majorFrom * ptBasePerMajor($fromCur);
    $majorTo = $majorBase / max(0.00000001, ptBasePerMajor($toCur));
    return (int)round($majorTo * (10 ** PT_DEC[$toCur]));
}
/** 11.29: tỷ giá — số đơn vị tiền của cổng cho 1 USD. Tự động (open.er-api.com, nhớ 6 giờ) hoặc nhập tay (pt_usd_rate) */
function ptFxRate(): float {
    return ptCur() === 'USD' ? 1.0 : max(0.000001, ptBasePerMajor('USD'));
}
function ptUsd(int $amount): float { return round($amount / (10 ** PT_DEC[ptCur()]) / max(0.000001, ptFxRate()), 2); }
/** Tiền tệ + số tiền gửi sang cổng quốc tế: tiền gốc không phải USD/EUR/GBP/SGD thì quy đổi chuẩn xác sang USD */
function ptPayFiat(int $amount): array {
    $c = ptCur();
    if (in_array($c, ['USD', 'EUR', 'GBP', 'SGD'], true)) return [$c, round($amount / (10 ** PT_DEC[$c]), PT_DEC[$c])];
    return ['USD', ptUsd($amount)];
}
/** Tỷ giá quy đổi sang CNY cho cổng EPay (Alipay / WeChat Pay): tiền hệ thống là CNY → 1, ngược lại lấy pt_epay_rate hoặc tỷ giá CNY tự động */
function ptEpayRate(): float {
    if (ptCur() === 'CNY') return 1.0;
    $r = (float)ptCfg('pt_epay_rate');
    return $r > 0 ? $r : max(0.000001, ptBasePerMajor('CNY'));
}
/** payOS: chữ ký của object (webhook, phản hồi) — y như CryptoProvider::createSignatureFromObj của SDK chính thức */
function ptPayosSign(array $d): string {
    ksort($d); $pairs = [];
    foreach ($d as $k => $v) {
        if (is_array($v)) $v = array_is_list($v) ? json_encode(array_map(function ($x) { if (is_array($x)) ksort($x); return $x; }, $v), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '[object Object]';
        elseif ($v === null || $v === 'undefined' || $v === 'null') $v = '';
        elseif (is_bool($v)) $v = $v ? 'true' : 'false';
        $pairs[] = $k . '=' . $v;
    }
    return hash_hmac('sha256', implode('&', $pairs), ptCfg('pt_payos_checksum'));
}
/** Hỏi payOS trạng thái 1 link (phòng webhook chưa tới) */
function ptPayosPaid(string $order): bool {
    [$st, , $j] = ptHttp('https://api-merchant.payos.vn/v2/payment-requests/' . rawurlencode($order), 'GET', null, ['x-client-id: ' . ptCfg('pt_payos_client'), 'x-api-key: ' . ptCfg('pt_payos_key')], 8);
    return $st === 200 && (string)($j['code'] ?? '') === '00' && ($j['data']['status'] ?? '') === 'PAID';
}
function ptBtcpayBase(): string { return rtrim(ptCfg('pt_btcpay_url'), '/') . '/'; }
/** EPay (易支付): ký MD5 các tham số đã sắp xếp + khoá */
function ptEpaySign(array $p): string {
    unset($p['sign'], $p['sign_type']); $p = array_filter($p, fn($v) => $v !== '' && $v !== null); ksort($p);
    return md5(urldecode(http_build_query($p)) . ptCfg('pt_epay_key'));
}
function ptEpayUrl(array $t, string $type): string {
    $money = number_format(round((int)$t['amount'] / (10 ** PT_DEC[ptCur()]) / max(0.000001, ptEpayRate()), 2), 2, '.', '');
    $p = ['pid' => ptCfg('pt_epay_pid'), 'type' => $type, 'out_trade_no' => $t['code'], 'notify_url' => ptHookUrl('epay'), 'return_url' => ptUrl('wallet?paid=' . $t['code']), 'name' => 'Topup ' . $t['code'], 'money' => $money];
    $p['sign'] = ptEpaySign($p); $p['sign_type'] = 'MD5';
    return rtrim(ptCfg('pt_epay_url'), '/') . '/submit.php?' . http_build_query($p);
}
function ptPaypalToken(): string {
    $base = ptCfg('pt_pp_mode') === 'sandbox' ? 'https://api-m.sandbox.paypal.com' : 'https://api-m.paypal.com';
    [$c, $raw, $j] = ptHttp($base . '/v1/oauth2/token', 'POST', 'grant_type=client_credentials', ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'], 15, ptCfg('pt_pp_id') . ':' . ptCfg('pt_pp_secret'));
    if ($c !== 200 || empty($j['access_token'])) { error_log('[vpn] paypal token ' . $c . ' ' . mb_substr($raw, 0, 200)); fail('Không kết nối được PayPal.', 502); }
    return (string)$j['access_token'];
}
/** 11.41 · Tên hàng hiện ở trang thanh toán của cổng (PayPal…): "Gói Pro — 1 tháng" khi nạp để mua gói, không thì "Nạp ví <tên web>" */
function ptPayItemName(array $t): array {
    $per = ['month' => '1 tháng', 'quarter' => '3 tháng', 'half_year' => '6 tháng', 'year' => '1 năm', 'two_year' => '2 năm', 'three_year' => '3 năm', 'onetime' => 'mua một lần', 'reset' => 'mua lại lưu lượng', 'addon' => 'thêm dung lượng'];
    $then = $t['then_buy'] ? json_decode((string)$t['then_buy'], true) : null;
    if (is_array($then) && !empty($then['plan_id']) && ($p = ptPlan((int)$then['plan_id']))) {
        $name = $p['name'] . ' — ' . ($per[(string)($then['period'] ?? '')] ?? (string)($then['period'] ?? ''));
        return [$name, ptTitle() . ' · ' . $name . ' · mã ' . $t['code']];
    }
    return ['Nạp ví ' . ptTitle(), 'Nạp tiền vào ví ' . ptTitle() . ' · mã ' . $t['code']];
}
function ptPaypalBase(): string { return ptCfg('pt_pp_mode') === 'sandbox' ? 'https://api-m.sandbox.paypal.com' : 'https://api-m.paypal.com'; }
/** Tạo phiên thanh toán cho các cổng mới; trả [pay_url, ext_id] */
function ptGatewayCreate(string $method, array $t, string $sub): array {
    switch ($method) {
        case 'epay':
            $types = array_values(array_filter(array_map('trim', explode(',', ptCfg('pt_epay_types'))))) ?: ['alipay'];
            return [ptEpayUrl($t, in_array($sub, $types, true) ? $sub : $types[0]), null];
        case 'coinbase':
            [$cbCur, $cbVal] = ptPayFiat((int)$t['amount']);
            [$st, $raw, $j] = ptHttp('https://api.commerce.coinbase.com/charges', 'POST', json_encode(['name' => 'Topup ' . ptTitle(), 'description' => $t['code'], 'pricing_type' => 'fixed_price',
                'local_price' => ['amount' => number_format($cbVal, PT_DEC[$cbCur] ?? 2, '.', ''), 'currency' => $cbCur], 'metadata' => ['code' => $t['code']],
                'redirect_url' => ptUrl('wallet?paid=' . $t['code']), 'cancel_url' => ptUrl('wallet')]), ['Content-Type: application/json', 'X-CC-Api-Key: ' . ptCfg('pt_cb_key'), 'X-CC-Version: 2018-03-22'], 15);
            if ($st >= 300 || empty($j['data']['hosted_url'])) { error_log('[vpn] coinbase ' . $st . ' ' . mb_substr($raw, 0, 300)); fail('Không tạo được hoá đơn Coinbase (' . ($j['error']['message'] ?? $st) . ').', 502); }
            return [(string)$j['data']['hosted_url'], (string)($j['data']['code'] ?? '')];
        case 'paypal':
            $tok = ptPaypalToken(); $cur = in_array(ptCur(), ['USD', 'EUR', 'GBP', 'JPY', 'SGD', 'THB'], true) ? ptCur() : 'USD';
            $val = $cur === 'USD' && ptCur() !== 'USD' ? ptUsd((int)$t['amount']) : round((int)$t['amount'] / (10 ** PT_DEC[$cur]), PT_DEC[$cur]);
            // 11.41: hiện tên sản phẩm trên trang PayPal (items + item_total) và tên cửa hàng (brand_name) thay cho tên chủ tài khoản PayPal
            $money = number_format((float)$val, PT_DEC[$cur], '.', '');
            [$item, $desc] = ptPayItemName($t);
            [$st, $raw, $j] = ptHttp(ptPaypalBase() . '/v2/checkout/orders', 'POST', json_encode(['intent' => 'CAPTURE',
                'purchase_units' => [['reference_id' => $t['code'], 'custom_id' => $t['code'], 'invoice_id' => $t['code'], 'description' => mb_substr($desc, 0, 127),
                    'amount' => ['currency_code' => $cur, 'value' => $money, 'breakdown' => ['item_total' => ['currency_code' => $cur, 'value' => $money]]],
                    'items' => [['name' => mb_substr($item, 0, 127), 'description' => mb_substr($desc, 0, 127), 'sku' => $t['code'], 'quantity' => '1', 'category' => 'DIGITAL_GOODS', 'unit_amount' => ['currency_code' => $cur, 'value' => $money]]]]],
                'application_context' => ['brand_name' => mb_substr(ptTitle(), 0, 127), 'return_url' => preg_replace('#/hook/\w+$#', '/paypal/return', ptHookUrl('x')), 'cancel_url' => ptUrl('wallet'), 'user_action' => 'PAY_NOW', 'shipping_preference' => 'NO_SHIPPING']]),
                ['Content-Type: application/json', 'Authorization: Bearer ' . $tok], 15);
            $link = ''; foreach ((array)($j['links'] ?? []) as $l) if (($l['rel'] ?? '') === 'approve') $link = (string)$l['href'];
            if ($st >= 300 || $link === '') { error_log('[vpn] paypal order ' . $st . ' ' . mb_substr($raw, 0, 300)); fail('Không tạo được đơn PayPal.', 502); }
            return [$link, (string)$j['id']];
        case 'btcpay':   // 11.28: BTCPay Server (Greenfield API) — như plugin Btcpay của Xboard
            [$cur, $val] = ptPayFiat((int)$t['amount']);
            [$st, $raw, $j] = ptHttp(ptBtcpayBase() . 'api/v1/stores/' . rawurlencode(ptCfg('pt_btcpay_store')) . '/invoices', 'POST', json_encode(['amount' => number_format($val, 2, '.', ''), 'currency' => $cur,
                'metadata' => ['orderId' => $t['code']], 'checkout' => ['redirectURL' => ptUrl('wallet?paid=' . $t['code'])]]), ['Content-Type: application/json', 'Authorization: token ' . ptCfg('pt_btcpay_key')], 15);
            if ($st >= 300 || empty($j['checkoutLink'])) { error_log('[vpn] btcpay ' . $st . ' ' . mb_substr((string)$raw, 0, 300)); fail('Không tạo được hoá đơn BTCPay (' . ($j['message'] ?? $st) . ').', 502); }
            return [(string)$j['checkoutLink'], (string)($j['id'] ?? '')];
        case 'payos':   // 11.34: payOS — tạo link thanh toán (QR riêng từng đơn), xác nhận qua webhook
            $order = (int)(floor(microtime(true) * 1000) % 9000000000000) + random_int(0, 999);   // số nguyên duy nhất (payOS yêu cầu orderCode là số)
            $p = ['orderCode' => $order, 'amount' => (int)round((int)$t['amount'] / (10 ** PT_DEC[ptCur()])), 'description' => $t['code'],
                'returnUrl' => ptUrl('wallet?paid=' . $t['code']), 'cancelUrl' => ptUrl('wallet')];
            $p['signature'] = hash_hmac('sha256', "amount={$p['amount']}&cancelUrl={$p['cancelUrl']}&description={$p['description']}&orderCode={$p['orderCode']}&returnUrl={$p['returnUrl']}", ptCfg('pt_payos_checksum'));
            $p['expiredAt'] = ($om = (int)ptCfg('pt_order_timeout')) > 0 ? time() + $om * 60 : time() + 2 * 86400; $p['items'] = [['name' => 'Nap vi ' . $t['code'], 'quantity' => 1, 'price' => $p['amount']]];
            [$st, $raw, $j] = ptHttp('https://api-merchant.payos.vn/v2/payment-requests', 'POST', json_encode($p, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                ['Content-Type: application/json', 'x-client-id: ' . ptCfg('pt_payos_client'), 'x-api-key: ' . ptCfg('pt_payos_key')], 15);
            if ($st >= 300 || (string)($j['code'] ?? '') !== '00' || empty($j['data']['checkoutUrl'])) { error_log('[vpn] payos ' . $st . ' ' . mb_substr((string)$raw, 0, 300)); fail('Không tạo được link payOS (' . ($j['desc'] ?? $st) . ').', 502); }
            return [(string)$j['data']['checkoutUrl'], (string)$order];
        case 'zalopay':   // ZaloPay v2: tạo đơn → order_url; mac = HMAC-SHA256(key1, app_id|app_trans_id|app_user|amount|app_time|embed_data|item)
            $amt = (int)round((int)$t['amount'] / (10 ** PT_DEC[ptCur()]));
            $appid = ptCfg('pt_zalopay_appid'); $key1 = ptCfg('pt_zalopay_key1');
            $base = ptCfg('pt_zalopay_env') === 'sandbox' ? 'https://sb-openapi.zalopay.vn/v2/create' : 'https://openapi.zalopay.vn/v2/create';
            $appTime = (int)round(microtime(true) * 1000);
            $appTransId = gmdate('ymd', time() + 7 * 3600) . '_' . $t['code'];   // yymmdd_<mã> (giờ VN), duy nhất trong ngày
            $embed = json_encode(['redirecturl' => ptUrl('wallet?paid=' . $t['code'])], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $item = '[]';
            $p = ['app_id' => (int)$appid, 'app_trans_id' => $appTransId, 'app_user' => $t['code'], 'app_time' => $appTime, 'amount' => $amt,
                'item' => $item, 'embed_data' => $embed, 'bank_code' => '', 'description' => 'Nap vi ' . ptTitle() . ' ' . $t['code'], 'callback_url' => ptHookUrl('zalopay')];
            $p['mac'] = hash_hmac('sha256', $appid . '|' . $appTransId . '|' . $t['code'] . '|' . $amt . '|' . $appTime . '|' . $embed . '|' . $item, $key1);
            [$st, $raw, $j] = ptHttp($base, 'POST', http_build_query($p), ['Content-Type: application/x-www-form-urlencoded'], 15);
            if ($st >= 300 || (int)($j['return_code'] ?? 0) !== 1 || empty($j['order_url'])) { error_log('[vpn] zalopay ' . $st . ' ' . mb_substr((string)$raw, 0, 300)); fail('Không tạo được đơn ZaloPay (' . ($j['sub_return_message'] ?? $j['return_message'] ?? $st) . ').', 502); }
            return [(string)$j['order_url'], $appTransId];
        case 'momo':   // MoMo captureWallet: tạo đơn → payUrl; chữ ký HMAC-SHA256(secretKey) chuỗi khoá a→z
            $amt = (int)round((int)$t['amount'] / (10 ** PT_DEC[ptCur()]));
            $partner = ptCfg('pt_momo_partner'); $akey = ptCfg('pt_momo_accesskey'); $skey = ptCfg('pt_momo_secretkey');
            $base = ptCfg('pt_momo_env') === 'sandbox' ? 'https://test-payment.momo.vn/v2/gateway/api/create' : 'https://payment.momo.vn/v2/gateway/api/create';
            $orderId = $t['code']; $requestId = $t['code'] . '-' . (int)round(microtime(true) * 1000);
            $orderInfo = 'Nap vi ' . ptTitle() . ' ' . $t['code']; $redirect = ptUrl('wallet?paid=' . $t['code']); $ipn = ptHookUrl('momo'); $extra = ''; $reqType = 'captureWallet';
            $sig = hash_hmac('sha256', 'accessKey=' . $akey . '&amount=' . $amt . '&extraData=' . $extra . '&ipnUrl=' . $ipn . '&orderId=' . $orderId . '&orderInfo=' . $orderInfo . '&partnerCode=' . $partner . '&redirectUrl=' . $redirect . '&requestId=' . $requestId . '&requestType=' . $reqType, $skey);
            $p = ['partnerCode' => $partner, 'requestId' => $requestId, 'amount' => $amt, 'orderId' => $orderId, 'orderInfo' => $orderInfo, 'redirectUrl' => $redirect,
                'ipnUrl' => $ipn, 'requestType' => $reqType, 'extraData' => $extra, 'lang' => 'vi', 'signature' => $sig];
            [$st, $raw, $j] = ptHttp($base, 'POST', json_encode($p, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ['Content-Type: application/json'], 15);
            if ($st >= 300 || (int)($j['resultCode'] ?? -1) !== 0 || empty($j['payUrl'])) { error_log('[vpn] momo ' . $st . ' ' . mb_substr((string)$raw, 0, 300)); fail('Không tạo được đơn MoMo (' . ($j['message'] ?? $st) . ').', 502); }
            return [(string)$j['payUrl'], $orderId];
        case 'nganluong':   // Ngân Lượng v3.1: SetExpressCheckout → checkout_url (XML); xác minh qua GetTransactionDetail khi khách quay về
            $amt = (int)round((int)$t['amount'] / (10 ** PT_DEC[ptCur()]));
            $acc = ptAcc((int)$t['account_id']) ?: []; $email = (string)($acc['email'] ?? '');
            $p = ['merchant_id' => ptCfg('pt_nl_merchant'), 'merchant_password' => md5(ptCfg('pt_nl_pass')), 'version' => '3.1', 'function' => 'SetExpressCheckout',
                'receiver_email' => ptCfg('pt_nl_email'), 'cur_code' => 'vnd', 'lang_code' => 'vi', 'order_code' => $t['code'], 'total_amount' => $amt,
                'order_description' => 'Nap vi ' . ptTitle() . ' ' . $t['code'], 'return_url' => rtrim(vpnSafeOrigin(ptHost()), '/') . '/api/pt/nganluong/return', 'cancel_url' => ptUrl('wallet'),
                'buyer_email' => $email !== '' ? $email : ('no-reply@' . ptHost()), 'buyer_fullname' => $email !== '' ? explode('@', $email)[0] : 'Khach hang', 'buyer_mobile' => '0900000000'];
            [$st, $raw] = ptHttp(ptNlBase(), 'POST', http_build_query($p), ['Content-Type: application/x-www-form-urlencoded'], 20);
            $xml = @simplexml_load_string((string)$raw);
            if ($st >= 300 || !$xml || (string)$xml->error_code !== '00' || (string)$xml->checkout_url === '') { error_log('[vpn] nganluong ' . $st . ' ' . mb_substr((string)$raw, 0, 300)); fail('Không tạo được đơn Ngân Lượng (' . ($xml ? (string)$xml->error_code : $st) . ').', 502); }
            return [(string)$xml->checkout_url, (string)$xml->token];
        case 'jangopay':   // 2.7.0
            return ptJpCreate($t);
        case 'coinpay':   // 11.28: CoinPayments (_pay_simple) — chuyển khách sang trang của CoinPayments, xác nhận qua IPN
            [$cur, $val] = ptPayFiat((int)$t['amount']);
            return ['https://www.coinpayments.net/index.php?' . http_build_query(['cmd' => '_pay_simple', 'reset' => 1, 'merchant' => ptCfg('pt_cp_merchant'), 'item_name' => 'Topup ' . $t['code'],
                'item_number' => $t['code'], 'want_shipping' => 0, 'currency' => $cur, 'amountf' => number_format($val, 2, '.', ''), 'success_url' => ptUrl('wallet?paid=' . $t['code']),
                'cancel_url' => ptUrl('wallet'), 'ipn_url' => ptHookUrl('coinpay')]), null];
    }
    fail('Phương thức không hỗ trợ.');
}
/** Endpoint API Ngân Lượng theo môi trường (sandbox hay thật) */
function ptNlBase(): string {
    return ptCfg('pt_nl_env') === 'sandbox'
        ? 'https://sandbox.nganluong.vn:8088/nl35/checkout.api.nganluong.post.php'
        : 'https://www.nganluong.vn/checkout.api.nganluong.post.php';
}
/** Ngân Lượng trả khách về: hỏi lại GetTransactionDetail (không tin dữ liệu URL), đủ tiền + đúng mã thì cộng ví */
function ptNganluongReturn(): never {
    $token = preg_replace('/[^A-Za-z0-9]/', '', (string)($_GET['token'] ?? $_POST['token'] ?? ''));
    $go = fn(string $h) => throw new \App\Core\ApiResponse(new \Illuminate\Http\RedirectResponse(ptUrl($h)));
    if ($token === '') $go('wallet');
    $s = db()->prepare("SELECT * FROM pt_topups WHERE ext_id = ? AND method = 'nganluong'"); $s->execute([$token]); $t = $s->fetch();
    if (!$t) $go('wallet');
    if ($t['status'] === 'pending') {
        $p = ['merchant_id' => ptCfg('pt_nl_merchant'), 'merchant_password' => md5(ptCfg('pt_nl_pass')), 'version' => '3.1', 'function' => 'GetTransactionDetail', 'token' => $token];
        [$st, $raw] = ptHttp(ptNlBase(), 'POST', http_build_query($p), ['Content-Type: application/x-www-form-urlencoded'], 20);
        $xml = @simplexml_load_string((string)$raw);
        if ($xml && (string)$xml->error_code === '00' && (string)$xml->transaction_status === '00'
            && (string)$xml->order_code === $t['code'] && (int)$xml->total_amount >= (int)round((int)$t['amount'] / (10 ** PT_DEC[ptCur()]))) {
            try { db()->prepare('INSERT INTO pt_paylog (gw, ext_id, code, amount, topup_id, created_at) VALUES (?,?,?,?,?,?)')->execute(['nganluong', mb_substr((string)($xml->transaction_id ?? $token), 0, 160), $t['code'], (int)$t['amount'], $t['id'], lnow()]); ptTopupPaid($t, (int)$t['amount'], 'nganluong'); }
            catch (PDOException $e) {}
        } else error_log('[vpn] nganluong verify ' . $st . ' ' . mb_substr((string)$raw, 0, 300));
    }
    $go('wallet?paid=' . $t['code']);
}
/** PayPal trả khách về: chụp (capture) đơn, kiểm tra mã nạp rồi cộng tiền, chuyển về ví */
function ptPaypalReturn(): never {
    $id = preg_replace('/[^A-Z0-9]/', '', strtoupper((string)($_GET['token'] ?? '')));
    $s = db()->prepare("SELECT * FROM pt_topups WHERE ext_id = ? AND method = 'paypal'"); $s->execute([$id]); $t = $s->fetch();
    $go = fn(string $h) => throw new \App\Core\ApiResponse(new \Illuminate\Http\RedirectResponse(ptUrl($h)));
    if (!$t || $id === '') $go('wallet');
    if ($t['status'] === 'pending') {
        [$st, $raw, $j] = ptHttp(ptPaypalBase() . '/v2/checkout/orders/' . $id . '/capture', 'POST', '{}', ['Content-Type: application/json', 'Authorization: Bearer ' . ptPaypalToken()], 20);
        $pu = $j['purchase_units'][0] ?? []; $cap = $pu['payments']['captures'][0] ?? [];
        if (($j['status'] ?? '') === 'COMPLETED' && ($cap['status'] ?? '') === 'COMPLETED' && (($pu['reference_id'] ?? $cap['custom_id'] ?? '') === $t['code'] || ($cap['custom_id'] ?? '') === $t['code'])) {
            try { db()->prepare('INSERT INTO pt_paylog (gw, ext_id, code, amount, topup_id, created_at) VALUES (?,?,?,?,?,?)')->execute(['paypal', (string)($cap['id'] ?? $id), $t['code'], (int)$t['amount'], $t['id'], lnow()]); ptTopupPaid($t, (int)$t['amount'], 'paypal'); } catch (PDOException $e) {}
        } else error_log('[vpn] paypal capture ' . $st . ' ' . mb_substr($raw, 0, 300));
    }
    $go('wallet?paid=' . $t['code']);
}

/* ---------- Hoa hồng: chờ N ngày rồi mới cộng ---------- */
function ptCommRelease(): array {
    $done = [];
    $rows = db()->prepare("SELECT c.*, a.comm_check FROM pt_comm_log c LEFT JOIN pt_accounts a ON a.id = c.account_id WHERE c.status = 'pending' AND c.available_at <= ?"); $rows->execute([lnow()]);
    foreach ($rows->fetchAll() as $r) {
        if (ptCommManual(['comm_check' => $r['comm_check'] ?? 0])) continue;   // chờ admin duyệt (Rút tiền & đối soát → Hoa hồng)
        $u = db()->prepare("UPDATE pt_comm_log SET status = 'done' WHERE id = ? AND status = 'pending'"); $u->execute([$r['id']]);
        if ($u->rowCount() !== 1) continue;
        db()->prepare('UPDATE pt_accounts SET commission = commission + ? WHERE id = ?')->execute([$r['amount'], $r['account_id']]);
        $a = ptAcc((int)$r['account_id']); if ($a) ptNotify($a, 'order', 'Hoa hồng ' . ptMoney((int)$r['amount']) . ' đã sẵn sàng', 'Bạn có thể chuyển vào ví hoặc rút.', false, true);
        $done[] = 'pt_comm:' . $r['id'];
    }
    return $done;
}
/** Hoa hồng của người mời này phải chờ admin duyệt? (như commission_auto_check của Xboard) */
function ptCommManual(array $inviter): bool {
    $c = (int)($inviter['comm_check'] ?? 0);
    return $c === 2 || ($c === 0 && ptCfg('pt_comm_manual') === '1');
}
/** Admin duyệt (cộng vào hoa hồng ngay, không chờ hết thời gian) hoặc từ chối một khoản hoa hồng đang chờ */
function ptCommReview(int $id, bool $approve, string $actor, string $note = ''): bool {
    $r = db()->prepare("SELECT * FROM pt_comm_log WHERE id = ? AND status = 'pending'"); $r->execute([$id]); $c = $r->fetch(); if (!$c) return false;
    $u = db()->prepare("UPDATE pt_comm_log SET status = ?, reviewed_by = ?, reviewed_at = ?, note = ? WHERE id = ? AND status = 'pending'");
    $u->execute([$approve ? 'done' : 'cancelled', mb_substr($actor, 0, 120), lnow(), $note !== '' ? mb_substr($note, 0, 200) : null, $id]);
    if ($u->rowCount() !== 1) return false;
    $a = ptAcc((int)$c['account_id']);
    if ($approve) {
        db()->prepare('UPDATE pt_accounts SET commission = commission + ? WHERE id = ?')->execute([$c['amount'], $c['account_id']]);
        if ($a) ptNotify($a, 'order', 'Hoa hồng ' . ptMoney((int)$c['amount']) . ' đã được duyệt', 'Bạn có thể chuyển vào ví hoặc rút.', false, true);
    } elseif ($a) ptNotify($a, 'order', 'Một khoản hoa hồng không được duyệt', ptMoney((int)$c['amount']) . ($note !== '' ? ' — ' . $note : ''), false, false);
    return true;
}
function ptCommCancel(int $fromId): void { db()->prepare("UPDATE pt_comm_log SET status = 'cancelled' WHERE from_id = ? AND status = 'pending'")->execute([$fromId]); }

/* ---------- Nhân viên hỗ trợ (khách có role = staff) ---------- */
function ptStaff(): array { $a = ptRequire(); if (!in_array($a['role'] ?? 'user', ['staff', 'admin'], true)) fail('Chỉ nhân viên hỗ trợ mới dùng được.', 403); return $a; }
/* ---------- 11.20 · Admin cổng khách: khách có role = admin quản trị được Cổng khách + Proxy / Node (không vào được phần Levals) ---------- */
function ptAdminActor(): ?string {
    try { $a = ptMe(); } catch (\Throwable $e) { return null; }
    if (!$a || ($a['role'] ?? 'user') !== 'admin') return null;
    if (!empty($a['_sid'])) {
        try {
            $st = db()->prepare('SELECT last_seen FROM pt_sessions WHERE id = ? AND revoked_at IS NULL');
            $st->execute([(int)$a['_sid']]);
            $ls = (string)$st->fetchColumn();
            if ($ls !== '' && strtotime($ls . ' UTC') < time() - 86400) {
                db()->prepare('UPDATE pt_sessions SET revoked_at = ? WHERE id = ?')->execute([lnow(), (int)$a['_sid']]);
                unset($_SESSION['pt']);
                return null;
            }
        } catch (\Throwable $e) {}
    }
    if (!empty($GLOBALS['__appr_actor'])) return $GLOBALS['ADMIN_ACTOR'] = (string)$GLOBALS['__appr_actor'];   // 2.39: chạy lại thao tác đã duyệt
    return $GLOBALS['ADMIN_ACTOR'] = (!empty($a['_token_name']) ? 'token:' . $a['_token_name'] . ' · ' : 'khách:') . $a['email'];
}
/** Phiên Laravel hiện tại là admin cổng khách? (dùng ở routes/web.php để trả trang quản trị) */
function ptAdminSession($request): bool {
    try {
        $p = $request->session()->get('pt'); if (!is_array($p) || empty($p['id']) || empty($p['sid'])) return false;
        $s = db()->prepare("SELECT s.last_seen FROM pt_sessions s JOIN pt_accounts a ON a.id = s.account_id WHERE s.sid_hash = ? AND s.account_id = ? AND s.revoked_at IS NULL AND a.status = 'active' AND a.role = 'admin'");
        $s->execute([hash('sha256', (string)$p['sid']), (int)$p['id']]);
        $ls = $s->fetchColumn();
        if ($ls === false) return false;
        if (is_string($ls) && $ls !== '' && strtotime($ls . ' UTC') < time() - 86400) return false;
        return true;
    } catch (\Throwable $e) { return false; }
}
function ptOwner(): bool { return vpnOwner(); }   // levals-vpn: chủ trang = admin trong vpn_owners
function ptStaffRoute(string $action): void {
    $me = ptStaff();
    switch ($action) {
    case 'pt_staff_tickets':
        session_write_close_compat();
        $st = (string)($_GET['status'] ?? 'open');
        $w = in_array($st, ['open', 'answered', 'closed'], true) ? 'WHERE t.status = ' . db()->quote($st) : '';
        out(['tickets' => array_map('ptTicketOut', db()->query("SELECT t.*, a.email FROM pt_tickets t LEFT JOIN pt_accounts a ON a.id = t.account_id $w ORDER BY t.updated_at DESC LIMIT 200")->fetchAll())]);
    case 'pt_staff_ticket':
        session_write_close_compat();
        $s = db()->prepare('SELECT t.*, a.email FROM pt_tickets t LEFT JOIN pt_accounts a ON a.id = t.account_id WHERE t.id = ?'); $s->execute([(int)($_GET['id'] ?? 0)]); $t = $s->fetch();
        if (!$t) fail('Không có ticket này.', 404);
        $acc = ptAcc((int)$t['account_id']);
        out(['ticket' => ptTicketOut($t, true) + insTicketDraftOut($t), 'customer' => $acc ? ptStaffCustomer($acc) : null, 'ai' => ptAiOn()]);
    case 'pt_staff_reply':
        requirePost();
        $s = db()->prepare('SELECT * FROM pt_tickets WHERE id = ?'); $s->execute([int_in('id')]); $t = $s->fetch(); if (!$t) fail('Không có ticket này.', 404);
        ptTicketAnswer($t, 'staff:' . $me['email'], trim(mb_substr((string)(input()['body'] ?? ''), 0, 5000)), !empty(input()['close']));
        out(['ok' => true]);
    case 'pt_staff_ai_reply':   // 2.6.0: gợi ý trả lời bằng AI (portal_ai.php)
        ptAiAction($action);
    case 'pt_staff_accounts':
        session_write_close_compat();
        $q = trim((string)($_GET['q'] ?? '')); if (mb_strlen($q) < 3) out(['accounts' => []]);
        $s = db()->prepare('SELECT * FROM pt_accounts WHERE email LIKE ? ORDER BY id DESC LIMIT 20'); $s->execute(['%' . $q . '%']);
        out(['accounts' => array_map('ptStaffCustomer', $s->fetchAll())]);
    }
    fail('Không có thao tác này.', 404);
}
function ptStaffCustomer(array $a): array {
    $st = ptState($a);
    return ['id' => (int)$a['id'], 'email' => $a['email'], 'status' => $a['status'], 'balance' => (int)$a['balance'], 'plan' => $st['plan']['name'] ?? null, 'expired_at' => $st['expired_at'] ?? null,
        'used' => ($st['u'] ?? 0) + ($st['d'] ?? 0), 'transfer' => $st['transfer'] ?? 0, 'created_at' => iso($a['created_at'])];
}
/** Trả lời ticket (admin / nhân viên / Telegram) + báo khách */
function ptTicketAnswer(array $t, string $who, string $body, bool $close): void {
    if ($body !== '' && function_exists('insCol') && insCol('pt_tickets', 'ai_draft')) db()->prepare('UPDATE pt_tickets SET ai_draft = NULL, ai_draft_at = NULL WHERE id = ?')->execute([$t['id']]);   // 2.51
    if ($body !== '') {
        db()->prepare('INSERT INTO pt_ticket_msgs (ticket_id, admin, body, created_at) VALUES (?,?,?,?)')->execute([$t['id'], $who, $body, lnow()]);
        $a = ptAcc((int)$t['account_id']); if ($a) ptNotify($a, 'ticket', 'Hỗ trợ đã trả lời: ' . $t['subject'], mb_substr($body, 0, 500));
    }
    db()->prepare('UPDATE pt_tickets SET status = ?, last_from = ?, updated_at = ? WHERE id = ?')->execute([$close ? 'closed' : ($body !== '' ? 'answered' : $t['status']), $body !== '' ? 'admin' : $t['last_from'], lnow(), $t['id']]);
}

/* ---------- Telegram: lệnh của quản trị viên ---------- */
function ptTgAdminCmd(string $chat, string $text, array $msg): ?string {
    if (!ptTgIsAdmin($chat)) return null;
    if (preg_match('#^/reply\s+(\d+)\s+(.+)$#sD', $text, $m) || preg_match('#^/close\s+(\d+)(?:\s+(.+))?$#sD', $text, $m)) {
        $s = db()->prepare('SELECT * FROM pt_tickets WHERE id = ?'); $s->execute([(int)$m[1]]); $t = $s->fetch();
        if (!$t) return 'Không có ticket #' . $m[1];
        ptTicketAnswer($t, 'telegram', trim((string)($m[2] ?? '')), str_starts_with($text, '/close'));
        return (str_starts_with($text, '/close') ? 'Đã đóng' : 'Đã trả lời') . " ticket #{$t['id']}.";
    }
    if ($text === '/stats') {
        $one = fn(string $sql, array $a = []) => (function () use ($sql, $a) { $s = db()->prepare($sql); $s->execute($a); return (int)$s->fetchColumn(); })();
        $d0 = gmdate('Y-m-d 00:00:00');
        return 'Hôm nay: ' . $one('SELECT COUNT(*) FROM pt_accounts WHERE created_at >= ?', [$d0]) . ' khách mới, ' . ptMoney($one("SELECT COALESCE(SUM(paid),0) FROM pt_topups WHERE status='paid' AND paid_at >= ?", [$d0])) . ' tiền nạp, '
            . $one('SELECT COUNT(*) FROM pt_orders WHERE created_at >= ?', [$d0]) . " đơn.\nTicket chờ: " . $one("SELECT COUNT(*) FROM pt_tickets WHERE status='open'") . ' · Nạp chờ duyệt: ' . $one("SELECT COUNT(*) FROM pt_topups WHERE status='pending' AND method='manual'")
            . ' · Rút chờ: ' . $one("SELECT COUNT(*) FROM pt_withdrawals WHERE status='pending'");
    }
    if ($text === '/admin') return "Lệnh quản trị:\n/stats — số liệu hôm nay\n/reply ID nội dung — trả lời ticket (hoặc trả lời thẳng vào tin báo ticket)\n/close ID — đóng ticket";
    return null;
}
