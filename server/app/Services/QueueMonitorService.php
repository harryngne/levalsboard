<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\SendEmailJob;
use App\Jobs\SystemHealthJob;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Dịch vụ giám sát và điều khiển hàng đợi thống nhất:
 *  - Hỗ trợ mượt mà cả chế độ `redis` (Laravel Horizon: JobRepository, MetricsRepository, WorkloadRepository, SupervisorRepository)
 *    lẫn chế độ `database` / `sync` (truy vấn trực tiếp bảng `jobs`, `failed_jobs`, `job_batches`, `pt_mail_queue`).
 *  - Cung cấp các thao tác quản trị: thử lại job lỗi, xoá job, tạm dừng / tiếp tục Horizon, gửi job kiểm tra và chạy vpnTick ngay.
 */
class QueueMonitorService
{
    /** Bộ nhớ đệm kiểm tra kết nối Redis của Horizon trong phạm vi 1 yêu cầu */
    private ?bool $horizonReachable = null;

    /**
     * Kiểm tra gói Laravel Horizon đã được cài đặt và đăng ký vào container hay chưa.
     */
    public function isHorizonInstalled(): bool
    {
        return class_exists(\Laravel\Horizon\Horizon::class)
            && app()->bound(\Laravel\Horizon\Contracts\MasterSupervisorRepository::class);
    }

    /**
     * Kiểm tra hàng đợi đang dùng driver `redis` và Redis của Horizon đang phản hồi bình thường.
     */
    public function isHorizonRedisReachable(): bool
    {
        if ($this->horizonReachable !== null) {
            return $this->horizonReachable;
        }

        if ((string)config('queue.default', 'sync') !== 'redis' || !$this->isHorizonInstalled()) {
            return $this->horizonReachable = false;
        }

        try {
            app(\Laravel\Horizon\Contracts\MasterSupervisorRepository::class)->all();
            return $this->horizonReachable = true;
        } catch (Throwable) {
            return $this->horizonReachable = false;
        }
    }

