<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/auth.php';
require_once dirname(__DIR__) . '/src/order_service.php';
require_once dirname(__DIR__) . '/views/layout.php';

$user = require_login();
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
                $flashMessage = 'Đã chấm lại điểm nguy cơ thành công (không tạo đơn trùng).';
                $flashType = 'success';
            } else {
                $flashMessage = 'Chấm lại thất bại: ' . (string) $res['error'];
                $flashType = 'error';
            }
        } elseif ($action === 'retry_all_failed') {
            $failedIds = db()->query(
                'SELECT id FROM orders WHERE delivery_status = "shipping" AND scoring_status IN ("failed", "pending") ORDER BY id ASC'
            )->fetchAll(PDO::FETCH_COLUMN);

            $okCount = 0;
            $failCount = 0;
            $lastErr = '';
            foreach ($failedIds as $fid) {
                $res = score_single_order((int) $fid, (int) $user['id'], true);
                if ($res['ok']) {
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
        }
    }
}

$mlStatus = ml_health();

// Thống kê tổng quan 4 thẻ KPI trên các đơn đang theo dõi
$kpi = db()->query(
    'SELECT
        COUNT(*) AS total_shipping,
        SUM(CASE WHEN scoring_status = "scored" AND risk_level = "high" THEN 1 ELSE 0 END) AS high_risk_count,
        SUM(CASE WHEN promised_date < CURDATE() THEN 1 ELSE 0 END) AS overdue_count,
        SUM(CASE WHEN scoring_status IN ("failed", "pending") THEN 1 ELSE 0 END) AS unscored_count
     FROM orders
     WHERE delivery_status = "shipping"'
)->fetch() ?: [];

$totalShipping = (int) ($kpi['total_shipping'] ?? 0);
$highRiskCount = (int) ($kpi['high_risk_count'] ?? 0);
$overdueCount = (int) ($kpi['overdue_count'] ?? 0);
$unscoredCount = (int) ($kpi['unscored_count'] ?? 0);

// Bộ lọc GET (giữ nguyên qua URL khi mở chi tiết và quay lại)
$q = trim((string) ($_GET['q'] ?? ''));
$riskLevel = trim((string) ($_GET['risk_level'] ?? ''));
$overdueOnly = (string) ($_GET['overdue_only'] ?? '') === '1';
$promisedFrom = trim((string) ($_GET['promised_from'] ?? ''));
$promisedTo = trim((string) ($_GET['promised_to'] ?? ''));
$batchId = isset($_GET['batch_id']) && ctype_digit((string) $_GET['batch_id']) ? (int) $_GET['batch_id'] : 0;

$where = ['o.delivery_status = "shipping"'];
$params = [];

if ($q !== '') {
    $where[] = 'o.order_code LIKE :q';
    $params[':q'] = '%' . $q . '%';
}

if (in_array($riskLevel, ['high', 'medium', 'low'], true)) {
    $where[] = 'o.scoring_status = "scored" AND o.risk_level = :risk_level';
    $params[':risk_level'] = $riskLevel;
} elseif ($riskLevel === 'unscored') {
    $where[] = 'o.scoring_status IN ("failed", "pending")';
}

if ($overdueOnly) {
    $where[] = 'o.promised_date < CURDATE()';
}

if ($promisedFrom !== '' && parse_date_strict($promisedFrom) !== null) {
    $where[] = 'o.promised_date >= :promised_from';
    $params[':promised_from'] = $promisedFrom;
}

if ($promisedTo !== '' && parse_date_strict($promisedTo) !== null) {
    $where[] = 'o.promised_date <= :promised_to';
    $params[':promised_to'] = $promisedTo;
}

if ($batchId > 0) {
    $where[] = 'o.import_batch_id = :batch_id';
    $params[':batch_id'] = $batchId;
}

$sql = 'SELECT o.*, u.full_name AS assignee_name
        FROM orders o
        LEFT JOIN users u ON u.id = o.assigned_to
        WHERE ' . implode(' AND ', $where) . '
        ORDER BY (o.risk_score IS NULL) ASC, o.risk_score DESC, o.promised_date ASC, o.id DESC';

$stmt = db()->prepare($sql);
$stmt->execute($params);
$orders = $stmt->fetchAll();

$currentUrl = (string) ($_SERVER['REQUEST_URI'] ?? '/index.php');

