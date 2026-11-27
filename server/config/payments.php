<?php

declare(strict_types=1);

use App\Payments\BtcpayPayment;
use App\Payments\CoinbasePayment;
use App\Payments\CoinPaymentsPayment;
use App\Payments\EpayPayment;
use App\Payments\JangoPayPayment;
use App\Payments\ManualPayment;
use App\Payments\NowPaymentsPayment;
use App\Payments\PayOsPayment;
use App\Payments\PayPalPayment;
use App\Payments\StripePayment;
use App\Payments\VietQrPayment;

/**
 * Sổ đăng ký ánh xạ mã cổng thanh toán sang lớp xử lý chuẩn PSR-4 trong `App\Payments`.
 */
return [
    // Đơn vị tiền tệ gốc mặc định khi chưa cấu hình trong bảng settings
    'default_currency' => env('PT_CURRENCY', 'VND'),

    // Danh sách cổng thanh toán chính thức theo mã định danh chuẩn
    'gateways' => [
        'vietqr' => VietQrPayment::class,
        'payos' => PayOsPayment::class,
        'stripe' => StripePayment::class,
        'paypal' => PayPalPayment::class,
        'nowpayments' => NowPaymentsPayment::class,
        'coinbase' => CoinbasePayment::class,
        'btcpay' => BtcpayPayment::class,
        'coinpayments' => CoinPaymentsPayment::class,
        'epay' => EpayPayment::class,
        'jangopay' => JangoPayPayment::class,
        'manual' => ManualPayment::class,
        // Các mã bí danh tương thích ngược với dữ liệu lịch sử trong bảng pt_topups và đường dẫn webhook
        'crypto' => NowPaymentsPayment::class,
        'coinpay' => CoinPaymentsPayment::class,
        'wallet' => StripePayment::class,
    ],

    // Ánh xạ tên cổng phụ của webhook về cổng chuẩn
    'webhook_aliases' => [
        'sepay' => 'vietqr',
        'casso' => 'vietqr',
        'pay2s' => 'vietqr',
        'crypto' => 'nowpayments',
        'coinpay' => 'coinpayments',
        'wallet' => 'stripe',
    ],

    // Các phương thức nạp tiền qua ngân hàng nội địa được phép rút ngược về tài khoản ngân hàng
    'cashable_methods' => [
        'vietqr',
        'payos',
        'manual',
    ],
];
