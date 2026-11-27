<?php

declare(strict_types=1);

namespace App\Interfaces;

/**
 * Giao diện cho các kênh gửi thông báo ra bên ngoài (Email, Telegram, Discord, Slack...).
 */
interface NotifierInterface
{
    /**
     * Mã định danh kênh thông báo (ví dụ: email, telegram, discord, slack).
     */
    public function channel(): string;

    /**
     * Kiểm tra kênh thông báo đã có đủ thông tin xác thực / máy chủ để gửi hay chưa.
     */
    public function isConfigured(): bool;

    /**
     * Gửi một thông báo tới đích nhận được chỉ định.
     *
     * @param string               $target  Địa chỉ người nhận (email, chat_id, webhook URL...)
     * @param string               $title   Tiêu đề thông báo
     * @param string               $body    Nội dung chi tiết thông báo
     * @param array<string, mixed> $options Tuỳ chọn bổ sung theo từng kênh (HTML, nút bấm, mức ưu tiên...)
     */
    public function send(string $target, string $title, string $body, array $options = []): bool;
}
