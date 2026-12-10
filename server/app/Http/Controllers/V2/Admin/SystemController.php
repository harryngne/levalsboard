<?php

declare(strict_types=1);

namespace App\Http\Controllers\V2\Admin;

use App\Core\SessionBag;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\QueueActionRequest;
use App\Http\Resources\FailedJobResource;
use App\Http\Resources\JobResource;
use App\Services\QueueMonitorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Throwable;

/**
 * Bộ điều khiển Quản trị V2 cho Hệ thống, Giám sát Hàng đợi (Horizon / Database) và Bộ lập lịch định kỳ.
 */
class SystemController extends Controller
{
    public function __construct(
        protected QueueMonitorService $monitor,
    ) {
    }

    /**
     * Lấy toàn bộ bức tranh trạng thái hệ thống, Horizon, bộ lập lịch, WebSocket, workload và supervisors.
     */
    public function status(Request $request): JsonResponse
    {
        if ($denied = $this->guardAdmin($request)) {
            return $denied;
        }

        return $this->json($this->monitor->getOverview());
    }

    /**
     * Lấy riêng các chỉ số thống kê hàng đợi (`stats`).
     */
    public function queueStats(Request $request): JsonResponse
    {
        if ($denied = $this->guardAdmin($request)) {
            return $denied;
        }

        $overview = $this->monitor->getOverview();
        return $this->json([
            'driver' => $overview['driver'],
            'horizon_active' => $overview['horizon_active'],
            'horizon_paused' => $overview['horizon_paused'],
            'stats' => $overview['stats'],
        ]);
    }

    /**
     * Lấy danh sách tải công việc hiện tại trên từng hàng đợi (`workload`).
     */
    public function workload(Request $request): JsonResponse
    {
        if ($denied = $this->guardAdmin($request)) {
            return $denied;
        }

        $overview = $this->monitor->getOverview();
        return $this->json([
            'items' => $overview['workload'],
            'workload' => $overview['workload'],
        ]);
    }

    /**
     * Lấy danh sách các tiến trình giám sát worker (`supervisors`).
     */
    public function supervisors(Request $request): JsonResponse
    {
        if ($denied = $this->guardAdmin($request)) {
            return $denied;
        }

        $overview = $this->monitor->getOverview();
        return $this->json([
            'items' => $overview['supervisors'],
            'supervisors' => $overview['supervisors'],
        ]);
    }

    /**
     * Truy vấn danh sách job phân trang theo thẻ (`pending`, `recent`, `failed`, `mail`).
     */
    public function jobs(Request $request): JsonResponse
    {
        if ($denied = $this->guardAdmin($request)) {
            return $denied;
        }

        $payload = $this->mergedInput($request);
        $tab = strtolower(trim((string)($payload['tab'] ?? $request->query('tab', 'pending'))));
        if (!in_array($tab, ['pending', 'recent', 'failed', 'mail'], true)) {
            $tab = 'pending';
        }

        $page = max(1, (int)($payload['page'] ?? $request->query('page', 1)));
        $perPage = max(1, min(100, (int)($payload['per_page'] ?? $request->query('per_page', 20))));
        $queue = trim((string)($payload['queue'] ?? $request->query('queue', '')));

        $result = $this->monitor->getJobs($tab, $page, $perPage, $queue);

        $formattedItems = array_map(
            static fn(array $row) => $tab === 'failed'
                ? (new FailedJobResource($row))->resolve($request)
                : (new JobResource($row))->resolve($request),
            $result['items']
        );

        return $this->json([
            'items' => $formattedItems,
            'total' => $result['total'],
            'page' => $result['page'],
            'per_page' => $result['per_page'],
            'tab' => $tab,
        ]);
    }

