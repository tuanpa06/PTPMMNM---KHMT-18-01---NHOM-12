<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';

function ml_health(): array
{
    $cfg = app_config()['python_api'];
    $url = rtrim($cfg['base_url'], '/') . '/health';

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT => (int) $cfg['timeout_seconds'],
    ]);

    $body = curl_exec($ch);
    $errno = curl_errno($ch);
    $error = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

    if ($errno !== 0) {
        return ['ok' => false, 'error' => 'Không kết nối được dịch vụ Python: ' . $error];
    }

    $decoded = json_decode((string) $body, true);
    if ($status !== 200 || !is_array($decoded)) {
        return ['ok' => false, 'error' => 'Dịch vụ Python trả về mã HTTP ' . $status];
    }

    return ['ok' => true, 'data' => $decoded];
}

function ml_predict_order(array $payload): array
{
    $cfg = app_config()['python_api'];
    $url = rtrim($cfg['base_url'], '/') . '/predict';

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT => (int) $cfg['timeout_seconds'],
    ]);

    $body = curl_exec($ch);
    $errno = curl_errno($ch);
    $error = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

    if ($errno !== 0) {
        return ['ok' => false, 'error' => 'Lỗi gọi dịch vụ Python (hết thời gian chờ hoặc mất kết nối): ' . $error];
    }

    $decoded = json_decode((string) $body, true);
    if ($status !== 200 || !is_array($decoded) || !isset($decoded['risk_score'])) {
        $msg = is_array($decoded) && isset($decoded['error']) ? (string) $decoded['error'] : ('HTTP ' . $status);
        return ['ok' => false, 'error' => 'Dịch vụ Python báo lỗi: ' . $msg];
    }

    return ['ok' => true, 'data' => $decoded];
}