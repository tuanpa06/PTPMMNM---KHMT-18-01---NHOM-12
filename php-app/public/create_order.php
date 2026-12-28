<?php
declare(strict_types=1);

require_once __DIR__ . '/../views/portal_layout.php';
require_once __DIR__ . '/../src/order_service.php';
require_once __DIR__ . '/../src/settings_service.php';
require_once __DIR__ . '/../src/geo_data.php';

$user = require_login();
if (($user['role'] ?? '') !== 'customer') {
    header('Location: /dashboard.php');
    exit;
}

$pdo = db();
$locations = get_vietnam_locations();

$uRow = $pdo->prepare('SELECT full_name, phone, province, district, address_detail FROM users WHERE id = :id');
$uRow->execute([':id' => (int) $user['id']]);
$userInfo = $uRow->fetch() ?: ['full_name' => $user['full_name'], 'phone' => '', 'province' => '', 'district' => '', 'address_detail' => ''];

$error = '';
$form = [
    'sender_name'       => (string) ($userInfo['full_name'] ?? $user['full_name']),
    'sender_phone'      => (string) ($userInfo['phone'] ?? ''),
    'sender_province'   => (string) ($userInfo['province'] ?: 'Hà Nội'),
    'sender_district'   => (string) ($userInfo['district'] ?: ''),
    'sender_detail'     => (string) ($userInfo['address_detail'] ?: ''),
    'save_shop_addr'    => empty($userInfo['province']) ? '1' : '0',
    'receiver_name'     => '',
    'receiver_phone'    => '',
    'receiver_province' => '',
    'receiver_district' => '',
    'receiver_detail'   => '',
    'service_type'      => 'standard',
    'product_code'      => 'HH-' . date('md'),
    'item_count'        => '1',
    'weight_kg'         => '1.0',
    'total_price'       => '300000',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf($_POST['csrf_token'] ?? null)) {
        $error = 'Phiên biểu mẫu hết hạn (CSRF). Vui lòng thử lại.';
    } else {
        foreach (array_keys($form) as $k) {
            if (isset($_POST[$k])) {
                $form[$k] = trim((string) $_POST[$k]);
            }
        }
        $form['save_shop_addr'] = isset($_POST['save_shop_addr']) ? '1' : '0';

        $items  = (int) $form['item_count'];
        $weight = (float) $form['weight_kg'];
        $price  = (float) $form['total_price'];
        $serviceType = in_array($form['service_type'], ['express', 'standard', 'economy'], true)
            ? $form['service_type'] : 'standard';

        $sProv = $form['sender_province'];
        $sDist = $form['sender_district'];
        $rProv = $form['receiver_province'];
        $rDist = $form['receiver_district'];

        if ($form['sender_name'] === '' || $form['sender_phone'] === '' || $form['sender_detail'] === '') {
            $error = 'Vui lòng nhập đầy đủ tên, số điện thoại và số nhà/đường của người gửi (Shop).';
        } elseif (!isset($locations[$sProv]) || !in_array($sDist, $locations[$sProv]['districts'], true)) {
            $error = 'Vui lòng chọn đầy đủ Tỉnh/Thành phố và Quận/Huyện lấy hàng của Shop.';
        } elseif ($form['receiver_name'] === '' || $form['receiver_phone'] === '' || $form['receiver_detail'] === '') {
            $error = 'Vui lòng nhập đầy đủ tên, số điện thoại và số nhà/đường của người nhận.';
        } elseif (!isset($locations[$rProv]) || !in_array($rDist, $locations[$rProv]['districts'], true)) {
            $error = 'Vui lòng chọn đầy đủ Tỉnh/Thành phố và Quận/Huyện của người nhận.';
        } elseif ($items <= 0 || $items > 50 || $weight <= 0 || $price < 0) {
            $error = 'Số kiện, khối lượng hoặc giá trị hàng hóa không hợp lệ.';
        } else {
            $senderFullAddr   = $form['sender_detail'] . ', ' . $sDist . ', ' . $sProv;
            $receiverFullAddr = $form['receiver_detail'] . ', ' . $rDist . ', ' . $rProv;

            $zoneInfo = determine_shipping_zone($sProv, $rProv);
            $quote = calc_shipping_plan_vnd($zoneInfo['zone'], $serviceType, $weight, $items, $price);

            $tz = new DateTimeZone('Asia/Ho_Chi_Minh');
            $now = new DateTimeImmutable('now', $tz);
            $promisedDate = $now->modify('+' . $quote['promised_days'] . ' days')->format('Y-m-d');
            $orderCode = 'DGE-' . $now->format('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));

            $pdo->beginTransaction();
            try {
                if ($form['save_shop_addr'] === '1') {
                    $pdo->prepare(
                        'UPDATE users SET province = :p, district = :d, address_detail = :a WHERE id = :id'
                    )->execute([
                        ':p'  => $sProv,
                        ':d'  => $sDist,
                        ':a'  => $form['sender_detail'],
                        ':id' => (int) $user['id'],
                    ]);
                }

                $ins = $pdo->prepare(
                    "INSERT INTO orders (
                        order_code, customer_id,
                        sender_name, sender_phone, sender_address, sender_province,
                        receiver_name, receiver_phone, receiver_address, receiver_province,
                        service_type, purchased_at, promised_date, promised_days,
                        item_count, total_price, total_freight,
                        delivery_status, current_stage
                    ) VALUES (
                        :code, :cid,
                        :sname, :sphone, :saddr, :sprov,
                        :rname, :rphone, :raddr, :rprov,
                        :stype, :pat, :pdate, :pdays,
                        :icount, :tprice, :tfreight,
                        'shipping', 'created'
                    )"
                );
                $ins->execute([
                    ':code'     => $orderCode,
                    ':cid'      => (int) $user['id'],
                    ':sname'    => $form['sender_name'],
                    ':sphone'   => $form['sender_phone'],
                    ':saddr'    => $senderFullAddr,
                    ':sprov'    => $sProv,
                    ':rname'    => $form['receiver_name'],
                    ':rphone'   => $form['receiver_phone'],
                    ':raddr'    => $receiverFullAddr,
                    ':rprov'    => $rProv,
                    ':stype'    => $serviceType,
                    ':pat'      => $now->format('Y-m-d H:i:s'),
                    ':pdate'    => $promisedDate,
                    ':pdays'    => $quote['promised_days'],
                    ':icount'   => $items,
                    ':tprice'   => round($price, 2),
                    ':tfreight' => $quote['freight'],
                ]);
                $orderId = (int) $pdo->lastInsertId();

                $itemIns = $pdo->prepare(
                    'INSERT INTO order_items (order_id, item_seq, product_code, price, freight_value)
                     VALUES (:oid, :seq, :pcode, :price, :freight)'
                );
                $unitPrice = round($price / $items, 2);
                $unitFreight = round($quote['freight'] / $items, 2);
                $basePcode = $form['product_code'] !== '' ? $form['product_code'] : 'HH-STD';
                for ($seq = 1; $seq <= $items; $seq++) {
                    $itemIns->execute([
                        ':oid'     => $orderId,
                        ':seq'     => $seq,
                        ':pcode'   => $items > 1 ? ($basePcode . '-' . $seq) : $basePcode,
                        ':price'   => $unitPrice,
                        ':freight' => $unitFreight,
                    ]);
                }

                $pdo->prepare(
                    "INSERT INTO order_tracking_events (order_id, stage_code, stage_label, location, note, created_by, created_at)
                     VALUES (:oid, 'created', 'Đã tiếp nhận đơn hàng điện tử', :loc, :note, :by, :cat)"
                )->execute([
                    ':oid'  => $orderId,
                    ':loc'  => 'Bưu cục tiếp nhận ' . $sDist . ', ' . $sProv,
                    ':note' => 'Tuyến ' . $sProv . ' → ' . $rProv . ' (' . $zoneInfo['label'] . '). Chờ bưu tá qua lấy hàng.',
                    ':by'   => (int) $user['id'],
                    ':cat'  => $now->format('Y-m-d H:i:s'),
                ]);

                $pdo->commit();

                $scoreRes = score_single_order($orderId);
                if ($scoreRes['ok'] ?? false) {
                    $th = get_ml_thresholds();
                    $pdo->prepare(
                        "UPDATE orders
                         SET risk_level = CASE
                             WHEN risk_score >= :h THEN 'high'
                             WHEN risk_score >= :m THEN 'medium'
                             ELSE 'low'
                         END
                         WHERE id = :id AND risk_score IS NOT NULL"
                    )->execute([':h' => $th['high'], ':m' => $th['medium'], ':id' => $orderId]);
                }

                header('Location: /print_bill.php?code=' . urlencode($orderCode) . '&created=1');
                exit;
            } catch (Throwable $ex) {
                $pdo->rollBack();
                $error = 'Không thể tạo vận đơn: ' . $ex->getMessage();
            }
        }
    }
}

