<?php

use App\Http\Controllers\ApiController;
use App\Http\Controllers\RestController;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
 * Levals VPN — REST API /api/v1 (app/Core/rest_routes.php), API node Xboard-Node, link đăng ký /s/{token},
 * cổng khách hàng (resources/spa/portal.html) và trang quản trị (resources/spa/admin.html, đường dẫn tuỳ chỉnh).
 * CSRF: app tự kiểm tra header X-CSRF-Token + Sec-Fetch-Site/Origin cho mọi yêu cầu ghi.
 */
// 2.2.1: kiểm tra sống cho autodeploy / install (chỉ máy chủ tự gọi 127.0.0.1; ngoài vào → trang 404 như mọi đường dẫn lạ)
Route::get('/up', fn(Request $r) => in_array($r->ip(), ['127.0.0.1', '::1'], true) && !$r->headers->has('CF-Connecting-IP')
    ? response('ok', 200, ['Content-Type' => 'text/plain', 'Cache-Control' => 'no-store']) : abort(404));
// 11.9: API cho Xboard-Node (node proxy gọi về như gọi panel Xboard) + link đăng ký /s/{token} — phải đứng trước /api/v1/{path}
$pxNode = fn(Request $r, string $what) => app(ApiController::class)->op($r, 'px_node', ['__px' => $what]);
Route::match(['GET', 'POST'], '/api/v1/server/UniProxy/{what}', $pxNode)->where('what', '[a-z]+')->withoutMiddleware(ValidateCsrfToken::class);
Route::match(['GET', 'POST'], '/api/v2/server/UniProxy/{what}', $pxNode)->where('what', '[a-z]+')->withoutMiddleware(ValidateCsrfToken::class);
// 2.54: cài node 1 lệnh — install.sh --enroll gọi về (link dùng một lần, không cần đăng nhập)
Route::post('/api/v1/node/enroll/{token}', fn(Request $r, string $token) => app(ApiController::class)->op($r, 'px_enroll', ['token' => $token]))->where('token', '[a-f0-9]{48}')->withoutMiddleware(ValidateCsrfToken::class);
Route::match(['GET', 'POST'], '/api/v2/server/machine/{what}', fn(Request $r, string $what) => app(ApiController::class)->op($r, 'px_node', ['__px' => 'machine_' . $what]))->where('what', '[a-z]+')->withoutMiddleware(ValidateCsrfToken::class);   // 11.13
Route::match(['GET', 'POST'], '/api/v2/server/{what}', $pxNode)->where('what', '[a-z]+')->withoutMiddleware(ValidateCsrfToken::class);
// 11.12: webhook thanh toán (SePay / Casso / Stripe / NOWPayments) + bot Telegram của cổng khách — tự xác thực bằng khoá / chữ ký riêng
Route::match(['GET', 'POST'], '/api/pt/hook/{gw}', fn(Request $r, string $gw) => app(ApiController::class)->op($r, 'pt_hook', ['gw' => $gw]))->where('gw', '[a-z0-9]+')->withoutMiddleware(ValidateCsrfToken::class);
Route::get('/api/pt/paypal/return', fn(Request $r) => app(ApiController::class)->op($r, 'pt_paypal_return'));
Route::match(['GET', 'POST'], '/api/pt/nganluong/return', fn(Request $r) => app(ApiController::class)->op($r, 'pt_nganluong_return'))->withoutMiddleware(ValidateCsrfToken::class);
// 2.5.0: đăng nhập OAuth — chuyển sang nhà cung cấp / nhận callback (ở tên miền cổng khách; ptOauthOrigin)
Route::get('/oauth/{type}', fn(Request $r, string $type) => app(ApiController::class)->op($r, 'pt_oauth_go', ['type' => $type]))->where('type', '[a-z]{3,12}');
Route::get('/oauth/{type}/callback', fn(Request $r, string $type) => app(ApiController::class)->op($r, 'pt_oauth_cb', ['type' => $type]))->where('type', '[a-z]{3,12}');
Route::post('/api/pt/tg/{secret}', fn(Request $r, string $secret) => app(ApiController::class)->op($r, 'pt_tg', ['secret' => $secret]))->where('secret', '[a-f0-9]{32}')->withoutMiddleware(ValidateCsrfToken::class);
Route::get('/api/v1/client/subscribe', function (Request $r) {   // 1.9.9: link đăng ký kiểu Xboard (?token=…)
    $t = (string)$r->query('token', '');
    if (!preg_match('/^[a-f0-9]{32}$/D', $t)) abort(404);
    return app(ApiController::class)->op($r, 'px_sub', ['token' => $t]);
});
// Phục vụ tài nguyên tĩnh an toàn cho các gói giao diện tự cài hoặc đi kèm Plugin (/theme/{code}/{path})
Route::get('/theme/{code}/{path}', function (Request $r, string $code, string $path) {
    if (str_contains($path, '..') || str_starts_with($path, '/') || str_contains($path, '\\') || str_contains($path, "\0")) {
        abort(404);
    }
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    $mimeMap = [
        'css' => 'text/css; charset=utf-8',
        'js' => 'application/javascript; charset=utf-8',
        'mjs' => 'application/javascript; charset=utf-8',
        'json' => 'application/json; charset=utf-8',
        'webmanifest' => 'application/manifest+json; charset=utf-8',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
        'svg' => 'image/svg+xml',
        'ico' => 'image/x-icon',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf' => 'font/ttf',
    ];
    if (!isset($mimeMap[$ext])) {
        abort(404);
    }

    $candidates = [storage_path('theme/' . $code)];
    foreach ([base_path('plugins-core'), base_path('plugins')] as $pRoot) {
        if (is_dir($pRoot)) {
            foreach (glob($pRoot . '/*/themes/' . $code, GLOB_ONLYDIR) ?: [] as $tDir) {
                $candidates[] = $tDir;
            }
        }
    }

    foreach ($candidates as $themeRoot) {
        if (!is_dir($themeRoot) || is_link($themeRoot)) {
            continue;
        }
        $realRoot = realpath($themeRoot);
        $targetFile = $themeRoot . '/' . $path;
        if ($realRoot === false || is_link($targetFile)) {
            continue;
        }
        $realFile = realpath($targetFile);
        if ($realFile !== false && is_file($realFile) && str_starts_with($realFile, $realRoot . DIRECTORY_SEPARATOR)) {
            $headers = [
                'Content-Type' => $mimeMap[$ext],
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'public, max-age=3600',
            ];
            if ($ext === 'svg') {
                $headers['Content-Security-Policy'] = "default-src 'none'; style-src 'unsafe-inline'; img-src data:";
            }
            return response()->file($realFile, $headers);
        }
    }

    abort(404);
})->where(['code' => '[a-z0-9_-]{2,48}', 'path' => '[A-Za-z0-9._/-]{1,200}']);

