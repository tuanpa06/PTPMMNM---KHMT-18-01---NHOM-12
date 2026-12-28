<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/auth.php';
require_once dirname(__DIR__) . '/src/order_service.php';
require_once dirname(__DIR__) . '/src/settings_service.php';
require_once dirname(__DIR__) . '/views/layout.php';

$user = current_user();
if (!$user) {
    header('Location: /portal.php');
    exit;
}
if (($user['role'] ?? '') === 'customer') {
    header('Location: /customer_orders.php');
    exit;
}

$pdo = db();
$flashMessage = '';
$flashType = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf($_POST['csrf_token'] ?? null)) {
        $flashMessage = 'Phiên làm việc không hợp lệ. Vui lòng thử lại.';
        $flashType = 'error';
    } else {
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'retry_single') {
            $orderId = (int) ($_POST['order_id'] ?? 0);
            $res = score_single_order($orderId, (int) $user['id'], true);
            if ($res['ok']) {
                $th = get_ml_thresholds();
                $pdo->prepare(
                    "UPDATE orders
                     SET risk_level = CASE
                         WHEN risk_score >= :h THEN 'high'
                         WHEN risk_score >= :m THEN 'medium'
                         ELSE 'low'
                     END
                     WHERE id = :id AND risk_score IS NOT NULL"
                )->execute([':h' => $th['high'], ':m' => $th['medium'], ':id' => $orderId]);
                $flashMessage = 'Đã chấm lại điểm nguy cơ thành công (không tạo đơn trùng).';
                $flashType = 'success';
            } else {
                $flashMessage = 'Chấm lại thất bại: ' . (string) $res['error'];
                $flashType = 'error';
            }
        } elseif ($action === 'retry_all_failed') {
            $failedIds = $pdo->query(
                'SELECT id FROM orders WHERE delivery_status = "shipping" AND scoring_status IN ("failed", "pending") ORDER BY id ASC'
            )->fetchAll(PDO::FETCH_COLUMN);

            $okCount = 0;
            $failCount = 0;
            $lastErr = '';
            $th = get_ml_thresholds();
            $reclassStmt = $pdo->prepare(
                "UPDATE orders
                 SET risk_level = CASE
                     WHEN risk_score >= :h THEN 'high'
                     WHEN risk_score >= :m THEN 'medium'
                     ELSE 'low'
                 END
                 WHERE id = :id AND risk_score IS NOT NULL"
            );

            foreach ($failedIds as $fid) {
                $res = score_single_order((int) $fid, (int) $user['id'], true);
                if ($res['ok']) {
                    $reclassStmt->execute([':h' => $th['high'], ':m' => $th['medium'], ':id' => (int) $fid]);
                    $okCount++;
                } else {
                    $failCount++;
                    $lastErr = (string) ($res['error'] ?? '');
                }
            }

            if (empty($failedIds)) {
                $flashMessage = 'Không có đơn nào đang chờ chấm lại.';
                $flashType = 'warning';
            } elseif ($failCount === 0) {
                $flashMessage = "Đã chấm lại thành công toàn bộ {$okCount} đơn chưa có điểm.";
                $flashType = 'success';
            } else {
                $flashMessage = "Chấm lại xong {$okCount} đơn, còn {$failCount} đơn lỗi ({$lastErr}).";
                $flashType = 'warning';
            }
        } elseif ($action === 'auto_assign' && $user['role'] === 'leader') {
            $res = auto_assign_unassigned_orders((int) $user['id']);
            $flashMessage = $res['ok'] ? (string) $res['message'] : (string) $res['error'];
            $flashType = $res['ok'] ? 'success' : 'error';
        }
    }
}

$mlStatus = ml_health();
$thresholds = get_ml_thresholds();

// Tham so tab & bo loc
$tab = (string) ($_GET['tab'] ?? 'all');
if (!in_array($tab, ['all', 'overdue', 'early_warning', 'mine'], true)) {
    $tab = 'all';
}
$q = trim((string) ($_GET['q'] ?? ''));
$riskLevel = (string) ($_GET['risk_level'] ?? '');
$promisedFrom = trim((string) ($_GET['promised_from'] ?? ''));
$promisedTo = trim((string) ($_GET['promised_to'] ?? ''));
$overdueFilter = (string) ($_GET['overdue'] ?? '');

