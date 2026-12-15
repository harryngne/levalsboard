<?php
namespace App\Http\Controllers;

use App\Core\ApiResponse;
use App\Core\SessionBag;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Lõi xử lý chung cho mọi thao tác API (operationId = tên thao tác, vd "movie_src").
 *  - RestController: /api/v1/… (chuẩn REST, đường dẫn + phương thức theo app/Core/rest_routes.php)
 *  - __invoke (/api.php cũ): đã ngừng — GET liên kết media/tải cũ được chuyển hướng 301 sang REST, còn lại 410.
 * Mỗi yêu cầu dựng lại trạng thái riêng (Octane dùng lại tiến trình), chạy logic, bắt ApiResponse.
 */
class ApiController extends Controller
{
    /** API cũ /api.php?action=… — ngừng hoạt động (chỉ chuyển hướng GET để link cũ đã lưu không vỡ) */
    public function __invoke(Request $request): Response
    {
        $op = (string)$request->query('action', '');
        $route = restRoutes()[$op] ?? null;
        if ($route && $route[0] === 'GET' && in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            $qs = (string)$request->server('QUERY_STRING', '');
            return $this->secure(new RedirectResponse(restFromLegacy('api.php?' . $qs), 301), $request);
        }
        return $this->secure(new JsonResponse(['error' => ['code' => 'gone', 'message' => 'API cũ (/api.php) đã ngừng. Dùng /api/v1 — hãy cập nhật ứng dụng.']], 410), $request);
    }

    /** Gọi một thao tác từ route khác (vd /v1 cho khách, /docs) */
    public function op(Request $request, string $op, array $params = [], bool $rest = false): Response { return $this->run($request, $op, $params, $rest); }

    /** Dựng $_SERVER tối thiểu (IP, header) để dùng clientIp() trước khi chạy thao tác */
    protected static function primeServer(Request $request): void
    {
        $server = $request->server->all();
        foreach ($request->headers->all() as $k => $v) $server['HTTP_' . strtoupper(str_replace('-', '_', $k))] = $v[0] ?? '';
        $_SERVER = $server;
    }

    /** Chạy một thao tác với tham số đường dẫn đã tách sẵn */
    protected function run(Request $request, string $op, array $params = [], bool $rest = true): Response
    {
        $GLOBALS['__rq'] = [];
        $GLOBALS['__rqid'] = ($GLOBALS['__rqid'] ?? 0) + 1;
        $GLOBALS['__cache_off'] = false;
        $GLOBALS['__lang'] = self::lang($request);
        $_GET = $params + $request->query->all();
        $_POST = $request->request->all();
        $server = $request->server->all();
        foreach ($request->headers->all() as $k => $v) $server['HTTP_' . strtoupper(str_replace('-', '_', $k))] = $v[0] ?? '';
        $method = $request->getMethod();
        // Logic cũ kiểm tra POST cho mọi thao tác ghi → PUT/PATCH/DELETE coi như POST bên trong
        $server['REQUEST_METHOD'] = in_array($method, ['PUT', 'PATCH', 'DELETE'], true) ? 'POST' : $method;
        $server['REMOTE_ADDR'] = $server['REMOTE_ADDR'] ?? $request->server('REMOTE_ADDR', '0.0.0.0');
        if ($request->isSecure()) $server['HTTPS'] = 'on';
        $_SERVER = $server;
        $_SESSION = new SessionBag($request->session());
        // Thân yêu cầu + tham số đường dẫn (vd {id}) → input()
        $ct = (string)$request->headers->get('Content-Type', '');
        $body = stripos($ct, 'application/json') !== false ? (json_decode($request->getContent() ?: '[]', true) ?: []) : $request->request->all();
        if (!is_array($body)) $body = [];
        $GLOBALS['__rq']['input'] = $params + $body;
        $store = $request->session();
        if (method_exists($store, 'getHandler')) {
            $handler = $store->getHandler();
            app()->terminating(function () use ($store, $handler) { $store->setHandler($handler); });
        }
        try {
            if (class_exists(\App\Services\Plugin\PluginManager::class)) {
                try { app(\App\Services\Plugin\PluginManager::class)->initializeEnabledPlugins(); } catch (\Throwable $pe) { try { report($pe); } catch (\Throwable $_) {} }
            }
            vpn_dispatch($op);
            $res = new JsonResponse(['error' => ['code' => 'no_response', 'message' => 'Thao tác không trả kết quả.']], 500);
        } catch (ApiResponse $r) {
            $res = $r->response;
        } catch (\App\Services\Plugin\InterceptResponseException $ir) {
            $res = $ir->response;
        } catch (\App\Exceptions\ApiException $ae) {
            $res = $ae->toResponse();
        } catch (\Illuminate\Validation\ValidationException $ve) {
            $first = (string)(collect($ve->errors())->flatten()->first() ?: 'Dữ liệu gửi lên không hợp lệ.');
            $res = new JsonResponse(['error' => $first, 'code' => 'unprocessable'], 422);
        } catch (\PDOException $e) {
            try { report($e); } catch (\Throwable $_) { error_log('[vpn] ' . $e->getMessage()); }
            $res = new JsonResponse(['error' => 'Lỗi cơ sở dữ liệu. Kiểm tra lại cấu hình.'], 500);
        } catch (\Throwable $e) {
            // Không bao giờ trả chi tiết lỗi (đường dẫn file, stack trace) cho người gọi — chỉ ghi log máy chủ
            try { report($e); } catch (\Throwable $_) { error_log('[vpn] ' . $e->getMessage()); }
            $res = new JsonResponse(['error' => 'Máy chủ gặp lỗi, thử lại sau.', 'code' => 'server_error'], 500);
        }
        if ($rest) $res = $this->restify($res);
        // 2.52.2: Cloudflare thay mọi 502/504 của máy gốc bằng trang lỗi riêng → khách mất lý do lỗi (vd. "Google AI báo lỗi…").
        // Lỗi do dịch vụ bên ngoài (AI, cổng thanh toán, Telegram…) trả 424 — mã lỗi trong JSON vẫn là bad_gateway / timeout.
        if ($res instanceof JsonResponse && in_array($res->getStatusCode(), [502, 504], true)) $res->setStatusCode(424);
        return $this->secure($res, $request);
    }

