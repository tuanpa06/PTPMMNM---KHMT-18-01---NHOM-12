<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/auth.php';
require_once dirname(__DIR__) . '/src/order_service.php';
require_once dirname(__DIR__) . '/src/settings_service.php';
require_once dirname(__DIR__) . '/src/geo_data.php';
require_once dirname(__DIR__) . '/views/layout.php';

$user = require_login();
if (($user['role'] ?? '') === 'customer') {
    header('Location: /customer_orders.php');
    exit;
}

$pdo = db();

$orderId = isset($_GET['id']) && ctype_digit((string) $_GET['id']) ? (int) $_GET['id'] : 0;
if ($orderId <= 0) {
    http_response_code(400);
    echo 'Mã đơn hàng không hợp lệ.';
    exit;
}

$rawReturn = (string) ($_GET['return_to'] ?? $_POST['return_to'] ?? '/index.php');
$returnTo = (str_starts_with($rawReturn, '/') && !str_starts_with($rawReturn, '//'))
    ? $rawReturn
    : '/index.php';

$flashMessage = '';
$flashType = 'success';

function fetch_order_by_id(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare(
        'SELECT o.*, u.full_name AS assignee_name, u.username AS assignee_username
         FROM orders o
         LEFT JOIN users u ON u.id = o.assigned_to
         WHERE o.id = :id
         LIMIT 1'
    );
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function tracking_stage_options(): array
{
    return [
        'picked_up'        => 'Bưu tá đã lấy hàng thành công',
        'in_hub'           => 'Đã nhập kho phân loại khu vực',
        'in_transit'       => 'Đang trung chuyển liên tỉnh',
        'out_for_delivery' => 'Bưu tá đang đi giao hàng',
    ];
}

function detail_service_label(?string $type): string
{
    return match ($type) {
        'express' => 'Chuyển phát Hỏa tốc',
        'economy' => 'Chuyển phát Tiết kiệm',
        default   => 'Chuyển phát Tiêu chuẩn',
    };
}

$order = fetch_order_by_id($pdo, $orderId);
if (!$order) {
    http_response_code(404);
    echo 'Không tìm thấy đơn hàng yêu cầu.';
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf($_POST['csrf_token'] ?? null)) {
        $flashMessage = 'Phiên làm việc không hợp lệ. Vui lòng thử lại.';
        $flashType = 'error';
    } else {
        $action = (string) ($_POST['action'] ?? '');
        $isFinalized = in_array((string) $order['delivery_status'], ['delivered', 'canceled'], true);
        $isAssignedToMe = ((int) ($order['assigned_to'] ?? 0) === (int) $user['id']);

        // 1. Phân công / Đổi người phụ trách (chỉ Quản trị, đơn chưa chốt)
        if ($action === 'assign') {
            if ($user['role'] !== 'leader') {
                http_response_code(403);
                $flashMessage = 'Chỉ Trưởng nhóm mới có quyền phân công hoặc đổi người phụ trách.';
                $flashType = 'error';
            } elseif ($isFinalized) {
                $flashMessage = 'Đơn hàng đã chốt kết quả, không thể phân công lại.';
                $flashType = 'error';
            } else {
                $assigneeId = isset($_POST['assigned_to']) && ctype_digit((string) $_POST['assigned_to'])
                    ? (int) $_POST['assigned_to']
                    : 0;
                $nextCheckRaw = trim((string) ($_POST['next_check_at'] ?? ''));
                $note = trim((string) ($_POST['note'] ?? ''));

                $nextCheckFormatted = null;
                $validInput = true;

                if ($nextCheckRaw !== '') {
                    $dtCheck = parse_datetime_strict(str_replace('T', ' ', $nextCheckRaw));
                    if ($dtCheck === null) {
                        $validInput = false;
                        $flashMessage = 'Thời gian hẹn kiểm tra tiếp theo không hợp lệ.';
                        $flashType = 'error';
                    } else {
                        $nextCheckFormatted = $dtCheck->format('Y-m-d H:i:s');
                    }
                }

                $targetUser = null;
                if ($validInput && $assigneeId > 0) {
                    $uStmt = $pdo->prepare(
                        "SELECT id, full_name FROM users WHERE id = :id AND role IN ('leader', 'staff') AND is_active = 1 LIMIT 1"
                    );
                    $uStmt->execute([':id' => $assigneeId]);
                    $targetUser = $uStmt->fetch() ?: null;
                    if (!$targetUser) {
                        $validInput = false;
                        $flashMessage = 'Người phụ trách được chọn không hợp lệ.';
                        $flashType = 'error';
                    }
                } elseif ($validInput) {
                    $validInput = false;
                    $flashMessage = 'Vui lòng chọn người phụ trách.';
                    $flashType = 'error';
                }

                if ($validInput && $targetUser) {
                    $oldAssigneeName = $order['assignee_name'] ?: 'Chưa phân công';
                    $logNote = $note !== ''
                        ? $note
                        : sprintf('Phân công từ [%s] sang [%s].', $oldAssigneeName, $targetUser['full_name']);

                    $pdo->beginTransaction();
                    try {
                        $pdo->prepare('UPDATE orders SET assigned_to = :assigned_to WHERE id = :id')
                            ->execute([':assigned_to' => (int) $targetUser['id'], ':id' => $orderId]);

                        $pdo->prepare(
                            'INSERT INTO order_logs (order_id, actor_id, action_type, assigned_to_id, next_check_at, note)
                             VALUES (:order_id, :actor_id, "assign", :assigned_to_id, :next_check_at, :note)'
                        )->execute([
                            ':order_id'       => $orderId,
                            ':actor_id'       => (int) $user['id'],
                            ':assigned_to_id' => (int) $targetUser['id'],
                            ':next_check_at'  => $nextCheckFormatted,
                            ':note'           => $logNote,
                        ]);

                        $pdo->commit();
                        $flashMessage = 'Đã phân công cho ' . $targetUser['full_name'] . ' và lưu lịch sử phân công.';
                        $flashType = 'success';
                    } catch (Throwable $e) {
                        $pdo->rollBack();
                        $flashMessage = 'Lỗi lưu phân công: ' . $e->getMessage();
                        $flashType = 'error';
                    }
                }
            }
        }

        // 2. Thêm ghi chú xử lý nội bộ
        elseif ($action === 'add_note') {
            $note = trim((string) ($_POST['note'] ?? ''));
            $nextCheckRaw = trim((string) ($_POST['next_check_at'] ?? ''));
            $nextCheckFormatted = null;

            if ($note === '') {
                $flashMessage = 'Vui lòng nhập nội dung ghi chú xử lý.';
                $flashType = 'error';
            } else {
                $validDate = true;
                if ($nextCheckRaw !== '') {
                    $dtCheck = parse_datetime_strict(str_replace('T', ' ', $nextCheckRaw));
                    if ($dtCheck === null) {
                        $validDate = false;
                        $flashMessage = 'Lịch kiểm tra tiếp theo không đúng định dạng.';
                        $flashType = 'error';
                    } else {
                        $nextCheckFormatted = $dtCheck->format('Y-m-d H:i:s');
                    }
                }

                if ($validDate) {
                    $pdo->prepare(
                        'INSERT INTO order_logs (order_id, actor_id, action_type, assigned_to_id, next_check_at, note)
                         VALUES (:order_id, :actor_id, "note", :assigned_to_id, :next_check_at, :note)'
                    )->execute([
                        ':order_id'       => $orderId,
                        ':actor_id'       => (int) $user['id'],
                        ':assigned_to_id' => $order['assigned_to'] ? (int) $order['assigned_to'] : null,
                        ':next_check_at'  => $nextCheckFormatted,
                        ':note'           => $note,
                    ]);
                    $flashMessage = 'Đã lưu ghi chú xử lý vào lịch sử đơn hàng.';
                    $flashType = 'success';
                }
            }
        }

        // 3. Cập nhật chặng hành trình (chỉ đơn đang giao & đúng người phụ trách hoặc Quản trị)
        elseif ($action === 'add_tracking_event') {
            $stageOpts = tracking_stage_options();
            $stageCode = (string) ($_POST['stage_code'] ?? '');
            $location = trim((string) ($_POST['location'] ?? ''));
            $trackingNote = trim((string) ($_POST['tracking_note'] ?? ''));

            if ($isFinalized) {
                http_response_code(403);
                $flashMessage = 'Đơn hàng đã hoàn tất hoặc đã hủy, không thể thêm chặng hành trình.';
                $flashType = 'error';
            } elseif ($user['role'] === 'staff' && !$isAssignedToMe) {
                http_response_code(403);
                $flashMessage = 'Đơn hàng chưa được phân công cho bạn nên không thể cập nhật hành trình.';
                $flashType = 'error';
            } elseif (!isset($stageOpts[$stageCode])) {
                $flashMessage = 'Chặng hành trình không hợp lệ.';
                $flashType = 'error';
            } elseif ($location === '') {
                $flashMessage = 'Vui lòng nhập vị trí kho hoặc bưu cục xử lý.';
                $flashType = 'error';
            } else {
                $stageLabel = $stageOpts[$stageCode];
                $nowStr = (new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh')))->format('Y-m-d H:i:s');

                $pdo->beginTransaction();
                try {
                    $pdo->prepare(
                        'INSERT INTO order_tracking_events (order_id, stage_code, stage_label, location, note, created_by, created_at)
                         VALUES (:oid, :scode, :slabel, :loc, :note, :by, :cat)'
                    )->execute([
                        ':oid'    => $orderId,
                        ':scode'  => $stageCode,
                        ':slabel' => $stageLabel,
                        ':loc'    => $location,
                        ':note'   => $trackingNote !== '' ? $trackingNote : null,
                        ':by'     => (int) $user['id'],
                        ':cat'    => $nowStr,
                    ]);

                    $pdo->prepare('UPDATE orders SET current_stage = :stage WHERE id = :id')
                        ->execute([':stage' => $stageCode, ':id' => $orderId]);

                    $logText = sprintf('Cập nhật hành trình: %s tại %s.', $stageLabel, $location);
                    if ($trackingNote !== '') {
                        $logText .= ' ' . $trackingNote;
                    }
                    $pdo->prepare(
                        'INSERT INTO order_logs (order_id, actor_id, action_type, assigned_to_id, note)
                         VALUES (:oid, :actor, "note", :assignee, :note)'
                    )->execute([
                        ':oid'      => $orderId,
                        ':actor'    => (int) $user['id'],
                        ':assignee' => $order['assigned_to'] ? (int) $order['assigned_to'] : null,
                        ':note'     => $logText,
                    ]);

                    $pdo->commit();
                    $flashMessage = 'Đã cập nhật chặng hành trình và đồng bộ sang trang tra cứu khách hàng.';
                    $flashType = 'success';
                } catch (Throwable $e) {
                    $pdo->rollBack();
                    $flashMessage = 'Lỗi cập nhật hành trình: ' . $e->getMessage();
                    $flashType = 'error';
                }
            }
        }

        // 4. Cập nhật trạng thái giao hàng (khóa đơn đã chốt, khóa nhân viên không phụ trách, chống spam log)
        elseif ($action === 'update_status') {
            $newStatus = (string) ($_POST['delivery_status'] ?? '');
            $deliveredRaw = trim((string) ($_POST['delivered_at'] ?? ''));
            $statusNote = trim((string) ($_POST['status_note'] ?? ''));

            if ($isFinalized) {
                http_response_code(403);
                $flashMessage = 'Đơn hàng đã chốt kết quả (Đã giao / Đã hủy), không thể thay đổi ngược trạng thái.';
                $flashType = 'error';
            } elseif ($user['role'] === 'staff' && !$isAssignedToMe) {
                http_response_code(403);
                $flashMessage = 'Đơn hàng chưa được phân công cho bạn nên không thể thay đổi trạng thái.';
                $flashType = 'error';
            } elseif (!in_array($newStatus, ['shipping', 'delivered', 'canceled'], true)) {
                $flashMessage = 'Trạng thái giao hàng không hợp lệ.';
                $flashType = 'error';
            } elseif ($newStatus === $order['delivery_status']) {
                $flashMessage = 'Vận đơn đang ở trạng thái này rồi, hãy chọn Đã giao hoặc Đã hủy để chốt kết quả.';
                $flashType = 'error';
            } else {
                $tz = new DateTimeZone('Asia/Ho_Chi_Minh');
                $deliveredFormatted = null;
                $isLate = null;
                $validStatus = true;

                if ($newStatus === 'delivered') {
                    if ($deliveredRaw === '') {
                        $validStatus = false;
                        $flashMessage = 'Vui lòng nhập ngày giờ giao hàng thực tế khi chọn Đã giao.';
                        $flashType = 'error';
                    } else {
                        $dtDelivered = parse_datetime_strict(str_replace('T', ' ', $deliveredRaw));
                        if ($dtDelivered === null) {
                            $dtDateOnly = parse_date_strict($deliveredRaw);
                            if ($dtDateOnly !== null) {
                                $dtDelivered = $dtDateOnly->setTime(12, 0, 0);
                            }
                        }
                        if ($dtDelivered === null) {
                            $validStatus = false;
                            $flashMessage = 'Ngày giờ giao thực tế không đúng định dạng.';
                            $flashType = 'error';
                        } else {
                            $deliveredFormatted = $dtDelivered->format('Y-m-d H:i:s');
                            $deliveredDateStr = $dtDelivered->format('Y-m-d');
                            $promisedDateStr = substr((string) $order['promised_date'], 0, 10);
                            $isLate = ($deliveredDateStr > $promisedDateStr) ? 1 : 0;
                        }
                    }
                }

                if ($validStatus) {
                    $newStage = $newStatus === 'delivered' ? 'delivered' : 'canceled';

                    $pdo->beginTransaction();
                    try {
                        $pdo->prepare(
                            'UPDATE orders
                             SET delivery_status = :status,
                                 current_stage = :stage,
                                 delivered_at = :delivered_at,
                                 is_late = :is_late
                             WHERE id = :id'
                        )->execute([
                            ':status'       => $newStatus,
                            ':stage'        => $newStage,
                            ':delivered_at' => $deliveredFormatted,
                            ':is_late'      => $isLate,
                            ':id'           => $orderId,
                        ]);

                        $labelText = delivery_status_label($newStatus);
                        if ($newStatus === 'delivered') {
                            $labelText .= $isLate === 1 ? ' (Giao trễ)' : ' (Đúng hạn)';
                        }
                        $logNote = 'Cập nhật trạng thái: ' . $labelText;
                        if ($deliveredFormatted !== null) {
                            $logNote .= ' lúc ' . $deliveredFormatted;
                        }
                        if ($statusNote !== '') {
                            $logNote .= '. ' . $statusNote;
                        }

                        $pdo->prepare(
                            'INSERT INTO order_logs (order_id, actor_id, action_type, assigned_to_id, note)
                             VALUES (:oid, :actor, "status_change", :assignee, :note)'
                        )->execute([
                            ':oid'      => $orderId,
                            ':actor'    => (int) $user['id'],
                            ':assignee' => $order['assigned_to'] ? (int) $order['assigned_to'] : null,
                            ':note'     => $logNote,
                        ]);

                        $evTime = $deliveredFormatted ?? (new DateTimeImmutable('now', $tz))->format('Y-m-d H:i:s');
                        $evLabel = $newStatus === 'delivered' ? 'Giao hàng thành công' : 'Đơn hàng đã hủy';
                        $evLoc = $newStatus === 'delivered'
                            ? ((string) ($order['receiver_address'] ?: 'Địa chỉ người nhận'))
                            : 'Trung tâm điều phối vận tải';

                        $pdo->prepare(
                            'INSERT INTO order_tracking_events (order_id, stage_code, stage_label, location, note, created_by, created_at)
                             VALUES (:oid, :scode, :slabel, :loc, :note, :by, :cat)'
                        )->execute([
                            ':oid'    => $orderId,
                            ':scode'  => $newStatus,
                            ':slabel' => $evLabel,
                            ':loc'    => $evLoc,
                            ':note'   => $statusNote !== '' ? $statusNote : null,
                            ':by'     => (int) $user['id'],
                            ':cat'    => $evTime,
                        ]);

                        $pdo->commit();
                        $flashMessage = 'Đã cập nhật trạng thái đơn hàng: ' . $labelText . '.';
                        $flashType = 'success';
                    } catch (Throwable $e) {
                        $pdo->rollBack();
                        $flashMessage = 'Lỗi cập nhật trạng thái: ' . $e->getMessage();
                        $flashType = 'error';
                    }
                }
            }
        }

        // 5. Chấm lại điểm nguy cơ ML
        elseif ($action === 'retry_score') {
            $res = score_single_order($orderId, (int) $user['id'], true);
            if ($res['ok']) {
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
                $flashMessage = 'Đã chấm lại điểm nguy cơ thành công (không tạo đơn trùng).';
                $flashType = 'success';
            } else {
                $flashMessage = 'Chấm lại điểm thất bại: ' . (string) $res['error'];
                $flashType = 'error';
            }
        }

        $order = fetch_order_by_id($pdo, $orderId) ?: $order;
    }
}

$mlStatus = ml_health();
$thresholds = get_ml_thresholds();
$overdueInfo = compute_overdue_info($order);

$isFinalized = in_array((string) $order['delivery_status'], ['delivered', 'canceled'], true);
$isAssignedToMe = ((int) ($order['assigned_to'] ?? 0) === (int) $user['id']);
$canOperateOrder = !$isFinalized && ($user['role'] === 'leader' || $isAssignedToMe);

$assignableUsers = $pdo->query(
    "SELECT id, full_name, role FROM users WHERE role IN ('leader', 'staff') AND is_active = 1 ORDER BY FIELD(role, 'staff', 'leader'), full_name ASC"
)->fetchAll();

$itemsStmt = $pdo->prepare('SELECT * FROM order_items WHERE order_id = :id ORDER BY item_seq ASC');
$itemsStmt->execute([':id' => $orderId]);
$items = $itemsStmt->fetchAll();

$eventsStmt = $pdo->prepare(
    'SELECT e.*, u.full_name AS actor_name
     FROM order_tracking_events e
     LEFT JOIN users u ON u.id = e.created_by
     WHERE e.order_id = :id
     ORDER BY e.created_at DESC, e.id DESC'
);
$eventsStmt->execute([':id' => $orderId]);
$trackingEvents = $eventsStmt->fetchAll();

$ticketsStmt = $pdo->prepare(
    'SELECT t.*, c.full_name AS customer_name
     FROM support_tickets t
     JOIN users c ON c.id = t.customer_id
     WHERE t.order_id = :id
     ORDER BY t.created_at DESC'
);
$ticketsStmt->execute([':id' => $orderId]);
$relatedTickets = $ticketsStmt->fetchAll();

$logsStmt = $pdo->prepare(
    'SELECT l.*, actor.full_name AS actor_name, assignee.full_name AS assigned_name
     FROM order_logs l
     JOIN users actor ON actor.id = l.actor_id
     LEFT JOIN users assignee ON assignee.id = l.assigned_to_id
     WHERE l.order_id = :id
     ORDER BY l.created_at DESC, l.id DESC'
);
$logsStmt->execute([':id' => $orderId]);
$logs = $logsStmt->fetchAll();

$deliveredInputVal = !empty($order['delivered_at'])
    ? str_replace(' ', 'T', substr((string) $order['delivered_at'], 0, 16))
    : (new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh')))->format('Y-m-d\TH:i');

render_header('Chi tiết vận đơn ' . $order['order_code'], 'orders', $mlStatus);
?>
<style>
  .od-head { display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 12px; margin-bottom: 18px; }
  .od-head h1 { margin: 0 0 4px; font-size: 21px; font-weight: 700; color: #111827; display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
  .od-head p { margin: 0; font-size: 13px; color: #6b7280; }
  .od-actions { display: flex; gap: 8px; flex-wrap: wrap; }
  .od-btn { display: inline-flex; align-items: center; gap: 6px; padding: 8px 13px; border-radius: 6px; font-size: 13px; font-weight: 600; cursor: pointer; text-decoration: none; border: 1px solid #d1d5db; background: #fff; color: #1f2937; transition: background 0.15s ease; }
  .od-btn:hover { background: #f9fafb; }
  .od-btn-primary { background: #1d4ed8; border-color: #1d4ed8; color: #fff; }
  .od-btn-primary:hover { background: #1e40af; }

  .od-layout { display: grid; grid-template-columns: minmax(0, 1.55fr) minmax(0, 1fr); gap: 18px; align-items: start; }
  @media (max-width: 1024px) { .od-layout { grid-template-columns: minmax(0, 1fr); } }
  .od-col { display: flex; flex-direction: column; gap: 16px; min-width: 0; }
  .od-panel { background: #fff; border: 1px solid #e5e7eb; border-radius: 8px; padding: 18px 20px; min-width: 0; }
  .od-panel h2 { margin: 0 0 12px; font-size: 15px; font-weight: 600; color: #111827; padding-bottom: 10px; border-bottom: 1px solid #f3f4f6; display: flex; justify-content: space-between; align-items: center; }

  .od-meta-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; font-size: 13px; }
  @media (max-width: 640px) { .od-meta-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
  .od-meta-grid label { display: block; font-size: 11.5px; color: #6b7280; margin-bottom: 2px; }
  .od-meta-grid strong { color: #111827; }

  .od-tag { display: inline-block; padding: 2px 8px; border-radius: 4px; font-size: 12px; font-weight: 600; }
  .od-tag-red { background: #fef2f2; color: #b91c1c; }
  .od-tag-amber { background: #fffbeb; color: #b45309; }
  .od-tag-green { background: #f0fdf4; color: #15803d; }
  .od-tag-blue { background: #eff6ff; color: #1d4ed8; }
  .od-tag-gray { background: #f3f4f6; color: #374151; }

  .od-tbl { width: 100%; min-width: 0 !important; border-collapse: collapse; font-size: 13px; }
  .od-tbl th { text-align: left; padding: 8px; background: #f9fafb; border-bottom: 1px solid #e5e7eb; color: #6b7280; font-size: 11.5px; text-transform: uppercase; }
  .od-tbl td { padding: 9px 8px; border-bottom: 1px solid #f3f4f6; vertical-align: top; }
  .od-tbl tr:last-child td { border-bottom: none; }

  .od-field { margin-bottom: 12px; }
  .od-field label { display: block; font-size: 12.5px; font-weight: 600; color: #374151; margin-bottom: 4px; }
  .od-input, .od-select { width: 100%; padding: 8px 10px; border: 1px solid #d1d5db; border-radius: 6px; font-size: 13px; font-family: inherit; box-sizing: border-box; background: #fff; color: #111827; }
  .od-notice { padding: 10px 14px; border-radius: 6px; margin-bottom: 16px; font-size: 13px; border: 1px solid; }
  .od-lock-box { display: flex; align-items: flex-start; gap: 10px; font-size: 13px; color: #4b5563; background: #f9fafb; border: 1px solid #e5e7eb; padding: 12px 14px; border-radius: 6px; line-height: 1.5; }
  .od-lock-box .material-symbols-outlined { font-size: 19px; color: #6b7280; margin-top: 1px; }

  .od-timeline { list-style: none; margin: 0 0 16px; padding: 0; border-left: 2px solid #e5e7eb; margin-left: 6px; }
  .od-timeline li { position: relative; padding: 0 0 12px 18px; font-size: 13px; }
  .od-timeline li:last-child { padding-bottom: 0; }
  .od-timeline li::before { content: ''; position: absolute; left: -6px; top: 4px; width: 10px; height: 10px; border-radius: 50%; background: #cbd5e1; }
  .od-timeline li:first-child::before { background: #1d4ed8; }
</style>

<div class="od-head">
  <div>
    <h1>
      <span>Vận đơn <?= e($order['order_code']) ?></span>
      <?php
        $dBadge = match ($order['delivery_status']) {
            'delivered' => ['Đã giao', 'od-tag-green'],
            'canceled'  => ['Đã hủy', 'od-tag-gray'],
            default     => ['Đang giao', 'od-tag-blue'],
        };
      ?>
      <span class="od-tag <?= $dBadge[1] ?>"><?= e($dBadge[0]) ?></span>
      <?php if ($order['delivery_status'] === 'delivered' && $order['is_late'] !== null): ?>
        <span class="od-tag <?= (int) $order['is_late'] === 1 ? 'od-tag-red' : 'od-tag-green' ?>">
          <?= (int) $order['is_late'] === 1 ? 'Thực tế: Giao trễ' : 'Thực tế: Đúng hạn' ?>
        </span>
      <?php elseif ($order['delivery_status'] === 'shipping'): ?>
        <span class="od-tag <?= $overdueInfo['is_overdue'] ? 'od-tag-red' : 'od-tag-gray' ?>"><?= e($overdueInfo['label']) ?></span>
      <?php endif; ?>
    </h1>
    <p><?= e(detail_service_label($order['service_type'] ?? null)) ?> · Tạo lúc <?= e($order['purchased_at']) ?> · Hạn giao <?= e($order['promised_date']) ?> (<?= (int) $order['promised_days'] ?> ngày)</p>
  </div>

  <div class="od-actions">
    <a href="<?= e($returnTo) ?>" class="od-btn">
      <span class="material-symbols-outlined">arrow_back</span>
      <span>Quay lại danh sách</span>
    </a>
    <a href="/print_bill.php?code=<?= urlencode((string) $order['order_code']) ?>" target="_blank" class="od-btn">
      <span class="material-symbols-outlined">print</span>
      <span>In phiếu gửi</span>
    </a>
    <a href="/portal.php?codes=<?= urlencode((string) $order['order_code']) ?>" target="_blank" class="od-btn">
      <span class="material-symbols-outlined">open_in_new</span>
      <span>Trang tra cứu</span>
    </a>
  </div>
</div>

<?php if ($flashMessage !== ''): ?>
  <div class="od-notice" style="<?= $flashType === 'success' ? 'background:#f0fdf4; border-color:#bbf7d0; color:#166534;' : 'background:#fef2f2; border-color:#fecaca; color:#991b1b;' ?>">
    <?= e($flashMessage) ?>
  </div>
<?php endif; ?>

<div class="od-layout">
  <div class="od-col">
    <section class="od-panel">
      <h2>
        <span>Thông tin vận đơn &amp; Đánh giá ML</span>
        <form method="post" style="margin:0;">
          <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="return_to" value="<?= e($returnTo) ?>">
          <input type="hidden" name="action" value="retry_score">
          <button type="submit" class="od-btn" style="padding:5px 10px; font-size:12px;">
            <span class="material-symbols-outlined" style="font-size:16px;">refresh</span>
            <span>Chấm lại ML</span>
          </button>
        </form>
      </h2>

      <div class="od-meta-grid" style="margin-bottom:14px; padding-bottom:14px; border-bottom:1px solid #f3f4f6;">
        <div>
          <label>Người gửi (Shop)</label>
          <strong><?= e($order['sender_name'] ?: 'Nhập lô doanh nghiệp') ?></strong>
          <?php if (!empty($order['sender_phone'])): ?>
            <div style="font-size:12px; color:#6b7280;"><?= e($order['sender_phone']) ?></div>
          <?php endif; ?>
          <?php if (!empty($order['sender_address'])): ?>
            <div style="font-size:12px; color:#4b5563; margin-top:2px;"><?= e($order['sender_address']) ?></div>
          <?php endif; ?>
        </div>
        <div>
          <label>Người nhận</label>
          <strong><?= e($order['receiver_name'] ?: '—') ?></strong>
          <?php if (!empty($order['receiver_phone'])): ?>
            <div style="font-size:12px; color:#6b7280;"><?= e($order['receiver_phone']) ?></div>
          <?php endif; ?>
        </div>
        <div>
          <label>Phụ trách hiện tại</label>
          <strong><?= e($order['assignee_name'] ?: 'Chưa phân công') ?></strong>
        </div>
        <div style="grid-column: span 3;">
          <label>Địa chỉ giao hàng</label>
          <strong><?= e($order['receiver_address'] ?: 'Chưa cập nhật địa chỉ chi tiết') ?></strong>
        </div>
      </div>

      <div class="od-meta-grid">
        <div>
          <label>Giá trị / Cước vận chuyển</label>
          <strong><?= number_format((float) $order['total_price'], 0, ',', '.') ?> / <?= number_format((float) $order['total_freight'], 0, ',', '.') ?></strong>
        </div>
        <div>
          <label>Điểm nguy cơ giao trễ (ML)</label>
          <?php if ($order['risk_score'] !== null && $order['scoring_status'] === 'scored'):
            $rClass = match ($order['risk_level']) {
                'high'   => 'od-tag-red',
                'medium' => 'od-tag-amber',
                default  => 'od-tag-green',
            };
            $rel = format_relative_risk((float) $order['risk_score'], $thresholds['baseline']);
          ?>
            <span class="od-tag <?= $rClass ?>"><?= e(risk_level_label($order['risk_level'])) ?> · <?= number_format((float) $order['risk_score'] * 100, 2) ?>%</span>
            <?php if ($rel !== ''): ?>
              <div style="font-size:12px; color:#6b7280; margin-top:2px;"><?= e($rel) ?> (TB Olist <?= number_format($thresholds['baseline'] * 100, 2) ?>%)</div>
            <?php endif; ?>
          <?php else: ?>
            <span class="od-tag od-tag-gray">Chưa chấm điểm</span>
          <?php endif; ?>
        </div>
        <div>
          <label>Yếu tố tác động chính</label>
          <span style="font-size:12.5px; color:#374151;"><?= e($order['risk_reasons'] ?: 'Chưa có thông tin') ?></span>
        </div>
      </div>
    </section>

    <section class="od-panel">
      <h2>
        <span>Hành trình vận chuyển (Hiển thị phía khách hàng)</span>
        <span style="font-size:12px; font-weight:500; color:#6b7280;"><?= count($trackingEvents) ?> chặng</span>
      </h2>

      <?php if (empty($trackingEvents)): ?>
        <p style="font-size:13px; color:#6b7280; margin:0 0 14px;">Chưa có chặng hành trình chi tiết nào được ghi nhận.</p>
      <?php else: ?>
        <ul class="od-timeline">
          <?php foreach ($trackingEvents as $ev): ?>
            <li>
              <div style="font-size:12px; color:#6b7280;"><?= e($ev['created_at']) ?><?= $ev['actor_name'] ? ' · ' . e($ev['actor_name']) : '' ?></div>
              <div style="font-weight:600; color:#111827;"><?= e($ev['stage_label']) ?></div>
              <div style="font-size:12.5px; color:#4b5563;"><?= e($ev['location']) ?><?= $ev['note'] ? ' — ' . e($ev['note']) : '' ?></div>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>

      <?php if ($canOperateOrder):
        $stageFlow = ['created' => 'picked_up', 'picked_up' => 'in_hub', 'in_hub' => 'in_transit', 'in_transit' => 'out_for_delivery', 'out_for_delivery' => 'out_for_delivery'];
        $suggestedStage = $stageFlow[(string) ($order['current_stage'] ?? 'created')] ?? 'in_hub';
        $groupedBranches = ['Miền Bắc' => [], 'Miền Trung' => [], 'Miền Nam' => []];
        foreach (get_company_branches() as $br) {
            $groupedBranches[$br['region_label']][] = $br['name'];
        }
        $localDeliveryHub = !empty($order['receiver_province'])
            ? ('Bưu cục phát khu vực ' . $order['receiver_province'])
            : 'Bưu cục phát gần người nhận';
      ?>
        <form method="post" style="padding-top:14px; border-top:1px solid #f3f4f6;">
          <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="return_to" value="<?= e($returnTo) ?>">
          <input type="hidden" name="action" value="add_tracking_event">

          <div style="font-size:13px; font-weight:600; color:#111827; margin-bottom:10px;">Cập nhật chặng hành trình mới</div>
          <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px; margin-bottom:10px;">
            <div>
              <label style="display:block; font-size:12px; font-weight:600; color:#374151; margin-bottom:4px;">Chặng xử lý kế tiếp</label>
              <select name="stage_code" class="od-select">
                <?php foreach (tracking_stage_options() as $sCode => $sLabel): ?>
                  <option value="<?= e($sCode) ?>" <?= $suggestedStage === $sCode ? 'selected' : '' ?>><?= e($sLabel) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div>
              <label style="display:block; font-size:12px; font-weight:600; color:#374151; margin-bottom:4px;">Kho / Bưu cục xử lý</label>
              <select name="location" class="od-select" required>
                <option value="">-- Chọn kho / bưu cục --</option>
                <optgroup label="Gợi ý theo địa chỉ nhận">
                  <option value="<?= e($localDeliveryHub) ?>"><?= e($localDeliveryHub) ?></option>
                </optgroup>
                <?php foreach ($groupedBranches as $regName => $brNames): ?>
                  <optgroup label="<?= e($regName) ?>">
                    <?php foreach ($brNames as $bn): ?>
                      <option value="<?= e($bn) ?>"><?= e($bn) ?></option>
                    <?php endforeach; ?>
                  </optgroup>
                <?php endforeach; ?>
              </select>
            </div>
          </div>

          <div style="display:flex; flex-wrap:wrap; gap:6px; margin-bottom:8px;">
            <button type="button" class="od-btn" style="padding:3px 9px; font-size:11.5px; font-weight:500;" onclick="setTrackNote('Đã bàn giao kiện hàng về bưu cục gửi')">Đã nhận về bưu cục</button>
            <button type="button" class="od-btn" style="padding:3px 9px; font-size:11.5px; font-weight:500;" onclick="setTrackNote('Đang đóng bao xuất kho trung chuyển liên tỉnh')">Xuất kho liên tỉnh</button>
            <button type="button" class="od-btn" style="padding:3px 9px; font-size:11.5px; font-weight:500;" onclick="setTrackNote('Bưu tá đang liên hệ người nhận để giao kiện')">Đang gọi giao khách</button>
            <button type="button" class="od-btn" style="padding:3px 9px; font-size:11.5px; font-weight:500;" onclick="setTrackNote('Khách hẹn phát lại vào ca giao tiếp theo')">Khách hẹn phát lại</button>
          </div>

          <div style="display:flex; gap:8px;">
            <input type="text" id="trackingNoteInput" name="tracking_note" class="od-input" placeholder="Chọn mẫu bên trên hoặc nhập ghi chú ngắn (tùy chọn)..." style="flex:1;">
            <button type="submit" class="od-btn od-btn-primary">
              <span class="material-symbols-outlined" style="font-size:16px;">add_location_alt</span>
              <span>Lưu chặng</span>
            </button>
          </div>
        </form>
        <script>
          function setTrackNote(txt) {
            var el = document.getElementById('trackingNoteInput');
            if (el) { el.value = txt; el.focus(); }
          }
        </script>
      <?php elseif ($isFinalized): ?>
        <div class="od-lock-box">
          <span class="material-symbols-outlined">lock</span>
          <span>Vận đơn đã hoàn tất hành trình, không thể ghi thêm chặng mới.</span>
        </div>
      <?php else: ?>
        <div class="od-lock-box">
          <span class="material-symbols-outlined">lock</span>
          <span>Đơn hàng chưa được phân công cho bạn — chỉ nhân viên phụ trách hoặc Quản trị viên mới được cập nhật hành trình.</span>
        </div>
      <?php endif; ?>
    </section>

    <section class="od-panel">
      <h2>Chi tiết mặt hàng / kiện hàng (<?= count($items) ?>)</h2>
      <table class="od-tbl">
        <thead>
          <tr>
            <th>STT</th>
            <th>Mã sản phẩm / Kiện</th>
            <th style="text-align:right;">Giá trị</th>
            <th style="text-align:right;">Phí vận chuyển</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($items as $it): ?>
            <tr>
              <td><?= (int) $it['item_seq'] ?></td>
              <td><strong><?= e($it['product_code']) ?></strong></td>
              <td style="text-align:right;"><?= number_format((float) $it['price'], 0, ',', '.') ?></td>
              <td style="text-align:right;"><?= number_format((float) $it['freight_value'], 0, ',', '.') ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </section>

    <?php if (!empty($relatedTickets)): ?>
      <section class="od-panel">
        <h2>
          <span>Yêu cầu hỗ trợ từ khách hàng (<?= count($relatedTickets) ?>)</span>
          <a href="/tickets.php" style="font-size:12.5px; color:#1d4ed8; font-weight:500;">Mở hộp thư hỗ trợ</a>
        </h2>
        <table class="od-tbl">
          <thead>
            <tr>
              <th>Tiêu đề</th>
              <th>Nội dung</th>
              <th>Trạng thái</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($relatedTickets as $t): ?>
              <tr>
                <td><strong><?= e($t['subject']) ?></strong><div style="font-size:11.5px; color:#6b7280;"><?= e($t['customer_name']) ?></div></td>
                <td><?= e($t['message']) ?></td>
                <td><span class="od-tag <?= $t['status'] === 'resolved' ? 'od-tag-green' : ($t['status'] === 'in_progress' ? 'od-tag-amber' : 'od-tag-red') ?>"><?= e($t['status']) ?></span></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </section>
    <?php endif; ?>

    <section class="od-panel">
      <h2>Lịch sử phân công &amp; xử lý nội bộ (<?= count($logs) ?>)</h2>
      <table class="od-tbl">
        <thead>
          <tr>
            <th>Thời điểm</th>
            <th>Loại</th>
            <th>Người thực hiện</th>
            <th>Nội dung &amp; Lịch hẹn</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($logs)): ?>
            <tr><td colspan="4" style="text-align:center; color:#6b7280; padding:16px;">Chưa có lịch sử xử lý nội bộ.</td></tr>
          <?php else: ?>
            <?php foreach ($logs as $l):
              $typeLabel = match ($l['action_type']) {
                  'assign'        => 'Phân công',
                  'status_change' => 'Trạng thái',
                  'retry_score'   => 'Chấm lại ML',
                  default         => 'Ghi chú',
              };
            ?>
              <tr>
                <td style="white-space:nowrap; font-size:12px; color:#6b7280;"><?= e($l['created_at']) ?></td>
                <td><span class="od-tag od-tag-gray"><?= e($typeLabel) ?></span></td>
                <td><?= e($l['actor_name']) ?></td>
                <td>
                  <div><?= e($l['note']) ?></div>
                  <?php if (!empty($l['assigned_name']) && $l['action_type'] === 'assign'): ?>
                    <div style="font-size:12px; color:#1d4ed8;">Phụ trách: <?= e($l['assigned_name']) ?></div>
                  <?php endif; ?>
                  <?php if (!empty($l['next_check_at'])): ?>
                    <div style="font-size:12px; color:#6b7280;">Hẹn kiểm tra tiếp: <?= e($l['next_check_at']) ?></div>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </section>
  </div>

  <div class="od-col">
    <section class="od-panel">
      <h2>Phân công người xử lý</h2>
      <?php if ($isFinalized): ?>
        <div class="od-lock-box">
          <span class="material-symbols-outlined">lock</span>
          <div>
            <div>Phụ trách: <strong><?= e($order['assignee_name'] ?: 'Chưa phân công') ?></strong></div>
            <div style="font-size:12px; color:#6b7280; margin-top:2px;">Đơn hàng đã chốt kết quả, không cần phân công thêm.</div>
          </div>
        </div>
      <?php elseif ($user['role'] === 'leader'): ?>
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="return_to" value="<?= e($returnTo) ?>">
          <input type="hidden" name="action" value="assign">

          <div class="od-field">
            <label for="assigned_to">Người phụ trách</label>
            <select id="assigned_to" name="assigned_to" class="od-select" required>
              <option value="">-- Chọn nhân sự --</option>
              <?php foreach ($assignableUsers as $au): ?>
                <option value="<?= (int) $au['id'] ?>" <?= (int) $order['assigned_to'] === (int) $au['id'] ? 'selected' : '' ?>>
                  <?= e($au['full_name']) ?> (<?= $au['role'] === 'leader' ? 'Quản trị' : 'Nhân viên' ?>)
                </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="od-field">
            <label for="assign_next_check">Lịch hẹn kiểm tra tiếp theo (tùy chọn)</label>
            <input id="assign_next_check" type="datetime-local" name="next_check_at" class="od-input">
          </div>
          <div class="od-field">
            <label for="assign_note">Ghi chú giao việc</label>
            <textarea id="assign_note" name="note" rows="2" class="od-input" placeholder="Ghi chú bàn giao hoặc ưu tiên xử lý..."></textarea>
          </div>
          <button type="submit" class="od-btn od-btn-primary" style="width:100%; justify-content:center;">Lưu phân công</button>
        </form>
      <?php else: ?>
        <div class="od-lock-box">
          <span class="material-symbols-outlined">admin_panel_settings</span>
          <div>
            <div>Phụ trách hiện tại: <strong><?= e($order['assignee_name'] ?: 'Chưa phân công') ?></strong></div>
            <div style="font-size:12px; color:#6b7280; margin-top:2px;">Chỉ Quản trị điều phối mới có quyền phân công hoặc thay đổi người phụ trách.</div>
          </div>
        </div>
      <?php endif; ?>
    </section>

    <section class="od-panel">
      <h2>Cập nhật trạng thái giao hàng</h2>
      <?php if ($isFinalized): ?>
        <div class="od-lock-box">
          <span class="material-symbols-outlined">verified</span>
          <div>
            <strong>Đã chốt trạng thái: <?= e(delivery_status_label((string) $order['delivery_status'])) ?></strong>
            <?php if (!empty($order['delivered_at'])): ?>
              <div style="font-size:12px; color:#6b7280; margin-top:2px;">Thời điểm giao: <?= e($order['delivered_at']) ?></div>
            <?php endif; ?>
            <div style="font-size:12px; color:#6b7280; margin-top:2px;">Hệ thống tự động khóa trạng thái để bảo toàn đối chiếu báo cáo.</div>
          </div>
        </div>
      <?php elseif ($user['role'] === 'staff' && !$isAssignedToMe): ?>
        <div class="od-lock-box">
          <span class="material-symbols-outlined">lock</span>
          <div>
            <strong>Không có quyền cập nhật đơn này</strong>
            <div style="font-size:12px; color:#6b7280; margin-top:2px;">Đơn hàng đang thuộc quyền xử lý của: <strong><?= e($order['assignee_name'] ?: 'Chưa phân công') ?></strong>.</div>
          </div>
        </div>
      <?php else: ?>
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="return_to" value="<?= e($returnTo) ?>">
          <input type="hidden" name="action" value="update_status">

          <div class="od-field">
            <label for="delivery_status">Chuyển sang trạng thái</label>
            <select id="delivery_status" name="delivery_status" class="od-select" onchange="toggleDeliveredInput()" required>
              <option value="" disabled selected>-- Chọn trạng thái chốt --</option>
              <option value="delivered">Đã giao hàng thành công</option>
              <option value="canceled">Đã hủy vận đơn</option>
            </select>
          </div>
          <div class="od-field" id="deliveredAtWrap" style="display:none;">
            <label for="delivered_at">Thời điểm giao thực tế (so theo NGÀY với hạn <?= e($order['promised_date']) ?>)</label>
            <input id="delivered_at" type="datetime-local" name="delivered_at" class="od-input" value="<?= e($deliveredInputVal) ?>">
          </div>
          <div class="od-field">
            <label for="status_note">Ghi chú kết quả</label>
            <textarea id="status_note" name="status_note" rows="2" class="od-input" placeholder="Ghi chú xác nhận ký nhận hoặc lý do hủy..."></textarea>
          </div>
          <button type="submit" class="od-btn od-btn-primary" style="width:100%; justify-content:center;">Xác nhận cập nhật</button>
        </form>
      <?php endif; ?>
    </section>

    <section class="od-panel">
      <h2>Thêm ghi chú theo dõi nội bộ</h2>
      <form method="post">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="return_to" value="<?= e($returnTo) ?>">
        <input type="hidden" name="action" value="add_note">

        <div class="od-field">
          <label for="note_content">Nội dung ghi chú</label>
          <textarea id="note_content" name="note" rows="3" class="od-input" required placeholder="Ghi lại kết quả liên hệ bưu cục hoặc khách hàng..."></textarea>
        </div>
        <div class="od-field">
          <label for="note_next_check">Hẹn kiểm tra tiếp theo (tùy chọn)</label>
          <input id="note_next_check" type="datetime-local" name="next_check_at" class="od-input">
        </div>
        <button type="submit" class="od-btn" style="width:100%; justify-content:center;">Lưu ghi chú</button>
      </form>
    </section>
  </div>
</div>

<script>
function toggleDeliveredInput() {
  var sel = document.getElementById('delivery_status');
  var wrap = document.getElementById('deliveredAtWrap');
  if (sel && wrap) {
    wrap.style.display = sel.value === 'delivered' ? 'block' : 'none';
  }
}
toggleDeliveredInput();
</script>
<?php render_footer(); ?>
