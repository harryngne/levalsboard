<?php

declare(strict_types=1);

namespace Plugin\Telegram;

use App\Jobs\SendTelegramJob;
use App\Services\Plugin\AbstractPlugin;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Plugin tích hợp sẵn: Cảnh báo quản trị viên qua Telegram & Webhook phụ cho các sự kiện quan trọng.
 * Lắng nghe: user.register.after, order.paid.after, ticket.create.after, ticket.reply.user.after.
 */
class Plugin extends AbstractPlugin
{
    /**
     * Đăng ký các listener lắng nghe sự kiện hệ thống khi plugin đang bật.
     */
    public function boot(): void
    {
        if ((bool)$this->getConfig('notify_register', true)) {
            $this->listen('user.register.after', [$this, 'onUserRegister']);
        }

        if ((bool)$this->getConfig('notify_order', true)) {
            $this->listen('order.paid.after', [$this, 'onOrderPaid']);
        }

        if ((bool)$this->getConfig('notify_ticket', true)) {
            $this->listen('ticket.create.after', fn(mixed $ticket, mixed $user = null) => $this->onTicketEvent('Ticket mới', $ticket, $user));
            $this->listen('ticket.reply.user.after', fn(mixed $ticket, mixed $user = null) => $this->onTicketEvent('Khách phản hồi ticket', $ticket, $user));
        }
    }

    /**
     * Xử lý sự kiện khách hàng mới đăng ký tài khoản.
     */
    public function onUserRegister(mixed $user, array $context = []): void
    {
        $email = (string)(data_get($user, 'email') ?? data_get($context, 'email', 'N/A'));
        $ip = (string)(data_get($user, 'reg_ip') ?? data_get($context, 'ip') ?? (function_exists('clientIp') ? clientIp() : 'N/A'));
        $invite = (string)(data_get($context, 'invite_code') ?? data_get($user, 'invited_by') ?? '—');

        $tpl = (string)$this->getConfig('tpl_register', "🆕 [Đăng ký mới] {site}\n👤 Email: {email}\n🌐 IP: {ip}");
        $text = $this->renderTemplate($tpl, [
            '{email}' => $email,
            '{ip}' => $ip,
            '{invite}' => $invite !== '' ? $invite : '—',
        ]);

        $this->dispatchAlert('user.register.after', $text, [
            'email' => $email,
            'ip' => $ip,
            'invite' => $invite,
        ]);
    }

    /**
     * Xử lý sự kiện đơn hàng / lệnh nạp tiền được thanh toán thành công.
     */
    public function onOrderPaid(mixed $order, mixed $user = null): void
    {
        $email = (string)(data_get($user, 'email') ?? data_get($order, 'email') ?? '');
        if ($email === '') {
            $accId = (int)(data_get($order, 'account_id') ?? data_get($order, 'user_id') ?? 0);
            if ($accId > 0 && function_exists('ptAcc')) {
                $acc = ptAcc($accId);
                $email = (string)($acc['email'] ?? "#{$accId}");
            }
        }

        $tradeNo = (string)(data_get($order, 'trade_no') ?? data_get($order, 'code') ?? data_get($order, 'id', 'N/A'));
        $rawAmount = (int)(data_get($order, 'paid') ?? data_get($order, 'total_amount') ?? data_get($order, 'amount') ?? 0);
        $amountStr = function_exists('ptMoney') ? ptMoney($rawAmount) : number_format($rawAmount);
        $planName = (string)(data_get($order, 'plan_name') ?? data_get($order, 'period') ?? 'Nạp ví');
        $method = (string)(data_get($order, 'method') ?? data_get($order, 'payment_method') ?? 'wallet');

        $tpl = (string)$this->getConfig('tpl_order', "💰 [Thanh toán thành công] {site}\n👤 Khách: {email}\n🧾 Mã đơn: #{trade_no}\n💳 Số tiền: {amount}");
        $text = $this->renderTemplate($tpl, [
            '{email}' => $email !== '' ? $email : 'N/A',
            '{trade_no}' => $tradeNo,
            '{amount}' => $amountStr,
            '{plan}' => $planName,
            '{method}' => $method,
        ]);

        $this->dispatchAlert('order.paid.after', $text, [
            'email' => $email,
            'trade_no' => $tradeNo,
            'amount' => $rawAmount,
            'amount_formatted' => $amountStr,
            'plan' => $planName,
            'method' => $method,
        ]);
    }

