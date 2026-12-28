<?php
declare(strict_types=1);

require_once __DIR__ . '/../php-app/src/db.php';
require_once __DIR__ . '/../php-app/src/ml_client.php';
require_once __DIR__ . '/../php-app/src/order_service.php';

$pdo = db();

// Kiem tra Python ML service
$health = ml_health();
if (!($health['ok'] ?? false)) {
    fwrite(STDERR, "[CANH BAO] Dich vu Python ML chua chay o cong 8000. Hay chay ./scripts/start.sh hoac bat app.py truoc de cham diem ML that!\n");
    exit(1);
}

// Lay ID nguoi dung
$userMap = [];
foreach ($pdo->query('SELECT id, username FROM users') as $row) {
    $userMap[$row['username']] = (int) $row['id'];
}

$leaderId = $userMap['leader'] ?? 1;
$staffIds = array_values(array_filter([
    $userMap['staff1'] ?? null,
    $userMap['staff2'] ?? null,
    $userMap['staff3'] ?? null,
]));
$customerIds = array_values(array_filter([
    $userMap['customer1'] ?? null,
    $userMap['customer2'] ?? null,
]));

$senders = [
    ['Shop Thời Trang Minh Anh', '0988111222'],
    ['Cửa Hàng Gia Dụng An Khang', '0988333444'],
    ['Kho Linh Kiện Hoàng Hà', '0912555666'],
    ['Nhà Sách Tri Thức Việt', '0934777888'],
];

$receivers = [
    ['Nguyễn Văn Hùng', '0911223344', '45 Cầu Giấy, Q. Cầu Giấy, Hà Nội'],
    ['Trần Thị Mai', '0922334455', '128 Nguyễn Trãi, Q. Thanh Xuân, Hà Nội'],
    ['Lê Hoàng Nam', '0933445566', '72 Lê Lợi, Q. Hải Châu, Đà Nẵng'],
    ['Phạm Ngọc Linh', '0944556677', '210 Cách Mạng Tháng 8, Q. 3, TP. HCM'],
    ['Hoàng Đức Thắng', '0955667788', '18 Trần Phú, TP. Hải Phòng'],
    ['Vũ Thị Lan Anh', '0966778899', '95 Hùng Vương, TP. Huế'],
    ['Đặng Quốc Bảo', '0977889900', '340 Võ Văn Ngân, TP. Thủ Đức, TP. HCM'],
    ['Bùi Thanh Thảo', '0988990011', '64 Quang Trung, Q. Hà Đông, Hà Nội'],
    ['Đỗ Minh Tuấn', '0909112233', '15 Nguyễn Văn Cừ, TP. Vinh, Nghệ An'],
    ['Ngô Khánh Huyền', '0918223344', '88 Hai Bà Trưng, Q. Ninh Kiều, Cần Thơ'],
];

$hubs = [
    'Kho phân loại Hà Nội - Mê Linh',
    'Trung tâm khai thác Miền Bắc - Bắc Ninh',
    'Kho trung chuyển Miền Trung - Đà Nẵng',
    'Trung tâm khai thác Miền Nam - Bình Dương',
    'Bưu cục phát Quận Cầu Giấy',
    'Bưu cục phát Quận 3 - TP. HCM',
];

$tz = new DateTimeZone('Asia/Ho_Chi_Minh');
$today = new DateTimeImmutable('today', $tz);

$checkOrder = $pdo->prepare('SELECT id FROM orders WHERE order_code = :code');
$insertOrder = $pdo->prepare(
    'INSERT INTO orders (
        order_code, customer_id, sender_name, sender_phone,
        receiver_name, receiver_phone, receiver_address, service_type,
        purchased_at, promised_date, promised_days,
        item_count, total_price, total_freight,
        delivery_status, current_stage, delivered_at, is_late, assigned_to
    ) VALUES (
        :code, :cid, :sname, :sphone,
        :rname, :rphone, :raddr, :stype,
        :pat, :pdate, :pdays,
        :icount, :tprice, :tfreight,
        :dstatus, :stage, :dat, :ilate, :assigned
    )'
);
$insertItem = $pdo->prepare(
    'INSERT INTO order_items (order_id, item_seq, product_code, price, freight_value)
     VALUES (:oid, :seq, :pcode, :price, :freight)'
);
$insertTracking = $pdo->prepare(
    'INSERT INTO order_tracking_events (order_id, stage_code, stage_label, location, note, created_by, created_at)
     VALUES (:oid, :scode, :slabel, :loc, :note, :by, :cat)'
);
$insertLog = $pdo->prepare(
    'INSERT INTO order_logs (order_id, actor_id, action_type, assigned_to_id, next_check_at, note, created_at)
     VALUES (:oid, :actor, :atype, :assignee, :next_check, :note, :cat)'
);
$insertTicket = $pdo->prepare(
    'INSERT INTO support_tickets (order_id, customer_id, ticket_type, subject, message, status, staff_reply, handled_by)
     VALUES (:oid, :cid, :ttype, :subj, :msg, :status, :reply, :handler)'
);

