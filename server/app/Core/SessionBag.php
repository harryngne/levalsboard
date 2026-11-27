<?php
namespace App\Core;

use Illuminate\Contracts\Session\Session;
use Illuminate\Session\NullSessionHandler;

/**
 * $_SESSION của mã cũ, nối vào phiên Laravel (file/redis) — đặt lại cho MỖI yêu cầu (an toàn với Octane).
 * Mã cũ vẫn viết $_SESSION['csrf'], unset($_SESSION['x'])… như bình thường.
 */
final class SessionBag implements \ArrayAccess
{
    public function __construct(private Session $s) {}

    public function offsetExists(mixed $k): bool { return $this->s->has($k) && $this->s->get($k) !== null; }
    public function offsetGet(mixed $k): mixed { return $this->s->get($k); }
    public function offsetSet(mixed $k, mixed $v): void { $this->s->put($k, $v); }
    public function offsetUnset(mixed $k): void { $this->s->forget($k); }

    private static function store(): Session { return request()->session(); }

    /** = session_write_close(): yêu cầu chỉ đọc (vd. long-poll 20 giây) không ghi đè phiên lúc kết thúc */
    public static function readOnly(): void
    {
        $s = self::store();
        if (method_exists($s, 'setHandler')) $s->setHandler(new NullSessionHandler());
    }
    /** = session_regenerate_id(true) + $_SESSION = [...] */
    public static function reset(array $data): void
    {
        $s = self::store();
        $s->flush();
        foreach ($data as $k => $v) $s->put($k, $v);
    }
    public static function regenerate(): void { self::store()->migrate(true); }
    public static function destroy(): void { self::store()->invalidate(); }
}