    /**
     * Xử lý sự kiện tạo ticket mới hoặc khách hàng gửi tin nhắn phản hồi.
     */
    public function onTicketEvent(string $eventLabel, mixed $ticket, mixed $user = null): void
    {
        $id = (string)(data_get($ticket, 'id', '0'));
        $subject = (string)(data_get($ticket, 'subject', 'Hỗ trợ kỹ thuật'));
        $content = mb_substr(trim((string)(data_get($ticket, 'message') ?? data_get($ticket, 'body') ?? data_get($ticket, 'content') ?? '')), 0, 300);
        $email = (string)(data_get($user, 'email') ?? data_get($ticket, 'email') ?? '');

        if ($email === '') {
            $accId = (int)(data_get($ticket, 'account_id') ?? data_get($ticket, 'user_id') ?? 0);
            if ($accId > 0 && function_exists('ptAcc')) {
                $acc = ptAcc($accId);
                $email = (string)($acc['email'] ?? "#{$accId}");
            }
        }

        $tpl = (string)$this->getConfig('tpl_ticket', "🎫 [{event}] #{id}\n👤 Khách: {email}\n📌 Chủ đề: {subject}\n💬 Nội dung: {content}");
        $text = $this->renderTemplate($tpl, [
            '{event}' => $eventLabel,
            '{id}' => $id,
            '{email}' => $email !== '' ? $email : 'N/A',
            '{subject}' => $subject,
            '{content}' => $content !== '' ? $content : '—',
        ]);

        $this->dispatchAlert('ticket', $text, [
            'event' => $eventLabel,
            'ticket_id' => $id,
            'email' => $email,
            'subject' => $subject,
            'content' => $content,
        ]);
    }

    /**
     * Điền các biến ngữ cảnh vào chuỗi mẫu thông báo.
     *
     * @param array<string, string> $vars
     */
    protected function renderTemplate(string $template, array $vars): string
    {
        $site = function_exists('ptTitle') ? ptTitle() : (string)config('app.name', 'Levals VPN');
        $defaults = [
            '{site}' => $site,
            '{time}' => gmdate('Y-m-d H:i:s') . ' UTC',
        ];
        return strtr($template, $vars + $defaults);
    }

    /**
     * Gửi tin nhắn tới toàn bộ Chat ID Telegram đã cấu hình và đẩy sang Webhook phụ (nếu có).
     *
     * @param array<string, mixed> $payload
     */
    protected function dispatchAlert(string $event, string $text, array $payload = []): void
    {
        try {
            $customToken = trim((string)$this->getConfig('bot_token', ''));
            $systemToken = function_exists('ptCfg') ? trim((string)ptCfg('pt_tg_token')) : '';
            $token = $customToken !== '' ? $customToken : $systemToken;

            $rawChats = trim((string)$this->getConfig('chat_id', ''));
            if ($rawChats === '' && function_exists('ptCfg')) {
                $rawChats = trim((string)ptCfg('pt_tg_admin'));
            }

            $chatIds = array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', $rawChats) ?: [])));
            $threadId = (int)$this->getConfig('thread_id', 0);

            if ($token !== '' && !empty($chatIds)) {
                foreach ($chatIds as $chatId) {
                    $body = [
                        'chat_id' => $chatId,
                        'text' => $text,
                        'disable_web_page_preview' => true,
                    ];
                    if ($threadId > 0) {
                        $body['message_thread_id'] = $threadId;
                    }

                    // Nếu dùng chung token hệ thống thì đẩy vào hàng đợi SendTelegramJob sẵn có
                    if ($customToken === '' && function_exists('vpnDispatch') && class_exists(SendTelegramJob::class)) {
                        vpnDispatch(
                            new SendTelegramJob('sendMessage', $body),
                            static fn() => function_exists('ptTgApi') ? ptTgApi('sendMessage', $body) : null
                        );
                    } else {
                        Http::timeout(8)->asJson()->post("https://api.telegram.org/bot{$token}/sendMessage", $body);
                    }
                }
            }

            // Đẩy đồng thời sang Webhook JSON phụ nếu quản trị viên khai báo
            $webhook = trim((string)$this->getConfig('extra_webhook', ''));
            if ($webhook !== '' && str_starts_with($webhook, 'https://')) {
                Http::timeout(6)->asJson()->post($webhook, [
                    'event' => $event,
                    'message' => $text,
                    'data' => $payload,
                    'timestamp' => gmdate('c'),
                ]);
            }
        } catch (Throwable $e) {
            Log::warning('[Plugin\Telegram] Không gửi được cảnh báo: ' . $e->getMessage());
        }
    }
}