    /**
     * Thực thi thao tác quản trị hàng đợi (thử lại, xoá job lỗi, tạm dừng/tiếp tục Horizon, gửi job kiểm tra, chạy vpnTick).
     */
    public function action(Request $request): JsonResponse
    {
        if ($denied = $this->guardAdmin($request)) {
            return $denied;
        }

        $data = $this->mergedInput($request);
        $validator = Validator::make($data, [
            'action' => ['required', 'string', 'in:' . implode(',', QueueActionRequest::ALLOWED_ACTIONS)],
            'id' => ['nullable'],
        ]);

        if ($validator->fails()) {
            return $this->jsonError($validator->errors()->first(), 422, 'validation_error');
        }

        $act = (string)$data['action'];
        $id = $data['id'] ?? null;

        try {
            switch ($act) {
                case 'retry':
                    if ($id === null || $id === '') {
                        throw new InvalidArgumentException('Thiếu ID job cần thử lại.');
                    }
                    $this->monitor->retryFailed($id);
                    $msg = 'Đã đưa job vào hàng đợi để thử lại.';
                    break;

                case 'retry_all':
                    $this->monitor->retryAllFailed();
                    $msg = 'Đã đưa toàn bộ job lỗi vào hàng đợi để chạy lại.';
                    break;

                case 'delete_failed':
                    if ($id === null || $id === '') {
                        throw new InvalidArgumentException('Thiếu ID bản ghi lỗi cần xoá.');
                    }
                    $this->monitor->deleteFailed($id);
                    $msg = 'Đã xoá bản ghi job bị lỗi.';
                    break;

                case 'flush_failed':
                    $this->monitor->flushFailed();
                    $msg = 'Đã xoá sạch danh sách job bị lỗi.';
                    break;

                case 'delete_pending':
                    if ($id === null || $id === '') {
                        throw new InvalidArgumentException('Thiếu ID job đang chờ cần xoá.');
                    }
                    $this->monitor->deletePending($id);
                    $msg = 'Đã xoá job khỏi hàng đợi chờ.';
                    break;

                case 'pause_horizon':
                    $this->monitor->pauseHorizon();
                    $msg = 'Đã gửi lệnh tạm dừng Laravel Horizon.';
                    break;

                case 'continue_horizon':
                    $this->monitor->continueHorizon();
                    $msg = 'Đã gửi lệnh tiếp tục chạy Laravel Horizon.';
                    break;

                case 'test_job':
                    $this->monitor->dispatchTestJob();
                    $msg = 'Đã đẩy SystemHealthJob vào hàng đợi kiểm tra.';
                    break;

                case 'run_tick':
                    $tasks = $this->monitor->runTickNow();
                    $summary = !empty($tasks) ? ' (' . implode(', ', $tasks) . ')' : '';
                    $msg = 'Đã thực thi chu kỳ định kỳ vpnTick' . $summary . '.';
                    break;

                case 'retry_mail':
                    $this->monitor->retryMail((int)$id);
                    $msg = 'Đã đưa thư vào hàng đợi gửi lại.';
                    break;

                case 'clear_sent_mail':
                case 'clear_mail_sent':
                    $deleted = $this->monitor->clearSentMail();
                    $msg = "Đã dọn {$deleted} thư đã gửi khỏi hàng đợi.";
                    break;

                default:
                    throw new InvalidArgumentException('Thao tác không hợp lệ.');
            }

            if (function_exists('adminLog')) {
                adminLog('queue_' . $act, $id !== null ? (string)$id : '');
            }

            return $this->json([
                'ok' => true,
                'message' => function_exists('srvT') ? srvT($msg) : $msg,
            ]);
        } catch (InvalidArgumentException $e) {
            return $this->jsonError($e->getMessage(), 422, 'invalid_argument');
        } catch (Throwable $e) {
            report($e);
            return $this->jsonError('Không thực hiện được thao tác hàng đợi: ' . $e->getMessage(), 500, 'queue_action_failed');
        }
    }

    /**
     * Levals PanelOTA™: lấy toàn cảnh phiên bản hiện tại, bản mới trên GitHub, trạng thái tiến trình và danh sách sao lưu.
     */
    public function otaInfo(Request $request): JsonResponse
    {
        if ($denied = $this->guardOwner($request)) {
            return $denied;
        }
        $in = $this->mergedInput($request);
        $force = !empty($in['refresh']) || !empty($request->query('refresh'));
        $ota = app(\App\Services\PanelOtaService::class);
        return $this->json($ota->getOverview($force));
    }

