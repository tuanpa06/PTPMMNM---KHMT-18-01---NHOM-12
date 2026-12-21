<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/auth.php';
require_once dirname(__DIR__) . '/src/order_service.php';
require_once dirname(__DIR__) . '/views/layout.php';

$user = require_login();
$pdo = db();

$orderId = isset($_GET['id']) && ctype_digit((string) $_GET['id']) ? (int) $_GET['id'] : 0;
if ($orderId <= 0) {
    http_response_code(400);
    echo 'Mã đơn hàng không hợp lệ.';
    exit;
}

// Giữ đường dẫn quay lại bộ lọc trước đó (chỉ chấp nhận đường dẫn nội bộ)
$rawReturn = (string) ($_GET['return_to'] ?? $_POST['return_to'] ?? '/index.php');
$returnTo = (str_starts_with($rawReturn, '/') && !str_starts_with($rawReturn, '//'))
    ? $rawReturn
    : '/index.php';

$flashMessage = '';
$flashType = 'success';

function fetch_order_by_id(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare(
        'SELECT o.*, u.full_name AS assignee_name, u.username AS assignee_username
         FROM orders o
         LEFT JOIN users u ON u.id = o.assigned_to
         WHERE o.id = :id
         LIMIT 1'
    );
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

$order = fetch_order_by_id($pdo, $orderId);
if (!$order) {
    http_response_code(404);
    echo 'Không tìm thấy đơn hàng yêu cầu.';
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf($_POST['csrf_token'] ?? null)) {
        $flashMessage = 'Phiên làm việc không hợp lệ. Vui lòng thử lại.';
        $flashType = 'error';
    } else {
        $action = (string) ($_POST['action'] ?? '');

        // 1. Phân công / Đổi người phụ trách (chỉ Trưởng nhóm)
        if ($action === 'assign') {
            if ($user['role'] !== 'leader') {
                http_response_code(403);
                $flashMessage = 'Chỉ Trưởng nhóm mới có quyền phân công hoặc đổi người phụ trách.';
                $flashType = 'error';
            } else {
                $assigneeId = isset($_POST['assigned_to']) && ctype_digit((string) $_POST['assigned_to'])
                    ? (int) $_POST['assigned_to']
                    : 0;
                $nextCheckRaw = trim((string) ($_POST['next_check_at'] ?? ''));
                $note = trim((string) ($_POST['note'] ?? ''));

                $nextCheckFormatted = null;
                $validInput = true;

                if ($nextCheckRaw !== '') {
                    $dtCheck = parse_datetime_strict(str_replace('T', ' ', $nextCheckRaw));
                    if ($dtCheck === null) {
                        $validInput = false;
                        $flashMessage = 'Thời gian hẹn kiểm tra tiếp theo không hợp lệ.';
                        $flashType = 'error';
                    } else {
                        $nextCheckFormatted = $dtCheck->format('Y-m-d H:i:s');
                    }
                }

                $targetUser = null;
                if ($validInput && $assigneeId > 0) {
                    $uStmt = $pdo->prepare('SELECT id, full_name FROM users WHERE id = :id AND is_active = 1 LIMIT 1');
                    $uStmt->execute([':id' => $assigneeId]);
                    $targetUser = $uStmt->fetch() ?: null;
                    if (!$targetUser) {
                        $validInput = false;
                        $flashMessage = 'Người phụ trách được chọn không tồn tại.';
                        $flashType = 'error';
                    }
                } elseif ($validInput) {
                    $validInput = false;
                    $flashMessage = 'Vui lòng chọn người phụ trách.';
                    $flashType = 'error';
                }

                if ($validInput && $targetUser) {
                    $oldAssigneeName = $order['assignee_name'] ?: 'Chưa phân công';
                    $logNote = $note !== ''
                        ? $note
                        : sprintf('Phân công từ [%s] sang [%s].', $oldAssigneeName, $targetUser['full_name']);

                    $pdo->beginTransaction();
                    try {
                        $upd = $pdo->prepare('UPDATE orders SET assigned_to = :assigned_to WHERE id = :id');
                        $upd->execute([
                            ':assigned_to' => (int) $targetUser['id'],
                            ':id' => $orderId,
                        ]);

                        $logStmt = $pdo->prepare(
                            'INSERT INTO order_logs (order_id, actor_id, action_type, assigned_to_id, next_check_at, note)
                             VALUES (:order_id, :actor_id, "assign", :assigned_to_id, :next_check_at, :note)'
                        );
                        $logStmt->execute([
                            ':order_id' => $orderId,
                            ':actor_id' => (int) $user['id'],
                            ':assigned_to_id' => (int) $targetUser['id'],
                            ':next_check_at' => $nextCheckFormatted,
                            ':note' => $logNote,
                        ]);

                        $pdo->commit();
                        $flashMessage = 'Đã phân công cho ' . $targetUser['full_name'] . ' và lưu lịch sử phân công.';
                        $flashType = 'success';
                    } catch (Throwable $e) {
                        $pdo->rollBack();
                        $flashMessage = 'Lỗi lưu phân công: ' . $e->getMessage();
                        $flashType = 'error';
                    }
                }
            }
        }

        // 2. Thêm ghi chú xử lý & lịch kiểm tra tiếp theo
        elseif ($action === 'add_note') {
            $note = trim((string) ($_POST['note'] ?? ''));
            $nextCheckRaw = trim((string) ($_POST['next_check_at'] ?? ''));
            $nextCheckFormatted = null;

            if ($note === '') {
                $flashMessage = 'Vui lòng nhập nội dung ghi chú xử lý.';
                $flashType = 'error';
            } else {
                $validDate = true;
                if ($nextCheckRaw !== '') {
                    $dtCheck = parse_datetime_strict(str_replace('T', ' ', $nextCheckRaw));
                    if ($dtCheck === null) {
                        $validDate = false;
                        $flashMessage = 'Lịch kiểm tra tiếp theo không đúng định dạng.';
                        $flashType = 'error';
                    } else {
                        $nextCheckFormatted = $dtCheck->format('Y-m-d H:i:s');
                    }
                }

                if ($validDate) {
                    $logStmt = $pdo->prepare(
                        'INSERT INTO order_logs (order_id, actor_id, action_type, assigned_to_id, next_check_at, note)
                         VALUES (:order_id, :actor_id, "note", :assigned_to_id, :next_check_at, :note)'
                    );
                    $logStmt->execute([
                        ':order_id' => $orderId,
                        ':actor_id' => (int) $user['id'],
                        ':assigned_to_id' => $order['assigned_to'] ? (int) $order['assigned_to'] : null,
                        ':next_check_at' => $nextCheckFormatted,
                        ':note' => $note,
                    ]);
                    $flashMessage = 'Đã lưu ghi chú xử lý vào lịch sử đơn hàng.';
                    $flashType = 'success';
                }
            }
        }

        // 3. Cập nhật trạng thái giao hàng (tính đúng hạn/trễ theo NGÀY)
        elseif ($action === 'update_status') {
            $newStatus = (string) ($_POST['delivery_status'] ?? '');
            $deliveredRaw = trim((string) ($_POST['delivered_at'] ?? ''));
            $statusNote = trim((string) ($_POST['status_note'] ?? ''));

            if (!in_array($newStatus, ['shipping', 'delivered', 'canceled'], true)) {
                $flashMessage = 'Trạng thái giao hàng không hợp lệ.';
                $flashType = 'error';
            } else {
                $deliveredFormatted = null;
                $isLate = null;
                $valid = true;

                if ($newStatus === 'delivered') {
                    if ($deliveredRaw === '') {
                        $deliveredDt = new DateTimeImmutable('now');
                    } else {
                        $deliveredDt = parse_datetime_strict(str_replace('T', ' ', $deliveredRaw));
                    }

                    if ($deliveredDt === null) {
                        $valid = false;
                        $flashMessage = 'Ngày giờ giao thực tế không hợp lệ.';
                        $flashType = 'error';
                    } else {
                        $purchasedDay = (new DateTimeImmutable((string) $order['purchased_at']))->setTime(0, 0, 0);
                        $deliveredDay = $deliveredDt->setTime(0, 0, 0);
                        if ($deliveredDay < $purchasedDay) {
                            $valid = false;
                            $flashMessage = 'Ngày giao thực tế không thể sớm hơn ngày đặt hàng (' . $purchasedDay->format('Y-m-d') . ').';
                            $flashType = 'error';
                        } else {
                            $promisedDay = new DateTimeImmutable((string) $order['promised_date']);
                            $deliveredFormatted = $deliveredDt->format('Y-m-d H:i:s');
                            // Quy tắc đề 24: so sánh theo NGÀY (<= hạn giao: đúng hạn; > hạn giao: trễ)
                            $isLate = ($deliveredDay > $promisedDay) ? 1 : 0;
                        }
                    }
                }

                if ($valid) {
                    $outcomeText = match (true) {
                        $newStatus === 'delivered' && $isLate === 0 => 'Đúng hạn (giao ngày ' . substr((string) $deliveredFormatted, 0, 10) . ' <= hạn ' . $order['promised_date'] . ')',
                        $newStatus === 'delivered' && $isLate === 1 => 'Giao trễ (giao ngày ' . substr((string) $deliveredFormatted, 0, 10) . ' > hạn ' . $order['promised_date'] . ')',
                        $newStatus === 'canceled' => 'Đã hủy đơn',
                        default => 'Đang giao hàng',
                    };

                    $fullNote = 'Cập nhật trạng thái sang [' . delivery_status_label($newStatus) . '] - ' . $outcomeText . '.';
                    if ($statusNote !== '') {
                        $fullNote .= ' Ghi chú: ' . $statusNote;
                    }

                    $pdo->beginTransaction();
                    try {
                        $upd = $pdo->prepare(
                            'UPDATE orders
                             SET delivery_status = :status,
                                 delivered_at = :delivered_at,
                                 is_late = :is_late
                             WHERE id = :id'
                        );
                        $upd->execute([
                            ':status' => $newStatus,
                            ':delivered_at' => $deliveredFormatted,
                            ':is_late' => $isLate,
                            ':id' => $orderId,
                        ]);

                        $logStmt = $pdo->prepare(
                            'INSERT INTO order_logs (order_id, actor_id, action_type, assigned_to_id, note)
                             VALUES (:order_id, :actor_id, "status_change", :assigned_to_id, :note)'
                        );
                        $logStmt->execute([
                            ':order_id' => $orderId,
                            ':actor_id' => (int) $user['id'],
                            ':assigned_to_id' => $order['assigned_to'] ? (int) $order['assigned_to'] : null,
                            ':note' => $fullNote,
                        ]);

                        $pdo->commit();
                        $flashMessage = 'Đã cập nhật trạng thái đơn: ' . $outcomeText . '.';
                        $flashType = 'success';
                    } catch (Throwable $e) {
                        $pdo->rollBack();
                        $flashMessage = 'Lỗi cập nhật trạng thái: ' . $e->getMessage();
                        $flashType = 'error';
                    }
                }
            }
        }

        // 4. Chấm lại điểm nguy cơ ML
        elseif ($action === 'retry_score') {
            $res = score_single_order($orderId, (int) $user['id'], true);
            if ($res['ok']) {
                $flashMessage = 'Đã chấm lại điểm nguy cơ thành công.';
                $flashType = 'success';
            } else {
                $flashMessage = 'Chấm lại thất bại: ' . (string) $res['error'];
                $flashType = 'error';
            }
        }

        // Nạp lại thông tin mới nhất sau POST
        $order = fetch_order_by_id($pdo, $orderId) ?: $order;
    }
}

