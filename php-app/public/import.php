<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/auth.php';
require_once dirname(__DIR__) . '/src/order_service.php';
require_once dirname(__DIR__) . '/src/settings_service.php';
require_once dirname(__DIR__) . '/views/layout.php';

$user = require_login();
if (($user['role'] ?? '') === 'customer') {
    header('Location: /customer_orders.php');
    exit;
}

if (isset($_GET['download_sample'])) {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="mau_don_hang_de24.csv"');
    echo "\xEF\xBB\xBF";
    echo "order_code,purchased_at,promised_date,product_code,price,freight_value\n";
    echo "DEMO-1811-A,2026-11-10 09:30:00,2026-11-18,SP-001,1850000,55000\n";
    echo "DEMO-1811-A,2026-11-10 09:30:00,2026-11-18,SP-002,320000,25000\n";
    echo "DEMO-1811-B,2026-11-12 14:15:00,2026-11-18,SP-003,120000,22000\n";
    echo "ORD-2026-01,2026-12-18 10:00:00,2026-12-28,SP-101,1500000,65000\n";
    echo "ORD-2026-02,2026-12-19 16:45:00,2027-01-05,SP-102,95000,16000\n";
    exit;
}

$mlStatus = ml_health();
$importResult = null;
$formError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf($_POST['csrf_token'] ?? null)) {
        $formError = 'Phiên làm việc không hợp lệ. Vui lòng tải lại trang và thử lại.';
    } elseif (!isset($_FILES['csv_file']) || !is_array($_FILES['csv_file'])) {
        $formError = 'Vui lòng chọn tệp CSV cần nhập.';
    } elseif ((int) $_FILES['csv_file']['error'] !== UPLOAD_ERR_OK) {
        $formError = 'Tải tệp thất bại (mã lỗi: ' . (int) $_FILES['csv_file']['error'] . '). Vui lòng kiểm tra lại tệp.';
    } else {
        $originalName = (string) $_FILES['csv_file']['name'];
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $size = (int) $_FILES['csv_file']['size'];

        if ($ext !== 'csv') {
            $formError = 'Hệ thống chỉ chấp nhận tệp định dạng .csv.';
        } elseif ($size <= 0 || $size > 5 * 1024 * 1024) {
            $formError = 'Kích thước tệp không hợp lệ (tối đa 5 MB).';
        } else {
            $res = import_orders_csv((string) $_FILES['csv_file']['tmp_name'], $originalName, (int) $user['id']);
            if (!$res['ok']) {
                $formError = (string) $res['error'];
            } else {
                // Áp dụng lại ngưỡng ML động đang cấu hình cho các đơn vừa nhập
                if (!empty($res['batch_id']) && ($res['scored_count'] ?? 0) > 0) {
                    $th = get_ml_thresholds();
                    db()->prepare(
                        "UPDATE orders
                         SET risk_level = CASE
                             WHEN risk_score >= :h THEN 'high'
                             WHEN risk_score >= :m THEN 'medium'
                             ELSE 'low'
                         END
                         WHERE import_batch_id = :bid AND risk_score IS NOT NULL"
                    )->execute([
                        ':h'   => $th['high'],
                        ':m'   => $th['medium'],
                        ':bid' => (int) $res['batch_id'],
                    ]);
                }
                $importResult = $res;
            }
        }
    }
}

$batches = db()->query(
    'SELECT b.*, u.full_name AS uploader_name
     FROM import_batches b
     JOIN users u ON u.id = b.uploaded_by
     ORDER BY b.created_at DESC, b.id DESC
     LIMIT 20'
)->fetchAll();

