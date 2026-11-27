<?php

declare(strict_types=1);

namespace App\Services\Plugin;

use App\Contracts\PluginInterface;
use Illuminate\Console\Application as ArtisanApplication;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lớp cơ sở trừu tượng cho mọi plugin của Levals VPN (tương thích kiến trúc AbstractPlugin của Xboard).
 * Hỗ trợ đầy đủ vòng đời: boot, install, cleanup, update, schedule, đăng ký hook/filter và lệnh Artisan.
 */
abstract class AbstractPlugin implements PluginInterface
{
    /** Mã định danh duy nhất của plugin (dạng snake_case, vd: welcome_gift) */
    protected string $pluginCode;

    /** Mảng cấu hình đã giải mã và chuẩn hoá kiểu dữ liệu của plugin */
    protected array $config = [];

    /** Đường dẫn thư mục gốc của plugin trên ổ đĩa */
    protected ?string $basePath = null;

    /** Danh sách các listener đã đăng ký của plugin này: array<int, array{0: string, 1: string}> */
    protected array $listeners = [];

    /** Danh sách các lớp lệnh Artisan do plugin đăng ký */
    protected array $commands = [];

    /**
     * Khởi tạo plugin với mã định danh tương ứng.
     */
    public function __construct(string $pluginCode = '')
    {
        if ($pluginCode === '') {
            // Tự suy ra mã plugin từ tên namespace Plugin\{Studly}\Plugin khi được khởi tạo không tham số
            $parts = explode('\\', static::class);
            $studly = $parts[1] ?? class_basename(static::class);
            $pluginCode = Str::snake($studly);
        }
        $this->pluginCode = $pluginCode;
    }

    /**
     * Lấy mã định danh của plugin.
     */
    public function getPluginCode(): string
    {
        return $this->pluginCode;
    }

    /**
     * Lấy namespace PSR-4 gốc của plugin (vd: Plugin\WelcomeGift).
     */
    public function getNamespace(): string
    {
        return 'Plugin\\' . Str::studly($this->pluginCode);
    }

    /**
     * Đặt đường dẫn gốc tường minh cho plugin (do PluginManager truyền vào).
     */
    public function setBasePath(string $path): void
    {
        $this->basePath = rtrim($path, '/\\');
    }

    /**
     * Lấy đường dẫn tuyệt đối tới thư mục chứa plugin (ưu tiên plugins-core trước plugins).
     */
    public function getBasePath(): string
    {
        if ($this->basePath !== null && $this->basePath !== '') {
            return $this->basePath;
        }
        $studly = Str::studly($this->pluginCode);
        $coreDir = base_path('plugins-core/' . $studly);
        if (is_dir($coreDir)) {
            return $this->basePath = $coreDir;
        }
        return $this->basePath = base_path('plugins/' . $studly);
    }

    /**
     * Gán mảng cấu hình đã giải quyết cho plugin.
     */
    public function setConfig(array $config): void
    {
        $this->config = $config;
    }

    /**
     * Đọc toàn bộ cấu hình hoặc lấy giá trị của một khoá cụ thể (hỗ trợ cả mảng phẳng lẫn cấu trúc schema có khoá value).
     */
    public function getConfig(?string $key = null, mixed $default = null): mixed
    {
        if ($key === null) {
            return $this->config;
        }
        $val = data_get($this->config, $key);
        if (is_array($val) && array_key_exists('value', $val) && array_key_exists('type', $val)) {
            return $val['value'] ?? $default;
        }
        return $val ?? $default;
    }

    /**
     * Đăng ký lắng nghe một sự kiện (action hook) trong HookManager.
     */
    protected function listen(string $hook, callable $callback, int $priority = 20): string
    {
        $id = HookManager::register($hook, $callback, $priority);
        $this->listeners[] = [$hook, $id];
        return $id;
    }

    /**
     * Đăng ký một bộ lọc dữ liệu (filter hook) trong HookManager.
     */
    protected function filter(string $hook, callable $callback, int $priority = 20): string
    {
        $id = HookManager::registerFilter($hook, $callback, $priority);
        $this->listeners[] = [$hook, $id];
        return $id;
    }

    /**
     * Gỡ bỏ một listener đã đăng ký trên một hook cụ thể, hoặc gỡ sạch toàn bộ listener của plugin nếu không truyền tham số.
     */
    public function removeListener(?string $hook = null, callable|string|null $callback = null): void
    {
        if ($hook === null) {
            foreach ($this->listeners as [$h, $id]) {
                HookManager::remove($h, $id);
            }
            $this->listeners = [];
            return;
        }
        HookManager::remove($hook, $callback);
    }

    /**
     * Đăng ký một lớp lệnh Artisan bổ sung từ plugin.
     */
    protected function registerCommand(string $commandClass): void
    {
        if (!in_array($commandClass, $this->commands, true)) {
            $this->commands[] = $commandClass;
        }
        if (app()->runningInConsole() && class_exists($commandClass)) {
            ArtisanApplication::starting(function ($artisan) use ($commandClass): void {
                $artisan->resolve($commandClass);
            });
        }
    }

    /**
     * Đăng ký nhiều lớp lệnh Artisan cùng lúc.
     *
     * @param array<int, class-string> $commands
     */
    protected function registerCommands(array $commands): void
    {
        foreach ($commands as $commandClass) {
            $this->registerCommand($commandClass);
        }
    }

    /**
     * Trả về danh sách các lệnh Artisan đã đăng ký bởi plugin.
     *
     * @return array<int, class-string>
     */
    public function getCommands(): array
    {
        return $this->commands;
    }

    /**
     * Chặn sớm luồng yêu cầu hiện tại và trả thẳng phản hồi HTTP tuỳ chỉnh.
     */
    protected function intercept(Response $response): never
    {
        HookManager::intercept($response);
    }

    /**
     * Khởi chạy plugin mỗi khi plugin đang ở trạng thái bật (nơi đăng ký listen/filter).
     */
    public function boot(): void
    {
        // Lớp con ghi đè để đăng ký các hook/filter cần thiết
    }

    /**
     * Chạy một lần khi quản trị viên cài đặt plugin.
     */
    public function install(): void
    {
        // Lớp con ghi đè nếu cần khởi tạo dữ liệu ban đầu
    }

    /**
     * Dọn dẹp tài nguyên khi gỡ cài đặt plugin.
     */
    public function cleanup(): void
    {
        // Lớp con ghi đè nếu cần xoá cache hoặc dữ liệu riêng
    }

    /**
     * Chạy khi nâng cấp plugin từ phiên bản cũ lên phiên bản mới.
     */
    public function update(string $oldVersion = '', string $newVersion = ''): void
    {
        // Lớp con ghi đè nếu cần chuyển đổi cấu trúc cấu hình khi nâng cấp
    }

    /**
     * Đăng ký các tác vụ chạy định kỳ vào bộ lập lịch Laravel Schedule.
     */
    public function schedule(Schedule $schedule): void
    {
        // Lớp con ghi đè nếu cần thêm tác vụ cron riêng
    }
}