// 1.9.10: /<px_sub_path>/<token> như route client.subscribe của Xboard (đọc cài đặt lúc chạy — đổi đường dẫn không cần khởi động lại); /s/<token> cũ luôn chạy
Route::get('/{sp}/{token}', function (Request $r, string $sp, string $token) {
    if ($sp !== 's' && $sp !== pxSubPath()) abort(404);
    return app(ApiController::class)->op($r, 'px_sub', ['token' => $token]);
})->where(['sp' => '[a-z0-9][a-z0-9_-]{0,31}', 'token' => '[a-f0-9]{32}']);

Route::match(['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE'], '/api/v1/{path?}', RestController::class)
    ->where('path', '.*')->withoutMiddleware(ValidateCsrfToken::class);

// Kiểm tra yêu cầu xem trước trực tiếp từ iframe Admin Visual Studio (chỉ hợp lệ khi có phiên quản trị viên)
$isStudioPreview = function (Request $r): bool {
    if ((string)$r->query('studio_preview', '') === '') {
        return false;
    }
    try {
        return function_exists('ptAdminSession') && ptAdminSession($r);
    } catch (\Throwable $e) {
        return false;
    }
};

// Trang chính (SPA) + hồ sơ công khai trong app: /username — luôn hỏi bản mới, service worker lo phần mở nhanh
/*
 * Chống "View Page Source" kiểu Twitter: yêu cầu không có Referer cùng trang (gõ địa chỉ, view-source:, curl…) chỉ nhận
 * một trang vỏ rỗng. Vỏ đặt cookie ngắn rồi tự tải lại → lần này trình duyệt gửi Referer → trả giao diện thật (không lưu cache).
 * Cookie sg_shell (5 giây) chống vòng lặp khi trình duyệt chặn Referer. Chỉ là lớp che — bảo vệ thật nằm ở API đòi đăng nhập.
 */
