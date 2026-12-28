<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';

function get_system_settings(): array
{
    $defaults = [
        'ml_threshold_high'      => '0.0611',
        'ml_threshold_medium'    => '0.0483',
        'ml_baseline_delay_rate' => '0.0349',
        'company_name'           => 'DelayGuard Express',
        'company_hotline'        => '1900 8095',
    ];

    try {
        $rows = db()->query('SELECT setting_key, setting_value FROM system_settings')->fetchAll();
        foreach ($rows as $r) {
            $defaults[$r['setting_key']] = (string) $r['setting_value'];
        }
    } catch (Throwable $e) {
        // Giu mac dinh neu chua migrate
    }
    return $defaults;
}

function get_ml_thresholds(): array
{
    $s = get_system_settings();
    return [
        'high'     => max(0.01, (float) $s['ml_threshold_high']),
        'medium'   => max(0.005, (float) $s['ml_threshold_medium']),
        'baseline' => max(0.001, (float) $s['ml_baseline_delay_rate']),
    ];
}

function load_ml_metrics(): array
{
    $path = __DIR__ . '/../../python-service/model/metrics.json';
    if (!is_file($path)) {
        return [];
    }
    $decoded = json_decode((string) file_get_contents($path), true);
    return is_array($decoded) ? $decoded : [];
}

function format_relative_risk(?float $score, ?float $baseline = null): string
{
    if ($score === null) {
        return '';
    }
    $base = $baseline ?? get_ml_thresholds()['baseline'];
    if ($base <= 0) {
        return '';
    }
    $ratio = $score / $base;
    if ($ratio >= 1.2) {
        return 'gấp ' . number_format($ratio, 1, ',', '.') . '× TB';
    }
    return number_format($ratio, 1, ',', '.') . '× TB';
}

function recalculate_all_order_risk_levels(float $high, float $medium): array
{
    $pdo = db();
    $stmt = $pdo->prepare(
        "UPDATE orders
         SET risk_level = CASE
             WHEN risk_score >= :high THEN 'high'
             WHEN risk_score >= :med THEN 'medium'
             ELSE 'low'
         END
         WHERE risk_score IS NOT NULL"
    );
    $stmt->execute([':high' => $high, ':med' => $medium]);

    $counts = ['high' => 0, 'medium' => 0, 'low' => 0];
    $rows = $pdo->query(
        "SELECT risk_level, COUNT(*) AS cnt FROM orders WHERE risk_level IS NOT NULL GROUP BY risk_level"
    )->fetchAll();
    foreach ($rows as $r) {
        $counts[(string) $r['risk_level']] = (int) $r['cnt'];
    }
    return $counts;
}

function update_ml_thresholds(float $high, float $medium, int $actorId): array
{
    if ($medium < 0.005 || $high > 0.95 || $medium >= $high) {
        return ['ok' => false, 'error' => 'Ngưỡng Trung bình phải từ 0.5% trở lên và nhỏ hơn Ngưỡng Cao (tối đa 95%).'];
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO system_settings (setting_key, setting_value, updated_by)
             VALUES (:k, :v, :u)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)'
        );
        $stmt->execute([':k' => 'ml_threshold_high', ':v' => number_format($high, 4, '.', ''), ':u' => $actorId]);
        $stmt->execute([':k' => 'ml_threshold_medium', ':v' => number_format($medium, 4, '.', ''), ':u' => $actorId]);

        $counts = recalculate_all_order_risk_levels($high, $medium);
        $pdo->commit();
        return ['ok' => true, 'counts' => $counts];
    } catch (Throwable $e) {
        $pdo->rollBack();
        return ['ok' => false, 'error' => 'Lỗi lưu cấu hình: ' . $e->getMessage()];
    }
}

function auto_assign_unassigned_orders(int $actorId): array
{
    $pdo = db();

    $staffRows = $pdo->query(
        "SELECT u.id, u.full_name,
                SUM(CASE WHEN o.delivery_status = 'shipping' THEN 1 ELSE 0 END) AS active_cnt
         FROM users u
         LEFT JOIN orders o ON o.assigned_to = u.id
         WHERE u.role = 'staff' AND u.is_active = 1
         GROUP BY u.id, u.full_name
         ORDER BY active_cnt ASC, u.id ASC"
    )->fetchAll();

    if (empty($staffRows)) {
        return ['ok' => false, 'error' => 'Không có nhân viên vận hành nào đang hoạt động để phân công.'];
    }

    $unassigned = $pdo->query(
        "SELECT id, order_code
         FROM orders
         WHERE delivery_status = 'shipping' AND assigned_to IS NULL
         ORDER BY (promised_date < CURDATE()) DESC, COALESCE(risk_score, 0) DESC, promised_date ASC"
    )->fetchAll();

    if (empty($unassigned)) {
        return ['ok' => true, 'assigned_count' => 0, 'message' => 'Tất cả đơn đang giao đều đã có người phụ trách.'];
    }

    $workloads = [];
    foreach ($staffRows as $s) {
        $workloads[(int) $s['id']] = [
            'name'  => (string) $s['full_name'],
            'count' => (int) $s['active_cnt'],
        ];
    }

    $tz = new DateTimeZone('Asia/Ho_Chi_Minh');
    $nextCheck = (new DateTimeImmutable('now', $tz))->modify('+1 day')->setTime(9, 30)->format('Y-m-d H:i:s');

    $pdo->beginTransaction();
    try {
        $upd = $pdo->prepare('UPDATE orders SET assigned_to = :sid WHERE id = :oid');
        $log = $pdo->prepare(
            "INSERT INTO order_logs (order_id, actor_id, action_type, assigned_to_id, next_check_at, note)
             VALUES (:oid, :actor, 'assign', :sid, :ncheck, :note)"
        );

        foreach ($unassigned as $ord) {
            // Chon nhan vien dang giu it don nhat
            $chosenId = null;
            $minLoad = PHP_INT_MAX;
            foreach ($workloads as $sid => $info) {
                if ($info['count'] < $minLoad) {
                    $minLoad = $info['count'];
                    $chosenId = $sid;
                }
            }

            $upd->execute([':sid' => $chosenId, ':oid' => (int) $ord['id']]);
            $log->execute([
                ':oid'    => (int) $ord['id'],
                ':actor'  => $actorId,
                ':sid'    => $chosenId,
                ':ncheck' => $nextCheck,
                ':note'   => 'Tự động điều phối cân bằng tải cho ' . $workloads[$chosenId]['name'] . '.',
            ]);
            $workloads[$chosenId]['count']++;
        }

        $pdo->commit();
        return [
            'ok'             => true,
            'assigned_count' => count($unassigned),
            'message'        => 'Đã tự động phân công cân bằng tải ' . count($unassigned) . ' đơn hàng cho ' . count($workloads) . ' nhân viên.',
        ];
    } catch (Throwable $e) {
        $pdo->rollBack();
        return ['ok' => false, 'error' => 'Lỗi tự động phân công: ' . $e->getMessage()];
    }
}
