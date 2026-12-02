<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/student_helpers.php';

$user      = require_student_api();
$studentId = (string) $user['Student_ID'];
$body      = get_json_input();
require_post_and_csrf($body);

$action = strtolower(trim((string) ($body['action'] ?? 'create')));
if (!in_array($action, ['create', 'update', 'delete'], true)) {
    json_response(['success' => false, 'message' => 'Invalid event action.'], 422);
}

$conn       = get_db();
$activeTerm = get_active_term($conn);

if ($action === 'delete') {
    $gid = trim((string) ($body['grouping_id'] ?? ''));
    if ($gid === '') {
        json_response(['success' => false, 'message' => 'Event ID is required.'], 422);
    }

    $del = $conn->prepare("DELETE FROM GROUPING_PROJECT WHERE Grouping_ID = ? AND CreatedByStudent_ID = ? AND GroupingType = 'EVENT'");
    $del->bind_param('ss', $gid, $studentId);
    $del->execute();
    $affected = $del->affected_rows;
    $del->close();

    if ($affected !== 1) {
        json_response(['success' => false, 'message' => 'Event not found or unauthorized.'], 404);
    }
    json_response(['success' => true, 'message' => 'Custom event deleted.']);
}

if (!$activeTerm) {
    json_response(['success' => false, 'message' => 'No active academic term configured.'], 400);
}
$termId = (string) $activeTerm['Term_ID'];

$validation = validate_grouping_conditions($body);
if (!$validation['valid']) {
    json_response(['success' => false, 'message' => $validation['errors'][0], 'errors' => $validation['errors']], 422);
}
$norm = $validation['normalized'];

$skillIds = is_array($body['skill_ids'] ?? null)
    ? array_values(array_unique(array_filter(array_map('strval', $body['skill_ids']))))
    : [];

