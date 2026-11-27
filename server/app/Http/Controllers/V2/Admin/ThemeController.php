<?php

declare(strict_types=1);

namespace App\Http\Controllers\V2\Admin;

use App\Core\SessionBag;
use App\Http\Controllers\Controller;
use App\Services\LandingService;
use App\Services\ThemeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Throwable;

/**
 * Bộ điều khiển Quản trị V2 quản lý Giao diện Trang giới thiệu (`pt_landing_cfg` + `landing_meta`)
 * và Giao diện Cổng khách hàng (`pt_portal_ui`).
 */
class ThemeController extends Controller
{
    public function __construct(
        protected LandingService $landingService,
        protected ThemeService $themeService,
    ) {
    }

    /**
     * Trả về cấu hình hiện tại của `landing_cfg`, `portal_ui` và `landing_meta` (cùng bí danh `meta` cho giao diện).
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
                if (!empty($savedUi['accent']) && preg_match('/^#[0-9a-fA-F]{6}$/', (string)$savedUi['accent'])) {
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
        }
        if ($target === 'portal' || $target === 'all') {
            $uiDef = $this->themeService->reset();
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
     * Dựng dữ liệu phản hồi đầy đủ gồm `landing_cfg`, `portal_ui`, `landing_meta` và `meta`.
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
                if ($h !== '' && preg_match('/^[a-z0-9.-]{3,190}$/', $h)) {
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
            if ($acc !== '' && !preg_match('/^#[0-9a-fA-F]{6}$/', $acc)) {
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