// KPI & so dem tab
$kpiStmt = $pdo->prepare(
    "SELECT
        COUNT(*) AS total_shipping,
        SUM(CASE WHEN risk_level = 'high' THEN 1 ELSE 0 END) AS high_risk_cnt,
        SUM(CASE WHEN promised_date < CURDATE() THEN 1 ELSE 0 END) AS overdue_cnt,
        SUM(CASE WHEN promised_date >= CURDATE() AND risk_level = 'high' THEN 1 ELSE 0 END) AS early_warn_cnt,
        SUM(CASE WHEN scoring_status IN ('failed', 'pending') THEN 1 ELSE 0 END) AS unscored_cnt,
        SUM(CASE WHEN assigned_to = :uid THEN 1 ELSE 0 END) AS mine_cnt,
        SUM(CASE WHEN assigned_to IS NULL THEN 1 ELSE 0 END) AS unassigned_cnt
     FROM orders
     WHERE delivery_status = 'shipping'"
);
$kpiStmt->execute([':uid' => (int) $user['id']]);
$kpi = $kpiStmt->fetch() ?: [];

// Xay dung truy van danh sach
$where = ["o.delivery_status = 'shipping'"];
$params = [];

if ($tab === 'overdue') {
    $where[] = 'o.promised_date < CURDATE()';
} elseif ($tab === 'early_warning') {
    $where[] = "o.promised_date >= CURDATE() AND o.risk_level = 'high'";
} elseif ($tab === 'mine') {
    $where[] = 'o.assigned_to = :mine_uid';
    $params[':mine_uid'] = (int) $user['id'];
}

if ($q !== '') {
    $where[] = '(o.order_code LIKE :q OR o.receiver_name LIKE :q)';
    $params[':q'] = '%' . $q . '%';
}
if (in_array($riskLevel, ['high', 'medium', 'low'], true)) {
    $where[] = 'o.risk_level = :rl';
    $params[':rl'] = $riskLevel;
}
if ($promisedFrom !== '' && parse_date_strict($promisedFrom) !== null) {
    $where[] = 'o.promised_date >= :pfrom';
    $params[':pfrom'] = $promisedFrom;
}
if ($promisedTo !== '' && parse_date_strict($promisedTo) !== null) {
    $where[] = 'o.promised_date <= :pto';
    $params[':pto'] = $promisedTo;
}
if ($overdueFilter === 'overdue') {
    $where[] = 'o.promised_date < CURDATE()';
} elseif ($overdueFilter === 'on_track') {
    $where[] = 'o.promised_date >= CURDATE()';
}

$whereSql = implode(' AND ', $where);
$orderBy = ($tab === 'early_warning')
    ? 'COALESCE(o.risk_score, -1) DESC, o.promised_date ASC'
    : '(o.promised_date < CURDATE()) DESC, COALESCE(o.risk_score, -1) DESC, o.promised_date ASC';

$listStmt = $pdo->prepare(
    "SELECT o.*, u.full_name AS assignee_name
     FROM orders o
     LEFT JOIN users u ON u.id = o.assigned_to
     WHERE {$whereSql}
     ORDER BY {$orderBy}
     LIMIT 120"
);
$listStmt->execute($params);
$orders = $listStmt->fetchAll();

$currentReturnUrl = $_SERVER['REQUEST_URI'] ?? '/index.php';

function stage_short_label(string $stage): string
{
    return match ($stage) {
        'created'          => 'Mới tiếp nhận',
        'picked_up'        => 'Đã lấy hàng',
        'in_hub'           => 'Tại kho phân loại',
        'out_for_delivery' => 'Đang phát hàng',
        default            => 'Đang trung chuyển',
    };
}

