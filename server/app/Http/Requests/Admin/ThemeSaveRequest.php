<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Core\SessionBag;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Kiểm tra dữ liệu đầu vào khi quản trị viên lưu hoặc đặt lại cấu hình Giao diện Landing & Cổng khách hàng.
 */
class ThemeSaveRequest extends FormRequest
{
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
            'target' => ['sometimes', 'string', 'in:all,landing,portal'],
            'landing_cfg' => ['sometimes', 'array'],
            'portal_ui' => ['sometimes', 'array'],
            'landing_meta' => ['sometimes', 'array'],
            'landing_meta.pt_landing_hosts' => ['sometimes', 'nullable', 'string', 'max:500'],
            'landing_meta.pt_landing_title' => ['sometimes', 'nullable', 'string', 'max:120'],
            'landing_meta.pt_landing_sub' => ['sometimes', 'nullable', 'string', 'max:300'],
            'landing_meta.pt_landing_plans' => ['sometimes', 'nullable'],
            'landing_meta.pt_landing_faq' => ['sometimes', 'nullable', 'string', 'max:8000'],
            'landing_meta.pt_accent' => ['sometimes', 'nullable', 'string', 'max:16'],
            'meta' => ['sometimes', 'array'],
            'meta.landing_hosts' => ['sometimes', 'nullable', 'string', 'max:500'],
            'meta.landing_title' => ['sometimes', 'nullable', 'string', 'max:120'],
            'meta.landing_sub' => ['sometimes', 'nullable', 'string', 'max:300'],
            'meta.landing_plans' => ['sometimes', 'nullable'],
            'meta.landing_faq' => ['sometimes', 'nullable', 'string', 'max:8000'],
            'meta.accent' => ['sometimes', 'nullable', 'string', 'max:16'],
        ];
    }
}
