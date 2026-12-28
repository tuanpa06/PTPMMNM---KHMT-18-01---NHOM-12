<?php
declare(strict_types=1);

function get_vietnam_locations(): array
{
    return [
        'Hà Nội' => [
            'region' => 'bac',
            'districts' => ['Huyện Mê Linh', 'Quận Cầu Giấy', 'Quận Thanh Xuân', 'Quận Hà Đông', 'Quận Đống Đa', 'Quận Ba Đình', 'Quận Hoàn Kiếm', 'Quận Hai Bà Trưng', 'Quận Hoàng Mai', 'Quận Long Biên', 'Quận Nam Từ Liêm', 'Quận Bắc Từ Liêm', 'Quận Tây Hồ', 'Huyện Đông Anh', 'Huyện Sóc Sơn'],
        ],
        'Hải Phòng' => [
            'region' => 'bac',
            'districts' => ['Quận Ngô Quyền', 'Quận Hồng Bàng', 'Quận Lê Chân', 'Quận Hải An', 'Quận Kiến An', 'Huyện Thủy Nguyên'],
        ],
        'Bắc Ninh' => [
            'region' => 'bac',
            'districts' => ['TP. Bắc Ninh', 'TP. Từ Sơn', 'Huyện Yên Phong', 'Huyện Tiên Du', 'Thị xã Quế Võ'],
        ],
        'Hưng Yên' => [
            'region' => 'bac',
            'districts' => ['TP. Hưng Yên', 'Huyện Văn Giang', 'Huyện Văn Lâm', 'Thị xã Mỹ Hào', 'Huyện Yên Mỹ'],
        ],
        'Quảng Ninh' => [
            'region' => 'bac',
            'districts' => ['TP. Hạ Long', 'TP. Cẩm Phả', 'TP. Uông Bí', 'TP. Móng Cái', 'Thị xã Đông Triều'],
        ],
        'Hải Dương' => [
            'region' => 'bac',
            'districts' => ['TP. Hải Dương', 'TP. Chí Linh', 'Huyện Cẩm Giàng', 'Thị xã Kinh Môn'],
        ],
        'Thái Nguyên' => [
            'region' => 'bac',
            'districts' => ['TP. Thái Nguyên', 'TP. Phổ Yên', 'TP. Sông Công', 'Huyện Đại Từ'],
        ],
        'Nam Định' => [
            'region' => 'bac',
            'districts' => ['TP. Nam Định', 'Huyện Hải Hậu', 'Huyện Giao Thủy', 'Huyện Ý Yên'],
        ],
        'Thanh Hóa' => [
            'region' => 'trung',
            'districts' => ['TP. Thanh Hóa', 'TP. Sầm Sơn', 'Thị xã Bỉm Sơn', 'Thị xã Nghi Sơn'],
        ],
        'Nghệ An' => [
            'region' => 'trung',
            'districts' => ['TP. Vinh', 'Thị xã Cửa Lò', 'Huyện Diễn Châu', 'Huyện Nghi Lộc'],
        ],
        'Thừa Thiên Huế' => [
            'region' => 'trung',
            'districts' => ['TP. Huế', 'Thị xã Hương Thủy', 'Thị xã Hương Trà', 'Huyện Phú Vang'],
        ],
        'Đà Nẵng' => [
            'region' => 'trung',
            'districts' => ['Quận Hải Châu', 'Quận Thanh Khê', 'Quận Sơn Trà', 'Quận Ngũ Hành Sơn', 'Quận Liên Chiểu', 'Quận Cẩm Lệ'],
        ],
        'Quảng Nam' => [
            'region' => 'trung',
            'districts' => ['TP. Tam Kỳ', 'TP. Hội An', 'Thị xã Điện Bàn', 'Huyện Núi Thành'],
        ],
        'Khánh Hòa' => [
            'region' => 'trung',
            'districts' => ['TP. Nha Trang', 'TP. Cam Ranh', 'Thị xã Ninh Hòa', 'Huyện Diên Khánh'],
        ],
        'TP. Hồ Chí Minh' => [
            'region' => 'nam',
            'districts' => ['Quận 1', 'Quận 3', 'Quận 5', 'Quận 7', 'Quận 10', 'Quận Bình Thạnh', 'Quận Tân Bình', 'Quận Phú Nhuận', 'Quận Gò Vấp', 'TP. Thủ Đức', 'Huyện Bình Chánh'],
        ],
        'Bình Dương' => [
            'region' => 'nam',
            'districts' => ['TP. Thủ Dầu Một', 'TP. Dĩ An', 'TP. Thuận An', 'TP. Tân Uyên', 'TP. Bến Cát'],
        ],
        'Đồng Nai' => [
            'region' => 'nam',
            'districts' => ['TP. Biên Hòa', 'TP. Long Khánh', 'Huyện Long Thành', 'Huyện Nhơn Trạch', 'Huyện Trảng Bom'],
        ],
        'Bà Rịa - Vũng Tàu' => [
            'region' => 'nam',
            'districts' => ['TP. Vũng Tàu', 'TP. Bà Rịa', 'Thị xã Phú Mỹ', 'Huyện Long Điền'],
        ],
        'Long An' => [
            'region' => 'nam',
            'districts' => ['TP. Tân An', 'Huyện Bến Lức', 'Huyện Đức Hòa', 'Huyện Cần Giuộc'],
        ],
        'Cần Thơ' => [
            'region' => 'nam',
            'districts' => ['Quận Ninh Kiều', 'Quận Bình Thủy', 'Quận Cái Răng', 'Quận Ô Môn'],
        ],
    ];
}

