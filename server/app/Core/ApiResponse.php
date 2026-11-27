<?php
namespace App\Core;

use Symfony\Component\HttpFoundation\Response;

/**
 * Thay cho "echo …; exit;" của bản PHP thuần: out()/fail()/serveFile() ném ngoại lệ này,
 * ApiController bắt lại và trả về cho Laravel. Octane giữ tiến trình sống nên không được exit.
 */
class ApiResponse extends \RuntimeException
{
    public function __construct(public readonly Response $response)
    {
        parent::__construct('api-response', $response->getStatusCode());
    }
}
