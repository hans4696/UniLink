<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/session.php';

$user = require_lecturer_api();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['success' => false, 'message' => 'Method not allowed.'], 405);
}

$csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? '');
if (!verify_csrf_token(is_string($csrf) ? $csrf : '')) {
    json_response(['success' => false, 'message' => 'Your session expired. Please refresh and try again.'], 403);
}

$accountId      = (string) $user['Account_ID'];
$tutorId        = (string) $user['Tutor_ID'];
$phoneNo        = trim((string) ($_POST['phone_no'] ?? ''));
$officeLocation = trim((string) ($_POST['office_location'] ?? ''));

if (mb_strlen($phoneNo) > 20) {
    json_response(['success' => false, 'message' => 'Phone number must be 20 characters or fewer.'], 422);
}
if (mb_strlen($officeLocation) > 100) {
    json_response(['success' => false, 'message' => 'Office location must be 100 characters or fewer.'], 422);
}

$newAvatarRelPath = null;
if (!empty($_FILES['profile_picture']) && $_FILES['profile_picture']['error'] !== UPLOAD_ERR_NO_FILE) {
    $file = $_FILES['profile_picture'];
    if ($file['error'] !== UPLOAD_ERR_OK) {
        json_response(['success' => false, 'message' => 'File upload failed. Please try again.'], 422);
    }
    if ((int) $file['size'] > 2 * 1024 * 1024) {
        json_response(['success' => false, 'message' => 'Profile picture must be 2 MB or smaller.'], 422);
    }

    $imgInfo = @getimagesize($file['tmp_name']);
    if ($imgInfo === false) {
        json_response(['success' => false, 'message' => 'Uploaded file is not a valid image.'], 422);
    }

    $mimeToExt = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];
    $mime = $imgInfo['mime'] ?? '';
    if (!isset($mimeToExt[$mime])) {
        json_response(['success' => false, 'message' => 'Only JPG, PNG, and WEBP images are allowed.'], 422);
    }

    $uploadDir = __DIR__ . '/../../uploads/avatars';
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true)) {
        json_response(['success' => false, 'message' => 'Server could not create avatar directory.'], 500);
    }

    $fileName = $tutorId . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $mimeToExt[$mime];
    $destPath = $uploadDir . '/' . $fileName;
    if (!move_uploaded_file($file['tmp_name'], $destPath)) {
        json_response(['success' => false, 'message' => 'Failed to save uploaded image.'], 500);
    }

    $newAvatarRelPath = 'uploads/avatars/' . $fileName;
}

$conn = get_db();

try {
    $conn->begin_transaction();

    $phoneVal  = $phoneNo !== '' ? $phoneNo : null;
    $officeVal = $officeLocation !== '' ? $officeLocation : null;

    if ($newAvatarRelPath !== null) {
        $accStmt = $conn->prepare("UPDATE ACCOUNT SET PhoneNo = ?, ProfilePicture = ? WHERE Account_ID = ?");
        $accStmt->bind_param('sss', $phoneVal, $newAvatarRelPath, $accountId);
    } else {
        $accStmt = $conn->prepare("UPDATE ACCOUNT SET PhoneNo = ? WHERE Account_ID = ?");
        $accStmt->bind_param('ss', $phoneVal, $accountId);
    }
    $accStmt->execute();
    $accStmt->close();

    $tutStmt = $conn->prepare("UPDATE TUTOR SET OfficeLocation = ? WHERE Tutor_ID = ?");
    $tutStmt->bind_param('ss', $officeVal, $tutorId);
    $tutStmt->execute();
    $tutStmt->close();

    $conn->commit();

    if ($newAvatarRelPath !== null) {
        $_SESSION['user']['ProfilePicture'] = $newAvatarRelPath;
    }

    json_response([
        'success'         => true,
        'profile_picture' => $newAvatarRelPath ?? ($_SESSION['user']['ProfilePicture'] ?? null),
        'message'         => 'Profile updated successfully.',
    ]);
} catch (Throwable $e) {
    $conn->rollback();
    json_response(['success' => false, 'message' => 'Failed to save profile changes.'], 500);
}
