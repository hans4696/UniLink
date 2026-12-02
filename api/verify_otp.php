<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/account_queries.php';

start_secure_session();
$body = get_json_input();
require_post_and_csrf($body);

$email   = trim((string) ($body['email'] ?? ''));
$otp     = trim((string) ($body['otp'] ?? ''));
$purpose = strtoupper(trim((string) ($body['purpose'] ?? '')));

if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    json_response([
        'success' => false,
        'field'   => 'email',
        'message' => 'Please enter a valid email address.',
    ], 422);
}

if (!preg_match('/^\d{6}$/', $otp)) {
    json_response([
        'success' => false,
        'field'   => 'otp',
        'message' => 'Please enter the complete 6-digit verification code.',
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

    // Check latest matching unused OTP that has not expired
    $stmt = $conn->prepare("
        SELECT o.OTP_ID, o.Account_ID, o.Email, o.ExpiresAt, a.IsRegistered, a.UserRole
        FROM OTP_VERIFICATION o
        INNER JOIN ACCOUNT a ON a.Account_ID = o.Account_ID
        WHERE LOWER(o.Email) = LOWER(?)
          AND o.Purpose = ?
          AND o.OTPCode = ?
          AND o.IsUsed = 0
          AND o.ExpiresAt > NOW()
        ORDER BY o.CreatedAt DESC
        LIMIT 1
    ");
    $stmt->bind_param('sss', $email, $purpose, $otp);
    $stmt->execute();
    $otpRow = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$otpRow) {
        // Distinguish expired OTP from wrong OTP for clearer user feedback
        $expStmt = $conn->prepare("
            SELECT OTP_ID
            FROM OTP_VERIFICATION
            WHERE LOWER(Email) = LOWER(?)
              AND Purpose = ?
              AND OTPCode = ?
              AND IsUsed = 0
              AND ExpiresAt <= NOW()
            ORDER BY CreatedAt DESC
            LIMIT 1
        ");
        $expStmt->bind_param('sss', $email, $purpose, $otp);
        $expStmt->execute();
        $expired = $expStmt->get_result()->fetch_assoc();
        $expStmt->close();

        json_response([
            'success' => false,
            'field'   => 'otp',
            'message' => $expired
                ? 'This verification code has expired. Please request a new code.'
                : 'Invalid verification code. Please check the 6-digit code and try again.',
        ], 422);
    }

    if ($purpose === 'REGISTER') {
        if ((int) $otpRow['IsRegistered'] === 1) {
            json_response([
                'success' => false,
                'message' => 'This account is already registered. Please sign in.',
            ], 409);
        }

        // Mark OTP used immediately upon registration verification
        $markStmt = $conn->prepare("UPDATE OTP_VERIFICATION SET IsUsed = 1 WHERE OTP_ID = ? AND IsUsed = 0");
        $markStmt->bind_param('s', $otpRow['OTP_ID']);
        $markStmt->execute();
        $markStmt->close();

        $profile = get_registration_profile($conn, (string) $otpRow['Account_ID']);
        if (!$profile) {
            json_response([
                'success' => false,
                'message' => 'Could not load your university profile details.',
            ], 404);
        }

        $_SESSION['register'] = [
            'otp_verified'      => true,
            'details_confirmed' => false,
            'password_set'      => false,
            'Account_ID'        => $profile['Account_ID'],
            'Email'             => $profile['Email'],
            'UserRole'          => $profile['UserRole'],
            'Student_ID'        => $profile['Student_ID'],
            'Tutor_ID'          => $profile['Tutor_ID'],
        ];

        json_response([
            'success' => true,
            'message' => 'Email verified successfully.',
            'profile' => $profile,
        ]);
    }

    // FORGOT_PASSWORD: validate account is registered and store verified OTP session for Step 3
    if ((int) $otpRow['IsRegistered'] === 0) {
        json_response([
            'success' => false,
            'message' => 'This account is not activated yet. Please register first.',
        ], 403);
    }

    $_SESSION['forgot_password'] = [
        'otp_verified' => true,
        'Account_ID'   => $otpRow['Account_ID'],
        'Email'        => $otpRow['Email'],
        'OTP_ID'       => $otpRow['OTP_ID'],
    ];

    json_response([
        'success' => true,
        'message' => 'Code verified. You can now set a new password.',
    ]);
} catch (Throwable $e) {
    json_response([
        'success' => false,
        'message' => 'Verification failed due to a server error. Please try again.',
    ], 500);
}
