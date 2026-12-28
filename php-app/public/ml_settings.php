<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/db.php';
require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/ml_client.php';
require_once __DIR__ . '/../src/order_service.php';
require_once __DIR__ . '/../src/settings_service.php';
require_once __DIR__ . '/../views/layout.php';

function ml_score_order_direct(PDO $pdo, array $ord, array $th): bool
{
    $cfg = app_config();
    $baseUrl = rtrim((string) ($cfg['ml']['base_url'] ?? $cfg['ml_service_url'] ?? 'http://127.0.0.1:8000'), '/');
    $payload = [
        'order_code'       => (string) $ord['order_code'],
        'purchased_at'     => (string) $ord['purchased_at'],
        'item_count'       => max(1, (int) $ord['item_count']),
        'total_price'      => max(0.0, (float) $ord['total_price']),
        'total_freight'    => max(0.0, (float) $ord['total_freight']),
        'promised_days'    => max(0, (int) $ord['promised_days']),
        'high_threshold'   => $th['high'],
        'medium_threshold' => $th['medium'],
    ];
    $ch = curl_init($baseUrl . '/predict');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT        => 4,
    ]);
    $resp = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($resp === false || $http !== 200) {
        return false;
    }
    $data = json_decode($resp, true);
    if (!is_array($data) || !isset($data['risk_score'])) {
        return false;
    }
    $reasons = is_array($data['reasons'] ?? null) ? implode('; ', $data['reasons']) : '';
    $reasons = mb_strimwidth($reasons, 0, 250, '');
    $pdo->prepare(
        "UPDATE orders
         SET risk_score = :score,
             risk_level = :lvl,
             risk_reasons = :reasons,
             scoring_status = 'scored',
             scoring_error = NULL,
             scored_at = NOW()
         WHERE id = :id"
    )->execute([
        ':score'   => (float) $data['risk_score'],
        ':lvl'     => (string) ($data['risk_level'] ?? 'low'),
        ':reasons' => $reasons,
        ':id'      => (int) $ord['id'],
    ]);
    return true;
}

$user = require_role(['leader']);
$mlStatus = ml_health();
$metrics = load_ml_metrics();
$flash = null;
$flashType = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf($_POST['csrf_token'] ?? null)) {
        $flash = 'Phiên biểu mẫu hết hạn (CSRF).';
        $flashType = 'error';
    } else {
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'save_thresholds') {
            $highPct = (float) ($_POST['high_pct'] ?? 6.11);
            $medPct  = (float) ($_POST['med_pct'] ?? 4.83);
            $res = update_ml_thresholds($highPct / 100.0, $medPct / 100.0, (int) $user['id']);
            if ($res['ok']) {
                $c = $res['counts'];
                $flash = sprintf(
                    'Đã lưu ngưỡng (Cao ≥ %.2f%%, Trung bình ≥ %.2f%%). Phân loại lại: %d Cao, %d Trung bình, %d Thấp.',
                    $highPct,
                    $medPct,
                    $c['high'],
                    $c['medium'],
                    $c['low']
                );
            } else {
                $flash = $res['error'];
                $flashType = 'error';
            }
        } elseif ($action === 'reset_thresholds') {
            $defHigh = (float) ($metrics['thresholds']['high'] ?? 0.0611);
            $defMed  = (float) ($metrics['thresholds']['medium'] ?? 0.0483);
            $res = update_ml_thresholds($defHigh, $defMed, (int) $user['id']);
            $flash = $res['ok']
                ? sprintf('Đã đặt lại ngưỡng mặc định (Cao ≥ %.2f%%, Trung bình ≥ %.2f%%).', $defHigh * 100, $defMed * 100)
                : $res['error'];
            if (!$res['ok']) {
                $flashType = 'error';
            }
        } elseif ($action === 'score_missing' || $action === 'rescore_all') {
            $pdo = db();
            $th = get_ml_thresholds();
            $sql = $action === 'rescore_all'
                ? "SELECT id, order_code, purchased_at, item_count, total_price, total_freight, promised_days FROM orders ORDER BY id ASC"
                : "SELECT id, order_code, purchased_at, item_count, total_price, total_freight, promised_days FROM orders WHERE risk_score IS NULL OR scoring_status != 'scored' ORDER BY id ASC";
            $rows = $pdo->query($sql)->fetchAll();
            $okCnt = 0;
            foreach ($rows as $ord) {
                if (ml_score_order_direct($pdo, $ord, $th)) {
                    $okCnt++;
                }
            }
            recalculate_all_order_risk_levels($th['high'], $th['medium']);
            if (count($rows) === 0) {
                $flash = 'Toàn bộ vận đơn đều đã có điểm ML.';
            } elseif ($okCnt === 0) {
                $flash = 'Không thể chấm điểm (0/' . count($rows) . ' đơn). Hãy kiểm tra dịch vụ Python ML ở cổng 8000.';
                $flashType = 'error';
            } else {
                $flash = "Đã chấm điểm ML cho {$okCnt}/" . count($rows) . ' vận đơn theo công thức và ngưỡng hiện tại.';
            }
        }
    }
}