$createdCount = 0;
$shippingOrderIds = [];

// Sinh 45 don hang co chu dich:
// 1..9   : Nhom rui ro cao (goi hoa toc/hang nang/phi ship cao/hen ngan)
// 10..21 : Nhom rui ro trung binh (goi tieu chuan)
// 22..45 : Nhom rui ro thap (goi tiet kiem/hen dai/phi ship thap)
for ($i = 1; $i <= 45; $i++) {
    $code = sprintf('DGE-2026-%03d', $i);
    $checkOrder->execute([':code' => $code]);
    if ($checkOrder->fetchColumn()) {
        continue;
    }

    $senderIdx = ($i - 1) % count($senders);
    [$senderName, $senderPhone] = $senders[$senderIdx];
    [$recvName, $recvPhone, $recvAddr] = $receivers[($i * 3) % count($receivers)];
    $customerId = $customerIds[$senderIdx % count($customerIds)] ?? null;

    if ($i <= 9) {
        // Nhom nguy co cao
        $serviceType = 'express';
        $promisedDays = 5 + ($i % 5);            // 5 - 9 ngay
        $itemCount = 1 + ($i % 3);               // 1 - 3 kien
        $totalPrice = 1100.0 + ($i * 210.0);     // 1310 - 2990
        $totalFreight = 145.0 + ($i * 18.5);     // 163 - 311
    } elseif ($i <= 21) {
        // Nhom nguy co trung binh / can bien
        $serviceType = 'standard';
        $promisedDays = 10 + ($i % 6);           // 10 - 15 ngay
        $itemCount = 1 + ($i % 2);
        $totalPrice = 280.0 + (($i - 9) * 55.0);
        $totalFreight = 38.0 + (($i - 9) * 4.5);
    } else {
        // Nhom nguy co thap
        $serviceType = 'economy';
        $promisedDays = 19 + ($i % 12);          // 19 - 30 ngay
        $itemCount = 1;
        $totalPrice = 45.0 + (($i - 21) * 12.0);
        $totalFreight = 11.0 + (($i % 7) * 2.2);
    }

    // Phan bo trang thai:
    // ~24 don dang giao (trong do 5 don qua han thuc te, 19 don dang trong han)
    // ~18 don da giao (14 dung han, 4 tre han)
    // ~3 don da huy
    $deliveryStatus = 'shipping';
    $deliveredAt = null;
    $isLate = null;
    $currentStage = 'in_transit';

    if ($i <= 5) {
        // 5 don dang giao nhung da QUA HAN thuc te (qua 2 - 7 ngay)
        $overdueDays = 1 + $i;
        $promisedDateObj = $today->modify("-{$overdueDays} days");
        $purchasedObj = $promisedDateObj->modify("-{$promisedDays} days")->setTime(9 + ($i % 8), 15);
        $currentStage = 'in_hub';
    } elseif ($i <= 24) {
        // 19 don dang giao, con han tu 0 den 15 ngay
        $daysLeft = ($i - 6) % 16;
        $promisedDateObj = $today->modify("+{$daysLeft} days");
        $purchasedObj = $promisedDateObj->modify("-{$promisedDays} days")->setTime(8 + ($i % 10), 30);
        $currentStage = ($daysLeft <= 2) ? 'out_for_delivery' : 'in_transit';
    } elseif ($i <= 42) {
        // 18 don DA GIAO (4 don giao tre, 14 don dung han)
        $deliveryStatus = 'delivered';
        $currentStage = 'delivered';
        $daysAgoPromised = 2 + (($i - 24) % 14);
        $promisedDateObj = $today->modify("-{$daysAgoPromised} days");
        $purchasedObj = $promisedDateObj->modify("-{$promisedDays} days")->setTime(10 + ($i % 6), 20);

        $makeLate = in_array($i, [25, 29, 34, 39], true);
        if ($makeLate) {
            $deliveredObj = $promisedDateObj->modify('+' . (1 + ($i % 3)) . ' days')->setTime(15, 40);
            $isLate = 1;
        } else {
            $early = $i % 3; // 0 = dung ngay hen, 1-2 = som 1-2 ngay
            $deliveredObj = $promisedDateObj->modify("-{$early} days")->setTime(14, 25);
            $isLate = 0;
        }
        $deliveredAt = $deliveredObj->format('Y-m-d H:i:s');
    } else {
        // 3 don da huy
        $deliveryStatus = 'canceled';
        $currentStage = 'canceled';
        $promisedDateObj = $today->modify('+' . ($i - 40) . ' days');
        $purchasedObj = $promisedDateObj->modify("-{$promisedDays} days")->setTime(11, 0);
    }

    // Phan cong san ~65% don cho 3 nhan vien
    $assignedTo = null;
    if ($i % 3 !== 0 && !empty($staffIds)) {
        $assignedTo = $staffIds[$i % count($staffIds)];
    }

    $pdo->beginTransaction();
    try {
        $insertOrder->execute([
            ':code'     => $code,
            ':cid'      => $customerId,
            ':sname'    => $senderName,
            ':sphone'   => $senderPhone,
            ':rname'    => $recvName,
            ':rphone'   => $recvPhone,
            ':raddr'    => $recvAddr,
            ':stype'    => $serviceType,
            ':pat'      => $purchasedObj->format('Y-m-d H:i:s'),
            ':pdate'    => $promisedDateObj->format('Y-m-d'),
            ':pdays'    => $promisedDays,
            ':icount'   => $itemCount,
            ':tprice'   => round($totalPrice, 2),
            ':tfreight' => round($totalFreight, 2),
            ':dstatus'  => $deliveryStatus,
            ':stage'    => $currentStage,
            ':dat'      => $deliveredAt,
            ':ilate'    => $isLate,
            ':assigned' => $assignedTo,
        ]);
        $orderId = (int) $pdo->lastInsertId();

        // Them chi tiet mat hang
        $unitPrice = round($totalPrice / $itemCount, 2);
        $unitFreight = round($totalFreight / $itemCount, 2);
        for ($seq = 1; $seq <= $itemCount; $seq++) {
            $insertItem->execute([
                ':oid'     => $orderId,
                ':seq'     => $seq,
                ':pcode'   => sprintf('PKG-%03d-%d', $i, $seq),
                ':price'   => $unitPrice,
                ':freight' => $unitFreight,
            ]);
        }

        // Tao hanh trinh van don (order_tracking_events)
        $hub1 = $hubs[$i % 2];
        $hub2 = $hubs[2 + ($i % 4)];

        $events = [
            ['created', 'Đã tiếp nhận đơn hàng điện tử', 'Cổng khách hàng DelayGuard Express', 'Khách tạo vận đơn thành công', $purchasedObj],
            ['picked_up', 'Bưu tá đã lấy hàng thành công', $hub1, 'Đã bàn giao kiện hàng về bưu cục gửi', $purchasedObj->modify('+4 hours')],
            ['in_hub', 'Đã nhập kho phân loại khu vực', $hub2, 'Đang phân tuyến giao chặng cuối', $purchasedObj->modify('+1 day')],
        ];

        if ($currentStage === 'out_for_delivery' || $deliveryStatus === 'delivered') {
            $events[] = ['out_for_delivery', 'Bưu tá đang đi giao hàng', 'Bưu cục phát gần người nhận', 'Đang liên hệ khách hàng để giao kiện', $purchasedObj->modify('+2 days')];
        }
        if ($deliveryStatus === 'delivered' && $deliveredAt !== null) {
            $events[] = ['delivered', 'Giao hàng thành công', $recvAddr, 'Người nhận đã ký nhận đủ kiện hàng', new DateTimeImmutable($deliveredAt, $tz)];
        } elseif ($deliveryStatus === 'canceled') {
            $events[] = ['canceled', 'Đơn hàng đã hủy theo yêu cầu', $hub1, 'Hoàn kiện về kho người gửi', $purchasedObj->modify('+1 day +3 hours')];
        }

        foreach ($events as [$scode, $slabel, $loc, $note, $evTime]) {
            $insertTracking->execute([
                ':oid'    => $orderId,
                ':scode'  => $scode,
                ':slabel' => $slabel,
                ':loc'    => $loc,
                ':note'   => $note,
                ':by'     => $assignedTo ?? $leaderId,
                ':cat'    => $evTime->format('Y-m-d H:i:s'),
            ]);
        }

        // Ghi log phan cong neu da giao nhan vien
        if ($assignedTo !== null) {
            $insertLog->execute([
                ':oid'        => $orderId,
                ':actor'      => $leaderId,
                ':atype'      => 'assign',
                ':assignee'   => $assignedTo,
                ':next_check' => $today->modify('+1 day')->setTime(10, 0)->format('Y-m-d H:i:s'),
                ':note'       => 'Điều phối viên phân công theo dõi tuyến giao.',
                ':cat'        => $purchasedObj->modify('+6 hours')->format('Y-m-d H:i:s'),
            ]);
        }

        $pdo->commit();
        $createdCount++;
        if ($deliveryStatus === 'shipping') {
            $shippingOrderIds[] = [$orderId, $customerId ?? $customerIds[0], $code];
        }
    } catch (Throwable $ex) {
        $pdo->rollBack();
        fwrite(STDERR, "Loi khi tao don {$code}: " . $ex->getMessage() . "\n");
        continue;
    }

    // Goi Python ML cham diem that
    score_single_order($orderId);
}

