<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/auth.php';
require_once dirname(__DIR__) . '/views/layout.php';

if (current_user()) {
    header('Location: /index.php');
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf($_POST['csrf_token'] ?? null)) {
        $error = 'Phiên làm việc không hợp lệ. Vui lòng thử lại.';
    } else {
        $username = trim((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        if ($username === '' || $password === '') {
            $error = 'Vui lòng nhập đầy đủ tên đăng nhập và mật khẩu.';
        } elseif (attempt_login($username, $password)) {
            header('Location: /index.php');
            exit;
        } else {
            $error = 'Sai tên đăng nhập hoặc mật khẩu.';
        }
    }
}

render_header('Đăng nhập');
?>
<section class="auth-card">
  <div class="auth-header">
    <div class="auth-logo" aria-hidden="true">
      <svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
        <path d="M12 2L2 7l10 5 10-5-10-5z"/>
        <path d="M2 17l10 5 10-5"/>
        <path d="M2 12l10 5 10-5"/>
      </svg>
    </div>
    <h1 class="auth-title">DelayGuard Ops</h1>
    <p class="auth-subtitle">Hệ thống theo dõi và dự báo đơn giao trễ</p>
  </div>

  <?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><?= e($error) ?></div>
  <?php endif; ?>

  <form method="post" action="/login.php">
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
    <div class="form-group">
      <label for="username">Tên đăng nhập</label>
      <input id="username" name="username" type="text" required autocomplete="username" placeholder="Nhập tên đăng nhập" value="<?= e($_POST['username'] ?? '') ?>">
    </div>
    <div class="form-group">
      <label for="password">Mật khẩu</label>
      <input id="password" name="password" type="password" required autocomplete="current-password" placeholder="Nhập mật khẩu">
    </div>
    <button class="btn" type="submit" style="width:100%;height:40px;">Đăng nhập vào hệ thống</button>
  </form>

  <div class="demo-accounts">
    <div class="demo-accounts-title">Điền nhanh tài khoản dùng thử (bấm để chọn):</div>
    <div class="demo-btn-group">
      <button type="button" class="demo-chip" onclick="fillDemo('leader','leader123')">
        <strong>Trưởng nhóm</strong>
        <span>leader / leader123</span>
      </button>
      <button type="button" class="demo-chip" onclick="fillDemo('staff1','staff123')">
        <strong>Nhân viên vận hành</strong>
        <span>staff1 / staff123</span>
      </button>
    </div>
  </div>
</section>

<script>
  function fillDemo(user, pass) {
    document.getElementById('username').value = user;
    document.getElementById('password').value = pass;
    document.getElementById('username').focus();
  }
</script>
<?php
render_footer();