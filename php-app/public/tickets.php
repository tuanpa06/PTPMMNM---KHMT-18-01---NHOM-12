<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/db.php';
require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/ml_client.php';
require_once __DIR__ . '/../views/layout.php';

$user = require_role(['leader', 'staff']);
$mlStatus = ml_health();
$pdo = db();
$flash = '';
$flashType = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_ticket') {
    if (!verify_csrf($_POST['csrf_token'] ?? null)) {
        $flash = 'Phiên biểu mẫu hết hạn (CSRF).';
        $flashType = 'error';
    } else {
        $tid = (int) ($_POST['ticket_id'] ?? 0);
        $newStatus = in_array($_POST['status'] ?? '', ['open', 'in_progress', 'resolved'], true)
            ? (string) $_POST['status'] : 'in_progress';
        $reply = trim((string) ($_POST['staff_reply'] ?? ''));

        $upd = $pdo->prepare(
            'UPDATE support_tickets
             SET status = :st, staff_reply = :rep, handled_by = :uid
             WHERE id = :id'
        );
        $upd->execute([
            ':st'  => $newStatus,
            ':rep' => $reply !== '' ? $reply : null,
            ':uid' => (int) $user['id'],
            ':id'  => $tid,
        ]);
        $flash = 'Đã cập nhật phản hồi yêu cầu hỗ trợ #' . $tid . '.';
    }
}

$filterStatus = (string) ($_GET['status'] ?? '');
$whereSql = '';
$params = [];
if (in_array($filterStatus, ['open', 'in_progress', 'resolved'], true)) {
    $whereSql = 'WHERE t.status = :st';
    $params[':st'] = $filterStatus;
}

$countsRow = $pdo->query(
    "SELECT
        COUNT(*) AS all_cnt,
        SUM(CASE WHEN status = 'open' THEN 1 ELSE 0 END) AS open_cnt,
        SUM(CASE WHEN status = 'in_progress' THEN 1 ELSE 0 END) AS prog_cnt,
        SUM(CASE WHEN status = 'resolved' THEN 1 ELSE 0 END) AS res_cnt
     FROM support_tickets"
)->fetch() ?: [];

$stmt = $pdo->prepare(
    "SELECT t.*, o.order_code, o.promised_date, o.delivery_status,
            c.full_name AS customer_name, c.phone AS customer_phone,
            h.full_name AS handler_name
     FROM support_tickets t
     JOIN orders o ON o.id = t.order_id
     JOIN users c ON c.id = t.customer_id
     LEFT JOIN users h ON h.id = t.handled_by
     {$whereSql}
     ORDER BY FIELD(t.status, 'open', 'in_progress', 'resolved'), t.created_at DESC
     LIMIT 60"
);
$stmt->execute($params);
$tickets = $stmt->fetchAll();

function ticket_type_label(string $type): string
{
    return match ($type) {
        'expedite'       => 'Giục giao gấp',
        'address_change' => 'Đổi thông tin nhận',
        'complaint'      => 'Khiếu nại hành trình',
        default          => 'Yêu cầu khác',
    };
}

