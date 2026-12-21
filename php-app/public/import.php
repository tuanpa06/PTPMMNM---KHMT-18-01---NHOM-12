<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/auth.php';
require_once dirname(__DIR__) . '/src/order_service.php';
require_once dirname(__DIR__) . '/views/layout.php';

$user = require_login();

if (isset($_GET['download_sample'])) {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="mau_don_hang_de24.csv"');
    echo "\xEF\xBB\xBF";
    echo "order_code,purchased_at,promised_date,product_code,price,freight_value\n";
    echo "DEMO-1811-A,2026-11-10 09:30:00,2026-11-18,SP-001,1850.00,195.50\n";
    echo "DEMO-1811-A,2026-11-10 09:30:00,2026-11-18,SP-002,320.00,45.00\n";
    echo "DEMO-1811-B,2026-11-12 14:15:00,2026-11-18,SP-003,120.00,14.50\n";
    echo "ORD-2026-01,2026-12-18 10:00:00,2026-12-28,SP-101,1500.00,180.00\n";
    echo "ORD-2026-02,2026-12-19 16:45:00,2027-01-05,SP-102,95.00,12.00\n";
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

render_header('Nhập đơn hàng từ CSV', 'import', $mlStatus);
?>
<div class="page-header">
  <div>
    <h1 class="page-title">Nhập đơn hàng từ tệp CSV</h1>
    <p class="page-subtitle">
      Tự động gom nhiều dòng hàng theo mã đơn, kiểm tra lỗi từng dòng (thiếu cột, trùng mã, hạn giao trước ngày đặt) và chấm điểm nguy cơ.
    </p>
  </div>
  <a class="btn btn-secondary" href="/import.php?download_sample=1">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
      <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
      <polyline points="7 10 12 15 17 10"/>
      <line x1="12" y1="15" x2="12" y2="3"/>
    </svg>
    <span>Tải tệp CSV mẫu</span>
  </a>
</div>

<?php if (!$mlStatus['ok']): ?>
  <div class="alert alert-warning" role="alert">
    <strong>Cảnh báo dịch vụ Python:</strong> <?= e($mlStatus['error']) ?>.
    Bạn vẫn có thể nhập đơn hàng ngay bây giờ; các đơn sẽ được lưu ở trạng thái <em>Chưa chấm điểm</em> để thử lại sau mà không tạo đơn trùng.
  </div>
<?php endif; ?>

<?php if ($formError !== ''): ?>
  <div class="alert alert-error" role="alert"><?= e($formError) ?></div>
<?php endif; ?>

<?php if ($importResult !== null): ?>
  <?php $isWarning = ($importResult['scoring_failed_count'] > 0 || $importResult['valid_orders'] === 0); ?>
  <div class="alert <?= $isWarning ? 'alert-warning' : 'alert-success' ?>" role="status">
    <strong>Hoàn tất đợt nhập #<?= (int) $importResult['batch_id'] ?>:</strong>
    Đã đọc <strong class="num"><?= (int) $importResult['total_rows'] ?></strong> dòng,
    lưu thành công <strong class="num"><?= (int) $importResult['valid_orders'] ?></strong> đơn hợp lệ,
    bỏ qua <strong class="num"><?= (int) $importResult['error_rows'] ?></strong> dòng lỗi.
    <br>
    Kết quả chấm nguy cơ ML: <strong class="num"><?= (int) $importResult['scored_count'] ?></strong> đơn đã chấm,
    <strong class="num"><?= (int) $importResult['scoring_failed_count'] ?></strong> đơn chưa chấm được.
    <?php if ($importResult['scoring_failed_count'] > 0): ?>
      <br>Nguyên nhân: <?= e($importResult['last_scoring_error']) ?>.
      Vào <a href="/index.php?risk_level=unscored"><strong>Bảng theo dõi</strong></a> để bấm chấm lại khi dịch vụ Python hoạt động.
    <?php elseif ($importResult['valid_orders'] > 0): ?>
      <br><a href="/index.php?batch_id=<?= (int) $importResult['batch_id'] ?>"><strong>Mở các đơn vừa nhập trên bảng theo dõi</strong></a>
    <?php endif; ?>
  </div>

  <?php if (!empty($importResult['errors'])): ?>
    <div class="alert alert-error" role="alert">
      <strong>Chi tiết các dòng lỗi cần sửa (<?= count($importResult['errors']) ?> mục):</strong>
      <ul class="error-list">
        <?php foreach ($importResult['errors'] as $errLine): ?>
          <li><?= e($errLine) ?></li>
        <?php endforeach; ?>
      </ul>
    </div>
  <?php endif; ?>
<?php endif; ?>

<section class="card">
  <form method="post" action="/import.php" enctype="multipart/form-data">
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">

    <label class="upload-zone" id="uploadZone" for="csv_file">
      <input id="csv_file" name="csv_file" type="file" accept=".csv,text/csv" required>
      <span class="upload-icon" aria-hidden="true">
        <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
          <polyline points="17 8 12 3 7 8"/>
          <line x1="12" y1="3" x2="12" y2="15"/>
        </svg>
      </span>
      <span class="upload-title">Bấm để chọn hoặc kéo thả tệp CSV vào đây</span>
      <span class="upload-hint">Định dạng .csv (tối đa 5 MB) · Hỗ trợ cột chuẩn và cột gốc Olist</span>
      <span class="upload-filename" id="selectedFilename"></span>
    </label>

    <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:0.75rem;margin-top:1rem;">
      <span class="text-muted">
        Cột bắt buộc: <code>order_code, purchased_at, promised_date, product_code, price, freight_value</code>
      </span>
      <button class="btn" type="submit">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <polyline points="20 6 9 17 4 12"/>
        </svg>
        <span>Tải lên và chấm nguy cơ</span>
      </button>
    </div>
  </form>
</section>

<section class="card">
  <div class="card-header">
    <h2 class="card-title">Lịch sử các đợt nhập CSV</h2>
    <span class="text-muted">Hiển thị 20 đợt gần nhất</span>
  </div>

  <?php if (empty($batches)): ?>
    <div class="empty-state">
      <strong>Chưa có đợt nhập dữ liệu nào</strong>
      Tải lên tệp CSV mẫu phía trên để bắt đầu theo dõi đơn hàng.
    </div>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Đợt</th>
            <th>Tên tệp</th>
            <th>Người nhập</th>
            <th>Thời gian</th>
            <th>Tổng dòng</th>
            <th>Đơn hợp lệ</th>
            <th>Dòng lỗi</th>
            <th>Chi tiết lỗi</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($batches as $b): ?>
            <tr>
              <td class="num"><strong>#<?= (int) $b['id'] ?></strong></td>
              <td><?= e($b['filename']) ?></td>
              <td><?= e($b['uploader_name']) ?></td>
              <td class="num text-muted"><?= e($b['created_at']) ?></td>
              <td class="num"><?= (int) $b['total_rows'] ?></td>
              <td class="num">
                <?php if ((int) $b['valid_orders'] > 0): ?>
                  <a href="/index.php?batch_id=<?= (int) $b['id'] ?>"><strong><?= (int) $b['valid_orders'] ?> đơn</strong></a>
                <?php else: ?>
                  <span class="text-muted">0</span>
                <?php endif; ?>
              </td>
              <td>
                <?php if ((int) $b['error_rows'] > 0): ?>
                  <span class="badge badge-high num"><?= (int) $b['error_rows'] ?> lỗi</span>
                <?php else: ?>
                  <span class="badge badge-low">0 lỗi</span>
                <?php endif; ?>
              </td>
              <td>
                <?php if (!empty($b['error_details'])): ?>
                  <details>
                    <summary style="cursor:pointer;color:var(--danger);font-weight:500;">Xem chi tiết</summary>
                    <pre style="white-space:pre-wrap;font-size:0.78rem;margin:0.4rem 0 0;color:#991b1b;background:var(--danger-bg);padding:0.5rem;border-radius:6px;"><?= e($b['error_details']) ?></pre>
                  </details>
                <?php else: ?>
                  <span class="text-muted">Hợp lệ toàn bộ</span>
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
        if (input.files && input.files.length > 0) {
          label.textContent = 'Đã chọn: ' + input.files[0].name;
        } else {
          label.textContent = '';
        }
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