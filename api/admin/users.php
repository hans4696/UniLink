<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../config/mailer.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/lecturer_helpers.php';

$adminUser = require_admin_api();
$conn      = get_db();

// Handle CSV Student Import Preview (multipart/form-data)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'preview_csv_students') {
    $csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? '');
    if (!verify_csrf_token(is_string($csrf) ? $csrf : '')) {
        json_response(['success' => false, 'message' => 'Session expired.'], 403);
    }

    if (empty($_FILES['csv_file']) || $_FILES['csv_file']['error'] !== UPLOAD_ERR_OK) {
        json_response(['success' => false, 'message' => 'Please upload a valid CSV file.'], 422);
    }

    $majStmt = $conn->prepare("SELECT Major_ID, MajorName FROM MAJOR");
    $majStmt->execute();
    $majorMap = [];
    foreach ($majStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $mr) {
        $majorMap[strtolower(trim($mr['MajorName']))] = $mr['Major_ID'];
    }
    $majStmt->close();

    $chkEmail  = $conn->prepare("SELECT Account_ID FROM ACCOUNT WHERE LOWER(Email) = LOWER(?) LIMIT 1");
    $chkMatric = $conn->prepare("SELECT Student_ID FROM STUDENT WHERE LOWER(MatricNumber) = LOWER(?) LIMIT 1");

    $fh      = fopen($_FILES['csv_file']['tmp_name'], 'rb');
    $ready   = [];
    $invalid = [];
    $seenEmails  = [];
    $seenMatrics = [];
    $rowNum = 0;

    while (($cols = fgetcsv($fh)) !== false) {
        $rowNum++;
        if (count($cols) < 7) continue;

        $matric      = strtoupper(trim((string) preg_replace('/^\xEF\xBB\xBF/', '', $cols[0])));
        $name        = trim((string) $cols[1]);
        $email       = trim((string) $cols[2]);
        $phone       = trim((string) $cols[3]);
        $gender      = ucfirst(strtolower(trim((string) $cols[4])));
        $nationality = trim((string) $cols[5]);
        $majorName   = trim((string) $cols[6]);

        if ($rowNum === 1 && strcasecmp($matric, 'MatricNumber') === 0) {
            continue;
        }
        if ($matric === '' && $name === '' && $email === '') continue;

        $errs = [];
        if ($matric === '') $errs[] = 'Missing Matric Number';
        if ($name === '') $errs[] = 'Missing Name';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errs[] = 'Invalid Email';
        if (!in_array($gender, ['Male', 'Female'], true)) $errs[] = 'Gender must be Male or Female';
        if ($nationality === '') $errs[] = 'Missing Nationality';

        $majorId = $majorMap[strtolower($majorName)] ?? null;
        if (!$majorId) $errs[] = "Unknown Major ({$majorName})";

        if (isset($seenEmails[strtolower($email)])) $errs[] = 'Duplicate Email in CSV';
        if (isset($seenMatrics[strtolower($matric)])) $errs[] = 'Duplicate Matric in CSV';

        if (count($errs) === 0) {
            $chkEmail->bind_param('s', $email);
            $chkEmail->execute();
            if ($chkEmail->get_result()->fetch_assoc()) $errs[] = 'Email already exists';

            $chkMatric->bind_param('s', $matric);
            $chkMatric->execute();
            if ($chkMatric->get_result()->fetch_assoc()) $errs[] = 'Matric Number already exists';
        }

        if (count($errs) > 0) {
            $invalid[] = [
                'matric' => $matric,
                'name'   => $name,
                'email'  => $email,
                'reason' => implode(', ', $errs),
            ];
            continue;
        }

        $seenEmails[strtolower($email)]   = true;
        $seenMatrics[strtolower($matric)] = true;
        $ready[] = [
            'matric'      => $matric,
            'name'        => $name,
            'email'       => $email,
            'phone'       => $phone,
            'gender'      => $gender,
            'nationality' => $nationality,
            'major_id'    => $majorId,
            'major_name'  => $majorName,
        ];
    }

    fclose($fh);
    $chkEmail->close();
    $chkMatric->close();

    json_response([
        'success' => true,
        'ready'   => $ready,
        'invalid' => $invalid,
    ]);
}

$body = get_json_input();
require_post_and_csrf($body);
$action = strtolower(trim((string) ($body['action'] ?? '')));

