<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/session.php';

$user = require_student_api();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['success' => false, 'message' => 'Method not allowed.'], 405);
}

$csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? '');
if (!verify_csrf_token(is_string($csrf) ? $csrf : '')) {
    json_response(['success' => false, 'message' => 'Session expired. Please refresh the page.'], 403);
}

$accountId = (string) $user['Account_ID'];
$studentId = (string) $user['Student_ID'];
$phoneNo   = trim((string) ($_POST['phone_no'] ?? ''));

if (mb_strlen($phoneNo) > 20) {
    json_response(['success' => false, 'message' => 'Phone number must be 20 characters or fewer.'], 422);
}

$selectedSkillIds = json_decode((string) ($_POST['selected_skill_ids'] ?? '[]'), true);
$customSkills     = json_decode((string) ($_POST['custom_skills'] ?? '[]'), true);
if (!is_array($selectedSkillIds)) $selectedSkillIds = [];
if (!is_array($customSkills)) $customSkills = [];

$newAvatarRelPath = null;
if (!empty($_FILES['profile_picture']) && $_FILES['profile_picture']['error'] !== UPLOAD_ERR_NO_FILE) {
    $file = $_FILES['profile_picture'];
    if ($file['error'] !== UPLOAD_ERR_OK) {
        json_response(['success' => false, 'message' => 'Avatar upload failed.'], 422);
    }
    if ((int) $file['size'] > 2 * 1024 * 1024) {
        json_response(['success' => false, 'message' => 'Profile picture must be 2 MB or smaller.'], 422);
    }
    $imgInfo = @getimagesize($file['tmp_name']);
    $mimeToExt = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    $mime = $imgInfo ? ($imgInfo['mime'] ?? '') : '';
    if (!isset($mimeToExt[$mime])) {
        json_response(['success' => false, 'message' => 'Only JPG, PNG, and WEBP images are allowed.'], 422);
    }

    $uploadDir = __DIR__ . '/../../uploads/avatars';
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true)) {
        json_response(['success' => false, 'message' => 'Could not create upload directory.'], 500);
    }
    $fileName = $studentId . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $mimeToExt[$mime];
    if (!move_uploaded_file($file['tmp_name'], $uploadDir . '/' . $fileName)) {
        json_response(['success' => false, 'message' => 'Failed to store uploaded image.'], 500);
    }
    $newAvatarRelPath = 'uploads/avatars/' . $fileName;
}

$conn = get_db();

try {
    $conn->begin_transaction();

    $phoneVal = $phoneNo !== '' ? $phoneNo : null;
    if ($newAvatarRelPath !== null) {
        $accStmt = $conn->prepare("UPDATE ACCOUNT SET PhoneNo = ?, ProfilePicture = ? WHERE Account_ID = ?");
        $accStmt->bind_param('sss', $phoneVal, $newAvatarRelPath, $accountId);
    } else {
        $accStmt = $conn->prepare("UPDATE ACCOUNT SET PhoneNo = ? WHERE Account_ID = ?");
        $accStmt->bind_param('ss', $phoneVal, $accountId);
    }
    $accStmt->execute();
    $accStmt->close();

    // Sync STUDENT_SKILL (only system-preset skills or this student's existing custom skills by ID)
    $finalSkillIds = [];
    $chkIdStmt = $conn->prepare("
        SELECT sk.Skill_ID
        FROM SKILL sk
        WHERE sk.Skill_ID = ?
          AND (
              sk.IsPrebuilt = 1
              OR EXISTS (SELECT 1 FROM STUDENT_SKILL ss WHERE ss.Student_ID = ? AND ss.Skill_ID = sk.Skill_ID)
          )
        LIMIT 1
    ");
    foreach ($selectedSkillIds as $rawId) {
        $sid = trim((string) $rawId);
        if ($sid === '') continue;
        $chkIdStmt->bind_param('ss', $sid, $studentId);
        $chkIdStmt->execute();
        if ($chkIdStmt->get_result()->fetch_assoc()) {
            $finalSkillIds[$sid] = true;
        }
    }
    $chkIdStmt->close();

    $findByName = $conn->prepare("SELECT Skill_ID FROM SKILL WHERE LOWER(SkillName) = LOWER(?) LIMIT 1");
    $insSkill   = $conn->prepare("INSERT INTO SKILL (Skill_ID, SkillName, IsPrebuilt) VALUES (?, ?, 0)");
    foreach ($customSkills as $rawName) {
        $name = trim(preg_replace('/\s+/', ' ', (string) $rawName) ?? '');
        if ($name === '') continue;
        if (mb_strlen($name) > 100) $name = mb_substr($name, 0, 100);

        $findByName->bind_param('s', $name);
        $findByName->execute();
        $found = $findByName->get_result()->fetch_assoc();
        if ($found) {
            $finalSkillIds[$found['Skill_ID']] = true;
        } else {
            $newSid = generate_uuid();
            $insSkill->bind_param('ss', $newSid, $name);
            $insSkill->execute();
            $finalSkillIds[$newSid] = true;
        }
    }
    $findByName->close();
    $insSkill->close();

    $delSkills = $conn->prepare("DELETE FROM STUDENT_SKILL WHERE Student_ID = ?");
    $delSkills->bind_param('s', $studentId);
    $delSkills->execute();
    $delSkills->close();

    if (count($finalSkillIds) > 0) {
        $insLink = $conn->prepare("INSERT INTO STUDENT_SKILL (StudentSkill_ID, Student_ID, Skill_ID) VALUES (?, ?, ?)");
        foreach (array_keys($finalSkillIds) as $sid) {
            $linkId = generate_uuid();
            $insLink->bind_param('sss', $linkId, $studentId, $sid);
            $insLink->execute();
        }
        $insLink->close();
    }

    // Remove orphaned custom skills that are no longer used by any student or post
    $cleanupStmt = $conn->prepare("
        DELETE FROM SKILL
        WHERE IsPrebuilt = 0
          AND Skill_ID NOT IN (SELECT Skill_ID FROM STUDENT_SKILL)
          AND Skill_ID NOT IN (SELECT Skill_ID FROM RECRUITMENT_POST_SKILL)
    ");
    $cleanupStmt->execute();
    $cleanupStmt->close();

    $conn->commit();

    if ($newAvatarRelPath !== null) {
        $_SESSION['user']['ProfilePicture'] = $newAvatarRelPath;
    }

    json_response(['success' => true, 'message' => 'Profile and skills updated successfully!']);
} catch (Throwable $e) {
    $conn->rollback();
    json_response(['success' => false, 'message' => 'Failed to save profile changes.'], 500);
}
