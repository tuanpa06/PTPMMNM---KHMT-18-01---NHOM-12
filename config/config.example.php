<?php
return [
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'dbname' => 'delay_tracker',
        'user' => 'btl_user',
        'pass' => 'btl_pass123',
        'charset' => 'utf8mb4',
    ],
    'python_api' => [
        'base_url' => 'http://127.0.0.1:8000',
        'timeout_seconds' => 3,
    ],
    'app' => [
        'name' => 'Hệ thống Theo dõi & Dự báo Đơn giao trễ',
        'timezone' => 'Asia/Ho_Chi_Minh',
    ],
];