render_header('Danh sách cần theo dõi', 'watchlist', $mlStatus);
?>
<div class="page-header">
  <div>
    <h1 class="page-title">Bảng theo dõi đơn cần xử lý</h1>
    <p class="page-subtitle">
      Ưu tiên các đơn đang giao theo điểm nguy cơ giao trễ từ mô hình ML. Đơn đã giao hoặc đã hủy tự động rời danh sách.
    </p>
  </div>
  <a class="btn" href="/import.php">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
      <line x1="12" y1="5" x2="12" y2="19"/>
      <line x1="5" y1="12" x2="19" y2="12"/>
    </svg>
    <span>Nhập CSV đơn mới</span>
  </a>
</div>

<section class="kpi-grid" aria-label="Tổng quan đơn đang theo dõi">
  <div class="kpi-card">
    <div>
      <div class="kpi-label">Đang cần theo dõi</div>
      <div class="kpi-value"><?= $totalShipping ?></div>
      <div class="kpi-note">Tổng đơn chưa giao</div>
    </div>
    <span class="kpi-icon indigo" aria-hidden="true">
      <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
        <path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/>
      </svg>
    </span>
  </div>

  <div class="kpi-card">
    <div>
      <div class="kpi-label">Nguy cơ cao (ML)</div>
      <div class="kpi-value" style="color:var(--danger);"><?= $highRiskCount ?></div>
      <div class="kpi-note">Cần ưu tiên kiểm tra sớm</div>
    </div>
    <span class="kpi-icon red" aria-hidden="true">
      <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
        <path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/>
        <line x1="12" y1="9" x2="12" y2="13"/>
        <line x1="12" y1="17" x2="12.01" y2="17"/>
      </svg>
    </span>
  </div>

  <div class="kpi-card">
    <div>
      <div class="kpi-label">Đã quá hạn thực tế</div>
      <div class="kpi-value" style="color:#991b1b;"><?= $overdueCount ?></div>
      <div class="kpi-note">Vượt ngày hẹn giao</div>
    </div>
    <span class="kpi-icon amber" aria-hidden="true">
      <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
        <circle cx="12" cy="12" r="10"/>
        <polyline points="12 6 12 12 16 14"/>
      </svg>
    </span>
  </div>

  <div class="kpi-card">
    <div>
      <div class="kpi-label">Chưa chấm điểm ML</div>
      <div class="kpi-value"><?= $unscoredCount ?></div>
      <div class="kpi-note">Chờ dịch vụ Python chấm lại</div>
    </div>
    <span class="kpi-icon slate" aria-hidden="true">
      <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
        <polyline points="23 4 23 10 17 10"/>
        <path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/>
      </svg>
    </span>
  </div>
</section>

<?php if ($flashMessage !== ''): ?>
  <div class="alert alert-<?= e($flashType) ?>" role="status">
    <?= e($flashMessage) ?>
  </div>
<?php endif; ?>

<?php if (!$mlStatus['ok']): ?>
  <div class="alert alert-warning" role="alert">
    <strong>Dịch vụ Python đang gián đoạn:</strong> <?= e($mlStatus['error']) ?>.
    Dữ liệu đơn hàng trong MySQL vẫn được giữ nguyên; khi Python hoạt động lại, bấm nút chấm lại bên dưới.
  </div>
<?php endif; ?>

<?php if ($unscoredCount > 0): ?>
  <div class="alert alert-warning" role="alert" style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:0.75rem;">
    <span>Hiện có <strong><?= $unscoredCount ?></strong> đơn đang giao chưa có điểm nguy cơ (do dịch vụ Python lỗi hoặc hết thời gian chờ).</span>
    <form method="post" action="<?= e($currentUrl) ?>" class="inline-form">
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="action" value="retry_all_failed">
      <button class="btn btn-warning btn-sm" type="submit">Chấm lại tất cả (<?= $unscoredCount ?>)</button>
    </form>
  </div>
<?php endif; ?>

<section class="card">
  <form method="get" action="/index.php" class="filter-bar">
    <div class="form-group" style="margin-bottom:0;">
      <label for="q">Mã đơn hàng</label>
      <input id="q" name="q" type="text" placeholder="Tìm mã đơn..." value="<?= e($q) ?>">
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
      <label for="overdue_only">Quá hạn thực tế</label>
      <select id="overdue_only" name="overdue_only">
        <option value="">Tất cả</option>
        <option value="1" <?= $overdueOnly ? 'selected' : '' ?>>Chỉ đơn quá hạn</option>
      </select>
    </div>
    <?php if ($batchId > 0): ?>
      <input type="hidden" name="batch_id" value="<?= $batchId ?>">
    <?php endif; ?>
    <div class="filter-actions">
      <button class="btn" type="submit">Lọc</button>
      <a class="btn btn-secondary" href="/index.php">Đặt lại</a>
    </div>
  </form>
