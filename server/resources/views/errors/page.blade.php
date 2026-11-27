@php
    // Trang báo lỗi dùng chung (đường dẫn không có / chưa được phép / quá nhiều yêu cầu…) — không JavaScript, CSS nội tuyến
    $code = (int)($code ?? 404);
    // 11.19: tên miền dịch vụ (sub / panel) truyền $brand + $home = '' → trang trung tính, không nhắc tới Sweetgram
    $neutral = isset($brand) && is_string($brand) && $brand !== '';
    $brand = $neutral ? $brand : (function () { try { return function_exists('ptTitle') ? (ptTitle() ?: 'VPN') : 'VPN'; } catch (\Throwable $e) { return 'VPN'; } })();
    $home = isset($home) ? (string)$home : '/';
    $lg = strtolower(substr((string)($lang ?? (function_exists('uiLang') ? uiLang() : (request()->getPreferredLanguage(['vi', 'en', 'zh']) ?: 'vi'))), 0, 2));
    if ($lg !== 'vi' && $lg !== 'en' && $lg !== 'zh') $lg = 'en';
    $L = fn(string $vi, string $en, string $zh) => $lg === 'vi' ? $vi : ($lg === 'zh' ? $zh : $en);
    $T = [
        400 => [$L('Yêu cầu không hợp lệ', 'Bad request', '请求无效'), $L('Địa chỉ hoặc dữ liệu gửi lên chưa đúng.', 'The address or data sent was not valid.', '请求的地址或提交的数据不正确。'), '⚠️'],
        401 => [$L('Bạn chưa đăng nhập', 'You are not signed in', '您尚未登录'), $L('Trang này chỉ dành cho tài khoản đã đăng nhập.', 'This page is only for signed-in accounts.', '此页面仅供已登录账号访问。'), '🔒'],
        403 => [$L('Bạn không có quyền vào đây', "You don't have access", '无访问权限'), $L('Khu vực này đã được bảo vệ. Nếu bạn nghĩ đây là nhầm lẫn, hãy đăng nhập đúng tài khoản.', 'This area is protected. If you think this is a mistake, sign in with the right account.', '该区域受保护。如果您认为有误，请使用正确的账号登录。'), '🛡️'],
        404 => [$L('Không tìm thấy trang', 'Page not found', '页面未找到'), $L('Đường dẫn này không tồn tại hoặc đã bị xoá.', "This link doesn't exist or has been removed.", '该链接不存在或已被删除。'), '🧭'],
        402 => [$L('Cần thanh toán', 'Payment required', '需要付款'), $L('Gói của bạn đã hết hạn hoặc chưa thanh toán.', 'Your plan has expired or is unpaid.', '您的套餐已过期或尚未付款。'), '💳'],
        405 => [$L('Không mở được bằng cách này', 'Not allowed this way', '请求方式不允许'), $L('Địa chỉ này không dùng để mở trực tiếp trên trình duyệt.', "This address isn't meant to be opened directly in a browser.", '该地址不支持在浏览器中直接打开。'), '🚫'],
        408 => [$L('Hết thời gian chờ', 'Request timed out', '请求超时'), $L('Kết nối quá chậm. Thử lại nhé.', 'The connection was too slow. Please try again.', '连接速度过慢，请重试。'), '⏱️'],
        410 => [$L('Địa chỉ đã ngừng hoạt động', 'This address is retired', '该地址已停用'), $L('Phiên bản cũ này không còn dùng nữa.', 'This old version is no longer available.', '此旧版本已不再可用。'), '📦'],
        413 => [$L('Dữ liệu quá lớn', 'Too large', '请求内容过大'), $L('File hoặc dữ liệu gửi lên vượt giới hạn cho phép.', 'The file or data sent is over the allowed limit.', '上传的文件或数据超出了允许的大小限制。'), '📦'],
        419 => [$L('Phiên làm việc đã hết hạn', 'Session expired', '会话已过期'), $L('Tải lại trang rồi thử lại nhé.', 'Reload the page and try again.', '请刷新页面后重试。'), '⏳'],
        422 => [$L('Không xử lý được yêu cầu', "Couldn't process the request", '无法处理请求'), $L('Dữ liệu gửi lên chưa đúng.', 'The request data was not valid.', '提交的数据格式不正确。'), '⚠️'],
        429 => [$L('Chậm lại một chút', 'Slow down a little', '请求过于频繁'), $L('Có quá nhiều yêu cầu từ thiết bị của bạn. Đợi vài phút rồi thử lại.', 'Too many requests from your device. Wait a few minutes and try again.', '来自您设备的请求过多，请稍候几分钟再试。'), '🐢'],
        500 => [$L('Máy chủ đang gặp sự cố', 'Something went wrong', '服务器内部错误'), $L('Lỗi đã được ghi lại. Thử lại sau ít phút.', 'The error has been logged. Please try again in a few minutes.', '错误已记录，请几分钟后再试。'), '🛠️'],
        502 => [$L('Máy chủ tạm thời không phản hồi', 'Bad gateway', '网关暂无响应'), $L('Dịch vụ đang khởi động lại. Thử lại sau ít giây.', 'The service is restarting. Try again in a few seconds.', '服务正在重启，请几秒后再试。'), '🔌'],
        503 => [$L('Đang bảo trì', 'Under maintenance', '系统维护中'), $L($brand . ' sẽ quay lại ngay thôi.', $brand . ' will be back shortly.', $brand . ' 即将恢复服务。'), '🔧'],
        504 => [$L('Máy chủ phản hồi quá lâu', 'Gateway timeout', '网关响应超时'), $L('Thử lại sau ít phút.', 'Please try again in a few minutes.', '请几分钟后再试。'), '⏱️'],
    ];
    [$title, $desc, $icon] = $T[$code] ?? [$L('Có lỗi xảy ra', 'Something went wrong', '发生错误'), '', '⚠️'];
    $detail = isset($detail) && is_string($detail) && $detail !== '' && $detail !== $desc ? $detail : '';
    $rid = $rid ?? '';
    // địa chỉ API mở bằng trình duyệt: giải thích dễ hiểu thay cho thông báo kỹ thuật
    $api = !empty($api);
    if ($api) {
        $title = $L('Địa chỉ này dành cho hệ thống', 'This address is for systems only', '此地址仅供系统接口调用');
        $desc = $L('Đây là cổng kết nối giữa máy chủ, ứng dụng và cổng thanh toán — không mở được bằng trình duyệt. Bạn có thể quay về trang chủ để tiếp tục.', "This endpoint connects servers, apps and payment gateways — it can't be opened in a browser. Head back home to continue.", '该接口用于服务器、客户端与支付网关之间的通信，无法直接在浏览器中打开。请返回首页继续。');
        $icon = '🔐';
    }
    $logo = '/brand/logo.svg';
    try { if (!$neutral && function_exists('ptAssetUrl') && ($u = ptAssetUrl('logo')) !== '') $logo = $u; } catch (\Throwable $e) {}
