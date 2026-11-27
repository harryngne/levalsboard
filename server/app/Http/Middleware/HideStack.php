<?php
namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** 2.2.1 · Bớt dấu vết công nghệ trong phản hồi: bỏ cookie XSRF-TOKEN (web dùng mã CSRF riêng), header nhận diện. */
class HideStack
{
    public function handle(Request $request, Closure $next): Response
    {
        $res = $next($request);
        $res->headers->removeCookie('XSRF-TOKEN');
        foreach (['X-Powered-By', 'Server', 'X-Sg-Shell'] as $h) $res->headers->remove($h);
        return $res;
    }
}