$itemsStmt = $pdo->prepare('SELECT * FROM order_items WHERE order_id = :id ORDER BY item_seq ASC, id ASC');
$itemsStmt->execute([':id' => $orderId]);
$items = $itemsStmt->fetchAll();

$logsStmt = $pdo->prepare(
    'SELECT l.*, actor.full_name AS actor_name, actor.role AS actor_role, assignee.full_name AS assigned_name
     FROM order_logs l
     JOIN users actor ON actor.id = l.actor_id
     LEFT JOIN users assignee ON assignee.id = l.assigned_to_id
     WHERE l.order_id = :id
     ORDER BY l.created_at DESC, l.id DESC'
);
$logsStmt->execute([':id' => $orderId]);
$logs = $logsStmt->fetchAll();

$allUsers = $pdo->query(
    'SELECT id, full_name, role FROM users WHERE is_active = 1 ORDER BY role ASC, full_name ASC'
)->fetchAll();

$mlStatus = ml_health();
$overdue = compute_overdue_info($order);
$scorePct = $order['risk_score'] !== null ? min(100, max(0, ((float) $order['risk_score']) * 100)) : 0;
$barWidth = max(6, min(100, $scorePct * 3));

$defaultDeliveredValue = $order['delivered_at']
    ? str_replace(' ', 'T', substr((string) $order['delivered_at'], 0, 16))
    : date('Y-m-d\TH:i');

