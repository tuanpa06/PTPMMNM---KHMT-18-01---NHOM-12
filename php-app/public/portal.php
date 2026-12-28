<?php
declare(strict_types=1);

require_once __DIR__ . '/../views/portal_layout.php';

$pdo = db();
$user = current_user();
$isCustomer = $user && (($user['role'] ?? '') === 'customer');

$rawCodes = trim((string) ($_GET['codes'] ?? ''));
$searchedCodes = [];
$foundOrders = [];
$notFoundCodes = [];

if ($rawCodes !== '') {
    $parts = preg_split('/[\s,;]+/', $rawCodes) ?: [];
    foreach ($parts as $p) {
        $p = trim($p);
        if ($p !== '' && !in_array($p, $searchedCodes, true)) {
            $searchedCodes[] = $p;
        }
        if (count($searchedCodes) >= 10) {
            break;
        }
    }

    if (!empty($searchedCodes)) {
        $placeholders = implode(',', array_fill(0, count($searchedCodes), '?'));
        $stmt = $pdo->prepare(
            "SELECT id, order_code, sender_name, receiver_name, receiver_address,
                    service_type, purchased_at, promised_date, promised_days,
                    item_count, delivery_status, current_stage, delivered_at
             FROM orders
             WHERE order_code IN ({$placeholders})"
        );
        $stmt->execute($searchedCodes);
        $rowsByCode = [];
        foreach ($stmt->fetchAll() as $row) {
            $rowsByCode[strtoupper((string) $row['order_code'])] = $row;
        }

        $evStmt = $pdo->prepare(
            'SELECT stage_code, stage_label, location, note, created_at
             FROM order_tracking_events
             WHERE order_id = :oid
             ORDER BY created_at DESC, id DESC'
        );

        foreach ($searchedCodes as $code) {
            $key = strtoupper($code);
            if (isset($rowsByCode[$key])) {
                $ord = $rowsByCode[$key];
                $evStmt->execute([':oid' => (int) $ord['id']]);
                $ord['events'] = $evStmt->fetchAll();
                $foundOrders[] = $ord;
            } else {
                $notFoundCodes[] = $code;
            }
        }
    }
}

function portal_service_label(string $type): string
{
    return match ($type) {
        'express' => 'Chuyển phát Hỏa tốc',
        'economy' => 'Chuyển phát Tiết kiệm',
        default   => 'Chuyển phát Tiêu chuẩn',
    };
}

function portal_stage_step(string $deliveryStatus, string $currentStage): int
{
    if ($deliveryStatus === 'delivered') {
        return 4;
    }
    if ($deliveryStatus === 'canceled') {
        return 0;
    }
    return match ($currentStage) {
        'created'              => 1,
        'picked_up', 'in_hub', 'in_transit' => 2,
        'out_for_delivery'     => 3,
        'delivered'            => 4,
        default                => 2,
    };
}

function portal_status_badge(string $deliveryStatus, string $currentStage): array
{
    if ($deliveryStatus === 'delivered') {
        return ['Giao thành công', '#f0fdf4', '#15803d'];
    }
    if ($deliveryStatus === 'canceled') {
        return ['Đã hủy vận đơn', '#f3f4f6', '#4b5563'];
    }
    return match ($currentStage) {
        'created'          => ['Đã tiếp nhận', '#eff6ff', '#1d4ed8'],
        'picked_up'        => ['Đã lấy hàng', '#eff6ff', '#1d4ed8'],
        'out_for_delivery' => ['Đang phát hàng', '#fffbeb', '#b45309'],
        default            => ['Đang vận chuyển', '#eff6ff', '#1d4ed8'],
    };
}

