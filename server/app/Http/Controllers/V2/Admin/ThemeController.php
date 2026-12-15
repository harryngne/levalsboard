<?php

declare(strict_types=1);

namespace App\Http\Controllers\V2\Admin;

use App\Core\SessionBag;
use App\Http\Controllers\Controller;
use App\Services\LandingService;
use App\Services\ThemePackageService;
use App\Services\ThemeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Bộ điều khiển Quản trị V2 quản lý toàn diện:
 *  - Visual Builder cho Trang giới thiệu (`pt_landing_cfg` + `landing_meta`)
 *  - Visual Studio cho Cổng khách hàng (`pt_portal_ui`)
 *  - Trình quản lý & Cập nhật Gói Giao Diện kiểu Xboard / Plugin / ZIP / GitHub (`ThemePackageService`).
 */
class ThemeController extends Controller
{
    public function __construct(
        protected LandingService $landingService,
        protected ThemeService $themeService,
        protected ThemePackageService $themePackageService,
    ) {
    }

    /**
     * Trả về cấu hình hiện tại của `landing_cfg`, `portal_ui`, `landing_meta`, `meta` cùng danh sách `themes` và `active_theme`.
     */
    public function show(Request $request): JsonResponse
    {
        if ($denied = $this->guardAdmin($request)) {
            return $denied;
        }

        return $this->json($this->buildStatePayload());
    }

    /**
     * Kiểm tra tính hợp lệ, làm sạch bảo mật và lưu đồng bộ cả `landing_cfg`, `portal_ui` lẫn `landing_meta`.
     */
    public function save(Request $request): JsonResponse
    {
        if ($denied = $this->guardAdmin($request)) {
            return $denied;
        }

        $payload = $this->mergedInput($request);

        try {
            if (isset($payload['landing_cfg']) && is_array($payload['landing_cfg'])) {
                $this->landingService->save($payload['landing_cfg']);
            }

            if (isset($payload['portal_ui']) && is_array($payload['portal_ui'])) {
                $savedUi = $this->themeService->save($payload['portal_ui']);
                if (!empty($savedUi['accent']) && preg_match('/^#[0-9a-fA-F]{6}$/D', (string)$savedUi['accent'])) {
                    $this->saveSingleSetting('pt_accent', (string)$savedUi['accent']);
                }
            }

            // Chấp nhận đồng thời cả cấu trúc `landing_meta` (pt_*) và `meta` từ giao diện AppearancePanel
            $metaIn = [];
            if (isset($payload['landing_meta']) && is_array($payload['landing_meta'])) {
                $metaIn = array_replace($metaIn, $payload['landing_meta']);
            }
            if (isset($payload['meta']) && is_array($payload['meta'])) {
                $metaIn = array_replace($metaIn, $payload['meta']);
            }

            if (!empty($metaIn)) {
                $this->saveLandingMeta($metaIn);
            }

            if (function_exists('adminLog')) {
                adminLog('theme_save', 'landing_cfg + portal_ui');
            }

            return $this->json($this->buildStatePayload() + [
                'ok' => true,
                'message' => function_exists('srvT')
                    ? srvT('Đã lưu cấu hình nội dung & giao diện.')
                    : 'Đã lưu cấu hình nội dung & giao diện.',
            ]);
        } catch (InvalidArgumentException $e) {
            return $this->jsonError($e->getMessage(), 422, 'validation_error');
        } catch (Throwable $e) {
            report($e);
            return $this->jsonError('Lỗi khi lưu cấu hình giao diện.', 500, 'server_error');
        }
    }

