<?php

declare(strict_types=1);

namespace App\Protocols;

use App\Contracts\ProtocolInterface;
use App\Support\AbstractProtocol;
use App\Xb\Protocols\ClashMeta as XbClashMeta;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bộ sinh cấu hình đăng ký chuẩn PSR-4 cho Clash Meta / Mihomo / Clash Verge / FlClash / NekoBox.
 */
class ClashMeta extends XbClashMeta implements ProtocolInterface
{
    /**
     * Sinh cấu hình Clash Meta YAML kèm bộ lọc `clashmeta.config` và `meta.config`.
     *
     * @return string|array<mixed>|Response
     */
    public function handle(): string|array|Response
    {
        return AbstractProtocol::runPipeline(
            $this->servers,
            is_array($this->user) ? $this->user : [],
            'clashmeta',
            ['clashmeta.config', 'meta.config'],
            fn (): mixed => parent::handle()
        );
    }
}
