<?php
declare(strict_types=1);

require_once __DIR__ . '/../views/portal_layout.php';

$user = require_role(['customer', 'leader', 'staff']);
$pdo = db();
$flash = isset($_GET['welcome']) ? 'Đăng ký tài khoản thành công. Bạn có thể tạo vận đơn mới ngay bây giờ.' : '';
$flashType = 'success';

// Xu ly gui yeu cau ho tro / giuc giao
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create_ticket') {
    if (!verify_csrf($_POST['csrf_token'] ?? null)) {
        $flash = 'Phiên biểu mẫu hết hạn (CSRF).';
        $flashType = 'error';
    } else {
        $orderId = (int) ($_POST['order_id'] ?? 0);
        $ticketType = in_array($_POST['ticket_type'] ?? '', ['expedite', 'address_change', 'complaint', 'other'], true)
            ? (string) $_POST['ticket_type'] : 'expedite';
        $subject = trim((string) ($_POST['subject'] ?? ''));
        $message = trim((string) ($_POST['message'] ?? ''));

        $chk = $pdo->prepare('SELECT id, customer_id FROM orders WHERE id = :id');
        $chk->execute([':id' => $orderId]);
        $ordRow = $chk->fetch();

        if (!$ordRow || ($user['role'] === 'customer' && (int) $ordRow['customer_id'] !== (int) $user['id'])) {
            $flash = 'Không tìm thấy vận đơn hợp lệ thuộc tài khoản của bạn.';
            $flashType = 'error';
        } elseif ($subject === '' || $message === '') {
            $flash = 'Vui lòng nhập tiêu đề và nội dung yêu cầu hỗ trợ.';
            $flashType = 'error';
        } else {
            $ins = $pdo->prepare(
                "INSERT INTO support_tickets (order_id, customer_id, ticket_type, subject, message, status)
                 VALUES (:oid, :cid, :ttype, :subj, :msg, 'open')"
            );
            $ins->execute([
                ':oid'   => $orderId,
                ':cid'   => (int) $user['id'],
                ':ttype' => $ticketType,
                ':subj'  => $subject,
                ':msg'   => $message,
            ]);
            $flash = 'Đã gửi yêu cầu hỗ trợ đến bộ phận điều phối vận hành.';
        }
    }
}

$q = trim((string) ($_GET['q'] ?? ''));
$status = (string) ($_GET['status'] ?? '');

$where = [];
$params = [];
if ($user['role'] === 'customer') {
    $where[] = 'customer_id = :cid';
    $params[':cid'] = (int) $user['id'];
} else {
    $where[] = 'customer_id IS NOT NULL';
}
if ($q !== '') {
    $where[] = '(order_code LIKE :q OR receiver_name LIKE :q)';
    $params[':q'] = '%' . $q . '%';
}
if (in_array($status, ['shipping', 'delivered', 'canceled'], true)) {
    $where[] = 'delivery_status = :st';
    $params[':st'] = $status;
}

$whereSql = implode(' AND ', $where);
$stmt = $pdo->prepare(
    "SELECT id, order_code, receiver_name, receiver_phone, receiver_address,
            service_type, purchased_at, promised_date, total_freight,
            delivery_status, current_stage, delivered_at
     FROM orders
     WHERE {$whereSql}
     ORDER BY id DESC
     LIMIT 60"
);
$stmt->execute($params);
$orders = $stmt->fetchAll();

// Thong ke nhanh
$statWhere = $user['role'] === 'customer' ? 'customer_id = :cid' : 'customer_id IS NOT NULL';
$statStmt = $pdo->prepare(
    "SELECT
        COUNT(*) AS total_cnt,
        SUM(CASE WHEN delivery_status = 'shipping' THEN 1 ELSE 0 END) AS shipping_cnt,
        SUM(CASE WHEN delivery_status = 'delivered' THEN 1 ELSE 0 END) AS delivered_cnt,
        SUM(CASE WHEN delivery_status = 'canceled' THEN 1 ELSE 0 END) AS canceled_cnt
     FROM orders WHERE {$statWhere}"
);
$statStmt->execute($user['role'] === 'customer' ? [':cid' => (int) $user['id']] : []);
$stats = $statStmt->fetch() ?: [];

