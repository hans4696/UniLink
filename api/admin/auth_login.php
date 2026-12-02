<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/lecturer_helpers.php';

start_secure_session();
$body = get_json_input();
require_post_and_csrf($body);

$identifier = trim((string) ($body['identifier'] ?? ''));
$password   = (string) ($body['password'] ?? '');

if ($identifier === '') {
    json_response([
        'success' => false,
        'field'   => 'identifier',
        'message' => 'Please enter your Admin Email or Staff Number.',
    ], 422);
}

if ($password === '') {
    json_response([
        'success' => false,
        'field'   => 'password',
        'message' => 'Please enter your password.',
    ], 422);
}

try {
    $conn = get_db();

    $stmt = $conn->prepare("
        SELECT
            a.Account_ID,
            a.Email,
            a.PasswordHash,
            a.ProfilePicture,
            a.UserRole,
            a.IsRegistered,
            a.AccountStatus,
            a.MustChangePassword,
            ad.Admin_ID,
            ad.StaffNumber,
            ad.AdminName,
            ad.Department
        FROM ACCOUNT a
        INNER JOIN ADMIN ad ON ad.Account_ID = a.Account_ID
        WHERE a.UserRole = 'ADMIN'
          AND (LOWER(a.Email) = LOWER(?) OR LOWER(ad.StaffNumber) = LOWER(?))
        LIMIT 1
    ");
    $stmt->bind_param('ss', $identifier, $identifier);
    $stmt->execute();
    $admin = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$admin) {
        json_response([
            'success' => false,
            'field'   => 'identifier',
            'message' => 'No administrator account found matching that Email or Staff Number.',
        ], 401);
    }

    if (($admin['AccountStatus'] ?? 'ACTIVE') === 'INACTIVE') {
        json_response([
            'success' => false,
            'message' => 'This administrator account has been deactivated.',
        ], 403);
    }

    if ((int) $admin['IsRegistered'] === 0 || empty($admin['PasswordHash'])) {
        json_response([
            'success' => false,
            'message' => 'Administrator account credentials are not initialized.',
        ], 403);
    }

    if (!password_verify($password, (string) $admin['PasswordHash'])) {
        json_response([
            'success' => false,
            'field'   => 'password',
            'message' => 'Incorrect password. Please try again.',
        ], 401);
    }

    session_regenerate_id(true);

    $fullName   = (string) ($admin['AdminName'] ?? 'System Administrator');
    $mustChange = (int) ($admin['MustChangePassword'] ?? 0);

    $_SESSION['user'] = [
        'Account_ID'         => $admin['Account_ID'],
        'Email'              => $admin['Email'],
        'UserRole'           => 'ADMIN',
        'FullName'           => $fullName,
        'ProfilePicture'     => $admin['ProfilePicture'],
        'Student_ID'         => null,
        'Tutor_ID'           => null,
        'Admin_ID'           => $admin['Admin_ID'],
        'StaffNumber'        => $admin['StaffNumber'],
        'Department'         => $admin['Department'],
        'MustChangePassword' => $mustChange,
    ];
    $_SESSION['UserRole']           = 'ADMIN';
    $_SESSION['Account_ID']         = $admin['Account_ID'];
    $_SESSION['Admin_ID']           = $admin['Admin_ID'];
    $_SESSION['Tutor_ID']           = null;
    $_SESSION['Student_ID']         = null;
    $_SESSION['FullName']           = $fullName;
    $_SESSION['MustChangePassword'] = $mustChange;

    $liveTerm = get_active_term($conn);
    if ($liveTerm) {
        $_SESSION['admin_working_term_id'] = $liveTerm['Term_ID'];
    }

    json_response([
        'success'  => true,
        'redirect' => 'admin_dashboard.php',
        'message'  => 'Signed in to Admin Portal.',
    ]);
} catch (Throwable $e) {
    json_response([
        'success' => false,
        'message' => 'Server error while signing in. Please try again.',
    ], 500);
}