    /**
     * Khôi phục mặc định cho riêng trang giới thiệu (`landing`), cổng khách (`portal`) hoặc toàn bộ (`all`).
     */
    public function reset(Request $request): JsonResponse
    {
        if ($denied = $this->guardAdmin($request)) {
            return $denied;
        }

        $payload = $this->mergedInput($request);
        $target = strtolower(trim((string)($payload['target'] ?? 'all')));
        if (!in_array($target, ['landing', 'portal', 'all'], true)) {
            $target = 'all';
        }

        if ($target === 'landing' || $target === 'all') {
            $this->landingService->reset();
            $this->saveSingleSetting(ThemePackageService::ACTIVE_LANDING_KEY, ThemePackageService::DEFAULT_THEME_CODE);
        }
        if ($target === 'portal' || $target === 'all') {
            $uiDef = $this->themeService->reset();
            $this->saveSingleSetting(ThemePackageService::STANDALONE_KEY, '');
            $this->saveSingleSetting(ThemePackageService::ACTIVE_PORTAL_KEY, ThemePackageService::DEFAULT_THEME_CODE);
            if (!empty($uiDef['accent'])) {
                $this->saveSingleSetting('pt_accent', (string)$uiDef['accent']);
            }
        }

        if (function_exists('adminLog')) {
            adminLog('theme_reset', $target);
        }

        $msg = match ($target) {
            'landing' => 'Đã khôi phục mặc định cho trang Landing.',
            'portal' => 'Đã khôi phục mặc định cho giao diện Cổng khách.',
            default => 'Đã khôi phục toàn bộ cấu hình giao diện về mặc định.',
        };

        return $this->json($this->buildStatePayload() + [
            'ok' => true,
            'message' => function_exists('srvT') ? srvT($msg) : $msg,
        ]);
    }

    /**
     * Liệt kê toàn bộ gói giao diện từ cả 3 nguồn (`builtin`, `plugin`, `custom`) và trạng thái kích hoạt.
     */
    public function listPackages(Request $request): JsonResponse
    {
        if ($denied = $this->guardAdmin($request)) {
            return $denied;
        }

        $themes = $this->themePackageService->listThemes();
        $active = $this->themePackageService->getActiveState();

        return $this->json([
            'ok' => true,
            'themes' => $themes,
            'items' => $themes,
            'active_theme' => $active,
        ]);
    }

    /**
     * Kích hoạt một gói giao diện cho `portal`, `landing` hoặc đồng thời cả hai (`both`).
     */
    public function activatePackage(Request $request): JsonResponse
    {
        if ($denied = $this->guardAdmin($request)) {
            return $denied;
        }

        $payload = $this->mergedInput($request);
        $code = strtolower(trim((string)($payload['code'] ?? '')));
        $target = strtolower(trim((string)($payload['target'] ?? 'both')));
        if ($target === '') {
            $target = 'both';
        }

        if ($code === '') {
            return $this->jsonError('Vui lòng chọn mã gói giao diện cần kích hoạt.', 422, 'missing_code');
        }

        try {
            $res = $this->themePackageService->activate($code, $target);
            if (function_exists('adminLog')) {
                adminLog('theme_activate', $code . ':' . $target);
            }

            $themeName = (string)($res['theme']['name'] ?? $code);
            return $this->json($this->buildStatePayload() + [
                'ok' => true,
                'item' => $res['theme'] ?? null,
                'message' => "Đã kích hoạt giao diện '{$themeName}'.",
            ]);
        } catch (InvalidArgumentException $e) {
            return $this->jsonError($e->getMessage(), 422, 'validation_error');
        } catch (RuntimeException $e) {
            return $this->jsonError($e->getMessage(), 400, 'theme_error');
        } catch (Throwable $e) {
            report($e);
            return $this->jsonError('Không thể kích hoạt gói giao diện.', 500, 'server_error');
        }
    }

    /**
     * Lưu cấu hình nhanh kiểu Xboard (`configs` -> `pt_theme_cfg_<code>`) cho một gói giao diện.
     */
    public function savePackageConfig(Request $request): JsonResponse
    {
        if ($denied = $this->guardAdmin($request)) {
            return $denied;
        }

        $payload = $this->mergedInput($request);
        $code = strtolower(trim((string)($payload['code'] ?? '')));
        if ($code === '') {
            return $this->jsonError('Mã gói giao diện không hợp lệ.', 422, 'missing_code');
        }

        $values = $payload['config'] ?? $payload['values'] ?? $payload['config_values'] ?? [];
        if (is_string($values)) {
            $values = json_decode($values, true) ?: [];
        }
        if (!is_array($values)) {
            return $this->jsonError('Dữ liệu cấu hình giao diện không hợp lệ.', 422, 'invalid_config');
        }

        try {
            $savedValues = $this->themePackageService->saveThemeConfig($code, $values);
            if (function_exists('adminLog')) {
                adminLog('theme_pkg_config', $code);
            }

            return $this->json($this->buildStatePayload() + [
                'ok' => true,
                'code' => $code,
                'config_values' => $savedValues,
                'message' => "Đã lưu cấu hình cho giao diện '{$code}'.",
            ]);
        } catch (InvalidArgumentException $e) {
            return $this->jsonError($e->getMessage(), 422, 'validation_error');
        } catch (RuntimeException $e) {
            return $this->jsonError($e->getMessage(), 400, 'theme_error');
        } catch (Throwable $e) {
            report($e);
            return $this->jsonError('Không thể lưu cấu hình gói giao diện.', 500, 'server_error');
        }
    }

