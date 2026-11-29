<?php
session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/google_drive.php';
require_once __DIR__ . '/../config/image.php';
require_once __DIR__ . '/../config/email.php';
require_once __DIR__ . '/../includes/shared_inventory_functions.php';
require_once __DIR__ . '/../includes/inventory_helpers.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] != "admin") {
    header("Location: ../login.php");
    exit();
}

$admin_name = isset($_SESSION['username']) ? $_SESSION['username'] : "Admin";
$admin_id = $_SESSION['user_id'] ?? ($_SESSION['id'] ?? ($_SESSION['admin_id'] ?? 0));

// Ensure delivered_at & timeline timestamp columns exist on orders table and run 72-hour auto-completion
ensureOrderTimelineColumns($pdo);

try {
    // 72-hour (3 days) Auto-Complete: Automatically mark delivered orders as completed if older than 72 hours
    $autoCompleteOrdersStmt = $pdo->prepare("
        UPDATE orders 
        SET status = 'completed',
            completed_at = COALESCE(completed_at, NOW())
        WHERE LOWER(TRIM(status)) = 'delivered' 
          AND delivered_at IS NOT NULL 
          AND delivered_at <= (NOW() - INTERVAL '72 hours')
    ");
    $autoCompleteOrdersStmt->execute();
} catch (Throwable $e) {
    error_log("Admin Auto-complete error: " . $e->getMessage());
}

/**
 * Audit trail logging function para mairehistro ang mga aksyon ng admin sa sistema
 */
function logAdminAction($conn, $user_id, $username, $role, $action, $details)
{
    try {
        $sql = "INSERT INTO audit_log
                (user_id, username, role, action, details, ip_address)
                VALUES (:user_id, :username, :role, :action, :details, :ip)";

        $stmt = $conn->prepare($sql);
        $stmt->execute([
            ':user_id' => (int) $user_id,
            ':username' => $username ?? 'Admin',
            ':role' => $role ?? 'admin',
            ':action' => $action,
            ':details' => $details,
            ':ip' => $_SERVER['REMOTE_ADDR'] ?? 'unknown'
        ]);
    } catch (PDOException $e) {
        error_log('Audit log error: ' . $e->getMessage());
    }
}

/**
 * Sends Order Email Notification via Brevo/Resend API
 */
function sendOrderEmail(string $toEmail, string $toName, string $subject, string $htmlBody): array
{
    return sendSystemEmail($toEmail, $toName, $subject, $htmlBody);
}

// EMAILER ACTION LOGIC[cite: 9]
if (isset($_POST['send_email_update'])) {
    $order_id = filter_var($_POST['order_id'] ?? 0, FILTER_VALIDATE_INT);

    $stmt = $pdo->prepare("SELECT * FROM orders WHERE id = ?");
    $stmt->execute([$order_id]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$order) {
        $_SESSION['app_modal'] = [
            'title' => 'Order Not Found',
            'message' => 'The selected order could not be found.',
            'type' => 'danger'
        ];
        header("Location: orders.php");
        exit();
    }

    $current_status = $order['status'];
    $toEmail = $order['email'];
    $toName = $order['fullname'];
    $subject = "Order Status Update: #$order_id";
    $emailBody = "";

    if ($current_status == 'approved') {
        $stmt_items = $pdo->prepare("SELECT * FROM order_items WHERE order_id = ?");
        $stmt_items->execute([$order_id]);
        $items_query = $stmt_items->fetchAll(PDO::FETCH_ASSOC);

        $totalAmt = (float)$order['total_amount'];
        $paymentMethodName = strtoupper(trim($order['payment_method'] ?? 'COD'));
        $paymentScheme = strtolower(trim($order['payment_scheme'] ?? ''));
        $paymentBreakdownHtml = '';

        if (strpos($paymentMethodName, 'COD') !== false) {
            $paymentBreakdownHtml = "
                <div style='display:flex;justify-content:space-between;font-size:14px;font-weight:bold;margin-bottom:5px;'>
                    <span>TOTAL AMOUNT:</span>
                    <span>₱" . number_format($totalAmt, 2) . "</span>
                </div>
                <div style='color:#6c757d;font-size:13px;'>Cash on Delivery (Pay upon delivery)</div>
            ";
        } elseif ($totalAmt >= 5000 && (strpos($paymentScheme, '50') !== false || strpos($paymentScheme, 'down') !== false)) {
            $downpayment = isset($order['paid_amount']) ? (float)$order['paid_amount'] : ($totalAmt * 0.5);
            $balance = $totalAmt - $downpayment;
            $paymentBreakdownHtml = "
                <div style='display:flex;justify-content:space-between;font-size:14px;font-weight:bold;margin-bottom:5px;'>
                    <span>TOTAL AMOUNT:</span>
                    <span>₱" . number_format($totalAmt, 2) . "</span>
                </div>
                <div style='display:flex;justify-content:space-between;font-size:14px;color:#198754;font-weight:bold;margin-bottom:5px;'>
                    <span>PAID VIA {$paymentMethodName}:</span>
                    <span>₱" . number_format($downpayment, 2) . "</span>
                </div>
                <div style='border-top:1px dashed #000;margin:8px 0;'></div>
                <div style='display:flex;justify-content:space-between;font-size:14px;font-weight:bold;color:#dc3545;'>
                    <span>PAY UPON DELIVERY:</span>
                    <span>₱" . number_format($balance, 2) . "</span>
                </div>";
        } elseif ($paymentMethodName === 'GCASH' || $paymentMethodName === 'MAYA') {
            $paidAmount = isset($order['paid_amount']) ? (float)$order['paid_amount'] : $totalAmt;
            $paymentBreakdownHtml = "
                <div style='display:flex;justify-content:space-between;font-size:14px;font-weight:bold;margin-bottom:5px;'>
                    <span>TOTAL AMOUNT:</span>
                    <span>₱" . number_format($totalAmt, 2) . "</span>
                </div>
                <div style='display:flex;justify-content:space-between;font-size:14px;color:#198754;font-weight:bold;margin-bottom:5px;'>
                    <span>PAID VIA {$paymentMethodName}:</span>
                    <span>₱" . number_format($paidAmount, 2) . "</span>
                </div>
            ";
        } else {
            $paymentBreakdownHtml = "
                <div style='display:flex;justify-content:space-between;font-size:14px;font-weight:bold;'>
                    <span>TOTAL AMOUNT:</span>
                    <span>₱" . number_format($totalAmt, 2) . "</span>
                </div>
            ";
        }
    
        ob_start();
        ?>
        <div style="border:1px solid #ddd;padding:20px;max-width:600px;margin:0 auto;font-family:'Courier New',Courier,monospace;background:#ffffff;color:#000000;">
            <div style="text-align:center;margin-bottom:15px;">
                <h3 style="margin:0;text-transform:uppercase;">R. Taipan Hardware</h3>
                <span style="font-size:12px;">190 Cabrera Rd. Sitio Burol Brgy. San Juan Taytay, Rizal</span><br>
                <span style="font-size:12px;">Contact: 0907 456 5632</span>
                <div style="border-top:1px dashed #000;margin:10px 0;"></div>
                <span style="font-size:12px;"><b>OFFICIAL RECEIPT (ONLINE ORDER)</b></span>
                <div style="border-top:1px dashed #000;margin:10px 0;"></div>
            </div>
            <p style="font-size:13px;margin:3px 0;"><b>Order ID:</b> #<?php echo $order_id; ?></p>
            <p style="font-size:13px;margin:3px 0;"><b>Customer:</b> <?php echo htmlspecialchars($order['fullname']); ?></p>
            <div style="border-top:1px dashed #000;margin:10px 0;"></div>
            <table style="width:100%;border-collapse:collapse;font-size:13px;">
                <tbody>
                <?php foreach ($items_query as $item) {
                    $price = (float)$item['price'];
                    $qty = (int)$item['qty'];
                    $subtotal = $price * $qty;
                ?>
                    <tr>
                        <td style="padding:4px 0;"><?php echo htmlspecialchars($item['product_name']); ?> (x<?php echo $qty; ?>)</td>
                        <td style="padding:4px 0;text-align:right;">₱<?php echo number_format($subtotal, 2); ?></td>
                    </tr>
                <?php } ?>
                </tbody>
            </table>
            <div style="border-top:1px dashed #000;margin:10px 0;"></div>
            <?php echo $paymentBreakdownHtml; ?>
            <div style="border-top:1px dashed #000;margin:10px 0;"></div>
            <div style="font-size:13px;"><b>Mode of Payment:</b> <?php echo htmlspecialchars($order['payment_method']); ?></div>
            <div style="text-align:center;margin-top:15px;font-size:13px;"><b>STATUS: APPROVED</b></div>
        </div>
        <?php
        $receiptHtml = ob_get_clean();

        $emailBody = "
            <div style='font-family:Arial,sans-serif;'>
                <h3>Hi " . htmlspecialchars($order['fullname']) . ",</h3>
                <p>Good news! Your order with Order Number <b>#$order_id</b> has been <b>APPROVED</b> successfully.</p>
                <p>Below is your official receipt for this transaction:</p>
                $receiptHtml
                <br>
                <p>Your order will soon be prepared by our team. You will receive another email notification once the preparation process begins.</p>
                <br>
                <h4>Best regards,<br>R. Taipan Construction Supply and Services, OPC</h4>
            </div>
        ";
    } elseif ($current_status == 'declined' || $current_status == 'cancelled') {
        $decline_reason_text = !empty($order['decline_reason']) ? nl2br(htmlspecialchars($order['decline_reason'])) : 'No specific reason provided.';
        $pay_method_email = strtoupper(trim($order['payment_method'] ?? 'COD'));
        
        $refundEmailSection = "";
        if ($current_status == 'declined' && ($pay_method_email === 'GCASH' || $pay_method_email === 'MAYA') && !empty($order['refund_receipt'])) {
            $totalAmtEmail = (float)$order['total_amount'];
            $paymentSchemeEmail = strtolower(trim($order['payment_scheme'] ?? ''));
            $refAmtEmail = ($totalAmtEmail >= 5000 && strpos($paymentSchemeEmail, '50') !== false) ? ($totalAmtEmail * 0.5) : $totalAmtEmail;

            $raw_refund_proof = trim($order['refund_receipt']);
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

            $refundEmailSection = "
                <div style='background:#f8f9fa; padding:15px; border-radius:5px; margin:15px 0;'>
                    <p style='margin:0 0 10px 0;'><strong>Refund Details:</strong></p>
                    <p style='margin:3px 0;'><strong>Refund Amount:</strong> ₱" . number_format($refAmtEmail, 2) . "</p>
                    <p style='margin:3px 0;'><strong>Reference Number:</strong> " . htmlspecialchars($order['refund_reference']) . "</p>
                    <br>
                    <p style='margin:0 0 5px 0;'><strong>Refund Proof:</strong></p>
                    <a href='" . htmlspecialchars($refundImgSrc) . "' target='_blank'>
                        <img src='" . htmlspecialchars($refundImgSrc) . "' style='max-width:250px; border:1px solid #ddd; border-radius:4px;' alt='Refund Receipt'>
                    </a>
                </div>
            ";
        }

        $emailBody = "
            <h3>Hi " . htmlspecialchars($order['fullname']) . ",</h3>
            <p>We regret to inform you that your order <b>#$order_id</b> has been <b>" . strtoupper($current_status) . "</b>.</p>
            <p><strong>Reason:</strong><br>$decline_reason_text</p>
            $refundEmailSection
            <p>If you have any questions, please contact us through our Facebook page below:</p>
            <p>
                <a href='https://www.facebook.com/RSRT22' style='background-color:#0d6efd; color:white; padding:10px 20px; text-decoration:none; border-radius:5px;'>
                    View Facebook Page
                </a>
            </p>
            <h4>Best regards,<br>R. Taipan Construction Supply and Services, OPC</h4>
        ";
    } elseif ($current_status == 'out_for_delivery') {
        $total = (float)$order['total_amount'];
        $totalFormatted = number_format($total, 2);
        $payment_method = strtoupper(trim($order['payment_method'] ?? ''));
        $payment_scheme = strtolower(trim($order['payment_scheme'] ?? ''));

        $paymentReminderHtml = "";
        if (strpos($payment_method, 'COD') !== false || strpos($payment_method, 'CASH ON DELIVERY') !== false) {
            $paymentReminderHtml = "
                <div style='background:#fff3cd; padding:15px; border:1px solid #ffeeba; border-radius:5px; margin:20px 0;'>
                    <h4 style='margin-top:0; color:#856404;'>💵 Payment Reminder</h4>
                    <p>Please prepare the <b>EXACT AMOUNT</b> upon delivery.</p>
                    <p style='font-size:18px;'><b>Total Amount to Pay:</b> <span style='color:#d9534f;'>₱{$totalFormatted}</span></p>
                </div>
            ";
        } elseif ($payment_method === 'GCASH' || $payment_method === 'MAYA') {
            if (strpos($payment_scheme, '50') !== false || strpos($payment_scheme, 'down') !== false) {
                $downPayment = isset($order['paid_amount']) ? (float)$order['paid_amount'] : ($total * 0.50);
                $remainingBalance = $total - $downPayment;
                $downFormatted = number_format($downPayment, 2);
                $balanceFormatted = number_format($remainingBalance, 2);

                $paymentReminderHtml = "
                    <div style='background:#fff3cd; padding:15px; border:1px solid #ffeeba; border-radius:5px; margin:20px 0;'>
                        <h4 style='margin-top:0; color:#856404;'>💳 Payment Status</h4>
                        <p>Your <b>50% down payment</b> through <b>{$payment_method}</b> has been recorded.</p>
                        <p><b>Total Order Amount:</b> ₱{$totalFormatted}</p>
                        <p style='color:#198754;'><b>50% Down Payment:</b> ₱{$downFormatted}</p>
                        <p style='color:#dc3545; font-size:18px; margin-bottom:0;'><b>Remaining Balance:</b> ₱{$balanceFormatted}</p>
                        <p>Please prepare <b>₱{$balanceFormatted}</b> upon delivery.</p>
                    </div>
                ";
            } else {
                $paymentReminderHtml = "
                    <div style='background:#d4edda; padding:15px; border:1px solid #c3e6cb; border-radius:5px; margin:20px 0;'>
                        <h4 style='margin-top:0; color:#155724;'>✅ Payment Status</h4>
                        <p style='color:#155724; margin-bottom:0;'>Your order is <b>FULLY PAID</b> online through <b>{$payment_method}</b>. No payment is required upon delivery.</p>
                    </div>
                ";
            }
        }

        $customer_name = htmlspecialchars($order['fullname']);
        $emailBody = "
            <div style='font-family:Arial,sans-serif; color:#333; line-height:1.6;'>
                <h3>Hi {$customer_name},</h3>
                <p>Your order <b>#{$order_id}</b> is now <b style='color:#d39e00;'>OUT FOR DELIVERY</b>!</p>
                <p>Our delivery personnel will contact you shortly. Please keep your phone line available.</p>
                {$paymentReminderHtml}
                <p>Thank you for choosing <b>R. Taipan Construction Supply and Services, OPC</b>.</p>
                <br>
                <h4>Best regards,<br>R. Taipan Construction Supply and Services, OPC</h4>
            </div>
        ";
    } elseif ($current_status == 'delivered') {
        $emailBody = "
            <div style='font-family:Arial,sans-serif; color:#333; line-height:1.6;'>
                <h3>Hi " . htmlspecialchars($order['fullname']) . ",</h3>
                <p>Your order <b>#$order_id</b> has been <b style='color:#0d6efd;'>DELIVERED</b>!</p>
                <p>Please check your items. Kindly log in to your account on <a href='https://r-taipan.onrender.com'style='color:#0d6efd; font-weight:bold; text-decoration:underline;'> r-taipan.onrender.com</a>, 
                visit your <b>My Purchases</b> page, and click the <b>'Order Received'</b> button to confirm that you have safely received your order.</p>
                
                <div style='background:#fff3cd; padding:12px; border-left:4px solid #ffc107; margin:15px 0;'>
                <p style='margin:0; font-size:13px; color:#856404;'>
                    <b>IMPORTANT REMINDER – DAMAGED OR DEFECTIVE ITEMS</b><br>
                    If you receive an item that is damaged, defective, or has any issues, please click the <b>'Order Received'</b> button on your My Purchases page and submit an <b>Exchange Request</b> for the same item. Please provide the necessary details and upload a photo of the affected item as proof.
                </p>
            </div>

                <div style='background:#f8f9fa; padding:12px; border-left:4px solid #0d6efd; margin:15px 0;'>
                    <p style='margin:0; font-size:13px; color:#555;'>
                        <b>Note:</b> If you do not mark this order as received within <b>3 days (72 hours)</b>, the system will automatically mark it as <b>Completed</b>.
                    </p>
                </div>
                <br>
                <h4>Best regards,<br>R. Taipan Construction Supply and Services, OPC</h4>
            </div>
        ";
    } elseif ($current_status == 'completed') {
        $emailBody = "
            <div style='font-family:Arial,sans-serif; color:#333; line-height:1.6;'>
                <h3>Hi " . htmlspecialchars($order['fullname']) . ",</h3>
                <p>Your order <b>#$order_id</b> is now <b style='color:#198754;'>COMPLETED</b>.</p>
                <p>Thank you for choosing <b>R. Taipan Construction Supply and Services, OPC.</b> We sincerely appreciate your trust and support, and we look forward to serving you again in the future.</p>
                <br>
                <h4>Best regards,<br>R. Taipan Construction Supply and Services, OPC</h4>
            </div>
        ";
    } else {
    $emailBody = "
        <h3>Hi " . htmlspecialchars($order['fullname']) . ",</h3>
        <p>Your order <b>#$order_id</b> status has been updated to <b>" . strtoupper($current_status) . "</b>.</p>
        <br>
        <p>We are currently gathering, checking, and organizing the items you ordered to ensure that everything is complete and ready for delivery.</p>

        <br>
        <hr>
        <p style='color: #dc3545; font-weight: bold;'>IMPORTANT REMINDER – ORDER CANCELLATION</p>
        <p style='color: #dc3545;'>
            Please be advised that order cancellation will no longer be allowed once your order status changes to <b>Out for Delivery</b>. If you wish to cancel your order, please submit a cancellation request while your order is still being prepared, subject to our cancellation policy and approval requirements.
        </p>
        <hr>

        <h4>Best regards,<br>R. Taipan Construction Supply and Services, OPC</h4>
    ";
}

    $sendResult = sendOrderEmail($toEmail, $toName, $subject, $emailBody);

    if ($sendResult['success']) {
        $stmt_up = $pdo->prepare("UPDATE orders SET email_status = ? WHERE id = ?");
        $stmt_up->execute([$current_status, $order_id]);

        $_SESSION['app_modal'] = [
            'title' => 'Email Sent',
            'message' => 'Email notification sent successfully!',
            'type' => 'success'
        ];
        header("Location: orders.php");
        exit();
    } else {
        $_SESSION['app_modal'] = [
            'title' => 'Email Failed',
            'message' => 'Email failed: ' . (string) ($sendResult['error'] ?? 'Unknown error'),
            'type' => 'danger'
        ];
        header("Location: orders.php");
        exit();
    }
}

// STATUS UPDATE (WITH GOOGLE DRIVE UPLOAD FOR ADMIN REFUND RECEIPT & AUDIT LOGGING)
if (isset($_POST['update_status'])) {
    ensureCancellationSchema($pdo);

    $order_id = (int) ($_POST['order_id'] ?? 0);
    $new_status = strtolower(trim((string)($_POST['status'] ?? '')));
    $decline_reason = trim((string)($_POST['decline_reason'] ?? ''));

    // GUARD: Check if order has an active pending cancellation request before starting upload/DB changes
    $chk_cancel_pre = $pdo->prepare("
        SELECT id, reason 
        FROM customer_requests 
        WHERE order_number = ? 
          AND LOWER(TRIM(request_type)) = 'cancel' 
          AND (LOWER(TRIM(status)) = 'pending' OR status IS NULL)
        LIMIT 1
    ");
    $chk_cancel_pre->execute([(string)$order_id]);
    if ($chk_cancel_pre->fetch(PDO::FETCH_ASSOC)) {
        $_SESSION['app_modal'] = [
            'title' => 'Action Blocked — Pending Cancellation Request',
            'message' => "This order has a pending cancellation request. Please approve or decline the cancellation request before proceeding with any order status updates.",
            'type' => 'warning'
        ];
        header("Location: orders.php");
        exit();
    }

    // Read order payment method for optional decline receipt upload before acquiring row locks
    $stmtPm = $pdo->prepare("SELECT payment_method FROM orders WHERE id = ?");
    $stmtPm->execute([$order_id]);
    $pm = strtoupper(trim((string)($stmtPm->fetchColumn() ?: 'COD')));

    $ref_no = $_POST['refund_reference'] ?? '';
    $proof_path = "";

    if ($new_status === 'declined') {
        if (($pm === 'GCASH' || $pm === 'MAYA') && isset($_FILES['refund_receipt']) && $_FILES['refund_receipt']['error'] === UPLOAD_ERR_OK) {
            $file_tmp = $_FILES['refund_receipt']['tmp_name'];
            $file_name = $_FILES['refund_receipt']['name'];
            $file_ext = strtolower(pathinfo($file_name, PATHINFO_EXTENSION));
            
            $allowed_exts = ['jpg', 'jpeg', 'png', 'webp'];
            if (in_array($file_ext, $allowed_exts)) {
                $new_filename = "refund_" . $order_id . "_" . time() . "." . $file_ext;
                $REFUND_RECEIPTS_FOLDER_ID = "1642n4cVALweG7FmYxn3Yq5ATYyO-tluX";

                try {
                    if (function_exists('uploadProductImageToDrive')) {
                        $file_id = uploadProductImageToDrive($file_tmp, $new_filename, $REFUND_RECEIPTS_FOLDER_ID);
                        if (!empty($file_id)) {
                            $proof_path = "https://drive.google.com/uc?export=view&id=" . $file_id;
                        }
                    }
                } catch (Throwable $e) {
                    error_log("ADMIN REFUND GOOGLE DRIVE UPLOAD ERROR: " . $e->getMessage());
                }

                if (empty($proof_path)) {
                    $target_dir = "../uploads/";
                    if (!is_dir($target_dir)) mkdir($target_dir, 0777, true);
                    if (move_uploaded_file($file_tmp, $target_dir . $new_filename)) {
                        $proof_path = "uploads/" . $new_filename;
                    }
                }
            }
        }
    }

    try {
        $pdo->beginTransaction();

        // Row-level FOR UPDATE lock against concurrent customer cancel submission or status update
        $stmt = $pdo->prepare("SELECT id, status, cart, payment_method, inventory_restored FROM orders WHERE id = ? FOR UPDATE");
        $stmt->execute([$order_id]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$order) {
            $pdo->rollBack();
            $_SESSION['app_modal'] = [
                'title' => 'Order Not Found',
                'message' => "Order #{$order_id} could not be found.",
                'type' => 'danger'
            ];
            header("Location: orders.php");
            exit();
        }

        $chk_cancel = $pdo->prepare("
            SELECT id, reason 
            FROM customer_requests 
            WHERE order_number = ? 
              AND LOWER(TRIM(request_type)) = 'cancel' 
              AND (LOWER(TRIM(status)) = 'pending' OR status IS NULL)
            LIMIT 1
            FOR UPDATE
        ");
        $chk_cancel->execute([(string)$order_id]);
        $pending_cancel = $chk_cancel->fetch(PDO::FETCH_ASSOC);

        if ($pending_cancel) {
            $pdo->rollBack();
            $_SESSION['app_modal'] = [
                'title' => 'Action Blocked — Pending Cancellation Request',
                'message' => "This order has a pending cancellation request. Please approve or decline the cancellation request before proceeding with any order status updates.",
                'type' => 'warning'
            ];
            header("Location: orders.php");
            exit();
        }

        $old_status = normalizeCancellationOrderStatus($order['status'] ?? '');
        if (in_array($old_status, ['cancelled', 'declined'], true)) {
            $pdo->rollBack();
            $_SESSION['app_modal'] = [
                'title' => 'Order Already Finalized',
                'message' => "Order #{$order_id} is already " . strtoupper($old_status) . " and cannot be moved to another status.",
                'type' => 'warning'
            ];
            header("Location: orders.php");
            exit();
        }

        if ($new_status === 'approved' && $old_status !== 'approved') {
            $stmt = $pdo->prepare("UPDATE orders SET status = ?, approved_by = ?, approved_at = COALESCE(approved_at, NOW()) WHERE id = ?");
            $stmt->execute([$new_status, $admin_id, $order_id]);
            logAdminAction($pdo, $admin_id, $admin_name, 'admin', 'Order Approved', "Approved Order #$order_id");
        } elseif ($new_status === 'declined' && $old_status !== 'declined') {
            if (!empty($proof_path)) {
                $stmt = $pdo->prepare("UPDATE orders SET status = ?, declined_by = ?, decline_reason = ?, refund_receipt = ?, refund_reference = ?, refund_status = 'Refunded' WHERE id = ?");
                $stmt->execute([$new_status, $admin_id, $decline_reason, $proof_path, $ref_no, $order_id]);
            } else {
                $stmt = $pdo->prepare("UPDATE orders SET status = ?, declined_by = ?, decline_reason = ? WHERE id = ?");
                $stmt->execute([$new_status, $admin_id, $decline_reason, $order_id]);
            }
            logAdminAction($pdo, $admin_id, $admin_name, 'admin', 'Order Declined', "Declined Order #$order_id. Reason: $decline_reason");
        } else {
            $tsCol = getOrderStepTimestampColumn((string)$new_status);
            if ($tsCol !== null) {
                $stmt = $pdo->prepare("UPDATE orders SET status = ?, {$tsCol} = NOW() WHERE id = ?");
                $stmt->execute([$new_status, $order_id]);
            } else {
                $stmt = $pdo->prepare("UPDATE orders SET status = ? WHERE id = ?");
                $stmt->execute([$new_status, $order_id]);
            }

            $actionTitle = 'Order Status Update';
            if ($new_status === 'preparing') $actionTitle = 'Order Preparing';
            elseif ($new_status === 'out_for_delivery') $actionTitle = 'Order Out for Delivery';
            elseif ($new_status === 'delivered') $actionTitle = 'Order Delivered';
            elseif ($new_status === 'completed') $actionTitle = 'Order Completed';

            logAdminAction($pdo, $admin_id, $admin_name, 'admin', $actionTitle, "Updated Order #$order_id status to " . strtoupper($new_status));
        }

        // Safely restore stock once if declined or cancelled
        if (in_array($new_status, ['declined', 'cancelled'], true) && !in_array($old_status, ['declined', 'cancelled'], true)) {
            restoreOrderInventorySafely(
                $pdo,
                $order_id,
                (string)($admin_name ?? 'Admin'),
                $new_status === 'declined' ? 'Order Declined Restoration' : 'Order Cancellation Restoration'
            );
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $_SESSION['app_modal'] = [
            'title' => 'Update Failed',
            'message' => 'Failed to update order status: ' . $e->getMessage(),
            'type' => 'danger'
        ];
    }

    header("Location: orders.php");
    exit();
}

// SEND TO CASHIER LOGIC
if (isset($_POST['send_to_cashier'])) {
    $order_id = filter_var($_POST['order_id'] ?? 0, FILTER_VALIDATE_INT);
    
    // GUARD: Check if order has an active pending cancellation request
    $chk_cancel = $pdo->prepare("
        SELECT id FROM customer_requests 
        WHERE order_number = ? 
          AND LOWER(TRIM(request_type)) = 'cancel' 
          AND (LOWER(TRIM(status)) = 'pending' OR status IS NULL)
        LIMIT 1
    ");
    $chk_cancel->execute([(string)$order_id]);
    if ($chk_cancel->fetch()) {
        $_SESSION['app_modal'] = [
            'title' => 'Action Blocked',
            'message' => "Order #$order_id has an active pending Cancellation Request. Please approve or decline the cancellation request first.",
            'type' => 'warning'
        ];
        header("Location: orders.php");
        exit();
    }

    $stmt = $pdo->prepare("SELECT sent_to_cashier, status FROM orders WHERE id = ?");
    $stmt->execute([$order_id]);
    $order_data = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($order_data['sent_to_cashier'] == 1) {
        $_SESSION['app_modal'] = [
            'title' => 'Already Sent',
            'message' => 'This receipt has already been sent to the cashier.',
            'type' => 'info'
        ];
        header("Location: orders.php");
        exit();
    } elseif ($order_data['status'] == 'pending') {
        $_SESSION['app_modal'] = [
            'title' => 'Approval Required',
            'message' => 'Please approve the order first before sending it to the cashier.',
            'type' => 'warning'
        ];
        header("Location: orders.php");
        exit();
    } else {
        $stmtUpdate = $pdo->prepare("UPDATE orders SET sent_to_cashier = 1 WHERE id = ?");
        if($stmtUpdate->execute([$order_id])) {
            // I-log sa Audit Trail
            logAdminAction($pdo, $admin_id, $admin_name, 'admin', 'Sent to Cashier', "Sent Order #$order_id receipt to cashier");

            $_SESSION['app_modal'] = [
                'title' => 'Sent to Cashier',
                'message' => 'Receipt successfully sent to the cashier!',
                'type' => 'success'
            ];
            header("Location: orders.php");
            exit();
        }
    }
}

ensureCancellationSchema($pdo);

// Fetch orders via PDO
$orders_result = $pdo->query("SELECT * FROM orders ORDER BY id DESC");

// Fetch active pending cancellation requests from customer_requests
$pendingCancellations = [];
try {
    $cancel_stmt = $pdo->query("
        SELECT id, order_number, reason, details 
        FROM customer_requests 
        WHERE LOWER(TRIM(request_type)) = 'cancel' 
          AND (LOWER(TRIM(status)) = 'pending' OR status IS NULL)
    ");
    while ($cRow = $cancel_stmt->fetch(PDO::FETCH_ASSOC)) {
        $cOid = (int) $cRow['order_number'];
        if ($cOid > 0) {
            $pendingCancellations[$cOid] = $cRow;
        }
    }
} catch (Throwable $e) {
    error_log("Failed to load pending cancellations: " . $e->getMessage());
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Orders | Admin</title>
    <link rel="icon" type="image/png" href="../assets/favicon.png?v=20261129">
    <link rel="shortcut icon" type="image/png" href="../assets/favicon.png?v=20261129">
    <link rel="apple-touch-icon" href="../assets/favicon.png?v=20261129">
    <script src="../assets/js/receipt_datetime.js?v=20261129"></script>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">
    
    <!-- Tesseract.js OCR Engine for Admin Refund Receipt Scan -->
    <script src="https://cdn.jsdelivr.net/npm/tesseract.js@5/dist/tesseract.min.js"></script>

<style>
body{
    background:#f4f6f9;
    margin:0;
    overflow-x:hidden;
}

.sidebar{
    position:fixed;
    top:0;
    left:0;
    width:260px;
    height:100vh;
    background:#001f4d;
    padding:20px;
    overflow-y:auto;
    z-index:1040;
    display:flex;
    flex-direction:column;
    transition: transform 0.3s ease;
}

.sidebar h2{
    color:white;
    text-align:center;
    font-weight:bold;
    margin-bottom:40px;
    line-height:1.3;
    font-size: 1.5rem;
}

.sidebar a{
    color:white;
    text-decoration:none;
    padding:12px 14px;
    border-radius:8px;
    margin-bottom:8px;
    transition:0.3s;
    font-size:15px;
    display:block;
    font-weight: 500;
}

.sidebar a i{
    margin-right:8px;
}

.sidebar a:hover{
    background:#0d6efd;
    padding-left:20px;
}

.sidebar .active{
    background:#0d6efd;
}

.logout-section{
    margin-top:auto;
    padding-top:15px;
    border-top:1px solid rgba(255,255,255,0.2);
}

.main-content{
    margin-left:260px;
    padding:25px;
    min-height:100vh;
    transition: margin 0.3s ease;
}

.table-responsive{
    border-radius:12px;
}

.thermal-preview{
    width:80mm;
    margin:auto;
    padding:10px;
    background:#fff;
    font-family:'Courier New', Courier, monospace;
    border:1px solid #eee;
    color:#000;
}

.line{
    border-top:1px dashed #000;
    margin:10px 0;
}

.sidebar::-webkit-scrollbar{
    width:5px;
}

.sidebar::-webkit-scrollbar-thumb{
    background:#0d6efd;
    border-radius:10px;
}

@media (max-width: 991.98px) {
    .sidebar {
        transform: translateX(-100%);
        width: 260px;
    }
    .sidebar.show {
        transform: translateX(0);
    }
    .main-content {
        margin-left: 0;
        padding: 15px;
    }
}
</style>
</head>

<body>

<nav class="navbar navbar-dark bg-dark d-lg-none px-3">
    <span class="navbar-brand fw-bold fs-6"><i class="bi bi-receipt"></i> Orders Management</span>
    <button class="btn btn-outline-light btn-sm" type="button" id="sidebarToggle">
        <i class="bi bi-list fs-4"></i>
    </button>
</nav>

<div class="sidebar" id="appSidebar">
    <h2>Admin<br>Dashboard</h2>

    <a href="dashboard.php"><i class="bi bi-grid"></i> Dashboard</a>
    <a href="products.php"><i class="bi bi-box-seam"></i> Inventory</a>
    <a href="orders.php" class="active"><i class="bi bi-receipt"></i> Orders</a>
    <a href="ItemsRequest.php" class="d-flex justify-content-between align-items-center">
        <span><i class="bi bi-arrow-return-left"></i> Customer Service request</span>
        <?php if (!empty($pendingCancellations)): ?>
            <span class="badge bg-danger rounded-pill"><?php echo count($pendingCancellations); ?></span>
        <?php endif; ?>
    </a>
    <a href="damageItems.php"><i class="bi bi-exclamation-triangle"></i> Damaged Items</a>
    <a href="profile.php" class="sidebar-link"><i class="bi bi-person-badge"></i> My Profile</a>

    <div class="logout-section">
        <a href="../logout.php" class="text-danger" onclick="return appConfirmLink(event, this, 'Are you sure you want to log out?', { title: 'Log Out', confirmText: 'Yes, Log Out', variant: 'danger' })">
            <i class="bi bi-box-arrow-right"></i> Logout
        </a>
    </div>
</div>

<div class="main-content">

    <div class="d-flex justify-content-between mb-3 shadow-sm p-3 bg-white rounded align-items-center">
        <h4 class="mb-0 fs-5 fw-bold text-dark">📦 Orders Management</h4>
    </div>

    <div class="table-responsive bg-white p-3 rounded shadow-sm">
        <table class="table table-hover align-middle">
            <thead class="table-light">
                <tr>
                    <th class="text-center">Order ID</th>
                    <th class="text-center">Customer</th>
                    <th class="text-center">Total Amount</th>
                    <th class="text-center">Status</th>
                    <th class="text-center">Date</th> 
                    <th class="text-center">Customer Info</th>
                    <th class="text-center">Action</th>
                    <th class="text-center">Emailer</th>
                </tr>
            </thead>
            <tbody>
                <?php while($row = $orders_result->fetch(PDO::FETCH_ASSOC)): 
                    $row['proof_of_payment_resolved'] = !empty($row['proof_of_payment']) ? getProductImageSrc($row['proof_of_payment']) : '';
                    $row['refund_receipt_resolved'] = !empty($row['refund_receipt']) ? getProductImageSrc($row['refund_receipt']) : '';
                    $oid = (int)$row['id'];
                    $hasPendingCancel = isset($pendingCancellations[$oid]);
                ?>
                <tr id="order-<?php echo $row['id']; ?>">
                    <td class="text-center">#<?php echo $row['id']; ?></td>
                    <td class="text-center"><strong><?php echo htmlspecialchars($row['fullname']); ?></strong></td>
                    
                    <td class="text-center">
                        <div class="fw-bold">₱<?php echo number_format($row['total_amount'], 2); ?></div>
                        <a href="javascript:void(0)" class="small text-primary text-decoration-none" onclick='viewReceipt(<?php echo json_encode($row); ?>)'>
                            <i class="bi bi-receipt"></i> View Receipt
                        </a>
                    </td>
                    <td class="text-center">
                        <span class="badge <?php 
                            $st = strtolower($row['status']);
                            if ($st == 'pending') {
                                echo 'bg-warning text-dark';
                            } elseif ($st == 'completed') {
                                echo 'bg-success';
                            } elseif ($st == 'declined' || $st == 'cancelled') {
                                echo 'bg-danger';
                            } elseif ($st == 'delivered') {
                                echo 'bg-primary';
                            } else {
                                echo 'bg-info';
                            }
                        ?>">
                            <?php echo strtoupper($row['status']); ?>
                        </span>
                    </td>
                    <td class="text-center small text-muted">
                        <?php echo date('M d, Y', strtotime($row['order_date'])); ?>
                    </td>
                    <td class="text-center">
                        <button type="button" class="btn btn-sm btn-outline-primary" onclick='viewCustomer(<?php echo json_encode($row); ?>)'>
                            <i class="bi bi-person-lines-fill"></i> Details
                        </button>
                    </td>
                    <td class="text-center"> 
                        <?php if ($hasPendingCancel && !in_array(strtolower((string)$row['status']), ['cancelled', 'declined', 'completed'], true)): ?>
                            <div class="d-flex flex-column align-items-center gap-1">
                                <span class="badge bg-warning text-dark border border-warning-subtle">
                                    <i class="bi bi-shield-lock-fill me-1"></i> Pending Cancellation Request
                                </span>
                                <div class="d-flex gap-1">
                                    <button type="button" class="btn btn-secondary btn-sm disabled" aria-disabled="true"
                                        title="This order has a pending cancellation request. Please approve or decline the cancellation request before proceeding with any order status updates."
                                        onclick="return interceptPendingCancel(event, <?php echo $oid; ?>);">
                                        Status Locked
                                    </button>
                                </div>
                                <a href="ItemsRequest.php#cancel-pane" class="small text-danger fw-semibold text-decoration-none">
                                    Review in Requests
                                </a>
                            </div>
                        <?php elseif($row['status'] == 'pending'): ?>
                            <form method="POST" class="d-inline">
                                <input type="hidden" name="order_id" value="<?php echo $row['id']; ?>">
                                <button type="submit" name="status" value="approved" class="btn btn-success btn-sm mb-1"
                                    <?php if ($hasPendingCancel): ?>
                                        onclick="return interceptPendingCancel(event, <?php echo $oid; ?>);"
                                    <?php endif; ?>>
                                    Approve
                                </button>
                                <input type="hidden" name="update_status" value="1">
                            </form>
                            <button type="button" class="btn btn-sm btn-danger mb-1" 
                                <?php if ($hasPendingCancel): ?>
                                    onclick="return interceptPendingCancel(event, <?php echo $oid; ?>);"
                                <?php else: ?>
                                    data-bs-toggle="modal" data-bs-target="#declineModal" onclick="openDeclineModal('<?php echo $row['id']; ?>', '<?php echo strtoupper(trim($row['payment_method'] ?? 'COD')); ?>')"
                                <?php endif; ?>>
                                Decline
                            </button>
                        
                        <?php else: ?>
                            <form method="POST">
                                <input type="hidden" name="order_id" value="<?php echo $row['id']; ?>">
                                
                                <?php if($row['status'] == 'approved'): ?>
                                    <button type="submit" name="status" value="preparing" class="btn btn-info btn-sm text-white"
                                        <?php if ($hasPendingCancel): ?>
                                            onclick="return interceptPendingCancel(event, <?php echo $oid; ?>);"
                                        <?php endif; ?>>
                                         Mark as Preparing
                                    </button>
                                
                                <?php elseif($row['status'] == 'preparing'): ?>
                                    <button type="submit" name="status" value="out_for_delivery" class="btn btn-warning btn-sm"
                                        <?php if ($hasPendingCancel): ?>
                                            onclick="return interceptPendingCancel(event, <?php echo $oid; ?>);"
                                        <?php endif; ?>>
                                       Mark as Out for Delivery
                                    </button>
                                
                                <?php elseif($row['status'] == 'out_for_delivery'): ?>
                                    <button type="submit" name="status" value="delivered" class="btn btn-primary btn-sm"
                                        <?php if ($hasPendingCancel): ?>
                                            onclick="return interceptPendingCancel(event, <?php echo $oid; ?>);"
                                        <?php endif; ?>>
                                        <i class="bi bi-box-seam me-1"></i> Mark as Delivered
                                    </button>

                                <?php elseif($row['status'] == 'delivered'): ?>
                                    <span class="badge bg-primary mb-1"><i class="bi bi-box-seam me-1"></i> Delivered</span>
                                    <div class="small text-muted" style="font-size:11px;">Waiting for Customer Confirmation</div>

                                <?php elseif($row['status'] == 'declined'): ?>
                                    <span class="badge bg-danger mb-1">Order Declined</span>
                                    <?php 
                                    $pm = strtoupper(trim($row['payment_method'] ?? 'COD'));
                                    $isEwallet = ($pm === 'GCASH' || $pm === 'MAYA');
                                    ?>
                                    <?php if($isEwallet && !empty($row['refund_receipt_resolved'])): ?>
                                        <br><a href="<?php echo htmlspecialchars($row['refund_receipt_resolved']); ?>" target="_blank" class="small text-success fw-bold">
                                            <i class="bi bi-image"></i> View Refund Proof
                                        </a>
                                    <?php endif; ?>

                                <?php elseif($row['status'] == 'cancelled'): ?>
                                    <span class="badge bg-danger mb-1">Order Cancelled</span>

                                <?php elseif($row['status'] == 'completed'): ?>
                                    <span class="text-success small fw-bold"><i class="bi bi-check-circle-fill me-1"></i> Order Completed</span>

                                <?php else: ?>
                                    <span class="text-muted small"><?php echo ucfirst($row['status']); ?></span>
                                <?php endif; ?>

                                <input type="hidden" name="update_status" value="1">
                            </form>
                        <?php endif; ?>
                    </td>
                    <td class="text-center">
                        <form method="POST">
                            <input type="hidden" name="order_id" value="<?php echo $row['id']; ?>">
                            <?php 
                            $alreadySent = (isset($row['email_status']) && $row['email_status'] == $row['status']);
                            $canSend = ($row['status'] != 'pending' && !$alreadySent);
                            ?>
                            <button type="submit" name="send_email_update" 
                                    class="btn btn-sm <?php echo $alreadySent ? 'btn-success' : 'btn-outline-dark'; ?>" 
                                    <?php echo $canSend ? '' : 'disabled'; ?>>
                                <i class="bi bi-envelope-at"></i> <?php echo $alreadySent ? 'Sent' : 'Send Email'; ?>
                            </button>
                        </form>
                    </td>
                </tr>
                <?php endwhile; ?>
            </tbody>
        </table>
    </div>
</div> 

<!-- RECEIPT MODAL -->
<div class="modal fade" id="receiptModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Order Details</h5>
            </div>
            <div class="modal-body bg-dark py-4">
                <div class="thermal-preview" id="receiptContent"></div>
            </div>
            <div class="modal-footer justify-content-between align-items-center">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                <div id="receiptCancelWarning" class="text-danger small fw-bold d-none">
                    <i class="bi bi-exclamation-octagon-fill me-1"></i> Locked: Pending Cancellation Request
                </div>
                <form method="POST" action="orders.php">
                    <input type="hidden" name="order_id" id="modal_order_id">
                    <button type="submit" name="send_to_cashier" id="btnSendToCashier" class="btn btn-warning">
                        Send to Cashier
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- CANCELLATION REQUEST NOTIFICATION MODAL -->
<div class="modal fade" id="cancelWarningModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <div class="modal-header bg-danger text-white">
                <h5 class="modal-title fw-bold">
                    <i class="bi bi-exclamation-triangle-fill me-2"></i> Pending Cancellation Request
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4 text-start">
                <div class="alert alert-danger d-flex align-items-center mb-3">
                    <i class="bi bi-shield-lock-fill fs-2 me-3 text-danger"></i>
                    <div>
                        <strong class="d-block text-danger" id="warnOrderTitle">Order Status Update Blocked</strong>
                        <span class="small text-dark" id="warnOrderSubtitle">This order has a pending cancellation request in Customer Service Requests.</span>
                    </div>
                </div>
                <div class="card bg-light border p-3 mb-3">
                    <div class="small text-muted mb-1 fw-semibold">Customer's Stated Reason:</div>
                    <div class="fw-bold text-dark" id="warnOrderReason">---</div>
                </div>
                <div class="alert alert-warning small mb-0">
                    <i class="bi bi-info-circle-fill me-1"></i> You must first <strong>approve or decline</strong> the cancellation request under <strong>Customer Service Request (Items Request)</strong> before you can update the order status in the Orders module.
                </div>
            </div>
            <div class="modal-footer bg-light d-flex justify-content-between">
                <button type="button" class="btn btn-secondary btn-sm px-3" data-bs-dismiss="modal">Close</button>
                <a href="ItemsRequest.php" class="btn btn-danger btn-sm px-3 fw-semibold shadow-sm">
                    <i class="bi bi-arrow-right-circle me-1"></i> Customer Service Request
                </a>
            </div>
        </div>
    </div>
</div>

<!-- DECLINE REASON & REFUND MODAL WITH OCR -->
<div class="modal fade" id="declineModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="POST" action="orders.php" enctype="multipart/form-data">
                <div class="modal-header bg-danger text-white">
                    <h5 class="modal-title">Decline Order</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body text-start">
                    <input type="hidden" name="order_id" id="decline_order_id">
                    <input type="hidden" name="status" value="declined">
                    <input type="hidden" name="update_status" value="1">
                    
                    <div class="mb-3">
                        <label class="form-label fw-bold small">Reason for Declining / Additional Comment</label>
                        <textarea name="decline_reason" class="form-control" rows="3" placeholder="Please provide the reason for declining the order." required></textarea>
                    </div>

                    <div id="ewalletRefundFields" style="display: none;" class="border-top pt-3 mt-3">
                        <div class="alert alert-warning py-2 small mb-3">
                            <i class="bi bi-info-circle-fill"></i> The mode of payment is <strong id="paymentMethodLabel"></strong>. Please provide the refund details.
                        </div>

                        <div id="ocr_status" class="alert alert-info py-2 d-none small">
                            <span id="ocr_status_text">Scanning receipt via OCR...</span>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label fw-bold small">Refund Reference Number (Auto-detected via OCR or Manual)</label>
                            <input type="text" class="form-control" name="refund_reference" id="refundReferenceInput" placeholder="Reference Number" required>
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-bold small">Upload Receipt Photo (GCash/Maya)</label>
                            <input type="file" class="form-control" name="refund_receipt" id="refundReceiptInput" accept=".jpg,.jpeg,.png,.webp" onchange="processRefundOCR(this)" required>
                        </div>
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

<!-- CUSTOMER MODAL (VIEW DETAILS) -->
<div class="modal fade" id="customerModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title">Customer Information & Payment Details</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <div class="row mb-3">
                    <div class="col-6">
                        <label class="text-muted small fw-bold text-uppercase">Name</label>
                        <p id="c-name" class="fw-bold fs-5 mb-0"></p>
                    </div>
                    <div class="col-6">
                        <label class="text-muted small fw-bold text-uppercase">Surname</label>
                        <p id="c-surname" class="fw-bold fs-5 mb-0"></p>
                    </div>
                </div>

                <div class="row mb-3">
                    <div class="col-6">
                        <label class="text-muted small fw-bold text-uppercase">Contact Number</label>
                        <p id="c-phone" class="mb-0"></p>
                    </div>
                    <div class="col-6">
                        <label class="text-muted small fw-bold text-uppercase">Email Address</label>
                        <p id="c-email" class="mb-0"></p>
                    </div>
                </div>
                <hr>
                 <div class="row mb-3">
                    <div class="col-6">
                        <label class="text-muted small fw-bold text-uppercase">Delivery Address</label>
                        <p id="c-address" class="mb-0"></p>
                    </div>
                    <div class="col-6">
                        <label class="text-muted small fw-bold text-uppercase">Landmark</label>
                        <p id="c-landmark" class="mb-0"></p>
                    </div>
                </div>
                
                <div class="bg-light p-3 border-start border-primary border-4 rounded mb-3 text-start">
                    <label class="text-muted small fw-bold text-uppercase d-block mb-2">Customer Proof of Payment</label>
                    <div id="proof-container"></div>
                </div>

                <div id="refund-proof-section" class="bg-light p-3 border-start border-danger border-4 rounded text-start d-none">
                    <label class="text-muted small fw-bold text-uppercase d-block mb-2">Admin Refund Proof</label>
                    <div id="refund-proof-container"></div>
                </div>

            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-secondary w-100" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<script>
function openDeclineModal(orderId, paymentMethod) {
    document.getElementById('decline_order_id').value = orderId;
    
    const ewalletFields = document.getElementById('ewalletRefundFields');
    const paymentMethodLabel = document.getElementById('paymentMethodLabel');
    const refInput = document.getElementById('refundReferenceInput');
    const receiptInput = document.getElementById('refundReceiptInput');
    const statusBox = document.getElementById('ocr_status');

    if (statusBox) statusBox.classList.add('d-none');
    refInput.value = '';

    if (paymentMethod === 'GCASH' || paymentMethod === 'MAYA') {
        ewalletFields.style.display = 'block';
        paymentMethodLabel.innerText = paymentMethod;
        refInput.setAttribute('required', 'required');
        receiptInput.setAttribute('required', 'required');
    } else {
        ewalletFields.style.display = 'none';
        refInput.removeAttribute('required');
        receiptInput.removeAttribute('required');
    }
}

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

async function processRefundOCR(fileInput) {
    const file = fileInput.files[0];
    if (!file) return;

    const statusBox = document.getElementById('ocr_status');
    const statusText = document.getElementById('ocr_status_text');
    const refInput = document.getElementById('refundReferenceInput');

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

function resolveImageSrc(path) {
    if (!path) return '';
    let proofPath = path.trim();
    
    if (proofPath.startsWith('data:image/')) return proofPath;
    
    let fileId = '';
    if (proofPath.includes('drive.google.com') || proofPath.includes('id=')) {
        let match = proofPath.match(/[?&]id=([a-zA-Z0-9_-]+)/);
        if (match && match[1]) fileId = match[1];
    } else if (/^[A-Za-z0-9_-]{20,}$/.test(proofPath) && !proofPath.includes('/')) {
        fileId = proofPath;
    }

    if (fileId) return '../drive-image.php?id=' + encodeURIComponent(fileId);
    if (proofPath.startsWith('http://') || proofPath.startsWith('https://')) return proofPath;
    if (proofPath.startsWith('../')) return proofPath;
    return '../' + proofPath.replace(/^\/+/, '');
}

function viewCustomer(data) {
    document.getElementById('c-name').innerText = data.fullname;
    document.getElementById('c-surname').innerText = data.surname;
    document.getElementById('c-phone').innerText = data.contact_number;
    document.getElementById('c-email').innerText = data.email;
    document.getElementById('c-address').innerText = data.full_address;
    document.getElementById('c-landmark').innerText = data.landmark ? data.landmark : "No specific landmark provided.";
    
    const proofContainer = document.getElementById('proof-container');
    const refundContainer = document.getElementById('refund-proof-container');
    const refundSection = document.getElementById('refund-proof-section');

    let currentMOP = data.payment_method ? data.payment_method.toUpperCase() : "COD";
    let htmlContent = "";
    if (currentMOP === "GCASH" || currentMOP === "MAYA") {
        let referenceNumber = data.ref_no ? data.ref_no : "Not Provided";
        let paymentScheme = data.payment_scheme ? data.payment_scheme : 'full_payment';
        let amountSent = data.paid_amount ? '₱' + parseFloat(data.paid_amount).toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2}) : "Not Provided";
        let receiptDateTime = data.receiptdt ? data.receiptdt : "Not Provided";
        let sentToRecipient = data.sent_to ? data.sent_to : "Not Provided";

        htmlContent += `
            <div class="alert alert-secondary py-2 px-3 mb-2 text-start small">
                <b>Mode of Payment:</b> <span class="badge bg-primary">${currentMOP}</span><br>
                <b>Sent To:</b> <span class="text-primary fw-bold">${sentToRecipient}</span><br>
                <b>Reference No:</b> <span class="text-danger fw-bold">${referenceNumber}</span><br>
                <b>Amount Sent:</b> <span class="text-danger fw-bold">${amountSent}</span><br>
                <b>Date & Time:</b> <span class="text-dark fw-bold">${receiptDateTime}</span><br>
                <b>Payment Type:</b> <span class="text-dark fw-bold">${paymentScheme}</span>
            </div>
        `;
    }

    let customerProofPath = data.proof_of_payment_resolved || data.proof_of_payment;
    if (customerProofPath && customerProofPath.trim() !== "" && currentMOP !== "COD") {
        let finalSrc = resolveImageSrc(customerProofPath);
        htmlContent += `
            <div class="text-center">
                <a href="${finalSrc}" target="_blank" title="Click to view full image">
                    <img src="${finalSrc}" class="img-thumbnail mt-1" style="max-height: 220px; width: auto; object-fit: contain; cursor: pointer; border: 2px solid #0d6efd;" onerror="this.onerror=null; this.src='../assets/images/no-image.png';">
                </a>
                <small class="text-muted d-block mt-1"><i class="bi bi-zoom-in"></i> Click image to open full resolution</small>
            </div>
        `;
    } else {
        htmlContent += `<span class="text-muted italic small">No online receipt attached (Cash on Delivery or no proof attached).</span>`;
    }
    proofContainer.innerHTML = htmlContent;

    let adminRefundPath = data.refund_receipt_resolved || data.refund_receipt;
    if ((data.status === 'declined' || data.status === 'cancelled') && adminRefundPath && adminRefundPath.trim() !== '') {
        let refundSrc = resolveImageSrc(adminRefundPath);
        let refundRef = data.refund_reference ? data.refund_reference : 'N/A';
        
        let refundHtml = `
            <div class="alert alert-warning py-2 px-3 mb-2 text-start small">
                <b>Refund Reference No:</b> <span class="text-danger fw-bold">${refundRef}</span><br>
                <b>Reason:</b> ${data.decline_reason ? data.decline_reason : 'None provided'}
            </div>
            <div class="text-center">
                <a href="${refundSrc}" target="_blank" title="Click to view full refund proof">
                    <img src="${refundSrc}" class="img-thumbnail mt-1" style="max-height: 220px; width: auto; object-fit: contain; cursor: pointer; border: 2px solid #dc3545;" onerror="this.onerror=null; this.src='../assets/images/no-image.png';">
                </a>
                <small class="text-muted d-block mt-1"><i class="bi bi-zoom-in"></i> Click image to open full resolution</small>
            </div>
        `;
        refundContainer.innerHTML = refundHtml;
        refundSection.classList.remove('d-none');
    } else {
        refundSection.classList.add('d-none');
        refundContainer.innerHTML = '';
    }

    var myModal = new bootstrap.Modal(document.getElementById('customerModal'));
    myModal.show();
}

function viewReceipt(data) {
    document.getElementById('modal_order_id').value = data.id;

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
                <td>${item.name} (x${qty})</td>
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
            <div class="text-muted small">Cash on Delivery (Pay upon delivery)</div>
        `;
    } else if (totalAmt >= 5000 && paymentScheme.includes('50')) {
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
    } else if (paymentMethodName === 'GCASH' || paymentMethodName === 'MAYA') {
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
            paymentBreakdownHtml += `<div class="small text-muted">Reference No: ${refNoField}</div>`;
        }
    } else {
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

        <div class="text-start small"><b>Mode of Payment:</b> ${paymentMethodName}</div>

        <div class="text-center mt-2">
            <small class="fw-bold">STATUS: ${orderStatus}</small>
        </div>
    `;

    document.getElementById('receiptContent').innerHTML = fullReceiptHtml;

    // Check if this order has an active pending cancellation request
    const pendingCancelIds = <?php echo json_encode(array_keys($pendingCancellations)); ?>;
    const isCancelPending = pendingCancelIds.includes(Number(data.id));
    const btnCashier = document.getElementById('btnSendToCashier');
    const warnCashier = document.getElementById('receiptCancelWarning');

    if (btnCashier) {
        if (isCancelPending) {
            btnCashier.classList.add('d-none');
            btnCashier.disabled = true;
            if (warnCashier) warnCashier.classList.remove('d-none');
        } else {
            btnCashier.classList.remove('d-none');
            btnCashier.disabled = false;
            if (warnCashier) warnCashier.classList.add('d-none');
        }
    }

    let receiptModal = new bootstrap.Modal(document.getElementById('receiptModal'));
    receiptModal.show();
    document.activeElement.blur();
}

const pendingCancellationMap = <?php echo json_encode($pendingCancellations, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;

function interceptPendingCancel(event, orderId) {
    if (event) {
        event.preventDefault();
        event.stopPropagation();
    }
    
    const cancelInfo = (pendingCancellationMap && pendingCancellationMap[orderId]) ? pendingCancellationMap[orderId] : {};
    const reason = cancelInfo.reason || 'Customer submitted a cancellation request for this order.';
    
    const titleEl = document.getElementById('warnOrderTitle');
    const textEl = document.getElementById('warnOrderText');
    const reasonEl = document.getElementById('warnOrderReason');
    
    if (titleEl) titleEl.textContent = `Order #${orderId} - Pending Cancellation Request`;
    if (reasonEl) reasonEl.textContent = reason;
    if (textEl) {
        textEl.innerHTML = `This order has a pending cancellation request. Please approve or decline the cancellation request before proceeding with any order status updates.`;
    }
    
    const modalEl = document.getElementById('cancelWarningModal');
    if (modalEl && typeof bootstrap !== 'undefined') {
        const modal = new bootstrap.Modal(modalEl);
        modal.show();
    } else {
        showAppAlert(`Notice: Order #${orderId} has a pending cancellation request in Customer Service Request.\n\nYou must approve or decline the cancellation request before updating the order status.`, {
            title: 'Action Blocked',
            type: 'warning',
            onClose: function() {
                window.location.href = 'ItemsRequest.php';
            }
        });
    }
    
    return false;
}

document.addEventListener("DOMContentLoaded", function() {
    const sidebarToggle = document.getElementById('sidebarToggle');
    const appSidebar = document.getElementById('appSidebar');
    if(sidebarToggle && appSidebar) {
        sidebarToggle.addEventListener('click', function() {
            appSidebar.classList.toggle('show');
        });
        
        document.addEventListener('click', function(event) {
            if (window.innerWidth < 992) {
                if (!appSidebar.contains(event.target) && !sidebarToggle.contains(event.target)) {
                    appSidebar.classList.remove('show');
                }
            }
        });
    }
});

if ('scrollRestoration' in history) {
    history.scrollRestoration = 'manual';
}

(function preserveAdminOrdersScroll() {
    const KEY_Y = 'adminOrdersScrollY';
    const KEY_X = 'adminOrdersScrollX';
    const KEY_TBL_X = 'adminOrdersTableScrollX';
    const KEY_TS = 'adminOrdersScrollTs';

    function saveScrollPosition() {
        try {
            sessionStorage.setItem(KEY_Y, String(window.scrollY || window.pageYOffset || 0));
            sessionStorage.setItem(KEY_X, String(window.scrollX || window.pageXOffset || 0));
            const tblWrap = document.querySelector('.main-content .table-responsive');
            sessionStorage.setItem(KEY_TBL_X, String(tblWrap ? tblWrap.scrollLeft : 0));
            sessionStorage.setItem(KEY_TS, String(Date.now()));
        } catch (e) {}
    }

    function restoreScrollPosition() {
        try {
            const rawY = sessionStorage.getItem(KEY_Y);
            const rawTs = parseInt(sessionStorage.getItem(KEY_TS) || '0', 10);
            if (rawY === null || !rawTs || (Date.now() - rawTs) > 30000) {
                return;
            }
            const y = parseFloat(rawY) || 0;
            const x = parseFloat(sessionStorage.getItem(KEY_X) || '0') || 0;
            const tblX = parseFloat(sessionStorage.getItem(KEY_TBL_X) || '0') || 0;

            sessionStorage.removeItem(KEY_Y);
            sessionStorage.removeItem(KEY_X);
            sessionStorage.removeItem(KEY_TBL_X);
            sessionStorage.removeItem(KEY_TS);

            window.scrollTo({ top: y, left: x, behavior: 'instant' });
            const tblWrap = document.querySelector('.main-content .table-responsive');
            if (tblWrap && tblX > 0) {
                tblWrap.scrollLeft = tblX;
            }
            requestAnimationFrame(() => {
                window.scrollTo({ top: y, left: x, behavior: 'instant' });
                if (tblWrap && tblX > 0) {
                    tblWrap.scrollLeft = tblX;
                }
            });
        } catch (e) {}
    }

    document.addEventListener('submit', function(e) {
        const form = e.target;
        if (form && form.tagName === 'FORM') {
            saveScrollPosition();
        }
    }, true);

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', restoreScrollPosition);
    } else {
        restoreScrollPosition();
    }
})();
</script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<?php require_once __DIR__ . '/../includes/app_modal.php'; ?>
</body>
</html>