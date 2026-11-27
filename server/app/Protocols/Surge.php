<?php

declare(strict_types=1);

namespace App\Protocols;

use App\Contracts\ProtocolInterface;
use App\Support\AbstractProtocol;
use App\Xb\Protocols\Surge as XbSurge;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bộ sinh cấu hình đăng ký chuẩn PSR-4 cho Surge (iOS / macOS), tích hợp bộ lọc `surge.config`.
 */
class Surge extends XbSurge implements ProtocolInterface
{
    /**
     * Sinh cấu hình Surge kèm bộ lọc của Plugin.
     *
     * @return string|array<mixed>|Response
     */
    public function handle(): string|array|Response
    {
        return AbstractProtocol::runPipeline(
            $this->servers,
            is_array($this->user) ? $this->user : [],
            'surge',
            ['surge.config'],
            fn (): mixed => parent::handle()
        );
    }
}
