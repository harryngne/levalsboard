<?php
/*
 * Bản 11.12 · Cổng khách hàng (portal) cho dịch vụ proxy — giống phần người dùng của Xboard.
 *  - Tài khoản khách riêng (email), mỗi khách gắn với 1 dòng px_users (tạo khi mua gói đầu tiên).
 *  - Đăng ký (email đúng định dạng / danh sách tên miền, OTP email tuỳ chọn, Turnstile / reCAPTCHA, mã mời bắt buộc tuỳ chọn),
 *    đăng nhập mật khẩu / Google / Telegram, quên mật khẩu, thiết bị đăng nhập.
 *  - Ví (số dư) → mua / gia hạn / đổi gói / mua lại lưu lượng; nạp tiền: VietQR (SePay / Casso tự xác nhận), admin duyệt tay,
 *    crypto (NOWPayments), thẻ (Stripe Checkout). Tiền luôn ở đơn vị nhỏ nhất (VND = đồng, USD = cent).
 *  - Hoa hồng giới thiệu, rút / chuyển sang ví; ticket; thông báo; tài liệu; ứng dụng do admin gán (nhập nhanh);
 *    nhắc hết hạn / lưu lượng, tự gia hạn, bot Telegram.
 * Mọi webhook kiểm tra chữ ký / khoá bí mật; cộng tiền chỉ một lần (UPDATE … WHERE status='pending' + bảng pt_paylog duy nhất).
 */
declare(strict_types=1);

const PT_PERIODS = ['month' => 1, 'quarter' => 3, 'half_year' => 6, 'year' => 12, 'two_year' => 24, 'three_year' => 36, 'onetime' => 0];
const PT_DEC = ['VND' => 0, 'JPY' => 0, 'KRW' => 0, 'IDR' => 0, 'USD' => 2, 'EUR' => 2, 'GBP' => 2, 'CNY' => 2, 'THB' => 2, 'SGD' => 2];
const PT_SECRETS = ['pt_captcha_secret', 'pt_tg_token', 'pt_smtp_pass', 'pt_mail_key', 'pt_mail_secret', 'pt_jp_key', 'pt_jp_privkey', 'pt_ai_key', 'pt_ai_secret', 'pt_discord_webhook', 'pt_slack_webhook', 'pt_discord_bot', 'pt_slack_bot', 'pt_oa_discord_secret', 'pt_sepay_key', 'pt_casso_token', 'pt_pay2s_token', 'pt_np_key', 'pt_np_ipn', 'pt_stripe_sk', 'pt_stripe_whsec', 'pt_epay_key', 'pt_cb_key', 'pt_cb_secret', 'pt_pp_secret', 'pt_btcpay_key', 'pt_btcpay_whsec', 'pt_cp_ipn', 'pt_payos_key', 'pt_payos_checksum', 'pt_zalopay_key1', 'pt_zalopay_key2', 'pt_momo_accesskey', 'pt_momo_secretkey', 'pt_nl_pass', 'pt_oa_facebook_secret', 'pt_oa_twitter_secret', 'pt_oa_linkedin_secret', 'pt_oa_github_secret', 'pt_oa_gitlab_secret', 'pt_oa_bitbucket_secret', 'pt_oa_slack_secret'];
const PT_SETTINGS = [
    'pt_on' => '1', 'pt_path' => 'portal', 'pt_host' => '', 'pt_title' => '', 'pt_currency' => 'VND', 'pt_tos' => '',
    'pt_reg_open' => '1', 'pt_email_verify' => '0', 'pt_email_whitelist' => '', 'pt_invite_force' => '0', 'pt_invite_max' => '5',
    'pt_captcha' => '', 'pt_captcha_site' => '', 'pt_captcha_secret' => '', 'pt_captcha_login' => '1',
    'pt_google_id' => '', 'pt_login_google' => '1', 'pt_login_tg' => '1', 'pt_login_apple' => '1', 'pt_apple_id' => '', 'pt_tg_token' => '', 'pt_tg_bot' => '', 'pt_tg_secret' => '',
    'pt_smtp_host' => '', 'pt_smtp_port' => '587', 'pt_smtp_enc' => 'tls', 'pt_smtp_user' => '', 'pt_smtp_pass' => '', 'pt_smtp_from' => '', 'pt_smtp_name' => '',
    'pt_discord_webhook' => '', 'pt_slack_webhook' => '', 'pt_discord_bot' => '', 'pt_slack_bot' => '', 'pt_oa_discord_on' => '0', 'pt_oa_discord_id' => '', 'pt_oa_discord_secret' => '',   // 2.6.0 (portal_im.php)
    'pt_pay_jangopay' => '0', 'pt_jp_key' => '', 'pt_jp_privkey' => '', 'pt_jp_pubkey' => '', 'pt_jp_assets' => 'USDT:tron', 'pt_jp_fee_user' => '0',   // 2.7.0 (portal_jangopay.php)
    'pt_ai_provider' => '', 'pt_ai_key' => '', 'pt_ai_secret' => '', 'pt_ai_model' => '', 'pt_ai_base' => '', 'pt_ai_prompt' => '',   // 2.6.0 (portal_ai.php)
    'pt_mail_driver' => 'smtp', 'pt_mail_key' => '', 'pt_mail_secret' => '', 'pt_mail_domain' => '', 'pt_mail_region' => '',   // 2.6.0
    'pt_topup_min' => '10000', 'pt_pay_vietqr' => '0', 'pt_bank' => '', 'pt_bank_acc' => '', 'pt_bank_name' => '', 'pt_sepay_key' => '', 'pt_casso_token' => '', 'pt_pay2s_token' => '',
    'pt_pay_manual' => '1', 'pt_manual_note' => '', 'pt_pay_crypto' => '0', 'pt_np_key' => '', 'pt_np_ipn' => '', 'pt_usd_rate' => '25000',
    'pt_pay_stripe' => '0', 'pt_pay_wallet' => '0', 'pt_stripe_sk' => '', 'pt_stripe_whsec' => '',
    'pt_comm_on' => '1', 'pt_comm_rate' => '10', 'pt_comm_first' => '0', 'pt_comm_manual' => '0', 'pt_withdraw_min' => '50000', 'pt_withdraw_on' => '1', 'pt_withdraw_methods' => 'Ngân hàng, MoMo',
    // 2.8.0: rút ví về ngân hàng (chỉ phần nạp qua ngân hàng) + chuyển tiền giữa tài khoản
    'pt_wwd_on' => '0', 'pt_wwd_min' => '50000', 'pt_wwd_fee' => '0', 'pt_xfer_on' => '0', 'pt_xfer_min' => '10000', 'pt_xfer_max' => '5000000', 'pt_xfer_fee' => '0',
    'pt_remind_days' => '3,1', 'pt_traffic_pcts' => '80,95',
    // 11.13
    'pt_auth_bg' => 'aurora', 'pt_auth_tagline' => '', 'pt_auth_features' => '', 'pt_accent' => '',
    'pt_reset_default' => 'purchase', 'pt_reg_ip_limit' => '3', 'pt_gmail_canon' => '1', 'pt_block_disposable' => '1', 'pt_block_domains' => '', 'pt_magic_on' => '1', 'pt_tg_admins' => '',
    'pt_comm_delay' => '0', 'pt_comm_tiers' => '',
    'pt_tpl_otp_s' => '', 'pt_tpl_otp_b' => '', 'pt_tpl_magic_s' => '', 'pt_tpl_magic_b' => '', 'pt_tpl_notify_s' => '', 'pt_tpl_notify_b' => '',
    'pt_pay_epay' => '0', 'pt_epay_url' => '', 'pt_epay_pid' => '', 'pt_epay_key' => '', 'pt_epay_types' => 'alipay,wxpay', 'pt_epay_rate' => '3500',
    'pt_pay_coinbase' => '0', 'pt_cb_key' => '', 'pt_cb_secret' => '', 'pt_pay_paypal' => '0', 'pt_pp_id' => '', 'pt_pp_secret' => '', 'pt_pp_mode' => 'live',
    // 11.17: thương hiệu & SEO (ảnh: upload:<file> | url:https://… | trống)
    'pt_logo' => '', 'pt_favicon' => '', 'pt_og_image' => '', 'pt_seo_title' => '', 'pt_seo_desc' => '', 'pt_seo_keywords' => '', 'pt_seo_index' => '1', 'pt_view_guard' => '1',
    // 11.21: bot Telegram theo Xboard (chữ trống = dùng mặc định PT_TG_DEF)
    'pt_tg_notify_ticket' => '1', 'pt_tg_notify_pay' => '1', 'pt_tg_group' => '', 'pt_tg_auto_reply' => '1',
    'pt_pay_btcpay' => '0', 'pt_btcpay_url' => '', 'pt_btcpay_store' => '', 'pt_btcpay_key' => '', 'pt_btcpay_whsec' => '',
    'pt_pay_coinpay' => '0', 'pt_cp_merchant' => '', 'pt_cp_ipn' => '',
    'pt_pay_payos' => '0', 'pt_payos_client' => '', 'pt_payos_key' => '', 'pt_payos_checksum' => '',   // 11.34: payOS (Casso)
    'pt_pay_zalopay' => '0', 'pt_zalopay_appid' => '', 'pt_zalopay_key1' => '', 'pt_zalopay_key2' => '', 'pt_zalopay_env' => 'prod',   // ZaloPay (VND): tạo đơn → order_url, callback HMAC key2
    'pt_pay_momo' => '0', 'pt_momo_partner' => '', 'pt_momo_accesskey' => '', 'pt_momo_secretkey' => '', 'pt_momo_env' => 'prod',   // MoMo (VND): captureWallet → payUrl, IPN HMAC secretKey
    'pt_pay_nganluong' => '0', 'pt_nl_merchant' => '', 'pt_nl_pass' => '', 'pt_nl_email' => '', 'pt_nl_env' => 'prod',   // Ngân Lượng (VND): SetExpressCheckout v3.1 → checkout_url, xác minh GetTransactionDetail
    'pt_ticket_autoclose' => '24',
    // 11.35: đơn chưa thanh toán tự huỷ sau N phút như Xboard (check:order mỗi phút, 120 phút; 0 = tắt) · đơn khách đã báo "đã thanh toán" chờ thêm N giờ
    'pt_order_timeout' => '120', 'pt_order_report_wait' => '48',
    // 2.0.5: pháp lý (trống = mẫu mặc định) · dòng bản quyền · IP thoát của VPN (dòng "IP của bạn" trên landing)
    'pt_legal_terms' => '', 'pt_legal_privacy' => '', 'pt_legal_cookies' => '', 'pt_legal_email' => '', 'pt_copyright' => 'Levals VPN', 'pt_exit_ips' => '', 'pt_ip_bar' => '1',
    'pt_status_on' => '1', 'pt_checkin_remind' => '1', 'pt_passkey_rp' => '',
    'pt_inv_company' => '', 'pt_inv_address' => '', 'pt_inv_tax_id' => '', 'pt_inv_email' => '', 'pt_inv_tax' => '0', 'pt_inv_note' => '',   // 2.52: hoá đơn
    'pt_ref_on' => '0', 'pt_ref_days' => '7', 'pt_ref_gb' => '0', 'pt_tg_renew' => '1', 'pt_ai_ticket_auto' => '1',   // 2.51
    'pt_status_unlock' => '1', 'pt_trial_on' => '0', 'pt_trial_plan' => '', 'pt_trial_hours' => '24', 'pt_trial_gb' => '2', 'pt_trial_ip_max' => '1',   // 2.50
    'pt_levels_on' => '1', 'pt_tiers' => '', 'pt_checkin_on' => '1', 'pt_checkin_mb' => '100,150,200,250,300,400,1024', 'pt_checkin_coins' => '', 'pt_coin_value' => '',
    'pt_coin_earn' => '0', 'pt_coin_gb' => '0', 'pt_coin_day' => '0',   // 2.60: tích xu khi thanh toán, đổi xu lấy GB / ngày
    'pt_agent_on' => '0', 'pt_agent_disc' => '20', 'pt_agent_max' => '500',   // 2.60: đại lý
    'pt_tgapp_on' => '0', 'pt_tgapp_label' => 'Mở cổng',   // 2.61: Telegram Mini App
    'pt_hook_allow' => '',
    // 2.5.0: đăng nhập OAuth (portal_oauth.php) — bật/tắt, Client ID, Client Secret từng nhà cung cấp; GitLab tự host: đổi pt_oa_gitlab_url
    'pt_oa_facebook_on' => '0', 'pt_oa_facebook_id' => '', 'pt_oa_facebook_secret' => '', 'pt_oa_twitter_on' => '0', 'pt_oa_twitter_id' => '', 'pt_oa_twitter_secret' => '', 'pt_oa_linkedin_on' => '0', 'pt_oa_linkedin_id' => '', 'pt_oa_linkedin_secret' => '', 'pt_oa_github_on' => '0', 'pt_oa_github_id' => '', 'pt_oa_github_secret' => '', 'pt_oa_gitlab_on' => '0', 'pt_oa_gitlab_id' => '', 'pt_oa_gitlab_secret' => '', 'pt_oa_bitbucket_on' => '0', 'pt_oa_bitbucket_id' => '', 'pt_oa_bitbucket_secret' => '', 'pt_oa_slack_on' => '0', 'pt_oa_slack_id' => '', 'pt_oa_slack_secret' => '', 'pt_oa_gitlab_url' => 'https://gitlab.com',
    // 11.39: trang giới thiệu (landing) ở tên miền riêng hoặc trên cùng tên miền + cấu hình giao diện chi tiết (JSON) & trạng thái gói theme
    'pt_landing_hosts' => '', 'pt_landing_on' => '0', 'pt_landing_title' => '', 'pt_landing_sub' => '', 'pt_landing_faq' => '', 'pt_landing_plans' => '1', 'pt_landing_cfg' => '', 'pt_portal_ui' => '', 'pt_active_theme' => 'levals_default', 'pt_active_landing_theme' => 'levals_default', 'pt_standalone_theme' => '',
    // 11.29: cửa hàng (bán thêm hàng ngoài VPN), STK nhận chuyển khoản duyệt tay, tỷ giá tự động
    'pt_shop_on' => '0', 'pt_shop_title' => '', 'pt_shop_sub' => '', 'pt_shop_banner' => '', 'pt_shop_vpn' => '1', 'pt_shop_comm' => '1',
    'pt_manual_bank' => '', 'pt_manual_acc' => '', 'pt_manual_name' => '', 'pt_manual_qr' => '', 'pt_rate_auto' => '1',
    'pt_fx_display' => '1', 'pt_fx_currencies' => 'VND,USD,CNY', 'pt_cny_rate' => '3500',
    'pt_fees' => '',   // 11.28: phí từng cổng {"vietqr":{"fixed":0,"pct":0}, …} (fixed theo đơn vị nhỏ nhất của tiền)
    'pt_docs_unpaid' => '0',   // 0 = khách chưa mua gói không xem được hướng dẫn; 1 = cho phép xem tự do
    'pt_top_alert_on' => '0', 'pt_top_alert_text' => '', 'pt_top_alert_style' => 'info', 'pt_top_alert_url' => '',   // thanh thông báo quan trọng có dấu X trên đỉnh web
    'pt_tg_start_title' => '', 'pt_tg_start_desc' => '', 'pt_tg_start_bind' => '', 'pt_tg_start_bound' => '', 'pt_tg_start_cmds' => '', 'pt_tg_start_footer' => '', 'pt_tg_help' => '',
];

/* ======================= Cấu hình & tiện ích ======================= */
function ptCfg(string $k): string {
    return (string)setting($k, PT_SETTINGS[$k] ?? '');
}
function ptOn(): bool { return ptCfg('pt_on') === '1'; }
function ptPath(): string { $p = strtolower(trim(ptCfg('pt_path'), '/ ')); return preg_match('/^[a-z0-9][a-z0-9._-]{1,39}$/D', $p) ? $p : 'portal'; }
function ptHost(): string { return strtolower(trim(ptCfg('pt_host'))); }
function ptTitle(): string { return ptCfg('pt_title') ?: pxSubName(); }
function ptCur(): string { $c = strtoupper(ptCfg('pt_currency')); return isset(PT_DEC[$c]) ? $c : 'VND'; }
function ptMoney(int $v): string { $d = PT_DEC[ptCur()]; return number_format($v / (10 ** $d), $d, ',', '.') . ' ' . ptCur(); }
/** Danh sách đơn vị tiền cho phép hiển thị trên cổng khách / trang giới thiệu (luôn chứa tiền gốc hệ thống ptCur) */
function ptDisplayCurrencies(): array {
    $base = ptCur();
    $list = [$base];
    foreach (preg_split('/[\s,;]+/', strtoupper(ptCfg('pt_fx_currencies'))) as $c) {
        if ($c !== '' && isset(PT_DEC[$c]) && !in_array($c, $list, true)) $list[] = $c;
    }
    return $list;
}
/** Nhận diện mã quốc gia 2 ký tự của khách (qua Cloudflare hoặc proxy ngược nội bộ nginx/aaPanel) */
function ptVisitorCountry(): ?string {
    $pl = clientPlace();
    if (!empty($pl['country'])) return $pl['country'];
    global $CFG;
    $rem = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    if (isLoopback($rem) || !empty($CFG['trust_proxy'])) {
        foreach (['HTTP_CF_IPCOUNTRY', 'HTTP_X_COUNTRY_CODE', 'GEOIP_COUNTRY_CODE'] as $hk) {
            $c = strtoupper(trim((string)($_SERVER[$hk] ?? '')));
            if (preg_match('/^[A-Z]{2}$/D', $c) && !in_array($c, ['XX', 'T1'], true)) return $c;
        }
    }
    return null;
}
/** Gợi ý tiền tệ hiển thị tự động cho khách theo quốc gia (US → USD, CN → CNY, VN → VND…) hoặc ngôn ngữ trình duyệt */
function ptSuggestCurrency(?string $country = null, ?string $lang = null): string {
    $base = ptCur();
    if (ptCfg('pt_fx_display') !== '1') return $base;
    $allowed = ptDisplayCurrencies();
    if (count($allowed) <= 1) return $base;
    $country ??= ptVisitorCountry();
    if ($country !== null) {
        $euro = ['DE', 'FR', 'IT', 'ES', 'NL', 'BE', 'AT', 'PT', 'IE', 'FI', 'GR', 'LU'];
        $direct = match (true) {
            $country === 'VN' => 'VND',
            $country === 'CN' => 'CNY',
            $country === 'US' => 'USD',
            $country === 'JP' => 'JPY',
            $country === 'KR' => 'KRW',
            $country === 'ID' => 'IDR',
            $country === 'TH' => 'THB',
            $country === 'SG' => 'SGD',
            $country === 'GB' => 'GBP',
            in_array($country, $euro, true) => 'EUR',
            default => 'USD',
        };
        if (in_array($direct, $allowed, true)) return $direct;
        if ($direct !== 'VND' && $direct !== 'CNY' && in_array('USD', $allowed, true)) return 'USD';
    }
    $lang ??= uiLang();
    $byLang = match ($lang) {
        'zh' => 'CNY',
        'en' => 'USD',
        'vi' => 'VND',
        default => $base,
    };
    return in_array($byLang, $allowed, true) ? $byLang : $base;
}
function ptGb(int $b): string { return $b >= 1073741824 ? round($b / 1073741824, 2) . ' GB' : round($b / 1048576, 1) . ' MB'; }
function ptBase(): string {
    $h = ptHost();
    if ($h !== '') return 'https://' . $h;
    return rtrim(vpnSafeOrigin(), '/') . '/' . ptPath();
}
function ptUrl(string $hash = ''): string { return ptBase() . ($hash !== '' ? '#/' . ltrim($hash, '#/') : ''); }
function ptRand(int $n, string $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'): string { $s = ''; for ($i = 0; $i < $n; $i++) $s .= $abc[random_int(0, strlen($abc) - 1)]; return $s; }
function ptAddMonths(?string $from, int $m): string {
    $base = $from && strtotime($from . ' UTC') > time() ? new DateTimeImmutable($from, new DateTimeZone('UTC')) : new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $day = (int)$base->format('j'); $t = $base->modify('first day of this month')->modify("+$m month");
    return $t->setDate((int)$t->format('Y'), (int)$t->format('n'), min($day, (int)$t->format('t')))->setTime((int)$base->format('H'), (int)$base->format('i'), (int)$base->format('s'))->format('Y-m-d H:i:s');
}
function ptRate(string $k, int $max): void { if (!\App\Http\Controllers\RestController::rateOk('pt:' . $k, $max)) fail('Thao tác quá nhanh — đợi một phút rồi thử lại.', 429); }
/** Chuẩn hoá email như Xboard User::normalizeEmail: Unicode NFC, phần tên chữ thường, tên miền quốc tế → punycode chữ thường */
function ptEmailNorm(string $e): string {
    $e = trim($e);
    if (class_exists('Normalizer')) $e = \Normalizer::normalize($e, \Normalizer::FORM_C) ?: $e;
    $at = strrpos($e, '@'); if ($at === false) return mb_strtolower($e, 'UTF-8');
    $local = mb_strtolower(substr($e, 0, $at), 'UTF-8'); $domain = substr($e, $at + 1);
    $ascii = function_exists('idn_to_ascii') ? @idn_to_ascii($domain, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46) : false;
    return $local . '@' . ($ascii === false ? mb_strtolower($domain, 'UTF-8') : strtolower($ascii));
}
/** Kiểm tra mật khẩu, nhận cả kiểu cũ của Xboard / V2Board (Helper::multiPasswordVerify); đúng thì đổi sang bcrypt */
function ptPassCheck(array $a, string $pass): bool {
    $h = (string)($a['pass_hash'] ?? ''); if ($h === '') return false;
    $algo = (string)($a['pass_algo'] ?? ''); $salt = (string)($a['pass_salt'] ?? '');
    $ok = match ($algo) {
        'md5' => hash_equals($h, md5($pass)), 'sha256' => hash_equals($h, hash('sha256', $pass)),
        'md5salt' => hash_equals($h, md5($pass . $salt)), 'sha256salt' => hash_equals($h, hash('sha256', $pass . $salt)),
        default => password_verify($pass, $h),
    };
    if ($ok && ($algo !== '' || password_needs_rehash($h, PASSWORD_DEFAULT)))
        db()->prepare('UPDATE pt_accounts SET pass_hash = ?, pass_algo = NULL, pass_salt = NULL WHERE id = ?')->execute([password_hash($pass, PASSWORD_DEFAULT), $a['id']]);
    return $ok;
}
function ptEmailOk(string $e, bool $newAccount = true): ?string {
    if (strlen($e) > 190 || !filter_var($e, FILTER_VALIDATE_EMAIL) || !preg_match('/^[^@\s]+@[a-z0-9.-]+\.[a-z]{2,}$/iD', $e)) return 'Email không đúng định dạng.';
    if (!$newAccount) return null;   // 11.23: lấy lại mật khẩu → không áp danh sách đuôi / chặn email tạm (như Xboard: email đã đăng ký được bỏ qua)
    $wl = array_values(array_filter(array_map(fn($x) => strtolower(trim($x, " @\t")), explode(',', ptCfg('pt_email_whitelist')))));
    if ($wl && !in_array(substr(strrchr($e, '@'), 1), $wl, true)) return 'Chỉ nhận email: ' . implode(', ', array_map(fn($x) => '@' . $x, $wl)) . '.';
    if (ptDisposable($e)) return 'Không nhận email tạm thời — dùng email thật của bạn.';
    return null;
}
function ptPassOk(string $p): void { if (mb_strlen($p) < 8) fail('Mật khẩu cần ít nhất 8 ký tự.'); if (mb_strlen($p) > 200) fail('Mật khẩu quá dài.'); }
function ptHttp(string $url, string $method = 'GET', $body = null, array $headers = [], int $timeout = 12, ?string $userpwd = null): array {
    // chỉ khi chạy kiểm thử (APP_ENV=testing): chuyển https://host/… sang máy giả lập cục bộ http://127.0.0.1:PORT/host/…
    if (($fk = getenv('PT_HTTP_FAKE')) && app()->runningUnitTests() && preg_match('/^\d{2,5}$/D', $fk)) return ptHttpFake('http://127.0.0.1:' . $fk . '/' . preg_replace('#^https://#', '', $url), $method, $body, $headers, $timeout, $userpwd);
    try {
        [$safeHost, $safePort, $safeIp] = vpnAssertSafeExternalUrl($url);
    } catch (\Throwable $e) {
        error_log('[vpn] ptHttp blocked unsafe URL: ' . $e->getMessage());
        return [0, '', null];
    }
    $ch = curl_init($url);
    $pinIp = str_contains($safeIp, ':') ? '[' . $safeIp . ']' : $safeIp;
    $opt = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 6,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_RESOLVE => [$safeHost . ':' . $safePort . ':' . $pinIp],
        CURLOPT_CUSTOMREQUEST => $method,
    ];
    if ($body !== null) $opt[CURLOPT_POSTFIELDS] = $body;
    if ($userpwd !== null) $opt[CURLOPT_USERPWD] = $userpwd;
    curl_setopt_array($ch, $opt);
    $raw = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return [$code, is_string($raw) ? $raw : '', is_string($raw) ? json_decode($raw, true) : null];
}

function ptHttpFake(string $url, string $method, $body, array $headers, int $timeout, ?string $userpwd): array {
    $ch = curl_init($url); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_HTTPHEADER => $headers, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*']
        + ($body !== null ? [CURLOPT_POSTFIELDS => $body] : []) + ($userpwd !== null ? [CURLOPT_USERPWD => $userpwd] : []));
    $raw = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return [$code, is_string($raw) ? $raw : '', is_string($raw) ? json_decode($raw, true) : null];
}

/* ---------- Gửi email / Telegram ---------- */
function ptMailReady(): bool { return ptMailConfigured(); }   // 2.6.0: nhiều dịch vụ email (portal_mail.php)
/** 11.23: "xác minh email khi đăng ký" chỉ chạy khi đã cấu hình SMTP — chưa có thì tạm bỏ qua để khách vẫn đăng ký được */
function ptEmailVerifyOn(): bool { return ptCfg('pt_email_verify') === '1' && ptMailReady(); }
/** Gửi ngay (đồng bộ) qua dịch vụ đang chọn — dùng cho nút "Gửi thử"; thư thường đi hàng đợi (ptMail) */
function ptMailSend(string $to, string $subject, string $text, array $opt = []): void {
    if (!ptMailReady()) throw new RuntimeException('Chưa cấu hình gửi email.');
    ptMailDeliver($to, $subject, $text, ptMailHtml($to, $subject, $text, $opt));
}
/** 1.9.3 · Khung email HTML có thương hiệu (bảng + CSS nội tuyến để Gmail / Outlook / Apple Mail hiển thị giống nhau).
 *  Nội dung chữ vẫn lấy từ mẫu (admin sửa được); $opt: code (mã OTP, hiện ô lớn), button [nhãn, url], heading, note (dòng nhỏ dưới nút), kind */
