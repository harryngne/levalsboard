<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Plugin\PluginConfigService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

/**
 * Lớp điều khiển cơ sở dành cho các bộ điều khiển nằm bên trong các gói Plugin (`Plugin\{Studly}\Controllers\*`).
 * Hỗ trợ tự động suy luận mã plugin và truy xuất cấu hình đã giải mã của plugin đó.
 */
abstract class PluginController extends Controller
{
    /** Mã định danh plugin (có thể ghi đè tường minh ở lớp con, nếu để null sẽ tự suy ra từ namespace) */
    protected ?string $pluginCode = null;

    /** Bộ nhớ đệm cấu hình trong phạm vi đối tượng controller */
    private ?array $resolvedConfig = null;

    /**
     * Lấy mã định danh `snake_case` của plugin sở hữu controller này.
     */
    public function getPluginCode(): string
    {
        if ($this->pluginCode !== null && $this->pluginCode !== '') {
            return $this->pluginCode;
        }

        $parts = explode('\\', static::class);
        if (($parts[0] ?? '') === 'Plugin' && !empty($parts[1])) {
            return $this->pluginCode = Str::snake($parts[1]);
        }

        return $this->pluginCode = Str::snake(class_basename(static::class));
    }

    /**
     * Lấy toàn bộ mảng cấu hình đã giải mã của plugin hoặc lấy một khoá cụ thể.
     */
    public function getConfig(?string $key = null, mixed $default = null): mixed
    {
        if ($this->resolvedConfig === null) {
            /** @var PluginConfigService $service */
            $service = app(PluginConfigService::class);
            $this->resolvedConfig = $service->getResolvedValues($this->getPluginCode());
        }

        if ($key === null) {
            return $this->resolvedConfig;
        }

        return data_get($this->resolvedConfig, $key, $default);
    }

    /**
     * Trả về phản hồi JSON thành công chuẩn hoá.
     */
    protected function jsonSuccess(mixed $data = null, string $message = 'OK', int $status = 200): JsonResponse
    {
        $payload = ['ok' => true, 'message' => $message];
        if ($data !== null) {
            $payload['data'] = $data;
        }
        return new JsonResponse($payload, $status, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Trả về phản hồi JSON báo lỗi chuẩn hoá.
     */
    protected function jsonError(string $message, int $status = 400, string $code = 'plugin_error'): JsonResponse
    {
        return new JsonResponse([
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ], $status, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
