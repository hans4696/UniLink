<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/session.php';

require_admin_api();
$body = get_json_input();
require_post_and_csrf($body);

$action = strtolower(trim((string) ($body['action'] ?? '')));
if (!in_array($action, ['create', 'update', 'set_live', 'clone_term'], true)) {
    json_response(['success' => false, 'message' => 'Invalid term action.'], 422);
}

$conn           = get_db();
$validSemesters = ['Semester 1', 'Semester 2', 'Special Semester'];

if ($action === 'create' || $action === 'update') {
    $year     = trim((string) ($body['academic_year'] ?? ''));
    $semester = trim((string) ($body['semester'] ?? ''));

    if (!preg_match('/^\d{4}\/\d{4}$/', $year)) {
        json_response(['success' => false, 'message' => 'Academic Year must follow YYYY/YYYY format (e.g. 2027/2028).'], 422);
    }
    if (!in_array($semester, $validSemesters, true)) {
        json_response(['success' => false, 'message' => 'Please select a valid semester.'], 422);
    }

    if ($action === 'create') {
        $dup = $conn->prepare("SELECT Term_ID FROM ACADEMIC_TERM WHERE AcademicYear = ? AND Semester = ? LIMIT 1");
        $dup->bind_param('ss', $year, $semester);
        $dup->execute();
        if ($dup->get_result()->fetch_assoc()) {
            $dup->close();
            json_response(['success' => false, 'message' => "{$year} {$semester} already exists."], 409);
        }
        $dup->close();

        $termId = generate_uuid();
        $ins    = $conn->prepare("INSERT INTO ACADEMIC_TERM (Term_ID, AcademicYear, Semester, IsCurrent) VALUES (?, ?, ?, 0)");
        $ins->bind_param('sss', $termId, $year, $semester);
        $ins->execute();
        $ins->close();

        json_response(['success' => true, 'term_id' => $termId, 'message' => "{$year} {$semester} added."]);
    }

    $termId = trim((string) ($body['term_id'] ?? ''));
    if ($termId === '') {
        json_response(['success' => false, 'message' => 'Term ID is required.'], 422);
    }
    $dup = $conn->prepare("SELECT Term_ID FROM ACADEMIC_TERM WHERE AcademicYear = ? AND Semester = ? AND Term_ID <> ? LIMIT 1");
    $dup->bind_param('sss', $year, $semester, $termId);
    $dup->execute();
    if ($dup->get_result()->fetch_assoc()) {
        $dup->close();
        json_response(['success' => false, 'message' => "{$year} {$semester} already exists."], 409);
    }
    $dup->close();

    $upd = $conn->prepare("UPDATE ACADEMIC_TERM SET AcademicYear = ?, Semester = ? WHERE Term_ID = ?");
    $upd->bind_param('sss', $year, $semester, $termId);
    $upd->execute();
    $upd->close();

    json_response(['success' => true, 'message' => 'Academic term updated.']);
}

if ($action === 'set_live') {
    $termId = trim((string) ($body['term_id'] ?? ''));
    if ($termId === '') {
        json_response(['success' => false, 'message' => 'Term ID is required.'], 422);
    }

    $chk = $conn->prepare("SELECT Term_ID, AcademicYear, Semester FROM ACADEMIC_TERM WHERE Term_ID = ? LIMIT 1");
    $chk->bind_param('s', $termId);
    $chk->execute();
    $target = $chk->get_result()->fetch_assoc();
    $chk->close();
    if (!$target) {
        json_response(['success' => false, 'message' => 'Academic term not found.'], 404);
    }

    try {
        $conn->begin_transaction();
        $conn->query("UPDATE ACADEMIC_TERM SET IsCurrent = 0 WHERE IsCurrent = 1");
        $upd = $conn->prepare("UPDATE ACADEMIC_TERM SET IsCurrent = 1 WHERE Term_ID = ?");
        $upd->bind_param('s', $termId);
        $upd->execute();
        $upd->close();
        $conn->commit();

        $_SESSION['admin_working_term_id'] = $termId;

        json_response([
            'success' => true,
            'message' => "{$target['AcademicYear']} {$target['Semester']} is now the LIVE term.",
        ]);
    } catch (Throwable $e) {
        $conn->rollback();
        json_response(['success' => false, 'message' => 'Failed to switch live term.'], 500);
    }
}

// action === 'clone_term'
$sourceId  = trim((string) ($body['source_term_id'] ?? ''));
$targetId  = trim((string) ($body['target_term_id'] ?? ''));
$courseIds = is_array($body['course_ids'] ?? null)
    ? array_values(array_unique(array_filter(array_map('strval', $body['course_ids']))))
    : [];

if ($sourceId === '' || $targetId === '' || $sourceId === $targetId) {
    json_response(['success' => false, 'message' => 'Please select two different Source and Target terms.'], 422);
}
if (count($courseIds) === 0) {
    json_response(['success' => false, 'message' => 'Select at least one course to clone.'], 422);
}

try {
    $conn->begin_transaction();

    $insOffer = $conn->prepare("INSERT IGNORE INTO COURSE_OFFERING (Offering_ID, Course_ID, Term_ID, IsActive) VALUES (?, ?, ?, 1)");
    $selOccs  = $conn->prepare("SELECT Tutor_ID, OccName, MaxStudents, Venue, ScheduleDay, ScheduleTime FROM OCC WHERE Course_ID = ? AND Term_ID = ? ORDER BY OccName ASC");
    $insOcc   = $conn->prepare("
        INSERT IGNORE INTO OCC (Occ_ID, Course_ID, Term_ID, Tutor_ID, OccName, MaxStudents, Venue, ScheduleDay, ScheduleTime)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");

    $clonedCourses = 0;
    $clonedOccs    = 0;

    foreach ($courseIds as $cid) {
        $offId = generate_uuid();
        $insOffer->bind_param('sss', $offId, $cid, $targetId);
        $insOffer->execute();
        if ($insOffer->affected_rows > 0) {
            $clonedCourses++;
        }

        $selOccs->bind_param('ss', $cid, $sourceId);
        $selOccs->execute();
        $occRows = $selOccs->get_result()->fetch_all(MYSQLI_ASSOC);

        foreach ($occRows as $or) {
            $occId = generate_uuid();
            $maxS  = (int) $or['MaxStudents'];
            $insOcc->bind_param(
                'sssssisss',
                $occId,
                $cid,
                $targetId,
                $or['Tutor_ID'],
                $or['OccName'],
                $maxS,
                $or['Venue'],
                $or['ScheduleDay'],
                $or['ScheduleTime']
            );
            $insOcc->execute();
            if ($insOcc->affected_rows > 0) {
                $clonedOccs++;
            }
        }
    }

    $insOffer->close();
    $selOccs->close();
    $insOcc->close();

    $conn->commit();
    $_SESSION['admin_working_term_id'] = $targetId;

    json_response([
        'success' => true,
        'message' => "Cloned {$clonedCourses} new course offering(s) and {$clonedOccs} OCC(s) into target term.",
    ]);
} catch (Throwable $e) {
    $conn->rollback();
    json_response(['success' => false, 'message' => 'Failed to clone term structure.'], 500);
}
