<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/session.php';

$user      = require_student_api();
$studentId = (string) $user['Student_ID'];
$body      = get_json_input();
require_post_and_csrf($body);

$action = strtolower(trim((string) ($body['action'] ?? '')));
if (!in_array($action, ['create', 'update', 'delete'], true)) {
    json_response(['success' => false, 'message' => 'Invalid action.'], 422);
}

$conn = get_db();

if ($action === 'delete') {
    $pgId = trim((string) ($body['personal_group_id'] ?? ''));
    if ($pgId === '') {
        json_response(['success' => false, 'message' => 'Personal group ID is required.'], 422);
    }
    $del = $conn->prepare("DELETE FROM PERSONAL_GROUP WHERE PersonalGroup_ID = ? AND Student_ID = ?");
    $del->bind_param('ss', $pgId, $studentId);
    $del->execute();
    $affected = $del->affected_rows;
    $del->close();

    if ($affected !== 1) {
        json_response(['success' => false, 'message' => 'Personal group not found.'], 404);
    }
    json_response(['success' => true, 'message' => 'Personal group deleted.']);
}

$groupName    = trim((string) ($body['group_name'] ?? ''));
$category     = trim((string) ($body['category'] ?? ''));
$memberNames  = trim((string) ($body['member_names'] ?? ''));
$chatPlatform = trim((string) ($body['chat_platform'] ?? ''));
$chatLink     = trim((string) ($body['chat_link'] ?? ''));
$notes        = trim((string) ($body['notes'] ?? ''));

if ($groupName === '' || mb_strlen($groupName) > 150) {
    json_response(['success' => false, 'message' => 'Group name is required (max 150 characters).'], 422);
}
if ($memberNames === '') {
    json_response(['success' => false, 'message' => 'Please enter at least one member name.'], 422);
}
if ($chatLink !== '' && !filter_var($chatLink, FILTER_VALIDATE_URL)) {
    json_response(['success' => false, 'message' => 'Please enter a valid chat URL.'], 422);
}

$validPlatforms = ['WhatsApp', 'Telegram', 'WeChat', 'Discord', 'Other'];
$platformVal    = in_array($chatPlatform, $validPlatforms, true) ? $chatPlatform : null;
$catVal         = $category !== '' ? mb_substr($category, 0, 60) : null;
$linkVal        = $chatLink !== '' ? $chatLink : null;
$notesVal       = $notes !== '' ? $notes : null;

if ($action === 'create') {
    $pgId = generate_uuid();
    $ins  = $conn->prepare("
        INSERT INTO PERSONAL_GROUP (PersonalGroup_ID, Student_ID, GroupName, Category, MemberNames, ChatPlatform, ChatLink, Notes)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $ins->bind_param('ssssssss', $pgId, $studentId, $groupName, $catVal, $memberNames, $platformVal, $linkVal, $notesVal);
    $ins->execute();
    $ins->close();

    json_response(['success' => true, 'personal_group_id' => $pgId, 'message' => 'Personal group saved.']);
}

$pgId = trim((string) ($body['personal_group_id'] ?? ''));
if ($pgId === '') {
    json_response(['success' => false, 'message' => 'Personal group ID is required.'], 422);
}

$upd = $conn->prepare("
    UPDATE PERSONAL_GROUP
    SET GroupName = ?, Category = ?, MemberNames = ?, ChatPlatform = ?, ChatLink = ?, Notes = ?
    WHERE PersonalGroup_ID = ? AND Student_ID = ?
");
$upd->bind_param('ssssssss', $groupName, $catVal, $memberNames, $platformVal, $linkVal, $notesVal, $pgId, $studentId);
$upd->execute();
$upd->close();

json_response(['success' => true, 'message' => 'Personal group updated.']);
