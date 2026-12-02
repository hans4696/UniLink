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
if ($groupingId === '') {
    json_response(['success' => false, 'message' => 'Grouping ID is required.'], 422);
}

$conn     = get_db();
$grouping = get_grouping_with_ownership($conn, $groupingId, $tutorId);
if (!$grouping) {
    json_response(['success' => false, 'message' => 'Grouping not found or access denied.'], 404);
}

$lockInfo = compute_effective_lock_status($grouping);
$requested = strtoupper(trim((string) ($body['lock_override'] ?? '')));
if (!in_array($requested, ['AUTO', 'LOCKED', 'UNLOCKED'], true)) {
    $requested = $lockInfo['isLocked'] ? 'UNLOCKED' : 'LOCKED';
}

try {
    $conn->begin_transaction();

    $stmt = $conn->prepare("UPDATE GROUPING_PROJECT SET LockOverride = ? WHERE Grouping_ID = ? AND Tutor_ID = ?");
    $stmt->bind_param('sss', $requested, $groupingId, $tutorId);
    $stmt->execute();
    $stmt->close();

    if ($requested === 'LOCKED') {
        $hideStmt = $conn->prepare("
            UPDATE RECRUITMENT_POST
            SET PostStatus = 'HIDDEN', CloseReason = 'LECTURER_LOCKED'
            WHERE Grouping_ID = ? AND PostStatus = 'OPEN'
        ");
        $hideStmt->bind_param('s', $groupingId);
        $hideStmt->execute();
        $hideStmt->close();
    } elseif ($requested === 'UNLOCKED') {
        $showStmt = $conn->prepare("
            UPDATE RECRUITMENT_POST rp
            INNER JOIN TEAM t ON t.Team_ID = rp.Team_ID
            SET rp.PostStatus = 'OPEN', rp.CloseReason = 'NONE'
            WHERE rp.Grouping_ID = ?
              AND rp.PostStatus = 'HIDDEN'
              AND rp.CloseReason = 'LECTURER_LOCKED'
              AND t.TeamStatus = 'RECRUITING'
        ");
        $showStmt->bind_param('s', $groupingId);
        $showStmt->execute();
        $showStmt->close();
    }

    $conn->commit();

    $updated = get_grouping_with_ownership($conn, $groupingId, $tutorId);
    $newLock = compute_effective_lock_status($updated ?: $grouping);

    json_response([
        'success'     => true,
        'lock_status' => $newLock,
        'lock_override' => $requested,
        'message'     => $newLock['isLocked'] ? 'Grouping is now locked.' : 'Grouping is now unlocked.',
    ]);
} catch (Throwable $e) {
    $conn->rollback();
    json_response(['success' => false, 'message' => 'Failed to toggle grouping lock status.'], 500);
}
