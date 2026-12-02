<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/session.php';

require_admin_api();
$body = get_json_input();
require_post_and_csrf($body);

$termId = trim((string) ($body['term_id'] ?? ''));
if ($termId === '') {
    json_response(['success' => false, 'message' => 'Term ID is required.'], 422);
}

$conn = get_db();
$stmt = $conn->prepare("SELECT Term_ID, AcademicYear, Semester, IsCurrent FROM ACADEMIC_TERM WHERE Term_ID = ? LIMIT 1");
$stmt->bind_param('s', $termId);
$stmt->execute();
$term = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$term) {
    json_response(['success' => false, 'message' => 'Academic term not found.'], 404);
}

$_SESSION['admin_working_term_id'] = $term['Term_ID'];

json_response([
    'success' => true,
    'term'    => $term,
    'message' => 'Switched Working Term to ' . $term['AcademicYear'] . ' · ' . $term['Semester'] . '.',
]);