function get_company_branches(): array
{
    return [
        ['name' => 'Kho phân loại Hà Nội - Mê Linh', 'region' => 'bac', 'region_label' => 'Miền Bắc', 'city' => 'Hà Nội', 'address' => 'KCN Quang Minh, H. Mê Linh, Hà Nội', 'phone' => '024 3818 1001', 'hours' => '07:30 – 21:00'],
        ['name' => 'Bưu cục phát Quận Cầu Giấy', 'region' => 'bac', 'region_label' => 'Miền Bắc', 'city' => 'Hà Nội', 'address' => '142 Xuân Thủy, Q. Cầu Giấy, Hà Nội', 'phone' => '024 3795 2002', 'hours' => '08:00 – 20:30'],
        ['name' => 'Trung tâm khai thác Miền Bắc - Bắc Ninh', 'region' => 'bac', 'region_label' => 'Miền Bắc', 'city' => 'Bắc Ninh', 'address' => 'KCN VSIP, TP. Từ Sơn, Bắc Ninh', 'phone' => '0222 376 3003', 'hours' => '24/7'],
        ['name' => 'Bưu cục TP. Hải Phòng', 'region' => 'bac', 'region_label' => 'Miền Bắc', 'city' => 'Hải Phòng', 'address' => '88 Lạch Tray, Q. Ngô Quyền, Hải Phòng', 'phone' => '0225 384 4004', 'hours' => '07:30 – 20:00'],
        ['name' => 'Kho trung chuyển Miền Trung - Đà Nẵng', 'region' => 'trung', 'region_label' => 'Miền Trung', 'city' => 'Đà Nẵng', 'address' => 'KCN Hòa Khánh, Q. Liên Chiểu, Đà Nẵng', 'phone' => '0236 373 5005', 'hours' => '24/7'],
        ['name' => 'Bưu cục Quận Hải Châu - Đà Nẵng', 'region' => 'trung', 'region_label' => 'Miền Trung', 'city' => 'Đà Nẵng', 'address' => '115 Lê Duẩn, Q. Hải Châu, Đà Nẵng', 'phone' => '0236 382 6006', 'hours' => '07:30 – 20:30'],
        ['name' => 'Bưu cục TP. Vinh - Nghệ An', 'region' => 'trung', 'region_label' => 'Miền Trung', 'city' => 'Nghệ An', 'address' => '45 Nguyễn Thị Minh Khai, TP. Vinh, Nghệ An', 'phone' => '0238 384 7007', 'hours' => '07:30 – 19:30'],
        ['name' => 'Trung tâm khai thác Miền Nam - Bình Dương', 'region' => 'nam', 'region_label' => 'Miền Nam', 'city' => 'Bình Dương', 'address' => 'KCN Sóng Thần 2, TP. Dĩ An, Bình Dương', 'phone' => '0274 379 8008', 'hours' => '24/7'],
        ['name' => 'Bưu cục phát Quận 3 - TP. Hồ Chí Minh', 'region' => 'nam', 'region_label' => 'Miền Nam', 'city' => 'TP. Hồ Chí Minh', 'address' => '210 Cách Mạng Tháng 8, Q. 3, TP. HCM', 'phone' => '028 3932 9009', 'hours' => '08:00 – 20:30'],
        ['name' => 'Bưu cục Ninh Kiều - Cần Thơ', 'region' => 'nam', 'region_label' => 'Miền Nam', 'city' => 'Cần Thơ', 'address' => '64 Hòa Bình, Q. Ninh Kiều, Cần Thơ', 'phone' => '0292 381 1010', 'hours' => '07:30 – 20:00'],
    ];
}

function determine_shipping_zone(string $fromProvince, string $toProvince): array
{
    $locs = get_vietnam_locations();
    $fromReg = $locs[$fromProvince]['region'] ?? 'bac';
    $toReg   = $locs[$toProvince]['region'] ?? 'bac';

    if ($fromProvince !== '' && $fromProvince === $toProvince) {
        return ['zone' => 'local', 'label' => 'Nội tỉnh / Nội thành'];
    }
    if ($fromReg === $toReg) {
        return ['zone' => 'regional', 'label' => 'Cận vùng (Cùng miền)'];
    }
    return ['zone' => 'national', 'label' => 'Liên miền (Khác miền)'];
}

function calc_shipping_plan_vnd(string $zone, string $serviceType, float $weight, int $items, float $value): array
{
    $z = in_array($zone, ['local', 'regional', 'national'], true) ? $zone : 'regional';
    $zoneDaysAdd = match ($z) {
        'local'    => 0,
        'national' => 4,
        default    => 2,
    };
    $plans = [
        'express'  => ['local' => 35000, 'regional' => 50000, 'national' => 65000, 'per_kg' => 8000, 'days' => 2 + $zoneDaysAdd],
        'standard' => ['local' => 22000, 'regional' => 30000, 'national' => 38000, 'per_kg' => 5000, 'days' => 4 + $zoneDaysAdd],
        'economy'  => ['local' => 16000, 'regional' => 22000, 'national' => 28000, 'per_kg' => 3500, 'days' => 7 + $zoneDaysAdd],
    ];
    $p = $plans[$serviceType] ?? $plans['standard'];

    $extraWeight = max(0.0, $weight - 1.0);
    $extraItems  = max(0, $items - 1) * 5000;
    $baseFee     = (float) (round(($p[$z] + $extraWeight * $p['per_kg'] + $extraItems) / 1000) * 1000);
    $insurance   = $value >= 1000000 ? (float) (round(($value * 0.005) / 1000) * 1000) : 0.0;

    return [
        'base_fee'      => $baseFee,
        'insurance_fee' => $insurance,
        'freight'       => $baseFee + $insurance,
        'promised_days' => (int) $p['days'],
    ];
}
