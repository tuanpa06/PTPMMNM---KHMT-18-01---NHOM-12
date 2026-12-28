<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/db.php';
require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/ml_client.php';
require_once __DIR__ . '/../src/order_service.php';
require_once __DIR__ . '/../src/settings_service.php';
require_once __DIR__ . '/../views/layout.php';

$user = require_role(['leader', 'staff']);
$mlStatus = ml_health();
$thresholds = get_ml_thresholds();
$pdo = db();
$flash = null;
$flashType = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'auto_assign') {
    if ($user['role'] !== 'leader') {
        http_response_code(403);
        exit('Chỉ quản trị viên mới có quyền phân công tự động.');
    }
    if (!verify_csrf($_POST['csrf_token'] ?? null)) {
        $flash = 'Phiên biểu mẫu hết hạn (CSRF).';
        $flashType = 'error';
    } else {
        $res = auto_assign_unassigned_orders((int) $user['id']);
        $flash = $res['ok'] ? $res['message'] : $res['error'];
        $flashType = $res['ok'] ? 'success' : 'error';
    }
}

$kpi = $pdo->query(
    "SELECT
        SUM(CASE WHEN delivery_status = 'shipping' THEN 1 ELSE 0 END) AS shipping_cnt,
        SUM(CASE WHEN delivery_status = 'shipping' AND promised_date < CURDATE() THEN 1 ELSE 0 END) AS overdue_cnt,
        SUM(CASE WHEN delivery_status = 'shipping' AND risk_level = 'high' THEN 1 ELSE 0 END) AS high_risk_cnt,
        SUM(CASE WHEN delivery_status = 'shipping' AND assigned_to IS NULL THEN 1 ELSE 0 END) AS unassigned_cnt,
        SUM(CASE WHEN delivery_status = 'delivered' AND is_late = 0 THEN 1 ELSE 0 END) AS ontime_cnt,
        SUM(CASE WHEN delivery_status = 'delivered' AND is_late = 1 THEN 1 ELSE 0 END) AS late_cnt,
        SUM(CASE WHEN delivery_status = 'canceled' THEN 1 ELSE 0 END) AS canceled_cnt
     FROM orders"
)->fetch() ?: [];

$openTicketsCnt = (int) $pdo->query(
    "SELECT COUNT(*) FROM support_tickets WHERE status IN ('open', 'in_progress')"
)->fetchColumn();

$dailyRows = array_reverse($pdo->query(
    "SELECT DATE(purchased_at) AS d, COUNT(*) AS cnt
     FROM orders
     GROUP BY DATE(purchased_at)
     ORDER BY d DESC
     LIMIT 10"
)->fetchAll());

$staffRows = $pdo->query(
    "SELECT u.id, u.full_name,
            SUM(CASE WHEN o.delivery_status = 'shipping' THEN 1 ELSE 0 END) AS shipping_cnt,
            SUM(CASE WHEN o.delivery_status = 'delivered' AND o.is_late = 0 THEN 1 ELSE 0 END) AS ontime_cnt,
            SUM(CASE WHEN o.delivery_status = 'delivered' AND o.is_late = 1 THEN 1 ELSE 0 END) AS late_cnt
     FROM users u
     LEFT JOIN orders o ON o.assigned_to = u.id
     WHERE u.role = 'staff' AND u.is_active = 1
     GROUP BY u.id, u.full_name
     ORDER BY shipping_cnt DESC, u.id ASC"
)->fetchAll();

$urgentOrders = $pdo->query(
    "SELECT o.*, u.full_name AS assignee_name
     FROM orders o
     LEFT JOIN users u ON u.id = o.assigned_to
     WHERE o.delivery_status = 'shipping'
     ORDER BY (o.promised_date < CURDATE()) DESC, COALESCE(o.risk_score, 0) DESC, o.promised_date ASC
     LIMIT 6"
)->fetchAll();

$recentTickets = $pdo->query(
    "SELECT t.*, o.order_code, c.full_name AS customer_name
     FROM support_tickets t
     JOIN orders o ON o.id = t.order_id
     JOIN users c ON c.id = t.customer_id
     ORDER BY FIELD(t.status, 'open', 'in_progress', 'resolved'), t.created_at DESC
     LIMIT 5"
)->fetchAll();