    /**
     * Trả về bức tranh tổng quan về trạng thái hàng đợi, Horizon, bộ lập lịch định kỳ, WebSocket và danh sách Supervisor.
     *
     * @return array<string, mixed>
     */
    public function getOverview(): array
    {
        $driver = (string)config('queue.default', 'sync');
        $horizonInstalled = $this->isHorizonInstalled();
        $horizonActive = false;
        $horizonPaused = false;
        $pausedMasters = 0;

        $jobsPerMinute = 0.0;
        $pendingJobs = 0;
        $recentJobs = 0;
        $failedJobs = $this->countTable('failed_jobs');
        $processes = 0;
        $maxRuntimeQueue = null;
        $maxThroughputQueue = null;
        $workload = [];
        $supervisors = [];

        if ($this->isHorizonRedisReachable()) {
            try {
                /** @var \Laravel\Horizon\Contracts\MasterSupervisorRepository $masterRepo */
                $masterRepo = app(\Laravel\Horizon\Contracts\MasterSupervisorRepository::class);
                /** @var \Laravel\Horizon\Contracts\SupervisorRepository $supervisorRepo */
                $supervisorRepo = app(\Laravel\Horizon\Contracts\SupervisorRepository::class);
                /** @var \Laravel\Horizon\Contracts\WorkloadRepository $workloadRepo */
                $workloadRepo = app(\Laravel\Horizon\Contracts\WorkloadRepository::class);
                /** @var \Laravel\Horizon\Contracts\JobRepository $jobRepo */
                $jobRepo = app(\Laravel\Horizon\Contracts\JobRepository::class);
                /** @var \Laravel\Horizon\Contracts\MetricsRepository $metricsRepo */
                $metricsRepo = app(\Laravel\Horizon\Contracts\MetricsRepository::class);

                $masters = $masterRepo->all();
                if (!empty($masters)) {
                    foreach ($masters as $m) {
                        if (($m->status ?? '') === 'paused') {
                            $pausedMasters++;
                        }
                    }
                    $horizonPaused = $pausedMasters > 0 && $pausedMasters === count($masters);
                    $horizonActive = !$horizonPaused;
                }

                $jobsPerMinute = round((float)$metricsRepo->jobsProcessedPerMinute(), 2);
                $pendingJobs = (int)$jobRepo->countPending();
                $recentJobs = (int)$jobRepo->countRecent();
                $failedJobs = max($failedJobs, (int)$jobRepo->countFailed());
                $rtQ = $metricsRepo->queueWithMaximumRuntime();
                $tpQ = $metricsRepo->queueWithMaximumThroughput();
                $maxRuntimeQueue = is_string($rtQ) && $rtQ !== '' ? $rtQ : null;
                $maxThroughputQueue = is_string($tpQ) && $tpQ !== '' ? $tpQ : null;

                foreach ($workloadRepo->get() as $w) {
                    $proc = (int)($w['processes'] ?? 0);
                    $workload[] = [
                        'name' => (string)($w['name'] ?? 'default'),
                        'length' => (int)($w['length'] ?? 0),
                        'processes' => $proc,
                        'wait' => (int)round((float)($w['wait'] ?? 0)),
                    ];
                }

                foreach ($supervisorRepo->all() as $sup) {
                    $supProcs = is_array($sup->processes ?? null) ? (int)array_sum($sup->processes) : (int)($sup->processes ?? 0);
                    $processes += $supProcs;

                    $rawQueues = $sup->options['queue'] ?? ($sup->queues ?? []);
                    $queueList = is_array($rawQueues)
                        ? array_values(array_filter(array_map('trim', $rawQueues)))
                        : array_values(array_filter(array_map('trim', explode(',', (string)$rawQueues))));

                    $supervisors[] = [
                        'name' => (string)($sup->name ?? ''),
                        'master' => (string)($sup->master ?? ''),
                        'status' => (string)($sup->status ?? 'running'),
                        'processes' => $supProcs,
                        'queues' => $queueList,
                        'balancing' => (string)($sup->options['balance'] ?? 'auto'),
                    ];
                }
            } catch (Throwable) {
                // Nếu kết nối Redis chập chờn giữa chừng thì lùi an toàn về số liệu CSDL
            }
        } else {
            // Chế độ database / sync: tổng hợp từ bảng jobs, job_batches và pt_mail_queue
            $pendingJobs = $this->countTable('jobs');
            $recentJobs = $this->countRecentDatabaseJobs();
            $workload = $this->buildDatabaseWorkload();
        }

        // Thống kê hàng đợi email tích hợp (pt_mail_queue)
        [$mailPending, $mailFailed] = $this->getMailQueueCounts();

        // Kiểm tra bộ lập lịch định kỳ (vpn:tick cập nhật tick_at mỗi 5 giây)
        $tickAtRaw = $this->readSettingSafe('tick_at');
        $tickTs = $tickAtRaw !== null && $tickAtRaw !== '' ? strtotime($tickAtRaw . ' UTC') : false;
        if (!$tickTs && class_exists(\App\Utils\CacheKey::class)) {
            try {
                $cachedTick = Cache::get(\App\Utils\CacheKey::get('SCHEDULE_LAST_CHECK_AT'));
                if (is_numeric($cachedTick) && (int)$cachedTick > 0) {
                    $tickTs = (int)$cachedTick;
                    $tickAtRaw = gmdate('Y-m-d H:i:s', $tickTs);
                }
            } catch (Throwable) {
            }
        }

        $scheduleOk = is_int($tickTs) && $tickTs >= (time() - 60);
        $scheduleLastAt = $this->toIso($tickAtRaw);
        $lastTestJobAt = $this->toIso($this->readSettingSafe('last_test_job_at'));

        // Trạng thái máy chủ WebSocket và số lượng node đang kết nối gần đây
        $wsEnabled = strtolower((string)env('VPN_WS', '')) !== 'off';
        $wsOnlineNodes = $this->countOnlineNodes();

        $admPath = function_exists('adminPath') ? adminPath() : 'admin';

        return [
            'driver' => $driver,
            'horizon_installed' => $horizonInstalled,
            'horizon_active' => $horizonActive,
            'horizon_paused' => $horizonPaused,
            'horizon_url' => '/' . trim($admPath, '/') . '/horizon',
            'schedule_ok' => $scheduleOk,
            'schedule_last_at' => $scheduleLastAt,
            'last_test_job_at' => $lastTestJobAt,
            'ws_enabled' => $wsEnabled,
            'ws_online_nodes' => $wsOnlineNodes,
            'stats' => [
                'jobs_per_minute' => $jobsPerMinute,
                'pending_jobs' => $pendingJobs,
                'recent_jobs' => $recentJobs,
                'failed_jobs' => $failedJobs,
                'processes' => $processes,
                'paused_masters' => $pausedMasters,
                'mail_pending' => $mailPending,
                'mail_failed' => $mailFailed,
                'max_runtime_queue' => $maxRuntimeQueue,
                'max_throughput_queue' => $maxThroughputQueue,
            ],
            'workload' => $workload,
            'supervisors' => $supervisors,
        ];
    }

