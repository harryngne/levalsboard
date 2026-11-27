<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Chuẩn hoá dữ liệu JSON cho một bản ghi Job thất bại (`failed_jobs` / Horizon Failed Job).
 */
class FailedJobResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $row = is_array($this->resource) ? $this->resource : (array)$this->resource;
        $exception = (string)($row['exception'] ?? '');
        $firstLine = trim(strtok($exception, "\r\n") ?: '');

        return [
            'id' => $row['id'] ?? null,
            'uuid' => (string)($row['uuid'] ?? ''),
            'name' => (string)($row['name'] ?? 'UnknownJob'),
            'connection' => (string)($row['connection'] ?? ''),
            'queue' => (string)($row['queue'] ?? 'default'),
            'status' => 'failed',
            'attempts' => (int)($row['attempts'] ?? 1),
            'summary' => mb_substr($firstLine, 0, 240),
            'exception' => $exception,
            'payload' => $row['payload'] ?? null,
            'failed_at' => $row['failed_at'] ?? null,
            'created_at' => $row['created_at'] ?? ($row['failed_at'] ?? null),
        ];
    }
}
