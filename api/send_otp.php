<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/mailer.php';
require_once __DIR__ . '/../includes/session.php';

start_secure_session();
$body = get_json_input();
require_post_and_csrf($body);

$email   = trim((string) ($body['email'] ?? ''));
$purpose = strtoupper(trim((string) ($body['purpose'] ?? '')));

if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    json_response([
        'success' => false,
        'field'   => 'email',
        'message' => 'Please enter a valid campus email address.',
    ], 422);
}

if (!in_array($purpose, ['REGISTER', 'FORGOT_PASSWORD'], true)) {
    json_response([
        'success' => false,
        'message' => 'Invalid verification purpose.',
    ], 400);
}

try {
    $conn = get_db();

    $stmt = $conn->prepare("
        SELECT
            a.Account_ID,
            a.Email,
            a.UserRole,
            a.IsRegistered,
            a.AccountStatus,
            s.StudentName,
            t.TutorName
        FROM ACCOUNT a
        LEFT JOIN STUDENT s ON s.Account_ID = a.Account_ID
        LEFT JOIN TUTOR t ON t.Account_ID = a.Account_ID
        WHERE LOWER(a.Email) = LOWER(?)
        LIMIT 1
    ");
    $stmt->bind_param('s', $email);
    $stmt->execute();
    $account = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($account && ($account['UserRole'] ?? '') === 'ADMIN') {
        json_response([
            'success' => false,
            'field'   => 'email',
            'message' => 'Administrator accounts cannot use self-registration or OTP reset here.',
        ], 403);
    }

    if ($account && ($account['AccountStatus'] ?? 'ACTIVE') === 'INACTIVE') {
        json_response([
            'success' => false,
            'field'   => 'email',
            'message' => 'This account has been deactivated. Please contact the administrator.',
        ], 403);
    }

    if ($purpose === 'REGISTER') {
        if (!$account) {
            json_response([
                'success' => false,
                'field'   => 'email',
                'message' => 'This email is not found in our pre-inserted campus records.',
            ], 404);
        }
        if ((int) $account['IsRegistered'] === 1) {
            json_response([
                'success' => false,
                'field'   => 'email',
                'message' => 'This account is already registered. Please sign in instead.',
            ], 409);
        }
    } else {
        if (!$account) {
            json_response([
                'success' => false,
                'field'   => 'email',
                'message' => 'No registered account was found with this email address.',
            ], 404);
        }
        if ((int) $account['IsRegistered'] === 0) {
            json_response([
                'success' => false,
                'field'   => 'email',
                'message' => 'This account is not activated yet. Please register your account first.',
            ], 403);
        }
    }

    $canonicalEmail = (string) $account['Email'];
    $recipientName  = (string) ($account['StudentName'] ?? $account['TutorName'] ?? '');

    // Invalidate any previous unused OTPs for this email & purpose
    $invStmt = $conn->prepare("
        UPDATE OTP_VERIFICATION
        SET IsUsed = 1
        WHERE LOWER(Email) = LOWER(?) AND Purpose = ? AND IsUsed = 0
    ");
    $invStmt->bind_param('ss', $canonicalEmail, $purpose);
    $invStmt->execute();
    $invStmt->close();

    // Generate 6-digit OTP valid for 5 minutes (computed in MySQL NOW() for timezone consistency)
    $otpCode = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $otpId   = generate_uuid();

    $insStmt = $conn->prepare("
        INSERT INTO OTP_VERIFICATION (OTP_ID, Account_ID, Email, OTPCode, Purpose, ExpiresAt, IsUsed)
        VALUES (?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 5 MINUTE), 0)
    ");
    $insStmt->bind_param('sssss', $otpId, $account['Account_ID'], $canonicalEmail, $otpCode, $purpose);
    $insStmt->execute();
    $insStmt->close();

    $mailResult = send_otp_email($canonicalEmail, $recipientName, $otpCode, $purpose);
    if (!$mailResult['success']) {
        // Mark the newly inserted OTP unused -> used so it cannot linger if email failed
        $cleanupStmt = $conn->prepare("UPDATE OTP_VERIFICATION SET IsUsed = 1 WHERE OTP_ID = ?");
        $cleanupStmt->bind_param('s', $otpId);
        $cleanupStmt->execute();
        $cleanupStmt->close();

        json_response([
            'success' => false,
            'message' => 'Could not send verification email right now. Please try again shortly.',
        ], 500);
    }

    if ($purpose === 'REGISTER') {
        $_SESSION['register'] = [
            'pending_email'     => $canonicalEmail,
            'otp_verified'      => false,
            'details_confirmed' => false,
            'password_set'      => false,
        ];
    } else {
        $_SESSION['forgot_password'] = [
            'pending_email' => $canonicalEmail,
            'otp_verified'  => false,
        ];
    }

    json_response([
        'success' => true,
        'email'   => $canonicalEmail,
        'message' => 'A 6-digit verification code has been sent to ' . $canonicalEmail . '.',
    ]);
} catch (Throwable $e) {
    json_response([
        'success' => false,
        'message' => 'Unable to process OTP request. Please try again.',
    ], 500);
}
