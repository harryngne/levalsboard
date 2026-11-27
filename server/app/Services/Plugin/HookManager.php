<?php

declare(strict_types=1);

namespace App\Services\Plugin;

use Closure;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bộ điều phối Hook & Filter an toàn với Laravel Octane (lưu trạng thái trong container thay vì biến tĩnh toàn cục).
 * Tương thích hoàn toàn với API HookManager của Xboard: register, registerFilter, call, filter, remove, hasHook, listHooks, intercept, reset.
 */
class HookManager
{
    /** Bộ đếm tạo định danh duy nhất cho các callback mảng/chuỗi */
    private static int $seq = 0;

    /** Bộ nhớ dự phòng khi chạy ngoài container Laravel thuần */
    private static array $fallbackActions = [];
    private static array $fallbackFilters = [];

    /**
     * Kiểm tra container ứng dụng đã sẵn sàng để lưu instance hay chưa.
     */
    protected static function hasContainer(): bool
    {
        try {
            return class_exists(App::class) && App::getFacadeRoot() !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Đọc danh sách action hooks hiện tại từ container Laravel.
     *
     * @return array<string, array<int, array<string, callable>>>
     */
    protected static function getActions(): array
    {
        if (!self::hasContainer()) {
            return self::$fallbackActions;
        }
        if (!App::bound('hook.actions')) {
            App::instance('hook.actions', []);
        }
        $actions = App::make('hook.actions');
        return is_array($actions) ? $actions : [];
    }

    /**
     * Ghi danh sách action hooks vào container Laravel.
     *
     * @param array<string, array<int, array<string, callable>>> $actions
     */
    protected static function setActions(array $actions): void
    {
        if (!self::hasContainer()) {
            self::$fallbackActions = $actions;
            return;
        }
        App::instance('hook.actions', $actions);
    }

    /**
     * Đọc danh sách filter hooks hiện tại từ container Laravel.
     *
     * @return array<string, array<int, array<string, callable>>>
     */
    protected static function getFilters(): array
    {
        if (!self::hasContainer()) {
            return self::$fallbackFilters;
        }
        if (!App::bound('hook.filters')) {
            App::instance('hook.filters', []);
        }
        $filters = App::make('hook.filters');
        return is_array($filters) ? $filters : [];
    }

    /**
     * Ghi danh sách filter hooks vào container Laravel.
     *
     * @param array<string, array<int, array<string, callable>>> $filters
     */
    protected static function setFilters(array $filters): void
    {
        if (!self::hasContainer()) {
            self::$fallbackFilters = $filters;
            return;
        }
        App::instance('hook.filters', $filters);
    }

    /**
     * Tạo mã định danh cho một listener để dễ dàng gỡ bỏ khi cần.
     */
    protected static function resolveCallbackId(callable $callback): string
    {
        if ($callback instanceof Closure || is_object($callback)) {
            return 'obj_' . spl_object_id($callback);
        }
        if (is_array($callback) && count($callback) === 2) {
            $target = is_object($callback[0]) ? get_class($callback[0]) . '#' . spl_object_id($callback[0]) : (string)$callback[0];
            return 'arr_' . $target . '::' . (string)$callback[1];
        }
        if (is_string($callback)) {
            return 'fn_' . $callback;
        }
        return 'cb_' . (++self::$seq);
    }

    /**
     * Mô tả dễ đọc của callback phục vụ lệnh artisan hook:list.
     */
    protected static function describeCallback(callable $callback): string
    {
        if ($callback instanceof Closure) {
            $ref = new \ReflectionFunction($callback);
            $cls = $ref->getClosureScopeClass();
            $file = basename((string)$ref->getFileName());
            $line = $ref->getStartLine();
            return ($cls ? $cls->getName() . '::closure' : 'Closure') . " ({$file}:{$line})";
        }
        if (is_array($callback) && count($callback) === 2) {
            $cls = is_object($callback[0]) ? get_class($callback[0]) : (string)$callback[0];
            return $cls . '::' . (string)$callback[1];
        }
        if (is_string($callback)) {
            return $callback;
        }
        if (is_object($callback)) {
            return get_class($callback) . '::__invoke';
        }
        return 'callable';
    }

    /**
     * Đăng ký một listener cho sự kiện (action hook) theo độ ưu tiên (số nhỏ chạy trước).
     */
    public static function register(string $hook, callable $callback, int $priority = 20): string
    {
        $actions = self::getActions();
        $id = self::resolveCallbackId($callback);
        $actions[$hook][$priority][$id] = $callback;
        ksort($actions[$hook]);
        self::setActions($actions);
        return $id;
    }

    /**
     * Đăng ký một bộ lọc dữ liệu (filter hook) theo độ ưu tiên (số nhỏ chạy trước).
     */
    public static function registerFilter(string $hook, callable $callback, int $priority = 20): string
    {
        $filters = self::getFilters();
        $id = self::resolveCallbackId($callback);
        $filters[$hook][$priority][$id] = $callback;
        ksort($filters[$hook]);
        self::setFilters($filters);
        return $id;
    }

    /**
     * Kích hoạt một sự kiện (action hook) và truyền các tham số tới mọi listener đã đăng ký.
     */
    public static function call(string $hook, mixed ...$args): void
    {
        $actions = self::getActions();
        if (empty($actions[$hook])) {
            return;
        }

        ksort($actions[$hook]);
        foreach ($actions[$hook] as $callbacks) {
            foreach ($callbacks as $callback) {
                $callback(...$args);
            }
        }
    }

    /**
     * Đẩy giá trị qua chuỗi các bộ lọc (filter hook) đã đăng ký và trả về kết quả cuối cùng.
     */
    public static function filter(string $hook, mixed $value, mixed ...$args): mixed
    {
        $filters = self::getFilters();
        if (empty($filters[$hook])) {
            return $value;
        }

        ksort($filters[$hook]);
        foreach ($filters[$hook] as $callbacks) {
            foreach ($callbacks as $callback) {
                $value = $callback($value, ...$args);
            }
        }

        return $value;
    }

    /**
     * Gỡ bỏ một listener cụ thể (theo callable hoặc ID) hoặc toàn bộ listener của một hook.
     */
    public static function remove(string $hook, callable|string|null $callback = null): void
    {
        $targetId = is_callable($callback) ? self::resolveCallbackId($callback) : $callback;

        $actions = self::getActions();
        if (isset($actions[$hook])) {
            if ($targetId === null) {
                unset($actions[$hook]);
            } else {
                foreach ($actions[$hook] as $priority => $callbacks) {
                    unset($actions[$hook][$priority][$targetId]);
                    if (empty($actions[$hook][$priority])) {
                        unset($actions[$hook][$priority]);
                    }
                }
                if (empty($actions[$hook])) {
                    unset($actions[$hook]);
                }
            }
            self::setActions($actions);
        }

        $filters = self::getFilters();
        if (isset($filters[$hook])) {
            if ($targetId === null) {
                unset($filters[$hook]);
            } else {
                foreach ($filters[$hook] as $priority => $callbacks) {
                    unset($filters[$hook][$priority][$targetId]);
                    if (empty($filters[$hook][$priority])) {
                        unset($filters[$hook][$priority]);
                    }
                }
                if (empty($filters[$hook])) {
                    unset($filters[$hook]);
                }
            }
            self::setFilters($filters);
        }
    }

    /**
     * Kiểm tra một tên hook có đang được bất kỳ plugin nào lắng nghe (action hoặc filter) hay không.
     */
    public static function hasHook(string $hook): bool
    {
        $actions = self::getActions();
        if (!empty($actions[$hook])) {
            return true;
        }
        $filters = self::getFilters();
        return !empty($filters[$hook]);
    }

    /**
     * Liệt kê toàn bộ các action và filter đã đăng ký trong hệ thống hiện tại.
     *
     * @return array{actions: array<int, array<string, mixed>>, filters: array<int, array<string, mixed>>}
     */
    public static function listHooks(): array
    {
        $outActions = [];
        foreach (self::getActions() as $hook => $priorities) {
            foreach ($priorities as $priority => $callbacks) {
                foreach ($callbacks as $id => $cb) {
                    $outActions[] = [
                        'hook' => $hook,
                        'type' => 'action',
                        'priority' => (int)$priority,
                        'id' => (string)$id,
                        'listener' => self::describeCallback($cb),
                    ];
                }
            }
        }

        $outFilters = [];
        foreach (self::getFilters() as $hook => $priorities) {
            foreach ($priorities as $priority => $callbacks) {
                foreach ($callbacks as $id => $cb) {
                    $outFilters[] = [
                        'hook' => $hook,
                        'type' => 'filter',
                        'priority' => (int)$priority,
                        'id' => (string)$id,
                        'listener' => self::describeCallback($cb),
                    ];
                }
            }
        }

        return [
            'actions' => $outActions,
            'filters' => $outFilters,
        ];
    }

    /**
     * Ngắt sớm luồng xử lý HTTP hiện tại và trả về phản hồi tuỳ chỉnh.
     */
    public static function intercept(Response $response): never
    {
        throw new InterceptResponseException($response);
    }

    /**
     * Xoá sạch toàn bộ trạng thái hook & filter trong container (phục vụ khởi tạo lại giữa các chu kỳ Octane).
     */
    public static function reset(): void
    {
        self::$fallbackActions = [];
        self::$fallbackFilters = [];
        if (self::hasContainer()) {
            App::instance('hook.actions', []);
            App::instance('hook.filters', []);
        }
    }
}
