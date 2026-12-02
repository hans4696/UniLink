<?php
declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require_once __DIR__ . '/../PHPMailer/src/Exception.php';
require_once __DIR__ . '/../PHPMailer/src/PHPMailer.php';
require_once __DIR__ . '/../PHPMailer/src/SMTP.php';

/**
 * Creates a pre-configured PHPMailer instance using the verified UniLink SMTP settings.
 */
function create_mailer(): PHPMailer
{
    $mail = new PHPMailer(true);
    $mail->SMTPDebug = 0;
    $mail->isSMTP();
    $mail->Host       = 'smtp.gmail.com';
    $mail->SMTPAuth   = true;
    $mail->Username   = 'admin.unilinkum@gmail.com';
    $mail->Password   = 'ohbz ttya mjcq clrf';
    $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
    $mail->Port       = 587;
    $mail->CharSet    = 'UTF-8';
    $mail->setFrom('admin.unilinkum@gmail.com', 'UniLink · FCSIT UM');

    return $mail;
}

/**
 * Sends a 6-digit OTP verification email for registration or password reset.
 *
 * @return array{success: bool, error: ?string}
 */
function send_otp_email(string $recipientEmail, string $recipientName, string $otpCode, string $purpose): array
{
    $isRegister = ($purpose === 'REGISTER');
    $subject = $isRegister
        ? 'UniLink — Verify Your Campus Email'
        : 'UniLink — Password Reset Verification Code';

    $heading = $isRegister ? 'Verify your campus email' : 'Reset your password';
    $intro = $isRegister
        ? 'Use the 6-digit verification code below to activate your UniLink account.'
        : 'Use the 6-digit verification code below to reset your UniLink account password.';

    $safeName = htmlspecialchars($recipientName !== '' ? $recipientName : 'there', ENT_QUOTES, 'UTF-8');
    $safeOtp  = htmlspecialchars($otpCode, ENT_QUOTES, 'UTF-8');

    $htmlBody = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
</head>
<body style="margin:0;padding:32px 16px;background-color:#F8FAFC;font-family:'Google Sans',-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;color:#1E293B;">
  <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:480px;margin:0 auto;background:#FFFFFF;border:1px solid #E2E8F0;border-radius:16px;overflow:hidden;">
    <tr>
      <td style="padding:32px 32px 24px;">
        <div style="font-size:18px;font-weight:700;letter-spacing:-0.02em;color:#1E293B;margin-bottom:20px;">
          Uni<span style="color:#2563EB;">Link</span>
        </div>
        <h1 style="margin:0 0 10px;font-size:20px;font-weight:600;color:#1E293B;">{$heading}</h1>
        <p style="margin:0 0 24px;font-size:14px;line-height:1.6;color:#64748B;">
          Hi {$safeName},<br>{$intro}
        </p>
        <div style="background:#F8FAFC;border:1px solid #E2E8F0;border-radius:12px;padding:20px;text-align:center;margin-bottom:24px;">
          <div style="font-size:11px;font-weight:600;letter-spacing:0.08em;text-transform:uppercase;color:#64748B;margin-bottom:8px;">
            One-Time Verification Code
          </div>
          <div style="font-size:32px;font-weight:700;letter-spacing:0.22em;color:#2563EB;font-family:ui-monospace,SFMono-Regular,Menlo,monospace;">
            {$safeOtp}
          </div>
        </div>
        <p style="margin:0;font-size:13px;line-height:1.6;color:#64748B;">
          This code expires in <strong style="color:#1E293B;">5 minutes</strong>. If you did not request this, you can safely ignore this email.
        </p>
      </td>
    </tr>
    <tr>
      <td style="padding:16px 32px;background:#F8FAFC;border-top:1px solid #E2E8F0;font-size:12px;color:#64748B;">
        UniLink · Faculty of Computer Science &amp; Information Technology, Universiti Malaya
      </td>
    </tr>
  </table>
</body>
</html>
HTML;

    $altBody = "Hi {$recipientName},\n\n{$intro}\n\nYour verification code: {$otpCode}\n\nThis code expires in 5 minutes.\n\nUniLink · FCSIT Universiti Malaya";

    try {
        $mail = create_mailer();
        $mail->addAddress($recipientEmail, $recipientName);
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = $htmlBody;
        $mail->AltBody = $altBody;
        $mail->send();

        return ['success' => true, 'error' => null];
    } catch (Exception $e) {
        return ['success' => false, 'error' => $e->getMessage()];
    }
}

