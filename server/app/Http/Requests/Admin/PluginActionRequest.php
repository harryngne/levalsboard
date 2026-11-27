<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Core\SessionBag;
use App\Services\Plugin\PluginManager;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Kiểm tra hợp lệ dữ liệu đầu vào cho các thao tác quản trị Plugin (cài đặt, bật/tắt, cấu hình, tải lên, xoá).
 */
class PluginActionRequest extends FormRequest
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
        if ($this->hasFile('file')) {
            return [
                'file' => ['required', 'file', 'max:10240'],
            ];
        }

        return [
            'code' => ['required', 'string', 'max:64', 'regex:' . PluginManager::CODE_REGEX],
            'config' => ['sometimes', 'nullable', 'array'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'code.required' => 'Thiếu mã định danh plugin (code).',
            'code.regex' => 'Mã plugin không hợp lệ (chỉ gồm chữ thường, số và dấu gạch dưới).',
            'file.required' => 'Vui lòng chọn tệp nén .zip để tải lên.',
            'file.max' => 'Dung lượng gói plugin không được vượt quá 10 MB.',
        ];
    }
}
