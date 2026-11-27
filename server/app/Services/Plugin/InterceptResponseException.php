<?php

declare(strict_types=1);

namespace App\Services\Plugin;

use Exception;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Ngoại lệ dùng để plugin ngắt sớm luồng xử lý yêu cầu và trả về phản hồi HTTP tuỳ chỉnh ngay lập tức (tương thích Xboard).
 */
class InterceptResponseException extends Exception
{
    /**
     * Khởi tạo ngoại lệ chứa đối tượng phản hồi HTTP cần trả thẳng về trình duyệt / client.
     */
    public function __construct(
        public Response $response,
        string $message = 'Phản hồi đã được plugin chặn và xử lý sớm.',
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * Lấy đối tượng Response đã đính kèm khi plugin gọi intercept().
     */
    public function getResponse(): Response
    {
        return $this->response;
    }
}
