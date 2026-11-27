<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware nhận diện ngôn ngữ giao diện của người dùng qua header `X-Lang`, cookie `ll_lang` hoặc `Accept-Language`,
 * đồng bộ cho cả Laravel Locale lẫn bộ dịch máy chủ `srvT()`.
 */
class Language
{
    private const SUPPORTED = ['vi', 'en', 'zh'];

    public function handle(Request $request, Closure $next): Response
    {
        $lang = function_exists('uiLang') ? uiLang($request) : $this->detect($request);
        if (!in_array($lang, self::SUPPORTED, true)) {
            $lang = 'vi';
        }

        $GLOBALS['__lang'] = $lang;
        app()->setLocale($lang);

        $response = $next($request);
        $existingVary = (string)$response->headers->get('Vary', '');
        $mergedVary = trim(($existingVary !== '' ? $existingVary . ', ' : '') . 'Accept-Language, X-Lang', ', ');
        $response->headers->set('Vary', $mergedVary);

        return $response;
    }

    /**
     * Dò ngôn ngữ dự phòng khi hàm `uiLang` chưa nạp.
     */
    protected function detect(Request $request): string
    {
        $fromHeader = strtolower(trim((string)$request->headers->get('X-Lang', '')));
        if (in_array($fromHeader, self::SUPPORTED, true)) {
            return $fromHeader;
        }

        $fromCookie = strtolower(trim((string)$request->cookies->get('ll_lang', '')));
        if (in_array($fromCookie, self::SUPPORTED, true)) {
            return $fromCookie;
        }

        $accept = strtolower((string)$request->headers->get('Accept-Language', ''));
        if (str_contains($accept, 'zh')) {
            return 'zh';
        }
        if (str_contains($accept, 'en') && !str_contains($accept, 'vi')) {
            return 'en';
        }
        return 'vi';
    }
}