    /** Chuẩn hoá phản hồi REST: lỗi {error:{code,message,details}}, đổi link kiểu cũ sang /api/v1, dịch thông báo */
    protected function restify(Response $res): Response
    {
        if ($res instanceof BinaryFileResponse || $res instanceof StreamedResponse) return $res;
        if ($res instanceof RedirectResponse || $res->headers->has('Location')) {
            $loc = (string)$res->headers->get('Location', '');
            if (str_contains($loc, 'api.php?')) $res->headers->set('Location', restFromLegacy($loc));
            return $res;
        }
        $ct = (string)$res->headers->get('Content-Type', '');
        if (stripos($ct, 'mpegurl') !== false) {   // playlist HLS: đổi từng dòng / URI="…"
            $txt = preg_replace_callback('#(^|URI=")([^"\r\n]*api\.php\?[^"\r\n]*)#m', fn($m) => $m[1] . restFromLegacy($m[2]), (string)$res->getContent());
            $res->setContent($txt);
            return $res;
        }
        if (stripos($ct, 'json') === false) return $res;
        $data = json_decode((string)$res->getContent(), true);
        if (!is_array($data)) return $res;
        $walk = function ($v) use (&$walk) {
            if (is_array($v)) { foreach ($v as $k => $x) $v[$k] = $walk($x); return $v; }
            return is_string($v) && str_contains($v, 'api.php?action=') ? restFromLegacy($v) : $v;
        };
        $data = $walk($data);
        $status = $res->getStatusCode();
        if ($status >= 400 && isset($data['error']) && is_string($data['error'])) {
            $msg = srvT($data['error']);
            $code = is_string($data['code'] ?? null) ? $data['code'] : self::codeFor($status);
            $details = array_diff_key($data, ['error' => 1, 'code' => 1]);
            $data = ['error' => ['code' => $code, 'message' => $msg] + ($details ? ['details' => $details] : [])];
        } elseif (isset($data['msg']) && is_string($data['msg'])) {
            $data['msg'] = srvT($data['msg']);
        }
        $headers = $res->headers->all();
        $out = new JsonResponse($data, $status);
        foreach ($headers as $k => $v) if (!in_array(strtolower($k), ['content-length', 'content-type'], true)) $out->headers->set($k, $v);
        $out->setEncodingOptions(JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $out;
    }

    public static function codeFor(int $s): string
    {
        return [400 => 'bad_request', 401 => 'unauthorized', 403 => 'forbidden', 404 => 'not_found', 405 => 'method_not_allowed', 409 => 'conflict',
                410 => 'gone', 413 => 'payload_too_large', 415 => 'unsupported_media_type', 422 => 'unprocessable', 423 => 'locked', 429 => 'rate_limited',
                500 => 'server_error', 502 => 'bad_gateway', 503 => 'unavailable', 504 => 'timeout'][$s] ?? ($s >= 500 ? 'server_error' : 'error');
    }

    /** Ngôn ngữ phản hồi: header X-Lang (giao diện chọn) → Accept-Language → vi */
    public static function lang(Request $r): string { return uiLang($r); }

    /** Header bảo mật cho mọi phản hồi API (chống MITM / nhúng / dò kiểu nội dung) */
    protected function secure(Response $res, Request $request): Response
    {
        $res->headers->set('X-Content-Type-Options', 'nosniff');
        $res->headers->set('X-Frame-Options', 'DENY');
        $res->headers->set('Referrer-Policy', 'same-origin');
        $res->headers->set('Cross-Origin-Opener-Policy', 'same-origin');
        $res->headers->set('Cross-Origin-Resource-Policy', 'same-site');
        $res->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), browsing-topics=()');
        $res->headers->remove('X-Powered-By'); header_remove('X-Powered-By');
        if ($res instanceof JsonResponse) $res->headers->set('X-Robots-Tag', 'noindex, nofollow');   // 1.9.6: API không lên kết quả tìm kiếm
        if (!$res->headers->has('Cache-Control') && $res instanceof JsonResponse) $res->headers->set('Cache-Control', 'no-store');
        $res->headers->set('Vary', trim(($res->headers->get('Vary') ? $res->headers->get('Vary') . ', ' : '') . 'Accept-Language, X-Lang', ', '));
        if ($request->isSecure()) $res->headers->set('Strict-Transport-Security', 'max-age=63072000; includeSubDomains; preload');
        $rid = (string)$request->headers->get('X-Request-Id', '');
        $res->headers->set('X-Request-Id', preg_match('/^[A-Za-z0-9._-]{8,64}$/D', $rid) ? $rid : bin2hex(random_bytes(8)));
        return $res;
    }
}