render_portal_header('Tạo vận đơn mới', 'create_order');
?>
<style>
  .co-grid { display: grid; grid-template-columns: minmax(0, 1.45fr) minmax(0, 1fr); gap: 20px; align-items: start; }
  @media (max-width: 900px) { .co-grid { grid-template-columns: 1fr; } }
  .co-sec-title { font-size: 14.5px; font-weight: 700; color: #111827; margin: 0 0 12px; padding-bottom: 8px; border-bottom: 1px solid #f3f4f6; }
  .co-row-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 12px; }
  @media (max-width: 560px) { .co-row-2 { grid-template-columns: 1fr; } }
  .co-label { display: block; font-size: 12.5px; font-weight: 600; color: #374151; margin-bottom: 4px; }
  .co-hint { font-size: 11.5px; color: #6b7280; margin-top: 4px; }
  .co-input, .co-select { width: 100%; padding: 9px 10px; border: 1px solid #d1d5db; border-radius: 6px; font-size: 13.5px; background: #fff; color: #111827; }
  .co-route-box { background: #eff6ff; border: 1px solid #bfdbfe; border-radius: 6px; padding: 10px 12px; margin-bottom: 14px; font-size: 13px; color: #1e3a8a; display: flex; align-items: center; gap: 8px; }
  .co-summary-row { display: flex; justify-content: space-between; gap: 10px; padding: 8px 0; border-bottom: 1px solid #f3f4f6; font-size: 13.5px; }
  .co-summary-row:last-child { border-bottom: none; }
</style>

<div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:18px;">
  <div>
    <h1 style="margin:0 0 2px; font-size:21px; color:#111827;">Tạo vận đơn gửi hàng</h1>
    <p style="margin:0; font-size:13.5px; color:#6b7280;">Chọn địa chỉ gửi và nhận để hệ thống tự tính tuyến vận chuyển, cước phí và ngày giao cam kết.</p>
  </div>
  <a href="/customer_orders.php" class="pt-btn">
    <span class="material-symbols-outlined">arrow_back</span>
    <span>Quay lại</span>
  </a>
</div>

<?php if ($error !== ''): ?>
  <div style="background:#fef2f2; border:1px solid #fecaca; color:#991b1b; padding:10px 14px; border-radius:6px; margin-bottom:16px; font-size:13.5px;">
    <?= e($error) ?>
  </div>
<?php endif; ?>

<form method="post" class="co-grid">
  <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">

  <div class="pt-panel">
    <div class="co-sec-title">1. Thông tin người gửi (Địa chỉ lấy hàng của Shop)</div>
    <div class="co-row-2">
      <div>
        <label class="co-label">Họ tên / Cửa hàng gửi</label>
        <input type="text" name="sender_name" class="co-input" value="<?= e($form['sender_name']) ?>" required>
      </div>
      <div>
        <label class="co-label">Số điện thoại gửi</label>
        <input type="text" name="sender_phone" class="co-input" value="<?= e($form['sender_phone']) ?>" required>
      </div>
    </div>
    <div class="co-row-2">
      <div>
        <label class="co-label" for="sProv">Tỉnh / Thành phố gửi</label>
        <select name="sender_province" id="sProv" class="co-select" required>
          <option value="">-- Chọn Tỉnh / Thành phố --</option>
          <?php foreach (array_keys($locations) as $pName): ?>
            <option value="<?= e($pName) ?>" <?= $form['sender_province'] === $pName ? 'selected' : '' ?>><?= e($pName) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div>
        <label class="co-label" for="sDist">Quận / Huyện gửi</label>
        <select name="sender_district" id="sDist" class="co-select" required>
          <option value="">-- Chọn Quận / Huyện --</option>
        </select>
      </div>
    </div>
    <div style="margin-bottom:8px;">
      <label class="co-label">Số nhà, tên đường lấy hàng</label>
      <input type="text" name="sender_detail" class="co-input" value="<?= e($form['sender_detail']) ?>" placeholder="VD: Số 88 Xuân Thủy" required>
    </div>
    <label style="display:inline-flex; align-items:center; gap:6px; font-size:12.5px; color:#4b5563; cursor:pointer; margin-bottom:6px;">
      <input type="checkbox" name="save_shop_addr" value="1" <?= $form['save_shop_addr'] === '1' ? 'checked' : '' ?>>
      <span>Lưu làm địa chỉ lấy hàng mặc định của Shop cho các đơn sau</span>
    </label>

    <div class="co-sec-title" style="margin-top:18px;">2. Thông tin người nhận</div>
    <div class="co-row-2">
      <div>
        <label class="co-label">Họ tên người nhận</label>
        <input type="text" name="receiver_name" class="co-input" value="<?= e($form['receiver_name']) ?>" placeholder="Nguyễn Văn A" required>
      </div>
      <div>
        <label class="co-label">Số điện thoại nhận</label>
        <input type="text" name="receiver_phone" class="co-input" value="<?= e($form['receiver_phone']) ?>" placeholder="09xxxxxxxx" required>
      </div>
    </div>
    <div class="co-row-2">
      <div>
        <label class="co-label" for="rProv">Tỉnh / Thành phố nhận</label>
        <select name="receiver_province" id="rProv" class="co-select" required>
          <option value="">-- Chọn Tỉnh / Thành phố --</option>
          <?php foreach (array_keys($locations) as $pName): ?>
            <option value="<?= e($pName) ?>" <?= $form['receiver_province'] === $pName ? 'selected' : '' ?>><?= e($pName) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div>
        <label class="co-label" for="rDist">Quận / Huyện nhận</label>
        <select name="receiver_district" id="rDist" class="co-select" required>
          <option value="">-- Chọn Quận / Huyện --</option>
        </select>
      </div>
    </div>
    <div style="margin-bottom:12px;">
      <label class="co-label">Số nhà, tên đường giao hàng</label>
      <input type="text" name="receiver_detail" class="co-input" value="<?= e($form['receiver_detail']) ?>" placeholder="VD: Số 16 ngõ 45 Cầu Giấy" required>
    </div>

    <div class="co-sec-title" style="margin-top:18px;">3. Thông tin kiện hàng &amp; gói dịch vụ</div>
    <div class="co-row-2">
      <div>
        <label class="co-label">Gói dịch vụ</label>
        <select name="service_type" id="fService" class="co-select">
          <option value="express" <?= $form['service_type'] === 'express' ? 'selected' : '' ?>>Chuyển phát Hỏa tốc</option>
          <option value="standard" <?= $form['service_type'] === 'standard' ? 'selected' : '' ?>>Chuyển phát Tiêu chuẩn</option>
          <option value="economy" <?= $form['service_type'] === 'economy' ? 'selected' : '' ?>>Chuyển phát Tiết kiệm</option>
        </select>
      </div>
      <div>
        <label class="co-label">Mã hàng / Mô tả ngắn</label>
        <input type="text" name="product_code" class="co-input" value="<?= e($form['product_code']) ?>" required>
      </div>
    </div>

    <div class="co-row-2">
      <div>
        <label class="co-label">Số kiện / Mặt hàng</label>
        <input type="number" name="item_count" id="fItems" class="co-input" value="<?= e($form['item_count']) ?>" min="1" max="50" required>
      </div>
      <div>
        <label class="co-label">Khối lượng (kg)</label>
        <input type="number" name="weight_kg" id="fWeight" class="co-input" value="<?= e($form['weight_kg']) ?>" min="0.5" max="100" step="0.5" required>
      </div>
    </div>

    <div>
      <label class="co-label">Giá trị hàng hóa khai báo (VNĐ)</label>
      <input type="number" name="total_price" id="fPrice" class="co-input" value="<?= e($form['total_price']) ?>" min="0" step="10000" required>
      <div class="co-hint">Miễn phí bảo hiểm cho đơn dưới 1.000.000 ₫ (từ 1 triệu tính 0,5%).</div>
    </div>
  </div>

  <div class="pt-panel" style="position:sticky; top:84px;">
    <div class="co-sec-title">Tóm tắt tuyến &amp; cước vận chuyển</div>

    <div class="co-route-box">
      <span class="material-symbols-outlined" style="color:#1d4ed8;">route</span>
      <div>
        <div style="font-weight:700;" id="sumRouteTitle">Chọn Tỉnh gửi &amp; Tỉnh nhận</div>
        <div style="font-size:12px; color:#3b82f6;" id="sumZoneBadge">Tự động nhận diện tuyến vận chuyển</div>
      </div>
    </div>

    <div class="co-summary-row">
      <span style="color:#6b7280;">Gói dịch vụ</span>
      <strong id="sumService">Chuyển phát Tiêu chuẩn</strong>
    </div>
    <div class="co-summary-row">
      <span style="color:#6b7280;">Thời gian cam kết</span>
      <strong id="sumDays">-- ngày</strong>
    </div>
    <div class="co-summary-row">
      <span style="color:#6b7280;">Ngày giao dự kiến</span>
      <strong id="sumDate">--</strong>
    </div>
    <div class="co-summary-row">
      <span style="color:#6b7280;">Cước vận chuyển cơ bản</span>
      <strong id="sumBaseFee">--</strong>
    </div>
    <div class="co-summary-row">
      <span style="color:#6b7280;">Phí bảo hiểm khai giá</span>
      <strong id="sumInsFee">0 ₫</strong>
    </div>
    <div class="co-summary-row" style="padding-top:12px; margin-top:4px;">
      <span style="font-weight:700; color:#111827;">Tổng cước vận chuyển</span>
      <strong id="sumFee" style="font-size:20px; color:#1d4ed8;">--</strong>
    </div>

    <button type="submit" class="pt-btn pt-btn-primary" style="width:100%; justify-content:center; padding:11px; margin-top:16px;">
      <span class="material-symbols-outlined">check_circle</span>
      <span>Xác nhận tạo vận đơn &amp; In phiếu</span>
    </button>
  </div>
</form>

<script>
const vnLocations = <?= json_encode($locations, JSON_UNESCAPED_UNICODE) ?>;
const initSDist = <?= json_encode($form['sender_district'], JSON_UNESCAPED_UNICODE) ?>;
const initRDist = <?= json_encode($form['receiver_district'], JSON_UNESCAPED_UNICODE) ?>;

function populateDistricts(provId, distId, selectedDist) {
  const p = document.getElementById(provId).value;
  const sel = document.getElementById(distId);
  sel.innerHTML = '<option value="">-- Chọn Quận / Huyện --</option>';
  if (vnLocations[p]) {
    vnLocations[p].districts.forEach(d => {
      const opt = document.createElement('option');
      opt.value = d;
      opt.textContent = d;
      if (d === selectedDist) opt.selected = true;
      sel.appendChild(opt);
    });
  }
}

function fmtVnd(n) {
  return Math.round(n).toLocaleString('vi-VN') + ' ₫';
}

function detectZone(fromP, toP) {
  if (!fromP || !toP || !vnLocations[fromP] || !vnLocations[toP]) {
    return null;
  }
  if (fromP === toP) return { zone: 'local', label: 'Nội tỉnh / Nội thành' };
  if (vnLocations[fromP].region === vnLocations[toP].region) return { zone: 'regional', label: 'Cận vùng (Cùng miền)' };
  return { zone: 'national', label: 'Liên miền (Khác miền)' };
}

function refreshOrderSummary() {
  const fromP = document.getElementById('sProv').value;
  const toP = document.getElementById('rProv').value;
  const zInfo = detectZone(fromP, toP);

  const service = document.getElementById('fService').value;
  const items = Math.max(1, parseInt(document.getElementById('fItems').value || '1', 10));
  const weight = Math.max(0.5, parseFloat(document.getElementById('fWeight').value || '1'));
  const val = Math.max(0, parseFloat(document.getElementById('fPrice').value || '0'));

  const zone = zInfo ? zInfo.zone : 'local';
  if (zInfo) {
    document.getElementById('sumRouteTitle').textContent = `${fromP} → ${toP}`;
    document.getElementById('sumZoneBadge').textContent = `Tuyến tự động: ${zInfo.label}`;
  } else {
    document.getElementById('sumRouteTitle').textContent = 'Chưa chọn đủ Tỉnh gửi & Tỉnh nhận';
    document.getElementById('sumZoneBadge').textContent = 'Vui lòng chọn Tỉnh/Thành phố để tính chính xác';
  }

  const zoneDaysAdd = zone === 'local' ? 0 : (zone === 'regional' ? 2 : 4);
  const plans = {
    express:  { label: 'Chuyển phát Hỏa tốc',    local: 35000, regional: 50000, national: 65000, perKg: 8000, days: 2 + zoneDaysAdd },
    standard: { label: 'Chuyển phát Tiêu chuẩn', local: 22000, regional: 30000, national: 38000, perKg: 5000, days: 4 + zoneDaysAdd },
    economy:  { label: 'Chuyển phát Tiết kiệm',  local: 16000, regional: 22000, national: 28000, perKg: 3500, days: 7 + zoneDaysAdd }
  };
  const p = plans[service] || plans.standard;
  const extraWeight = Math.max(0, weight - 1.0);
  const extraItems = Math.max(0, items - 1) * 5000;
  const baseFee = Math.round((p[zone] + extraWeight * p.perKg + extraItems) / 1000) * 1000;
  const insFee = val >= 1000000 ? Math.round((val * 0.005) / 1000) * 1000 : 0;

  const d = new Date();
  d.setDate(d.getDate() + p.days);

  document.getElementById('sumService').textContent = p.label;
  document.getElementById('sumDays').textContent = zInfo ? (p.days + ' ngày') : '-- ngày';
  document.getElementById('sumDate').textContent = zInfo ? d.toISOString().slice(0, 10) : '--';
  document.getElementById('sumBaseFee').textContent = zInfo ? fmtVnd(baseFee) : '--';
  document.getElementById('sumInsFee').textContent = insFee > 0 ? fmtVnd(insFee) + ' (0,5%)' : '0 ₫ (Miễn phí)';
  document.getElementById('sumFee').textContent = zInfo ? fmtVnd(baseFee + insFee) : '--';
}

document.getElementById('sProv').addEventListener('change', () => { populateDistricts('sProv', 'sDist', ''); refreshOrderSummary(); });
document.getElementById('rProv').addEventListener('change', () => { populateDistricts('rProv', 'rDist', ''); refreshOrderSummary(); });
['fService', 'fItems', 'fWeight', 'fPrice'].forEach(id => {
  document.getElementById(id).addEventListener('input', refreshOrderSummary);
  document.getElementById(id).addEventListener('change', refreshOrderSummary);
});

populateDistricts('sProv', 'sDist', initSDist);
populateDistricts('rProv', 'rDist', initRDist);
refreshOrderSummary();
</script>
<?php render_portal_footer(); ?>