// Lich su yeu cau ho tro cua khach
$tStmt = $pdo->prepare(
    "SELECT t.*, o.order_code
     FROM support_tickets t
     JOIN orders o ON o.id = t.order_id
     WHERE " . ($user['role'] === 'customer' ? 't.customer_id = :cid' : '1=1') . "
     ORDER BY t.created_at DESC
     LIMIT 15"
);
$tStmt->execute($user['role'] === 'customer' ? [':cid' => (int) $user['id']] : []);
$tickets = $tStmt->fetchAll();

render_portal_header('Đơn hàng của tôi', 'customer_orders');
?>
<style>
  .co-kpi-row { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; margin-bottom: 18px; }
  @media (max-width: 820px) { .co-kpi-row { grid-template-columns: repeat(2, 1fr); } }
  .co-kpi { background: #fff; border: 1px solid #e5e7eb; border-radius: 8px; padding: 14px 16px; }
  .co-kpi span { font-size: 12.5px; color: #6b7280; }
  .co-kpi strong { display: block; font-size: 24px; color: #111827; margin-top: 4px; }
  .co-filter { display: flex; gap: 10px; flex-wrap: wrap; margin-bottom: 16px; }
  .co-tbl { width: 100%; border-collapse: collapse; font-size: 13px; }
  .co-tbl th { text-align: left; padding: 9px 8px; background: #f9fafb; border-bottom: 1px solid #e5e7eb; color: #6b7280; font-size: 11.5px; text-transform: uppercase; }
  .co-tbl td { padding: 11px 8px; border-bottom: 1px solid #f3f4f6; vertical-align: middle; }
  .co-tag { display: inline-block; padding: 2px 8px; border-radius: 4px; font-size: 12px; font-weight: 600; }
  .modal-backdrop { position: fixed; inset: 0; background: rgba(15,23,42,.45); display: none; align-items: center; justify-content: center; z-index: 60; padding: 16px; }
  .modal-backdrop.open { display: flex; }
  .modal-box { background: #fff; border-radius: 8px; max-width: 480px; width: 100%; padding: 20px 22px; border: 1px solid #e5e7eb; }
</style>

<div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; margin-bottom:18px;">
  <div>
    <h1 style="margin:0 0 2px; font-size:21px; color:#111827;">Quản lý vận đơn khách hàng</h1>
    <p style="margin:0; font-size:13.5px; color:#6b7280;">Theo dõi trạng thái giao nhận, in phiếu gửi và gửi yêu cầu hỗ trợ trực tiếp cho bộ phận điều phối.</p>
  </div>
  <div style="display:flex; gap:8px;">
    <a href="/create_order.php" class="pt-btn pt-btn-primary">
      <span class="material-symbols-outlined">add_box</span>
      <span>Tạo vận đơn mới</span>
    </a>
    <a href="/portal.php#tracking" class="pt-btn">
      <span class="material-symbols-outlined">search</span>
      <span>Tra cứu nhanh</span>
    </a>
  </div>
</div>

<?php if ($flash !== ''): ?>
  <div style="padding:10px 14px; border-radius:6px; margin-bottom:16px; font-size:13.5px; border:1px solid; <?= $flashType === 'success' ? 'background:#f0fdf4; border-color:#bbf7d0; color:#166534;' : 'background:#fef2f2; border-color:#fecaca; color:#991b1b;' ?>">
    <?= e($flash) ?>
  </div>
<?php endif; ?>

<div class="co-kpi-row">
  <div class="co-kpi"><span>Tổng vận đơn</span><strong><?= (int) ($stats['total_cnt'] ?? 0) ?></strong></div>
  <div class="co-kpi"><span>Đang vận chuyển</span><strong style="color:#1d4ed8;"><?= (int) ($stats['shipping_cnt'] ?? 0) ?></strong></div>
  <div class="co-kpi"><span>Giao thành công</span><strong style="color:#15803d;"><?= (int) ($stats['delivered_cnt'] ?? 0) ?></strong></div>
  <div class="co-kpi"><span>Đã hủy</span><strong style="color:#6b7280;"><?= (int) ($stats['canceled_cnt'] ?? 0) ?></strong></div>
</div>

<div class="pt-panel" style="margin-bottom:20px;">
  <form method="get" class="co-filter">
    <input type="text" name="q" value="<?= e($q) ?>" placeholder="Tìm theo mã vận đơn hoặc người nhận..." style="flex:1; min-width:220px; padding:8px 10px; border:1px solid #d1d5db; border-radius:6px; font-size:13.5px;">
    <select name="status" style="padding:8px 10px; border:1px solid #d1d5db; border-radius:6px; font-size:13.5px; background:#fff;">
      <option value="">Tất cả trạng thái</option>
      <option value="shipping" <?= $status === 'shipping' ? 'selected' : '' ?>>Đang vận chuyển</option>
      <option value="delivered" <?= $status === 'delivered' ? 'selected' : '' ?>>Đã giao hàng</option>
      <option value="canceled" <?= $status === 'canceled' ? 'selected' : '' ?>>Đã hủy</option>
    </select>
    <button type="submit" class="pt-btn pt-btn-primary">Lọc</button>
    <a href="/customer_orders.php" class="pt-btn">Đặt lại</a>
  </form>

  <div style="overflow-x:auto;">
    <table class="co-tbl">
      <thead>
        <tr>
          <th>Mã vận đơn</th>
          <th>Người nhận</th>
          <th>Gói dịch vụ</th>
          <th>Hạn giao dự kiến</th>
          <th>Trạng thái</th>
          <th style="text-align:right;">Thao tác</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($orders)): ?>
          <tr><td colspan="6" style="text-align:center; color:#6b7280; padding:24px;">Chưa có vận đơn nào phù hợp.</td></tr>
        <?php else: ?>
          <?php foreach ($orders as $o):
            $stMap = [
              'shipping'  => ['Đang vận chuyển', '#eff6ff', '#1d4ed8'],
              'delivered' => ['Đã giao hàng', '#f0fdf4', '#15803d'],
              'canceled'  => ['Đã hủy', '#f3f4f6', '#4b5563'],
            ];
            [$stLabel, $stBg, $stCol] = $stMap[$o['delivery_status']] ?? ['Đang xử lý', '#f3f4f6', '#374151'];
            $svcLabel = match ($o['service_type']) {
              'express' => 'Hỏa tốc',
              'economy' => 'Tiết kiệm',
              default   => 'Tiêu chuẩn',
            };
          ?>
            <tr>
              <td>
                <strong><?= e($o['order_code']) ?></strong>
                <div style="font-size:11.5px; color:#6b7280;">Tạo lúc <?= e(substr((string) $o['purchased_at'], 0, 16)) ?></div>
              </td>
              <td>
                <div><?= e($o['receiver_name'] ?: 'Chưa cập nhật') ?></div>
                <div style="font-size:11.5px; color:#6b7280;"><?= e($o['receiver_phone'] ?: '') ?></div>
              </td>
              <td><?= e($svcLabel) ?></td>
              <td><?= e($o['promised_date']) ?></td>
              <td><span class="co-tag" style="background:<?= $stBg ?>; color:<?= $stCol ?>;"><?= e($stLabel) ?></span></td>
              <td style="text-align:right; white-space:nowrap;">
                <a href="/portal.php?codes=<?= urlencode((string) $o['order_code']) ?>#tracking" class="pt-btn" style="padding:5px 9px; font-size:12px;">Hành trình</a>
                <a href="/print_bill.php?code=<?= urlencode((string) $o['order_code']) ?>" target="_blank" class="pt-btn" style="padding:5px 9px; font-size:12px;">In phiếu</a>
                <?php if ($o['delivery_status'] === 'shipping'): ?>
                  <button type="button" class="pt-btn" style="padding:5px 9px; font-size:12px; color:#b91c1c; border-color:#fecaca;" onclick="openTicketModal(<?= (int) $o['id'] ?>, '<?= e($o['order_code']) ?>')">Giục giao</button>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- YEU CAU HO TRO DA GUI -->
<div class="pt-panel">
  <h2 style="margin:0 0 12px; font-size:15px; color:#111827;">Lịch sử yêu cầu hỗ trợ / Giục giao</h2>
  <table class="co-tbl">
    <thead>
      <tr>
        <th>Mã đơn</th>
        <th>Tiêu đề &amp; nội dung</th>
        <th>Phản hồi từ điều phối</th>
        <th>Trạng thái</th>
      </tr>
    </thead>
    <tbody>
      <?php if (empty($tickets)): ?>
        <tr><td colspan="4" style="text-align:center; color:#6b7280; padding:18px;">Bạn chưa gửi yêu cầu hỗ trợ nào.</td></tr>
      <?php else: ?>
        <?php foreach ($tickets as $t):
          $tMap = [
            'open'        => ['Đã tiếp nhận', '#fef2f2', '#b91c1c'],
            'in_progress' => ['Đang xử lý', '#fffbeb', '#b45309'],
            'resolved'    => ['Đã phản hồi', '#f0fdf4', '#15803d'],
          ];
          [$tl, $tb, $tc] = $tMap[$t['status']] ?? ['Mới', '#f3f4f6', '#374151'];
        ?>
          <tr>
            <td><strong><?= e($t['order_code']) ?></strong></td>
            <td>
              <div style="font-weight:600;"><?= e($t['subject']) ?></div>
              <div style="font-size:12px; color:#6b7280;"><?= e($t['message']) ?></div>
            </td>
            <td style="font-size:12.5px; color:#374151;"><?= e($t['staff_reply'] ?: 'Đang chờ điều phối viên phản hồi') ?></td>
            <td><span class="co-tag" style="background:<?= $tb ?>; color:<?= $tc ?>;"><?= e($tl) ?></span></td>
          </tr>
        <?php endforeach; ?>
      <?php endif; ?>
    </tbody>
  </table>
</div>

<!-- MODAL GUI YEU CAU HO TRO -->
<div class="modal-backdrop" id="ticketModal">
  <div class="modal-box">
    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:12px;">
      <h3 style="margin:0; font-size:16px; color:#111827;">Gửi yêu cầu hỗ trợ đơn <span id="mOrderCode"></span></h3>
      <button type="button" onclick="closeTicketModal()" style="border:none; background:none; cursor:pointer; color:#6b7280;">
        <span class="material-symbols-outlined">close</span>
      </button>
    </div>
    <form method="post">
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="action" value="create_ticket">
      <input type="hidden" name="order_id" id="mOrderId" value="">

      <div style="margin-bottom:12px;">
        <label style="display:block; font-size:12.5px; font-weight:600; margin-bottom:4px;">Loại yêu cầu</label>
        <select name="ticket_type" style="width:100%; padding:8px 10px; border:1px solid #d1d5db; border-radius:6px; font-size:13.5px;">
          <option value="expedite">Giục giao hàng gấp</option>
          <option value="address_change">Đổi thông tin / SĐT người nhận</option>
          <option value="complaint">Khiếu nại chậm hành trình</option>
          <option value="other">Yêu cầu khác</option>
        </select>
      </div>

      <div style="margin-bottom:12px;">
        <label style="display:block; font-size:12.5px; font-weight:600; margin-bottom:4px;">Tiêu đề</label>
        <input type="text" name="subject" id="mSubject" required style="width:100%; padding:8px 10px; border:1px solid #d1d5db; border-radius:6px; font-size:13.5px;">
      </div>

      <div style="margin-bottom:16px;">
        <label style="display:block; font-size:12.5px; font-weight:600; margin-bottom:4px;">Nội dung chi tiết</label>
        <textarea name="message" rows="3" required placeholder="Ghi rõ khung giờ muốn nhận hoặc vấn đề đang gặp..." style="width:100%; padding:8px 10px; border:1px solid #d1d5db; border-radius:6px; font-size:13.5px; font-family:inherit;"></textarea>
      </div>

      <div style="display:flex; justify-content:flex-end; gap:8px;">
        <button type="button" class="pt-btn" onclick="closeTicketModal()">Hủy</button>
        <button type="submit" class="pt-btn pt-btn-primary">Gửi yêu cầu</button>
      </div>
    </form>
  </div>
</div>

<script>
function openTicketModal(id, code) {
  document.getElementById('mOrderId').value = id;
  document.getElementById('mOrderCode').textContent = code;
  document.getElementById('mSubject').value = 'Yêu cầu giục giao đơn ' + code;
  document.getElementById('ticketModal').classList.add('open');
}
function closeTicketModal() {
  document.getElementById('ticketModal').classList.remove('open');
}
</script>
<?php render_portal_footer(); ?>