// Tao 5 yeu cau giuc giao mau (chi tao neu chua co ticket nao)
$existingTickets = (int) $pdo->query('SELECT COUNT(*) FROM support_tickets')->fetchColumn();
if ($existingTickets === 0 && count($shippingOrderIds) >= 5) {
    $ticketSamples = [
        ['expedite', 'Nhờ giục giao gấp đơn quá hạn', 'Khách phản ánh đã quá ngày dự kiến nhưng chưa thấy bưu tá gọi giao, nhờ điều phối kiểm tra giúp.', 'open', null, null],
        ['expedite', 'Cần giao trước 17h hôm nay', 'Khách nhận tại văn phòng chỉ làm việc giờ hành chính, nhờ ưu tiên phát trong chiều nay.', 'open', null, null],
        ['address_change', 'Hỗ trợ đổi số điện thoại người nhận', 'Khách đổi sang số 0989000111 do máy cũ hết pin, nhờ báo bưu tá.', 'in_progress', 'Đã ghi nhận và chuyển thông tin cho bưu cục phát.', $staffIds[0] ?? $leaderId],
        ['complaint', 'Kiện hàng dừng ở kho phân loại 2 ngày', 'Mình tra mã thấy đơn đứng im ở kho trung chuyển từ hôm qua, kiểm tra giúp mình nhé.', 'open', null, null],
        ['expedite', 'Xác nhận lịch phát hàng ngày mai', 'Shop báo khách có mặt cả ngày mai, nhờ giao đúng hẹn.', 'resolved', 'Bưu cục đã xếp tuyến phát vào sáng mai lúc 9h.', $staffIds[1] ?? $leaderId],
    ];

    foreach ($ticketSamples as $idx => [$ttype, $subj, $msg, $st, $reply, $handler]) {
        [$oid, $cid] = $shippingOrderIds[$idx];
        $insertTicket->execute([
            ':oid'     => $oid,
            ':cid'     => $cid,
            ':ttype'   => $ttype,
            ':subj'    => $subj,
            ':msg'     => $msg,
            ':status'  => $st,
            ':reply'   => $reply,
            ':handler' => $handler,
        ]);
    }
    echo "+ Da tao 5 yeu cau giuc giao mau.\n";
}

// Thong ke nhanh phan bo muc nguy co ML
echo "=== DA NAP {$createdCount} VAN DON MAU & CHAM DIEM ML THAT ===\n";
$stats = $pdo->query(
    "SELECT COALESCE(risk_level, 'unscored') AS lvl, COUNT(*) AS cnt
     FROM orders GROUP BY lvl ORDER BY cnt DESC"
)->fetchAll();
foreach ($stats as $s) {
    echo sprintf("  - Muc %-10s: %d don\n", $s['lvl'], $s['cnt']);
}
