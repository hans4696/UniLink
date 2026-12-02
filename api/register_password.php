<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/account_queries.php';

start_secure_session();
$body = get_json_input();
require_post_and_csrf($body);

$reg = $_SESSION['register'] ?? [];
if (
    empty($reg['otp_verified']) ||
    empty($reg['details_confirmed']) ||
    empty($reg['Account_ID'])
) {
    json_response([
        'success' => false,
        'message' => 'Please complete the previous registration steps first.',
    ], 403);
}

if (!empty($reg['password_set'])) {
    json_response([
        'success' => false,
        'message' => 'Password has already been set for this registration session.',
    ], 409);
}

$password        = (string) ($body['password'] ?? '');
$confirmPassword = (string) ($body['confirm_password'] ?? '');

if (strlen($password) < 8) {
    json_response([
        'success' => false,
        'field'   => 'password',
        'message' => 'Password must be at least 8 characters long.',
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
    $hash = password_hash($password, PASSWORD_DEFAULT);

    $stmt = $conn->prepare("
        UPDATE ACCOUNT
        SET PasswordHash = ?, IsRegistered = 1
        WHERE Account_ID = ? AND IsRegistered = 0
    ");
    $stmt->bind_param('ss', $hash, $reg['Account_ID']);
    $stmt->execute();
    $affected = $stmt->affected_rows;
    $stmt->close();

    if ($affected !== 1) {
        json_response([
            'success' => false,
            'message' => 'Account could not be activated or is already registered.',
        ], 409);
    }

    $_SESSION['register']['password_set'] = true;

    if (($reg['UserRole'] ?? '') === 'STUDENT') {
        $skills = get_prebuilt_skills($conn);
        json_response([
            'success'  => true,
            'nextStep' => 4,
            'skills'   => $skills,
            'message'  => 'Account activated! Now you can optionally select your skills.',
        ]);
    }

    // Lecturers (and Admins) finish at Step 3 and redirect to login
    unset($_SESSION['register']);
    json_response([
        'success'  => true,
        'nextStep' => 'login',
        'redirect' => 'login.php?registered=1',
        'message'  => 'Account registered successfully.',
    ]);
} catch (Throwable $e) {
    json_response([
        'success' => false,
        'message' => 'Failed to save your password. Please try again.',
    ], 500);
}
