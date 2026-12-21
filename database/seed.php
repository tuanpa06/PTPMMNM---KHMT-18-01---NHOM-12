<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/php-app/src/db.php';

$users = [
    ['leader', 'leader123', 'Nguyễn Trưởng Nhóm', 'leader'],
    ['staff1', 'staff123', 'Trần Nhân Viên A', 'staff'],
    ['staff2', 'staff123', 'Lê Nhân Viên B', 'staff'],
];

$stmt = db()->prepare(
    'INSERT INTO users (username, password_hash, full_name, role)
     VALUES (:username, :password_hash, :full_name, :role)
     ON DUPLICATE KEY UPDATE full_name = VALUES(full_name), role = VALUES(role)'
);

foreach ($users as [$username, $plainPassword, $fullName, $role]) {
    $stmt->execute([
        ':username' => $username,
        ':password_hash' => password_hash($plainPassword, PASSWORD_DEFAULT),
        ':full_name' => $fullName,
        ':role' => $role,
    ]);
}

echo "Đã cập nhật 3 tài khoản mẫu: leader/leader123, staff1/staff123, staff2/staff123\n";