if ($action === 'update') {
    $gid = trim((string) ($body['grouping_id'] ?? ''));
    if ($gid === '') {
        json_response(['success' => false, 'message' => 'Event ID is required.'], 422);
    }

    $chk = $conn->prepare("SELECT Grouping_ID FROM GROUPING_PROJECT WHERE Grouping_ID = ? AND CreatedByStudent_ID = ? AND GroupingType = 'EVENT' LIMIT 1");
    $chk->bind_param('ss', $gid, $studentId);
    $chk->execute();
    if (!$chk->get_result()->fetch_assoc()) {
        $chk->close();
        json_response(['success' => false, 'message' => 'Event not found or unauthorized.'], 404);
    }
    $chk->close();

    $deadlineProcessed = ($norm['Deadline'] === null || strtotime($norm['Deadline']) > time()) ? 0 : 1;

    $upd = $conn->prepare("
        UPDATE GROUPING_PROJECT
        SET Title = ?, Description = ?, MinGroupSize = ?, MaxGroupSize = ?,
            GenderRule = ?, MinMale = ?, MaxMale = ?, MinFemale = ?, MaxFemale = ?,
            NationalityRule = ?, MaxLocal = ?, MaxForeign = ?, Deadline = ?, DeadlineProcessed = ?
        WHERE Grouping_ID = ? AND CreatedByStudent_ID = ?
    ");
    $upd->bind_param(
        'ssiisiiiisiisiss',
        $norm['Title'],
        $norm['Description'],
        $norm['MinGroupSize'],
        $norm['MaxGroupSize'],
        $norm['GenderRule'],
        $norm['MinMale'],
        $norm['MaxMale'],
        $norm['MinFemale'],
        $norm['MaxFemale'],
        $norm['NationalityRule'],
        $norm['MaxLocal'],
        $norm['MaxForeign'],
        $norm['Deadline'],
        $deadlineProcessed,
        $gid,
        $studentId
    );
    $upd->execute();
    $upd->close();

    json_response(['success' => true, 'message' => 'Event conditions updated.']);
}

// action === 'create'
$teamName  = trim((string) ($body['team_name'] ?? ''));
$postTitle = trim((string) ($body['post_title'] ?? $norm['Title']));
if ($teamName === '' || mb_strlen($teamName) > 100) {
    $teamName = mb_substr($norm['Title'], 0, 80) . ' Team';
}
if ($postTitle === '') {
    $postTitle = $norm['Title'];
}

try {
    $conn->begin_transaction();

    $gid = generate_uuid();
    $insGp = $conn->prepare("
        INSERT INTO GROUPING_PROJECT (
            Grouping_ID, Term_ID, Tutor_ID, CreatedByStudent_ID, GroupingType, Course_ID,
            Title, Description, MinGroupSize, MaxGroupSize, OccRule,
            GenderRule, MinMale, MaxMale, MinFemale, MaxFemale,
            NationalityRule, MaxLocal, MaxForeign, TargetAudienceType, TargetStudyLevel,
            Deadline, LockOverride, DeadlineProcessed
        ) VALUES (?, ?, NULL, ?, 'EVENT', NULL, ?, ?, ?, ?, 'NOT_APPLICABLE', ?, ?, ?, ?, ?, ?, ?, ?, 'ALL', NULL, ?, 'AUTO', 0)
    ");
    $insGp->bind_param(
        'sssssiisiiiisiis',
        $gid,
        $termId,
        $studentId,
        $norm['Title'],
        $norm['Description'],
        $norm['MinGroupSize'],
        $norm['MaxGroupSize'],
        $norm['GenderRule'],
        $norm['MinMale'],
        $norm['MaxMale'],
        $norm['MinFemale'],
        $norm['MaxFemale'],
        $norm['NationalityRule'],
        $norm['MaxLocal'],
        $norm['MaxForeign'],
        $norm['Deadline']
    );
    $insGp->execute();
    $insGp->close();

    $teamId     = generate_uuid();
    $teamStatus = ($norm['MaxGroupSize'] <= 1) ? 'FULL' : 'RECRUITING';
    $insTeam    = $conn->prepare("INSERT INTO TEAM (Team_ID, Grouping_ID, TeamName, LeaderStudent_ID, TeamStatus) VALUES (?, ?, ?, ?, ?)");
    $insTeam->bind_param('sssss', $teamId, $gid, $teamName, $studentId, $teamStatus);
    $insTeam->execute();
    $insTeam->close();

    $tmId   = generate_uuid();
    $insMem = $conn->prepare("INSERT INTO TEAM_MEMBER (TeamMember_ID, Grouping_ID, Team_ID, Student_ID, IsLeader, AssignedByLecturer) VALUES (?, ?, ?, ?, 1, 0)");
    $insMem->bind_param('ssss', $tmId, $gid, $teamId, $studentId);
    $insMem->execute();
    $insMem->close();

    $postId      = generate_uuid();
    $postStatus  = ($teamStatus === 'FULL') ? 'FULL' : 'OPEN';
    $closeReason = ($teamStatus === 'FULL') ? 'TEAM_FULL' : 'NONE';
    $insPost     = $conn->prepare("
        INSERT INTO RECRUITMENT_POST (Post_ID, Grouping_ID, Team_ID, Student_ID, Title, Description, PostStatus, IsReposted, CloseReason)
        VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?)
    ");
    $insPost->bind_param('ssssssss', $postId, $gid, $teamId, $studentId, $postTitle, $norm['Description'], $postStatus, $closeReason);
    $insPost->execute();
    $insPost->close();

    if (count($skillIds) > 0) {
        $chkSk = $conn->prepare("SELECT Skill_ID FROM SKILL WHERE Skill_ID = ? LIMIT 1");
        $insSk = $conn->prepare("INSERT INTO RECRUITMENT_POST_SKILL (PostSkill_ID, Post_ID, Skill_ID) VALUES (?, ?, ?)");
        foreach ($skillIds as $sid) {
            $chkSk->bind_param('s', $sid);
            $chkSk->execute();
            if ($chkSk->get_result()->fetch_assoc()) {
                $psId = generate_uuid();
                $insSk->bind_param('sss', $psId, $postId, $sid);
                $insSk->execute();
            }
        }
        $chkSk->close();
        $insSk->close();
    }

    $conn->commit();
    json_response([
        'success'     => true,
        'grouping_id' => $gid,
        'post_id'     => $postId,
        'message'     => "Custom event \"{$norm['Title']}\" created and recruitment post published!",
    ]);
} catch (Throwable $e) {
    $conn->rollback();
    json_response(['success' => false, 'message' => 'Failed to create custom event.'], 500);
}
