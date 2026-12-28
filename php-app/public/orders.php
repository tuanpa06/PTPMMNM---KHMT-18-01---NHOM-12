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

$q = trim((string) ($_GET['q'] ?? ''));
$status = trim((string) ($_GET['status'] ?? ''));
$outcome = trim((string) ($_GET['outcome'] ?? ''));
$riskLevel = trim((string) ($_GET['risk_level'] ?? ''));
$promisedFrom = trim((string) ($_GET['promised_from'] ?? ''));
$promisedTo = trim((string) ($_GET['promised_to'] ?? ''));
$assignedTo = isset($_GET['assigned_to']) && ctype_digit((string) $_GET['assigned_to']) ? (int) $_GET['assigned_to'] : 0;
$batchId = isset($_GET['batch_id']) && ctype_digit((string) $_GET['batch_id']) ? (int) $_GET['batch_id'] : 0;

$where = ['1=1'];
$params = [];

if ($q !== '') {
    $where[] = '(o.order_code LIKE :q_code OR o.receiver_name LIKE :q_recv)';
    $params[':q_code'] = '%' . $q . '%';
    $params[':q_recv'] = '%' . $q . '%';
}

if (in_array($status, ['shipping', 'delivered', 'canceled'], true)) {
    $where[] = 'o.delivery_status = :status';
    $params[':status'] = $status;
}

if ($outcome === 'on_time') {
    $where[] = 'o.delivery_status = "delivered" AND o.is_late = 0';
} elseif ($outcome === 'late') {
    $where[] = 'o.delivery_status = "delivered" AND o.is_late = 1';
} elseif ($outcome === 'overdue') {
    $where[] = 'o.delivery_status = "shipping" AND o.promised_date < CURDATE()';
} elseif ($outcome === 'in_time_shipping') {
    $where[] = 'o.delivery_status = "shipping" AND o.promised_date >= CURDATE()';
}

if (in_array($riskLevel, ['high', 'medium', 'low'], true)) {
    $where[] = 'o.scoring_status = "scored" AND o.risk_level = :risk_level';
    $params[':risk_level'] = $riskLevel;
} elseif ($riskLevel === 'unscored') {
    $where[] = 'o.scoring_status IN ("failed", "pending")';
}

if ($promisedFrom !== '' && parse_date_strict($promisedFrom) !== null) {
    $where[] = 'o.promised_date >= :promised_from';
    $params[':promised_from'] = $promisedFrom;
}

if ($promisedTo !== '' && parse_date_strict($promisedTo) !== null) {
    $where[] = 'o.promised_date <= :promised_to';
    $params[':promised_to'] = $promisedTo;
}

if ($assignedTo > 0) {
    $where[] = 'o.assigned_to = :assigned_to';
    $params[':assigned_to'] = $assignedTo;
}

if ($batchId > 0) {
    $where[] = 'o.import_batch_id = :batch_id';
    $params[':batch_id'] = $batchId;
}

$sql = 'SELECT o.*, u.full_name AS assignee_name
        FROM orders o
        LEFT JOIN users u ON u.id = o.assigned_to
        WHERE ' . implode(' AND ', $where) . '
        ORDER BY o.updated_at DESC, o.id DESC';

$stmt = db()->prepare($sql);
$stmt->execute($params);
$orders = $stmt->fetchAll();

// Xuất CSV theo đúng bộ lọc đang mở (tương thích PHP 8+)
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="danh_sach_don_hang_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'wb');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, [
        'Ma don',
        'Nguoi nhan',
        'Ngay dat',
        'Han giao',
        'So ngay hen',
        'So mat hang',
        'Tong gia (VND)',
        'Phi van chuyen (VND)',
        'Diem nguy co ML',
        'Muc nguy co ML',
        'Trang thai giao',
        'Ngay giao thuc te',
        'Ket qua thuc te',
        'Nguoi phu trach',
    ], ',', '"', '\\');

    foreach ($orders as $ord) {
        $overdueInfo = compute_overdue_info($ord);
        $actualOutcome = match (true) {
            $ord['delivery_status'] === 'delivered' && (int) $ord['is_late'] === 1 => 'Giao trễ',
            $ord['delivery_status'] === 'delivered' && (int) $ord['is_late'] === 0 => 'Đúng hạn',
            $ord['delivery_status'] === 'canceled' => 'Đã hủy',
            $overdueInfo['is_overdue'] => $overdueInfo['label'],
            default => 'Đang giao trong hạn',
        };

        fputcsv($out, [
            $ord['order_code'],
            $ord['receiver_name'] ?? '',
            $ord['purchased_at'],
            $ord['promised_date'],
            $ord['promised_days'],
            $ord['item_count'],
            number_format((float) $ord['total_price'], 0, '.', ''),
            number_format((float) $ord['total_freight'], 0, '.', ''),
            $ord['risk_score'] !== null ? number_format(((float) $ord['risk_score']) * 100, 2) . '%' : 'Chưa chấm',
            risk_level_label($ord['risk_level']),
            delivery_status_label((string) $ord['delivery_status']),
            $ord['delivered_at'] ?? '',
            $actualOutcome,
            $ord['assignee_name'] ?? 'Chưa phân công',
        ], ',', '"', '\\');
    }

    fclose($out);
    exit;
}