    /**
     * Levals PanelOTA™: lấy nhanh tiến độ 0% → 100% và luồng log trực tiếp (tự dọn OPcache của worker PHP-FPM khi hoàn tất).
     */
    public function otaStatus(Request $request): JsonResponse
    {
        if ($denied = $this->guardOwner($request)) {
            return $denied;
        }
        static $lastOpcacheFlushAt = 0;
        $ota = app(\App\Services\PanelOtaService::class);
        $st = $ota->getStatus();
        $fin = (int)($st['finished_at'] ?? 0);
        if (($st['state'] ?? '') === 'done' && $fin > $lastOpcacheFlushAt) {
            $lastOpcacheFlushAt = $fin;
            if (function_exists('opcache_reset')) {
                @opcache_reset();
            }
        }
        return $this->json($st);
    }

    /**
     * Levals PanelOTA™: kích hoạt cập nhật Panel từ xa ở nền.
     */
    public function otaStart(Request $request): JsonResponse
    {
        if ($denied = $this->guardOwner($request)) {
            return $denied;
        }
        try {
            $in = $this->mergedInput($request);
            $ota = app(\App\Services\PanelOtaService::class);
            $status = $ota->startUpdate(!empty($in['force']));
            if (function_exists('adminLog')) {
                adminLog('panel_ota', 'cập nhật panel lên v' . ($status['target_version'] ?? 'latest'));
            }
            return $this->json(['ok' => true, 'status' => $status]);
        } catch (Throwable $e) {
            return $this->jsonError($e->getMessage(), 422, 'ota_start_failed');
        }
    }

    /**
     * Levals PanelOTA™: khôi phục (Rollback) Panel về một bản sao lưu trước đó.
     */
    public function otaRollback(Request $request): JsonResponse
    {
        if ($denied = $this->guardOwner($request)) {
            return $denied;
        }
        try {
            $in = $this->mergedInput($request);
            $backupId = trim((string)($in['backup_id'] ?? ''));
            if ($backupId === '') {
                return $this->jsonError('Thiếu mã bản sao lưu cần khôi phục.', 422, 'missing_backup');
            }
            $ota = app(\App\Services\PanelOtaService::class);
            $status = $ota->startRollback($backupId);
            if (function_exists('adminLog')) {
                adminLog('panel_ota_rollback', $backupId);
            }
            return $this->json(['ok' => true, 'status' => $status]);
        } catch (Throwable $e) {
            return $this->jsonError($e->getMessage(), 422, 'ota_rollback_failed');
        }
    }

    /**
     * Levals PanelOTA™: lưu cấu hình kho nguồn / nhánh / GitHub Read Token đã mã hoá.
     */
    public function otaConfig(Request $request): JsonResponse
    {
        if ($denied = $this->guardOwner($request)) {
            return $denied;
        }
        try {
            $in = $this->mergedInput($request);
            $ota = app(\App\Services\PanelOtaService::class);
            $ota->saveConfig($in);
            if (function_exists('adminLog')) {
                adminLog('panel_ota_cfg', 'cập nhật cấu hình PanelOTA');
            }
            return $this->json($ota->getOverview(true));
        } catch (Throwable $e) {
            return $this->jsonError($e->getMessage(), 422, 'ota_config_failed');
        }
    }

    /**
     * Chỉ chủ trang (`vpnOwner()`) mới được phép cập nhật / khôi phục mã nguồn Panel.
     */
    protected function guardOwner(Request $request): ?JsonResponse
    {
        if ($denied = $this->guardAdmin($request)) {
            return $denied;
        }
        if (function_exists('vpnOwner') && !vpnOwner()) {
            return $this->jsonError('Chỉ chủ trang mới được phép cập nhật hoặc khôi phục mã nguồn Panel.', 403, 'owner_required');
        }
        return null;
    }

    /**
     * Đảm bảo người gọi đang có phiên Quản trị viên hợp lệ.
     */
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
     * Hợp nhất dữ liệu đầu vào từ cả Request Laravel lẫn biến toàn cục `input()` của lõi REST.
     *
     * @return array<string, mixed>
     */
    protected function mergedInput(Request $request): array
    {
        $coreIn = function_exists('input') ? input() : [];
        return array_replace($request->all(), is_array($coreIn) ? $coreIn : []);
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
