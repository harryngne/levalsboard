<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\PanelOtaService;
use Illuminate\Console\Command;

/**
 * Worker CLI độc lập thực thi tiến trình cập nhật / khôi phục Levals PanelOTA™ ở nền
 * để không bị ảnh hưởng bởi giới hạn thời gian HTTP hay lúc khởi động lại Octane / PHP-FPM.
 */
class PanelOtaRunCommand extends Command
{
    protected $signature = 'panel:ota-run
        {--mode=update : Chế độ thực thi (update hoặc rollback)}
        {--backup= : Tên tệp sao lưu khi chạy rollback}
        {--force : Bắt buộc đồng bộ lại kể cả khi trùng phiên bản}';

    protected $description = 'Thực thi tiến trình cập nhật / khôi phục từ xa Levals PanelOTA™';

    public function handle(PanelOtaService $ota): int
    {
        $mode = strtolower(trim((string)$this->option('mode')));
        if (!in_array($mode, ['update', 'rollback'], true)) {
            $mode = 'update';
        }
        $backup = trim((string)$this->option('backup'));
        $force = (bool)$this->option('force');

        return $ota->executeCliPipeline($mode, $backup, $force);
    }
}