$page = function (Request $r, string $name = 'index.html', array $extra = [], ?callable $tf = null) use ($isStudioPreview) {
    // Giao diện thật nằm NGOÀI public/ (resources/spa/*.html) → không ai tải thẳng file tĩnh được
    $f = resource_path('spa/' . $name);
    $pub = public_path($name);
    if (is_file($pub)) {   // bản build vừa chép vào public/ → chuyển vào resources/spa rồi xoá khỏi public
        // chỉ lấy khi mới hơn (file cũ sót lại sau cập nhật thì bỏ)
        if (!is_file($f) || filemtime($pub) > filemtime($f)) { @mkdir(dirname($f), 0775, true); @copy($pub, $f); }
        @unlink($pub);
    }
    abort_unless(is_file($f), 404, 'Chưa build giao diện: chạy npm run build trong thư mục web/');
    $host = $r->getSchemeAndHttpHost();
    $ref = (string)$r->headers->get('referer', '');
    $sameRef = $ref !== '' && ($ref === $host || str_starts_with($ref, $host . '/'));
    // 1.9.5: cổng khách + landing cũng dùng trang vỏ (admin bật/tắt: pt_view_guard); máy tìm kiếm / bot xem trước link luôn nhận trang thật (SEO)
    $ua = (string)$r->headers->get('user-agent', '');
    $bot = $ua === '' ? false : (bool)preg_match('/bot\b|crawler|spider|slurp|googlebot|google-inspectiontool|bingbot|duckduck|yandex|baidu|applebot|facebookexternalhit|facebot|twitterbot|telegrambot|whatsapp|zalo|slackbot|discordbot|linkedinbot|skypeuripreview|embedly|pinterest|petalbot|lighthouse|pagespeed|ahrefs|semrush/i', $ua);
    $guard = $name === 'admin.html';
    if ($name === 'portal.html' && !$bot) { try { $guard = ptCfg('pt_view_guard') !== '0'; } catch (\Throwable $e) { $guard = false; } }
    if ($isStudioPreview($r)) {
        $guard = false;
    }
    if (!$guard || $sameRef || $r->headers->get('X-Sg-App') === '1' || $r->cookies->get('sg_shell') === '1' || ($name === 'portal.html' && $r->query('tgapp') === '1')) {   // 2.61.1: Telegram Mini App vào thẳng
        $baseHdr = ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store, private', 'Vary' => 'Referer, Cookie, X-Sg-App, User-Agent', 'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), browsing-topics=()'];
        if ($tf) return response($tf((string)file_get_contents($f)), 200, $baseHdr + $extra);
        return response()->file($f, $baseHdr + $extra);
    }
    // Vỏ: giữ thẻ meta/icon/manifest (để thêm vào Màn hình chính, xem trước link vẫn đúng), bỏ hết script/style của app
    $html = (string)file_get_contents($f);
    if ($tf) $html = $tf($html);
    $keep = '';
    if (preg_match_all('#<meta (?![^>]*http-equiv)[^>]*>|<link rel="(?:manifest|icon|apple-touch-icon)"[^>]*>|<title>[^<]*</title>#i', $html, $mm)) $keep = implode("\n", $mm[0]);
    $nonce = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
    $body = '<!doctype html><html lang="vi"><head>' . $keep
        . '<style>html,body{margin:0;background:#f5f6fa}@media(prefers-color-scheme:dark){html,body{background:#0d0e14}}</style></head><body>'
        . '<noscript><p style="font:16px system-ui;padding:24px">Trang này cần bật JavaScript. <a href="' . e($r->fullUrl()) . '">Mở lại</a></p></noscript>'
        . '<script nonce="' . $nonce . '">(function(){try{var h=location.hash;if(h)sessionStorage.setItem("sg_h",h)}catch(e){}'
        . 'document.cookie="sg_shell=1; Max-Age=5; Path=/; SameSite=Lax"+(location.protocol==="https:"?"; Secure":"");'
        . 'location.replace(location.href.split("#")[0])})()</script></body></html>';
    return response($body, 200, [
        'Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store, private', 'Vary' => 'Referer, Cookie',
        'Content-Security-Policy' => "default-src 'none'; script-src 'nonce-$nonce'; style-src 'unsafe-inline'; img-src 'self'; manifest-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
        'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'same-origin',
        'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), browsing-topics=()',
    ]);
};
/* Trang quản trị: chỉ phiên khách cổng có vai trò admin nhận admin.html; người khác nhận cổng khách như đường dẫn lạ */
$portal = function (Request $r) use ($page, $isStudioPreview) {
    $pvMode = strtolower(trim((string)$r->query('studio_preview', '')));
    $adminPv = $isStudioPreview($r);
    $isDedicatedLanding = false;
    try { $isDedicatedLanding = function_exists('ptIsLanding') && ptIsLanding(); } catch (\Throwable $e) {}

    // Phục vụ Theme SPA độc lập chuẩn Xboard (storage/theme/{code}/index.html) khi đang kích hoạt (hoặc khi admin xem trước ?studio_preview=standalone)
    if ((!$adminPv && !$isDedicatedLanding) || ($adminPv && $pvMode === 'standalone')) {
        try {
            $stCode = ($adminPv && $pvMode === 'standalone' && $r->query('theme_code', '') !== '')
                ? strtolower(trim((string)$r->query('theme_code', '')))
                : strtolower(trim((string)setting('pt_standalone_theme', '')));

            if ($stCode !== '' && preg_match('/^[a-z0-9_-]{2,48}$/D', $stCode)) {
                $themesRoot = realpath(storage_path('theme'));
                $stIndex = $themesRoot !== false ? realpath($themesRoot . '/' . $stCode . '/index.html') : false;
                if ($themesRoot !== false && $stIndex !== false && is_file($stIndex) && str_starts_with($stIndex, $themesRoot . DIRECTORY_SEPARATOR)) {
                    $rawHtml = (string)file_get_contents($stIndex);
                    $cfgValues = class_exists(\App\Services\ThemePackageService::class)
                        ? app(\App\Services\ThemePackageService::class)->getThemeConfigValues($stCode)
                        : [];
                    $verFile = base_path('VERSION');
                    $appVer = is_file($verFile) ? trim((string)@file_get_contents($verFile)) : '2.0.0';
                    $winSettings = [
                        'title' => function_exists('ptTitle') ? ptTitle() : 'Levals VPN',
                        'description' => function_exists('ptSeoDesc') ? ptSeoDesc() : (function_exists('ptCfg') ? ptCfg('pt_landing_sub') : ''),
                        'assets_path' => '/theme/' . $stCode,
                        'theme' => array_merge(['via' => $stCode], is_array($cfgValues) ? $cfgValues : []),
                        'version' => $appVer,
                        'background_url' => (string)($cfgValues['background_url'] ?? ''),
                        'logo' => (function_exists('ptAssetUrl') ? ptAssetUrl('logo') : '') ?: null,
                        'i18n' => ['vi-VN', 'en-US', 'zh-CN'],
                    ];
                    $script = '<script>window.settings = ' . json_encode($winSettings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . ";</script>\n";
                    if (stripos($rawHtml, '</head>') !== false) {
                        $rawHtml = preg_replace_callback('#</head>#i', fn() => $script . '</head>', $rawHtml, 1) ?? $rawHtml;
                    } else {
                        $rawHtml = $script . $rawHtml;
                    }
                    return response($rawHtml, 200, [
                        'Content-Type' => 'text/html; charset=utf-8',
                        'Cache-Control' => 'no-store, private',
                        'X-Frame-Options' => 'SAMEORIGIN',
                        'X-Content-Type-Options' => 'nosniff',
                    ]);
                }
            }
        } catch (\Throwable $e) {
            try { report($e); } catch (\Throwable $_) { error_log('[web] ' . $e->getMessage()); }
        }
    }

    // 2.61.1: Telegram Web (web.telegram.org) mở Mini App trong khung → cho đúng Telegram nhúng, còn lại giữ SAMEORIGIN
    $frame = $r->query('tgapp') === '1' ? ['Content-Security-Policy' => "frame-ancestors 'self' https://web.telegram.org"] : ['X-Frame-Options' => 'SAMEORIGIN'];
    return $page($r, 'portal.html', $frame, function (string $h) use ($r) {
        try {
            $https = $r->isSecure() || strtolower((string)$r->headers->get('x-forwarded-proto', '')) === 'https' || ptHost() === strtolower($r->getHost());
            return ptPortalHtml($h, ($https ? 'https://' : 'http://') . $r->getHttpHost(), '/' . ltrim($r->path(), '/'));
        } catch (\Throwable $e) {
            try { report($e); } catch (\Throwable $_) { error_log('[web] ' . $e->getMessage()); }
            return $h;
        }
    });
};
$admin = function (Request $r) use ($page, $portal) {
    try { if (!ptAdminSession($r)) return $portal($r); } catch (\Throwable $e) { try { report($e); } catch (\Throwable $_) {} return $portal($r); }
    try { $h = strtolower($r->getHost()); if ((string)setting('admin_host', '') !== $h) setSetting('admin_host', $h); } catch (\Throwable $e) { try { report($e); } catch (\Throwable $_) {} }
    return $page($r, 'admin.html', ['X-Sg-Admin' => '1', 'X-Frame-Options' => 'DENY', 'X-Robots-Tag' => 'noindex, nofollow']);
};
/* SEO: robots.txt + sitemap.xml theo tên miền đang mở (trang giới thiệu / cổng khách) */
Route::get('/robots.txt', function (Request $r) {
    $idx = true; try { $idx = ptCfg('pt_seo_index') !== '0'; } catch (\Throwable $e) {}
    $base = 'https://' . strtolower($r->getHost());
    $body = $idx ? "User-agent: *\nAllow: /\nDisallow: /api/\nDisallow: /s/\n\nSitemap: $base/sitemap.xml\n" : "User-agent: *\nDisallow: /\n";
    return response($body, 200, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'public, max-age=3600']);
});
Route::get('/sitemap.xml', function (Request $r) {
    $urls = [];
    try { foreach (array_merge(ptLandingHosts(), [ptHost()]) as $h) if ($h !== '') $urls['https://' . $h . '/'] = true; } catch (\Throwable $e) {}
    if (!$urls) $urls['https://' . strtolower($r->getHost()) . '/'] = true;
    $now = gmdate('Y-m-d');
    $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
        . implode('', array_map(fn($u, $i) => '<url><loc>' . htmlspecialchars($u, ENT_XML1) . '</loc><lastmod>' . $now . '</lastmod><changefreq>weekly</changefreq><priority>' . ($i ? '0.8' : '1.0') . '</priority></url>', array_keys($urls), array_keys(array_keys($urls))))
        . '</urlset>';
    return response($xml, 200, ['Content-Type' => 'application/xml; charset=utf-8', 'Cache-Control' => 'public, max-age=3600']);
});
Route::get('/manifest.webmanifest', function (Request $r) {   // Levals AppShell™ (2.32): cài cổng khách như ứng dụng
    try { $m = ptManifest((string)$r->query('start', '/')); } catch (\Throwable $e) { $m = ['name' => 'Levals VPN', 'short_name' => 'Levals', 'start_url' => '/', 'display' => 'standalone', 'icons' => [['src' => '/icons/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png']]]; }
    return response(json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 200, ['Content-Type' => 'application/manifest+json; charset=utf-8', 'Cache-Control' => 'public, max-age=3600', 'X-Content-Type-Options' => 'nosniff']);
});
Route::get('/', $portal);
Route::get('/index.html', $portal);
Route::get('/{p}', function (Request $r, string $p) use ($admin, $portal) {
    try { if (strtolower($p) === adminPath()) return $admin($r); } catch (\Throwable $e) { try { report($e); } catch (\Throwable $_) {} }
    return $portal($r);
})->where('p', '[A-Za-z0-9._-]{2,40}');