    /**
     * Truy vấn danh sách job phân trang theo từng thẻ (`pending`, `recent`, `failed`, `mail`).
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int, tab: string}
     */
    public function getJobs(string $tab, int $page = 1, int $perPage = 20, string $queue = ''): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $queue = trim($queue);

        return match ($tab) {
            'pending' => $this->getPendingJobs($page, $perPage, $queue),
            'recent' => $this->getRecentJobs($page, $perPage, $queue),
            'failed' => $this->getFailedJobs($page, $perPage, $queue),
            'mail' => $this->getMailJobs($page, $perPage, $queue),
            default => [
                'items' => [],
                'total' => 0,
                'page' => $page,
                'per_page' => $perPage,
                'tab' => $tab,
            ],
        };
    }

    /**
     * Lấy danh sách các job đang chờ xử lý (từ Redis Horizon hoặc bảng `jobs`).
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int, tab: string}
     */
    protected function getPendingJobs(int $page, int $perPage, string $queue): array
    {
        if ($this->isHorizonRedisReachable()) {
            try {
                /** @var \Laravel\Horizon\Contracts\JobRepository $jobRepo */
                $jobRepo = app(\Laravel\Horizon\Contracts\JobRepository::class);
                $afterIndex = $page > 1 ? (string)(($page - 1) * $perPage - 1) : null;
                $collection = $jobRepo->getPending($afterIndex);

                $mapped = [];
                foreach ($collection as $job) {
                    $qName = (string)($job->queue ?? 'default');
                    if ($queue !== '' && $qName !== $queue) {
                        continue;
                    }
                    $payloadArr = $this->decodePayload($job->payload ?? null);
                    $mapped[] = [
                        'id' => (string)($job->id ?? ''),
                        'uuid' => $payloadArr['uuid'] ?? (string)($job->id ?? ''),
                        'name' => (string)($job->name ?? $this->extractDisplayName($payloadArr)),
                        'queue' => $qName,
                        'status' => 'pending',
                        'attempts' => (int)($payloadArr['attempts'] ?? 0),
                        'reserved_at' => isset($job->reserved_at) ? $this->unixToIso($job->reserved_at) : null,
                        'available_at' => null,
                        'created_at' => isset($job->pushed_at) ? $this->unixToIso($job->pushed_at) : null,
                        'payload' => $job->payload ?? null,
                    ];
                }

                $items = array_slice($mapped, 0, $perPage);
                $total = $queue !== '' ? count($mapped) : (int)$jobRepo->countPending();

                return [
                    'items' => $items,
                    'total' => $total,
                    'page' => $page,
                    'per_page' => $perPage,
                    'tab' => 'pending',
                ];
            } catch (Throwable) {
            }
        }

        if (!Schema::hasTable('jobs')) {
            return ['items' => [], 'total' => 0, 'page' => $page, 'per_page' => $perPage, 'tab' => 'pending'];
        }

        $query = DB::table('jobs');
        if ($queue !== '') {
            $query->where('queue', $queue);
        }

        $total = (int)(clone $query)->count();
        $rows = $query->orderByDesc('id')
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->get(['id', 'queue', 'payload', 'attempts', 'reserved_at', 'available_at', 'created_at']);

        $items = [];
        foreach ($rows as $row) {
            $payloadArr = $this->decodePayload($row->payload);
            $items[] = [
                'id' => (int)$row->id,
                'uuid' => $payloadArr['uuid'] ?? null,
                'name' => $this->extractDisplayName($payloadArr),
                'queue' => (string)$row->queue,
                'status' => $row->reserved_at ? 'reserved' : 'pending',
                'attempts' => (int)$row->attempts,
                'reserved_at' => $this->unixToIso($row->reserved_at),
                'available_at' => $this->unixToIso($row->available_at),
                'created_at' => $this->unixToIso($row->created_at),
                'payload' => $row->payload,
            ];
        }

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'tab' => 'pending',
        ];
    }

    /**
     * Lấy danh sách job đã chạy gần đây (từ Horizon hoặc tổng hợp từ `pt_mail_queue` đã gửi + `job_batches`).
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int, tab: string}
     */
    protected function getRecentJobs(int $page, int $perPage, string $queue): array
    {
        if ($this->isHorizonRedisReachable()) {
            try {
                /** @var \Laravel\Horizon\Contracts\JobRepository $jobRepo */
                $jobRepo = app(\Laravel\Horizon\Contracts\JobRepository::class);
                $afterIndex = $page > 1 ? (string)(($page - 1) * $perPage - 1) : null;
                $collection = $jobRepo->getRecent($afterIndex);
                if ($collection->isEmpty()) {
                    $collection = $jobRepo->getCompleted($afterIndex);
                }

                $mapped = [];
                foreach ($collection as $job) {
                    $qName = (string)($job->queue ?? 'default');
                    if ($queue !== '' && $qName !== $queue) {
                        continue;
                    }
                    $payloadArr = $this->decodePayload($job->payload ?? null);
                    $pushedAt = isset($job->pushed_at) ? (float)$job->pushed_at : null;
                    $completedAt = isset($job->completed_at) ? (float)$job->completed_at : null;
                    $runtimeMs = ($pushedAt !== null && $completedAt !== null && $completedAt >= $pushedAt)
                        ? round(($completedAt - $pushedAt) * 1000, 1)
                        : null;

                    $mapped[] = [
                        'id' => (string)($job->id ?? ''),
                        'uuid' => $payloadArr['uuid'] ?? (string)($job->id ?? ''),
                        'name' => (string)($job->name ?? $this->extractDisplayName($payloadArr)),
                        'queue' => $qName,
                        'status' => (string)($job->status ?? 'completed'),
                        'attempts' => (int)($payloadArr['attempts'] ?? 1),
                        'runtime_ms' => $runtimeMs,
                        'created_at' => $this->unixToIso($completedAt ?? $pushedAt),
                        'completed_at' => $this->unixToIso($completedAt),
                        'payload' => $job->payload ?? null,
                    ];
                }

                $items = array_slice($mapped, 0, $perPage);
                $total = $queue !== '' ? count($mapped) : max(count($mapped), (int)$jobRepo->countRecent());

                return [
                    'items' => $items,
                    'total' => $total,
                    'page' => $page,
                    'per_page' => $perPage,
                    'tab' => 'recent',
                ];
            } catch (Throwable) {
            }
        }

        // Chế độ database / sync: tổng hợp các email vừa gửi thành công và thông tin lô job_batches
        $combined = [];

        if (Schema::hasTable('pt_mail_queue') && ($queue === '' || $queue === 'send_email' || $queue === 'mail')) {
            $mails = DB::table('pt_mail_queue')
                ->where('status', 'sent')
                ->orderByDesc('id')
                ->limit(100)
                ->get(['id', 'to_email', 'subject', 'status', 'attempts', 'created_at', 'sent_at']);

            foreach ($mails as $m) {
                $t0 = $m->created_at ? strtotime((string)$m->created_at . ' UTC') : false;
                $t1 = $m->sent_at ? strtotime((string)$m->sent_at . ' UTC') : false;
                $combined[] = [
                    'id' => 'mail-' . $m->id,
                    'uuid' => null,
                    'name' => 'SendEmailJob · ' . $m->to_email,
                    'queue' => 'send_email',
                    'status' => 'completed',
                    'attempts' => (int)$m->attempts,
                    'runtime_ms' => ($t0 && $t1 && $t1 >= $t0) ? ($t1 - $t0) * 1000 : null,
                    'created_at' => $this->toIso($m->sent_at ?: $m->created_at),
                    'completed_at' => $this->toIso($m->sent_at),
                    'payload' => json_encode(['to' => $m->to_email, 'subject' => $m->subject], JSON_UNESCAPED_UNICODE),
                    '_sort' => $t1 ?: ($t0 ?: 0),
                ];
            }
        }

        if (Schema::hasTable('job_batches') && ($queue === '' || $queue === 'batch')) {
            $batches = DB::table('job_batches')
                ->orderByDesc('created_at')
                ->limit(50)
                ->get();

            foreach ($batches as $b) {
                $finished = $b->finished_at ? (int)$b->finished_at : null;
                $created = (int)$b->created_at;
                $combined[] = [
                    'id' => 'batch-' . $b->id,
                    'uuid' => (string)$b->id,
                    'name' => 'Batch · ' . $b->name,
                    'queue' => 'batch',
                    'status' => $b->cancelled_at ? 'cancelled' : ($finished ? 'completed' : 'pending'),
                    'attempts' => 1,
                    'runtime_ms' => ($finished && $finished >= $created) ? ($finished - $created) * 1000 : null,
                    'created_at' => $this->unixToIso($finished ?? $created),
                    'completed_at' => $this->unixToIso($finished),
                    'payload' => json_encode([
                        'total_jobs' => (int)$b->total_jobs,
                        'pending_jobs' => (int)$b->pending_jobs,
                        'failed_jobs' => (int)$b->failed_jobs,
                    ]),
                    '_sort' => $finished ?? $created,
                ];
            }
        }

        usort($combined, static fn(array $a, array $b) => ($b['_sort'] ?? 0) <=> ($a['_sort'] ?? 0));
        $total = count($combined);
        $sliced = array_slice($combined, ($page - 1) * $perPage, $perPage);
        foreach ($sliced as &$item) {
            unset($item['_sort']);
        }
        unset($item);

        return [
            'items' => $sliced,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'tab' => 'recent',
        ];
    }

    /**
     * Lấy danh sách job bị lỗi từ bảng `failed_jobs` (hoặc bổ sung từ Horizon `getFailed()` nếu cần).
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int, tab: string}
     */
    protected function getFailedJobs(int $page, int $perPage, string $queue): array
    {
        $items = [];
        $total = 0;

        if (Schema::hasTable('failed_jobs')) {
            $query = DB::table('failed_jobs');
            if ($queue !== '') {
                $query->where('queue', $queue);
            }

            $total = (int)(clone $query)->count();
            $rows = $query->orderByDesc('id')
                ->offset(($page - 1) * $perPage)
                ->limit($perPage)
                ->get(['id', 'uuid', 'connection', 'queue', 'payload', 'exception', 'failed_at']);

            foreach ($rows as $row) {
                $payloadArr = $this->decodePayload($row->payload);
                $items[] = [
                    'id' => (int)$row->id,
                    'uuid' => (string)$row->uuid,
                    'name' => $this->extractDisplayName($payloadArr),
                    'queue' => (string)$row->queue,
                    'connection' => (string)$row->connection,
                    'status' => 'failed',
                    'attempts' => (int)($payloadArr['attempts'] ?? 1),
                    'payload' => $row->payload,
                    'exception' => (string)$row->exception,
                    'failed_at' => $this->toIso((string)$row->failed_at),
                    'created_at' => $this->toIso((string)$row->failed_at),
                ];
            }
        }

        // Bổ sung từ bộ nhớ Redis của Horizon nếu bảng failed_jobs trống
        if (empty($items) && $this->isHorizonRedisReachable()) {
            try {
                /** @var \Laravel\Horizon\Contracts\JobRepository $jobRepo */
                $jobRepo = app(\Laravel\Horizon\Contracts\JobRepository::class);
                $afterIndex = $page > 1 ? (string)(($page - 1) * $perPage - 1) : null;
                foreach ($jobRepo->getFailed($afterIndex) as $fJob) {
                    $qName = (string)($fJob->queue ?? 'default');
                    if ($queue !== '' && $qName !== $queue) {
                        continue;
                    }
                    $payloadArr = $this->decodePayload($fJob->payload ?? null);
                    $failedIso = isset($fJob->failed_at) ? $this->unixToIso($fJob->failed_at) : null;
                    $items[] = [
                        'id' => (string)($fJob->id ?? ''),
                        'uuid' => (string)($fJob->id ?? ''),
                        'name' => (string)($fJob->name ?? $this->extractDisplayName($payloadArr)),
                        'queue' => $qName,
                        'connection' => (string)($fJob->connection ?? 'redis'),
                        'status' => 'failed',
                        'attempts' => (int)($payloadArr['attempts'] ?? 1),
                        'payload' => $fJob->payload ?? null,
                        'exception' => (string)($fJob->exception ?? ''),
                        'failed_at' => $failedIso,
                        'created_at' => $failedIso,
                    ];
                }
                $items = array_slice($items, 0, $perPage);
                $total = max($total, (int)$jobRepo->countFailed());
            } catch (Throwable) {
            }
        }

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'tab' => 'failed',
        ];
    }

    /**
     * Lấy danh sách thư trong bảng `pt_mail_queue`.
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int, tab: string}
     */
    protected function getMailJobs(int $page, int $perPage, string $statusFilter): array
    {
        if (!Schema::hasTable('pt_mail_queue')) {
            return ['items' => [], 'total' => 0, 'page' => $page, 'per_page' => $perPage, 'tab' => 'mail'];
        }

        $query = DB::table('pt_mail_queue');
        if (in_array($statusFilter, ['pending', 'sending', 'failed', 'sent'], true)) {
            $query->where('status', $statusFilter);
        }

        $total = (int)(clone $query)->count();
        $rows = $query->orderByDesc('id')
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->get(['id', 'to_email', 'subject', 'status', 'attempts', 'last_error', 'created_at', 'sent_at']);

        $items = [];
        foreach ($rows as $row) {
            $err = $row->last_error !== null && $row->last_error !== '' ? (string)$row->last_error : null;
            $items[] = [
                'id' => (int)$row->id,
                'to_email' => (string)$row->to_email,
                'subject' => (string)$row->subject,
                'name' => (string)$row->to_email,
                'queue' => 'mail',
                'status' => (string)$row->status,
                'attempts' => (int)$row->attempts,
                'last_error' => $err,
                'exception' => $err,
                'created_at' => $this->toIso((string)$row->created_at),
                'sent_at' => $this->toIso($row->sent_at ? (string)$row->sent_at : null),
            ];
        }

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'tab' => 'mail',
        ];
    }

    /**
     * Thử lại một job bị lỗi theo ID hoặc UUID.
     */
    public function retryFailed(string|int $id): void
    {
        $target = (string)$id;
        if (is_numeric($target) && Schema::hasTable('failed_jobs')) {
            $uuid = DB::table('failed_jobs')->where('id', (int)$target)->value('uuid');
            if (is_string($uuid) && $uuid !== '') {
                $target = $uuid;
            }
        }
        Artisan::call('queue:retry', ['id' => [$target]]);
    }

    /**
     * Đưa toàn bộ các job đang lỗi vào hàng đợi để chạy lại.
     */
    public function retryAllFailed(): void
    {
        Artisan::call('queue:retry', ['id' => ['all']]);
    }

    /**
     * Xoá một bản ghi job bị lỗi khỏi bảng `failed_jobs` và bộ nhớ Horizon.
     */
    public function deleteFailed(string|int $id): void
    {
        $strId = (string)$id;
        $uuid = $strId;

        if (Schema::hasTable('failed_jobs')) {
            if (ctype_digit($strId)) {
                $foundUuid = DB::table('failed_jobs')->where('id', (int)$strId)->value('uuid');
                if (is_string($foundUuid) && $foundUuid !== '') {
                    $uuid = $foundUuid;
                }
                DB::table('failed_jobs')->where('id', (int)$strId)->delete();
            } else {
                DB::table('failed_jobs')->where('uuid', $strId)->delete();
            }
        }

        try {
            Artisan::call('queue:forget', ['id' => $uuid]);
        } catch (Throwable) {
        }

        if ($this->isHorizonRedisReachable()) {
            try {
                app(\Laravel\Horizon\Contracts\JobRepository::class)->deleteFailed($uuid);
            } catch (Throwable) {
            }
        }
    }

    /**
     * Xoá sạch toàn bộ danh sách job bị lỗi.
     */
    public function flushFailed(): void
    {
        try {
            Artisan::call('queue:flush');
        } catch (Throwable) {
        }

        if (Schema::hasTable('failed_jobs')) {
            DB::table('failed_jobs')->delete();
        }
    }

    /**
     * Xoá một job đang nằm chờ trong bảng `jobs` (hoặc trên Redis nếu khả dụng).
     */
    public function deletePending(string|int $id): void
    {
        $strId = (string)$id;
        if (ctype_digit($strId) && Schema::hasTable('jobs')) {
            DB::table('jobs')->where('id', (int)$strId)->delete();
        }

        if ($this->isHorizonRedisReachable()) {
            try {
                app(\Laravel\Horizon\Contracts\JobRepository::class)->deleteMonitored([$strId]);
            } catch (Throwable) {
            }
        }
    }

    /**
     * Tạm dừng toàn bộ tiến trình worker của Laravel Horizon.
     */
    public function pauseHorizon(): void
    {
        Artisan::call('horizon:pause');
    }

    /**
     * Tiếp tục chạy lại các tiến trình worker của Laravel Horizon.
     */
    public function continueHorizon(): void
    {
        Artisan::call('horizon:continue');
    }

    /**
     * Đẩy một `SystemHealthJob` vào hàng đợi `default` để kiểm tra tốc độ phản hồi của worker.
     */
    public function dispatchTestJob(): void
    {
        SystemHealthJob::dispatch()->onQueue('default');
    }

    /**
     * Chạy ngay một chu kỳ công việc định kỳ `vpnTick()` và trả về danh sách tác vụ đã thực hiện.
     *
     * @return array<int, string>
     */
    public function runTickNow(): array
    {
        $GLOBALS['__rq'] = [];
        $GLOBALS['__rqid'] = ($GLOBALS['__rqid'] ?? 0) + 1;

        if (class_exists(\App\Utils\CacheKey::class)) {
            try {
                Cache::put(\App\Utils\CacheKey::get('SCHEDULE_LAST_CHECK_AT'), time(), 300);
            } catch (Throwable) {
            }
        }

        if (function_exists('vpnTick')) {
            return vpnTick();
        }
        return [];
    }

    /**
     * Đưa một email bị lỗi trong `pt_mail_queue` về trạng thái chờ và kích hoạt gửi lại.
     */
    public function retryMail(int $id): void
    {
        if ($id <= 0 || !Schema::hasTable('pt_mail_queue')) {
            return;
        }

        $mail = DB::table('pt_mail_queue')->where('id', $id)->first();
        if (!$mail) {
            return;
        }

        $now = function_exists('lnow') ? lnow() : gmdate('Y-m-d H:i:s');
        DB::table('pt_mail_queue')->where('id', $id)->update([
            'status' => 'pending',
            'attempts' => 0,
            'last_error' => null,
            'locked_at' => null,
            'next_at' => $now,
        ]);

        $opt = is_string($mail->opt ?? null) ? (json_decode($mail->opt, true) ?: []) : [];
        if (function_exists('vpnDispatch')) {
            vpnDispatch(
                new SendEmailJob((string)$mail->to_email, (string)$mail->subject, (string)$mail->body, $opt, 'send_email', $id),
                static fn() => function_exists('ptMailQueueSend') ? ptMailQueueSend($id) : null
            );
        } elseif (function_exists('ptMailQueueSend')) {
            ptMailQueueSend($id);
        }
    }

    /**
     * Dọn sạch toàn bộ các thư đã gửi thành công (`status = 'sent'`) khỏi bảng `pt_mail_queue`.
     */
    public function clearSentMail(): int
    {
        if (!Schema::hasTable('pt_mail_queue')) {
            return 0;
        }
        return (int)DB::table('pt_mail_queue')->where('status', 'sent')->delete();
    }

    /* ---------------- Các hàm hỗ trợ nội bộ ---------------- */

    /**
     * Trích xuất tên hiển thị của lớp Job từ mảng JSON payload của Laravel.
     *
     * @param array<string, mixed> $payload
     */
    protected function extractDisplayName(array $payload): string
    {
        $name = (string)($payload['displayName'] ?? $payload['job'] ?? '');
        if ($name !== '') {
            return $name;
        }
        if (isset($payload['data']['commandName']) && is_string($payload['data']['commandName'])) {
            return $payload['data']['commandName'];
        }
        return 'UnknownJob';
    }

    /**
     * Giải mã an toàn chuỗi hoặc mảng JSON payload của Laravel Queue.
     *
     * @return array<string, mixed>
     */
    protected function decodePayload(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            return is_array($decoded) ? $decoded : [];
        }
        return [];
    }

    /**
     * Đếm số bản ghi của một bảng một cách an toàn.
     */
    protected function countTable(string $table): int
    {
        try {
            if (!Schema::hasTable($table)) {
                return 0;
            }
            return (int)DB::table($table)->count();
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * Đếm số tác vụ hoàn thành gần đây khi chạy ở chế độ database / sync.
     */
    protected function countRecentDatabaseJobs(): int
    {
        $count = 0;
        try {
            if (Schema::hasTable('pt_mail_queue')) {
                $since = gmdate('Y-m-d H:i:s', time() - 86400);
                $count += (int)DB::table('pt_mail_queue')
                    ->where('status', 'sent')
                    ->where('sent_at', '>=', $since)
                    ->count();
            }
            if (Schema::hasTable('job_batches')) {
                $count += (int)DB::table('job_batches')
                    ->whereNotNull('finished_at')
                    ->where('finished_at', '>=', time() - 86400)
                    ->count();
            }
        } catch (Throwable) {
        }
        return $count;
    }

    /**
     * Dựng bảng phân bổ khối lượng công việc (workload) từ bảng `jobs` khi không dùng Horizon Redis.
     *
     * @return array<int, array{name: string, length: int, processes: int, wait: int}>
     */
    protected function buildDatabaseWorkload(): array
    {
        $standard = ['default', 'order_handle', 'traffic_fetch', 'stat', 'user_alive_sync', 'node_sync', 'send_email', 'send_telegram', 'send_email_mass'];
        $hasWorker = strtolower((string)env('VPN_QUEUE_WORKER', '')) !== 'off' && (string)config('queue.default', 'database') === 'database' ? 1 : 0;
        $map = [];
        foreach ($standard as $q) {
            $map[$q] = ['name' => $q, 'length' => 0, 'processes' => $hasWorker, 'wait' => 0];
        }
        try {
            if (!Schema::hasTable('jobs')) {
                return array_values($map);
            }
            $rows = DB::table('jobs')
                ->selectRaw('queue, COUNT(*) as length, MIN(available_at) as oldest')
                ->groupBy('queue')
                ->orderBy('queue')
                ->get();

            $now = time();
            foreach ($rows as $r) {
                $oldest = (int)($r->oldest ?? $now);
                $qName = (string)$r->queue;
                $map[$qName] = [
                    'name' => $qName,
                    'length' => (int)$r->length,
                    'processes' => $hasWorker,
                    'wait' => $oldest > 0 ? max(0, $now - $oldest) : 0,
                ];
            }
        } catch (Throwable) {
        }
        return array_values($map);
    }

    /**
     * Đếm số thư đang chờ và số thư bị lỗi trong bảng `pt_mail_queue`.
     *
     * @return array{0: int, 1: int}
     */
    protected function getMailQueueCounts(): array
    {
        try {
            if (!Schema::hasTable('pt_mail_queue')) {
                return [0, 0];
            }
            $rows = DB::table('pt_mail_queue')
                ->selectRaw('status, COUNT(*) as n')
                ->groupBy('status')
                ->get();

            $pending = 0;
            $failed = 0;
            foreach ($rows as $r) {
                if (in_array($r->status, ['pending', 'sending'], true)) {
                    $pending += (int)$r->n;
                } elseif ($r->status === 'failed') {
                    $failed += (int)$r->n;
                }
            }
            return [$pending, $failed];
        } catch (Throwable) {
            return [0, 0];
        }
    }

    /**
     * Đếm số lượng máy chủ proxy (`px_nodes`) có báo cáo hoạt động trong vòng 180 giây gần nhất.
     */
    protected function countOnlineNodes(): int
    {
        try {
            $threshold = gmdate('Y-m-d H:i:s', time() - 180);
            if (function_exists('db')) {
                $st = db()->prepare('SELECT COUNT(*) FROM px_nodes WHERE last_check_at > ?');
                $st->execute([$threshold]);
                return (int)$st->fetchColumn();
            }
            if (Schema::hasTable('px_nodes')) {
                return (int)DB::table('px_nodes')->where('last_check_at', '>', $threshold)->count();
            }
        } catch (Throwable) {
        }
        return 0;
    }

    /**
     * Đọc một khoá cấu hình từ bảng `settings` một cách an toàn.
     */
    protected function readSettingSafe(string $key): ?string
    {
        try {
            if (function_exists('setting')) {
                return setting($key);
            }
            if (Schema::hasTable('settings')) {
                $val = DB::table('settings')->where('k', $key)->value('v');
                return $val !== null ? (string)$val : null;
            }
        } catch (Throwable) {
        }
        return null;
    }

    /**
     * Chuyển chuỗi ngày giờ UTC `Y-m-d H:i:s` sang định dạng chuẩn ISO-8601.
     */
    protected function toIso(?string $utcDateTime): ?string
    {
        if ($utcDateTime === null || trim($utcDateTime) === '') {
            return null;
        }
        if (function_exists('iso')) {
            return iso($utcDateTime);
        }
        return str_contains($utcDateTime, 'T') ? $utcDateTime : str_replace(' ', 'T', trim($utcDateTime)) . 'Z';
    }

    /**
     * Chuyển mốc thời gian Unix sang chuỗi ISO-8601 UTC.
     */
    protected function unixToIso(int|float|string|null $ts): ?string
    {
        if ($ts === null || $ts === '' || !is_numeric($ts) || (float)$ts <= 0) {
            return null;
        }
        return gmdate('Y-m-d\TH:i:s\Z', (int)$ts);
    }
}
