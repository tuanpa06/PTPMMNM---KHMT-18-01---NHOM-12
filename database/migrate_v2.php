<?php
declare(strict_types=1);

require_once __DIR__ . '/../php-app/src/db.php';

$pdo = db();

function column_exists(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c'
    );
    $stmt->execute([':t' => $table, ':c' => $column]);
    return (int) $stmt->fetchColumn() > 0;
}

function constraint_exists(PDO $pdo, string $table, string $constraint): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND CONSTRAINT_NAME = :c'
    );
    $stmt->execute([':t' => $table, ':c' => $constraint]);
    return (int) $stmt->fetchColumn() > 0;
}

echo "=== [1/4] Nang cap bang users va orders ===\n";

// 1. Mo rong role cua users them 'customer' va cot phone
$pdo->exec("ALTER TABLE users MODIFY COLUMN role ENUM('leader', 'staff', 'customer') NOT NULL DEFAULT 'staff'");
if (!column_exists($pdo, 'users', 'phone')) {
    $pdo->exec("ALTER TABLE users ADD COLUMN phone VARCHAR(20) NULL AFTER full_name");
}

// 2. Mo rong bang orders cho nghiep vu van tai (khach gui, nguoi nhan, goi cuoc, chang hien tai)
$orderColumns = [
    'customer_id'      => "ALTER TABLE orders ADD COLUMN customer_id INT UNSIGNED NULL AFTER import_batch_id",
    'sender_name'      => "ALTER TABLE orders ADD COLUMN sender_name VARCHAR(100) NULL AFTER customer_id",
    'sender_phone'     => "ALTER TABLE orders ADD COLUMN sender_phone VARCHAR(20) NULL AFTER sender_name",
    'receiver_name'    => "ALTER TABLE orders ADD COLUMN receiver_name VARCHAR(100) NULL AFTER sender_phone",
    'receiver_phone'   => "ALTER TABLE orders ADD COLUMN receiver_phone VARCHAR(20) NULL AFTER receiver_name",
    'receiver_address' => "ALTER TABLE orders ADD COLUMN receiver_address VARCHAR(255) NULL AFTER receiver_phone",
    'service_type'     => "ALTER TABLE orders ADD COLUMN service_type ENUM('express', 'standard', 'economy') NOT NULL DEFAULT 'standard' AFTER receiver_address",
    'current_stage'    => "ALTER TABLE orders ADD COLUMN current_stage VARCHAR(40) NOT NULL DEFAULT 'in_transit' AFTER delivery_status",
];

foreach ($orderColumns as $col => $sql) {
    if (!column_exists($pdo, 'orders', $col)) {
        $pdo->exec($sql);
    }
}

if (!constraint_exists($pdo, 'orders', 'fk_orders_customer')) {
    $pdo->exec(
        'ALTER TABLE orders
         ADD INDEX idx_orders_customer_id (customer_id),
         ADD CONSTRAINT fk_orders_customer
             FOREIGN KEY (customer_id) REFERENCES users(id)
             ON UPDATE CASCADE ON DELETE SET NULL'
    );
}

echo "=== [2/4] Tao 3 bang moi (system_settings, order_tracking_events, support_tickets) ===\n";

