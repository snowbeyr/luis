<?php
session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/google_drive.php';
require_once __DIR__ . '/../config/image.php';
require_once __DIR__ . '/../config/email.php';
require_once __DIR__ . '/../includes/shared_inventory_functions.php';
require_once __DIR__ . '/../includes/inventory_helpers.php';
ensureCancellationSchema($pdo);

if (!isset($_SESSION['role']) || $_SESSION['role'] !== "admin") {
    header("Location: ../login.php");
    exit();
}

$admin_name = isset($_SESSION['username']) ? $_SESSION['username'] : "Admin";
$admin_id = $_SESSION['user_id'] ?? ($_SESSION['id'] ?? ($_SESSION['admin_id'] ?? null));

function sendCustomerRequestEmail(string $toEmail, string $toName, string $subject, string $htmlBody): array
{
    if (empty(trim($htmlBody))) {
        $htmlBody = "<p>Hello " . htmlspecialchars($toName) . ", you have a notification regarding your request.</p>";
    }

    return sendSystemEmail($toEmail, $toName, $subject, $htmlBody);
}

// --- 1. EMAILER ACTION LOGIC ---
if (isset($_POST['send_email_update'])) {
    $req_id = (int)$_POST['ticket_id'];
    
    $check_req = $pdo->prepare("SELECT cr.*, o.email, o.fullname, o.surname, o.total_amount, o.payment_method, o.payment_scheme, o.cart, o.order_date 
                                FROM customer_requests cr 
                                JOIN orders o ON CAST(cr.order_number AS INTEGER) = o.id 
                                WHERE cr.id = ? AND cr.status != 'Pending'");
    $check_req->execute([$req_id]);
    
    if ($check_req->rowCount() > 0) {
        $ticket_data = $check_req->fetch(PDO::FETCH_ASSOC);
        
        $customer_email = $ticket_data['email'];
        $customer_name = $ticket_data['fullname'] . ' ' . $ticket_data['surname'];
        $request_type = $ticket_data['request_type'];
        $order_number = $ticket_data['order_number'];
        $total_amount = $ticket_data['total_amount'];
        $current_status = $ticket_data['status'];
        $payment_method = strtoupper($ticket_data['payment_method']);
        
        $decline_reason_text = !empty($ticket_data['admin_notes']) ? nl2br(htmlspecialchars($ticket_data['admin_notes'])) : 'No specific reason provided.';

        $emailSubject = "Customer Service Request Update: Ticket #$req_id";
        $emailBody = "";

        if ($request_type == 'cancel') {
            if ($current_status == 'Approved') {
                $paymentMethodClean = strtoupper(trim($ticket_data['payment_method']));

                if ($paymentMethodClean === 'CASH ON DELIVERY (COD)' || $paymentMethodClean === 'COD') {
                    $paymentMessage = "<p>Since your payment method is <strong>Cash on Delivery (COD)</strong>, no payment has been collected for this order. Therefore, no refund is required.</p>";
                } else {
                    $paymentMessage = "<p>Since your payment method is <strong>$payment_method</strong>, the admin will process your refund. You will receive another notification once the refund and its receipt have been sent.</p>";
                }

                $emailBody = "
                    <h3>Dear " . htmlspecialchars($customer_name) . ",</h3>
                    <p>Your request to cancel <strong>Order #$order_number</strong> has been approved.</p>
                    <p>Your order is now cancelled and will no longer be processed for delivery.</p>
                    <p>
                        <strong>Order Total:</strong> ₱" . number_format((float)$total_amount, 2) . "<br>
                        <strong>Mode of Payment:</strong> " . htmlspecialchars($payment_method) . "<br>
                        <strong>Status:</strong> Approved
                    </p>
                    $paymentMessage
                    <p>Thank you for choosing <strong>R. Taipan Hardware</strong>.</p>
                    <br>
                    <p>Sincerely,<br><strong>R. Taipan Hardware Customer Service</strong></p>
                ";
            } elseif ($current_status == 'Completed') {
                $emailBody = "
                    <h3>Hi " . htmlspecialchars($customer_name) . ",</h3>
                    <p>Good day!</p>
                    <p>All processes for your cancellation and refund request regarding Order Number <strong>#$order_number</strong> have been completed.</p>
                    <p>Thank you for choosing R. Taipan Construction Supply and Services, OPC.</p>
                    <br>
                    <h4>Sincerely,<br>R. Taipan Hardware Customer Service</h4>
                ";
            } elseif ($current_status == 'Declined') {
                $emailBody = "
                    <h3>Hi " . htmlspecialchars($customer_name) . ",</h3>
                    <p>Good day!</p>
                    <p>We regret to inform you that your <strong>CANCELLATION request</strong> for Order Number <strong>#$order_number</strong> has been <strong>DECLINED</strong>.</p>
                    <p><strong>Reason:</strong><br>$decline_reason_text</p>
                    <br>
                    <h4>Sincerely,<br>R. Taipan Construction Supply and Services, OPC</h4>
                ";
            }
        } else {
            $raw_replace = !empty($ticket_data['item_to_replace']) ? (string)$ticket_data['item_to_replace'] : '';
            $cleaned_replace = preg_replace('/\s*[—\-]+\s*Exchange Credit:[^\r\n]*/iu', ' — Same-Item Replacement', $raw_replace);
            $item_to_replace_text = trim((string)$cleaned_replace) !== '' ? nl2br(htmlspecialchars(trim((string)$cleaned_replace))) : 'N/A';

            if ($current_status == 'Approved') {
                $emailBody = "
                    <h3>Dear " . htmlspecialchars($customer_name) . ",</h3>
                    <p>Your <strong>same-item exchange request</strong> for <strong>Order #$order_number</strong> has been <strong>APPROVED</strong>.</p>
                    <p><strong>Item(s) to be Replaced (Same-Item Replacement Only):</strong><br>$item_to_replace_text</p>
                    <p>Please note that this exchange provides a <strong>new replacement unit of the exact same item</strong> and <strong>does not include a cash or monetary refund</strong>.</p>
                    <p>You may now bring the approved item(s) along with your order receipt to <strong>R. Taipan Hardware</strong> to receive your same-item replacement.</p>
                    <br>
                    <p>Sincerely,<br><strong>R. Taipan Hardware Customer Service</strong></p>
                ";
            } elseif ($current_status == 'Completed') {
                $emailBody = "
                    <h3>Hi " . htmlspecialchars($customer_name) . ",</h3>
                    <p>Good day!</p>
                    <p>Your <strong>same-item exchange request</strong> for Order Number <strong>#$order_number</strong> has been marked as <strong>COMPLETED</strong>.</p>
                    <p><strong>Replaced Item(s):</strong><br>$item_to_replace_text</p>
                    <p>Your requested item(s) have been replaced with a new unit of the exact same item (no cash refund applies).</p>
                    <p>Thank you for choosing R. Taipan Construction Supply and Services, OPC.</p>
                    <br>
                    <h4>Sincerely,<br>R. Taipan Hardware Customer Service</h4>
                ";
            } elseif ($current_status == 'Declined') {
                $emailBody = "
                    <h3>Hi " . htmlspecialchars($customer_name) . ",</h3>
                    <p>Good day!</p>
                    <p>We regret to inform you that your <strong>same-item exchange request</strong> for Order Number <strong>#$order_number</strong> has been <strong>DECLINED</strong>.</p>
                    <p><strong>Reason:</strong><br>$decline_reason_text</p>
                    <br>
                    <h4>Sincerely,<br>R. Taipan Construction Supply and Services, OPC</h4>
                ";
            }
        }

        $sendResult = sendCustomerRequestEmail($customer_email, $customer_name, $emailSubject, $emailBody);

        if ($sendResult['success']) {
            $update_mail = $pdo->prepare("UPDATE customer_requests SET email_status = ? WHERE id = ?");
            $update_mail->execute([$current_status, $req_id]);
            $_SESSION['msg'] = "🎉 Email notification successfully sent to $customer_name!";
        } else {
            $_SESSION['msg'] = "❌ Failed to send email: " . $sendResult['error'];
        }
    }
    
    $tabTarget = ($request_type == 'cancel') ? '?tab=cancel' : '?tab=exchange';
    header("Location: ItemsRequest.php" . $tabTarget);
    exit();
}

// --- 2. UNIFIED TICKET STATUS UPDATE HANDLER (POST & GET -> processCustomerTicketAction in inventory_helpers.php) ---
if (isset($_POST['update_status'])) {
    $req_id = (int)($_POST['ticket_id'] ?? 0);
    $status = (string)($_POST['status'] ?? '');
    $decline_reason = isset($_POST['decline_reason']) ? trim((string)$_POST['decline_reason']) : '';
    $res = processCustomerTicketAction($pdo, $req_id, $status, $decline_reason, $admin_id ? (int)$admin_id : null, (string)$admin_name);
    if ($res['success']) {
        $_SESSION['msg'] = $res['message'];
    } else {
        $_SESSION['err'] = $res['message'];
    }
    $tabTarget = ($res['pane'] === '#exchange-pane') ? '?tab=exchange' : '?tab=cancel';
    header("Location: ItemsRequest.php" . $tabTarget);
    exit();
}

// --- QUICK GET STATUS UPDATE HANDLER ---
if (isset($_GET['id']) && isset($_GET['status'])) {
    $req_id = (int)$_GET['id'];
    $status = (string)$_GET['status'];
    if (in_array($status, ['Approved', 'Completed'], true)) {
        $res = processCustomerTicketAction($pdo, $req_id, $status, '', $admin_id ? (int)$admin_id : null, (string)$admin_name);
        if ($res['success']) {
            $_SESSION['msg'] = $res['message'];
        } else {
            $_SESSION['err'] = $res['message'];
        }
        $tabTarget = ($res['pane'] === '#exchange-pane') ? '?tab=exchange' : '?tab=cancel';
        header("Location: ItemsRequest.php" . $tabTarget);
        exit();
    }
    $_SESSION['err'] = "❌ Invalid quick status update request.";
    header("Location: ItemsRequest.php?tab=cancel");
    exit();
}

// --- 3. REFUND SUBMISSION LOGIC WITH GOOGLE DRIVE REFUND RECEIPT UPLOAD & TIMEOUT SAFETY ---
if (isset($_POST['submit_refund'])) {
    $req_id = (int)$_POST['ticket_id'];
    $ref_no = trim($_POST['refund_reference']);
    
    $proof_path = "";
    if (isset($_FILES['refund_receipt']) && $_FILES['refund_receipt']['error'] === UPLOAD_ERR_OK) {
        $file_tmp = $_FILES['refund_receipt']['tmp_name'];
        $file_name = $_FILES['refund_receipt']['name'];
        $file_ext = strtolower(pathinfo($file_name, PATHINFO_EXTENSION));
        
        $allowed_exts = ['jpg', 'jpeg', 'png', 'webp'];
        if (in_array($file_ext, $allowed_exts)) {
            $proof_filename = "refund_req_" . $req_id . "_" . time() . "." . $file_ext;

            $REFUND_RECEIPTS_FOLDER_ID = "1642n4cVALweG7FmYxn3Yq5ATYyO-tluX";

            try {
                if (function_exists('uploadProductImageToDrive')) {
                    $file_id = uploadProductImageToDrive($file_tmp, $proof_filename, $REFUND_RECEIPTS_FOLDER_ID);
                    if (!empty($file_id)) {
                        $proof_path = "https://drive.google.com/uc?export=view&id=" . $file_id;
                    }
                }
            } catch (Throwable $e) {
                error_log("ADMIN REFUND REQUEST GOOGLE DRIVE UPLOAD TIMEOUT/ERROR: " . $e->getMessage());
            }

            if (empty($proof_path)) {
                $target_dir = "../uploads/";
                if (!is_dir($target_dir)) {
                    mkdir($target_dir, 0777, true);
                }
                $local_path = $target_dir . $proof_filename;

                if (move_uploaded_file($file_tmp, $local_path)) {
                    $proof_path = "uploads/" . $proof_filename;
                }
            }
        }
    }

    if (!empty($proof_path)) {
        $up_ref = $pdo->prepare("UPDATE customer_requests SET status = 'Completed', refund_status = 'Refunded', refund_receipt = ?, refund_reference = ?, email_status = 'Completed' WHERE id = ?");
        $up_ref->execute([$proof_path, $ref_no, $req_id]);

        // Kunin din ang order_number para mai-update ang orders table status to 'cancelled' tuwing makukumpleto ang refund
        $get_info = $pdo->prepare("SELECT cr.*, o.email, o.fullname, o.surname, o.total_amount, o.payment_method, o.payment_scheme, o.paid_amount 
                                   FROM customer_requests cr 
                                   JOIN orders o ON CAST(cr.order_number AS INTEGER) = o.id 
                                   WHERE cr.id = ?");
        $get_info->execute([$req_id]);
        
        if ($get_info->rowCount() > 0) {
            $t_data = $get_info->fetch(PDO::FETCH_ASSOC);
            $order_number = $t_data['order_number'];
            
            // Ensure orders row preserves cancelled status and marks refund_status = 'Refunded' once refund proof is uploaded
            $up_ord_cancel = $pdo->prepare("
                UPDATE orders
                SET status = 'cancelled',
                    sent_to_cashier = 0,
                    cancelled_by = COALESCE(cancelled_by, ?),
                    cancelled_at = COALESCE(cancelled_at, NOW()),
                    refund_status = 'Refunded',
                    refund_receipt = ?,
                    refund_reference = ?
                WHERE id = ?
            ");
            $up_ord_cancel->execute([$admin_id, $proof_path, $ref_no, $order_number]);

            $customer_email = $t_data['email'];
            $customer_name = $t_data['fullname'] . ' ' . $t_data['surname'];
            $total_amount = (float)$t_data['total_amount'];
            $payment_method = strtoupper($t_data['payment_method']);
            $payment_scheme = strtolower($t_data['payment_scheme']);
            $paid_amount = isset($t_data['paid_amount']) ? (float)$t_data['paid_amount'] : 0;
            
            // Tumpak na pagkalkula ng refund amount para sa 50% downpayment vs Full Payment
            $ref_amount = $total_amount;
            if ($total_amount >= 5000 && (strpos($payment_scheme, '50') !== false || strpos($payment_scheme, 'down') !== false)) {
                $ref_amount = $paid_amount > 0 ? $paid_amount : ($total_amount * 0.5);
            } else {
                $ref_amount = $paid_amount > 0 ? $paid_amount : $total_amount;
            }

            $raw_refund_proof = trim($proof_path);
            $refundImgSrc = $raw_refund_proof;
            $driveFileId = '';
            if (strpos($raw_refund_proof, 'drive.google.com') !== false || strpos($raw_refund_proof, 'id=') !== false) {
                if (preg_match('/[?&]id=([a-zA-Z0-9_-]+)/', $raw_refund_proof, $match)) {
                    $driveFileId = $match[1];
                }
            } elseif (preg_match('/^[A-Za-z0-9_-]{20,}$/', $raw_refund_proof) && strpos($raw_refund_proof, '/') === false) {
                $driveFileId = $raw_refund_proof;
            }

            if (!empty($driveFileId)) {
                $refundImgSrc = "https://drive.google.com/uc?export=view&id=" . $driveFileId;
            } elseif (!preg_match('/^https?:\/\//', $raw_refund_proof)) {
                $protocol = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http';
                $host = $_SERVER['HTTP_HOST'];
                $refundImgSrc = $protocol . "://" . $host . "/" . ltrim($raw_refund_proof, '/');
            }

            $proofImgTag = "<br><p><strong>Refund Proof (Receipt):</strong><br><a href='" . htmlspecialchars($refundImgSrc) . "' target='_blank'><img src='" . htmlspecialchars($refundImgSrc) . "' style='max-width:300px; border:1px solid #ddd; border-radius:6px;' alt='Refund Receipt'></a></p>";

            $emailSubject = "Refund Update: Order #$order_number has been refunded";
            $emailBody = "
                <h3>Hi " . htmlspecialchars($customer_name) . ",</h3>
                <p>Good day!</p>
                <p>We would like to inform you that your refund for Order Number <strong>#$order_number</strong> has been sent via <strong>$payment_method</strong></p>
                <p>
                    <strong>Refund Amount:</strong> ₱" . number_format((float)$ref_amount, 2) . "<br>
                    <strong>Reference Number:</strong> " . htmlspecialchars($ref_no) . "<br>
                </p>
                $proofImgTag
                <p>Please check your e-wallet account. Thank you for your trust.</p>
                <br>
                <h4>Sincerely,<br>R. Taipan Construction Supply and Services, OPC</h4>
            ";

            $sendResult = sendCustomerRequestEmail($customer_email, $customer_name, $emailSubject, $emailBody);

            if ($sendResult['success']) {
                $_SESSION['msg'] = "🎉 Refund receipt uploaded to Google Drive, email successfully sent, and ticket marked as Completed!";
            } else {
                $_SESSION['msg'] = "⚠️ Refund receipt saved to Google Drive and completed, but failed to send email: " . $sendResult['error'];
            }
        }
    } else {
        $_SESSION['msg'] = "❌ Please upload a valid image for the refund receipt.";
    }

    header("Location: ItemsRequest.php?tab=cancel");
    exit();
}

$cancel_result   = $pdo->query("
    SELECT cr.*,
           o.order_date, o.fullname, o.surname, o.contact_number, o.full_address, o.landmark, o.cart,
           o.payment_method, o.payment_scheme, o.total_amount, o.ref_no, o.paid_amount, o.refund_reference,
           o.status AS order_status, o.cancelled_at, o.cancellation_mode AS order_cancel_mode,
           o.refund_status AS order_refund_status, o.inventory_restored,
           u_proc.username AS processed_admin
    FROM customer_requests cr
    LEFT JOIN orders o ON CAST(cr.order_number AS INTEGER) = o.id
    LEFT JOIN users u_proc ON cr.processed_by = u_proc.id
    WHERE LOWER(TRIM(cr.request_type)) = 'cancel'
    ORDER BY cr.id DESC
");
$cancel_rows = $cancel_result->fetchAll(PDO::FETCH_ASSOC);
$pendingCancelCount = 0;
foreach ($cancel_rows as $crRow) {
    if (strcasecmp(trim((string)($crRow['status'] ?? 'Pending')), 'Pending') === 0) {
        $pendingCancelCount++;
    }
}
$exchange_result = $pdo->query("SELECT cr.*, o.order_date, o.fullname, o.surname, o.contact_number, o.full_address, o.landmark, o.cart, o.payment_method, o.payment_scheme, o.total_amount, o.ref_no, o.paid_amount, o.refund_reference, o.status as order_status FROM customer_requests cr LEFT JOIN orders o ON CAST(cr.order_number AS INTEGER) = o.id WHERE cr.request_type IN ('exchange', 'return', 'others') ORDER BY cr.id DESC");
$exchange_rows = $exchange_result->fetchAll(PDO::FETCH_ASSOC);
$openExchangeCount = 0;
foreach ($exchange_rows as $exRow) {
    $exStatus = strtolower(trim((string)($exRow['status'] ?? 'Pending')));
    if (!in_array($exStatus, ['completed', 'declined'], true)) {
        $openExchangeCount++;
    }
}
$activeTab = (($_GET['tab'] ?? '') === 'exchange') ? 'exchange' : 'cancel';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin | Items Request Management</title>
    <link rel="icon" type="image/png" href="../assets/favicon.png?v=20261129">
    <link rel="shortcut icon" type="image/png" href="../assets/favicon.png?v=20261129">
    <link rel="apple-touch-icon" href="../assets/favicon.png?v=20261129">
    <script src="../assets/js/receipt_datetime.js?v=20261129"></script>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">
    
    <!-- Tesseract.js OCR Engine -->
    <script src="https://cdn.jsdelivr.net/npm/tesseract.js@5/dist/tesseract.min.js"></script>

    <style>
        body {
            background: #f4f6f9;
            margin: 0;
            overflow-x: hidden;
        }

        .sidebar {
            position: fixed;
            top: 0;
            left: 0;
            width: 260px;
            height: 100vh;
            background: #001f4d;
            padding: 20px;
            overflow-y: auto;
            z-index: 1040;
            display: flex;
            flex-direction: column;
            transition: transform 0.3s ease;
        }

        .sidebar h2 {
            color: white;
            text-align: center;
            font-weight: bold;
            margin-bottom: 40px;
            line-height: 1.3;
            font-size: 1.5rem;
        }

        .sidebar a {
            color: white;
            text-decoration: none;
            padding: 12px 14px;
            border-radius: 8px;
            margin-bottom: 8px;
            transition: 0.3s;
            font-size: 15px;
            display: block;
            font-weight: 500;
        }

        .sidebar a i {
            margin-right: 8px;
        }

        .sidebar a:hover {
            background: #0d6efd;
            padding-left: 20px;
        }

        .sidebar .active {
            background: #0d6efd;
        }

        .logout-section {
            margin-top: auto;
            padding-top: 15px;
            border-top: 1px solid rgba(255, 255, 255, 0.2);
        }

        .main {
            margin-left: 260px;
            padding: 25px;
            min-height: 100vh;
            transition: margin 0.3s ease;
        }

        .card-custom {
            border: none;
            border-radius: 14px;
            box-shadow: 0 4px 10px rgba(0,0,0,0.08);
        }

        .nav-pills .nav-link {
            color: #495057;
            font-weight: 500;
            border-radius: 8px;
            margin-right: 5px;
            font-size: 0.9rem;
        }

        .nav-pills .nav-link.active {
            background-color: #0d6efd;
            color: white;
        }

        .img-thumb-preview {
            width: 45px;
            height: 45px;
            object-fit: cover;
            border-radius: 6px;
            border: 2px solid #dee2e6;
            cursor: pointer;
            transition: 0.2s;
        }

        .img-thumb-preview:hover {
            transform: scale(1.05);
            border-color: #0d6efd;
        }

        .details-box {
            width: 100%;
            min-width: 160px;
            max-width: 280px;
            white-space: pre-wrap;
            word-wrap: break-word;
            overflow-wrap: anywhere;
            font-size: 0.78rem !important;
        }

        .table-responsive {
            overflow-x: auto;
            position: relative;
        }

        .table th, .table td {
            vertical-align: middle;
            padding: 0.6rem 0.5rem;
            font-size: 0.85rem;
        }

        .sticky-action {
            position: sticky;
            right: 92px;
            min-width: 125px;
            background: #fff;
            z-index: 2;
            box-shadow: -2px 0 5px rgba(0,0,0,0.03);
        }

        .sticky-emailer {
            position: sticky;
            right: 0;
            width: 92px;
            min-width: 92px;
            background: #fff;
            z-index: 2;
            box-shadow: -2px 0 5px rgba(0,0,0,0.03);
        }

        table.table-hover tbody tr:hover td.sticky-action,
        table.table-hover tbody tr:hover td.sticky-emailer {
            background-color: #f8f9fa;
        }

        .thermal-preview {
            width: 100%;
            max-width: 80mm;
            margin: auto;
            padding: 10px;
            background: #fff;
            font-family: 'Courier New', Courier, monospace;
            border: 1px solid #eee;
            color: #000;
            overflow-wrap: anywhere;
        }

        .line {
            border-top: 1px dashed #000;
            margin: 10px 0;
        }

        .sidebar::-webkit-scrollbar {
            width: 5px;
        }

        .sidebar::-webkit-scrollbar-thumb {
            background: #0d6efd;
            border-radius: 10px;
        }

        .sidebar-backdrop {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(15, 23, 42, 0.45);
            z-index: 1035;
        }

        .sidebar-backdrop.show {
            display: block;
        }

        @media (max-width: 991.98px) {
            .sidebar {
                transform: translateX(-100%);
                width: 260px;
            }
            .sidebar.show {
                transform: translateX(0);
            }
            .main {
                margin-left: 0;
                padding: 14px;
            }
            .sticky-action,
            .sticky-emailer {
                position: static;
                right: auto;
                min-width: auto;
                width: auto;
                box-shadow: none;
            }
            .nav-pills .nav-link {
                margin-right: 0;
            }
        }

        @media (max-width: 767.98px) {
            .main {
                padding: 10px;
            }
            .card-custom {
                border-radius: 12px;
            }
            .request-table-wrap {
                overflow-x: visible;
            }
            .request-table,
            .request-table tbody,
            .request-table tr,
            .request-table td {
                display: block;
                width: 100%;
            }
            .request-table {
                border-top: 0 !important;
                white-space: normal !important;
            }
            .request-table thead {
                display: none;
            }
            .request-table tbody tr.request-card-row {
                background: #ffffff;
                border: 1px solid #e2e8f0;
                border-radius: 12px;
                padding: 10px 14px;
                margin-bottom: 14px;
                box-shadow: 0 2px 6px rgba(15, 23, 42, 0.05);
            }
            .request-table tbody tr.empty-row td {
                padding: 24px 12px;
                border: 1px dashed #cbd5e1;
                border-radius: 10px;
            }
            .request-table tbody td[data-label] {
                display: flex;
                justify-content: space-between;
                align-items: flex-start;
                gap: 12px;
                text-align: right;
                padding: 8px 0;
                border-bottom: 1px dashed #e2e8f0;
                white-space: normal;
            }
            .request-table tbody td[data-label]:last-child {
                border-bottom: 0;
                padding-bottom: 2px;
            }
            .request-table tbody td[data-label]::before {
                content: attr(data-label);
                font-weight: 700;
                font-size: 0.72rem;
                text-transform: uppercase;
                letter-spacing: 0.03em;
                color: #64748b;
                text-align: left;
                flex: 0 0 auto;
                padding-top: 2px;
            }
            .request-table tbody td.mobile-stack-cell {
                flex-direction: column;
                align-items: stretch;
                text-align: left;
                gap: 6px;
            }
            .request-table tbody td.mobile-stack-cell .details-box {
                max-width: 100%;
                min-width: 0;
            }
            .request-table tbody td.mobile-stack-cell .d-flex.flex-column.gap-1 {
                width: 100%;
            }
            .request-table tbody td.mobile-stack-cell form,
            .request-table tbody td.mobile-stack-cell form button {
                width: 100%;
            }
        }
    </style>
</head>
<body>

<nav class="navbar navbar-dark bg-dark d-lg-none px-3 sticky-top shadow-sm">
    <span class="navbar-brand fw-bold fs-6">
        <i class="bi bi-headset"></i> Admin Service Request
    </span>
    <button class="btn btn-outline-light btn-sm" type="button" id="sidebarToggle" aria-label="Toggle navigation menu">
        <i class="bi bi-list fs-4"></i>
    </button>
</nav>
<div class="sidebar-backdrop" id="sidebarBackdrop"></div>

<div class="sidebar" id="appSidebar">
    <h2>Admin<br>Dashboard</h2>
    <a href="dashboard.php"><i class="bi bi-grid"></i> Dashboard</a>
    <a href="products.php"><i class="bi bi-box-seam"></i> Inventory</a>
    <a href="orders.php"><i class="bi bi-receipt"></i> Orders</a>
    <a href="ItemsRequest.php" class="active"><i class="bi bi-arrow-return-left"></i> Customer Service Request</a>
    <a href="damageItems.php"><i class="bi bi-exclamation-triangle"></i> Damaged Items</a>
    <a href="profile.php"><i class="bi bi-person-badge"></i> My Profile</a>
    <div class="logout-section">
        <a href="../logout.php" class="text-danger" onclick="return appConfirmLink(event, this, 'Are you sure you want to log out?', { title: 'Log Out', confirmText: 'Yes, Log Out', variant: 'danger' })">
            <i class="bi bi-box-arrow-right"></i> Logout
        </a>
    </div>
</div>

<div class="main">
    <div class="card card-custom p-3 p-md-4 bg-white mt-2 mt-md-3">
        <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center border-bottom pb-3 mb-4 gap-2">
            <div>
                <h3 class="fw-bold text-dark mb-0 fs-4 fs-md-3"><i class="bi bi-headset text-primary"></i> Customer Ticket Request Center</h3>
                <p class="text-muted small mb-0">View and process customer cancellations, returns, and exchanges.</p>
            </div>
        </div>

        <?php if(isset($_SESSION['msg'])): ?>
            <div class="alert alert-success alert-dismissible fade show card-custom mb-4">
                <?php echo $_SESSION['msg']; unset($_SESSION['msg']); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <?php if(isset($_SESSION['err'])): ?>
            <div class="alert alert-danger alert-dismissible fade show card-custom mb-4">
                <i class="bi bi-exclamation-triangle-fill me-2"></i><?php echo $_SESSION['err']; unset($_SESSION['err']); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <ul class="nav nav-pills mb-4 bg-light p-2 rounded-3 flex-column flex-sm-row" id="requestCenterTabs" role="tablist">
            <li class="nav-item mb-2 mb-sm-0">
                <button class="nav-link <?php echo ($activeTab === 'cancel') ? 'active' : ''; ?> w-100 text-center text-sm-start" id="cancel-tab" data-bs-toggle="pill" data-bs-target="#cancel-pane" type="button" role="tab">
                    <i class="bi bi-x-circle"></i> Cancellations
                    <?php if ($pendingCancelCount > 0): ?>
                        <span class="badge bg-danger ms-1"><?php echo $pendingCancelCount; ?> Pending</span>
                    <?php endif; ?>
                </button>
            </li>
            <li class="nav-item">
                <button class="nav-link <?php echo ($activeTab === 'exchange') ? 'active' : ''; ?> w-100 text-center text-sm-start" id="exchange-tab" data-bs-toggle="pill" data-bs-target="#exchange-pane" type="button" role="tab">
                    <i class="bi bi-arrow-left-right"></i> Exchanges & Inquiries
                    <?php if ($openExchangeCount > 0): ?>
                        <span class="badge bg-danger border border-light-subtle ms-1"><?php echo $openExchangeCount; ?> Pending</span>
                    <?php endif; ?>
                </button>
            </li>
        </ul>

        <div class="tab-content" id="requestCenterTabsContent">
            
            <!-- CANCELLATIONS TAB -->
            <div class="tab-pane fade <?php echo ($activeTab === 'cancel') ? 'show active' : ''; ?>" id="cancel-pane" role="tabpanel">
                <div class="table-responsive request-table-wrap">
                    <table class="table table-hover align-middle border-top text-nowrap request-table">
                        <thead class="table-light">
                            <tr>
                                <th>Order #</th>
                                <th>Account</th>
                                <th>Payment Type</th>
                                <th>Reason</th>
                                <th>Comments</th>
                                <th>Status</th>
                                <th class="text-center sticky-action bg-light">Action</th>
                                <th class="text-center sticky-emailer bg-light">Emailer</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php 
                            if(count($cancel_rows) == 0): 
                            ?>
                                <tr class="empty-row"><td colspan="8" class="text-center text-muted py-3">No cancellation requests found.</td></tr>
                            <?php endif; ?>
                            <?php foreach($cancel_rows as $row): 
                                $pay_method = strtoupper(trim($row['payment_method'] ?? ''));
                            ?>
                                <tr class="request-card-row">
                                    <td data-label="Order #" class="fw-bold text-primary">
                                        #<?php echo htmlspecialchars($row['order_number']); ?>
                                    </td>
                                    <td data-label="Account"><?php echo htmlspecialchars($row['account']); ?></td>
                                    <td data-label="Payment Type">
                                        <div>
                                            <span class="badge bg-dark"><?php echo $pay_method; ?></span>
                                            <?php if(!empty($row['payment_scheme'])): ?>
                                                <br><small class="text-muted"><?php echo htmlspecialchars($row['payment_scheme']); ?></small>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td data-label="Reason"><span class="badge bg-secondary text-wrap text-start"><?php echo htmlspecialchars($row['reason']); ?></span></td>
                                    <td data-label="Comments" class="small text-muted details-box mobile-stack-cell" style="white-space: normal;">
                                        <?php 
                                        $details_text = $row['details'] ?: 'None';
                                        if (strpos($details_text, 'User Notes:') !== false) {
                                            $parts = explode('User Notes:', $details_text);
                                            $details_text = trim(end($parts));
                                        }
                                        echo htmlspecialchars($details_text); 
                                        ?>
                                    </td>
                                    <td data-label="Status" class="mobile-stack-cell">
                                        <div class="d-flex flex-column gap-1 align-items-start">
                                            <div class="d-flex flex-wrap gap-1 align-items-center">
                                                <span class="badge <?php 
                                                    if ($row['status'] == 'Pending') echo 'bg-warning text-dark';
                                                    elseif ($row['status'] == 'Approved') echo 'bg-success';
                                                    elseif ($row['status'] == 'Completed') echo 'bg-primary';
                                                    elseif ($row['status'] == 'Declined') echo 'bg-danger';
                                                    else echo 'bg-dark';
                                                ?>"><?php echo htmlspecialchars($row['status']); ?></span>
                                                <?php
                                                $cMode = strtolower(trim((string)($row['cancellation_mode'] ?? ($row['order_cancel_mode'] ?? ''))));
                                                if ($cMode === 'automatic'):
                                                ?>
                                                    <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle">Auto-Cancelled</span>
                                                <?php elseif ($cMode === 'manual' && $row['status'] !== 'Pending'): ?>
                                                    <span class="badge bg-light text-dark border">Admin Review</span>
                                                <?php endif; ?>
                                            </div>
                                            <?php if (!empty($row['order_status'])): ?>
                                                <small class="text-muted">Order: <strong><?php echo strtoupper(htmlspecialchars((string)$row['order_status'])); ?></strong></small>
                                            <?php endif; ?>
                                            <?php
                                            $decisionTimeInfo = formatTimelineStepDateTime($row['processed_at'] ?? ($row['cancelled_at'] ?? null));
                                            $procBy = ($cMode === 'automatic') ? 'System (Auto)' : (!empty($row['processed_admin']) ? $row['processed_admin'] : '');
                                            if ($decisionTimeInfo || $procBy !== ''):
                                            ?>
                                                <small class="text-muted" style="white-space: normal;">
                                                    <?php if ($procBy !== '') echo 'By ' . htmlspecialchars($procBy); ?>
                                                    <?php if ($decisionTimeInfo) echo ($procBy !== '' ? ' • ' : '') . htmlspecialchars($decisionTimeInfo['full']); ?>
                                                </small>
                                            <?php endif; ?>
                                            <?php
                                            $refState = trim((string)($row['order_refund_status'] ?? ($row['refund_status'] ?? '')));
                                            if ($refState === 'Pending Refund'):
                                            ?>
                                                <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle">Pending Refund</span>
                                            <?php elseif ($refState === 'Refunded'): ?>
                                                <span class="badge bg-success-subtle text-success border border-success-subtle">Refunded</span>
                                            <?php endif; ?>
                                            
                                            <?php if($row['status'] == 'Declined' && !empty($row['admin_notes'])): ?>
                                                <small class="text-danger" style="white-space: normal;"><strong>Decline Reason:</strong> <?php echo htmlspecialchars($row['admin_notes']); ?></small>
                                            <?php endif; ?>

                                            <?php if($row['status'] == 'Completed' && !empty($row['refund_receipt'])): ?>
                                                <?php $refImgSrc = getProductImageSrc($row['refund_receipt']); ?>
                                                <a href="<?php echo htmlspecialchars($refImgSrc); ?>" target="_blank" class="small text-success fw-bold mt-1">
                                                    <i class="bi bi-image"></i> View Refund Proof
                                                </a>
                                            <?php endif; ?>

                                            <a href="javascript:void(0)" class="small text-primary text-decoration-none mt-1" onclick='viewReceipt(<?php echo htmlspecialchars(json_encode([
                                                'id' => $row['order_number'],
                                                'order_date' => $row['order_date'],
                                                'fullname' => $row['fullname'],
                                                'surname' => $row['surname'],
                                                'contact_number' => $row['contact_number'],
                                                'full_address' => $row['full_address'],
                                                'landmark' => $row['landmark'],
                                                'cart' => $row['cart'],
                                                'payment_method' => $row['payment_method'],
                                                'payment_scheme' => $row['payment_scheme'],
                                                'total_amount' => $row['total_amount'],
                                                'paid_amount' => $row['paid_amount'] ?? 0,
                                                'ref_no' => $row['ref_no'] ?? '',
                                                'refund_reference' => $row['refund_reference'] ?? '',
                                                'status' => $row['order_status']
                                            ]), ENT_QUOTES, 'UTF-8'); ?>)'>
                                                <i class="bi bi-receipt"></i> View Receipt
                                            </a>
                                        </div>
                                    </td>
                                    <td data-label="Action" class="text-center sticky-action mobile-stack-cell">
                                        <?php 
                                        $ord_status = strtolower($row['order_status'] ?? '');
                                        $req_status = $row['status'];
                                        $is_ewallet = ($pay_method === 'GCASH' || $pay_method === 'MAYA');
                                        
                                        if ($req_status === 'Completed' || $req_status === 'Declined' || ($ord_status === 'completed' && !$is_ewallet)): 
                                        ?>
                                            <span class="text-muted small"><i class="bi bi-check-circle"></i> Handled</span>
                                        <?php elseif($req_status == 'Pending'): ?>
                                            <div class="d-flex flex-column gap-1">
                                                <a href="ItemsRequest.php?id=<?php echo $row['id']; ?>&status=Approved" class="btn btn-sm btn-success px-2 py-1" onclick="return appConfirmLink(event, this, 'Are you sure you want to approve this cancellation request?', { title: 'Approve Request', confirmText: 'Yes, Approve', variant: 'success' })">Approve</a>
                                                <button type="button" class="btn btn-sm btn-danger px-2 py-1" data-bs-toggle="modal" data-bs-target="#declineModal<?php echo $row['id']; ?>">Decline</button>
                                            </div>
                                        <?php elseif($req_status == 'Approved'): ?>
                                            <?php if($is_ewallet): ?>
                                                <button class="btn btn-sm btn-warning px-2 py-1 w-100" data-bs-toggle="modal" data-bs-target="#refundModal<?php echo $row['id']; ?>">
                                                    <i class="bi bi-cash-coin"></i> Refund Payment
                                                </button>
                                            <?php else: ?>
                                                <a href="ItemsRequest.php?id=<?php echo $row['id']; ?>&status=Completed" class="btn btn-sm btn-primary px-2 py-1 w-100" onclick="return appConfirmLink(event, this, 'Mark this request as Completed?', { title: 'Complete Request', confirmText: 'Yes, Complete', variant: 'success' })">Mark Completed</a>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="text-muted small"><i class="bi bi-check-circle"></i> Handled</span>
                                        <?php endif; ?>
                                    </td>
                                    <td data-label="Emailer" class="text-center sticky-emailer mobile-stack-cell">
                                        <form method="POST">
                                            <input type="hidden" name="ticket_id" value="<?php echo $row['id']; ?>">
                                            <?php 
                                            $isCompleted = ($row['status'] === 'Completed');
                                            $alreadySent = (isset($row['email_status']) && $row['email_status'] === $row['status']) || $isCompleted;
                                            $canSend = ($row['status'] !== 'Pending' && !$alreadySent);
                                            ?>
                                            <?php if($alreadySent): ?>
                                                <button type="button" class="btn btn-sm btn-success" disabled>
                                                    <i class="bi bi-check2-all"></i> Sent
                                                </button>
                                            <?php else: ?>
                                                <button type="submit" name="send_email_update" class="btn btn-sm btn-outline-dark" <?php echo $canSend ? '' : 'disabled'; ?>>
                                                    <i class="bi bi-envelope-at"></i> Send
                                                </button>
                                            <?php endif; ?>
                                        </form>
                                    </td>
                                </tr>

                                <!-- DECLINE REASON MODAL -->
                                <?php if($row['status'] == 'Pending'): ?>
                                <div class="modal fade" id="declineModal<?php echo $row['id']; ?>" tabindex="-1">
                                    <div class="modal-dialog">
                                        <div class="modal-content">
                                            <form action="ItemsRequest.php" method="POST">
                                                <div class="modal-header bg-danger text-white">
                                                    <h5 class="modal-title">Decline Ticket #<?php echo $row['id']; ?></h5>
                                                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                                </div>
                                                <div class="modal-body text-start">
                                                    <input type="hidden" name="ticket_id" value="<?php echo $row['id']; ?>">
                                                    <input type="hidden" name="status" value="Declined">
                                                    <input type="hidden" name="update_status" value="1">
                                                    <div class="mb-3">
                                                        <label class="form-label fw-bold small">Reason for Declining</label>
                                                        <textarea name="decline_reason" class="form-control" rows="3" placeholder="Enter reason why this request is declined..." required></textarea>
                                                    </div>
                                                </div>
                                                <div class="modal-footer">
                                                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                                                    <button type="submit" class="btn btn-danger btn-sm">Confirm Decline</button>
                                                </div>
                                            </form>
                                        </div>
                                    </div>
                                </div>
                                <?php endif; ?>

                                <!-- REFUND PAYMENT MODAL WITH OCR -->
                                <?php if($row['status'] == 'Approved' && $is_ewallet): ?>
                                <div class="modal fade" id="refundModal<?php echo $row['id']; ?>" tabindex="-1">
                                    <div class="modal-dialog">
                                        <div class="modal-content">
                                            <form action="ItemsRequest.php" method="POST" enctype="multipart/form-data">
                                                <div class="modal-header bg-warning text-dark">
                                                    <h5 class="modal-title fw-bold">Process Refund for Ticket #<?php echo $row['id']; ?></h5>
                                                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                                </div>
                                                <div class="modal-body text-start">
                                                    <input type="hidden" name="ticket_id" value="<?php echo $row['id']; ?>">
                                                    
                                                    <!-- OCR Status Message Box -->
                                                    <div id="ocr_status_<?php echo $row['id']; ?>" class="alert alert-info py-2 d-none small">
                                                        <span id="ocr_status_text_<?php echo $row['id']; ?>">Scanning receipt via OCR...</span>
                                                    </div>

                                                    <div class="mb-3">
                                                        <label class="form-label fw-bold small">E-Wallet Reference Number (Auto-detected)</label>
                                                        <input type="text" name="refund_reference" id="refundReferenceInput_<?php echo $row['id']; ?>" class="form-control" placeholder="Enter transaction reference number..." required>
                                                    </div>
                                                    <div class="mb-3">
                                                        <label class="form-label fw-bold small">Upload Refund Receipt / Proof</label>
                                                        <input type="file" name="refund_receipt" class="form-control" accept=".jpg,.jpeg,.png,.webp" onchange="processRefundOCR(this, '<?php echo $row['id']; ?>')" required>
                                                    </div>
                                                </div>
                                                <div class="modal-footer">
                                                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                                                    <button type="submit" name="submit_refund" class="btn btn-warning btn-sm fw-bold">Submit Refund & Complete</button>
                                                </div>
                                            </form>
                                        </div>
                                    </div>
                                </div>
                                <?php endif; ?>

                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- EXCHANGES & INQUIRIES TAB -->
            <div class="tab-pane fade <?php echo ($activeTab === 'exchange') ? 'show active' : ''; ?>" id="exchange-pane" role="tabpanel">
                <div class="table-responsive request-table-wrap">
                    <table class="table table-hover align-middle border-top text-nowrap request-table">
                        <thead class="table-light">
                            <tr>
                                <th>Order #</th>
                                <th>Account</th>
                                <th>Type</th>
                                <th>Proof</th>
                                <th>Item to be Replaced</th>
                                <th>Reason / Comments</th>
                                <th>Status</th>
                                <th class="text-center sticky-action bg-light">Action</th>
                                <th class="text-center sticky-emailer bg-light">Emailer</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php 
                            if(count($exchange_rows) == 0): 
                            ?>
                                <tr class="empty-row"><td colspan="9" class="text-center text-muted py-3">No ticket requests found.</td></tr>
                            <?php endif; ?>
                            <?php foreach($exchange_rows as $row): ?>
                                <tr class="request-card-row">
                                    <td data-label="Order #" class="fw-bold text-primary">
                                        #<?php echo htmlspecialchars($row['order_number']); ?>
                                    </td>
                                    <td data-label="Account"><?php echo htmlspecialchars($row['account']); ?></td>
                                    <td data-label="Type">
                                        <div class="d-flex flex-column gap-1 align-items-end align-items-md-start">
                                            <span class="badge <?php echo ($row['request_type'] === 'others') ? 'bg-secondary' : 'bg-info text-dark'; ?>">
                                                <?php echo strtoupper(htmlspecialchars($row['request_type'])); ?>
                                            </span>
                                            <a href="javascript:void(0)" class="small text-primary text-decoration-none" onclick='viewReceipt(<?php echo htmlspecialchars(json_encode([
                                                'id' => $row['order_number'],
                                                'order_date' => $row['order_date'],
                                                'fullname' => $row['fullname'],
                                                'surname' => $row['surname'],
                                                'contact_number' => $row['contact_number'],
                                                'full_address' => $row['full_address'],
                                                'landmark' => $row['landmark'],
                                                'cart' => $row['cart'],
                                                'payment_method' => $row['payment_method'],
                                                'payment_scheme' => $row['payment_scheme'],
                                                'total_amount' => $row['total_amount'],
                                                'paid_amount' => $row['paid_amount'] ?? 0,
                                                'ref_no' => $row['ref_no'] ?? '',
                                                'refund_reference' => $row['refund_reference'] ?? '',
                                                'status' => $row['order_status']
                                            ]), ENT_QUOTES, 'UTF-8'); ?>)'>
                                                <i class="bi bi-receipt"></i> View Receipt
                                            </a>
                                        </div>
                                    </td>
                                    <td data-label="Proof">
                                        <?php 
                                        $img_path = "";
                                        if(!empty($row['product_image'])) {
                                            $img_path = getProductImageSrc($row['product_image']);
                                        }
                                        if(!empty($img_path)): 
                                        ?>
                                            <a href="<?php echo $img_path; ?>" target="_blank">
                                                <img src="<?php echo $img_path; ?>" class="img-thumb-preview" title="View Image">
                                            </a>
                                        <?php else: ?>
                                            <span class="text-muted small italic"><i class="bi bi-image"></i> None</span>
                                        <?php endif; ?>
                                    </td>
                                    <td data-label="Item to Replace" class="mobile-stack-cell">
                                        <div class="p-2 bg-light border text-dark rounded font-monospace details-box">
                                            <?php 
                                            $replace_text = (string)($row['item_to_replace'] ?? '');
                                            $replace_text = (string)preg_replace('/\s*[—\-]+\s*Exchange Credit:[^\r\n]*/iu', ' — Same-Item Replacement', $replace_text);
                                            echo !empty(trim($replace_text)) ? nl2br(htmlspecialchars(trim($replace_text))) : '<span class="text-muted italic">N/A</span>'; 
                                          ?>
                                        </div>
                                    </td>
                                    <td data-label="Reason / Comments" class="mobile-stack-cell">
                                        <div class="p-2 bg-white border text-secondary rounded details-box">
                                            <strong>Reason:</strong> <?php echo htmlspecialchars($row['reason']); ?><br>
                                            <strong>Comment:</strong> 
                                            <?php 
                                            $ex_details = $row['details'] ?? '';
                                            if (strpos($ex_details, 'User Notes:') !== false) {
                                                $ex_parts = explode('User Notes:', $ex_details);
                                                $ex_details = trim(end($ex_parts));
                                            }
                                            echo !empty(trim($ex_details)) ? nl2br(htmlspecialchars($ex_details)) : '<span class="text-muted italic">None</span>'; 
                                            ?>
                                        </div>
                                    </td>
                                    <td data-label="Status" class="mobile-stack-cell">
                                        <div class="d-flex flex-column gap-1 align-items-start">
                                            <span class="badge <?php 
                                                if ($row['status'] == 'Pending') echo 'bg-warning text-dark';
                                                elseif ($row['status'] == 'Approved') echo 'bg-success';
                                                elseif ($row['status'] == 'Completed') echo 'bg-primary';
                                                elseif ($row['status'] == 'Declined') echo 'bg-danger';
                                                else echo 'bg-dark';
                                            ?>"><?php echo htmlspecialchars($row['status']); ?></span>

                                            <?php if($row['status'] == 'Declined' && !empty($row['admin_notes'])): ?>
                                                <small class="text-danger" style="white-space: normal;"><strong>Decline Reason:</strong> <?php echo htmlspecialchars($row['admin_notes']); ?></small>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td data-label="Action" class="text-center sticky-action mobile-stack-cell">
                                        <?php 
                                        $req_status = $row['status'];
                                        
                                        if ($req_status === 'Pending'): 
                                        ?>
                                            <div class="d-flex flex-column gap-1">
                                                <a href="ItemsRequest.php?id=<?php echo $row['id']; ?>&status=Approved" class="btn btn-sm btn-success px-2 py-1" onclick="return appConfirmLink(event, this, 'Are you sure you want to approve this request?', { title: 'Approve Request', confirmText: 'Yes, Approve', variant: 'success' })">Approve</a>
                                                <button type="button" class="btn btn-sm btn-danger px-2 py-1" data-bs-toggle="modal" data-bs-target="#declineModalEx<?php echo $row['id']; ?>">Decline</button>
                                            </div>
                                        <?php elseif ($req_status === 'Approved'): ?>
                                            <a href="ItemsRequest.php?id=<?php echo $row['id']; ?>&status=Completed" class="btn btn-sm btn-primary px-2 py-1 w-100" onclick="return appConfirmLink(event, this, 'Mark this request as Completed?', { title: 'Complete Request', confirmText: 'Yes, Complete', variant: 'success' })">Mark Completed</a>
                                        <?php else: ?>
                                            <span class="text-muted small"><i class="bi bi-check-circle-fill text-primary"></i> Handled</span>
                                        <?php endif; ?>
                                    </td>
                                    <td data-label="Emailer" class="text-center sticky-emailer mobile-stack-cell">
                                        <form method="POST">
                                            <input type="hidden" name="ticket_id" value="<?php echo $row['id']; ?>">
                                            <?php 
                                            $isCompleted = ($row['status'] === 'Completed');
                                            $alreadySent = (isset($row['email_status']) && $row['email_status'] === $row['status']) || $isCompleted;
                                            $canSend = ($row['status'] !== 'Pending' && !$alreadySent);
                                            ?>
                                            <?php if($alreadySent): ?>
                                                <button type="button" class="btn btn-sm btn-success" disabled>
                                                    <i class="bi bi-check2-all"></i> Sent
                                                </button>
                                            <?php else: ?>
                                                <button type="submit" name="send_email_update" class="btn btn-sm btn-outline-dark" <?php echo $canSend ? '' : 'disabled'; ?>>
                                                    <i class="bi bi-envelope-at"></i> Send
                                                </button>
                                            <?php endif; ?>
                                        </form>
                                    </td>
                                </tr>

                                <!-- DECLINE REASON MODAL FOR EXCHANGE/RETURN -->
                                <?php if($row['status'] == 'Pending'): ?>
                                <div class="modal fade" id="declineModalEx<?php echo $row['id']; ?>" tabindex="-1">
                                    <div class="modal-dialog">
                                        <div class="modal-content">
                                            <form action="ItemsRequest.php" method="POST">
                                                <div class="modal-header bg-danger text-white">
                                                    <h5 class="modal-title">Decline Ticket #<?php echo $row['id']; ?></h5>
                                                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                                </div>
                                                <div class="modal-body text-start">
                                                    <input type="hidden" name="ticket_id" value="<?php echo $row['id']; ?>">
                                                    <input type="hidden" name="status" value="Declined">
                                                    <input type="hidden" name="update_status" value="1">
                                                    <div class="mb-3">
                                                        <label class="form-label fw-bold small">Reason for Declining</label>
                                                        <textarea name="decline_reason" class="form-control" rows="3" placeholder="Enter reason why this request is declined..." required></textarea>
                                                    </div>
                                                </div>
                                                <div class="modal-footer">
                                                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                                                    <button type="submit" class="btn btn-danger btn-sm">Confirm Decline</button>
                                                </div>
                                            </form>
                                        </div>
                                    </div>
                                </div>
                                <?php endif; ?>

                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

        </div>
    </div>
