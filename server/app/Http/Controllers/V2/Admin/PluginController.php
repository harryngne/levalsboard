<?php

declare(strict_types=1);

namespace App\Http\Controllers\V2\Admin;

use App\Core\SessionBag;
use App\Http\Controllers\Controller;
use App\Http\Resources\PluginResource;
use App\Services\Plugin\PluginConfigService;
use App\Services\Plugin\PluginManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Bộ điều khiển Quản trị V2 quản lý toàn diện các gói Plugin (`plugins-core` & `plugins`):
 * liệt kê, cài đặt, gỡ cài đặt, bật, tắt, nâng cấp, đọc/lưu cấu hình, tải lên `.zip` và xoá gói.
 */
class PluginController extends Controller
{
    public function __construct(
        protected PluginManager $pluginManager,
        protected PluginConfigService $configService,
    ) {
    }

    /**
     * Liệt kê toàn bộ danh sách plugin hiện có kèm phân loại và trạng thái cài đặt.
     */
    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->guardAdmin($request)) {
            return $denied;
        }

        $type = trim((string)$request->query('type', ''));
        $rawList = $this->pluginManager->listAll($type !== '' ? $type : null);
        $items = array_map(static fn(array $p) => (new PluginResource($p))->resolve($request), $rawList);

        $types = [
            ['id' => 'feature', 'label' => 'Tính năng'],
            ['id' => 'theme', 'label' => 'Giao diện'],
            ['id' => 'payment', 'label' => 'Thanh toán'],
            ['id' => 'notify', 'label' => 'Thông báo'],
            ['id' => 'auth', 'label' => 'Bảo mật'],
        ];

        return $this->json([
            'ok' => true,
            'types' => $types,
            'items' => $items,
            'data' => $items,
        ]);
    }

    /**
     * Cài đặt một plugin vào cơ sở dữ liệu `v2_plugins`.
     */
    public function install(Request $request): JsonResponse
    {
        return $this->runLifecycle($request, 'install', function (string $code) {
            $info = $this->pluginManager->install($code);
            return [$info, "Đã cài đặt plugin '{$code}'."];
        });
    }

    /**
     * Gỡ cài đặt plugin khỏi cơ sở dữ liệu `v2_plugins`.
     */
    public function uninstall(Request $request): JsonResponse
    {
        return $this->runLifecycle($request, 'uninstall', function (string $code) {
            $this->pluginManager->uninstall($code);
            return [null, "Đã gỡ cài đặt plugin '{$code}'."];
        });
    }

    /**
     * Bật kích hoạt một plugin.
     */
    public function enable(Request $request): JsonResponse
    {
        return $this->runLifecycle($request, 'enable', function (string $code) {
            $this->pluginManager->enable($code);
            return [$this->pluginManager->findPluginInfo($code), "Đã bật plugin '{$code}'."];
        });
    }

    /**
     * Tắt một plugin đang hoạt động.
     */
    public function disable(Request $request): JsonResponse
    {
        return $this->runLifecycle($request, 'disable', function (string $code) {
            $this->pluginManager->disable($code);
            return [$this->pluginManager->findPluginInfo($code), "Đã tắt plugin '{$code}'."];
        });
    }

    /**
     * Nâng cấp plugin lên phiên bản mới từ tệp `config.json` trên đĩa.
     */
    public function upgrade(Request $request): JsonResponse
    {
        return $this->runLifecycle($request, 'upgrade', function (string $code) {
            $info = $this->pluginManager->update($code);
            return [$info, "Đã nâng cấp plugin '{$code}'."];
        });
    }

    /**
     * Lấy lược đồ cấu hình kèm giá trị hiện tại của một plugin.
     */
    public function getConfig(Request $request): JsonResponse
    {
        if ($denied = $this->guardAdmin($request)) {
            return $denied;
        }

        $code = trim((string)($request->query('code') ?? $this->extractCode($request)));
        if (!$this->pluginManager->isValidCode($code)) {
            return $this->jsonError('Mã plugin không hợp lệ.', 422, 'invalid_code');
        }

        $info = $this->pluginManager->findPluginInfo($code);
        if ($info === null) {
            return $this->jsonError('Không tìm thấy plugin yêu cầu.', 404, 'not_found');
        }

        return $this->json([
            'ok' => true,
            'code' => $code,
            'config' => $info['config'],
            'values' => $info['values'],
        ]);
    }

    /**
     * Cập nhật và lưu cấu hình mới cho một plugin (tự động mã hoá tĩnh các trường password).
     */
    public function updateConfig(Request $request): JsonResponse
    {
        if ($denied = $this->guardAdmin($request)) {
            return $denied;
        }

        $payload = $this->mergedInput($request);
        $code = trim((string)($payload['code'] ?? ''));
        if (!$this->pluginManager->isValidCode($code)) {
            return $this->jsonError('Mã plugin không hợp lệ.', 422, 'invalid_code');
        }

        $values = $payload['config'] ?? $payload['values'] ?? [];
        if (is_string($values)) {
            $values = json_decode($values, true) ?: [];
        }
        if (!is_array($values)) {
            return $this->jsonError('Dữ liệu cấu hình phải là đối tượng hợp lệ.', 422, 'invalid_config');
        }

        try {
            $saved = $this->configService->updateConfig($code, $values);
            $this->pluginManager->initializeEnabledPlugins();

            if (function_exists('adminLog')) {
                adminLog('plugin_config', $code);
            }

            return $this->json([
                'ok' => true,
                'code' => $code,
                'values' => $saved,
                'message' => "Đã lưu cấu hình cho plugin '{$code}'.",
            ]);
        } catch (InvalidArgumentException $e) {
            return $this->jsonError($e->getMessage(), 422, 'validation_error');
        } catch (RuntimeException $e) {
            return $this->jsonError($e->getMessage(), 400, 'plugin_error');
        } catch (Throwable $e) {
            report($e);
            return $this->jsonError('Lỗi khi lưu cấu hình plugin.', 500, 'server_error');
        }
    }

    /**
     * Tải lên gói plugin `.zip` (<= 10 MB), kiểm tra bảo mật ZipSlip và giải nén vào `plugins/`.
     */
    public function upload(Request $request): JsonResponse
    {
        if ($denied = $this->guardAdmin($request)) {
            return $denied;
        }

        $file = $request->file('file') ?? $request->file('plugin');
        if (is_array($file)) {
            $file = $file[0] ?? null;
        }
        if (!$file) {
            return $this->jsonError('Vui lòng chọn tệp nén .zip của plugin để tải lên.', 422, 'missing_file');
        }

        try {
            $info = $this->pluginManager->upload($file);
            if (function_exists('adminLog')) {
                adminLog('plugin_upload', (string)($info['code'] ?? ''));
            }

            return $this->json([
                'ok' => true,
                'item' => new PluginResource($info),
                'message' => 'Đã tải gói plugin lên thành công.',
            ]);
        } catch (InvalidArgumentException $e) {
            return $this->jsonError($e->getMessage(), 422, 'invalid_package');
        } catch (RuntimeException $e) {
            return $this->jsonError($e->getMessage(), 400, 'upload_error');
        } catch (Throwable $e) {
            report($e);
            return $this->jsonError('Không thể giải nén gói plugin.', 500, 'server_error');
        }
    }

    /**
     * Xoá một gói plugin tự cài khỏi thư mục `plugins/` (không cho phép xoá `plugins-core`).
     */
    public function delete(Request $request): JsonResponse
    {
        return $this->runLifecycle($request, 'delete', function (string $code) {
            $this->pluginManager->delete($code);
            return [null, "Đã xoá gói plugin '{$code}'."];
        });
    }

    /**
     * Thực thi dùng chung các thao tác vòng đời plugin kèm kiểm tra quyền, ghi log quản trị và bắt lỗi.
     */
    protected function runLifecycle(Request $request, string $action, callable $callback): JsonResponse
    {
        if ($denied = $this->guardAdmin($request)) {
            return $denied;
        }

        $code = $this->extractCode($request);
        if (!$this->pluginManager->isValidCode($code)) {
            return $this->jsonError('Mã plugin không hợp lệ.', 422, 'invalid_code');
        }

        try {
            [$item, $msg] = $callback($code);
            if (function_exists('adminLog')) {
                adminLog('plugin_' . $action, $code);
            }

            $resp = [
                'ok' => true,
                'code' => $code,
                'message' => $msg,
            ];
            if (is_array($item)) {
                $resp['item'] = (new PluginResource($item))->resolve($request);
            }

            return $this->json($resp);
        } catch (InvalidArgumentException $e) {
            return $this->jsonError($e->getMessage(), 422, 'invalid_argument');
        } catch (RuntimeException $e) {
            return $this->jsonError($e->getMessage(), 400, 'plugin_error');
        } catch (Throwable $e) {
            report($e);
            return $this->jsonError('Thao tác plugin gặp lỗi: ' . $e->getMessage(), 500, 'server_error');
        }
    }

    protected function extractCode(Request $request): string
    {
        $payload = $this->mergedInput($request);
        return trim((string)($payload['code'] ?? $request->query('code', '')));
    }

    /**
     * @return array<string, mixed>
     */
    protected function mergedInput(Request $request): array
    {
        $coreIn = function_exists('input') ? input() : [];
        return array_replace($request->all(), is_array($coreIn) ? $coreIn : []);
    }

    protected function guardAdmin(Request $request): ?JsonResponse
    {
        if ($request->hasSession() && !(($_SESSION ?? null) instanceof SessionBag)) {
            $_SESSION = new SessionBag($request->session());
        }

        if (!empty($GLOBALS['ADMIN_ACTOR'])
            || (function_exists('ptAdminActor') && ptAdminActor() !== null)
            || (function_exists('ptAdminSession') && ptAdminSession($request))
        ) {
            return null;
        }

        return $this->jsonError('Chỉ quản trị viên mới dùng được chức năng này.', 403, 'forbidden');
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function json(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    protected function jsonError(string $msg, int $status = 400, string $code = 'error'): JsonResponse
    {
        $translated = function_exists('srvT') ? srvT($msg) : $msg;
        return new JsonResponse([
            'error' => ['code' => $code, 'message' => $translated],
        ], $status, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
