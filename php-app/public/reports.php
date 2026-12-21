<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/auth.php';
require_once dirname(__DIR__) . '/src/order_service.php';
require_once dirname(__DIR__) . '/views/layout.php';

$user = require_login();
$mlStatus = ml_health();

$promisedFrom = trim((string) ($_GET['promised_from'] ?? ''));
$promisedTo = trim((string) ($_GET['promised_to'] ?? ''));
$riskLevel = trim((string) ($_GET['risk_level'] ?? ''));

$where = ['1=1'];
$params = [];
$baseFilterQuery = [];

if ($promisedFrom !== '' && parse_date_strict($promisedFrom) !== null) {
    $where[] = 'promised_date >= :promised_from';
    $params[':promised_from'] = $promisedFrom;
    $baseFilterQuery['promised_from'] = $promisedFrom;
}

if ($promisedTo !== '' && parse_date_strict($promisedTo) !== null) {
    $where[] = 'promised_date <= :promised_to';
    $params[':promised_to'] = $promisedTo;
    $baseFilterQuery['promised_to'] = $promisedTo;
}

if (in_array($riskLevel, ['high', 'medium', 'low'], true)) {
    $where[] = 'scoring_status = "scored" AND risk_level = :risk_level';
    $params[':risk_level'] = $riskLevel;
    $baseFilterQuery['risk_level'] = $riskLevel;
} elseif ($riskLevel === 'unscored') {
    $where[] = 'scoring_status IN ("failed", "pending")';
    $baseFilterQuery['risk_level'] = 'unscored';
}

$whereSql = implode(' AND ', $where);

// Tổng hợp các con số KPI chính
$sumStmt = db()->prepare(
    "SELECT
        COUNT(*) AS total_orders,
        SUM(CASE WHEN delivery_status = 'delivered' AND is_late = 0 THEN 1 ELSE 0 END) AS on_time_count,
        SUM(CASE WHEN delivery_status = 'delivered' AND is_late = 1 THEN 1 ELSE 0 END) AS late_count,
        SUM(CASE WHEN delivery_status = 'shipping' AND promised_date < CURDATE() THEN 1 ELSE 0 END) AS overdue_count,
        SUM(CASE WHEN delivery_status = 'shipping' AND promised_date >= CURDATE() THEN 1 ELSE 0 END) AS shipping_ok_count,
        SUM(CASE WHEN delivery_status = 'canceled' THEN 1 ELSE 0 END) AS canceled_count
     FROM orders
     WHERE {$whereSql}"
);
$sumStmt->execute($params);
$summary = $sumStmt->fetch() ?: [];

$totalOrders = (int) ($summary['total_orders'] ?? 0);
$onTimeCount = (int) ($summary['on_time_count'] ?? 0);
$lateCount = (int) ($summary['late_count'] ?? 0);
$overdueCount = (int) ($summary['overdue_count'] ?? 0);
$canceledCount = (int) ($summary['canceled_count'] ?? 0);
$deliveredTotal = $onTimeCount + $lateCount;
$lateRatePct = $deliveredTotal > 0 ? round(($lateCount / $deliveredTotal) * 100, 1) : 0.0;

// Đối chiếu theo từng mức nguy cơ ML (tuân thủ STRICT / ONLY_FULL_GROUP_BY của MySQL 8.4)
$bucketExpr = "CASE WHEN scoring_status = 'scored' AND risk_level IS NOT NULL THEN risk_level ELSE 'unscored' END";
$groupStmt = db()->prepare(
    "SELECT
        {$bucketExpr} AS risk_bucket,
        COUNT(*) AS total_orders,
        SUM(CASE WHEN delivery_status = 'shipping' THEN 1 ELSE 0 END) AS shipping_count,
        SUM(CASE WHEN delivery_status = 'shipping' AND promised_date < CURDATE() THEN 1 ELSE 0 END) AS overdue_count,
        SUM(CASE WHEN delivery_status = 'delivered' AND is_late = 0 THEN 1 ELSE 0 END) AS on_time_count,
        SUM(CASE WHEN delivery_status = 'delivered' AND is_late = 1 THEN 1 ELSE 0 END) AS late_count,
        SUM(CASE WHEN delivery_status = 'canceled' THEN 1 ELSE 0 END) AS canceled_count
     FROM orders
     WHERE {$whereSql}
     GROUP BY {$bucketExpr}"
);
$groupStmt->execute($params);
$rawBuckets = $groupStmt->fetchAll();