function log_action_badge(string $type): array
{
    return match ($type) {
        'assign' => ['Phân công', 'badge-info'],
        'status_change' => ['Trạng thái giao', 'badge-medium'],
        'retry_score' => ['Chấm lại ML', 'badge-low'],
        default => ['Ghi chú', 'badge-neutral'],
    };
}

$activeNav = str_starts_with($returnTo, '/orders.php') ? 'orders' : 'watchlist';
render_header('Chi tiết đơn ' . $order['order_code'], $activeNav, $mlStatus);
?>
<div class="page-header">
  <div>
    <h1 class="page-title">Đơn hàng <?= e($order['order_code']) ?></h1>
    <p class="page-subtitle">
      Quản lý phân công, ghi chú theo dõi và cập nhật kết quả giao hàng thực tế.
    </p>
  </div>
  <a class="btn btn-secondary" href="<?= e($returnTo) ?>">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
      <line x1="19" y1="12" x2="5" y2="12"/>
      <polyline points="12 19 5 12 12 5"/>
    </svg>
    <span>Quay lại danh sách</span>
  </a>
</div>

<?php if ($flashMessage !== ''): ?>
  <div class="alert alert-<?= e($flashType) ?>" role="status"><?= e($flashMessage) ?></div>
<?php endif; ?>

