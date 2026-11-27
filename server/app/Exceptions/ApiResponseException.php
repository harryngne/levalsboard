<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Core\ApiResponse;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ngoại lệ bọc phản hồi HTTP chuẩn PSR-4 để dừng luồng xử lý an toàn trên Laravel Octane.
 * Kế thừa trực tiếp từ App\Core\ApiResponse khi lớp gốc không khoá final,
 * và tự động dùng lớp tương thích RuntimeException nếu lớp gốc còn từ khoá final.
 */
if (class_exists(ApiResponse::class) && !(new ReflectionClass(ApiResponse::class))->isFinal()) {
    class ApiResponseException extends ApiResponse
    {
        /**
         * Khởi tạo ngoại lệ mang đối tượng phản hồi HTTP.
         */
        public function __construct(Response $response)
        {
            parent::__construct($response);
        }
    }
} else {
    class ApiResponseException extends RuntimeException
    {
        /**
         * Khởi tạo ngoại lệ mang đối tượng phản hồi HTTP tương thích hoàn toàn với App\Core\ApiResponse.
         */
        public function __construct(public readonly Response $response)
        {
            parent::__construct('api-response', $response->getStatusCode());
        }
    }
}
