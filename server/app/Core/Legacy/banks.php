<?php
/**
 * 11.38 · Danh sách ngân hàng / ví hỗ trợ VietQR (Napas 247): BIN, mã viết tắt, tên thương hiệu, tên đầy đủ.
 * Dùng để hiện tên ngân hàng cho khách dù admin nhập BIN (970415), mã (ICB) hay tên (VietinBank).
 */
const PT_BANKS = [
    ['970436', 'VCB', 'Vietcombank', 'Ngân hàng TMCP Ngoại thương Việt Nam'],
    ['970415', 'ICB', 'VietinBank', 'Ngân hàng TMCP Công Thương Việt Nam'],
    ['970418', 'BIDV', 'BIDV', 'Ngân hàng TMCP Đầu tư và Phát triển Việt Nam'],
    ['970405', 'VBA', 'Agribank', 'Ngân hàng Nông nghiệp và Phát triển Nông thôn Việt Nam'],
    ['970422', 'MB', 'MBBank', 'Ngân hàng TMCP Quân đội'],
    ['970407', 'TCB', 'Techcombank', 'Ngân hàng TMCP Kỹ thương Việt Nam'],
    ['970416', 'ACB', 'ACB', 'Ngân hàng TMCP Á Châu'],
    ['970432', 'VPB', 'VPBank', 'Ngân hàng TMCP Việt Nam Thịnh Vượng'],
    ['970423', 'TPB', 'TPBank', 'Ngân hàng TMCP Tiên Phong'],
    ['970403', 'STB', 'Sacombank', 'Ngân hàng TMCP Sài Gòn Thương Tín'],
    ['970437', 'HDB', 'HDBank', 'Ngân hàng TMCP Phát triển TP. Hồ Chí Minh'],
    ['970441', 'VIB', 'VIB', 'Ngân hàng TMCP Quốc tế Việt Nam'],
    ['970443', 'SHB', 'SHB', 'Ngân hàng TMCP Sài Gòn – Hà Nội'],
    ['970431', 'EIB', 'Eximbank', 'Ngân hàng TMCP Xuất Nhập khẩu Việt Nam'],
    ['970426', 'MSB', 'MSB', 'Ngân hàng TMCP Hàng Hải Việt Nam'],
    ['970448', 'OCB', 'OCB', 'Ngân hàng TMCP Phương Đông'],
    ['970449', 'LPB', 'LPBank', 'Ngân hàng TMCP Lộc Phát Việt Nam'],
    ['970440', 'SEAB', 'SeABank', 'Ngân hàng TMCP Đông Nam Á'],
    ['970454', 'VCCB', 'BVBank', 'Ngân hàng TMCP Bản Việt'],
    ['970429', 'SCB', 'SCB', 'Ngân hàng TMCP Sài Gòn'],
    ['970425', 'ABB', 'ABBANK', 'Ngân hàng TMCP An Bình'],
    ['970409', 'BAB', 'BacABank', 'Ngân hàng TMCP Bắc Á'],
    ['970400', 'SGICB', 'SaigonBank', 'Ngân hàng TMCP Sài Gòn Công Thương'],
    ['970412', 'PVCB', 'PVcomBank', 'Ngân hàng TMCP Đại Chúng Việt Nam'],
    ['970414', 'MBV', 'MBV', 'Ngân hàng TNHH MTV Việt Nam Hiện Đại (Oceanbank cũ)'],
    ['970419', 'NCB', 'NCB', 'Ngân hàng TMCP Quốc Dân'],
    ['970427', 'VAB', 'VietABank', 'Ngân hàng TMCP Việt Á'],
    ['970428', 'NAB', 'NamABank', 'Ngân hàng TMCP Nam Á'],
    ['970430', 'PGB', 'PGBank', 'Ngân hàng TMCP Thịnh vượng và Phát triển'],
    ['970433', 'VIETBANK', 'VietBank', 'Ngân hàng TMCP Việt Nam Thương Tín'],
    ['970438', 'BVB', 'BaoVietBank', 'Ngân hàng TMCP Bảo Việt'],
    ['970444', 'CBB', 'CBBank', 'Ngân hàng TNHH MTV Xây dựng Việt Nam'],
    ['970446', 'COOPBANK', 'Co-opBank', 'Ngân hàng Hợp tác xã Việt Nam'],
    ['970452', 'KLB', 'KienlongBank', 'Ngân hàng TMCP Kiên Long'],
    ['970408', 'GPB', 'GPBank', 'Ngân hàng TNHH MTV Dầu Khí Toàn Cầu'],
    ['970406', 'DOB', 'DongABank', 'Ngân hàng TMCP Đông Á'],
    ['970421', 'VRB', 'VRB', 'Ngân hàng Liên doanh Việt – Nga'],
    ['970434', 'IVB', 'IndovinaBank', 'Ngân hàng TNHH Indovina'],
    ['970424', 'SHBVN', 'ShinhanBank', 'Ngân hàng TNHH MTV Shinhan Việt Nam'],
    ['970457', 'WVN', 'Woori', 'Ngân hàng TNHH MTV Woori Việt Nam'],
    ['970458', 'UOB', 'UOB', 'Ngân hàng United Overseas Việt Nam'],
    ['970410', 'SCVN', 'StandardChartered', 'Ngân hàng TNHH MTV Standard Chartered Việt Nam'],
    ['970439', 'PBVN', 'PublicBank', 'Ngân hàng TNHH MTV Public Việt Nam'],
    ['970442', 'HLBVN', 'HongLeong', 'Ngân hàng TNHH MTV Hong Leong Việt Nam'],
    ['458761', 'HSBC', 'HSBC', 'Ngân hàng TNHH MTV HSBC Việt Nam'],
    ['422589', 'CIMB', 'CIMB', 'Ngân hàng TNHH MTV CIMB Việt Nam'],
    ['796500', 'DBS', 'DBSBank', 'Ngân hàng DBS – Chi nhánh TP. Hồ Chí Minh'],
    ['533948', 'CITIBANK', 'Citibank', 'Ngân hàng Citibank Việt Nam'],
    ['970455', 'IBKHN', 'IBK Hà Nội', 'Ngân hàng Công nghiệp Hàn Quốc – Chi nhánh Hà Nội'],
    ['970456', 'IBKHCM', 'IBK HCM', 'Ngân hàng Công nghiệp Hàn Quốc – Chi nhánh TP. HCM'],
    ['970462', 'KBHN', 'Kookmin Hà Nội', 'Ngân hàng Kookmin – Chi nhánh Hà Nội'],
    ['970463', 'KBHCM', 'Kookmin HCM', 'Ngân hàng Kookmin – Chi nhánh TP. HCM'],
    ['970466', 'KEBHANAHCM', 'KEB Hana HCM', 'Ngân hàng KEB Hana – Chi nhánh TP. HCM'],
    ['970467', 'KEBHANAHN', 'KEB Hana Hà Nội', 'Ngân hàng KEB Hana – Chi nhánh Hà Nội'],
    ['801011', 'NHB HN', 'Nonghyup', 'Ngân hàng Nonghyup – Chi nhánh Hà Nội'],
    ['668888', 'KBank', 'KBank', 'Ngân hàng Đại chúng TNHH Kasikornbank – Chi nhánh TP. HCM'],
    ['963388', 'TIMO', 'Timo', 'Ngân hàng số Timo (Bản Việt)'],
    ['546034', 'CAKE', 'CAKE', 'Ngân hàng số CAKE by VPBank'],
    ['546035', 'Ubank', 'Ubank', 'Ngân hàng số Ubank by VPBank'],
    ['971005', 'VIETTELMONEY', 'Viettel Money', 'Ví của Tổng Công ty Dịch vụ số Viettel'],
    ['971011', 'VNPTMONEY', 'VNPT Money', 'Ví của Trung tâm Dịch vụ Tài chính số VNPT'],
];