    /**
     * Tải lên gói giao diện định dạng `.zip` (tối đa 25 MB), kiểm duyệt bảo mật và cài vào `storage/theme/<code>`.
     */
    public function uploadPackage(Request $request): JsonResponse
    {
        if ($denied = $this->guardAdmin($request)) {
            return $denied;
        }

        $file = $request->file('file') ?? $request->file('theme');
        if (is_array($file)) {
            $file = $file[0] ?? null;
        }
        if (!$file || !$file->isValid()) {
            return $this->jsonError('Vui lòng chọn tệp nén .zip của gói giao diện để tải lên.', 422, 'missing_file');
        }

        $ext = strtolower((string)$file->getClientOriginalExtension());
        if ($ext !== 'zip') {
            return $this->jsonError('Chỉ chấp nhận gói giao diện định dạng .zip.', 422, 'invalid_extension');
        }

        try {
            $item = $this->themePackageService->installFromZip((string)$file->getRealPath());
            if (function_exists('adminLog')) {
                adminLog('theme_upload', (string)($item['code'] ?? ''));
            }

            return $this->json($this->buildStatePayload() + [
                'ok' => true,
                'item' => $item,
                'theme' => $item,
                'message' => "Đã cài đặt gói giao diện '" . ($item['name'] ?? $item['code'] ?? '') . "' thành công.",
            ]);
        } catch (InvalidArgumentException $e) {
            return $this->jsonError($e->getMessage(), 422, 'invalid_package');
        } catch (RuntimeException $e) {
            return $this->jsonError($e->getMessage(), 400, 'upload_error');
        } catch (Throwable $e) {
            report($e);
            return $this->jsonError('Lỗi khi giải nén gói giao diện.', 500, 'server_error');
        }
    }

    /**
     * Cài đặt mới hoặc cập nhật 1 chạm gói giao diện từ kho GitHub (`owner/repo`) hoặc URL HTTPS trực tiếp.
     */
    public function installFromUrl(Request $request): JsonResponse
    {
        if ($denied = $this->guardAdmin($request)) {
            return $denied;
        }

        $payload = $this->mergedInput($request);
        $url = trim((string)($payload['url'] ?? ''));
        $code = trim((string)($payload['code'] ?? ''));

        try {
            $item = $this->themePackageService->installOrUpdateFromUrl($url, $code !== '' ? $code : null);
            if (function_exists('adminLog')) {
                adminLog('theme_install_url', (string)($item['code'] ?? $url));
            }

            return $this->json($this->buildStatePayload() + [
                'ok' => true,
                'item' => $item,
                'theme' => $item,
                'message' => "Đã tải và cập nhật giao diện '" . ($item['name'] ?? $item['code'] ?? '') . "' thành công.",
            ]);
        } catch (InvalidArgumentException $e) {
            return $this->jsonError($e->getMessage(), 422, 'invalid_url');
        } catch (RuntimeException $e) {
            return $this->jsonError($e->getMessage(), 400, 'download_error');
        } catch (Throwable $e) {
            report($e);
            return $this->jsonError('Không thể tải gói giao diện từ đường dẫn chỉ định.', 500, 'server_error');
        }
    }

    /**
     * Đóng gói cấu hình `portal_ui` + `landing_cfg` hiện tại thành tệp `.zip` chuẩn Levals Theme Pack để sao lưu / chia sẻ.
     */
    public function exportPackage(Request $request): JsonResponse
    {
        if ($denied = $this->guardAdmin($request)) {
            return $denied;
        }

        $payload = $this->mergedInput($request);

        try {
            $exported = $this->themePackageService->exportCurrentAsZip([
                'code' => $payload['code'] ?? 'custom_studio_theme',
                'name' => $payload['name'] ?? 'Giao diện Tuỳ chỉnh',
                'version' => $payload['version'] ?? '1.0.0',
                'author' => $payload['author'] ?? 'Levals Studio',
                'description' => $payload['description'] ?? '',
                'update_url' => $payload['update_url'] ?? '',
            ]);

            if (function_exists('adminLog')) {
                adminLog('theme_export', (string)$exported['code']);
            }

            return $this->json([
                'ok' => true,
                'filename' => $exported['filename'],
                'zip_base64' => $exported['zip_base64'],
                'code' => $exported['code'],
                'message' => 'Đã đóng gói giao diện hiện tại thành tệp .zip.',
            ]);
        } catch (InvalidArgumentException $e) {
            return $this->jsonError($e->getMessage(), 422, 'validation_error');
        } catch (Throwable $e) {
            report($e);
            return $this->jsonError('Không thể xuất gói giao diện.', 500, 'server_error');
        }
    }

