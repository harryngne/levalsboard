<?php

declare(strict_types=1);

namespace Plugin\SubCustomizer;

use App\Services\Plugin\AbstractPlugin;

/**
 * Plugin tích hợp sẵn: Tuỳ biến danh sách node trong link đăng ký (`subscription.nodes`)
 * và bổ sung thông tin hiển thị công khai trên cổng khách (`portal.public_config`).
 */
class Plugin extends AbstractPlugin
{
    /**
     * Đăng ký các bộ lọc can thiệp danh sách node đăng ký và cấu hình công khai.
     */
    public function boot(): void
    {
        $this->filter('subscription.nodes', [$this, 'customizeSubscriptionNodes'], 20);
        $this->filter('portal.public_config', [$this, 'customizePortalConfig'], 20);
    }

    /**
     * Lọc node theo từ khoá / hệ số cước và chèn các dòng thông tin tuỳ chỉnh vào đầu danh sách đăng ký.
     *
     * @param array<int, array<string, mixed>> $servers
     * @param array<string, mixed> $user
     * @return array<int, array<string, mixed>>
     */
    public function customizeSubscriptionNodes(array $servers, array $user = []): array
    {
        // 1. Lọc bỏ các node không mong muốn theo từ khoá hoặc hệ số lưu lượng
        $rawExclude = trim((string)$this->getConfig('exclude_keywords', ''));
        $keywords = array_values(array_filter(array_map('trim', explode(',', $rawExclude))));
        $maxRate = (float)$this->getConfig('max_rate', 0);

        if (!empty($keywords) || $maxRate > 0) {
            $servers = array_values(array_filter($servers, static function (array $node) use ($keywords, $maxRate): bool {
                // Luôn giữ lại các node thông tin hệ thống
                if (!empty($node['__info'])) {
                    return true;
                }
                if ($maxRate > 0 && isset($node['rate']) && (float)$node['rate'] > $maxRate) {
                    return false;
                }
                if (!empty($keywords)) {
                    $name = (string)($node['name'] ?? '');
                    foreach ($keywords as $kw) {
                        if ($kw !== '' && mb_stripos($name, $kw) !== false) {
                            return false;
                        }
                    }
                }
                return true;
            }));
        }

        // 2. Chèn thêm các dòng thông tin tuỳ chỉnh lên đầu danh sách
        if ((bool)$this->getConfig('prepend_info_nodes', true)) {
            $rawLines = (string)$this->getConfig('custom_lines', '');
            $lines = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $rawLines) ?: [])));

            if (!empty($lines)) {
                $vars = $this->buildUserPlaceholders($user);
                $fakeNodes = [];
                foreach (array_slice($lines, 0, 10) as $line) {
                    $rendered = trim(strtr($line, $vars));
                    if ($rendered === '') {
                        continue;
                    }
                    $fakeNodes[] = [
                        'id' => 0,
                        'type' => 'shadowsocks',
                        'name' => $rendered,
                        'host' => '127.0.0.1',
                        'port' => 1,
                        'password' => 'none',
                        'protocol_settings' => ['cipher' => 'aes-128-gcm'],
                        'tags' => [],
                        'rate' => 1,
                        '__info' => true,
                    ];
                }
                if (!empty($fakeNodes)) {
                    $servers = array_merge($fakeNodes, $servers);
                }
            }
        }

        return $servers;
    }

    /**
     * Đính kèm thông báo ghim của plugin vào cấu hình công khai của cổng khách.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public function customizePortalConfig(array $config): array
    {
        $banner = trim((string)$this->getConfig('portal_banner', ''));
        if ($banner !== '') {
            $config['sub_notice'] = $banner;
        }
        return $config;
    }

    /**
     * Tính toán bảng biến thế chỗ từ dữ liệu người dùng proxy.
     *
     * @param array<string, mixed> $user
     * @return array<string, string>
     */
    protected function buildUserPlaceholders(array $user): array
    {
        $site = function_exists('pxSiteName')
            ? pxSiteName()
            : (string)(parse_url((string)config('app.url', ''), PHP_URL_HOST) ?: 'localhost');

        $total = max(0, (int)($user['transfer_enable'] ?? 0));
        $used = max(0, (int)($user['u'] ?? 0) + (int)($user['d'] ?? 0));
        $remain = max(0, $total - $used);

        $expRaw = $user['expired_at'] ?? null;
        if (is_numeric($expRaw) && (int)$expRaw > 0) {
            $expireStr = gmdate('d/m/Y', (int)$expRaw);
        } elseif (is_string($expRaw) && $expRaw !== '') {
            $ts = strtotime($expRaw . ' UTC');
            $expireStr = $ts ? gmdate('d/m/Y', $ts) : 'Vĩnh viễn';
        } else {
            $expireStr = 'Vĩnh viễn';
        }

        return [
            '{site}' => $site,
            '{email}' => (string)($user['email'] ?? $user['name'] ?? ''),
            '{expire}' => $expireStr,
            '{remaining_gb}' => $total > 0 ? number_format($remain / 1073741824, 2, '.', '') : '∞',
            '{total_gb}' => $total > 0 ? number_format($total / 1073741824, 2, '.', '') : '∞',
        ];
    }
}
