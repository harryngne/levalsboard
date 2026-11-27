<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Plugin\InterceptResponseException;
use App\Services\Plugin\PluginManager;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware nạp các plugin đang bật cho mỗi yêu cầu HTTP (an toàn với Octane)
 * và bắt ngoại lệ `InterceptResponseException` khi plugin chủ động ngắt sớm luồng xử lý.
 */
class InitializePlugins
{
    public function __construct(
        protected PluginManager $pluginManager,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $this->pluginManager->initializeEnabledPlugins();

        try {
            return $next($request);
        } catch (InterceptResponseException $e) {
            return $e->getResponse();
        }
    }
}
