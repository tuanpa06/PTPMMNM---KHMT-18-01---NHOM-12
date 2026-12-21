<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/auth.php';
require_once dirname(__DIR__) . '/src/order_service.php';
require_once dirname(__DIR__) . '/views/layout.php';

$user = require_login();
$mlStatus = ml_health();

$q = trim((string) ($_GET['q'] ?? ''));
$status = trim((string) ($_GET['status'] ?? ''));
$outcome = trim((string) ($_GET['outcome'] ?? ''));
$riskLevel = trim((string) ($_GET['risk_level'] ?? ''));
$promisedFrom = trim((string) ($_GET['promised_from'] ?? ''));
$promisedTo = trim((string) ($_GET['promised_to'] ?? ''));
$assignedTo = isset($_GET['assigned_to']) && ctype_digit((string) $_GET['assigned_to']) ? (int) $_GET['assigned_to'] : 0;

$where = ['1=1'];
$params = [];

if ($q !== '') {
    $where[] = 'o.order_code LIKE :q';
    $params[':q'] = '%' . $q . '%';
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

$sql = 'SELECT o.*, u.full_name AS assignee_name
        FROM orders o
        LEFT JOIN users u ON u.id = o.assigned_to
        WHERE ' . implode(' AND ', $where) . '
        ORDER BY o.updated_at DESC, o.id DESC';

$stmt = db()->prepare($sql);
$stmt->execute($params);
$orders = $stmt->fetchAll();

// Xuất CSV theo đúng bộ lọc đang mở (tương thích PHP 8.5)
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="danh_sach_don_hang_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'wb');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, [
        'Ma don',
        'Ngay dat',
        'Han giao',
        'So ngay hen',
        'So mat hang',
        'Tong gia',
        'Phi van chuyen',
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
            $ord['purchased_at'],
            $ord['promised_date'],
            $ord['promised_days'],
            $ord['item_count'],
            $ord['total_price'],
            $ord['total_freight'],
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

$allUsers = db()->query('SELECT id, full_name FROM users WHERE is_active = 1 ORDER BY full_name ASC')->fetchAll();
$currentUrl = (string) ($_SERVER['REQUEST_URI'] ?? '/orders.php');
$exportQuery = $_GET;
$exportQuery['export'] = 'csv';
$exportUrl = '/orders.php?' . http_build_query($exportQuery);

render_header('Tất cả đơn hàng', 'orders', $mlStatus);
?>
<div class="page-header">
  <div>
    <h1 class="page-title">Tất cả đơn hàng</h1>
    <p class="page-subtitle">
      Tra cứu toàn bộ đơn đang giao, đã giao đúng hạn, đã giao trễ và đã hủy; hỗ trợ xuất CSV theo đúng bộ lọc.
    </p>
  </div>
  <a class="btn btn-secondary" href="<?= e($exportUrl) ?>">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
      <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
      <polyline points="7 10 12 15 17 10"/>
      <line x1="12" y1="15" x2="12" y2="3"/>
    </svg>
    <span>Xuất CSV (<?= count($orders) ?> đơn)</span>
  </a>
</div>

<section class="card">
  <form method="get" action="/orders.php" class="filter-bar" style="grid-template-columns:repeat(4, minmax(0, 1fr));">
    <div class="form-group" style="margin-bottom:0;">
      <label for="q">Mã đơn hàng</label>
      <input id="q" name="q" type="text" placeholder="Tìm theo mã đơn..." value="<?= e($q) ?>">
    </div>
    <div class="form-group" style="margin-bottom:0;">
      <label for="status">Trạng thái giao</label>
      <select id="status" name="status">
        <option value="">Tất cả trạng thái</option>
        <option value="shipping" <?= $status === 'shipping' ? 'selected' : '' ?>>Đang giao</option>
        <option value="delivered" <?= $status === 'delivered' ? 'selected' : '' ?>>Đã giao</option>
        <option value="canceled" <?= $status === 'canceled' ? 'selected' : '' ?>>Đã hủy</option>
      </select>
    </div>
    <div class="form-group" style="margin-bottom:0;">
      <label for="outcome">Kết quả thực tế</label>
      <select id="outcome" name="outcome">
        <option value="">Tất cả kết quả</option>
        <option value="on_time" <?= $outcome === 'on_time' ? 'selected' : '' ?>>Đã giao - Đúng hạn</option>
        <option value="late" <?= $outcome === 'late' ? 'selected' : '' ?>>Đã giao - Giao trễ</option>
        <option value="overdue" <?= $outcome === 'overdue' ? 'selected' : '' ?>>Đang giao - Quá hạn</option>
        <option value="in_time_shipping" <?= $outcome === 'in_time_shipping' ? 'selected' : '' ?>>Đang giao - Trong hạn</option>
      </select>
    </div>
    <div class="form-group" style="margin-bottom:0;">
      <label for="risk_level">Mức nguy cơ ML</label>
      <select id="risk_level" name="risk_level">
        <option value="">Tất cả mức</option>
        <option value="high" <?= $riskLevel === 'high' ? 'selected' : '' ?>>Nguy cơ cao</option>
        <option value="medium" <?= $riskLevel === 'medium' ? 'selected' : '' ?>>Nguy cơ trung bình</option>
        <option value="low" <?= $riskLevel === 'low' ? 'selected' : '' ?>>Nguy cơ thấp</option>
        <option value="unscored" <?= $riskLevel === 'unscored' ? 'selected' : '' ?>>Chưa chấm điểm</option>
      </select>
    </div>
    <div class="form-group" style="margin-bottom:0;">
      <label for="promised_from">Hạn giao từ</label>
      <input id="promised_from" name="promised_from" type="date" value="<?= e($promisedFrom) ?>">
    </div>
    <div class="form-group" style="margin-bottom:0;">
      <label for="promised_to">Hạn giao đến</label>
      <input id="promised_to" name="promised_to" type="date" value="<?= e($promisedTo) ?>">
    </div>
    <div class="form-group" style="margin-bottom:0;">
      <label for="assigned_to">Người phụ trách</label>
      <select id="assigned_to" name="assigned_to">
        <option value="">Tất cả nhân sự</option>
        <?php foreach ($allUsers as $u): ?>
          <option value="<?= (int) $u['id'] ?>" <?= $assignedTo === (int) $u['id'] ? 'selected' : '' ?>>
            <?= e($u['full_name']) ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="filter-actions" style="align-self:end;">
      <button class="btn" type="submit">Lọc dữ liệu</button>
      <a class="btn btn-secondary" href="/orders.php">Đặt lại</a>
    </div>
  </form>
</section>

<section class="card">
  <div class="card-header">
    <h2 class="card-title">Danh sách đơn (<span class="num"><?= count($orders) ?></span>)</h2>
  </div>

  <?php if (empty($orders)): ?>
    <div class="empty-state">
      <strong>Không tìm thấy đơn hàng nào</strong>
      Thử điều chỉnh bộ lọc hoặc nhập thêm tệp CSV.
    </div>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Mã đơn</th>
            <th>Ngày đặt / Hạn giao</th>
            <th>Nguy cơ ML</th>
            <th>Trạng thái giao</th>
            <th>Kết quả thực tế</th>
            <th>Người phụ trách</th>
            <th style="text-align:right;">Thao tác</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($orders as $ord): ?>
            <?php $overdue = compute_overdue_info($ord); ?>
            <tr>
              <td>
                <strong><?= e($ord['order_code']) ?></strong>
                <div class="text-muted num"><?= (int) $ord['item_count'] ?> mặt hàng · <?= number_format((float) $ord['total_price'], 2) ?></div>
              </td>
              <td class="num">
                <div class="text-muted">Đặt: <?= e($ord['purchased_at']) ?></div>
                <div>Hạn: <strong><?= e($ord['promised_date']) ?></strong></div>
                <?php if ($ord['delivered_at']): ?>
                  <div class="text-muted">Giao: <?= e($ord['delivered_at']) ?></div>
                <?php endif; ?>
              </td>
              <td>
                <?php if ($ord['scoring_status'] === 'scored' && $ord['risk_score'] !== null): ?>
                  <span class="badge badge-<?= e($ord['risk_level'] ?? 'low') ?> num">
                    <?= e(risk_level_label($ord['risk_level'])) ?> · <?= number_format(((float) $ord['risk_score']) * 100, 1) ?>%
                  </span>
                <?php else: ?>
                  <span class="badge badge-failed">Chưa chấm điểm</span>
                <?php endif; ?>
              </td>
              <td>
                <span class="badge badge-info"><?= e(delivery_status_label((string) $ord['delivery_status'])) ?></span>
              </td>
              <td>
                <?php if ($ord['delivery_status'] === 'delivered'): ?>
                  <?php if ((int) $ord['is_late'] === 1): ?>
                    <span class="badge badge-danger">Giao trễ</span>
                  <?php else: ?>
                    <span class="badge badge-success">Đúng hạn</span>
                  <?php endif; ?>
                <?php elseif ($ord['delivery_status'] === 'canceled'): ?>
                  <span class="badge badge-neutral">Đã hủy</span>
                <?php elseif ($overdue['is_overdue']): ?>
                  <span class="badge badge-overdue"><?= e($overdue['label']) ?></span>
                <?php else: ?>
                  <span class="badge badge-neutral"><?= e($overdue['label']) ?></span>
                <?php endif; ?>
              </td>
              <td>
                <?= $ord['assignee_name'] ? e($ord['assignee_name']) : '<span class="text-muted">Chưa phân công</span>' ?>
              </td>
              <td style="text-align:right;white-space:nowrap;">
                <a class="btn btn-secondary btn-sm" href="/order_detail.php?id=<?= (int) $ord['id'] ?>&return_to=<?= urlencode($currentUrl) ?>">
                  Chi tiết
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