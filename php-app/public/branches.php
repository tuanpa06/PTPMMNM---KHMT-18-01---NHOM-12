<?php
declare(strict_types=1);

require_once __DIR__ . '/../views/portal_layout.php';
require_once __DIR__ . '/../src/geo_data.php';

$branches = get_company_branches();

render_portal_header('Mạng lưới bưu cục', 'branches');
?>
<style>
  .br-filter { display: flex; gap: 10px; flex-wrap: wrap; margin-bottom: 16px; }
  .br-input, .br-select { padding: 9px 11px; border: 1px solid #d1d5db; border-radius: 6px; font-size: 13.5px; background: #fff; }
  .br-tbl { width: 100%; border-collapse: collapse; font-size: 13.5px; }
  .br-tbl th { text-align: left; padding: 10px 8px; background: #f9fafb; border-bottom: 1px solid #e5e7eb; color: #4b5563; font-size: 12px; text-transform: uppercase; }
  .br-tbl td { padding: 12px 8px; border-bottom: 1px solid #f3f4f6; }
  .br-tbl tr:last-child td { border-bottom: none; }
</style>

<div style="margin-bottom:20px;">
  <h1 style="margin:0 0 4px; font-size:22px; color:#111827;">Mạng lưới bưu cục &amp; điểm gửi hàng</h1>
  <p style="margin:0; font-size:13.5px; color:#6b7280;">Tra cứu địa chỉ bưu cục tiếp nhận và kho trung chuyển theo khu vực.</p>
</div>

<div class="pt-panel">
  <div class="br-filter">
    <select id="brRegion" class="br-select">
      <option value="">Tất cả khu vực</option>
      <option value="bac">Miền Bắc</option>
      <option value="trung">Miền Trung</option>
      <option value="nam">Miền Nam</option>
    </select>
    <input type="text" id="brSearch" class="br-input" placeholder="Tìm theo tên bưu cục, tỉnh/thành hoặc địa chỉ..." style="flex:1; min-width:240px;">
  </div>

  <div style="overflow-x:auto;">
    <table class="br-tbl" id="brTable">
      <thead>
        <tr>
          <th>Tên bưu cục / Kho</th>
          <th>Tỉnh / Thành</th>
          <th>Địa chỉ</th>
          <th>Điện thoại</th>
          <th>Giờ làm việc</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($branches as $b): ?>
          <tr data-region="<?= e($b['region']) ?>" data-text="<?= e(mb_strtolower($b['name'] . ' ' . $b['city'] . ' ' . $b['address'])) ?>">
            <td><strong><?= e($b['name']) ?></strong></td>
            <td><?= e($b['city']) ?></td>
            <td><?= e($b['address']) ?></td>
            <td><?= e($b['phone']) ?></td>
            <td><?= e($b['hours']) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<script>
function filterBranches() {
  const region = document.getElementById('brRegion').value;
  const q = document.getElementById('brSearch').value.trim().toLowerCase();
  document.querySelectorAll('#brTable tbody tr').forEach(tr => {
    const okRegion = !region || tr.dataset.region === region;
    const okText = !q || tr.dataset.text.includes(q);
    tr.style.display = (okRegion && okText) ? '' : 'none';
  });
}
document.getElementById('brRegion').addEventListener('change', filterBranches);
document.getElementById('brSearch').addEventListener('input', filterBranches);
</script>
<?php render_portal_footer(); ?>
