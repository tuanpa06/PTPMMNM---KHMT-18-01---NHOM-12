<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/db.php';
require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/ml_client.php';
require_once __DIR__ . '/../views/layout.php';

$user = require_role(['leader']);
$mlStatus = ml_health();
$pdo = db();
$flash = '';
$flashType = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf($_POST['csrf_token'] ?? null)) {
        $flash = 'Phiên biểu mẫu hết hạn (CSRF).';
        $flashType = 'error';
    } else {
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'create_staff') {
            $uname = trim((string) ($_POST['username'] ?? ''));
            $fname = trim((string) ($_POST['full_name'] ?? ''));
            $phone = trim((string) ($_POST['phone'] ?? ''));
            $pass  = (string) ($_POST['password'] ?? '');

            if (!preg_match('/^[a-zA-Z0-9_]{4,30}$/', $uname)) {
                $flash = 'Tên đăng nhập gồm 4–30 ký tự chữ, số hoặc dấu gạch dưới.';
                $flashType = 'error';
            } elseif (mb_strlen($fname) < 2) {
                $flash = 'Vui lòng nhập họ tên nhân viên.';
                $flashType = 'error';
            } elseif (strlen($pass) < 6) {
                $flash = 'Mật khẩu tối thiểu 6 ký tự.';
                $flashType = 'error';
            } else {
                $chk = $pdo->prepare('SELECT id FROM users WHERE username = :u');
                $chk->execute([':u' => $uname]);
                if ($chk->fetchColumn()) {
                    $flash = 'Tên đăng nhập đã tồn tại.';
                    $flashType = 'error';
                } else {
                    $pdo->prepare(
                        "INSERT INTO users (username, password_hash, full_name, phone, role, is_active)
                         VALUES (:u, :p, :n, :ph, 'staff', 1)"
                    )->execute([
                        ':u'  => $uname,
                        ':p'  => password_hash($pass, PASSWORD_DEFAULT),
                        ':n'  => $fname,
                        ':ph' => $phone !== '' ? $phone : null,
                    ]);
                    $flash = 'Đã tạo tài khoản nhân viên vận hành: ' . $uname . '.';
                }
            }
        } elseif ($action === 'toggle_active') {
            $targetId = (int) ($_POST['user_id'] ?? 0);
            if ($targetId === (int) $user['id']) {
                $flash = 'Không thể tự khóa tài khoản đang đăng nhập.';
                $flashType = 'error';
            } else {
                $upd = $pdo->prepare(
                    "UPDATE users SET is_active = CASE WHEN is_active = 1 THEN 0 ELSE 1 END
                     WHERE id = :id AND role IN ('staff', 'customer')"
                );
                $upd->execute([':id' => $targetId]);
                $flash = 'Đã cập nhật trạng thái hoạt động của tài khoản.';
            }
        }
    }
}

$staffList = $pdo->query(
    "SELECT u.id, u.username, u.full_name, u.phone, u.role, u.is_active, u.created_at,
            SUM(CASE WHEN o.delivery_status = 'shipping' THEN 1 ELSE 0 END) AS active_orders,
            SUM(CASE WHEN o.delivery_status = 'delivered' AND o.is_late = 0 THEN 1 ELSE 0 END) AS ontime_orders,
            SUM(CASE WHEN o.delivery_status = 'delivered' AND o.is_late = 1 THEN 1 ELSE 0 END) AS late_orders
     FROM users u
     LEFT JOIN orders o ON o.assigned_to = u.id
     WHERE u.role IN ('leader', 'staff')
     GROUP BY u.id
     ORDER BY FIELD(u.role, 'leader', 'staff'), u.id ASC"
)->fetchAll();

$customerList = $pdo->query(
    "SELECT u.id, u.username, u.full_name, u.phone, u.is_active, u.created_at,
            COUNT(o.id) AS total_orders
     FROM users u
     LEFT JOIN orders o ON o.customer_id = u.id
     WHERE u.role = 'customer'
     GROUP BY u.id
     ORDER BY total_orders DESC, u.id DESC"
)->fetchAll();

