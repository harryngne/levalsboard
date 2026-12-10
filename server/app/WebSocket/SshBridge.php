<?php

namespace App\WebSocket;

use phpseclib3\Common\Functions\Strings;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SSH2;

/**
 * Levals WebSSH Bridge (Levals tự phát triển): mở phiên PTY login shell thực thụ (`openShell`),
 * gửi gói RFC 4254 §6.7 `window-change` khi đổi kích thước xterm.js, và đọc không chặn (0ms `stream_select`)
 * để tích hợp trực tiếp vào vòng lặp sự kiện `Worker::$globalEvent` mà không làm nghẽn Workerman.
 */
class SshBridge extends SSH2
{
    private const MSG_IGNORE = 2;
    private const MSG_CHANNEL_REQUEST = 98;

    /** Chuẩn hoá private key (khử CRLF khi dán từ Windows) rồi đăng nhập bằng mật khẩu hoặc khoá riêng (+ passphrase nếu có). */
    public static function connectAndLogin(array $creds, int $timeout = 8): self
    {
        /** @var self $ssh */
        $ssh = self::loginAs(self::class, $creds, $timeout);
        return $ssh;
    }

    /** Levals SFTP: cùng cách đăng nhập (mật khẩu / khoá + passphrase, thông báo lỗi tiếng Việt) nhưng trả phiên SFTP. */
    public static function sftpLogin(array $creds, int $timeout = 8): \phpseclib3\Net\SFTP
    {
        /** @var \phpseclib3\Net\SFTP $sftp */
        $sftp = self::loginAs(\phpseclib3\Net\SFTP::class, $creds, $timeout);
        return $sftp;
    }

    /** @param class-string<SSH2> $class */
    private static function loginAs(string $class, array $creds, int $timeout): SSH2
    {
        $host = trim((string)($creds['host'] ?? ''));
        $port = max(1, min(65535, (int)($creds['port'] ?? 22))) ?: 22;
        $user = trim((string)($creds['user'] ?? 'root')) ?: 'root';
        $auth = ($creds['auth'] ?? 'password') === 'key' ? 'key' : 'password';
        $pass = (string)($creds['pass'] ?? '');
        $rawKey = str_replace(["\r\n", "\r"], "\n", trim((string)($creds['key'] ?? '')));

        $ssh = new $class($host, $port, $timeout);
        if ($auth === 'key') {
            if ($rawKey === '') {
                throw new \RuntimeException('Chưa nhập private key SSH.');
            }
            try {
                $keyObj = PublicKeyLoader::load($rawKey . "\n", $pass !== '' ? $pass : false);
            } catch (\Throwable $e) {
                throw new \RuntimeException('Private key hoặc passphrase không hợp lệ: ' . $e->getMessage());
            }
        }
        try {
            // phpseclib chỉ mở TCP khi login() → lỗi mạng (UnableToConnectException…) cũng nổ ở đây
            $ok = $ssh->login($user, $auth === 'key' ? $keyObj : $pass);
        } catch (\Throwable $e) {
            try { $ssh->disconnect(); } catch (\Throwable $e2) {}
            throw new \RuntimeException(
                "Không kết nối được tới {$host}:{$port} — {$e->getMessage()}. Kiểm tra: máy đích còn sống, cổng SSH ({$port}) đúng, "
                . 'và tường lửa cho phép IP máy chủ panel kết nối vào.'
            );
        }

        if (!$ok) {
            try { $ssh->disconnect(); } catch (\Throwable $e) {}
            throw new \RuntimeException(
                'Đăng nhập SSH thất bại: sai user hoặc '
                . ($auth === 'key' ? 'private key (máy đích chưa có public key trong ~/.ssh/authorized_keys)' : 'mật khẩu')
                . " tại {$host}:{$port}."
            );
        }
        return $ssh;
    }

    /** Mở shell đăng nhập tương tác thực thụ (`xterm-256color`) trên `CHANNEL_SHELL`. */
    public function openInteractiveShell(int $cols = 80, int $rows = 24): void
    {
        $cols = max(20, min(500, $cols));
        $rows = max(5, min(200, $rows));
        $this->setTerminal('xterm-256color');
        $this->setWindowSize($cols, $rows);
        $this->setKeepAlive(20);
        $this->setTimeout(8);
        if (!$this->openShell()) {
            throw new \RuntimeException('Máy chủ SSH từ chối mở shell tương tác (openShell).');
        }
        if (is_resource($this->fsock)) {
            @stream_set_read_buffer($this->fsock, 0);
        }
    }