render_header('Nhập lô CSV', 'import', $mlStatus);
?>
<style>
  .imp-head { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 18px; }
  .imp-head h1 { margin: 0 0 2px; font-size: 21px; font-weight: 700; color: #111827; }
  .imp-head p { margin: 0; font-size: 13.5px; color: #6b7280; }
  .imp-btn { display: inline-flex; align-items: center; gap: 6px; padding: 8px 13px; border-radius: 6px; font-size: 13px; font-weight: 600; cursor: pointer; text-decoration: none; border: 1px solid #d1d5db; background: #fff; color: #1f2937; font-family: inherit; transition: background 0.15s ease; white-space: nowrap; }
  .imp-btn:hover { background: #f9fafb; }
  .imp-btn-primary { background: #1d4ed8; border-color: #1d4ed8; color: #fff; }
  .imp-btn-primary:hover { background: #1e40af; }

  .imp-panel { background: #fff; border: 1px solid #e5e7eb; border-radius: 8px; padding: 18px 20px; margin-bottom: 16px; min-width: 0; }
  .imp-alert { padding: 12px 15px; border-radius: 6px; margin-bottom: 16px; font-size: 13px; border: 1px solid; line-height: 1.55; }
  .imp-alert-ok { background: #f0fdf4; border-color: #bbf7d0; color: #166534; }
  .imp-alert-warn { background: #fffbeb; border-color: #fde68a; color: #92400e; }
  .imp-alert-err { background: #fef2f2; border-color: #fecaca; color: #991b1b; }

  .imp-dropzone {
    display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 6px;
    border: 1.5px dashed #cbd5e1; border-radius: 8px; padding: 30px 20px;
    background: #f9fafb; cursor: pointer; text-align: center;
    transition: border-color 0.15s ease, background 0.15s ease;
  }
  .imp-dropzone:hover, .imp-dropzone.dragover { border-color: #1d4ed8; background: #eff6ff; }
  .imp-dropzone input[type="file"] { display: none; }
  .imp-drop-icon { width: 42px; height: 42px; border-radius: 8px; background: #eff6ff; color: #1d4ed8; display: inline-flex; align-items: center; justify-content: center; margin-bottom: 4px; }
  .imp-drop-icon .material-symbols-outlined { font-size: 22px; }
  .imp-drop-title { font-size: 14px; font-weight: 600; color: #111827; }
  .imp-drop-hint { font-size: 12.5px; color: #6b7280; }
  .imp-drop-file { font-size: 13px; font-weight: 600; color: #1d4ed8; margin-top: 2px; }

  .imp-tbl-head { padding: 14px 18px; border-bottom: 1px solid #f3f4f6; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; }
  .imp-tbl-wrap { overflow-x: auto; width: 100%; }
  .imp-tbl { width: 100%; min-width: 0 !important; border-collapse: collapse; font-size: 13px; }
  .imp-tbl th { text-align: left; padding: 9px 10px; background: #f9fafb; border-bottom: 1px solid #e5e7eb; color: #6b7280; font-size: 11.5px; text-transform: uppercase; font-weight: 600; white-space: nowrap; }
  .imp-tbl td { padding: 10px; border-bottom: 1px solid #f3f4f6; vertical-align: top; color: #1f2937; }
  .imp-tbl tr:last-child td { border-bottom: none; }
  .imp-tag { display: inline-block; padding: 2px 8px; border-radius: 4px; font-size: 12px; font-weight: 600; white-space: nowrap; }
  .imp-tag-err { background: #fef2f2; color: #b91c1c; }
  .imp-tag-ok { background: #f0fdf4; color: #15803d; }
  .imp-num { font-variant-numeric: tabular-nums; }
  .imp-err-list { margin: 8px 0 0; padding-left: 18px; font-size: 12.5px; line-height: 1.6; }
  .imp-empty { text-align: center; padding: 32px 16px; color: #6b7280; font-size: 13.5px; }
  .imp-empty .material-symbols-outlined { font-size: 32px; color: #9ca3af; display: block; margin: 0 auto 8px; }
</style>

<div class="imp-head">
  <div>
    <h1>Nhập vận đơn từ tệp CSV</h1>
    <p>Tự động gom nhiều dòng hàng theo mã đơn, kiểm tra lỗi từng dòng và gọi mô hình ML chấm điểm nguy cơ.</p>
  </div>
  <a class="imp-btn" href="/import.php?download_sample=1">
    <span class="material-symbols-outlined">download</span>
    <span>Tải tệp CSV mẫu (VNĐ)</span>
  </a>
</div>

<?php if (!$mlStatus['ok']): ?>
  <div class="imp-alert imp-alert-warn" role="alert">
    <strong>Cảnh báo dịch vụ Python:</strong> <?= e($mlStatus['error']) ?>.
    Bạn vẫn có thể nhập đơn hàng ngay bây giờ; các đơn sẽ được lưu ở trạng thái <em>Chưa chấm điểm</em> để chấm lại sau mà không tạo đơn trùng.
  </div>
<?php endif; ?>

<?php if ($formError !== ''): ?>
  <div class="imp-alert imp-alert-err" role="alert"><?= e($formError) ?></div>
<?php endif; ?>

<?php if ($importResult !== null): ?>
  <?php $isWarning = ($importResult['scoring_failed_count'] > 0 || $importResult['valid_orders'] === 0); ?>
  <div class="imp-alert <?= $isWarning ? 'imp-alert-warn' : 'imp-alert-ok' ?>" role="status">
    <strong>Hoàn tất đợt nhập #<?= (int) $importResult['batch_id'] ?>:</strong>
    Đã đọc <strong class="imp-num"><?= (int) $importResult['total_rows'] ?></strong> dòng,
    lưu thành công <strong class="imp-num"><?= (int) $importResult['valid_orders'] ?></strong> đơn hợp lệ,
    bỏ qua <strong class="imp-num"><?= (int) $importResult['error_rows'] ?></strong> dòng lỗi.<br>
    Kết quả chấm nguy cơ ML: <strong class="imp-num"><?= (int) $importResult['scored_count'] ?></strong> đơn đã chấm,
    <strong class="imp-num"><?= (int) $importResult['scoring_failed_count'] ?></strong> đơn chưa chấm được.
    <?php if ($importResult['scoring_failed_count'] > 0): ?>
      <br>Nguyên nhân: <?= e($importResult['last_scoring_error']) ?>.
      Vào <a href="/orders.php?risk_level=unscored" style="color:inherit; font-weight:700;">Danh sách đơn chưa chấm điểm</a> để kiểm tra và chấm lại khi dịch vụ Python hoạt động.
    <?php elseif ($importResult['valid_orders'] > 0): ?>
      <br><a href="/orders.php?batch_id=<?= (int) $importResult['batch_id'] ?>" style="color:#1d4ed8; font-weight:600;">Xem các đơn vừa nhập trong danh sách vận đơn</a>
    <?php endif; ?>
  </div>

  <?php if (!empty($importResult['errors'])): ?>
    <div class="imp-alert imp-alert-err" role="alert">
      <strong>Chi tiết các dòng lỗi cần sửa (<?= count($importResult['errors']) ?> mục):</strong>
      <ul class="imp-err-list">
        <?php foreach ($importResult['errors'] as $errLine): ?>
          <li><?= e($errLine) ?></li>
        <?php endforeach; ?>
      </ul>
    </div>
  <?php endif; ?>
<?php endif; ?>

<section class="imp-panel">
  <form method="post" action="/import.php" enctype="multipart/form-data">
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">

    <label class="imp-dropzone" id="uploadZone" for="csv_file">
      <input id="csv_file" name="csv_file" type="file" accept=".csv,text/csv" required>
      <span class="imp-drop-icon" aria-hidden="true">
        <span class="material-symbols-outlined">upload_file</span>
      </span>
      <span class="imp-drop-title">Bấm để chọn hoặc kéo thả tệp CSV vào đây</span>
      <span class="imp-drop-hint">Định dạng .csv (tối đa 5 MB) · Hỗ trợ cột chuẩn (giá &amp; cước theo VNĐ) và cột gốc Olist</span>
      <span class="imp-drop-file" id="selectedFilename"></span>
    </label>

    <div style="display:flex; flex-wrap:wrap; justify-content:space-between; align-items:center; gap:12px; margin-top:14px;">
      <span style="font-size:12.5px; color:#6b7280;">
        Cột bắt buộc: <code>order_code, purchased_at, promised_date, product_code, price, freight_value</code>
      </span>
      <button class="imp-btn imp-btn-primary" type="submit">
        <span class="material-symbols-outlined" style="font-size:17px;">check</span>
        <span>Tải lên và chấm nguy cơ</span>
      </button>
    </div>
  </form>
</section>

<section class="imp-panel" style="padding:0; overflow:hidden;">
  <div class="imp-tbl-head">
    <strong style="font-size:14.5px; color:#111827;">Lịch sử các đợt nhập CSV</strong>
    <span style="font-size:12px; color:#6b7280;">Hiển thị 20 đợt gần nhất</span>
  </div>

  <?php if (empty($batches)): ?>
    <div class="imp-empty">
      <span class="material-symbols-outlined">upload_file</span>
      <strong style="color:#374151; display:block; margin-bottom:2px;">Chưa có đợt nhập dữ liệu nào</strong>
      Tải tệp CSV mẫu phía trên để bắt đầu nhập dữ liệu hàng loạt.
    </div>
  <?php else: ?>
    <div class="imp-tbl-wrap">
      <table class="imp-tbl">
        <thead>
          <tr>
            <th>Đợt</th>
            <th>Tên tệp</th>
            <th>Người nhập</th>
            <th>Thời gian</th>
            <th style="text-align:right;">Tổng dòng</th>
            <th style="text-align:right;">Đơn hợp lệ</th>
            <th>Dòng lỗi</th>
            <th>Chi tiết lỗi</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($batches as $b): ?>
            <tr>
              <td class="imp-num"><strong>#<?= (int) $b['id'] ?></strong></td>
              <td><?= e($b['filename']) ?></td>
              <td><?= e($b['uploader_name']) ?></td>
              <td class="imp-num" style="color:#6b7280; font-size:12.5px; white-space:nowrap;"><?= e($b['created_at']) ?></td>
              <td class="imp-num" style="text-align:right;"><?= (int) $b['total_rows'] ?></td>
              <td class="imp-num" style="text-align:right;">
                <?php if ((int) $b['valid_orders'] > 0): ?>
                  <a href="/orders.php?batch_id=<?= (int) $b['id'] ?>" style="color:#1d4ed8; font-weight:600; text-decoration:none;"><?= (int) $b['valid_orders'] ?> đơn</a>
                <?php else: ?>
                  <span style="color:#9ca3af;">0</span>
                <?php endif; ?>
              </td>
              <td>
                <?php if ((int) $b['error_rows'] > 0): ?>
                  <span class="imp-tag imp-tag-err imp-num"><?= (int) $b['error_rows'] ?> lỗi</span>
                <?php else: ?>
                  <span class="imp-tag imp-tag-ok">0 lỗi</span>
                <?php endif; ?>
              </td>
              <td>
                <?php if (!empty($b['error_details'])): ?>
                  <details>
                    <summary style="cursor:pointer; color:#b91c1c; font-weight:500;">Xem chi tiết</summary>
                    <pre style="white-space:pre-wrap; font-size:12px; margin:6px 0 0; color:#991b1b; background:#fef2f2; border:1px solid #fecaca; padding:8px; border-radius:6px;"><?= e($b['error_details']) ?></pre>
                  </details>
                <?php else: ?>
                  <span style="color:#6b7280;">Hợp lệ toàn bộ</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<script>
  (function () {
    var input = document.getElementById('csv_file');
    var label = document.getElementById('selectedFilename');
    var zone = document.getElementById('uploadZone');
    if (input && label) {
      input.addEventListener('change', function () {
        label.textContent = (input.files && input.files.length > 0) ? ('Đã chọn: ' + input.files[0].name) : '';
      });
    }
    if (zone) {
      ['dragenter', 'dragover'].forEach(function (ev) {
        zone.addEventListener(ev, function () { zone.classList.add('dragover'); });
      });
      ['dragleave', 'drop'].forEach(function (ev) {
        zone.addEventListener(ev, function () { zone.classList.remove('dragover'); });
      });
    }
  })();
</script>
<?php
render_footer();
