<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/order_service.php';

header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'Chỉ hỗ trợ phương thức GET (chỉ đọc).'], JSON_UNESCAPED_UNICODE);
    exit;
}

$riskLevel = trim((string) ($_GET['risk_level'] ?? ''));
$overdueOnly = (string) ($_GET['overdue_only'] ?? '') === '1';
$limit = isset($_GET['limit']) && ctype_digit((string) $_GET['limit'])
    ? max(1, min(200, (int) $_GET['limit']))
    : 50;

$where = ['o.delivery_status = "shipping"'];
$params = [];

if (in_array($riskLevel, ['high', 'medium', 'low'], true)) {
    $where[] = 'o.scoring_status = "scored" AND o.risk_level = :risk_level';
    $params[':risk_level'] = $riskLevel;
} elseif ($riskLevel === 'unscored') {
    $where[] = 'o.scoring_status IN ("failed", "pending")';
}

if ($overdueOnly) {
    $where[] = 'o.promised_date < CURDATE()';
}

try {
    $sql = 'SELECT o.id, o.order_code, o.purchased_at, o.promised_date, o.promised_days,
                   o.item_count, o.total_price, o.total_freight, o.delivery_status,
                   o.risk_score, o.risk_level, o.risk_reasons, o.scoring_status,
                   u.full_name AS assignee_name
            FROM orders o
            LEFT JOIN users u ON u.id = o.assigned_to
            WHERE ' . implode(' AND ', $where) . '
            ORDER BY (o.risk_score IS NULL) ASC, o.risk_score DESC, o.promised_date ASC
            LIMIT ' . $limit;

    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    $items = [];
    foreach ($rows as $row) {
        $overdue = compute_overdue_info($row);
        $items[] = [
            'id' => (int) $row['id'],
            'order_code' => $row['order_code'],
            'purchased_at' => $row['purchased_at'],
            'promised_date' => $row['promised_date'],
            'promised_days' => (int) $row['promised_days'],
            'item_count' => (int) $row['item_count'],
            'total_price' => (float) $row['total_price'],
            'total_freight' => (float) $row['total_freight'],
            'delivery_status' => $row['delivery_status'],
            'risk_score' => $row['risk_score'] !== null ? (float) $row['risk_score'] : null,
            'risk_level' => $row['risk_level'],
            'risk_reasons' => $row['risk_reasons'],
            'scoring_status' => $row['scoring_status'],
            'is_overdue' => $overdue['is_overdue'],
            'overdue_label' => $overdue['label'],
            'assignee_name' => $row['assignee_name'],
        ];
    }

    $summary = db()->query(
        'SELECT
            COUNT(*) AS total_shipping,
            SUM(CASE WHEN scoring_status = "scored" AND risk_level = "high" THEN 1 ELSE 0 END) AS high_risk_count,
            SUM(CASE WHEN promised_date < CURDATE() THEN 1 ELSE 0 END) AS overdue_count
         FROM orders
         WHERE delivery_status = "shipping"'
    )->fetch() ?: [];

    echo json_encode([
        'status' => 'ok',
        'generated_at' => date('Y-m-d H:i:s'),
        'summary' => [
            'total_shipping' => (int) ($summary['total_shipping'] ?? 0),
            'high_risk_count' => (int) ($summary['high_risk_count'] ?? 0),
            'overdue_count' => (int) ($summary['overdue_count'] ?? 0),
        ],
        'count' => count($items),
        'items' => $items,
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'message' => 'Không thể truy xuất dữ liệu: ' . $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE);
}