</section>

<section class="card" style="padding:1.25rem;">
  <div class="card-header">
    <h2 class="card-title">Danh sách ưu tiên (<span class="num"><?= count($orders) ?></span> đơn)</h2>
    <?php if ($batchId > 0): ?>
      <span class="badge badge-info">Đang lọc theo đợt nhập #<?= $batchId ?></span>
    <?php endif; ?>
  </div>

  <?php if (empty($orders)): ?>
    <div class="empty-state">
      <strong>Không có đơn hàng nào khớp bộ lọc hiện tại</strong>
      Hãy nhập thêm tệp CSV mới hoặc bấm "Đặt lại" để xem toàn bộ danh sách đang theo dõi.
    </div>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Mã đơn</th>
            <th>Ngày đặt / Hạn giao</th>
            <th>Thông tin đơn</th>
            <th>Nguy cơ giao trễ (ML)</th>
            <th>Quá hạn thực tế</th>
            <th>Trạng thái</th>
            <th>Phụ trách</th>
            <th style="text-align:right;">Thao tác</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($orders as $ord): ?>
            <?php
              $overdue = compute_overdue_info($ord);
              $scorePct = $ord['risk_score'] !== null ? min(100, max(0, ((float) $ord['risk_score']) * 100)) : 0;
              $barWidth = max(6, min(100, $scorePct * 3));
            ?>
            <tr>
              <td>
                <strong style="color:var(--text);"><?= e($ord['order_code']) ?></strong>
                <div class="text-muted num">Hẹn <?= (int) $ord['promised_days'] ?> ngày</div>
              </td>
              <td class="num">
                <div class="text-muted">Đặt: <?= e($ord['purchased_at']) ?></div>
                <div>Hạn: <strong><?= e($ord['promised_date']) ?></strong></div>
              </td>
              <td class="num">
                <div><strong><?= (int) $ord['item_count'] ?></strong> mặt hàng</div>
                <div class="text-muted">
                  Giá: <?= number_format((float) $ord['total_price'], 2) ?> · Ship: <?= number_format((float) $ord['total_freight'], 2) ?>
                </div>
              </td>
              <td>
                <?php if ($ord['scoring_status'] === 'scored' && $ord['risk_score'] !== null): ?>
                  <span class="badge badge-<?= e($ord['risk_level'] ?? 'low') ?> num">
                    <?= e(risk_level_label($ord['risk_level'])) ?> · <?= number_format($scorePct, 1) ?>%
                  </span>
                  <div class="risk-meter" aria-hidden="true">
                    <div class="risk-meter-fill <?= e($ord['risk_level'] ?? 'low') ?>" style="width:<?= number_format($barWidth, 1) ?>%;"></div>
                  </div>
                  <?php if (!empty($ord['risk_reasons'])): ?>
                    <div class="text-muted" style="margin-top:0.3rem;max-width:240px;"><?= e($ord['risk_reasons']) ?></div>
                  <?php endif; ?>
                <?php else: ?>
                  <span class="badge badge-failed">Chưa chấm điểm</span>
                  <?php if (!empty($ord['scoring_error'])): ?>
                    <div class="text-muted" style="margin-top:0.25rem;color:#92400e;max-width:240px;"><?= e($ord['scoring_error']) ?></div>
                  <?php endif; ?>
                  <form method="post" action="<?= e($currentUrl) ?>" class="inline-form" style="display:block;margin-top:0.4rem;">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="retry_single">
                    <input type="hidden" name="order_id" value="<?= (int) $ord['id'] ?>">
                    <button class="btn btn-warning btn-sm" type="submit">Thử chấm lại</button>
                  </form>
                <?php endif; ?>
              </td>
              <td>
                <?php if ($overdue['is_overdue']): ?>
                  <span class="badge badge-overdue"><?= e($overdue['label']) ?></span>
                <?php else: ?>
                  <span class="badge badge-neutral"><?= e($overdue['label']) ?></span>
                <?php endif; ?>
              </td>
              <td>
                <span class="badge badge-info"><?= e(delivery_status_label((string) $ord['delivery_status'])) ?></span>
              </td>
              <td>
                <?php if ($ord['assignee_name']): ?>
                  <span style="font-weight:500;"><?= e($ord['assignee_name']) ?></span>
                <?php else: ?>
                  <span class="text-muted">Chưa phân công</span>
                <?php endif; ?>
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