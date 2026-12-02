<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/lecturer_helpers.php';

$user    = require_lecturer();
$tutorId = (string) $user['Tutor_ID'];

$groupingId = trim((string) ($_GET['grouping_id'] ?? ''));
if ($groupingId === '') {
    http_response_code(400);
    exit('Missing grouping_id.');
}

$conn     = get_db();
$grouping = get_grouping_with_ownership($conn, $groupingId, $tutorId);
if (!$grouping) {
    http_response_code(404);
    exit('Grouping not found or access denied.');
}

$teams            = get_grouping_teams_with_members($conn, $grouping);
$eligibleStudents = get_eligible_students_for_grouping($conn, $grouping);

$assignedMap = [];
foreach ($teams as $t) {
    foreach ($t['Members'] as $m) {
        $assignedMap[$m['Student_ID']] = true;
    }
}

$unassigned = [];
foreach ($eligibleStudents as $es) {
    if (!isset($assignedMap[$es['Student_ID']])) {
        $unassigned[] = $es;
    }
}

$courseOrEvent = ($grouping['GroupingType'] === 'COURSE')
    ? trim(($grouping['CourseCode'] ?? '') . ' - ' . ($grouping['CourseName'] ?? ''))
    : 'Competition / Event';

$slug = preg_replace('/[^A-Za-z0-9_-]+/', '_', $grouping['Title']) ?? 'grouping';
$filename = 'UniLink_' . trim($slug, '_') . '_' . date('Ymd_His') . '.csv';

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: no-store, no-cache, must-revalidate');

$out = fopen('php://output', 'wb');
// UTF-8 BOM for clean Excel display
fwrite($out, "\xEF\xBB\xBF");

fputcsv($out, [
    'Course / Event',
    'Grouping Project',
    'OCC',
    'Team Name',
    'Matric Number',
    'Student Name',
    'Gender',
    'Nationality',
    'Team Role',
    'Assignment Type',
    'Condition Status',
]);

foreach ($teams as $team) {
    $eval = $team['Evaluation'];
    $condStatus = $eval['isValid']
        ? 'Valid'
        : ('Alert: ' . implode(' | ', $eval['warnings']));

    if (count($team['Members']) === 0) {
        fputcsv($out, [
            $courseOrEvent,
            $grouping['Title'],
            $grouping['OccNames'] ?? '-',
            $team['TeamName'],
            '-',
            '(Empty Team)',
            '-',
            '-',
            '-',
            '-',
            $condStatus,
        ]);
        continue;
    }

    foreach ($team['Members'] as $member) {
        $role = ((int) $member['IsLeader'] === 1)
            ? 'Leader' . (!empty($member['RoleName']) ? ' (' . $member['RoleName'] . ')' : '')
            : (!empty($member['RoleName']) ? $member['RoleName'] : 'Member');

        $assignType = ((int) $member['AssignedByLecturer'] === 1) ? 'Lecturer Assigned' : 'Self / Recruitment';

        fputcsv($out, [
            $courseOrEvent,
            $grouping['Title'],
            $member['OccName'] ?? ($grouping['OccNames'] ?? '-'),
            $team['TeamName'],
            $member['MatricNumber'],
            $member['StudentName'],
            $member['Gender'],
            $member['Nationality'],
            $role,
            $assignType,
            $condStatus,
        ]);
    }
}

if (count($unassigned) > 0) {
    fputcsv($out, []);
    fputcsv($out, ['--- UNASSIGNED STUDENTS (' . count($unassigned) . ') ---']);
    fputcsv($out, [
        'Course / Event',
        'Grouping Project',
        'OCC / Major',
        'Matric Number',
        'Student Name',
        'Gender',
        'Nationality',
        'Status',
    ]);
    foreach ($unassigned as $stu) {
        fputcsv($out, [
            $courseOrEvent,
            $grouping['Title'],
            $stu['OccName'] ?? '-',
            $stu['MatricNumber'],
            $stu['StudentName'],
            $stu['Gender'],
            $stu['Nationality'],
            'Unassigned',
        ]);
    }
}

fclose($out);
exit;
