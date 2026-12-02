<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/admin_helpers.php';

require_admin_api();

$conn        = get_db();
$workingTerm = get_admin_working_term($conn);
if (!$workingTerm) {
    json_response(['success' => false, 'message' => 'No academic term found.'], 400);
}
$termId = (string) $workingTerm['Term_ID'];

// Handle multipart CSV preview separately from JSON body endpoints
if (($_SERVER['REQUEST_METHOD'] === 'POST') && isset($_POST['action']) && $_POST['action'] === 'preview_csv') {
    $csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? '');
    if (!verify_csrf_token(is_string($csrf) ? $csrf : '')) {
        json_response(['success' => false, 'message' => 'Session expired.'], 403);
    }

    if (empty($_FILES['csv_file']) || $_FILES['csv_file']['error'] !== UPLOAD_ERR_OK) {
        json_response(['success' => false, 'message' => 'Please upload a valid CSV file.'], 422);
    }

    $fh = fopen($_FILES['csv_file']['tmp_name'], 'rb');
    if (!$fh) {
        json_response(['success' => false, 'message' => 'Could not read CSV file.'], 500);
    }

    $stuLookup = $conn->prepare("SELECT Student_ID, StudentName, MatricNumber FROM STUDENT WHERE LOWER(MatricNumber) = LOWER(?) LIMIT 1");
    $occLookup = $conn->prepare("
        SELECT o.Occ_ID, o.Course_ID, o.OccName, c.CourseCode
        FROM OCC o
        INNER JOIN COURSE c ON c.Course_ID = o.Course_ID
        WHERE LOWER(c.CourseCode) = LOWER(?) AND LOWER(o.OccName) = LOWER(?) AND o.Term_ID = ?
        LIMIT 1
    ");
    $chkEnrol = $conn->prepare("
        SELECT o.OccName
        FROM ENROL e
        INNER JOIN OCC o ON o.Occ_ID = e.Occ_ID
        WHERE e.Student_ID = ? AND o.Course_ID = ? AND o.Term_ID = ? AND e.EnrolStatus = 'ACTIVE'
        LIMIT 1
    ");

    $ready   = [];
    $skipped = [];
    $invalid = [];
    $seenCourseStu = [];

    $rowIndex = 0;
    while (($cols = fgetcsv($fh)) !== false) {
        $rowIndex++;
        if (count($cols) < 3) {
            continue;
        }
        $matric = trim((string) preg_replace('/^\xEF\xBB\xBF/', '', $cols[0]));
        $code   = trim((string) $cols[1]);
        $occ    = trim((string) $cols[2]);

        if ($rowIndex === 1 && strcasecmp($matric, 'MatricNumber') === 0) {
            continue;
        }
        if ($matric === '' && $code === '' && $occ === '') {
            continue;
        }

        $stuLookup->bind_param('s', $matric);
        $stuLookup->execute();
        $stu = $stuLookup->get_result()->fetch_assoc();

        $occLookup->bind_param('sss', $code, $occ, $termId);
        $occLookup->execute();
        $occRow = $occLookup->get_result()->fetch_assoc();

        if (!$stu || !$occRow) {
            $invalid[] = [
                'matric' => $matric,
                'course' => $code,
                'occ'    => $occ,
                'reason' => !$stu ? 'Invalid Matric Number' : 'Course/OCC not found in Working Term',
            ];
            continue;
        }

        $pairKey = $stu['Student_ID'] . '|' . $occRow['Course_ID'];
        if (isset($seenCourseStu[$pairKey])) {
            $skipped[] = [
                'matric' => $stu['MatricNumber'],
                'name'   => $stu['StudentName'],
                'course' => $occRow['CourseCode'],
                'occ'    => $occRow['OccName'],
                'reason' => 'Duplicate course row in CSV',
            ];
            continue;
        }
        $seenCourseStu[$pairKey] = true;

        $chkEnrol->bind_param('sss', $stu['Student_ID'], $occRow['Course_ID'], $termId);
        $chkEnrol->execute();
        $existing = $chkEnrol->get_result()->fetch_assoc();

        if ($existing) {
            $skipped[] = [
                'matric' => $stu['MatricNumber'],
                'name'   => $stu['StudentName'],
                'course' => $occRow['CourseCode'],
                'occ'    => $occRow['OccName'],
                'reason' => "Already enrolled in {$existing['OccName']}",
            ];
            continue;
        }

        $ready[] = [
            'student_id' => $stu['Student_ID'],
            'matric'     => $stu['MatricNumber'],
            'name'       => $stu['StudentName'],
            'course_id'  => $occRow['Course_ID'],
            'course'     => $occRow['CourseCode'],
            'occ_id'     => $occRow['Occ_ID'],
            'occ'        => $occRow['OccName'],
        ];
    }

    fclose($fh);
    $stuLookup->close();
    $occLookup->close();
    $chkEnrol->close();

    json_response([
        'success' => true,
        'ready'   => $ready,
        'skipped' => $skipped,
        'invalid' => $invalid,
    ]);
}

$body = get_json_input();
require_post_and_csrf($body);
$action = strtolower(trim((string) ($body['action'] ?? '')));

/**
 * Checks whether a student already has an ACTIVE enrollment in any OCC of $courseId in $termId.
 */
function find_active_course_enrol(mysqli $conn, string $studentId, string $courseId, string $termId): ?array
{
    $st = $conn->prepare("
        SELECT e.Enrol_ID, o.Occ_ID, o.OccName
        FROM ENROL e
        INNER JOIN OCC o ON o.Occ_ID = e.Occ_ID
        WHERE e.Student_ID = ? AND o.Course_ID = ? AND o.Term_ID = ? AND e.EnrolStatus = 'ACTIVE'
        LIMIT 1
    ");
    $st->bind_param('sss', $studentId, $courseId, $termId);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    return $row ?: null;
}

try {
    if ($action === 'move_occ') {
        if ((int) ($workingTerm['IsCurrent'] ?? 0) === 1) {
            json_response([
                'success' => false,
                'message' => 'Move OCC is disabled for the LIVE academic term. Switch Working Term to a non-live/future term to move enrollments.',
            ], 403);
        }

        $enrolId     = trim((string) ($body['enrol_id'] ?? ''));
        $targetOccId = trim((string) ($body['target_occ_id'] ?? ''));

        $curStmt = $conn->prepare("
            SELECT e.Enrol_ID, e.Student_ID, o.Course_ID, o.Occ_ID
            FROM ENROL e
            INNER JOIN OCC o ON o.Occ_ID = e.Occ_ID
            WHERE e.Enrol_ID = ? AND o.Term_ID = ? AND e.EnrolStatus = 'ACTIVE'
            LIMIT 1
        ");
        $curStmt->bind_param('ss', $enrolId, $termId);
        $curStmt->execute();
        $cur = $curStmt->get_result()->fetch_assoc();
        $curStmt->close();

        if (!$cur) {
            json_response(['success' => false, 'message' => 'Active enrollment not found.'], 404);
        }
        if ($cur['Occ_ID'] === $targetOccId) {
            json_response(['success' => true, 'message' => 'Student is already in that OCC.']);
        }

        $tgtStmt = $conn->prepare("SELECT Occ_ID, OccName FROM OCC WHERE Occ_ID = ? AND Course_ID = ? AND Term_ID = ? LIMIT 1");
        $tgtStmt->bind_param('sss', $targetOccId, $cur['Course_ID'], $termId);
        $tgtStmt->execute();
        $tgt = $tgtStmt->get_result()->fetch_assoc();
        $tgtStmt->close();
        if (!$tgt) {
            json_response(['success' => false, 'message' => 'Target OCC does not belong to the same course & term.'], 422);
        }

        $conn->begin_transaction();
        // Clean up any prior DROPPED row for (Student_ID, target_occ_id) to respect UNIQUE KEY
        $delDropped = $conn->prepare("DELETE FROM ENROL WHERE Student_ID = ? AND Occ_ID = ? AND EnrolStatus = 'DROPPED'");
        $delDropped->bind_param('ss', $cur['Student_ID'], $targetOccId);
        $delDropped->execute();
        $delDropped->close();

        $upd = $conn->prepare("UPDATE ENROL SET Occ_ID = ?, EnrolledAt = NOW() WHERE Enrol_ID = ?");
        $upd->bind_param('ss', $targetOccId, $enrolId);
        $upd->execute();
        $upd->close();
        $conn->commit();

        json_response(['success' => true, 'message' => "Student moved to {$tgt['OccName']}."]);
    }

    if ($action === 'move_occ_batch') {
        if ((int) ($workingTerm['IsCurrent'] ?? 0) === 1) {
            json_response([
                'success' => false,
                'message' => 'Move OCC is disabled for the LIVE academic term. Switch Working Term to a non-live/future term to move enrollments.',
            ], 403);
        }

        $moves = is_array($body['moves'] ?? null) ? $body['moves'] : [];
        if (count($moves) === 0) {
            json_response(['success' => false, 'message' => 'No OCC changes selected.'], 422);
        }

        $curStmt = $conn->prepare("
            SELECT e.Enrol_ID, e.Student_ID, o.Course_ID, o.Occ_ID
            FROM ENROL e
            INNER JOIN OCC o ON o.Occ_ID = e.Occ_ID
            WHERE e.Enrol_ID = ? AND o.Term_ID = ? AND e.EnrolStatus = 'ACTIVE'
            LIMIT 1
        ");
        $tgtStmt = $conn->prepare("SELECT Occ_ID, OccName FROM OCC WHERE Occ_ID = ? AND Course_ID = ? AND Term_ID = ? LIMIT 1");
        $delDropped = $conn->prepare("DELETE FROM ENROL WHERE Student_ID = ? AND Occ_ID = ? AND EnrolStatus = 'DROPPED'");
        $upd = $conn->prepare("UPDATE ENROL SET Occ_ID = ?, EnrolledAt = NOW() WHERE Enrol_ID = ?");

        $conn->begin_transaction();
        $movedCount = 0;
        foreach ($moves as $mv) {
            $enrolId     = trim((string) ($mv['enrol_id'] ?? ''));
            $targetOccId = trim((string) ($mv['target_occ_id'] ?? ''));
            if ($enrolId === '' || $targetOccId === '') continue;

            $curStmt->bind_param('ss', $enrolId, $termId);
            $curStmt->execute();
            $cur = $curStmt->get_result()->fetch_assoc();
            if (!$cur || $cur['Occ_ID'] === $targetOccId) continue;

            $tgtStmt->bind_param('sss', $targetOccId, $cur['Course_ID'], $termId);
            $tgtStmt->execute();
            if (!$tgtStmt->get_result()->fetch_assoc()) {
                $conn->rollback();
                json_response(['success' => false, 'message' => 'Invalid target OCC selected.'], 422);
            }

            $delDropped->bind_param('ss', $cur['Student_ID'], $targetOccId);
            $delDropped->execute();

            $upd->bind_param('ss', $targetOccId, $enrolId);
            $upd->execute();
            $movedCount++;
        }
        $curStmt->close();
        $tgtStmt->close();
        $delDropped->close();
        $upd->close();
        $conn->commit();

        json_response(['success' => true, 'message' => "Saved {$movedCount} OCC move(s)."]);
    }

    if ($action === 'drop') {
        $enrolId = trim((string) ($body['enrol_id'] ?? ''));
        $upd     = $conn->prepare("
            UPDATE ENROL e
            INNER JOIN OCC o ON o.Occ_ID = e.Occ_ID
            SET e.EnrolStatus = 'DROPPED'
            WHERE e.Enrol_ID = ? AND o.Term_ID = ?
        ");
        $upd->bind_param('ss', $enrolId, $termId);
        $upd->execute();
        $upd->close();

        json_response(['success' => true, 'message' => 'Enrollment dropped.']);
    }

    if ($action === 'single_enroll') {
        $courseId    = trim((string) ($body['course_id'] ?? ''));
        $targetOccId = trim((string) ($body['target_occ_id'] ?? ''));
        $studentId   = trim((string) ($body['student_id'] ?? ''));

        if ($courseId === '' || $targetOccId === '' || $studentId === '') {
            json_response(['success' => false, 'message' => 'Please select a student, course, and target OCC.'], 422);
        }

        $stuStmt = $conn->prepare("
            SELECT s.Student_ID, s.MatricNumber, s.StudentName
            FROM STUDENT s
            INNER JOIN ACCOUNT a ON a.Account_ID = s.Account_ID
            WHERE s.Student_ID = ? AND a.AccountStatus = 'ACTIVE'
            LIMIT 1
        ");
        $stuStmt->bind_param('s', $studentId);
        $stuStmt->execute();
        $stuRow = $stuStmt->get_result()->fetch_assoc();
        $stuStmt->close();
        if (!$stuRow) {
            json_response(['success' => false, 'message' => 'Selected active student was not found.'], 404);
        }

        $occChk = $conn->prepare("SELECT Occ_ID, OccName FROM OCC WHERE Occ_ID = ? AND Course_ID = ? AND Term_ID = ? LIMIT 1");
        $occChk->bind_param('sss', $targetOccId, $courseId, $termId);
        $occChk->execute();
        $occRow = $occChk->get_result()->fetch_assoc();
        $occChk->close();
        if (!$occRow) {
            json_response(['success' => false, 'message' => 'Selected OCC does not belong to this course in the Working Term.'], 422);
        }

        $existing = find_active_course_enrol($conn, $studentId, $courseId, $termId);
        if ($existing) {
            json_response([
                'success' => false,
                'message' => "{$stuRow['MatricNumber']} ({$stuRow['StudentName']}) is already enrolled in {$existing['OccName']} for this course.",
            ], 422);
        }

        $enrolId = generate_uuid();
        $ins = $conn->prepare("
            INSERT INTO ENROL (Enrol_ID, Student_ID, Occ_ID, EnrolStatus)
            VALUES (?, ?, ?, 'ACTIVE')
            ON DUPLICATE KEY UPDATE EnrolStatus = 'ACTIVE', EnrolledAt = NOW()
        ");
        $ins->bind_param('sss', $enrolId, $studentId, $targetOccId);
        $ins->execute();
        $ins->close();

        json_response([
            'success' => true,
            'message' => "Enrolled {$stuRow['MatricNumber']} ({$stuRow['StudentName']}) into {$occRow['OccName']}.",
        ]);
    }

    if ($action === 'bulk_select' || $action === 'confirm_paste') {
        $courseId    = trim((string) ($body['course_id'] ?? ''));
        $targetOccId = trim((string) ($body['target_occ_id'] ?? ''));
        $studentIds  = is_array($body['student_ids'] ?? null)
            ? array_values(array_unique(array_filter(array_map('strval', $body['student_ids']))))
            : [];

        $occChk = $conn->prepare("SELECT Occ_ID, OccName FROM OCC WHERE Occ_ID = ? AND Course_ID = ? AND Term_ID = ? LIMIT 1");
        $occChk->bind_param('sss', $targetOccId, $courseId, $termId);
        $occChk->execute();
        $occRow = $occChk->get_result()->fetch_assoc();
        $occChk->close();

        if (!$occRow || count($studentIds) === 0) {
            json_response(['success' => false, 'message' => 'Valid course, target OCC, and at least one student are required.'], 422);
        }

        $conn->begin_transaction();
        $ins = $conn->prepare("
            INSERT INTO ENROL (Enrol_ID, Student_ID, Occ_ID, EnrolStatus)
            VALUES (?, ?, ?, 'ACTIVE')
            ON DUPLICATE KEY UPDATE EnrolStatus = 'ACTIVE', EnrolledAt = NOW()
        ");

        $enrolled = 0;
        $skipped  = 0;
        foreach ($studentIds as $sid) {
            if (find_active_course_enrol($conn, $sid, $courseId, $termId)) {
                $skipped++;
                continue;
            }
            $enrolId = generate_uuid();
            $ins->bind_param('sss', $enrolId, $sid, $targetOccId);
            $ins->execute();
            $enrolled++;
        }
        $ins->close();
        $conn->commit();

        json_response([
            'success' => true,
            'enrolled_count' => $enrolled,
            'skipped_count'  => $skipped,
            'message' => "Enrolled {$enrolled} student(s) into {$occRow['OccName']}" . ($skipped > 0 ? " ({$skipped} skipped — already enrolled in this course)." : '.'),
        ]);
    }

    if ($action === 'auto_distribute') {
        $courseId     = trim((string) ($body['course_id'] ?? ''));
        $targetOccIds = is_array($body['target_occ_ids'] ?? null)
            ? array_values(array_unique(array_filter(array_map('strval', $body['target_occ_ids']))))
            : [];
        $studentIds   = is_array($body['student_ids'] ?? null)
            ? array_values(array_unique(array_filter(array_map('strval', $body['student_ids']))))
            : [];

        if ($courseId === '' || count($targetOccIds) === 0 || count($studentIds) === 0) {
            json_response(['success' => false, 'message' => 'Select a course, target OCCs, and at least one student.'], 422);
        }

        $conn->begin_transaction();

        // Load selected OCCs with current active counts
        $occPool = [];
        $occStmt = $conn->prepare("
            SELECT o.Occ_ID, o.OccName, o.MaxStudents,
                   (SELECT COUNT(*) FROM ENROL e WHERE e.Occ_ID = o.Occ_ID AND e.EnrolStatus = 'ACTIVE') AS ActiveCount
            FROM OCC o
            WHERE o.Occ_ID = ? AND o.Course_ID = ? AND o.Term_ID = ?
            LIMIT 1
        ");
        foreach ($targetOccIds as $oid) {
            $occStmt->bind_param('sss', $oid, $courseId, $termId);
            $occStmt->execute();
            $row = $occStmt->get_result()->fetch_assoc();
            if ($row) {
                $occPool[] = [
                    'Occ_ID'      => $row['Occ_ID'],
                    'OccName'     => $row['OccName'],
                    'MaxStudents' => (int) $row['MaxStudents'],
                    'Count'       => (int) $row['ActiveCount'],
                ];
            }
        }
        $occStmt->close();

        if (count($occPool) === 0) {
            $conn->rollback();
            json_response(['success' => false, 'message' => 'No valid target OCCs found for this course.'], 422);
        }

        $ins = $conn->prepare("
            INSERT INTO ENROL (Enrol_ID, Student_ID, Occ_ID, EnrolStatus)
            VALUES (?, ?, ?, 'ACTIVE')
            ON DUPLICATE KEY UPDATE EnrolStatus = 'ACTIVE', EnrolledAt = NOW()
        ");

        $enrolled       = 0;
        $skippedAlready = 0;
        $skippedFull    = 0;

        foreach ($studentIds as $sid) {
            if (find_active_course_enrol($conn, $sid, $courseId, $termId)) {
                $skippedAlready++;
                continue;
            }

            // Pick OCC with fewest current students that has Count < MaxStudents
            $bestIdx = null;
            foreach ($occPool as $idx => $poolOcc) {
                if ($poolOcc['Count'] < $poolOcc['MaxStudents']) {
                    if ($bestIdx === null || $poolOcc['Count'] < $occPool[$bestIdx]['Count']) {
                        $bestIdx = $idx;
                    }
                }
            }

            if ($bestIdx === null) {
                $skippedFull++;
                continue;
            }

            $chosenOccId = $occPool[$bestIdx]['Occ_ID'];
            $enrolId     = generate_uuid();
            $ins->bind_param('sss', $enrolId, $sid, $chosenOccId);
            $ins->execute();

            $occPool[$bestIdx]['Count']++;
            $enrolled++;
        }

        $ins->close();
        $conn->commit();

        $parts = ["Auto-distributed {$enrolled} student(s) evenly across " . count($occPool) . " OCC(s)."];
        if ($skippedAlready > 0) $parts[] = "{$skippedAlready} already enrolled skipped.";
        if ($skippedFull > 0) $parts[] = "{$skippedFull} skipped because selected OCCs reached MaxStudents.";

        json_response([
            'success' => true,
            'message' => implode(' ', $parts),
        ]);
    }

    if ($action === 'preview_paste') {
        $courseId   = trim((string) ($body['course_id'] ?? ''));
        $matricText = (string) ($body['matric_text'] ?? '');

        $tokens = preg_split('/[\s,;]+/', trim($matricText)) ?: [];
        $tokens = array_values(array_unique(array_filter($tokens, static fn(string $t): bool => $t !== '')));

        if ($courseId === '' || count($tokens) === 0) {
            json_response(['success' => false, 'message' => 'Please select a course and paste at least one Matric Number.'], 422);
        }

        $stuStmt = $conn->prepare("SELECT Student_ID, StudentName, MatricNumber FROM STUDENT WHERE LOWER(MatricNumber) = LOWER(?) LIMIT 1");
        $ready   = [];
        $skipped = [];
        $invalid = [];

        foreach ($tokens as $tok) {
            $stuStmt->bind_param('s', $tok);
            $stuStmt->execute();
            $stu = $stuStmt->get_result()->fetch_assoc();
            if (!$stu) {
                $invalid[] = ['matric' => $tok, 'reason' => 'Matric Number not found'];
                continue;
            }
            $existing = find_active_course_enrol($conn, (string) $stu['Student_ID'], $courseId, $termId);
            if ($existing) {
                $skipped[] = [
                    'matric' => $stu['MatricNumber'],
                    'name'   => $stu['StudentName'],
                    'reason' => "Already enrolled in {$existing['OccName']}",
                ];
                continue;
            }
            $ready[] = [
                'student_id' => $stu['Student_ID'],
                'matric'     => $stu['MatricNumber'],
                'name'       => $stu['StudentName'],
            ];
        }
        $stuStmt->close();

        json_response([
            'success' => true,
            'ready'   => $ready,
            'skipped' => $skipped,
            'invalid' => $invalid,
        ]);
    }

    if ($action === 'confirm_csv') {
        $rows = is_array($body['rows'] ?? null) ? $body['rows'] : [];
        if (count($rows) === 0) {
            json_response(['success' => false, 'message' => 'No validated CSV rows to enroll.'], 422);
        }

        $conn->begin_transaction();
        $ins = $conn->prepare("
            INSERT INTO ENROL (Enrol_ID, Student_ID, Occ_ID, EnrolStatus)
            VALUES (?, ?, ?, 'ACTIVE')
            ON DUPLICATE KEY UPDATE EnrolStatus = 'ACTIVE', EnrolledAt = NOW()
        ");

        $enrolled = 0;
        $skipped  = 0;
        foreach ($rows as $r) {
            $sid = trim((string) ($r['student_id'] ?? ''));
            $oid = trim((string) ($r['occ_id'] ?? ''));
            $cid = trim((string) ($r['course_id'] ?? ''));
            if ($sid === '' || $oid === '' || $cid === '') continue;

            if (find_active_course_enrol($conn, $sid, $cid, $termId)) {
                $skipped++;
                continue;
            }
            $eid = generate_uuid();
            $ins->bind_param('sss', $eid, $sid, $oid);
            $ins->execute();
            $enrolled++;
        }
        $ins->close();
        $conn->commit();

        json_response([
            'success' => true,
            'message' => "Enrolled {$enrolled} student(s) from CSV" . ($skipped > 0 ? " ({$skipped} skipped)." : '.'),
        ]);
    }

    json_response(['success' => false, 'message' => 'Unknown enrollment action.'], 400);
} catch (Throwable $e) {
    if ($conn->errno) {
        $conn->rollback();
    }
    json_response(['success' => false, 'message' => 'Database error while updating enrollments.'], 500);
}