<div class="detail-grid">
  <div>
    <section class="card">
      <div class="card-header">
        <h2 class="card-title">Thông tin đơn hàng &amp; dự báo nguy cơ</h2>
        <div style="display:flex;flex-wrap:wrap;gap:0.4rem;">
          <span class="badge badge-info"><?= e(delivery_status_label((string) $order['delivery_status'])) ?></span>
          <?php if ($order['delivery_status'] === 'shipping'): ?>
            <span class="badge <?= $overdue['is_overdue'] ? 'badge-overdue' : 'badge-neutral' ?>">
              <?= e($overdue['label']) ?>
            </span>
          <?php elseif ($order['delivery_status'] === 'delivered'): ?>
            <?php if ((int) $order['is_late'] === 1): ?>
              <span class="badge badge-danger">Thực tế: Giao trễ</span>
            <?php else: ?>
              <span class="badge badge-success">Thực tế: Đúng hạn</span>
            <?php endif; ?>
          <?php else: ?>
            <span class="badge badge-neutral">Đơn đã hủy</span>
          <?php endif; ?>
        </div>
      </div>

      <div class="info-grid">
        <div>
          <div class="info-item-label">Thời điểm đặt hàng</div>
          <div class="info-item-value num"><?= e($order['purchased_at']) ?></div>
        </div>
        <div>
          <div class="info-item-label">Ngày hẹn giao (Cam kết)</div>
          <div class="info-item-value num"><?= e($order['promised_date']) ?> (<?= (int) $order['promised_days'] ?> ngày)</div>
        </div>
        <div>
          <div class="info-item-label">Tổng giá trị / Phí ship</div>
          <div class="info-item-value num">
            <?= number_format((float) $order['total_price'], 2) ?> · Ship: <?= number_format((float) $order['total_freight'], 2) ?>
          </div>
        </div>
        <div>
          <div class="info-item-label">Người phụ trách hiện tại</div>
          <div class="info-item-value">
            <?= $order['assignee_name'] ? e($order['assignee_name']) : '<span class="text-muted">Chưa phân công</span>' ?>
          </div>
        </div>
        <div>
          <div class="info-item-label">Thời điểm giao thực tế</div>
          <div class="info-item-value num">
            <?= $order['delivered_at'] ? e($order['delivered_at']) : '<span class="text-muted">Chưa giao</span>' ?>
          </div>
        </div>
        <div>
          <div class="info-item-label">Đánh giá nguy cơ (ML)</div>
          <div class="info-item-value">
            <?php if ($order['scoring_status'] === 'scored' && $order['risk_score'] !== null): ?>
              <span class="badge badge-<?= e($order['risk_level'] ?? 'low') ?> num">
                <?= e(risk_level_label($order['risk_level'])) ?> · <?= number_format($scorePct, 1) ?>%
              </span>
              <div class="risk-meter" aria-hidden="true">
                <div class="risk-meter-fill <?= e($order['risk_level'] ?? 'low') ?>" style="width:<?= number_format($barWidth, 1) ?>%;"></div>
              </div>
              <?php if (!empty($order['risk_reasons'])): ?>
                <div class="text-muted" style="margin-top:0.3rem;"><?= e($order['risk_reasons']) ?></div>
              <?php endif; ?>
            <?php else: ?>
              <span class="badge badge-failed">Chưa chấm điểm</span>
              <?php if (!empty($order['scoring_error'])): ?>
                <div class="text-muted" style="color:#92400e;margin-top:0.25rem;"><?= e($order['scoring_error']) ?></div>
              <?php endif; ?>
              <?php if ($order['delivery_status'] === 'shipping'): ?>
                <form method="post" action="/order_detail.php?id=<?= $orderId ?>&return_to=<?= urlencode($returnTo) ?>" style="margin-top:0.45rem;">
                  <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                  <input type="hidden" name="action" value="retry_score">
                  <button class="btn btn-warning btn-sm" type="submit">Thử chấm lại điểm ML</button>
                </form>
              <?php endif; ?>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </section>

    <section class="card">
      <div class="card-header">
        <h2 class="card-title">Chi tiết mặt hàng (<span class="num"><?= count($items) ?></span>)</h2>
      </div>
      <div class="table-wrap">
        <table style="min-width:480px;">
          <thead>
            <tr>
              <th>STT</th>
              <th>Mã sản phẩm</th>
              <th>Đơn giá</th>
              <th>Phí vận chuyển</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($items as $item): ?>
              <tr class="num">
                <td><?= (int) $item['item_seq'] ?></td>
                <td><strong><?= e($item['product_code']) ?></strong></td>
                <td><?= number_format((float) $item['price'], 2) ?></td>
                <td><?= number_format((float) $item['freight_value'], 2) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </section>

    <section class="card">
      <div class="card-header">
        <h2 class="card-title">Lịch sử phân công &amp; xử lý (<span class="num"><?= count($logs) ?></span>)</h2>
        <span class="text-muted">Mọi thay đổi đều được lưu giữ, không ghi đè</span>
      </div>

      <?php if (empty($logs)): ?>
        <div class="empty-state" style="padding:1.5rem 1rem;">
          <strong>Chưa có lịch sử xử lý</strong>
          Các lần phân công, ghi chú theo dõi và cập nhật trạng thái giao sẽ hiển thị tại đây.
        </div>
      <?php else: ?>
        <ul class="timeline">
          <?php foreach ($logs as $log): ?>
            <?php [$badgeLabel, $badgeClass] = log_action_badge((string) $log['action_type']); ?>
            <li class="timeline-item">
              <div class="timeline-head">
                <div style="display:flex;align-items:center;gap:0.5rem;flex-wrap:wrap;">
                  <span class="badge <?= e($badgeClass) ?>"><?= e($badgeLabel) ?></span>
                  <strong><?= e($log['actor_name']) ?></strong>
                  <span class="text-muted">(<?= $log['actor_role'] === 'leader' ? 'Trưởng nhóm' : 'Nhân viên' ?>)</span>
                </div>
                <span class="text-muted num"><?= e($log['created_at']) ?></span>
              </div>
              <?php if (!empty($log['assigned_name']) && $log['action_type'] === 'assign'): ?>
                <div class="text-muted" style="margin-bottom:0.2rem;">
                  Người được giao: <strong style="color:var(--text);"><?= e($log['assigned_name']) ?></strong>
                </div>
              <?php endif; ?>
              <?php if (!empty($log['next_check_at'])): ?>
                <div class="text-muted num" style="margin-bottom:0.2rem;">
                  Hẹn kiểm tra tiếp theo: <strong style="color:var(--primary);"><?= e($log['next_check_at']) ?></strong>
                </div>
              <?php endif; ?>
              <p class="timeline-note"><?= e($log['note']) ?></p>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </section>
  </div>

  <div>
    <section class="card">
      <div class="card-header">
        <h2 class="card-title">Cập nhật trạng thái giao hàng</h2>
      </div>
      <form method="post" action="/order_detail.php?id=<?= $orderId ?>&return_to=<?= urlencode($returnTo) ?>">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="update_status">
        <input type="hidden" name="return_to" value="<?= e($returnTo) ?>">

        <div class="form-group">
          <label for="delivery_status">Trạng thái mới</label>
          <select id="delivery_status" name="delivery_status" onchange="toggleDeliveredField()">
            <option value="shipping" <?= $order['delivery_status'] === 'shipping' ? 'selected' : '' ?>>Đang giao</option>
            <option value="delivered" <?= $order['delivery_status'] === 'delivered' ? 'selected' : '' ?>>Đã giao</option>
            <option value="canceled" <?= $order['delivery_status'] === 'canceled' ? 'selected' : '' ?>>Đã hủy</option>
          </select>
        </div>

        <div class="form-group" id="deliveredAtGroup">
          <label for="delivered_at">Thời điểm giao thực tế</label>
          <input id="delivered_at" name="delivered_at" type="datetime-local" value="<?= e($defaultDeliveredValue) ?>">
          <div class="text-muted" style="margin-top:0.25rem;">
            Hạn giao: <strong class="num"><?= e($order['promised_date']) ?></strong>. Giao cùng ngày hạn vẫn tính Đúng hạn; qua ngày hôm sau tính Giao trễ.
          </div>
        </div>

        <div class="form-group">
          <label for="status_note">Ghi chú cập nhật (tùy chọn)</label>
          <input id="status_note" name="status_note" type="text" placeholder="Ví dụ: Khách đã ký nhận / Khách yêu cầu hủy...">
        </div>

        <button class="btn" type="submit" style="width:100%;">Lưu trạng thái giao hàng</button>
      </form>
    </section>

    <?php if ($user['role'] === 'leader'): ?>
      <section class="card">
        <div class="card-header">
          <h2 class="card-title">Phân công người xử lý</h2>
          <span class="badge badge-info">Quyền Trưởng nhóm</span>
        </div>
        <form method="post" action="/order_detail.php?id=<?= $orderId ?>&return_to=<?= urlencode($returnTo) ?>">
          <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="assign">
          <input type="hidden" name="return_to" value="<?= e($returnTo) ?>">

          <div class="form-group">
            <label for="assigned_to">Chọn người phụ trách</label>
            <select id="assigned_to" name="assigned_to" required>
              <option value="">-- Chọn nhân sự --</option>
              <?php foreach ($allUsers as $u): ?>
                <option value="<?= (int) $u['id'] ?>" <?= (int) ($order['assigned_to'] ?? 0) === (int) $u['id'] ? 'selected' : '' ?>>
                  <?= e($u['full_name']) ?> (<?= $u['role'] === 'leader' ? 'Trưởng nhóm' : 'Nhân viên' ?>)
                </option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="form-group">
            <label for="assign_next_check">Hẹn kiểm tra tiếp theo (tùy chọn)</label>
            <input id="assign_next_check" name="next_check_at" type="datetime-local">
          </div>

          <div class="form-group">
            <label for="assign_note">Ghi chú giao việc (tùy chọn)</label>
            <textarea id="assign_note" name="note" rows="2" placeholder="Ví dụ: Gọi đối tác vận chuyển kiểm tra tiến độ trước 17h..."></textarea>
          </div>

          <button class="btn" type="submit" style="width:100%;">Lưu phân công</button>
        </form>
      </section>
    <?php else: ?>
      <section class="card">
        <div class="card-header">
          <h2 class="card-title">Phân công xử lý</h2>
          <span class="badge badge-neutral">Chỉ xem</span>
        </div>
        <p class="text-muted" style="margin:0;">
          Bạn đang đăng nhập với vai trò <strong>Nhân viên vận hành</strong>. Chỉ <strong>Trưởng nhóm</strong> mới có quyền phân công hoặc chuyển người phụ trách.
        </p>
      </section>
    <?php endif; ?>

    <section class="card">
      <div class="card-header">
        <h2 class="card-title">Thêm ghi chú theo dõi</h2>
      </div>
      <form method="post" action="/order_detail.php?id=<?= $orderId ?>&return_to=<?= urlencode($returnTo) ?>">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="add_note">
        <input type="hidden" name="return_to" value="<?= e($returnTo) ?>">

        <div class="form-group">
          <label for="note_content">Nội dung ghi chú</label>
          <textarea id="note_content" name="note" rows="3" required placeholder="Ghi lại kết quả liên hệ kho/bưu tá hoặc phản hồi khách hàng..."></textarea>
        </div>

        <div class="form-group">
          <label for="note_next_check">Lịch kiểm tra tiếp theo (tùy chọn)</label>
          <input id="note_next_check" name="next_check_at" type="datetime-local">
        </div>

        <button class="btn btn-secondary" type="submit" style="width:100%;">Thêm ghi chú</button>
      </form>
    </section>
  </div>
</div>

<script>
  function toggleDeliveredField() {
    var sel = document.getElementById('delivery_status');
    var grp = document.getElementById('deliveredAtGroup');
    if (sel && grp) {
      grp.style.display = sel.value === 'delivered' ? 'block' : 'none';
    }
  }
  toggleDeliveredField();
</script>
<?php
render_footer();