<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/db.php';
require_once dirname(__DIR__) . '/src/auth.php';
require_once dirname(__DIR__) . '/src/settings_service.php';

function post_login_destination(array $user): string
{
    return (($user['role'] ?? '') === 'customer') ? '/customer_orders.php' : '/dashboard.php';
}

$existing = current_user();
if ($existing) {
    header('Location: ' . post_login_destination($existing));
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
            $logged = current_user() ?: ['role' => 'staff'];
            header('Location: ' . post_login_destination($logged));
            exit;
        } else {
            $error = 'Tên đăng nhập hoặc mật khẩu không chính xác.';
        }
    }
}

$settings = get_system_settings();
$brandName = $settings['company_name'] ?? 'DelayGuard Express';
?>
<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Đăng nhập - <?= e($brandName) ?></title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
  <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20,400,0,0" rel="stylesheet">
  <style>
    *, *::before, *::after { box-sizing: border-box; }
    body {
      margin: 0;
      min-height: 100vh;
      font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
      background: #f8fafc;
      color: #111827;
      display: flex;
      flex-direction: column;
    }
    .material-symbols-outlined { font-size: 19px; line-height: 1; vertical-align: middle; user-select: none; }
    .lg-top {
      padding: 16px 24px;
      display: flex;
      justify-content: space-between;
      align-items: center;
      border-bottom: 1px solid #e5e7eb;
      background: #fff;
    }
    .lg-brand {
      display: inline-flex;
      align-items: center;
      gap: 10px;
      text-decoration: none;
      color: #111827;
      font-weight: 700;
      font-size: 15.5px;
    }
    .lg-brand-icon {
      width: 34px; height: 34px; border-radius: 7px;
      background: #1d4ed8; color: #fff;
      display: inline-flex; align-items: center; justify-content: center;
    }
    .lg-back {
      display: inline-flex; align-items: center; gap: 5px;
      font-size: 13px; font-weight: 500; color: #4b5563; text-decoration: none;
    }
    .lg-back:hover { color: #111827; }
    .lg-main {
      flex: 1;
      display: flex;
      align-items: center;
      justify-content: center;
      padding: 32px 16px;
    }
    .lg-card {
      width: 100%;
      max-width: 410px;
      background: #fff;
      border: 1px solid #e5e7eb;
      border-radius: 8px;
      padding: 28px 28px 24px;
    }
    .lg-card h1 { margin: 0 0 4px; font-size: 20px; font-weight: 700; color: #111827; }
    .lg-sub { margin: 0 0 22px; font-size: 13.5px; color: #6b7280; }
    .lg-alert {
      background: #fef2f2;
      border: 1px solid #fecaca;
      color: #991b1b;
      padding: 10px 12px;
      border-radius: 6px;
      font-size: 13px;
      margin-bottom: 16px;
      display: flex;
      align-items: center;
      gap: 8px;
    }
    .lg-field { margin-bottom: 15px; }
    .lg-label { display: block; font-size: 13px; font-weight: 600; color: #374151; margin-bottom: 5px; }
    .lg-input-wrap { position: relative; }
    .lg-input {
      width: 100%;
      padding: 10px 12px;
      border: 1px solid #d1d5db;
      border-radius: 6px;
      font-size: 14px;
      color: #111827;
      background: #fff;
    }
    .lg-input:focus { outline: none; border-color: #1d4ed8; box-shadow: 0 0 0 3px rgba(29,78,216,.12); }
    .lg-eye {
      position: absolute;
      right: 10px;
      top: 50%;
      transform: translateY(-50%);
      border: none;
      background: none;
      color: #6b7280;
      cursor: pointer;
      padding: 4px;
      display: inline-flex;
    }
    .lg-eye:hover { color: #111827; }
    .lg-submit {
      width: 100%;
      padding: 11px 16px;
      border: none;
      border-radius: 6px;
      background: #1d4ed8;
      color: #fff;
      font-size: 14px;
      font-weight: 600;
      cursor: pointer;
      margin-top: 4px;
    }
    .lg-submit:hover { background: #1e40af; }
    .lg-footer {
      margin-top: 18px;
      padding-top: 16px;
      border-top: 1px solid #f3f4f6;
      text-align: center;
      font-size: 13px;
      color: #6b7280;
    }
    .lg-footer a { color: #1d4ed8; font-weight: 600; text-decoration: none; }
    .lg-footer a:hover { text-decoration: underline; }
  </style>
</head>
<body>
  <header class="lg-top">
    <a href="/portal.php" class="lg-brand">
      <span class="lg-brand-icon"><span class="material-symbols-outlined">local_shipping</span></span>
      <span><?= e($brandName) ?></span>
    </a>
    <a href="/portal.php" class="lg-back">
      <span class="material-symbols-outlined" style="font-size:17px;">arrow_back</span>
      <span>Về trang tra cứu</span>
    </a>
  </header>

  <main class="lg-main">
    <section class="lg-card">
      <h1>Đăng nhập</h1>
      <p class="lg-sub">Nhập tài khoản của bạn để tiếp tục sử dụng hệ thống.</p>

      <?php if ($error !== ''): ?>
        <div class="lg-alert" role="alert">
          <span class="material-symbols-outlined" style="font-size:18px;">error</span>
          <span><?= e($error) ?></span>
        </div>
      <?php endif; ?>

      <form method="post" action="/login.php">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">

        <div class="lg-field">
          <label class="lg-label" for="username">Tên đăng nhập</label>
          <input id="username" name="username" type="text" class="lg-input" required autocomplete="username" autofocus value="<?= e($_POST['username'] ?? '') ?>">
        </div>

        <div class="lg-field">
          <label class="lg-label" for="password">Mật khẩu</label>
          <div class="lg-input-wrap">
            <input id="password" name="password" type="password" class="lg-input" style="padding-right:40px;" required autocomplete="current-password">
            <button type="button" class="lg-eye" id="togglePwdBtn" aria-label="Hiện hoặc ẩn mật khẩu">
              <span class="material-symbols-outlined" id="togglePwdIcon">visibility</span>
            </button>
          </div>
        </div>

        <button class="lg-submit" type="submit">Đăng nhập</button>
      </form>

      <div class="lg-footer">
        Khách hàng mới gửi hàng? <a href="/register.php">Đăng ký tài khoản</a>
      </div>
    </section>
  </main>

  <script>
    (function () {
      var btn = document.getElementById('togglePwdBtn');
      var input = document.getElementById('password');
      var icon = document.getElementById('togglePwdIcon');
      if (btn && input && icon) {
        btn.addEventListener('click', function () {
          var showing = input.type === 'text';
          input.type = showing ? 'password' : 'text';
          icon.textContent = showing ? 'visibility' : 'visibility_off';
        });
      }
    })();
  </script>
</body>
</html>