render_header('Đơn hàng cần theo dõi', 'watchlist', $mlStatus);
?>
<style>
  .wl-head { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 18px; }
  .wl-head h1 { margin: 0 0 2px; font-size: 21px; font-weight: 700; color: #111827; }
  .wl-head p { margin: 0; font-size: 13.5px; color: #6b7280; }
  .wl-actions { display: flex; gap: 8px; flex-wrap: wrap; }
  .wl-btn { display: inline-flex; align-items: center; gap: 6px; padding: 8px 13px; border-radius: 6px; font-size: 13px; font-weight: 600; cursor: pointer; text-decoration: none; border: 1px solid #d1d5db; background: #fff; color: #1f2937; }
  .wl-btn:hover { background: #f9fafb; }
  .wl-btn-primary { background: #1d4ed8; border-color: #1d4ed8; color: #fff; }
  .wl-btn-primary:hover { background: #1e40af; }
  .wl-btn-sm { padding: 5px 10px; font-size: 12.5px; }

  .wl-kpi-row { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; margin-bottom: 18px; }
  @media (max-width: 960px) { .wl-kpi-row { grid-template-columns: repeat(2, 1fr); } }
  .wl-kpi { background: #fff; border: 1px solid #e5e7eb; border-radius: 8px; padding: 14px 16px; }
  .wl-kpi-top { display: flex; justify-content: space-between; align-items: center; font-size: 12.5px; color: #6b7280; font-weight: 500; }
  .wl-kpi-top .material-symbols-outlined { font-size: 19px; color: #9ca3af; }
  .wl-kpi-num { font-size: 25px; font-weight: 700; color: #111827; margin: 6px 0 2px; }
  .wl-kpi-sub { font-size: 12px; color: #6b7280; }

  .wl-tabs { display: flex; gap: 4px; border-bottom: 1px solid #e5e7eb; margin-bottom: 16px; flex-wrap: wrap; }
  .wl-tab { display: inline-flex; align-items: center; gap: 6px; padding: 9px 14px; font-size: 13px; font-weight: 600; color: #6b7280; text-decoration: none; border-bottom: 2px solid transparent; margin-bottom: -1px; }
  .wl-tab:hover { color: #111827; }
  .wl-tab.active { color: #1d4ed8; border-bottom-color: #1d4ed8; }
  .wl-tab-cnt { background: #f3f4f6; color: #374151; font-size: 11px; padding: 1px 7px; border-radius: 999px; }
  .wl-tab.active .wl-tab-cnt { background: #eff6ff; color: #1d4ed8; }

  .wl-panel { background: #fff; border: 1px solid #e5e7eb; border-radius: 8px; padding: 16px 18px; margin-bottom: 16px; }
  .wl-filter-grid { display: grid; grid-template-columns: 1.4fr 1fr 1fr 1fr 1fr auto; gap: 10px; align-items: end; }
  @media (max-width: 1080px) { .wl-filter-grid { grid-template-columns: repeat(2, 1fr); } }
  .wl-field label { display: block; font-size: 12px; font-weight: 600; color: #4b5563; margin-bottom: 4px; }
  .wl-input, .wl-select { width: 100%; padding: 8px 10px; border: 1px solid #d1d5db; border-radius: 6px; font-size: 13px; background: #fff; color: #111827; }

  .wl-tbl { width: 100%; border-collapse: collapse; font-size: 13px; }
  .wl-tbl th { text-align: left; padding: 9px 8px; background: #f9fafb; border-bottom: 1px solid #e5e7eb; color: #6b7280; font-size: 11.5px; text-transform: uppercase; font-weight: 600; }
  .wl-tbl td { padding: 11px 8px; border-bottom: 1px solid #f3f4f6; vertical-align: middle; color: #1f2937; }
  .wl-tbl tr:last-child td { border-bottom: none; }
  .wl-tag { display: inline-block; padding: 2px 8px; border-radius: 4px; font-size: 12px; font-weight: 600; }
  .wl-tag-high { background: #fef2f2; color: #b91c1c; }
  .wl-tag-med  { background: #fffbeb; color: #b45309; }
  .wl-tag-low  { background: #f0fdf4; color: #15803d; }
  .wl-tag-gray { background: #f3f4f6; color: #374151; }
  .wl-tag-blue { background: #eff6ff; color: #1d4ed8; }
  .wl-notice { padding: 10px 14px; border-radius: 6px; margin-bottom: 16px; font-size: 13px; border: 1px solid; }
</style>

<div class="wl-head">
  <div>
    <h1>Danh sách đơn cần theo dõi</h1>
    <p>Ưu tiên đơn quá hạn thực tế và đơn có điểm nguy cơ ML cao (ngưỡng Cao ≥ <?= number_format($thresholds['high'] * 100, 2) ?>%)</p>
  </div>
  <div class="wl-actions">
    <?php if ((int) ($kpi['unscored_cnt'] ?? 0) > 0): ?>
      <form method="post" style="margin:0;">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="retry_all_failed">
        <button type="submit" class="wl-btn">
          <span class="material-symbols-outlined">refresh</span>
          <span>Chấm lại <?= (int) $kpi['unscored_cnt'] ?> đơn</span>
        </button>
      </form>
    <?php endif; ?>
    <?php if ($user['role'] === 'leader' && (int) ($kpi['unassigned_cnt'] ?? 0) > 0): ?>
      <form method="post" style="margin:0;">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="auto_assign">
        <button type="submit" class="wl-btn">
          <span class="material-symbols-outlined">assignment_ind</span>
          <span>Chia tự động (<?= (int) $kpi['unassigned_cnt'] ?>)</span>
        </button>
      </form>
    <?php endif; ?>
    <a href="/import.php" class="wl-btn wl-btn-primary">
      <span class="material-symbols-outlined">upload_file</span>
      <span>Nhập lô CSV</span>
    </a>
  </div>
</div>

<?php if ($flashMessage !== ''): ?>
  <?php
    $nStyle = match ($flashType) {
        'error'   => 'background:#fef2f2; border-color:#fecaca; color:#991b1b;',
        'warning' => 'background:#fffbeb; border-color:#fde68a; color:#92400e;',
        default   => 'background:#f0fdf4; border-color:#bbf7d0; color:#166534;',
    };
  ?>
  <div class="wl-notice" style="<?= $nStyle ?>"><?= e($flashMessage) ?></div>
<?php endif; ?>

<div class="wl-kpi-row">
  <div class="wl-kpi">
    <div class="wl-kpi-top">
      <span>Đang cần theo dõi</span>
      <span class="material-symbols-outlined">local_shipping</span>
    </div>
    <div class="wl-kpi-num"><?= (int) ($kpi['total_shipping'] ?? 0) ?></div>
    <div class="wl-kpi-sub">Đơn chưa giao xong</div>
  </div>
  <div class="wl-kpi">
    <div class="wl-kpi-top">
      <span>Quá hạn thực tế</span>
      <span class="material-symbols-outlined">schedule</span>
    </div>
    <div class="wl-kpi-num" style="color:#b91c1c;"><?= (int) ($kpi['overdue_cnt'] ?? 0) ?></div>
    <div class="wl-kpi-sub">Đã vượt ngày hẹn giao</div>
  </div>
  <div class="wl-kpi">
    <div class="wl-kpi-top">
      <span>Nguy cơ cao (ML)</span>
      <span class="material-symbols-outlined">warning</span>
    </div>
    <div class="wl-kpi-num"><?= (int) ($kpi['high_risk_cnt'] ?? 0) ?></div>
    <div class="wl-kpi-sub">So với TB Olist <?= number_format($thresholds['baseline'] * 100, 2) ?>%</div>
  </div>
  <div class="wl-kpi">
    <div class="wl-kpi-top">
      <span>Chưa chấm điểm ML</span>
      <span class="material-symbols-outlined">sync_problem</span>
    </div>
    <div class="wl-kpi-num"><?= (int) ($kpi['unscored_cnt'] ?? 0) ?></div>
    <div class="wl-kpi-sub">Chờ dịch vụ Python xử lý</div>
  </div>
</div>

<div class="wl-tabs">
  <a href="/index.php?tab=all" class="wl-tab <?= $tab === 'all' ? 'active' : '' ?>">
    <span>Tất cả đang giao</span>
    <span class="wl-tab-cnt"><?= (int) ($kpi['total_shipping'] ?? 0) ?></span>
  </a>
  <a href="/index.php?tab=overdue" class="wl-tab <?= $tab === 'overdue' ? 'active' : '' ?>">
    <span>Quá hạn khẩn cấp</span>
    <span class="wl-tab-cnt"><?= (int) ($kpi['overdue_cnt'] ?? 0) ?></span>
  </a>
  <a href="/index.php?tab=early_warning" class="wl-tab <?= $tab === 'early_warning' ? 'active' : '' ?>">
    <span>Cảnh báo sớm (ML)</span>
    <span class="wl-tab-cnt"><?= (int) ($kpi['early_warn_cnt'] ?? 0) ?></span>
  </a>
  <a href="/index.php?tab=mine" class="wl-tab <?= $tab === 'mine' ? 'active' : '' ?>">
    <span>Việc của tôi</span>
    <span class="wl-tab-cnt"><?= (int) ($kpi['mine_cnt'] ?? 0) ?></span>
  </a>
</div>

<div class="wl-panel">
  <form method="get" action="/index.php" class="wl-filter-grid">
    <input type="hidden" name="tab" value="<?= e($tab) ?>">
    <div class="wl-field">
      <label for="fQ">Mã đơn / Người nhận</label>
      <input id="fQ" type="text" name="q" class="wl-input" placeholder="Tìm mã đơn..." value="<?= e($q) ?>">
    </div>
    <div class="wl-field">
      <label for="fRisk">Mức nguy cơ ML</label>
      <select id="fRisk" name="risk_level" class="wl-select">
        <option value="">Tất cả mức</option>
        <option value="high" <?= $riskLevel === 'high' ? 'selected' : '' ?>>Nguy cơ cao</option>
        <option value="medium" <?= $riskLevel === 'medium' ? 'selected' : '' ?>>Trung bình</option>
        <option value="low" <?= $riskLevel === 'low' ? 'selected' : '' ?>>Nguy cơ thấp</option>
      </select>
    </div>
    <div class="wl-field">
      <label for="fFrom">Hạn giao từ</label>
      <input id="fFrom" type="date" name="promised_from" class="wl-input" value="<?= e($promisedFrom) ?>">
    </div>
    <div class="wl-field">
      <label for="fTo">Hạn giao đến</label>
      <input id="fTo" type="date" name="promised_to" class="wl-input" value="<?= e($promisedTo) ?>">
    </div>
    <div class="wl-field">
      <label for="fOv">Quá hạn thực tế</label>
      <select id="fOv" name="overdue" class="wl-select">
        <option value="">Tất cả</option>
        <option value="overdue" <?= $overdueFilter === 'overdue' ? 'selected' : '' ?>>Đã quá hạn</option>
        <option value="on_track" <?= $overdueFilter === 'on_track' ? 'selected' : '' ?>>Còn hạn</option>
      </select>
    </div>
    <div style="display:flex; gap:6px;">
      <button type="submit" class="wl-btn wl-btn-primary">Lọc</button>
      <a href="/index.php?tab=<?= urlencode($tab) ?>" class="wl-btn">Đặt lại</a>
    </div>
  </form>
</div>

<div class="wl-panel" style="padding:0; overflow:hidden;">
  <div style="padding:14px 18px; border-bottom:1px solid #f3f4f6; display:flex; justify-content:space-between; align-items:center;">
    <strong style="font-size:14.5px; color:#111827;">Danh sách ưu tiên (<?= count($orders) ?> đơn)</strong>
    <?php if ($user['role'] === 'leader'): ?>
      <a href="/ml_settings.php" style="font-size:12.5px; color:#1d4ed8; font-weight:500;">Chỉnh ngưỡng ML</a>
    <?php endif; ?>
  </div>
  <div style="overflow-x:auto;">
    <table class="wl-tbl">
      <thead>
        <tr>
          <th>Mã vận đơn</th>
          <th>Ngày đặt / Hạn giao</th>
          <th>Thông tin kiện</th>
          <th>Nguy cơ giao trễ (ML)</th>
          <th>Tiến độ hạn</th>
          <th>Chặng hiện tại</th>
          <th>Phụ trách</th>
          <th style="text-align:right;">Thao tác</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($orders)): ?>
          <tr><td colspan="8" style="text-align:center; color:#6b7280; padding:28px;">Không có vận đơn nào phù hợp với bộ lọc hiện tại.</td></tr>
        <?php else: ?>
          <?php foreach ($orders as $ord):
            $ov = compute_overdue_info($ord);
            $hasScore = $ord['risk_score'] !== null && $ord['scoring_status'] === 'scored';
            $lvlClass = match ($ord['risk_level']) {
                'high'   => 'wl-tag-high',
                'medium' => 'wl-tag-med',
                'low'    => 'wl-tag-low',
                default  => 'wl-tag-gray',
            };
          ?>
            <tr>
              <td>
                <strong><?= e($ord['order_code']) ?></strong>
                <div style="font-size:12px; color:#6b7280;">Hẹn <?= (int) $ord['promised_days'] ?> ngày<?= $ord['receiver_name'] ? ' · ' . e($ord['receiver_name']) : '' ?></div>
              </td>
              <td>
                <div style="font-size:12px; color:#6b7280;"><?= e(substr((string) $ord['purchased_at'], 0, 16)) ?></div>
                <div>Hạn: <strong><?= e($ord['promised_date']) ?></strong></div>
              </td>
              <td>
                <div><strong><?= (int) $ord['item_count'] ?></strong> kiện</div>
                <div style="font-size:12px; color:#6b7280;">Giá: <?= number_format((float) $ord['total_price'], 0) ?> · Ship: <?= number_format((float) $ord['total_freight'], 1) ?></div>
              </td>
              <td>
                <?php if ($hasScore):
                  $scorePct = number_format((float) $ord['risk_score'] * 100, 1) . '%';
                  $rel = format_relative_risk((float) $ord['risk_score'], $thresholds['baseline']);
                ?>
                  <div>
                    <span class="wl-tag <?= $lvlClass ?>"><?= e(risk_level_label($ord['risk_level'])) ?> · <?= e($scorePct) ?></span>
                    <?php if ($rel !== ''): ?>
                      <span style="font-size:11.5px; color:#6b7280; margin-left:4px;">(<?= e($rel) ?>)</span>
                    <?php endif; ?>
                  </div>
                  <?php if (!empty($ord['risk_reasons'])): ?>
                    <div style="font-size:12px; color:#6b7280; margin-top:3px;"><?= e($ord['risk_reasons']) ?></div>
                  <?php endif; ?>
                <?php else: ?>
                  <span class="wl-tag wl-tag-gray">Chưa chấm điểm</span>
                  <form method="post" style="display:inline; margin-left:4px;">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="retry_single">
                    <input type="hidden" name="order_id" value="<?= (int) $ord['id'] ?>">
                    <button type="submit" class="wl-btn wl-btn-sm" style="padding:2px 7px; font-size:11.5px;">Chấm lại</button>
                  </form>
                <?php endif; ?>
              </td>
              <td>
                <span class="wl-tag <?= $ov['is_overdue'] ? 'wl-tag-high' : 'wl-tag-gray' ?>"><?= e($ov['label']) ?></span>
              </td>
              <td>
                <span class="wl-tag wl-tag-blue"><?= e(stage_short_label((string) ($ord['current_stage'] ?? 'in_transit'))) ?></span>
              </td>
              <td><?= e($ord['assignee_name'] ?: 'Chưa giao') ?></td>
              <td style="text-align:right; white-space:nowrap;">
                <a href="/order_detail.php?id=<?= (int) $ord['id'] ?>&amp;return_to=<?= urlencode($currentReturnUrl) ?>" class="wl-btn wl-btn-sm">Chi tiết</a>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
<?php render_footer(); ?>
