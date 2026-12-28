<?php
declare(strict_types=1);

require_once __DIR__ . '/../views/portal_layout.php';

if (current_user()) {
    $role = current_user()['role'] ?? 'staff';
    header('Location: ' . ($role === 'customer' ? '/customer_orders.php' : '/dashboard.php'));
    exit;
}

$error = '';
$form = [
    'username'  => '',
    'full_name' => '',
    'phone'     => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf($_POST['csrf_token'] ?? null)) {
        $error = 'Phiên biểu mẫu hết hạn. Vui lòng thử lại.';
    } else {
        $form['username']  = trim((string) ($_POST['username'] ?? ''));
        $form['full_name'] = trim((string) ($_POST['full_name'] ?? ''));
        $form['phone']     = trim((string) ($_POST['phone'] ?? ''));
        $password          = (string) ($_POST['password'] ?? '');
        $confirm           = (string) ($_POST['password_confirm'] ?? '');

        if (!preg_match('/^[a-zA-Z0-9_]{4,30}$/', $form['username'])) {
            $error = 'Tên đăng nhập gồm 4–30 ký tự chữ, số hoặc dấu gạch dưới.';
        } elseif (mb_strlen($form['full_name']) < 2) {
            $error = 'Vui lòng nhập họ tên hoặc tên cửa hàng.';
        } elseif (!preg_match('/^[0-9+\-\s]{8,16}$/', $form['phone'])) {
            $error = 'Số điện thoại không hợp lệ.';
        } elseif (strlen($password) < 6) {
            $error = 'Mật khẩu tối thiểu 6 ký tự.';
        } elseif ($password !== $confirm) {
            $error = 'Mật khẩu xác nhận không khớp.';
        } else {
            $pdo = db();
            $chk = $pdo->prepare('SELECT id FROM users WHERE username = :u');
            $chk->execute([':u' => $form['username']]);
            if ($chk->fetchColumn()) {
                $error = 'Tên đăng nhập đã tồn tại. Vui lòng chọn tên khác.';
            } else {
                $ins = $pdo->prepare(
                    "INSERT INTO users (username, password_hash, full_name, phone, role, is_active)
                     VALUES (:u, :p, :n, :ph, 'customer', 1)"
                );
                $ins->execute([
                    ':u'  => $form['username'],
                    ':p'  => password_hash($password, PASSWORD_DEFAULT),
                    ':n'  => $form['full_name'],
                    ':ph' => $form['phone'],
                ]);
                attempt_login($form['username'], $password);
                header('Location: /customer_orders.php?welcome=1');
                exit;
            }
        }
    }
}

render_portal_header('Đăng ký tài khoản gửi hàng', '');
?>
<div style="max-width:460px; margin:12px auto;">
  <div class="pt-panel">
    <h1 style="margin:0 0 4px; font-size:20px; color:#111827;">Đăng ký tài khoản khách hàng</h1>
    <p style="margin:0 0 18px; font-size:13.5px; color:#6b7280;">Tạo tài khoản để lên vận đơn trực tuyến, in phiếu gửi và theo dõi toàn bộ đơn hàng.</p>

    <?php if ($error !== ''): ?>
      <div style="background:#fef2f2; border:1px solid #fecaca; color:#991b1b; padding:10px 12px; border-radius:6px; font-size:13px; margin-bottom:14px;">
        <?= e($error) ?>
      </div>
    <?php endif; ?>

    <form method="post">
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">

      <div style="margin-bottom:12px;">
        <label style="display:block; font-size:12.5px; font-weight:600; color:#374151; margin-bottom:4px;">Tên cá nhân / Tên cửa hàng</label>
        <input type="text" name="full_name" value="<?= e($form['full_name']) ?>" required style="width:100%; padding:9px 10px; border:1px solid #d1d5db; border-radius:6px; font-size:13.5px;">
      </div>

      <div style="margin-bottom:12px;">
        <label style="display:block; font-size:12.5px; font-weight:600; color:#374151; margin-bottom:4px;">Số điện thoại liên hệ</label>
        <input type="text" name="phone" value="<?= e($form['phone']) ?>" placeholder="09xxxxxxxx" required style="width:100%; padding:9px 10px; border:1px solid #d1d5db; border-radius:6px; font-size:13.5px;">
      </div>

      <div style="margin-bottom:12px;">
        <label style="display:block; font-size:12.5px; font-weight:600; color:#374151; margin-bottom:4px;">Tên đăng nhập</label>
        <input type="text" name="username" value="<?= e($form['username']) ?>" placeholder="shop_minhanh" required style="width:100%; padding:9px 10px; border:1px solid #d1d5db; border-radius:6px; font-size:13.5px;">
      </div>

      <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px; margin-bottom:16px;">
        <div>
          <label style="display:block; font-size:12.5px; font-weight:600; color:#374151; margin-bottom:4px;">Mật khẩu</label>
          <input type="password" name="password" required minlength="6" style="width:100%; padding:9px 10px; border:1px solid #d1d5db; border-radius:6px; font-size:13.5px;">
        </div>
        <div>
          <label style="display:block; font-size:12.5px; font-weight:600; color:#374151; margin-bottom:4px;">Nhập lại mật khẩu</label>
          <input type="password" name="password_confirm" required minlength="6" style="width:100%; padding:9px 10px; border:1px solid #d1d5db; border-radius:6px; font-size:13.5px;">
        </div>
      </div>

      <button type="submit" class="pt-btn pt-btn-primary" style="width:100%; justify-content:center; padding:10px;">
        <span class="material-symbols-outlined">person_add</span>
        <span>Tạo tài khoản</span>
      </button>
    </form>

    <div style="margin-top:16px; padding-top:14px; border-top:1px solid #f3f4f6; font-size:13px; text-align:center; color:#6b7280;">
      Đã có tài khoản? <a href="/login.php" style="color:#1d4ed8; font-weight:600; text-decoration:none;">Đăng nhập ngay</a>
    </div>
  </div>
</div>
<?php render_portal_footer(); ?>
