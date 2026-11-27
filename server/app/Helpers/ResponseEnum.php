<?php

declare(strict_types=1);

namespace App\Helpers;

/**
 * Tập hợp các hằng số mã trạng thái HTTP và mã lỗi chuỗi chuẩn của REST API Levals VPN.
 */
final class ResponseEnum
{
    // Mã trạng thái HTTP thông dụng
    public const HTTP_OK = 200;
    public const HTTP_CREATED = 201;
    public const HTTP_NO_CONTENT = 204;
    public const HTTP_BAD_REQUEST = 400;
    public const HTTP_UNAUTHORIZED = 401;
    public const HTTP_PAYMENT_REQUIRED = 402;
    public const HTTP_FORBIDDEN = 403;
    public const HTTP_NOT_FOUND = 404;
    public const HTTP_METHOD_NOT_ALLOWED = 405;
    public const HTTP_CONFLICT = 409;
    public const HTTP_GONE = 410;
    public const HTTP_PAYLOAD_TOO_LARGE = 413;
    public const HTTP_UNSUPPORTED_MEDIA_TYPE = 415;
    public const HTTP_UNPROCESSABLE = 422;
    public const HTTP_LOCKED = 423;
    public const HTTP_TOO_MANY_REQUESTS = 429;
    public const HTTP_INTERNAL_ERROR = 500;
    public const HTTP_BAD_GATEWAY = 502;
    public const HTTP_UNAVAILABLE = 503;
    public const HTTP_GATEWAY_TIMEOUT = 504;

    // Mã định danh lỗi dạng chuỗi cho ứng dụng khách
    public const CODE_OK = 'ok';
    public const CODE_BAD_REQUEST = 'bad_request';
    public const CODE_UNAUTHORIZED = 'unauthorized';
    public const CODE_NEED_TOPUP = 'need_topup';
    public const CODE_FORBIDDEN = 'forbidden';
    public const CODE_NOT_FOUND = 'not_found';
    public const CODE_METHOD_NOT_ALLOWED = 'method_not_allowed';
    public const CODE_CONFLICT = 'conflict';
    public const CODE_GONE = 'gone';
    public const CODE_PAYLOAD_TOO_LARGE = 'payload_too_large';
    public const CODE_UNSUPPORTED_MEDIA_TYPE = 'unsupported_media_type';
    public const CODE_UNPROCESSABLE = 'unprocessable';
    public const CODE_LOCKED = 'locked';
    public const CODE_RATE_LIMITED = 'rate_limited';
    public const CODE_PLUGIN_ERROR = 'plugin_error';
    public const CODE_SERVER_ERROR = 'server_error';
    public const CODE_BAD_GATEWAY = 'bad_gateway';
    public const CODE_UNAVAILABLE = 'unavailable';
    public const CODE_TIMEOUT = 'timeout';

    /**
     * Bảng ánh xạ từ mã trạng thái HTTP sang mã lỗi chuỗi mặc định.
     *
     * @var array<int, string>
     */
    public const STATUS_CODE_MAP = [
        self::HTTP_BAD_REQUEST => self::CODE_BAD_REQUEST,
        self::HTTP_UNAUTHORIZED => self::CODE_UNAUTHORIZED,
        self::HTTP_PAYMENT_REQUIRED => self::CODE_NEED_TOPUP,
        self::HTTP_FORBIDDEN => self::CODE_FORBIDDEN,
        self::HTTP_NOT_FOUND => self::CODE_NOT_FOUND,
        self::HTTP_METHOD_NOT_ALLOWED => self::CODE_METHOD_NOT_ALLOWED,
        self::HTTP_CONFLICT => self::CODE_CONFLICT,
        self::HTTP_GONE => self::CODE_GONE,
        self::HTTP_PAYLOAD_TOO_LARGE => self::CODE_PAYLOAD_TOO_LARGE,
        self::HTTP_UNSUPPORTED_MEDIA_TYPE => self::CODE_UNSUPPORTED_MEDIA_TYPE,
        self::HTTP_UNPROCESSABLE => self::CODE_UNPROCESSABLE,
        self::HTTP_LOCKED => self::CODE_LOCKED,
        self::HTTP_TOO_MANY_REQUESTS => self::CODE_RATE_LIMITED,
        self::HTTP_INTERNAL_ERROR => self::CODE_SERVER_ERROR,
        self::HTTP_BAD_GATEWAY => self::CODE_BAD_GATEWAY,
        self::HTTP_UNAVAILABLE => self::CODE_UNAVAILABLE,
        self::HTTP_GATEWAY_TIMEOUT => self::CODE_TIMEOUT,
    ];

    /**
     * Không cho phép khởi tạo lớp chỉ chứa hằng số.
     */
    private function __construct()
    {
    }

    /**
     * Tra cứu mã lỗi chuỗi tương ứng với mã trạng thái HTTP.
     */
    public static function codeForStatus(int $status): string
    {
        return self::STATUS_CODE_MAP[$status] ?? ($status >= 500 ? self::CODE_SERVER_ERROR : self::CODE_BAD_REQUEST);
    }
}