    /** Gửi gói RFC 4254 §6.7 `window-change` trực tiếp vào kênh shell đang mở (SIGWINCH cho vim/htop/tmux/lvnode). */
    public function resizeShell(int $cols, int $rows): void
    {
        $cols = max(20, min(500, $cols));
        $rows = max(5, min(200, $rows));
        $this->setWindowSize($cols, $rows);
        if (
            $this->isConnected()
            && $this->isShellOpen()
            && isset($this->server_channels[self::CHANNEL_SHELL], $this->channel_status[self::CHANNEL_SHELL])
        ) {
            $pkt = Strings::packSSH2(
                'CNsCN4',
                self::MSG_CHANNEL_REQUEST,
                $this->server_channels[self::CHANNEL_SHELL],
                'window-change',
                0,
                $cols,
                $rows,
                0,
                0
            );
            $this->send_binary_packet($pkt);
        }
    }

    /** Kiểm tra tức thì (0ms) xem socket SSH có byte chờ đọc hoặc đã đóng chưa. */
    public function hasPendingBytes(): bool
    {
        if (!is_resource($this->fsock)) {
            return true;
        }
        // Gói đã giải mã nhưng còn nằm trong hàng đợi riêng của phpseclib (vd. nhận được khi writeShell chờ window-adjust)
        // sẽ không làm socket "readable" nữa → phải kiểm tra trực tiếp, nếu không output bị kẹt tới lần gõ phím kế tiếp.
        if ($this->hasBufferedChannelData()) {
            return true;
        }
        if (@feof($this->fsock)) {
            return true;
        }
        $meta = @stream_get_meta_data($this->fsock);
        if (!empty($meta['unread_bytes'])) {
            return true;
        }
        $r = [$this->fsock];
        $w = null;
        $e = null;
        $n = @stream_select($r, $w, $e, 0, 0);
        return $n !== false && $n > 0;
    }

    /** `SSH2::$channel_buffers` là private → đọc qua closure gắn phạm vi lớp cha. */
    private function hasBufferedChannelData(): bool
    {
        static $peek = null;
        if ($peek === null) {
            $peek = \Closure::bind(
                static fn(SSH2 $s, int $ch): bool => !empty($s->channel_buffers[$ch]),
                null,
                SSH2::class
            );
        }
        try {
            return $peek($this, self::CHANNEL_SHELL);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Hút toàn bộ các gói dữ liệu PTY hiện có (tối đa `$maxPackets` gói mỗi nhịp để nhường vòng lặp sự kiện).
     * @return array{data: string, closed: bool}
     */
    public function drainOutput(bool $forceFirst = false, int $maxPackets = 32): array
    {
        $buf = '';
        for ($i = 0; $i < $maxPackets; $i++) {
            if (!$this->isConnected() || !$this->isShellOpen()) {
                return ['data' => $buf, 'closed' => true];
            }
            if ($i > 0 || !$forceFirst) {
                if (!$this->hasPendingBytes()) {
                    break;
                }
            }
            $this->setTimeout(0.03);
            $chunk = $this->get_channel_packet(self::CHANNEL_SHELL);
            if (is_string($chunk)) {
                $buf .= $chunk;
                continue;
            }
            if ($chunk === false || !$this->isConnected() || !$this->isShellOpen()) {
                return ['data' => $buf, 'closed' => true];
            }
            // $chunk === true khi hết thời gian chờ 30ms mà gói chưa trọn vẹn — dừng vòng hiện tại
            break;
        }
        return ['data' => $buf, 'closed' => !$this->isConnected() || !$this->isShellOpen()];
    }

    /** Ghi dữ liệu bàn phím vào kênh shell. */
    public function writeShell(string $data, float $timeout = 2.0): bool
    {
        if ($data === '') {
            return true;
        }
        if (!$this->isConnected() || !$this->isShellOpen()) {
            return false;
        }
        $this->setTimeout($timeout);
        $this->write($data, self::CHANNEL_SHELL);
        return true;
    }

    /** Gửi gói `SSH_MSG_IGNORE` giữ kết nối TCP sống qua NAT / tường lửa mà không mở thêm kênh. */
    public function sendKeepAliveIgnore(): bool
    {
        if (!$this->isConnected() || !$this->isShellOpen() || !is_resource($this->fsock)) {
            return false;
        }
        $this->send_binary_packet(pack('CN', self::MSG_IGNORE, 0));
        return true;
    }
}
