<?php

declare(strict_types=1);

namespace App\Protocols;

use App\Contracts\ProtocolInterface;
use App\Support\AbstractProtocol;
use App\Xb\Protocols\Clash as XbClash;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bộ sinh cấu hình đăng ký chuẩn PSR-4 cho ứng dụng Clash cổ điển, tích hợp bộ lọc `clash.config`.
 */
class Clash extends XbClash implements ProtocolInterface
{
    /**
     * Sinh cấu hình Clash YAML sau khi chạy qua chuỗi bộ lọc của Plugin.
     *
     * @return string|array<mixed>|Response
     */
    public function handle(): string|array|Response
    {
        return AbstractProtocol::runPipeline(
            $this->servers,
            is_array($this->user) ? $this->user : [],
            'clash',
            ['clash.config'],
            fn (): mixed => parent::handle()
        );
    }
}
