<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Chuẩn hoá dữ liệu JSON cho một bản ghi Job đang chờ, đã chạy gần đây hoặc thư trong hàng đợi email.
 */
class JobResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $row = is_array($this->resource) ? $this->resource : (array)$this->resource;

        return [
            'id' => $row['id'] ?? null,
            'uuid' => $row['uuid'] ?? null,
            'name' => (string)($row['name'] ?? 'UnknownJob'),
            'queue' => (string)($row['queue'] ?? 'default'),
            'status' => (string)($row['status'] ?? 'pending'),
            'attempts' => (int)($row['attempts'] ?? 0),
            'runtime_ms' => $row['runtime_ms'] ?? null,
            'to_email' => $row['to_email'] ?? null,
            'subject' => $row['subject'] ?? null,
            'last_error' => $row['last_error'] ?? null,
            'exception' => $row['exception'] ?? ($row['last_error'] ?? null),
            'payload' => $row['payload'] ?? null,
            'reserved_at' => $row['reserved_at'] ?? null,
            'available_at' => $row['available_at'] ?? null,
            'created_at' => $row['created_at'] ?? null,
            'completed_at' => $row['completed_at'] ?? null,
            'sent_at' => $row['sent_at'] ?? null,
        ];
    }
}
