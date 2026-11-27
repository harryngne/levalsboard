<?php

declare(strict_types=1);

namespace App\Protocols;

use App\Contracts\ProtocolInterface;
use App\Support\AbstractProtocol;
use App\Xb\Protocols\Stash as XbStash;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bộ sinh cấu hình đăng ký chuẩn PSR-4 cho ứng dụng Stash (iOS / macOS), tích hợp bộ lọc `stash.config`.
 */
class Stash extends XbStash implements ProtocolInterface
{
    /**
     * Sinh cấu hình Stash YAML kèm bộ lọc của Plugin.
     *
     * @return string|array<mixed>|Response
     */
    public function handle(): string|array|Response
    {
        return AbstractProtocol::runPipeline(
            $this->servers,
            is_array($this->user) ? $this->user : [],
            'stash',
            ['stash.config'],
            fn (): mixed => parent::handle()
        );
    }
}
