<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/db.php';
require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/ml_client.php';
require_once __DIR__ . '/../src/settings_service.php';
require_once __DIR__ . '/../src/geo_data.php';

$user = require_login();
$pdo = db();
$isCustomer = (($user['role'] ?? '') === 'customer');
$locations = get_vietnam_locations();

$flash = '';
$flashType = 'success';

$stmt = $pdo->prepare('SELECT id, username, full_name, phone, province, district, address_detail, role, created_at FROM users WHERE id = :id LIMIT 1');
$stmt->execute([':id' => (int) $user['id']]);
$account = $stmt->fetch() ?: $user;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf($_POST['csrf_token'] ?? null)) {
        $flash = 'Phiên biểu mẫu hết hạn (CSRF). Vui lòng thử lại.';
        $flashType = 'error';
    } else {
        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'update_profile') {
            $newName  = trim((string) ($_POST['full_name'] ?? ''));
            $newPhone = trim((string) ($_POST['phone'] ?? ''));
            $newProv  = trim((string) ($_POST['province'] ?? ''));
            $newDist  = trim((string) ($_POST['district'] ?? ''));
            $newAddr  = trim((string) ($_POST['address_detail'] ?? ''));

            if (mb_strlen($newName) < 2 || mb_strlen($newName) > 100) {
                $flash = 'Họ tên hiển thị phải từ 2 đến 100 ký tự.';
                $flashType = 'error';
            } elseif ($newPhone !== '' && !preg_match('/^[0-9+\-\s]{8,16}$/', $newPhone)) {
                $flash = 'Số điện thoại không đúng định dạng.';
                $flashType = 'error';
            } elseif ($newProv !== '' && !isset($locations[$newProv])) {
                $flash = 'Tỉnh/Thành phố được chọn không hợp lệ.';
                $flashType = 'error';
            } else {
                $upd = $pdo->prepare(
                    'UPDATE users
                     SET full_name = :n, phone = :ph, province = :prov, district = :dist, address_detail = :addr
                     WHERE id = :id'
                );
                $upd->execute([
                    ':n'    => $newName,
                    ':ph'   => $newPhone !== '' ? $newPhone : null,
                    ':prov' => $newProv !== '' ? $newProv : null,
                    ':dist' => $newDist !== '' ? $newDist : null,
                    ':addr' => $newAddr !== '' ? $newAddr : null,
                    ':id'   => (int) $user['id'],
                ]);

                foreach ($_SESSION as $k => $v) {
                    if (is_array($v) && isset($v['id'], $v['full_name']) && (int) $v['id'] === (int) $user['id']) {
                        $_SESSION[$k]['full_name'] = $newName;
                        if (array_key_exists('phone', $v)) {
                            $_SESSION[$k]['phone'] = $newPhone;
                        }
                    }
                }

                $account['full_name'] = $newName;
                $account['phone'] = $newPhone;
                $account['province'] = $newProv;
                $account['district'] = $newDist;
                $account['address_detail'] = $newAddr;
                $flash = 'Đã cập nhật thông tin tài khoản và địa chỉ mặc định.';
            }
        } elseif ($action === 'change_password') {
            $currentPwd = (string) ($_POST['current_password'] ?? '');
            $newPwd     = (string) ($_POST['new_password'] ?? '');
            $confirmPwd = (string) ($_POST['confirm_password'] ?? '');

            $pwdStmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = :id LIMIT 1');
            $pwdStmt->execute([':id' => (int) $user['id']]);
            $hash = (string) $pwdStmt->fetchColumn();

            if (!password_verify($currentPwd, $hash)) {
                $flash = 'Mật khẩu hiện tại không chính xác.';
                $flashType = 'error';
            } elseif (strlen($newPwd) < 6) {
                $flash = 'Mật khẩu mới phải có tối thiểu 6 ký tự.';
                $flashType = 'error';
            } elseif ($newPwd !== $confirmPwd) {
                $flash = 'Mật khẩu xác nhận không khớp.';
                $flashType = 'error';
            } else {
                $pdo->prepare('UPDATE users SET password_hash = :h WHERE id = :id')
                    ->execute([
                        ':h'  => password_hash($newPwd, PASSWORD_DEFAULT),
                        ':id' => (int) $user['id'],
                    ]);
                $flash = 'Đã đổi mật khẩu thành công.';
            }
        }
    }
}