</div>

<!-- RECEIPT MODAL -->
<div class="modal fade" id="receiptModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Order Details</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body bg-dark py-4">
                <div class="thermal-preview" id="receiptContent"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary w-100" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
if ('scrollRestoration' in history) {
    history.scrollRestoration = 'manual';
}

(function preserveItemsRequestState() {
    const KEY_Y = 'adminItemsReqScrollY';
    const KEY_X = 'adminItemsReqScrollX';
    const KEY_TBL_X = 'adminItemsReqTableScrollX';
    const KEY_TS = 'adminItemsReqScrollTs';

    function saveScroll() {
        try {
            sessionStorage.setItem(KEY_Y, String(window.scrollY || window.pageYOffset || 0));
            sessionStorage.setItem(KEY_X, String(window.scrollX || window.pageXOffset || 0));
            const activePaneTbl = document.querySelector('.tab-pane.active .table-responsive') || document.querySelector('.table-responsive');
            sessionStorage.setItem(KEY_TBL_X, String(activePaneTbl ? activePaneTbl.scrollLeft : 0));
            sessionStorage.setItem(KEY_TS, String(Date.now()));
        } catch (e) {}
    }

    function restoreScroll() {
        try {
            const rawY = sessionStorage.getItem(KEY_Y);
            const rawTs = parseInt(sessionStorage.getItem(KEY_TS) || '0', 10);
            if (rawY === null || !rawTs || (Date.now() - rawTs) > 30000) return;

            const y = parseFloat(rawY) || 0;
            const x = parseFloat(sessionStorage.getItem(KEY_X) || '0') || 0;
            const tblX = parseFloat(sessionStorage.getItem(KEY_TBL_X) || '0') || 0;

            sessionStorage.removeItem(KEY_Y);
            sessionStorage.removeItem(KEY_X);
            sessionStorage.removeItem(KEY_TBL_X);
            sessionStorage.removeItem(KEY_TS);

            const apply = () => {
                window.scrollTo({ top: y, left: x, behavior: 'instant' });
                const activePaneTbl = document.querySelector('.tab-pane.active .table-responsive') || document.querySelector('.table-responsive');
                if (activePaneTbl && tblX > 0) activePaneTbl.scrollLeft = tblX;
            };
            apply();
            requestAnimationFrame(apply);
        } catch (e) {}
    }

    document.addEventListener('submit', function(e) {
        const form = e.target;
        if (form && form.tagName === 'FORM') {
            saveScroll();
        }
    }, true);

    document.addEventListener('click', function(e) {
        const actionLink = e.target.closest('a[href*="ItemsRequest.php?id="]');
        if (actionLink) {
            saveScroll();
        }
    }, true);

    document.addEventListener("DOMContentLoaded", function() {
        const hash = window.location.hash;
        if (hash === '#exchange-pane' || hash === '#cancel-pane') {
            const targetBtn = document.querySelector(`button[data-bs-target="${hash}"]`);
            if (targetBtn && typeof bootstrap !== 'undefined') {
                new bootstrap.Tab(targetBtn).show();
            }
            const cleanUrl = new URL(window.location.href);
            cleanUrl.searchParams.set('tab', hash === '#exchange-pane' ? 'exchange' : 'cancel');
            cleanUrl.hash = '';
            history.replaceState(null, '', cleanUrl.pathname + cleanUrl.search);
        }

        restoreScroll();

        document.querySelectorAll('button[data-bs-toggle="pill"]').forEach(button => {
            button.addEventListener('shown.bs.tab', function(e) {
                const target = e.target.getAttribute('data-bs-target');
                const tabVal = (target === '#exchange-pane') ? 'exchange' : 'cancel';
                const u = new URL(window.location.href);
                u.searchParams.set('tab', tabVal);
                u.hash = '';
                history.replaceState(null, '', u.pathname + u.search);
            });
        });

        const sidebarToggle = document.getElementById('sidebarToggle');
        const appSidebar = document.getElementById('appSidebar');
        const sidebarBackdrop = document.getElementById('sidebarBackdrop');
        if (sidebarToggle && appSidebar) {
            const setSidebarOpen = (open) => {
                appSidebar.classList.toggle('show', open);
                if (sidebarBackdrop) {
                    sidebarBackdrop.classList.toggle('show', open);
                }
            };

            sidebarToggle.addEventListener('click', function() {
                setSidebarOpen(!appSidebar.classList.contains('show'));
            });

            if (sidebarBackdrop) {
                sidebarBackdrop.addEventListener('click', function() {
                    setSidebarOpen(false);
                });
            }

            document.addEventListener('keydown', function(event) {
                if (event.key === 'Escape') {
                    setSidebarOpen(false);
                }
            });

            document.addEventListener('click', function(event) {
                if (window.innerWidth < 992) {
                    if (!appSidebar.contains(event.target) && !sidebarToggle.contains(event.target)) {
                        setSidebarOpen(false);
                    }
                }
            });
        }
    });
})();

