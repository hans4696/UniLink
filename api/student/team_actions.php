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
$teamId = trim((string) ($body['team_id'] ?? ''));

if ($teamId === '' || !in_array($action, ['update_chat', 'remove_member', 'leave_team'], true)) {
    json_response(['success' => false, 'message' => 'Invalid team action.'], 422);
}

$conn = get_db();

$tStmt = $conn->prepare("SELECT * FROM TEAM WHERE Team_ID = ? LIMIT 1");
$tStmt->bind_param('s', $teamId);
$tStmt->execute();
$team = $tStmt->get_result()->fetch_assoc();
$tStmt->close();

if (!$team) {
    json_response(['success' => false, 'message' => 'Team not found.'], 404);
}

$groupingId = (string) $team['Grouping_ID'];
$grouping   = get_grouping_by_id($conn, $groupingId);
if (!$grouping) {
    json_response(['success' => false, 'message' => 'Grouping not found.'], 404);
}

if ($action === 'update_chat') {
    if ($team['LeaderStudent_ID'] !== $studentId) {
        json_response(['success' => false, 'message' => 'Only the Team Leader can edit group chat details.'], 403);
    }

    $platform = trim((string) ($body['chat_platform'] ?? ''));
    $link     = trim((string) ($body['chat_link'] ?? ''));
    $note     = trim((string) ($body['team_note'] ?? ''));

    $validPlatforms = ['WhatsApp', 'Telegram', 'WeChat', 'Discord', 'Other'];
    $platformVal    = in_array($platform, $validPlatforms, true) ? $platform : null;
    $linkVal        = $link !== '' ? $link : null;
    $noteVal        = $note !== '' ? $note : null;

    if ($linkVal !== null && !filter_var($linkVal, FILTER_VALIDATE_URL)) {
        json_response(['success' => false, 'message' => 'Please enter a valid URL starting with http:// or https://.'], 422);
    }

    $upd = $conn->prepare("UPDATE TEAM SET ChatPlatform = ?, ChatLink = ?, TeamNote = ? WHERE Team_ID = ?");
    $upd->bind_param('ssss', $platformVal, $linkVal, $noteVal, $teamId);
    $upd->execute();
    $upd->close();

    json_response(['success' => true, 'message' => 'Group chat details saved!']);
}

// Both remove_member & leave_team require grouping to be unlocked
$lockStatus = compute_effective_lock_status($grouping);
if ($lockStatus['isLocked']) {
    json_response(['success' => false, 'message' => 'This grouping is locked; team membership cannot be changed.'], 403);
}

$members = get_team_members_enriched($conn, $teamId, $grouping);

if ($action === 'remove_member') {
    if ($team['LeaderStudent_ID'] !== $studentId) {
        json_response(['success' => false, 'message' => 'Only the Team Leader can remove members.'], 403);
    }

    $targetStudentId = trim((string) ($body['student_id'] ?? ''));
    if ($targetStudentId === '' || $targetStudentId === $studentId) {
        json_response(['success' => false, 'message' => 'Invalid target member.'], 422);
    }

    $targetRow = null;
    $remaining = [];
    foreach ($members as $m) {
        if ($m['Student_ID'] === $targetStudentId) {
            $targetRow = $m;
        } else {
            $remaining[] = $m;
        }
    }

    if (!$targetRow) {
        json_response(['success' => false, 'message' => 'Member not found in this team.'], 404);
    }
    if ((int) $targetRow['AssignedByLecturer'] === 1) {
        json_response(['success' => false, 'message' => 'This member was assigned by your lecturer and cannot be removed.'], 403);
    }

    try {
        $conn->begin_transaction();

        $del = $conn->prepare("DELETE FROM TEAM_MEMBER WHERE TeamMember_ID = ?");
        $del->bind_param('s', $targetRow['TeamMember_ID']);
        $del->execute();
        $del->close();

        $newCount  = count($remaining);
        $newStatus = $newCount >= (int) $grouping['MaxGroupSize'] ? 'FULL' : 'RECRUITING';
        $updT      = $conn->prepare("UPDATE TEAM SET TeamStatus = ? WHERE Team_ID = ?");
        $updT->bind_param('ss', $newStatus, $teamId);
        $updT->execute();
        $updT->close();

        create_notification(
            $conn,
            (string) $targetRow['Account_ID'],
            'TEAM_MEMBER_REMOVED',
            "Removed from Team \"{$team['TeamName']}\"",
            "You were removed from team \"{$team['TeamName']}\" for \"{$grouping['Title']}\".",
            $groupingId,
            $teamId,
            'student_explore.php'
        );

        notify_accounts(
            $conn,
            array_column($remaining, 'Account_ID'),
            'TEAM_MEMBER_REMOVED',
            "Member Removed from \"{$team['TeamName']}\"",
            "{$targetRow['StudentName']} was removed from your team \"{$team['TeamName']}\".",
            $groupingId,
            $teamId,
            'student_teams.php'
        );

        $conn->commit();
        json_response(['success' => true, 'message' => "{$targetRow['StudentName']} removed from team."]);
    } catch (Throwable $e) {
        $conn->rollback();
        json_response(['success' => false, 'message' => 'Failed to remove team member.'], 500);
    }
}