function ptMailHtml(string $to, string $subject, string $text, array $opt = []): string {
    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $site = ptTitle(); $base = ptBase(); $u = parse_url($base); $origin = ($u['scheme'] ?? 'https') . '://' . ($u['host'] ?? '') . (isset($u['port']) ? ':' . $u['port'] : '');
    $logo = ptAssetUrl('logo') ?: ptAssetUrl('favicon');
    if ($logo === '' || preg_match('/\.svg(\?|$)/i', $logo)) $logo = '/brand/logo-512.png';   // email không hiện SVG
    if (str_starts_with($logo, '/')) $logo = $origin . $logo;
    $pri = '#5b4cf5';
    $code = (string)($opt['code'] ?? ''); $btn = $opt['button'] ?? null;
    $heading = (string)($opt['heading'] ?? $subject);
    $codeBox = $code === '' ? '' : '<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:8px 0 22px"><tr><td align="center" style="background:#f4f3ff;border:1px solid #e3e0ff;border-radius:14px;padding:22px 12px">'
        . '<div style="font-size:12px;letter-spacing:.08em;text-transform:uppercase;color:#6b6f86;font-weight:600;margin-bottom:8px">Mã xác minh</div>'
        . '<div style="font-family:SFMono-Regular,Menlo,Consolas,monospace;font-size:34px;line-height:1;font-weight:700;letter-spacing:10px;color:' . $pri . ';padding-left:10px">' . $e($code) . '</div>'
        . '<div style="font-size:12.5px;color:#6b6f86;margin-top:10px">Không chia sẻ mã này với bất kỳ ai, kể cả nhân viên hỗ trợ</div></td></tr></table>';
    $btnHtml = !$btn ? '' : '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:6px 0 22px"><tr><td align="center" bgcolor="' . $pri . '" style="border-radius:12px">'
        . '<a href="' . $e($btn[1]) . '" target="_blank" style="display:inline-block;padding:13px 26px;font-size:15px;font-weight:700;color:#ffffff;text-decoration:none;border-radius:12px">' . $e($btn[0]) . '</a></td></tr></table>'
        . '<p style="margin:0 0 16px;font-size:12.5px;line-height:1.6;color:#8a8ea3">Nút không bấm được? Chép liên kết này vào trình duyệt:<br><a href="' . $e($btn[1]) . '" style="color:' . $pri . ';word-break:break-all">' . $e($btn[1]) . '</a></p>';
    // ô mã / nút đặt đúng chỗ dòng mã / dòng link trong mẫu (không có thì đặt cuối); link khác tự thành liên kết
    $body = ''; $usedCode = $usedBtn = false;
    foreach (preg_split("/\n{2,}/", trim($text)) as $para) {
        $t = trim($para); if ($t === '') continue;
        if ($code !== '' && $t === $code) { $body .= $codeBox; $usedCode = true; continue; }
        if ($btn && $t === $btn[1]) { $body .= $btnHtml; $usedBtn = true; continue; }
        if ($btn) $para = str_replace($btn[1], '', $para);
        $h = nl2br($e(trim($para)));
        $h = preg_replace_callback('#https?://[^\s<]+#', fn($m) => '<a href="' . $m[0] . '" style="color:' . $pri . ';text-decoration:underline;word-break:break-all">' . $m[0] . '</a>', $h);
        if ($code !== '') $h = str_replace($e($code), '<b style="color:#0f1222">' . $e($code) . '</b>', $h);
        $body .= '<p style="margin:0 0 16px;font-size:15px;line-height:1.65;color:#3a3f55">' . $h . '</p>';
    }
    if (!$usedCode) $body .= $codeBox;
    if (!$usedBtn) $body .= $btnHtml;
    $note = isset($opt['note']) ? '<p style="margin:0;font-size:13px;line-height:1.6;color:#8a8ea3">' . $e($opt['note']) . '</p>' : '';
    $pre = $e(mb_substr(preg_replace('/\s+/', ' ', $code !== '' ? "Mã của bạn: $code — " . $text : $text), 0, 140));
    $year = gmdate('Y');
    return '<!doctype html><html lang="vi"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light only"><meta name="supported-color-schemes" content="light"><title>' . $e($subject) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#f3f4f8;-webkit-text-size-adjust:100%">'
        . '<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:transparent">' . $pre . '&#8203;&nbsp;&#8203;&nbsp;&#8203;&nbsp;</div>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#f3f4f8"><tr><td align="center" style="padding:32px 14px">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:560px;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,\'Helvetica Neue\',Arial,sans-serif">'
        // đầu thư
        . '<tr><td style="padding:0 6px 18px"><a href="' . $e($base) . '" style="text-decoration:none;color:#0f1222"><img src="' . $e($logo) . '" width="36" height="36" alt="" style="vertical-align:middle;border:0;border-radius:9px"> <span style="vertical-align:middle;font-size:17px;font-weight:800;letter-spacing:-.01em;color:#0f1222">&nbsp;' . $e($site) . '</span></a></td></tr>'
        // thẻ nội dung
        . '<tr><td style="background:#ffffff;border-radius:20px;border:1px solid #e7e8ef;overflow:hidden">'
        . '<div style="height:5px;background:' . $pri . ';background-image:linear-gradient(90deg,' . $pri . ',#a855f7,#ec4899);border-radius:20px 20px 0 0"></div>'
        . '<div style="padding:30px 30px 26px">'
        . '<h1 style="margin:0 0 18px;font-size:22px;line-height:1.3;font-weight:800;letter-spacing:-.02em;color:#0f1222">' . $e($heading) . '</h1>'
        . $body . $note
        . '</div></td></tr>'
        // chân thư
        . '<tr><td style="padding:22px 10px 0;text-align:center;font-size:12px;line-height:1.7;color:#8a8ea3">'
        . 'Email tự động từ <a href="' . $e($base) . '" style="color:#6b6f86;text-decoration:underline">' . $e($site) . '</a> gửi tới ' . $e($to) . ' — vui lòng không trả lời email này.<br>'
        . 'Cần hỗ trợ? Gửi yêu cầu trong bảng điều khiển.<br>© ' . $year . ' ' . $e($site)
        . '</td></tr></table></td></tr></table></body></html>';
}
/** 1.9.1 · giải thích lỗi SMTP thường gặp (nhất là Microsoft 365) */
function ptSmtpHint(string $m): string {
    $l = strtolower($m);
    return match (true) {
        str_contains($l, 'credentials were incorrect') => 'Sai mật khẩu (hộp thư bật xác minh 2 bước phải dùng mật khẩu ứng dụng)',
        str_contains($l, 'smtpclientauthentication is disabled') => 'Tổ chức đang tắt SMTP AUTH — Exchange admin → Settings → Mail flow → bỏ tick "Turn off SMTP AUTH protocol"',
        str_contains($l, 'security defaults') => 'Security defaults của Microsoft 365 đang chặn — tắt ở entra.microsoft.com → Overview → Properties',
        str_contains($l, 'did not meet the criteria') => 'Conditional Access / Security defaults chặn đăng nhập bằng mật khẩu — tắt Security defaults hoặc thêm ngoại lệ cho hộp thư',
        str_contains($l, 'basic authentication is disabled') || str_contains($l, '5.7.30') || str_contains($l, 'basic authentication is not supported') => 'Tổ chức đã tắt đăng nhập SMTP bằng mật khẩu — bật lại SMTP AUTH trong Exchange admin',
        str_contains($l, 'smtpclientauthentication') || str_contains($l, '5.7.3 ') => 'Hộp thư chưa bật "Authenticated SMTP" (admin.microsoft.com → Users → Mail → Manage email apps)',
        str_contains($l, 'sendasdenied') || str_contains($l, '5.2.252') => '"Email gửi đi" phải trùng với tài khoản đăng nhập (hoặc tài khoản có quyền Send As)',
        str_contains($l, '535') || str_contains($l, 'authentication unsuccessful') || str_contains($l, 'invalid credentials') || str_contains($l, 'username and password not accepted') => 'Máy chủ từ chối đăng nhập — xem lý do ở cuối',
        str_contains($l, 'timed out') || str_contains($l, 'timeout') || str_contains($l, 'connection could not be established') || str_contains($l, 'connection refused') => 'Không kết nối được máy chủ SMTP — kiểm tra tên máy chủ / cổng, hoặc nhà cung cấp VPS đang chặn cổng gửi thư',
        str_contains($l, 'certificate') || str_contains($l, 'ssl') || str_contains($l, 'tls') => 'Lỗi mã hoá — cổng 587 chọn STARTTLS, cổng 465 chọn SSL',
        default => 'Máy chủ SMTP từ chối',
    };
}
/** phần lý do máy chủ trả về (vd "535 5.7.139 Authentication unsuccessful, …"), bỏ phần mô tả dài của thư viện */
function ptSmtpReason(string $m): string {
    if (preg_match('/with message "((?:[45]\d\d)[ -][^"]+)/', $m, $x)) return trim(preg_replace('/\s*\[[^\]]*\]?\.?\s*$/', '', $x[1]));
    return $m;
}
/** Gửi email sau khi trả lời (không bắt khách chờ máy chủ SMTP) */
/** Gửi email qua hàng đợi tích hợp (pt_mail_queue): gửi ngay sau khi trả lời, lỗi thì vpnTick thử lại */
function ptMail(string $to, string $subject, string $text, array $opt = []): void {
    if (!ptMailReady()) return;
    try { ptMailEnqueue($to, $subject, $text, $opt, ($GLOBALS['PT_MAIL_QUEUE'] ?? '') === 'send_email_mass' ? 1 : 0); }
    catch (Throwable $e) { error_log('[mail] hàng đợi lỗi, gửi thẳng: ' . $e->getMessage()); deferAfter(fn() => ptMailSend($to, $subject, $text, $opt)); }
}
function ptTgApi(string $method, array $body): ?array {
    $tok = ptCfg('pt_tg_token'); if ($tok === '') return null;
    if ($dry = (string)env('PT_TG_DRYRUN', '')) { @file_put_contents($dry, json_encode([$method, $body], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND); return ['ok' => true, 'result' => ['username' => 'TestBot']]; }   // chỉ để test
    [, , $j] = ptHttp("https://api.telegram.org/bot$tok/$method", 'POST', json_encode($body), ['Content-Type: application/json'], 10);
    return is_array($j) ? $j : null;
}
/** 2.0 · Gửi Telegram qua hàng đợi send_telegram (có Horizon) hoặc sau khi trả lời */
function ptTgQueue(string $method, array $body): void { vpnDispatch(new \App\Jobs\SendTelegramJob($method, $body), fn() => ptTgApi($method, $body)); }
function ptTg(?string $chat, string $text): void {
    if (!$chat || ptCfg('pt_tg_token') === '') return;
    ptTgQueue('sendMessage', ['chat_id' => $chat, 'text' => $text, 'disable_web_page_preview' => true]);
}
/** Thông báo cho khách: trong cổng + email + Telegram (tuỳ kênh) */
function ptNotify(array $a, string $kind, string $title, string $body = '', bool $email = true, bool $tg = true): void {
    db()->prepare('INSERT INTO pt_notifs (account_id, kind, title, body, created_at) VALUES (?,?,?,?,?)')->execute([$a['id'], $kind, mb_substr($title, 0, 160), $body, lnow()]);
    if ($email) { [$sub, $txt] = ptTpl('notify', ['title' => $title, 'body' => $body, 'link' => ptUrl(), 'email' => $a['email']]); ptMail($a['email'], $sub, $txt, ['button' => ['Mở bảng điều khiển', ptUrl()], 'heading' => $title]); }
    if ($tg) ptTg($a['tg_id'] ?? null, $title . ($body !== '' ? "\n\n" . $body : ''));
    if ($tg) ptImUser($a, $title . ($body !== '' ? "\n\n" . $body : ''));   // 2.6.0: Discord / Slack đã liên kết
}

/* ---------- Captcha / OTP ---------- */
function ptCaptcha(bool $login = false): void {
    $p = ptCfg('pt_captcha'); if ($p === '' || ($login && ptCfg('pt_captcha_login') !== '1')) return;
    $tok = (string)(input()['captcha'] ?? ''); if ($tok === '') fail('Hãy xác minh bạn không phải robot.', 400);
    $url = $p === 'recaptcha' ? 'https://www.google.com/recaptcha/api/siteverify' : 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
    [$code, , $j] = ptHttp($url, 'POST', http_build_query(['secret' => ptCfg('pt_captcha_secret'), 'response' => $tok, 'remoteip' => clientIp()]), ['Content-Type: application/x-www-form-urlencoded'], 8);
    if ($code !== 200 || empty($j['success'])) fail('Xác minh robot không thành công — thử lại.', 400);
}
function ptOtpSend(string $email, string $purpose): void {
    ptRate('otp:' . clientIp(), 6); ptRate('otpm:' . $email, 2);
    if (!ptMailReady()) fail('Máy chủ chưa cấu hình gửi email — báo quản trị viên.', 503);
    $code = (string)random_int(100000, 999999);
    db()->prepare('DELETE FROM pt_otp WHERE email = ? AND purpose = ?')->execute([$email, $purpose]);
    db()->prepare('INSERT INTO pt_otp (email, purpose, code_hash, expires_at, created_at) VALUES (?,?,?,?,?)')->execute([$email, $purpose, hash('sha256', $code . config('app.key')), gmdate('Y-m-d H:i:s', time() + 600), lnow()]);
    $what = ['register' => 'đăng ký tài khoản', 'reset' => 'đặt lại mật khẩu', 'email' => 'đổi email đăng nhập', 'security' => 'xác minh thao tác bảo mật'][$purpose] ?? 'xác minh';
    [$sub, $txt] = ptTpl('otp', ['code' => $code, 'purpose' => $what, 'email' => $email]);
    ptMail($email, $sub, $txt, ['code' => $code, 'heading' => 'Mã xác minh để ' . $what]);
}
function ptOtpCheck(string $email, string $purpose, string $code): void {
    $s = db()->prepare('SELECT * FROM pt_otp WHERE email = ? AND purpose = ?'); $s->execute([$email, $purpose]); $r = $s->fetch();
    if (!$r || strtotime($r['expires_at'] . ' UTC') < time()) fail('Mã xác minh đã hết hạn — gửi mã mới.');
    if ((int)$r['tries'] >= 5) fail('Nhập sai quá nhiều lần — gửi mã mới.');
    if (!hash_equals($r['code_hash'], hash('sha256', trim($code) . config('app.key')))) { db()->prepare('UPDATE pt_otp SET tries = tries + 1 WHERE id = ?')->execute([$r['id']]); fail('Mã xác minh không đúng.'); }
    db()->prepare('DELETE FROM pt_otp WHERE id = ?')->execute([$r['id']]);
}

/* ---------- Tài khoản & phiên ---------- */
function ptAcc(int $id): ?array { $s = db()->prepare('SELECT * FROM pt_accounts WHERE id = ?'); $s->execute([$id]); return $s->fetch() ?: null; }
function ptAccByEmail(string $e): ?array { $s = db()->prepare('SELECT * FROM pt_accounts WHERE email = ?'); $s->execute([$e]); return $s->fetch() ?: null; }
function ptMe(): ?array {
    $rq = &rq(); if (array_key_exists('pt_me', $rq)) return $rq['pt_me'];
    $p = $_SESSION['pt'] ?? null; $rq['pt_me'] = null;
    if (!is_array($p) || empty($p['id']) || empty($p['sid'])) return null;
    $s = db()->prepare('SELECT id, last_seen FROM pt_sessions WHERE sid_hash = ? AND account_id = ? AND revoked_at IS NULL'); $s->execute([hash('sha256', (string)$p['sid']), (int)$p['id']]); $ses = $s->fetch();
    $a = $ses ? ptAcc((int)$p['id']) : null;
    if (!$a || $a['status'] !== 'active') { unset($_SESSION['pt']); return null; }
    if (strtotime($ses['last_seen'] . ' UTC') < time() - 300) db()->prepare('UPDATE pt_sessions SET last_seen = ?, ip = ? WHERE id = ?')->execute([lnow(), clientIp(), $ses['id']]);
    $a['_sid'] = (int)$ses['id'];
    return $rq['pt_me'] = $a;
}
function ptRequire(): array { if (!ptOn()) fail('Cổng khách hàng đang tắt.', 404); $a = ptMe(); if (!$a) out(['error' => 'Bạn cần đăng nhập.', 'code' => 'pt_auth'], 401); return $a; }
function ptBanned(array $a): void {
    if (($a['status'] ?? '') === 'suspended' && function_exists('secSuspendSweep')) {   // 2.37: tạm ngưng có thời hạn — hết giờ thì mở luôn
        if (secSuspendSweep((int)$a['id'])) return;
        out(['error' => 'Tài khoản đang tạm ngưng ' . secSuspText($a['susp_until'] ?? null) . '.' . (!empty($a['susp_reason']) ? ' Lý do: ' . $a['susp_reason'] : ''), 'code' => 'suspended', 'until' => iso($a['susp_until'] ?? null)], 403);
    }
    if ($a['status'] !== 'active') out(['error' => 'Tài khoản đã bị khoá' . ($a['ban_reason'] ? ': ' . $a['ban_reason'] : '.'), 'code' => 'banned'], 403); }
function ptLogin(array $a, string $via, ?int $linkId = null): never {
    if (function_exists('plugin_action')) plugin_action('user.login.before', ['account' => $a, 'email' => $a['email'] ?? '', 'via' => $via, 'ip' => clientIp()]);
    ptBanned($a);
    pt2faGate($a, $via, $linkId);   // 2.3.0: bật xác minh 2 bước → dừng ở đây, chờ pt_2fa_verify
    sessRegenerate();
    $sid = bin2hex(random_bytes(24)); $ua = uaShort(); $pl = clientPlace(); $place = placeText($pl['city'], $pl['region'], $pl['country']);
    $known = db()->prepare('SELECT COUNT(*) FROM pt_sessions WHERE account_id = ? AND ua = ?'); $known->execute([$a['id'], $ua]);
    $isNew = !(int)$known->fetchColumn() && (int)db()->query('SELECT COUNT(*) FROM pt_sessions WHERE account_id = ' . (int)$a['id'])->fetchColumn() > 0;
    db()->prepare('INSERT INTO pt_sessions (account_id, sid_hash, ua, ip, place, created_at, last_seen, link_id) VALUES (?,?,?,?,?,?,?,?)')->execute([$a['id'], hash('sha256', $sid), $ua, clientIp(), $place ?: null, lnow(), lnow(), $linkId]);
    db()->prepare('UPDATE pt_accounts SET last_login_at = ? WHERE id = ?')->execute([lnow(), $a['id']]);
    $newPlace = function_exists('secLoginLog') ? secLoginLog($a, true, $via) : false;   // 2.37: lịch sử đăng nhập + cảnh báo nơi lạ
    $_SESSION['pt'] = ['id' => (int)$a['id'], 'sid' => $sid];
    $_SESSION['csrf'] = bin2hex(random_bytes(16));   // 2.3.2: mã CSRF mới sau khi đăng nhập (OWASP: đổi token khi đổi mức xác thực)
    if ($isNew && !$newPlace && (int)$a['notify_login']) ptNotify($a, 'login', 'Đăng nhập từ thiết bị mới', 'Thiết bị: ' . deviceName($ua) . "\nIP: " . clientIp() . ($place ? "\nVị trí: $place" : '') . "\nCách đăng nhập: $via\nThời gian: " . gmdate('H:i d/m/Y') . " (UTC)\n\nNếu không phải bạn, hãy đổi mật khẩu và đăng xuất các thiết bị lạ ngay.");
    if (function_exists('plugin_action')) { try { plugin_action('user.login.after', $a); } catch (\Throwable $pe) { error_log('[plugin] user.login.after: ' . $pe->getMessage()); } }
    out(['ok' => true, 'csrf' => $_SESSION['csrf']]);
}
function ptInviteFind(string $code): ?array {
    $code = strtoupper(trim($code)); if ($code === '') return null;
    $s = db()->prepare('SELECT * FROM pt_invites WHERE code = ?'); $s->execute([$code]); $r = $s->fetch();
    if (!$r || ((int)$r['max_uses'] > 0 && (int)$r['uses'] >= (int)$r['max_uses']) || ($r['expires_at'] && strtotime($r['expires_at'] . ' UTC') < time())) return null;
    return $r;
}
/** Tạo tài khoản (đã kiểm email / OTP / captcha ở ngoài) */
function ptCreate(string $email, ?string $pass, string $inviteCode, array $extra = []): array {
    if (ptCfg('pt_reg_open') !== '1') fail('Hiện đã đóng đăng ký tài khoản mới.', 403);
    if (function_exists('plugin_action')) plugin_action('user.register.before', ['email' => $email, 'invite' => $inviteCode, 'ip' => clientIp()]);
    $inv = ptInviteFind($inviteCode);
    if ($inviteCode !== '' && !$inv) fail('Mã mời không đúng hoặc đã hết lượt.');
    if (!$inv && ptCfg('pt_invite_force') === '1') out(['error' => 'Cần mã mời để đăng ký.', 'code' => 'need_invite'], 400);
    if (ptAccByEmail($email)) fail('Email này đã có tài khoản — hãy đăng nhập.');
    ptAbuseCheck($email);
    $now = lnow();
    db()->prepare('INSERT INTO pt_accounts (email, pass_hash, invited_by, google_sub, tg_id, tg_name, email_canon, reg_ip, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
        ->execute([$email, $pass !== null ? password_hash($pass, PASSWORD_DEFAULT) : null, $inv['account_id'] ?? null, $extra['google_sub'] ?? null, $extra['tg_id'] ?? null, $extra['tg_name'] ?? null, ptCanon($email), clientIp(), $now, $now]);
    $id = (int)db()->lastInsertId();
    if ($inv) db()->prepare('UPDATE pt_invites SET uses = uses + 1 WHERE id = ?')->execute([$inv['id']]);
    if (function_exists('auRiskUpdate')) { try { auRiskUpdate($id, 'đăng ký'); } catch (\Throwable $e) {} }   // 2.54: chấm điểm rủi ro
    $a = ptAcc($id);
    ptNotify($a, 'system', 'Chào mừng tới ' . ptTitle(), 'Tài khoản của bạn đã sẵn sàng. Nạp tiền và chọn gói để bắt đầu dùng.', false, false);
    ptAdminTg("👤 Khách mới: $email" . ($inv ? ' (mã mời ' . $inv['code'] . ')' : ''));
    if (function_exists('plugin_action')) {
        try { plugin_action('user.register.after', $a); $a = ptAcc($id) ?: $a; }
        catch (\Throwable $pe) { error_log('[plugin] user.register.after: ' . $pe->getMessage()); }
    }
    return $a;
}

/* ---------- Gói & người dùng proxy ---------- */
function ptPlanRow(array $r): array {
    foreach (['id', 'group_id', 'speed_limit', 'device_limit', 'tcp_limit', 'capacity', 'sort'] as $k) if (array_key_exists($k, $r)) $r[$k] = $r[$k] === null ? null : (int)$r[$k];
    $r['tcp_limit'] = (int)($r['tcp_limit'] ?? 0);
    if (array_key_exists('adblock', $r)) $r['adblock'] = (bool)(int)$r['adblock'];   // 2.49
    if (array_key_exists('family_max', $r)) $r['family_max'] = max(0, min(20, (int)$r['family_max']));   // 2.52
    $r['transfer_gb'] = (float)$r['transfer_gb'];
    $r['addon_gb'] = (float)($r['addon_gb'] ?? 0);
    $allPeriods = array_merge(array_keys(PT_PERIODS), ['reset', 'addon']);
    $baseCur = ptCur();
    $rawCur = strtoupper(trim((string)($r['currency'] ?? '')));
    $hasOwnCur = $rawCur !== '' && isset(PT_DEC[$rawCur]);
    $planCur = $hasOwnCur ? $rawCur : $baseCur;
    $fxRaw = !empty($r['prices_fx']) ? (is_array($r['prices_fx']) ? $r['prices_fx'] : json_decode((string)$r['prices_fx'], true)) : [];
    $fxOverrides = [];
    if (is_array($fxRaw)) {
        foreach ($fxRaw as $fc => $fp) {
            $fc = strtoupper(trim((string)$fc));
            if (!isset(PT_DEC[$fc]) || !is_array($fp)) continue;
            foreach ($fp as $pk => $pv) {
                if (in_array((string)$pk, $allPeriods, true) && $pv !== null && $pv !== '' && (int)$pv >= 0) {
                    $fxOverrides[$fc][(string)$pk] = (int)$pv;
                }
            }
        }
    }
    $rawPrices = [];
    foreach ($allPeriods as $p) {
        $v = $r['price_' . $p] ?? null;
        $rawPrices[$p] = $v === null ? null : (int)$v;
        unset($r['price_' . $p]);
    }
    $basePrices = [];
    foreach ($allPeriods as $p) {
        if ($rawPrices[$p] !== null) {
            if ($planCur === $baseCur) $basePrices[$p] = $rawPrices[$p];
            elseif (isset($fxOverrides[$baseCur][$p])) $basePrices[$p] = $fxOverrides[$baseCur][$p];
            else $basePrices[$p] = ptConvertMinor($rawPrices[$p], $planCur, $baseCur);
        } elseif (isset($fxOverrides[$baseCur][$p])) {
            $basePrices[$p] = $fxOverrides[$baseCur][$p];
        } else {
            $fallbackBase = null;
            foreach ($fxOverrides as $fc => $fp) {
                if (isset($fp[$p])) {
                    $fallbackBase = ptConvertMinor((int)$fp[$p], $fc, $baseCur);
                    break;
                }
            }
            $basePrices[$p] = $fallbackBase;
        }
    }
    $targetCurs = array_values(array_unique(array_merge(ptDisplayCurrencies(), [$planCur], array_keys($fxOverrides))));
    $curPrices = [];
    foreach ($targetCurs as $c) {
        $curPrices[$c] = [];
        foreach ($allPeriods as $p) {
            if ($basePrices[$p] === null) continue;
            if ($c === $planCur && $rawPrices[$p] !== null) $curPrices[$c][$p] = $rawPrices[$p];
            elseif (isset($fxOverrides[$c][$p])) $curPrices[$c][$p] = $fxOverrides[$c][$p];
            elseif ($c === $baseCur) $curPrices[$c][$p] = (int)$basePrices[$p];
            else $curPrices[$c][$p] = ptConvertMinor((int)$basePrices[$p], $baseCur, $c);
        }
    }
    $r['plan_currency'] = $hasOwnCur ? $rawCur : null;
    $r['currency'] = $planCur;
    $r['decimals'] = PT_DEC[$planCur];
    $r['raw_prices'] = $rawPrices;
    $r['prices_fx'] = $fxOverrides;
    $r['prices'] = $basePrices;
    $r['currency_prices'] = $curPrices;
    $r['show'] = (bool)$r['show_plan']; $r['renew'] = (bool)$r['renew']; unset($r['show_plan']);
    $r['discount'] = max(0, min(99, (int)($r['discount'] ?? 0)));   // % giảm giá hiển thị trên thẻ gói
    return $r;
}
function ptPlan(int $id): ?array { $s = db()->prepare('SELECT * FROM pt_plans WHERE id = ?'); $s->execute([$id]); $r = $s->fetch(); return $r ? ptPlanRow($r) : null; }
function ptPlans(bool $all = false): array {
    $rows = array_map('ptPlanRow', db()->query('SELECT * FROM pt_plans ORDER BY sort, id')->fetchAll());
    $cnt = []; foreach (db()->query('SELECT a.plan_id, COUNT(*) c FROM pt_accounts a JOIN px_users u ON u.id = a.px_user_id WHERE a.plan_id IS NOT NULL AND (u.expired_at IS NULL OR u.expired_at > \'' . lnow() . '\') GROUP BY a.plan_id')->fetchAll() as $c) $cnt[(int)$c['plan_id']] = (int)$c['c'];
    foreach ($rows as &$r) { $r['used'] = $cnt[$r['id']] ?? 0; $r['sold_out'] = $r['capacity'] > 0 && $r['used'] >= $r['capacity']; }
    return $all ? $rows : array_values(array_filter($rows, fn($r) => $r['show']));
}
function ptPx(array $a): ?array { if (!$a['px_user_id']) return null; $s = db()->prepare('SELECT * FROM px_users WHERE id = ?'); $s->execute([$a['px_user_id']]); $r = $s->fetch(); return $r ? pxUserRow($r) : null; }
function ptPxEnsure(array &$a): array {
    $u = ptPx($a); if ($u) return $u;
    $now = lnow();
    db()->prepare('INSERT INTO px_users (name, uuid, token, transfer_enable, expired_at, enabled, note, created_at, updated_at) VALUES (?,?,?,?,?,1,?,?,?)')
        ->execute([mb_substr($a['email'], 0, 80), pxUuid(), bin2hex(random_bytes(16)), 0, $now, 'cổng khách #' . $a['id'], $now, $now]);
    $a['px_user_id'] = (int)db()->lastInsertId();
    db()->prepare('UPDATE pt_accounts SET px_user_id = ? WHERE id = ?')->execute([$a['px_user_id'], $a['id']]);
    return ptPx($a);
}
function ptActive(?array $u): bool { return $u && $u['enabled'] && (!$u['expired_at'] || strtotime($u['expired_at'] . ' UTC') > time()); }
/** Tình trạng gói của khách (dùng cho trang chủ, bot, nhắc) */
function ptState(array $a): array {
    $u = ptPx($a); $plan = $a['plan_id'] ? ptPlan((int)$a['plan_id']) : null;
    if (!$u) return ['active' => false, 'plan' => $plan ? ['id' => $plan['id'], 'name' => $plan['name']] : null, 'sub' => null];
    $exp = $u['expired_at'] ? strtotime($u['expired_at'] . ' UTC') : null;
    $next = ($exp === null || $exp > time()) ? pxNextReset($u) : null;
    return ['active' => ptActive($u) && ($u['transfer_enable'] === 0 || $u['u'] + $u['d'] < $u['transfer_enable']), 'enabled' => $u['enabled'],
        'plan' => $plan ? ['id' => $plan['id'], 'name' => $plan['name'], 'renew' => $plan['renew'], 'currency' => $plan['currency'], 'plan_currency' => $plan['plan_currency'], 'prices' => $plan['prices'], 'currency_prices' => $plan['currency_prices'], 'addon_gb' => $plan['addon_gb']] : null, 'period' => $a['last_period'],
        'expired_at' => $exp ? gmdate('Y-m-d\TH:i:s\Z', $exp) : null, 'expired' => $exp !== null && $exp <= time(),
        'transfer' => $u['transfer_enable'], 'u' => $u['u'], 'd' => $u['d'], 'next_reset' => $next, 'reset_day' => $u['reset_day'], 'addon' => (int)($u['addon'] ?? 0),
        'device_limit' => $u['device_limit'], 'speed_limit' => $u['speed_limit'], 'tcp_limit' => (int)($u['tcp_limit'] ?? 0), 'sub' => pxSubUrl($u['token']), 'sub_name' => pxSubName(), 'xray_sudoku' => ptXraySudokuUrl($u)] + ptLive($u);
}
/** 11.45 → 11.46: thiết bị đang online (+ app / hệ điều hành, IP đã chặn) */
function ptLive(array $u): array { return pxDevicesOut($u) + ['my_ip' => clientIp()]; }
/** Báo giá: loại đơn (mới / gia hạn / đổi gói / mua lại lưu lượng), giá, tiền được trừ từ gói cũ, số phải trả */
function ptQuote(array $a, array $plan, string $period, string $coupon = '', bool $free = false, int $qty = 1, ?int $priceOverride = null, ?string $userCur = null): array {
    $qty = max(1, min(100, $qty));
    $price = $period === 'reset' ? $plan['prices']['reset'] : ($period === 'addon' ? ($plan['prices']['addon'] !== null && $plan['addon_gb'] > 0 ? $plan['prices']['addon'] * $qty : null) : ($plan['prices'][$period] ?? null));
    if (!isset(PT_PERIODS[$period]) && !in_array($period, ['reset', 'addon'], true)) fail('Chu kỳ không hợp lệ.');
    if (!$free && $priceOverride === null && $price !== null && $userCur !== null) {
        $uc = strtoupper(trim($userCur));
        if ($uc !== '' && isset(PT_DEC[$uc]) && $uc !== ptCur() && isset($plan['prices_fx'][$uc][$period])) {
            $unitBase = ptConvertMinor((int)$plan['prices_fx'][$uc][$period], $uc, ptCur());
            $price = $period === 'addon' ? ($plan['addon_gb'] > 0 ? $unitBase * $qty : null) : $unitBase;
        }
    }
    if ($free) $price = 0;   // thẻ quà tặng kích hoạt gói
    if ($priceOverride !== null) $price = max(0, $priceOverride);   // 11.33: admin gán gói với tổng tiền tự đặt (như Xboard order/assign)
    if ($price === null) fail('Gói này không bán theo chu kỳ đã chọn.');
    $u = ptPx($a); $active = ptActive($u) && $a['plan_id'];
    $wasOnetime = $active && (($a['last_period'] ?? '') === 'onetime' || !$u['expired_at']);
    $onetimeExhausted = $wasOnetime && $u['transfer_enable'] > 0 && ($u['u'] + $u['d']) >= $u['transfer_enable'];
    $credit = 0;
    if ($period === 'reset') {
        if (!$active || (int)$a['plan_id'] !== $plan['id']) fail('Chỉ mua lại lưu lượng cho gói đang dùng.');
        $kind = 'reset';
    } elseif ($period === 'addon') {   // 11.14: mua thêm dung lượng, dùng tới ngày đặt lại lưu lượng kế tiếp
        if (!$active || (int)$a['plan_id'] !== $plan['id']) fail('Chỉ mua thêm dung lượng cho gói đang dùng.');
        if ($u['transfer_enable'] <= 0) fail('Gói của bạn đã không giới hạn lưu lượng.');
        $kind = 'addon';
    } elseif (!$active) {
        $kind = 'new';
    } elseif ($period === 'onetime' && $wasOnetime) {
        // Gói mua một lần mua lặp lại (cùng gói hoặc gói mua một lần khác): cộng dồn dung lượng còn lại, không khấu trừ tiền thừa
        if ((int)$a['plan_id'] === $plan['id'] && !$plan['renew'] && !$onetimeExhausted) {
            fail('Gói này không cho gia hạn — hãy đợi dùng hết lưu lượng rồi mua lại.');
        }
        $kind = ((int)$a['plan_id'] === $plan['id']) ? 'renew' : 'change';
    } elseif ((int)$a['plan_id'] === $plan['id'] && $period !== 'onetime' && !$wasOnetime) {
        if (!$plan['renew']) fail('Gói này không cho gia hạn — hãy đợi hết hạn rồi mua lại.');
        $kind = 'renew';
    } else {
        $kind = 'change';
        // giá trị còn lại của gói cũ theo thời gian (gói mua một lần: theo tỷ lệ lưu lượng còn lại khi đổi sang gói theo tháng)
        $paid = (int)$a['last_paid'];
        if ($paid > 0 && $u) {
            if ($u['expired_at'] && $a['period_start']) {
                $t0 = strtotime($a['period_start'] . ' UTC'); $t1 = strtotime($u['expired_at'] . ' UTC');
                if ($t1 > $t0) $credit = (int)floor($paid * max(0, $t1 - time()) / ($t1 - $t0));
            } elseif (!$u['expired_at'] && $u['transfer_enable'] > 0) $credit = (int)floor($paid * max(0, 1 - ($u['u'] + $u['d']) / $u['transfer_enable']));
            $credit = max(0, min($paid, $credit));
        }
    }
    if (in_array($kind, ['new', 'change'], true) && $plan['capacity'] > 0 && (int)$a['plan_id'] !== $plan['id']) {
        $c = db()->prepare('SELECT COUNT(*) FROM pt_accounts a JOIN px_users u ON u.id = a.px_user_id WHERE a.plan_id = ? AND (u.expired_at IS NULL OR u.expired_at > ?)'); $c->execute([$plan['id'], lnow()]);
        if ((int)$c->fetchColumn() >= $plan['capacity']) fail('Gói này đã bán hết chỗ.');
    }
    $discount = 0; $c = null;
    if ($coupon !== '' && !$free) { $c = ptCouponFind($coupon); if (!$c) fail('Mã giảm giá không đúng.'); $discount = ptCouponDiscount($c, $a, $plan, $period, $price); }
    // 2.61: flash sale — tự áp khi không nhập mã giảm giá (không cộng dồn với mã)
    $fs = (!$c && !$free && $priceOverride === null && function_exists('fsFor')) ? fsFor($a, $plan, $period, $kind) : null;
    if ($fs) $discount = (int)floor($price * $fs['percent'] / 100);
    // 11.44: chiết khấu riêng của khách (như Xboard user.discount) — tính sau mã giảm giá
    // 2.2.0: giảm giá = mức cao hơn giữa giảm giá riêng của khách và giảm giá theo cấp độ
    $accDisc = max((int)($a['discount'] ?? 0), !empty($a['id']) && function_exists('ptTierOf') ? (int)ptTierOf($a)['discount'] : 0);
    if (!$free && $priceOverride === null && $accDisc > 0) $discount += (int)floor(max(0, $price - $discount) * min(100, $accDisc) / 100);
    if ($priceOverride !== null) $credit = 0;   // gán gói: thu đúng số admin đặt, không trừ giá trị gói cũ
    $pay = max(0, $price - $discount - $credit);
    return ['kind' => $kind, 'price' => $price, 'discount' => $discount, 'coupon' => $c ? $c['code'] : null, 'coupon_percent' => $c ? (int)$c['percent'] : 0, 'coupon_id' => $c ? (int)$c['id'] : null, 'credit' => $credit, 'pay' => $pay,
        'refund' => max(0, $credit - max(0, $price - $discount)), 'balance' => (int)$a['balance'], 'short' => max(0, $pay - (int)$a['balance']), 'qty' => $qty, 'addon_gb' => $period === 'addon' ? $plan['addon_gb'] * $qty : 0,
        'acc_disc' => (!$free && $priceOverride === null) ? $accDisc : 0,   // 2.61.2: ưu đãi riêng / theo hạng (để giao diện ghi đúng nhãn)
        'flash' => $fs ? ['id' => $fs['id'], 'name' => $fs['name'], 'percent' => $fs['percent'], 'ends_at' => iso($fs['ends_at'])] : null];
}
function ptLedger(int $acc, int $delta, string $kind, string $note): void {
    db()->prepare('UPDATE pt_accounts SET balance = balance + ?, updated_at = ? WHERE id = ?')->execute([$delta, lnow(), $acc]);
    // 2.8.0: phần rút được (cashable) không bao giờ vượt số dư — tiêu tiền thì phần rút được giảm theo
    if ($delta < 0) db()->prepare('UPDATE pt_accounts SET cashable = CASE WHEN balance < 0 THEN 0 WHEN balance < cashable THEN balance ELSE cashable END WHERE id = ?')->execute([$acc]);
    $b = (int)db()->query('SELECT balance FROM pt_accounts WHERE id = ' . $acc)->fetchColumn();
    db()->prepare('INSERT INTO pt_ledger (account_id, delta, balance, kind, note, created_at) VALUES (?,?,?,?,?,?)')->execute([$acc, $delta, $b, $kind, mb_substr($note, 0, 200), lnow()]);
}
/** Mua bằng số dư ví (trong 1 giao dịch). Trả về đơn hàng. */
/** $priceOverride: tổng tiền admin đặt khi gán gói · $external: tiền đã thu ngoài (không trừ ví, vẫn ghi đơn đã trả) */
function ptBuy(int $accId, int $planId, string $period, string $via = 'user', ?string $coupon = null, bool $free = false, int $qty = 1, ?int $priceOverride = null, bool $external = false, ?string $userCur = null): array {
    $plan = ptPlan($planId); if (!$plan || (!$plan['show'] && $via === 'user')) fail('Không có gói này.', 404);
    $pdo = db(); $pdo->beginTransaction();
    try {
        // khoá dòng tài khoản (MySQL) để 2 yêu cầu song song không cùng trừ một số dư
        $st = $pdo->prepare('SELECT * FROM pt_accounts WHERE id = ?' . (isMysql() ? ' FOR UPDATE' : '')); $st->execute([$accId]); $a = $st->fetch();
        if (!$a) fail('Không có tài khoản.', 404);
        $q = ptQuote($a, $plan, $period, (string)$coupon, $free, $qty, $priceOverride, $userCur);
        if ($external) $q['short'] = 0;
        if ($q['short'] > 0) out(['error' => 'Số dư không đủ — cần nạp thêm ' . ptMoney($q['short']) . '.', 'code' => 'need_topup', 'short' => $q['short']], 402);
        $u = ptPxEnsure($a);
        $now = lnow(); $gb = (int)round($plan['transfer_gb'] * 1073741824); $months = PT_PERIODS[$period] ?? 0;
        $tcpLim = (int)($plan['tcp_limit'] ?? 0);
        if ($period === 'onetime') {
            // Logic gói mua một lần: không có ngày hết hạn, hiệu lực đến khi hết dung lượng; mua nhiều lần tự cộng dồn dung lượng
            $wasOnetime = $a['plan_id'] && (($a['last_period'] ?? '') === 'onetime' || !$u['expired_at']);
            $usedBytes = (int)$u['u'] + (int)$u['d'];
            $oldTotal = (int)$u['transfer_enable'];
            $hasRemainData = $wasOnetime && $oldTotal > 0 && $usedBytes < $oldTotal;
            if ($hasRemainData) {
                $pdo->prepare('UPDATE px_users SET group_id = ?, transfer_enable = transfer_enable + ?, expired_at = NULL, speed_limit = ?, device_limit = ?, tcp_limit = ?, reset_day = 0, reset_month = 0, enabled = 1, updated_at = ? WHERE id = ?')
                    ->execute([$plan['group_id'], $gb, $plan['speed_limit'], $plan['device_limit'], $tcpLim, $now, $u['id']]);
                $pdo->prepare('UPDATE pt_accounts SET plan_id = ?, last_period = ?, last_paid = last_paid + ? WHERE id = ?')
                    ->execute([$plan['id'], 'onetime', $q['price'], $a['id']]);
            } else {
                pxResetLog((int)$u['id'], 'purchase', 'khách mua gói một lần');
                $pdo->prepare('UPDATE px_users SET group_id = ?, transfer_enable = ?, u = 0, d = 0, expired_at = NULL, speed_limit = ?, device_limit = ?, tcp_limit = ?, reset_day = 0, reset_month = 0, addon = 0, enabled = 1, last_reset_at = ?, updated_at = ? WHERE id = ?')
                    ->execute([$plan['group_id'], $gb, $plan['speed_limit'], $plan['device_limit'], $tcpLim, $now, $now, $u['id']]);
                $pdo->prepare('UPDATE pt_accounts SET plan_id = ?, last_period = ?, last_paid = ?, period_start = ? WHERE id = ?')
                    ->execute([$plan['id'], 'onetime', $q['price'], $now, $a['id']]);
            }
        } else {
            switch ($q['kind']) {
                case 'new': case 'change':
                    pxResetLog((int)$u['id'], 'purchase', 'khách mua gói');
                    $newExp = $months ? ptAddMonths(null, $months) : null;
                    [$resetDay, $resetMonth] = ptResetSched($plan, $newExp);
                    $pdo->prepare('UPDATE px_users SET group_id = ?, transfer_enable = ?, u = 0, d = 0, expired_at = ?, speed_limit = ?, device_limit = ?, tcp_limit = ?, reset_day = ?, reset_month = ?, addon = 0, enabled = 1, last_reset_at = ?, updated_at = ? WHERE id = ?')
                        ->execute([$plan['group_id'], $gb, $newExp, $plan['speed_limit'], $plan['device_limit'], $tcpLim, $resetDay, $resetMonth, $now, $now, $u['id']]);
                    $pdo->prepare('UPDATE pt_accounts SET plan_id = ?, last_period = ?, last_paid = ?, period_start = ? WHERE id = ?')->execute([$plan['id'], $period, $q['price'], $now, $a['id']]);
                    break;
                case 'renew':
                    $newExp = ptAddMonths($u['expired_at'], $months); [$rd, $rm] = ptResetSched($plan, $newExp);
                    $pdo->prepare('UPDATE px_users SET expired_at = ?, group_id = ?, speed_limit = ?, device_limit = ?, tcp_limit = ?, transfer_enable = ? + addon, reset_day = ?, reset_month = ?, updated_at = ? WHERE id = ?')
                        ->execute([$newExp, $plan['group_id'], $plan['speed_limit'], $plan['device_limit'], $tcpLim, $gb, $rd, $rm, $now, $u['id']]);
                    $pdo->prepare('UPDATE pt_accounts SET last_period = ?, last_paid = last_paid + ? WHERE id = ?')->execute([$period, $q['price'], $a['id']]);
                    break;
                case 'reset':
                    pxResetLog((int)$u['id'], 'purchase', 'khách mua gói đặt lại lưu lượng');
                    $pdo->prepare('UPDATE px_users SET u = 0, d = 0, updated_at = ? WHERE id = ?')->execute([$now, $u['id']]);
                    break;
                case 'addon':
                    $add = (int)round($q['addon_gb'] * 1073741824);
                    $pdo->prepare('UPDATE px_users SET transfer_enable = transfer_enable + ?, addon = addon + ?, updated_at = ? WHERE id = ?')->execute([$add, $add, $now, $u['id']]);
                    break;
            }
        }
        $no = gmdate('ymdHis') . ptRand(6, '0123456789');
        $pdo->prepare('INSERT INTO pt_orders (trade_no, account_id, plan_id, plan_name, period, kind, price, credit, paid, discount, coupon, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$no, $a['id'], $plan['id'], $plan['name'], $period, $q['kind'], $q['price'], $q['credit'], $q['pay'], $q['discount'], $q['coupon'], $now]);
        $oid = (int)$pdo->lastInsertId();
        if ($q['coupon_id']) {   // giữ lượt mã giảm giá (điều kiện còn lượt) trong cùng giao dịch
            $cu = $pdo->prepare('UPDATE pt_coupons SET uses = uses + 1 WHERE id = ? AND (max_uses = 0 OR uses < max_uses)'); $cu->execute([$q['coupon_id']]);
            if ($cu->rowCount() !== 1) fail('Mã giảm giá đã hết lượt.');
            $pdo->prepare('INSERT INTO pt_coupon_uses (coupon_id, account_id, order_id, amount, created_at) VALUES (?,?,?,?,?)')->execute([$q['coupon_id'], $a['id'], $oid, $q['discount'], $now]);
        }
        if (!empty($q['flash']['id']) && function_exists('fsClaim')) fsClaim($pdo, (int)$q['flash']['id'], (int)$a['id'], $oid, (int)$q['discount']);   // 2.61: giữ suất flash sale trong cùng giao dịch
        $label = $q['kind'] === 'addon' ? 'Mua thêm ' . round($q['addon_gb'], 2) . ' GB cho ' . $plan['name'] : ['new' => 'Mua', 'renew' => 'Gia hạn', 'change' => 'Đổi sang', 'reset' => 'Mua lại lưu lượng'][$q['kind']] . ' ' . $plan['name'];
        if ($q['pay'] > 0 && !$external) {   // trừ có điều kiện: 2 yêu cầu song song (SQLite không có FOR UPDATE) không làm số dư âm
            $dec = $pdo->prepare('UPDATE pt_accounts SET balance = balance - ? WHERE id = ? AND balance >= ?'); $dec->execute([$q['pay'], $a['id'], $q['pay']]);
            if ($dec->rowCount() !== 1) fail('Số dư không đủ.', 402);
            $pdo->prepare('UPDATE pt_accounts SET balance = balance + ? WHERE id = ?')->execute([$q['pay'], $a['id']]);   // ptLedger trừ lại + ghi sổ
            ptLedger((int)$a['id'], -$q['pay'], 'buy', "$label (#$no)");
        }
        if ($q['refund'] > 0) ptLedger((int)$a['id'], $q['refund'], 'refund', "Hoàn phần dư của gói cũ (#$no)");
        $pdo->commit();
    } catch (\App\Core\ApiResponse $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    $a = ptAcc($accId);
    ptCommission($a, $oid, $q['pay']);
    if (function_exists('insRefAfterBuy')) insRefAfterBuy($accId, $oid, (int)$q['pay']);   // 2.51: thưởng giới thiệu bạn bè
    if (function_exists('ptCoinEarn') && !$external && !$free && $via !== 'coins') ptCoinEarn($accId, $oid, (int)$q['pay']);   // 2.60: tích xu khi thanh toán
    ptNotify($a, 'order', "$label thành công", $via === 'agent' ? 'Đại lý của bạn đã kích hoạt / gia hạn gói.' : ($external ? ($q['pay'] > 0 ? 'Quản trị viên đã kích hoạt gói (đã thanh toán ' . ptMoney($q['pay']) . ').' : 'Quản trị viên đã tặng / kích hoạt gói cho bạn.') : ($free ? 'Kích hoạt từ mã quà tặng.' : 'Đã thanh toán ' . ptMoney($q['pay']) . ' từ số dư ví' . ($q['discount'] ? ' (giảm ' . ptMoney($q['discount']) . ')' : '') . '. Số dư còn ' . ptMoney((int)$a['balance']) . '.')), true, true);
    if ($q['pay'] > 0 && $via !== 'admin') ptAdminTg("🧾 {$a['email']}: $label — " . ptMoney($q['pay']));
    if (function_exists('plugin_action')) {
        try { plugin_action('order.paid.after', ['id' => $oid, 'trade_no' => $no, 'kind' => $q['kind'], 'paid' => $q['pay'], 'plan' => $plan, 'period' => $period, 'account' => $a]); }
        catch (\Throwable $pe) { error_log('[plugin] order.paid.after: ' . $pe->getMessage()); }
    }
    return ['id' => $oid, 'trade_no' => $no, 'kind' => $q['kind'], 'paid' => $q['pay']];
}
function ptCommission(array $a, int $orderId, int $amount, string $orderKind = 'plan'): void {
    if ($amount <= 0 || !$a['invited_by'] || ptCfg('pt_comm_on') !== '1') return;
    $inv = ptAcc((int)$a['invited_by']); if (!$inv) return;
    $orderKind = $orderKind === 'shop' ? 'shop' : 'plan';
    // kiểu hoa hồng như Xboard commission_type: riêng của người mời (1 = mọi đơn, 2 = chỉ đơn đầu), 0 = theo cài đặt chung pt_comm_first
    $ct = (int)($inv['comm_type'] ?? 0); $firstOnly = $ct === 2 || ($ct === 0 && ptCfg('pt_comm_first') === '1');
    if ($firstOnly) { $c = db()->prepare('SELECT COUNT(*) FROM pt_comm_log WHERE from_id = ?'); $c->execute([$a['id']]); if ((int)$c->fetchColumn() > 0) return; }
    // tầng 1 = người mời trực tiếp (tỷ lệ riêng hoặc pt_comm_rate); tầng 2, 3… theo pt_comm_tiers ("5,2")
    $rates = array_merge([$inv['comm_rate'] !== null ? (int)$inv['comm_rate'] : (int)ptCfg('pt_comm_rate')], array_map('intval', array_filter(array_map('trim', explode(',', ptCfg('pt_comm_tiers'))), 'strlen')));
    $delay = max(0, (int)ptCfg('pt_comm_delay')); $seen = [(int)$a['id']];
    foreach (array_slice($rates, 0, 5) as $lv => $rate) {
        if (!$inv || in_array((int)$inv['id'], $seen, true)) break;
        $seen[] = (int)$inv['id'];
        $c = (int)floor($amount * max(0, min(100, $rate)) / 100);
        if ($c > 0) {
            db()->prepare('INSERT INTO pt_comm_log (account_id, from_id, order_id, order_kind, amount, status, available_at, level, created_at) VALUES (?,?,?,?,?,?,?,?,?)')
                ->execute([$inv['id'], $a['id'], $orderId, $orderKind, $c, $delay ? 'pending' : 'done', $delay ? gmdate('Y-m-d H:i:s', time() + $delay * 86400) : null, $lv + 1, lnow()]);
            if (!$delay) db()->prepare('UPDATE pt_accounts SET commission = commission + ? WHERE id = ?')->execute([$c, $inv['id']]);
            ptNotify($inv, 'order', ($delay ? 'Hoa hồng đang chờ ' : 'Bạn nhận được hoa hồng ') . ptMoney($c), ($lv ? 'Từ người được giới thiệu tầng ' . ($lv + 1) . '.' : 'Người bạn giới thiệu vừa thanh toán đơn hàng.') . ($delay ? " Hoa hồng được cộng sau $delay ngày." : ''), false, true);
        }
        $inv = $inv['invited_by'] ? ptAcc((int)$inv['invited_by']) : null;
    }
}

/* ---------- Nạp tiền ---------- */
function ptMethods(): array {
    $list = array_values(array_filter([
        ptCfg('pt_pay_vietqr') === '1' && ptCfg('pt_bank') !== '' && ptCfg('pt_bank_acc') !== '' ? 'vietqr' : null,
        ptCfg('pt_pay_manual') === '1' ? 'manual' : null,
        ptCfg('pt_pay_crypto') === '1' && ptCfg('pt_np_key') !== '' ? 'crypto' : null,
        ptCfg('pt_pay_stripe') === '1' && ptCfg('pt_stripe_sk') !== '' ? 'stripe' : null,
        ptCfg('pt_pay_wallet') === '1' && ptCfg('pt_stripe_sk') !== '' ? 'wallet' : null,   // Apple Pay / Google Pay qua Stripe Checkout
        ptCfg('pt_pay_epay') === '1' && ptCfg('pt_epay_url') !== '' && ptCfg('pt_epay_key') !== '' ? 'epay' : null,
        ptCfg('pt_pay_coinbase') === '1' && ptCfg('pt_cb_key') !== '' ? 'coinbase' : null,
        ptCfg('pt_pay_paypal') === '1' && ptCfg('pt_pp_id') !== '' && ptCfg('pt_pp_secret') !== '' ? 'paypal' : null,
        ptCfg('pt_pay_btcpay') === '1' && ptCfg('pt_btcpay_url') !== '' && ptCfg('pt_btcpay_store') !== '' && ptCfg('pt_btcpay_key') !== '' ? 'btcpay' : null,
        ptCfg('pt_pay_coinpay') === '1' && ptCfg('pt_cp_merchant') !== '' && ptCfg('pt_cp_ipn') !== '' ? 'coinpay' : null,
        ptJpOn() ? 'jangopay' : null,   // 2.7.0
        ptCfg('pt_pay_payos') === '1' && ptCur() === 'VND' && ptCfg('pt_payos_client') !== '' && ptCfg('pt_payos_key') !== '' && ptCfg('pt_payos_checksum') !== '' ? 'payos' : null,
        ptCfg('pt_pay_zalopay') === '1' && ptCur() === 'VND' && ptCfg('pt_zalopay_appid') !== '' && ptCfg('pt_zalopay_key1') !== '' && ptCfg('pt_zalopay_key2') !== '' ? 'zalopay' : null,
        ptCfg('pt_pay_momo') === '1' && ptCur() === 'VND' && ptCfg('pt_momo_partner') !== '' && ptCfg('pt_momo_accesskey') !== '' && ptCfg('pt_momo_secretkey') !== '' ? 'momo' : null,
        ptCfg('pt_pay_nganluong') === '1' && ptCur() === 'VND' && ptCfg('pt_nl_merchant') !== '' && ptCfg('pt_nl_pass') !== '' && ptCfg('pt_nl_email') !== '' ? 'nganluong' : null,
    ]));
    if (function_exists('plugin_filter')) {
        $ext = plugin_filter('available_payment_methods', []);
        if (is_array($ext)) {
            foreach ($ext as $k => $meta) {
                $code = strtolower(is_string($meta['plugin_code'] ?? null) ? $meta['plugin_code'] : (string)$k);
                if ($code !== '' && !in_array($code, $list, true)) $list[] = $code;
            }
        }
    }
    return $list;
}
/** 11.28: phí cổng thanh toán (handling_fee_fixed + handling_fee_percent của Xboard) tính trên số tiền muốn nạp */
function ptFees(): array {
    $j = json_decode(ptCfg('pt_fees'), true); $o = [];
    foreach (is_array($j) ? $j : [] as $m => $f) { $fx = max(0, (int)($f['fixed'] ?? 0)); $pc = max(0, min(50, (float)($f['pct'] ?? 0))); if ($fx || $pc) $o[(string)$m] = ['fixed' => $fx, 'pct' => $pc]; }
    return $o;
}
function ptFee(string $method, int $amount): int { $f = ptFees()[$method] ?? null; return $f ? (int)round($amount * $f['pct'] / 100) + $f['fixed'] : 0; }
function ptTopupOut(array $t): array {
    $r = ['id' => (int)$t['id'], 'code' => $t['code'], 'amount' => (int)$t['amount'], 'fee' => (int)($t['fee'] ?? 0), 'paid' => (int)$t['paid'], 'method' => $t['method'], 'status' => $t['status'],
        'created_at' => iso($t['created_at']), 'paid_at' => iso($t['paid_at']), 'note' => $t['note'], 'pay_url' => $t['status'] === 'pending' ? $t['pay_url'] : null,
        'reported_at' => iso($t['reported_at'] ?? null), 'report_note' => $t['report_note'] ?? null, 'expires_at' => $t['status'] === 'pending' ? ptOrderDeadline($t) : null];
    if ($t['method'] === 'vietqr' && $t['status'] === 'pending') {
        $amt = (int)round((int)$t['amount'] / (10 ** PT_DEC[ptCur()]));
        $r['bank'] = ['bank' => ptBankLabel(ptCfg('pt_bank')), 'acc' => ptCfg('pt_bank_acc'), 'name' => ptAccName(ptCfg('pt_bank_name')), 'content' => $t['code'], 'amount' => $amt,   // 11.38: tên ngân hàng đầy đủ, tên chủ TK viết hoa không dấu
            'qr' => 'https://img.vietqr.io/image/' . rawurlencode(ptBankFind(ptCfg('pt_bank'))['bin'] ?? ptCfg('pt_bank')) . '-' . rawurlencode(ptCfg('pt_bank_acc')) . '-compact2.png?amount=' . $amt . '&addInfo=' . rawurlencode($t['code']) . '&accountName=' . rawurlencode(ptAccName(ptCfg('pt_bank_name')))];
    }
    if ($t['method'] === 'manual' && $t['status'] === 'pending') {
        $r['instructions'] = ptCfg('pt_manual_note');
        // 11.29: STK admin nhận tiền (ngân hàng / ví), ảnh QR riêng hoặc QR VietQR tự tạo khi là mã ngân hàng
        if (ptCfg('pt_manual_acc') !== '') {
            $amt = (int)round((int)$t['amount'] / (10 ** PT_DEC[ptCur()])); $qr = ptAssetUrl('mqr');
            if ($qr === '' && ptCur() === 'VND' && ptBankFind(ptCfg('pt_manual_bank')) && preg_match('/^\d{6,20}$/D', ptCfg('pt_manual_acc')))
                $qr = 'https://img.vietqr.io/image/' . rawurlencode(ptBankFind(ptCfg('pt_manual_bank'))['bin']) . '-' . rawurlencode(ptCfg('pt_manual_acc')) . '-compact2.png?amount=' . $amt . '&addInfo=' . rawurlencode($t['code']) . '&accountName=' . rawurlencode(ptAccName(ptCfg('pt_manual_name')));
            $r['manual'] = ['bank' => ptBankLabel(ptCfg('pt_manual_bank')), 'acc' => ptCfg('pt_manual_acc'), 'name' => ptAccName(ptCfg('pt_manual_name')), 'qr' => $qr, 'content' => $t['code'], 'amount' => $amt];
        }
    }
    return $r;
}
function ptTopupCreate(array $a, int $amount, string $method, ?array $then): array {
    if (!in_array($method, ptMethods(), true)) fail('Phương thức nạp này chưa bật.');
    if ($amount < max(1, (int)ptCfg('pt_topup_min'))) fail('Số tiền nạp tối thiểu là ' . ptMoney(max(1, (int)ptCfg('pt_topup_min'))) . '.');
    if ($amount > 100000000000) fail('Số tiền quá lớn.');
    $pend = db()->prepare("SELECT COUNT(*) FROM pt_topups WHERE account_id = ? AND status = 'pending'"); $pend->execute([$a['id']]);
    if ((int)$pend->fetchColumn() >= 5) fail('Bạn có quá nhiều lệnh nạp đang chờ — huỷ bớt hoặc đợi xác nhận.');
    do { $code = 'SG' . ptRand(8); $c = db()->prepare('SELECT COUNT(*) FROM pt_topups WHERE code = ?'); $c->execute([$code]); } while ((int)$c->fetchColumn());
    $note = $method === 'manual' ? (lstr('note', 300) ?: null) : null;
    $fee = ptFee($method, $amount); $amount += $fee;   // 11.28: amount = số khách phải trả (đã gồm phí); vào ví = đã trả − phí
    db()->prepare('INSERT INTO pt_topups (code, account_id, amount, fee, method, status, then_buy, note, created_at) VALUES (?,?,?,?,?,?,?,?,?)')
        ->execute([$code, $a['id'], $amount, $fee, $method, 'pending', $then ? json_encode($then) : null, $note, lnow()]);
    $id = (int)db()->lastInsertId();
    $url = null;
    if ($method === 'stripe' || $method === 'wallet') {   // wallet = Apple Pay / Google Pay: cùng phiên Stripe Checkout, Stripe tự hiện nút ví khi máy hỗ trợ
        [$st, $raw, $j] = ptHttp('https://api.stripe.com/v1/checkout/sessions', 'POST', http_build_query([
            'mode' => 'payment', 'locale' => 'auto', 'client_reference_id' => $code, 'metadata' => ['code' => $code], 'success_url' => ptUrl('wallet?paid=' . $code), 'cancel_url' => ptUrl('wallet'),
            'line_items' => [['quantity' => 1, 'price_data' => ['currency' => strtolower(ptCur()), 'unit_amount' => $amount, 'product_data' => ['name' => 'Nạp ví ' . ptTitle() . ' (' . $code . ')']]]],
            'customer_email' => $a['email'],
        ]), ['Content-Type: application/x-www-form-urlencoded'], 15, ptCfg('pt_stripe_sk') . ':');
        if ($st >= 300 || empty($j['url'])) { error_log('[vpn] stripe ' . $st . ' ' . mb_substr($raw, 0, 300)); db()->prepare("UPDATE pt_topups SET status = 'failed' WHERE id = ?")->execute([$id]); fail('Không tạo được phiên thanh toán Stripe (' . ($j['error']['message'] ?? $st) . ').', 502); }
        $url = (string)$j['url']; $ext = (string)($j['id'] ?? '');
    } elseif ($method === 'crypto') {
        [$npCur, $npAmt] = ptPayFiat($amount);
        [$st, $raw, $j] = ptHttp('https://api.nowpayments.io/v1/invoice', 'POST', json_encode(['price_amount' => $npAmt, 'price_currency' => strtolower($npCur), 'order_id' => $code,
            'order_description' => 'Nạp ví ' . ptTitle(), 'ipn_callback_url' => ptHookUrl('nowpayments'), 'success_url' => ptUrl('wallet?paid=' . $code), 'cancel_url' => ptUrl('wallet')]),
            ['Content-Type: application/json', 'x-api-key: ' . ptCfg('pt_np_key')], 15);
        if ($st >= 300 || empty($j['invoice_url'])) { error_log('[vpn] nowpayments ' . $st . ' ' . mb_substr($raw, 0, 300)); db()->prepare("UPDATE pt_topups SET status = 'failed' WHERE id = ?")->execute([$id]); fail('Không tạo được hoá đơn crypto (' . ($j['message'] ?? $st) . ').', 502); }
        $url = (string)$j['invoice_url']; $ext = (string)($j['id'] ?? '');
    } elseif (in_array($method, ['epay', 'coinbase', 'paypal', 'btcpay', 'coinpay', 'payos', 'jangopay', 'zalopay', 'momo', 'nganluong'], true)) {
        $row = db()->query('SELECT * FROM pt_topups WHERE id = ' . $id)->fetch();
        try { [$url, $ext] = ptGatewayCreate($method, $row, lstr('sub', 16)); }
        catch (\App\Core\ApiResponse $e) { db()->prepare("UPDATE pt_topups SET status = 'failed' WHERE id = ?")->execute([$id]); throw $e; }
    } elseif ($method === 'manual') ptAdminTg("💳 Lệnh nạp chờ duyệt: {$a['email']} — " . ptMoney($amount) . " ($code)" . ($note ? "\n“{$note}”" : ''));
    if ($url) db()->prepare('UPDATE pt_topups SET pay_url = ?, ext_id = ? WHERE id = ?')->execute([$url, $ext ?? null, $id]);
    $s = db()->prepare('SELECT * FROM pt_topups WHERE id = ?'); $s->execute([$id]);
    return ptTopupOut($s->fetch());
}
function ptHookUrl(string $gw): string {
    return rtrim(vpnSafeOrigin(ptHost()), '/') . '/api/pt/hook/' . $gw;
}
/** 2.0.5 · Danh sách IP "đã được bảo vệ": IP admin nhập (pt_exit_ips) + IP của máy node + đầu kia của đường ra (WireGuard / SOCKS) — giữ 10 phút */
function ptExitIps(): array {
    static $c = null, $at = 0;
    if ($c !== null && time() - $at < 600) return $c;
    $set = [];
    foreach (preg_split('/[\s,;]+/', (string)ptCfg('pt_exit_ips')) as $x) if (filter_var($x, FILTER_VALIDATE_IP)) $set[$x] = 1;
    $hosts = [];
    try { foreach (db()->query('SELECT host FROM px_nodes')->fetchAll(PDO::FETCH_COLUMN) as $h) $hosts[] = (string)$h; } catch (\Throwable $e) {}
    // đầu kia của đường ra: quét các khoá endpoint / server / address trong cấu hình (cả mảng peers của WireGuard)
    $scan = function ($o) use (&$scan, &$hosts) { if (!is_array($o)) return; foreach ($o as $k => $v) { if (is_array($v)) $scan($v); elseif (is_string($v) && in_array($k, ['endpoint', 'server', 'address', 'host'], true)) $hosts[] = preg_replace('/:\d+$/', '', preg_replace('/^\[(.*)\](:\d+)?$/', '$1', $v)); } };
    try { foreach (db()->query('SELECT settings FROM px_outbounds')->fetchAll(PDO::FETCH_COLUMN) as $j) $scan(json_decode((string)$j, true)); } catch (\Throwable $e) {}
    foreach (array_unique(array_filter($hosts)) as $h) {
        $h = trim($h, '[] ');
        if (filter_var($h, FILTER_VALIDATE_IP)) { if (filter_var($h, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) $set[$h] = 1; continue; }
        if (!preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/iD', $h)) continue;
        foreach ((@dns_get_record($h, DNS_A | DNS_AAAA) ?: []) as $r) { if (!empty($r['ip'])) $set[$r['ip']] = 1; if (!empty($r['ipv6'])) $set[$r['ipv6']] = 1; }
    }
    $at = time(); return $c = array_keys($set);
}
/** 2.0.5 · Văn bản pháp lý: admin tự viết (Cài đặt → Pháp lý), trống thì dùng mẫu mặc định có điền tên dịch vụ / email liên hệ */
function ptLegal(string $doc): array {
    $titles = ['terms' => 'Điều khoản dịch vụ', 'privacy' => 'Chính sách quyền riêng tư', 'cookies' => 'Chính sách cookie'];
    $own = trim((string)ptCfg('pt_legal_' . $doc));
    if ($doc === 'terms' && $own === '') $own = trim((string)ptCfg('pt_tos'));
    $site = ptCfg('pt_copyright') ?: ptTitle();
    $mail = ptCfg('pt_legal_email') ?: (ptCfg('pt_smtp_from') ?: '');
    $text = $own !== '' ? $own : strtr((string)(PT_LEGAL_DEF[$doc] ?? ''), ['{site}' => $site, '{email}' => $mail !== '' ? $mail : 'mục Hỗ trợ trong bảng điều khiển', '{host}' => trim(explode(',', (string)ptCfg('pt_landing_hosts'))[0]) ?: (ptHost() ?: ($_SERVER['HTTP_HOST'] ?? ''))]);
    return ['doc' => $doc, 'title' => $titles[$doc], 'text' => $text, 'custom' => $own !== '', 'updated' => ptCfg('pt_legal_updated') ?: null];
}
/** 2.0.4 · Biến động số dư cho khách: dòng nạp tiền không lộ tên cổng / người duyệt ("Nạp tiền CODE (pay2s)" → "Nạp tiền CODE")
 *  + method = phương thức khách đã chọn (vietqr, paypal…) để giao diện hiện logo */
function ptLedgerOut(array $rows, int $acc): array {
    $codes = [];
    foreach ($rows as $l) if ($l['kind'] === 'topup' && preg_match('/^Nạp tiền (\S+)/u', (string)$l['note'], $m)) $codes[$m[1]] = 1;
    $mt = [];
    if ($codes) { $in = implode(',', array_fill(0, count($codes), '?')); $s = db()->prepare("SELECT code, method FROM pt_topups WHERE account_id = ? AND code IN ($in)"); $s->execute(array_merge([$acc], array_keys($codes))); foreach ($s->fetchAll() as $r) $mt[$r['code']] = $r['method']; }
    return array_map(function ($l) use ($mt) {
        $note = (string)$l['note']; $method = null;
        if ($l['kind'] === 'topup' && preg_match('/^Nạp tiền (\S+)(?: \([^)]*\))?(.*)$/uD', $note, $m)) { $note = 'Nạp tiền ' . $m[1] . $m[2]; $method = $mt[$m[1]] ?? null; }
        return ['id' => (int)$l['id'], 'delta' => (int)$l['delta'], 'balance' => (int)$l['balance'], 'kind' => $l['kind'], 'note' => $note, 'method' => $method, 'created_at' => iso($l['created_at'])];
    }, $rows);
}
/** Đánh dấu lệnh nạp đã trả — chỉ cộng tiền 1 lần (UPDATE có điều kiện) rồi tự mua gói nếu khách đã chọn trước */
/** 2.8.0 · Cách nạp được tính là "qua ngân hàng" → phần nạp này rút về ngân hàng được (thẻ / PayPal / crypto / thưởng / tiền nhận chuyển thì không) */
const PT_CASH_METHODS = ['vietqr', 'payos', 'manual'];
function ptCashAdd(int $acc, int $amt): void {
    if ($amt > 0) db()->prepare('UPDATE pt_accounts SET cashable = CASE WHEN cashable + ? > balance THEN balance ELSE cashable + ? END WHERE id = ?')->execute([$amt, $amt, $acc]);
}
function ptTopupPaid(array $t, int $paid, string $by): bool {
    $u = db()->prepare("UPDATE pt_topups SET status = 'paid', paid = ?, paid_at = ? WHERE id = ? AND status IN ('pending','expired')"); $u->execute([$paid, lnow(), $t['id']]);
    if ($u->rowCount() !== 1) return false;
    $fee = (int)($t['fee'] ?? 0); $credit = max(0, $paid - $fee);   // 11.28: trừ phí cổng thanh toán
    ptLedger((int)$t['account_id'], $credit, 'topup', 'Nạp tiền ' . $t['code'] . " ($by)" . ($fee ? ' — phí ' . ptMoney($fee) : ''));
    if (in_array($t['method'] ?? '', PT_CASH_METHODS, true)) ptCashAdd((int)$t['account_id'], $credit);   // 2.8.0: chỉ tiền nạp qua ngân hàng mới rút về được
    try { ptTopupBonus(array_merge($t, ['paid' => $paid]), $credit); } catch (Throwable $e) { error_log('[vpn] pt bonus ' . $e->getMessage()); }   // 2.2.0: thưởng % theo cấp
    $a = ptAcc((int)$t['account_id']); if (!$a) return true;
    ptNotify($a, 'order', 'Đã nạp ' . ptMoney($credit) . ' vào ví', 'Mã nạp ' . $t['code'] . '. Số dư hiện tại ' . ptMoney((int)$a['balance']) . '.');
    if (!str_starts_with($by, 'duyệt bởi')) ptTgPayNotify($t, $paid, $by);   // 11.21: báo thanh toán kiểu Xboard (admin + nhân viên)
    if (function_exists('plugin_action')) {
        try { plugin_action('payment.notify.verified', ['topup' => $t, 'account' => $a, 'paid' => $paid, 'credit' => $credit, 'by' => $by]); }
        catch (\Throwable $pe) { error_log('[plugin] payment.notify.verified: ' . $pe->getMessage()); }
    }
    $then = $t['then_buy'] ? json_decode((string)$t['then_buy'], true) : null;
    if (is_array($then) && !empty($then['plan_id'])) {
        try { ptBuy((int)$a['id'], (int)$then['plan_id'], (string)$then['period'], isset($then['price']) ? 'admin' : 'auto', ($then['coupon'] ?? '') ?: null, false, 1, isset($then['price']) ? (int)$then['price'] : null, false, ($then['currency'] ?? '') ?: null); }
        catch (\App\Core\ApiResponse $e) { ptNotify($a, 'order', 'Chưa mua được gói đã chọn', 'Tiền đã vào ví nhưng chưa mua được gói (' . (json_decode((string)$e->response->getContent(), true)['error'] ?? 'lỗi') . '). Vào mục Gói để mua lại.', false, true); }
        catch (Throwable $e) { error_log('[vpn] pt then_buy ' . $e->getMessage()); }
    }
    return true;
}
const PT_HOOK_GWS = ['sepay', 'casso', 'pay2s', 'stripe', 'nowpayments', 'epay', 'coinbase', 'btcpay', 'payos', 'coinpay', 'jangopay', 'zalopay', 'momo'];
/** 11.37 · Ghi 1 dòng nhật ký webhook */
function ptHookLog(string $gw, int $status, string $reason): void {
    try { db()->prepare('INSERT INTO pt_hooklog (gw, ip, method, status, reason, created_at) VALUES (?,?,?,?,?,?)')
        ->execute([mb_substr($gw, 0, 16), clientIp(), substr((string)($_SERVER['REQUEST_METHOD'] ?? '?'), 0, 8), $status, mb_substr($reason, 0, 120), lnow()]); } catch (Throwable $e) {}
}
/** 11.37 · Danh sách IP được phép gọi webhook của 1 cổng (pt_hook_allow); [] = không giới hạn */
function ptHookAllowFor(string $gw): array {
    $out = [];
    foreach (preg_split('/\r?\n/', ptCfg('pt_hook_allow')) as $l) {
        if (!preg_match('/^\s*([a-z0-9*]+)\s*:\s*(.+)$/iD', $l, $m)) continue;
        if ($m[1] !== '*' && strtolower($m[1]) !== $gw) continue;
        foreach (preg_split('/[\s,]+/', trim($m[2])) as $x) if ($x !== '') $out[] = $x;
    }
    return $out;
}
function ptHookIpOk(string $ip, array $allow): bool {
    foreach ($allow as $n) { if (str_contains($n, '/') ? ipInNet($ip, $n) : @inet_pton($n) !== false && @inet_pton($n) === @inet_pton($ip)) return true; }
    return false;
}
/** 11.37 · Từ chối webhook: ghi nhật ký, đếm lần sai theo IP (10 lần / 10 phút → khoá IP 30 phút, báo Telegram admin) rồi trả lời */
function ptHookDeny(string $gw, string $reason, int $code, array|string $body): never {
    ptHookLog($gw, $code, $reason);
    $ip = clientIp();
    if (!isLoopback($ip) && in_array($reason, ['auth', 'signature', 'unknown_gateway', 'method', 'too_large', 'ip_not_allowed'], true)) {
        try {
            $c = \Illuminate\Support\Facades\Cache::store(); $k = 'pthookbad:' . $ip . ':' . intdiv(time(), 600);
            $c->add($k, 0, 660); $n = (int)$c->increment($k);
            if ($n === 10) { $c->put('pthookblk:' . $ip, 1, 1800); ptHookLog($gw, 429, 'ip_blocked_30m'); if (function_exists('ptAdminTg')) ptAdminTg("🛡 Webhook: IP $ip gửi sai $n lần trong 10 phút (cổng $gw, lỗi $reason) — đã khoá 30 phút."); }
        } catch (Throwable $e) {}
    }
    $GLOBALS['__pthook'] = null;
    if (is_string($body)) throw new \App\Core\ApiResponse(new \Illuminate\Http\Response($body, $code, ['Content-Type' => 'text/plain']));
    throw new \App\Core\ApiResponse(new \Illuminate\Http\JsonResponse($body, $code));
}
/** 11.37 · Trả lời dạng chữ (ePay, CoinPayments) + ghi nhật ký */
function ptHookText(string $m, int $c = 200): never {
    if (!empty($GLOBALS['__pthook'])) { ptHookLog((string)$GLOBALS['__pthook'], $c, implode(' ', array_slice($GLOBALS['__pthook_note'] ?? [], 0, 6)) ?: 'ok'); $GLOBALS['__pthook'] = null; }
    throw new \App\Core\ApiResponse(new \Illuminate\Http\Response($m, $c, ['Content-Type' => 'text/plain']));
}
/** 11.37 · Lớp chặn trước mọi webhook thanh toán: cổng hợp lệ, IP đang bị khoá, giới hạn tần suất, chỉ POST, kích thước, danh sách IP cho phép */
function ptHookGuard(string $gw): void {
    $GLOBALS['__pthook'] = $gw; $GLOBALS['__pthook_note'] = [];
    $ip = clientIp(); $loop = isLoopback($ip);
    if (!in_array($gw, PT_HOOK_GWS, true)) ptHookDeny($gw, 'unknown_gateway', 404, ['error' => 'not found']);
    try { if (!$loop && \Illuminate\Support\Facades\Cache::get('pthookblk:' . $ip)) { $GLOBALS['__pthook'] = null; ptHookLog($gw, 429, 'ip_blocked'); ptHookOut(['error' => 'too many requests'], 429); } } catch (\App\Core\ApiResponse $e) { throw $e; } catch (Throwable $e) {}
    if (!$loop && !\App\Http\Controllers\RestController::rateOk('hook:' . $ip, 120)) { $GLOBALS['__pthook'] = null; ptHookLog($gw, 429, 'rate_limit'); ptHookOut(['error' => 'too many requests'], 429); }
    $m = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($m !== 'POST' && !($gw === 'epay' && $m === 'GET')) ptHookDeny($gw, 'method', 405, ['error' => 'method not allowed']);
    if (strlen((string)request()->getContent()) > 262144 || (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 262144) ptHookDeny($gw, 'too_large', 413, ['error' => 'payload too large']);
    $allow = ptHookAllowFor($gw);
    if ($allow && !ptHookIpOk($ip, $allow)) ptHookDeny($gw, 'ip_not_allowed', 403, ['error' => 'forbidden']);
}
function ptHookOut(array $data, int $code = 200): never {
    if (!empty($GLOBALS['__pthook'])) { ptHookLog((string)$GLOBALS['__pthook'], $code, implode(' ', array_slice($GLOBALS['__pthook_note'] ?? [], 0, 6)) ?: ($code < 300 ? 'ok' : 'error')); $GLOBALS['__pthook'] = null; }
    throw new \App\Core\ApiResponse(new \Illuminate\Http\JsonResponse($data, $code));
}
/** Webhook cổng thanh toán (không cần đăng nhập, xác thực bằng khoá / chữ ký riêng của từng cổng) */
function ptHook(string $gw): never {
    ptHookGuard($gw);   // 11.37
    $raw = (string)request()->getContent(); $j = json_decode($raw, true) ?: [];
    $credit = function (string $content, int $amount, string $ext, string $gwName) {
        $norm = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $content));
        // Nếu nội dung chuyển khoản chứa mã LBxxxxxxxx (lệnh nạp riêng của Bot License) → cộng vào ví riêng của Bot, KHÔNG ghi vào đơn/sổ cái của website!
        if (function_exists('licCreditBankTransfer')) {
            for ($k = 0; ($k = strpos($norm, 'LB', $k)) !== false; $k++) {
                $lb = substr($norm, $k, 10);
                if (preg_match('/^LB[A-HJ-NP-Z2-9]{8}$/D', $lb) && licCreditBankTransfer($lb, $amount, $ext, $gwName)) {
                    $GLOBALS['__pthook_note'][] = 'lic_ok:' . $lb;
                    return 'ok';
                }
            }
        }
        // nội dung chuyển khoản bị ngân hàng chèn thêm chữ → thử mọi đoạn "SG + 8 ký tự", lấy đoạn trùng một lệnh nạp
        $code = null; $t = null;
        for ($i = 0; ($i = strpos($norm, 'SG', $i)) !== false; $i++) {
            $cand = substr($norm, $i, 10); if (!preg_match('/^SG[A-HJ-NP-Z2-9]{8}$/D', $cand)) continue;
            $s = db()->prepare('SELECT * FROM pt_topups WHERE code = ?'); $s->execute([$cand]); if ($t = $s->fetch()) { $code = $cand; break; }
        }
        try { db()->prepare('INSERT INTO pt_paylog (gw, ext_id, code, amount, content, created_at) VALUES (?,?,?,?,?,?)')->execute([$gwName, mb_substr($ext, 0, 160), $code, $amount, mb_substr($content, 0, 300), lnow()]); }
        catch (PDOException $e) { $GLOBALS['__pthook_note'][] = 'dup'; return 'dup'; }   // đã xử lý giao dịch này
        $logId = (int)db()->lastInsertId();
        if (!$t || $amount <= 0) { $GLOBALS['__pthook_note'][] = 'nomatch'; return 'nomatch'; }
        $GLOBALS['__pthook_note'][] = 'ok:' . $code;
        db()->prepare('UPDATE pt_paylog SET topup_id = ? WHERE id = ?')->execute([$t['id'], $logId]);
        $minor = $amount * (10 ** PT_DEC[ptCur()]);
        if (!ptTopupPaid($t, $minor, $gwName)) {   // lệnh đã trả trước đó: chuyển khoản lặp → vẫn cộng vào ví cho khách
            ptLedger((int)$t['account_id'], $minor, 'topup', 'Chuyển khoản thêm theo mã ' . $code . " ($gwName)");
            ptCashAdd((int)$t['account_id'], $minor);
        }
        return 'ok';
    };
    switch ($gw) {
    case 'sepay':
        $key = ptCfg('pt_sepay_key'); $h = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
        if ($key === '' || !hash_equals('apikey ' . strtolower($key), strtolower(trim($h)))) ptHookDeny($gw, 'auth', 401, ['success' => false]);
        if (($j['transferType'] ?? '') !== 'in') ptHookOut(['success' => true]);
        $credit((string)($j['content'] ?? '') . ' ' . (string)($j['code'] ?? ''), (int)($j['transferAmount'] ?? 0), (string)($j['id'] ?? $j['referenceCode'] ?? md5($raw)), 'sepay');
        ptHookOut(['success' => true]);
    case 'casso':
        // V1: header "secure-token" = Key bảo mật · V2 (11.33.2, Casso khuyên dùng): "X-Casso-Signature: t=<ms>,v1=<hex>"
        //   = HMAC-SHA512(key, "<t>.<JSON data, khoá sắp xếp a→z đệ quy>")
        $tok = ptCfg('pt_casso_token'); $sig = (string)($_SERVER['HTTP_X_CASSO_SIGNATURE'] ?? '');
        if ($tok === '') ptHookDeny($gw, 'auth', 401, ['error' => 1, 'success' => false]);
        if ($sig !== '') {
            if (!preg_match('/t=(\d+),\s*v1=([a-f0-9]+)/i', $sig, $sm)) ptHookDeny($gw, 'signature', 401, ['error' => 1, 'success' => false]);
            if (abs(time() - (int)((int)$sm[1] / 1000)) > 86400) ptHookDeny($gw, 'signature', 401, ['error' => 1, 'success' => false]);   // 11.37: chữ ký quá cũ (chống phát lại)
            $sort = function ($v) use (&$sort) { if (!is_array($v)) return $v; if (array_is_list($v)) return array_map($sort, $v); ksort($v, SORT_STRING); return array_map($sort, $v); };
            $msg = $sm[1] . '.' . json_encode($sort($j['data'] ?? []), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (!hash_equals(hash_hmac('sha512', $msg, $tok), strtolower($sm[2]))) ptHookDeny($gw, 'signature', 401, ['error' => 1, 'success' => false]);
        } elseif (!hash_equals($tok, (string)($_SERVER['HTTP_SECURE_TOKEN'] ?? ''))) ptHookDeny($gw, 'auth', 401, ['error' => 1, 'success' => false]);
        $rows = isset($j['data'][0]) ? $j['data'] : (isset($j['data']) && is_array($j['data']) ? [$j['data']] : []);
        foreach ($rows as $r) if ((int)($r['amount'] ?? 0) > 0) $credit((string)($r['description'] ?? ''), (int)$r['amount'], (string)($r['tid'] ?? $r['reference'] ?? $r['id'] ?? md5(json_encode($r))), 'casso');
        ptHookOut(['error' => 0, 'success' => true]);   // success: Casso bật "Strict mode" cần trường này
    case 'pay2s':
        // 11.36 · Pay2S webhook (developer.pay2s.vn/docs/webhook/tai-lieu-ky-thuat): "Authorization: Bearer <token hiện 1 lần khi tạo hook>",
        //   body {"transactions":[{id, gateway, transactionDate, accountNumber, content, transferType:"IN", transferAmount, checksum, paymentCode?, extraData?…}]}
        //   ACK bắt buộc: HTTP 2xx + {"success": true}; Pay2S gửi lại sau 60 giây nếu không ACK → chống trùng theo id/checksum (pt_paylog unique)
        $tok = ptCfg('pt_pay2s_token'); $h = trim((string)($_SERVER['HTTP_AUTHORIZATION'] ?? ''));
        if ($tok === '' || !preg_match('/^Bearer\s+(.+)$/iD', $h, $bm)) ptHookDeny($gw, 'auth', 401, ['success' => false, 'message' => 'unauthorized']);
        if (!hash_equals($tok, trim($bm[1]))) ptHookDeny($gw, 'auth', 403, ['success' => false, 'message' => 'forbidden']);
        $rows = isset($j['transactions']) && is_array($j['transactions']) ? $j['transactions'] : (isset($j['transferAmount']) ? [$j] : []);
        foreach ($rows as $r) {
            if (!is_array($r) || strtoupper((string)($r['transferType'] ?? 'IN')) !== 'IN') continue;
            $amt = (int)round((float)($r['transferAmount'] ?? 0)); if ($amt <= 0) continue;
            // memo: nội dung CK + mã thanh toán Pay2S tách sẵn (paymentCode) + số hoá đơn — mã SGxxxxxxxx nằm ở đâu cũng nhận
            $memo = trim((string)($r['content'] ?? '') . ' ' . (string)($r['paymentCode'] ?? '') . ' ' . (string)($r['billNumber'] ?? ''));
            $ext = (string)($r['id'] ?? '') !== '' ? 'id:' . $r['id'] : 'ck:' . ((string)($r['checksum'] ?? '') ?: md5(json_encode($r)));
            $credit($memo, $amt, $ext, 'pay2s');
        }
        ptHookOut(['success' => true]);
    case 'stripe':
        $sec = ptCfg('pt_stripe_whsec'); $sig = (string)($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '');
        $parts = []; foreach (explode(',', $sig) as $p) { [$k, $v] = array_pad(explode('=', trim($p), 2), 2, ''); $parts[$k][] = $v; }
        $ts = (int)($parts['t'][0] ?? 0); $ok = false;
        foreach ($parts['v1'] ?? [] as $v) if (hash_equals(hash_hmac('sha256', $ts . '.' . $raw, $sec), $v)) $ok = true;
        if ($sec === '' || !$ok || abs(time() - $ts) > 600) ptHookDeny($gw, 'signature', 400, ['error' => 'bad signature']);
        $o = $j['data']['object'] ?? [];
        if (in_array($j['type'] ?? '', ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true) && ($o['payment_status'] ?? '') === 'paid') {
            $code = (string)($o['client_reference_id'] ?? $o['metadata']['code'] ?? '');
            $s = db()->prepare("SELECT * FROM pt_topups WHERE code = ? AND method IN ('stripe', 'wallet')"); $s->execute([$code]); $t = $s->fetch();
            if ($t && strtolower((string)($o['currency'] ?? '')) === strtolower(ptCur())) {
                try { db()->prepare('INSERT INTO pt_paylog (gw, ext_id, code, amount, topup_id, created_at) VALUES (?,?,?,?,?,?)')->execute(['stripe', (string)($o['id'] ?? ''), $code, (int)($o['amount_total'] ?? 0), $t['id'], lnow()]); ptTopupPaid($t, (int)($o['amount_total'] ?? 0), 'stripe'); } catch (PDOException $e) {}
            }
        }
        ptHookOut(['received' => true]);
    case 'nowpayments':
        $sec = ptCfg('pt_np_ipn'); $sig = strtolower((string)($_SERVER['HTTP_X_NOWPAYMENTS_SIG'] ?? ''));
        $sort = function ($v) use (&$sort) { if (!is_array($v)) return $v; ksort($v); return array_map($sort, $v); };
        $calc = hash_hmac('sha512', json_encode($sort($j), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $sec);
        if ($sec === '' || !hash_equals($calc, $sig)) ptHookDeny($gw, 'signature', 400, ['error' => 'bad signature']);
        if (($j['payment_status'] ?? '') === 'finished') {
            $code = (string)($j['order_id'] ?? '');
            if (str_starts_with($code, 'LB') && function_exists('licCreditByCode')) {
                licCreditByCode($code, (string)($j['payment_id'] ?? ''), 'nowpayments');
                ptHookOut(['ok' => true]);
            }
            $s = db()->prepare("SELECT * FROM pt_topups WHERE code = ? AND method = 'crypto'"); $s->execute([$code]); $t = $s->fetch();
            if ($t) { try { db()->prepare('INSERT INTO pt_paylog (gw, ext_id, code, amount, topup_id, created_at) VALUES (?,?,?,?,?,?)')->execute(['nowpayments', (string)($j['payment_id'] ?? ''), $code, (int)$t['amount'], $t['id'], lnow()]); ptTopupPaid($t, (int)$t['amount'], 'crypto'); } catch (PDOException $e) {} }
        }
        ptHookOut(['ok' => true]);
    case 'epay':
        $p = array_diff_key(array_merge($_POST, $_GET, is_array($j) ? $j : []), ['gw' => 1]);
        $txt = fn(string $m, int $c = 200) => ptHookText($m, $c);
        if (ptCfg('pt_epay_key') === '' || !hash_equals(ptEpaySign($p), strtolower((string)($p['sign'] ?? ''))) || (string)($p['pid'] ?? '') !== ptCfg('pt_epay_pid')) ptHookDeny($gw, 'signature', 400, 'fail');
        if (($p['trade_status'] ?? '') === 'TRADE_SUCCESS') {
            $s = db()->prepare("SELECT * FROM pt_topups WHERE code = ? AND method = 'epay'"); $s->execute([(string)($p['out_trade_no'] ?? '')]); $t = $s->fetch();
            $want = round((int)($t['amount'] ?? 0) / (10 ** PT_DEC[ptCur()]) / max(0.000001, ptEpayRate()), 2);
            if ($t && (float)($p['money'] ?? 0) + 0.01 >= $want) { try { db()->prepare('INSERT INTO pt_paylog (gw, ext_id, code, amount, topup_id, created_at) VALUES (?,?,?,?,?,?)')->execute(['epay', (string)($p['trade_no'] ?? $p['out_trade_no']), $t['code'], (int)$t['amount'], $t['id'], lnow()]); ptTopupPaid($t, (int)$t['amount'], 'epay'); } catch (PDOException $e) {} }
        }
        $txt('success');
    case 'coinbase':
        $sec = ptCfg('pt_cb_secret'); $sig = (string)($_SERVER['HTTP_X_CC_WEBHOOK_SIGNATURE'] ?? '');
        if ($sec === '' || !hash_equals(hash_hmac('sha256', $raw, $sec), $sig)) ptHookDeny($gw, 'signature', 400, ['error' => 'bad signature']);
        $ev = $j['event'] ?? [];
        if (in_array($ev['type'] ?? '', ['charge:confirmed', 'charge:resolved'], true)) {
            $code = (string)($ev['data']['metadata']['code'] ?? '');
            if (str_starts_with($code, 'LB') && function_exists('licCreditByCode')) {
                licCreditByCode($code, (string)($ev['data']['code'] ?? $ev['id'] ?? ''), 'coinbase');
                ptHookOut(['ok' => true]);
            }
            $s = db()->prepare("SELECT * FROM pt_topups WHERE code = ? AND method = 'coinbase'"); $s->execute([$code]); $t = $s->fetch();
            if ($t) { try { db()->prepare('INSERT INTO pt_paylog (gw, ext_id, code, amount, topup_id, created_at) VALUES (?,?,?,?,?,?)')->execute(['coinbase', (string)($ev['data']['code'] ?? $ev['id'] ?? ''), $code, (int)$t['amount'], $t['id'], lnow()]); ptTopupPaid($t, (int)$t['amount'], 'coinbase'); } catch (PDOException $e) {} }
        }
        ptHookOut(['ok' => true]);
    case 'btcpay':   // 11.28: như plugin Btcpay của Xboard — kiểm chữ ký BTCPay-Sig rồi hỏi lại hoá đơn qua API (không tin dữ liệu webhook)
        $sec = ptCfg('pt_btcpay_whsec'); $sig = (string)($_SERVER['HTTP_BTCPAY_SIG'] ?? '');
        if ($sec === '' || !hash_equals('sha256=' . hash_hmac('sha256', $raw, $sec), $sig)) ptHookDeny($gw, 'signature', 400, ['error' => 'bad signature']);
        $inv = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($j['invoiceId'] ?? ''));
        if ($inv !== '' && in_array($j['type'] ?? '', ['InvoiceSettled', 'InvoicePaymentSettled', 'InvoiceReceivedPayment'], true)) {
            [$st, , $d] = ptHttp(ptBtcpayBase() . 'api/v1/stores/' . rawurlencode(ptCfg('pt_btcpay_store')) . '/invoices/' . $inv, 'GET', null, ['Authorization: token ' . ptCfg('pt_btcpay_key')], 15);
            $code = (string)($d['metadata']['orderId'] ?? '');
            if ($st === 200 && ($d['status'] ?? '') === 'Settled' && $code !== '') {
                $s = db()->prepare("SELECT * FROM pt_topups WHERE code = ? AND method = 'btcpay'"); $s->execute([$code]); $t = $s->fetch();
                if ($t) { try { db()->prepare('INSERT INTO pt_paylog (gw, ext_id, code, amount, topup_id, created_at) VALUES (?,?,?,?,?,?)')->execute(['btcpay', $inv, $code, (int)$t['amount'], $t['id'], lnow()]); ptTopupPaid($t, (int)$t['amount'], 'btcpay'); } catch (PDOException $e) {} }
            }
        }
        ptHookOut(['ok' => true]);
    case 'payos':   // 11.34: payOS — chữ ký HMAC-SHA256(checksumKey, data sắp khoá a→z "k=v&…") như SDK chính thức; code "00" = đã trả
        if (ptCfg('pt_payos_checksum') === '' || !is_array($j['data'] ?? null) || !is_string($j['signature'] ?? null) || !hash_equals(ptPayosSign($j['data']), strtolower($j['signature']))) ptHookDeny($gw, 'signature', 400, ['success' => false]);
        $d = $j['data'];
        if ((string)($d['code'] ?? $j['code'] ?? '') === '00') {
            $s = db()->prepare("SELECT * FROM pt_topups WHERE ext_id = ? AND method = 'payos'"); $s->execute([(string)($d['orderCode'] ?? '')]); $t = $s->fetch();
            if ($t && (int)($d['amount'] ?? 0) >= (int)round((int)$t['amount'] / (10 ** PT_DEC[ptCur()]))) {
                try { db()->prepare('INSERT INTO pt_paylog (gw, ext_id, code, amount, topup_id, created_at) VALUES (?,?,?,?,?,?)')->execute(['payos', mb_substr((string)($d['reference'] ?? $d['orderCode']), 0, 160), $t['code'], (int)$t['amount'], $t['id'], lnow()]); ptTopupPaid($t, (int)$t['amount'], 'payos'); } catch (PDOException $e) {}
            }
        }
        ptHookOut(['success' => true]);   // gồm cả lần gọi thử khi xác nhận webhook (orderCode 123)
    case 'zalopay':   // ZaloPay callback: body {data, mac}; mac = HMAC-SHA256(key2, data); return_code 1 = ack
        $key2 = ptCfg('pt_zalopay_key2');
        if ($key2 === '' || !is_string($j['data'] ?? null) || !is_string($j['mac'] ?? null)
            || !hash_equals(hash_hmac('sha256', $j['data'], $key2), (string)$j['mac'])) {
            ptHookDeny($gw, 'signature', 200, ['return_code' => -1, 'return_message' => 'mac not equal']);
        }
        $d = json_decode((string)$j['data'], true);
        if (is_array($d)) {
            $s = db()->prepare("SELECT * FROM pt_topups WHERE ext_id = ? AND method = 'zalopay'"); $s->execute([(string)($d['app_trans_id'] ?? '')]); $t = $s->fetch();
            if ($t && (int)($d['amount'] ?? 0) >= (int)round((int)$t['amount'] / (10 ** PT_DEC[ptCur()]))) {
                try { db()->prepare('INSERT INTO pt_paylog (gw, ext_id, code, amount, topup_id, created_at) VALUES (?,?,?,?,?,?)')->execute(['zalopay', mb_substr((string)($d['zp_trans_id'] ?? ''), 0, 160), $t['code'], (int)$t['amount'], $t['id'], lnow()]); ptTopupPaid($t, (int)$t['amount'], 'zalopay'); } catch (PDOException $e) {}
            }
        }
        ptHookOut(['return_code' => 1, 'return_message' => 'success']);
    case 'momo':   // MoMo IPN: chữ ký HMAC-SHA256(secretKey) trên chuỗi khoá cố định; resultCode 0 = đã trả
        $sec = ptCfg('pt_momo_secretkey'); $akey = ptCfg('pt_momo_accesskey');
        if ($sec === '' || !is_string($j['signature'] ?? null)) ptHookDeny($gw, 'signature', 204, '');
        $raw2 = 'accessKey=' . $akey
            . '&amount=' . (string)($j['amount'] ?? '')
            . '&extraData=' . (string)($j['extraData'] ?? '')
            . '&message=' . (string)($j['message'] ?? '')
            . '&orderId=' . (string)($j['orderId'] ?? '')
            . '&orderInfo=' . (string)($j['orderInfo'] ?? '')
            . '&orderType=' . (string)($j['orderType'] ?? '')
            . '&partnerCode=' . (string)($j['partnerCode'] ?? '')
            . '&payType=' . (string)($j['payType'] ?? '')
            . '&requestId=' . (string)($j['requestId'] ?? '')
            . '&responseTime=' . (string)($j['responseTime'] ?? '')
            . '&resultCode=' . (string)($j['resultCode'] ?? '')
            . '&transId=' . (string)($j['transId'] ?? '');
        if (!hash_equals(hash_hmac('sha256', $raw2, $sec), (string)$j['signature'])) ptHookDeny($gw, 'signature', 204, '');
        if ((int)($j['resultCode'] ?? -1) === 0) {
            $s = db()->prepare("SELECT * FROM pt_topups WHERE ext_id = ? AND method = 'momo'"); $s->execute([(string)($j['orderId'] ?? '')]); $t = $s->fetch();
            if ($t && (int)($j['amount'] ?? 0) >= (int)round((int)$t['amount'] / (10 ** PT_DEC[ptCur()]))) {
                try { db()->prepare('INSERT INTO pt_paylog (gw, ext_id, code, amount, topup_id, created_at) VALUES (?,?,?,?,?,?)')->execute(['momo', mb_substr((string)($j['transId'] ?? ''), 0, 160), $t['code'], (int)$t['amount'], $t['id'], lnow()]); ptTopupPaid($t, (int)$t['amount'], 'momo'); } catch (PDOException $e) {}
            }
        }
        ptHookText('', 204);
    case 'jangopay':   // 2.7.0: phong bì mã hoá RSA-OAEP + AES-GCM, xác minh lại qua API (portal_jangopay.php)
        ptJpHook($raw);
    case 'coinpay':   // 11.28: CoinPayments IPN — HMAC-SHA512 của thân yêu cầu (header HMAC) + đúng merchant + đủ tiền
        $txt = fn(string $m, int $c = 200) => ptHookText($m, $c);
        $sec = ptCfg('pt_cp_ipn'); $p = $_POST ?: (function () use ($raw) { parse_str($raw, $o); return $o; })();
        if ($sec === '' || !hash_equals(hash_hmac('sha512', $raw, $sec), strtolower((string)($_SERVER['HTTP_HMAC'] ?? ''))) || (string)($p['merchant'] ?? '') !== ptCfg('pt_cp_merchant')) ptHookDeny($gw, 'signature', 400, 'bad hmac');
        $stt = (int)($p['status'] ?? 0);
        if ($stt >= 100 || $stt === 2) {
            $s = db()->prepare("SELECT * FROM pt_topups WHERE code = ? AND method = 'coinpay'"); $s->execute([(string)($p['item_number'] ?? '')]); $t = $s->fetch();
            $want = $t ? ptPayFiat((int)$t['amount']) : null;
            if ($t && strtoupper((string)($p['currency1'] ?? '')) === $want[0] && (float)($p['amount1'] ?? 0) + 0.01 >= $want[1]) {
                try { db()->prepare('INSERT INTO pt_paylog (gw, ext_id, code, amount, topup_id, created_at) VALUES (?,?,?,?,?,?)')->execute(['coinpay', mb_substr((string)($p['txn_id'] ?? ''), 0, 160), $t['code'], (int)$t['amount'], $t['id'], lnow()]); ptTopupPaid($t, (int)$t['amount'], 'coinpayments'); } catch (PDOException $e) {}
            }
        }
        $txt('IPN OK');
    }
    ptHookDeny($gw, 'unknown_gateway', 404, ['error' => 'unknown gateway']);
}

/* ---------- Telegram ---------- */
function ptTgCheck(array $d): array {
    $tok = ptCfg('pt_tg_token'); if ($tok === '') fail('Chưa bật đăng nhập Telegram.', 400);
    $hash = (string)($d['hash'] ?? ''); $f = [];
    foreach (['id', 'first_name', 'last_name', 'username', 'photo_url', 'auth_date'] as $k) if (isset($d[$k]) && $d[$k] !== '') $f[$k] = (string)$d[$k];
    ksort($f); $chk = implode("\n", array_map(fn($k, $v) => "$k=$v", array_keys($f), $f));
    if ($hash === '' || !hash_equals(hash_hmac('sha256', $chk, hash('sha256', $tok, true)), $hash)) fail('Dữ liệu Telegram không hợp lệ.', 400);
    if ((int)($f['auth_date'] ?? 0) < time() - 86400) fail('Phiên Telegram đã cũ — bấm lại nút Telegram.', 400);
    return ['id' => (string)$f['id'], 'name' => mb_substr(trim(($f['first_name'] ?? '') . ' ' . ($f['last_name'] ?? '')) ?: ($f['username'] ?? ''), 0, 64)];
}
function ptTgHook(string $secret): never {
    $s = ptCfg('pt_tg_secret');
    if ($s === '' || !hash_equals($s, $secret) || !hash_equals($s, (string)($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? ''))) ptHookOut(['ok' => false], 403);
    $j = json_decode((string)request()->getContent(), true) ?: [];
    try { ptTgBot($j); }   // 11.21: xử lý lệnh như plugin Telegram của Xboard (portal2.php)
    catch (\App\Core\ApiResponse $e) { throw $e; }
    catch (\Throwable $e) { error_log('[vpn] tg bot ' . $e->getMessage()); $c = (string)($j['message']['chat']['id'] ?? ''); if ($c !== '') ptTgApi('sendMessage', ['chat_id' => $c, 'text' => 'Hệ thống đang bận, vui lòng thử lại sau']); }
    ptHookOut(['ok' => true]);
}

/* ---------- Việc định kỳ (mỗi giờ, từ tickJobs) ---------- */
/** 11.35 · Hạn thanh toán của một đơn (ISO) — như Xboard: tạo quá pt_order_timeout phút mà chưa trả thì tự huỷ.
    Khách đã bấm "Tôi đã thanh toán" → chờ admin thêm pt_order_report_wait giờ tính từ lúc báo. null = không tự huỷ. */
function ptOrderDeadline(array $t): ?string {
    if (!empty($t['reported_at'])) { $h = (int)ptCfg('pt_order_report_wait'); return $h > 0 ? gmdate('Y-m-d\TH:i:s\Z', strtotime($t['reported_at'] . ' UTC') + $h * 3600) : null; }
    $m = (int)ptCfg('pt_order_timeout'); return $m > 0 ? gmdate('Y-m-d\TH:i:s\Z', strtotime($t['created_at'] . ' UTC') + $m * 60) : null;
}
/** 11.35 · Chạy mỗi phút (tickJobs): huỷ đơn chờ quá hạn → 'expired' (tiền chuyển muộn vẫn được cộng vào ví nhờ ptTopupPaid nhận cả 'expired') */
/** Huỷ 1 đơn nạp tiền quá hạn (nếu còn chờ) + báo khách. Trả true nếu đã huỷ */
function ptTopupExpireOne(int $id): bool {
    $s = db()->prepare("SELECT * FROM pt_topups WHERE id = ? AND status = 'pending'"); $s->execute([$id]); $t = $s->fetch(); if (!$t) return false;
    $u = db()->prepare("UPDATE pt_topups SET status = 'expired' WHERE id = ? AND status = 'pending'"); $u->execute([$id]);
    if ($u->rowCount() !== 1) return false;
    if ($a = ptAcc((int)$t['account_id'])) ptNotify($a, 'order', 'Đơn ' . $t['code'] . ' đã tự huỷ', 'Quá hạn thanh toán nên đơn ' . ptMoney((int)$t['amount']) . ' đã được huỷ. Nếu bạn đã chuyển tiền, hệ thống vẫn cộng vào ví khi nhận được — hoặc liên hệ hỗ trợ kèm mã đơn.', false, true);
    return true;
}
function ptOrderExpire(): array {
    try {
        if (!ptOn()) return [];
        $now = time(); $m = (int)ptCfg('pt_order_timeout'); $h = (int)ptCfg('pt_order_report_wait'); $w = []; $args = [];
        if ($m > 0) { $w[] = '(reported_at IS NULL AND created_at < ?)'; $args[] = gmdate('Y-m-d H:i:s', $now - $m * 60); }
        if ($h > 0) { $w[] = '(reported_at IS NOT NULL AND reported_at < ?)'; $args[] = gmdate('Y-m-d H:i:s', $now - $h * 3600); }
        if (!$w) return [];
        $s = db()->prepare("SELECT id FROM pt_topups WHERE status = 'pending' AND (" . implode(' OR ', $w) . ') LIMIT 200'); $s->execute($args); $n = 0;
        // 2.0.1: có Horizon → mỗi đơn một OrderHandleJob (queue order_handle, như Xboard CheckOrder), không thì xử lý ngay
        foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $id) {
            if (vpnQueue()) { try { dispatch(new \App\Jobs\OrderHandleJob((int)$id)); $n++; continue; } catch (\Throwable $e) {} }
            if (ptTopupExpireOne((int)$id)) $n++;
        }
        return $n ? ["pt_order_expire:$n"] : [];
    } catch (Throwable $e) { error_log('[vpn] ptOrderExpire ' . $e->getMessage()); return []; }
}
function ptTick(): array {
    $done = [];
    try {
        if (!ptOn()) return [];
        $now = time(); $days = array_filter(array_map('intval', explode(',', ptCfg('pt_remind_days')))); $pcts = array_filter(array_map('intval', explode(',', ptCfg('pt_traffic_pcts'))));
        $rows = db()->query('SELECT a.*, u.expired_at AS u_exp, u.transfer_enable AS u_te, u.u AS u_u, u.d AS u_d, u.last_reset_at AS u_lr, u.enabled AS u_en FROM pt_accounts a JOIN px_users u ON u.id = a.px_user_id WHERE a.status = \'active\' AND a.plan_id IS NOT NULL')->fetchAll();
        foreach ($rows as $a) {
            $st = json_decode((string)$a['remind_state'], true) ?: []; $ch = false;
            $exp = $a['u_exp'] ? strtotime($a['u_exp'] . ' UTC') : null;
            // tự gia hạn: còn < 24 giờ (hoặc vừa hết trong 3 ngày) và đủ số dư
            if ($a['auto_renew'] && $exp && $exp - $now < 86400 && $exp - $now > -3 * 86400 && $a['last_period'] && $a['last_period'] !== 'onetime') {
                $key = 'ar:' . $a['u_exp'];
                if (empty($st[$key])) {
                    try { ptBuy((int)$a['id'], (int)$a['plan_id'], (string)$a['last_period'], 'auto'); $done[] = 'pt_renew:' . $a['id']; $st = []; $ch = true; $exp = null; }
                    catch (\App\Core\ApiResponse $e) {
                        $err = json_decode((string)$e->response->getContent(), true)['error'] ?? 'lỗi';
                        ptNotify($a, 'expire', 'Không tự gia hạn được gói', $err . ' Nạp thêm tiền để gói không bị gián đoạn.'); $st[$key] = 1; $ch = true;
                    }
                }
            }
            if ($exp && $a['remind_expire']) foreach ($days as $d) {
                $left = $exp - $now; $key = "e$d:" . $a['u_exp'];
                if ($left > 0 && $left <= $d * 86400 && empty($st[$key])) {
                    (function_exists('insRemindNotify') ? 'insRemindNotify' : 'ptNotify')($a, 'expire', 'Gói sắp hết hạn', 'Gói của bạn hết hạn lúc ' . gmdate('H:i d/m/Y', $exp) . ' (UTC), còn khoảng ' . max(1, (int)ceil($left / 86400)) . ' ngày.' . ($a['auto_renew'] ? ' Gói sẽ tự gia hạn nếu đủ số dư.' : ' Gia hạn để không bị gián đoạn.'));
                    foreach ($days as $d2) if ($d2 >= $d) $st["e$d2:" . $a['u_exp']] = 1;
                    $ch = true; break;
                }
            }
            $te = (int)$a['u_te'];
            if ($te > 0 && $a['remind_traffic']) { rsort($pcts); foreach ($pcts as $p) {
                $key = "t$p:" . ($a['u_lr'] ?: $a['period_start']);
                if (($a['u_u'] + $a['u_d']) >= $te * $p / 100 && empty($st[$key])) {
                    (function_exists('insRemindNotify') ? 'insRemindNotify' : 'ptNotify')($a, 'traffic', "Đã dùng $p% lưu lượng", 'Đã dùng ' . ptGb((int)$a['u_u'] + (int)$a['u_d']) . ' / ' . ptGb($te) . '. Mua thêm lưu lượng hoặc đổi gói nếu cần.');
                    foreach ($pcts as $p2) if ($p2 <= $p) $st["t$p2:" . ($a['u_lr'] ?: $a['period_start'])] = 1;
                    $ch = true; break;
                }
            } }
            if ($ch) { if (count($st) > 40) $st = array_slice($st, -20, null, true); db()->prepare('UPDATE pt_accounts SET remind_state = ? WHERE id = ?')->execute([json_encode($st), $a['id']]); }
        }
        $done = array_merge($done, ptCommRelease());
        // 11.28: tự đóng ticket đã trả lời mà khách không phản hồi sau N giờ (CheckTicket của Xboard; 0 = tắt)
        if (($h = (int)ptCfg('pt_ticket_autoclose')) > 0) {
            $c = db()->prepare("UPDATE pt_tickets SET status = 'closed' WHERE status = 'answered' AND last_from = 'admin' AND updated_at < ?"); $c->execute([gmdate('Y-m-d H:i:s', $now - $h * 3600)]);
            if ($c->rowCount()) $done[] = 'pt_ticket_close:' . $c->rowCount();
        }
        db()->prepare('DELETE FROM pt_hooklog WHERE created_at < ?')->execute([gmdate('Y-m-d H:i:s', $now - 30 * 86400)]);   // 11.37
        db()->prepare('DELETE FROM pt_otp WHERE expires_at < ?')->execute([lnow()]);
        db()->prepare('DELETE FROM pt_tg_bind WHERE expires_at < ?')->execute([lnow()]);
        db()->prepare('DELETE FROM pt_sessions WHERE (revoked_at IS NOT NULL AND revoked_at < ?) OR last_seen < ?')->execute([gmdate('Y-m-d H:i:s', $now - 30 * 86400), gmdate('Y-m-d H:i:s', $now - 90 * 86400)]);
    } catch (Throwable $e) { error_log('[vpn] ptTick ' . $e->getMessage()); }
    return $done;
}

/* ======================= Thao tác của khách ======================= */
/** 11.39 · Tên miền trang giới thiệu (landing) — vd "levals.org, www.levals.org" */
function ptLandingHosts(): array { return array_values(array_filter(array_map(fn($x) => strtolower(trim(preg_replace('#^https?://|/.*$#', '', $x))), explode(',', ptCfg('pt_landing_hosts'))))); }
/** Địa chỉ cổng khách để chuyển sang từ trang giới thiệu (https; máy thử http có cổng → giữ http + cổng) */
function ptDashUrl(): string {
    $cur = (string)($_SERVER['HTTP_HOST'] ?? ''); $https = ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    if (!$https && preg_match('/:(\d+)$/', $cur, $m)) return 'http://' . ptHost() . ':' . $m[1];
    return 'https://' . ptHost();
}
function ptLandingUrl(): string {
    $cur = (string)($_SERVER['HTTP_HOST'] ?? ''); $https = ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    $h = ptLandingHosts()[0] ?? '';
    if (!$https && preg_match('/:(\d+)$/', $cur, $m)) return 'http://' . $h . ':' . $m[1];
    return 'https://' . $h;
}
function ptIsLanding(): bool { $h = strtolower(preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? ''))); return $h !== '' && ptHost() !== '' && $h !== ptHost() && in_array($h, ptLandingHosts(), true); }
/** Dữ liệu cho trang giới thiệu: chữ do admin đặt, câu hỏi thường gặp, bảng giá công khai, ứng dụng hỗ trợ */
function ptLandingOut(): array {
    $faq = [];
    foreach (preg_split('/\r?\n/', ptCfg('pt_landing_faq')) as $l) { $l = trim($l); if ($l === '' || !str_contains($l, '|')) continue; [$q, $a] = array_map('trim', explode('|', $l, 2)); if ($q !== '' && $a !== '') $faq[] = ['q' => mb_substr($q, 0, 200), 'a' => mb_substr($a, 0, 1000)]; }
    $lcfg = class_exists(\App\Services\LandingService::class) ? app(\App\Services\LandingService::class)->getConfig() : (json_decode(ptCfg('pt_landing_cfg'), true) ?: []);
    if (!empty($lcfg['faq_items']) && is_array($lcfg['faq_items'])) $faq = $lcfg['faq_items'];
    $hasPricingBlock = collect($lcfg['blocks'] ?? [])->contains(fn($b) => is_array($b) && ($b['type'] ?? '') === 'pricing' && !empty($b['enabled']));
    $showPlans = ptCfg('pt_landing_plans') !== '0' && (($lcfg['pricing_on'] ?? true) !== false || $hasPricingBlock);
    $plans = !$showPlans ? [] : array_map(fn($p) => ['id' => $p['id'], 'name' => $p['name'], 'content' => (string)($p['content'] ?? ''), 'transfer_gb' => $p['transfer_gb'], 'device_limit' => $p['device_limit'], 'speed_limit' => $p['speed_limit'],
        'currency' => $p['currency'], 'plan_currency' => $p['plan_currency'],
        'prices' => array_filter(array_intersect_key($p['prices'], PT_PERIODS), fn($v) => $v !== null),
        'currency_prices' => array_map(fn($cp) => array_filter(array_intersect_key($cp, PT_PERIODS), fn($v) => $v !== null), $p['currency_prices'] ?? []),
        'sold_out' => $p['sold_out']], array_values(array_filter(ptPlans(), fn($p) => array_filter(array_intersect_key($p['prices'], PT_PERIODS), fn($v) => $v !== null))));
    $clients = array_values(array_map(fn($c) => ['name' => $c['name'], 'platforms' => $c['platforms'], 'icon' => $c['icon']], array_filter(ptClients(), fn($c) => $c['show'])));
    return ['title' => ptCfg('pt_landing_title'), 'sub' => ptCfg('pt_landing_sub'), 'faq' => $faq, 'plans' => $plans, 'clients' => $clients, 'dash' => ptHost() !== '' ? ptDashUrl() : ptBase(), 'dash_host' => ptHost(), 'cfg' => $lcfg, 'dedicated_host' => ptIsLanding()];
}
/** Tổng hợp node đang hiện theo quốc gia cho quả địa cầu landing: [{country, count}] (cache 60s) */
function ptNodesGeo(): array {
    try {
        return cache()->remember('pt_nodes_geo', 60, function () {
            $rows = db()->query("SELECT UPPER(country) c, COUNT(*) n FROM px_nodes WHERE show_node = 1 AND country <> '' GROUP BY UPPER(country) ORDER BY n DESC, c")->fetchAll();
            $out = [];
            foreach ($rows as $r) { if (preg_match('/^[A-Z]{2}$/D', (string)$r['c'])) $out[] = ['country' => (string)$r['c'], 'count' => (int)$r['n']]; }
            return $out;
        });
    } catch (\Throwable $e) { return []; }
}

function ptPublicCfg(): array {
    $lcfg = class_exists(\App\Services\LandingService::class) ? app(\App\Services\LandingService::class)->getConfig() : (json_decode(ptCfg('pt_landing_cfg'), true) ?: []);
    $pui = class_exists(\App\Services\ThemeService::class) ? app(\App\Services\ThemeService::class)->getPortalUi() : (json_decode(ptCfg('pt_portal_ui'), true) ?: []);
    $showLanding = ptIsLanding() || ptCfg('pt_landing_on') === '1' || !empty($lcfg['show_on_main']);
    $landingPayload = ptLandingOut();
    $vCountry = ptVisitorCountry();
    $out = ['on' => ptOn(), 'title' => ptTitle(), 'currency' => ptCur(), 'decimals' => PT_DEC[ptCur()],
        'fx_auto' => ptCfg('pt_fx_display') === '1', 'fx_currencies' => ptDisplayCurrencies(), 'fx_rates' => ptFxRatesOut(), 'fx_decimals' => PT_DEC,
        'visitor_country' => $vCountry, 'suggested_currency' => ptSuggestCurrency($vCountry),
        'reg_open' => ptCfg('pt_reg_open') === '1', 'email_verify' => ptEmailVerifyOn(),
        'email_whitelist' => array_values(array_filter(array_map('trim', explode(',', ptCfg('pt_email_whitelist'))))), 'invite_force' => ptCfg('pt_invite_force') === '1',
        'captcha' => ptCfg('pt_captcha') !== '' ? ['provider' => ptCfg('pt_captcha'), 'site' => ptCfg('pt_captcha_site'), 'login' => ptCfg('pt_captcha_login') === '1'] : null,
        'google' => ptLoginOn('google') ? ptCfg('pt_google_id') : null, 'telegram' => ptLoginOn('tg') ? ltrim(ptCfg('pt_tg_bot'), '@') : null, 'apple' => ptLoginOn('apple') ? ptCfg('pt_apple_id') : null, 'oauth' => ptOauthPublic(),
        'telegram_id' => ptCfg('pt_tg_token') !== '' && ptCfg('pt_tg_bot') !== '' && preg_match('/^(\d+):/', ptCfg('pt_tg_token'), $tgm) ? (int)$tgm[1] : null,   // 11.38: ID bot (công khai, phần trước dấu : của token) cho Telegram.Login.auth — không cần eval như widget
        'tg_group' => preg_match('#^https://t\.me/#', ptCfg('pt_tg_group')) ? ptCfg('pt_tg_group') : null,
        'methods' => ptMethods(), 'fees' => ptFees(), 'shop' => ptCfg('pt_shop_on') === '1',
        'ai_chat' => function_exists('auCfg') && auCfg()['chat']['on'] && function_exists('ptAiOn') && ptAiOn(),   // 2.54: khung chat AI
        'fx' => array_intersect(ptMethods(), ['crypto', 'coinbase', 'paypal', 'btcpay', 'coinpay', 'jangopay']) && ptCur() !== 'USD' ? ptFxRate() : null, 'topup_min' => (int)ptCfg('pt_topup_min'), 'comm' => ptCfg('pt_comm_on') === '1' ? ['rate' => (int)ptCfg('pt_comm_rate'), 'first' => ptCfg('pt_comm_first') === '1',
        'withdraw' => ptCfg('pt_withdraw_on') !== '0', 'withdraw_min' => (int)ptCfg('pt_withdraw_min'), 'methods' => array_values(array_filter(array_map('trim', explode(',', ptCfg('pt_withdraw_methods')))))] : null,
        'wwd' => ptCfg('pt_wwd_on') === '1' && ptCfg('pt_withdraw_on') !== '0' ? ['min' => (int)ptCfg('pt_wwd_min'), 'fee' => (float)ptCfg('pt_wwd_fee'), 'methods' => array_values(array_filter(array_map('trim', explode(',', ptCfg('pt_withdraw_methods')))))] : null,   // 2.8.0
        'xfer' => ptCfg('pt_xfer_on') === '1' ? ['min' => (int)ptCfg('pt_xfer_min'), 'max' => (int)ptCfg('pt_xfer_max'), 'fee' => (float)ptCfg('pt_xfer_fee')] : null,
        'landing' => $showLanding ? $landingPayload : null,   // 11.39 + hỗ trợ bật trên cùng tên miền chính
        'landing_preview' => ptAdminSession(request()) ? $landingPayload : null,
        'portal_ui' => $pui ?: null,
        'docs_unpaid' => ptCfg('pt_docs_unpaid') === '1',
        'top_alerts' => ptTopAlertsOut(),
        'nodes_geo' => ($showLanding || ptAdminSession(request())) ? ptNodesGeo() : [],
        'favicon' => ptAssetUrl('favicon') ?: null,
        'landing_url' => !ptIsLanding() && ptLandingHosts() && ptHost() !== '' && strtolower(preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? ''))) === ptHost() ? ptLandingUrl() : null,   // 11.40: cổng khách không có trang đăng nhập riêng → về trang giới thiệu
        'tos' => ptCfg('pt_tos'), 'copyright' => ptCfg('pt_copyright') ?: ptTitle(), 'ip_bar' => ptCfg('pt_ip_bar') !== '0', 'mail' => ptMailReady(), 'look' => ptLook(), 'logo' => ptAssetUrl('logo') ?: null, 'magic' => ptCfg('pt_magic_on') === '1' && ptMailReady(),
        'epay_types' => array_values(array_filter(array_map('trim', explode(',', ptCfg('pt_epay_types'))))), 'tiers' => array_values(array_map('intval', array_filter(array_map('trim', explode(',', ptCfg('pt_comm_tiers'))), 'strlen'))), 'comm_delay' => (int)ptCfg('pt_comm_delay')];
    if (function_exists('plugin_filter')) {
        $out = plugin_filter('guest_comm_config', $out);
        $out = plugin_filter('portal.public_config', $out);
    }
    return $out;
}
/** SEC-011: Cấu hình khởi động công khai tối thiểu cho khách chưa đăng nhập — KHÔNG lộ cổng nạp, biểu phí, tỷ lệ hoa hồng, thông báo nội bộ */
function ptBootstrapCfg(): array {
    $lcfg = class_exists(\App\Services\LandingService::class) ? app(\App\Services\LandingService::class)->getConfig() : (json_decode(ptCfg('pt_landing_cfg'), true) ?: []);
    $pui = class_exists(\App\Services\ThemeService::class) ? app(\App\Services\ThemeService::class)->getPortalUi() : (json_decode(ptCfg('pt_portal_ui'), true) ?: []);
    $isAdm = ptAdminSession(request());
    $showLanding = ptIsLanding() || ptCfg('pt_landing_on') === '1' || !empty($lcfg['show_on_main']);
    $landingPayload = ($showLanding || $isAdm) ? ptLandingOut() : null;
    $vCountry = ptVisitorCountry();
    return [
        'on' => ptOn(), 'title' => ptTitle(), 'currency' => ptCur(), 'decimals' => PT_DEC[ptCur()],
        'fx_auto' => ptCfg('pt_fx_display') === '1', 'fx_currencies' => ptDisplayCurrencies(), 'fx_rates' => ptFxRatesOut(), 'fx_decimals' => PT_DEC,
        'visitor_country' => $vCountry, 'suggested_currency' => ptSuggestCurrency($vCountry),
        'reg_open' => ptCfg('pt_reg_open') === '1', 'email_verify' => ptEmailVerifyOn(),
        'email_whitelist' => array_values(array_filter(array_map('trim', explode(',', ptCfg('pt_email_whitelist'))))), 'invite_force' => ptCfg('pt_invite_force') === '1',
        'captcha' => ptCfg('pt_captcha') !== '' ? ['provider' => ptCfg('pt_captcha'), 'site' => ptCfg('pt_captcha_site'), 'login' => ptCfg('pt_captcha_login') === '1'] : null,
        'google' => ptLoginOn('google') ? ptCfg('pt_google_id') : null, 'telegram' => ptLoginOn('tg') ? ltrim(ptCfg('pt_tg_bot'), '@') : null, 'apple' => ptLoginOn('apple') ? ptCfg('pt_apple_id') : null, 'oauth' => ptOauthPublic(),
        'telegram_id' => ptCfg('pt_tg_token') !== '' && ptCfg('pt_tg_bot') !== '' && preg_match('/^(\d+):/', ptCfg('pt_tg_token'), $tgm) ? (int)$tgm[1] : null,
        'tg_group' => preg_match('#^https://t\.me/#', ptCfg('pt_tg_group')) ? ptCfg('pt_tg_group') : null,
        'methods' => [], 'fees' => [], 'shop' => false, 'fx' => null, 'topup_min' => 0, 'comm' => null, 'wwd' => null, 'xfer' => null,
        'landing' => $showLanding ? $landingPayload : null,
        'landing_preview' => $isAdm ? $landingPayload : null,
        'portal_ui' => $pui ?: null,
        'docs_unpaid' => false,
        'top_alerts' => [],
        'nodes_geo' => ($showLanding || $isAdm) ? ptNodesGeo() : [],
        'favicon' => ptAssetUrl('favicon') ?: null,
        'landing_url' => !ptIsLanding() && ptLandingHosts() && ptHost() !== '' && strtolower(preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? ''))) === ptHost() ? ptLandingUrl() : null,
        'tos' => ptCfg('pt_tos'), 'copyright' => ptCfg('pt_copyright') ?: ptTitle(), 'ip_bar' => ptCfg('pt_ip_bar') !== '0', 'mail' => ptMailReady(), 'look' => ptLook(), 'logo' => ptAssetUrl('logo') ?: null, 'magic' => ptCfg('pt_magic_on') === '1' && ptMailReady(),
        'epay_types' => [], 'tiers' => [], 'comm_delay' => 0,
    ];
}
function ptAccOut(array $a): array {
    $c = db()->prepare("SELECT COUNT(*) FROM pt_notifs WHERE account_id = ? AND read_at IS NULL"); $c->execute([$a['id']]);
    return ['id' => (int)$a['id'], 'email' => $a['email'], 'balance' => (int)$a['balance'], 'commission' => (int)$a['commission'], 'auto_renew' => (bool)$a['auto_renew'],
        'has_plan' => !empty($a['plan_id']),
        'family' => function_exists('insFamilyInfo') && !empty($a['plan_id']) ? (fn($r) => $r === 'none' ? null : $r)(insFamilyInfo($a)['role']) : null,   // 2.52
        'remind_expire' => (bool)$a['remind_expire'], 'remind_traffic' => (bool)$a['remind_traffic'], 'notify_login' => (bool)$a['notify_login'],
        'telegram' => $a['tg_id'] ? ($a['tg_name'] ?: 'Telegram') : null, 'google' => (bool)$a['google_sub'], 'apple' => (bool)($a['apple_sub'] ?? null), 'two_factor' => function_exists('ptHas2fa') && ptHas2fa($a), 'remind_checkin' => (bool)($a['remind_checkin'] ?? 1), 'has_password' => $a['pass_hash'] !== null,
        'created_at' => iso($a['created_at']), 'unread' => (int)$c->fetchColumn(), 'role' => $a['role'] ?? 'user', 'withdraw_lock' => (bool)($a['withdraw_lock'] ?? false), 'totp_on' => !empty($a['totp_on']), 'passkey_on' => function_exists('ptPasskeys') && (bool)ptPasskeys((int)$a['id']), 'cashable' => min((int)$a['balance'], max(0, (int)($a['cashable'] ?? 0))),
        'admin_url' => ($a['role'] ?? 'user') === 'admin' ? '/' . adminPath() : null,
        'suspension' => function_exists('secSuspendOut') ? secSuspendOut($a) : null,   // 2.37
        'pending_topups' => (int)(function () use ($a) { $p = db()->prepare("SELECT COUNT(*) FROM pt_topups WHERE account_id = ? AND status = 'pending'"); $p->execute([$a['id']]); return $p->fetchColumn(); })(),
        'cart_count' => (int)(function () use ($a) { try { $p = db()->prepare('SELECT COALESCE(SUM(qty),0) FROM pt_cart WHERE account_id = ?'); $p->execute([$a['id']]); return $p->fetchColumn(); } catch (\Throwable $e) { return 0; } })()];   // giỏ hàng shop (badge)
}
function ptClients(): array {
    return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name'], 'platforms' => array_values(array_filter(explode(',', (string)$r['platforms']))), 'scheme' => (string)$r['scheme'],
        'flag' => $r['flag'] ?: '', 'download' => $r['download'] ?: '', 'icon' => preg_match('~^(https://|/(?!/))[^\s"\'<>]+$~iD', (string)($r['icon'] ?? '')) ? (string)$r['icon'] : '',
        'sort' => (int)$r['sort'], 'show' => (bool)$r['show_client']], db()->query('SELECT * FROM pt_clients ORDER BY sort, id')->fetchAll());
}
/** Đảm bảo bảng pt_notices có cột img_url và top_bar trực tiếp qua kết nối db() (an toàn cho cả MySQL, SQLite và Octane) */
function ptEnsureNoticeCols(): void {
    static $checked = false;
    if ($checked) return;
    try {
        $pdo = db();
        $cols = [];
        if (isMysql()) {
            foreach ($pdo->query('SHOW COLUMNS FROM pt_notices')->fetchAll() as $c) {
                $cols[strtolower((string)($c['Field'] ?? $c['field'] ?? ''))] = true;
            }
            if (!isset($cols['img_url'])) $pdo->exec('ALTER TABLE pt_notices ADD COLUMN img_url VARCHAR(500) NULL AFTER body');
            if (!isset($cols['top_bar'])) $pdo->exec('ALTER TABLE pt_notices ADD COLUMN top_bar INT NOT NULL DEFAULT 0 AFTER popup');
        } else {
            foreach ($pdo->query('PRAGMA table_info(pt_notices)')->fetchAll() as $c) {
                $cols[strtolower((string)($c['name'] ?? ''))] = true;
            }
            if (!$cols) return;
            if (!isset($cols['img_url'])) $pdo->exec('ALTER TABLE pt_notices ADD COLUMN img_url VARCHAR(500) NULL');
            if (!isset($cols['top_bar'])) $pdo->exec('ALTER TABLE pt_notices ADD COLUMN top_bar INTEGER NOT NULL DEFAULT 0');
        }
        $checked = true;
    } catch (Throwable $e) {
        error_log('[vpn] ptEnsureNoticeCols: ' . $e->getMessage());
    }
}
function ptNoticesOut(bool $all = false): array {
    ptEnsureNoticeCols();
    try {
        $rows = db()->query('SELECT * FROM pt_notices' . ($all ? '' : ' WHERE show_notice = 1') . ' ORDER BY pinned DESC, id DESC LIMIT 100')->fetchAll();
    } catch (Throwable $e) {
        error_log('[vpn] ptNoticesOut: ' . $e->getMessage());
        return [];
    }
    $items = array_map(function ($r) {
        $img = trim((string)($r['img_url'] ?? ''));
        if ($img !== '' && !preg_match('~^(https?://|/(?!/))[^\s"\'<>]+$~iD', $img)) $img = '';
        return [
            'id' => (int)$r['id'],
            'title' => (string)($r['title'] ?? ''),
            'body' => (string)($r['body'] ?? ''),
            'img_url' => $img,
            'pinned' => !empty($r['pinned']),
            'popup' => !empty($r['popup']),
            'top_bar' => !empty($r['top_bar']),
            'show' => !empty($r['show_notice']),
            'created_at' => iso($r['created_at'] ?? null),
            'updated_at' => iso($r['updated_at'] ?? null),
        ];
    }, $rows);
    usort($items, static function (array $a, array $b): int {
        return ((int)$b['top_bar'] <=> (int)$a['top_bar'])
            ?: ((int)$b['pinned'] <=> (int)$a['pinned'])
            ?: ($b['id'] <=> $a['id']);
    });
    return $items;
}
/** Danh sách thông báo khẩn có nút X ghim trên đỉnh màn hình cổng khách */
function ptTopAlertsOut(): array {
    try {
        $items = [];
        if (ptCfg('pt_top_alert_on') === '1' && ($txt = trim(ptCfg('pt_top_alert_text'))) !== '') {
            $style = ptCfg('pt_top_alert_style');
            if (!in_array($style, ['info', 'warning', 'danger', 'primary'], true)) $style = 'info';
            $url = trim(ptCfg('pt_top_alert_url'));
            if ($url !== '') {
                if (str_starts_with($url, '#') && !str_starts_with($url, '#/')) $url = '#/' . ltrim($url, '#/');
                elseif (!preg_match('~^(https?://|/|#/)~i', $url) && preg_match('~^[a-z0-9][a-z0-9.-]+\.[a-z]{2,}(/[^\s"\'<>]*)?$~iD', $url)) $url = 'https://' . $url;
                if (!preg_match('~^(https?://|/(?!/)|#/)[^\s"\'<>]*$~iD', $url)) $url = '';
            }
            $items[] = [
                'key' => 'cfg_' . substr(md5($txt . '|' . $style . '|' . $url), 0, 10),
                'text' => $txt,
                'style' => $style,
                'url' => $url,
                'notice_id' => 0,
            ];
        }
        foreach (ptNoticesOut(false) as $n) {
            if (!empty($n['top_bar'])) {
                $plain = trim((string)(preg_replace('/\s+/u', ' ', strip_tags(html_entity_decode((string)$n['body'], ENT_QUOTES | ENT_HTML5, 'UTF-8'))) ?? ''));
                $items[] = [
                    'key' => 'nt_' . $n['id'] . '_' . substr(md5((string)($n['updated_at'] ?: $n['title'])), 0, 8),
                    'text' => $n['title'],
                    'summary' => $plain !== '' ? mb_substr($plain, 0, 140) : '',
                    'body' => $n['body'],
                    'created_at' => $n['created_at'],
                    'style' => 'info',
                    'url' => '',
                    'notice_id' => $n['id'],
                ];
            }
        }
        return $items;
    } catch (Throwable $e) {
        error_log('[vpn] ptTopAlertsOut: ' . $e->getMessage());
        return [];
    }
}
function ptDocsOut(bool $all = false): array {
    return array_map(fn($r) => ['id' => (int)$r['id'], 'category' => $r['category'], 'title' => $r['title'], 'body' => (string)$r['body'], 'sort' => (int)$r['sort'], 'show' => (bool)$r['show_doc'],
        'updated_at' => iso($r['updated_at'])], db()->query('SELECT * FROM pt_docs' . ($all ? '' : ' WHERE show_doc = 1') . ' ORDER BY category, sort, id')->fetchAll());
}
function ptTicketOut(array $t, bool $msgs = false): array {
    $r = ['id' => (int)$t['id'], 'subject' => $t['subject'], 'level' => (int)$t['level'], 'status' => $t['status'], 'last_from' => $t['last_from'], 'created_at' => iso($t['created_at']), 'updated_at' => iso($t['updated_at'])];
    if (isset($t['email'])) $r['email'] = $t['email'];
    if ($msgs) { $s = db()->prepare('SELECT * FROM pt_ticket_msgs WHERE ticket_id = ? ORDER BY id'); $s->execute([$t['id']]);
        $r['messages'] = array_map(fn($m) => ['id' => (int)$m['id'], 'admin' => $m['admin'] !== null, 'body' => $m['body'], 'created_at' => iso($m['created_at'])], $s->fetchAll()); }
    return $r;
}
/** Cách đăng nhập ngoài có đang bật không: google | tg | apple (admin bật / tắt ở Cài đặt hệ thống → Đăng nhập) */
function ptLoginOn(string $k): bool {
    return match ($k) {
        'google' => ptCfg('pt_login_google') === '1' && ptCfg('pt_google_id') !== '',
        'tg' => ptCfg('pt_login_tg') === '1' && ptCfg('pt_tg_token') !== '' && ptCfg('pt_tg_bot') !== '',
        'apple' => ptCfg('pt_login_apple') === '1' && ptCfg('pt_apple_id') !== '',
        default => false,
    };
}
/** Khoá công khai RSA (JWK n, e) → PEM để openssl kiểm chữ ký RS256 */
function ptJwkPem(string $n, string $e): string {
    $b = fn(string $x) => base64_decode(strtr($x, '-_', '+/') . str_repeat('=', (4 - strlen($x) % 4) % 4));
    $len = function (int $l): string { if ($l < 128) return chr($l); $o = ltrim(pack('N', $l), "\0"); return chr(0x80 | strlen($o)) . $o; };
    $int = function (string $v) use ($len): string { if (ord($v[0]) > 0x7f) $v = "\0" . $v; return "\x02" . $len(strlen($v)) . $v; };
    $seq = $int($b($n)) . $int($b($e)); $seq = "\x30" . $len(strlen($seq)) . $seq;
    $bit = "\x03" . $len(strlen($seq) + 1) . "\0" . $seq;
    $alg = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";
    $der = $alg . $bit; $der = "\x30" . $len(strlen($der)) . $der;
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
}
/** Xác minh id_token của "Đăng nhập bằng Apple": chữ ký RS256 theo khoá công khai của Apple, iss, aud (Services ID), hạn */
function ptAppleCheck(string $tok): array {
    if (!ptLoginOn('apple')) fail('Chưa bật đăng nhập bằng Apple.', 400);
    $p = explode('.', $tok); if (count($p) !== 3 || !preg_match('/^[\w-]+$/D', $p[0] . $p[1] . $p[2])) fail('Dữ liệu Apple không hợp lệ.', 400);
    $dec = fn(string $x) => json_decode((string)base64_decode(strtr($x, '-_', '+/') . str_repeat('=', (4 - strlen($x) % 4) % 4)), true);
    $h = $dec($p[0]); $c = $dec($p[1]);
    if (!is_array($h) || !is_array($c) || ($h['alg'] ?? '') !== 'RS256' || empty($h['kid'])) fail('Dữ liệu Apple không hợp lệ.', 400);
    $keys = \Illuminate\Support\Facades\Cache::get('pt_apple_jwks');
    $find = fn($ks) => is_array($ks) ? (array_values(array_filter($ks, fn($k) => ($k['kid'] ?? '') === $h['kid']))[0] ?? null) : null;
    if (!$find($keys)) {   // khoá mới (Apple xoay khoá) → tải lại, lưu 12 giờ
        [$code, , $j] = ptHttp('https://appleid.apple.com/auth/keys', 'GET', null, [], 8);
        if ($code !== 200 || !is_array($j['keys'] ?? null)) fail('Không tải được khoá của Apple, thử lại sau.', 502);
        $keys = $j['keys']; \Illuminate\Support\Facades\Cache::put('pt_apple_jwks', $keys, 43200);
    }
    $k = $find($keys); if (!$k || ($k['kty'] ?? '') !== 'RSA') fail('Không xác minh được tài khoản Apple.', 400);
    $sig = (string)base64_decode(strtr($p[2], '-_', '+/') . str_repeat('=', (4 - strlen($p[2]) % 4) % 4));
    if (openssl_verify($p[0] . '.' . $p[1], $sig, ptJwkPem((string)$k['n'], (string)$k['e']), OPENSSL_ALGO_SHA256) !== 1) fail('Không xác minh được tài khoản Apple.', 400);
    if (($c['iss'] ?? '') !== 'https://appleid.apple.com' || ($c['aud'] ?? '') !== ptCfg('pt_apple_id') || (int)($c['exp'] ?? 0) < time() - 30 || empty($c['sub']))
        fail('Không xác minh được tài khoản Apple.', 400);
    $email = isset($c['email']) && in_array((string)($c['email_verified'] ?? 'true'), ['true', '1'], true) ? ptEmailNorm((string)$c['email']) : '';
    return ['sub' => (string)$c['sub'], 'email' => $email];
}
function ptGoogleCheck(string $cred): array {
    $cid = ptCfg('pt_google_id'); if ($cid === '' || !ptLoginOn('google')) fail('Chưa bật đăng nhập Google.', 400);
    if (!preg_match('/^[\w-]+\.[\w-]+\.[\w-]+$/D', $cred)) fail('Dữ liệu Google không hợp lệ.', 400);
    [$code, , $j] = ptHttp('https://oauth2.googleapis.com/tokeninfo?id_token=' . rawurlencode($cred), 'GET', null, [], 8);
    if ($code !== 200 || !is_array($j) || ($j['aud'] ?? '') !== $cid || !in_array($j['iss'] ?? '', ['accounts.google.com', 'https://accounts.google.com'], true)
        || (string)($j['email_verified'] ?? '') !== 'true' || (int)($j['exp'] ?? 0) < time()) fail('Không xác minh được tài khoản Google.', 400);
    return ['sub' => (string)$j['sub'], 'email' => ptEmailNorm((string)$j['email'])];
}

