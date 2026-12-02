<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/admin_helpers.php';

require_admin_api();
$body = get_json_input();
require_post_and_csrf($body);

$conn        = get_db();
$workingTerm = get_admin_working_term($conn);
if (!$workingTerm) {
    json_response(['success' => false, 'message' => 'No academic term found.'], 400);
}
$termId = (string) $workingTerm['Term_ID'];

$action = strtolower(trim((string) ($body['action'] ?? '')));

try {
    if ($action === 'offer_course_bulk_occ') {
        $courseIds = is_array($body['course_ids'] ?? null)
            ? array_values(array_unique(array_filter(array_map('strval', $body['course_ids']))))
            : [];
        if (count($courseIds) === 0 && !empty($body['course_id'])) {
            $courseIds = [trim((string) $body['course_id'])];
        }

        $numOccs    = (int) ($body['num_occs'] ?? 1);
        $defaultMax = (int) ($body['default_max_students'] ?? 40);

        if (count($courseIds) === 0) {
            json_response(['success' => false, 'message' => 'Please select at least one course to offer.'], 422);
        }
        if ($numOccs < 1 || $numOccs > 30) {
            json_response(['success' => false, 'message' => 'Number of OCCs must be between 1 and 30.'], 422);
        }
        if ($defaultMax < 1 || $defaultMax > 500) {
            json_response(['success' => false, 'message' => 'Default Max Students must be between 1 and 500.'], 422);
        }

        $conn->begin_transaction();

        $insOff = $conn->prepare("INSERT IGNORE INTO COURSE_OFFERING (Offering_ID, Course_ID, Term_ID, IsActive) VALUES (?, ?, ?, 1)");
        $insOcc = $conn->prepare("INSERT IGNORE INTO OCC (Occ_ID, Course_ID, Term_ID, Tutor_ID, OccName, MaxStudents) VALUES (?, ?, ?, NULL, ?, ?)");

        $createdOccs = 0;
        foreach ($courseIds as $cid) {
            $offId = generate_uuid();
            $insOff->bind_param('sss', $offId, $cid, $termId);
            $insOff->execute();

            for ($i = 1; $i <= $numOccs; $i++) {
                $occId   = generate_uuid();
                $occName = "OCC {$i}";
                $insOcc->bind_param('ssssi', $occId, $cid, $termId, $occName, $defaultMax);
                $insOcc->execute();
                if ($insOcc->affected_rows > 0) {
                    $createdOccs++;
                }
            }
        }

        $insOff->close();
        $insOcc->close();
        $conn->commit();

        json_response([
            'success' => true,
            'message' => "Course offering created with {$createdOccs} OCC(s) generated.",
        ]);
    }

    if ($action === 'add_more_occs') {
        $courseId   = trim((string) ($body['course_id'] ?? ''));
        $count      = (int) ($body['count'] ?? 1);
        $defaultMax = (int) ($body['default_max_students'] ?? 40);

        if ($courseId === '' || $count < 1 || $count > 20 || $defaultMax < 1 || $defaultMax > 500) {
            json_response(['success' => false, 'message' => 'Invalid course, OCC count (1–20), or capacity.'], 422);
        }

        $conn->begin_transaction();

        $sel = $conn->prepare("SELECT OccName FROM OCC WHERE Course_ID = ? AND Term_ID = ?");
        $sel->bind_param('ss', $courseId, $termId);
        $sel->execute();
        $existing = $sel->get_result()->fetch_all(MYSQLI_ASSOC);
        $sel->close();

        $maxNum = 0;
        foreach ($existing as $ex) {
            if (preg_match('/(\d+)\s*$/', (string) $ex['OccName'], $m)) {
                $maxNum = max($maxNum, (int) $m[1]);
            }
        }
        $startNum = max($maxNum, count($existing)) + 1;

        $insOcc = $conn->prepare("INSERT IGNORE INTO OCC (Occ_ID, Course_ID, Term_ID, Tutor_ID, OccName, MaxStudents) VALUES (?, ?, ?, NULL, ?, ?)");
        for ($i = 0; $i < $count; $i++) {
            $num     = $startNum + $i;
            $occId   = generate_uuid();
            $occName = "OCC {$num}";
            $insOcc->bind_param('ssssi', $occId, $courseId, $termId, $occName, $defaultMax);
            $insOcc->execute();
        }
        $insOcc->close();

        $conn->commit();
        json_response(['success' => true, 'message' => "Added {$count} new OCC(s) starting at OCC {$startNum}."]);
    }

    if ($action === 'save_course_occs') {
        $courseId = trim((string) ($body['course_id'] ?? ''));
        $occs     = is_array($body['occs'] ?? null) ? $body['occs'] : [];

        if ($courseId === '' || count($occs) === 0) {
            json_response(['success' => false, 'message' => 'No OCC rows provided to save.'], 422);
        }

        $conn->begin_transaction();

        $chkTutor = $conn->prepare("SELECT Tutor_ID FROM TUTOR WHERE Tutor_ID = ? LIMIT 1");
        $updOcc   = $conn->prepare("
            UPDATE OCC
            SET OccName = ?, Tutor_ID = ?, MaxStudents = ?, Venue = ?, ScheduleDay = ?, ScheduleTime = ?
            WHERE Occ_ID = ? AND Course_ID = ? AND Term_ID = ?
        ");

        foreach ($occs as $row) {
            $occId        = trim((string) ($row['occ_id'] ?? ''));
            $occName      = trim((string) ($row['occ_name'] ?? ''));
            $tutorId      = trim((string) ($row['tutor_id'] ?? ''));
            $maxStudents  = (int) ($row['max_students'] ?? 40);
            $venue        = trim((string) ($row['venue'] ?? ''));
            $scheduleDay  = trim((string) ($row['schedule_day'] ?? ''));
            $scheduleTime = trim((string) ($row['schedule_time'] ?? ''));

            if ($occId === '' || $occName === '' || $maxStudents < 1) {
                $conn->rollback();
                json_response(['success' => false, 'message' => 'Each OCC must have a valid name and capacity >= 1.'], 422);
            }

            $tutorVal = null;
            if ($tutorId !== '') {
                $chkTutor->bind_param('s', $tutorId);
                $chkTutor->execute();
                if (!$chkTutor->get_result()->fetch_assoc()) {
                    $chkTutor->close();
                    $updOcc->close();
                    $conn->rollback();
                    json_response(['success' => false, 'message' => 'Selected lecturer was not found.'], 422);
                }
                $tutorVal = $tutorId;
            }

            $vVal = $venue !== '' ? mb_substr($venue, 0, 100) : null;
            $dVal = $scheduleDay !== '' ? mb_substr($scheduleDay, 0, 20) : null;
            $tVal = $scheduleTime !== '' ? mb_substr($scheduleTime, 0, 50) : null;

            $updOcc->bind_param('ssissssss', $occName, $tutorVal, $maxStudents, $vVal, $dVal, $tVal, $occId, $courseId, $termId);
            $updOcc->execute();
        }

        $chkTutor->close();
        $updOcc->close();
        $conn->commit();

        json_response(['success' => true, 'message' => 'All OCC changes and lecturer assignments saved.']);
    }

    if ($action === 'delete_occ') {
        $occId = trim((string) ($body['occ_id'] ?? ''));
        $c1    = $conn->prepare("SELECT COUNT(*) AS c FROM ENROL WHERE Occ_ID = ? AND EnrolStatus = 'ACTIVE'");
        $c1->bind_param('s', $occId);
        $c1->execute();
        $eCnt = (int) $c1->get_result()->fetch_assoc()['c'];
        $c1->close();

        if ($eCnt > 0) {
            json_response(['success' => false, 'message' => 'Cannot delete OCC while students are actively enrolled in it.'], 409);
        }

        $c2 = $conn->prepare("SELECT COUNT(*) AS c FROM GROUPING_OCC WHERE Occ_ID = ?");
        $c2->bind_param('s', $occId);
        $c2->execute();
        $gCnt = (int) $c2->get_result()->fetch_assoc()['c'];
        $c2->close();
        if ($gCnt > 0) {
            json_response(['success' => false, 'message' => 'Cannot delete OCC because a lecturer grouping references it.'], 409);
        }

        $del = $conn->prepare("DELETE FROM OCC WHERE Occ_ID = ? AND Term_ID = ?");
        $del->bind_param('ss', $occId, $termId);
        $del->execute();
        $del->close();
        json_response(['success' => true, 'message' => 'OCC deleted.']);
    }

    if ($action === 'remove_offering') {
        $courseId = trim((string) ($body['course_id'] ?? ''));
        $c1 = $conn->prepare("
            SELECT COUNT(*) AS c
            FROM ENROL e
            INNER JOIN OCC o ON o.Occ_ID = e.Occ_ID
            WHERE o.Course_ID = ? AND o.Term_ID = ? AND e.EnrolStatus = 'ACTIVE'
        ");
        $c1->bind_param('ss', $courseId, $termId);
        $c1->execute();
        $eCnt = (int) $c1->get_result()->fetch_assoc()['c'];
        $c1->close();

        if ($eCnt > 0) {
            json_response(['success' => false, 'message' => 'Cannot remove course offering while students are enrolled.'], 409);
        }

        $conn->begin_transaction();
        $delOccs = $conn->prepare("DELETE FROM OCC WHERE Course_ID = ? AND Term_ID = ?");
        $delOccs->bind_param('ss', $courseId, $termId);
        $delOccs->execute();
        $delOccs->close();

        $delOff = $conn->prepare("DELETE FROM COURSE_OFFERING WHERE Course_ID = ? AND Term_ID = ?");
        $delOff->bind_param('ss', $courseId, $termId);
        $delOff->execute();
        $delOff->close();
        $conn->commit();

        json_response(['success' => true, 'message' => 'Course offering removed from working term.']);
    }

    json_response(['success' => false, 'message' => 'Unknown offering action.'], 400);
} catch (Throwable $e) {
    if ($conn->errno) {
        $conn->rollback();
    }
    json_response(['success' => false, 'message' => 'Failed to update offerings/OCCs.'], 500);
}
