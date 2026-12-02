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
$teamName   = trim((string) ($body['team_name'] ?? ''));
$studentIds = is_array($body['student_ids'] ?? null)
    ? array_values(array_unique(array_filter(array_map('strval', $body['student_ids']))))
    : [];

if ($groupingId === '') {
    json_response(['success' => false, 'message' => 'Grouping ID is required.'], 422);
}
if ($teamName === '' || mb_strlen($teamName) > 100) {
    json_response(['success' => false, 'message' => 'Team name is required (max 100 characters).'], 422);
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

foreach ($studentIds as $sid) {
    if (!isset($eligibleMap[$sid])) {
        json_response(['success' => false, 'message' => 'One or more selected students are not eligible for this grouping.'], 422);
    }
}

try {
    $conn->begin_transaction();

    // Ensure none of the selected students are already in a team in this grouping
    if (count($studentIds) > 0) {
        $chkStmt = $conn->prepare("SELECT Student_ID FROM TEAM_MEMBER WHERE Grouping_ID = ? AND Student_ID = ? LIMIT 1");
        foreach ($studentIds as $sid) {
            $chkStmt->bind_param('ss', $groupingId, $sid);
            $chkStmt->execute();
            if ($chkStmt->get_result()->fetch_assoc()) {
                $chkStmt->close();
                $conn->rollback();
                json_response(['success' => false, 'message' => "{$eligibleMap[$sid]['StudentName']} is already in a team for this grouping."], 409);
            }
        }
        $chkStmt->close();
    }

    $teamId       = generate_uuid();
    $leaderId     = count($studentIds) > 0 ? $studentIds[0] : null;
    $teamStatus   = count($studentIds) >= (int) $grouping['MaxGroupSize'] ? 'FULL' : 'RECRUITING';

    $insTeam = $conn->prepare("
        INSERT INTO TEAM (Team_ID, Grouping_ID, TeamName, LeaderStudent_ID, TeamStatus)
        VALUES (?, ?, ?, ?, ?)
    ");
    $insTeam->bind_param('sssss', $teamId, $groupingId, $teamName, $leaderId, $teamStatus);
    $insTeam->execute();
    $insTeam->close();

    $selectedMembers = [];
    if (count($studentIds) > 0) {
        $insMem = $conn->prepare("
            INSERT INTO TEAM_MEMBER (TeamMember_ID, Grouping_ID, Team_ID, Student_ID, IsLeader, AssignedByLecturer)
            VALUES (?, ?, ?, ?, ?, 1)
        ");

        foreach ($studentIds as $idx => $sid) {
            $tmId     = generate_uuid();
            $isLeader = ($idx === 0) ? 1 : 0;
            $insMem->bind_param('ssssi', $tmId, $groupingId, $teamId, $sid, $isLeader);
            $insMem->execute();
            $selectedMembers[] = $eligibleMap[$sid];

            create_notification(
                $conn,
                (string) $eligibleMap[$sid]['Account_ID'],
                'TEAM_MEMBER_ADDED',
                "Assigned to Team \"{$teamName}\"",
                "Your lecturer created team \"{$teamName}\" in \"{$grouping['Title']}\" and assigned you" . ($isLeader ? ' as Team Leader.' : ' as a member.'),
                $groupingId,
                $teamId,
                'dashboard.php'
            );
        }
        $insMem->close();
    }

    $conn->commit();

    $eval = evaluate_team_conditions($grouping, $selectedMembers);

    json_response([
        'success'  => true,
        'team_id'  => $teamId,
        'warnings' => $eval['warnings'],
        'message'  => "Team \"{$teamName}\" created successfully.",
    ]);
} catch (Throwable $e) {
    $conn->rollback();
    json_response(['success' => false, 'message' => 'Failed to create team.'], 500);
}