// Helper: Extract Reference Number across GCash, Maya, and Bank refund receipts
function extractReferenceNumber(text) {
    if (!text) return '';
    const cleanText = text.replace(/\r/g, '');
    const lines = cleanText.split('\n').map(l => l.trim()).filter(l => l.length > 0);

    let phoneDigits = [];
    for (let line of lines) {
        let pMatches = line.match(/(?:\+?63\s*9\d{2}[\s\-]?\d{3}[\s\-]?\d{4}|09\d{2}[\s\-]?\d{3}[\s\-]?\d{4})/g);
        if (pMatches) {
            for (let pm of pMatches) {
                phoneDigits.push(pm.replace(/\D/g, ''));
            }
        }
    }

    const isPhone = (str) => {
        let digits = str.replace(/\D/g, '');
        if (phoneDigits.includes(digits)) return true;
        if (digits.length === 11 && digits.startsWith('09')) return true;
        if (digits.length === 12 && digits.startsWith('639')) return true;
        return false;
    };

    const refLabelRegex = /(?:Ref(?:\.|erence)?\s*(?:No\.?|ID|Num(?:ber)?|Code)?|Transaction\s*(?:ID|No\.?|Number)?|Trace\s*(?:No\.?|Number)?|InstaPay\s*Ref(?:erence)?|Confirmation\s*(?:No\.?|ID|Number)?)\s*:?/i;

    for (let i = 0; i < lines.length; i++) {
        const line = lines[i];
        if (refLabelRegex.test(line)) {
            let afterLabel = line.replace(refLabelRegex, '').trim();
            afterLabel = afterLabel
                .replace(/(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)[a-z]*[\s,\.]*\d{1,2}[\s,\.]*\d{2,4}.*$/i, '')
                .replace(/\b\d{1,2}[\/\.-]\d{1,2}[\/\.-]\d{2,4}.*$/i, '')
                .replace(/\b\d{1,2}:\d{2}(?::\d{2})?\s*(?:AM|PM)?.*$/i, '')
                .trim();
            let cleanedCandidate = afterLabel.replace(/[^A-Za-z0-9]/g, '');
            if (cleanedCandidate.length >= 8 && cleanedCandidate.length <= 30 && !isPhone(afterLabel)) {
                return cleanedCandidate;
            }

            for (let j = 1; j <= 2 && (i + j) < lines.length; j++) {
                let nextLine = lines[i + j].trim();
                let cleanNext = nextLine
                    .replace(/(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)[a-z]*[\s,\.]*\d{1,2}[\s,\.]*\d{2,4}.*$/i, '')
                    .replace(/\b\d{1,2}[\/\.-]\d{1,2}[\/\.-]\d{2,4}.*$/i, '')
                    .trim();
                let nextClean = cleanNext.replace(/[^A-Za-z0-9]/g, '');
                if (/^(?:Amount|PHP|₱|Date|Time|Sent|To|From|Fee)/i.test(nextLine)) break;
                if (nextClean.length >= 8 && nextClean.length <= 30 && !isPhone(cleanNext)) {
                    return nextClean;
                }
            }
        }
    }

    // GCash 13-digit pattern (e.g. 0023 123 456789 or 9023 123 456789)
    const gcash13Pattern = /\b([0-9][0-9\s\-]{11,16}[0-9])\b/g;
    let m;
    while ((m = gcash13Pattern.exec(cleanText)) !== null) {
        let digits = m[1].replace(/\D/g, '');
        if (digits.length === 13 && !isPhone(digits)) {
            return digits;
        }
    }

    // Maya 12-char pattern (e.g. ABCD 1234 EFGH)
    const mayaPattern = /\b([A-Za-z0-9]{4}[\s\-][A-Za-z0-9]{4}[\s\-][A-Za-z0-9]{4})\b/g;
    while ((m = mayaPattern.exec(cleanText)) !== null) {
        let candidate = m[1].replace(/[\s\-]/g, '');
        if (candidate.length === 12 && !isPhone(candidate)) {
            return candidate.toUpperCase();
        }
    }

    // Standalone 9 to 16 digit numbers (bank confirmation / InstaPay / trace)
    const standaloneNumberPattern = /\b\d{9,16}\b/g;
    while ((m = standaloneNumberPattern.exec(cleanText)) !== null) {
        let num = m[0].trim();
        if (!isPhone(num) && !num.startsWith('09') && !num.startsWith('639')) {
            return num;
        }
    }

    return '';
}