render_header('Yêu cầu hỗ trợ', 'tickets', $mlStatus);
?>
<style>
  .tk-head { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 18px; }
  .tk-head h1 { margin: 0 0 2px; font-size: 21px; font-weight: 700; color: #111827; }
  .tk-head p { margin: 0; font-size: 13.5px; color: #6b7280; }
  .tk-tabs { display: flex; gap: 6px; border-bottom: 1px solid #e5e7eb; margin-bottom: 18px; flex-wrap: wrap; }
  .tk-tab { padding: 9px 14px; font-size: 13px; font-weight: 600; color: #6b7280; text-decoration: none; border-bottom: 2px solid transparent; margin-bottom: -1px; }
  .tk-tab:hover { color: #111827; }
  .tk-tab.active { color: #1d4ed8; border-bottom-color: #1d4ed8; }
  .tk-list { display: flex; flex-direction: column; gap: 14px; }
  .tk-card { background: #fff; border: 1px solid #e5e7eb; border-radius: 8px; padding: 16px 18px; }
  .tk-card-top { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; flex-wrap: wrap; padding-bottom: 12px; border-bottom: 1px solid #f3f4f6; margin-bottom: 12px; }
  .tk-badge { display: inline-block; padding: 2px 8px; border-radius: 4px; font-size: 12px; font-weight: 600; }
  .tk-grid { display: grid; grid-template-columns: 1.2fr 1fr; gap: 18px; }
  @media (max-width: 860px) { .tk-grid { grid-template-columns: 1fr; } }
  .tk-input, .tk-select { width: 100%; padding: 8px 10px; border: 1px solid #d1d5db; border-radius: 6px; font-size: 13px; font-family: inherit; box-sizing: border-box; background: #fff; }
  .tk-btn { display: inline-flex; align-items: center; gap: 6px; padding: 7px 13px; border-radius: 6px; font-size: 13px; font-weight: 600; cursor: pointer; border: 1px solid #1d4ed8; background: #1d4ed8; color: #fff; }
  .tk-btn:hover { background: #1e40af; }
  .tk-notice { padding: 10px 14px; border-radius: 6px; margin-bottom: 16px; font-size: 13px; border: 1px solid; }
</style>

<div class="tk-head">
  <div>
    <h1>Yêu cầu hỗ trợ khách hàng</h1>
    <p>Tiếp nhận và phản hồi yêu cầu giục giao, thay đổi thông tin nhận từ cổng khách hàng</p>
  </div>
</div>

<?php if ($flash !== ''): ?>
  <div class="tk-notice" style="<?= $flashType === 'success' ? 'background:#f0fdf4; border-color:#bbf7d0; color:#166534;' : 'background:#fef2f2; border-color:#fecaca; color:#991b1b;' ?>">
    <?= e($flash) ?>
  </div>
<?php endif; ?>

<div class="tk-tabs">
  <a href="/tickets.php" class="tk-tab <?= $filterStatus === '' ? 'active' : '' ?>">Tất cả (<?= (int) ($countsRow['all_cnt'] ?? 0) ?>)</a>
  <a href="/tickets.php?status=open" class="tk-tab <?= $filterStatus === 'open' ? 'active' : '' ?>">Mới tiếp nhận (<?= (int) ($countsRow['open_cnt'] ?? 0) ?>)</a>
  <a href="/tickets.php?status=in_progress" class="tk-tab <?= $filterStatus === 'in_progress' ? 'active' : '' ?>">Đang xử lý (<?= (int) ($countsRow['prog_cnt'] ?? 0) ?>)</a>
  <a href="/tickets.php?status=resolved" class="tk-tab <?= $filterStatus === 'resolved' ? 'active' : '' ?>">Đã phản hồi (<?= (int) ($countsRow['res_cnt'] ?? 0) ?>)</a>
</div>

<?php if (empty($tickets)): ?>
  <div class="tk-card" style="text-align:center; color:#6b7280; padding:28px;">Không có yêu cầu hỗ trợ nào trong mục này.</div>
<?php else: ?>
  <div class="tk-list">
    <?php foreach ($tickets as $t):
      $stMap = [
        'open'        => ['Mới tiếp nhận', '#fef2f2', '#b91c1c'],
        'in_progress' => ['Đang xử lý', '#fffbeb', '#b45309'],
        'resolved'    => ['Đã phản hồi', '#f0fdf4', '#15803d'],
      ];
      [$sl, $sb, $sc] = $stMap[$t['status']] ?? ['Mới', '#f3f4f6', '#374151'];
    ?>
      <div class="tk-card">
        <div class="tk-card-top">
          <div>
            <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
              <strong style="font-size:15px; color:#111827;">#<?= (int) $t['id'] ?> — <?= e($t['subject']) ?></strong>
              <span class="tk-badge" style="background:#f3f4f6; color:#374151;"><?= e(ticket_type_label((string) $t['ticket_type'])) ?></span>
              <span class="tk-badge" style="background:<?= $sb ?>; color:<?= $sc ?>;"><?= e($sl) ?></span>
            </div>
            <div style="font-size:12.5px; color:#6b7280; margin-top:4px;">
              Vận đơn: <a href="/order_detail.php?id=<?= (int) $t['order_id'] ?>" style="color:#1d4ed8; font-weight:600; text-decoration:none;"><?= e($t['order_code']) ?></a>
              (Hạn <?= e($t['promised_date']) ?>) · Khách hàng: <strong><?= e($t['customer_name']) ?></strong>
              <?= $t['customer_phone'] ? ' (' . e($t['customer_phone']) . ')' : '' ?>
              · Gửi lúc <?= e((string) $t['created_at']) ?>
            </div>
          </div>
          <a href="/order_detail.php?id=<?= (int) $t['order_id'] ?>" style="font-size:12.5px; font-weight:600; color:#1d4ed8; text-decoration:none; display:inline-flex; align-items:center; gap:4px;">
            <span>Mở vận đơn</span>
            <span class="material-symbols-outlined" style="font-size:16px;">open_in_new</span>
          </a>
        </div>

        <div class="tk-grid">
          <div>
            <div style="font-size:12px; font-weight:600; color:#6b7280; text-transform:uppercase; margin-bottom:4px;">Nội dung khách hàng gửi</div>
            <div style="font-size:13.5px; color:#1f2937; background:#f9fafb; border:1px solid #f3f4f6; border-radius:6px; padding:10px 12px;">
              <?= nl2br(e($t['message'])) ?>
            </div>
            <?php if ($t['handler_name']): ?>
              <div style="font-size:12px; color:#6b7280; margin-top:8px;">
                Người xử lý gần nhất: <strong><?= e($t['handler_name']) ?></strong> (<?= e((string) $t['updated_at']) ?>)
              </div>
            <?php endif; ?>
          </div>

          <form method="post">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="update_ticket">
            <input type="hidden" name="ticket_id" value="<?= (int) $t['id'] ?>">

            <div style="margin-bottom:8px;">
              <label style="display:block; font-size:12px; font-weight:600; color:#374151; margin-bottom:4px;">Nội dung phản hồi cho khách hàng</label>
              <textarea name="staff_reply" rows="2" class="tk-input" placeholder="Nhập thông tin xử lý hoặc lịch phát dự kiến..."><?= e($t['staff_reply'] ?? '') ?></textarea>
            </div>

            <div style="display:flex; gap:8px; align-items:center;">
              <select name="status" class="tk-select" style="flex:1;">
                <option value="open" <?= $t['status'] === 'open' ? 'selected' : '' ?>>Mới tiếp nhận</option>
                <option value="in_progress" <?= $t['status'] === 'in_progress' ? 'selected' : '' ?>>Đang xử lý</option>
                <option value="resolved" <?= $t['status'] === 'resolved' ? 'selected' : '' ?>>Đã phản hồi xong</option>
              </select>
              <button type="submit" class="tk-btn">
                <span class="material-symbols-outlined" style="font-size:16px;">send</span>
                <span>Cập nhật</span>
              </button>
            </div>
          </form>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
<?php render_footer(); ?>
