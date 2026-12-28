<?php
declare(strict_types=1);

require_once __DIR__ . '/../php-app/src/db.php';

$pdo = db();

function col_exists(PDO $pdo, string $table, string $col): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c'
    );
    $stmt->execute([':t' => $table, ':c' => $col]);
    return (int) $stmt->fetchColumn() > 0;
}

// 1. Bo sung dia chi mac dinh cua Shop trong bang users
$userCols = [
    'province'       => 'ALTER TABLE users ADD COLUMN province VARCHAR(64) NULL AFTER phone',
    'district'       => 'ALTER TABLE users ADD COLUMN district VARCHAR(64) NULL AFTER province',
    'address_detail' => 'ALTER TABLE users ADD COLUMN address_detail VARCHAR(255) NULL AFTER district',
];
foreach ($userCols as $c => $sql) {
    if (!col_exists($pdo, 'users', $c)) {
        $pdo->exec($sql);
    }
}

// 2. Bo sung dia chi nguoi gui & tinh gui/nhan trong bang orders
$orderCols = [
    'sender_address'    => 'ALTER TABLE orders ADD COLUMN sender_address VARCHAR(255) NULL AFTER sender_phone',
    'sender_province'   => 'ALTER TABLE orders ADD COLUMN sender_province VARCHAR(64) NULL AFTER sender_address',
    'receiver_province' => 'ALTER TABLE orders ADD COLUMN receiver_province VARCHAR(64) NULL AFTER receiver_address',
];
foreach ($orderCols as $c => $sql) {
    if (!col_exists($pdo, 'orders', $c)) {
        $pdo->exec($sql);
    }
}

// 3. Dien dia chi mau cho 2 shop mau neu chua co
$pdo->exec("UPDATE users SET province = 'Hà Nội', district = 'Quận Cầu Giấy', address_detail = 'Số 88 Xuân Thủy' WHERE username = 'customer1' AND province IS NULL");
$pdo->exec("UPDATE users SET province = 'TP. Hồ Chí Minh', district = 'Quận 3', address_detail = 'Số 125 Nguyễn Đình Chiểu' WHERE username = 'customer2' AND province IS NULL");

// Dien dia chi nguoi gui cho cac don demo cu neu con trong
$pdo->exec("UPDATE orders SET sender_address = 'Số 88 Xuân Thủy, Quận Cầu Giấy, Hà Nội', sender_province = 'Hà Nội' WHERE sender_address IS NULL AND sender_name IS NOT NULL");

echo "=== HOAN TAT MIGRATE V2.1 (DIA CHI SHOP & TINH/HUYEN) ===\n";
