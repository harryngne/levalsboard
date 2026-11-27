<?php

declare(strict_types=1);

namespace App\Jobs;

/**
 * Job đồng bộ bản ghi DNS động (DDNS) cho các máy chủ node có địa chỉ IP thay đổi.
 */
class DdnsSyncJob extends VpnJob
{
    public int $timeout = 60;

    public function __construct(public ?int $nodeId = null)
    {
        $this->onQueue('default');
    }

    /**
     * Chạy đồng bộ DDNS cho một node chỉ định hoặc quét toàn bộ các node đang chờ đồng bộ (`pxDdnsTick`).
     */
    public function handle(): void
    {
        $this->fresh();

        if ($this->nodeId !== null && $this->nodeId > 0) {
            if (function_exists('pxNode') && function_exists('pxDdnsRun')) {
                $node = pxNode($this->nodeId);
                if ($node) {
                    pxDdnsRun($node);
                }
            }
            return;
        }

        if (function_exists('pxDdnsTick')) {
            pxDdnsTick();
        }
    }
}