function portalRoute(string $action): void {
    if (!in_array($action, ['pt_bootstrap', 'pt_me', 'pt_hook', 'pt_tg', 'lic_tg', 'pt_paypal_return', 'pt_nganluong_return'], true) && !ptOn()) fail('Cổng khách hàng đang tắt.', 404);
    if (str_starts_with($action, 'pt_staff_')) ptStaffRoute($action);
    if (str_starts_with($action, 'pt_shop')) ptShopRoute($action);   // 11.29
    if (str_starts_with($action, 'pt_agent') && function_exists('agPortalRoute')) agPortalRoute($action);   // 2.60: đại lý
    if (in_array($action, ['pt_flash', 'pt_tgapp_login', 'pt_tgapp_link'], true) && function_exists('grPortalRoute')) grPortalRoute($action);   // 2.61
    if (in_array($action, ['pt_order_list', 'pt_topup_report'], true)) ptOrdersRoute($action);   // 11.30
    switch ($action) {
    case 'pt_paypal_return': ptPaypalReturn();
    case 'pt_nganluong_return': ptNganluongReturn();
    // 2.5.0: OAuth (portal_oauth.php) — /oauth/{type} và /oauth/{type}/callback là trang chuyển hướng; còn lại trả JSON
    case 'pt_oauth_go': ptOauthStart((string)($_GET['type'] ?? ''));
    case 'pt_oauth_cb': ptOauthCallbackRun((string)($_GET['type'] ?? ''));
    case 'pt_oauth_result': case 'pt_oauth_list': case 'pt_oauth_unlink': case 'pt_oauth_notify': ptOauthAction($action);

    case 'pt_hook': ptHook((string)($_GET['gw'] ?? ''));
    case 'pt_tg': ptTgHook((string)($_GET['secret'] ?? ''));

    // 2.3.0: trang trạng thái hệ thống (công khai)
    case 'pt_status':
        if (ptCfg('pt_status_on') === '0') fail('Trang trạng thái đang tắt.', 404);
        ptRate('st:' . clientIp(), 60); out(ptStatusOut());
    case 'pt_security':   // 2.52: nhật ký bảo mật của khách
        $a = ptRequire(); session_write_close_compat(); out(insSecurityOut($a));
    case 'pt_security_lockdown':
        $a = ptRequire(); requirePost(); ptRate('lock:' . $a['id'], 5); out(insSecLockdown($a));
    case 'pt_invoice':   // 2.52: hoá đơn của đơn hàng
        $a = ptRequire(); session_write_close_compat(); out(insInvoice((int)($_GET['id'] ?? 0), (int)$a['id']));
    case 'pt_billing':
        $a = ptRequire(); requirePost(); out(['ok' => true, 'billing' => insBillingSave($a, input())]);
    case 'pt_ai_chat':   // 2.54: chat AI
        $a = ptRequire(); requirePost(); ptRate('aic:' . $a['id'], 8); $in = input();
        try { out(auChat($a, is_array($in['history'] ?? null) ? $in['history'] : [], (string)($in['message'] ?? ''))); } catch (RuntimeException $e) { fail($e->getMessage(), 424); }
    case 'pt_ai_chat_handoff':
        $a = ptRequire(); requirePost(); ptRate('aich:' . $a['id'], 3); $in = input(); out(auChatHandoff($a, is_array($in['history'] ?? null) ? $in['history'] : [], (string)($in['subject'] ?? '')));
    case 'pt_family':   // 2.52: gói gia đình
        $a = ptRequire(); session_write_close_compat(); out(insFamilyInfo($a));
    case 'pt_family_invite':
        $a = ptRequire(); requirePost(); ptRate('fi:' . $a['id'], 10); out(insFamilyInvite($a));
    case 'pt_family_join':
        $a = ptRequire(); requirePost(); ptRate('fj:' . $a['id'], 10); out(insFamilyJoin($a, (string)(input()['token'] ?? '')));
    case 'pt_family_limit':   // 2.58: chia GB / thiết bị cho từng thành viên
        $a = ptRequire(); requirePost(); ptRate('fl:' . $a['id'], 30); $in = input();
        out(insFamilyLimit($a, int_in('id'), (int)($in['gb'] ?? 0), (int)($in['devices'] ?? 1)));
    case 'pt_family_remove': {
        $a = ptRequire(); requirePost(); $mid = int_in('id');
        if ($mid === (int)$a['id']) { insFamilyLeave($mid, 'Bạn đã tự rời nhóm.'); out(['ok' => true]); }
        $info = insFamilyInfo($a); if ($info['role'] !== 'owner' || !in_array($mid, array_column($info['members'], 'id'), true)) fail('Không phải thành viên của nhóm bạn.', 403);
        insFamilyLeave($mid, 'Chủ gói đã xoá bạn khỏi nhóm.'); out(['ok' => true] + insFamilyInfo($a));
    }
    case 'pt_nodemap':   // 2.52: bản đồ node
        $a = ptRequire(); session_write_close_compat(); ptRate('nm:' . $a['id'], 20); out(insNodeMap($a));
    case 'pt_selfcheck':   // 2.50: khách tự kiểm tra kết nối
        $a = ptRequire(); session_write_close_compat(); ptRate('sc:' . $a['id'], 20); out(insSelfCheck($a));
    case 'pt_trial':   // 2.50: dùng thử tự động
        $a = ptRequire(); out(insTrialInfo($a));
    case 'pt_trial_claim':
        $a = ptRequire(); requirePost(); ptRate('tr:' . clientIp(), 10); $r = insTrialClaim($a, (string)(input()['device'] ?? ''));
        out($r + ['account' => ptAccOut(ptAcc((int)$a['id']))]);
    // 2.3.0: xác minh 2 bước (portal_2fa.php)
    case 'pt_2fa': case 'pt_2fa_proof_opts': case 'pt_totp_setup': case 'pt_totp_enable': case 'pt_totp_disable': case 'pt_recovery_new':
    case 'pt_passkey_opts': case 'pt_passkey_add': case 'pt_passkey_del': case 'pt_2fa_opts': case 'pt_2fa_verify':
        pt2faAction($action);
    // 2.2.0: cấp độ thành viên + điểm danh
    case 'pt_rewards':
        $a = ptRequire(); out(ptRewardsOut($a));
    case 'pt_checkin':
        $a = ptRequire(); requirePost(); ptRate('ck:' . $a['id'], 10);
        $r = ptCheckin($a); out(['ok' => true, 'reward' => $r] + ptRewardsOut(ptAcc((int)$a['id'])));
    // 2.0.5: điều khoản / quyền riêng tư / cookie (công khai)
    case 'pt_legal':
        $doc = (string)($_GET['doc'] ?? ''); if (!in_array($doc, ['terms', 'privacy', 'cookies'], true)) fail('Không tìm thấy', 404);
        out(ptLegal($doc));
    // 2.0.5: dòng "IP của bạn · Trạng thái" trên landing — SEC-018: chỉ kiểm tra danh sách IP node/exit cho tài khoản đã đăng nhập (chống quét lộ IP hạ tầng)
    case 'pt_ip':
        $ip = clientIp();
        $meIp = ptOn() ? ptMe() : null;
        header('Cache-Control: no-store');
        out(['ip' => $ip, 'protected' => $meIp !== null && in_array($ip, ptExitIps(), true), 'country' => ptVisitorCountry()]);
    case 'pt_bootstrap':
        if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
        $a = ptOn() ? ptMe() : null;
        out(['authed' => $a !== null, 'cfg' => ptBootstrapCfg(), 'csrf' => $_SESSION['csrf']]);
    case 'pt_me':
        $a = ptRequire();
        if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
        out(['cfg' => ptPublicCfg(), 'csrf' => $_SESSION['csrf'], 'account' => ptAccOut($a)]);

    case 'pt_invite_pv':   // 11.28: đếm lượt mở link mời (comm/pv của Xboard) — mỗi IP 1 lần / mã / ngày
        requirePost(); $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)(input()['code'] ?? '')));
        if ($code !== '' && strlen($code) <= 24 && cache()->add('ptpv:' . $code . ':' . md5(clientIp()), 1, 86400))
            db()->prepare('UPDATE pt_invites SET pv = pv + 1 WHERE code = ?')->execute([$code]);
        out(['ok' => true]);

    case 'pt_send_code':
        requirePost();
        $purpose = (string)(input()['purpose'] ?? '');
        if ($purpose === 'security') {
            $a = ptRequire();
            ptOtpSend((string)$a['email'], 'security');
            out(['ok' => true]);
        }
        $email = ptEmailNorm(lstr('email', 190));
        if ($purpose === 'email') { $a = ptRequire(); } elseif (!in_array($purpose, ['register', 'reset'], true)) fail('Yêu cầu không hợp lệ.');
        if ($e = ptEmailOk($email, $purpose !== 'reset')) fail($e);
        if ($purpose !== 'email') ptCaptcha();   // đổi email: đã đăng nhập + giới hạn tần suất
        $exists = (bool)ptAccByEmail($email);
        if ($purpose === 'register' && $exists) fail('Email này đã có tài khoản — hãy đăng nhập.');
        if ($purpose === 'email' && $exists) fail('Email này đã được dùng cho tài khoản khác.');
        if ($purpose === 'register' && ptCfg('pt_reg_open') !== '1') fail('Hiện đã đóng đăng ký tài khoản mới.', 403);
        if ($purpose === 'reset' && !$exists) { ptRate('otp:' . clientIp(), 6); out(['ok' => true]); }   // không lộ email nào có tài khoản
        ptOtpSend($email, $purpose);
        out(['ok' => true]);

    case 'pt_register':
        requirePost(); ptRate('reg:' . clientIp(), 5);
        $email = ptEmailNorm(lstr('email', 190)); $pass = (string)(input()['password'] ?? '');
        if ($e = ptEmailOk($email)) fail($e);
        ptPassOk($pass);
        if (ptEmailVerifyOn()) ptOtpCheck($email, 'register', (string)(input()['code'] ?? ''));
        else ptCaptcha();
        $a = ptCreate($email, $pass, (string)(input()['invite'] ?? ''));
        ptLogin($a, 'đăng ký');

    case 'pt_handoff':   // 11.39: đã đăng nhập ở trang giới thiệu → mã dùng 1 lần (60 giây) để mở phiên ở tên miền cổng khách mà không phải đăng nhập lại
        $a = ptRequire(); requirePost(); ptRate('handoff:' . $a['id'], 20);
        if (ptHost() === '') fail('Chưa đặt tên miền cổng khách.');
        $code = bin2hex(random_bytes(24));
        \Illuminate\Support\Facades\Cache::put('pthand:' . hash('sha256', $code), ['id' => (int)$a['id'], 'ua' => hash('sha256', uaShort()), 'remember' => !empty(input()['remember']), 'sid' => (int)($a['_sid'] ?? 0)], 60);
        $next = preg_match('/^[a-z]{2,12}(\/[A-Za-z0-9_-]{1,40})?$/D', (string)(input()['next'] ?? '')) ? (string)input()['next'] : 'home';
        out(['url' => ptDashUrl() . '/#/handoff?c=' . $code . '&next=' . rawurlencode($next)]);

    case 'pt_handoff_take':   // 11.39: tên miền cổng khách nhận mã → tạo phiên như đăng nhập bình thường
        requirePost(); ptRate('handoffx:' . clientIp(), 20);
        $code = (string)(input()['c'] ?? '');
        if (!preg_match('/^[a-f0-9]{48}$/D', $code)) fail('Liên kết không hợp lệ — đăng nhập lại.', 400);
        $h = \Illuminate\Support\Facades\Cache::pull('pthand:' . hash('sha256', $code));
        if (!is_array($h) || !hash_equals((string)$h['ua'], hash('sha256', uaShort()))) fail('Liên kết đã hết hạn — đăng nhập lại.', 400);
        $a = ptAcc((int)$h['id']); if (!$a) fail('Không có tài khoản này.', 404);
        if (empty($h['remember'])) config(['session.expire_on_close' => true]);
        ptLogin($a, 'chuyển từ trang giới thiệu', (int)($h['sid'] ?? 0) ?: null);   // nhớ phiên gốc ở trang giới thiệu

    case 'pt_login':
        requirePost();
        $email = ptEmailNorm(lstr('email', 190)); $pass = (string)(input()['password'] ?? '');
        ptRate('login:' . clientIp(), 12); ptRate('loginm:' . $email, 8);
        ptCaptcha(true);
        $a = ptAccByEmail($email);
        if (!$a || $a['pass_hash'] === null || !ptPassCheck($a, $pass)) { if (function_exists('secLoginLog')) secLoginLog($a ?: null, false, 'mật khẩu', $email); usleep(random_int(150000, 350000)); fail('Email hoặc mật khẩu không đúng.', 401); }
        // 11.22: bỏ tích "Ghi nhớ đăng nhập" → cookie phiên hết khi đóng trình duyệt (Octane tách config theo từng request)
        if (array_key_exists('remember', input()) && empty(input()['remember'])) config(['session.expire_on_close' => true]);
        ptLogin($a, 'mật khẩu');

    case 'pt_google':
        requirePost(); ptRate('g:' . clientIp(), 10);
        $g = ptGoogleCheck((string)(input()['credential'] ?? ''));
        $s = db()->prepare('SELECT * FROM pt_accounts WHERE google_sub = ?'); $s->execute([$g['sub']]); $a = $s->fetch() ?: ptAccByEmail($g['email']);
        if ($a) { if (!$a['google_sub']) db()->prepare('UPDATE pt_accounts SET google_sub = ? WHERE id = ?')->execute([$g['sub'], $a['id']]); ptLogin($a, 'Google'); }
        if ($e = ptEmailOk($g['email'])) fail($e);
        $a = ptCreate($g['email'], null, (string)(input()['invite'] ?? ''), ['google_sub' => $g['sub']]);
        ptLogin($a, 'Google');

    case 'pt_apple':   // Đăng nhập bằng Apple (Sign in with Apple JS, chế độ popup) — nhận id_token
        requirePost(); ptRate('ap:' . clientIp(), 10);
        $g = ptAppleCheck((string)(input()['id_token'] ?? ''));
        $s = db()->prepare('SELECT * FROM pt_accounts WHERE apple_sub = ?'); $s->execute([$g['sub']]); $a = $s->fetch() ?: ($g['email'] !== '' ? ptAccByEmail($g['email']) : null);
        if ($a) { if (empty($a['apple_sub'])) db()->prepare('UPDATE pt_accounts SET apple_sub = ? WHERE id = ?')->execute([$g['sub'], $a['id']]); ptLogin($a, 'Apple'); }
        if ($g['email'] === '') fail('Apple không gửi email — hãy đăng ký bằng email trước, rồi liên kết Apple sau.', 400);
        // SEC-021: Khi hệ thống bật danh sách đuôi email cho phép (pt_email_whitelist), bắt buộc kiểm tra kể cả với @privaterelay.appleid.com
        if ((!str_ends_with($g['email'], '@privaterelay.appleid.com') || trim(ptCfg('pt_email_whitelist')) !== '') && ($e = ptEmailOk($g['email']))) fail($e);
        $a = ptCreate($g['email'], null, (string)(input()['invite'] ?? ''));
        db()->prepare('UPDATE pt_accounts SET apple_sub = ? WHERE id = ?')->execute([$g['sub'], $a['id']]);
        ptLogin(ptAcc((int)$a['id']), 'Apple');

    case 'pt_tg_login':
        requirePost(); ptRate('tg:' . clientIp(), 10);
        if (!ptLoginOn('tg')) fail('Đăng nhập bằng Telegram đang tắt.', 400);
        $t = ptTgCheck((array)(input()['tg'] ?? []));
        $s = db()->prepare('SELECT * FROM pt_accounts WHERE tg_id = ?'); $s->execute([$t['id']]); $a = $s->fetch();
        if (!$a) fail('Telegram này chưa liên kết với tài khoản nào. Đăng nhập bằng email rồi vào Tài khoản → Kết nối Telegram.', 404);
        ptLogin($a, 'Telegram');

    case 'pt_forgot':
        requirePost(); ptRate('fg:' . clientIp(), 8);
        if (!ptMailReady()) fail('Chức năng lấy lại mật khẩu qua email đang tạm tắt — liên hệ hỗ trợ để được cấp mật khẩu tạm.', 503);
        $email = ptEmailNorm(lstr('email', 190)); $pass = (string)(input()['password'] ?? '');
        ptPassOk($pass);
        ptOtpCheck($email, 'reset', (string)(input()['code'] ?? ''));
        $a = ptAccByEmail($email); if (!$a) fail('Mã xác minh không đúng.');
        db()->prepare('UPDATE pt_accounts SET pass_hash = ?, updated_at = ? WHERE id = ?')->execute([password_hash($pass, PASSWORD_DEFAULT), lnow(), $a['id']]);
        db()->prepare('UPDATE pt_sessions SET revoked_at = ? WHERE account_id = ? AND revoked_at IS NULL')->execute([lnow(), $a['id']]);
        ptNotify($a, 'system', 'Mật khẩu đã được đặt lại', 'Mọi thiết bị đã bị đăng xuất. Nếu không phải bạn, liên hệ hỗ trợ ngay.', true, true);
        ptLogin(ptAcc((int)$a['id']), 'đặt lại mật khẩu');

    case 'pt_logout':
        requirePost();
        // huỷ phiên này + phiên liên kết (dash ↔ trang giới thiệu) để không còn đường vào lại mà không cần mật khẩu
        if ($a = ptMe()) {
            $sid = (int)$a['_sid']; $l = db()->prepare('SELECT link_id FROM pt_sessions WHERE id = ?'); $l->execute([$sid]); $link = (int)$l->fetchColumn();
            db()->prepare('UPDATE pt_sessions SET revoked_at = ? WHERE revoked_at IS NULL AND account_id = ? AND (id IN (?, ?) OR link_id IN (?, ?))')->execute([lnow(), $a['id'], $sid, $link ?: -1, $sid, $link ?: -1]);
        }
        unset($_SESSION['pt']);
        out(['ok' => true]);

    /* --- đã đăng nhập --- */
    case 'pt_dash':
        $a = ptRequire(); session_write_close_compat();
        $allNotices = ptNoticesOut();
        $pop = array_values(array_filter($allNotices, fn($n) => $n['popup']));
        out(['account' => ptAccOut($a), 'state' => ptState($a), 'notices' => array_slice($allNotices, 0, 12), 'popup' => $pop[0] ?? null,
            'clients' => array_values(array_filter(ptClients(), fn($c) => $c['show']))]);

    case 'pt_live':   // 11.45: trang chủ hỏi mỗi ~15 giây — thiết bị đang online + lưu lượng (nhẹ, không kéo cả dashboard)
        $a = ptRequire(); session_write_close_compat(); $u = ptPx($a);
        out(['live' => $u ? ptLive($u) + ['u' => (int)$u['u'], 'd' => (int)$u['d']] : null]);

    case 'pt_device_block':   // 11.46: khách chặn IP lạ (lỡ chia sẻ link) — node áp dụng trong ~1–2 phút
        $a = ptRequire(); requirePost(); $u = ptPx($a); if (!$u) fail('Bạn chưa có gói nào.');
        pxIpBlockAdd($u, (string)(input()['ip'] ?? ''), 'user', lstr('label', 80) ?: null);
        ptNotify($a, 'system', 'Đã chặn thiết bị ' . (string)input()['ip'], 'Thiết bị dùng IP này không kết nối và không tải được link nữa (tối đa 30 ngày). Nếu link đã bị lộ, hãy đổi liên kết.', false, false);
        out(['ok' => true, 'live' => ptLive($u) + ['u' => (int)$u['u'], 'd' => (int)$u['d']]]);
    case 'pt_device_unblock':
        $a = ptRequire(); requirePost(); $u = ptPx($a); if (!$u) fail('Bạn chưa có gói nào.');
        db()->prepare('DELETE FROM px_ip_block WHERE id = ? AND user_id = ?')->execute([int_in('id'), $u['id']]);
        out(['ok' => true, 'live' => ptLive($u) + ['u' => (int)$u['u'], 'd' => (int)$u['d']]]);

    case 'pt_plans':
        $a = ptRequire(); session_write_close_compat();
        $coinOn = function_exists('ptCheckinOn') && ptCheckinOn();   // 2.56: giá đổi bằng xu điểm danh
        out(['plans' => array_map(fn($p) => array_diff_key($p, ['group_id' => 1, 'capacity' => 1, 'used' => 1, 'raw_prices' => 1]) + ($coinOn ? ['coin_prices' => array_filter(array_combine(array_keys(PT_PERIODS), array_map(fn($k) => ptCoinCost($p, $k), array_keys(PT_PERIODS))), fn($v) => $v !== null)] : []), ptPlans()),
            'state' => ptState($a), 'balance' => (int)$a['balance'], 'coins' => $coinOn ? (int)($a['coins'] ?? 0) : null]);

    case 'pt_quote':
        $a = ptRequire(); session_write_close_compat();
        $p = ptPlan((int)($_GET['plan_id'] ?? 0)); if (!$p || !$p['show']) fail('Không có gói này.', 404);
        $qCur = mb_substr(trim((string)($_GET['currency'] ?? $_SERVER['HTTP_X_CURRENCY'] ?? '')), 0, 8) ?: null;
        out(ptQuote($a, $p, (string)($_GET['period'] ?? ''), mb_substr(trim((string)($_GET['coupon'] ?? '')), 0, 40), false, (int)($_GET['qty'] ?? 1), null, $qCur));

    case 'pt_coin_redeem':   // 2.60: đổi xu lấy GB / thêm ngày
        $a = ptRequire(); requirePost(); ptRate('cr:' . $a['id'], 10); $in = input();
        $r = ptCoinRedeem($a, (string)($in['kind'] ?? ''), (int)($in['n'] ?? 0)); out(['ok' => true, 'redeem' => $r] + ptRewardsOut(ptAcc((int)$a['id'])));
    case 'pt_buy_coins':   // 2.56: đổi xu điểm danh lấy gói
        $a = ptRequire(); requirePost(); ptRate('buy:' . $a['id'], 10);
        $o = ptBuyCoins($a, int_in('plan_id'), (string)(input()['period'] ?? ''));
        out(['ok' => true, 'order' => $o, 'account' => ptAccOut(ptAcc((int)$a['id'])), 'state' => ptState(ptAcc((int)$a['id']))]);
    case 'pt_buy':
        $a = ptRequire(); requirePost(); ptRate('buy:' . $a['id'], 10);
        $bCur = mb_substr(trim((string)(input()['currency'] ?? $_SERVER['HTTP_X_CURRENCY'] ?? '')), 0, 8) ?: null;
        $o = ptBuy((int)$a['id'], int_in('plan_id'), (string)(input()['period'] ?? ''), 'user', mb_substr(trim((string)(input()['coupon'] ?? '')), 0, 40) ?: null, false, max(1, int_in('qty')), null, false, $bCur);
        out(['ok' => true, 'order' => $o, 'account' => ptAccOut(ptAcc((int)$a['id'])), 'state' => ptState(ptAcc((int)$a['id']))]);

    case 'pt_wallet':
        $a = ptRequire(); session_write_close_compat();
        $q = fn($sql) => (function () use ($sql, $a) { $s = db()->prepare($sql); $s->execute([$a['id']]); return $s->fetchAll(); })();
        out(['account' => ptAccOut($a), 'methods' => ptMethods(),
            'topups' => array_map('ptTopupOut', $q('SELECT * FROM pt_topups WHERE account_id = ? ORDER BY id DESC LIMIT 50')),
            'orders' => array_map(fn($o) => ['id' => (int)$o['id'], 'trade_no' => $o['trade_no'], 'plan' => $o['plan_name'], 'period' => $o['period'], 'kind' => $o['kind'], 'price' => (int)$o['price'],
                'credit' => (int)$o['credit'], 'paid' => (int)$o['paid'], 'discount' => (int)($o['discount'] ?? 0), 'coupon' => $o['coupon'] ?? null, 'created_at' => iso($o['created_at'])], $q('SELECT * FROM pt_orders WHERE account_id = ? ORDER BY id DESC LIMIT 50')),
            'ledger' => ptLedgerOut($q('SELECT * FROM pt_ledger WHERE account_id = ? ORDER BY id DESC LIMIT 100'), (int)$a['id'])]);

    case 'pt_topup':
        $a = ptRequire(); requirePost(); ptRate('top:' . $a['id'], 6);
        $in = input();
        $tCur = mb_substr(trim((string)($in['then_currency'] ?? $in['currency'] ?? $_SERVER['HTTP_X_CURRENCY'] ?? '')), 0, 8);
        $then = !empty($in['then_plan']) ? ['plan_id' => (int)$in['then_plan'], 'period' => (string)($in['then_period'] ?? ''), 'coupon' => mb_substr(trim((string)($in['then_coupon'] ?? '')), 0, 40), 'currency' => $tCur ?: null] : null;
        out(['ok' => true, 'topup' => ptTopupCreate($a, (int)($in['amount'] ?? 0), (string)($in['method'] ?? ''), $then)]);

    case 'pt_topup_get':
        $a = ptRequire(); session_write_close_compat();
        $s = db()->prepare('SELECT * FROM pt_topups WHERE id = ? AND account_id = ?'); $s->execute([(int)($_GET['id'] ?? 0), $a['id']]); $t = $s->fetch();
        if (!$t) fail('Không có lệnh nạp này.', 404);
        if ($t['method'] === 'payos' && $t['status'] === 'pending' && $t['ext_id'] && cache()->add('payoschk:' . $t['id'], 1, 8) && ptPayosPaid((string)$t['ext_id'])) {   // 11.34
            try { db()->prepare('INSERT INTO pt_paylog (gw, ext_id, code, amount, topup_id, created_at) VALUES (?,?,?,?,?,?)')->execute(['payos', 'chk:' . $t['ext_id'], $t['code'], (int)$t['amount'], $t['id'], lnow()]); ptTopupPaid($t, (int)$t['amount'], 'payos'); } catch (PDOException $e) {}
            $s->execute([(int)($_GET['id'] ?? 0), $a['id']]); $t = $s->fetch(); $a = ptAcc((int)$a['id']);
        }
        if ($t['method'] === 'jangopay' && ptJpCheck($t)) { $s->execute([(int)($_GET['id'] ?? 0), $a['id']]); $t = $s->fetch(); $a = ptAcc((int)$a['id']); }   // 2.7.0: dự phòng mất webhook
        out(['topup' => ptTopupOut($t), 'balance' => (int)$a['balance']]);

    case 'pt_topup_cancel':
        $a = ptRequire(); requirePost();
        db()->prepare("UPDATE pt_topups SET status = 'cancelled' WHERE id = ? AND account_id = ? AND status = 'pending'")->execute([int_in('id'), $a['id']]);
        out(['ok' => true]);

    case 'pt_sni_check': case 'pt_nodes_probe': case 'pt_nodes_pref':   // 2.58
        nxPortalRoute($action); break;
    case 'pt_sni':   // 2.57: SNI / Host riêng của khách
        $a = ptRequire(); session_write_close_compat();
        $u = ptPx($a); $c = $u ? pxCustomSniOf((int)$u['id']) : ['sni' => '', 'mode' => 'add', 'part' => 'both'];
        $car = nxCarrierOf(clientIp());
        out(['on' => pxCustomSniOn(), 'has_plan' => (bool)$u, 'hosts' => pxCustomSniHosts(), 'tags' => nxSniTags(), 'carrier' => $car, 'carrier_name' => $car ? nxCarrierName($car) : null,
            'carriers' => array_map(fn($k, $c) => ['key' => $k, 'name' => $c['name']], array_keys(nxCarriers()), nxCarriers()), 'reality_hosts' => pxCustomSniRealityHosts(), 'only' => setting('px_custom_sni_only', '0') === '1'] + $c);
    case 'pt_sni_save':
        $a = ptRequire(); requirePost(); ptRate('sni:' . $a['id'], 20);
        if (!pxCustomSniOn()) fail('Tính năng SNI riêng đang tắt.', 403);
        $u = ptPx($a); if (!$u) fail('Bạn chưa có gói nào.');
        $in = input(); $sni = strtolower(trim((string)($in['sni'] ?? '')));
        if ($sni !== '' && !pxCustomSniValid($sni)) fail('Tên miền không hợp lệ (vd: m.example.com).');
        if ($sni !== '' && setting('px_custom_sni_only', '0') === '1' && !in_array($sni, array_merge(pxCustomSniHosts(), pxCustomSniRealityHosts()), true)) fail('Chỉ được chọn tên miền trong danh sách gợi ý.');
        $mode = ($in['mode'] ?? '') === 'replace' ? 'replace' : 'add'; $part = in_array($in['part'] ?? '', ['sni', 'host'], true) ? $in['part'] : 'both';
        db()->prepare('UPDATE px_users SET custom_sni = ?, custom_sni_mode = ?, custom_sni_part = ?, updated_at = ? WHERE id = ?')->execute([$sni !== '' ? $sni : null, $mode, $part, lnow(), $u['id']]);
        out(['ok' => true, 'on' => true, 'has_plan' => true, 'hosts' => pxCustomSniHosts(), 'reality_hosts' => pxCustomSniRealityHosts(), 'only' => setting('px_custom_sni_only', '0') === '1'] + pxCustomSniOf((int)$u['id']));
    case 'pt_sub_reset':
        $a = ptRequire(); requirePost();
        $u = ptPx($a); if (!$u) fail('Bạn chưa có gói nào.');
        db()->prepare('UPDATE px_users SET token = ?, uuid = ?, updated_at = ? WHERE id = ?')->execute([bin2hex(random_bytes(16)), pxUuid(), lnow(), $u['id']]);
        ptNotify($a, 'system', 'Đã đổi liên kết đăng ký', 'Liên kết cũ đã ngừng hoạt động. Nhập lại liên kết mới vào ứng dụng.', false, false);
        out(['ok' => true, 'state' => ptState($a)]);

    case 'pt_prefs':
        $a = ptRequire(); requirePost(); $in = input(); $set = []; $args = [];
        foreach (['auto_renew', 'remind_expire', 'remind_traffic', 'notify_login', 'remind_checkin'] as $k) if (array_key_exists($k, $in)) { $set[] = "$k = ?"; $args[] = !empty($in[$k]) ? 1 : 0; }
        if ($set) db()->prepare('UPDATE pt_accounts SET ' . implode(', ', $set) . ', updated_at = ? WHERE id = ?')->execute([...$args, lnow(), $a['id']]);
        out(['ok' => true, 'account' => ptAccOut(ptAcc((int)$a['id']))]);

    case 'pt_children':        // tài khoản chính xem các tài khoản con (như parent_id của Xboard)
    case 'pt_child_transfer':  // tài khoản chính chuyển số dư cho tài khoản con
        ptFamilyRoute($action);

    case 'pt_invite':
        $a = ptRequire(); session_write_close_compat();
        $q = function (string $sql) use ($a) { $s = db()->prepare($sql); $s->execute([$a['id']]); return $s->fetchAll(); };
        out(['ref' => function_exists('insRefInfo') ? insRefInfo($a) : ['on' => false], 'commission' => (int)$a['commission'], 'rate' => $a['comm_rate'] !== null ? (int)$a['comm_rate'] : (int)ptCfg('pt_comm_rate'),
            'invited' => (int)$q('SELECT COUNT(*) c FROM pt_accounts WHERE invited_by = ?')[0]['c'], 'earned' => (int)$q("SELECT COALESCE(SUM(amount),0) s FROM pt_comm_log WHERE account_id = ? AND status = 'done'")[0]['s'],
            'pending' => (int)$q("SELECT COALESCE(SUM(amount),0) s FROM pt_comm_log WHERE account_id = ? AND status = 'pending'")[0]['s'], 'review' => ptCommManual($a),
            'codes' => array_map(fn($c) => ['id' => (int)$c['id'], 'code' => $c['code'], 'uses' => (int)$c['uses'], 'pv' => (int)($c['pv'] ?? 0), 'created_at' => iso($c['created_at'])], $q('SELECT * FROM pt_invites WHERE account_id = ? ORDER BY id DESC')),
            'max' => (int)ptCfg('pt_invite_max'), 'link' => ptUrl('register?invite='), 'payout' => json_decode((string)($a['payout'] ?? ''), true) ?: null,
            'log' => array_map(fn($c) => ['amount' => (int)$c['amount'], 'status' => $c['status'], 'level' => (int)$c['level'], 'available_at' => iso($c['available_at']), 'created_at' => iso($c['created_at'])], $q('SELECT * FROM pt_comm_log WHERE account_id = ? ORDER BY id DESC LIMIT 50')),
            'withdrawals' => array_map(fn($w) => ['id' => (int)$w['id'], 'amount' => (int)$w['amount'], 'method' => $w['method'], 'status' => $w['status'], 'note' => $w['note'], 'created_at' => iso($w['created_at'])],
                $q("SELECT * FROM pt_withdrawals WHERE account_id = ? AND source = 'commission' ORDER BY id DESC LIMIT 30"))]);

    case 'pt_invite_new':
        $a = ptRequire(); requirePost();
        $c = db()->prepare('SELECT COUNT(*) FROM pt_invites WHERE account_id = ?'); $c->execute([$a['id']]);
        if ((int)$c->fetchColumn() >= max(0, (int)ptCfg('pt_invite_max'))) fail('Bạn đã tạo đủ số mã mời cho phép.');
        do { $code = ptRand(8); $e = db()->prepare('SELECT COUNT(*) FROM pt_invites WHERE code = ?'); $e->execute([$code]); } while ((int)$e->fetchColumn());
        db()->prepare('INSERT INTO pt_invites (code, account_id, created_at) VALUES (?,?,?)')->execute([$code, $a['id'], lnow()]);
        out(['ok' => true, 'code' => $code]);

    case 'pt_invite_del':
        $a = ptRequire(); requirePost();
        db()->prepare('DELETE FROM pt_invites WHERE id = ? AND account_id = ?')->execute([int_in('id'), $a['id']]);
        out(['ok' => true]);

    case 'pt_comm_transfer':
        $a = ptRequire(); requirePost();
        $amt = (int)(input()['amount'] ?? 0); if ($amt <= 0) fail('Nhập số tiền.');
        $u = db()->prepare('UPDATE pt_accounts SET commission = commission - ? WHERE id = ? AND commission >= ?'); $u->execute([$amt, $a['id'], $amt]);
        if ($u->rowCount() !== 1) fail('Hoa hồng không đủ.');
        ptLedger((int)$a['id'], $amt, 'commission', 'Chuyển hoa hồng sang ví');
        out(['ok' => true, 'account' => ptAccOut(ptAcc((int)$a['id']))]);

    case 'pt_withdraw':
        $a = ptRequire(); requirePost();
        // 2.7.3: admin tắt rút hoa hồng cho cả web (pt_withdraw_on) hoặc khoá riêng tài khoản này (withdraw_lock) — vẫn chuyển vào ví được
        if (ptCfg('pt_comm_on') !== '1' || ptCfg('pt_withdraw_on') === '0') fail('Tạm ngừng rút hoa hồng — bạn vẫn có thể chuyển hoa hồng vào ví.', 403);
        if (!empty($a['withdraw_lock'])) fail('Tài khoản của bạn tạm thời không rút được hoa hồng — liên hệ hỗ trợ. Bạn vẫn có thể chuyển hoa hồng vào ví.', 403);
        $amt = (int)(input()['amount'] ?? 0); $method = lstr('method', 40); $info = lstr('info', 300);
        // 11.29: thông tin nhận tiền có cấu trúc (ngân hàng / ví, số tài khoản, chủ tài khoản) — lưu lại cho lần rút sau
        $bank = trim(lstr('bank', 60)); $acc = preg_replace('/\s+/', '', lstr('acc', 40)); $holder = trim(lstr('holder', 80));
        if ($acc !== '' || $holder !== '') {
            if ($acc === '' || $holder === '') fail('Nhập đủ số tài khoản và tên chủ tài khoản.');
            if (!preg_match('/^[A-Za-z0-9._@+-]{4,40}$/D', $acc)) fail('Số tài khoản / số ví không hợp lệ.');
            $info = trim(($bank !== '' ? "Ngân hàng / ví: $bank\n" : '') . "Số tài khoản: $acc\nChủ tài khoản: $holder" . ($info !== '' ? "\nGhi chú: $info" : ''));
            db()->prepare('UPDATE pt_accounts SET payout = ? WHERE id = ?')->execute([json_encode(['method' => $method, 'bank' => $bank, 'acc' => $acc, 'holder' => $holder], JSON_UNESCAPED_UNICODE), $a['id']]);
        }
        if ($amt < (int)ptCfg('pt_withdraw_min')) fail('Rút tối thiểu ' . ptMoney((int)ptCfg('pt_withdraw_min')) . '.');
        if ($method === '' || $info === '') fail('Chọn cách nhận và nhập thông tin nhận tiền.');
        $u = db()->prepare('UPDATE pt_accounts SET commission = commission - ? WHERE id = ? AND commission >= ?'); $u->execute([$amt, $a['id'], $amt]);
        if ($u->rowCount() !== 1) fail('Hoa hồng không đủ.');
        db()->prepare('INSERT INTO pt_withdrawals (account_id, amount, method, info, created_at) VALUES (?,?,?,?,?)')->execute([$a['id'], $amt, $method, $info, lnow()]);
        ptAdminTg("🏦 Yêu cầu rút hoa hồng: {$a['email']} — " . ptMoney($amt) . " qua $method");
        out(['ok' => true]);

    case 'pt_wallet_withdraw':   // 2.8.0: rút tiền từ ví về ngân hàng — trừ ví ngay, admin chuyển tay rồi đánh dấu đã chi (từ chối → hoàn ví)
        $a = ptRequire(); requirePost(); $in = input();
        if (ptCfg('pt_wwd_on') !== '1' || ptCfg('pt_withdraw_on') === '0') fail('Chưa mở rút tiền từ ví.', 403);
        if (!empty($a['withdraw_lock'])) fail('Tài khoản của bạn tạm thời không rút được tiền — liên hệ hỗ trợ.', 403);
        ptRate('wwd:' . $a['id'], 5);
        $amt = (int)($in['amount'] ?? 0); $method = lstr('method', 40);
        $bank = trim(lstr('bank', 60)); $acc = preg_replace('/\s+/', '', lstr('acc', 40)); $holder = trim(lstr('holder', 80)); $memo = lstr('info', 200);
        if ($amt < max(1, (int)ptCfg('pt_wwd_min'))) fail('Rút tối thiểu ' . ptMoney(max(1, (int)ptCfg('pt_wwd_min'))) . '.');
        if ($method === '' || $acc === '' || $holder === '') fail('Chọn cách nhận và nhập đủ số tài khoản, tên chủ tài khoản.');
        if (!preg_match('/^[A-Za-z0-9._@+-]{4,40}$/D', $acc)) fail('Số tài khoản / số ví không hợp lệ.');
        $fee = (int)ceil($amt * max(0, min(50, (float)ptCfg('pt_wwd_fee'))) / 100); $total = $amt + $fee;
        pt2faProof($a, $in);   // có 2FA → cần mã; không có 2FA nhưng có mật khẩu → cần mật khẩu
        $info = trim(($bank !== '' ? "Ngân hàng / ví: $bank\n" : '') . "Số tài khoản: $acc\nChủ tài khoản: $holder" . ($memo !== '' ? "\nGhi chú: $memo" : ''));
        $pdo = db(); $pdo->beginTransaction();
        try {
            $u = $pdo->prepare('UPDATE pt_accounts SET balance = balance - ?, cashable = CASE WHEN cashable > ? THEN cashable - ? ELSE 0 END, updated_at = ? WHERE id = ? AND balance >= ? AND cashable >= ?');
            $u->execute([$total, $total, $total, lnow(), $a['id'], $total, $total]);
            if ($u->rowCount() !== 1) { $pdo->rollBack(); fail('Số tiền rút được không đủ' . ($fee ? ' (gồm phí ' . ptMoney($fee) . ')' : '') . '. Chỉ tiền nạp qua chuyển khoản ngân hàng mới rút về được.'); }
            $pdo->prepare("INSERT INTO pt_withdrawals (account_id, amount, method, info, source, fee, created_at) VALUES (?,?,?,?,'wallet',?,?)")->execute([$a['id'], $amt, $method, $info, $fee, lnow()]);
            $wid = (int)$pdo->lastInsertId();
            $b = (int)$pdo->query('SELECT balance FROM pt_accounts WHERE id = ' . (int)$a['id'])->fetchColumn();
            $pdo->prepare('INSERT INTO pt_ledger (account_id, delta, balance, kind, note, created_at) VALUES (?,?,?,?,?,?)')
                ->execute([$a['id'], -$total, $b, 'withdraw', mb_substr('Rút tiền về ' . $method . ' #' . $wid . ($fee ? ' — phí ' . ptMoney($fee) : ''), 0, 200), lnow()]);
            $pdo->commit();
        } catch (\Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        db()->prepare('UPDATE pt_accounts SET payout = ? WHERE id = ?')->execute([json_encode(['method' => $method, 'bank' => $bank, 'acc' => $acc, 'holder' => $holder], JSON_UNESCAPED_UNICODE), $a['id']]);
        ptAdminTg("🏦 Yêu cầu rút tiền từ ví: {$a['email']} — " . ptMoney($amt) . " qua $method");
        out(['ok' => true, 'account' => ptAccOut(ptAcc((int)$a['id']))]);

    case 'pt_wallet_withdrawals':
        $a = ptRequire(); session_write_close_compat();
        $s = db()->prepare("SELECT * FROM pt_withdrawals WHERE account_id = ? AND source = 'wallet' ORDER BY id DESC LIMIT 30"); $s->execute([$a['id']]);
        out(['withdrawals' => array_map(fn($w) => ['id' => (int)$w['id'], 'amount' => (int)$w['amount'], 'fee' => (int)$w['fee'], 'method' => $w['method'], 'status' => $w['status'], 'note' => $w['note'], 'created_at' => iso($w['created_at'])], $s->fetchAll()),
            'payout' => json_decode((string)($a['payout'] ?? ''), true) ?: null]);

    case 'pt_transfer':   // 2.8.0: chuyển tiền từ ví sang tài khoản khác (theo email) — tiền nhận không rút về ngân hàng được
        $a = ptRequire(); requirePost(); $in = input();
        if (ptCfg('pt_xfer_on') !== '1') fail('Chưa mở chuyển tiền.', 403);
        ptRate('xfer:' . $a['id'], 10);
        $to = ptAccByEmail(strtolower(trim(lstr('email', 190))));
        if (!$to || (int)$to['id'] === (int)$a['id'] || $to['status'] !== 'active') fail('Không tìm thấy tài khoản nhận (hoặc tài khoản đang bị khoá).');
        $amt = (int)($in['amount'] ?? 0); $min = max(1, (int)ptCfg('pt_xfer_min')); $max = (int)ptCfg('pt_xfer_max');
        if ($amt < $min) fail('Chuyển tối thiểu ' . ptMoney($min) . '.');
        $d = db()->prepare("SELECT COALESCE(SUM(-delta), 0) FROM pt_ledger WHERE account_id = ? AND kind = 'xfer' AND delta < 0 AND created_at >= ?"); $d->execute([$a['id'], date('Y-m-d 00:00:00')]);
        $fee = (int)ceil($amt * max(0, min(50, (float)ptCfg('pt_xfer_fee'))) / 100); $total = $amt + $fee;
        if ($max > 0 && (int)$d->fetchColumn() + $total > $max) fail('Vượt hạn mức chuyển trong ngày (' . ptMoney($max) . ').');
        pt2faProof($a, $in);
        $note = lstr('note', 100);
        $pdo = db(); $pdo->beginTransaction();
        try {
            $u = $pdo->prepare('UPDATE pt_accounts SET balance = balance - ?, updated_at = ? WHERE id = ? AND balance >= ?'); $u->execute([$total, lnow(), $a['id'], $total]);
            if ($u->rowCount() !== 1) { $pdo->rollBack(); fail('Số dư không đủ' . ($fee ? ' (gồm phí ' . ptMoney($fee) . ')' : '') . '.'); }
            $pdo->prepare('UPDATE pt_accounts SET balance = balance + ? WHERE id = ?')->execute([$total, $a['id']]);
            ptLedger((int)$a['id'], -$total, 'xfer', 'Chuyển cho ' . $to['email'] . ($fee ? ' — phí ' . ptMoney($fee) : '') . ($note !== '' ? ' · ' . $note : ''));
            ptLedger((int)$to['id'], $amt, 'xfer', 'Nhận từ ' . $a['email'] . ($note !== '' ? ' · ' . $note : ''));
            $pdo->commit();
        } catch (\Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        ptNotify(ptAcc((int)$to['id']), 'order', 'Bạn nhận ' . ptMoney($amt), $a['email'] . ' vừa chuyển vào ví của bạn.' . ($note !== '' ? ' Lời nhắn: ' . $note : ''), false, true);
        out(['ok' => true, 'account' => ptAccOut(ptAcc((int)$a['id']))]);

    case 'pt_tickets':
        $a = ptRequire(); session_write_close_compat();
        $s = db()->prepare('SELECT * FROM pt_tickets WHERE account_id = ? ORDER BY updated_at DESC LIMIT 100'); $s->execute([$a['id']]);
        out(['tickets' => array_map('ptTicketOut', $s->fetchAll())]);

    case 'pt_ticket':
        $a = ptRequire(); session_write_close_compat();
        $s = db()->prepare('SELECT * FROM pt_tickets WHERE id = ? AND account_id = ?'); $s->execute([(int)($_GET['id'] ?? 0), $a['id']]); $t = $s->fetch();
        if (!$t) fail('Không có ticket này.', 404);
        out(['ticket' => ptTicketOut($t, true), 'ai' => ptAiOn()]);

    case 'pt_ticket_new':
        $a = ptRequire(); requirePost(); ptRate('tk:' . $a['id'], 4);
        $sub = lstr('subject', 120); $body = trim(mb_substr((string)(input()['body'] ?? ''), 0, 5000));
        if ($sub === '' || $body === '') fail('Nhập tiêu đề và nội dung.');
        $c = db()->prepare("SELECT COUNT(*) FROM pt_tickets WHERE account_id = ? AND status <> 'closed'"); $c->execute([$a['id']]);
        if ((int)$c->fetchColumn() >= 5) fail('Bạn có quá nhiều ticket đang mở — đóng bớt trước.');
        db()->prepare('INSERT INTO pt_tickets (account_id, subject, level, created_at, updated_at) VALUES (?,?,?,?,?)')->execute([$a['id'], $sub, max(0, min(2, int_in('level'))), lnow(), lnow()]);
        $id = (int)db()->lastInsertId();
        db()->prepare('INSERT INTO pt_ticket_msgs (ticket_id, body, created_at) VALUES (?,?,?)')->execute([$id, $body, lnow()]);
        ptTgTicketNotify($id, $a, $sub, $body);   // 11.21: báo ticket kiểu Xboard
        if (function_exists('insTicketAutoDraft')) insTicketAutoDraft($id);   // 2.51: AI soạn sẵn trả lời
        if (function_exists('plugin_action')) { try { plugin_action('ticket.create.after', ['id' => $id, 'account' => $a, 'subject' => $sub, 'body' => $body]); } catch (\Throwable $pe) {} }
        out(['ok' => true, 'id' => $id]);

    case 'pt_ticket_reply':
        $a = ptRequire(); requirePost(); ptRate('tkr:' . $a['id'], 10);
        $s = db()->prepare('SELECT * FROM pt_tickets WHERE id = ? AND account_id = ?'); $s->execute([int_in('id'), $a['id']]); $t = $s->fetch();
        if (!$t) fail('Không có ticket này.', 404);
        if ($t['status'] === 'closed') fail('Ticket đã đóng — mở ticket mới nếu cần.');
        $body = trim(mb_substr((string)(input()['body'] ?? ''), 0, 5000)); if ($body === '') fail('Nhập nội dung.');
        db()->prepare('INSERT INTO pt_ticket_msgs (ticket_id, body, created_at) VALUES (?,?,?)')->execute([$t['id'], $body, lnow()]);
        db()->prepare("UPDATE pt_tickets SET status = 'open', last_from = 'user', updated_at = ? WHERE id = ?")->execute([lnow(), $t['id']]);
        ptTgTicketNotify((int)$t['id'], $a, (string)$t['subject'], $body);
        if (function_exists('insTicketAutoDraft')) insTicketAutoDraft((int)$t['id']);   // 2.51
        if (function_exists('plugin_action')) { try { plugin_action('ticket.reply.user.after', ['id' => (int)$t['id'], 'account' => $a, 'subject' => (string)$t['subject'], 'body' => $body]); } catch (\Throwable $pe) {} }
        $t = db()->query('SELECT * FROM pt_tickets WHERE id = ' . (int)$t['id'])->fetch();
        out(['ok' => true, 'ticket' => ptTicketOut($t, true)]);

    case 'pt_ticket_close':
        $a = ptRequire(); requirePost();
        $tkId = int_in('id');
        db()->prepare("UPDATE pt_tickets SET status = 'closed', updated_at = ? WHERE id = ? AND account_id = ?")->execute([lnow(), $tkId, $a['id']]);
        if (function_exists('plugin_action')) { try { plugin_action('ticket.close.after', ['id' => $tkId, 'account' => $a]); } catch (\Throwable $pe) {} }
        out(['ok' => true]);

    case 'pt_notices':
        ptRequire(); session_write_close_compat();
        out(['notices' => ptNoticesOut()]);

    case 'pt_notifs':
        $a = ptRequire(); session_write_close_compat();
        $s = db()->prepare('SELECT * FROM pt_notifs WHERE account_id = ? ORDER BY id DESC LIMIT 100'); $s->execute([$a['id']]);
        out(['notifs' => array_map(fn($n) => ['id' => (int)$n['id'], 'kind' => $n['kind'], 'title' => $n['title'], 'body' => (string)$n['body'], 'read' => $n['read_at'] !== null, 'created_at' => iso($n['created_at'])], $s->fetchAll())]);

    case 'pt_notif_read':
        $a = ptRequire(); requirePost();
        $id = int_in('id');
        db()->prepare('UPDATE pt_notifs SET read_at = ? WHERE account_id = ? AND read_at IS NULL' . ($id ? ' AND id = ' . $id : ''))->execute([lnow(), $a['id']]);
        out(['ok' => true]);

    case 'pt_docs':
        $a = ptRequire(); session_write_close_compat();
        if (ptCfg('pt_docs_unpaid') !== '1' && empty($a['plan_id']) && ($a['role'] ?? 'user') === 'user') {
            out(['docs' => [], 'locked' => true]);
        }
        out(['docs' => ptDocsOut(), 'locked' => false]);

    case 'pt_pass':
        $a = ptRequire(); requirePost(); ptRate('pw:' . $a['id'], 5);
        $inPass = input();
        $old = (string)($inPass['old'] ?? ''); $new = (string)($inPass['password'] ?? '');
        if ($a['pass_hash'] !== null) {
            if (!ptPassCheck($a, $old)) fail('Mật khẩu hiện tại không đúng.');
        } else {
            pt2faProof($a, $inPass);
        }
        ptPassOk($new);
        db()->prepare('UPDATE pt_accounts SET pass_hash = ?, updated_at = ? WHERE id = ?')->execute([password_hash($new, PASSWORD_DEFAULT), lnow(), $a['id']]);
        db()->prepare('UPDATE pt_sessions SET revoked_at = ? WHERE account_id = ? AND id <> ? AND revoked_at IS NULL')->execute([lnow(), $a['id'], $a['_sid']]);
        ptNotify($a, 'system', 'Mật khẩu đã được đổi', 'Các thiết bị khác đã bị đăng xuất.', true, true);
        if (function_exists('insSecEvent')) insSecEvent($a, 'password');   // 2.52
        out(['ok' => true]);

    case 'pt_email':
        $a = ptRequire(); requirePost(); ptRate('em:' . $a['id'], 5);
        $inEm = input();
        $email = ptEmailNorm(lstr('email', 190));
        if ($e = ptEmailOk($email)) fail($e);
        if ($a['pass_hash'] !== null) {
            if (!ptPassCheck($a, (string)($inEm['password'] ?? ''))) fail('Mật khẩu không đúng.');
        } else {
            pt2faProof($a, ['code' => (string)($inEm['sec_code'] ?? ''), 'passkey' => $inEm['passkey'] ?? null]);
        }
        if (ptAccByEmail($email)) fail('Email này đã được dùng cho tài khoản khác.');
        ptOtpCheck($email, 'email', (string)($inEm['code'] ?? ''));
        db()->prepare('UPDATE pt_accounts SET email = ?, updated_at = ? WHERE id = ?')->execute([$email, lnow(), $a['id']]);
        if (function_exists('insSecEvent')) insSecEvent($a, 'email', $a['email'] . ' → ' . $email);   // 2.52
        ptMail($a['email'], 'Email đăng nhập đã được đổi', "Email đăng nhập " . ptTitle() . " của bạn đã đổi sang $email. Nếu không phải bạn, liên hệ hỗ trợ ngay.", ['heading' => 'Email đăng nhập đã được đổi', 'button' => ['Liên hệ hỗ trợ', ptUrl('tickets')]]);
        out(['ok' => true, 'account' => ptAccOut(ptAcc((int)$a['id']))]);

    case 'pt_delete':
        $a = ptRequire(); requirePost(); ptRate('del:' . $a['id'], 3);
        $inDel = input();
        if ($a['pass_hash'] !== null) {
            if (!ptPassCheck($a, (string)($inDel['password'] ?? ''))) fail('Mật khẩu không đúng.');
        } else {
            if (ptEmailNorm(lstr('confirm', 190)) !== $a['email']) fail('Gõ đúng email của bạn để xác nhận.');
            pt2faProof($a, $inDel);
        }
        ptDeleteAccount($a);
        unset($_SESSION['pt']);
        out(['ok' => true]);

    case 'pt_login_history':   // 2.37: lịch sử đăng nhập của chính khách
        $a = ptRequire(); session_write_close_compat(); secPortalLoginHistory($a);

    case 'pt_devices':
        $a = ptRequire(); session_write_close_compat();
        $s = db()->prepare('SELECT * FROM pt_sessions WHERE account_id = ? AND revoked_at IS NULL ORDER BY last_seen DESC LIMIT 50'); $s->execute([$a['id']]);
        out(['devices' => array_map(fn($r) => ['id' => (int)$r['id'], 'device' => deviceName((string)$r['ua']), 'ip' => $r['ip'], 'place' => $r['place'], 'created_at' => iso($r['created_at']),
            'last_seen' => iso($r['last_seen']), 'current' => (int)$r['id'] === $a['_sid']], $s->fetchAll())]);

    case 'pt_device_revoke':
        $a = ptRequire(); requirePost();
        $id = int_in('id');
        if ($id) db()->prepare('UPDATE pt_sessions SET revoked_at = ? WHERE id = ? AND account_id = ? AND id <> ?')->execute([lnow(), $id, $a['id'], $a['_sid']]);
        if (function_exists('insSecEvent')) insSecEvent($a, 'revoke', $id ? '#' . $id : 'tất cả');   // 2.52
        else db()->prepare('UPDATE pt_sessions SET revoked_at = ? WHERE account_id = ? AND id <> ? AND revoked_at IS NULL')->execute([lnow(), $a['id'], $a['_sid']]);
        out(['ok' => true]);

    case 'pt_tg_bind':
        $a = ptRequire(); requirePost();
        if (ptCfg('pt_tg_token') === '' || ptCfg('pt_tg_bot') === '') fail('Quản trị viên chưa cấu hình bot Telegram.');
        $code = bin2hex(random_bytes(8));
        db()->prepare('DELETE FROM pt_tg_bind WHERE account_id = ?')->execute([$a['id']]);
        db()->prepare('INSERT INTO pt_tg_bind (code, account_id, expires_at) VALUES (?,?,?)')->execute([$code, $a['id'], gmdate('Y-m-d H:i:s', time() + 900)]);
        out(['link' => 'https://t.me/' . ltrim(ptCfg('pt_tg_bot'), '@') . '?start=' . $code]);

    case 'pt_tg_link':
        $a = ptRequire(); requirePost();
        $t = ptTgCheck((array)(input()['tg'] ?? []));
        db()->prepare('UPDATE pt_accounts SET tg_id = NULL, tg_name = NULL WHERE tg_id = ?')->execute([$t['id']]);
        db()->prepare('UPDATE pt_accounts SET tg_id = ?, tg_name = ? WHERE id = ?')->execute([$t['id'], $t['name'], $a['id']]);
        out(['ok' => true, 'account' => ptAccOut(ptAcc((int)$a['id']))]);

    case 'pt_redeem':
        $a = ptRequire(); requirePost(); ptRate('rd:' . $a['id'], 6); ptRate('rdip:' . clientIp(), 12);
        $msg = ptRedeem($a, lstr('code', 40));
        out(['ok' => true, 'message' => $msg, 'account' => ptAccOut(ptAcc((int)$a['id']))]);

    case 'pt_traffic':
        $a = ptRequire(); session_write_close_compat();
        out(ptTrafficStats($a) + ['nodes_list' => ptNodeList($a)]);

    case 'pt_bg':   // ảnh nền trang đăng nhập do admin tải lên (công khai, cache lâu — tên file đổi mỗi lần tải)
        $bg = ptCfg('pt_auth_bg'); $f = str_starts_with($bg, 'upload:') ? substr($bg, 7) : '';
        $path = ptBgDir() . '/' . $f;
        if ($f === '' || !preg_match('/^bg-[a-f0-9]{16}\.(jpg|png|webp)$/D', $f) || !is_file($path)) fail('Không có ảnh nền.', 404);
        throw new \App\Core\ApiResponse(response()->file($path, ['Content-Type' => ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][pathinfo($f, PATHINFO_EXTENSION)],
            'Cache-Control' => 'public, max-age=604800, immutable', 'X-Content-Type-Options' => 'nosniff']));

    case 'pt_asset':   // logo / favicon / ảnh chia sẻ (công khai; tên file đổi mỗi lần tải → cache lâu)
        $kind = (string)($_GET['k'] ?? ''); if (!isset(PT_ASSETS[$kind])) fail('Không có ảnh.', 404);
        $v = ptCfg(PT_ASSETS[$kind][0]); $f = str_starts_with($v, 'upload:') ? substr($v, 7) : '';
        $path = ptBgDir() . '/' . $f;
        if ($f === '' || !preg_match('/^(logo|favicon|og|mqr|banner)-[a-f0-9]{16}\.(jpg|png|webp|ico)$/D', $f) || !is_file($path)) fail('Không có ảnh.', 404);
        throw new \App\Core\ApiResponse(response()->file($path, ['Content-Type' => PT_IMG_MIME[pathinfo($f, PATHINFO_EXTENSION)],
            'Cache-Control' => 'public, max-age=' . (($_GET['v'] ?? '') === substr($f, -20, 8) ? '31536000, immutable' : '300'), 'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox"]));

    case 'pt_nodes':
        $a = ptRequire(); session_write_close_compat();
        out(['nodes' => ptNodeList($a)]);

    case 'pt_magic_send':
        requirePost(); ptRate('mg:' . clientIp(), 5);
        if (ptCfg('pt_magic_on') !== '1') fail('Chưa bật đăng nhập bằng link.', 400);
        $email = ptEmailNorm(lstr('email', 190)); if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail('Email không đúng định dạng.');
        ptCaptcha(true);
        if (!ptMailReady()) fail('Máy chủ chưa cấu hình gửi email — báo quản trị viên.', 503);
        $acc = ptAccByEmail($email);
        if ($acc && $acc['status'] === 'active') {
            ptRate('mgm:' . $email, 2);
            $tok = bin2hex(random_bytes(20));
            db()->prepare('DELETE FROM pt_otp WHERE email = ? AND purpose = ?')->execute([$email, 'magic']);
            db()->prepare('INSERT INTO pt_otp (email, purpose, code_hash, expires_at, created_at) VALUES (?,?,?,?,?)')->execute([$email, 'magic', hash('sha256', $tok . config('app.key')), gmdate('Y-m-d H:i:s', time() + 900), lnow()]);
            $ml = ptUrl('magic?e=' . rawurlencode($email) . '&t=' . $tok);
            [$sub, $txt] = ptTpl('magic', ['link' => $ml, 'email' => $email]);
            ptMail($email, $sub, $txt, ['button' => ['Đăng nhập ngay', $ml], 'heading' => 'Đăng nhập ' . ptTitle()]);
        }
        out(['ok' => true]);   // không lộ email nào có tài khoản

    case 'pt_magic':
        requirePost(); ptRate('mgl:' . clientIp(), 10);
        $email = ptEmailNorm(lstr('email', 190));
        ptOtpCheck($email, 'magic', (string)(input()['token'] ?? ''));
        $acc = ptAccByEmail($email); if (!$acc) fail('Link không còn hiệu lực.');
        ptLogin($acc, 'link email');

    case 'pt_tg_unbind':
        $a = ptRequire(); requirePost();
        db()->prepare('UPDATE pt_accounts SET tg_id = NULL, tg_name = NULL WHERE id = ?')->execute([$a['id']]);
        out(['ok' => true, 'account' => ptAccOut(ptAcc((int)$a['id']))]);
    }
    fail('Không có thao tác này.', 404);
}
function ptDeleteAccount(array $a): void {
    $id = (int)$a['id'];
    if ($a['px_user_id']) { db()->prepare('DELETE FROM px_users WHERE id = ?')->execute([$a['px_user_id']]); db()->prepare('DELETE FROM px_tpl_user WHERE px_user_id = ?')->execute([$a['px_user_id']]); db()->prepare('DELETE FROM px_alive WHERE user_id = ?')->execute([$a['px_user_id']]); }
    foreach (['pt_sessions', 'pt_notifs', 'pt_invites', 'pt_tg_bind', 'pt_oauth'] as $t) db()->prepare("DELETE FROM $t WHERE account_id = ?")->execute([$id]);
    $tk = db()->prepare('SELECT id FROM pt_tickets WHERE account_id = ?'); $tk->execute([$id]);
    foreach ($tk->fetchAll(PDO::FETCH_COLUMN) as $t) db()->prepare('DELETE FROM pt_ticket_msgs WHERE ticket_id = ?')->execute([$t]);
    db()->prepare('DELETE FROM pt_tickets WHERE account_id = ?')->execute([$id]);
    db()->prepare("UPDATE pt_topups SET status = 'cancelled' WHERE account_id = ? AND status = 'pending'")->execute([$id]);
    db()->prepare('UPDATE pt_accounts SET invited_by = NULL WHERE invited_by = ?')->execute([$id]);
    db()->prepare('DELETE FROM pt_accounts WHERE id = ?')->execute([$id]);
}

/* ======================= Trang quản trị ======================= */
function ptAdminSettings(): array {
    $o = []; foreach (PT_SETTINGS as $k => $d) $o[$k] = in_array($k, PT_SECRETS, true) ? (ptCfg($k) !== '' ? '••••••' : '') : ptCfg($k);
    $o['_tiers'] = function_exists('ptTiers') ? ptTiers() : [];   // 2.2.0: cấp độ đang áp dụng (mặc định khi pt_tiers trống)
    $o['_hooks'] = ['sepay' => ptHookUrl('sepay'), 'casso' => ptHookUrl('casso'), 'pay2s' => ptHookUrl('pay2s'), 'stripe' => ptHookUrl('stripe'), 'nowpayments' => ptHookUrl('nowpayments'), 'epay' => ptHookUrl('epay'), 'coinbase' => ptHookUrl('coinbase'), 'btcpay' => ptHookUrl('btcpay'), 'coinpay' => ptHookUrl('coinpay'), 'payos' => ptHookUrl('payos'), 'zalopay' => ptHookUrl('zalopay'), 'momo' => ptHookUrl('momo'), 'jangopay' => ptHookUrl('jangopay')];
    $o['_url'] = ptBase();
    $o['_oauth'] = ptOauthAdmin();   // 2.5.0
    if (function_exists('insTrialStats')) $o['_trial'] = insTrialStats();   // 2.50
    $o['_ai'] = ['providers' => array_map(fn($k, $d) => ['id' => $k] + $d, array_keys(ptAiProviders()), ptAiProviders()), 'on' => ptAiOn()];   // 2.6.0
    $o['_mail'] = ['ready' => ptMailConfigured(), 'drivers' => array_map(fn($k, $d) => ['id' => $k, 'name' => $d['name'], 'f' => $d['f']], array_keys(ptMailDrivers()), ptMailDrivers())];
    $o['_banks'] = array_map(fn($b) => ['bin' => $b[0], 'code' => $b[1], 'short' => $b[2], 'name' => $b[3]], PT_BANKS);   // 11.38: gợi ý khi gõ mã ngân hàng
    $o['_assets'] = ['logo' => ptAssetUrl('logo'), 'favicon' => ptAssetUrl('favicon'), 'og' => ptAssetUrl('og'), 'mqr' => ptAssetUrl('mqr'), 'banner' => ptAssetUrl('banner')];
    $mapLast = json_decode((string)setting('pt_fx_map_last', ''), true);
    $o['_fx'] = ['cur' => ptCur(), 'rate' => ptCur() === 'USD' ? 1 : ptFxRate(), 'rates' => ptFxRatesOut(), 'last' => json_decode((string)setting('pt_fx_last', ''), true) ?: ($mapLast ? ['rate' => ptFxRate(), 'at' => $mapLast['at'] ?? gmdate('c')] : null)];
    $o['_tg_def'] = array_map(fn($v) => str_replace('\\n', "\n", $v), PT_TG_DEF);
    return $o;
}
function ptPathError(string $p): ?string {
    if (!preg_match('/^[a-z0-9][a-z0-9._-]{1,39}$/D', $p)) return 'Đường dẫn chỉ gồm chữ thường, số, . _ - (2–40 ký tự).';
    global $CFG;
    if ($p === adminPath() || isset($CFG['users'][$p]) || in_array($p, ['api', 'assets', 's', 'v1', 'docs', 'media', 'index.html', 'admin.html', 'portal.html', 'sw.js', 'boot.js', 'icons', 'horizon', 'pulse'], true) || is_file(public_path($p))) return 'Đường dẫn này đã được dùng.';
    return null;
}
const PT_KINDS = [
    'plan' => ['pt_plans', ['name' => 's80', 'content' => 't', 'group_id' => 'in', 'transfer_gb' => 'f', 'speed_limit' => 'i', 'device_limit' => 'i', 'tcp_limit' => 'i', 'reset_method' => 'e:purchase,default,first,none,year_first,year_purchase', 'capacity' => 'i', 'addon_gb' => 'f', 'price_addon' => 'm',
        'price_month' => 'm', 'price_quarter' => 'm', 'price_half_year' => 'm', 'price_year' => 'm', 'price_two_year' => 'm', 'price_three_year' => 'm', 'price_onetime' => 'm', 'price_reset' => 'm',
        'currency' => 's8', 'prices_fx' => 't', 'discount' => 'i',
        'show_plan' => 'b', 'renew' => 'b', 'sort' => 'i']],
    'notice' => ['pt_notices', ['title' => 's160', 'body' => 't', 'img_url' => 's500', 'pinned' => 'b', 'popup' => 'b', 'top_bar' => 'b', 'show_notice' => 'b']],
    'doc' => ['pt_docs', ['category' => 's60', 'title' => 's160', 'body' => 't', 'sort' => 'i', 'show_doc' => 'b']],
    'client' => ['pt_clients', ['name' => 's60', 'platforms' => 's80', 'scheme' => 't', 'flag' => 'e:,clash,singbox,base64', 'download' => 's300', 'icon' => 's300', 'sort' => 'i', 'show_client' => 'b']],
    'coupon' => ['pt_coupons', ['code' => 's40', 'name' => 's80', 'percent' => 'i', 'amount' => 'i', 'max_uses' => 'i', 'per_user' => 'i', 'plan_ids' => 's200', 'periods' => 's200',
        'starts_at' => 'd', 'ends_at' => 'd', 'show_coupon' => 'b', 'for_shop' => 'b']],
];
function portalAdminRoute(string $action): void {
    $me = requireAdmin();
    if (str_starts_with($action, 'admin_pt_shop')) ptShopAdminRoute($action);   // 11.29
    if (str_starts_with($action, 'admin_pt_autocx') && function_exists('auPtAdminRoute')) auPtAdminRoute($action);   // 2.54
    if ($action === 'admin_pt_order_list') ptOrdersAdminRoute($action);   // 11.30
    if (in_array($action, ['admin_pt_flash', 'admin_pt_flash_save', 'admin_pt_flash_del', 'admin_pt_cohort', 'admin_pt_tgapp_setup'], true) && function_exists('grAdminRoute')) grAdminRoute($action, (string)$me);   // 2.61
    if (in_array($action, ['admin_pt_accounts', 'admin_pt_accounts_export', 'admin_pt_account_detail', 'admin_pt_accounts_bulk', 'admin_pt_comms', 'admin_pt_comms_review'], true)) ptUsersAdminRoute($action, (string)$me);   // 11.44
    switch ($action) {

    case 'admin_pt_fx_refresh':
        requirePost();
        ptUsdRatesMap(true);
        adminLog('portal', 'làm mới tỷ giá ngoại tệ');
        out(['ok' => true, 'settings' => ptAdminSettings()]);

    case 'admin_pt_whoami':   // 11.20: trang quản trị hỏi "ai đang vào" — chủ trang (Levals) hay admin cổng khách
        session_write_close_compat();
        $pa = ptMe(); $owner = $pa ? vpnOwner($pa) : false;
        out(['kind' => 'portal', 'owner' => $owner, 'name' => (string)($pa['email'] ?? ''), 'csrf' => (string)($_SESSION['csrf'] ?? ''),
            'portal' => ptOn() ? ptUrl() : null, 'portal_admin' => $pa !== null && ($pa['role'] ?? '') === 'admin', 'admin_path' => adminPath(), 'title' => ptTitle(), 'logo' => ptAssetUrl('logo') ?: null, 'version' => (string)config('app.version'), 'perms' => function_exists('secPermsOf') ? secPermsOf($pa) : null]);

    case 'admin_pt':
        session_write_close_compat();
        $since = gmdate('Y-m-d H:i:s', time() - 30 * 86400);
        $one = fn(string $sql, array $a = []) => (function () use ($sql, $a) { $s = db()->prepare($sql); $s->execute($a); return (int)$s->fetchColumn(); })();
        out(['settings' => ptAdminSettings(), 'currency' => ptCur(), 'decimals' => PT_DEC[ptCur()], 'currencies' => array_keys(PT_DEC),
            'stats' => ['accounts' => $one('SELECT COUNT(*) FROM pt_accounts'), 'active' => $one('SELECT COUNT(*) FROM pt_accounts a JOIN px_users u ON u.id = a.px_user_id WHERE a.plan_id IS NOT NULL AND (u.expired_at IS NULL OR u.expired_at > ?)', [lnow()]),
                'revenue30' => $one('SELECT COALESCE(SUM(paid),0) FROM pt_topups WHERE status = \'paid\' AND paid_at > ?', [$since]), 'orders30' => $one('SELECT COUNT(*) FROM pt_orders WHERE created_at > ?', [$since]),
                'pending_topups' => $one("SELECT COUNT(*) FROM pt_topups WHERE status = 'pending' AND method = 'manual'"), 'open_tickets' => $one("SELECT COUNT(*) FROM pt_tickets WHERE status = 'open' AND last_from = 'user'"),
                'pending_withdrawals' => $one("SELECT COUNT(*) FROM pt_withdrawals WHERE status = 'pending'"), 'balance_total' => $one('SELECT COALESCE(SUM(balance),0) FROM pt_accounts')],
            'plans' => ptPlans(true), 'groups' => array_map(fn($g) => ['id' => (int)$g['id'], 'name' => $g['name']], db()->query('SELECT id, name FROM px_groups ORDER BY id')->fetchAll()),
            'notices' => ptNoticesOut(true), 'docs' => ptDocsOut(true), 'clients' => ptClients(),
            'coupons' => array_map(fn($c) => ['id' => (int)$c['id'], 'code' => $c['code'], 'name' => $c['name'], 'percent' => (int)$c['percent'], 'amount' => (int)$c['amount'], 'max_uses' => (int)$c['max_uses'],
                'per_user' => (int)$c['per_user'], 'plan_ids' => array_values(array_filter(array_map('intval', explode(',', (string)$c['plan_ids'])))), 'periods' => array_values(array_filter(explode(',', (string)$c['periods']))),
                'starts_at' => iso($c['starts_at']), 'ends_at' => iso($c['ends_at']), 'uses' => (int)$c['uses'], 'show' => (bool)$c['show_coupon'], 'for_shop' => (bool)($c['for_shop'] ?? false)], db()->query('SELECT * FROM pt_coupons ORDER BY id DESC')->fetchAll()),
            'invites' => array_map(fn($c) => ['id' => (int)$c['id'], 'code' => $c['code'], 'uses' => (int)$c['uses'], 'max_uses' => (int)$c['max_uses'], 'expires_at' => iso($c['expires_at']), 'note' => $c['note'], 'created_at' => iso($c['created_at'])],
                db()->query('SELECT * FROM pt_invites WHERE account_id IS NULL ORDER BY id DESC')->fetchAll())]);

    case 'admin_pt_settings':
        requirePost(); $in = input(); $changed = [];
        foreach ($in as $k => $v) {
            if (!array_key_exists($k, PT_SETTINGS) || $k === 'pt_tg_secret') continue;
            $v = trim(mb_substr((string)(is_bool($v) ? ($v ? '1' : '0') : $v), 0, ((str_starts_with($k, 'pt_legal_') && $k !== 'pt_legal_email') || in_array($k, ['pt_landing_cfg', 'pt_portal_ui'], true) ? 30000 : ($k === 'pt_tos' || $k === 'pt_manual_note' || $k === 'pt_exit_ips' || str_starts_with($k, 'pt_tpl_') || str_starts_with($k, 'pt_tg_start_') || $k === 'pt_tg_help' || $k === 'pt_tiers' || $k === 'pt_ai_prompt' || $k === 'pt_jp_privkey' || $k === 'pt_jp_pubkey' ? 5000 : 500))));
            if (in_array($k, PT_SECRETS, true) && $v === '••••••') continue;
            if ($k === 'pt_tiers' && $v !== '') { $j = json_decode($v, true); if (!is_array($j) || !$j) fail('Danh sách cấp độ không hợp lệ.'); }
            if ($k === 'pt_checkin_coins' && $v !== '' && !preg_match('/^\s*\d+(\s*[,; ]\s*\d+){0,13}\s*$/D', $v)) fail('Xu điểm danh: nhập các số xu cách nhau bằng dấu phẩy, vd 1,1,1,1,2,2,3.');
            if (in_array($k, ['pt_coin_earn', 'pt_coin_gb', 'pt_coin_day', 'pt_agent_disc', 'pt_agent_max'], true)) { if ($v === '') $v = '0'; if (!ctype_digit($v)) fail('Nhập số nguyên không âm.'); if (in_array($k, ['pt_coin_earn', 'pt_agent_disc'], true) && (int)$v > 90) fail('Tỉ lệ tối đa 90%.'); }
            if ($k === 'pt_coin_value' && $v !== '' && !ctype_digit($v)) fail('Giá trị 1 xu: số nguyên dương (đơn vị nhỏ nhất của tiền tệ), hoặc để trống.');
            if ($k === 'pt_checkin_mb' && $v !== '' && !preg_match('/^\s*\d+(\s*[,; ]\s*\d+){0,13}\s*$/D', $v)) fail('Thưởng điểm danh: nhập các số MB cách nhau bằng dấu phẩy, vd 100,150,200,250,300,400,1024.');
            if ($k === 'pt_path') { $v = strtolower(trim($v, '/ ')); if ($e = ptPathError($v)) fail($e); }
            if ($k === 'pt_host') { $v = strtolower(preg_replace('#^https?://|/.*$#', '', $v)); if ($v !== '' && !preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/D', $v)) fail('Tên miền không hợp lệ.'); }
            if ($k === 'pt_currency' && !isset(PT_DEC[strtoupper($v)])) fail('Đơn vị tiền không hỗ trợ.');
            if ($k === 'pt_fx_currencies') {
                $cs = [];
                foreach (preg_split('/[\s,;]+/', strtoupper($v)) as $cx) if ($cx !== '' && isset(PT_DEC[$cx]) && !in_array($cx, $cs, true)) $cs[] = $cx;
                $v = implode(',', $cs ?: [strtoupper((string)($in['pt_currency'] ?? ptCur()))]);
            }
            if ($k === 'pt_fx_display' && !in_array($v, ['0', '1'], true)) $v = '1';
            if ($k === 'pt_cny_rate' && $v !== '' && (float)$v <= 0) fail('Tỷ giá CNY phải lớn hơn 0.');
            // SEC-007: Kiểm tra chống SSRF và buộc nhập lại khoá bí mật khi đổi địa chỉ máy chủ đích tuỳ chỉnh
            if ($k === 'pt_smtp_host' && $v !== '') {
                try { vpnAssertSafeSmtpHost($v); } catch (\Throwable $e) { fail($e->getMessage()); }
                if ($v !== ptCfg('pt_smtp_host') && ($in['pt_smtp_pass'] ?? '') === '••••••' && ptCfg('pt_smtp_pass') !== '') fail('Khi đổi máy chủ SMTP, hãy nhập lại mật khẩu SMTP để bảo mật.');
            }
            if ($k === 'pt_oa_gitlab_url') {
                $v = rtrim($v, '/'); if ($v === '') $v = 'https://gitlab.com';
                if (!preg_match('#^https://[a-z0-9.-]+\.[a-z]{2,}(:\d+)?(/[a-z0-9._~/-]*)?$#iD', $v)) fail('Địa chỉ GitLab phải bắt đầu bằng https://');
                if ($v !== 'https://gitlab.com') { try { vpnAssertSafeExternalUrl($v); } catch (\Throwable $e) { fail('Địa chỉ GitLab không an toàn: ' . $e->getMessage()); } }
                if ($v !== rtrim(ptCfg('pt_oa_gitlab_url') ?: 'https://gitlab.com', '/') && ($in['pt_oa_gitlab_secret'] ?? '') === '••••••' && ptCfg('pt_oa_gitlab_secret') !== '') fail('Khi đổi máy chủ GitLab, hãy nhập lại Client Secret.');
            }
            if ($k === 'pt_btcpay_url' && $v !== '') {
                $v = rtrim($v, '/');
                if (!preg_match('#^https://[a-z0-9.-]+(:\d+)?(/[^\s]*)?$#iD', $v)) fail('Địa chỉ BTCPay phải bắt đầu bằng https://');
                try { vpnAssertSafeExternalUrl($v); } catch (\Throwable $e) { fail('Địa chỉ BTCPay không an toàn: ' . $e->getMessage()); }
                if ($v !== rtrim(ptCfg('pt_btcpay_url'), '/') && ($in['pt_btcpay_key'] ?? '') === '••••••' && ptCfg('pt_btcpay_key') !== '') fail('Khi đổi địa chỉ BTCPay, hãy nhập lại API Key.');
            }
            if ($k === 'pt_epay_url' && $v !== '') {
                $v = rtrim($v, '/');
                try { vpnAssertSafeExternalUrl($v); } catch (\Throwable $e) { fail('Địa chỉ EPay không an toàn (bắt buộc https:// công cộng): ' . $e->getMessage()); }
                if ($v !== rtrim(ptCfg('pt_epay_url'), '/') && ($in['pt_epay_key'] ?? '') === '••••••' && ptCfg('pt_epay_key') !== '') fail('Khi đổi địa chỉ EPay, hãy nhập lại khoá bí mật.');
            }
            if ($k === 'pt_ai_base' && $v !== '') {
                $v = rtrim($v, '/');
                try { vpnAssertSafeExternalUrl($v); } catch (\Throwable $e) { fail('Địa chỉ máy chủ AI không an toàn (bắt buộc https:// công cộng): ' . $e->getMessage()); }
                if ($v !== rtrim(ptCfg('pt_ai_base'), '/') && ($in['pt_ai_key'] ?? '') === '••••••' && ptCfg('pt_ai_key') !== '') fail('Khi đổi địa chỉ máy chủ AI, hãy nhập lại API Key.');
            }
            if ($k === 'pt_fees') {   // 11.28: chỉ giữ cổng hợp lệ, phí cố định ≥ 0, phần trăm 0–50
                $j = $v === '' ? [] : json_decode($v, true); if (!is_array($j)) fail('Cấu hình phí không hợp lệ.'); $o = [];
                foreach ($j as $m => $f) if (preg_match('/^[a-z]{2,12}$/D', (string)$m) && is_array($f) && ((int)($f['fixed'] ?? 0) > 0 || (float)($f['pct'] ?? 0) > 0)) $o[$m] = ['fixed' => max(0, (int)($f['fixed'] ?? 0)), 'pct' => round(max(0, min(50, (float)($f['pct'] ?? 0))), 2)];
                $v = $o ? json_encode($o) : '';
            }
            if ($k === 'pt_hook_allow') {   // 11.37: "cổng: ip, cidr" mỗi dòng
                $lines = [];
                foreach (preg_split('/\r?\n/', $v) as $l) { $l = trim($l); if ($l === '' || str_starts_with($l, '#')) continue;
                    if (!preg_match('/^([a-z0-9*]+)\s*:\s*(.+)$/iD', $l, $hm) || ($hm[1] !== '*' && !in_array(strtolower($hm[1]), PT_HOOK_GWS, true))) fail('Dòng "' . mb_substr($l, 0, 40) . '" không hợp lệ — viết dạng "pay2s: 1.2.3.4, 5.6.7.0/24" (cổng: ' . implode(', ', PT_HOOK_GWS) . ' hoặc *).');
                    foreach (preg_split('/[\s,]+/', trim($hm[2])) as $x) { if ($x === '') continue; [$ipx, $bits] = array_pad(explode('/', $x, 2), 2, null); $bin = @inet_pton($ipx);
                        if ($bin === false || ($bits !== null && (!ctype_digit($bits) || (int)$bits > strlen($bin) * 8))) fail('"' . mb_substr($x, 0, 40) . '" không phải IP / dải CIDR hợp lệ.'); }
                    $lines[] = strtolower($hm[1]) . ': ' . implode(', ', array_filter(preg_split('/[\s,]+/', trim($hm[2])))); }
                $v = implode("\n", $lines);
            }
            if (in_array($k, ['pt_bank_name', 'pt_manual_name'], true)) $v = ptAccName($v);   // 11.38: VIẾT HOA KHÔNG DẤU
            if ($k === 'pt_landing_hosts') {   // 11.39
                $hs = array_values(array_unique(array_filter(array_map(fn($x) => strtolower(trim(preg_replace('#^https?://|/.*$#', '', $x))), preg_split('/[\s,]+/', $v)))));
                foreach ($hs as $x) { if (!preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/D', $x)) fail('Tên miền "' . $x . '" không hợp lệ.'); if ($x === strtolower(trim((string)($in['pt_host'] ?? ptHost())))) fail('Tên miền trang giới thiệu phải khác tên miền cổng khách.'); }
                if ($hs && trim((string)($in['pt_host'] ?? ptHost())) === '') fail('Đặt "Tên miền cổng khách" (vd dash.levals.org) trước — đăng nhập xong khách sẽ được chuyển sang đó.');
                $v = implode(', ', $hs);
            }
            if ($k === 'pt_landing_faq') $v = mb_substr($v, 0, 8000);
            if ($k === 'pt_order_timeout') $v = (string)max(0, min(43200, (int)$v));   // 11.35: phút, tối đa 30 ngày
            if ($k === 'pt_order_report_wait') $v = (string)max(0, min(720, (int)$v));
            if ($k === 'pt_accent' && $v !== '' && !preg_match('/^#[0-9a-f]{6}$/iD', $v)) fail('Màu nhấn phải dạng #RRGGBB.');
            if ($k === 'pt_auth_bg' && !in_array($v, PT_BG_PRESETS, true) && !preg_match('#^url:https://[^\s"\'<>]+$#D', $v) && !str_starts_with($v, 'upload:')) fail('Ảnh nền không hợp lệ (chọn mẫu, tải ảnh lên hoặc dán link https).');
            if ($k === 'pt_auth_bg' && str_starts_with($v, 'upload:') && $v !== ptCfg('pt_auth_bg')) continue;
            if (in_array($k, ['pt_logo', 'pt_favicon', 'pt_og_image', 'pt_manual_qr', 'pt_shop_banner'], true)) {
                if ($v === ptCfg($k)) continue;
                if (str_starts_with($v, 'upload:')) continue;   // ảnh tải lên chỉ đặt qua admin_pt_asset_upload
                if ($v !== '' && !preg_match('#^url:https://[^\s"\'<>]{4,490}$#D', $v)) fail('Link ảnh phải bắt đầu bằng https://');
                ptAssetDrop($k);
            }
            if ($k === 'pt_seo_index' && !in_array($v, ['0', '1'], true)) $v = '1';
            if ($k === 'pt_captcha' && !in_array($v, ['', 'turnstile', 'recaptcha'], true)) fail('Loại captcha không hợp lệ.');
            if ($k === 'pt_discord_webhook' && $v !== '' && !ptImDiscordHookOk($v)) fail('Webhook Discord phải dạng https://discord.com/api/webhooks/…');
            if ($k === 'pt_slack_webhook' && $v !== '' && !ptImSlackHookOk($v)) fail('Webhook Slack phải dạng https://hooks.slack.com/…');
            if ($k === 'pt_jp_privkey' && $v !== '') { if (!@openssl_pkey_get_private($v)) fail('Khoá riêng JangoPay không đúng định dạng PEM.'); $d = openssl_pkey_get_details(openssl_pkey_get_private($v)); setSetting('pt_jp_pubkey', $d['key'] ?? ''); }
            if ($k === 'pt_jp_pubkey') continue;   // tự sinh từ khoá riêng
            if ($k === 'pt_jp_assets') { $v = implode(',', array_map(fn($x) => strtoupper(explode(':', $x)[0]) . ':' . strtolower(explode(':', $x)[1] ?? ''), array_filter(preg_split('/[\s,;]+/', $v), fn($x) => preg_match('/^[A-Za-z0-9]{2,10}:[A-Za-z0-9_-]{2,20}$/D', $x)))); }
            if ($k === 'pt_ai_provider' && $v !== '' && !isset(ptAiProviders()[$v])) fail('Nhà cung cấp AI không hợp lệ.');
            if ($k === 'pt_mail_driver' && !isset(ptMailDrivers()[$v])) fail('Dịch vụ email không hợp lệ.');
            if ($k === 'pt_mail_domain' && $v !== '' && !preg_match('#^(https?://)?[a-z0-9.-]+\.[a-z]{2,}/?$#iD', $v)) fail('Tên miền / máy chủ email không hợp lệ.');
            if ($k === 'pt_smtp_enc' && !in_array($v, ['tls', 'ssl', 'none'], true)) fail('Kiểu mã hoá SMTP không hợp lệ.');
            if (ptCfg($k) !== $v) { setSetting($k, $k === 'pt_currency' ? strtoupper($v) : $v); $changed[] = $k; if (in_array($k, ['pt_legal_terms', 'pt_legal_privacy', 'pt_legal_cookies'], true)) setSetting('pt_legal_updated', gmdate('Y-m-d')); }
        }
        if ($changed) adminLog('portal', 'đổi cài đặt cổng khách: ' . implode(', ', $changed));
        out(['ok' => true, 'settings' => ptAdminSettings()]);

    case 'admin_pt_save':
        requirePost(); $in = input(); $kind = (string)($in['kind'] ?? '');
        if ($kind === 'invite') {
            $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($in['code'] ?? ''))) ?: ptRand(8);
            if (strlen($code) < 4 || strlen($code) > 24) fail('Mã mời 4–24 ký tự chữ / số.');
            $id = (int)($in['id'] ?? 0); $exp = !empty($in['expires_at']) ? fromIso((string)$in['expires_at']) : null;
            try {
                if ($id) db()->prepare('UPDATE pt_invites SET code = ?, max_uses = ?, expires_at = ?, note = ? WHERE id = ? AND account_id IS NULL')->execute([$code, max(0, (int)($in['max_uses'] ?? 0)), $exp, lstr('note', 120) ?: null, $id]);
                else db()->prepare('INSERT INTO pt_invites (code, max_uses, expires_at, note, created_at) VALUES (?,?,?,?,?)')->execute([$code, max(0, (int)($in['max_uses'] ?? 0)), $exp, lstr('note', 120) ?: null, lnow()]);
            } catch (PDOException $e) { fail('Mã mời này đã tồn tại.'); }
            out(['ok' => true]);
        }
        if (!isset(PT_KINDS[$kind])) fail('Loại dữ liệu không hợp lệ.');
        if ($kind === 'notice') ptEnsureNoticeCols();
        [$table, $fields] = PT_KINDS[$kind]; $cols = []; $vals = [];
        if ($kind === 'plan' && function_exists('insCol') && insCol('pt_plans', 'adblock')) { $fields['adblock'] = 'b'; if (function_exists('pxUsersBump')) pxUsersBump(); }   // 2.49: AdShield cho cả gói
        if ($kind === 'plan' && function_exists('insCol') && insCol('pt_plans', 'family_max')) $fields['family_max'] = 'i';   // 2.52: gói gia đình
        foreach ($fields as $f => $t) {
            $v = $in[$f] ?? null;
            if ($t[0] === 's') $v = mb_substr(trim((string)$v), 0, (int)substr($t, 1));
            elseif ($t === 't') $v = mb_substr((string)$v, 0, 60000);
            elseif ($t === 'i') $v = (int)$v;
            elseif ($t === 'in') $v = (int)$v ?: null;
            elseif ($t === 'f') $v = max(0, (float)$v);
            elseif ($t === 'b') $v = !empty($v) ? 1 : 0;
            elseif ($t === 'm') $v = $v === null || $v === '' ? null : max(0, (int)$v);
            elseif ($t === 'd') $v = !empty($v) ? fromIso((string)$v) : null;
            elseif (str_starts_with($t, 'e:')) { $opts = explode(',', substr($t, 2)); $v = in_array((string)$v, $opts, true) ? (string)$v : $opts[0]; if ($v === '') $v = null; }
            if ($kind === 'notice' && $f === 'img_url') {
                $uv = trim((string)$v);
                if ($uv !== '' && !preg_match('~^(https?://|/(?!/))[^\s"\'<>]+$~iD', $uv)) fail('Link ảnh thông báo phải bắt đầu bằng https:// hoặc /.');
                $v = $uv === '' ? null : $uv;
            }
            if ($kind === 'plan' && $f === 'currency') {
                $uc = strtoupper(trim((string)$v));
                if ($uc !== '' && !isset(PT_DEC[$uc])) fail('Đơn vị tiền của gói không hỗ trợ.');
                $v = $uc === '' ? null : $uc;
            }
            if ($kind === 'plan' && $f === 'prices_fx') {
                $fxIn = is_array($in['prices_fx'] ?? null) ? $in['prices_fx'] : ($v !== '' && $v !== null ? json_decode((string)$v, true) : []);
                if (!is_array($fxIn)) fail('Bảng giá đa tiền tệ không hợp lệ.');
                $allP = array_merge(array_keys(PT_PERIODS), ['reset', 'addon']);
                $fxOut = [];
                foreach ($fxIn as $fc => $fp) {
                    $fc = strtoupper(trim((string)$fc));
                    if (!isset(PT_DEC[$fc]) || !is_array($fp)) continue;
                    foreach ($fp as $pk => $pv) {
                        if (in_array((string)$pk, $allP, true) && $pv !== null && $pv !== '') $fxOut[$fc][(string)$pk] = max(0, (int)$pv);
                    }
                }
                $v = $fxOut ? json_encode($fxOut) : null;
            }
            $cols[] = $f; $vals[] = $v;
        }
        $first = array_key_first($fields); if (($vals[0] ?? '') === '' && in_array($first, ['name', 'title'], true)) fail('Nhập tên / tiêu đề.');
        if ($kind === 'coupon') {
            $vals[0] = strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', (string)$vals[0])); if (strlen($vals[0]) < 3) fail('Mã giảm giá 3–40 ký tự chữ / số.');
            $vals[2] = max(0, min(100, (int)$vals[2])); $vals[3] = max(0, (int)$vals[3]); if (!$vals[2] && !$vals[3]) fail('Nhập % giảm hoặc số tiền giảm.');
        }
        if ($kind === 'doc' && trim((string)$in['title']) === '') fail('Nhập tiêu đề.');
        $id = (int)($in['id'] ?? 0);
        // 11.28: tạo mã giảm giá hàng loạt (như Xboard generate_count) — "mã" thành tiền tố, mỗi mã dùng chung cấu hình
        if ($kind === 'coupon' && !$id && ($gen = (int)($in['gen'] ?? 0)) > 1) {
            $gen = min(500, $gen); $pre = substr($vals[0], 0, 16); $codes = [];
            $ins = db()->prepare("INSERT INTO $table (" . implode(', ', $cols) . ', created_at, updated_at) VALUES (' . implode(',', array_fill(0, count($cols) + 2, '?')) . ')');
            for ($i = 0, $try = 0; $i < $gen && $try < $gen * 3; $try++) { $vals[0] = $pre . '-' . ptRand(8); try { $ins->execute([...$vals, lnow(), lnow()]); $codes[] = $vals[0]; $i++; } catch (PDOException $e) {} }
            adminLog('portal', 'tạo ' . count($codes) . " mã giảm giá $pre-…");
            out(['ok' => true, 'codes' => $codes]);
        }
        try {
            if ($id) db()->prepare("UPDATE $table SET " . implode(', ', array_map(fn($c) => "$c = ?", $cols)) . ', updated_at = ? WHERE id = ?')->execute([...$vals, lnow(), $id]);
            else { db()->prepare("INSERT INTO $table (" . implode(', ', $cols) . ', created_at, updated_at) VALUES (' . implode(',', array_fill(0, count($cols) + 2, '?')) . ')')->execute([...$vals, lnow(), lnow()]); $id = (int)db()->lastInsertId(); }
        } catch (PDOException $e) { if (stripos($e->getMessage(), 'unique') !== false || stripos($e->getMessage(), 'duplicate') !== false) fail('Mã này đã tồn tại.'); throw $e; }
        $applied = null;
        if ($kind === 'plan') {
            ptPlanResched($id);
            // 11.43: như Xboard force_update — đẩy nhóm node / tốc độ / thiết bị / kết nối TCP / lưu lượng mới của gói xuống mọi khách đang gắn gói này
            if (!empty($in['force_update']) && ($p = ptPlan($id))) {
                $st = db()->prepare('UPDATE px_users SET group_id = ?, speed_limit = ?, device_limit = ?, tcp_limit = ?, transfer_enable = ? + addon, updated_at = ? WHERE id IN (SELECT px_user_id FROM pt_accounts WHERE plan_id = ? AND px_user_id IS NOT NULL)');
                $st->execute([$p['group_id'], (int)$p['speed_limit'], (int)$p['device_limit'], (int)($p['tcp_limit'] ?? 0), (int)round((float)$p['transfer_gb'] * 1073741824), lnow(), $id]);
                $applied = $st->rowCount();
            }
        }
        adminLog('portal', "lưu $kind #$id" . ($applied !== null ? " (áp cho $applied khách)" : ''));
        out(['ok' => true, 'id' => $id, 'applied' => $applied]);

    case 'admin_pt_del':
        requirePost(); $kind = (string)(input()['kind'] ?? ''); $id = int_in('id');
        if ($kind === 'invite') { db()->prepare('DELETE FROM pt_invites WHERE id = ?')->execute([$id]); out(['ok' => true]); }
        if (!isset(PT_KINDS[$kind])) fail('Loại dữ liệu không hợp lệ.');
        if ($kind === 'plan') { $c = db()->prepare('SELECT COUNT(*) FROM pt_accounts WHERE plan_id = ?'); $c->execute([$id]); if ((int)$c->fetchColumn()) fail('Còn khách đang dùng gói này — ẩn gói thay vì xoá.'); }
        db()->prepare('DELETE FROM ' . PT_KINDS[$kind][0] . ' WHERE id = ?')->execute([$id]);
        adminLog('portal', "xoá $kind #$id");
        out(['ok' => true]);

    case 'admin_pt_account':
        requirePost(); $in = input(); $a = ptAcc(int_in('id')); if (!$a) fail('Không có tài khoản này.', 404);
        $op = (string)($in['op'] ?? '');
        // 11.20: admin cổng khách không được đụng vào tài khoản admin khác (chỉ chủ trang)
        if (($a['role'] ?? 'user') === 'admin' && !ptOwner() && ($GLOBALS['ADMIN_ACTOR'] ?? '') !== 'khách:' . $a['email']) fail('Tài khoản quản trị chỉ chủ trang mới chỉnh được.', 403);
        switch ($op) {
            case 'balance':
                $d = (int)($in['amount'] ?? 0); if ($d === 0) fail('Nhập số tiền (âm để trừ).');
                if ($a['balance'] + $d < 0) fail('Số dư sẽ âm.');
                ptLedger((int)$a['id'], $d, 'admin', lstr('note', 160) ?: 'Quản trị viên điều chỉnh');
                adminLog('portal', "số dư {$a['email']} " . ($d > 0 ? '+' : '') . $d);
                break;
            case 'plan':
                $pid = (int)($in['plan_id'] ?? 0); $p = $pid ? ptPlan($pid) : null; if ($pid && !$p) fail('Không có gói này.');
                $u = ptPxEnsure($a);
                if (!$p) { db()->prepare('UPDATE pt_accounts SET plan_id = NULL WHERE id = ?')->execute([$a['id']]); db()->prepare('UPDATE px_users SET expired_at = ? WHERE id = ?')->execute([lnow(), $u['id']]); }
                else {
                    $exp = !empty($in['expired_at']) ? fromIso((string)$in['expired_at']) : null; $gb = isset($in['transfer_gb']) && $in['transfer_gb'] !== '' ? (float)$in['transfer_gb'] : $p['transfer_gb'];
                    db()->prepare('UPDATE px_users SET group_id = ?, transfer_enable = ?, expired_at = ?, speed_limit = ?, device_limit = ?, tcp_limit = ?, enabled = 1, reset_day = ?, updated_at = ? WHERE id = ?')
                        ->execute([$p['group_id'], (int)round($gb * 1073741824), $exp, $p['speed_limit'], $p['device_limit'], (int)($p['tcp_limit'] ?? 0), ptResetSched($p, $exp)[0], lnow(), $u['id']]);
                    db()->prepare('UPDATE px_users SET reset_month = ?, addon = 0 WHERE id = ?')->execute([ptResetSched($p, $exp)[1], $u['id']]);
                    db()->prepare('UPDATE pt_accounts SET plan_id = ?, last_period = ?, last_paid = 0, period_start = ? WHERE id = ?')->execute([$p['id'], $exp ? ($a['last_period'] && $a['last_period'] !== 'onetime' ? $a['last_period'] : 'month') : 'onetime', lnow(), $a['id']]);
                }
                adminLog('portal', "đặt gói cho {$a['email']}: " . ($p['name'] ?? 'không có'));
                break;
            case 'edit': ptAccEdit($a, $in, (string)$me); break;   // 11.44 như Xboard user/update
            case 'reset_secret':   // 11.44: UUID + link đăng ký mới (link cũ ngừng chạy)
                $u = ptPxEnsure($a); db()->prepare('UPDATE px_users SET uuid = ?, token = ?, updated_at = ? WHERE id = ?')->execute([pxUuid(), bin2hex(random_bytes(16)), lnow(), $u['id']]);
                adminLog('portal', "đặt lại UUID + link đăng ký {$a['email']}"); break;
            case 'ip_block': $u = ptPxEnsure($a); pxIpBlockAdd($u, (string)($in['ip'] ?? ''), 'admin', lstr('label', 80) ?: null); adminLog('portal', "chặn IP {$in['ip']} của {$a['email']}"); break;   // 11.46
            case 'ip_unblock': if ($a['px_user_id']) db()->prepare('DELETE FROM px_ip_block WHERE id = ? AND user_id = ?')->execute([(int)($in['block_id'] ?? 0), $a['px_user_id']]); adminLog('portal', "bỏ chặn IP của {$a['email']}"); break;
            case 'reset_traffic': if ($a['px_user_id']) pxResetTraffic((int)$a['px_user_id'], 'manual'); adminLog('portal', "đặt lại lưu lượng {$a['email']}"); break;
            case 'reset_day':   // đặt lịch đặt lại riêng cho khách (ngày 1–28; tháng 0 = hằng tháng)
                if ($a['px_user_id']) db()->prepare('UPDATE px_users SET reset_day = ?, reset_month = ? WHERE id = ?')->execute([max(0, min(28, (int)($in['day'] ?? 0))), max(0, min(12, (int)($in['month'] ?? 0))), $a['px_user_id']]);
                break;
            case 'ban':
                if (!empty($a['susp_since'])) secResume(['susp_comp' => 0] + $a, (string)$me, false, false);   // khoá vĩnh viễn thay cho tạm ngưng
                db()->prepare("UPDATE pt_accounts SET status = 'banned', ban_reason = ? WHERE id = ?")->execute([lstr('reason', 200) ?: null, $a['id']]);
                db()->prepare('UPDATE pt_sessions SET revoked_at = ? WHERE account_id = ? AND revoked_at IS NULL')->execute([lnow(), $a['id']]);
                if ($a['px_user_id']) db()->prepare('UPDATE px_users SET enabled = 0 WHERE id = ?')->execute([$a['px_user_id']]);
                ptCommCancel((int)$a['id']);
                adminLog('portal', "khoá khách {$a['email']}"); break;
            case 'suspend': secSuspendOp($a, $in, (string)$me); break;   // 2.37: tạm ngưng theo thời gian
            case 'resume':
                if (empty($a['susp_since'])) fail('Khách này không bị tạm ngưng.');
                $bonus = secResume($a, (string)$me, false, !array_key_exists('notify', $in) || !empty($in['notify']));
                out(['ok' => true, 'bonus' => $bonus]);
            case 'unban':
                if (!empty($a['susp_since'])) { secResume($a, (string)$me); break; }
                db()->prepare("UPDATE pt_accounts SET status = 'active', ban_reason = NULL WHERE id = ?")->execute([$a['id']]);
                if ($a['px_user_id']) db()->prepare('UPDATE px_users SET enabled = 1 WHERE id = ?')->execute([$a['px_user_id']]);
                adminLog('portal', "mở khoá khách {$a['email']}"); break;
            case 'role':   // 11.20: chỉ chủ web (admin Levals) mới cấp / thu quyền admin; admin cổng khách đổi được user ↔ staff của người khác
                $role = in_array($in['role'] ?? '', ['staff', 'admin', 'agent'], true) ? (string)$in['role'] : 'user';
                if (($role === 'admin' || ($a['role'] ?? 'user') === 'admin') && !ptOwner()) fail('Chỉ chủ trang (tài khoản quản trị Levals) mới cấp hoặc thu quyền admin.', 403);
                db()->prepare('UPDATE pt_accounts SET role = ? WHERE id = ?')->execute([$role, $a['id']]);
                adminLog('portal', "vai trò {$a['email']}: " . ['user' => 'khách', 'staff' => 'nhân viên', 'admin' => 'quản trị', 'agent' => 'đại lý'][$role]); break;
            case 'agent_disc':   // 2.60: chiết khấu riêng của đại lý (trống = mức chung)
                $v = $in['disc'] ?? null; $v = ($v === null || $v === '') ? null : max(0, min(90, (int)$v));
                db()->prepare('UPDATE pt_accounts SET agent_disc = ? WHERE id = ?')->execute([$v, $a['id']]);
                adminLog('portal', "chiết khấu đại lý {$a['email']}: " . ($v === null ? 'mức chung' : "$v%")); break;
            case 'comm_rate': db()->prepare('UPDATE pt_accounts SET comm_rate = ? WHERE id = ?')->execute([isset($in['rate']) && $in['rate'] !== '' && $in['rate'] !== null ? max(0, min(100, (int)$in['rate'])) : null, $a['id']]); break;
            case 'logout': db()->prepare('UPDATE pt_sessions SET revoked_at = ? WHERE account_id = ? AND revoked_at IS NULL')->execute([lnow(), $a['id']]); break;
            case 'password':
                $pw = ptRand(12, 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789');
                db()->prepare('UPDATE pt_accounts SET pass_hash = ? WHERE id = ?')->execute([password_hash($pw, PASSWORD_DEFAULT), $a['id']]);
                db()->prepare('UPDATE pt_sessions SET revoked_at = ? WHERE account_id = ? AND revoked_at IS NULL')->execute([lnow(), $a['id']]);
                adminLog('portal', "đặt mật khẩu tạm cho {$a['email']}");
                out(['ok' => true, 'password' => $pw]);
            case 'send_mail':
                $rawTitle = lstr('title', 160); if ($rawTitle === '') fail('Nhập tiêu đề email / thông báo.');
                $rawBody = trim(mb_substr((string)($in['body'] ?? ''), 0, 5000));
                $sendEmail = !array_key_exists('email', $in) || !empty($in['email']);
                $saveInbox = !array_key_exists('inbox', $in) || !empty($in['inbox']);
                $sendTg = !empty($in['tg']);
                if (!$sendEmail && !$saveInbox && !$sendTg) fail('Chọn ít nhất một kênh gửi (Email, Hộp thư web hoặc Telegram).');
                if ($sendEmail && !$saveInbox && !$sendTg && !ptMailReady()) fail('Chưa cấu hình máy chủ gửi email (SMTP / Mail API) trong mục Cài đặt hệ thống → Email & thông báo.');
                $pTitle = strtr($rawTitle, ['{email}' => $a['email'], '{id}' => (string)$a['id'], '{title}' => ptTitle()]);
                $pBody = strtr($rawBody, ['{email}' => $a['email'], '{id}' => (string)$a['id'], '{title}' => ptTitle(), '{url}' => ptUrl()]);
                if ($saveInbox) {
                    ptNotify($a, 'system', $pTitle, $pBody, $sendEmail, $sendTg);
                } else {
                    if ($sendEmail) { [$sub, $txt] = ptTpl('notify', ['title' => $pTitle, 'body' => $pBody, 'link' => ptUrl(), 'email' => $a['email']]); ptMail($a['email'], $sub, $txt, ['button' => ['Mở bảng điều khiển', ptUrl()], 'heading' => $pTitle]); }
                    if ($sendTg) { ptTg($a['tg_id'] ?? null, $pTitle . ($pBody !== '' ? "\n\n" . $pBody : '')); ptImUser($a, $pTitle . ($pBody !== '' ? "\n\n" . $pBody : '')); }
                }
                adminLog('portal', "gửi email/thông báo riêng tới {$a['email']}: $pTitle");
                out(['ok' => true, 'mail_ready' => ptMailReady()]);
            case 'delete': ptCommCancel((int)$a['id']); ptDeleteAccount($a); adminLog('portal', "xoá khách {$a['email']}"); out(['ok' => true]);
            default: fail('Thao tác không hợp lệ.');
        }
        out(['ok' => true]);

    case 'admin_pt_topups':
        session_write_close_compat();
        $st = (string)($_GET['status'] ?? ''); $w = in_array($st, ['pending', 'paid', 'cancelled', 'expired', 'failed'], true) ? 'WHERE t.status = ' . db()->quote($st) : '';
        $rows = db()->query("SELECT t.*, a.email FROM pt_topups t LEFT JOIN pt_accounts a ON a.id = t.account_id $w ORDER BY t.id DESC LIMIT 200")->fetchAll();
        $logs = db()->query('SELECT * FROM pt_paylog WHERE topup_id IS NULL ORDER BY id DESC LIMIT 50')->fetchAll();
        out(['topups' => array_map(fn($t) => ptTopupOut($t) + ['email' => $t['email'], 'account_id' => (int)$t['account_id']], $rows),
            'unmatched' => array_map(fn($l) => ['id' => (int)$l['id'], 'gw' => $l['gw'], 'amount' => (int)$l['amount'], 'content' => $l['content'], 'created_at' => iso($l['created_at'])], $logs),
            'orders' => array_map(fn($o) => ['id' => (int)$o['id'], 'trade_no' => $o['trade_no'], 'email' => $o['email'], 'plan' => $o['plan_name'], 'period' => $o['period'], 'kind' => $o['kind'], 'paid' => (int)$o['paid'], 'created_at' => iso($o['created_at'])],
                db()->query('SELECT o.*, a.email FROM pt_orders o LEFT JOIN pt_accounts a ON a.id = o.account_id ORDER BY o.id DESC LIMIT 100')->fetchAll())]);

    case 'admin_pt_assign':   // 11.33: gán gói cho khách (như Xboard Admin → Đơn hàng → Gán đơn)
        requirePost(); $in = input();
        $email = ptEmailNorm(lstr('email', 190)); $a = $email !== '' ? ptAccByEmail($email) : ptAcc((int)($in['account_id'] ?? 0));
        if (!$a) fail('Không có khách hàng này.', 404);
        $plan = ptPlan((int)($in['plan_id'] ?? 0)); if (!$plan) fail('Chọn gói.');
        $period = (string)($in['period'] ?? ''); if (!isset(PT_PERIODS[$period]) && $period !== 'reset') fail('Chọn chu kỳ.');
        $amount = max(0, (int)($in['amount'] ?? 0)); $mode = (string)($in['mode'] ?? 'paid');
        if ($mode === 'pending') {
            if ($amount <= 0) fail('Đơn chờ thanh toán cần số tiền > 0 — gói tặng thì chọn "Kích hoạt ngay".');
            $p = db()->prepare("SELECT COUNT(*) FROM pt_topups WHERE account_id = ? AND status = 'pending' AND then_buy LIKE '%\"price\"%'"); $p->execute([$a['id']]);
            if ((int)$p->fetchColumn()) fail('Khách đang có đơn gán chờ thanh toán — huỷ đơn đó trước (như Xboard).');
            do { $code = 'SG' . ptRand(8); $c = db()->prepare('SELECT COUNT(*) FROM pt_topups WHERE code = ?'); $c->execute([$code]); } while ((int)$c->fetchColumn());
            $note = 'Gán gói ' . $plan['name'] . ' · ' . ($period === 'reset' ? 'mua lại lưu lượng' : $period) . ' (bởi quản trị viên)';
            db()->prepare('INSERT INTO pt_topups (code, account_id, amount, fee, method, status, then_buy, note, created_at) VALUES (?,?,?,?,?,?,?,?,?)')
                ->execute([$code, $a['id'], $amount, 0, 'manual', 'pending', json_encode(['plan_id' => $plan['id'], 'period' => $period, 'price' => $amount, 'by' => $me]), $note, lnow()]);
            ptNotify($a, 'order', 'Bạn có đơn chờ thanh toán: ' . $plan['name'], 'Quản trị viên đã tạo đơn ' . $code . ' — ' . ptMoney($amount) . '. Mở Đơn hàng để thanh toán; trả xong gói tự kích hoạt.', true, true);
            adminLog('portal', "gán đơn chờ thanh toán {$a['email']}: {$plan['name']} $period " . ptMoney($amount));
            out(['ok' => true, 'pending' => true, 'code' => $code]);
        }
        if (!in_array($mode, ['paid', 'wallet'], true)) fail('Cách thu không hợp lệ.');
        $o = ptBuy((int)$a['id'], (int)$plan['id'], $period, 'admin', null, false, 1, $amount, $mode === 'paid');
        adminLog('portal', 'gán gói ' . $plan['name'] . " ($period) cho {$a['email']} — " . ($mode === 'paid' ? 'đã thu ngoài' : 'trừ ví') . ' ' . ptMoney($amount));
        out(['ok' => true, 'order' => $o]);

    case 'admin_pt_search':   // Levals QuickFind™ (2.32): ô tìm nhanh Ctrl+K — khách, người dùng proxy, đơn / nạp tiền, node, ticket
        requireAdmin(); session_write_close_compat();
        out(['results' => ptAdminSearch((string)($_GET['q'] ?? ''))]);
    case 'admin_pt_orders':   // 11.28: danh sách đơn toàn trang (tìm mã đơn / email, lọc loại, phân trang)
        session_write_close_compat();
        $q = trim((string)($_GET['q'] ?? '')); $kind = (string)($_GET['kind'] ?? ''); $page = max(1, (int)($_GET['page'] ?? 1)); $per = 30; $w = []; $args = [];
        if ($q !== '') { $w[] = '(o.trade_no LIKE ? OR a.email LIKE ? OR o.coupon = ?)'; array_push($args, '%' . $q . '%', '%' . $q . '%', strtoupper($q)); }
        if (in_array($kind, ['new', 'renew', 'change', 'reset', 'addon', 'gift', 'auto'], true)) { $w[] = 'o.kind = ?'; $args[] = $kind; }
        $wh = $w ? 'WHERE ' . implode(' AND ', $w) : '';
        $c = db()->prepare("SELECT COUNT(*), COALESCE(SUM(o.paid),0) FROM pt_orders o LEFT JOIN pt_accounts a ON a.id = o.account_id $wh"); $c->execute($args); [$total, $sum] = $c->fetch(PDO::FETCH_NUM);
        $s = db()->prepare("SELECT o.*, a.email FROM pt_orders o LEFT JOIN pt_accounts a ON a.id = o.account_id $wh ORDER BY o.id DESC LIMIT $per OFFSET " . (($page - 1) * $per)); $s->execute($args);
        out(['total' => (int)$total, 'sum' => (int)$sum, 'per' => $per, 'orders' => array_map(fn($o) => ['id' => (int)$o['id'], 'trade_no' => $o['trade_no'], 'account_id' => (int)$o['account_id'], 'email' => $o['email'],
            'plan' => $o['plan_name'], 'period' => $o['period'], 'kind' => $o['kind'], 'price' => (int)$o['price'], 'credit' => (int)$o['credit'], 'paid' => (int)$o['paid'],
            'discount' => (int)($o['discount'] ?? 0), 'coupon' => $o['coupon'] ?? null, 'created_at' => iso($o['created_at'])], $s->fetchAll())]);

    case 'admin_pt_account_gen':   // 11.28: tạo khách hàng loạt (Xboard user/generate): danh sách email hoặc tiền tố + số lượng, mật khẩu chung hoặc ngẫu nhiên, gói tuỳ chọn
        requirePost(); $in = input();
        $list = array_values(array_unique(array_filter(array_map(fn($e) => ptEmailNorm(trim($e)), preg_split('/[\s,;]+/', (string)($in['emails'] ?? ''))))));
        if (!$list) {
            $pre = strtolower(preg_replace('/[^a-z0-9._-]/i', '', (string)($in['prefix'] ?? ''))); $dom = strtolower(trim((string)($in['domain'] ?? ''), "@ \t"));
            $n = max(0, min(500, (int)($in['count'] ?? 0)));
            if ($n < 1 || !preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/D', $dom)) fail('Nhập danh sách email, hoặc tên miền + số lượng.');
            for ($i = 0; $i < $n; $i++) $list[] = ($pre !== '' ? $pre . '.' : '') . strtolower(ptRand(8, 'abcdefghjkmnpqrstuvwxyz23456789')) . '@' . $dom;
        }
        if (count($list) > 500) fail('Tối đa 500 tài khoản mỗi lần.');
        $pw = (string)($in['password'] ?? ''); if ($pw !== '' && mb_strlen($pw) < 8) fail('Mật khẩu chung tối thiểu 8 ký tự (để trống = mỗi người một mật khẩu ngẫu nhiên).');
        $plan = !empty($in['plan_id']) ? ptPlan((int)$in['plan_id']) : null; if (!empty($in['plan_id']) && !$plan) fail('Không có gói này.');
        $exp = !empty($in['expired_at']) ? fromIso((string)$in['expired_at']) : null;
        $out = []; $skip = [];
        foreach ($list as $email) {
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || ptAccByEmail($email)) { $skip[] = $email; continue; }
            $p = $pw !== '' ? $pw : ptRand(10, 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789'); $now = lnow();
            db()->prepare('INSERT INTO pt_accounts (email, pass_hash, email_canon, created_at, updated_at) VALUES (?,?,?,?,?)')->execute([$email, password_hash($p, PASSWORD_DEFAULT), ptCanon($email), $now, $now]);
            $a = ptAcc((int)db()->lastInsertId());
            if ($plan) {
                $u = ptPxEnsure($a);
                db()->prepare('UPDATE px_users SET group_id = ?, transfer_enable = ?, expired_at = ?, speed_limit = ?, device_limit = ?, tcp_limit = ?, enabled = 1, reset_day = ?, reset_month = ?, updated_at = ? WHERE id = ?')
                    ->execute([$plan['group_id'], (int)round($plan['transfer_gb'] * 1073741824), $exp, $plan['speed_limit'], $plan['device_limit'], (int)($plan['tcp_limit'] ?? 0), ptResetSched($plan, $exp)[0], ptResetSched($plan, $exp)[1], lnow(), $u['id']]);
                db()->prepare('UPDATE pt_accounts SET plan_id = ?, last_period = ?, last_paid = 0, period_start = ? WHERE id = ?')->execute([$plan['id'], $exp ? 'month' : 'onetime', lnow(), $a['id']]);
            }
            $out[] = ['email' => $email, 'password' => $p];
        }
        adminLog('portal', 'tạo hàng loạt ' . count($out) . ' khách' . ($plan ? ' (gói ' . $plan['name'] . ')' : ''));
        out(['ok' => true, 'created' => $out, 'skipped' => $skip]);

    case 'admin_pt_reset_log':   // 11.28: nhật ký đặt lại lưu lượng của 1 khách (TrafficResetLog)
        session_write_close_compat(); $a = ptAcc((int)($_GET['id'] ?? 0)); if (!$a) fail('Không có tài khoản này.', 404);
        $s = db()->prepare('SELECT * FROM px_reset_log WHERE user_id = ? ORDER BY id DESC LIMIT 50'); $s->execute([(int)$a['px_user_id']]);
        out(['log' => array_map(fn($r) => ['kind' => $r['kind'], 'by' => $r['by_who'], 'u' => (int)$r['u'], 'd' => (int)$r['d'], 'te' => (int)$r['total'], 'created_at' => iso($r['created_at'])], $s->fetchAll())]);

    case 'admin_pt_hooklog':   // 11.37: nhật ký webhook + tóm tắt theo cổng (24 giờ)
        requireAdmin(); session_write_close_compat();
        $since = gmdate('Y-m-d H:i:s', time() - 86400); $gwf = (string)($_GET['gw'] ?? ''); $only = (string)($_GET['only'] ?? '');
        $w = []; $args = [];
        if ($gwf !== '' && in_array($gwf, PT_HOOK_GWS, true)) { $w[] = 'gw = ?'; $args[] = $gwf; }
        if ($only === 'deny') $w[] = 'status >= 400'; elseif ($only === 'ok') $w[] = 'status < 400';
        $st = db()->prepare('SELECT * FROM pt_hooklog' . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY id DESC LIMIT 150'); $st->execute($args);
        $sum = db()->prepare("SELECT gw, SUM(CASE WHEN status < 400 THEN 1 ELSE 0 END) AS ok, SUM(CASE WHEN status >= 400 THEN 1 ELSE 0 END) AS bad, MAX(CASE WHEN status < 400 THEN created_at END) AS last_ok FROM pt_hooklog WHERE created_at >= ? GROUP BY gw"); $sum->execute([$since]);
        $lastOk = []; foreach (db()->query("SELECT gw, MAX(created_at) AS t FROM pt_hooklog WHERE status < 400 GROUP BY gw") as $r) $lastOk[$r['gw']] = iso($r['t']);
        out(['log' => array_map(fn($r) => ['id' => (int)$r['id'], 'gw' => $r['gw'], 'ip' => $r['ip'], 'method' => $r['method'], 'status' => (int)$r['status'], 'reason' => $r['reason'], 'at' => iso($r['created_at'])], $st->fetchAll()),
            'summary' => array_map(fn($r) => ['gw' => $r['gw'], 'ok' => (int)$r['ok'], 'bad' => (int)$r['bad']], $sum->fetchAll()), 'last_ok' => $lastOk, 'gateways' => PT_HOOK_GWS]);

    case 'admin_pt_topup':
        requirePost(); $s = db()->prepare('SELECT * FROM pt_topups WHERE id = ?'); $s->execute([int_in('id')]); $t = $s->fetch(); if (!$t) fail('Không có lệnh nạp này.', 404);
        if ((string)(input()['op'] ?? '') === 'approve') {
            $amt = (int)(input()['amount'] ?? 0) ?: (int)$t['amount'];
            if (!ptTopupPaid($t, $amt, 'duyệt bởi ' . $me)) fail('Lệnh này đã xử lý rồi.');
            adminLog('portal', "duyệt nạp {$t['code']} " . $amt);
        } else {
            $u = db()->prepare("UPDATE pt_topups SET status = 'cancelled', note = ? WHERE id = ? AND status = 'pending'"); $u->execute([lstr('note', 300) ?: $t['note'], $t['id']]);
            if ($u->rowCount() && ($ac = ptAcc((int)$t['account_id']))) ptNotify($ac, 'order', 'Lệnh nạp ' . $t['code'] . ' bị từ chối', (lstr('note', 300) ? 'Lý do: ' . lstr('note', 300) . '. ' : '') . 'Chưa nhận được tiền cho đơn này — nếu bạn đã chuyển, hãy mở ticket kèm ảnh giao dịch.');   // 11.30
            adminLog('portal', "từ chối nạp {$t['code']}");
        }
        out(['ok' => true]);

    case 'admin_pt_withdrawals':
        session_write_close_compat();
        out(['withdrawals' => array_map(fn($w) => ['id' => (int)$w['id'], 'email' => $w['email'], 'amount' => (int)$w['amount'], 'method' => $w['method'], 'info' => $w['info'], 'status' => $w['status'], 'note' => $w['note'], 'source' => $w['source'] ?? 'commission', 'fee' => (int)($w['fee'] ?? 0),
            'created_at' => iso($w['created_at']), 'done_at' => iso($w['done_at'])], db()->query('SELECT w.*, a.email FROM pt_withdrawals w LEFT JOIN pt_accounts a ON a.id = w.account_id ORDER BY w.status = \'pending\' DESC, w.id DESC LIMIT 200')->fetchAll())]);

    case 'admin_pt_withdraw':
        requirePost(); $s = db()->prepare("SELECT * FROM pt_withdrawals WHERE id = ? AND status = 'pending'"); $s->execute([int_in('id')]); $w = $s->fetch(); if (!$w) fail('Yêu cầu đã xử lý rồi.');
        $done = (string)(input()['op'] ?? '') === 'done'; $note = lstr('note', 300) ?: null;
        db()->prepare('UPDATE pt_withdrawals SET status = ?, note = ?, done_at = ? WHERE id = ?')->execute([$done ? 'done' : 'rejected', $note, lnow(), $w['id']]);
        $a = ptAcc((int)$w['account_id']);
        $wallet = ($w['source'] ?? 'commission') === 'wallet';
        if (!$done && $wallet) {   // 2.8.0: rút ví bị từ chối → trả lại ví (cả phí) và trả lại phần rút được
            $back = (int)$w['amount'] + (int)($w['fee'] ?? 0);
            ptLedger((int)$w['account_id'], $back, 'withdraw', 'Hoàn yêu cầu rút #' . $w['id'] . ' (bị từ chối)'); ptCashAdd((int)$w['account_id'], $back);
        } elseif (!$done) db()->prepare('UPDATE pt_accounts SET commission = commission + ? WHERE id = ?')->execute([$w['amount'], $w['account_id']]);
        $what = $wallet ? 'rút tiền từ ví' : 'rút hoa hồng';
        if ($a) ptNotify($a, 'order', $done ? 'Đã chuyển tiền ' . $what . ' ' . ptMoney((int)$w['amount']) : 'Yêu cầu ' . $what . ' bị từ chối', (string)$note . ($done ? '' : ($wallet ? ' Số tiền đã trả lại vào ví.' : ' Số tiền đã trả lại vào hoa hồng.')));
        adminLog('portal', ($done ? 'đã chi' : 'từ chối') . " rút #{$w['id']}");
        out(['ok' => true]);

    case 'admin_pt_tickets':
        session_write_close_compat();
        out(['tickets' => array_map('ptTicketOut', db()->query("SELECT t.*, a.email FROM pt_tickets t LEFT JOIN pt_accounts a ON a.id = t.account_id ORDER BY t.status = 'closed', t.updated_at DESC LIMIT 200")->fetchAll())]);

    case 'admin_pt_invoice':   // 2.52: hoá đơn của đơn hàng bất kỳ
        session_write_close_compat(); out(insInvoice((int)($_GET['id'] ?? 0)));
    case 'admin_pt_ticket':
        session_write_close_compat();
        $s = db()->prepare('SELECT t.*, a.email FROM pt_tickets t LEFT JOIN pt_accounts a ON a.id = t.account_id WHERE t.id = ?'); $s->execute([(int)($_GET['id'] ?? 0)]); $t = $s->fetch();
        if (!$t) fail('Không có ticket này.', 404);
        out(['ticket' => ptTicketOut($t, true) + insTicketDraftOut($t)]);

    case 'admin_pt_ticket_reply':
        requirePost(); $s = db()->prepare('SELECT * FROM pt_tickets WHERE id = ?'); $s->execute([int_in('id')]); $t = $s->fetch(); if (!$t) fail('Không có ticket này.', 404);
        ptTicketAnswer($t, $me, trim(mb_substr((string)(input()['body'] ?? ''), 0, 5000)), !empty(input()['close']));
        out(['ok' => true]);

    case 'admin_pt_broadcast':
        requirePost(); $in = input();
        $rawTitle = lstr('title', 160); $rawBody = trim(mb_substr((string)($in['body'] ?? ''), 0, 5000));
        if ($rawTitle === '') fail('Nhập tiêu đề.');
        $email = !empty($in['email']); $tg = !empty($in['tg']);
        $inbox = !array_key_exists('inbox', $in) || !empty($in['inbox']);
        $postNotice = !empty($in['notice']); $postTopBar = !empty($in['top_bar']);
        if (!$email && !$tg && !$inbox && !$postNotice && !$postTopBar) fail('Chọn ít nhất một kênh gửi (Email, Hộp thư web, Telegram hoặc Đăng bảng tin).');
        if ($email && !$tg && !$inbox && !$postNotice && !$postTopBar && !ptMailReady()) {
            fail('Chưa cấu hình máy chủ gửi email (SMTP / Mail API) trong mục Cài đặt hệ thống → Email & thông báo.');
        }
        $target = (string)($in['target'] ?? 'all');
        $rows = []; $rawEmailsOnly = [];
        if ($target === 'single') {
            $emList = array_values(array_unique(array_filter(array_map(fn($x) => ptEmailNorm(trim($x)), preg_split('/[\s,;]+/', (string)($in['emails'] ?? ''))))));
            if (!$emList) fail('Nhập ít nhất một địa chỉ email khách hàng cần gửi.');
            if (count($emList) > 500) fail('Tối đa 500 email cụ thể mỗi lần.');
            foreach ($emList as $em) {
                if (!filter_var($em, FILTER_VALIDATE_EMAIL)) fail("Địa chỉ email không hợp lệ: $em");
                if ($acc = ptAccByEmail($em)) $rows[] = $acc;
                else $rawEmailsOnly[] = $em;
            }
            if (!$rows && !$email) fail('Email này chưa đăng ký tài khoản trên web — hãy bật kênh "Email" để gửi trực tiếp qua hộp thư.');
        } elseif ($target === 'valid') {
            $st = db()->prepare("SELECT a.* FROM pt_accounts a JOIN px_users u ON u.id = a.px_user_id WHERE a.status = 'active' AND a.plan_id IS NOT NULL AND u.enabled = 1 AND (u.expired_at IS NULL OR u.expired_at > ?)");
            $st->execute([lnow()]); $rows = $st->fetchAll();
        } elseif ($target === 'expired') {
            $st = db()->prepare("SELECT a.* FROM pt_accounts a JOIN px_users u ON u.id = a.px_user_id WHERE a.status = 'active' AND a.plan_id IS NOT NULL AND u.expired_at IS NOT NULL AND u.expired_at <= ?");
            $st->execute([lnow()]); $rows = $st->fetchAll();
        } elseif ($target === 'unpaid') {
            $rows = db()->query("SELECT * FROM pt_accounts WHERE status = 'active' AND plan_id IS NULL")->fetchAll();
        } elseif ($target === 'plan') {
            $pid = (int)($in['plan_id'] ?? 0); if ($pid <= 0) fail('Chọn gói dịch vụ cần gửi.');
            $st = db()->prepare("SELECT * FROM pt_accounts WHERE status = 'active' AND plan_id = ?");
            $st->execute([$pid]); $rows = $st->fetchAll();
        } else {
            $rows = db()->query("SELECT * FROM pt_accounts WHERE status = 'active'")->fetchAll();
        }
        $sentCount = 0;
        if ($email || $tg || $inbox) {
            $GLOBALS['PT_MAIL_QUEUE'] = count($rows) + count($rawEmailsOnly) > 1 ? 'send_email_mass' : '';   // gửi lẻ 1 người đi hàng đợi ưu tiên ngay; hàng loạt đi hàng đợi nền
            try {
                foreach ($rows as $a) {
                    $pTitle = strtr($rawTitle, ['{email}' => $a['email'], '{id}' => (string)$a['id'], '{title}' => ptTitle()]);
                    $pBody = strtr($rawBody, ['{email}' => $a['email'], '{id}' => (string)$a['id'], '{title}' => ptTitle(), '{url}' => ptUrl()]);
                    if ($inbox) {
                        ptNotify($a, 'system', $pTitle, $pBody, $email, $tg);
                    } else {
                        if ($email) { [$sub, $txt] = ptTpl('notify', ['title' => $pTitle, 'body' => $pBody, 'link' => ptUrl(), 'email' => $a['email']]); ptMail($a['email'], $sub, $txt, ['button' => ['Mở bảng điều khiển', ptUrl()], 'heading' => $pTitle]); }
                        if ($tg) { ptTg($a['tg_id'] ?? null, $pTitle . ($pBody !== '' ? "\n\n" . $pBody : '')); ptImUser($a, $pTitle . ($pBody !== '' ? "\n\n" . $pBody : '')); }
                    }
                    $sentCount++;
                }
                if ($email) {
                    foreach ($rawEmailsOnly as $em) {
                        $pTitle = strtr($rawTitle, ['{email}' => $em, '{id}' => '', '{title}' => ptTitle()]);
                        $pBody = strtr($rawBody, ['{email}' => $em, '{id}' => '', '{title}' => ptTitle(), '{url}' => ptUrl()]);
                        [$sub, $txt] = ptTpl('notify', ['title' => $pTitle, 'body' => $pBody, 'link' => ptUrl(), 'email' => $em]);
                        ptMail($em, $sub, $txt, ['button' => ['Mở trang chủ', ptUrl()], 'heading' => $pTitle]);
                        $sentCount++;
                    }
                }
            } finally { unset($GLOBALS['PT_MAIL_QUEUE']); }
        }
        if ($postNotice || $postTopBar) {
            ptEnsureNoticeCols();
            db()->prepare('INSERT INTO pt_notices (title, body, pinned, popup, top_bar, show_notice, created_at, updated_at) VALUES (?,?,?,?,?,1,?,?)')
                ->execute([$rawTitle, $rawBody, $postTopBar ? 1 : 0, 0, $postTopBar ? 1 : 0, lnow(), lnow()]);
        }
        adminLog('portal', "gửi email/thông báo ($target) tới $sentCount người nhận: $rawTitle");
        out(['ok' => true, 'sent' => $sentCount, 'mail_ready' => ptMailReady()]);

    case 'admin_pt_ai_reply': case 'admin_pt_ai_doc': case 'admin_pt_ai_test': case 'admin_pt_ai_models': ptAiAction($action);   // 2.6.0
    case 'admin_pt_jp_keygen':   // 2.7.0
        requirePost(); out(ptJpKeygen());
    case 'admin_pt_jp_test':
        requirePost(); session_write_close_compat(); out(ptJpTest());
    case 'admin_pt_im_test':   // 2.6.0
        requirePost(); ptImTest(lstr('kind', 20));
    case 'admin_pt_mailq':   // 2.6.0: hàng đợi email
        session_write_close_compat(); out(ptMailQueueOut() + ['drivers' => array_map(fn($k, $d) => ['id' => $k, 'name' => $d['name'], 'f' => $d['f']], array_keys(ptMailDrivers()), ptMailDrivers())]);
    case 'admin_pt_mailq_act':
        requirePost(); $do = lstr('do', 10); $id = (int)(input()['id'] ?? 0);
        if ($do === 'retry') { db()->prepare("UPDATE pt_mail_queue SET status = 'pending', attempts = 0, next_at = ? WHERE status = 'failed'" . ($id ? ' AND id = ?' : ''))->execute($id ? [lnow(), $id] : [lnow()]); deferAfter(fn() => ptMailQueueTick()); }
        elseif ($do === 'delete') db()->prepare("DELETE FROM pt_mail_queue WHERE status IN ('failed','pending')" . ($id ? ' AND id = ?' : " AND status = 'failed'"))->execute($id ? [$id] : []);
        else fail('Thao tác không hợp lệ.');
        out(ptMailQueueOut());
    case 'admin_pt_mail_test':
        requirePost(); $to = ptEmailNorm(lstr('to', 190)); if (!filter_var($to, FILTER_VALIDATE_EMAIL)) fail('Email không hợp lệ.');
        try { ptMailSend($to, 'Thử gửi email — ' . ptTitle(), 'Nếu bạn nhận được email này, cấu hình SMTP đã đúng. Dưới đây là ví dụ ô mã xác minh và nút bấm trong email gửi khách.', ['code' => '123456', 'heading' => 'Gửi email thành công', 'button' => ['Mở bảng điều khiển', ptUrl()]]); }
        catch (Throwable $e) { $m = $e->getMessage(); error_log('[vpn] pt mail test ' . $m); fail('Gửi không được: ' . ptSmtpHint($m) . '. Máy chủ báo: ' . mb_substr(ptSmtpReason($m), 0, 260), 400); }
        out(['ok' => true]);

    case 'admin_pt_bg_upload':
        requirePost();
        $up = uploaded('file', 8 * 1048576); if (!$up) fail('Chọn một ảnh.');
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$up['mime']] ?? null;
        if (!$ext || !@getimagesize($up['tmp'])) fail('Chỉ nhận ảnh JPG, PNG hoặc WEBP.');
        $dir = ptBgDir(); @mkdir($dir, 0775, true);
        $name = 'bg-' . bin2hex(random_bytes(8)) . '.' . $ext;
        if (!@copy($up['tmp'], $dir . '/' . $name)) fail('Không lưu được ảnh.', 500);
        $old = ptCfg('pt_auth_bg'); if (str_starts_with($old, 'upload:') && preg_match('/^bg-[a-f0-9]{16}\.(jpg|png|webp)$/D', substr($old, 7))) @unlink($dir . '/' . substr($old, 7));
        setSetting('pt_auth_bg', 'upload:' . $name); adminLog('portal', 'đổi ảnh nền trang đăng nhập');
        out(['ok' => true, 'settings' => ptAdminSettings()]);

    case 'admin_pt_asset_upload':   // 11.17: logo / favicon / ảnh chia sẻ (og:image)
        requirePost(); $kind = (string)($_POST['kind'] ?? request()->input('kind', ''));
        if (!isset(PT_ASSETS[$kind]) || PT_ASSETS[$kind][0] === '') fail('Loại ảnh không hợp lệ.');
        $up = uploaded('file', PT_ASSETS[$kind][1] * 1048576); if (!$up) fail('Chọn một ảnh.');
        $name = ptAssetSave($kind, $up);
        ptAssetDrop(PT_ASSETS[$kind][0]); setSetting(PT_ASSETS[$kind][0], 'upload:' . $name);
        adminLog('portal', 'đổi ' . ['logo' => 'logo', 'favicon' => 'favicon', 'og' => 'ảnh chia sẻ', 'mqr' => 'QR nhận chuyển khoản', 'banner' => 'banner cửa hàng'][$kind] . ' cổng khách');
        out(['ok' => true, 'settings' => ptAdminSettings()]);

    case 'admin_pt_plan_reset':
        requirePost(); $p = ptPlan(int_in('id')); if (!$p) fail('Không có gói này.', 404);
        $s = db()->prepare('SELECT px_user_id FROM pt_accounts WHERE plan_id = ? AND px_user_id IS NOT NULL'); $s->execute([$p['id']]); $n = 0;
        foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $uid) { pxResetTraffic((int)$uid, 'plan'); $n++; }
        adminLog('portal', "đặt lại lưu lượng cho $n khách của gói {$p['name']}");
        out(['ok' => true, 'count' => $n]);

    case 'admin_pt_stats':
        session_write_close_compat(); out(ptAdminStats());

    case 'admin_pt_gifts':
        session_write_close_compat();
        out(['gifts' => array_map(fn($g) => ['id' => (int)$g['id'], 'code' => $g['code'], 'kind' => $g['kind'], 'value' => (int)$g['value'], 'plan_id' => $g['plan_id'] === null ? null : (int)$g['plan_id'], 'period' => $g['period'],
            'max_uses' => (int)$g['max_uses'], 'uses' => (int)$g['uses'], 'expires_at' => iso($g['expires_at']), 'note' => $g['note'], 'batch' => $g['batch'], 'created_at' => iso($g['created_at'])],
            db()->query('SELECT * FROM pt_gifts ORDER BY id DESC LIMIT 500')->fetchAll())]);

    case 'admin_pt_gift_gen':
        requirePost(); $in = input();
        $kind = (string)($in['kind'] ?? ''); if (!in_array($kind, ['balance', 'days', 'traffic', 'plan'], true)) fail('Chọn loại quà.');
        $n = max(1, min(500, (int)($in['count'] ?? 1))); $value = max(0, (int)($in['value'] ?? 0));
        $planId = null; $period = null;
        if ($kind === 'plan') { $p = ptPlan((int)($in['plan_id'] ?? 0)); if (!$p) fail('Chọn gói.'); $period = (string)($in['period'] ?? 'month'); if (!isset(PT_PERIODS[$period])) fail('Chu kỳ không hợp lệ.'); $planId = $p['id']; }
        elseif ($value <= 0) fail('Nhập giá trị của mã.');
        $prefix = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($in['prefix'] ?? ''))); $prefix = substr($prefix, 0, 8);
        $batch = gmdate('ymdHis') . ptRand(3); $exp = !empty($in['expires_at']) ? fromIso((string)$in['expires_at']) : null; $codes = [];
        $st = db()->prepare('INSERT INTO pt_gifts (code, kind, value, plan_id, period, max_uses, expires_at, note, batch, created_at) VALUES (?,?,?,?,?,?,?,?,?,?)');
        for ($i = 0; $i < $n; $i++) {
            $code = ($prefix ? $prefix . '-' : '') . ptRand(4) . '-' . ptRand(4) . '-' . ptRand(4);
            try { $st->execute([$code, $kind, $value, $planId, $period, max(0, (int)($in['max_uses'] ?? 1)), $exp, lstr('note', 120) ?: null, $batch, lnow()]); $codes[] = $code; } catch (PDOException $e) { $i--; }
        }
        adminLog('portal', "tạo $n mã quà tặng ($kind) lô $batch");
        out(['ok' => true, 'batch' => $batch, 'codes' => $codes]);

    case 'admin_pt_gift_del':
        requirePost(); $b = (string)(input()['batch'] ?? '');
        if ($b !== '') db()->prepare('DELETE FROM pt_gifts WHERE batch = ?')->execute([$b]); else db()->prepare('DELETE FROM pt_gifts WHERE id = ?')->execute([int_in('id')]);
        out(['ok' => true]);

    case 'admin_pt_payos_hook':   // 11.34: đăng ký webhook với payOS (payOS gọi thử địa chỉ này, phải trả 2xx)
        requirePost(); if (ptCfg('pt_payos_client') === '' || ptCfg('pt_payos_key') === '') fail('Lưu Client ID và API Key trước.');
        [$st, $raw, $j] = ptHttp('https://api-merchant.payos.vn/confirm-webhook', 'POST', json_encode(['webhookUrl' => ptHookUrl('payos')]), ['Content-Type: application/json', 'x-client-id: ' . ptCfg('pt_payos_client'), 'x-api-key: ' . ptCfg('pt_payos_key')], 20);
        if ($st >= 300 || (string)($j['code'] ?? '') !== '00') { error_log('[vpn] payos confirm-webhook ' . $st . ' ' . mb_substr((string)$raw, 0, 300)); fail('payOS từ chối (' . ($j['desc'] ?? $st) . ') — kiểm tra khoá và địa chỉ web phải là https công khai.', 502); }
        adminLog('portal', 'xác nhận webhook payOS'); out(['ok' => true, 'url' => ptHookUrl('payos')]);

    case 'admin_pt_tg_hook':
        requirePost();
        if (ptCfg('pt_tg_token') === '') fail('Nhập token bot trước.');
        $sec = ptCfg('pt_tg_secret'); if ($sec === '') { $sec = bin2hex(random_bytes(16)); setSetting('pt_tg_secret', $sec); }
        $url = preg_replace('#/hook/\w+$#', '/tg/' . $sec, ptHookUrl('x'));
        $r = ptTgApi('setWebhook', ['url' => $url, 'secret_token' => $sec, 'allowed_updates' => ['message', 'chat_join_request']]);
        $me2 = ptTgApi('getMe', []);
        ptTgApi('setMyCommands', ['commands' => PT_TG_CMDS, 'scope' => ['type' => 'default']]);   // 11.21: menu lệnh như Xboard
        if (empty($r['ok'])) fail('Telegram từ chối: ' . ($r['description'] ?? 'không kết nối được api.telegram.org'), 502);
        if (!empty($me2['result']['username'])) setSetting('pt_tg_bot', (string)$me2['result']['username']);
        out(['ok' => true, 'bot' => $me2['result']['username'] ?? null]);

    }
    fail('Không có thao tác này.', 404);
}


/** Levals QuickFind™: tìm nhanh toàn trang quản trị (mỗi nhóm tối đa 6 kết quả). Mỗi kết quả mang `h` (mục cần mở) và `q`
 *  (từ khoá điền sẵn vào ô tìm của mục đó) để giao diện nhảy thẳng tới đúng chỗ. */
function ptAdminSearch(string $q): array {
    $q = trim(mb_substr($q, 0, 100));
    if (mb_strlen($q) < 2 && !ctype_digit($q)) return [];
    $like = '%' . strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';   // ESCAPE '!' — chạy giống nhau trên MySQL và SQLite
    $id = ctype_digit($q) ? (int)$q : -1;
    $out = [];
    $run = function (string $sql, array $args) { try { $s = db()->prepare($sql); $s->execute($args); return $s->fetchAll(); } catch (\Throwable $e) { return []; } };
    foreach ($run("SELECT id, email, tg_name FROM pt_accounts WHERE id = ? OR email LIKE ? ESCAPE '!' OR tg_name LIKE ? ESCAPE '!' ORDER BY id DESC LIMIT 6", [$id, $like, $like]) as $r)
        $out[] = ['kind' => 'account', 'title' => (string)($r['email'] ?: ('@' . $r['tg_name'])), 'sub' => '#' . $r['id'] . ($r['tg_name'] ? ' · @' . $r['tg_name'] : ''), 'h' => 'portal/accounts', 'q' => (string)($r['email'] ?: $r['id'])];
    foreach ($run("SELECT id, name, uuid, note FROM px_users WHERE id = ? OR name LIKE ? ESCAPE '!' OR uuid LIKE ? ESCAPE '!' OR token = ? OR note LIKE ? ESCAPE '!' ORDER BY id DESC LIMIT 6", [$id, $like, $like, $q, $like]) as $r)
        $out[] = ['kind' => 'pxuser', 'title' => (string)$r['name'], 'sub' => '#' . $r['id'] . ' · ' . substr((string)$r['uuid'], 0, 13) . '…' . ($r['note'] ? ' · ' . mb_substr((string)$r['note'], 0, 40) : ''), 'h' => 'proxy/users', 'q' => (string)$r['uuid']];
    foreach ($run("SELECT o.trade_no, o.plan_name, o.paid, a.email FROM pt_orders o LEFT JOIN pt_accounts a ON a.id = o.account_id WHERE o.trade_no LIKE ? ESCAPE '!' ORDER BY o.id DESC LIMIT 6", [$like]) as $r)
        $out[] = ['kind' => 'order', 'title' => (string)$r['trade_no'], 'sub' => trim((string)$r['plan_name'] . ' · ' . (string)$r['email'], ' ·'), 'h' => 'portal/orders', 'q' => (string)$r['trade_no']];
    foreach ($run("SELECT t.code, t.amount, t.status, a.email FROM pt_topups t LEFT JOIN pt_accounts a ON a.id = t.account_id WHERE t.code LIKE ? ESCAPE '!' ORDER BY t.id DESC LIMIT 4", [$like]) as $r)
        $out[] = ['kind' => 'topup', 'title' => (string)$r['code'], 'sub' => trim((string)$r['status'] . ' · ' . (string)$r['email'], ' ·'), 'h' => 'portal/accounts', 'q' => (string)($r['email'] ?? '')];   // mở khách đã nạp
    foreach ($run("SELECT id, name, host FROM px_nodes WHERE id = ? OR name LIKE ? ESCAPE '!' OR host LIKE ? ESCAPE '!' ORDER BY sort, id LIMIT 6", [$id, $like, $like]) as $r)
        $out[] = ['kind' => 'node', 'title' => (string)$r['name'], 'sub' => '#' . $r['id'] . ' · ' . (string)$r['host'], 'h' => 'proxy/nodes', 'q' => (string)$r['name']];
    foreach ($run("SELECT t.id, t.subject, t.status, a.email FROM pt_tickets t LEFT JOIN pt_accounts a ON a.id = t.account_id WHERE t.id = ? OR t.subject LIKE ? ESCAPE '!' ORDER BY t.id DESC LIMIT 4", [$id, $like]) as $r)
        $out[] = ['kind' => 'ticket', 'title' => '#' . $r['id'] . ' ' . (string)$r['subject'], 'sub' => trim((string)$r['status'] . ' · ' . (string)$r['email'], ' ·'), 'h' => 'portal/tickets', 'q' => (string)$r['id']];
    return $out;
}

/** Levals SudokuMask™ (2.36): link cấu hình Xray cho node Sudoku của khách — null khi khách không có node nào bật Sudoku */
function ptXraySudokuUrl(array $u): ?string {
    try {
        foreach (pxUserServers($u) as $sv) if (!empty($sv['protocol_settings']['sudoku_mask']['enabled'])) {
            $url = pxSubUrl($u['token']);
            return $url . (str_contains($url, '?') ? '&' : '?') . 'flag=xray';
        }
    } catch (\Throwable $e) {}
    return null;
}

