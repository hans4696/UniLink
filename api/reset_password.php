<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/session.php';

start_secure_session();
$body = get_json_input();
require_post_and_csrf($body);

$fp = $_SESSION['forgot_password'] ?? [];
if (empty($fp['otp_verified']) || empty($fp['Account_ID']) || empty($fp['OTP_ID'])) {
    json_response([
        'success' => false,
        'message' => 'Please verify your reset OTP first.',
    ], 403);
}

$password        = (string) ($body['password'] ?? '');
$confirmPassword = (string) ($body['confirm_password'] ?? '');

if (strlen($password) < 8) {
    json_response([
        'success' => false,
        'field'   => 'password',
        'message' => 'New password must be at least 8 characters long.',
    ], 422);
}

if (!preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password)) {
    json_response([
        'success' => false,
        'field'   => 'password',
        'message' => 'Password must include at least one letter and one number.',
    ], 422);
}

if ($password !== $confirmPassword) {
    json_response([
        'success' => false,
        'field'   => 'confirm_password',
        'message' => 'Passwords do not match.',
    ], 422);
}

try {
    $conn = get_db();
    $conn->begin_transaction();

    // Mark the verified OTP as used atomically
    $otpStmt = $conn->prepare("
        UPDATE OTP_VERIFICATION
        SET IsUsed = 1
        WHERE OTP_ID = ?
          AND Account_ID = ?
          AND Purpose = 'FORGOT_PASSWORD'
          AND IsUsed = 0
    ");
    $otpStmt->bind_param('ss', $fp['OTP_ID'], $fp['Account_ID']);
    $otpStmt->execute();
    $otpAffected = $otpStmt->affected_rows;
    $otpStmt->close();

    if ($otpAffected !== 1) {
        $conn->rollback();
        unset($_SESSION['forgot_password']);
        json_response([
            'success' => false,
            'message' => 'Your reset verification has already been used or expired. Please request a new code.',
        ], 409);
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);
    $accStmt = $conn->prepare("
        UPDATE ACCOUNT
        SET PasswordHash = ?
        WHERE Account_ID = ? AND IsRegistered = 1
    ");
    $accStmt->bind_param('ss', $hash, $fp['Account_ID']);
    $accStmt->execute();
    $accStmt->close();

    $conn->commit();
    unset($_SESSION['forgot_password']);

    json_response([
        'success'  => true,
        'redirect' => 'login.php?reset=1',
        'message'  => 'Password reset successfully.',
    ]);
} catch (Throwable $e) {
    if (isset($conn) && $conn instanceof mysqli) {
        $conn->rollback();
    }
    json_response([
        'success' => false,
        'message' => 'Failed to reset your password. Please try again.',
    ], 500);
}