$pdo->exec("
CREATE TABLE IF NOT EXISTS system_settings (
    setting_key VARCHAR(64) PRIMARY KEY,
    setting_value VARCHAR(255) NOT NULL,
    description VARCHAR(255) NULL,
    updated_by INT UNSIGNED NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_settings_user
        FOREIGN KEY (updated_by) REFERENCES users(id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

$pdo->exec("
CREATE TABLE IF NOT EXISTS order_tracking_events (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id BIGINT UNSIGNED NOT NULL,
    stage_code VARCHAR(40) NOT NULL,
    stage_label VARCHAR(120) NOT NULL,
    location VARCHAR(120) NOT NULL,
    note VARCHAR(255) NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_tracking_order_time (order_id, created_at DESC),
    CONSTRAINT fk_tracking_order
        FOREIGN KEY (order_id) REFERENCES orders(id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_tracking_user
        FOREIGN KEY (created_by) REFERENCES users(id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

$pdo->exec("
CREATE TABLE IF NOT EXISTS support_tickets (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id BIGINT UNSIGNED NOT NULL,
    customer_id INT UNSIGNED NOT NULL,
    ticket_type ENUM('expedite', 'address_change', 'complaint', 'other') NOT NULL DEFAULT 'expedite',
    subject VARCHAR(150) NOT NULL,
    message TEXT NOT NULL,
    status ENUM('open', 'in_progress', 'resolved') NOT NULL DEFAULT 'open',
    staff_reply TEXT NULL,
    handled_by INT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_tickets_status_created (status, created_at DESC),
    CONSTRAINT fk_tickets_order
        FOREIGN KEY (order_id) REFERENCES orders(id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_tickets_customer
        FOREIGN KEY (customer_id) REFERENCES users(id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_tickets_handler
        FOREIGN KEY (handled_by) REFERENCES users(id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

echo "=== [3/4] Nap cau hinh nguong ML mac dinh ===\n";

$defaultHigh = '0.0611';
$defaultMed = '0.0483';
$defaultBase = '0.0349';

$metricsPath = __DIR__ . '/../python-service/model/metrics.json';
if (is_file($metricsPath)) {
    $metrics = json_decode((string) file_get_contents($metricsPath), true);
    if (is_array($metrics)) {
        if (isset($metrics['thresholds']['high'])) {
            $defaultHigh = number_format((float) $metrics['thresholds']['high'], 4, '.', '');
        }
        if (isset($metrics['thresholds']['medium'])) {
            $defaultMed = number_format((float) $metrics['thresholds']['medium'], 4, '.', '');
        }
        if (isset($metrics['test_delay_rate'])) {
            $defaultBase = number_format((float) $metrics['test_delay_rate'], 4, '.', '');
        }
    }
}

$settings = [
    ['ml_threshold_high', $defaultHigh, 'Ngưỡng xác suất phân loại Nguy cơ Cao (ví dụ 0.0611 = 6.11%)'],
    ['ml_threshold_medium', $defaultMed, 'Ngưỡng xác suất phân loại Nguy cơ Trung bình'],
    ['ml_baseline_delay_rate', $defaultBase, 'Tỷ lệ giao trễ trung bình thực tế trên tập kiểm thử Olist'],
    ['company_name', 'DelayGuard Express', 'Tên thương hiệu công ty vận tải hiển thị trên cổng khách hàng'],
    ['company_hotline', '1900 8095', 'Tổng đài hỗ trợ khách hàng'],
];

$settingStmt = $pdo->prepare(
    'INSERT INTO system_settings (setting_key, setting_value, description)
     VALUES (:k, :v, :d)
     ON DUPLICATE KEY UPDATE description = VALUES(description)'
);
foreach ($settings as [$k, $v, $d]) {
    $settingStmt->execute([':k' => $k, ':v' => $v, ':d' => $d]);
}

echo "=== [4/4] Bo sung tai khoan mau (customer1, customer2, staff3) ===\n";

$accounts = [
    ['leader', 'leader123', 'Nguyễn Minh Quân (Admin)', 'leader', '0901234000'],
    ['staff1', 'staff123', 'Trần Nhân Viên A', 'staff', '0901234001'],
    ['staff2', 'staff123', 'Lê Nhân Viên B', 'staff', '0901234002'],
    ['staff3', 'staff123', 'Phạm Điều Phối C', 'staff', '0901234003'],
    ['customer1', 'customer123', 'Shop Thời Trang Minh Anh', 'customer', '0988111222'],
    ['customer2', 'customer123', 'Cửa Hàng Gia Dụng An Khang', 'customer', '0988333444'],
];

$checkUser = $pdo->prepare('SELECT id FROM users WHERE username = :u');
$insertUser = $pdo->prepare(
    'INSERT INTO users (username, password_hash, full_name, phone, role, is_active)
     VALUES (:u, :p, :n, :ph, :r, 1)'
);
$updatePhone = $pdo->prepare('UPDATE users SET phone = COALESCE(phone, :ph) WHERE username = :u');

foreach ($accounts as [$u, $pass, $name, $role, $phone]) {
    $checkUser->execute([':u' => $u]);
    if (!$checkUser->fetchColumn()) {
        $insertUser->execute([
            ':u'  => $u,
            ':p'  => password_hash($pass, PASSWORD_DEFAULT),
            ':n'  => $name,
            ':ph' => $phone,
            ':r'  => $role,
        ]);
        echo "  + Tao tai khoan: {$u} ({$role})\n";
    } else {
        $updatePhone->execute([':ph' => $phone, ':u' => $u]);
    }
}

echo "=== HOAN TAT MIGRATE V2 (8 BANG) ===\n";