$bucketMap = [];
foreach ($rawBuckets as $row) {
    $bucketMap[$row['risk_bucket']] = $row;
}

$orderedBuckets = [
    'high' => 'Nguy cơ cao',
    'medium' => 'Nguy cơ trung bình',
    'low' => 'Nguy cơ thấp',
    'unscored' => 'Chưa chấm điểm',
];

function orders_drill_url(array $base, array $extra): string
{
    return '/orders.php?' . http_build_query(array_merge($base, $extra));
}

$exportUrl = orders_drill_url($baseFilterQuery, ['export' => 'csv']);

render_header('Báo cáo đối chiếu', 'reports', $mlStatus);
?>
<div class="page-header">
  <div>
    <h1 class="page-title">Báo cáo đối chiếu dự báo &amp; thực tế</h1>
    <p class="page-subtitle">
      Bấm trực tiếp vào từng thẻ số đếm hoặc con số trong bảng để mở đúng danh sách đơn cấu thành.
    </p>
  </div>
  <a class="btn" href="<?= e($exportUrl) ?>">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
      <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
      <polyline points="7 10 12 15 17 10"/>
      <line x1="12" y1="15" x2="12" y2="3"/>
    </svg>
    <span>Xuất CSV báo cáo (<?= $totalOrders ?> đơn)</span>
  </a>
</div>

<section class="card">
  <form method="get" action="/reports.php" class="filter-bar" style="grid-template-columns:repeat(3, minmax(0, 1fr)) auto;">
    <div class="form-group" style="margin-bottom:0;">
      <label for="promised_from">Hạn giao từ ngày</label>
      <input id="promised_from" name="promised_from" type="date" value="<?= e($promisedFrom) ?>">
    </div>
    <div class="form-group" style="margin-bottom:0;">
      <label for="promised_to">Hạn giao đến ngày</label>
      <input id="promised_to" name="promised_to" type="date" value="<?= e($promisedTo) ?>">
    </div>
    <div class="form-group" style="margin-bottom:0;">
      <label for="risk_level">Lọc theo mức nguy cơ ML</label>
      <select id="risk_level" name="risk_level">
        <option value="">Tất cả mức nguy cơ</option>
        <option value="high" <?= $riskLevel === 'high' ? 'selected' : '' ?>>Nguy cơ cao</option>
        <option value="medium" <?= $riskLevel === 'medium' ? 'selected' : '' ?>>Nguy cơ trung bình</option>
        <option value="low" <?= $riskLevel === 'low' ? 'selected' : '' ?>>Nguy cơ thấp</option>
        <option value="unscored" <?= $riskLevel === 'unscored' ? 'selected' : '' ?>>Chưa chấm điểm</option>
      </select>
    </div>
    <div class="filter-actions">
      <button class="btn" type="submit">Áp dụng</button>
      <a class="btn btn-secondary" href="/reports.php">Đặt lại</a>
    </div>
  </form>
</section>

<section class="kpi-grid" aria-label="Tổng hợp theo kết quả giao hàng">
  <a class="kpi-link" href="<?= e(orders_drill_url($baseFilterQuery, ['status' => 'delivered', 'outcome' => 'on_time'])) ?>">
    <div class="kpi-card">
      <div>
        <div class="kpi-label">Đã giao đúng hạn</div>
        <div class="kpi-value" style="color:var(--success);"><?= $onTimeCount ?></div>
        <div class="kpi-note">Bấm để mở danh sách đơn</div>
      </div>
      <span class="kpi-icon indigo" aria-hidden="true">
        <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <polyline points="20 6 9 17 4 12"/>
        </svg>
      </span>
    </div>
  </a>

  <a class="kpi-link" href="<?= e(orders_drill_url($baseFilterQuery, ['status' => 'delivered', 'outcome' => 'late'])) ?>">
    <div class="kpi-card">
      <div>
        <div class="kpi-label">Đã giao trễ</div>
        <div class="kpi-value" style="color:var(--danger);"><?= $lateCount ?></div>
        <div class="kpi-note">Tỷ lệ trễ đã giao: <?= number_format($lateRatePct, 1) ?>%</div>
      </div>
      <span class="kpi-icon red" aria-hidden="true">
        <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <circle cx="12" cy="12" r="10"/>
          <line x1="12" y1="8" x2="12" y2="12"/>
          <line x1="12" y1="16" x2="12.01" y2="16"/>
        </svg>
      </span>
    </div>
  </a>

  <a class="kpi-link" href="<?= e(orders_drill_url($baseFilterQuery, ['status' => 'shipping', 'outcome' => 'overdue'])) ?>">
    <div class="kpi-card">
      <div>
        <div class="kpi-label">Đang giao - Quá hạn</div>
        <div class="kpi-value" style="color:#991b1b;"><?= $overdueCount ?></div>
        <div class="kpi-note">Vượt hạn giao nhưng chưa xong</div>
      </div>
      <span class="kpi-icon amber" aria-hidden="true">
        <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <circle cx="12" cy="12" r="10"/>
          <polyline points="12 6 12 12 16 14"/>
        </svg>
      </span>
    </div>
  </a>

  <a class="kpi-link" href="<?= e(orders_drill_url($baseFilterQuery, ['status' => 'canceled'])) ?>">
    <div class="kpi-card">
      <div>
        <div class="kpi-label">Đơn đã hủy</div>
        <div class="kpi-value"><?= $canceledCount ?></div>
        <div class="kpi-note">Tổng đơn trong bộ lọc: <?= $totalOrders ?></div>
      </div>
      <span class="kpi-icon slate" aria-hidden="true">
        <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <line x1="18" y1="6" x2="6" y2="18"/>
          <line x1="6" y1="6" x2="18" y2="18"/>
        </svg>
      </span>
    </div>
  </a>
