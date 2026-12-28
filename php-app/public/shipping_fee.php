<?php
declare(strict_types=1);

require_once __DIR__ . '/../views/portal_layout.php';
require_once __DIR__ . '/../src/geo_data.php';

$user = current_user();
$isCustomer = $user && (($user['role'] ?? '') === 'customer');
$locations = get_vietnam_locations();

render_portal_header('Ước tính cước phí', 'shipping_fee');
?>
<style>
  .fee-grid { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1.3fr); gap: 20px; align-items: start; }
  @media (max-width: 860px) { .fee-grid { grid-template-columns: 1fr; } }
  .fee-field { margin-bottom: 14px; }
  .fee-label { display: block; font-size: 13px; font-weight: 600; color: #374151; margin-bottom: 5px; }
  .fee-hint { font-size: 12px; color: #6b7280; margin-top: 4px; }
  .fee-input, .fee-select {
    width: 100%; padding: 9px 11px; border: 1px solid #d1d5db;
    border-radius: 6px; font-size: 13.5px; background: #fff; color: #111827;
  }
  .fee-tbl { width: 100%; border-collapse: collapse; font-size: 13.5px; }
  .fee-tbl th { text-align: left; padding: 10px 8px; background: #f9fafb; border-bottom: 1px solid #e5e7eb; color: #4b5563; font-size: 12px; text-transform: uppercase; }
  .fee-tbl td { padding: 13px 8px; border-bottom: 1px solid #f3f4f6; vertical-align: middle; }
  .fee-tbl tr:last-child td { border-bottom: none; }
</style>

<div style="margin-bottom:20px;">
  <h1 style="margin:0 0 4px; font-size:22px; color:#111827;">Ước tính cước phí &amp; thời gian giao</h1>
  <p style="margin:0; font-size:13.5px; color:#6b7280;">Chọn tỉnh gửi và tỉnh nhận để hệ thống tự tính tuyến, cước VNĐ và ngày giao dự kiến.</p>
</div>

<div class="fee-grid">
  <section class="pt-panel">
    <h2 style="margin:0 0 14px; font-size:15px; color:#111827;">Thông tin tuyến &amp; kiện hàng</h2>

    <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">
      <div class="fee-field">
        <label class="fee-label" for="calcFrom">Gửi từ (Tỉnh/Thành)</label>
        <select id="calcFrom" class="fee-select">
          <?php foreach (array_keys($locations) as $pName): ?>
            <option value="<?= e($pName) ?>" <?= $pName === 'Hà Nội' ? 'selected' : '' ?>><?= e($pName) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="fee-field">
        <label class="fee-label" for="calcTo">Gửi đến (Tỉnh/Thành)</label>
        <select id="calcTo" class="fee-select">
          <?php foreach (array_keys($locations) as $pName): ?>
            <option value="<?= e($pName) ?>" <?= $pName === 'TP. Hồ Chí Minh' ? 'selected' : '' ?>><?= e($pName) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>

    <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">
      <div class="fee-field">
        <label class="fee-label" for="calcWeight">Khối lượng (kg)</label>
        <input type="number" id="calcWeight" class="fee-input" value="1.0" min="0.5" max="100" step="0.5">
      </div>
      <div class="fee-field">
        <label class="fee-label" for="calcItems">Số kiện hàng</label>
        <input type="number" id="calcItems" class="fee-input" value="1" min="1" max="20">
      </div>
    </div>

    <div class="fee-field">
      <label class="fee-label" for="calcValue">Giá trị hàng hóa khai báo (VNĐ)</label>
      <input type="number" id="calcValue" class="fee-input" value="300000" min="0" step="50000">
      <div class="fee-hint">Miễn phí bảo hiểm cho đơn dưới 1.000.000 ₫ (từ 1.000.000 ₫ tính 0,5%).</div>
    </div>
  </section>

  <section class="pt-panel">
    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:14px;">
      <h2 style="margin:0; font-size:15px; color:#111827;">Bảng cước &amp; chỉ tiêu thời gian</h2>
      <span id="calcZoneLabel" style="font-size:12px; font-weight:600; background:#eff6ff; color:#1d4ed8; padding:3px 9px; border-radius:4px;">Liên miền</span>
    </div>

    <table class="fee-tbl">
      <thead>
        <tr>
          <th>Gói dịch vụ</th>
          <th>Chỉ tiêu thời gian</th>
          <th style="text-align:right;">Tổng cước (VNĐ)</th>
        </tr>
      </thead>
      <tbody id="calcBody"></tbody>
    </table>

    <div style="margin-top:18px; padding-top:14px; border-top:1px solid #f3f4f6; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
      <span id="calcInsNote" style="font-size:12.5px; color:#6b7280;">Phí bảo hiểm khai giá: 0 ₫</span>
      <?php if ($isCustomer): ?>
        <a href="/create_order.php" class="pt-btn pt-btn-primary">
          <span class="material-symbols-outlined">add_box</span>
          <span>Tạo vận đơn ngay</span>
        </a>
      <?php else: ?>
        <a href="/login.php" class="pt-btn pt-btn-primary">
          <span class="material-symbols-outlined">login</span>
          <span>Đăng nhập để tạo đơn</span>
        </a>
      <?php endif; ?>
    </div>
  </section>
</div>

<script>
const vnLocations = <?= json_encode($locations, JSON_UNESCAPED_UNICODE) ?>;

function fmtVnd(n) {
  return Math.round(n).toLocaleString('vi-VN') + ' ₫';
}

function updateQuote() {
  const fromP = document.getElementById('calcFrom').value;
  const toP = document.getElementById('calcTo').value;
  const weight = Math.max(0.5, parseFloat(document.getElementById('calcWeight').value || '1'));
  const items = Math.max(1, parseInt(document.getElementById('calcItems').value || '1', 10));
  const val = Math.max(0, parseFloat(document.getElementById('calcValue').value || '0'));

  let zone = 'national', zLabel = 'Liên miền (Khác miền)';
  if (fromP === toP) {
    zone = 'local'; zLabel = 'Nội tỉnh / Nội thành';
  } else if (vnLocations[fromP] && vnLocations[toP] && vnLocations[fromP].region === vnLocations[toP].region) {
    zone = 'regional'; zLabel = 'Cận vùng (Cùng miền)';
  }
  document.getElementById('calcZoneLabel').textContent = `${fromP} → ${toP} · ${zLabel}`;

  const zoneDaysAdd = zone === 'local' ? 0 : (zone === 'regional' ? 2 : 4);
  const baseTable = {
    express:  { local: 35000, regional: 50000, national: 65000, perKg: 8000, days: 2 + zoneDaysAdd, name: 'Chuyển phát Hỏa tốc', desc: 'Ưu tiên kết nối tuyến đầu' },
    standard: { local: 22000, regional: 30000, national: 38000, perKg: 5000, days: 4 + zoneDaysAdd, name: 'Chuyển phát Tiêu chuẩn', desc: 'Cân bằng giữa chi phí và tốc độ' },
    economy:  { local: 16000, regional: 22000, national: 28000, perKg: 3500, days: 7 + zoneDaysAdd, name: 'Chuyển phát Tiết kiệm', desc: 'Tối ưu cước cho hàng khối lượng lớn' }
  };

  const extraWeight = Math.max(0, weight - 1.0);
  const extraItemFee = Math.max(0, items - 1) * 5000;
  const insurance = val >= 1000000 ? Math.round((val * 0.005) / 1000) * 1000 : 0;

  document.getElementById('calcInsNote').textContent = insurance > 0
    ? `Đã bao gồm phí bảo hiểm khai giá (0,5%): ${fmtVnd(insurance)}`
    : 'Phí bảo hiểm khai giá: 0 ₫ (Miễn phí cho đơn dưới 1.000.000 ₫)';

  const tbody = document.getElementById('calcBody');
  tbody.innerHTML = '';
  Object.values(baseTable).forEach(p => {
    const baseFee = Math.round((p[zone] + extraWeight * p.perKg + extraItemFee) / 1000) * 1000;
    const total = baseFee + insurance;
    const d = new Date();
    d.setDate(d.getDate() + p.days);
    const dateStr = d.toISOString().slice(0, 10);
    const tr = document.createElement('tr');
    tr.innerHTML = `
      <td>
        <strong>${p.name}</strong>
        <div style="font-size:12px; color:#6b7280;">${p.desc}</div>
      </td>
      <td>
        <strong>${p.days} ngày</strong>
        <div style="font-size:12px; color:#6b7280;">Dự kiến ${dateStr}</div>
      </td>
      <td style="text-align:right; font-weight:700; font-size:15px; color:#1d4ed8;">${fmtVnd(total)}</td>
    `;
    tbody.appendChild(tr);
  });
}

['calcFrom', 'calcTo', 'calcWeight', 'calcItems', 'calcValue'].forEach(id => {
  document.getElementById(id).addEventListener('input', updateQuote);
  document.getElementById(id).addEventListener('change', updateQuote);
});
updateQuote();
</script>
<?php render_portal_footer(); ?>