function escapeRefundOcrHtml(str) {
    return String(str || '').replace(/[&<>"']/g, function(ch) {
        return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[ch];
    });
}

async function processRefundOCR(fileInput, rowId) {
    const file = fileInput.files[0];
    if (!file) return;

    const statusBox = document.getElementById('ocr_status_' + rowId);
    const statusText = document.getElementById('ocr_status_text_' + rowId);
    const refInput = document.getElementById('refundReferenceInput_' + rowId);

    refInput.value = "";

    statusBox.classList.remove('d-none', 'alert-success', 'alert-danger', 'alert-warning');
    statusBox.classList.add('alert-info');
    statusText.innerHTML = '<div class="spinner-border spinner-border-sm me-1" role="status"></div> Scanning refund receipt with AI OCR...';

    try {
        let detectedRef = '';

        try {
            const controller = new AbortController();
            const timer = setTimeout(() => controller.abort(), 42000);
            try {
                const formData = new FormData();
                formData.append('receipt', file);
                formData.append('mode', 'refund');

                const response = await fetch('../ocr-receipt.php', {
                    method: 'POST',
                    body: formData,
                    signal: controller.signal
                });
                const payload = await response.json().catch(() => null);
                if (!response.ok || !payload || !payload.success || !payload.data) {
                    throw new Error((payload && payload.error) ? payload.error : ('HTTP ' + response.status));
                }

                const gData = payload.data;
                detectedRef = (gData.ref_no || '').trim() || extractReferenceNumber(gData.raw_text || '');
                console.log("Refund Gemini OCR (" + (payload.model || 'gemini') + "):", gData);
            } finally {
                clearTimeout(timer);
            }
        } catch (geminiErr) {
            console.warn("Refund Gemini OCR unavailable, falling back to Tesseract.js:", geminiErr);
            statusText.innerHTML = '<div class="spinner-border spinner-border-sm me-1" role="status"></div> Scanning refund receipt via fallback OCR...';

            const result = await Tesseract.recognize(file, 'eng', {
                logger: m => {
                    if (m.status === 'recognizing text') {
                        let progress = Math.round(m.progress * 100);
                        statusText.innerHTML = `<div class="spinner-border spinner-border-sm me-1" role="status"></div> Reading receipt text: ${progress}%`;
                    }
                }
            });

            const text = result.data.text || '';
            console.log("Refund OCR Fallback Extracted Text:\n", text);
            detectedRef = extractReferenceNumber(text);
        }

        if (detectedRef) {
            refInput.value = detectedRef;
            statusBox.classList.remove('alert-info', 'alert-danger', 'alert-warning');
            statusBox.classList.add('alert-success');
            statusText.innerHTML = `✓ Reference Number successfully detected: <b>${escapeRefundOcrHtml(detectedRef)}</b>`;
        } else {
            statusBox.classList.remove('alert-info', 'alert-success', 'alert-danger');
            statusBox.classList.add('alert-warning');
            statusText.innerHTML = '⚠️ Reference number not automatically detected. Please type it manually.';
        }

    } catch (error) {
        console.error("Refund OCR Error:", error);
        statusBox.classList.remove('alert-info', 'alert-success', 'alert-danger');
        statusBox.classList.add('alert-warning');
        statusText.innerHTML = '⚠️ OCR scanning failed. Please enter the reference number manually.';
    }
}

