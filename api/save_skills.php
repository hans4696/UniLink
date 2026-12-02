<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/session.php';

start_secure_session();
$body = get_json_input();
require_post_and_csrf($body);

$reg = $_SESSION['register'] ?? [];
if (
    empty($reg['otp_verified']) ||
    empty($reg['password_set']) ||
    ($reg['UserRole'] ?? '') !== 'STUDENT' ||
    empty($reg['Student_ID'])
) {
    json_response([
        'success' => false,
        'message' => 'Unauthorized registration state. Please sign in or restart registration.',
    ], 403);
}

$skip = !empty($body['skip']);

if ($skip) {
    unset($_SESSION['register']);
    json_response([
        'success'  => true,
        'redirect' => 'login.php?registered=1',
        'message'  => 'Registration complete.',
    ]);
}

$selectedSkillIds = is_array($body['selected_skill_ids'] ?? null) ? $body['selected_skill_ids'] : [];
$customSkills     = is_array($body['custom_skills'] ?? null) ? $body['custom_skills'] : [];
$studentId        = (string) $reg['Student_ID'];

try {
    $conn = get_db();
    $conn->begin_transaction();

    $skillIdsToAttach = [];

    // 1. Validate selected pre-built (or existing) skill IDs
    $checkIdStmt = $conn->prepare("SELECT Skill_ID FROM SKILL WHERE Skill_ID = ? LIMIT 1");
    foreach ($selectedSkillIds as $rawId) {
        $skillId = trim((string) $rawId);
        if ($skillId === '') {
            continue;
        }
        $checkIdStmt->bind_param('s', $skillId);
        $checkIdStmt->execute();
        $found = $checkIdStmt->get_result()->fetch_assoc();
        if ($found) {
            $skillIdsToAttach[$found['Skill_ID']] = true;
        }
    }
    $checkIdStmt->close();

    // 2. Process custom skills (case-insensitive check first; insert with IsPrebuilt = 0 if new)
    $findByNameStmt  = $conn->prepare("SELECT Skill_ID FROM SKILL WHERE LOWER(SkillName) = LOWER(?) LIMIT 1");
    $insertSkillStmt = $conn->prepare("INSERT INTO SKILL (Skill_ID, SkillName, IsPrebuilt) VALUES (?, ?, 0)");

    foreach ($customSkills as $rawName) {
        $skillName = trim(preg_replace('/\s+/', ' ', (string) $rawName) ?? '');
        if ($skillName === '') {
            continue;
        }
        if (mb_strlen($skillName) > 100) {
            $skillName = mb_substr($skillName, 0, 100);
        }

        $findByNameStmt->bind_param('s', $skillName);
        $findByNameStmt->execute();
        $existing = $findByNameStmt->get_result()->fetch_assoc();

        if ($existing) {
            $skillIdsToAttach[$existing['Skill_ID']] = true;
        } else {
            $newSkillId = generate_uuid();
            $insertSkillStmt->bind_param('ss', $newSkillId, $skillName);
            $insertSkillStmt->execute();
            $skillIdsToAttach[$newSkillId] = true;
        }
    }
    $findByNameStmt->close();
    $insertSkillStmt->close();

    // 3. Attach unique skills to STUDENT_SKILL
    if (count($skillIdsToAttach) > 0) {
        $checkLinkStmt  = $conn->prepare("SELECT StudentSkill_ID FROM STUDENT_SKILL WHERE Student_ID = ? AND Skill_ID = ? LIMIT 1");
        $insertLinkStmt = $conn->prepare("INSERT INTO STUDENT_SKILL (StudentSkill_ID, Student_ID, Skill_ID) VALUES (?, ?, ?)");

        foreach (array_keys($skillIdsToAttach) as $skillId) {
            $checkLinkStmt->bind_param('ss', $studentId, $skillId);
            $checkLinkStmt->execute();
            $existsLink = $checkLinkStmt->get_result()->fetch_assoc();
            if (!$existsLink) {
                $linkId = generate_uuid();
                $insertLinkStmt->bind_param('sss', $linkId, $studentId, $skillId);
                $insertLinkStmt->execute();
            }
        }
        $checkLinkStmt->close();
        $insertLinkStmt->close();
    }

    $conn->commit();
    unset($_SESSION['register']);

    json_response([
        'success'  => true,
        'redirect' => 'login.php?registered=1',
        'message'  => 'Skills saved and registration complete.',
    ]);
} catch (Throwable $e) {
    if (isset($conn) && $conn instanceof mysqli) {
        $conn->rollback();
    }
    json_response([
        'success' => false,
        'message' => 'Failed to save your skills. Please try again.',
    ], 500);
}
