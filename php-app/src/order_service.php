<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/ml_client.php';

function parse_datetime_strict(string $raw): ?DateTimeImmutable
{
    $value = trim($raw);
    if ($value === '') {
        return null;
    }

    $formats = ['Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d', 'd/m/Y H:i:s', 'd/m/Y H:i', 'd/m/Y'];
    foreach ($formats as $fmt) {
        $dt = DateTimeImmutable::createFromFormat('!' . $fmt, $value);
        $errors = DateTimeImmutable::getLastErrors();
        $hasErrors = is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0);
        if ($dt !== false && !$hasErrors && $dt->format($fmt) === $value) {
            return $dt;
        }
    }

    return null;
}

function parse_date_strict(string $raw): ?DateTimeImmutable
{
    $dt = parse_datetime_strict($raw);
    if ($dt === null) {
        return null;
    }
    return $dt->setTime(0, 0, 0);
}

function score_single_order(int $orderId, ?int $actorId = null, bool $isRetry = false): array
{
    $pdo = db();
    $stmt = $pdo->prepare(
        'SELECT id, order_code, purchased_at, promised_days, item_count, total_price, total_freight, delivery_status
         FROM orders
         WHERE id = :id
         LIMIT 1'
    );
    $stmt->execute([':id' => $orderId]);
    $order = $stmt->fetch();

    if (!$order) {
        return ['ok' => false, 'error' => 'Không tìm thấy đơn hàng cần chấm điểm.'];
    }

    if ($order['delivery_status'] !== 'shipping') {
        return ['ok' => false, 'error' => 'Chỉ chấm điểm cho đơn hàng đang giao (chưa giao/chưa hủy).'];
    }

    $payload = [
        'order_code' => (string) $order['order_code'],
        'purchased_at' => (string) $order['purchased_at'],
        'item_count' => (int) $order['item_count'],
        'total_price' => (float) $order['total_price'],
        'total_freight' => (float) $order['total_freight'],
        'promised_days' => (int) $order['promised_days'],
    ];

    $result = ml_predict_order($payload);
    $now = date('Y-m-d H:i:s');

    if ($result['ok']) {
        $data = $result['data'];
        $reasons = '';
        if (isset($data['reasons']) && is_array($data['reasons'])) {
            $reasons = mb_substr(implode('; ', array_map('strval', $data['reasons'])), 0, 250);
        }

        $upd = $pdo->prepare(
            'UPDATE orders
             SET risk_score = :risk_score,
                 risk_level = :risk_level,
                 risk_reasons = :risk_reasons,
                 scoring_status = "scored",
                 scoring_error = NULL,
                 scored_at = :scored_at
             WHERE id = :id'
        );
        $upd->execute([
            ':risk_score' => (float) $data['risk_score'],
            ':risk_level' => in_array($data['risk_level'] ?? '', ['low', 'medium', 'high'], true)
                ? $data['risk_level']
                : 'low',
            ':risk_reasons' => $reasons,
            ':scored_at' => $now,
            ':id' => $orderId,
        ]);

        if ($isRetry && $actorId !== null) {
            $log = $pdo->prepare(
                'INSERT INTO order_logs (order_id, actor_id, action_type, note)
                 VALUES (:order_id, :actor_id, "retry_score", :note)'
            );
            $log->execute([
                ':order_id' => $orderId,
                ':actor_id' => $actorId,
                ':note' => sprintf(
                    'Chấm lại điểm nguy cơ thành công: %.2f%% (%s).',
                    ((float) $data['risk_score']) * 100,
                    risk_level_label((string) ($data['risk_level'] ?? 'low'))
                ),
            ]);
        }

        return ['ok' => true, 'data' => $data];
    }

    $errMsg = mb_substr((string) ($result['error'] ?? 'Lỗi không xác định'), 0, 250);
    $upd = $pdo->prepare(
        'UPDATE orders
         SET scoring_status = "failed",
             scoring_error = :scoring_error
         WHERE id = :id'
    );
    $upd->execute([
        ':scoring_error' => $errMsg,
        ':id' => $orderId,
    ]);

    return ['ok' => false, 'error' => $errMsg];
}

