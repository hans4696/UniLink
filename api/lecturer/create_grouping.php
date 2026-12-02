<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/lecturer_helpers.php';

$user    = require_lecturer_api();
$tutorId = (string) $user['Tutor_ID'];
$body    = get_json_input();
require_post_and_csrf($body);

$conn       = get_db();
$activeTerm = get_active_term($conn);

if (!$activeTerm) {
    json_response(['success' => false, 'message' => 'No active academic term is configured.'], 400);
}
$termId = (string) $activeTerm['Term_ID'];

$groupingType = strtoupper(trim((string) ($body['grouping_type'] ?? 'COURSE')));
if (!in_array($groupingType, ['COURSE', 'EVENT'], true)) {
    json_response(['success' => false, 'message' => 'Invalid grouping type.'], 422);
}

$validation = validate_grouping_conditions($body);
$errors     = $validation['errors'];
$norm       = $validation['normalized'];

if ($groupingType === 'COURSE') {
    $courseId = trim((string) ($body['course_id'] ?? ''));
    $occIds   = is_array($body['occ_ids'] ?? null)
        ? array_values(array_unique(array_filter(array_map('strval', $body['occ_ids']))))
        : [];
    $occRule  = strtoupper(trim((string) ($body['occ_rule'] ?? 'SAME_OCC')));

    if ($courseId === '') {
        $errors[] = 'Please select a course.';
    }
    if (count($occIds) === 0) {
        $errors[] = 'Please select at least one OCC.';
    }
    if (!in_array($occRule, ['SAME_OCC', 'ANY_OCC'], true)) {
        $errors[] = 'Invalid OCC rule selected.';
    }

    if (count($errors) > 0) {
        json_response(['success' => false, 'message' => $errors[0], 'errors' => $errors], 422);
    }

    // Verify all selected OCCs belong to this lecturer, active term, and course
    $checkOccStmt = $conn->prepare("
        SELECT Occ_ID
        FROM OCC
        WHERE Occ_ID = ? AND Course_ID = ? AND Term_ID = ? AND Tutor_ID = ?
        LIMIT 1
    ");
    foreach ($occIds as $oid) {
        $checkOccStmt->bind_param('ssss', $oid, $courseId, $termId, $tutorId);
        $checkOccStmt->execute();
        if (!$checkOccStmt->get_result()->fetch_assoc()) {
            $checkOccStmt->close();
            json_response(['success' => false, 'message' => 'One or more selected OCCs are invalid or not assigned to you.'], 403);
        }
    }
    $checkOccStmt->close();

    try {
        $conn->begin_transaction();

        $insProj = $conn->prepare("
            INSERT INTO GROUPING_PROJECT (
                Grouping_ID, Term_ID, Tutor_ID, GroupingType, Course_ID, Title, Description,
                MinGroupSize, MaxGroupSize, OccRule, GenderRule, MinMale, MaxMale, MinFemale, MaxFemale,
                NationalityRule, MaxLocal, MaxForeign, TargetAudienceType, TargetStudyLevel,
                Deadline, LockOverride, DeadlineProcessed
            ) VALUES (?, ?, ?, 'COURSE', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, NULL, ?, 'AUTO', 0)
        ");
        $insOcc = $conn->prepare("INSERT INTO GROUPING_OCC (GroupingOcc_ID, Grouping_ID, Occ_ID) VALUES (?, ?, ?)");

        $createdIds = [];

        if ($occRule === 'SAME_OCC') {
            foreach ($occIds as $oid) {
                $gid = generate_uuid();
                $insProj->bind_param(
                    'ssssssiissiiiisiis',
                    $gid,
                    $termId,
                    $tutorId,
                    $courseId,
                    $norm['Title'],
                    $norm['Description'],
                    $norm['MinGroupSize'],
                    $norm['MaxGroupSize'],
                    $occRule,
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
                $insProj->execute();

                $goId = generate_uuid();
                $insOcc->bind_param('sss', $goId, $gid, $oid);
                $insOcc->execute();
                $createdIds[] = $gid;
            }
        } else {
            // ANY_OCC: single GROUPING_PROJECT linked to all selected OCCs
            $gid = generate_uuid();
            $insProj->bind_param(
                'ssssssiissiiiisiis',
                $gid,
                $termId,
                $tutorId,
                $courseId,
                $norm['Title'],
                $norm['Description'],
                $norm['MinGroupSize'],
                $norm['MaxGroupSize'],
                $occRule,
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
            $insProj->execute();

            foreach ($occIds as $oid) {
                $goId = generate_uuid();
                $insOcc->bind_param('sss', $goId, $gid, $oid);
                $insOcc->execute();
            }
            $createdIds[] = $gid;
        }

        $insProj->close();
        $insOcc->close();
        $conn->commit();

        json_response([
            'success'       => true,
            'created_count' => count($createdIds),
            'grouping_ids'  => $createdIds,
            'message'       => count($createdIds) > 1
                ? count($createdIds) . ' separate Same-OCC groupings created successfully.'
                : 'Grouping created successfully.',
        ]);
    } catch (Throwable $e) {
        $conn->rollback();
        json_response(['success' => false, 'message' => 'Database error while creating grouping.'], 500);
    }
}

// EVENT Grouping
$audienceType = strtoupper(trim((string) ($body['target_audience_type'] ?? 'ALL')));
$studyLevel   = trim((string) ($body['target_study_level'] ?? ''));
$majorIds     = is_array($body['target_major_ids'] ?? null)
    ? array_values(array_unique(array_filter(array_map('strval', $body['target_major_ids']))))
    : [];

if (!in_array($audienceType, ['ALL', 'STUDY_LEVEL', 'MAJOR', 'COMBINED'], true)) {
    $errors[] = 'Invalid target audience type.';
}
if (in_array($audienceType, ['STUDY_LEVEL', 'COMBINED'], true) && !in_array($studyLevel, ['Undergraduate', 'Postgraduate'], true)) {
    $errors[] = 'Please select a valid study level (Undergraduate or Postgraduate).';
}
if (in_array($audienceType, ['MAJOR', 'COMBINED'], true) && count($majorIds) === 0) {
    $errors[] = 'Please select at least one target major.';
}

if (count($errors) > 0) {
    json_response(['success' => false, 'message' => $errors[0], 'errors' => $errors], 422);
}

$resolvedStudyLevel = in_array($audienceType, ['STUDY_LEVEL', 'COMBINED'], true) ? $studyLevel : null;
$resolvedMajors     = in_array($audienceType, ['MAJOR', 'COMBINED'], true) ? $majorIds : [];

if (count($resolvedMajors) > 0) {
    $chkMajor = $conn->prepare("SELECT Major_ID FROM MAJOR WHERE Major_ID = ? LIMIT 1");
    foreach ($resolvedMajors as $mid) {
        $chkMajor->bind_param('s', $mid);
        $chkMajor->execute();
        if (!$chkMajor->get_result()->fetch_assoc()) {
            $chkMajor->close();
            json_response(['success' => false, 'message' => 'One or more selected majors are invalid.'], 422);
        }
    }
    $chkMajor->close();
}

try {
    $conn->begin_transaction();

    $gid     = generate_uuid();
    $occRule = 'NOT_APPLICABLE';
    $insEvent = $conn->prepare("
        INSERT INTO GROUPING_PROJECT (
            Grouping_ID, Term_ID, Tutor_ID, GroupingType, Course_ID, Title, Description,
            MinGroupSize, MaxGroupSize, OccRule, GenderRule, MinMale, MaxMale, MinFemale, MaxFemale,
            NationalityRule, MaxLocal, MaxForeign, TargetAudienceType, TargetStudyLevel,
            Deadline, LockOverride, DeadlineProcessed
        ) VALUES (?, ?, ?, 'EVENT', NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'AUTO', 0)
    ");
    $insEvent->bind_param(
        'sssssiissiiiisiisss',
        $gid,
        $termId,
        $tutorId,
        $norm['Title'],
        $norm['Description'],
        $norm['MinGroupSize'],
        $norm['MaxGroupSize'],
        $occRule,
        $norm['GenderRule'],
        $norm['MinMale'],
        $norm['MaxMale'],
        $norm['MinFemale'],
        $norm['MaxFemale'],
        $norm['NationalityRule'],
        $norm['MaxLocal'],
        $norm['MaxForeign'],
        $audienceType,
        $resolvedStudyLevel,
        $norm['Deadline']
    );
    $insEvent->execute();
    $insEvent->close();

    if (count($resolvedMajors) > 0) {
        $insMajor = $conn->prepare("INSERT INTO GROUPING_TARGET_MAJOR (TargetMajor_ID, Grouping_ID, Major_ID) VALUES (?, ?, ?)");
        foreach ($resolvedMajors as $mid) {
            $tmId = generate_uuid();
            $insMajor->bind_param('sss', $tmId, $gid, $mid);
            $insMajor->execute();
        }
        $insMajor->close();
    }

    // Notify all matching targeted students with NEW_EVENT
    $eventRow = get_grouping_with_ownership($conn, $gid, $tutorId);
    if ($eventRow) {
        $targetedStudents = get_eligible_students_for_grouping($conn, $eventRow);
        $accountIds       = array_column($targetedStudents, 'Account_ID');
        $notifTitle       = 'New Competition / Event Grouping';
        $notifMessage     = "A new event \"{$norm['Title']}\" is now open for team formation (group size {$norm['MinGroupSize']}–{$norm['MaxGroupSize']}).";
        notify_accounts($conn, $accountIds, 'NEW_EVENT', $notifTitle, $notifMessage, $gid, null, 'dashboard.php');
    }

    $conn->commit();

    json_response([
        'success'     => true,
        'grouping_id' => $gid,
        'message'     => 'Competition / Event created and targeted students notified.',
    ]);
} catch (Throwable $e) {
    $conn->rollback();
    json_response(['success' => false, 'message' => 'Database error while creating event.'], 500);
}
