<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/session.php';

$user      = require_any_api_user();
$accountId = (string) $user['Account_ID'];
$body      = get_json_input();
require_post_and_csrf($body);

$oldPassword    = (string) ($body['old_password'] ?? '');
$newPassword    = (string) ($body['new_password'] ?? '');
$retypePassword = (string) ($body['retype_password'] ?? '');

if ($oldPassword === '') {
    json_response(['success' => false, 'message' => 'Please enter your current password.'], 422);
}
if (strlen($newPassword) < 8) {
    json_response(['success' => false, 'message' => 'New password must be at least 8 characters long.'], 422);
}
if ($newPassword !== $retypePassword) {
    json_response(['success' => false, 'message' => 'New passwords do not match.'], 422);
}
if ($oldPassword === $newPassword) {
    json_response(['success' => false, 'message' => 'New password must be different from your current password.'], 422);
}

try {
    $conn = get_db();

    $stmt = $conn->prepare("SELECT PasswordHash FROM ACCOUNT WHERE Account_ID = ? LIMIT 1");
    $stmt->bind_param('s', $accountId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row || empty($row['PasswordHash']) || !password_verify($oldPassword, (string) $row['PasswordHash'])) {
        json_response(['success' => false, 'message' => 'Current password is incorrect.'], 401);
    }

    $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
    $upd     = $conn->prepare("UPDATE ACCOUNT SET PasswordHash = ?, MustChangePassword = 0 WHERE Account_ID = ?");
    $upd->bind_param('ss', $newHash, $accountId);
    $upd->execute();
    $upd->close();

    $_SESSION['MustChangePassword'] = 0;
    if (isset($_SESSION['user']) && is_array($_SESSION['user'])) {
        $_SESSION['user']['MustChangePassword'] = 0;
    }

    json_response([
        'success' => true,
        'message' => 'Your password has been updated successfully.',
    ]);
} catch (Throwable $e) {
    json_response(['success' => false, 'message' => 'Failed to update password. Please try again.'], 500);
}