function import_orders_csv(string $tmpPath, string $originalFilename, int $userId): array
{
    $handle = fopen($tmpPath, 'rb');
    if ($handle === false) {
        return ['ok' => false, 'error' => 'Không thể mở tệp CSV vừa tải lên.'];
    }

    $rawHeader = fgetcsv($handle, 0, ',', '"', '\\');
    if ($rawHeader === false || count($rawHeader) === 0) {
        fclose($handle);
        return ['ok' => false, 'error' => 'Tệp CSV rỗng hoặc không đọc được dòng tiêu đề.'];
    }

    // Xóa UTF-8 BOM nếu tệp xuất từ Excel
    $rawHeader[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $rawHeader[0]);
    $headers = array_map(static fn($h) => strtolower(trim((string) $h)), $rawHeader);

    $aliases = [
        'order_code' => ['order_code', 'order_id', 'ma_don'],
        'purchased_at' => ['purchased_at', 'order_purchase_timestamp', 'ngay_dat'],
        'promised_date' => ['promised_date', 'order_estimated_delivery_date', 'han_giao'],
        'product_code' => ['product_code', 'product_id', 'ma_hang'],
        'price' => ['price', 'don_gia', 'gia'],
        'freight_value' => ['freight_value', 'phi_van_chuyen', 'freight'],
    ];

    $colMap = [];
    $missingCols = [];
    foreach ($aliases as$canonical => $candidates) {$found = null;
        foreach ($candidates as $cand) {$idx = array_search($cand,$headers, true);
            if ($idx !== false) {
                $found = (int)$idx;
                break;
            }
        }
        if ($found === null) {
            $missingCols[] =$canonical;
        } else {
            $colMap[$canonical] =$found;
        }
    }

    if (!empty($missingCols)) {
        fclose($handle);
        return [
            'ok' => false,
            'error' => 'Tệp CSV thiếu cột bắt buộc: ' . implode(', ', $missingCols)
                . '. Định dạng chuẩn: order_code, purchased_at, promised_date, product_code, price, freight_value.',
        ];
    }

    $totalRows = 0;
    $errorRows = 0;
    $errors = [];
    $groupedOrders = [];$lineNumber = 1;

    while (($row = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
        $lineNumber++;

        // Bỏ qua dòng trống hoàn toàn ở cuối tệp
        $nonEmpty = array_filter($row, static fn($cell) => trim((string)$cell) !== '');
        if (empty($nonEmpty)) {
            continue;
        }

        $totalRows++;
        $get = static fn(string$key): string => isset($row[$colMap[$key]]) ? trim((string) $row[$colMap[$key]]) : '';

        $orderCode =$get('order_code');
        $purchasedRaw =$get('purchased_at');
        $promisedRaw =$get('promised_date');
        $productCode =$get('product_code');
        $priceRaw =$get('price');
        $freightRaw =$get('freight_value');

        $missingFields = [];
        if ($orderCode === '') {$missingFields[] = 'order_code';
        }
        if ($purchasedRaw === '') {$missingFields[] = 'purchased_at';
        }
        if ($promisedRaw === '') {$missingFields[] = 'promised_date';
        }
        if ($productCode === '') {$missingFields[] = 'product_code';
        }
        if ($priceRaw === '') {$missingFields[] = 'price';
        }
        if ($freightRaw === '') {$missingFields[] = 'freight_value';
        }

        if (!empty($missingFields)) {
            $errorRows++;$errors[] = "Dòng {$lineNumber}: Thiếu dữ liệu ở cột " . implode(', ', $missingFields) . '.';
            continue;
        }

        if (mb_strlen($orderCode) > 64 || mb_strlen($productCode) > 64) {$errorRows++;
            $errors[] = "Dòng {$lineNumber}: Mã đơn hoặc mã sản phẩm vượt quá 64 ký tự.";
            continue;
        }

        $purchasedDt = parse_datetime_strict($purchasedRaw);
        if ($purchasedDt === null) {
            $errorRows++;$errors[] = "Dòng {$lineNumber}: Ngày đặt '{$purchasedRaw}' sai định dạng (dùng YYYY-MM-DD HH:MM:SS hoặc YYYY-MM-DD).";
            continue;
        }

        $promisedDt = parse_date_strict($promisedRaw);
        if ($promisedDt === null) {$errorRows++;
            $errors[] = "Dòng {$lineNumber}: Hạn giao '{$promisedRaw}' không hợp lệ (dùng YYYY-MM-DD).";
            continue;
        }

        $purchasedDay =$purchasedDt->setTime(0, 0, 0);
        if ($promisedDt <$purchasedDay) {
            $errorRows++;$errors[] = "Dòng {$lineNumber} (Đơn {$orderCode}): Hạn giao ({$promisedDt->format('Y-m-d')}) sớm hơn ngày đặt ({$purchasedDay->format('Y-m-d')}).";
            continue;
        }

        if (!is_numeric($priceRaw) || (float)$priceRaw < 0 || !is_numeric($freightRaw) || (float)$freightRaw < 0) {
            $errorRows++;$errors[] = "Dòng {$lineNumber} (Đơn {$orderCode}): Giá sản phẩm hoặc phí vận chuyển phải là số không âm.";
            continue;
        }

        $purchasedFormatted = $purchasedDt->format('Y-m-d H:i:s');$promisedFormatted = $promisedDt->format('Y-m-d');$promisedDays = (int) $purchasedDay->diff($promisedDt)->days;

        if (!isset($groupedOrders[$orderCode])) {
            $groupedOrders[$orderCode] = [
                'order_code' => $orderCode,
                'first_line' => $lineNumber,
                'purchased_at' => $purchasedFormatted,
                'promised_date' => $promisedFormatted,
                'promised_days' => $promisedDays,
                'items' => [],
                'total_price' => 0.0,
                'total_freight' => 0.0,
            ];
        } else {
            if (
                $groupedOrders[$orderCode]['purchased_at'] !==$purchasedFormatted
                || $groupedOrders[$orderCode]['promised_date'] !==$promisedFormatted
            ) {
                $errorRows++;$errors[] = "Dòng {$lineNumber} (Đơn {$orderCode}): Ngày đặt hoặc hạn giao không khớp với các dòng trước của cùng mã đơn.";
                continue;
            }
        }

        $price = round((float)$priceRaw, 2);
        $freight = round((float)$freightRaw, 2);
        $groupedOrders[$orderCode]['items'][] = [
            'product_code' => $productCode,
            'price' => $price,
            'freight_value' => $freight,
            'line' => $lineNumber,
        ];
        $groupedOrders[$orderCode]['total_price'] = round($groupedOrders[$orderCode]['total_price'] + $price, 2);$groupedOrders[$orderCode]['total_freight'] = round($groupedOrders[$orderCode]['total_freight'] +$freight, 2);
    }

    fclose($handle);

    $pdo = db();

    // Kiểm tra mã đơn đã tồn tại trong CSDL để chống nhập trùng
    $existingCodes = [];
    if (!empty($groupedOrders)) {
        $codes = array_keys($groupedOrders);
        $placeholders = implode(',', array_fill(0, count($codes), '?'));
        $dupStmt =$pdo->prepare("SELECT order_code FROM orders WHERE order_code IN ({$placeholders})");
        $dupStmt->execute($codes);
        $existingCodes = array_flip($dupStmt->fetchAll(PDO::FETCH_COLUMN));
    }

    $ordersToInsert = [];
    foreach ($groupedOrders as $code =>$orderData) {
        if (isset($existingCodes[$code])) {
            $countItems = count($orderData['items']);
            $errorRows +=$countItems;
            $errors[] = "Dòng {$orderData['first_line']}: Mã đơn '{$code}' đã tồn tại trong hệ thống (bỏ qua {$countItems} dòng hàng bị trùng).";
            continue;
        }
        $ordersToInsert[] =$orderData;
    }

    $insertedOrderIds = [];$batchId = 0;

    $pdo->beginTransaction();
    try {
        $batchStmt = $pdo->prepare(
            'INSERT INTO import_batches (filename, uploaded_by, total_rows, valid_orders, error_rows, error_details)
             VALUES (:filename, :uploaded_by, :total_rows, :valid_orders, :error_rows, :error_details)'
        );$batchStmt->execute([
            ':filename' => mb_substr($originalFilename, 0, 255),
            ':uploaded_by' =>$userId,
            ':total_rows' => $totalRows,
            ':valid_orders' => count($ordersToInsert),
            ':error_rows' => $errorRows,
            ':error_details' => empty($errors) ? null : implode("\n", $errors),
        ]);
        $batchId = (int)$pdo->lastInsertId();

        $orderStmt =$pdo->prepare(
            'INSERT INTO orders (
                order_code, import_batch_id, purchased_at, promised_date, promised_days,
                item_count, total_price, total_freight, delivery_status, scoring_status
            ) VALUES (
                :order_code, :import_batch_id, :purchased_at, :promised_date, :promised_days,
                :item_count, :total_price, :total_freight, "shipping", "pending"
            )'
        );

        $itemStmt =$pdo->prepare(
            'INSERT INTO order_items (order_id, item_seq, product_code, price, freight_value)
             VALUES (:order_id, :item_seq, :product_code, :price, :freight_value)'
        );

        foreach ($ordersToInsert as $ord) {$orderStmt->execute([
                ':order_code' => $ord['order_code'],
                ':import_batch_id' => $batchId,
                ':purchased_at' => $ord['purchased_at'],
                ':promised_date' => $ord['promised_date'],
                ':promised_days' => $ord['promised_days'],
                ':item_count' => count($ord['items']),
                ':total_price' => $ord['total_price'],
                ':total_freight' => $ord['total_freight'],
            ]);
            $newOrderId = (int)$pdo->lastInsertId();
            $insertedOrderIds[] =$newOrderId;

            foreach ($ord['items'] as$idx => $item) {$itemStmt->execute([
                    ':order_id' => $newOrderId,
                    ':item_seq' => $idx + 1,
                    ':product_code' =>$item['product_code'],
                    ':price' => $item['price'],
                    ':freight_value' => $item['freight_value'],
                ]);
            }
        }

        $pdo->commit();
    } catch (Throwable $e) {$pdo->rollBack();
        return ['ok' => false, 'error' => 'Lỗi lưu dữ liệu vào MySQL: ' . $e->getMessage()];
    }

    // Chấm điểm từng đơn vừa lưu qua dịch vụ Python (nếu Python lỗi, đơn vẫn giữ nguyên ở trạng thái failed)
    $scoredCount = 0;
    $scoringFailedCount = 0;
    $lastScoringError = '';

    foreach ($insertedOrderIds as $oid) {$scoreRes = score_single_order($oid,$userId, false);
        if ($scoreRes['ok']) {$scoredCount++;
        } else {
            $scoringFailedCount++;
            $lastScoringError = (string) ($scoreRes['error'] ?? '');
        }
    }

    return [
        'ok' => true,
        'batch_id' => $batchId,
        'total_rows' => $totalRows,
        'valid_orders' => count($insertedOrderIds),
        'error_rows' => $errorRows,
        'errors' => $errors,
        'scored_count' => $scoredCount,
        'scoring_failed_count' => $scoringFailedCount,
        'last_scoring_error' => $lastScoringError,
    ];
}