</section>

<section class="card">
  <div class="card-header">
    <h2 class="card-title">Đối chiếu mức nguy cơ ML với kết quả giao thực tế</h2>
    <span class="text-muted">Bấm vào từng con số để xem đơn chi tiết</span>
  </div>

  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Mức nguy cơ (ML)</th>
          <th>Tổng đơn</th>
          <th>Đang giao</th>
          <th>Đang quá hạn</th>
          <th>Đã giao đúng hạn</th>
          <th>Đã giao trễ</th>
          <th>Đã hủy</th>
          <th>Tỷ lệ trễ thực tế</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($orderedBuckets as $key => $label): ?>
          <?php
            $row = $bucketMap[$key] ?? [
                'total_orders' => 0,
                'shipping_count' => 0,
                'overdue_count' => 0,
                'on_time_count' => 0,
                'late_count' => 0,
                'canceled_count' => 0,
            ];
            $bTotal = (int) $row['total_orders'];
            $bShipping = (int) $row['shipping_count'];
            $bOverdue = (int) $row['overdue_count'];
            $bOnTime = (int) $row['on_time_count'];
            $bLate = (int) $row['late_count'];
            $bCanceled = (int) $row['canceled_count'];
            $bDelivered = $bOnTime + $bLate;
            $bLateRate = $bDelivered > 0 ? number_format(($bLate / $bDelivered) * 100, 1) . '%' : '—';
            $badgeClass = $key === 'unscored' ? 'badge-failed' : 'badge-' . $key;
          ?>
          <tr class="num">
            <td><span class="badge <?= e($badgeClass) ?>"><?= e($label) ?></span></td>
            <td>
              <a href="<?= e(orders_drill_url($baseFilterQuery, ['risk_level' => $key])) ?>"><strong><?= $bTotal ?></strong></a>
            </td>
            <td>
              <a href="<?= e(orders_drill_url($baseFilterQuery, ['risk_level' => $key, 'status' => 'shipping'])) ?>"><?= $bShipping ?></a>
            </td>
            <td>
              <a href="<?= e(orders_drill_url($baseFilterQuery, ['risk_level' => $key, 'status' => 'shipping', 'outcome' => 'overdue'])) ?>" style="color:var(--danger);font-weight:600;"><?= $bOverdue ?></a>
            </td>
            <td>
              <a href="<?= e(orders_drill_url($baseFilterQuery, ['risk_level' => $key, 'status' => 'delivered', 'outcome' => 'on_time'])) ?>" style="color:var(--success);font-weight:600;"><?= $bOnTime ?></a>
            </td>
            <td>
              <a href="<?= e(orders_drill_url($baseFilterQuery, ['risk_level' => $key, 'status' => 'delivered', 'outcome' => 'late'])) ?>" style="color:var(--danger);font-weight:600;"><?= $bLate ?></a>
            </td>
            <td>
              <a href="<?= e(orders_drill_url($baseFilterQuery, ['risk_level' => $key, 'status' => 'canceled'])) ?>"><?= $bCanceled ?></a>
            </td>
            <td><strong><?= e($bLateRate) ?></strong></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>
<?php
render_footer();