    /**
     * Xoá một gói giao diện tự cài khỏi `storage/theme/<code>`.
     */
    public function deletePackage(Request $request): JsonResponse
    {
        if ($denied = $this->guardAdmin($request)) {
            return $denied;
        }

        $payload = $this->mergedInput($request);
        $code = strtolower(trim((string)($payload['code'] ?? $request->query('code', ''))));
        if ($code === '') {
            return $this->jsonError('Mã gói giao diện không hợp lệ.', 422, 'missing_code');
        }

        try {
            $this->themePackageService->deleteTheme($code);
            if (function_exists('adminLog')) {
                adminLog('theme_delete', $code);
            }

            return $this->json($this->buildStatePayload() + [
                'ok' => true,
                'code' => $code,
                'message' => "Đã xoá gói giao diện '{$code}'.",
            ]);
        } catch (InvalidArgumentException $e) {
            return $this->jsonError($e->getMessage(), 422, 'validation_error');
        } catch (RuntimeException $e) {
            return $this->jsonError($e->getMessage(), 400, 'theme_error');
        } catch (Throwable $e) {
            report($e);
            return $this->jsonError('Không thể xoá gói giao diện.', 500, 'server_error');
        }
    }

    /**
     * Dựng dữ liệu phản hồi đầy đủ gồm `landing_cfg`, `portal_ui`, `landing_meta`, `meta`, `themes` và `active_theme`.
     *
     * @return array<string, mixed>
     */
    protected function buildStatePayload(): array
    {
        $landingCfg = $this->landingService->get();
        $portalUi = $this->themeService->get();

        $hosts = $this->readSetting('pt_landing_hosts', '');
        $title = $this->readSetting('pt_landing_title', '');
        $sub = $this->readSetting('pt_landing_sub', '');
        $plansFlag = $this->readSetting('pt_landing_plans', '1') !== '0';
        $faq = $this->readSetting('pt_landing_faq', '');
        $accent = $this->readSetting('pt_accent', (string)($portalUi['accent'] ?? '#4f46e5'));

        $plans = $this->loadPlansList();
        $landingUrl = function_exists('ptLandingHosts') && !empty(ptLandingHosts()) && function_exists('ptLandingUrl')
            ? ptLandingUrl()
            : '';
        $portalUrl = function_exists('ptHost') && ptHost() !== '' && function_exists('ptDashUrl')
            ? ptDashUrl()
            : '/';

        $landingMeta = [
            'pt_landing_hosts' => $hosts,
            'pt_landing_title' => $title,
            'pt_landing_sub' => $sub,
            'pt_landing_plans' => $plansFlag ? '1' : '0',
            'pt_landing_faq' => $faq,
            'pt_accent' => $accent,
            'plans' => $plans,
            'landing_url' => $landingUrl,
            'portal_url' => $portalUrl,
        ];

        $uiMeta = [
            'landing_hosts' => $hosts,
            'landing_title' => $title,
            'landing_sub' => $sub,
            'landing_plans' => $plansFlag,
            'landing_faq' => $faq,
            'accent' => $accent !== '' ? $accent : (string)($portalUi['accent'] ?? '#4f46e5'),
            'landing_url' => $landingUrl,
            'portal_url' => $portalUrl,
            'plans' => $plans,
        ];

        return [
            'landing_cfg' => $landingCfg,
            'portal_ui' => $portalUi,
            'landing_meta' => $landingMeta,
            'meta' => $uiMeta,
            'themes' => $this->themePackageService->listThemes(),
            'active_theme' => $this->themePackageService->getActiveState(),
        ];
    }