render_portal_header('Tra cứu vận đơn', 'portal');
?>
<style>
  .hero-banner {
    background: #fff;
    border: 1px solid #e5e7eb;
    border-radius: 8px;
    padding: 36px 32px;
    margin-bottom: 24px;
  }
  .hero-inner { max-width: 720px; margin: 0 auto; text-align: center; }
  .hero-banner h1 { margin: 0 0 8px; font-size: 26px; font-weight: 700; color: #111827; }
  .hero-banner p { margin: 0 0 22px; font-size: 14.5px; color: #4b5563; }
  .track-form { display: flex; gap: 10px; max-width: 640px; margin: 0 auto; }
  @media (max-width: 600px) { .track-form { flex-direction: column; } }
  .track-input {
    flex: 1;
    padding: 12px 14px;
    border: 1px solid #cbd5e1;
    border-radius: 6px;
    font-size: 14.5px;
    color: #111827;
  }
  .track-input:focus { outline: none; border-color: #1d4ed8; box-shadow: 0 0 0 3px rgba(29,78,216,.12); }

  .card-grid-3 { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 16px; margin-bottom: 24px; }
  @media (max-width: 820px) { .card-grid-3 { grid-template-columns: 1fr; } }
  .svc-card {
    background: #fff;
    border: 1px solid #e5e7eb;
    border-radius: 8px;
    padding: 20px;
    display: flex;
    flex-direction: column;
    justify-content: space-between;
  }
  .svc-icon {
    width: 38px; height: 38px; border-radius: 8px;
    background: #eff6ff; color: #1d4ed8;
    display: inline-flex; align-items: center; justify-content: center;
    margin-bottom: 12px;
  }
  .svc-card h2 { margin: 0 0 6px; font-size: 16px; color: #111827; }
  .svc-card p { margin: 0 0 14px; font-size: 13.5px; color: #4b5563; }
  .svc-link { display: inline-flex; align-items: center; gap: 4px; font-size: 13px; font-weight: 600; color: #1d4ed8; text-decoration: none; }
  .svc-link:hover { text-decoration: underline; }

  .order-track-card {
    background: #fff;
    border: 1px solid #e5e7eb;
    border-radius: 8px;
    margin-bottom: 18px;
    overflow: hidden;
  }
  .ot-head {
    background: #f9fafb;
    padding: 14px 20px;
    border-bottom: 1px solid #e5e7eb;
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px;
  }
  .ot-body { padding: 18px 20px; }
  .ot-meta {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 12px;
    margin-bottom: 18px;
    padding-bottom: 14px;
    border-bottom: 1px solid #f3f4f6;
    font-size: 13px;
  }
  @media (max-width: 768px) { .ot-meta { grid-template-columns: repeat(2, 1fr); } }
  .ot-meta label { display: block; font-size: 11.5px; color: #6b7280; margin-bottom: 2px; }
  .ot-meta strong { color: #111827; }

  .stepper { display: grid; grid-template-columns: repeat(4, 1fr); gap: 8px; margin-bottom: 20px; }
  @media (max-width: 680px) { .stepper { grid-template-columns: repeat(2, 1fr); } }
  .step-item {
    border: 1px solid #e5e7eb; border-radius: 6px; padding: 10px 12px;
    font-size: 12.5px; color: #6b7280; background: #f9fafb;
    display: flex; align-items: center; gap: 8px;
  }
  .step-item.done { border-color: #bfdbfe; background: #eff6ff; color: #1e3a8a; font-weight: 600; }
  .step-item.done .material-symbols-outlined { color: #1d4ed8; }

  .timeline { list-style: none; margin: 0; padding: 0; border-left: 2px solid #e5e7eb; margin-left: 8px; }
  .timeline li { position: relative; padding: 0 0 14px 20px; font-size: 13px; }
  .timeline li:last-child { padding-bottom: 0; }
  .timeline li::before {
    content: ''; position: absolute; left: -6px; top: 4px;
    width: 10px; height: 10px; border-radius: 50%; background: #cbd5e1;
  }
  .timeline li:first-child::before { background: #1d4ed8; }
  .tl-time { font-size: 12px; color: #6b7280; }
  .tl-title { font-weight: 600; color: #111827; }
  .tl-loc { font-size: 12.5px; color: #4b5563; }

  .cta-strip {
    background: #fff;
    border: 1px solid #e5e7eb;
    border-radius: 8px;
    padding: 22px 24px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 16px;
  }
</style>

<section class="hero-banner">
  <div class="hero-inner">
    <h1>Tra cứu hành trình vận đơn</h1>
    <p>Nhập mã vận đơn để kiểm tra vị trí hiện tại và thời gian giao dự kiến. Có thể tra cứu nhiều mã cùng lúc bằng dấu phẩy.</p>
    <form method="get" action="/portal.php" class="track-form">
      <input
        type="text"
        name="codes"
        class="track-input"
        placeholder="Nhập mã vận đơn (VD: DGE-2026-001)"
        value="<?= e($rawCodes) ?>"
        required
      >
      <button type="submit" class="pt-btn pt-btn-primary" style="padding:12px 22px;">
        <span class="material-symbols-outlined">search</span>
        <span>Tra cứu</span>
      </button>
    </form>
  </div>
</section>

<?php if ($rawCodes !== ''): ?>
  <?php if (!empty($notFoundCodes)): ?>
    <div style="background:#fef2f2; border:1px solid #fecaca; color:#991b1b; padding:12px 16px; border-radius:6px; margin-bottom:16px; font-size:13.5px;">
      Không tìm thấy vận đơn với mã: <strong><?= e(implode(', ', $notFoundCodes)) ?></strong>. Vui lòng kiểm tra lại.
    </div>
  <?php endif; ?>

  <?php foreach ($foundOrders as $ord):
    [$stLabel, $stBg, $stColor] = portal_status_badge((string) $ord['delivery_status'], (string) $ord['current_stage']);
    $step = portal_stage_step((string) $ord['delivery_status'], (string) $ord['current_stage']);
  ?>
    <div class="order-track-card">
      <div class="ot-head">
        <div>
          <span style="font-size:12px; color:#6b7280;">Mã vận đơn</span>
          <div style="font-size:17px; font-weight:700; color:#111827;"><?= e($ord['order_code']) ?></div>
        </div>
        <span style="padding:5px 12px; border-radius:4px; font-size:12.5px; font-weight:600; background:<?= $stBg ?>; color:<?= $stColor ?>;">
          <?= e($stLabel) ?>
        </span>
      </div>

      <div class="ot-body">
        <div class="ot-meta">
          <div>
            <label>Người gửi</label>
            <strong><?= e($ord['sender_name'] ?: 'Khách hàng') ?></strong>
          </div>
          <div>
            <label>Người nhận</label>
            <strong><?= e($ord['receiver_name'] ?: 'Đang cập nhật') ?></strong>
          </div>
          <div>
            <label>Gói dịch vụ</label>
            <strong><?= e(portal_service_label((string) $ord['service_type'])) ?></strong>
          </div>
          <div>
            <label>Ngày giao dự kiến</label>
            <strong><?= e($ord['promised_date']) ?></strong>
          </div>
        </div>

        <?php if ($ord['delivery_status'] !== 'canceled'): ?>
          <div class="stepper">
            <div class="step-item <?= $step >= 1 ? 'done' : '' ?>">
              <span class="material-symbols-outlined">receipt_long</span>
              <span>1. Tiếp nhận</span>
            </div>
            <div class="step-item <?= $step >= 2 ? 'done' : '' ?>">
              <span class="material-symbols-outlined">warehouse</span>
              <span>2. Trung chuyển</span>
            </div>
            <div class="step-item <?= $step >= 3 ? 'done' : '' ?>">
              <span class="material-symbols-outlined">local_shipping</span>
              <span>3. Đang phát hàng</span>
            </div>
            <div class="step-item <?= $step >= 4 ? 'done' : '' ?>">
              <span class="material-symbols-outlined">task_alt</span>
              <span>4. Giao thành công</span>
            </div>
          </div>
        <?php endif; ?>

        <div style="font-size:13px; font-weight:600; color:#374151; margin-bottom:10px;">Lịch sử hành trình</div>
        <?php if (empty($ord['events'])): ?>
          <ul class="timeline">
            <li>
              <div class="tl-time"><?= e($ord['purchased_at']) ?></div>
              <div class="tl-title">Đã tiếp nhận vận đơn vào hệ thống</div>
              <div class="tl-loc">Trung tâm khai thác DelayGuard Express</div>
            </li>
          </ul>
        <?php else: ?>
          <ul class="timeline">
            <?php foreach ($ord['events'] as $ev): ?>
              <li>
                <div class="tl-time"><?= e($ev['created_at']) ?></div>
                <div class="tl-title"><?= e($ev['stage_label']) ?></div>
                <div class="tl-loc"><?= e($ev['location']) ?><?= $ev['note'] ? ' — ' . e($ev['note']) : '' ?></div>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </div>
    </div>
  <?php endforeach; ?>
<?php else: ?>
  <!-- DICH VU & TIEN ICH DAN SANG CAC TRANG RIENG -->
  <div class="card-grid-3">
    <div class="svc-card">
      <div>
        <span class="svc-icon"><span class="material-symbols-outlined">calculate</span></span>
        <h2>Ước tính cước &amp; thời gian</h2>
        <p>Tra cứu cước vận chuyển và thời gian giao cam kết cho 3 gói Hỏa tốc, Tiêu chuẩn và Tiết kiệm theo tuyến.</p>
      </div>
      <a href="/shipping_fee.php" class="svc-link">
        <span>Tính cước ngay</span>
        <span class="material-symbols-outlined" style="font-size:16px;">arrow_forward</span>
      </a>
    </div>

    <div class="svc-card">
      <div>
        <span class="svc-icon"><span class="material-symbols-outlined">location_on</span></span>
        <h2>Mạng lưới bưu cục</h2>
        <p>Tra cứu địa chỉ bưu cục, kho trung chuyển và khung giờ làm việc tại các tỉnh thành trên toàn quốc.</p>
      </div>
      <a href="/branches.php" class="svc-link">
        <span>Tìm bưu cục gần bạn</span>
        <span class="material-symbols-outlined" style="font-size:16px;">arrow_forward</span>
      </a>
    </div>

    <div class="svc-card">
      <div>
        <span class="svc-icon"><span class="material-symbols-outlined">inventory_2</span></span>
        <h2>Dành cho Khách hàng &amp; Chủ shop</h2>
        <p>Tạo vận đơn trực tuyến, in phiếu gửi nhanh, theo dõi tập trung toàn bộ đơn và gửi yêu cầu giục giao.</p>
      </div>
      <a href="<?= $isCustomer ? '/customer_orders.php' : '/register.php' ?>" class="svc-link">
        <span><?= $isCustomer ? 'Vào quản lý đơn hàng' : 'Đăng ký tài khoản gửi hàng' ?></span>
        <span class="material-symbols-outlined" style="font-size:16px;">arrow_forward</span>
      </a>
    </div>
  </div>

  <div class="cta-strip">
    <div>
      <div style="font-size:16px; font-weight:700; color:#111827; margin-bottom:2px;">Bắt đầu gửi hàng cùng DelayGuard Express</div>
      <div style="font-size:13.5px; color:#6b7280;">Đăng nhập hoặc tạo tài khoản khách hàng để lên vận đơn và quản lý hành trình đơn hàng.</div>
    </div>
    <div style="display:flex; gap:10px; flex-wrap:wrap;">
      <?php if ($isCustomer): ?>
        <a href="/create_order.php" class="pt-btn pt-btn-primary">
          <span class="material-symbols-outlined">add_box</span>
          <span>Tạo vận đơn mới</span>
        </a>
      <?php else: ?>
        <a href="/login.php" class="pt-btn">Đăng nhập</a>
        <a href="/register.php" class="pt-btn pt-btn-primary">Đăng ký miễn phí</a>
      <?php endif; ?>
    </div>
  </div>
<?php endif; ?>

<?php render_portal_footer(); ?>
