<?php
namespace App\Http\Middleware;

use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Cookie\Middleware\EncryptCookies as Base;
use Symfony\Component\HttpFoundation\Request;

/** 2.2.1 · Cookie phiên không còn ở dạng mã hoá đặc trưng (eyJpdiI6…mac…) — giá trị chỉ là mã phiên ngẫu nhiên 40 ký tự.
 *  Cookie cũ (đã mã hoá) vẫn đọc được → khách không bị đăng xuất; lần trả lời kế tiếp ghi lại dạng mới. */
class EncryptCookies extends Base
{
    protected function decrypt(Request $request)
    {
        $name = (string)config('session.cookie');
        $raw = $request->cookies->get($name);
        $request = parent::decrypt($request);
        if (is_string($raw) && str_starts_with($raw, 'eyJ')) {
            try {
                $v = $this->encrypter->decrypt($raw, static::serialized($name));
                $v = CookieValuePrefix::validate($name, $v, $this->encrypter->getAllKeys());
                $request->cookies->set($name, is_string($v) ? $v : null);
            } catch (\Throwable $e) { $request->cookies->set($name, null); }
        }
        return $request;
    }
}
