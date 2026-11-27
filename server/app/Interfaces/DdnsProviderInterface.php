<?php

declare(strict_types=1);

namespace App\Interfaces;

/**
 * Giao diện nhà cung cấp dịch vụ DDNS tự động đồng bộ bản ghi A / AAAA cho máy chủ node.
 */
interface DdnsProviderInterface
{
    /**
     * Mã định danh nhà cung cấp DNS (ví dụ: cloudflare, route53, digitalocean...).
     */
    public function provider(): string;

    /**
     * Đồng bộ địa chỉ IP hiện tại của node lên bản ghi DNS tương ứng.
     *
     * @param array<string, mixed> $node Thông tin node (host, ddns_domain...)
     * @param string               $ip   Địa chỉ IPv4 hoặc IPv6 cần cập nhật
     * @param string               $type Loại bản ghi DNS ('A' hoặc 'AAAA')
     * @return array<string, mixed> Kết quả đồng bộ (danh sách IP vừa thêm / xoá)
     */
    public function syncRecord(array $node, string $ip, string $type = 'A'): array;
}
