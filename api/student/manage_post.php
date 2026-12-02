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
$postId = trim((string) ($body['post_id'] ?? ''));

if ($postId === '' || !in_array($action, ['edit', 'close', 'republish'], true)) {
    json_response(['success' => false, 'message' => 'Invalid post action.'], 422);
}

$conn = get_db();

$stmt = $conn->prepare("
    SELECT rp.*, t.TeamName, t.LeaderStudent_ID, t.TeamStatus,
           (SELECT COUNT(*) FROM TEAM_MEMBER tm WHERE tm.Team_ID = t.Team_ID) AS MemberCount
    FROM RECRUITMENT_POST rp
    INNER JOIN TEAM t ON t.Team_ID = rp.Team_ID
    WHERE rp.Post_ID = ?
    LIMIT 1
");
$stmt->bind_param('s', $postId);
$stmt->execute();
$post = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$post || ($post['Student_ID'] !== $studentId && $post['LeaderStudent_ID'] !== $studentId)) {
    json_response(['success' => false, 'message' => 'Recruitment post not found or unauthorized.'], 404);
}

$grouping = get_grouping_by_id($conn, (string) $post['Grouping_ID']);
if (!$grouping) {
    json_response(['success' => false, 'message' => 'Associated grouping not found.'], 404);
}

if ($action === 'edit') {
    $title    = trim((string) ($body['title'] ?? ''));
    $desc     = trim((string) ($body['description'] ?? ''));
    $skillIds = is_array($body['skill_ids'] ?? null)
        ? array_values(array_unique(array_filter(array_map('strval', $body['skill_ids']))))
        : [];

    if ($title === '' || mb_strlen($title) > 150) {
        json_response(['success' => false, 'message' => 'Post title is required (max 150 characters).'], 422);
    }

    try {
        $conn->begin_transaction();

        $descVal = $desc !== '' ? $desc : null;
        $upd = $conn->prepare("UPDATE RECRUITMENT_POST SET Title = ?, Description = ? WHERE Post_ID = ?");
        $upd->bind_param('sss', $title, $descVal, $postId);
        $upd->execute();
        $upd->close();

        $delSk = $conn->prepare("DELETE FROM RECRUITMENT_POST_SKILL WHERE Post_ID = ?");
        $delSk->bind_param('s', $postId);
        $delSk->execute();
        $delSk->close();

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
        json_response(['success' => true, 'message' => 'Post updated successfully.']);
    } catch (Throwable $e) {
        $conn->rollback();
        json_response(['success' => false, 'message' => 'Failed to update post.'], 500);
    }
}

if ($action === 'close') {
    try {
        $conn->begin_transaction();

        $upd = $conn->prepare("
            UPDATE RECRUITMENT_POST
            SET PostStatus = 'CLOSED', CloseReason = 'CLOSED_BY_LEADER'
            WHERE Post_ID = ?
        ");
        $upd->bind_param('s', $postId);
        $upd->execute();
        $upd->close();

        // Reject any pending applications on this closed post
        $pendStmt = $conn->prepare("
            SELECT a.Application_ID, s.Account_ID
            FROM APPLICATION a
            INNER JOIN STUDENT s ON s.Student_ID = a.Student_ID
            WHERE a.Post_ID = ? AND a.ApplicationStatus = 'PENDING'
        ");
        $pendStmt->bind_param('s', $postId);
        $pendStmt->execute();
        $pendRows = $pendStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $pendStmt->close();

        if (count($pendRows) > 0) {
            $rej = $conn->prepare("UPDATE APPLICATION SET ApplicationStatus = 'REJECTED', DecisionAt = NOW() WHERE Post_ID = ? AND ApplicationStatus = 'PENDING'");
            $rej->bind_param('s', $postId);
            $rej->execute();
            $rej->close();

            notify_accounts(
                $conn,
                array_column($pendRows, 'Account_ID'),
                'APPLICATION_REJECTED',
                'Recruitment Post Closed',
                "The recruitment post \"{$post['Title']}\" was closed by the team leader.",
                (string) $post['Grouping_ID'],
                null,
                'student_applications.php'
            );
        }

        $conn->commit();
        json_response(['success' => true, 'message' => 'Post closed.']);
    } catch (Throwable $e) {
        $conn->rollback();
        json_response(['success' => false, 'message' => 'Failed to close post.'], 500);
    }
}

// action === 'republish'
$lockStatus = compute_effective_lock_status($grouping);
if ($lockStatus['isLocked']) {
    json_response(['success' => false, 'message' => 'Cannot re-publish while grouping is locked or past deadline.'], 403);
}
if ((int) $post['MemberCount'] >= (int) $grouping['MaxGroupSize']) {
    json_response(['success' => false, 'message' => 'Team is already at maximum capacity.'], 422);
}

$openChk = $conn->prepare("SELECT Post_ID FROM RECRUITMENT_POST WHERE Team_ID = ? AND PostStatus = 'OPEN' AND Post_ID <> ? LIMIT 1");
$openChk->bind_param('ss', $post['Team_ID'], $postId);
$openChk->execute();
if ($openChk->get_result()->fetch_assoc()) {
    $openChk->close();
    json_response(['success' => false, 'message' => 'This team already has an active OPEN recruitment post.'], 409);
}
$openChk->close();

try {
    $repStmt = $conn->prepare("
        UPDATE RECRUITMENT_POST
        SET PostStatus = 'OPEN', IsReposted = 1, RepostedAt = NOW(), CloseReason = 'NONE'
        WHERE Post_ID = ?
    ");
    $repStmt->bind_param('s', $postId);
    $repStmt->execute();
    $repStmt->close();

    json_response(['success' => true, 'message' => 'Recruitment post re-published!']);
} catch (Throwable $e) {
    json_response(['success' => false, 'message' => 'Failed to re-publish post.'], 500);
}
