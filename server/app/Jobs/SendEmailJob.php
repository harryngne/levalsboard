<?php
namespace App\Jobs;

/** Gửi email (như SendEmailJob của Xboard) — queue send_email (email hàng loạt: send_email_mass), thử lại 3 lần nếu SMTP lỗi */
class SendEmailJob extends VpnJob
{
    public int $timeout = 60;

    public function __construct(public string $to, public string $subject, public string $text, public array $opt = [], string $queue = 'send_email', public int $qid = 0)
    {
        $this->onQueue($queue);
    }

    public function handle(): void
    {
        $this->fresh();
        if ($this->qid) { ptMailQueueSend($this->qid); return; }   // 2.6.0: thư trong hàng đợi tích hợp (lỗi thì vpnTick thử lại)
        ptMailSend($this->to, $this->subject, $this->text, $this->opt);
    }
}
