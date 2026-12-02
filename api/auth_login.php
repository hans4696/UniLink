<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/session.php';

start_secure_session();
$body = get_json_input();
require_post_and_csrf($body);

$identifier = trim((string) ($body['identifier'] ?? ''));
$password   = (string) ($body['password'] ?? '');

if ($identifier === '') {
    json_response([
        'success' => false,
        'field'   => 'identifier',
        'message' => 'Please enter your email, matric number, or staff number.',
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

    $sql = "
        SELECT
            a.Account_ID,
            a.Email,
            a.PasswordHash,
            a.ProfilePicture,
            a.UserRole,
            a.IsRegistered,
            a.AccountStatus,
            a.MustChangePassword,
            s.Student_ID,
            s.StudentName,
            s.MatricNumber,
            t.Tutor_ID,
            t.TutorName,
            t.StaffNumber
        FROM ACCOUNT a
        LEFT JOIN STUDENT s ON s.Account_ID = a.Account_ID
        LEFT JOIN TUTOR t ON t.Account_ID = a.Account_ID
        WHERE LOWER(a.Email) = LOWER(?)
           OR LOWER(s.MatricNumber) = LOWER(?)
           OR LOWER(t.StaffNumber) = LOWER(?)
        LIMIT 1
    ";

    $stmt = $conn->prepare($sql);
    $stmt->bind_param('sss', $identifier, $identifier, $identifier);
    $stmt->execute();
    $account = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$account) {
        json_response([
            'success' => false,
            'field'   => 'identifier',
            'message' => 'No account found matching that email or ID number.',
        ], 401);
    }

    if (($account['UserRole'] ?? '') === 'ADMIN') {
        json_response([
            'success' => false,
            'isAdmin' => true,
            'message' => 'Administrator accounts must sign in through the Admin Portal.',
        ], 403);
    }

    if (($account['AccountStatus'] ?? 'ACTIVE') === 'INACTIVE') {
        json_response([
            'success' => false,
            'message' => 'Your account has been deactivated. Please contact the administrator.',
        ], 403);
    }

    if ((int) $account['IsRegistered'] === 0 || empty($account['PasswordHash'])) {
        json_response([
            'success'           => false,
            'needsRegistration' => true,
            'message'           => 'Your account has not been activated yet. Please register your account first.',
        ], 403);
    }

    if (!password_verify($password, (string) $account['PasswordHash'])) {
        json_response([
            'success' => false,
            'field'   => 'password',
            'message' => 'Incorrect password. Please try again.',
        ], 401);
    }

    session_regenerate_id(true);

    $fullName = match ($account['UserRole']) {
        'STUDENT'  => (string) ($account['StudentName'] ?? $account['Email']),
        'LECTURER' => (string) ($account['TutorName'] ?? $account['Email']),
        default    => (string) ($account['TutorName'] ?? $account['StudentName'] ?? $account['Email']),
    };

    $mustChange = (int) ($account['MustChangePassword'] ?? 0);

    $_SESSION['user'] = [
        'Account_ID'         => $account['Account_ID'],
        'Email'              => $account['Email'],
        'UserRole'           => $account['UserRole'],
        'FullName'           => $fullName,
        'ProfilePicture'     => $account['ProfilePicture'],
        'Student_ID'         => $account['Student_ID'] ?? null,
        'Tutor_ID'           => $account['Tutor_ID'] ?? null,
        'Admin_ID'           => null,
        'MatricNumber'       => $account['MatricNumber'] ?? null,
        'StaffNumber'        => $account['StaffNumber'] ?? null,
        'MustChangePassword' => $mustChange,
    ];
    $_SESSION['UserRole']           = $account['UserRole'];
    $_SESSION['Account_ID']         = $account['Account_ID'];
    $_SESSION['Tutor_ID']           = $account['Tutor_ID'] ?? null;
    $_SESSION['Student_ID']         = $account['Student_ID'] ?? null;
    $_SESSION['Admin_ID']           = null;
    $_SESSION['FullName']           = $fullName;
    $_SESSION['MustChangePassword'] = $mustChange;

    $redirect = get_home_route_for_role((string) $account['UserRole']);

    json_response([
        'success'  => true,
        'message'  => 'Signed in successfully.',
        'redirect' => $redirect,
    ]);
} catch (Throwable $e) {
    json_response([
        'success' => false,
        'message' => 'A server error occurred while signing in. Please try again.',
    ], 500);
}