$thresholds = get_ml_thresholds();
$highPct = round($thresholds['high'] * 100, 2);
$medPct  = round($thresholds['medium'] * 100, 2);
$basePct = round($thresholds['baseline'] * 100, 2);

$allScores = db()->query('SELECT risk_score FROM orders WHERE risk_score IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN);
$allScoresFloat = array_map('floatval', $allScores);
$totalScored = count($allScoresFloat);

$distRows = db()->query(
    "SELECT COALESCE(risk_level, 'unscored') AS lvl, COUNT(*) AS cnt FROM orders GROUP BY COALESCE(risk_level, 'unscored')"
)->fetchAll();
$dist = ['high' => 0, 'medium' => 0, 'low' => 0, 'unscored' => 0];
foreach ($distRows as $r) {
    $dist[(string) $r['lvl']] = (int) $r['cnt'];
}

render_header('Cấu hình dự báo', 'ml_settings', $mlStatus);
?>
<style>
  .cfg-head { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 18px; }
  .cfg-head h1 { margin: 0 0 2px; font-size: 21px; font-weight: 700; color: #111827; }
  .cfg-head p { margin: 0; font-size: 13.5px; color: #6b7280; }
  .cfg-tabs { display: flex; gap: 4px; border-bottom: 1px solid #e5e7eb; margin-bottom: 20px; flex-wrap: wrap; }
  .cfg-tab { display: inline-flex; align-items: center; gap: 6px; padding: 10px 16px; border: none; background: transparent; color: #6b7280; font-size: 13.5px; font-weight: 600; cursor: pointer; border-bottom: 2px solid transparent; margin-bottom: -1px; font-family: inherit; transition: color 0.15s ease, border-color 0.15s ease; }
  .cfg-tab:hover { color: #111827; }
  .cfg-tab.active { color: #1d4ed8; border-bottom-color: #1d4ed8; }
  .cfg-pane { display: none; min-width: 0; }
  .cfg-pane.active { display: block; animation: cfgTabFade 0.2s ease; }
  @keyframes cfgTabFade { from { opacity: 0; transform: translateY(4px); } to { opacity: 1; transform: translateY(0); } }

  .cfg-grid { display: grid; grid-template-columns: minmax(0, 1.15fr) minmax(0, 1fr); gap: 18px; }
  .cfg-kpi-4 { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; margin-bottom: 18px; }
  .cfg-case-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; }
  @media (max-width: 1024px) {
    .cfg-grid, .cfg-case-grid { grid-template-columns: minmax(0, 1fr); }
    .cfg-kpi-4 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  }
  @media (max-width: 560px) {
    .cfg-kpi-4 { grid-template-columns: minmax(0, 1fr); }
  }

  .cfg-panel { background: #fff; border: 1px solid #e5e7eb; border-radius: 8px; padding: 18px 20px; min-width: 0; }
  .cfg-panel h2 { margin: 0 0 4px; font-size: 15px; font-weight: 600; color: #111827; }
  .cfg-desc { margin: 0 0 16px; font-size: 13px; color: #6b7280; line-height: 1.5; }

  .cfg-kpi-card { background: #fff; border: 1px solid #e5e7eb; border-radius: 8px; padding: 14px 16px; min-width: 0; }
  .cfg-kpi-label { font-size: 12px; color: #6b7280; font-weight: 500; }
  .cfg-kpi-val { font-size: 20px; font-weight: 700; color: #111827; margin: 5px 0 2px; word-break: break-word; }
  .cfg-kpi-sub { font-size: 12px; color: #6b7280; }

  .cfg-field { margin-bottom: 16px; }
  .cfg-field-top { display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px; font-size: 13px; font-weight: 600; color: #374151; }
  .cfg-field input[type=range] { width: 100%; accent-color: #1d4ed8; cursor: pointer; }
  .cfg-input { width: 100%; padding: 8px 10px; border: 1px solid #d1d5db; border-radius: 6px; font-size: 13.5px; box-sizing: border-box; color: #111827; }
  .cfg-presets { display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 16px; }
  .cfg-btn { display: inline-flex; align-items: center; gap: 6px; padding: 8px 14px; border-radius: 6px; font-size: 13px; font-weight: 600; cursor: pointer; border: 1px solid #d1d5db; background: #fff; color: #374151; text-decoration: none; font-family: inherit; transition: background 0.15s ease, transform 0.12s ease; }
  .cfg-btn:hover { background: #f9fafb; }
  .cfg-btn:active { transform: translateY(1px); }
  .cfg-btn-sm { padding: 5px 10px; font-size: 12px; font-weight: 500; }
  .cfg-btn-primary { background: #1d4ed8; border-color: #1d4ed8; color: #fff; }
  .cfg-btn-primary:hover { background: #1e40af; }

  /* Khoi phan bo dang thanh co gian 100%, khong bi cat ngang */
  .dist-list { display: flex; flex-direction: column; gap: 14px; }
  .dist-item { background: #f9fafb; border: 1px solid #f3f4f6; border-radius: 8px; padding: 12px 14px; }
  .dist-item-top { display: flex; justify-content: space-between; align-items: baseline; gap: 8px; margin-bottom: 7px; font-size: 13px; }
  .dist-meta { display: flex; align-items: baseline; gap: 8px; white-space: nowrap; }
  .dist-bar-track { height: 8px; background: #e5e7eb; border-radius: 999px; overflow: hidden; }
  .dist-bar-fill { height: 100%; border-radius: 999px; transition: width 0.22s ease; }

  .cfg-note { margin-top: 14px; padding-top: 12px; border-top: 1px solid #f3f4f6; font-size: 12.5px; color: #6b7280; line-height: 1.5; }
  .cfg-notice { padding: 10px 14px; border-radius: 6px; margin-bottom: 16px; font-size: 13px; border: 1px solid; }
  .cfg-notice-ok { background: #f0fdf4; border-color: #bbf7d0; color: #166534; }
  .cfg-notice-err { background: #fef2f2; border-color: #fecaca; color: #991b1b; }

  .sim-grid-2 { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; margin-bottom: 14px; }
  .sim-output { background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 6px; padding: 16px; }
  .sim-score { font-size: 28px; font-weight: 700; color: #111827; margin: 4px 0; }
  .sim-tag { display: inline-block; padding: 3px 9px; border-radius: 4px; font-size: 12px; font-weight: 600; }

  .spec-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; }
  @media (max-width: 820px) { .spec-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
  @media (max-width: 520px) { .spec-grid { grid-template-columns: minmax(0, 1fr); } }
  .spec-item { background: #f9fafb; border: 1px solid #f3f4f6; border-radius: 6px; padding: 11px 13px; min-width: 0; }
  .spec-item label { display: block; font-size: 11.5px; color: #6b7280; margin-bottom: 3px; }
  .spec-item strong { font-size: 13.5px; color: #111827; word-break: break-word; }

  .case-card { border: 1px solid #e5e7eb; border-radius: 8px; padding: 16px 18px; background: #fff; min-width: 0; }
  .case-card-ok { border-left: 3px solid #16a34a; }
  .case-card-warn { border-left: 3px solid #d97706; }
  .case-row { display: flex; justify-content: space-between; gap: 10px; padding: 6px 0; border-bottom: 1px solid #f3f4f6; font-size: 13px; }
  .case-row:last-child { border-bottom: none; }
  .case-row span { color: #6b7280; }
  .case-row strong { color: #111827; text-align: right; }
</style>

<div class="cfg-head">
  <div>
    <h1>Cấu hình dự báo giao trễ</h1>
    <p>Quản lý ngưỡng phân loại rủi ro, kiểm thử mô hình và xem chỉ số đánh giá</p>
  </div>
  <a href="/index.php" class="cfg-btn">
    <span class="material-symbols-outlined">arrow_back</span>
    <span>Bảng cần theo dõi</span>
  </a>
</div>

<?php if ($flash): ?>
  <div class="cfg-notice <?= $flashType === 'success' ? 'cfg-notice-ok' : 'cfg-notice-err' ?>"><?= e($flash) ?></div>
<?php endif; ?>

<div class="cfg-tabs" role="tablist">
  <button type="button" class="cfg-tab active" data-tab="tab-thresholds">
    <span class="material-symbols-outlined">tune</span>
    <span>Ngưỡng phân loại</span>
  </button>
  <button type="button" class="cfg-tab" data-tab="tab-simulator">
    <span class="material-symbols-outlined">science</span>
    <span>Thử nghiệm tính điểm</span>
  </button>
  <button type="button" class="cfg-tab" data-tab="tab-model">
    <span class="material-symbols-outlined">analytics</span>
    <span>Thông số mô hình</span>
  </button>
</div>

<!-- TAB 1: NGUONG PHAN LOAI -->
<div class="cfg-pane active" id="tab-thresholds">
  <div class="cfg-grid">
    <div class="cfg-panel">
      <h2>Thiết lập ngưỡng cảnh báo</h2>
      <p class="cfg-desc">Điều chỉnh mốc xác suất để phân nhóm đơn hàng. Sau khi lưu, toàn bộ đơn trong CSDL sẽ được cập nhật lại nhãn ngay.</p>

      <div class="cfg-presets">
        <?php
          $defHighPct = round((float) ($metrics['thresholds']['high'] ?? 0.0976) * 100, 2);
          $defMedPct  = round((float) ($metrics['thresholds']['medium'] ?? 0.0819) * 100, 2);
        ?>
        <button type="button" class="cfg-btn cfg-btn-sm" onclick="applyPreset(<?= e(number_format($defHighPct, 2, '.', '')) ?>, <?= e(number_format($defMedPct, 2, '.', '')) ?>)">Mặc định Olist (<?= number_format($defHighPct, 2) ?>% / <?= number_format($defMedPct, 2) ?>%)</button>
        <button type="button" class="cfg-btn cfg-btn-sm" onclick="applyPreset(12.0, 8.0)">Cân bằng (12% / 8%)</button>
        <button type="button" class="cfg-btn cfg-btn-sm" onclick="applyPreset(16.0, 11.0)">Cao điểm cuối năm (16% / 11%)</button>
      </div>

      <form method="post">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="save_thresholds">

        <div class="cfg-field">
          <div class="cfg-field-top">
            <label for="highSlider">Ngưỡng Nguy cơ Cao</label>
            <span id="highValLabel" style="color:#b91c1c;"><?= number_format($highPct, 2) ?>%</span>
          </div>
          <input type="range" id="highSlider" name="high_pct" min="3" max="35" step="0.01" value="<?= e(number_format($highPct, 2, '.', '')) ?>">
        </div>

        <div class="cfg-field">
          <div class="cfg-field-top">
            <label for="medSlider">Ngưỡng Trung bình</label>
            <span id="medValLabel" style="color:#b45309;"><?= number_format($medPct, 2) ?>%</span>
          </div>
          <input type="range" id="medSlider" name="med_pct" min="1" max="25" step="0.01" value="<?= e(number_format($medPct, 2, '.', '')) ?>">
        </div>

        <div style="display:flex; gap:10px; flex-wrap:wrap; margin-top:18px;">
          <button type="submit" class="cfg-btn cfg-btn-primary">
            <span class="material-symbols-outlined">save</span>
            <span>Lưu và áp dụng</span>
          </button>
          <button type="submit" name="action" value="reset_thresholds" class="cfg-btn">
            <span class="material-symbols-outlined">restart_alt</span>
            <span>Đặt lại mặc định</span>
          </button>
        </div>
      </form>

      <div class="cfg-note">
        Cơ sở tham chiếu: Tỷ lệ giao trễ trung bình năm của tập Olist là <strong><?= number_format($basePct, 2, ',', '.') ?>%</strong>.
        Vào mùa cao điểm tháng 11–12, xác suất trễ tự nhiên tăng cao nên Quản trị có thể chọn mức <strong>Cao điểm cuối năm</strong> để lọc đúng nhóm đơn rủi ro nhất.
      </div>
    </div>

    <div class="cfg-panel">
      <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:10px; margin-bottom:14px;">
        <div>
          <h2>Xem trước phân bổ trên dữ liệu hiện tại</h2>
          <p class="cfg-desc" style="margin-bottom:0;">Đã chấm điểm: <strong><?= $totalScored ?></strong> đơn<?= $dist['unscored'] > 0 ? ' · Chưa chấm: <strong>' . $dist['unscored'] . '</strong>' : '' ?></p>
        </div>
        <?php if ($dist['unscored'] > 0): ?>
          <form method="post" style="margin:0;">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="score_missing">
            <button type="submit" class="cfg-btn cfg-btn-sm">
              <span class="material-symbols-outlined" style="font-size:15px;">refresh</span>
              <span>Chấm <?= $dist['unscored'] ?> đơn</span>
            </button>
          </form>
        <?php endif; ?>
      </div>

      <div class="dist-list">
        <div class="dist-item">
          <div class="dist-item-top">
            <strong style="color:#b91c1c;">Nguy cơ Cao</strong>
            <div class="dist-meta">
              <strong id="prevHigh" style="font-size:15px; color:#111827;"><?= $dist['high'] ?></strong>
              <span style="color:#6b7280;" id="pctHigh">0%</span>
            </div>
          </div>
          <div class="dist-bar-track"><div class="dist-bar-fill" id="barHigh" style="background:#dc2626; width:0%;"></div></div>
        </div>

        <div class="dist-item">
          <div class="dist-item-top">
            <strong style="color:#b45309;">Trung bình</strong>
            <div class="dist-meta">
              <strong id="prevMed" style="font-size:15px; color:#111827;"><?= $dist['medium'] ?></strong>
              <span style="color:#6b7280;" id="pctMed">0%</span>
            </div>
          </div>
          <div class="dist-bar-track"><div class="dist-bar-fill" id="barMed" style="background:#d97706; width:0%;"></div></div>
        </div>

        <div class="dist-item">
          <div class="dist-item-top">
            <strong style="color:#15803d;">Nguy cơ Thấp</strong>
            <div class="dist-meta">
              <strong id="prevLow" style="font-size:15px; color:#111827;"><?= $dist['low'] ?></strong>
              <span style="color:#6b7280;" id="pctLow">0%</span>
            </div>
          </div>
          <div class="dist-bar-track"><div class="dist-bar-fill" id="barLow" style="background:#16a34a; width:0%;"></div></div>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- TAB 2: THU NGHIEM TINH DIEM -->
<div class="cfg-pane" id="tab-simulator">
  <div class="cfg-grid">
    <div class="cfg-panel">
      <h2>Nhập thông số vận đơn thử nghiệm</h2>
      <p class="cfg-desc">Gửi trực tiếp thông số đơn hàng sang dịch vụ Python (<code>POST /predict</code>) để kiểm tra kết quả dự báo.</p>

      <div class="cfg-presets">
        <button type="button" class="cfg-btn cfg-btn-sm" onclick="loadSimCase(4, 65000, 2100000, 3)">Hỏa tốc (VNĐ)</button>
        <button type="button" class="cfg-btn cfg-btn-sm" onclick="loadSimCase(8, 30000, 380000, 1)">Tiêu chuẩn (VNĐ)</button>
        <button type="button" class="cfg-btn cfg-btn-sm" onclick="loadSimCase(18, 16000, 120000, 1)">Tiết kiệm (VNĐ)</button>
      </div>

      <div class="sim-grid-2">
        <div>
          <label for="simPromised" style="display:block; font-size:12.5px; font-weight:600; color:#374151; margin-bottom:4px;">Số ngày hẹn giao</label>
          <input type="number" id="simPromised" class="cfg-input" value="6" min="1" max="60">
        </div>
        <div>
          <label for="simFreight" style="display:block; font-size:12.5px; font-weight:600; color:#374151; margin-bottom:4px;">Phí vận chuyển (VNĐ)</label>
          <input type="number" id="simFreight" class="cfg-input" value="65000" min="0" step="1000">
        </div>
        <div>
          <label for="simPrice" style="display:block; font-size:12.5px; font-weight:600; color:#374151; margin-bottom:4px;">Giá trị hàng (VNĐ)</label>
          <input type="number" id="simPrice" class="cfg-input" value="1500000" min="0" step="50000">
        </div>
        <div>
          <label for="simItems" style="display:block; font-size:12.5px; font-weight:600; color:#374151; margin-bottom:4px;">Số kiện hàng</label>
          <input type="number" id="simItems" class="cfg-input" value="2" min="1" max="20">
        </div>
      </div>

      <button type="button" class="cfg-btn cfg-btn-primary" onclick="runSimulation()">
        <span class="material-symbols-outlined">play_arrow</span>
        <span>Tính điểm dự báo</span>
      </button>
    </div>

    <div class="cfg-panel">
      <h2>Kết quả trả về từ dịch vụ ML</h2>
      <p class="cfg-desc">Áp dụng theo ngưỡng đang chọn tại tab Ngưỡng phân loại.</p>

      <div class="sim-output">
        <div style="display:flex; justify-content:space-between; align-items:center;">
          <span style="font-size:12px; font-weight:600; color:#6b7280; text-transform:uppercase;">Xác suất giao trễ</span>
          <span class="sim-tag" id="simBadge" style="background:#e5e7eb; color:#374151;">Chờ chạy</span>
        </div>
        <div class="sim-score" id="simScoreText">--%</div>
        <div style="font-size:13px; color:#4b5563;" id="simRelText">Bấm Tính điểm dự báo để kiểm tra.</div>
        <div style="margin-top:12px; padding-top:10px; border-top:1px solid #e5e7eb;">
          <div style="font-size:12px; font-weight:600; color:#374151; margin-bottom:4px;">Yếu tố tác động chính:</div>
          <ul id="simReasons" style="margin:0; padding-left:18px; font-size:13px; color:#4b5563; line-height:1.6;"></ul>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- TAB 3: THONG SO MO HINH -->
<div class="cfg-pane" id="tab-model">
  <div class="cfg-kpi-4">
    <div class="cfg-kpi-card">
      <div class="cfg-kpi-label">Chỉ số ROC-AUC</div>
      <div class="cfg-kpi-val" style="color:#1d4ed8;"><?= number_format((float) ($metrics['roc_auc'] ?? 0.6354), 4, ',', '.') ?></div>
      <div class="cfg-kpi-sub">Đánh giá trên tập kiểm thử</div>
    </div>
    <div class="cfg-kpi-card">
      <div class="cfg-kpi-label">Tập huấn luyện / Kiểm thử</div>
      <div class="cfg-kpi-val"><?= number_format((int) ($metrics['train_size'] ?? 77176), 0, ',', '.') ?> / <?= number_format((int) ($metrics['test_size'] ?? 19294), 0, ',', '.') ?></div>
      <div class="cfg-kpi-sub">Chia 80/20 theo thời gian</div>
    </div>
    <div class="cfg-kpi-card">
      <div class="cfg-kpi-label">Tỷ lệ trễ trung bình</div>
      <div class="cfg-kpi-val"><?= number_format($basePct, 2, ',', '.') ?>%</div>
      <div class="cfg-kpi-sub">Mốc chuẩn tập test Olist</div>
    </div>
    <div class="cfg-kpi-card">
      <div class="cfg-kpi-label">Top-20 Mô hình vs Baseline</div>
      <div class="cfg-kpi-val"><?= (int) ($metrics['top20_model_late_count'] ?? 5) ?>/20 vs <?= (int) ($metrics['top20_baseline_shortest_deadline_late_count'] ?? 6) ?>/20</div>
      <div class="cfg-kpi-sub">So với lọc hạn giao ngắn nhất</div>
    </div>
  </div>

  <div class="cfg-panel" style="margin-bottom:18px;">
    <h2>Thông số huấn luyện &amp; đặc trưng đầu vào</h2>
    <p class="cfg-desc">Mô hình huấn luyện ngoại tuyến bằng scikit-learn, chỉ dùng 5 nhóm đặc trưng tại thời điểm đặt hàng để chống rò rỉ dữ liệu.</p>

    <div class="spec-grid">
      <div class="spec-item">
        <label>Thuật toán phân loại được chọn</label>
        <strong><?= e((string) ($metrics['selected_model'] ?? 'LogisticRegression')) ?></strong>
      </div>
      <div class="spec-item">
        <label>Mốc cắt thời gian (Train / Test)</label>
        <strong><?= e((string) ($metrics['time_split_cutoff'] ?? '2018-05-26 18:18:03')) ?></strong>
      </div>
      <div class="spec-item">
        <label>Tổng dữ liệu Olist sau ghép</label>
        <strong><?= number_format((int) ($metrics['total_merged_orders'] ?? 98666), 0, ',', '.') ?> đơn (<?= number_format((int) ($metrics['unlabeled_business_test_orders'] ?? 2196), 0, ',', '.') ?> tách riêng)</strong>
      </div>
    </div>

    <?php if (!empty($metrics['model_comparison']) && is_array($metrics['model_comparison'])): ?>
      <div style="margin-top:16px; padding-top:14px; border-top:1px solid #f3f4f6;">
        <div style="font-size:13px; font-weight:600; color:#374151; margin-bottom:8px;">Đối chiếu thực nghiệm 3 thuật toán trên cùng tập kiểm thử (19.294 đơn)</div>
        <div style="overflow-x:auto;">
          <table style="width:100%; border-collapse:collapse; font-size:13px;">
            <thead>
              <tr style="background:#f9fafb; border-bottom:1px solid #e5e7eb; color:#6b7280; font-size:12px;">
                <th style="text-align:left; padding:8px 10px;">Thuật toán</th>
                <th style="text-align:right; padding:8px 10px;">ROC-AUC</th>
                <th style="text-align:right; padding:8px 10px;">Top-20 đơn trễ</th>
                <th style="text-align:right; padding:8px 10px;">Trạng thái</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($metrics['model_comparison'] as $mc):
                $isChosen = (($mc['model'] ?? '') === ($metrics['selected_model'] ?? ''));
              ?>
                <tr style="border-bottom:1px solid #f3f4f6; <?= $isChosen ? 'background:#eff6ff;' : '' ?>">
                  <td style="padding:8px 10px; font-weight:<?= $isChosen ? '700' : '500' ?>; color:#111827;"><?= e((string) ($mc['model'] ?? '')) ?></td>
                  <td style="padding:8px 10px; text-align:right; font-weight:700; color:<?= $isChosen ? '#1d4ed8' : '#374151' ?>;"><?= number_format((float) ($mc['roc_auc'] ?? 0), 4, ',', '.') ?></td>
                  <td style="padding:8px 10px; text-align:right;"><?= (int) ($mc['top20_late'] ?? 0) ?>/20</td>
                  <td style="padding:8px 10px; text-align:right;">
                    <?php if ($isChosen): ?>
                      <span style="font-size:11.5px; background:#dbeafe; color:#1d4ed8; padding:2px 8px; border-radius:4px; font-weight:600;">Đang sử dụng</span>
                    <?php else: ?>
                      <span style="font-size:11.5px; color:#6b7280;">Đối chiếu</span>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    <?php endif; ?>
  </div>

  <div class="cfg-panel">
    <h2>Mẫu đối chiếu thực tế trên tập kiểm thử</h2>
    <p class="cfg-desc">Ghi nhận 1 trường hợp dự báo đúng và 1 trường hợp chưa đạt để đánh giá ưu và nhược điểm của mô hình.</p>

    <?php
      $okCase = $metrics['example_correct_case'] ?? null;
      $badCase = $metrics['example_incorrect_case'] ?? null;
      $fmtActualDays = static function (?array $c): string {
          if (!$c || empty($c['delivered_at']) || empty($c['promised_date'])) {
              return 'Không rõ';
          }
          $del = new DateTimeImmutable(substr((string) $c['delivered_at'], 0, 10));
          $pro = new DateTimeImmutable(substr((string) $c['promised_date'], 0, 10));
          $diff = (int) $pro->diff($del)->format('%r%a');
          if ($diff > 0) {
              return "Giao trễ {$diff} ngày";
          }
          if ($diff < 0) {
              return 'Giao sớm ' . abs($diff) . ' ngày';
          }
          return 'Giao đúng ngày hẹn';
      };
    ?>
    <div class="cfg-case-grid">
      <?php if ($okCase): ?>
        <div class="case-card case-card-ok">
          <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
            <strong style="color:#15803d; font-size:14px;">Ca dự báo Đúng</strong>
            <span style="font-size:12px; background:#f0fdf4; color:#15803d; padding:2px 8px; border-radius:4px; font-weight:600;">Khớp thực tế</span>
          </div>
          <div class="case-row"><span>Mã đơn Olist</span><strong><?= e(substr((string) $okCase['order_id'], 0, 14)) ?>…</strong></div>
          <div class="case-row"><span>Thông số lúc đặt</span><strong>Giá <?= number_format((float) $okCase['total_price'], 0) ?> · Ship <?= number_format((float) $okCase['total_freight'], 1) ?> · Hẹn <?= (int) $okCase['promised_days'] ?> ngày</strong></div>
          <div class="case-row"><span>Xác suất ML dự báo</span><strong style="color:#b91c1c;"><?= number_format((float) $okCase['risk_score'] * 100, 2) ?>% (Nguy cơ cao)</strong></div>
          <div class="case-row"><span>Kết quả giao thực tế</span><strong><?= e($fmtActualDays($okCase)) ?> (<?= e(substr((string) $okCase['delivered_at'], 0, 10)) ?> / hạn <?= e((string) $okCase['promised_date']) ?>)</strong></div>
        </div>
      <?php endif; ?>

      <?php if ($badCase): ?>
        <div class="case-card case-card-warn">
          <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
            <strong style="color:#b45309; font-size:14px;">Ca dự báo Sai</strong>
            <span style="font-size:12px; background:#fffbeb; color:#b45309; padding:2px 8px; border-radius:4px; font-weight:600;">Cảnh báo giả</span>
          </div>
          <div class="case-row"><span>Mã đơn Olist</span><strong><?= e(substr((string) $badCase['order_id'], 0, 14)) ?>…</strong></div>
          <div class="case-row"><span>Thông số lúc đặt</span><strong>Giá <?= number_format((float) $badCase['total_price'], 0) ?> · Ship <?= number_format((float) $badCase['total_freight'], 1) ?> · Hẹn <?= (int) $badCase['promised_days'] ?> ngày</strong></div>
          <div class="case-row"><span>Xác suất ML dự báo</span><strong style="color:#b91c1c;"><?= number_format((float) $badCase['risk_score'] * 100, 2) ?>% (Nguy cơ cao)</strong></div>
          <div class="case-row"><span>Kết quả giao thực tế</span><strong><?= e($fmtActualDays($badCase)) ?> (<?= e(substr((string) $badCase['delivered_at'], 0, 10)) ?> / hạn <?= e((string) $badCase['promised_date']) ?>)</strong></div>
        </div>
      <?php endif; ?>
    </div>
  </div>
</div>

<script>
const dbScores = <?= json_encode($allScoresFloat) ?>;
const highSlider = document.getElementById('highSlider');
const medSlider  = document.getElementById('medSlider');
const highLabel  = document.getElementById('highValLabel');
const medLabel   = document.getElementById('medValLabel');

document.querySelectorAll('.cfg-tab').forEach(btn => {
  btn.addEventListener('click', () => {
    document.querySelectorAll('.cfg-tab').forEach(b => b.classList.remove('active'));
    document.querySelectorAll('.cfg-pane').forEach(p => p.classList.remove('active'));
    btn.classList.add('active');
    document.getElementById(btn.dataset.tab).classList.add('active');
  });
});

function updatePreview() {
  let h = parseFloat(highSlider.value);
  let m = parseFloat(medSlider.value);
  if (m >= h) {
    m = Math.max(1.0, +(h - 0.5).toFixed(2));
    medSlider.value = m;
  }
  highLabel.textContent = h.toFixed(2) + '%';
  medLabel.textContent  = m.toFixed(2) + '%';

  let cHigh = 0, cMed = 0, cLow = 0;
  const hDec = h / 100.0, mDec = m / 100.0;
  for (const s of dbScores) {
    if (s >= hDec) cHigh++;
    else if (s >= mDec) cMed++;
    else cLow++;
  }
  const total = Math.max(1, dbScores.length);
  const pH = (cHigh * 100 / total).toFixed(1);
  const pM = (cMed * 100 / total).toFixed(1);
  const pL = (cLow * 100 / total).toFixed(1);

  document.getElementById('prevHigh').textContent = cHigh + ' đơn';
  document.getElementById('prevMed').textContent  = cMed + ' đơn';
  document.getElementById('prevLow').textContent  = cLow + ' đơn';
  document.getElementById('pctHigh').textContent  = pH + '%';
  document.getElementById('pctMed').textContent   = pM + '%';
  document.getElementById('pctLow').textContent   = pL + '%';
  document.getElementById('barHigh').style.width  = pH + '%';
  document.getElementById('barMed').style.width   = pM + '%';
  document.getElementById('barLow').style.width   = pL + '%';
}

function applyPreset(h, m) {
  highSlider.value = h;
  medSlider.value = m;
  updatePreview();
}

highSlider.addEventListener('input', updatePreview);
medSlider.addEventListener('input', updatePreview);
updatePreview();

function loadSimCase(days, freight, price, items) {
  document.getElementById('simPromised').value = days;
  document.getElementById('simFreight').value = freight;
  document.getElementById('simPrice').value = price;
  document.getElementById('simItems').value = items;
  runSimulation();
}

async function runSimulation() {
  const payload = {
    promised_days: parseInt(document.getElementById('simPromised').value || '6', 10),
    total_freight: parseFloat(document.getElementById('simFreight').value || '30000'),
    total_price: parseFloat(document.getElementById('simPrice').value || '500000'),
    item_count: parseInt(document.getElementById('simItems').value || '1', 10),
    purchased_at: new Date().toISOString().slice(0, 19).replace('T', ' '),
    high_threshold: parseFloat(highSlider.value) / 100.0,
    medium_threshold: parseFloat(medSlider.value) / 100.0
  };

  try {
    const res = await fetch('/api/ml_simulate.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload)
    });
    const json = await res.json();
    if (!json.ok) {
      document.getElementById('simScoreText').textContent = 'Lỗi';
      document.getElementById('simRelText').textContent = json.error || 'Không gọi được dịch vụ ML';
      return;
    }
    const d = json.data;
    const scoreEl = document.getElementById('simScoreText');
    const badgeEl = document.getElementById('simBadge');
    scoreEl.textContent = (d.risk_score * 100).toFixed(2) + '%';
    document.getElementById('simRelText').textContent =
      `Tương đương ${d.relative_risk}x so với tỷ lệ trễ trung bình (${(d.baseline_rate * 100).toFixed(2)}%).`;

    if (d.risk_level === 'high') {
      badgeEl.textContent = 'Nguy cơ Cao';
      badgeEl.style.background = '#fef2f2'; badgeEl.style.color = '#b91c1c';
    } else if (d.risk_level === 'medium') {
      badgeEl.textContent = 'Trung bình';
      badgeEl.style.background = '#fffbeb'; badgeEl.style.color = '#b45309';
    } else {
      badgeEl.textContent = 'Nguy cơ Thấp';
      badgeEl.style.background = '#f0fdf4'; badgeEl.style.color = '#15803d';
    }

    const list = document.getElementById('simReasons');
    list.innerHTML = '';
    (d.reasons || []).forEach(r => {
      const li = document.createElement('li');
      li.textContent = r;
      list.appendChild(li);
    });
  } catch (err) {
    document.getElementById('simRelText').textContent = 'Lỗi kết nối: ' + err.message;
  }
}

runSimulation();
</script>
<?php render_footer(); ?>
