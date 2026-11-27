<?php

declare(strict_types=1);

namespace App\Protocols;

use App\Contracts\ProtocolInterface;
use App\Support\AbstractProtocol;
use App\Xb\Protocols\Surfboard as XbSurfboard;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bộ sinh cấu hình đăng ký chuẩn PSR-4 cho ứng dụng Surfboard (Android), tích hợp bộ lọc `surfboard.config`.
 */
class Surfboard extends XbSurfboard implements ProtocolInterface
{
    /**
     * Sinh cấu hình Surfboard kèm bộ lọc của Plugin.
     *
     * @return string|array<mixed>|Response
     */
    public function handle(): string|array|Response
    {
        return AbstractProtocol::runPipeline(
            $this->servers,
            is_array($this->user) ? $this->user : [],
            'surfboard',
            ['surfboard.config'],
            fn (): mixed => parent::handle()
        );
    }
}
