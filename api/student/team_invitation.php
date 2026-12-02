<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/student_helpers.php';

$user      = require_student_api();
$studentId = (string) $user['Student_ID'];
$body      = get_json_input();
require_post_and_csrf($body);

$action = strtolower(trim((string) ($body['action'] ?? '')));
if (!in_array($action, ['send', 'accept', 'decline'], true)) {
    json_response(['success' => false, 'message' => 'Invalid invitation action.'], 422);
}

$conn = get_db();

if ($action === 'send') {
    $teamId       = trim((string) ($body['team_id'] ?? ''));
    $matricNumber = trim((string) ($body['matric_number'] ?? ''));
    $targetStuId  = trim((string) ($body['student_id'] ?? ''));

    if ($teamId === '' || ($matricNumber === '' && $targetStuId === '')) {
        json_response(['success' => false, 'message' => 'Please enter a valid student matric number.'], 422);
    }

    $tStmt = $conn->prepare("SELECT * FROM TEAM WHERE Team_ID = ? LIMIT 1");
    $tStmt->bind_param('s', $teamId);
    $tStmt->execute();
    $team = $tStmt->get_result()->fetch_assoc();
    $tStmt->close();

    if (!$team || $team['LeaderStudent_ID'] !== $studentId) {
        json_response(['success' => false, 'message' => 'Only the team leader can send team invitations.'], 403);
    }

    $groupingId = (string) $team['Grouping_ID'];
    $grouping   = get_grouping_by_id($conn, $groupingId);
    if (!$grouping) {
        json_response(['success' => false, 'message' => 'Grouping not found.'], 404);
    }

    if ($targetStuId !== '') {
        $targetStudent = get_student_by_id($conn, $targetStuId);
    } else {
        $sStmt = $conn->prepare("SELECT Student_ID FROM STUDENT WHERE LOWER(MatricNumber) = LOWER(?) LIMIT 1");
        $sStmt->bind_param('s', $matricNumber);
        $sStmt->execute();
        $found = $sStmt->get_result()->fetch_assoc();
        $sStmt->close();
        $targetStudent = $found ? get_student_by_id($conn, (string) $found['Student_ID']) : null;
    }

    if (!$targetStudent) {
        json_response(['success' => false, 'message' => 'No student found with that Matric Number.'], 404);
    }

    $invitedId = (string) $targetStudent['Student_ID'];
    if ($invitedId === $studentId) {
        json_response(['success' => false, 'message' => 'You cannot invite yourself.'], 422);
    }

    // Check duplicate PENDING invitation for this team & student
    $dupStmt = $conn->prepare("
        SELECT Invitation_ID
        FROM TEAM_INVITATION
        WHERE Team_ID = ? AND InvitedStudent_ID = ? AND InvitationStatus = 'PENDING'
        LIMIT 1
    ");
    $dupStmt->bind_param('ss', $teamId, $invitedId);
    $dupStmt->execute();
    if ($dupStmt->get_result()->fetch_assoc()) {
        $dupStmt->close();
        json_response(['success' => false, 'message' => "{$targetStudent['StudentName']} already has a pending invitation to this team."], 409);
    }
    $dupStmt->close();

    // Run full enrollment + lookahead condition validation via canStudentApply()
    $teamMembers = get_team_members_enriched($conn, $teamId, $grouping);

    $occStmt = $conn->prepare("SELECT Occ_ID FROM ENROL WHERE Student_ID = ? AND EnrolStatus = 'ACTIVE'");
    $occStmt->bind_param('s', $invitedId);
    $occStmt->execute();
    $invitedOccIds = array_column($occStmt->get_result()->fetch_all(MYSQLI_ASSOC), 'Occ_ID');
    $occStmt->close();

    $existingTeam = get_student_team_in_grouping($conn, $groupingId, $invitedId);
    $existingSize = $existingTeam ? (int) $existingTeam['MemberCount'] : 0;

    $elig = canStudentApply(
        $grouping,
        $teamMembers,
        $targetStudent,
        $invitedOccIds,
        $grouping['GroupingOccIds'] ?? [],
        $existingSize
    );

    if (!$elig['eligible']) {
        json_response(['success' => false, 'message' => 'Cannot invite: ' . ($elig['reasons'][0] ?? 'Condition mismatch.')], 422);
    }

    $invId = generate_uuid();
    $ins   = $conn->prepare("
        INSERT INTO TEAM_INVITATION (Invitation_ID, Grouping_ID, Team_ID, InvitedByStudent_ID, InvitedStudent_ID, InvitationStatus)
        VALUES (?, ?, ?, ?, ?, 'PENDING')
    ");
    $ins->bind_param('sssss', $invId, $groupingId, $teamId, $studentId, $invitedId);
    $ins->execute();
    $ins->close();

    $inviterName = (string) ($user['FullName'] ?? 'A team leader');
    create_notification(
        $conn,
        (string) $targetStudent['Account_ID'],
        'TEAM_INVITATION_RECEIVED',
        "Team Invitation: \"{$team['TeamName']}\"",
        "{$inviterName} invited you to join team \"{$team['TeamName']}\" for \"{$grouping['Title']}\".",
        $groupingId,
        $teamId,
        'student_applications.php'
    );

    json_response([
        'success'       => true,
        'invitation_id' => $invId,
        'message'       => "Invitation sent to {$targetStudent['StudentName']} ({$targetStudent['MatricNumber']}).",
    ]);
}

// accept / decline
$invitationId = trim((string) ($body['invitation_id'] ?? ''));
if ($invitationId === '') {
    json_response(['success' => false, 'message' => 'Invitation ID is required.'], 422);
}

$invStmt = $conn->prepare("
    SELECT ti.*, t.TeamName, gp.Title AS GroupingTitle, s.Account_ID AS InviterAccount_ID
    FROM TEAM_INVITATION ti
    INNER JOIN TEAM t ON t.Team_ID = ti.Team_ID
    INNER JOIN GROUPING_PROJECT gp ON gp.Grouping_ID = ti.Grouping_ID
    INNER JOIN STUDENT s ON s.Student_ID = ti.InvitedByStudent_ID
    WHERE ti.Invitation_ID = ? AND ti.InvitedStudent_ID = ?
    LIMIT 1
");
$invStmt->bind_param('ss', $invitationId, $studentId);
$invStmt->execute();
$inv = $invStmt->get_result()->fetch_assoc();
$invStmt->close();

if (!$inv || $inv['InvitationStatus'] !== 'PENDING') {
    json_response(['success' => false, 'message' => 'Invitation not found or already responded to.'], 404);
}

if ($action === 'decline') {
    $upd = $conn->prepare("UPDATE TEAM_INVITATION SET InvitationStatus = 'DECLINED', RespondedAt = NOW() WHERE Invitation_ID = ? AND InvitationStatus = 'PENDING'");
    $upd->bind_param('s', $invitationId);
    $upd->execute();
    $upd->close();

    $myName = (string) ($user['FullName'] ?? 'A student');
    create_notification(
        $conn,
        (string) $inv['InviterAccount_ID'],
        'TEAM_INVITATION_DECLINED',
        "Invitation Declined — \"{$inv['TeamName']}\"",
        "{$myName} declined your invitation to join \"{$inv['TeamName']}\" for \"{$inv['GroupingTitle']}\".",
        (string) $inv['Grouping_ID'],
        (string) $inv['Team_ID'],
        'student_teams.php'
    );

    json_response(['success' => true, 'message' => 'Invitation declined.']);
}

// action === 'accept'
$me = get_student_profile($conn, (string) $user['Account_ID']);
if (!$me) {
    json_response(['success' => false, 'message' => 'Student profile not found.'], 404);
}

$res = accept_student_into_team(
    $conn,
    (string) $inv['Grouping_ID'],
    (string) $inv['Team_ID'],
    $me,
    'INVITATION',
    $invitationId,
    null
);

if (!$res['success']) {
    json_response(['success' => false, 'message' => $res['message']], 422);
}

json_response($res);
