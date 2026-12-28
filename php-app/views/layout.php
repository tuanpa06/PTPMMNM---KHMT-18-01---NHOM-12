<?php
declare(strict_types=1);

function user_initials(string $fullName): string
{
    $parts = preg_split('/\s+/u', trim($fullName)) ?: [];
    if (empty($parts)) {
        return 'U';
    }
    $first = mb_substr($parts[0], 0, 1);
    $last = count($parts) > 1 ? mb_substr($parts[count($parts) - 1], 0, 1) : '';
    return mb_strtoupper($first . $last);
}

function user_role_label(string $role): string
{
    return match ($role) {
        'leader'   => 'Quản trị điều phối',
        'staff'    => 'Nhân viên vận hành',
        'customer' => 'Khách hàng',
        default    => $role,
    };
}

function render_header(string $title, string $activeNav = '', ?array $mlStatus = null): void
{
    $user = current_user();
    $appName = app_config()['app']['name'] ?? 'DelayGuard Express';
    $openTickets = 0;
    if ($user && in_array($user['role'], ['leader', 'staff'], true)) {
        try {
            $openTickets = (int) db()->query(
                "SELECT COUNT(*) FROM support_tickets WHERE status IN ('open', 'in_progress')"
            )->fetchColumn();
        } catch (Throwable $e) {
            $openTickets = 0;
        }
    }
    ?>
<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= e($title) ?> - <?= e($appName) ?></title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
  <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20,400,0,0" rel="stylesheet">
  <link rel="stylesheet" href="/assets/style.css">
  <style>
    .app-main { min-width: 0; overflow-x: hidden; }
    .container { max-width: 100%; min-width: 0; animation: erpFadeIn 0.18s ease; }
    @keyframes erpFadeIn { from { opacity: 0; transform: translateY(3px); } to { opacity: 1; transform: translateY(0); } }
    .material-symbols-outlined {
      font-size: 19px;
      line-height: 1;
      vertical-align: middle;
      user-select: none;
      flex-shrink: 0;
    }
    .nav-link { transition: background 0.15s ease, color 0.15s ease; }
    .nav-link .material-symbols-outlined { font-size: 19px; width: 20px; text-align: center; }
    .brand-mark { background: #1d4ed8 !important; }
    .brand-mark .material-symbols-outlined { font-size: 20px; color: #fff; }
    .nav-count-badge {
      margin-left: auto;
      background: #fef2f2;
      color: #b91c1c;
      font-size: 11px;
      font-weight: 700;
      padding: 1px 7px;
      border-radius: 999px;
    }

    /* Menu tai khoan goc duoi Sidebar co hoat anh */
    .sb-account-wrap { position: relative; }
    .sb-account-btn {
      width: 100%;
      display: flex;
      align-items: center;
      gap: 10px;
      padding: 8px 10px;
      border-radius: 8px;
      border: 1px solid #e5e7eb;
      background: #fff;
      cursor: pointer;
      text-align: left;
      font-family: inherit;
      transition: background 0.16s ease, border-color 0.16s ease, box-shadow 0.16s ease;
    }
    .sb-account-btn:hover, .sb-account-btn[aria-expanded="true"] {
      background: #f8fafc;
      border-color: #cbd5e1;
      box-shadow: 0 2px 6px rgba(15, 23, 42, 0.06);
    }
    .sb-account-btn .user-avatar { flex-shrink: 0; background: #eff6ff; color: #1d4ed8; }
    .sb-account-btn .user-meta { flex: 1; min-width: 0; }
    .sb-account-btn .user-name { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .sb-chevron { font-size: 18px; color: #6b7280; transition: transform 0.2s cubic-bezier(0.16, 1, 0.3, 1); }
    .sb-account-btn[aria-expanded="true"] .sb-chevron { transform: rotate(180deg); }

    .sb-account-menu {
      position: absolute;
      left: 0;
      right: 0;
      bottom: calc(100% + 8px);
      background: #fff;
      border: 1px solid #e5e7eb;
      border-radius: 10px;
      box-shadow: 0 10px 24px rgba(15, 23, 42, 0.12);
      padding: 6px;
      z-index: 90;
      opacity: 0;
      visibility: hidden;
      pointer-events: none;
      transform: translateY(6px) scale(0.97);
      transform-origin: bottom center;
      transition: opacity 0.18s ease, transform 0.2s cubic-bezier(0.16, 1, 0.3, 1), visibility 0.18s;
    }
    .sb-account-menu.open {
      opacity: 1;
      visibility: visible;
      pointer-events: auto;
      transform: translateY(0) scale(1);
    }
    .sb-am-item {
      display: flex;
      align-items: center;
      gap: 9px;
      padding: 8px 10px;
      border-radius: 6px;
      text-decoration: none;
      color: #374151;
      font-size: 13px;
      font-weight: 500;
      transition: background 0.15s ease, color 0.15s ease;
    }
    .sb-am-item:hover { background: #f3f4f6; color: #111827; }
    .sb-am-item .material-symbols-outlined { font-size: 18px; color: #6b7280; }
    .sb-am-item.current {
      background: #eff6ff;
      color: #1d4ed8;
      font-weight: 600;
      pointer-events: none;
    }
    .sb-am-item.current .material-symbols-outlined { color: #1d4ed8; }
    .sb-am-divider { height: 1px; background: #f3f4f6; margin: 5px 0; }
    .sb-am-item.danger { color: #b91c1c; }
    .sb-am-item.danger .material-symbols-outlined { color: #b91c1c; }
    .sb-am-item.danger:hover { background: #fef2f2; }
  </style>
</head>
<body>
<?php if ($user): ?>
  <div class="app-shell">
    <div class="sidebar-backdrop" id="sidebarBackdrop" aria-hidden="true"></div>

    <aside class="sidebar" id="appSidebar" aria-label="Thanh điều hướng">
      <div class="sidebar-brand">
        <span class="brand-mark" aria-hidden="true">
          <span class="material-symbols-outlined">local_shipping</span>
        </span>
        <div>
          <div class="brand-title">DelayGuard</div>
          <div class="brand-sub">Quản trị vận tải</div>
        </div>
      </div>

      <nav class="sidebar-nav" aria-label="Điều hướng chính">
        <div class="nav-section-label">Vận hành</div>

        <a href="/dashboard.php" class="nav-link <?= $activeNav === 'dashboard' ? 'active' : '' ?>">
          <span class="material-symbols-outlined" aria-hidden="true">dashboard</span>
          <span>Tổng quan</span>
        </a>

        <a href="/index.php" class="nav-link <?= $activeNav === 'watchlist' ? 'active' : '' ?>">
          <span class="material-symbols-outlined" aria-hidden="true">warning</span>
          <span>Cần theo dõi</span>
        </a>

        <a href="/orders.php" class="nav-link <?= $activeNav === 'orders' ? 'active' : '' ?>">
          <span class="material-symbols-outlined" aria-hidden="true">inventory_2</span>
          <span>Danh sách vận đơn</span>
        </a>

        <a href="/tickets.php" class="nav-link <?= $activeNav === 'tickets' ? 'active' : '' ?>">
          <span class="material-symbols-outlined" aria-hidden="true">support_agent</span>
          <span>Yêu cầu hỗ trợ</span>
          <?php if ($openTickets > 0): ?>
            <span class="nav-count-badge"><?= $openTickets ?></span>
          <?php endif; ?>
        </a>

        <a href="/import.php" class="nav-link <?= $activeNav === 'import' ? 'active' : '' ?>">
          <span class="material-symbols-outlined" aria-hidden="true">upload_file</span>
          <span>Nhập lô CSV</span>
        </a>

        <div class="nav-section-label">Phân tích &amp; Hệ thống</div>

        <a href="/reports.php" class="nav-link <?= $activeNav === 'reports' ? 'active' : '' ?>">
          <span class="material-symbols-outlined" aria-hidden="true">bar_chart</span>
          <span>Báo cáo đối chiếu</span>
        </a>

        <?php if ($user['role'] === 'leader'): ?>
          <a href="/ml_settings.php" class="nav-link <?= $activeNav === 'ml_settings' ? 'active' : '' ?>">
            <span class="material-symbols-outlined" aria-hidden="true">tune</span>
            <span>Cấu hình dự báo</span>
          </a>

          <a href="/staff_manage.php" class="nav-link <?= $activeNav === 'staff_manage' ? 'active' : '' ?>">
            <span class="material-symbols-outlined" aria-hidden="true">group</span>
            <span>Quản lý nhân sự</span>
          </a>
        <?php endif; ?>
      </nav>

      <div class="sidebar-footer">
        <?php if ($mlStatus !== null): ?>
          <div class="ml-status-card <?= $mlStatus['ok'] ? 'ok' : 'down' ?>">
            <span>
              <span class="status-dot <?= $mlStatus['ok'] ? 'ok' : 'down' ?>"></span>
              Dịch vụ ML
            </span>
            <span><?= $mlStatus['ok'] ? 'Hoạt động' : 'Mất kết nối' ?></span>
          </div>
        <?php endif; ?>

        <div class="sb-account-wrap">
          <div class="sb-account-menu" id="sbAccountMenu" role="menu">
            <?php if ($activeNav === 'profile'): ?>
              <span class="sb-am-item current" aria-current="page">
                <span class="material-symbols-outlined">manage_accounts</span>
                <span>Tài khoản &amp; Bảo mật</span>
              </span>
            <?php else: ?>
              <a href="/profile.php" class="sb-am-item" role="menuitem">
                <span class="material-symbols-outlined">manage_accounts</span>
                <span>Tài khoản &amp; Bảo mật</span>
              </a>
            <?php endif; ?>
            <div class="sb-am-divider"></div>
            <a href="/logout.php" class="sb-am-item danger" role="menuitem">
              <span class="material-symbols-outlined">logout</span>
              <span>Đăng xuất</span>
            </a>
          </div>

          <button type="button" class="sb-account-btn" id="sbAccountBtn" aria-expanded="false" aria-haspopup="true">
            <div class="user-avatar" aria-hidden="true"><?= e(user_initials((string) $user['full_name'])) ?></div>
            <div class="user-meta">
              <div class="user-name"><?= e($user['full_name']) ?></div>
              <div class="user-role"><?= e(user_role_label((string) $user['role'])) ?></div>
            </div>
            <span class="material-symbols-outlined sb-chevron">expand_less</span>
          </button>
        </div>
      </div>
    </aside>

    <div class="app-main">
      <header class="mobile-topbar">
        <button type="button" class="menu-toggle-btn" id="menuToggleBtn" aria-label="Mở menu điều hướng">
          <span class="material-symbols-outlined" aria-hidden="true">menu</span>
          <span>Menu</span>
        </button>
        <strong style="font-size:0.95rem;">DelayGuard</strong>
        <?php if ($mlStatus !== null): ?>
          <span class="badge <?= $mlStatus['ok'] ? 'badge-low' : 'badge-high' ?>">
            <?= $mlStatus['ok'] ? 'ML OK' : 'ML Lỗi' ?>
          </span>
        <?php else: ?>
          <span></span>
        <?php endif; ?>
      </header>

      <main class="container">
<?php else: ?>
  <main class="auth-wrapper">
<?php endif; ?>
    <?php
}

function render_footer(): void
{
    $user = current_user();
    if ($user):
        ?>
      </main>
    </div>
  </div>
  <script>
    (function () {
      var btn = document.getElementById('menuToggleBtn');
      var backdrop = document.getElementById('sidebarBackdrop');
      if (btn) {
        btn.addEventListener('click', function () {
          document.body.classList.toggle('sidebar-open');
        });
      }
      if (backdrop) {
        backdrop.addEventListener('click', function () {
          document.body.classList.remove('sidebar-open');
        });
      }

      var accBtn = document.getElementById('sbAccountBtn');
      var accMenu = document.getElementById('sbAccountMenu');
      if (accBtn && accMenu) {
        accBtn.addEventListener('click', function (e) {
          e.stopPropagation();
          var open = accMenu.classList.toggle('open');
          accBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
        document.addEventListener('click', function (e) {
          if (!accMenu.contains(e.target) && !accBtn.contains(e.target)) {
            accMenu.classList.remove('open');
            accBtn.setAttribute('aria-expanded', 'false');
          }
        });
        document.addEventListener('keydown', function (e) {
          if (e.key === 'Escape') {
            accMenu.classList.remove('open');
            accBtn.setAttribute('aria-expanded', 'false');
          }
        });
      }
    })();
  </script>
        <?php
    else:
        ?>
  </main>
        <?php
    endif;
    ?>
</body>
</html>
    <?php
}
