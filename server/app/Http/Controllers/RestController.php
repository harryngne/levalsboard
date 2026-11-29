<?php
namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * REST API /api/v1/{path} — tìm thao tác theo phương thức + đường dẫn (app/Core/rest_routes.php),
 * kiểm tra phương thức, kiểu nội dung, nguồn gốc yêu cầu rồi chạy logic chung của ApiController.
 */
class RestController extends ApiController
{
    public function __invoke(Request $request, string $path = ''): Response
    {
        $GLOBALS['__lang'] = self::lang($request);
        $method = $request->getMethod();
        $user = (string)($request->hasSession() ? ($request->session()->get('user') ?? '') : '');
        self::primeServer($request);
        $ip = clientIp();
        // 1.9.6: khách cổng đã đăng nhập (phiên phía máy chủ, không giả được) → tính hạn mức theo tài khoản, không tính "dò"
        $pt = $request->hasSession() ? $request->session()->get('pt') : null;
        $who = $user !== '' ? $user : (is_array($pt) && !empty($pt['id']) ? 'pt' . (int)$pt['id'] : '');
        // Chống dò API: IP đang bị khoá tạm → chặn ngay
        if (($left = self::blockedFor($ip)) > 0) {
            $r = self::err(429, 'rate_limited', 'Quá nhiều yêu cầu lỗi từ địa chỉ này, thử lại sau ít phút.');
            $r->headers->set('Retry-After', (string)$left);
            return $this->finish($r, $request);
        }
        // Giới hạn tốc độ chung: khách chưa đăng nhập 120 yêu cầu/phút, đã đăng nhập 1200/phút
        $local = in_array($ip, ['127.0.0.1', '::1'], true);   // máy chủ tự gọi (việc nền, webhook nội bộ)
        if (!$local && !self::rateOk($who !== '' ? 'u:' . $who : 'ip:' . $ip, $who !== '' ? 1200 : 120)) {
            $r = self::err(429, 'rate_limited', 'Quá nhiều yêu cầu, thử lại sau ít phút.');
            $r->headers->set('Retry-After', '60');
            return $this->finish($r, $request);
        }
        // Form có file chỉ gửi được bằng POST → cho phép ghi đè phương thức qua header chuẩn
        $ov = strtoupper((string)$request->headers->get('X-HTTP-Method-Override', ''));
        if ($method === 'POST' && in_array($ov, ['PUT', 'PATCH', 'DELETE'], true)) $method = $ov;
        // Tài liệu API chỉ dành cho quản trị viên đã đăng nhập (người ngoài không xem được danh sách đường dẫn)
        if ($path === '' || $path === 'openapi.json') {
            if ($user === '' || !isAdmin($user)) { self::strike($ip, $user); return $this->finish(self::err(404, 'not_found', 'Không có đường dẫn API này.'), $request); }
            return $this->finish($this->openapi($request), $request);
        }
        $m = restMatch($method, $path);
        if ($m === null) { self::strike($ip, $who); return $this->finish(self::err(404, 'not_found', 'Không có đường dẫn API này.'), $request); }
        if ($m[0] === '__405') {
            $r = self::err(405, 'method_not_allowed', 'Sai phương thức cho đường dẫn này.');
            $r->headers->set('Allow', implode(', ', $m[1]));
            return $this->finish($r, $request);
        }
        [$op, $params] = $m;
        $unsafe = !in_array($method, ['GET', 'HEAD', 'OPTIONS'], true);
        // 1.9.6: chặn thân yêu cầu quá lớn trước khi đọc (JSON 1 MB, tệp tải lên 12 MB)
        $len = (int)$request->headers->get('Content-Length', '0'); $isUp = str_contains(strtolower((string)$request->headers->get('Content-Type', '')), 'multipart/');
        if ($len > ($isUp ? 12 : 1) * 1048576) return $this->finish(self::err(413, 'too_large', 'Dữ liệu gửi lên quá lớn.'), $request);
        if ($unsafe) {
            // Chống CSRF tầng 1: yêu cầu ghi từ trình duyệt phải cùng nguồn (logic thao tác còn kiểm tra X-CSRF-Token)
            $site = strtolower((string)$request->headers->get('Sec-Fetch-Site', ''));
            if ($site !== '' && !in_array($site, ['same-origin', 'none'], true)) return $this->finish(self::err(403, 'cross_site', 'Yêu cầu khác nguồn bị chặn.'), $request);
            // 1.9.6: yêu cầu ghi kèm cookie phiên phải có header riêng của app (X-Sg-App) — trình duyệt không cho trang lạ tự thêm header
            // khi gửi khác nguồn (phải qua CORS, máy chủ không cho) → chặn CSRF cả trên trình duyệt cũ không gửi Sec-Fetch-Site.
            // Webhook của cổng thanh toán / Telegram không có cookie phiên nên không bị ảnh hưởng.
            if ($request->cookies->has((string)config('session.cookie')) && $request->headers->get('X-Sg-App') !== '1')
                return $this->finish(self::err(403, 'bad_client', 'Yêu cầu không hợp lệ.'), $request);
            // SEC-015: các phương thức ghi không phải POST (DELETE, PUT, PATCH) thường không đi qua requirePost() → cưỡng chế X-CSRF-Token & Origin ngay tại đây khi có phiên đăng nhập!
            if ($method !== 'POST' && $who !== '') {
                $sessCsrf = $request->hasSession() ? (string)($request->session()->get('csrf') ?? '') : '';
                $hdrCsrf = (string)$request->headers->get('X-CSRF-Token', '');
                if ($sessCsrf === '' || $hdrCsrf === '' || !hash_equals($sessCsrf, $hdrCsrf)) {
                    return $this->finish(self::err(403, 'csrf_mismatch', 'Phiên đã hết hạn, vui lòng tải lại trang.'), $request);
                }
                $orig = (string)$request->headers->get('Origin', $request->headers->get('Referer', ''));
                $host = strtolower((string)$request->getHost());
                if ($orig !== '' && $host !== '' && strtolower((string)parse_url($orig, PHP_URL_HOST)) !== $host) {
                    return $this->finish(self::err(403, 'cross_site', 'Yêu cầu khác nguồn bị chặn.'), $request);
                }
            }
            $ct = strtolower((string)$request->headers->get('Content-Type', ''));
            if ($ct !== '' && !str_contains($ct, 'application/json') && !str_contains($ct, 'multipart/form-data') && !str_contains($ct, 'application/octet-stream') && !str_contains($ct, 'application/x-www-form-urlencoded'))
                return $this->finish(self::err(415, 'unsupported_media_type', 'Kiểu nội dung không hỗ trợ.'), $request);
        }
        $res = $this->run($request, $op, $params, true);
        // Khách chưa đăng nhập gọi thao tác cần đăng nhập / bị từ chối → tính một lần "dò"
        if ($who === '' && in_array($res->getStatusCode(), [401, 403, 404, 405], true) && !in_array($op, ['me', 'pt_bootstrap', 'admin_pt_whoami'], true)) self::strike($ip, $who);
        return $this->htmlIfNav($res, $request);
    }

