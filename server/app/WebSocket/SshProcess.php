<?php

namespace App\WebSocket;

use Workerman\Timer;
use Workerman\Worker;

/**
 * Levals WebSSH — tiến trình con cho mỗi phiên SSH (Levals tự phát triển).
 *
 * Mọi thao tác chặn của phpseclib (bắt tay TCP/SSH, đăng nhập, openShell, chờ window-adjust khi dán nhiều dữ liệu)
 * chạy trong một tiến trình con tách bằng `pcntl_fork` (Workerman vốn bắt buộc pcntl; KHÔNG cần `proc_open`/`exec`,
 * giữ nguyên `disable_functions` đã gia cố của aaPanel). ws-server chỉ đọc/ghi một cặp Unix socket không chặn qua
 * vòng lặp sự kiện Workerman, nên một máy SSH chậm/chết không còn làm đứng kết nối WebSocket của các node.
 *
 * Khung trên socket: 1 byte loại + 4 byte độ dài (big-endian) + dữ liệu.
 *   ws-server → con: D (phím gõ), Z (đổi kích thước JSON), Q (thoát)
 *   con → ws-server: R (sẵn sàng JSON), E (lỗi, văn bản), D (output PTY), C (phiên đóng)
 */
final class SshProcess
{
    private const MAX_FRAME = 4 * 1024 * 1024;
    private const KEEPALIVE_SEC = 30;

    private int $pid = 0;
    /** @var resource|null cặp Unix socket phía ws-server (đọc + ghi) */
    private $sock;
    private string $rbuf = '';
    private string $wbuf = '';
    private bool $watchWrite = false;
    private bool $closed = false;

    /** @var callable(array):void */ public $onReady;
    /** @var callable(string):void */ public $onError;
    /** @var callable(string):void */ public $onData;
    /** @var callable():void */ public $onClosed;

    public static function frame(string $type, string $payload): string
    {
        return $type . pack('N', strlen($payload)) . $payload;
    }

    /** Tách các khung trọn vẹn khỏi $buf. @return list<array{0:string,1:string}> */
    public static function parseFrames(string &$buf): array
    {
        $out = [];
        while (strlen($buf) >= 5) {
            $len = unpack('N', substr($buf, 1, 4))[1];
            if ($len > self::MAX_FRAME) {
                throw new \RuntimeException('khung WebSSH quá lớn');
            }
            if (strlen($buf) < 5 + $len) {
                break;
            }
            $out[] = [$buf[0], substr($buf, 5, $len)];
            $buf = (string)substr($buf, 5 + $len);
        }
        return $out;
    }

    /** Tách tiến trình con (không chặn vòng lặp sự kiện); thông tin đăng nhập nằm sẵn trong bộ nhớ con, không qua argv/env/đĩa. */
    public static function start(array $creds, int $cols, int $rows): self
    {
        if (!function_exists('pcntl_fork') || !function_exists('stream_socket_pair')) {
            throw new \RuntimeException('Thiếu pcntl_fork/stream_socket_pair — không mở được phiên WebSSH.');
        }
        $pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if (!$pair) throw new \RuntimeException('Không tạo được kênh nội bộ cho WebSSH (stream_socket_pair).');
        [$parentEnd, $childEnd] = $pair;
        $pid = pcntl_fork();
        if ($pid === -1) {
            @fclose($parentEnd); @fclose($childEnd);
            throw new \RuntimeException('Không tách được tiến trình WebSSH (pcntl_fork).');
        }
        if ($pid === 0) {
            // ── Tiến trình con ──
            @fclose($parentEnd);
            self::childDetach();
            try { self::childMain($childEnd, $creds, $cols, $rows); } catch (\Throwable $e) {}
            @fclose($childEnd);
            // Tự SIGKILL: không chạy destructor/shutdown handler kế thừa (PDO COM_QUIT, Workerman…) làm hỏng tiến trình cha.
            posix_kill(posix_getpid(), SIGKILL);
            exit(0);
        }
        @fclose($childEnd);
        $p = new self();
        $p->pid = $pid;
        $p->sock = $parentEnd;
        stream_set_blocking($p->sock, false);
        Worker::$globalEvent->onReadable($p->sock, fn() => $p->handleReadable());
        return $p;
    }