/** Tìm ngân hàng theo BIN / mã / tên thương hiệu (không phân biệt hoa thường, bỏ khoảng trắng, dấu gạch) */
function ptBankFind(string $v): ?array {
    $k = strtoupper(preg_replace('/[\s_\-.]+/', '', trim($v)));
    if ($k === '') return null;
    foreach (PT_BANKS as $b) {
        if ($k === $b[0] || $k === strtoupper(preg_replace('/[\s_\-.]+/', '', $b[1])) || $k === strtoupper(preg_replace('/[\s_\-.]+/', '', $b[2]))) return ['bin' => $b[0], 'code' => $b[1], 'short' => $b[2], 'name' => $b[3]];
    }
    return null;
}
/** Chữ hiện cho khách: "VietinBank — Ngân hàng TMCP Công Thương Việt Nam"; không có trong danh sách (MoMo, ZaloPay…) thì giữ nguyên chữ admin nhập */
function ptBankLabel(string $v): string {
    $b = ptBankFind($v);
    return $b ? $b['short'] . ' — ' . $b['name'] : trim($v);
}
/** Tên chủ tài khoản: VIẾT HOA, KHÔNG DẤU (như ngân hàng in trên thẻ / VietQR) */
function ptAccName(string $v): string {
    $v = trim(preg_replace('/\s+/u', ' ', $v));
    if ($v === '') return '';
    $v = strtr($v, ['đ' => 'd', 'Đ' => 'D']);
    if (class_exists('Normalizer')) $v = preg_replace('/\p{Mn}+/u', '', (string)\Normalizer::normalize($v, \Normalizer::FORM_D));
    elseif (function_exists('iconv')) $v = (string)@iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $v);
    return mb_strtoupper($v, 'UTF-8');
}
