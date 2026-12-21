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

function render_header(string $title, string $activeNav = '', ?array $mlStatus = null): void
{
    $user = current_user();
    $appName = app_config()['app']['name'] ?? 'Theo dõi Đơn giao trễ';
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
  <link rel="stylesheet" href="/assets/style.css">
</head>
<body>
<?php if ($user): ?>
  <div class="app-shell">
    <div class="sidebar-backdrop" id="sidebarBackdrop" aria-hidden="true"></div>

    <aside class="sidebar" id="appSidebar" aria-label="Thanh điều hướng">
      <div class="sidebar-brand">
        <span class="brand-mark" aria-hidden="true">
          <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M12 2L2 7l10 5 10-5-10-5z"/>
            <path d="M2 17l10 5 10-5"/>
            <path d="M2 12l10 5 10-5"/>
          </svg>
        </span>
        <div>
          <div class="brand-title">DelayGuard Ops</div>
          <div class="brand-sub">Dự báo đơn giao trễ</div>
        </div>
      </div>

      <nav class="sidebar-nav" aria-label="Điều hướng chính">
        <div class="nav-section-label">Vận hành</div>

        <a href="/index.php" class="nav-link <?= $activeNav === 'watchlist' ? 'active' : '' ?>">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/>
            <line x1="12" y1="9" x2="12" y2="13"/>
            <line x1="12" y1="17" x2="12.01" y2="17"/>
          </svg>
          <span>Cần theo dõi</span>
        </a>

        <a href="/orders.php" class="nav-link <?= $activeNav === 'orders' ? 'active' : '' ?>">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/>
            <polyline points="3.27 6.96 12 12.01 20.73 6.96"/>
            <line x1="12" y1="22.08" x2="12" y2="12"/>
          </svg>
          <span>Tất cả đơn hàng</span>
        </a>

        <a href="/import.php" class="nav-link <?= $activeNav === 'import' ? 'active' : '' ?>">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
            <polyline points="17 8 12 3 7 8"/>
            <line x1="12" y1="3" x2="12" y2="15"/>
          </svg>
          <span>Nhập tệp CSV</span>
        </a>

        <div class="nav-section-label">Phân tích</div>

        <a href="/reports.php" class="nav-link <?= $activeNav === 'reports' ? 'active' : '' ?>">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <line x1="18" y1="20" x2="18" y2="10"/>
            <line x1="12" y1="20" x2="12" y2="4"/>
            <line x1="6" y1="20" x2="6" y2="14"/>
          </svg>
          <span>Báo cáo đối chiếu</span>
        </a>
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

        <div class="user-box">
          <div class="user-avatar" aria-hidden="true"><?= e(user_initials((string) $user['full_name'])) ?></div>
          <div class="user-meta">
            <div class="user-name"><?= e($user['full_name']) ?></div>
            <div class="user-role"><?= $user['role'] === 'leader' ? 'Trưởng nhóm' : 'Nhân viên vận hành' ?></div>
          </div>
        </div>

        <a href="/logout.php" class="logout-link">
          <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/>
            <polyline points="16 17 21 12 16 7"/>
            <line x1="21" y1="12" x2="9" y2="12"/>
          </svg>
          <span>Đăng xuất</span>
        </a>
      </div>
    </aside>

    <div class="app-main">
      <header class="mobile-topbar">
        <button type="button" class="menu-toggle-btn" id="menuToggleBtn" aria-label="Mở menu điều hướng">
          <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <line x1="3" y1="12" x2="21" y2="12"/>
            <line x1="3" y1="6" x2="21" y2="6"/>
            <line x1="3" y1="18" x2="21" y2="18"/>
          </svg>
          <span>Menu</span>
        </button>
        <strong style="font-size:0.95rem;">DelayGuard Ops</strong>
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