render_header('Tổng quan vận hành', 'dashboard', $mlStatus);
?>
<style>
  .erp-head { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 20px; }
  .erp-head h1 { margin: 0 0 2px; font-size: 21px; font-weight: 700; color: #111827; }
  .erp-head p { margin: 0; font-size: 13.5px; color: #6b7280; }
  .erp-actions { display: flex; gap: 8px; flex-wrap: wrap; }
  .erp-btn { display: inline-flex; align-items: center; gap: 6px; padding: 8px 14px; border-radius: 6px; font-size: 13px; font-weight: 600; cursor: pointer; text-decoration: none; border: 1px solid #d1d5db; background: #fff; color: #1f2937; }
  .erp-btn:hover { background: #f9fafb; }
  .erp-btn-primary { background: #1d4ed8; border-color: #1d4ed8; color: #fff; }
  .erp-btn-primary:hover { background: #1e40af; }
  .erp-kpi-row { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; margin-bottom: 18px; }
  .erp-grid-main { display: grid; grid-template-columns: 1.5fr 1fr; gap: 16px; margin-bottom: 16px; }
  @media (max-width: 1024px) {
    .erp-kpi-row { grid-template-columns: repeat(2, 1fr); }
    .erp-grid-main { grid-template-columns: 1fr; }
  }
  .erp-panel { background: #fff; border: 1px solid #e5e7eb; border-radius: 8px; padding: 16px 18px; }
  .erp-kpi-top { display: flex; justify-content: space-between; align-items: center; color: #6b7280; font-size: 13px; font-weight: 500; }
  .erp-kpi-top .material-symbols-outlined { font-size: 20px; color: #9ca3af; }
  .erp-kpi-num { font-size: 26px; font-weight: 700; color: #111827; margin: 8px 0 4px; }
  .erp-kpi-meta { font-size: 12px; color: #6b7280; }
  .erp-panel-head { display: flex; justify-content: space-between; align-items: center; margin-bottom: 14px; padding-bottom: 10px; border-bottom: 1px solid #f3f4f6; }
  .erp-panel-head h2 { margin: 0; font-size: 14.5px; font-weight: 600; color: #111827; }
  .erp-panel-head a { font-size: 12.5px; color: #1d4ed8; text-decoration: none; font-weight: 500; }
  .erp-table { width: 100%; border-collapse: collapse; font-size: 13px; }
  .erp-table th { text-align: left; padding: 8px; color: #6b7280; font-size: 11.5px; font-weight: 600; text-transform: uppercase; border-bottom: 1px solid #e5e7eb; background: #f9fafb; }
  .erp-table td { padding: 10px 8px; border-bottom: 1px solid #f3f4f6; color: #1f2937; vertical-align: middle; }
  .erp-table tr:last-child td { border-bottom: none; }
  .erp-tag { display: inline-block; padding: 2px 8px; border-radius: 4px; font-size: 12px; font-weight: 600; }
  .erp-tag-red { background: #fef2f2; color: #b91c1c; }
  .erp-tag-amber { background: #fffbeb; color: #b45309; }
  .erp-tag-green { background: #f0fdf4; color: #15803d; }
  .erp-tag-gray { background: #f3f4f6; color: #374151; }
  .erp-notice { padding: 10px 14px; border-radius: 6px; margin-bottom: 16px; font-size: 13px; border: 1px solid; }
  .erp-notice-ok { background: #f0fdf4; border-color: #bbf7d0; color: #166534; }
  .erp-notice-err { background: #fef2f2; border-color: #fecaca; color: #991b1b; }
</style>

<div class="erp-head">
  <div>
    <h1>Tổng quan vận hành</h1>
    <p>Tình hình xử lý vận đơn, cảnh báo giao trễ và phân bổ công việc</p>
  </div>
  <div class="erp-actions">
    <?php if ($user['role'] === 'leader'): ?>
      <form method="post" style="margin:0;">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="auto_assign">
        <button type="submit" class="erp-btn erp-btn-primary">
          <span class="material-symbols-outlined">assignment_ind</span>
          <span>Phân công tự động (<?= (int) ($kpi['unassigned_cnt'] ?? 0) ?>)</span>
        </button>
      </form>
      <a href="/ml_settings.php" class="erp-btn">
        <span class="material-symbols-outlined">tune</span>
        <span>Cấu hình ngưỡng</span>
      </a>
    <?php endif; ?>
    <a href="/import.php" class="erp-btn">
      <span class="material-symbols-outlined">upload_file</span>
      <span>Nhập lô CSV</span>
    </a>
  </div>
</div>

<?php if ($flash): ?>
  <div class="erp-notice <?= $flashType === 'success' ? 'erp-notice-ok' : 'erp-notice-err' ?>"><?= e($flash) ?></div>
<?php endif; ?>

<div class="erp-kpi-row">
  <div class="erp-panel">
    <div class="erp-kpi-top">
      <span>Đang vận chuyển</span>
      <span class="material-symbols-outlined">local_shipping</span>
    </div>
    <div class="erp-kpi-num"><?= (int) ($kpi['shipping_cnt'] ?? 0) ?></div>
    <div class="erp-kpi-meta">Chưa phân công: <?= (int) ($kpi['unassigned_cnt'] ?? 0) ?> đơn</div>
  </div>
  <div class="erp-panel">
    <div class="erp-kpi-top">
      <span>Quá hạn thực tế</span>
      <span class="material-symbols-outlined">schedule</span>
    </div>
    <div class="erp-kpi-num" style="color:#b91c1c;"><?= (int) ($kpi['overdue_cnt'] ?? 0) ?></div>
    <div class="erp-kpi-meta">Vượt ngày hẹn giao</div>
  </div>
  <div class="erp-panel">
    <div class="erp-kpi-top">
      <span>Nguy cơ cao (ML)</span>
      <span class="material-symbols-outlined">priority_high</span>
    </div>
    <div class="erp-kpi-num"><?= (int) ($kpi['high_risk_cnt'] ?? 0) ?></div>
    <div class="erp-kpi-meta">Ngưỡng hiện tại ≥ <?= number_format($thresholds['high'] * 100, 2) ?>%</div>
  </div>
  <div class="erp-panel">
    <div class="erp-kpi-top">
      <span>Yêu cầu hỗ trợ mở</span>
      <span class="material-symbols-outlined">support_agent</span>
    </div>
    <div class="erp-kpi-num"><?= $openTicketsCnt ?></div>
    <div class="erp-kpi-meta">Từ cổng khách hàng</div>
  </div>
</div>

<div class="erp-grid-main">
  <div class="erp-panel">
    <div class="erp-panel-head">
      <h2>Sản lượng vận đơn theo ngày</h2>
    </div>
    <div style="height:220px;"><canvas id="dailyChart"></canvas></div>
  </div>
  <div class="erp-panel">
    <div class="erp-panel-head">
      <h2>Trạng thái giao hàng</h2>
    </div>
    <div style="height:220px;"><canvas id="statusChart"></canvas></div>
  </div>
</div>

<div class="erp-grid-main">
  <div class="erp-panel">
    <div class="erp-panel-head">
      <h2>Vận đơn cần xử lý ưu tiên</h2>
      <a href="/index.php">Xem toàn bộ danh sách</a>
    </div>
    <table class="erp-table">
      <thead>
        <tr>
          <th>Mã vận đơn</th>
          <th>Điểm ML</th>
          <th>Tiến độ hạn</th>
          <th>Phụ trách</th>
          <th></th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($urgentOrders)): ?>
          <tr><td colspan="5" style="text-align:center; color:#6b7280; padding:18px;">Không có đơn đang giao.</td></tr>
        <?php else: ?>
          <?php foreach ($urgentOrders as $ord):
            $ov = compute_overdue_info($ord);
            $scorePct = $ord['risk_score'] !== null ? number_format((float) $ord['risk_score'] * 100, 1) . '%' : 'Chưa chấm';
            $lvlClass = $ord['risk_level'] === 'high' ? 'erp-tag-red' : ($ord['risk_level'] === 'medium' ? 'erp-tag-amber' : 'erp-tag-green');
          ?>
            <tr>
              <td>
                <strong><?= e($ord['order_code']) ?></strong>
                <div style="font-size:12px; color:#6b7280;"><?= e($ord['receiver_name'] ?: 'Đơn nhập lô CSV') ?></div>
              </td>
              <td><span class="erp-tag <?= $lvlClass ?>"><?= e($scorePct) ?></span></td>
              <td><span class="erp-tag <?= $ov['is_overdue'] ? 'erp-tag-red' : 'erp-tag-gray' ?>"><?= e($ov['label']) ?></span></td>
              <td><?= e($ord['assignee_name'] ?: 'Chưa giao') ?></td>
              <td style="text-align:right;"><a href="/order_detail.php?id=<?= (int) $ord['id'] ?>" style="color:#1d4ed8; font-weight:500; text-decoration:none;">Chi tiết</a></td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>

  <div class="erp-panel">
    <div class="erp-panel-head">
      <h2>Phân bổ tải nhân viên</h2>
    </div>
    <table class="erp-table">
      <thead>
        <tr>
          <th>Nhân viên</th>
          <th style="text-align:right;">Đang xử lý</th>
          <th style="text-align:right;">Đúng hạn</th>
          <th style="text-align:right;">Trễ</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($staffRows as $st): ?>
          <tr>
            <td><?= e($st['full_name']) ?></td>
            <td style="text-align:right; font-weight:600;"><?= (int) $st['shipping_cnt'] ?></td>
            <td style="text-align:right; color:#15803d;"><?= (int) $st['ontime_cnt'] ?></td>
            <td style="text-align:right; color:#b91c1c;"><?= (int) $st['late_cnt'] ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="erp-panel">
  <div class="erp-panel-head">
    <h2>Yêu cầu hỗ trợ từ khách hàng</h2>
  </div>
  <table class="erp-table">
    <thead>
      <tr>
        <th>Mã vận đơn</th>
        <th>Khách hàng</th>
        <th>Tiêu đề yêu cầu</th>
        <th>Trạng thái</th>
      </tr>
    </thead>
    <tbody>
      <?php if (empty($recentTickets)): ?>
        <tr><td colspan="4" style="text-align:center; color:#6b7280; padding:16px;">Chưa có yêu cầu hỗ trợ nào.</td></tr>
      <?php else: ?>
        <?php foreach ($recentTickets as $t):
          $stMap = [
            'open'        => ['Mới gửi', 'erp-tag-red'],
            'in_progress' => ['Đang xử lý', 'erp-tag-amber'],
            'resolved'    => ['Đã xử lý', 'erp-tag-green'],
          ];
          [$stLabel, $stClass] = $stMap[$t['status']] ?? ['Mới', 'erp-tag-gray'];
        ?>
          <tr>
            <td><strong><?= e($t['order_code']) ?></strong></td>
            <td><?= e($t['customer_name']) ?></td>
            <td><?= e($t['subject']) ?></td>
            <td><span class="erp-tag <?= $stClass ?>"><?= e($stLabel) ?></span></td>
          </tr>
        <?php endforeach; ?>
      <?php endif; ?>
    </tbody>
  </table>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script>
new Chart(document.getElementById('dailyChart'), {
  type: 'bar',
  data: {
    labels: <?= json_encode(array_column($dailyRows, 'd')) ?>,
    datasets: [{
      label: 'Số vận đơn',
      data: <?= json_encode(array_map('intval', array_column($dailyRows, 'cnt'))) ?>,
      backgroundColor: '#2563eb',
      borderRadius: 4,
      maxBarThickness: 32
    }]
  },
  options: {
    responsive: true, maintainAspectRatio: false,
    plugins: { legend: { display: false } },
    scales: {
      x: { grid: { display: false } },
      y: { beginAtZero: true, ticks: { precision: 0 }, grid: { color: '#f3f4f6' } }
    }
  }
});

new Chart(document.getElementById('statusChart'), {
  type: 'doughnut',
  data: {
    labels: ['Đang giao', 'Đúng hạn', 'Giao trễ', 'Đã hủy'],
    datasets: [{
      data: [
        <?= (int) ($kpi['shipping_cnt'] ?? 0) ?>,
        <?= (int) ($kpi['ontime_cnt'] ?? 0) ?>,
        <?= (int) ($kpi['late_cnt'] ?? 0) ?>,
        <?= (int) ($kpi['canceled_cnt'] ?? 0) ?>
      ],
      backgroundColor: ['#3b82f6', '#16a34a', '#dc2626', '#9ca3af'],
      borderWidth: 1
    }]
  },
  options: {
    responsive: true, maintainAspectRatio: false,
    cutout: '62%',
    plugins: { legend: { position: 'right', labels: { boxWidth: 12, padding: 12, font: { size: 12 } } } }
  }
});
</script>
<?php render_footer(); ?>
