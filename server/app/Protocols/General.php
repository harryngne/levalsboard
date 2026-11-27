<?php

declare(strict_types=1);

namespace App\Protocols;

use App\Contracts\ProtocolInterface;
use App\Support\AbstractProtocol;
use App\Xb\Protocols\General as XbGeneral;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bộ sinh cấu hình đăng ký đa năng (URI Base64) cho v2rayN, v2rayNG, PassWall, SagerNet...
 */
class General extends XbGeneral implements ProtocolInterface
{
    /**
     * Sinh chuỗi danh sách URI mã hoá Base64 kèm bộ lọc `general.config`.
     *
     * @return string|array<mixed>|Response
     */
    public function handle(): string|array|Response
    {
        return AbstractProtocol::runPipeline(
            $this->servers,
            is_array($this->user) ? $this->user : [],
            'general',
            ['general.config'],
            fn (): mixed => parent::handle()
        );
    }
}
