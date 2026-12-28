<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/auth.php';
require_once dirname(__DIR__) . '/src/order_service.php';
require_once dirname(__DIR__) . '/src/settings_service.php';
require_once dirname(__DIR__) . '/views/layout.php';

$user = require_login();
if (($user['role'] ?? '') === 'customer') {
    header('Location: /customer_orders.php');
    exit;
}

$mlStatus = ml_health();
$thresholds = get_ml_thresholds();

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

$sumStmt = db()->prepare(
    "SELECT
        COUNT(*) AS total_orders,
        COALESCE(SUM(total_price), 0) AS total_price_sum,
        COALESCE(SUM(total_freight), 0) AS total_freight_sum,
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
$totalPriceSum = (float) ($summary['total_price_sum'] ?? 0);
$totalFreightSum = (float) ($summary['total_freight_sum'] ?? 0);
$onTimeCount = (int) ($summary['on_time_count'] ?? 0);
$lateCount = (int) ($summary['late_count'] ?? 0);
$overdueCount = (int) ($summary['overdue_count'] ?? 0);
$canceledCount = (int) ($summary['canceled_count'] ?? 0);
$deliveredTotal = $onTimeCount + $lateCount;
$lateRatePct = $deliveredTotal > 0 ? round(($lateCount / $deliveredTotal) * 100, 1) : 0.0;

// Tuân thủ STRICT / ONLY_FULL_GROUP_BY của MySQL 8.4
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
    'high'     => 'Nguy cơ cao',
    'medium'   => 'Nguy cơ trung bình',
    'low'      => 'Nguy cơ thấp',
    'unscored' => 'Chưa chấm điểm',
];

function orders_drill_url(array $base, array $extra): string
{
    return '/orders.php?' . http_build_query(array_merge($base, $extra));
}

$exportUrl = orders_drill_url($baseFilterQuery, ['export' => 'csv']);

