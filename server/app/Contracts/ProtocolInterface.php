<?php

declare(strict_types=1);

namespace App\Contracts;

use Symfony\Component\HttpFoundation\Response;

/**
 * Hợp đồng cho các bộ sinh cấu hình đăng ký (subscription protocol) theo từng ứng dụng khách.
 */
interface ProtocolInterface
{
    /**
     * Sinh nội dung cấu hình hoặc đối tượng phản hồi HTTP cho ứng dụng khách.
     *
     * @return string|array<mixed>|Response
     */
    public function handle(): string|array|Response;

    /**
     * Trả về danh sách từ khoá nhận diện User-Agent / tham số flag của ứng dụng khách.
     *
     * @return array<int, string>
     */
    public function getFlags(): array;
}