function risk_level_label(?string $level): string
{
    return match ($level) {
        'high' => 'Nguy cơ cao',
        'medium' => 'Nguy cơ trung bình',
        'low' => 'Nguy cơ thấp',
        default => 'Chưa chấm điểm',
    };
}

function delivery_status_label(string $status): string
{
    return match ($status) {
        'shipping' => 'Đang giao',
        'delivered' => 'Đã giao',
        'canceled' => 'Đã hủy',
        default => $status,
    };
}

function compute_overdue_info(array $order): array
{
    if (($order['delivery_status'] ?? '') !== 'shipping') {
        return ['is_overdue' => false, 'days' => 0, 'label' => 'Đã kết thúc'];
    }

    $today = new DateTimeImmutable(date('Y-m-d'));
    $promised = new DateTimeImmutable((string)$order['promised_date']);

    if ($today > $promised) {$days = (int) $promised->diff($today)->days;
        return ['is_overdue' => true, 'days' => $days, 'label' => "Quá hạn {$days} ngày"];
    }

    if ($today ==$promised) {
        return ['is_overdue' => false, 'days' => 0, 'label' => 'Đến hạn hôm nay'];
    }

    $daysLeft = (int) $today->diff($promised)->days;
    return ['is_overdue' => false, 'days' => -$daysLeft, 'label' => "Còn {$daysLeft} ngày"];
}