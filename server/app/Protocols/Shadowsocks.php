<?php

declare(strict_types=1);

namespace App\Protocols;

use App\Contracts\ProtocolInterface;
use App\Support\AbstractProtocol;
use App\Xb\Protocols\Shadowsocks as XbShadowsocks;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bộ sinh cấu hình đăng ký JSON SIP008 chuẩn PSR-4 cho ứng dụng Shadowsocks, tích hợp bộ lọc `shadowsocks.config`.
 */
class Shadowsocks extends XbShadowsocks implements ProtocolInterface
{
    /**
     * Sinh dữ liệu JSON SIP008 Shadowsocks kèm bộ lọc của Plugin.
     *
     * @return string|array<mixed>|Response
     */
    public function handle(): string|array|Response
    {
        return AbstractProtocol::runPipeline(
            $this->servers,
            is_array($this->user) ? $this->user : [],
            'shadowsocks',
            ['shadowsocks.config'],
            fn (): mixed => parent::handle()
        );
    }
}