    /** Con: trả tín hiệu về mặc định và đóng socket nghe/kết nối WebSocket kế thừa (để cha đóng kết nối là đóng thật). */
    private static function childDetach(): void
    {
        if (function_exists('pcntl_async_signals')) @pcntl_async_signals(false);
        foreach ([SIGINT, SIGTERM, SIGHUP, SIGQUIT, SIGUSR1, SIGUSR2, SIGPIPE, SIGIO] as $sig) {
            @pcntl_signal($sig, $sig === SIGPIPE ? SIG_IGN : SIG_DFL);
        }
        if (function_exists('posix_setsid')) @posix_setsid();
        // Kể cả khi lỗi fatal: tự SIGKILL trước khi PHP chạy destructor của tài nguyên kế thừa (PDO/Redis dùng chung socket với cha)
        register_shutdown_function(static function () { posix_kill(posix_getpid(), SIGKILL); });
        foreach (Worker::getAllWorkers() as $w) {
            try { $ms = $w->getMainSocket(); if (is_resource($ms)) @fclose($ms); } catch (\Throwable $e) {}
            foreach ($w->connections ?? [] as $c) {
                try { $cs = $c->getSocket(); if (is_resource($cs)) @fclose($cs); } catch (\Throwable $e) {}
            }
        }
    }

    public function input(string $data): void
    {
        if ($data !== '') $this->send('D', $data);
    }

    public function resize(int $cols, int $rows): void
    {
        $this->send('Z', json_encode(['cols' => $cols, 'rows' => $rows]));
    }

    private function send(string $type, string $payload): void
    {
        if ($this->closed || !$this->sock) return;
        $this->wbuf .= self::frame($type, $payload);
        $this->flush();
    }

    private function flush(): void
    {
        if ($this->closed || !$this->sock) return;
        while ($this->wbuf !== '') {
            $n = @fwrite($this->sock, $this->wbuf);
            if ($n === false) { $this->fail(); return; }
            if ($n === 0) break;
            $this->wbuf = (string)substr($this->wbuf, $n);
        }
        if ($this->wbuf !== '' && !$this->watchWrite) {
            $this->watchWrite = true;
            Worker::$globalEvent->onWritable($this->sock, fn() => $this->flush());
        } elseif ($this->wbuf === '' && $this->watchWrite) {
            $this->watchWrite = false;
            Worker::$globalEvent->offWritable($this->sock);
        }
    }

    private function handleReadable(): void
    {
        if ($this->closed || !$this->sock) return;
        $chunk = @fread($this->sock, 65536);
        if ($chunk === false || ($chunk === '' && feof($this->sock))) { $this->fail(); return; }
        $this->rbuf .= $chunk;
        try {
            foreach (self::parseFrames($this->rbuf) as [$t, $d]) {
                if ($this->closed) return;
                switch ($t) {
                    case 'R': ($this->onReady)(json_decode($d, true) ?: []); break;
                    case 'D': ($this->onData)($d); break;
                    case 'E': $this->closed = true; ($this->onError)($d); $this->close(); return;
                    case 'C': $this->fail(); return;
                }
            }
        } catch (\Throwable $e) {
            $this->fail();
        }
    }

    private function fail(): void
    {
        if ($this->closed) return;
        $this->closed = true;
        try { ($this->onClosed)(); } catch (\Throwable $e) {}
        $this->close();
    }

