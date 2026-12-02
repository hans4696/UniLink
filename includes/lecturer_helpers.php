<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

/**
 * Core lecturer helpers: active term lookup, strict condition conflict validation,
 * centralized team condition evaluation, lazy deadline processor, and notifications.
 */

function get_active_term(mysqli $conn): ?array
{
    $stmt = $conn->prepare("SELECT Term_ID, AcademicYear, Semester FROM ACADEMIC_TERM WHERE IsCurrent = 1 LIMIT 1");
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

function get_lecturer_profile(mysqli $conn, string $accountId): ?array
{
    $stmt = $conn->prepare("
        SELECT
            a.Account_ID,
            a.Email,
            a.PhoneNo,
            a.ProfilePicture,
            a.UserRole,
            t.Tutor_ID,
            t.Faculty_ID,
            t.StaffNumber,
            t.TutorName,
            t.OfficeLocation,
            f.FacultyName
        FROM ACCOUNT a
        INNER JOIN TUTOR t ON t.Account_ID = a.Account_ID
        INNER JOIN FACULTY f ON f.Faculty_ID = t.Faculty_ID
        WHERE a.Account_ID = ?
        LIMIT 1
    ");
    $stmt->bind_param('s', $accountId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/**
 * Fetches courses and OCCs taught by a lecturer in the active term, with active enrollment counts.
 */
function get_lecturer_courses_and_occs(mysqli $conn, string $tutorId, string $termId): array
{
    $stmt = $conn->prepare("
        SELECT
            c.Course_ID,
            c.CourseCode,
            c.CourseName,
            c.CreditHours,
            o.Occ_ID,
            o.OccName,
            o.MaxStudents,
            o.Venue,
            o.ScheduleDay,
            o.ScheduleTime,
            (
                SELECT COUNT(*)
                FROM ENROL e
                WHERE e.Occ_ID = o.Occ_ID AND e.EnrolStatus = 'ACTIVE'
            ) AS EnrolledCount
        FROM OCC o
        INNER JOIN COURSE c ON c.Course_ID = o.Course_ID
        WHERE o.Tutor_ID = ? AND o.Term_ID = ?
        ORDER BY c.CourseCode ASC, o.OccName ASC
    ");
    $stmt->bind_param('ss', $tutorId, $termId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $courses = [];
    foreach ($rows as $row) {
        $cid = $row['Course_ID'];
        if (!isset($courses[$cid])) {
            $courses[$cid] = [
                'Course_ID'     => $cid,
                'CourseCode'    => $row['CourseCode'],
                'CourseName'    => $row['CourseName'],
                'CreditHours'   => (int) $row['CreditHours'],
                'TotalEnrolled' => 0,
                'OCCs'          => [],
            ];
        }
        $enrCount = (int) $row['EnrolledCount'];
        $courses[$cid]['TotalEnrolled'] += $enrCount;
        $courses[$cid]['OCCs'][] = [
            'Occ_ID'        => $row['Occ_ID'],
            'OccName'       => $row['OccName'],
            'MaxStudents'   => (int) $row['MaxStudents'],
            'Venue'         => $row['Venue'],
            'ScheduleDay'   => $row['ScheduleDay'],
            'ScheduleTime'  => $row['ScheduleTime'],
            'EnrolledCount' => $enrCount,
        ];
    }

    return array_values($courses);
}

/**
 * Parses an optional integer form field (null/empty -> null, numeric -> int).
 */
function parse_optional_int(mixed $val): ?int
{
    if ($val === null || $val === '') {
        return null;
    }
    if (is_numeric($val)) {
        return (int) $val;
    }
    return null;
}

/**
 * Validates grouping rules and detects impossible/conflicting constraints (Section 7.A).
 *
 * @return array{valid: bool, errors: array<int, string>, normalized: array<string, mixed>}
 */
function validate_grouping_conditions(array $input): array
{
    $errors = [];

    $title       = trim((string) ($input['title'] ?? ''));
    $description = trim((string) ($input['description'] ?? ''));
    $minSize     = parse_optional_int($input['min_group_size'] ?? null);
    $maxSize     = parse_optional_int($input['max_group_size'] ?? null);

    $genderRule = strtoupper(trim((string) ($input['gender_rule'] ?? 'NONE')));
    $minMale    = parse_optional_int($input['min_male'] ?? null);
    $maxMale    = parse_optional_int($input['max_male'] ?? null);
    $minFemale  = parse_optional_int($input['min_female'] ?? null);
    $maxFemale  = parse_optional_int($input['max_female'] ?? null);

    $natRule    = strtoupper(trim((string) ($input['nationality_rule'] ?? 'NONE')));
    $maxLocal   = parse_optional_int($input['max_local'] ?? null);
    $maxForeign = parse_optional_int($input['max_foreign'] ?? null);

    $rawDeadline = trim((string) ($input['deadline'] ?? ''));
    $deadline    = null;

    if ($title === '') {
        $errors[] = 'Grouping title is required.';
    } elseif (mb_strlen($title) > 150) {
        $errors[] = 'Grouping title must be 150 characters or fewer.';
    }

    if ($rawDeadline !== '') {
        $ts = strtotime($rawDeadline);
        if ($ts === false) {
            $errors[] = 'Please provide a valid deadline date and time.';
        } else {
            $deadline = date('Y-m-d H:i:s', $ts);
        }
    }

    // Rule 1: Headcount
    if ($minSize === null || $minSize < 1) {
        $errors[] = 'Minimum group size must be at least 1.';
    }
    if ($maxSize === null || $maxSize < 1) {
        $errors[] = 'Maximum group size must be at least 1.';
    }
    if ($minSize !== null && $maxSize !== null && $maxSize < $minSize) {
        $errors[] = 'Maximum group size cannot be smaller than minimum group size.';
    }

    // Rule 2 & 3: Gender Rule
    if (!in_array($genderRule, ['NONE', 'MIXED', 'SPECIFIC'], true)) {
        $errors[] = 'Invalid gender rule selected.';
    }

    if ($genderRule === 'MIXED' && $maxSize !== null && $maxSize < 2) {
        $errors[] = 'Mixed gender requires a maximum group size of at least 2.';
    }

    if ($genderRule === 'SPECIFIC') {
        $genderVals = [
            'Minimum Male'   => $minMale,
            'Maximum Male'   => $maxMale,
            'Minimum Female' => $minFemale,
            'Maximum Female' => $maxFemale,
        ];
        foreach ($genderVals as $label => $v) {
            if ($v !== null) {
                if ($v < 0) {
                    $errors[] = "{$label} cannot be negative.";
                }
                if ($maxSize !== null && $v > $maxSize) {
                    $errors[] = "{$label} ({$v}) cannot exceed maximum group size ({$maxSize}).";
                }
            }
        }
        if ($minMale !== null && $maxMale !== null && $minMale > $maxMale) {
            $errors[] = 'Minimum Male cannot be greater than Maximum Male.';
        }
        if ($minFemale !== null && $maxFemale !== null && $minFemale > $maxFemale) {
            $errors[] = 'Minimum Female cannot be greater than Maximum Female.';
        }
        if ($maxSize !== null && (($minMale ?? 0) + ($minFemale ?? 0)) > $maxSize) {
            $errors[] = 'Sum of Minimum Male and Minimum Female exceeds Maximum group size.';
        }
        if ($minSize !== null && $maxMale !== null && $maxFemale !== null && ($maxMale + $maxFemale) < $minSize) {
            $errors[] = 'Combined Maximum Male and Maximum Female cannot be less than Minimum group size.';
        }
        if ($minMale === null && $maxMale === null && $minFemale === null && $maxFemale === null) {
            $errors[] = 'Specify at least one Male or Female limit when using Specific Gender Counts.';
        }
    } else {
        $minMale = $maxMale = $minFemale = $maxFemale = null;
    }

    // Rule 4 & 5: Nationality Rule
    if (!in_array($natRule, ['NONE', 'MULTI_NATIONAL', 'LIMITS'], true)) {
        $errors[] = 'Invalid nationality rule selected.';
    }

    if ($natRule === 'MULTI_NATIONAL' && $maxSize !== null && $maxSize < 2) {
        $errors[] = 'Multi-national requires a maximum group size of at least 2.';
    }

    if ($natRule === 'LIMITS') {
        if ($maxLocal !== null) {
            if ($maxLocal < 0) {
                $errors[] = 'Maximum Local students cannot be negative.';
            }
            if ($maxSize !== null && $maxLocal > $maxSize) {
                $errors[] = "Maximum Local ({$maxLocal}) cannot exceed maximum group size ({$maxSize}).";
            }
        }
        if ($maxForeign !== null) {
            if ($maxForeign < 0) {
                $errors[] = 'Maximum Foreign students cannot be negative.';
            }
            if ($maxSize !== null && $maxForeign > $maxSize) {
                $errors[] = "Maximum Foreign ({$maxForeign}) cannot exceed maximum group size ({$maxSize}).";
            }
        }
        if ($minSize !== null && $maxLocal !== null && $maxForeign !== null && ($maxLocal + $maxForeign) < $minSize) {
            $errors[] = 'Combined Maximum Local and Maximum Foreign cannot be less than Minimum group size.';
        }
        if ($maxLocal === null && $maxForeign === null) {
            $errors[] = 'Specify Maximum Local and/or Maximum Foreign when using Nationality Limits.';
        }
    } else {
        $maxLocal = $maxForeign = null;
    }

    return [
        'valid'      => count($errors) === 0,
        'errors'     => $errors,
        'normalized' => [
            'Title'            => $title,
            'Description'      => $description !== '' ? $description : null,
            'MinGroupSize'     => $minSize ?? 1,
            'MaxGroupSize'     => $maxSize ?? 1,
            'GenderRule'       => $genderRule,
            'MinMale'          => $minMale,
            'MaxMale'          => $maxMale,
            'MinFemale'        => $minFemale,
            'MaxFemale'        => $maxFemale,
            'NationalityRule'  => $natRule,
            'MaxLocal'         => $maxLocal,
            'MaxForeign'       => $maxForeign,
            'Deadline'         => $deadline,
        ],
    ];
}

/**
 * Centralized Team Condition Evaluator (Section 7.B).
 * Single source of truth for Dashboard, Manage Teams, Rule-Change notifications, and CSV export.
 *
 * @param array<string, mixed> $grouping
 * @param array<int, array<string, mixed>> $members
 * @return array<string, mixed>
 */
function evaluate_team_conditions(array $grouping, array $members): array
{
    $currentCount = count($members);
    $minSize      = (int) ($grouping['MinGroupSize'] ?? 1);
    $maxSize      = max(1, (int) ($grouping['MaxGroupSize'] ?? 1));

    $progressPercent = (int) min(100, round(($currentCount / $maxSize) * 100));
    $isFull          = $currentCount >= $maxSize;
    $isOverMax       = $currentCount > $maxSize;

    $checks           = [];
    $warnings         = [];
    $hasHardViolation = false;

    // 1. Group Size Check
    if ($isOverMax) {
        $hasHardViolation = true;
        $msg = "Over Max Size: {$currentCount}/{$maxSize}";
        $checks[] = ['key' => 'size', 'label' => $msg, 'met' => false, 'severity' => 'error'];
        $warnings[] = $msg;
    } elseif ($currentCount < $minSize) {
        $msg = "Size {$currentCount}/{$minSize}–{$maxSize} (Min {$minSize} required)";
        $checks[] = ['key' => 'size', 'label' => "Size {$currentCount}/{$maxSize} (Min {$minSize})", 'met' => false, 'severity' => 'pending'];
        $warnings[] = $msg;
    } else {
        $checks[] = ['key' => 'size', 'label' => "Size {$minSize}–{$maxSize}", 'met' => true, 'severity' => 'ok'];
    }

    // 2. OCC Check (for SAME_OCC course groupings)
    $occRule = (string) ($grouping['OccRule'] ?? 'NOT_APPLICABLE');
    if (($grouping['GroupingType'] ?? '') === 'COURSE' && $occRule === 'SAME_OCC' && $currentCount > 0) {
        $distinctOccs = [];
        foreach ($members as $m) {
            $occKey = (string) ($m['Occ_ID'] ?? $m['OccName'] ?? '');
            if ($occKey !== '') {
                $distinctOccs[$occKey] = true;
            }
        }
        if (count($distinctOccs) > 1) {
            $hasHardViolation = true;
            $msg = 'Same OCC Required (mixed OCCs found)';
            $checks[] = ['key' => 'occ', 'label' => $msg, 'met' => false, 'severity' => 'error'];
            $warnings[] = $msg;
        } else {
            $checks[] = ['key' => 'occ', 'label' => 'Same OCC', 'met' => true, 'severity' => 'ok'];
        }
    }

    // 3. Gender Check
    $maleCount   = 0;
    $femaleCount = 0;
    foreach ($members as $m) {
        if (($m['Gender'] ?? '') === 'Female') {
            $femaleCount++;
        } elseif (($m['Gender'] ?? '') === 'Male') {
            $maleCount++;
        }
    }

    $genderRule = (string) ($grouping['GenderRule'] ?? 'NONE');
    if ($genderRule === 'MIXED') {
        if ($maleCount >= 1 && $femaleCount >= 1) {
            $checks[] = ['key' => 'gender', 'label' => 'Mixed Gender', 'met' => true, 'severity' => 'ok'];
        } else {
            $msg = 'Mixed Gender Required (≥1 Male & ≥1 Female)';
            if ($isFull) {
                $hasHardViolation = true;
            }
            $checks[] = ['key' => 'gender', 'label' => 'Mixed Gender Required', 'met' => false, 'severity' => $isFull ? 'error' : 'pending'];
            $warnings[] = $msg;
        }
    } elseif ($genderRule === 'SPECIFIC') {
        $minM = $grouping['MinMale'] !== null ? (int) $grouping['MinMale'] : null;
        $maxM = $grouping['MaxMale'] !== null ? (int) $grouping['MaxMale'] : null;
        $minF = $grouping['MinFemale'] !== null ? (int) $grouping['MinFemale'] : null;
        $maxF = $grouping['MaxFemale'] !== null ? (int) $grouping['MaxFemale'] : null;

        $genderIssues = [];
        $genderHard   = false;

        if ($maxM !== null && $maleCount > $maxM) {
            $genderHard = true;
            $genderIssues[] = "Male {$maleCount}/{$maxM} max";
        }
        if ($maxF !== null && $femaleCount > $maxF) {
            $genderHard = true;
            $genderIssues[] = "Female {$femaleCount}/{$maxF} max";
        }
        if ($minM !== null && $maleCount < $minM) {
            $genderIssues[] = "Need ≥{$minM} Male (now {$maleCount})";
            if ($isFull) {
                $genderHard = true;
            }
        }
        if ($minF !== null && $femaleCount < $minF) {
            $genderIssues[] = "Need ≥{$minF} Female (now {$femaleCount})";
            if ($isFull) {
                $genderHard = true;
            }
        }

        if (count($genderIssues) === 0) {
            $checks[] = ['key' => 'gender', 'label' => "Gender ({$maleCount}M / {$femaleCount}F)", 'met' => true, 'severity' => 'ok'];
        } else {
            if ($genderHard) {
                $hasHardViolation = true;
            }
            $msg = 'Gender: ' . implode(', ', $genderIssues);
            $checks[] = ['key' => 'gender', 'label' => $msg, 'met' => false, 'severity' => $genderHard ? 'error' : 'pending'];
            $warnings[] = $msg;
        }
    }

    // 4. Nationality Check
    $localCount     = 0;
    $foreignCount   = 0;
    $nationalities  = [];
    foreach ($members as $m) {
        $nat = trim((string) ($m['Nationality'] ?? ''));
        if ($nat !== '') {
            $nationalities[strtolower($nat)] = true;
        }
        if (strcasecmp($nat, 'Malaysian') === 0) {
            $localCount++;
        } else {
            $foreignCount++;
        }
    }

    $natRule = (string) ($grouping['NationalityRule'] ?? 'NONE');
    if ($natRule === 'MULTI_NATIONAL') {
        if (count($nationalities) >= 2) {
            $checks[] = ['key' => 'nationality', 'label' => 'Multi-National', 'met' => true, 'severity' => 'ok'];
        } else {
            if ($isFull) {
                $hasHardViolation = true;
            }
            $msg = 'Multi-National Required (≥2 nationalities)';
            $checks[] = ['key' => 'nationality', 'label' => 'Multi-National Required', 'met' => false, 'severity' => $isFull ? 'error' : 'pending'];
            $warnings[] = $msg;
        }
    } elseif ($natRule === 'LIMITS') {
        $maxL = $grouping['MaxLocal'] !== null ? (int) $grouping['MaxLocal'] : null;
        $maxF = $grouping['MaxForeign'] !== null ? (int) $grouping['MaxForeign'] : null;

        $natIssues = [];
        $natHard   = false;
        if ($maxL !== null && $localCount > $maxL) {
            $natHard = true;
            $natIssues[] = "Local {$localCount}/{$maxL} max";
        }
        if ($maxF !== null && $foreignCount > $maxF) {
            $natHard = true;
            $natIssues[] = "Foreign {$foreignCount}/{$maxF} max";
        }

        if (count($natIssues) === 0) {
            $checks[] = ['key' => 'nationality', 'label' => "Nationality ({$localCount}L / {$foreignCount}F)", 'met' => true, 'severity' => 'ok'];
        } else {
            $hasHardViolation = true;
            $msg = 'Nationality: ' . implode(', ', $natIssues);
            $checks[] = ['key' => 'nationality', 'label' => $msg, 'met' => false, 'severity' => 'error'];
            $warnings[] = $msg;
        }
    }

    $isValid = ($currentCount >= $minSize && $currentCount <= $maxSize && count($warnings) === 0);

    if ($isValid) {
        $status = 'valid';
    } elseif ($hasHardViolation || $currentCount === 0) {
        $status = $hasHardViolation ? 'warning' : 'recruiting';
    } else {
        $status = 'recruiting';
    }

    return [
        'currentCount'     => $currentCount,
        'minSize'          => $minSize,
        'maxSize'          => $maxSize,
        'progressPercent'  => $progressPercent,
        'isFull'           => $isFull,
        'isOverMax'        => $isOverMax,
        'isValid'          => $isValid,
        'hasHardViolation' => $hasHardViolation,
        'status'           => $status,
        'checks'           => $checks,
        'warnings'         => $warnings,
        'maleCount'        => $maleCount,
        'femaleCount'      => $femaleCount,
        'localCount'       => $localCount,
        'foreignCount'     => $foreignCount,
    ];
}

/**
 * Formats a concise list of human-readable active rule badges for a grouping.
 *
 * @return array<int, string>
 */
function get_grouping_rule_badges(array $grouping): array
{
    $badges = [];
    $min = (int) $grouping['MinGroupSize'];
    $max = (int) $grouping['MaxGroupSize'];
    $badges[] = $min === $max ? "Size: {$min}" : "Size: {$min}–{$max}";

    if (($grouping['GroupingType'] ?? '') === 'COURSE') {
        $badges[] = ($grouping['OccRule'] ?? '') === 'SAME_OCC' ? 'Same OCC Only' : 'Different OCC Allowed';
    }

    $genderRule = (string) ($grouping['GenderRule'] ?? 'NONE');
    if ($genderRule === 'MIXED') {
        $badges[] = 'Mixed Gender';
    } elseif ($genderRule === 'SPECIFIC') {
        $parts = [];
        if ($grouping['MinMale'] !== null) $parts[] = "Min {$grouping['MinMale']}M";
        if ($grouping['MaxMale'] !== null) $parts[] = "Max {$grouping['MaxMale']}M";
        if ($grouping['MinFemale'] !== null) $parts[] = "Min {$grouping['MinFemale']}F";
        if ($grouping['MaxFemale'] !== null) $parts[] = "Max {$grouping['MaxFemale']}F";
        $badges[] = 'Gender: ' . implode(', ', $parts);
    }

    $natRule = (string) ($grouping['NationalityRule'] ?? 'NONE');
    if ($natRule === 'MULTI_NATIONAL') {
        $badges[] = 'Multi-National';
    } elseif ($natRule === 'LIMITS') {
        $parts = [];
        if ($grouping['MaxLocal'] !== null) $parts[] = "Max {$grouping['MaxLocal']} Local";
        if ($grouping['MaxForeign'] !== null) $parts[] = "Max {$grouping['MaxForeign']} Foreign";
        $badges[] = implode(', ', $parts);
    }

    return $badges;
}

/**
 * Computes effective lock status considering LockOverride and Deadline.
 *
 * @return array{isLocked: bool, label: string, badgeClass: string}
 */
function compute_effective_lock_status(array $grouping): array
{
    $override = (string) ($grouping['LockOverride'] ?? 'AUTO');
    if ($override === 'LOCKED') {
        return ['isLocked' => true, 'label' => 'Locked (Manual)', 'badgeClass' => 'badge--red'];
    }
    if ($override === 'UNLOCKED') {
        return ['isLocked' => false, 'label' => 'Unlocked (Override)', 'badgeClass' => 'badge--blue'];
    }
    if (!empty($grouping['Deadline']) && strtotime((string) $grouping['Deadline']) < time()) {
        return ['isLocked' => true, 'label' => 'Locked (Deadline)', 'badgeClass' => 'badge--amber'];
    }
    return ['isLocked' => false, 'label' => 'Open', 'badgeClass' => 'badge--green'];
}

/**
 * Fetches all eligible students for a grouping (Course OCC enrollment or Event target audience).
 */
function get_eligible_students_for_grouping(mysqli $conn, array $grouping): array
{
    $groupingId = (string) $grouping['Grouping_ID'];

    if (($grouping['GroupingType'] ?? '') === 'COURSE') {
        $stmt = $conn->prepare("
            SELECT
                s.Student_ID,
                s.Account_ID,
                s.StudentName,
                s.MatricNumber,
                s.Nationality,
                s.Gender,
                m.MajorName,
                d.StudyLevel,
                MIN(o.Occ_ID) AS Occ_ID,
                GROUP_CONCAT(DISTINCT o.OccName ORDER BY o.OccName SEPARATOR ', ') AS OccName
            FROM GROUPING_OCC go
            INNER JOIN OCC o ON o.Occ_ID = go.Occ_ID
            INNER JOIN ENROL e ON e.Occ_ID = o.Occ_ID AND e.EnrolStatus = 'ACTIVE'
            INNER JOIN STUDENT s ON s.Student_ID = e.Student_ID
            INNER JOIN MAJOR m ON m.Major_ID = s.Major_ID
            INNER JOIN DEGREE d ON d.Degree_ID = m.Degree_ID
            WHERE go.Grouping_ID = ?
            GROUP BY s.Student_ID, s.Account_ID, s.StudentName, s.MatricNumber, s.Nationality, s.Gender, m.MajorName, d.StudyLevel
            ORDER BY OccName ASC, s.StudentName ASC
        ");
        $stmt->bind_param('s', $groupingId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    }

    // EVENT grouping: target audience within active term
    $termId      = (string) $grouping['Term_ID'];
    $audType     = (string) ($grouping['TargetAudienceType'] ?? 'ALL');
    $studyLevel  = $grouping['TargetStudyLevel'] ?? null;

    if ($audType === 'STUDY_LEVEL' && !empty($studyLevel)) {
        $stmt = $conn->prepare("
            SELECT
                s.Student_ID, s.Account_ID, s.StudentName, s.MatricNumber, s.Nationality, s.Gender,
                m.MajorName, d.StudyLevel, NULL AS Occ_ID, m.MajorName AS OccName
            FROM STUDENT s
            INNER JOIN MAJOR m ON m.Major_ID = s.Major_ID
            INNER JOIN DEGREE d ON d.Degree_ID = m.Degree_ID
            WHERE s.CurrentTerm_ID = ? AND d.StudyLevel = ?
            ORDER BY s.StudentName ASC
        ");
        $stmt->bind_param('ss', $termId, $studyLevel);
    } elseif ($audType === 'MAJOR') {
        $stmt = $conn->prepare("
            SELECT
                s.Student_ID, s.Account_ID, s.StudentName, s.MatricNumber, s.Nationality, s.Gender,
                m.MajorName, d.StudyLevel, NULL AS Occ_ID, m.MajorName AS OccName
            FROM STUDENT s
            INNER JOIN MAJOR m ON m.Major_ID = s.Major_ID
            INNER JOIN DEGREE d ON d.Degree_ID = m.Degree_ID
            INNER JOIN GROUPING_TARGET_MAJOR gtm ON gtm.Major_ID = s.Major_ID AND gtm.Grouping_ID = ?
            WHERE s.CurrentTerm_ID = ?
            ORDER BY s.StudentName ASC
        ");
        $stmt->bind_param('ss', $groupingId, $termId);
    } elseif ($audType === 'COMBINED' && !empty($studyLevel)) {
        $stmt = $conn->prepare("
            SELECT
                s.Student_ID, s.Account_ID, s.StudentName, s.MatricNumber, s.Nationality, s.Gender,
                m.MajorName, d.StudyLevel, NULL AS Occ_ID, m.MajorName AS OccName
            FROM STUDENT s
            INNER JOIN MAJOR m ON m.Major_ID = s.Major_ID
            INNER JOIN DEGREE d ON d.Degree_ID = m.Degree_ID
            INNER JOIN GROUPING_TARGET_MAJOR gtm ON gtm.Major_ID = s.Major_ID AND gtm.Grouping_ID = ?
            WHERE s.CurrentTerm_ID = ? AND d.StudyLevel = ?
            ORDER BY s.StudentName ASC
        ");
        $stmt->bind_param('sss', $groupingId, $termId, $studyLevel);
    } else {
        $stmt = $conn->prepare("
            SELECT
                s.Student_ID, s.Account_ID, s.StudentName, s.MatricNumber, s.Nationality, s.Gender,
                m.MajorName, d.StudyLevel, NULL AS Occ_ID, m.MajorName AS OccName
            FROM STUDENT s
            INNER JOIN MAJOR m ON m.Major_ID = s.Major_ID
            INNER JOIN DEGREE d ON d.Degree_ID = m.Degree_ID
            WHERE s.CurrentTerm_ID = ?
            ORDER BY s.StudentName ASC
        ");
        $stmt->bind_param('s', $termId);
    }

    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/**
 * Inserts a notification row into NOTIFICATION.
 */
function create_notification(
    mysqli $conn,
    string $accountId,
    string $type,
    string $title,
    string $message,
    ?string $groupingId = null,
    ?string $teamId = null,
    ?string $actionUrl = null
): void {
    $notifId = generate_uuid();
    $stmt = $conn->prepare("
        INSERT INTO NOTIFICATION (
            Notification_ID, Account_ID, NotificationType, Title, Message,
            RelatedGrouping_ID, RelatedTeam_ID, ActionURL, IsRead
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0)
    ");
    $stmt->bind_param(
        'ssssssss',
        $notifId,
        $accountId,
        $type,
        $title,
        $message,
        $groupingId,
        $teamId,
        $actionUrl
    );
    $stmt->execute();
    $stmt->close();
}

/**
 * Sends the same notification to multiple unique Account_IDs.
 *
 * @param array<int, string> $accountIds
 */
function notify_accounts(
    mysqli $conn,
    array $accountIds,
    string $type,
    string $title,
    string $message,
    ?string $groupingId = null,
    ?string $teamId = null,
    ?string $actionUrl = null
): void {
    $uniqueIds = array_values(array_unique(array_filter($accountIds, static fn($id): bool => is_string($id) && $id !== '')));
    if (count($uniqueIds) === 0) {
        return;
    }

    $stmt = $conn->prepare("
        INSERT INTO NOTIFICATION (
            Notification_ID, Account_ID, NotificationType, Title, Message,
            RelatedGrouping_ID, RelatedTeam_ID, ActionURL, IsRead
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0)
    ");

    foreach ($uniqueIds as $accId) {
        $notifId = generate_uuid();
        $stmt->bind_param(
            'ssssssss',
            $notifId,
            $accId,
            $type,
            $title,
            $message,
            $groupingId,
            $teamId,
            $actionUrl
        );
        $stmt->execute();
    }
    $stmt->close();
}

/**
 * Lazy Deadline Processor (Section 7.C).
 * Hides OPEN recruitment posts and notifies eligible students once when an AUTO grouping expires.
 */
function process_expired_deadlines(mysqli $conn): void
{
    $stmt = $conn->prepare("
        SELECT gp.*, c.CourseCode
        FROM GROUPING_PROJECT gp
        LEFT JOIN COURSE c ON c.Course_ID = gp.Course_ID
        WHERE gp.Deadline IS NOT NULL
          AND gp.Deadline < NOW()
          AND gp.LockOverride = 'AUTO'
          AND gp.DeadlineProcessed = 0
    ");
    $stmt->execute();
    $expiredGroupings = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    if (count($expiredGroupings) === 0) {
        return;
    }

    foreach ($expiredGroupings as $gp) {
        $groupingId = (string) $gp['Grouping_ID'];
        try {
            $conn->begin_transaction();

            // Claim row atomically so concurrent requests cannot double-notify
            $claim = $conn->prepare("
                UPDATE GROUPING_PROJECT
                SET DeadlineProcessed = 1
                WHERE Grouping_ID = ? AND DeadlineProcessed = 0
            ");
            $claim->bind_param('s', $groupingId);
            $claim->execute();
            $claimed = $claim->affected_rows;
            $claim->close();

            if ($claimed !== 1) {
                $conn->rollback();
                continue;
            }

            // Close OPEN recruitment posts with DEADLINE_PASSED
            $closeStmt = $conn->prepare("
                UPDATE RECRUITMENT_POST
                SET PostStatus = 'CLOSED', CloseReason = 'DEADLINE_PASSED'
                WHERE Grouping_ID = ? AND PostStatus = 'OPEN'
            ");
            $closeStmt->bind_param('s', $groupingId);
            $closeStmt->execute();
            $closeStmt->close();

            // Notify all eligible students (including post owners)
            $students = get_eligible_students_for_grouping($conn, $gp);
            $accountIds = array_column($students, 'Account_ID');
            $prefix = !empty($gp['CourseCode']) ? "{$gp['CourseCode']} · " : '';
            $title = 'Grouping Deadline Reached';
            $msg   = "The team formation deadline for {$prefix}\"{$gp['Title']}\" has passed. Open recruitment posts are now closed.";

            notify_accounts($conn, $accountIds, 'DEADLINE_CLOSED', $title, $msg, $groupingId, null, 'student_applications.php');

            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
        }
    }
}

/**
 * Loads a grouping project and enforces lecturer ownership.
 */
function get_grouping_with_ownership(mysqli $conn, string $groupingId, string $tutorId): ?array
{
    $stmt = $conn->prepare("
        SELECT
            gp.*,
            c.CourseCode,
            c.CourseName,
            t.AcademicYear,
            t.Semester,
            (
                SELECT GROUP_CONCAT(o.OccName ORDER BY o.OccName SEPARATOR ', ')
                FROM GROUPING_OCC go
                INNER JOIN OCC o ON o.Occ_ID = go.Occ_ID
                WHERE go.Grouping_ID = gp.Grouping_ID
            ) AS OccNames
        FROM GROUPING_PROJECT gp
        LEFT JOIN COURSE c ON c.Course_ID = gp.Course_ID
        INNER JOIN ACADEMIC_TERM t ON t.Term_ID = gp.Term_ID
        WHERE gp.Grouping_ID = ? AND gp.Tutor_ID = ?
        LIMIT 1
    ");
    $stmt->bind_param('ss', $groupingId, $tutorId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        return null;
    }

    if (($row['GroupingType'] ?? '') === 'EVENT') {
        $mStmt = $conn->prepare("
            SELECT m.Major_ID, m.MajorName
            FROM GROUPING_TARGET_MAJOR gtm
            INNER JOIN MAJOR m ON m.Major_ID = gtm.Major_ID
            WHERE gtm.Grouping_ID = ?
            ORDER BY m.MajorName ASC
        ");
        $mStmt->bind_param('s', $groupingId);
        $mStmt->execute();
        $row['TargetMajors'] = $mStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $mStmt->close();
    } else {
        $row['TargetMajors'] = [];
    }

    return $row;
}

/**
 * Loads all teams and their members (with OCC info) for a grouping.
 *
 * @return array<int, array<string, mixed>>
 */
function get_grouping_teams_with_members(mysqli $conn, array $grouping): array
{
    $groupingId = (string) $grouping['Grouping_ID'];

    $tStmt = $conn->prepare("
        SELECT Team_ID, Grouping_ID, TeamName, LeaderStudent_ID, TeamStatus, ChatPlatform, ChatLink, TeamNote, CreatedAt
        FROM TEAM
        WHERE Grouping_ID = ?
        ORDER BY CreatedAt ASC, TeamName ASC
    ");
    $tStmt->bind_param('s', $groupingId);
    $tStmt->execute();
    $teams = $tStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $tStmt->close();

    if (count($teams) === 0) {
        return [];
    }

    $isCourse = (($grouping['GroupingType'] ?? '') === 'COURSE');

    if ($isCourse) {
        $mSql = "
            SELECT
                tm.TeamMember_ID,
                tm.Team_ID,
                tm.Student_ID,
                tm.RoleName,
                tm.IsLeader,
                tm.AssignedByLecturer,
                tm.JoinedAt,
                s.Account_ID,
                s.StudentName,
                s.MatricNumber,
                s.Nationality,
                s.Gender,
                MIN(o.Occ_ID) AS Occ_ID,
                GROUP_CONCAT(DISTINCT o.OccName ORDER BY o.OccName SEPARATOR ', ') AS OccName
            FROM TEAM_MEMBER tm
            INNER JOIN STUDENT s ON s.Student_ID = tm.Student_ID
            LEFT JOIN GROUPING_OCC go ON go.Grouping_ID = tm.Grouping_ID
            LEFT JOIN ENROL e ON e.Student_ID = s.Student_ID AND e.Occ_ID = go.Occ_ID AND e.EnrolStatus = 'ACTIVE'
            LEFT JOIN OCC o ON o.Occ_ID = e.Occ_ID
            WHERE tm.Grouping_ID = ?
            GROUP BY tm.TeamMember_ID, tm.Team_ID, tm.Student_ID, tm.RoleName, tm.IsLeader, tm.AssignedByLecturer, tm.JoinedAt,
                     s.Account_ID, s.StudentName, s.MatricNumber, s.Nationality, s.Gender
            ORDER BY tm.IsLeader DESC, tm.JoinedAt ASC
        ";
    } else {
        $mSql = "
            SELECT
                tm.TeamMember_ID,
                tm.Team_ID,
                tm.Student_ID,
                tm.RoleName,
                tm.IsLeader,
                tm.AssignedByLecturer,
                tm.JoinedAt,
                s.Account_ID,
                s.StudentName,
                s.MatricNumber,
                s.Nationality,
                s.Gender,
                NULL AS Occ_ID,
                m.MajorName AS OccName
            FROM TEAM_MEMBER tm
            INNER JOIN STUDENT s ON s.Student_ID = tm.Student_ID
            INNER JOIN MAJOR m ON m.Major_ID = s.Major_ID
            WHERE tm.Grouping_ID = ?
            ORDER BY tm.IsLeader DESC, tm.JoinedAt ASC
        ";
    }

    $mStmt = $conn->prepare($mSql);
    $mStmt->bind_param('s', $groupingId);
    $mStmt->execute();
    $memberRows = $mStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $mStmt->close();

    $membersByTeam = [];
    foreach ($memberRows as $mr) {
        $membersByTeam[$mr['Team_ID']][] = $mr;
    }

    foreach ($teams as &$team) {
        $teamMembers = $membersByTeam[$team['Team_ID']] ?? [];
        $team['Members']    = $teamMembers;
        $team['Evaluation'] = evaluate_team_conditions($grouping, $teamMembers);
    }
    unset($team);

    return $teams;
}

/**
 * Formats target audience label for an EVENT grouping.
 */
function format_event_audience_label(array $grouping): string
{
    $type  = (string) ($grouping['TargetAudienceType'] ?? 'ALL');
    $level = (string) ($grouping['TargetStudyLevel'] ?? '');
    $majors = $grouping['TargetMajors'] ?? [];
    $majorNames = array_column($majors, 'MajorName');

    if ($type === 'STUDY_LEVEL') {
        return $level !== '' ? $level : 'By Study Level';
    }
    if ($type === 'MAJOR') {
        return count($majorNames) > 0 ? implode(', ', $majorNames) : 'Specific Majors';
    }
    if ($type === 'COMBINED') {
        $mText = count($majorNames) > 0 ? implode(', ', $majorNames) : 'Selected Majors';
        return ($level !== '' ? "{$level} · " : '') . $mText;
    }
    return 'All Students';
}