if ($isCustomer) {
    require_once __DIR__ . '/../views/portal_layout.php';
    render_portal_header('Tài khoản & Bảo mật', 'profile');
} else {
    require_once __DIR__ . '/../views/layout.php';
    render_header('Tài khoản & Bảo mật', 'profile', ml_health());
}

$roleText = match ($account['role'] ?? '') {
    'leader'   => 'Quản trị điều phối',
    'staff'    => 'Nhân viên vận hành',
    'customer' => 'Khách hàng',
    default    => (string) ($account['role'] ?? ''),
};
?>
<style>
  .pf-head { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 18px; }
  .pf-head h1 { margin: 0 0 2px; font-size: 21px; font-weight: 700; color: #111827; }
  .pf-head p { margin: 0; font-size: 13.5px; color: #6b7280; }
  .pf-grid { display: grid; grid-template-columns: minmax(0, 1.15fr) minmax(0, 0.9fr); gap: 18px; align-items: start; }
  @media (max-width: 860px) { .pf-grid { grid-template-columns: 1fr; } }
  .pf-panel { background: #fff; border: 1px solid #e5e7eb; border-radius: 8px; padding: 20px 22px; min-width: 0; }
  .pf-panel h2 { margin: 0 0 4px; font-size: 15px; font-weight: 600; color: #111827; }
  .pf-sub { margin: 0 0 16px; font-size: 13px; color: #6b7280; }
  .pf-row-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
  @media (max-width: 560px) { .pf-row-2 { grid-template-columns: 1fr; } }
  .pf-field { margin-bottom: 14px; }
  .pf-label { display: block; font-size: 12.5px; font-weight: 600; color: #374151; margin-bottom: 5px; }
  .pf-input, .pf-select { width: 100%; padding: 9px 11px; border: 1px solid #d1d5db; border-radius: 6px; font-size: 13.5px; color: #111827; background: #fff; box-sizing: border-box; }
  .pf-input:disabled { background: #f9fafb; color: #6b7280; }
  .pf-btn { display: inline-flex; align-items: center; gap: 6px; padding: 9px 15px; border-radius: 6px; font-size: 13px; font-weight: 600; cursor: pointer; text-decoration: none; border: 1px solid #d1d5db; background: #fff; color: #1f2937; }
  .pf-btn:hover { background: #f9fafb; }
  .pf-btn-primary { background: #1d4ed8; border-color: #1d4ed8; color: #fff; }
  .pf-btn-primary:hover { background: #1e40af; }
  .pf-notice { padding: 10px 14px; border-radius: 6px; margin-bottom: 16px; font-size: 13px; border: 1px solid; }
</style>

<div class="pf-head">
  <div>
    <h1>Tài khoản &amp; Bảo mật</h1>
    <p>Cập nhật thông tin liên hệ, địa chỉ lấy hàng mặc định và mật khẩu đăng nhập</p>
  </div>
  <a href="<?= $isCustomer ? '/customer_orders.php' : '/dashboard.php' ?>" class="pf-btn">
    <span class="material-symbols-outlined">arrow_back</span>
    <span>Quay lại</span>
  </a>
</div>

<?php if ($flash !== ''): ?>
  <div class="pf-notice" style="<?= $flashType === 'success' ? 'background:#f0fdf4; border-color:#bbf7d0; color:#166534;' : 'background:#fef2f2; border-color:#fecaca; color:#991b1b;' ?>">
    <?= e($flash) ?>
  </div>
<?php endif; ?>

<div class="pf-grid">
  <section class="pf-panel">
    <h2>Thông tin cá nhân &amp; Địa chỉ lấy hàng</h2>
    <p class="pf-sub">Địa chỉ lưu tại đây sẽ tự động điền vào mục Người gửi mỗi khi bạn tạo vận đơn mới.</p>

    <form method="post">
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="action" value="update_profile">

      <div class="pf-row-2">
        <div class="pf-field">
          <label class="pf-label">Tên đăng nhập</label>
          <input type="text" class="pf-input" value="<?= e((string) ($account['username'] ?? '')) ?>" disabled>
        </div>
        <div class="pf-field">
          <label class="pf-label">Vai trò</label>
          <input type="text" class="pf-input" value="<?= e($roleText) ?>" disabled>
        </div>
      </div>

      <div class="pf-row-2">
        <div class="pf-field">
          <label class="pf-label" for="pfFullName">Họ tên / Tên cửa hàng</label>
          <input id="pfFullName" type="text" name="full_name" class="pf-input" value="<?= e((string) ($account['full_name'] ?? '')) ?>" required maxlength="100">
        </div>
        <div class="pf-field">
          <label class="pf-label" for="pfPhone">Số điện thoại</label>
          <input id="pfPhone" type="text" name="phone" class="pf-input" value="<?= e((string) ($account['phone'] ?? '')) ?>" placeholder="09xxxxxxxx">
        </div>
      </div>

      <?php if ($isCustomer): ?>
        <div class="pf-row-2">
          <div class="pf-field">
            <label class="pf-label" for="pfProv">Tỉnh / Thành phố của Shop</label>
            <select id="pfProv" name="province" class="pf-select">
              <option value="">-- Chọn Tỉnh / Thành phố --</option>
              <?php foreach (array_keys($locations) as $provName): ?>
                <option value="<?= e($provName) ?>" <?= ($account['province'] ?? '') === $provName ? 'selected' : '' ?>><?= e($provName) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="pf-field">
            <label class="pf-label" for="pfDist">Quận / Huyện</label>
            <select id="pfDist" name="district" class="pf-select">
              <option value="">-- Chọn Quận / Huyện --</option>
            </select>
          </div>
        </div>

        <div class="pf-field">
          <label class="pf-label" for="pfAddr">Số nhà, tên đường (địa chỉ lấy hàng)</label>
          <input id="pfAddr" type="text" name="address_detail" class="pf-input" value="<?= e((string) ($account['address_detail'] ?? '')) ?>" placeholder="VD: Số 16 ngõ 20 đường Xuân Thủy">
        </div>
      <?php endif; ?>

      <button type="submit" class="pf-btn pf-btn-primary">
        <span class="material-symbols-outlined">save</span>
        <span>Lưu thay đổi</span>
      </button>
    </form>
  </section>

  <section class="pf-panel" id="password">
    <h2>Đổi mật khẩu</h2>
    <p class="pf-sub">Nên sử dụng mật khẩu có ít nhất 6 ký tự và không dùng chung với dịch vụ khác.</p>

    <form method="post">
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="action" value="change_password">

      <div class="pf-field">
        <label class="pf-label" for="pfCurPwd">Mật khẩu hiện tại</label>
        <input id="pfCurPwd" type="password" name="current_password" class="pf-input" required autocomplete="current-password">
      </div>

      <div class="pf-field">
        <label class="pf-label" for="pfNewPwd">Mật khẩu mới</label>
        <input id="pfNewPwd" type="password" name="new_password" class="pf-input" required minlength="6" autocomplete="new-password">
      </div>

      <div class="pf-field">
        <label class="pf-label" for="pfConfPwd">Xác nhận mật khẩu mới</label>
        <input id="pfConfPwd" type="password" name="confirm_password" class="pf-input" required minlength="6" autocomplete="new-password">
      </div>

      <button type="submit" class="pf-btn pf-btn-primary">
        <span class="material-symbols-outlined">lock_reset</span>
        <span>Cập nhật mật khẩu</span>
      </button>
    </form>
  </section>
</div>

<?php if ($isCustomer): ?>
<script>
const vnLocations = <?= json_encode($locations, JSON_UNESCAPED_UNICODE) ?>;
const savedDist = <?= json_encode((string) ($account['district'] ?? ''), JSON_UNESCAPED_UNICODE) ?>;
const provSel = document.getElementById('pfProv');
const distSel = document.getElementById('pfDist');

function syncProfileDistricts(selectedDist) {
  const p = provSel.value;
  distSel.innerHTML = '<option value="">-- Chọn Quận / Huyện --</option>';
  if (vnLocations[p]) {
    vnLocations[p].districts.forEach(d => {
      const opt = document.createElement('option');
      opt.value = d;
      opt.textContent = d;
      if (d === selectedDist) opt.selected = true;
      distSel.appendChild(opt);
    });
  }
}
provSel.addEventListener('change', () => syncProfileDistricts(''));
syncProfileDistricts(savedDist);
</script>
<?php endif; ?>

<?php
if ($isCustomer) {
    render_portal_footer();
} else {
    render_footer();
}
