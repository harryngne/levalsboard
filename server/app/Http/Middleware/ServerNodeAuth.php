<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware xác thực khoá giao tiếp của máy chủ Node (`px_token`) cho các điểm cuối UniProxy / Xboard-Node.
 */
class ServerNodeAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $expectedToken = function_exists('setting') ? (string)setting('px_token', '') : '';
        $providedToken = trim((string)(
            $request->query('token')
            ?? $request->input('token')
            ?? $request->header('X-Node-Token')
            ?? preg_replace('/^Bearer\s+/i', '', (string)$request->header('Authorization', ''))
        ));

        if ($expectedToken === '' || $providedToken === '' || !hash_equals($expectedToken, $providedToken)) {
            return new JsonResponse([
                'error' => [
                    'code' => 'invalid_node_token',
                    'message' => 'Khoá xác thực máy chủ node không hợp lệ.',
                ],
            ], 401, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $nodeId = (int)($request->query('node_id') ?? $request->input('node_id') ?? 0);
        if ($nodeId > 0 && function_exists('pxNode')) {
            $node = pxNode($nodeId);
            if (!$node) {
                return new JsonResponse([
                    'error' => [
                        'code' => 'node_not_found',
                        'message' => 'Không tìm thấy máy chủ node tương ứng.',
                    ],
                ], 404, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            $request->attributes->set('px_node', $node);
        }

        return $next($request);
    }
}