function viewReceipt(data) {
    const orderStatus = (data.status || 'pending').toUpperCase();

    let items = [];
    try {
        let cartObj = (typeof data.cart === "string") ? JSON.parse(data.cart) : data.cart;
        if (Array.isArray(cartObj)) {
            items = cartObj;
        } else if (cartObj && typeof cartObj === 'object') {
            items = Object.values(cartObj);
        }
    } catch (e) {
        items = [];
    }

    let itemsHtml = '';
    items.forEach(item => {
        let price = parseFloat(item.price || 0);
        let qty = parseInt(item.qty || 0);
        let subtotal = price * qty;
        itemsHtml += `
            <tr>
                <td>${item.name || item.product_name || 'Item'} (x${qty})</td>
                <td align="right">₱${subtotal.toFixed(2)}</td>
            </tr>
        `;
    });

    let paymentMethodName = (data.payment_method || 'COD').toUpperCase();
    let paymentScheme = (data.payment_scheme || '').toLowerCase();
    let totalAmt = parseFloat(data.total_amount || 0);

    let paymentBreakdownHtml = '';

    if (paymentMethodName === 'COD') {
        paymentBreakdownHtml = `
            <div class="d-flex justify-content-between small fw-bold mb-2">
                <span>TOTAL AMOUNT:</span>
                <span>₱${totalAmt.toFixed(2)}</span>
            </div>
            <div class="text-muted small">
                Cash on Delivery (Pay upon delivery)
            </div>
        `;
    }
    else if (totalAmt >= 5000 && (paymentScheme.includes('50') || paymentScheme.includes('down'))) {
        let downpayment = parseFloat(data.paid_amount || (totalAmt * 0.5));
        let balance = totalAmt - downpayment;

        paymentBreakdownHtml = `
            <div class="d-flex justify-content-between small fw-bold mb-1">
                <span>TOTAL AMOUNT:</span>
                <span>₱${totalAmt.toFixed(2)}</span>
            </div>
            <div class="d-flex justify-content-between small text-success fw-bold mb-1">
                <span>PAID VIA ${paymentMethodName}:</span>
                <span>₱${downpayment.toFixed(2)}</span>
            </div>
            <div class="line"></div>
            <div class="d-flex justify-content-between small fw-bold text-danger">
                <span>PAY UPON DELIVERY:</span>
                <span>₱${balance.toFixed(2)}</span>
            </div>
        `;
    }
    else if (paymentMethodName === 'GCASH' || paymentMethodName === 'MAYA') {
        let paidAmount = parseFloat(data.paid_amount || totalAmt);
        let refNoField = data.refund_reference ? data.refund_reference : (data.ref_no ? data.ref_no : '');

        paymentBreakdownHtml = `
            <div class="d-flex justify-content-between small fw-bold mb-1">
                <span>TOTAL AMOUNT:</span>
                <span>₱${totalAmt.toFixed(2)}</span>
            </div>
            <div class="d-flex justify-content-between small text-success fw-bold mb-1">
                <span>PAID VIA ${paymentMethodName}:</span>
                <span>₱${paidAmount.toFixed(2)}</span>
            </div>
        `;

        if (refNoField) {
            paymentBreakdownHtml += `
                <div class="small text-muted">
                    Reference No: ${refNoField}
                </div>
            `;
        }
    }
    else {
        paymentBreakdownHtml = `
            <div class="d-flex justify-content-between small fw-bold">
                <span>TOTAL AMOUNT:</span>
                <span>₱${totalAmt.toFixed(2)}</span>
            </div>
        `;
    }

    let fullReceiptHtml = `
        <div class="text-center mb-2">
            <h5 class="fw-bold my-0 text-uppercase">R. Taipan Hardware</h5>
            <small>190 Cabrera Rd. Sitio Burol Brgy. San Juan Taytay, Rizal</small><br>
            <small>Contact: 0907 456 5632</small>
            <div class="line"></div>
            <small><b>OFFICIAL RECEIPT (ONLINE ORDER)</b></small>
            <div class="line"></div>
        </div>

        <p class="small mb-1"><b>Order ID:</b> #${data.id}</p>
        <p class="small mb-1"><b>Date:</b> ${formatReceiptDateTime(data.order_date)}</p>
        <p class="small mb-1"><b>Customer:</b> ${data.fullname} ${data.surname}</p>
        <p class="small mb-1"><b>Contact:</b> ${data.contact_number}</p>
        <p class="small mb-1"><b>Address:</b> ${data.full_address}</p>
        <p class="small mb-2"><b>Landmark:</b> ${data.landmark || 'N/A'}</p>

        <div class="line"></div>

        <table width="100%" class="small mb-2">
            ${itemsHtml}
        </table>

        <div class="line"></div>

        ${paymentBreakdownHtml}

        <div class="line mt-2"></div>

        <div class="text-start small">
            <b>Mode of Payment:</b> ${paymentMethodName}
        </div>

        <div class="text-center mt-2">
            <small class="fw-bold">STATUS: ${orderStatus}</small>
        </div>
    `;

    document.getElementById('receiptContent').innerHTML = fullReceiptHtml;
    new bootstrap.Modal(document.getElementById('receiptModal')).show();
    document.activeElement.blur();
}
</script>
<?php require_once __DIR__ . '/../includes/app_modal.php'; ?>
</body> 
</html>