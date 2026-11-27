<?php

declare(strict_types=1);

namespace App\Protocols;

use App\Contracts\ProtocolInterface;
use App\Support\AbstractProtocol;
use App\Xb\Protocols\Shadowrocket as XbShadowrocket;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bộ sinh cấu hình đăng ký chuẩn PSR-4 cho ứng dụng Shadowrocket (iOS), tích hợp bộ lọc `shadowrocket.config`.
 */
class Shadowrocket extends XbShadowrocket implements ProtocolInterface
{
    /**
     * Sinh danh sách URI mã hoá Base64 cho Shadowrocket kèm bộ lọc của Plugin.
     *
     * @return string|array<mixed>|Response
     */
    public function handle(): string|array|Response
    {
        return AbstractProtocol::runPipeline(
            $this->servers,
            is_array($this->user) ? $this->user : [],
            'shadowrocket',
            ['shadowrocket.config'],
            fn (): mixed => parent::handle()
        );
    }
}