function generate_temp_password(int $len = 12): string
{
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789!@#$';
    $out   = '';
    for ($i = 0; $i < $len; $i++) {
        $out .= $chars[random_int(0, strlen($chars) - 1)];
    }
    return $out;
}

try {
    if ($action === 'import_csv_students') {
        $rows     = is_array($body['rows'] ?? null) ? $body['rows'] : [];
        $liveTerm = get_active_term($conn);
        if (!$liveTerm || count($rows) === 0) {
            json_response(['success' => false, 'message' => 'Active term or valid CSV rows missing.'], 422);
        }
        $liveTermId = (string) $liveTerm['Term_ID'];

        $conn->begin_transaction();
        $insAcc = $conn->prepare("
            INSERT INTO ACCOUNT (Account_ID, Email, PhoneNo, PasswordHash, UserRole, IsRegistered, AccountStatus, MustChangePassword)
            VALUES (?, ?, ?, NULL, 'STUDENT', 0, 'ACTIVE', 0)
        ");
        $insStu = $conn->prepare("
            INSERT INTO STUDENT (Student_ID, Account_ID, Major_ID, CurrentTerm_ID, StudentName, MatricNumber, Nationality, Gender)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");

        $imported = 0;
        foreach ($rows as $r) {
            $accId   = generate_uuid();
            $stuId   = generate_uuid();
            $phone   = trim((string) ($r['phone'] ?? '')) !== '' ? trim((string) $r['phone']) : null;
            $insAcc->bind_param('sss', $accId, $r['email'], $phone);
            $insAcc->execute();

            $insStu->bind_param('ssssssss', $stuId, $accId, $r['major_id'], $liveTermId, $r['name'], $r['matric'], $r['nationality'], $r['gender']);
            $insStu->execute();
            $imported++;
        }

        $insAcc->close();
        $insStu->close();
        $conn->commit();

        json_response(['success' => true, 'message' => "Imported {$imported} student(s) ready for OTP registration."]);
    }

    if ($action === 'create_user') {
        $role  = strtoupper(trim((string) ($body['role'] ?? 'STUDENT')));
        $email = trim((string) ($body['email'] ?? ''));
        $phone = trim((string) ($body['phone_no'] ?? ''));
        $name  = trim((string) ($body['full_name'] ?? ''));
        $code  = strtoupper(trim((string) ($body['id_number'] ?? ''))); // Matric or Staff No

        if (!in_array($role, ['STUDENT', 'LECTURER', 'ADMIN'], true)) {
            json_response(['success' => false, 'message' => 'Invalid user role.'], 422);
        }
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || $code === '') {
            json_response(['success' => false, 'message' => 'Full Name, valid Email, and Matric/Staff Number are required.'], 422);
        }

        $dupE = $conn->prepare("SELECT Account_ID FROM ACCOUNT WHERE LOWER(Email) = LOWER(?) LIMIT 1");
        $dupE->bind_param('s', $email);
        $dupE->execute();
        if ($dupE->get_result()->fetch_assoc()) {
            $dupE->close();
            json_response(['success' => false, 'message' => 'This email address is already registered.'], 409);
        }
        $dupE->close();

        $activationMode = ($role === 'ADMIN') ? 'immediate' : strtolower(trim((string) ($body['activation_mode'] ?? 'otp')));
        $sendEmail      = !empty($body['send_email']);
        $plainPass      = (string) ($body['password'] ?? '');
        $autoGen        = !empty($body['auto_generate']);

        $isRegistered = 0;
        $mustChange   = 0;
        $hash         = null;

        if ($activationMode === 'immediate') {
            if ($autoGen || $plainPass === '') {
                $plainPass = generate_temp_password();
            }
            if (strlen($plainPass) < 8) {
                json_response(['success' => false, 'message' => 'Initial password must be at least 8 characters.'], 422);
            }
            $hash         = password_hash($plainPass, PASSWORD_DEFAULT);
            $isRegistered = 1;
            $mustChange   = ($role === 'ADMIN') ? 0 : 1;
        }

        $conn->begin_transaction();

        $accId    = generate_uuid();
        $phoneVal = $phone !== '' ? $phone : null;
        $insAcc   = $conn->prepare("
            INSERT INTO ACCOUNT (Account_ID, Email, PhoneNo, PasswordHash, UserRole, IsRegistered, AccountStatus, MustChangePassword)
            VALUES (?, ?, ?, ?, ?, ?, 'ACTIVE', ?)
        ");
        $insAcc->bind_param('sssssii', $accId, $email, $phoneVal, $hash, $role, $isRegistered, $mustChange);
        $insAcc->execute();
        $insAcc->close();

        if ($role === 'STUDENT') {
            $majorId     = trim((string) ($body['major_id'] ?? ''));
            $gender      = trim((string) ($body['gender'] ?? 'Male'));
            $nationality = trim((string) ($body['nationality'] ?? 'Malaysian'));
            $liveTerm    = get_active_term($conn);

            if ($majorId === '' || !$liveTerm || !in_array($gender, ['Male', 'Female'], true) || $nationality === '') {
                $conn->rollback();
                json_response(['success' => false, 'message' => 'Major, Gender, and Nationality are required for students.'], 422);
            }
            $chkMaj = $conn->prepare("SELECT Major_ID FROM MAJOR WHERE Major_ID = ? LIMIT 1");
            $chkMaj->bind_param('s', $majorId);
            $chkMaj->execute();
            if (!$chkMaj->get_result()->fetch_assoc()) {
                $chkMaj->close();
                $conn->rollback();
                json_response(['success' => false, 'message' => 'Selected Major is invalid.'], 422);
            }
            $chkMaj->close();
            $dupM = $conn->prepare("SELECT Student_ID FROM STUDENT WHERE LOWER(MatricNumber) = LOWER(?) LIMIT 1");
            $dupM->bind_param('s', $code);
            $dupM->execute();
            if ($dupM->get_result()->fetch_assoc()) {
                $dupM->close();
                $conn->rollback();
                json_response(['success' => false, 'message' => "Matric Number {$code} already exists."], 409);
            }
            $dupM->close();

            $stuId = generate_uuid();
            $insS  = $conn->prepare("
                INSERT INTO STUDENT (Student_ID, Account_ID, Major_ID, CurrentTerm_ID, StudentName, MatricNumber, Nationality, Gender)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $insS->bind_param('ssssssss', $stuId, $accId, $majorId, $liveTerm['Term_ID'], $name, $code, $nationality, $gender);
            $insS->execute();
            $insS->close();
        } elseif ($role === 'LECTURER') {
            $facultyId = trim((string) ($body['faculty_id'] ?? ''));
            $office    = trim((string) ($body['office_location'] ?? ''));
            if ($facultyId === '') {
                $conn->rollback();
                json_response(['success' => false, 'message' => 'Faculty is required for lecturers.'], 422);
            }
            $dupT = $conn->prepare("SELECT Tutor_ID FROM TUTOR WHERE LOWER(StaffNumber) = LOWER(?) LIMIT 1");
            $dupT->bind_param('s', $code);
            $dupT->execute();
            if ($dupT->get_result()->fetch_assoc()) {
                $dupT->close();
                $conn->rollback();
                json_response(['success' => false, 'message' => "Staff Number {$code} already exists."], 409);
            }
            $dupT->close();

            $tutId     = generate_uuid();
            $officeVal = $office !== '' ? $office : null;
            $insT      = $conn->prepare("
                INSERT INTO TUTOR (Tutor_ID, Account_ID, Faculty_ID, StaffNumber, TutorName, OfficeLocation)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $insT->bind_param('ssssss', $tutId, $accId, $facultyId, $code, $name, $officeVal);
            $insT->execute();
            $insT->close();
        } else {
            $department = trim((string) ($body['department'] ?? 'FCSIT Academic Office'));
            $dupA       = $conn->prepare("SELECT Admin_ID FROM ADMIN WHERE LOWER(StaffNumber) = LOWER(?) LIMIT 1");
            $dupA->bind_param('s', $code);
            $dupA->execute();
            if ($dupA->get_result()->fetch_assoc()) {
                $dupA->close();
                $conn->rollback();
                json_response(['success' => false, 'message' => "Staff Number {$code} already exists."], 409);
            }
            $dupA->close();

            $admId = generate_uuid();
            $dept  = $department !== '' ? $department : 'FCSIT Academic Office';
            $insA  = $conn->prepare("INSERT INTO ADMIN (Admin_ID, Account_ID, StaffNumber, AdminName, Department) VALUES (?, ?, ?, ?, ?)");
            $insA->bind_param('sssss', $admId, $accId, $code, $name, $dept);
            $insA->execute();
            $insA->close();
        }

        $conn->commit();

        $emailSent = false;
        if ($activationMode === 'immediate' && $sendEmail) {
            $mailRes   = send_temp_password_email($email, $name, $plainPass, false);
            $emailSent = $mailRes['success'];
        }

        json_response([
            'success'       => true,
            'temp_password' => $activationMode === 'immediate' ? $plainPass : null,
            'email_sent'    => $emailSent,
            'message'       => "{$role} account created successfully.",
        ]);
    }

    if ($action === 'update_user') {
        $accId = trim((string) ($body['account_id'] ?? ''));
        $email = trim((string) ($body['email'] ?? ''));
        $phone = trim((string) ($body['phone_no'] ?? ''));
        $name  = trim((string) ($body['full_name'] ?? ''));
        $code  = strtoupper(trim((string) ($body['id_number'] ?? '')));

        $accStmt = $conn->prepare("SELECT Account_ID, UserRole FROM ACCOUNT WHERE Account_ID = ? LIMIT 1");
        $accStmt->bind_param('s', $accId);
        $accStmt->execute();
        $acc = $accStmt->get_result()->fetch_assoc();
        $accStmt->close();

        if (!$acc || $name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || $code === '') {
            json_response(['success' => false, 'message' => 'Account, Name, valid Email, and ID Number are required.'], 422);
        }

        $dupE = $conn->prepare("SELECT Account_ID FROM ACCOUNT WHERE LOWER(Email) = LOWER(?) AND Account_ID <> ? LIMIT 1");
        $dupE->bind_param('ss', $email, $accId);
        $dupE->execute();
        if ($dupE->get_result()->fetch_assoc()) {
            $dupE->close();
            json_response(['success' => false, 'message' => 'Another account already uses that email.'], 409);
        }
        $dupE->close();

        $conn->begin_transaction();

        $phoneVal = $phone !== '' ? $phone : null;
        $updAcc   = $conn->prepare("UPDATE ACCOUNT SET Email = ?, PhoneNo = ? WHERE Account_ID = ?");
        $updAcc->bind_param('sss', $email, $phoneVal, $accId);
        $updAcc->execute();
        $updAcc->close();

        if ($acc['UserRole'] === 'STUDENT') {
            $majorId     = trim((string) ($body['major_id'] ?? ''));
            $gender      = trim((string) ($body['gender'] ?? 'Male'));
            $nationality = trim((string) ($body['nationality'] ?? 'Malaysian'));
            $chkMaj = $conn->prepare("SELECT Major_ID FROM MAJOR WHERE Major_ID = ? LIMIT 1");
            $chkMaj->bind_param('s', $majorId);
            $chkMaj->execute();
            if (!$chkMaj->get_result()->fetch_assoc()) {
                $chkMaj->close();
                $conn->rollback();
                json_response(['success' => false, 'message' => 'Selected Major is invalid.'], 422);
            }
            $chkMaj->close();
            $updS = $conn->prepare("UPDATE STUDENT SET StudentName = ?, MatricNumber = ?, Major_ID = ?, Gender = ?, Nationality = ? WHERE Account_ID = ?");
            $updS->bind_param('ssssss', $name, $code, $majorId, $gender, $nationality, $accId);
            $updS->execute();
            $updS->close();
        } elseif ($acc['UserRole'] === 'LECTURER') {
            $facultyId = trim((string) ($body['faculty_id'] ?? ''));
            $office    = trim((string) ($body['office_location'] ?? ''));
            $officeVal = $office !== '' ? $office : null;
            $updT = $conn->prepare("UPDATE TUTOR SET TutorName = ?, StaffNumber = ?, Faculty_ID = ?, OfficeLocation = ? WHERE Account_ID = ?");
            $updT->bind_param('sssss', $name, $code, $facultyId, $officeVal, $accId);
            $updT->execute();
            $updT->close();
        } else {
            $dept = trim((string) ($body['department'] ?? 'FCSIT Academic Office'));
            $updA = $conn->prepare("UPDATE ADMIN SET AdminName = ?, StaffNumber = ?, Department = ? WHERE Account_ID = ?");
            $updA->bind_param('ssss', $name, $code, $dept, $accId);
            $updA->execute();
            $updA->close();
        }

        $conn->commit();
        json_response(['success' => true, 'message' => 'User details updated.']);
    }

    if ($action === 'toggle_status') {
        $accId = trim((string) ($body['account_id'] ?? ''));
        if ($accId === $adminUser['Account_ID']) {
            json_response(['success' => false, 'message' => 'You cannot deactivate your own logged-in administrator account.'], 403);
        }

        $st = $conn->prepare("SELECT Account_ID, UserRole, AccountStatus FROM ACCOUNT WHERE Account_ID = ? LIMIT 1");
        $st->bind_param('s', $accId);
        $st->execute();
        $acc = $st->get_result()->fetch_assoc();
        $st->close();

        if (!$acc) {
            json_response(['success' => false, 'message' => 'Account not found.'], 404);
        }

        $newStatus = ($acc['AccountStatus'] === 'ACTIVE') ? 'INACTIVE' : 'ACTIVE';

        if ($acc['UserRole'] === 'ADMIN' && $newStatus === 'INACTIVE') {
            $cntStmt = $conn->prepare("SELECT COUNT(*) AS c FROM ACCOUNT WHERE UserRole = 'ADMIN' AND AccountStatus = 'ACTIVE' AND Account_ID <> ?");
            $cntStmt->bind_param('s', $accId);
            $cntStmt->execute();
            $otherActiveAdmins = (int) $cntStmt->get_result()->fetch_assoc()['c'];
            $cntStmt->close();

            if ($otherActiveAdmins === 0) {
                json_response(['success' => false, 'message' => 'Cannot deactivate the last remaining active administrator.'], 409);
            }
        }

        $upd = $conn->prepare("UPDATE ACCOUNT SET AccountStatus = ? WHERE Account_ID = ?");
        $upd->bind_param('ss', $newStatus, $accId);
        $upd->execute();
        $upd->close();

        json_response([
            'success'        => true,
            'account_status' => $newStatus,
            'message'        => $newStatus === 'INACTIVE' ? 'Account deactivated.' : 'Account reactivated.',
        ]);
    }

    if ($action === 'reset_password') {
        $accId     = trim((string) ($body['account_id'] ?? ''));
        $autoGen   = !empty($body['auto_generate']);
        $sendEmail = !empty($body['send_email']);
        $plainPass = (string) ($body['password'] ?? '');

        if ($autoGen || $plainPass === '') {
            $plainPass = generate_temp_password();
        }
        if (strlen($plainPass) < 8) {
            json_response(['success' => false, 'message' => 'Temporary password must be at least 8 characters.'], 422);
        }

        $st = $conn->prepare("
            SELECT a.Account_ID, a.Email, a.UserRole,
                   COALESCE(s.StudentName, t.TutorName, ad.AdminName, a.Email) AS FullName
            FROM ACCOUNT a
            LEFT JOIN STUDENT s ON s.Account_ID = a.Account_ID
            LEFT JOIN TUTOR t ON t.Account_ID = a.Account_ID
            LEFT JOIN ADMIN ad ON ad.Account_ID = a.Account_ID
            WHERE a.Account_ID = ?
            LIMIT 1
        ");
        $st->bind_param('s', $accId);
        $st->execute();
        $acc = $st->get_result()->fetch_assoc();
        $st->close();

        if (!$acc) {
            json_response(['success' => false, 'message' => 'Account not found.'], 404);
        }

        $hash = password_hash($plainPass, PASSWORD_DEFAULT);
        $upd  = $conn->prepare("UPDATE ACCOUNT SET PasswordHash = ?, IsRegistered = 1, MustChangePassword = 1 WHERE Account_ID = ?");
        $upd->bind_param('ss', $hash, $accId);
        $upd->execute();
        $upd->close();

        $emailSent  = false;
        $emailError = null;
        if ($sendEmail) {
            $mailRes    = send_temp_password_email((string) $acc['Email'], (string) $acc['FullName'], $plainPass, true);
            $emailSent  = $mailRes['success'];
            $emailError = $mailRes['error'];
        }

        json_response([
            'success'       => true,
            'temp_password' => $plainPass,
            'email_sent'    => $emailSent,
            'email_error'   => $emailError,
            'message'       => $emailSent
                ? "Password reset and emailed to {$acc['Email']}."
                : 'Password reset successfully.',
        ]);
    }

    json_response(['success' => false, 'message' => 'Unknown user action.'], 400);
} catch (Throwable $e) {
    if ($conn->errno) {
        $conn->rollback();
    }
    json_response(['success' => false, 'message' => 'Database error while managing user account.'], 500);
}