/**
 * Sends a temporary password email when an Admin activates an account or resets a password.
 *
 * @return array{success: bool, error: ?string}
 */
function send_temp_password_email(string $recipientEmail, string $recipientName, string $tempPassword, bool $isReset = true): array
{
    $subject = $isReset
        ? 'UniLink — Your Password Has Been Reset'
        : 'UniLink — Your Account Credentials';

    $heading = $isReset ? 'Temporary password issued' : 'Welcome to UniLink';
    $intro = $isReset
        ? 'An administrator has reset your UniLink password. Sign in with the temporary password below and update it immediately.'
        : 'An administrator has activated your UniLink account. Sign in with the temporary password below and update it upon login.';

    $safeName = htmlspecialchars($recipientName !== '' ? $recipientName : 'there', ENT_QUOTES, 'UTF-8');
    $safePass = htmlspecialchars($tempPassword, ENT_QUOTES, 'UTF-8');

    $htmlBody = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
</head>
<body style="margin:0;padding:32px 16px;background-color:#F8FAFC;font-family:'Google Sans',-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;color:#1E293B;">
  <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:480px;margin:0 auto;background:#FFFFFF;border:1px solid #E2E8F0;border-radius:16px;overflow:hidden;">
    <tr>
      <td style="padding:32px 32px 24px;">
        <div style="font-size:18px;font-weight:700;letter-spacing:-0.02em;color:#1E293B;margin-bottom:20px;">
          Uni<span style="color:#2563EB;">Link</span>
        </div>
        <h1 style="margin:0 0 10px;font-size:20px;font-weight:600;color:#1E293B;">{$heading}</h1>
        <p style="margin:0 0 24px;font-size:14px;line-height:1.6;color:#64748B;">
          Hi {$safeName},<br>{$intro}
        </p>
        <div style="background:#F8FAFC;border:1px solid #E2E8F0;border-radius:12px;padding:18px;text-align:center;margin-bottom:24px;">
          <div style="font-size:11px;font-weight:600;letter-spacing:0.08em;text-transform:uppercase;color:#64748B;margin-bottom:8px;">
            Temporary Password
          </div>
          <div style="font-size:22px;font-weight:700;letter-spacing:0.06em;color:#2563EB;font-family:ui-monospace,SFMono-Regular,Menlo,monospace;">
            {$safePass}
          </div>
        </div>
        <p style="margin:0;font-size:13px;line-height:1.6;color:#64748B;">
          For security, please change your password right after signing in.
        </p>
      </td>
    </tr>
    <tr>
      <td style="padding:16px 32px;background:#F8FAFC;border-top:1px solid #E2E8F0;font-size:12px;color:#64748B;">
        UniLink · Faculty of Computer Science &amp; Information Technology, Universiti Malaya
      </td>
    </tr>
  </table>
</body>
</html>
HTML;

    $altBody = "Hi {$recipientName},\n\n{$intro}\n\nTemporary Password: {$tempPassword}\n\nPlease change your password after signing in.\n\nUniLink · FCSIT Universiti Malaya";

    try {
        $mail = create_mailer();
        $mail->addAddress($recipientEmail, $recipientName);
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = $htmlBody;
        $mail->AltBody = $altBody;
        $mail->send();

        return ['success' => true, 'error' => null];
    } catch (Exception $e) {
        return ['success' => false, 'error' => $e->getMessage()];
    }
}
