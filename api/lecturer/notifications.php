<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/session.php';

$user      = require_lecturer_api();
$accountId = (string) $user['Account_ID'];
$conn      = get_db();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $countStmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM NOTIFICATION WHERE Account_ID = ? AND IsRead = 0");
        $countStmt->bind_param('s', $accountId);
        $countStmt->execute();
        $unread = (int) ($countStmt->get_result()->fetch_assoc()['cnt'] ?? 0);
        $countStmt->close();

        $listStmt = $conn->prepare("
            SELECT Notification_ID, NotificationType, Title, Message, ActionURL, IsRead,
                   DATE_FORMAT(CreatedAt, '%d %b %Y, %h:%i %p') AS CreatedAt
            FROM NOTIFICATION
            WHERE Account_ID = ?
            ORDER BY CreatedAt DESC
            LIMIT 20
        ");
        $listStmt->bind_param('s', $accountId);
        $listStmt->execute();
        $notifications = $listStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $listStmt->close();

        json_response([
            'success'       => true,
            'unread_count'  => $unread,
            'notifications' => $notifications,
        ]);
    } catch (Throwable $e) {
        json_response(['success' => false, 'message' => 'Failed to load notifications.'], 500);
    }
}

$body = get_json_input();
require_post_and_csrf($body);

$action = (string) ($body['action'] ?? '');

try {
    if ($action === 'mark_all_read') {
        $stmt = $conn->prepare("UPDATE NOTIFICATION SET IsRead = 1 WHERE Account_ID = ? AND IsRead = 0");
        $stmt->bind_param('s', $accountId);
        $stmt->execute();
        $stmt->close();
        json_response(['success' => true]);
    }

    if ($action === 'mark_read') {
        $notifId = trim((string) ($body['notification_id'] ?? ''));
        if ($notifId !== '') {
            $stmt = $conn->prepare("UPDATE NOTIFICATION SET IsRead = 1 WHERE Notification_ID = ? AND Account_ID = ?");
            $stmt->bind_param('ss', $notifId, $accountId);
            $stmt->execute();
            $stmt->close();
        }
        json_response(['success' => true]);
    }

    json_response(['success' => false, 'message' => 'Unknown notification action.'], 400);
} catch (Throwable $e) {
    json_response(['success' => false, 'message' => 'Failed to update notifications.'], 500);
}
