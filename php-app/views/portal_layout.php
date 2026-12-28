<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/db.php';
require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/settings_service.php';

function portal_initials(string $fullName): string
{
    $parts = preg_split('/\s+/u', trim($fullName)) ?: [];
    if (empty($parts)) {
        return 'U';
    }
    $first = mb_substr($parts[0], 0, 1);
    $last = count($parts) > 1 ? mb_substr($parts[count($parts) - 1], 0, 1) : '';
    return mb_strtoupper($first . $last);
}

function render_portal_header(string $title, string $activeNav = ''): void
{
    $user = current_user();
    $isCustomer = $user && (($user['role'] ?? '') === 'customer');
    $settings = get_system_settings();
    $brandName = $settings['company_name'] ?? 'DelayGuard Express';
    $hotline = $settings['company_hotline'] ?? '1900 8095';
    ?>
<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= e($title) ?> - <?= e($brandName) ?></title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
  <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20,400,0,0" rel="stylesheet">
  <style>
    *, *::before, *::after { box-sizing: border-box; }
    body {
      margin: 0;
      font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
      background: #f8fafc;
      color: #111827;
      line-height: 1.5;
    }
    .material-symbols-outlined {
      font-size: 19px;
      line-height: 1;
      vertical-align: middle;
      user-select: none;
      flex-shrink: 0;
    }
    .pt-topbar {
      background: #0f172a;
      color: #cbd5e1;
      font-size: 12px;
      padding: 6px 0;
    }
    .pt-wrap {
      max-width: 1140px;
      margin: 0 auto;
      padding: 0 20px;
    }
    .pt-topbar-inner {
      display: flex;
      justify-content: space-between;
      align-items: center;
      flex-wrap: wrap;
      gap: 8px;
    }
    .pt-topbar-item { display: inline-flex; align-items: center; gap: 5px; }
    .pt-topbar-item .material-symbols-outlined { font-size: 15px; color: #94a3b8; }

    .pt-header {
      background: #fff;
      border-bottom: 1px solid #e5e7eb;
      position: sticky;
      top: 0;
      z-index: 40;
    }
    .pt-header-inner {
      height: 64px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 16px;
    }
    .pt-brand {
      display: inline-flex;
      align-items: center;
      gap: 10px;
      text-decoration: none;
      color: #111827;
    }
    .pt-brand-icon {
      width: 36px; height: 36px; border-radius: 8px;
      background: #1d4ed8; color: #fff;
      display: inline-flex; align-items: center; justify-content: center;
    }
    .pt-brand-name { font-size: 16px; font-weight: 700; letter-spacing: -0.2px; }
    .pt-brand-sub { font-size: 11px; color: #6b7280; display: block; margin-top: -2px; }

    .pt-nav { display: flex; align-items: center; gap: 4px; }
    .pt-nav a {
      text-decoration: none;
      color: #4b5563;
      font-size: 13.5px;
      font-weight: 500;
      padding: 8px 12px;
      border-radius: 6px;
      display: inline-flex;
      align-items: center;
      gap: 6px;
      white-space: nowrap;
      transition: background 0.16s ease, color 0.16s ease;
    }
    .pt-nav a:hover { background: #f3f4f6; color: #111827; }
    .pt-nav a.active { background: #eff6ff; color: #1d4ed8; font-weight: 600; }

    .pt-auth { display: flex; align-items: center; gap: 8px; position: relative; }
    .pt-btn {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      padding: 8px 14px;
      border-radius: 6px;
      font-size: 13px;
      font-weight: 600;
      text-decoration: none;
      cursor: pointer;
      border: 1px solid #d1d5db;
      background: #fff;
      color: #1f2937;
      white-space: nowrap;
      transition: background 0.16s ease, border-color 0.16s ease, transform 0.12s ease;
    }
    .pt-btn:hover { background: #f9fafb; }
    .pt-btn:active { transform: translateY(1px); }
    .pt-btn-primary { background: #1d4ed8; border-color: #1d4ed8; color: #fff; }
    .pt-btn-primary:hover { background: #1e40af; }

    /* Menu tai khoan co hoat anh muot */
    .pt-account-btn {
      display: inline-flex;
      align-items: center;
      gap: 8px;
      padding: 4px 10px 4px 5px;
      border-radius: 999px;
      border: 1px solid #e5e7eb;
      background: #fff;
      cursor: pointer;
      color: #111827;
      font-family: inherit;
      transition: background 0.16s ease, border-color 0.16s ease, box-shadow 0.16s ease;
    }
    .pt-account-btn:hover, .pt-account-btn[aria-expanded="true"] {
      background: #f8fafc;
      border-color: #cbd5e1;
      box-shadow: 0 2px 6px rgba(15, 23, 42, 0.06);
    }
    .pt-account-chevron {
      font-size: 18px;
      color: #6b7280;
      transition: transform 0.2s cubic-bezier(0.16, 1, 0.3, 1);
    }
    .pt-account-btn[aria-expanded="true"] .pt-account-chevron {
      transform: rotate(180deg);
    }
    .pt-avatar {
      width: 32px; height: 32px; border-radius: 50%;
      background: #1d4ed8; color: #fff;
      font-size: 12.5px; font-weight: 700;
      display: inline-flex; align-items: center; justify-content: center;
    }
    .pt-account-name { font-size: 13px; font-weight: 600; max-width: 150px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .pt-account-menu {
      position: absolute;
      right: 0;
      top: calc(100% + 8px);
      width: 248px;
      background: #fff;
      border: 1px solid #e5e7eb;
      border-radius: 10px;
      box-shadow: 0 12px 28px rgba(15, 23, 42, 0.12);
      overflow: hidden;
      z-index: 80;
      opacity: 0;
      visibility: hidden;
      pointer-events: none;
      transform: translateY(-6px) scale(0.97);
      transform-origin: top right;
      transition: opacity 0.18s ease, transform 0.2s cubic-bezier(0.16, 1, 0.3, 1), visibility 0.18s;
    }
    .pt-account-menu.open {
      opacity: 1;
      visibility: visible;
      pointer-events: auto;
      transform: translateY(0) scale(1);
    }
    .pt-am-head {
      padding: 13px 15px;
      background: #f8fafc;
      border-bottom: 1px solid #e5e7eb;
      display: flex;
      align-items: center;
      gap: 11px;
    }
    .pt-am-head .pt-avatar { width: 36px; height: 36px; font-size: 13.5px; flex-shrink: 0; }
    .pt-am-list { padding: 6px; }
    .pt-am-item {
      display: flex;
      align-items: center;
      gap: 10px;
      padding: 9px 10px;
      border-radius: 6px;
      text-decoration: none;
      color: #374151;
      font-size: 13px;
      font-weight: 500;
      transition: background 0.15s ease, color 0.15s ease;
    }
    .pt-am-item:hover { background: #f3f4f6; color: #111827; }
    .pt-am-item .material-symbols-outlined { font-size: 18px; color: #6b7280; }
    .pt-am-item.current {
      background: #eff6ff;
      color: #1d4ed8;
      font-weight: 600;
      pointer-events: none;
    }
    .pt-am-item.current .material-symbols-outlined { color: #1d4ed8; }
    .pt-am-divider { height: 1px; background: #f3f4f6; margin: 5px 0; }
    .pt-am-item.danger { color: #b91c1c; }
    .pt-am-item.danger .material-symbols-outlined { color: #b91c1c; }
    .pt-am-item.danger:hover { background: #fef2f2; }

    .pt-main { padding: 28px 0 56px; min-height: calc(100vh - 180px); animation: ptFadeIn 0.2s ease; }
    @keyframes ptFadeIn { from { opacity: 0; transform: translateY(4px); } to { opacity: 1; transform: translateY(0); } }
    .pt-panel {
      background: #fff;
      border: 1px solid #e5e7eb;
      border-radius: 8px;
      padding: 20px 22px;
    }
    .pt-footer {
      background: #fff;
      border-top: 1px solid #e5e7eb;
      padding: 24px 0;
      font-size: 13px;
      color: #6b7280;
    }
    .pt-footer-inner {
      display: flex;
      justify-content: space-between;
      align-items: center;
      flex-wrap: wrap;
      gap: 12px;
    }
    @media (max-width: 900px) {
      .pt-header-inner { height: auto; padding: 12px 0; flex-wrap: wrap; }
      .pt-nav { order: 3; width: 100%; overflow-x: auto; padding-top: 8px; border-top: 1px solid #f3f4f6; }
    }
  </style>
</head>
<body>
  <div class="pt-topbar">
    <div class="pt-wrap pt-topbar-inner">
      <div style="display:flex; gap:16px; flex-wrap:wrap;">
        <span class="pt-topbar-item">
          <span class="material-symbols-outlined">call</span>
          <span>Tổng đài CSKH: <strong><?= e($hotline) ?></strong></span>
        </span>
        <span class="pt-topbar-item">
          <span class="material-symbols-outlined">schedule</span>
          <span>Tiếp nhận &amp; phát hàng: 07:30 – 21:00 hàng ngày</span>
        </span>
      </div>
      <div class="pt-topbar-item">
        <span class="material-symbols-outlined">verified_user</span>
        <span>Chuyển phát nhanh toàn quốc</span>
      </div>
    </div>
  </div>

  <header class="pt-header">
    <div class="pt-wrap pt-header-inner">
      <a href="/portal.php" class="pt-brand">
        <span class="pt-brand-icon">
          <span class="material-symbols-outlined">local_shipping</span>
        </span>
        <span>
          <span class="pt-brand-name"><?= e($brandName) ?></span>
          <span class="pt-brand-sub">Dịch vụ chuyển phát nhanh</span>
        </span>
      </a>

      <nav class="pt-nav" aria-label="Điều hướng chính">
        <a href="/portal.php" class="<?= $activeNav === 'portal' ? 'active' : '' ?>">
          <span class="material-symbols-outlined">search</span>
          <span>Tra cứu vận đơn</span>
        </a>
        <a href="/shipping_fee.php" class="<?= $activeNav === 'shipping_fee' ? 'active' : '' ?>">
          <span class="material-symbols-outlined">calculate</span>
          <span>Ước tính cước</span>
        </a>
        <a href="/branches.php" class="<?= $activeNav === 'branches' ? 'active' : '' ?>">
          <span class="material-symbols-outlined">location_on</span>
          <span>Bưu cục</span>
        </a>
        <?php if ($isCustomer): ?>
          <a href="/customer_orders.php" class="<?= $activeNav === 'customer_orders' ? 'active' : '' ?>">
            <span class="material-symbols-outlined">inventory_2</span>
            <span>Đơn hàng của tôi</span>
          </a>
          <a href="/create_order.php" class="<?= $activeNav === 'create_order' ? 'active' : '' ?>">
            <span class="material-symbols-outlined">add_box</span>
            <span>Tạo vận đơn</span>
          </a>
        <?php endif; ?>
      </nav>

      <div class="pt-auth">
        <?php if ($isCustomer): ?>
          <button type="button" class="pt-account-btn" id="ptAccountBtn" aria-expanded="false" aria-haspopup="true">
            <span class="pt-avatar"><?= e(portal_initials((string) $user['full_name'])) ?></span>
            <span class="pt-account-name"><?= e($user['full_name']) ?></span>
            <span class="material-symbols-outlined pt-account-chevron">expand_more</span>
          </button>

          <div class="pt-account-menu" id="ptAccountMenu" role="menu">
            <div class="pt-am-head">
              <span class="pt-avatar"><?= e(portal_initials((string) $user['full_name'])) ?></span>
              <div style="min-width:0;">
                <div style="font-size:13.5px; font-weight:700; color:#111827; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;"><?= e($user['full_name']) ?></div>
                <div style="font-size:12px; color:#6b7280;">@<?= e((string) ($user['username'] ?? '')) ?> · Khách hàng</div>
              </div>
            </div>
            <div class="pt-am-list">
              <?php if ($activeNav === 'profile'): ?>
                <span class="pt-am-item current" aria-current="page">
                  <span class="material-symbols-outlined">manage_accounts</span>
                  <span>Tài khoản &amp; Bảo mật</span>
                </span>
              <?php else: ?>
                <a href="/profile.php" class="pt-am-item" role="menuitem">
                  <span class="material-symbols-outlined">manage_accounts</span>
                  <span>Tài khoản &amp; Bảo mật</span>
                </a>
              <?php endif; ?>
              <div class="pt-am-divider"></div>
              <a href="/logout.php?redirect=/portal.php" class="pt-am-item danger" role="menuitem">
                <span class="material-symbols-outlined">logout</span>
                <span>Đăng xuất</span>
              </a>
            </div>
          </div>
        <?php elseif ($user): ?>
          <a href="/logout.php?redirect=/portal.php" class="pt-btn">
            <span class="material-symbols-outlined">logout</span>
            <span>Đăng xuất phiên hiện tại</span>
          </a>
        <?php else: ?>
          <a href="/login.php" class="pt-btn">
            <span class="material-symbols-outlined">login</span>
            <span>Đăng nhập</span>
          </a>
          <a href="/register.php" class="pt-btn pt-btn-primary">
            <span class="material-symbols-outlined">person_add</span>
            <span>Đăng ký</span>
          </a>
        <?php endif; ?>
      </div>
    </div>
  </header>

  <main class="pt-main">
    <div class="pt-wrap">
    <?php
}

function render_portal_footer(): void
{
    $settings = get_system_settings();
    $brandName = $settings['company_name'] ?? 'DelayGuard Express';
    ?>
    </div>
  </main>

  <footer class="pt-footer">
    <div class="pt-wrap pt-footer-inner">
      <div><strong><?= e($brandName) ?></strong> — Dịch vụ vận tải &amp; chuyển phát nhanh</div>
      <div style="display:flex; gap:18px; flex-wrap:wrap;">
        <a href="/portal.php" style="color:#4b5563; text-decoration:none;">Tra cứu vận đơn</a>
        <a href="/shipping_fee.php" style="color:#4b5563; text-decoration:none;">Ước tính cước</a>
        <a href="/branches.php" style="color:#4b5563; text-decoration:none;">Mạng lưới bưu cục</a>
        <a href="/register.php" style="color:#4b5563; text-decoration:none;">Đăng ký gửi hàng</a>
      </div>
    </div>
  </footer>
  <script>
    (function () {
      var btn = document.getElementById('ptAccountBtn');
      var menu = document.getElementById('ptAccountMenu');
      if (!btn || !menu) return;
      btn.addEventListener('click', function (e) {
        e.stopPropagation();
        var open = menu.classList.toggle('open');
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
      });
      document.addEventListener('click', function (e) {
        if (!menu.contains(e.target) && !btn.contains(e.target)) {
          menu.classList.remove('open');
          btn.setAttribute('aria-expanded', 'false');
        }
      });
      document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
          menu.classList.remove('open');
          btn.setAttribute('aria-expanded', 'false');
        }
      });
    })();
  </script>
</body>
</html>
    <?php
}
