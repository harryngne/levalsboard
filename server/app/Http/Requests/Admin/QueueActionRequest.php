<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Core\SessionBag;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Kiểm tra hợp lệ dữ liệu cho các thao tác điều khiển Hàng đợi / Horizon / Email từ bảng điều khiển Quản trị.
 */
class QueueActionRequest extends FormRequest
{
    public const ALLOWED_ACTIONS = [
        'retry',
        'retry_all',
        'delete_failed',
        'flush_failed',
        'delete_pending',
        'pause_horizon',
        'continue_horizon',
        'test_job',
        'run_tick',
        'retry_mail',
        'clear_sent_mail',
        'clear_mail_sent',
    ];

    public function authorize(): bool
    {
        if ($this->hasSession() && !(($_SESSION ?? null) instanceof SessionBag)) {
            $_SESSION = new SessionBag($this->session());
        }
        if (function_exists('ptAdminActor') && ptAdminActor() !== null) {
            return true;
        }
        return function_exists('ptAdminSession') ? ptAdminSession($this) : false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'action' => ['required', 'string', 'in:' . implode(',', self::ALLOWED_ACTIONS)],
            'id' => ['sometimes', 'nullable'],
            'queue' => ['sometimes', 'nullable', 'string', 'max:64'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'action.required' => 'Thiếu tên thao tác hàng đợi cần thực hiện.',
            'action.in' => 'Thao tác điều khiển hàng đợi không được hỗ trợ.',
        ];
    }
}
