<?php

declare(strict_types=1);

namespace App\Protocols;

use App\Contracts\ProtocolInterface;
use App\Support\AbstractProtocol;
use App\Xb\Protocols\QuantumultX as XbQuantumultX;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bộ sinh cấu hình đăng ký chuẩn PSR-4 cho ứng dụng Quantumult X (iOS).
 */
class QuantumultX extends XbQuantumultX implements ProtocolInterface
{
    /**
     * Sinh danh sách máy chủ Quantumult X kèm bộ lọc `quantumultx.config` và `quantumult-x.config`.
     *
     * @return string|array<mixed>|Response
     */
    public function handle(): string|array|Response
    {
        return AbstractProtocol::runPipeline(
            $this->servers,
            is_array($this->user) ? $this->user : [],
            'quantumultx',
            ['quantumultx.config', 'quantumult-x.config'],
            fn (): mixed => parent::handle()
        );
    }
}
