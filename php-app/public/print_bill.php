<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/db.php';
require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/settings_service.php';

$user = require_login();
$code = trim((string) ($_GET['code'] ?? ''));

$stmt = db()->prepare('SELECT * FROM orders WHERE order_code = :code');
$stmt->execute([':code' => $code]);
$order = $stmt->fetch();

if (!$order) {
    http_response_code(404);
    exit('Không tìm thấy vận đơn.');
}
if ($user['role'] === 'customer' && (int) $order['customer_id'] !== (int) $user['id']) {
    http_response_code(403);
    exit('Bạn không có quyền xem phiếu gửi này.');
}

$itemsStmt = db()->prepare('SELECT product_code, price FROM order_items WHERE order_id = :oid ORDER BY item_seq ASC');
$itemsStmt->execute([':oid' => (int) $order['id']]);
$items = $itemsStmt->fetchAll();

$settings = get_system_settings();
$brandName = $settings['company_name'] ?? 'DelayGuard Express';
$hotline = $settings['company_hotline'] ?? '1900 8095';
$svcLabel = match ($order['service_type']) {
    'express' => 'HỎA TỐC',
    'economy' => 'TIẾT KIỆM',
    default   => 'TIÊU CHUẨN',
};

// Sinh ma vach SVG gon tu chuoi ma don
$hashBits = '';
foreach (str_split(md5((string) $order['order_code'])) as $hex) {
    $hashBits .= str_pad(base_convert($hex, 16, 2), 4, '0', STR_PAD_LEFT);
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Phiếu gửi <?= e($order['order_code']) ?> - <?= e($brandName) ?></title>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700&display=swap" rel="stylesheet">
  <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20,400,0,0" rel="stylesheet">
  <style>
    body { margin: 0; padding: 24px; background: #f3f4f6; font-family: 'Inter', sans-serif; color: #111827; }
    .toolbar { max-width: 620px; margin: 0 auto 14px; display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; }
    .t-btn { display: inline-flex; align-items: center; gap: 6px; padding: 8px 14px; border-radius: 6px; font-size: 13px; font-weight: 600; text-decoration: none; cursor: pointer; border: 1px solid #d1d5db; background: #fff; color: #1f2937; }
    .t-btn-primary { background: #1d4ed8; border-color: #1d4ed8; color: #fff; }
    .bill { max-width: 620px; margin: 0 auto; background: #fff; border: 2px solid #111827; padding: 20px; }
    .bill-head { display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid #111827; padding-bottom: 12px; margin-bottom: 14px; }
    .bill-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; border-bottom: 1px dashed #9ca3af; padding-bottom: 14px; margin-bottom: 14px; font-size: 13px; }
    .bill-label { font-size: 11px; text-transform: uppercase; color: #6b7280; font-weight: 700; margin-bottom: 4px; }
    .bill-meta { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; font-size: 13px; border-bottom: 1px dashed #9ca3af; padding-bottom: 14px; margin-bottom: 14px; }
    .barcode-box { text-align: center; padding: 8px 0; }
    .created-banner { max-width: 620px; margin: 0 auto 12px; background: #f0fdf4; border: 1px solid #bbf7d0; color: #166534; padding: 10px 14px; border-radius: 6px; font-size: 13px; }
    @media print {
      body { background: #fff; padding: 0; }
      .toolbar, .created-banner { display: none !important; }
      .bill { border: 2px solid #000; max-width: 100%; }
    }
  </style>
</head>
<body>
  <?php if (isset($_GET['created'])): ?>
    <div class="created-banner">
      Tạo vận đơn <strong><?= e($order['order_code']) ?></strong> thành công. Đơn hàng đã được đồng bộ sang hệ thống điều phối.
    </div>
  <?php endif; ?>

  <div class="toolbar">
    <a href="<?= $user['role'] === 'customer' ? '/customer_orders.php' : '/orders.php' ?>" class="t-btn">
      <span class="material-symbols-outlined" style="font-size:17px;">arrow_back</span>
      <span>Về danh sách đơn</span>
    </a>
    <div style="display:flex; gap:8px;">
      <a href="/portal.php?codes=<?= urlencode((string) $order['order_code']) ?>#tracking" class="t-btn">Tra cứu hành trình</a>
      <button type="button" onclick="window.print()" class="t-btn t-btn-primary">
        <span class="material-symbols-outlined" style="font-size:17px;">print</span>
        <span>In phiếu gửi</span>
      </button>
    </div>
  </div>

  <div class="bill">
    <div class="bill-head">
      <div>
        <div style="font-size:18px; font-weight:700; letter-spacing:-0.2px;"><?= e($brandName) ?></div>
        <div style="font-size:12px; color:#4b5563;">Hotline: <?= e($hotline) ?></div>
      </div>
      <div style="text-align:right;">
        <div style="display:inline-block; border:1.5px solid #111827; padding:3px 10px; font-weight:700; font-size:12px;"><?= e($svcLabel) ?></div>
        <div style="font-size:12px; color:#4b5563; margin-top:4px;">Ngày tạo: <?= e(substr((string) $order['purchased_at'], 0, 16)) ?></div>
      </div>
    </div>

    <div class="barcode-box">
      <svg width="320" height="54" viewBox="0 0 320 54" aria-hidden="true">
        <?php
          $x = 12;
          for ($i = 0; $i < 96 && $x < 308; $i++) {
              $bit = $hashBits[$i] ?? '0';
              $w = ($i % 5 === 0) ? 3 : 2;
              if ($bit === '1') {
                  echo '<rect x="' . $x . '" y="2" width="' . $w . '" height="48" fill="#111827"/>';
              }
              $x += $w + 1;
          }
        ?>
      </svg>
      <div style="font-size:16px; font-weight:700; letter-spacing:1.5px; margin-top:2px;"><?= e($order['order_code']) ?></div>
    </div>

    <div class="bill-grid" style="margin-top:12px;">
      <div>
        <div class="bill-label">Từ (Người gửi)</div>
        <strong><?= e($order['sender_name'] ?: 'Khách hàng doanh nghiệp') ?></strong><br>
        SĐT: <?= e($order['sender_phone'] ?: '---') ?><?php if (!empty($order['sender_address'])): ?><br>Đ/c: <?= e($order['sender_address']) ?><?php endif; ?>
      </div>
      <div>
        <div class="bill-label">Đến (Người nhận)</div>
        <strong><?= e($order['receiver_name'] ?: '---') ?></strong><br>
        SĐT: <?= e($order['receiver_phone'] ?: '---') ?><br>
        Đ/c: <?= e($order['receiver_address'] ?: '---') ?>
      </div>
    </div>

    <div class="bill-meta">
      <div>
        <div class="bill-label">Số lượng kiện</div>
        <strong><?= (int) $order['item_count'] ?> kiện</strong>
      </div>
      <div>
        <div class="bill-label">Hạn giao cam kết</div>
        <strong><?= e($order['promised_date']) ?></strong>
      </div>
      <div>
        <div class="bill-label">Cước phí / Giá trị</div>
        <strong><?= number_format((float) $order['total_freight'], 2) ?> / <?= number_format((float) $order['total_price'], 0) ?></strong>
      </div>
    </div>

    <div style="font-size:12.5px; margin-bottom:14px;">
      <div class="bill-label">Nội dung hàng hóa</div>
      <?php
        $codes = array_column($items, 'product_code');
        echo e(!empty($codes) ? implode(', ', $codes) : 'Hàng hóa tiêu chuẩn');
      ?>
    </div>

    <div style="display:grid; grid-template-columns:1fr 1fr; gap:16px; font-size:12px; text-align:center; padding-top:8px;">
      <div style="border:1px solid #d1d5db; padding:10px; min-height:66px;">
        <strong>Chữ ký người gửi</strong>
      </div>
      <div style="border:1px solid #d1d5db; padding:10px; min-height:66px;">
        <strong>Chữ ký người nhận</strong><br>
        <span style="color:#6b7280;">Xác nhận hàng nguyên vẹn</span>
      </div>
    </div>
  </div>
</body>
</html>
