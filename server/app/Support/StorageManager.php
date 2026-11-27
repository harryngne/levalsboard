<?php

declare(strict_types=1);

namespace App\Support;

use App\Helpers\FormatHelper;
use InvalidArgumentException;

/**
 * Quản lý các thư mục lưu trữ chuyên biệt của Levals VPN trong `storage/`:
 * `storage/app/vpn`, `storage/backup`, `storage/plugins`, `storage/theme`, `storage/tmp`.
 */
final class StorageManager
{
    /**
     * Ánh xạ tên định danh vùng lưu trữ sang đường dẫn tương đối bên trong `storage/`.
     *
     * @var array<string, string>
     */
    public const DIRECTORIES = [
        'vpn' => 'app/vpn',
        'backup' => 'backup',
        'plugins' => 'plugins',
        'theme' => 'theme',
        'tmp' => 'tmp',
    ];

    /**
     * Quyền thư mục chuẩn khi tự động khởi tạo.
     */
    private const DIR_MODE = 0775;

    /**
     * Đảm bảo toàn bộ các thư mục lưu trữ cần thiết đều tồn tại với quyền `0775`.
     *
     * @return array<string, string> Danh sách đường dẫn tuyệt đối theo từng vùng
     */
    public static function ensureDirectories(): array
    {
        $paths = [];
        foreach (array_keys(self::DIRECTORIES) as $area) {
            $paths[$area] = self::path($area);
        }

        return $paths;
    }

    /**
     * Lấy đường dẫn tuyệt đối tới một vùng lưu trữ (tự tạo thư mục nếu chưa có) kèm đường dẫn con an toàn.
     */
    public static function path(string $area, string $subPath = ''): string
    {
        if (!isset(self::DIRECTORIES[$area])) {
            throw new InvalidArgumentException("Vùng lưu trữ không hợp lệ: {$area}");
        }

        $base = storage_path(self::DIRECTORIES[$area]);
        if (!is_dir($base)) {
            @mkdir($base, self::DIR_MODE, true);
            @chmod($base, self::DIR_MODE);
        }

        if ($subPath === '') {
            return $base;
        }

        $clean = ltrim(str_replace('\\', '/', $subPath), '/');
        if (str_contains($clean, '../') || str_ends_with($clean, '/..') || $clean === '..') {
            throw new InvalidArgumentException('Đường dẫn con chứa ký tự vượt cấp thư mục không an toàn.');
        }

        return $base . '/' . $clean;
    }

    /**
     * Đường dẫn vùng dữ liệu lõi VPN (`storage/app/vpn`).
     */
    public static function vpnPath(string $subPath = ''): string
    {
        return self::path('vpn', $subPath);
    }

    /**
     * Đường dẫn vùng bản sao lưu CSDL & cấu hình (`storage/backup`).
     */
    public static function backupPath(string $subPath = ''): string
    {
        return self::path('backup', $subPath);
    }

    /**
     * Đường dẫn vùng lưu plugin do quản trị viên tải lên (`storage/plugins`).
     */
    public static function pluginsPath(string $subPath = ''): string
    {
        return self::path('plugins', $subPath);
    }

    /**
     * Đường dẫn vùng lưu giao diện tuỳ chỉnh (`storage/theme`).
     */
    public static function themePath(string $subPath = ''): string
    {
        return self::path('theme', $subPath);
    }

    /**
     * Đường dẫn vùng lưu tệp tin tạm thời (`storage/tmp`).
     */
    public static function tmpPath(string $subPath = ''): string
    {
        return self::path('tmp', $subPath);
    }

    /**
     * Liệt kê danh sách các tệp bản sao lưu trong `storage/backup` (mới nhất xếp trước).
     *
     * @return array<int, array{name: string, path: string, size: int, size_human: string, modified_at: ?string}>
     */
    public static function listBackups(): array
    {
        return self::listFilesInArea('backup');
    }

    /**
     * Liệt kê danh sách các tệp tin tạm trong `storage/tmp` (mới nhất xếp trước).
     *
     * @return array<int, array{name: string, path: string, size: int, size_human: string, modified_at: ?string}>
     */
    public static function listTempFiles(): array
    {
        return self::listFilesInArea('tmp');
    }

    /**
     * Xoá các tệp tin tạm trong `storage/tmp` đã cũ hơn số giây quy định; trả về số tệp đã dọn.
     */
    public static function cleanTempFiles(int $olderThanSeconds = 3600): int
    {
        $dir = self::tmpPath();
        $cutoff = time() - max(0, $olderThanSeconds);
        $removed = 0;

        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
                continue;
            }
            $full = $dir . '/' . $entry;
            if (is_file($full) && (int) @filemtime($full) <= $cutoff && @unlink($full)) {
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * Đọc thông tin các tệp tin thông thường (bỏ qua tệp ẩn như `.gitignore`) trong một vùng lưu trữ.
     *
     * @return array<int, array{name: string, path: string, size: int, size_human: string, modified_at: ?string}>
     */
    private static function listFilesInArea(string $area): array
    {
        $dir = self::path($area);
        $items = [];

        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
                continue;
            }
            $full = $dir . '/' . $entry;
            if (!is_file($full)) {
                continue;
            }
            $size = (int) (@filesize($full) ?: 0);
            $mtime = (int) (@filemtime($full) ?: 0);
            $items[] = [
                'name' => $entry,
                'path' => $full,
                'size' => $size,
                'size_human' => FormatHelper::bytes($size),
                'modified_at' => $mtime > 0 ? FormatHelper::toIso($mtime) : null,
                '_mtime' => $mtime,
            ];
        }

        usort($items, static fn (array $a, array $b): int => $b['_mtime'] <=> $a['_mtime']);

        return array_map(static function (array $row): array {
            unset($row['_mtime']);

            return $row;
        }, $items);
    }
}
