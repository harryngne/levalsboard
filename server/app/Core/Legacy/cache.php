<?php
/*
 * Bộ nhớ đệm (bản 9.8): Redis → APCu → không có gì (tự chọn cái có sẵn).
 *
 * Dùng cho những thứ được đọc liên tục: các mã "rev" mà vòng long-poll kiểm tra mỗi giây,
 * trạng thái online, thời tiết, máy chủ TURN… Nhờ vậy CSDL gần như không bị hỏi khi hai người chỉ mở app.
 * Redis lỗi / tắt giữa chừng → tự quay về đọc CSDL, app không hỏng.
 */
declare(strict_types=1);

const CACHE_SETTING_TTL = 30;   // giây; ngắn để tự sửa nếu có ghi đè đồng thời

/** Trả về 'redis' | 'apcu' | '' */
function cacheBackend(): string {
    static $b = null;
    if (!empty($GLOBALS['__cache_off'])) return '';
    if ($b !== null) return $b;
    global $CFG;
    $r = is_array($CFG['redis'] ?? null) ? $CFG['redis'] : [];
    if (!empty($r['enabled']) && class_exists('Redis')) {
        if (cacheRedis()) return $b = 'redis';
    }
    if (function_exists('apcu_enabled') && apcu_enabled() && PHP_SAPI !== 'cli') return $b = 'apcu';
    return $b = '';
}
function cacheRedis(): ?Redis {
    static $r = false;
    if ($r !== false) return $r;
    global $CFG;
    $c = $CFG['redis'] ?? [];
    try {
        $x = new Redis();
        $ok = !empty($c['socket'])
            ? $x->pconnect((string)$c['socket'])
            : $x->pconnect((string)($c['host'] ?? '127.0.0.1'), (int)($c['port'] ?? 6379), 0.5);
        if (!$ok) throw new RedisException('connect');
        if (!empty($c['password'])) $x->auth((string)$c['password']);
        if (isset($c['db'])) $x->select((int)$c['db']);
        $x->setOption(Redis::OPT_READ_TIMEOUT, 1.0);
        return $r = $x;
    } catch (Throwable $e) {
        error_log('[vpn] Redis không kết nối được: ' . $e->getMessage());
        return $r = null;
    }
}
/** Tiền tố riêng cho từng bản cài (một Redis dùng chung cho nhiều web vẫn không lẫn dữ liệu) */
function cacheKey(string $k): string {
    static $p = null;
    if ($p === null) { global $CFG; $p = 'll:' . substr(hash('sha256', (string)($CFG['redis']['prefix'] ?? '') . __DIR__), 0, 10) . ':'; }
    return $p . $k;
}
function cacheGet(string $k) {
    try {
        switch (cacheBackend()) {
            case 'redis': $v = cacheRedis()->get(cacheKey($k)); return $v === false ? null : unserialize($v, ['allowed_classes' => false]);
            case 'apcu':  $v = apcu_fetch(cacheKey($k), $ok); return $ok ? $v : null;
        }
    } catch (Throwable $e) { cacheFailed($e); }
    return null;
}
function cacheSet(string $k, $v, int $ttl = 0): void {
    try {
        switch (cacheBackend()) {
            case 'redis': $ttl > 0 ? cacheRedis()->setex(cacheKey($k), $ttl, serialize($v)) : cacheRedis()->set(cacheKey($k), serialize($v)); break;
            case 'apcu':  apcu_store(cacheKey($k), $v, $ttl); break;
        }
    } catch (Throwable $e) { cacheFailed($e); }
}
/** Chỉ ghi nếu chưa có (dùng khi lấy từ CSDL lúc thiếu): không bao giờ đè lên giá trị mới hơn vừa được ghi */
function cacheAdd(string $k, $v, int $ttl): void {
    try {
        switch (cacheBackend()) {
            case 'redis': cacheRedis()->set(cacheKey($k), serialize($v), ['nx', 'ex' => $ttl]); break;
            case 'apcu':  apcu_add(cacheKey($k), $v, $ttl); break;
        }
    } catch (Throwable $e) { cacheFailed($e); }
}
function cacheDel(string ...$keys): void {
    try {
        switch (cacheBackend()) {
            case 'redis': cacheRedis()->del(array_map('cacheKey', $keys)); break;
            case 'apcu':  foreach ($keys as $k) apcu_delete(cacheKey($k)); break;
        }
    } catch (Throwable $e) { cacheFailed($e); }
}
/** Đọc nhiều khoá một lần (vòng long-poll). Trả về [key => value|null] */
function cacheMany(array $keys): array {
    $out = array_fill_keys($keys, null);
    try {
        if (cacheBackend() === 'redis') {
            $vals = cacheRedis()->mGet(array_map('cacheKey', $keys));
            foreach ($keys as $i => $k) if (($vals[$i] ?? false) !== false) $out[$k] = unserialize($vals[$i], ['allowed_classes' => false]);
        } elseif (cacheBackend() === 'apcu') {
            foreach ($keys as $k) { $v = apcu_fetch(cacheKey($k), $ok); if ($ok) $out[$k] = $v; }
        }
    } catch (Throwable $e) { cacheFailed($e); }
    return $out;
}
/** Giới hạn tốc độ dùng Redis (INCR + EXPIRE). Không có Redis → trả null để nơi gọi dùng cách cũ. */
function cacheHit(string $k, int $window): ?int {
    if (cacheBackend() !== 'redis') return null;
    try {
        $key = cacheKey('rl:' . $k);
        $n = cacheRedis()->incr($key);
        if ($n === 1) cacheRedis()->expire($key, $window);
        return (int)$n;
    } catch (Throwable $e) { cacheFailed($e); return null; }
}
function cacheFailed(Throwable $e): void {
    static $logged = false;
    if (!$logged) { error_log('[vpn] Bộ nhớ đệm lỗi, tạm dùng CSDL: ' . $e->getMessage()); $logged = true; }
    $GLOBALS['__cache_off'] = true;   // tắt bộ nhớ đệm cho phần còn lại của yêu cầu này
}
function cacheInfo(): array {
    $b = cacheBackend();
    $info = ['backend' => $b ?: 'none'];
    if ($b === 'redis') {
        try { $i = cacheRedis()->info('server'); $info['version'] = $i['redis_version'] ?? ''; } catch (Throwable $e) {}
    }
    return $info;
}