render_header('Quản lý nhân sự', 'staff_manage', $mlStatus);
?>
<style>
  .sm-head { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 18px; }
  .sm-head h1 { margin: 0 0 2px; font-size: 21px; font-weight: 700; color: #111827; }
  .sm-head p { margin: 0; font-size: 13.5px; color: #6b7280; }
  .sm-grid { display: grid; grid-template-columns: 1.65fr 1fr; gap: 18px; align-items: start; margin-bottom: 20px; }
  @media (max-width: 980px) { .sm-grid { grid-template-columns: 1fr; } }
  .sm-panel { background: #fff; border: 1px solid #e5e7eb; border-radius: 8px; padding: 18px 20px; }
  .sm-panel h2 { margin: 0 0 14px; font-size: 15px; font-weight: 600; color: #111827; padding-bottom: 10px; border-bottom: 1px solid #f3f4f6; }
  .sm-tbl { width: 100%; border-collapse: collapse; font-size: 13px; }
  .sm-tbl th { text-align: left; padding: 8px; background: #f9fafb; border-bottom: 1px solid #e5e7eb; color: #6b7280; font-size: 11.5px; text-transform: uppercase; }
  .sm-tbl td { padding: 10px 8px; border-bottom: 1px solid #f3f4f6; vertical-align: middle; }
  .sm-input { width: 100%; padding: 8px 10px; border: 1px solid #d1d5db; border-radius: 6px; font-size: 13.5px; box-sizing: border-box; }
  .sm-btn { display: inline-flex; align-items: center; gap: 5px; padding: 6px 11px; border-radius: 6px; font-size: 12.5px; font-weight: 600; cursor: pointer; border: 1px solid #d1d5db; background: #fff; color: #374151; }
  .sm-btn:hover { background: #f9fafb; }
  .sm-btn-primary { background: #1d4ed8; border-color: #1d4ed8; color: #fff; padding: 9px 14px; font-size: 13px; }
  .sm-btn-primary:hover { background: #1e40af; }
  .sm-tag { display: inline-block; padding: 2px 8px; border-radius: 4px; font-size: 11.5px; font-weight: 600; }
</style>

<div class="sm-head">
  <div>
    <h1>Quản lý nhân sự &amp; tài khoản</h1>
    <p>Cấp tài khoản nhân viên vận hành, theo dõi hiệu suất xử lý đơn và quản lý tài khoản khách hàng</p>
  </div>
</div>

<?php if ($flash !== ''): ?>
  <div style="padding:10px 14px; border-radius:6px; margin-bottom:16px; font-size:13px; border:1px solid; <?= $flashType === 'success' ? 'background:#f0fdf4; border-color:#bbf7d0; color:#166534;' : 'background:#fef2f2; border-color:#fecaca; color:#991b1b;' ?>">
    <?= e($flash) ?>
  </div>
<?php endif; ?>

<div class="sm-grid">
  <section class="sm-panel">
    <h2>Đội ngũ quản trị &amp; nhân viên vận hành</h2>
    <div style="overflow-x:auto;">
      <table class="sm-tbl">
        <thead>
          <tr>
            <th>Nhân sự</th>
            <th>Vai trò</th>
            <th style="text-align:right;">Đang giữ</th>
            <th style="text-align:right;">Đúng / Trễ</th>
            <th>Trạng thái</th>
            <th style="text-align:right;">Thao tác</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($staffList as $s): ?>
            <tr>
              <td>
                <strong><?= e($s['full_name']) ?></strong>
                <div style="font-size:12px; color:#6b7280;"><?= e($s['username']) ?><?= $s['phone'] ? ' · ' . e($s['phone']) : '' ?></div>
              </td>
              <td><?= $s['role'] === 'leader' ? 'Quản trị' : 'Nhân viên' ?></td>
              <td style="text-align:right; font-weight:600;"><?= (int) $s['active_orders'] ?></td>
              <td style="text-align:right;">
                <span style="color:#15803d;"><?= (int) $s['ontime_orders'] ?></span> /
                <span style="color:#b91c1c;"><?= (int) $s['late_orders'] ?></span>
              </td>
              <td>
                <?php if ((int) $s['is_active'] === 1): ?>
                  <span class="sm-tag" style="background:#f0fdf4; color:#15803d;">Hoạt động</span>
                <?php else: ?>
                  <span class="sm-tag" style="background:#f3f4f6; color:#4b5563;">Đã khóa</span>
                <?php endif; ?>
              </td>
              <td style="text-align:right;">
                <?php if ($s['role'] !== 'leader'): ?>
                  <form method="post" style="margin:0;">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="toggle_active">
                    <input type="hidden" name="user_id" value="<?= (int) $s['id'] ?>">
                    <button type="submit" class="sm-btn"><?= (int) $s['is_active'] === 1 ? 'Khóa' : 'Mở khóa' ?></button>
                  </form>
                <?php else: ?>
                  <span style="font-size:12px; color:#9ca3af;">—</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>

  <section class="sm-panel">
    <h2>Thêm nhân viên vận hành mới</h2>
    <form method="post">
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="action" value="create_staff">

      <div style="margin-bottom:12px;">
        <label style="display:block; font-size:12.5px; font-weight:600; color:#374151; margin-bottom:4px;">Họ và tên</label>
        <input type="text" name="full_name" class="sm-input" placeholder="Nguyễn Văn Minh" required>
      </div>
      <div style="margin-bottom:12px;">
        <label style="display:block; font-size:12.5px; font-weight:600; color:#374151; margin-bottom:4px;">Số điện thoại</label>
        <input type="text" name="phone" class="sm-input" placeholder="09xxxxxxxx">
      </div>
      <div style="margin-bottom:12px;">
        <label style="display:block; font-size:12.5px; font-weight:600; color:#374151; margin-bottom:4px;">Tên đăng nhập</label>
        <input type="text" name="username" class="sm-input" placeholder="staff4" required>
      </div>
      <div style="margin-bottom:16px;">
        <label style="display:block; font-size:12.5px; font-weight:600; color:#374151; margin-bottom:4px;">Mật khẩu khởi tạo</label>
        <input type="password" name="password" class="sm-input" minlength="6" required>
      </div>

      <button type="submit" class="sm-btn sm-btn-primary" style="width:100%; justify-content:center;">
        <span class="material-symbols-outlined" style="font-size:17px;">person_add</span>
        <span>Tạo tài khoản nhân viên</span>
      </button>
    </form>
  </section>
</div>

<section class="sm-panel">
  <h2>Danh sách khách hàng đã đăng ký (<?= count($customerList) ?>)</h2>
  <div style="overflow-x:auto;">
    <table class="sm-tbl">
      <thead>
        <tr>
          <th>Khách hàng / Cửa hàng</th>
          <th>Tên đăng nhập</th>
          <th>Số điện thoại</th>
          <th style="text-align:right;">Tổng vận đơn</th>
          <th>Trạng thái</th>
          <th style="text-align:right;">Thao tác</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($customerList)): ?>
          <tr><td colspan="6" style="text-align:center; color:#6b7280; padding:18px;">Chưa có tài khoản khách hàng nào.</td></tr>
        <?php else: ?>
          <?php foreach ($customerList as $c): ?>
            <tr>
              <td><strong><?= e($c['full_name']) ?></strong></td>
              <td><?= e($c['username']) ?></td>
              <td><?= e($c['phone'] ?: '—') ?></td>
              <td style="text-align:right; font-weight:600;"><?= (int) $c['total_orders'] ?></td>
              <td>
                <?php if ((int) $c['is_active'] === 1): ?>
                  <span class="sm-tag" style="background:#f0fdf4; color:#15803d;">Hoạt động</span>
                <?php else: ?>
                  <span class="sm-tag" style="background:#f3f4f6; color:#4b5563;">Đã khóa</span>
                <?php endif; ?>
              </td>
              <td style="text-align:right;">
                <form method="post" style="margin:0;">
                  <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                  <input type="hidden" name="action" value="toggle_active">
                  <input type="hidden" name="user_id" value="<?= (int) $c['id'] ?>">
                  <button type="submit" class="sm-btn"><?= (int) $c['is_active'] === 1 ? 'Khóa' : 'Mở khóa' ?></button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</section>
<?php render_footer(); ?>
