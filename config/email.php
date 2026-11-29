<?php

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as PHPMailerException;

// Ensure composer autoloader and environment variables are loaded
if (file_exists(__DIR__ . '/../vendor/autoload.php')) {
    require_once __DIR__ . '/../vendor/autoload.php';
}

if (empty($_ENV['SMTP_USER']) && empty($_ENV['BREVO_API_KEY'])) {
    if (class_exists('Dotenv\Dotenv')) {
        $envFile = file_exists(dirname(__DIR__) . '/.env.php') && !file_exists(dirname(__DIR__) . '/.env') ? '.env.php' : '.env';
        try {
            $dotenv = Dotenv\Dotenv::createImmutable(dirname(__DIR__), $envFile);
            $dotenv->safeLoad();
        } catch (Throwable $e) {}
    }
}

/**
 * Sends system emails using multi-driver support:
 * 1. SMTP via PHPMailer (Primary - e.g. Gmail SMTP so rtaipancss@gmail.com & profile logo appear)
 * 2. Brevo API (Fallback)
 * 3. Resend API (Fallback)
 */
function sendSystemEmail(string $toEmail, string $toName, string $subject, string $htmlBody): array
{
    $toEmail = trim($toEmail);
    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return ['success' => false, 'error' => 'Invalid recipient email address: ' . htmlspecialchars($toEmail)];
    }

    $senderName = 'R. Taipan Hardware';
    $errors = [];

    $brevoKey = trim((string) ($_ENV['BREVO_API_KEY'] ?? (getenv('BREVO_API_KEY') ?: '')));
    $brevoSenderEmail = trim((string) ($_ENV['BREVO_SENDER_EMAIL'] ?? (getenv('BREVO_SENDER_EMAIL') ?: 'rtaipancss@gmail.com')));

    // 1. PRIMARY: PHPMailer SMTP (Gmail SMTP or custom SMTP)
    $smtpHost   = trim((string) ($_ENV['SMTP_HOST'] ?? (getenv('SMTP_HOST') ?: 'smtp.gmail.com')));
    $smtpUser   = trim((string) ($_ENV['SMTP_USER'] ?? (getenv('SMTP_USER') ?: '')));
    $smtpPass   = str_replace(' ', '', trim((string) ($_ENV['SMTP_PASS'] ?? (getenv('SMTP_PASS') ?: ''))));
    $smtpPort   = (int) ($_ENV['SMTP_PORT'] ?? (getenv('SMTP_PORT') ?: 587));
    $smtpSecure = strtolower(trim((string) ($_ENV['SMTP_SECURE'] ?? (getenv('SMTP_SECURE') ?: 'tls'))));
    $smtpFromEmail = trim((string) ($_ENV['SMTP_FROM_EMAIL'] ?? (getenv('SMTP_FROM_EMAIL') ?: '')));
    if ($smtpFromEmail === '') {
        $smtpFromEmail = filter_var($smtpUser, FILTER_VALIDATE_EMAIL)
            ? $smtpUser
            : (filter_var($brevoSenderEmail, FILTER_VALIDATE_EMAIL) ? $brevoSenderEmail : $smtpUser);
    }

    if (!empty($smtpHost) && !empty($smtpUser) && !empty($smtpPass)) {
        try {
            if (!class_exists('PHPMailer\PHPMailer\PHPMailer')) {
                if (file_exists(__DIR__ . '/../libs/src/PHPMailer.php')) {
                    require_once __DIR__ . '/../libs/src/Exception.php';
                    require_once __DIR__ . '/../libs/src/PHPMailer.php';
                    require_once __DIR__ . '/../libs/src/SMTP.php';
                }
            }

            if (class_exists('PHPMailer\PHPMailer\PHPMailer')) {
                $mail = new PHPMailer(true);
                $mail->isSMTP();
                $mail->Host       = $smtpHost;
                $mail->SMTPAuth   = true;
                $mail->Username   = $smtpUser;
                $mail->Password   = $smtpPass;
                $mail->Port       = $smtpPort;
                $mail->Timeout    = 8;

                if ($smtpSecure === 'ssl' || $smtpPort === 465) {
                    $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
                } else {
                    $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
                }

                $mail->setFrom($smtpFromEmail, $senderName);
                $mail->addAddress($toEmail, !empty($toName) ? $toName : $toEmail);
                $mail->isHTML(true);
                $mail->CharSet = 'UTF-8';
                $mail->Subject = $subject;
                $mail->Body    = $htmlBody;
                $mail->AltBody = strip_tags($htmlBody);

                if ($mail->send()) {
                    return ['success' => true, 'error' => ''];
                }
            }
        } catch (Throwable $e) {
            $errors[] = 'SMTP Error: ' . $e->getMessage();
            error_log('PHPMailer SMTP Error: ' . $e->getMessage());
        }
    }

    // 2. FALLBACK 1: Brevo API
    if (!empty($brevoKey)) {
        try {
            $url = 'https://api.brevo.com/v3/smtp/email';
            $data = [
                'sender' => [
                    'name'  => $senderName,
                    'email' => $brevoSenderEmail
                ],
                'to' => [
                    [
                        'email' => $toEmail,
                        'name'  => !empty($toName) ? $toName : $toEmail
                    ]
                ],
                'subject'     => $subject,
                'htmlContent' => $htmlBody
            ];

            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
            curl_setopt($ch, CURLOPT_TIMEOUT, 10);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'api-key: ' . $brevoKey,
                'Content-Type: application/json',
                'Accept: application/json'
            ]);

            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr  = curl_error($ch);
            curl_close($ch);

            if ($httpCode >= 200 && $httpCode < 300) {
                return ['success' => true, 'error' => ''];
            } else {
                $json = json_decode((string) $response, true);
                $msg = $json['message'] ?? ($curlErr ?: "Brevo HTTP $httpCode Error");
                $errors[] = 'Brevo Error: ' . $msg;
                error_log("Brevo API Error ($httpCode): " . $response);
            }
        } catch (Throwable $e) {
            $errors[] = 'Brevo Exception: ' . $e->getMessage();
        }
    }

    // 3. FALLBACK 2: Resend API
    $resendKey = $_ENV['RESEND_API_KEY'] ?? getenv('RESEND_API_KEY');
    if (!empty($resendKey)) {
        try {
            $url = 'https://api.resend.com/emails';
            $data = [
                'from'    => $senderName . ' <onboarding@resend.dev>',
                'to'      => [$toEmail],
                'subject' => $subject,
                'html'    => $htmlBody
            ];

            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
            curl_setopt($ch, CURLOPT_TIMEOUT, 10);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Authorization: Bearer ' . $resendKey,
                'Content-Type: application/json'
            ]);

            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($httpCode >= 200 && $httpCode < 300) {
                return ['success' => true, 'error' => ''];
            } else {
                $json = json_decode((string) $response, true);
                $msg = $json['message'] ?? "Resend HTTP $httpCode Error";
                $errors[] = 'Resend Error: ' . $msg;
            }
        } catch (Throwable $e) {
            $errors[] = 'Resend Exception: ' . $e->getMessage();
        }
    }

    $finalError = !empty($errors) ? implode(' | ', $errors) : 'No mail providers configured.';
    return ['success' => false, 'error' => $finalError];
}