    /**
     * Lưu các khoá metadata của trang giới thiệu vào bảng `settings`.
     *
     * @param array<string, mixed> $meta
     */
    protected function saveLandingMeta(array $meta): void
    {
        if (array_key_exists('pt_landing_hosts', $meta) || array_key_exists('landing_hosts', $meta)) {
            $rawHosts = (string)($meta['pt_landing_hosts'] ?? $meta['landing_hosts'] ?? '');
            $cleanHosts = [];
            foreach (explode(',', $rawHosts) as $h) {
                $h = strtolower(trim(preg_replace('#^https?://|/.*$#', '', trim($h)) ?? ''));
                if ($h !== '' && preg_match('/^[a-z0-9.-]{3,190}$/D', $h)) {
                    $cleanHosts[] = $h;
                }
            }
            $this->saveSingleSetting('pt_landing_hosts', implode(', ', array_values(array_unique($cleanHosts))));
        }

        if (array_key_exists('pt_landing_title', $meta) || array_key_exists('landing_title', $meta)) {
            $val = LandingService::cleanText($meta['pt_landing_title'] ?? $meta['landing_title'] ?? '', 120);
            $this->saveSingleSetting('pt_landing_title', $val);
        }

        if (array_key_exists('pt_landing_sub', $meta) || array_key_exists('landing_sub', $meta)) {
            $val = LandingService::cleanText($meta['pt_landing_sub'] ?? $meta['landing_sub'] ?? '', 300);
            $this->saveSingleSetting('pt_landing_sub', $val);
        }

        if (array_key_exists('pt_landing_plans', $meta) || array_key_exists('landing_plans', $meta)) {
            $rawFlag = $meta['pt_landing_plans'] ?? $meta['landing_plans'];
            $boolFlag = LandingService::toBool($rawFlag);
            $this->saveSingleSetting('pt_landing_plans', $boolFlag ? '1' : '0');
        }

        if (array_key_exists('pt_landing_faq', $meta) || array_key_exists('landing_faq', $meta)) {
            $faq = mb_substr(trim(mb_scrub((string)($meta['pt_landing_faq'] ?? $meta['landing_faq'] ?? ''), 'UTF-8')), 0, 8000);
            $this->saveSingleSetting('pt_landing_faq', $faq);
        }

        if (array_key_exists('pt_accent', $meta) || array_key_exists('accent', $meta)) {
            $acc = trim((string)($meta['pt_accent'] ?? $meta['accent'] ?? ''));
            if ($acc !== '' && !preg_match('/^#[0-9a-fA-F]{6}$/D', $acc)) {
                throw new InvalidArgumentException('Mã màu nhấn phải đúng định dạng #RRGGBB.');
            }
            $this->saveSingleSetting('pt_accent', $acc);
        }
    }

    /**
     * Lấy danh sách rút gọn `{ id, name }` của các gói cước đang bán để chọn gói nổi bật trên Landing.
     *
     * @return array<int, array{id: int, name: string}>
     */
    protected function loadPlansList(): array
    {
        try {
            if (function_exists('ptPlans')) {
                return array_values(array_map(
                    static fn(array $p) => ['id' => (int)$p['id'], 'name' => (string)$p['name']],
                    ptPlans(true)
                ));
            }
            if (Schema::hasTable('pt_plans')) {
                return DB::table('pt_plans')
                    ->orderBy('sort')
                    ->orderBy('id')
                    ->get(['id', 'name'])
                    ->map(static fn($r) => ['id' => (int)$r->id, 'name' => (string)$r->name])
                    ->all();
            }
        } catch (Throwable) {
        }
        return [];
    }

    protected function readSetting(string $key, string $default = ''): string
    {
        try {
            if (function_exists('ptCfg')) {
                return ptCfg($key);
            }
            if (function_exists('setting')) {
                return (string)(setting($key, $default) ?? $default);
            }
        } catch (Throwable) {
        }
        return $default;
    }

    protected function saveSingleSetting(string $key, string $value): void
    {
        if (function_exists('setSetting')) {
            setSetting($key, $value);
            return;
        }
        if (Schema::hasTable('settings')) {
            DB::table('settings')->updateOrInsert(['k' => $key], ['v' => $value]);
        }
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
        if (isset($data['message']) && is_string($data['message']) && function_exists('srvT')) {
            $data['message'] = srvT($data['message']);
        }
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
