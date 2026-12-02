<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/student_helpers.php';

$user      = require_student_api();
$studentId = (string) $user['Student_ID'];
$body      = get_json_input();
require_post_and_csrf($body);

$postId        = trim((string) ($body['post_id'] ?? ''));
$preferredRole = trim((string) ($body['preferred_role'] ?? ''));
$coverNote     = trim((string) ($body['cover_note'] ?? ''));

if ($postId === '') {
    json_response(['success' => false, 'message' => 'Post ID is required.'], 422);
}
if (mb_strlen($preferredRole) > 80) {
    json_response(['success' => false, 'message' => 'Preferred role must be 80 characters or fewer.'], 422);
}

$conn = get_db();
$applicant = get_student_profile($conn, (string) $user['Account_ID']);
if (!$applicant) {
    json_response(['success' => false, 'message' => 'Student profile not found.'], 404);
}

$postStmt = $conn->prepare("
    SELECT rp.*, t.TeamName, t.LeaderStudent_ID, s.Account_ID AS LeaderAccount_ID
    FROM RECRUITMENT_POST rp
    INNER JOIN TEAM t ON t.Team_ID = rp.Team_ID
    LEFT JOIN STUDENT s ON s.Student_ID = t.LeaderStudent_ID
    WHERE rp.Post_ID = ?
    LIMIT 1
");
$postStmt->bind_param('s', $postId);
$postStmt->execute();
$post = $postStmt->get_result()->fetch_assoc();
$postStmt->close();

if (!$post || $post['PostStatus'] !== 'OPEN') {
    json_response(['success' => false, 'message' => 'This recruitment post is no longer open.'], 404);
}

$groupingId = (string) $post['Grouping_ID'];
$teamId     = (string) $post['Team_ID'];
$grouping   = get_grouping_by_id($conn, $groupingId);

if (!$grouping) {
    json_response(['success' => false, 'message' => 'Grouping not found.'], 404);
}

// Check duplicate pending application
$dupStmt = $conn->prepare("
    SELECT Application_ID
    FROM APPLICATION
    WHERE Post_ID = ? AND Student_ID = ? AND ApplicationStatus = 'PENDING'
    LIMIT 1
");
$dupStmt->bind_param('ss', $postId, $studentId);
$dupStmt->execute();
if ($dupStmt->get_result()->fetch_assoc()) {
    $dupStmt->close();
    json_response(['success' => false, 'message' => 'You already have a pending application for this post.'], 409);
}
$dupStmt->close();

// Evaluate lookahead eligibility via shared canStudentApply()
$teamMembers = get_team_members_enriched($conn, $teamId, $grouping);

$occStmt = $conn->prepare("SELECT Occ_ID FROM ENROL WHERE Student_ID = ? AND EnrolStatus = 'ACTIVE'");
$occStmt->bind_param('s', $studentId);
$occStmt->execute();
$applicantOccIds = array_column($occStmt->get_result()->fetch_all(MYSQLI_ASSOC), 'Occ_ID');
$occStmt->close();

$existingTeam = get_student_team_in_grouping($conn, $groupingId, $studentId);
$existingSize = $existingTeam ? (int) $existingTeam['MemberCount'] : 0;

$elig = canStudentApply(
    $grouping,
    $teamMembers,
    $applicant,
    $applicantOccIds,
    $grouping['GroupingOccIds'] ?? [],
    $existingSize
);

if (!$elig['eligible']) {
    json_response(['success' => false, 'message' => $elig['reasons'][0] ?? 'You are not eligible to apply to this team.'], 422);
}

try {
    $appId   = generate_uuid();
    $roleVal = $preferredRole !== '' ? $preferredRole : null;
    $noteVal = $coverNote !== '' ? $coverNote : null;

    $ins = $conn->prepare("
        INSERT INTO APPLICATION (Application_ID, Post_ID, Grouping_ID, Student_ID, PreferredRole, CoverNote, ApplicationStatus)
        VALUES (?, ?, ?, ?, ?, ?, 'PENDING')
    ");
    $ins->bind_param('ssssss', $appId, $postId, $groupingId, $studentId, $roleVal, $noteVal);
    $ins->execute();
    $ins->close();

    if (!empty($post['LeaderAccount_ID'])) {
        create_notification(
            $conn,
            (string) $post['LeaderAccount_ID'],
            'APPLICATION_RECEIVED',
            "New Application for \"{$post['TeamName']}\"",
            "{$applicant['StudentName']} ({$applicant['MatricNumber']}) applied to join \"{$post['TeamName']}\" for \"{$grouping['Title']}\".",
            $groupingId,
            $teamId,
            'student_applications.php'
        );
    }

    json_response([
        'success'        => true,
        'application_id' => $appId,
        'message'        => 'Application submitted successfully!',
    ]);
} catch (Throwable $e) {
    json_response(['success' => false, 'message' => 'Failed to submit application.'], 500);
}