    /** Đóng socket (con nhận EOF và tự thoát), rồi thu hồi không chặn bằng waitpid WNOHANG; quá 3 s thì SIGKILL. */
    public function close(): void
    {
        $this->closed = true;
        $ev = Worker::$globalEvent;
        if ($this->sock) {
            try { $ev?->offReadable($this->sock); } catch (\Throwable $e) {}
            if ($this->watchWrite) { try { $ev?->offWritable($this->sock); } catch (\Throwable $e) {} $this->watchWrite = false; }
            @fclose($this->sock);
            $this->sock = null;
        }
        $pid = $this->pid;
        $this->pid = 0;
        if ($pid <= 0) return;
        $deadline = microtime(true) + 3;
        $killed = false;
        $tid = 0;
        $tid = Timer::add(0.2, function () use ($pid, $deadline, &$tid, &$killed) {
            $r = pcntl_waitpid($pid, $st, WNOHANG);
            if ($r === $pid || $r === -1) { Timer::del($tid); return; }
            if (!$killed && microtime(true) > $deadline) { $killed = true; @posix_kill($pid, SIGKILL); }
        });
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    // ───────────────────────── Phía tiến trình con ─────────────────────────

    /** @param resource $io */
    private static function childWrite($io, string $type, string $payload): bool
    {
        $buf = self::frame($type, $payload);
        while ($buf !== '') {
            $n = @fwrite($io, $buf);
            if ($n === false || $n === 0) {
                if (!is_resource($io) || feof($io)) return false;
                usleep(2000);
                continue;
            }
            $buf = (string)substr($buf, $n);
        }
        return true;
    }

    /** Điểm vào tiến trình con: đăng nhập, rồi chuyển tiếp hai chiều cho tới khi một phía đóng.
     *  @param resource $io */
    private static function childMain($io, array $creds, int $cols, int $rows): void
    {
        stream_set_blocking($io, true);
        $inbuf = '';
        try {
            $ssh = SshBridge::connectAndLogin($creds, 10);
            $ssh->openInteractiveShell($cols, $rows);
        } catch (\RuntimeException $e) {
            self::childWrite($io, 'E', $e->getMessage());
            return;
        } catch (\Throwable $e) {
            $port = max(1, min(65535, (int)($creds['port'] ?? 22))) ?: 22;
            self::childWrite($io, 'E', 'Không kết nối được tới ' . ($creds['host'] ?? '') . ':' . $port . ' — ' . $e->getMessage()
                . '. Kiểm tra: máy đích còn sống, cổng SSH (' . $port . ') đúng, và tường lửa cho phép IP máy chủ panel kết nối vào.');
            return;
        }
        if (!self::childWrite($io, 'R', json_encode(['cols' => $cols, 'rows' => $rows]))) { try { $ssh->disconnect(); } catch (\Throwable $e) {} return; }

        stream_set_blocking($io, false);
        $lastKa = time();
        try {
            while (true) {
                if ($ssh->hasPendingBytes()) {
                    $res = $ssh->drainOutput(false, 64);
                    if ($res['data'] !== '' && !self::childWrite($io, 'D', $res['data'])) break;
                    if ($res['closed']) { self::childWrite($io, 'C', ''); break; }
                }
                // Luôn xét socket ws-server mỗi vòng (kể cả khi output đang tuôn liên tục) để Ctrl-C vẫn tới được shell
                $r = [$io];
                if (is_resource($ssh->fsock)) $r[] = $ssh->fsock;
                $w = $e = null;
                $n = @stream_select($r, $w, $e, $ssh->hasPendingBytes() ? 0 : 1);
                if ($n === false) { usleep(10000); continue; }
                if (in_array($io, $r, true)) {
                    $c = fread($io, 65536);
                    if ($c === false || ($c === '' && feof($io))) break;   // ws-server đóng phiên
                    $inbuf .= $c;
                    foreach (self::parseFrames($inbuf) as [$t, $d]) {
                        if ($t === 'D') {
                            if (!$ssh->writeShell($d, 15.0)) { self::childWrite($io, 'C', ''); break 2; }
                        } elseif ($t === 'Z') {
                            $j = json_decode($d, true) ?: [];
                            try { $ssh->resizeShell((int)($j['cols'] ?? 80), (int)($j['rows'] ?? 24)); } catch (\Throwable $e2) {}
                        } elseif ($t === 'Q') {
                            break 2;
                        }
                    }
                }
                if (time() - $lastKa >= self::KEEPALIVE_SEC) {
                    $lastKa = time();
                    if (!$ssh->sendKeepAliveIgnore()) { self::childWrite($io, 'C', ''); break; }
                }
            }
        } catch (\Throwable $e) {
            self::childWrite($io, 'C', '');
        }
        try { $ssh->disconnect(); } catch (\Throwable $e) {}
    }
}
