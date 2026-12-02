<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/lecturer_helpers.php';

$user    = require_lecturer_api();
$tutorId = (string) $user['Tutor_ID'];
$body    = get_json_input();
require_post_and_csrf($body);

$groupingId = trim((string) ($body['grouping_id'] ?? ''));
$action     = strtolower(trim((string) ($body['action'] ?? '')));
$studentId  = trim((string) ($body['student_id'] ?? ''));

if ($groupingId === '' || $studentId === '' || !in_array($action, ['add', 'move', 'remove'], true)) {
    json_response(['success' => false, 'message' => 'Missing or invalid parameters.'], 422);
}

$conn     = get_db();
$grouping = get_grouping_with_ownership($conn, $groupingId, $tutorId);
if (!$grouping) {
    json_response(['success' => false, 'message' => 'Grouping not found or access denied.'], 404);
}

$eligibleStudents = get_eligible_students_for_grouping($conn, $grouping);
$eligibleMap      = [];
foreach ($eligibleStudents as $es) {
    $eligibleMap[$es['Student_ID']] = $es;
}

$maxGroupSize = (int) $grouping['MaxGroupSize'];

/**
 * Helper to fetch ordered members of a team inside the transaction.
 */
function fetch_team_members_tx(mysqli $conn, string $teamId): array
{
    $stmt = $conn->prepare("
        SELECT tm.TeamMember_ID, tm.Student_ID, tm.IsLeader, tm.JoinedAt, s.Account_ID, s.StudentName
        FROM TEAM_MEMBER tm
        INNER JOIN STUDENT s ON s.Student_ID = tm.Student_ID
        WHERE tm.Team_ID = ?
        ORDER BY tm.JoinedAt ASC
    ");
    $stmt->bind_param('s', $teamId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/**
 * Helper to fetch a team row inside the grouping.
 */
function fetch_team_tx(mysqli $conn, string $teamId, string $groupingId): ?array
{
    $stmt = $conn->prepare("
        SELECT Team_ID, TeamName, LeaderStudent_ID, TeamStatus
        FROM TEAM
        WHERE Team_ID = ? AND Grouping_ID = ?
        LIMIT 1
    ");
    $stmt->bind_param('ss', $teamId, $groupingId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

try {
    $conn->begin_transaction();

    $warnings = [];

    if ($action === 'add') {
        $targetTeamId = trim((string) ($body['target_team_id'] ?? ''));
        if ($targetTeamId === '') {
            $conn->rollback();
            json_response(['success' => false, 'message' => 'Target team is required.'], 422);
        }
        if (!isset($eligibleMap[$studentId])) {
            $conn->rollback();
            json_response(['success' => false, 'message' => 'Student is not eligible for this grouping.'], 422);
        }

        $targetTeam = fetch_team_tx($conn, $targetTeamId, $groupingId);
        if (!$targetTeam) {
            $conn->rollback();
            json_response(['success' => false, 'message' => 'Target team not found.'], 404);
        }

        // Ensure not already in a team in this grouping
        $dupStmt = $conn->prepare("SELECT TeamMember_ID FROM TEAM_MEMBER WHERE Grouping_ID = ? AND Student_ID = ? LIMIT 1");
        $dupStmt->bind_param('ss', $groupingId, $studentId);
        $dupStmt->execute();
        if ($dupStmt->get_result()->fetch_assoc()) {
            $dupStmt->close();
            $conn->rollback();
            json_response(['success' => false, 'message' => 'Student is already assigned to a team in this grouping.'], 409);
        }
        $dupStmt->close();

        $existingMembers = fetch_team_members_tx($conn, $targetTeamId);
        $promoteFirst    = (count($existingMembers) === 0 || empty($targetTeam['LeaderStudent_ID'])) ? 1 : 0;

        $tmId = generate_uuid();
        $insStmt = $conn->prepare("
            INSERT INTO TEAM_MEMBER (TeamMember_ID, Grouping_ID, Team_ID, Student_ID, IsLeader, AssignedByLecturer)
            VALUES (?, ?, ?, ?, ?, 1)
        ");
        $insStmt->bind_param('ssssi', $tmId, $groupingId, $targetTeamId, $studentId, $promoteFirst);
        $insStmt->execute();
        $insStmt->close();

        $newCount  = count($existingMembers) + 1;
        $newStatus = $newCount >= $maxGroupSize ? 'FULL' : 'RECRUITING';

        if ($promoteFirst === 1) {
            $updTeam = $conn->prepare("UPDATE TEAM SET LeaderStudent_ID = ?, TeamStatus = ? WHERE Team_ID = ?");
            $updTeam->bind_param('sss', $studentId, $newStatus, $targetTeamId);
        } else {
            $updTeam = $conn->prepare("UPDATE TEAM SET TeamStatus = ? WHERE Team_ID = ?");
            $updTeam->bind_param('ss', $newStatus, $targetTeamId);
        }
        $updTeam->execute();
        $updTeam->close();

        // Notification Matrix: affected student + all existing destination members
        $studentInfo = $eligibleMap[$studentId];
        create_notification(
            $conn,
            (string) $studentInfo['Account_ID'],
            'TEAM_MEMBER_ADDED',
            "Added to Team \"{$targetTeam['TeamName']}\"",
            "Your lecturer assigned you to team \"{$targetTeam['TeamName']}\" in \"{$grouping['Title']}\"" . ($promoteFirst ? ' as Team Leader.' : '.'),
            $groupingId,
            $targetTeamId,
            'dashboard.php'
        );

        $existingAccIds = array_column($existingMembers, 'Account_ID');
        notify_accounts(
            $conn,
            $existingAccIds,
            'TEAM_MEMBER_ADDED',
            "New Member Added to \"{$targetTeam['TeamName']}\"",
            "{$studentInfo['StudentName']} ({$studentInfo['MatricNumber']}) was added to your team \"{$targetTeam['TeamName']}\" by your lecturer.",
            $groupingId,
            $targetTeamId,
            'dashboard.php'
        );

        $conn->commit();

        // Evaluate updated team for any rule warnings
        $allTeams = get_grouping_teams_with_members($conn, $grouping);
        foreach ($allTeams as $t) {
            if ($t['Team_ID'] === $targetTeamId) {
                $warnings = $t['Evaluation']['warnings'];
                break;
            }
        }

        json_response([
            'success'  => true,
            'warnings' => $warnings,
            'message'  => "{$studentInfo['StudentName']} added to {$targetTeam['TeamName']}.",
        ]);
    }

    if ($action === 'remove') {
        $teamId = trim((string) ($body['team_id'] ?? ''));
        $team   = fetch_team_tx($conn, $teamId, $groupingId);
        if (!$team) {
            $conn->rollback();
            json_response(['success' => false, 'message' => 'Team not found.'], 404);
        }

        $membersBefore = fetch_team_members_tx($conn, $teamId);
        $removedRow    = null;
        $remaining     = [];
        foreach ($membersBefore as $m) {
            if ($m['Student_ID'] === $studentId) {
                $removedRow = $m;
            } else {
                $remaining[] = $m;
            }
        }

        if (!$removedRow) {
            $conn->rollback();
            json_response(['success' => false, 'message' => 'Student is not a member of this team.'], 404);
        }

        $wasFullBefore = (count($membersBefore) >= $maxGroupSize) || ($team['TeamStatus'] === 'FULL');

        $delStmt = $conn->prepare("DELETE FROM TEAM_MEMBER WHERE TeamMember_ID = ?");
        $delStmt->bind_param('s', $removedRow['TeamMember_ID']);
        $delStmt->execute();
        $delStmt->close();

        // Leader Auto-Promotion (Section 7.D)
        $currentLeaderAccountId = null;
        if ((int) $removedRow['IsLeader'] === 1) {
            if (count($remaining) > 0) {
                $newLeader = $remaining[0];
                $promStmt  = $conn->prepare("UPDATE TEAM_MEMBER SET IsLeader = 1 WHERE TeamMember_ID = ?");
                $promStmt->bind_param('s', $newLeader['TeamMember_ID']);
                $promStmt->execute();
                $promStmt->close();

                $updLeader = $conn->prepare("UPDATE TEAM SET LeaderStudent_ID = ? WHERE Team_ID = ?");
                $updLeader->bind_param('ss', $newLeader['Student_ID'], $teamId);
                $updLeader->execute();
                $updLeader->close();

                $currentLeaderAccountId = (string) $newLeader['Account_ID'];

                create_notification(
                    $conn,
                    $currentLeaderAccountId,
                    'LEADER_PROMOTED',
                    "You Are Now Team Leader of \"{$team['TeamName']}\"",
                    "The previous leader left team \"{$team['TeamName']}\" in \"{$grouping['Title']}\". You have been automatically promoted to Team Leader.",
                    $groupingId,
                    $teamId,
                    'dashboard.php'
                );
            } else {
                $updLeader = $conn->prepare("UPDATE TEAM SET LeaderStudent_ID = NULL WHERE Team_ID = ?");
                $updLeader->bind_param('s', $teamId);
                $updLeader->execute();
                $updLeader->close();
            }
        } else {
            foreach ($remaining as $rm) {
                if ((int) $rm['IsLeader'] === 1 || $rm['Student_ID'] === $team['LeaderStudent_ID']) {
                    $currentLeaderAccountId = (string) $rm['Account_ID'];
                    break;
                }
            }
        }

        // Update TeamStatus & check if full team opened again (Section 7.E.3)
        $newCount  = count($remaining);
        $newStatus = $newCount >= $maxGroupSize ? 'FULL' : 'RECRUITING';
        $updStatus = $conn->prepare("UPDATE TEAM SET TeamStatus = ? WHERE Team_ID = ?");
        $updStatus->bind_param('ss', $newStatus, $teamId);
        $updStatus->execute();
        $updStatus->close();

        if ($wasFullBefore && $newCount < $maxGroupSize && $currentLeaderAccountId !== null) {
            create_notification(
                $conn,
                $currentLeaderAccountId,
                'TEAM_OPENED_REPOST',
                "Slot Opened in Team \"{$team['TeamName']}\"",
                "Your team \"{$team['TeamName']}\" in \"{$grouping['Title']}\" now has an open slot ({$newCount}/{$maxGroupSize}). You can re-publish your recruitment post.",
                $groupingId,
                $teamId,
                'dashboard.php'
            );
        }

        // Notification Matrix: affected student + remaining origin team members
        create_notification(
            $conn,
            (string) $removedRow['Account_ID'],
            'TEAM_MEMBER_REMOVED',
            "Removed from Team \"{$team['TeamName']}\"",
            "Your lecturer removed you from team \"{$team['TeamName']}\" in \"{$grouping['Title']}\".",
            $groupingId,
            $teamId,
            'dashboard.php'
        );

        notify_accounts(
            $conn,
            array_column($remaining, 'Account_ID'),
            'TEAM_MEMBER_REMOVED',
            "Member Removed from \"{$team['TeamName']}\"",
            "{$removedRow['StudentName']} was removed from your team \"{$team['TeamName']}\" by your lecturer.",
            $groupingId,
            $teamId,
            'dashboard.php'
        );

        $conn->commit();

        $allTeams = get_grouping_teams_with_members($conn, $grouping);
        foreach ($allTeams as $t) {
            if ($t['Team_ID'] === $teamId) {
                $warnings = $t['Evaluation']['warnings'];
                break;
            }
        }

        json_response([
            'success'  => true,
            'warnings' => $warnings,
            'message'  => "{$removedRow['StudentName']} removed from {$team['TeamName']}.",
        ]);
    }

    // ACTION === 'move'
    $fromTeamId   = trim((string) ($body['from_team_id'] ?? ''));
    $targetTeamId = trim((string) ($body['target_team_id'] ?? ''));

    if ($fromTeamId === '' || $targetTeamId === '' || $fromTeamId === $targetTeamId) {
        $conn->rollback();
        json_response(['success' => false, 'message' => 'Please select a different destination team.'], 422);
    }

    $fromTeam   = fetch_team_tx($conn, $fromTeamId, $groupingId);
    $targetTeam = fetch_team_tx($conn, $targetTeamId, $groupingId);
    if (!$fromTeam || !$targetTeam) {
        $conn->rollback();
        json_response(['success' => false, 'message' => 'Origin or destination team not found.'], 404);
    }

    $fromMembersBefore   = fetch_team_members_tx($conn, $fromTeamId);
    $targetMembersBefore = fetch_team_members_tx($conn, $targetTeamId);

    $movedRow      = null;
    $fromRemaining = [];
    foreach ($fromMembersBefore as $m) {
        if ($m['Student_ID'] === $studentId) {
            $movedRow = $m;
        } else {
            $fromRemaining[] = $m;
        }
    }

    if (!$movedRow) {
        $conn->rollback();
        json_response(['success' => false, 'message' => 'Student is not in the origin team.'], 404);
    }

    $wasFromFullBefore = (count($fromMembersBefore) >= $maxGroupSize) || ($fromTeam['TeamStatus'] === 'FULL');
    $targetNeedsLeader = (count($targetMembersBefore) === 0 || empty($targetTeam['LeaderStudent_ID'])) ? 1 : 0;

    // Move membership row cleanly
    $moveStmt = $conn->prepare("
        UPDATE TEAM_MEMBER
        SET Team_ID = ?, IsLeader = ?, AssignedByLecturer = 1
        WHERE TeamMember_ID = ?
    ");
    $moveStmt->bind_param('sis', $targetTeamId, $targetNeedsLeader, $movedRow['TeamMember_ID']);
    $moveStmt->execute();
    $moveStmt->close();

    // Handle Origin Team Leader Auto-Promotion
    $originLeaderAccountId = null;
    if ((int) $movedRow['IsLeader'] === 1) {
        if (count($fromRemaining) > 0) {
            $newOriginLeader = $fromRemaining[0];
            $promStmt = $conn->prepare("UPDATE TEAM_MEMBER SET IsLeader = 1 WHERE TeamMember_ID = ?");
            $promStmt->bind_param('s', $newOriginLeader['TeamMember_ID']);
            $promStmt->execute();
            $promStmt->close();

            $updOriginLeader = $conn->prepare("UPDATE TEAM SET LeaderStudent_ID = ? WHERE Team_ID = ?");
            $updOriginLeader->bind_param('ss', $newOriginLeader['Student_ID'], $fromTeamId);
            $updOriginLeader->execute();
            $updOriginLeader->close();

            $originLeaderAccountId = (string) $newOriginLeader['Account_ID'];

            create_notification(
                $conn,
                $originLeaderAccountId,
                'LEADER_PROMOTED',
                "You Are Now Team Leader of \"{$fromTeam['TeamName']}\"",
                "The previous leader was moved out of \"{$fromTeam['TeamName']}\". You have been promoted to Team Leader.",
                $groupingId,
                $fromTeamId,
                'dashboard.php'
            );
        } else {
            $updOriginLeader = $conn->prepare("UPDATE TEAM SET LeaderStudent_ID = NULL WHERE Team_ID = ?");
            $updOriginLeader->bind_param('s', $fromTeamId);
            $updOriginLeader->execute();
            $updOriginLeader->close();
        }
    } else {
        foreach ($fromRemaining as $rm) {
            if ((int) $rm['IsLeader'] === 1 || $rm['Student_ID'] === $fromTeam['LeaderStudent_ID']) {
                $originLeaderAccountId = (string) $rm['Account_ID'];
                break;
            }
        }
    }

    // Origin Team Status & Full->Open Repost Notification
    $fromNewCount  = count($fromRemaining);
    $fromNewStatus = $fromNewCount >= $maxGroupSize ? 'FULL' : 'RECRUITING';
    $updFromStatus = $conn->prepare("UPDATE TEAM SET TeamStatus = ? WHERE Team_ID = ?");
    $updFromStatus->bind_param('ss', $fromNewStatus, $fromTeamId);
    $updFromStatus->execute();
    $updFromStatus->close();

    if ($wasFromFullBefore && $fromNewCount < $maxGroupSize && $originLeaderAccountId !== null) {
        create_notification(
            $conn,
            $originLeaderAccountId,
            'TEAM_OPENED_REPOST',
            "Slot Opened in Team \"{$fromTeam['TeamName']}\"",
            "A slot opened up in \"{$fromTeam['TeamName']}\" ({$fromNewCount}/{$maxGroupSize}). You can re-publish your recruitment post.",
            $groupingId,
            $fromTeamId,
            'dashboard.php'
        );
    }

    // Destination Team Status & Leader
    $targetNewCount  = count($targetMembersBefore) + 1;
    $targetNewStatus = $targetNewCount >= $maxGroupSize ? 'FULL' : 'RECRUITING';
    if ($targetNeedsLeader === 1) {
        $updTarget = $conn->prepare("UPDATE TEAM SET LeaderStudent_ID = ?, TeamStatus = ? WHERE Team_ID = ?");
        $updTarget->bind_param('sss', $studentId, $targetNewStatus, $targetTeamId);
    } else {
        $updTarget = $conn->prepare("UPDATE TEAM SET TeamStatus = ? WHERE Team_ID = ?");
        $updTarget->bind_param('ss', $targetNewStatus, $targetTeamId);
    }
    $updTarget->execute();
    $updTarget->close();

    // Notification Matrix: affected student + original team + destination team
    create_notification(
        $conn,
        (string) $movedRow['Account_ID'],
        'TEAM_MEMBER_MOVED',
        "Moved to Team \"{$targetTeam['TeamName']}\"",
        "Your lecturer moved you from \"{$fromTeam['TeamName']}\" to \"{$targetTeam['TeamName']}\" in \"{$grouping['Title']}\".",
        $groupingId,
        $targetTeamId,
        'dashboard.php'
    );

    notify_accounts(
        $conn,
        array_column($fromRemaining, 'Account_ID'),
        'TEAM_MEMBER_MOVED',
        "Member Moved Out of \"{$fromTeam['TeamName']}\"",
        "{$movedRow['StudentName']} was moved from \"{$fromTeam['TeamName']}\" to \"{$targetTeam['TeamName']}\" by your lecturer.",
        $groupingId,
        $fromTeamId,
        'dashboard.php'
    );

    notify_accounts(
        $conn,
        array_column($targetMembersBefore, 'Account_ID'),
        'TEAM_MEMBER_MOVED',
        "Member Moved Into \"{$targetTeam['TeamName']}\"",
        "{$movedRow['StudentName']} was moved into your team \"{$targetTeam['TeamName']}\" by your lecturer.",
        $groupingId,
        $targetTeamId,
        'dashboard.php'
    );

    $conn->commit();

    $allTeams = get_grouping_teams_with_members($conn, $grouping);
    foreach ($allTeams as $t) {
        if ($t['Team_ID'] === $targetTeamId) {
            $warnings = $t['Evaluation']['warnings'];
            break;
        }
    }

    json_response([
        'success'  => true,
        'warnings' => $warnings,
        'message'  => "{$movedRow['StudentName']} moved from {$fromTeam['TeamName']} to {$targetTeam['TeamName']}.",
    ]);
} catch (Throwable $e) {
    $conn->rollback();
    json_response(['success' => false, 'message' => 'Failed to update team membership.'], 500);
}
