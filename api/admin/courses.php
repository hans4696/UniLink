<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/session.php';

require_admin_api();
$body = get_json_input();
require_post_and_csrf($body);

$action = strtolower(trim((string) ($body['action'] ?? '')));
if (!in_array($action, ['create', 'update', 'delete'], true)) {
    json_response(['success' => false, 'message' => 'Invalid course action.'], 422);
}

$conn = get_db();

if ($action === 'delete') {
    $courseId = trim((string) ($body['course_id'] ?? ''));
    $c1 = $conn->prepare("SELECT COUNT(*) AS c FROM COURSE_OFFERING WHERE Course_ID = ?");
    $c1->bind_param('s', $courseId);
    $c1->execute();
    $offCnt = (int) $c1->get_result()->fetch_assoc()['c'];
    $c1->close();

    $c2 = $conn->prepare("SELECT COUNT(*) AS c FROM OCC WHERE Course_ID = ?");
    $c2->bind_param('s', $courseId);
    $c2->execute();
    $occCnt = (int) $c2->get_result()->fetch_assoc()['c'];
    $c2->close();

    if ($offCnt > 0 || $occCnt > 0) {
        json_response(['success' => false, 'message' => 'Cannot delete course because it has semester offerings or OCCs.'], 409);
    }

    $del = $conn->prepare("DELETE FROM COURSE WHERE Course_ID = ?");
    $del->bind_param('s', $courseId);
    $del->execute();
    $del->close();
    json_response(['success' => true, 'message' => 'Course deleted.']);
}

$courseCode  = strtoupper(trim((string) ($body['course_code'] ?? '')));
$courseName  = trim((string) ($body['course_name'] ?? ''));
$creditHours = (int) ($body['credit_hours'] ?? 3);
$facultyId   = trim((string) ($body['faculty_id'] ?? ''));

if ($courseCode === '' || mb_strlen($courseCode) > 20) {
    json_response(['success' => false, 'message' => 'Course code is required (max 20 characters).'], 422);
}
if ($courseName === '' || mb_strlen($courseName) > 150) {
    json_response(['success' => false, 'message' => 'Course name is required (max 150 characters).'], 422);
}
if ($creditHours < 1 || $creditHours > 12) {
    json_response(['success' => false, 'message' => 'Credit hours must be between 1 and 12.'], 422);
}
if ($facultyId === '') {
    json_response(['success' => false, 'message' => 'Please select a faculty.'], 422);
}

if ($action === 'create') {
    $dup = $conn->prepare("SELECT Course_ID FROM COURSE WHERE LOWER(CourseCode) = LOWER(?) LIMIT 1");
    $dup->bind_param('s', $courseCode);
    $dup->execute();
    if ($dup->get_result()->fetch_assoc()) {
        $dup->close();
        json_response(['success' => false, 'message' => "Course code {$courseCode} already exists."], 409);
    }
    $dup->close();

    $id = generate_uuid();
    $st = $conn->prepare("INSERT INTO COURSE (Course_ID, Faculty_ID, CourseCode, CourseName, CreditHours) VALUES (?, ?, ?, ?, ?)");
    $st->bind_param('ssssi', $id, $facultyId, $courseCode, $courseName, $creditHours);
    $st->execute();
    $st->close();

    json_response(['success' => true, 'course_id' => $id, 'message' => "Course {$courseCode} added to catalog."]);
}

$courseId = trim((string) ($body['course_id'] ?? ''));
if ($courseId === '') {
    json_response(['success' => false, 'message' => 'Course ID is required.'], 422);
}
$dup = $conn->prepare("SELECT Course_ID FROM COURSE WHERE LOWER(CourseCode) = LOWER(?) AND Course_ID <> ? LIMIT 1");
$dup->bind_param('ss', $courseCode, $courseId);
$dup->execute();
if ($dup->get_result()->fetch_assoc()) {
    $dup->close();
    json_response(['success' => false, 'message' => "Course code {$courseCode} is already used."], 409);
}
$dup->close();

$st = $conn->prepare("UPDATE COURSE SET Faculty_ID = ?, CourseCode = ?, CourseName = ?, CreditHours = ? WHERE Course_ID = ?");
$st->bind_param('sssis', $facultyId, $courseCode, $courseName, $creditHours, $courseId);
$st->execute();
$st->close();

json_response(['success' => true, 'message' => "Course {$courseCode} updated."]);