// action === 'leave_team'
$meRow     = null;
$remaining = [];
foreach ($members as $m) {
    if ($m['Student_ID'] === $studentId) {
        $meRow = $m;
    } else {
        $remaining[] = $m;
    }
}

if (!$meRow) {
    json_response(['success' => false, 'message' => 'You are not a member of this team.'], 404);
}
if ((int) $meRow['AssignedByLecturer'] === 1) {
    json_response(['success' => false, 'message' => 'You were assigned by your lecturer and cannot leave without lecturer permission.'], 403);
}

try {
    $conn->begin_transaction();

    $delMem = $conn->prepare("DELETE FROM TEAM_MEMBER WHERE TeamMember_ID = ?");
    $delMem->bind_param('s', $meRow['TeamMember_ID']);
    $delMem->execute();
    $delMem->close();

    if (count($remaining) === 0) {
        // Empty team: delete team (cascades recruitment posts & invitations)
        $delTeam = $conn->prepare("DELETE FROM TEAM WHERE Team_ID = ?");
        $delTeam->bind_param('s', $teamId);
        $delTeam->execute();
        $delTeam->close();
    } else {
        // Re-sort remaining by JoinedAt ASC to promote earliest remaining member if leader left
        usort($remaining, static fn(array $a, array $b): int => strcmp((string) $a['JoinedAt'], (string) $b['JoinedAt']));

        if ((int) $meRow['IsLeader'] === 1 || $team['LeaderStudent_ID'] === $studentId) {
            $newLeader = $remaining[0];
            $prom = $conn->prepare("UPDATE TEAM_MEMBER SET IsLeader = 1 WHERE TeamMember_ID = ?");
            $prom->bind_param('s', $newLeader['TeamMember_ID']);
            $prom->execute();
            $prom->close();

            $updT = $conn->prepare("UPDATE TEAM SET LeaderStudent_ID = ? WHERE Team_ID = ?");
            $updT->bind_param('ss', $newLeader['Student_ID'], $teamId);
            $updT->execute();
            $updT->close();

            // Transfer post ownership to new leader so they can manage/edit/close open posts
            $updP = $conn->prepare("UPDATE RECRUITMENT_POST SET Student_ID = ? WHERE Team_ID = ? AND Student_ID = ?");
            $updP->bind_param('sss', $newLeader['Student_ID'], $teamId, $studentId);
            $updP->execute();
            $updP->close();

            create_notification(
                $conn,
                (string) $newLeader['Account_ID'],
                'LEADER_PROMOTED',
                "You Are Now Team Leader of \"{$team['TeamName']}\"",
                "{$meRow['StudentName']} left team \"{$team['TeamName']}\" in \"{$grouping['Title']}\". You have been promoted to Team Leader.",
                $groupingId,
                $teamId,
                'student_teams.php'
            );
        }

        $newCount  = count($remaining);
        $newStatus = $newCount >= (int) $grouping['MaxGroupSize'] ? 'FULL' : 'RECRUITING';
        $updS      = $conn->prepare("UPDATE TEAM SET TeamStatus = ? WHERE Team_ID = ?");
        $updS->bind_param('ss', $newStatus, $teamId);
        $updS->execute();
        $updS->close();

        notify_accounts(
            $conn,
            array_column($remaining, 'Account_ID'),
            'MEMBER_LEFT_TEAM',
            "Member Left \"{$team['TeamName']}\"",
            "{$meRow['StudentName']} has left your team \"{$team['TeamName']}\" for \"{$grouping['Title']}\".",
            $groupingId,
            $teamId,
            'student_teams.php'
        );
    }

    $conn->commit();
    json_response(['success' => true, 'message' => "You have left team \"{$team['TeamName']}\"."]);
} catch (Throwable $e) {
    $conn->rollback();
    json_response(['success' => false, 'message' => 'Failed to leave team.'], 500);
}
