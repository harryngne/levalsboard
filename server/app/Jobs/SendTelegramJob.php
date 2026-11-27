<?php
namespace App\Jobs;

/** Gửi tin Telegram (như SendTelegramJob của Xboard) — hàng đợi send_telegram */
class SendTelegramJob extends VpnJob
{
    public int $timeout = 30;

    public function __construct(public string $method, public array $body)
    {
        $this->onQueue('send_telegram');
    }

    public function handle(): void
    {
        $this->fresh();
        $r = ptTgApi($this->method, $this->body);
        // 429 của Telegram → thả lại hàng đợi sau số giây Telegram yêu cầu
        if (is_array($r) && empty($r['ok']) && (int)($r['error_code'] ?? 0) === 429) $this->release((int)($r['parameters']['retry_after'] ?? 5));
    }
}
