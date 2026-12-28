<?php
declare(strict_types=1);

require_once __DIR__ . '/../../src/db.php';
require_once __DIR__ . '/../../src/auth.php';
require_once __DIR__ . '/../../src/settings_service.php';

header('Content-Type: application/json; charset=utf-8');

$user = current_user();
if (!$user || !in_array($user['role'], ['leader', 'staff'], true)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Chỉ tài khoản doanh nghiệp mới được mô phỏng ML.'], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Chỉ hỗ trợ POST.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$raw = file_get_contents('php://input');
$input = json_decode((string) $raw, true);
if (!is_array($input)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'JSON đầu vào không hợp lệ.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$thresholds = get_ml_thresholds();
$highTh = isset($input['high_threshold']) ? (float) $input['high_threshold'] : $thresholds['high'];
$medTh  = isset($input['medium_threshold']) ? (float) $input['medium_threshold'] : $thresholds['medium'];

$payload = [
    'order_code'       => 'SIM-' . date('His'),
    'purchased_at'     => (string) ($input['purchased_at'] ?? date('Y-m-d H:i:s')),
    'item_count'       => max(1, (int) ($input['item_count'] ?? 1)),
    'total_price'      => max(0.0, (float) ($input['total_price'] ?? 500)),
    'total_freight'    => max(0.0, (float) ($input['total_freight'] ?? 45)),
    'promised_days'    => max(1, (int) ($input['promised_days'] ?? 10)),
    'high_threshold'   => $highTh,
    'medium_threshold' => $medTh,
];

$cfg = app_config();
$baseUrl = rtrim((string) ($cfg['ml']['base_url'] ?? $cfg['ml_service_url'] ?? 'http://127.0.0.1:8000'), '/');

$ch = curl_init($baseUrl . '/predict');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST           => true,
    CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
    CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
    CURLOPT_CONNECTTIMEOUT => 2,
    CURLOPT_TIMEOUT        => 3,
]);
$response = curl_exec($ch);
$httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curlErr = curl_error($ch);
curl_close($ch);

if ($response === false || $httpCode !== 200) {
    http_response_code(503);
    echo json_encode([
        'ok'    => false,
        'error' => 'Không kết nối được dịch vụ Python ML (' . ($curlErr ?: 'HTTP ' . $httpCode) . ').',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$data = json_decode($response, true);
if (!is_array($data)) {
    http_response_code(502);
    echo json_encode(['ok' => false, 'error' => 'Phản hồi từ Python ML không hợp lệ.'], JSON_UNESCAPED_UNICODE);
    exit;
}

echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);
