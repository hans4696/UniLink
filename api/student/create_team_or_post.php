<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/student_helpers.php';

$user      = require_student_api();
$studentId = (string) $user['Student_ID'];
$body      = get_json_input();
require_post_and_csrf($body);

$conn       = get_db();
$student    = get_student_profile($conn, (string) $user['Account_ID']);
$groupingId = trim((string) ($body['grouping_id'] ?? ''));
$mode       = strtolower(trim((string) ($body['mode'] ?? 'post'))); // 'post' or 'private_team'
$teamName   = trim((string) ($body['team_name'] ?? ''));
$postTitle  = trim((string) ($body['post_title'] ?? ''));
$postDesc   = trim((string) ($body['description'] ?? ''));
$skillIds   = is_array($body['skill_ids'] ?? null)
    ? array_values(array_unique(array_filter(array_map('strval', $body['skill_ids']))))
    : [];

if (!$student || $groupingId === '') {
    json_response(['success' => false, 'message' => 'Invalid request parameters.'], 422);
}
if ($teamName === '' || mb_strlen($teamName) > 100) {
    json_response(['success' => false, 'message' => 'Team name is required (max 100 characters).'], 422);
}
if ($mode === 'post' && ($postTitle === '' || mb_strlen($postTitle) > 150)) {
    json_response(['success' => false, 'message' => 'Post title is required (max 150 characters).'], 422);
}

$grouping = get_grouping_by_id($conn, $groupingId);
if (!$grouping) {
    json_response(['success' => false, 'message' => 'Grouping not found.'], 404);
}

$lockStatus = compute_effective_lock_status($grouping);
if ($lockStatus['isLocked']) {
    json_response(['success' => false, 'message' => 'This grouping is currently locked.'], 403);
}

// Verify eligibility for this grouping
if ($grouping['GroupingType'] === 'COURSE') {
    $occStmt = $conn->prepare("
        SELECT e.Occ_ID
        FROM ENROL e
        INNER JOIN GROUPING_OCC go ON go.Occ_ID = e.Occ_ID
        WHERE e.Student_ID = ? AND go.Grouping_ID = ? AND e.EnrolStatus = 'ACTIVE'
        LIMIT 1
    ");
    $occStmt->bind_param('ss', $studentId, $groupingId);
    $occStmt->execute();
    $enrolled = $occStmt->get_result()->fetch_assoc();
    $occStmt->close();
    if (!$enrolled) {
        json_response(['success' => false, 'message' => 'You are not enrolled in an eligible OCC for this grouping.'], 403);
    }
} else {
    if (!is_student_eligible_for_event($grouping, $student)) {
        json_response(['success' => false, 'message' => 'You are not in the target audience for this event.'], 403);
    }
}

if (get_student_team_in_grouping($conn, $groupingId, $studentId)) {
    json_response(['success' => false, 'message' => 'You are already in a team for this grouping.'], 409);
}

try {
    $conn->begin_transaction();

    $teamId     = generate_uuid();
    $teamStatus = ((int) $grouping['MaxGroupSize'] <= 1) ? 'FULL' : 'RECRUITING';

    $insTeam = $conn->prepare("
        INSERT INTO TEAM (Team_ID, Grouping_ID, TeamName, LeaderStudent_ID, TeamStatus)
        VALUES (?, ?, ?, ?, ?)
    ");
    $insTeam->bind_param('sssss', $teamId, $groupingId, $teamName, $studentId, $teamStatus);
    $insTeam->execute();
    $insTeam->close();

    $tmId   = generate_uuid();
    $insMem = $conn->prepare("
        INSERT INTO TEAM_MEMBER (TeamMember_ID, Grouping_ID, Team_ID, Student_ID, IsLeader, AssignedByLecturer)
        VALUES (?, ?, ?, ?, 1, 0)
    ");
    $insMem->bind_param('ssss', $tmId, $groupingId, $teamId, $studentId);
    $insMem->execute();
    $insMem->close();

    $postId = null;
    if ($mode === 'post') {
        $postId     = generate_uuid();
        $postStatus = ($teamStatus === 'FULL') ? 'FULL' : 'OPEN';
        $closeReason = ($teamStatus === 'FULL') ? 'TEAM_FULL' : 'NONE';
        $descVal    = $postDesc !== '' ? $postDesc : null;

        $insPost = $conn->prepare("
            INSERT INTO RECRUITMENT_POST (
                Post_ID, Grouping_ID, Team_ID, Student_ID, Title, Description,
                PostStatus, IsReposted, CloseReason
            ) VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?)
        ");
        $insPost->bind_param('ssssssss', $postId, $groupingId, $teamId, $studentId, $postTitle, $descVal, $postStatus, $closeReason);
        $insPost->execute();
        $insPost->close();

        if (count($skillIds) > 0) {
            $chkSkill = $conn->prepare("SELECT Skill_ID FROM SKILL WHERE Skill_ID = ? LIMIT 1");
            $insSkill = $conn->prepare("INSERT INTO RECRUITMENT_POST_SKILL (PostSkill_ID, Post_ID, Skill_ID) VALUES (?, ?, ?)");
            foreach ($skillIds as $sid) {
                $chkSkill->bind_param('s', $sid);
                $chkSkill->execute();
                if ($chkSkill->get_result()->fetch_assoc()) {
                    $psId = generate_uuid();
                    $insSkill->bind_param('sss', $psId, $postId, $sid);
                    $insSkill->execute();
                }
            }
            $chkSkill->close();
            $insSkill->close();
        }
    }

    $conn->commit();

    json_response([
        'success'  => true,
        'team_id'  => $teamId,
        'post_id'  => $postId,
        'redirect' => $mode === 'private_team' ? 'student_teams.php' : null,
        'message'  => $mode === 'private_team'
            ? "Private team \"{$teamName}\" created! You can now invite teammates."
            : "Recruitment post \"{$postTitle}\" published.",
    ]);
} catch (Throwable $e) {
    $conn->rollback();
    json_response(['success' => false, 'message' => 'Failed to create team. Please try again.'], 500);
}