render_header('Báo cáo đối chiếu', 'reports', $mlStatus);
?>
<style>
  .rep-head { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 18px; }
  .rep-head h1 { margin: 0 0 2px; font-size: 21px; font-weight: 700; color: #111827; }
  .rep-head p { margin: 0; font-size: 13.5px; color: #6b7280; }
  .rep-btn { display: inline-flex; align-items: center; gap: 6px; padding: 8px 13px; border-radius: 6px; font-size: 13px; font-weight: 600; cursor: pointer; text-decoration: none; border: 1px solid #d1d5db; background: #fff; color: #1f2937; font-family: inherit; transition: background 0.15s ease; white-space: nowrap; }
  .rep-btn:hover { background: #f9fafb; }
  .rep-btn-primary { background: #1d4ed8; border-color: #1d4ed8; color: #fff; }
  .rep-btn-primary:hover { background: #1e40af; }

  .rep-panel { background: #fff; border: 1px solid #e5e7eb; border-radius: 8px; padding: 16px 18px; margin-bottom: 16px; min-width: 0; }
  .rep-filter-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)) auto; gap: 10px; align-items: end; }
  @media (max-width: 900px) { .rep-filter-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
  @media (max-width: 560px) { .rep-filter-grid { grid-template-columns: minmax(0, 1fr); } }
  .rep-field label { display: block; font-size: 12px; font-weight: 600; color: #4b5563; margin-bottom: 4px; }
  .rep-input, .rep-select { width: 100%; padding: 8px 10px; border: 1px solid #d1d5db; border-radius: 6px; font-size: 13px; background: #fff; color: #111827; box-sizing: border-box; }

  .rep-kpi-row { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; margin-bottom: 14px; }
  @media (max-width: 1024px) { .rep-kpi-row { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
  @media (max-width: 520px) { .rep-kpi-row { grid-template-columns: minmax(0, 1fr); } }
  .rep-kpi-link { text-decoration: none; color: inherit; display: block; }
  .rep-kpi-card { background: #fff; border: 1px solid #e5e7eb; border-radius: 8px; padding: 14px 16px; transition: border-color 0.15s ease, background 0.15s ease; height: 100%; }
  .rep-kpi-link:hover .rep-kpi-card { border-color: #1d4ed8; background: #f8fafc; }
  .rep-kpi-top { display: flex; justify-content: space-between; align-items: center; font-size: 12.5px; color: #6b7280; font-weight: 500; }
  .rep-kpi-top .material-symbols-outlined { font-size: 19px; color: #9ca3af; }
  .rep-kpi-num { font-size: 25px; font-weight: 700; color: #111827; margin: 6px 0 2px; font-variant-numeric: tabular-nums; }
  .rep-kpi-sub { font-size: 12px; color: #6b7280; }

  .rep-vnd-row { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; margin-bottom: 16px; }
  @media (max-width: 720px) { .rep-vnd-row { grid-template-columns: minmax(0, 1fr); } }
  .rep-vnd-card { background: #fff; border: 1px solid #e5e7eb; border-radius: 8px; padding: 14px 18px; display: flex; justify-content: space-between; align-items: center; gap: 12px; }
  .rep-vnd-label { font-size: 12.5px; color: #6b7280; font-weight: 500; }
  .rep-vnd-val { font-size: 20px; font-weight: 700; color: #111827; font-variant-numeric: tabular-nums; margin-top: 2px; }
  .rep-vnd-icon { width: 38px; height: 38px; border-radius: 8px; background: #eff6ff; color: #1d4ed8; display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0; }

  .rep-tbl-head { padding: 14px 18px; border-bottom: 1px solid #f3f4f6; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; }
  .rep-tbl-wrap { overflow-x: auto; width: 100%; }
  .rep-tbl { width: 100%; min-width: 0 !important; border-collapse: collapse; font-size: 13px; }
  .rep-tbl th { text-align: left; padding: 9px 10px; background: #f9fafb; border-bottom: 1px solid #e5e7eb; color: #6b7280; font-size: 11.5px; text-transform: uppercase; font-weight: 600; white-space: nowrap; }
  .rep-tbl td { padding: 11px 10px; border-bottom: 1px solid #f3f4f6; vertical-align: middle; font-variant-numeric: tabular-nums; }
  .rep-tbl tr:last-child td { border-bottom: none; }
  .rep-tbl td a { text-decoration: none; }
  .rep-tbl td a:hover { text-decoration: underline; }

  .rep-tag { display: inline-block; padding: 2px 8px; border-radius: 4px; font-size: 12px; font-weight: 600; white-space: nowrap; }
  .rep-tag-high { background: #fef2f2; color: #b91c1c; }
  .rep-tag-medium { background: #fffbeb; color: #b45309; }
  .rep-tag-low { background: #f0fdf4; color: #15803d; }
  .rep-tag-unscored { background: #f3f4f6; color: #374151; }
</style>

<div class="rep-head">
  <div>
    <h1>Báo cáo đối chiếu dự báo &amp; thực tế</h1>
    <p>Bấm trực tiếp vào từng thẻ số đếm hoặc con số trong bảng để mở đúng danh sách vận đơn cấu thành.</p>
  </div>
  <a class="rep-btn" href="<?= e($exportUrl) ?>">
    <span class="material-symbols-outlined">download</span>
    <span>Xuất CSV báo cáo (<?= $totalOrders ?> đơn)</span>
  </a>
</div>

<section class="rep-panel">
  <form method="get" action="/reports.php" class="rep-filter-grid">
    <div class="rep-field">
      <label for="promised_from">Hạn giao từ ngày</label>
      <input id="promised_from" name="promised_from" type="date" class="rep-input" value="<?= e($promisedFrom) ?>">
    </div>
    <div class="rep-field">
      <label for="promised_to">Hạn giao đến ngày</label>
      <input id="promised_to" name="promised_to" type="date" class="rep-input" value="<?= e($promisedTo) ?>">
    </div>
    <div class="rep-field">
      <label for="risk_level">Lọc theo mức nguy cơ ML</label>
      <select id="risk_level" name="risk_level" class="rep-select">
        <option value="">Tất cả mức nguy cơ</option>
        <option value="high" <?= $riskLevel === 'high' ? 'selected' : '' ?>>Nguy cơ cao</option>
        <option value="medium" <?= $riskLevel === 'medium' ? 'selected' : '' ?>>Nguy cơ trung bình</option>
        <option value="low" <?= $riskLevel === 'low' ? 'selected' : '' ?>>Nguy cơ thấp</option>
        <option value="unscored" <?= $riskLevel === 'unscored' ? 'selected' : '' ?>>Chưa chấm điểm</option>
      </select>
    </div>
    <div style="display:flex; gap:6px; align-items:center;">
      <button class="rep-btn rep-btn-primary" type="submit">Áp dụng</button>
      <a class="rep-btn" href="/reports.php">Đặt lại</a>
    </div>
  </form>
</section>

<section class="rep-kpi-row" aria-label="Tổng hợp theo kết quả giao hàng">
  <a class="rep-kpi-link" href="<?= e(orders_drill_url($baseFilterQuery, ['status' => 'delivered', 'outcome' => 'on_time'])) ?>">
    <div class="rep-kpi-card">
      <div class="rep-kpi-top">
        <span>Đã giao đúng hạn</span>
        <span class="material-symbols-outlined">check_circle</span>
      </div>
      <div class="rep-kpi-num" style="color:#15803d;"><?= $onTimeCount ?></div>
      <div class="rep-kpi-sub">Bấm để mở danh sách đơn</div>
    </div>
  </a>

  <a class="rep-kpi-link" href="<?= e(orders_drill_url($baseFilterQuery, ['status' => 'delivered', 'outcome' => 'late'])) ?>">
    <div class="rep-kpi-card">
      <div class="rep-kpi-top">
        <span>Đã giao trễ</span>
        <span class="material-symbols-outlined">error</span>
      </div>
      <div class="rep-kpi-num" style="color:#b91c1c;"><?= $lateCount ?></div>
      <div class="rep-kpi-sub">Tỷ lệ trễ đã giao: <?= number_format($lateRatePct, 1) ?>%</div>
    </div>
  </a>

  <a class="rep-kpi-link" href="<?= e(orders_drill_url($baseFilterQuery, ['status' => 'shipping', 'outcome' => 'overdue'])) ?>">
    <div class="rep-kpi-card">
      <div class="rep-kpi-top">
        <span>Đang giao - Quá hạn</span>
        <span class="material-symbols-outlined">schedule</span>
      </div>
      <div class="rep-kpi-num" style="color:#b45309;"><?= $overdueCount ?></div>
      <div class="rep-kpi-sub">Vượt hạn giao nhưng chưa xong</div>
    </div>
  </a>

  <a class="rep-kpi-link" href="<?= e(orders_drill_url($baseFilterQuery, ['status' => 'canceled'])) ?>">
    <div class="rep-kpi-card">
      <div class="rep-kpi-top">
        <span>Đơn đã hủy</span>
        <span class="material-symbols-outlined">cancel</span>
      </div>
      <div class="rep-kpi-num"><?= $canceledCount ?></div>
      <div class="rep-kpi-sub">Tổng đơn trong bộ lọc: <?= $totalOrders ?></div>
    </div>
  </a>
</section>

<section class="rep-vnd-row" aria-label="Tổng hợp tài chính theo VNĐ">
  <div class="rep-vnd-card">
    <div>
      <div class="rep-vnd-label">Tổng giá trị hàng hóa (VNĐ)</div>
      <div class="rep-vnd-val"><?= number_format($totalPriceSum, 0, ',', '.') ?> ₫</div>
    </div>
    <span class="rep-vnd-icon" aria-hidden="true">
      <span class="material-symbols-outlined">payments</span>
    </span>
  </div>
  <div class="rep-vnd-card">
    <div>
      <div class="rep-vnd-label">Tổng cước vận chuyển (VNĐ)</div>
      <div class="rep-vnd-val" style="color:#1d4ed8;"><?= number_format($totalFreightSum, 0, ',', '.') ?> ₫</div>
    </div>
    <span class="rep-vnd-icon" aria-hidden="true">
      <span class="material-symbols-outlined">local_shipping</span>
    </span>
  </div>
</section>

<section class="rep-panel" style="padding:0; overflow:hidden;">
  <div class="rep-tbl-head">
    <strong style="font-size:14.5px; color:#111827;">Đối chiếu mức nguy cơ ML với kết quả giao thực tế</strong>
    <span style="font-size:12px; color:#6b7280;">
      Ngưỡng đang áp dụng: Cao ≥ <?= number_format($thresholds['high'] * 100, 2) ?>% · TB ≥ <?= number_format($thresholds['medium'] * 100, 2) ?>%
      <?php if ($user['role'] === 'leader'): ?>
        · <a href="/ml_settings.php" style="color:#1d4ed8; font-weight:500;">Chỉnh ngưỡng</a>
      <?php endif; ?>
    </span>
  </div>

  <div class="rep-tbl-wrap">
    <table class="rep-tbl">
      <thead>
        <tr>
          <th>Mức nguy cơ (ML)</th>
          <th style="text-align:right;">Tổng đơn</th>
          <th style="text-align:right;">Đang giao</th>
          <th style="text-align:right;">Đang quá hạn</th>
          <th style="text-align:right;">Đúng hạn</th>
          <th style="text-align:right;">Giao trễ</th>
          <th style="text-align:right;">Đã hủy</th>
          <th style="text-align:right;">Tỷ lệ trễ thực tế</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($orderedBuckets as $key => $label):
          $row = $bucketMap[$key] ?? [
              'total_orders'   => 0,
              'shipping_count' => 0,
              'overdue_count'  => 0,
              'on_time_count'  => 0,
              'late_count'     => 0,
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
        ?>
          <tr>
            <td><span class="rep-tag rep-tag-<?= e($key) ?>"><?= e($label) ?></span></td>
            <td style="text-align:right;">
              <a href="<?= e(orders_drill_url($baseFilterQuery, ['risk_level' => $key])) ?>" style="color:#111827; font-weight:700;"><?= $bTotal ?></a>
            </td>
            <td style="text-align:right;">
              <a href="<?= e(orders_drill_url($baseFilterQuery, ['risk_level' => $key, 'status' => 'shipping'])) ?>" style="color:#1d4ed8;"><?= $bShipping ?></a>
            </td>
            <td style="text-align:right;">
              <a href="<?= e(orders_drill_url($baseFilterQuery, ['risk_level' => $key, 'status' => 'shipping', 'outcome' => 'overdue'])) ?>" style="color:#b45309; font-weight:600;"><?= $bOverdue ?></a>
            </td>
            <td style="text-align:right;">
              <a href="<?= e(orders_drill_url($baseFilterQuery, ['risk_level' => $key, 'status' => 'delivered', 'outcome' => 'on_time'])) ?>" style="color:#15803d; font-weight:600;"><?= $bOnTime ?></a>
            </td>
            <td style="text-align:right;">
              <a href="<?= e(orders_drill_url($baseFilterQuery, ['risk_level' => $key, 'status' => 'delivered', 'outcome' => 'late'])) ?>" style="color:#b91c1c; font-weight:600;"><?= $bLate ?></a>
            </td>
            <td style="text-align:right;">
              <a href="<?= e(orders_drill_url($baseFilterQuery, ['risk_level' => $key, 'status' => 'canceled'])) ?>" style="color:#4b5563;"><?= $bCanceled ?></a>
            </td>
            <td style="text-align:right;"><strong><?= e($bLateRate) ?></strong></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>
<?php
render_footer();
