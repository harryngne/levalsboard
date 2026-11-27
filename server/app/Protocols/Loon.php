<?php

declare(strict_types=1);

namespace App\Protocols;

use App\Contracts\ProtocolInterface;
use App\Support\AbstractProtocol;
use App\Xb\Protocols\Loon as XbLoon;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bộ sinh cấu hình đăng ký chuẩn PSR-4 cho ứng dụng Loon (iOS / macOS), tích hợp bộ lọc `loon.config`.
 */
class Loon extends XbLoon implements ProtocolInterface
{
    /**
     * Sinh danh sách máy chủ Loon kèm bộ lọc của Plugin.
     *
     * @return string|array<mixed>|Response
     */
    public function handle(): string|array|Response
    {
        return AbstractProtocol::runPipeline(
            $this->servers,
            is_array($this->user) ? $this->user : [],
            'loon',
            ['loon.config'],
            fn (): mixed => parent::handle()
        );
    }
}
