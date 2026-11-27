<?php

declare(strict_types=1);

namespace App\Protocols;

use App\Contracts\ProtocolInterface;
use App\Support\AbstractProtocol;
use App\Xb\Protocols\SingBox as XbSingBox;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bộ sinh cấu hình đăng ký JSON chuẩn PSR-4 cho sing-box / Hiddify / SFM.
 */
class SingBox extends XbSingBox implements ProtocolInterface
{
    /**
     * Sinh cấu hình JSON sing-box kèm bộ lọc `sing-box.config` và `singbox.config`.
     *
     * @return string|array<mixed>|Response
     */
    public function handle(): string|array|Response
    {
        return AbstractProtocol::runPipeline(
            $this->servers,
            is_array($this->user) ? $this->user : [],
            'sing-box',
            ['sing-box.config', 'singbox.config'],
            fn (): mixed => parent::handle()
        );
    }
}