@endphp
<!doctype html>
<html lang="{{ $lg === 'zh' ? 'zh-CN' : $lg }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="#ffffff" media="(prefers-color-scheme: light)">
<meta name="theme-color" content="#000000" media="(prefers-color-scheme: dark)">
<title>{{ $code }} · {{ $title }} · {{ $brand }}</title>
<link rel="icon" href="/brand/favicon.svg" type="image/svg+xml">
<style>
@font-face { font-family: BV; font-weight: 400 600; font-display: swap; src: url(/fonts/be-vietnam-pro-vietnamese-500-normal.woff2) format("woff2"); unicode-range: U+0102-0103, U+0110-0111, U+0128-0129, U+0168-0169, U+01A0-01A1, U+01AF-01B0, U+0300-0301, U+0303-0304, U+0308-0309, U+0323, U+0329, U+1EA0-1EF9, U+20AB; }
@font-face { font-family: BV; font-weight: 400 600; font-display: swap; src: url(/fonts/be-vietnam-pro-latin-500-normal.woff2) format("woff2"); }
@font-face { font-family: BV; font-weight: 700 900; font-display: swap; src: url(/fonts/be-vietnam-pro-vietnamese-700-normal.woff2) format("woff2"); unicode-range: U+0102-0103, U+0110-0111, U+0128-0129, U+0168-0169, U+01A0-01A1, U+01AF-01B0, U+0300-0301, U+0303-0304, U+0308-0309, U+0323, U+0329, U+1EA0-1EF9, U+20AB; }
@font-face { font-family: BV; font-weight: 700 900; font-display: swap; src: url(/fonts/be-vietnam-pro-latin-700-normal.woff2) format("woff2"); }
:root { --bg: #f5f6fa; --fg: #14151a; --mut: #6b6f7b; --card: #fff; --line: #e6e7ee; --pri: #5b4cf5; --pri2: #ec4899; }
@media (prefers-color-scheme: dark) { :root { --bg: #0a0b0f; --fg: #f2f3f7; --mut: #9a9dab; --card: #15161c; --line: #25262f; --pri: #7c6ffa; } }
* { box-sizing: border-box; }
html, body { margin: 0; min-height: 100%; background: var(--bg); color: var(--fg); font: 15px/1.55 BV, -apple-system, BlinkMacSystemFont, "PingFang SC", "Microsoft YaHei", "Segoe UI", Roboto, sans-serif; -webkit-font-smoothing: antialiased; }
body { min-height: 100dvh; display: grid; place-items: center; padding: max(24px, env(safe-area-inset-top)) 20px max(24px, env(safe-area-inset-bottom));
  background: radial-gradient(60% 50% at 85% 0%, color-mix(in oklab, var(--pri2) 14%, transparent), transparent 70%), radial-gradient(60% 50% at 10% 100%, color-mix(in oklab, var(--pri) 16%, transparent), transparent 70%), var(--bg); }
.wrap { width: 100%; max-width: 440px; text-align: center; }
.logo { display: inline-flex; align-items: center; gap: 10px; font-weight: 800; font-size: 18px; letter-spacing: -.01em; color: var(--fg); text-decoration: none; margin-bottom: 26px; }
.logo img { width: 36px; height: 36px; border-radius: 10px; object-fit: contain; }
.card { position: relative; overflow: hidden; background: var(--card); border: 1px solid var(--line); border-radius: 28px; padding: 34px 26px 26px; box-shadow: 0 1px 2px rgb(20 21 40 / .04), 0 24px 60px -30px rgb(40 30 140 / .35); }
.card::before { content: ""; position: absolute; inset: 0 0 auto; height: 6px; background: linear-gradient(90deg, var(--pri), var(--pri2)); }
.badge { display: inline-grid; place-items: center; width: 76px; height: 76px; border-radius: 24px; font-size: 36px; background: color-mix(in oklab, var(--pri) 12%, var(--card)); margin-bottom: 14px; }
.code { display: inline-block; font-size: 12.5px; font-weight: 700; letter-spacing: .06em; color: var(--pri); background: color-mix(in oklab, var(--pri) 10%, transparent); padding: 4px 10px; border-radius: 999px; }
h1 { margin: 12px 0 8px; font-size: 22px; line-height: 1.3; letter-spacing: -.015em; }
p { margin: 0; color: var(--mut); }
.detail { margin-top: 14px; padding: 10px 14px; border-radius: 14px; background: var(--bg); border: 1px solid var(--line); color: var(--fg); font-size: 13.5px; text-align: left; word-break: break-word; }
.btns { display: grid; gap: 10px; margin-top: 24px; }
.btn { display: block; padding: 13px 16px; border-radius: 16px; font-weight: 700; text-decoration: none; transition: opacity .15s, transform .15s; }
.btn:active { transform: scale(.98); }
.pri { color: #fff; background: linear-gradient(135deg, var(--pri), color-mix(in oklab, var(--pri) 70%, var(--pri2))); box-shadow: 0 10px 24px -12px var(--pri); }
.sec { background: transparent; color: var(--fg); border: 1px solid var(--line); }
.rid { margin-top: 18px; font-size: 11.5px; color: var(--mut); font-family: ui-monospace, SFMono-Regular, Menlo, monospace; }
.foot { margin-top: 18px; font-size: 12.5px; color: var(--mut); }
</style>
</head>
<body>
<main class="wrap">
  @if ($neutral)
  <div class="logo">{{ $brand }}</div>
  @else
  <a class="logo" href="/"><img src="{{ $logo }}" alt="">{{ $brand }}</a>
  @endif
  <div class="card" role="alert">
    <div class="badge" aria-hidden="true">{{ $icon }}</div><br>
    <span class="code">{{ $api ? $L('API · MÃ ', 'API · CODE ', 'API · 状态码 ') : $L('MÃ LỖI ', 'ERROR ', '错误代码 ') }}{{ $code }}</span>
    <h1>{{ $title }}</h1>
    @if ($desc !== '')<p>{{ $desc }}</p>@endif
    @if ($detail !== '')<div class="detail">{{ $detail }}</div>@endif
    @if ($home !== '')
    <div class="btns">
      @if ($code === 401 || $code === 403)
        <a class="btn pri" href="{{ $home }}">{{ $L('Đăng nhập', 'Sign in', '立即登录') }}</a>
      @else
        <a class="btn pri" href="{{ $home }}">{{ $L('Về trang chủ', 'Go to home', '返回首页') }}</a>
      @endif
    </div>
    @endif
  </div>
  @if ($api)<div class="foot">{{ $L('Bạn là khách hàng? Đăng nhập ở trang chủ để quản lý gói và thiết bị.', 'A customer? Sign in on the home page to manage your plan.', '如果您是客户，请返回首页登录以管理您的套餐与设备。') }}</div>@endif
  @if ($rid !== '')<div class="rid">{{ $L('Mã lỗi', 'Error ID', '错误编号') }}: {{ $rid }}</div>@endif
</main>
</body>
</html>
