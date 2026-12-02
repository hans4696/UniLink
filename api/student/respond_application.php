<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/student_helpers.php';

$user      = require_student_api();
$studentId = (string) $user['Student_ID'];
$body      = get_json_input();
require_post_and_csrf($body);

$action        = strtolower(trim((string) ($body['action'] ?? '')));
$applicationId = trim((string) ($body['application_id'] ?? ''));

if ($applicationId === '' || !in_array($action, ['withdraw', 'accept', 'reject'], true)) {
    json_response(['success' => false, 'message' => 'Invalid application action.'], 422);
}

$conn = get_db();

$stmt = $conn->prepare("
    SELECT a.*, rp.Team_ID, rp.Title AS PostTitle, t.TeamName, t.LeaderStudent_ID, gp.Title AS GroupingTitle
    FROM APPLICATION a
    INNER JOIN RECRUITMENT_POST rp ON rp.Post_ID = a.Post_ID
    INNER JOIN TEAM t ON t.Team_ID = rp.Team_ID
    INNER JOIN GROUPING_PROJECT gp ON gp.Grouping_ID = a.Grouping_ID
    WHERE a.Application_ID = ?
    LIMIT 1
");
$stmt->bind_param('s', $applicationId);
$stmt->execute();
$app = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$app) {
    json_response(['success' => false, 'message' => 'Application not found.'], 404);
}

if ($action === 'withdraw') {
    if ($app['Student_ID'] !== $studentId) {
        json_response(['success' => false, 'message' => 'Unauthorized.'], 403);
    }
    if ($app['ApplicationStatus'] !== 'PENDING') {
        json_response(['success' => false, 'message' => 'Only pending applications can be withdrawn.'], 409);
    }

    $upd = $conn->prepare("UPDATE APPLICATION SET ApplicationStatus = 'WITHDRAWN', DecisionAt = NOW() WHERE Application_ID = ?");
    $upd->bind_param('s', $applicationId);
    $upd->execute();
    $upd->close();

    json_response(['success' => true, 'message' => 'Application withdrawn.']);
}

// Leader actions: accept / reject
if ($app['LeaderStudent_ID'] !== $studentId) {
    json_response(['success' => false, 'message' => 'Only the team leader can accept or reject applicants.'], 403);
}
if ($app['ApplicationStatus'] !== 'PENDING') {
    json_response(['success' => false, 'message' => 'This application has already been processed.'], 409);
}

$applicant = get_student_by_id($conn, (string) $app['Student_ID']);
if (!$applicant) {
    json_response(['success' => false, 'message' => 'Applicant record not found.'], 404);
}

if ($action === 'reject') {
    $upd = $conn->prepare("UPDATE APPLICATION SET ApplicationStatus = 'REJECTED', DecisionAt = NOW() WHERE Application_ID = ? AND ApplicationStatus = 'PENDING'");
    $upd->bind_param('s', $applicationId);
    $upd->execute();
    $upd->close();

    create_notification(
        $conn,
        (string) $applicant['Account_ID'],
        'APPLICATION_REJECTED',
        "Application Update — \"{$app['TeamName']}\"",
        "Your application to join \"{$app['TeamName']}\" for \"{$app['GroupingTitle']}\" was not accepted.",
        (string) $app['Grouping_ID'],
        null,
        'student_explore.php'
    );

    json_response(['success' => true, 'message' => 'Application rejected.']);
}

// action === 'accept' -> Atomic Section 7.B transaction
$res = accept_student_into_team(
    $conn,
    (string) $app['Grouping_ID'],
    (string) $app['Team_ID'],
    $applicant,
    'APPLICATION',
    $applicationId,
    $app['PreferredRole'] ?? null
);

if (!$res['success']) {
    json_response(['success' => false, 'message' => $res['message']], 422);
}

json_response($res);