/**
 * Sends a registration confirmation email when a customer creates a new account.
 */
function sendCustomerRegistrationConfirmationEmail(
    string $toEmail,
    string $fullName,
    string $username,
    string $authMethod = 'Email Registration'
): array {
    $safeName = htmlspecialchars($fullName !== '' ? $fullName : $username, ENT_QUOTES, 'UTF-8');
    $safeUsername = htmlspecialchars($username, ENT_QUOTES, 'UTF-8');
    $safeEmail = htmlspecialchars($toEmail, ENT_QUOTES, 'UTF-8');
    $safeMethod = htmlspecialchars($authMethod, ENT_QUOTES, 'UTF-8');
    $year = date('Y');

    $subject = 'Account Registered - R. Taipan Hardware';
    $htmlBody = "
        <div style='font-family:Arial,sans-serif;max-width:580px;margin:auto;padding:24px;border:1px solid #e2e8f0;border-radius:14px;background:#ffffff;'>
            <div style='text-align:center;margin-bottom:20px;'>
                <h2 style='color:#051c3c;margin:0 0 6px;'>Welcome to R. Taipan Hardware!</h2>
                <p style='color:#16a34a;font-size:14px;font-weight:bold;margin:0;'>Account Registration Confirmed</p>
            </div>
            <p style='color:#334155;font-size:15px;'>Hello <strong>{$safeName}</strong>,</p>
            <p style='color:#334155;font-size:14px;line-height:1.6;'>
                Your customer account has been successfully created and is now officially registered in the <strong>R. Taipan Hardware</strong> system.
            </p>
            <div style='background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:16px;margin:20px 0;'>
                <p style='margin:0 0 8px;color:#051c3c;font-size:14px;font-weight:bold;'>Account Summary</p>
                <p style='margin:4px 0;color:#334155;font-size:13px;'><strong>Full Name:</strong> {$safeName}</p>
                <p style='margin:4px 0;color:#334155;font-size:13px;'><strong>Username:</strong> {$safeUsername}</p>
                <p style='margin:4px 0;color:#334155;font-size:13px;'><strong>Email:</strong> {$safeEmail}</p>
                <p style='margin:4px 0;color:#334155;font-size:13px;'><strong>Sign-Up Method:</strong> {$safeMethod}</p>
                <p style='margin:4px 0;color:#16a34a;font-size:13px;'><strong>Status:</strong> Registered &amp; Active</p>
            </div>
            <p style='color:#334155;font-size:14px;line-height:1.6;'>
                You can now log in anytime to browse hardware supplies, add items to your cart, and track your orders online.
            </p>
            <hr style='border:none;border-top:1px solid #e2e8f0;margin:20px 0;'>
            <p style='color:#94a3b8;font-size:12px;margin:0;text-align:center;'>&copy; {$year} R. Taipan Hardware. All rights reserved.</p>
        </div>
    ";

    return sendSystemEmail($toEmail, $fullName !== '' ? $fullName : $username, $subject, $htmlBody);
}
