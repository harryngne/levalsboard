<?php

declare(strict_types=1);

namespace App\Traits;

use App\Helpers\SecurityHelper;
use App\Utils\CryptoBox;

/**
 * Trait tự động mã hoá tĩnh AES-256-GCM khi ghi và giải mã trong suốt khi đọc các cài đặt nhạy cảm.
 */
trait EncryptsSettings
{
    /**
     * Ghi đè phương thức đọc thuộc tính của Eloquent để tự động giải mã chuỗi enc:v1:...
     */
    public function getAttributeValue($key): mixed
    {
        $value = parent::getAttributeValue($key);

        if (is_string($value) && $this->shouldHandleSettingEncryption((string) $key) && CryptoBox::isSealed($value)) {
            return SecurityHelper::openSecret($value);
        }

        return $value;
    }

    /**
     * Ghi đè phương thức gán thuộc tính của Eloquent để tự động niêm phong khoá bí mật trước khi lưu CSDL.
     */
    public function setAttribute($key, $value): mixed
    {
        if (is_string($value) && $value !== '' && $this->shouldSealAttribute((string) $key)) {
            $plain = CryptoBox::isSealed($value) ? SecurityHelper::openSecret($value) : $value;
            $value = SecurityHelper::sealSecret($plain);
        }

        return parent::setAttribute($key, $value);
    }

    /**
     * Kiểm tra cột hiện tại có phải cột chứa giá trị cài đặt cần giải mã tự động hay không.
     */
    protected function shouldHandleSettingEncryption(string $attribute): bool
    {
        $columns = property_exists($this, 'encryptedColumns') && is_array($this->encryptedColumns)
            ? $this->encryptedColumns
            : ['v', 'value'];

        return in_array($attribute, $columns, true);
    }

    /**
     * Kiểm tra bản ghi cài đặt hiện tại có thuộc danh sách khoá bí mật cần mã hoá tĩnh hay không.
     */
    protected function shouldSealAttribute(string $attribute): bool
    {
        if (!$this->shouldHandleSettingEncryption($attribute)) {
            return false;
        }

        $settingKey = (string) ($this->attributes['k'] ?? $this->attributes['key'] ?? '');
        if ($settingKey !== '') {
            return SecurityHelper::isSecretSetting($settingKey);
        }

        return property_exists($this, 'alwaysEncrypt') && $this->alwaysEncrypt === true;
    }
}