$staffUsers = db()->query(
    "SELECT id, full_name FROM users WHERE role IN ('leader', 'staff') AND is_active = 1 ORDER BY FIELD(role, 'leader', 'staff'), full_name ASC"
)->fetchAll();

$currentUrl = (string) ($_SERVER['REQUEST_URI'] ?? '/orders.php');
$exportQuery = $_GET;
$exportQuery['export'] = 'csv';
$exportUrl = '/orders.php?' . http_build_query($exportQuery);

render_header('Danh sách vận đơn', 'orders', $mlStatus);
?>
<style>
  .ord-head { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 18px; }
  .ord-head h1 { margin: 0 0 2px; font-size: 21px; font-weight: 700; color: #111827; }
  .ord-head p { margin: 0; font-size: 13.5px; color: #6b7280; }
  .ord-btn { display: inline-flex; align-items: center; gap: 6px; padding: 8px 13px; border-radius: 6px; font-size: 13px; font-weight: 600; cursor: pointer; text-decoration: none; border: 1px solid #d1d5db; background: #fff; color: #1f2937; font-family: inherit; transition: background 0.15s ease; white-space: nowrap; }
  .ord-btn:hover { background: #f9fafb; }
  .ord-btn-primary { background: #1d4ed8; border-color: #1d4ed8; color: #fff; }
  .ord-btn-primary:hover { background: #1e40af; }
  .ord-btn-sm { padding: 5px 10px; font-size: 12.5px; }

  .ord-panel { background: #fff; border: 1px solid #e5e7eb; border-radius: 8px; padding: 16px 18px; margin-bottom: 16px; min-width: 0; }
  .ord-filter-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 10px; align-items: end; }
  @media (max-width: 1024px) { .ord-filter-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
  @media (max-width: 560px) { .ord-filter-grid { grid-template-columns: minmax(0, 1fr); } }
  .ord-field label { display: block; font-size: 12px; font-weight: 600; color: #4b5563; margin-bottom: 4px; }
  .ord-input, .ord-select { width: 100%; padding: 8px 10px; border: 1px solid #d1d5db; border-radius: 6px; font-size: 13px; background: #fff; color: #111827; box-sizing: border-box; }

  .ord-tbl-head { padding: 14px 18px; border-bottom: 1px solid #f3f4f6; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; }
  .ord-tbl-wrap { overflow-x: auto; width: 100%; }
  .ord-tbl { width: 100%; min-width: 0 !important; border-collapse: collapse; font-size: 13px; }
  .ord-tbl th { text-align: left; padding: 9px 10px; background: #f9fafb; border-bottom: 1px solid #e5e7eb; color: #6b7280; font-size: 11.5px; text-transform: uppercase; font-weight: 600; white-space: nowrap; }
  .ord-tbl td { padding: 11px 10px; border-bottom: 1px solid #f3f4f6; vertical-align: middle; color: #1f2937; }
  .ord-tbl tr:last-child td { border-bottom: none; }
  .ord-num { font-variant-numeric: tabular-nums; }

  .ord-tag { display: inline-block; padding: 2px 8px; border-radius: 4px; font-size: 12px; font-weight: 600; white-space: nowrap; }
  .ord-tag-high { background: #fef2f2; color: #b91c1c; }
  .ord-tag-medium { background: #fffbeb; color: #b45309; }
  .ord-tag-low { background: #f0fdf4; color: #15803d; }
  .ord-tag-blue { background: #eff6ff; color: #1d4ed8; }
  .ord-tag-gray { background: #f3f4f6; color: #374151; }

  .ord-empty { text-align: center; padding: 36px 16px; color: #6b7280; font-size: 13.5px; }
  .ord-empty .material-symbols-outlined { font-size: 32px; color: #9ca3af; display: block; margin: 0 auto 8px; }
  .ord-batch-note { display: inline-flex; align-items: center; gap: 6px; background: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe; padding: 3px 9px; border-radius: 4px; font-size: 12px; font-weight: 600; }
</style>

<div class="ord-head">
  <div>
    <h1>Danh sách vận đơn</h1>
    <p>Tra cứu toàn bộ đơn đang giao, đã giao đúng hạn, giao trễ và đã hủy; hỗ trợ xuất CSV theo đúng bộ lọc.</p>
  </div>
  <a class="ord-btn" href="<?= e($exportUrl) ?>">
    <span class="material-symbols-outlined">download</span>
    <span>Xuất CSV (<?= count($orders) ?> đơn)</span>
  </a>
</div>

<section class="ord-panel">
  <form method="get" action="/orders.php" class="ord-filter-grid">
    <?php if ($batchId > 0): ?>
      <input type="hidden" name="batch_id" value="<?= $batchId ?>">
    <?php endif; ?>
    <div class="ord-field">
      <label for="q">Mã đơn / Người nhận</label>
      <input id="q" name="q" type="text" class="ord-input" placeholder="Tìm theo mã đơn hoặc tên..." value="<?= e($q) ?>">
    </div>
    <div class="ord-field">
      <label for="status">Trạng thái giao</label>
      <select id="status" name="status" class="ord-select">
        <option value="">Tất cả trạng thái</option>
        <option value="shipping" <?= $status === 'shipping' ? 'selected' : '' ?>>Đang giao</option>
        <option value="delivered" <?= $status === 'delivered' ? 'selected' : '' ?>>Đã giao</option>
        <option value="canceled" <?= $status === 'canceled' ? 'selected' : '' ?>>Đã hủy</option>
      </select>
    </div>
    <div class="ord-field">
      <label for="outcome">Kết quả thực tế</label>
      <select id="outcome" name="outcome" class="ord-select">
        <option value="">Tất cả kết quả</option>
        <option value="on_time" <?= $outcome === 'on_time' ? 'selected' : '' ?>>Đã giao - Đúng hạn</option>
        <option value="late" <?= $outcome === 'late' ? 'selected' : '' ?>>Đã giao - Giao trễ</option>
        <option value="overdue" <?= $outcome === 'overdue' ? 'selected' : '' ?>>Đang giao - Quá hạn</option>
        <option value="in_time_shipping" <?= $outcome === 'in_time_shipping' ? 'selected' : '' ?>>Đang giao - Trong hạn</option>
      </select>
    </div>
    <div class="ord-field">
      <label for="risk_level">Mức nguy cơ ML</label>
      <select id="risk_level" name="risk_level" class="ord-select">
        <option value="">Tất cả mức</option>
        <option value="high" <?= $riskLevel === 'high' ? 'selected' : '' ?>>Nguy cơ cao</option>
        <option value="medium" <?= $riskLevel === 'medium' ? 'selected' : '' ?>>Nguy cơ trung bình</option>
        <option value="low" <?= $riskLevel === 'low' ? 'selected' : '' ?>>Nguy cơ thấp</option>
        <option value="unscored" <?= $riskLevel === 'unscored' ? 'selected' : '' ?>>Chưa chấm điểm</option>
      </select>
    </div>
    <div class="ord-field">
      <label for="promised_from">Hạn giao từ</label>
      <input id="promised_from" name="promised_from" type="date" class="ord-input" value="<?= e($promisedFrom) ?>">
    </div>
    <div class="ord-field">
      <label for="promised_to">Hạn giao đến</label>
      <input id="promised_to" name="promised_to" type="date" class="ord-input" value="<?= e($promisedTo) ?>">
    </div>
    <div class="ord-field">
      <label for="assigned_to">Người phụ trách</label>
      <select id="assigned_to" name="assigned_to" class="ord-select">
        <option value="">Tất cả nhân sự</option>
        <?php foreach ($staffUsers as $u): ?>
          <option value="<?= (int) $u['id'] ?>" <?= $assignedTo === (int) $u['id'] ? 'selected' : '' ?>>
            <?= e($u['full_name']) ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>
    <div style="display:flex; gap:6px; align-items:center;">
      <button class="ord-btn ord-btn-primary" type="submit">
        <span class="material-symbols-outlined" style="font-size:17px;">filter_list</span>
        <span>Lọc</span>
      </button>
      <a class="ord-btn" href="/orders.php">
        <span class="material-symbols-outlined" style="font-size:17px;">restart_alt</span>
        <span>Đặt lại</span>
      </a>
    </div>
  </form>
</section>

<section class="ord-panel" style="padding:0; overflow:hidden;">
  <div class="ord-tbl-head">
    <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
      <strong style="font-size:14.5px; color:#111827;">Kết quả (<span class="ord-num"><?= count($orders) ?></span> vận đơn)</strong>
      <?php if ($batchId > 0): ?>
        <span class="ord-batch-note">Đợt nhập CSV #<?= $batchId ?></span>
      <?php endif; ?>
    </div>
    <span style="font-size:12px; color:#6b7280;">Đơn vị tiền tệ: VNĐ · Ngưỡng Cao ≥ <?= number_format($thresholds['high'] * 100, 2) ?>%</span>
  </div>

  <?php if (empty($orders)): ?>
    <div class="ord-empty">
      <span class="material-symbols-outlined">inventory_2</span>
      <strong style="color:#374151; display:block; margin-bottom:2px;">Không tìm thấy vận đơn nào</strong>
      Thử điều chỉnh bộ lọc hoặc nhập thêm tệp CSV.
    </div>
  <?php else: ?>
    <div class="ord-tbl-wrap">
      <table class="ord-tbl">
        <thead>
          <tr>
            <th>Mã đơn / Giá trị (VNĐ)</th>
            <th>Ngày đặt / Hạn giao</th>
            <th>Nguy cơ ML</th>
            <th>Trạng thái giao</th>
            <th>Kết quả thực tế</th>
            <th>Người phụ trách</th>
            <th style="text-align:right;">Thao tác</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($orders as $ord):
            $overdue = compute_overdue_info($ord);
            $riskClass = match ($ord['risk_level']) {
                'high'   => 'ord-tag-high',
                'medium' => 'ord-tag-medium',
                default  => 'ord-tag-low',
            };
          ?>
            <tr>
              <td>
                <strong><?= e($ord['order_code']) ?></strong>
                <?php if (!empty($ord['receiver_name'])): ?>
                  <span style="color:#6b7280; font-size:12px;"> · <?= e($ord['receiver_name']) ?></span>
                <?php endif; ?>
                <div class="ord-num" style="font-size:12px; color:#6b7280; margin-top:2px;">
                  <?= (int) $ord['item_count'] ?> kiện · Hàng: <?= number_format((float) $ord['total_price'], 0, ',', '.') ?> ₫ · Cước: <?= number_format((float) $ord['total_freight'], 0, ',', '.') ?> ₫
                </div>
              </td>
              <td class="ord-num" style="font-size:12.5px;">
                <div style="color:#6b7280;">Đặt: <?= e(substr((string) $ord['purchased_at'], 0, 16)) ?></div>
                <div>Hạn: <strong><?= e($ord['promised_date']) ?></strong></div>
                <?php if (!empty($ord['delivered_at'])): ?>
                  <div style="color:#6b7280;">Giao: <?= e(substr((string) $ord['delivered_at'], 0, 16)) ?></div>
                <?php endif; ?>
              </td>
              <td>
                <?php if ($ord['scoring_status'] === 'scored' && $ord['risk_score'] !== null):
                  $rel = format_relative_risk((float) $ord['risk_score'], $thresholds['baseline']);
                ?>
                  <span class="ord-tag <?= $riskClass ?> ord-num">
                    <?= e(risk_level_label($ord['risk_level'])) ?> · <?= number_format(((float) $ord['risk_score']) * 100, 1) ?>%
                  </span>
                  <?php if ($rel !== ''): ?>
                    <div style="font-size:11.5px; color:#6b7280; margin-top:2px;"><?= e($rel) ?></div>
                  <?php endif; ?>
                <?php else: ?>
                  <span class="ord-tag ord-tag-gray">Chưa chấm điểm</span>
                <?php endif; ?>
              </td>
              <td>
                <span class="ord-tag ord-tag-blue"><?= e(delivery_status_label((string) $ord['delivery_status'])) ?></span>
              </td>
              <td>
                <?php if ($ord['delivery_status'] === 'delivered'): ?>
                  <?php if ((int) $ord['is_late'] === 1): ?>
                    <span class="ord-tag ord-tag-high">Giao trễ</span>
                  <?php else: ?>
                    <span class="ord-tag ord-tag-low">Đúng hạn</span>
                  <?php endif; ?>
                <?php elseif ($ord['delivery_status'] === 'canceled'): ?>
                  <span class="ord-tag ord-tag-gray">Đã hủy</span>
                <?php elseif ($overdue['is_overdue']): ?>
                  <span class="ord-tag ord-tag-high"><?= e($overdue['label']) ?></span>
                <?php else: ?>
                  <span class="ord-tag ord-tag-gray"><?= e($overdue['label']) ?></span>
                <?php endif; ?>
              </td>
              <td>
                <?= $ord['assignee_name'] ? e($ord['assignee_name']) : '<span style="color:#9ca3af;">Chưa phân công</span>' ?>
              </td>
              <td style="text-align:right; white-space:nowrap;">
                <a class="ord-btn ord-btn-sm" href="/order_detail.php?id=<?= (int) $ord['id'] ?>&amp;return_to=<?= urlencode($currentUrl) ?>">
                  <span>Chi tiết</span>
                </a>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>
<?php
render_footer();