    /** Gắn header bảo mật + đổi lỗi JSON thành trang báo lỗi nếu người dùng mở thẳng trên thanh địa chỉ */
    protected function finish(Response $res, Request $request): Response { return $this->htmlIfNav($this->secure($res, $request), $request); }

    /** Mở thẳng /api/v1/… trên trình duyệt mà lỗi (không có / chưa đăng nhập / bị chặn) → trang báo lỗi đẹp thay vì JSON thô */
    protected function htmlIfNav(Response $res, Request $request): Response
    {
        $st = $res->getStatusCode();
        if ($st < 400 || !self::isNav($request) || stripos((string)$res->headers->get('Content-Type', ''), 'json') === false) return $res;
        $d = json_decode((string)$res->getContent(), true);
        $msg = is_array($d) ? (string)(is_array($d['error'] ?? null) ? ($d['error']['message'] ?? '') : ($d['error'] ?? '')) : '';
        $code = in_array($st, [401, 403, 404, 405, 410, 419, 422, 429, 500, 503], true) ? $st : ($st >= 500 ? 500 : 404);
        $html = view('errors.page', ['code' => $code, 'detail' => in_array($code, [404, 401], true) ? '' : $msg, 'lang' => self::lang($request), 'rid' => (string)$res->headers->get('X-Request-Id', '')])->render();
        $out = new Response($html, $st, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data:; base-uri 'none'; form-action 'none'; frame-ancestors 'none'"]);
        foreach (['Retry-After', 'Allow', 'X-Request-Id', 'Strict-Transport-Security', 'X-Content-Type-Options', 'X-Frame-Options', 'Referrer-Policy'] as $h) if ($res->headers->has($h)) $out->headers->set($h, $res->headers->get($h));
        return $out;
    }
    /** Yêu cầu là trang được mở trên thanh địa chỉ (không phải fetch của app / Shortcut / curl) */
    public static function isNav(Request $r): bool
    {
        if ($r->getMethod() !== 'GET') return false;
        $dest = strtolower((string)$r->headers->get('Sec-Fetch-Dest', ''));
        $mode = strtolower((string)$r->headers->get('Sec-Fetch-Mode', ''));
        if ($dest === 'document' || $dest === 'iframe' || $mode === 'navigate') return true;
        // ảnh/video/fetch của app → giữ JSON; trình duyệt cũ không gửi Sec-Fetch-* → xem Accept
        if ($dest !== '' && $dest !== 'empty') return false;
        return str_contains(strtolower((string)$r->headers->get('Accept', '')), 'text/html');
    }

    /* ---------- Chống dò API (dùng Cache của Laravel: redis/database/file — luôn có) ---------- */
    private static function bump(string $k, int $ttl): int
    {
        try {
            $c = \Illuminate\Support\Facades\Cache::store();
            $c->add($k, 0, $ttl);
            return (int)$c->increment($k);
        } catch (\Throwable $e) { return 0; }   // bộ nhớ đệm lỗi → không chặn nhầm
    }
    /** Đếm yêu cầu theo cửa sổ 60 giây */
    public static function rateOk(string $who, int $max): bool
    {
        return self::bump('rl:' . $who . ':' . intdiv(time(), 60), 70) <= $max;
    }
    /** Khách chưa đăng nhập gây lỗi 401/403/404: quá 30 lần trong 10 phút → khoá IP 15 phút */
    public static function strike(string $ip, string $user): void
    {
        if ($user !== '' || $ip === '' || in_array($ip, ['127.0.0.1', '::1'], true)) return;
        $n = self::bump('rlbad:' . $ip . ':' . intdiv(time(), 600), 660);
        if ($n === 30) {
            try { \Illuminate\Support\Facades\Cache::put('rlblock:' . $ip, time() + 900, 900); } catch (\Throwable $e) {}
            error_log('[vpn] chặn tạm IP dò API ' . $ip);
        }
    }
    public static function blockedFor(string $ip): int
    {
        try { $t = (int)\Illuminate\Support\Facades\Cache::get('rlblock:' . $ip, 0); } catch (\Throwable $e) { return 0; }
        return $t > time() ? $t - time() : 0;
    }

    public static function err(int $status, string $code, string $msg): JsonResponse
    {
        $r = new JsonResponse(['error' => ['code' => $code, 'message' => srvT($msg)]], $status);
        $r->setEncodingOptions(JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $r;
    }

    /** Tài liệu OpenAPI 3.1 sinh từ bảng route (operationId = tên thao tác) */
    protected function openapi(Request $request): JsonResponse
    {
        $paths = [];
        foreach (restRoutes() as $op => [$m, $p]) {
            $o = ['operationId' => $op, 'tags' => [explode('/', trim($p, '/'))[0]], 'responses' => ['200' => ['description' => 'OK'], 'default' => ['$ref' => '#/components/responses/Error']]];
            if (preg_match_all('/\{([a-z]+)\}/', $p, $mm)) foreach ($mm[1] as $n) $o['parameters'][] = ['name' => $n, 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']];
            if ($m !== 'GET' && $m !== 'DELETE') $o['requestBody'] = ['content' => ['application/json' => ['schema' => ['type' => 'object']]]];
            $paths[$p][strtolower($m)] = $o;
        }
        ksort($paths);
        $r = new JsonResponse(['openapi' => '3.1.0', 'info' => ['title' => 'Levals API', 'version' => '1.0.0'],
            'servers' => [['url' => '/api/v1']],
            'components' => [
                'securitySchemes' => ['session' => ['type' => 'apiKey', 'in' => 'cookie', 'name' => config('session.cookie')], 'csrf' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-CSRF-Token']],
                'responses' => ['Error' => ['description' => 'Lỗi', 'content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => ['error' => ['type' => 'object', 'properties' => ['code' => ['type' => 'string'], 'message' => ['type' => 'string'], 'details' => ['type' => 'object']]]]]]]]]],
            'security' => [['session' => [], 'csrf' => []]], 'paths' => $paths]);
        $r->setEncodingOptions(JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $r->headers->set('Cache-Control', 'public, max-age=300');
        return $r;
    }
}
