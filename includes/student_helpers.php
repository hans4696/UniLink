<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/lecturer_helpers.php';

/**
 * Shared Student Module helpers:
 * - Student profile, skills, and active enrollments
 * - Grouping & team loaders
 * - Lookahead Condition Eligibility Engine: canStudentApply()
 * - Atomic Acceptance & Solo-Post Auto-Close transaction helper
 */

function get_student_profile(mysqli $conn, string $accountId): ?array
{
    $stmt = $conn->prepare("
        SELECT
            a.Account_ID,
            a.Email,
            a.PhoneNo,
            a.ProfilePicture,
            a.UserRole,
            s.Student_ID,
            s.Major_ID,
            s.CurrentTerm_ID,
            s.StudentName,
            s.MatricNumber,
            s.Nationality,
            s.Gender,
            m.MajorName,
            d.Degree_ID,
            d.DegreeName,
            d.StudyLevel,
            f.FacultyName,
            t.AcademicYear,
            t.Semester
        FROM ACCOUNT a
        INNER JOIN STUDENT s ON s.Account_ID = a.Account_ID
        INNER JOIN MAJOR m ON m.Major_ID = s.Major_ID
        INNER JOIN DEGREE d ON d.Degree_ID = m.Degree_ID
        INNER JOIN FACULTY f ON f.Faculty_ID = d.Faculty_ID
        INNER JOIN ACADEMIC_TERM t ON t.Term_ID = s.CurrentTerm_ID
        WHERE a.Account_ID = ?
        LIMIT 1
    ");
    $stmt->bind_param('s', $accountId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

function get_student_by_id(mysqli $conn, string $studentId): ?array
{
    $stmt = $conn->prepare("
        SELECT
            a.Account_ID,
            a.Email,
            a.PhoneNo,
            a.ProfilePicture,
            a.UserRole,
            s.Student_ID,
            s.Major_ID,
            s.CurrentTerm_ID,
            s.StudentName,
            s.MatricNumber,
            s.Nationality,
            s.Gender,
            m.MajorName,
            d.Degree_ID,
            d.DegreeName,
            d.StudyLevel,
            f.FacultyName,
            t.AcademicYear,
            t.Semester
        FROM STUDENT s
        INNER JOIN ACCOUNT a ON a.Account_ID = s.Account_ID
        INNER JOIN MAJOR m ON m.Major_ID = s.Major_ID
        INNER JOIN DEGREE d ON d.Degree_ID = m.Degree_ID
        INNER JOIN FACULTY f ON f.Faculty_ID = d.Faculty_ID
        INNER JOIN ACADEMIC_TERM t ON t.Term_ID = s.CurrentTerm_ID
        WHERE s.Student_ID = ?
        LIMIT 1
    ");
    $stmt->bind_param('s', $studentId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

function get_student_skills(mysqli $conn, string $studentId): array
{
    $stmt = $conn->prepare("
        SELECT sk.Skill_ID, sk.SkillName, sk.IsPrebuilt
        FROM STUDENT_SKILL ss
        INNER JOIN SKILL sk ON sk.Skill_ID = ss.Skill_ID
        WHERE ss.Student_ID = ?
        ORDER BY sk.SkillName ASC
    ");
    $stmt->bind_param('s', $studentId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/**
 * Returns only system-preset skills (IsPrebuilt = 1) so student-added custom skills remain private to their owners.
 */
function get_all_skills(mysqli $conn): array
{
    $stmt = $conn->prepare("SELECT Skill_ID, SkillName, IsPrebuilt FROM SKILL WHERE IsPrebuilt = 1 ORDER BY SkillName ASC");
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

function get_student_enrolled_occs(mysqli $conn, string $studentId, string $termId): array
{
    $stmt = $conn->prepare("
        SELECT
            o.Occ_ID,
            o.OccName,
            o.Venue,
            o.ScheduleDay,
            o.ScheduleTime,
            c.Course_ID,
            c.CourseCode,
            c.CourseName,
            c.CreditHours,
            tu.TutorName
        FROM ENROL e
        INNER JOIN OCC o ON o.Occ_ID = e.Occ_ID
        INNER JOIN COURSE c ON c.Course_ID = o.Course_ID
        LEFT JOIN TUTOR tu ON tu.Tutor_ID = o.Tutor_ID
        WHERE e.Student_ID = ?
          AND e.EnrolStatus = 'ACTIVE'
          AND o.Term_ID = ?
        ORDER BY c.CourseCode ASC, o.OccName ASC
    ");
    $stmt->bind_param('ss', $studentId, $termId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

function get_grouping_by_id(mysqli $conn, string $groupingId): ?array
{
    $stmt = $conn->prepare("
        SELECT
            gp.*,
            c.CourseCode,
            c.CourseName,
            tu.TutorName,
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
        LEFT JOIN TUTOR tu ON tu.Tutor_ID = gp.Tutor_ID
        INNER JOIN ACADEMIC_TERM t ON t.Term_ID = gp.Term_ID
        WHERE gp.Grouping_ID = ?
        LIMIT 1
    ");
    $stmt->bind_param('s', $groupingId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        return null;
    }

    $occStmt = $conn->prepare("SELECT Occ_ID FROM GROUPING_OCC WHERE Grouping_ID = ?");
    $occStmt->bind_param('s', $groupingId);
    $occStmt->execute();
    $row['GroupingOccIds'] = array_column($occStmt->get_result()->fetch_all(MYSQLI_ASSOC), 'Occ_ID');
    $occStmt->close();

    if ($row['GroupingType'] === 'EVENT') {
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

function is_student_eligible_for_event(array $grouping, array $student): bool
{
    if (($grouping['GroupingType'] ?? '') !== 'EVENT') {
        return false;
    }

    // Creator is always eligible for their own student-created event
    if (!empty($grouping['CreatedByStudent_ID']) && $grouping['CreatedByStudent_ID'] === ($student['Student_ID'] ?? '')) {
        return true;
    }

    if (!empty($grouping['Term_ID']) && ($student['CurrentTerm_ID'] ?? '') !== $grouping['Term_ID']) {
        return false;
    }

    $audType    = (string) ($grouping['TargetAudienceType'] ?? 'ALL');
    $targetLvl  = (string) ($grouping['TargetStudyLevel'] ?? '');
    $targetMaj  = array_column($grouping['TargetMajors'] ?? [], 'Major_ID');

    if ($audType === 'STUDY_LEVEL') {
        return $targetLvl === '' || ($student['StudyLevel'] ?? '') === $targetLvl;
    }
    if ($audType === 'MAJOR') {
        return count($targetMaj) === 0 || in_array($student['Major_ID'] ?? '', $targetMaj, true);
    }
    if ($audType === 'COMBINED') {
        $lvlOk = ($targetLvl === '' || ($student['StudyLevel'] ?? '') === $targetLvl);
        $majOk = (count($targetMaj) === 0 || in_array($student['Major_ID'] ?? '', $targetMaj, true));
        return $lvlOk && $majOk;
    }
    return true;
}

/**
 * Fetches all members of a team enriched with OCC (for COURSE groupings) & Student details.
 */
function get_team_members_enriched(mysqli $conn, string $teamId, array $grouping): array
{
    $isCourse = (($grouping['GroupingType'] ?? '') === 'COURSE');

    if ($isCourse) {
        $sql = "
            SELECT
                tm.TeamMember_ID,
                tm.Team_ID,
                tm.Grouping_ID,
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
                a.ProfilePicture,
                m.MajorName,
                MIN(o.Occ_ID) AS Occ_ID,
                GROUP_CONCAT(DISTINCT o.OccName ORDER BY o.OccName SEPARATOR ', ') AS OccName
            FROM TEAM_MEMBER tm
            INNER JOIN STUDENT s ON s.Student_ID = tm.Student_ID
            INNER JOIN ACCOUNT a ON a.Account_ID = s.Account_ID
            INNER JOIN MAJOR m ON m.Major_ID = s.Major_ID
            LEFT JOIN GROUPING_OCC go ON go.Grouping_ID = tm.Grouping_ID
            LEFT JOIN ENROL e ON e.Student_ID = s.Student_ID AND e.Occ_ID = go.Occ_ID AND e.EnrolStatus = 'ACTIVE'
            LEFT JOIN OCC o ON o.Occ_ID = e.Occ_ID
            WHERE tm.Team_ID = ?
            GROUP BY tm.TeamMember_ID, tm.Team_ID, tm.Grouping_ID, tm.Student_ID, tm.RoleName, tm.IsLeader,
                     tm.AssignedByLecturer, tm.JoinedAt, s.Account_ID, s.StudentName, s.MatricNumber,
                     s.Nationality, s.Gender, a.ProfilePicture, m.MajorName
            ORDER BY tm.IsLeader DESC, tm.JoinedAt ASC
        ";
    } else {
        $sql = "
            SELECT
                tm.TeamMember_ID,
                tm.Team_ID,
                tm.Grouping_ID,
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
                a.ProfilePicture,
                m.MajorName,
                NULL AS Occ_ID,
                m.MajorName AS OccName
            FROM TEAM_MEMBER tm
            INNER JOIN STUDENT s ON s.Student_ID = tm.Student_ID
            INNER JOIN ACCOUNT a ON a.Account_ID = s.Account_ID
            INNER JOIN MAJOR m ON m.Major_ID = s.Major_ID
            WHERE tm.Team_ID = ?
            ORDER BY tm.IsLeader DESC, tm.JoinedAt ASC
        ";
    }

    $stmt = $conn->prepare($sql);
    $stmt->bind_param('s', $teamId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/**
 * Returns the student's current team & member count in a grouping, or null if unassigned.
 */
function get_student_team_in_grouping(mysqli $conn, string $groupingId, string $studentId): ?array
{
    $stmt = $conn->prepare("
        SELECT
            t.Team_ID,
            t.Grouping_ID,
            t.TeamName,
            t.LeaderStudent_ID,
            t.TeamStatus,
            t.ChatPlatform,
            t.ChatLink,
            t.TeamNote,
            tm.IsLeader,
            tm.AssignedByLecturer,
            (SELECT COUNT(*) FROM TEAM_MEMBER tm2 WHERE tm2.Team_ID = t.Team_ID) AS MemberCount
        FROM TEAM_MEMBER tm
        INNER JOIN TEAM t ON t.Team_ID = tm.Team_ID
        WHERE tm.Grouping_ID = ? AND tm.Student_ID = ?
        LIMIT 1
    ");
    $stmt->bind_param('ss', $groupingId, $studentId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/**
 * Lookahead Condition Eligibility Helper (Section 7.A).
 * Single source of truth for Explore Board, Applying, Accepting Applications, and Sending/Accepting Invitations.
 *
 * @param array<string, mixed> $grouping
 * @param array<int, array<string, mixed>> $teamMembers
 * @param array<string, mixed> $applicant
 * @param array<int, string> $applicantOccIds
 * @param array<int, string> $groupingOccIds
 * @return array{eligible: bool, reasons: array<int, string>}
 */
function canStudentApply(
    array $grouping,
    array $teamMembers,
    array $applicant,
    array $applicantOccIds,
    array $groupingOccIds,
    int $applicantExistingTeamSize = 0
): array {
    $reasons = [];

    // 1. Lock & deadline check
    $lockStatus = compute_effective_lock_status($grouping);
    if ($lockStatus['isLocked']) {
        $reasons[] = $lockStatus['label'] === 'Locked (Deadline)'
            ? 'Deadline has passed'
            : 'Grouping is locked by lecturer';
    }

    // 2. Course OCC check / Event audience check
    if (($grouping['GroupingType'] ?? '') === 'COURSE') {
        $eligibleOccs = array_values(array_intersect($applicantOccIds, $groupingOccIds));
        if (count($eligibleOccs) === 0) {
            $occLabel = !empty($grouping['OccNames']) ? $grouping['OccNames'] : 'required OCC';
            $reasons[] = "{$occLabel} Only";
        } elseif (($grouping['OccRule'] ?? '') === 'SAME_OCC' && count($teamMembers) > 0) {
            $teamOccIds = [];
            $teamOccNames = [];
            foreach ($teamMembers as $tm) {
                if (!empty($tm['Occ_ID'])) {
                    $teamOccIds[] = (string) $tm['Occ_ID'];
                }
                if (!empty($tm['OccName'])) {
                    $teamOccNames[] = (string) $tm['OccName'];
                }
            }
            $teamOccIds = array_values(array_unique($teamOccIds));
            if (count($teamOccIds) > 0 && count(array_intersect($applicantOccIds, $teamOccIds)) === 0) {
                $occName = count($teamOccNames) > 0 ? $teamOccNames[0] : 'Same OCC';
                $reasons[] = "{$occName} Only";
            }
        }
    } else {
        if (!is_student_eligible_for_event($grouping, $applicant)) {
            $reasons[] = 'Not in target event audience';
        }
    }

    // 3. Existing membership checks
    $applicantId = (string) ($applicant['Student_ID'] ?? '');
    foreach ($teamMembers as $tm) {
        if (($tm['Student_ID'] ?? '') === $applicantId) {
            $reasons[] = 'Already a member of this team';
            break;
        }
    }
    if ($applicantExistingTeamSize >= 2) {
        $reasons[] = 'Already in a 2+ member team';
    }

    // 4. Simulate adding applicant
    $curCount = count($teamMembers);
    $newCount = $curCount + 1;
    $maxSize  = (int) ($grouping['MaxGroupSize'] ?? 1);

    if ($newCount > $maxSize) {
        $reasons[] = "Team is full ({$curCount}/{$maxSize})";
    }

    $curMale   = 0;
    $curFemale = 0;
    $curLocal  = 0;
    $curForeign = 0;
    $nats      = [];

    foreach ($teamMembers as $tm) {
        if (($tm['Gender'] ?? '') === 'Female') {
            $curFemale++;
        } else {
            $curMale++;
        }
        $nat = trim((string) ($tm['Nationality'] ?? ''));
        if ($nat !== '') {
            $nats[strtolower($nat)] = true;
        }
        if (strcasecmp($nat, 'Malaysian') === 0) {
            $curLocal++;
        } else {
            $curForeign++;
        }
    }

    $appIsFemale = (($applicant['Gender'] ?? '') === 'Female');
    $newMale     = $curMale + ($appIsFemale ? 0 : 1);
    $newFemale   = $curFemale + ($appIsFemale ? 1 : 0);

    $appNat     = trim((string) ($applicant['Nationality'] ?? ''));
    $appIsLocal = (strcasecmp($appNat, 'Malaysian') === 0);
    $newLocal   = $curLocal + ($appIsLocal ? 1 : 0);
    $newForeign = $curForeign + ($appIsLocal ? 0 : 1);
    if ($appNat !== '') {
        $nats[strtolower($appNat)] = true;
    }

    $genderRule = (string) ($grouping['GenderRule'] ?? 'NONE');
    $minMale    = $grouping['MinMale'] !== null ? (int) $grouping['MinMale'] : null;
    $maxMale    = $grouping['MaxMale'] !== null ? (int) $grouping['MaxMale'] : null;
    $minFemale  = $grouping['MinFemale'] !== null ? (int) $grouping['MinFemale'] : null;
    $maxFemale  = $grouping['MaxFemale'] !== null ? (int) $grouping['MaxFemale'] : null;

    if ($genderRule === 'SPECIFIC') {
        if ($maxMale !== null && $newMale > $maxMale) {
            $reasons[] = "Male quota full ({$curMale}/{$maxMale})";
        }
        if ($maxFemale !== null && $newFemale > $maxFemale) {
            $reasons[] = "Female quota full ({$curFemale}/{$maxFemale})";
        }
    }

    $natRule    = (string) ($grouping['NationalityRule'] ?? 'NONE');
    $maxLocal   = $grouping['MaxLocal'] !== null ? (int) $grouping['MaxLocal'] : null;
    $maxForeign = $grouping['MaxForeign'] !== null ? (int) $grouping['MaxForeign'] : null;

    if ($natRule === 'LIMITS') {
        if ($maxLocal !== null && $newLocal > $maxLocal) {
            $reasons[] = "Local quota full ({$curLocal}/{$maxLocal})";
        }
        if ($maxForeign !== null && $newForeign > $maxForeign) {
            $reasons[] = "Foreign quota full ({$curForeign}/{$maxForeign})";
        }
    }

    // Lookahead checks for remaining slots
    $remainingSlots = $maxSize - $newCount;
    if ($remainingSlots >= 0) {
        if ($genderRule === 'SPECIFIC') {
            $neededMale   = max(0, ($minMale ?? 0) - $newMale);
            $neededFemale = max(0, ($minFemale ?? 0) - $newFemale);
            if (($neededMale + $neededFemale) > $remainingSlots) {
                if ($neededMale > $remainingSlots && $neededFemale === 0) {
                    $reasons[] = 'Remaining slots reserved for Male members';
                } elseif ($neededFemale > $remainingSlots && $neededMale === 0) {
                    $reasons[] = 'Remaining slots reserved for Female members';
                } else {
                    $reasons[] = 'Remaining slots must be reserved to satisfy gender requirements';
                }
            }
        } elseif ($genderRule === 'MIXED') {
            if ($remainingSlots === 0 && ($newMale === 0 || $newFemale === 0)) {
                $needed = $newMale === 0 ? 'Male' : 'Female';
                $reasons[] = "Last slot reserved for a {$needed} member (Mixed Gender rule)";
            }
        }

        if ($natRule === 'MULTI_NATIONAL') {
            if ($remainingSlots === 0 && count($nats) < 2) {
                $reasons[] = 'Last slot reserved for a different nationality (Multi-National rule)';
            }
        }
    }

    $uniqueReasons = array_values(array_unique($reasons));
    return [
        'eligible' => count($uniqueReasons) === 0,
        'reasons'  => $uniqueReasons,
    ];
}

/**
 * Generates positive fulfillment badges when reviewing an incoming applicant.
 *
 * @return array<int, string>
 */
function get_applicant_fulfillment_badges(array $grouping, array $teamMembers, array $applicant): array
{
    $badges = [];
    $maleCount = 0;
    $femaleCount = 0;
    $nats = [];
    foreach ($teamMembers as $tm) {
        if (($tm['Gender'] ?? '') === 'Female') {
            $femaleCount++;
        } else {
            $maleCount++;
        }
        $nat = strtolower(trim((string) ($tm['Nationality'] ?? '')));
        if ($nat !== '') {
            $nats[$nat] = true;
        }
    }

    $appFemale = (($applicant['Gender'] ?? '') === 'Female');
    $appNat    = strtolower(trim((string) ($applicant['Nationality'] ?? '')));

    $genderRule = (string) ($grouping['GenderRule'] ?? 'NONE');
    if ($genderRule === 'MIXED') {
        if (($appFemale && $femaleCount === 0) || (!$appFemale && $maleCount === 0)) {
            $badges[] = '✓ Fulfills Mixed Gender';
        }
    } elseif ($genderRule === 'SPECIFIC') {
        $minM = $grouping['MinMale'] !== null ? (int) $grouping['MinMale'] : 0;
        $minF = $grouping['MinFemale'] !== null ? (int) $grouping['MinFemale'] : 0;
        if ($appFemale && $femaleCount < $minF) {
            $badges[] = '✓ Helps Female Quota';
        } elseif (!$appFemale && $maleCount < $minM) {
            $badges[] = '✓ Helps Male Quota';
        }
    }

    if (($grouping['NationalityRule'] ?? 'NONE') === 'MULTI_NATIONAL') {
        if ($appNat !== '' && count($nats) < 2 && !isset($nats[$appNat])) {
            $badges[] = '✓ Fulfills Multi-National';
        }
    }

    return $badges;
}

/**
 * Atomic transaction helper for accepting an Application OR accepting a Team Invitation (Section 7.B).
 *
 * @return array{success: bool, message: string}
 */
function accept_student_into_team(
    mysqli $conn,
    string $groupingId,
    string $targetTeamId,
    array $applicant,
    string $triggerType,
    string $triggerId,
    ?string $preferredRole = null
): array {
    $applicantId        = (string) $applicant['Student_ID'];
    $applicantAccountId = (string) $applicant['Account_ID'];
    $applicantName      = (string) $applicant['StudentName'];

    try {
        $conn->begin_transaction();

        $grouping = get_grouping_by_id($conn, $groupingId);
        if (!$grouping) {
            $conn->rollback();
            return ['success' => false, 'message' => 'Grouping not found.'];
        }

        $teamStmt = $conn->prepare("SELECT * FROM TEAM WHERE Team_ID = ? AND Grouping_ID = ? LIMIT 1 FOR UPDATE");
        $teamStmt->bind_param('ss', $targetTeamId, $groupingId);
        $teamStmt->execute();
        $targetTeam = $teamStmt->get_result()->fetch_assoc();
        $teamStmt->close();

        if (!$targetTeam) {
            $conn->rollback();
            return ['success' => false, 'message' => 'Target team no longer exists.'];
        }

        // Load current members + applicant's OCCs + applicant's existing team in this grouping
        $teamMembers = get_team_members_enriched($conn, $targetTeamId, $grouping);

        $occStmt = $conn->prepare("SELECT Occ_ID FROM ENROL WHERE Student_ID = ? AND EnrolStatus = 'ACTIVE'");
        $occStmt->bind_param('s', $applicantId);
        $occStmt->execute();
        $applicantOccIds = array_column($occStmt->get_result()->fetch_all(MYSQLI_ASSOC), 'Occ_ID');
        $occStmt->close();

        $existingTeam = get_student_team_in_grouping($conn, $groupingId, $applicantId);
        $existingSize = $existingTeam ? (int) $existingTeam['MemberCount'] : 0;

        $elig = canStudentApply(
            $grouping,
            $teamMembers,
            $applicant,
            $applicantOccIds,
            $grouping['GroupingOccIds'] ?? [],
            $existingSize
        );
        if (!$elig['eligible']) {
            $conn->rollback();
            return ['success' => false, 'message' => $elig['reasons'][0] ?? 'Conditions are no longer met.'];
        }

        // Verify trigger row is still PENDING
        if ($triggerType === 'APPLICATION') {
            $trigStmt = $conn->prepare("
                UPDATE APPLICATION
                SET ApplicationStatus = 'ACCEPTED', DecisionAt = NOW()
                WHERE Application_ID = ? AND Student_ID = ? AND Grouping_ID = ? AND ApplicationStatus = 'PENDING'
            ");
            $trigStmt->bind_param('sss', $triggerId, $applicantId, $groupingId);
        } else {
            $trigStmt = $conn->prepare("
                UPDATE TEAM_INVITATION
                SET InvitationStatus = 'ACCEPTED', RespondedAt = NOW()
                WHERE Invitation_ID = ? AND InvitedStudent_ID = ? AND Grouping_ID = ? AND Team_ID = ? AND InvitationStatus = 'PENDING'
            ");
            $trigStmt->bind_param('ssss', $triggerId, $applicantId, $groupingId, $targetTeamId);
        }
        $trigStmt->execute();
        $trigAffected = $trigStmt->affected_rows;
        $trigStmt->close();

        if ($trigAffected !== 1) {
            $conn->rollback();
            return ['success' => false, 'message' => 'This request is no longer pending.'];
        }

        // Handle Solo-Post Auto-Close if student currently has a 1-person solo team in this grouping
        if ($existingTeam && (int) $existingTeam['MemberCount'] === 1) {
            $soloTeamId = (string) $existingTeam['Team_ID'];

            // Find solo posts and their pending applicants before closing
            $soloPostsStmt = $conn->prepare("
                SELECT Post_ID, Title
                FROM RECRUITMENT_POST
                WHERE Team_ID = ? AND Grouping_ID = ? AND PostStatus IN ('OPEN', 'HIDDEN')
            ");
            $soloPostsStmt->bind_param('ss', $soloTeamId, $groupingId);
            $soloPostsStmt->execute();
            $soloPosts = $soloPostsStmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $soloPostsStmt->close();

            if (count($soloPosts) > 0) {
                $closeSoloPost = $conn->prepare("
                    UPDATE RECRUITMENT_POST
                    SET PostStatus = 'CLOSED', CloseReason = 'JOINED_ANOTHER_TEAM'
                    WHERE Post_ID = ?
                ");
                $findPendingApps = $conn->prepare("
                    SELECT a.Application_ID, s.Account_ID
                    FROM APPLICATION a
                    INNER JOIN STUDENT s ON s.Student_ID = a.Student_ID
                    WHERE a.Post_ID = ? AND a.ApplicationStatus = 'PENDING'
                ");
                $rejectPendingApps = $conn->prepare("
                    UPDATE APPLICATION
                    SET ApplicationStatus = 'REJECTED', DecisionAt = NOW()
                    WHERE Post_ID = ? AND ApplicationStatus = 'PENDING'
                ");

                foreach ($soloPosts as $sp) {
                    $spId = (string) $sp['Post_ID'];
                    $closeSoloPost->bind_param('s', $spId);
                    $closeSoloPost->execute();

                    $findPendingApps->bind_param('s', $spId);
                    $findPendingApps->execute();
                    $pendApps = $findPendingApps->get_result()->fetch_all(MYSQLI_ASSOC);

                    if (count($pendApps) > 0) {
                        $rejectPendingApps->bind_param('s', $spId);
                        $rejectPendingApps->execute();

                        notify_accounts(
                            $conn,
                            array_column($pendApps, 'Account_ID'),
                            'APPLICATION_REJECTED',
                            'Application Closed',
                            "The recruitment post \"{$sp['Title']}\" was closed because the owner joined another team.",
                            $groupingId,
                            null,
                            'student_applications.php'
                        );
                    }
                }

                $closeSoloPost->close();
                $findPendingApps->close();
                $rejectPendingApps->close();

                create_notification(
                    $conn,
                    $applicantAccountId,
                    'SOLO_POST_AUTO_CLOSED',
                    'Solo Recruitment Post Closed',
                    "Your solo post for \"{$grouping['Title']}\" was automatically closed because you joined team \"{$targetTeam['TeamName']}\".",
                    $groupingId,
                    $targetTeamId,
                    'student_applications.php'
                );
            }

            // Remove solo membership & delete empty solo team
            $delMem = $conn->prepare("DELETE FROM TEAM_MEMBER WHERE Team_ID = ? AND Student_ID = ?");
            $delMem->bind_param('ss', $soloTeamId, $applicantId);
            $delMem->execute();
            $delMem->close();

            $delTeam = $conn->prepare("DELETE FROM TEAM WHERE Team_ID = ?");
            $delTeam->bind_param('s', $soloTeamId);
            $delTeam->execute();
            $delTeam->close();
        }

        // Insert student into destination team
        $tmId = generate_uuid();
        $roleVal = ($preferredRole !== null && trim($preferredRole) !== '') ? trim($preferredRole) : null;
        $insMem = $conn->prepare("
            INSERT INTO TEAM_MEMBER (TeamMember_ID, Grouping_ID, Team_ID, Student_ID, RoleName, IsLeader, AssignedByLecturer)
            VALUES (?, ?, ?, ?, ?, 0, 0)
        ");
        $insMem->bind_param('sssss', $tmId, $groupingId, $targetTeamId, $applicantId, $roleVal);
        $insMem->execute();
        $insMem->close();

        // Auto-withdraw all OTHER pending applications by this student in the same grouping
        $wStmt = $conn->prepare("
            UPDATE APPLICATION
            SET ApplicationStatus = 'WITHDRAWN', DecisionAt = NOW()
            WHERE Grouping_ID = ? AND Student_ID = ? AND ApplicationStatus = 'PENDING'
        ");
        $wStmt->bind_param('ss', $groupingId, $applicantId);
        $wStmt->execute();
        $wStmt->close();

        // Auto-cancel all OTHER pending invitations for this student in the same grouping
        $cStmt = $conn->prepare("
            UPDATE TEAM_INVITATION
            SET InvitationStatus = 'CANCELLED', RespondedAt = NOW()
            WHERE Grouping_ID = ? AND InvitedStudent_ID = ? AND InvitationStatus = 'PENDING'
        ");
        $cStmt->bind_param('ss', $groupingId, $applicantId);
        $cStmt->execute();
        $cStmt->close();

        // Check if destination team is now FULL
        $newCount = count($teamMembers) + 1;
        if ($newCount >= (int) $grouping['MaxGroupSize']) {
            $updTeam = $conn->prepare("UPDATE TEAM SET TeamStatus = 'FULL' WHERE Team_ID = ?");
            $updTeam->bind_param('s', $targetTeamId);
            $updTeam->execute();
            $updTeam->close();

            $updPost = $conn->prepare("
                UPDATE RECRUITMENT_POST
                SET PostStatus = 'FULL', CloseReason = 'TEAM_FULL'
                WHERE Team_ID = ? AND PostStatus = 'OPEN'
            ");
            $updPost->bind_param('s', $targetTeamId);
            $updPost->execute();
            $updPost->close();
        }

        // Notifications
        $existingAccIds = array_column($teamMembers, 'Account_ID');
        if ($triggerType === 'APPLICATION') {
            create_notification(
                $conn,
                $applicantAccountId,
                'APPLICATION_ACCEPTED',
                "Accepted into Team \"{$targetTeam['TeamName']}\"",
                "Congratulations! Your application to join \"{$targetTeam['TeamName']}\" for \"{$grouping['Title']}\" was accepted.",
                $groupingId,
                $targetTeamId,
                'student_teams.php'
            );
        } else {
            // Find leader's Account_ID for TEAM_INVITATION_ACCEPTED
            $leaderAccId = null;
            foreach ($teamMembers as $tm) {
                if ((int) $tm['IsLeader'] === 1 || $tm['Student_ID'] === $targetTeam['LeaderStudent_ID']) {
                    $leaderAccId = (string) $tm['Account_ID'];
                    break;
                }
            }
            if ($leaderAccId !== null) {
                create_notification(
                    $conn,
                    $leaderAccId,
                    'TEAM_INVITATION_ACCEPTED',
                    "{$applicantName} Accepted Your Invitation",
                    "{$applicantName} accepted the invitation and joined team \"{$targetTeam['TeamName']}\" for \"{$grouping['Title']}\".",
                    $groupingId,
                    $targetTeamId,
                    'student_teams.php'
                );
            }
        }

        // Notify existing team members (skip leader on invitation accept if already notified? Actually prompt says: notify Team Leader TEAM_INVITATION_ACCEPTED + all existing team members TEAM_MEMBER_ADDED)
        notify_accounts(
            $conn,
            $existingAccIds,
            'TEAM_MEMBER_ADDED',
            "New Member Joined \"{$targetTeam['TeamName']}\"",
            "{$applicantName} ({$applicant['MatricNumber']}) has joined your team \"{$targetTeam['TeamName']}\" for \"{$grouping['Title']}\".",
            $groupingId,
            $targetTeamId,
            'student_teams.php'
        );

        $conn->commit();

        return [
            'success' => true,
            'message' => "{$applicantName} has joined team \"{$targetTeam['TeamName']}\".",
        ];
    } catch (Throwable $e) {
        $conn->rollback();
        return ['success' => false, 'message' => 'Database error while completing team join.'];
    }
}

/**
 * Fetches all active groupings relevant to the student in the given active term.
 * Returns ['course' => [...], 'event' => [...]]
 */
function get_student_active_groupings(mysqli $conn, array $student, string $termId): array
{
    $studentId = (string) $student['Student_ID'];

    // Course groupings matching active ENROL OCCs
    $cStmt = $conn->prepare("
        SELECT DISTINCT
            gp.*,
            c.CourseCode,
            c.CourseName,
            tu.TutorName,
            (
                SELECT GROUP_CONCAT(o2.OccName ORDER BY o2.OccName SEPARATOR ', ')
                FROM GROUPING_OCC go2
                INNER JOIN OCC o2 ON o2.Occ_ID = go2.Occ_ID
                WHERE go2.Grouping_ID = gp.Grouping_ID
            ) AS OccNames
        FROM GROUPING_PROJECT gp
        INNER JOIN GROUPING_OCC go ON go.Grouping_ID = gp.Grouping_ID
        INNER JOIN ENROL e ON e.Occ_ID = go.Occ_ID AND e.Student_ID = ? AND e.EnrolStatus = 'ACTIVE'
        INNER JOIN COURSE c ON c.Course_ID = gp.Course_ID
        LEFT JOIN TUTOR tu ON tu.Tutor_ID = gp.Tutor_ID
        WHERE gp.Term_ID = ? AND gp.GroupingType = 'COURSE'
        ORDER BY c.CourseCode ASC, OccNames ASC, gp.Deadline ASC
    ");
    $cStmt->bind_param('ss', $studentId, $termId);
    $cStmt->execute();
    $courseRows = $cStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $cStmt->close();

    // Event groupings in active term
    $eStmt = $conn->prepare("
        SELECT gp.*, NULL AS CourseCode, NULL AS CourseName, tu.TutorName, NULL AS OccNames
        FROM GROUPING_PROJECT gp
        LEFT JOIN TUTOR tu ON tu.Tutor_ID = gp.Tutor_ID
        WHERE gp.Term_ID = ? AND gp.GroupingType = 'EVENT'
        ORDER BY gp.CreatedAt DESC
    ");
    $eStmt->bind_param('s', $termId);
    $eStmt->execute();
    $allEventRows = $eStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $eStmt->close();

    $eventRows = [];
    foreach ($allEventRows as $ev) {
        $mStmt = $conn->prepare("
            SELECT m.Major_ID, m.MajorName
            FROM GROUPING_TARGET_MAJOR gtm
            INNER JOIN MAJOR m ON m.Major_ID = gtm.Major_ID
            WHERE gtm.Grouping_ID = ?
            ORDER BY m.MajorName ASC
        ");
        $mStmt->bind_param('s', $ev['Grouping_ID']);
        $mStmt->execute();
        $ev['TargetMajors'] = $mStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $mStmt->close();

        if (is_student_eligible_for_event($ev, $student)) {
            $eventRows[] = $ev;
        }
    }

    $enrich = function (array &$rows) use ($conn, $studentId): void {
        foreach ($rows as &$gp) {
            if (!isset($gp['TargetMajors'])) {
                $gp['TargetMajors'] = [];
            }
            $gid = (string) $gp['Grouping_ID'];
            $gp['LockStatus'] = compute_effective_lock_status($gp);
            $gp['RuleBadges'] = get_grouping_rule_badges($gp);
            $myTeam           = get_student_team_in_grouping($conn, $gid, $studentId);
            if ($myTeam) {
                $members = get_team_members_enriched($conn, (string) $myTeam['Team_ID'], $gp);
                $myTeam['Members']    = $members;
                $myTeam['Evaluation'] = evaluate_team_conditions($gp, $members);
            }
            $gp['MyTeam'] = $myTeam;
        }
        unset($gp);
    };

    $enrich($courseRows);
    $enrich($eventRows);

    return [
        'course' => $courseRows,
        'event'  => $eventRows,
    ];
}

/**
 * Formats a concise countdown string for an optional deadline datetime.
 */
function format_deadline_countdown(?string $deadline): array
{
    if (empty($deadline)) {
        return ['label' => 'No deadline', 'isSoon' => false, 'isPast' => false];
    }
    $ts   = strtotime($deadline);
    $diff = $ts - time();
    if ($diff <= 0) {
        return ['label' => 'Deadline passed', 'isSoon' => false, 'isPast' => true];
    }
    $hours = (int) floor($diff / 3600);
    $days  = (int) floor($hours / 24);
    if ($hours < 24) {
        $label = $hours <= 1 ? 'Due in < 1 hour' : "Due in {$hours}h";
        return ['label' => $label, 'isSoon' => true, 'isPast' => false];
    }
    $remHours = $hours % 24;
    return [
        'label'  => "Due in {$days}d {$remHours}h",
        'isSoon' => ($hours < 48),
        'isPast' => false,
    ];
}

/**
 * Determines whether the student can currently create a new recruitment post,
 * and returns a clear user-facing title/message explaining why if not.
 *
 * @param array<string, mixed>      $student
 * @param array<string, mixed>|null $activeTerm
 * @param array<int, array<string, mixed>>|null $precomputedAllGroupings
 * @return array{
 *   can_create: bool,
 *   reason: string,
 *   title: string,
 *   message: string,
 *   show_team_links: bool
 * }
 */
function get_student_create_post_status(
    mysqli $conn,
    array $student,
    ?array $activeTerm,
    ?array $precomputedAllGroupings = null
): array {
    if (!$activeTerm || empty($activeTerm['Term_ID'])) {
        return [
            'can_create'      => false,
            'reason'          => 'no_term',
            'title'           => 'No Active Academic Term',
            'message'         => 'There is currently no active academic term. Recruitment posts can only be created during a live semester.',
            'show_team_links' => false,
        ];
    }

    $termId    = (string) $activeTerm['Term_ID'];
    $studentId = (string) ($student['Student_ID'] ?? '');

    if ($precomputedAllGroupings === null) {
        $groupingsData           = get_student_active_groupings($conn, $student, $termId);
        $precomputedAllGroupings = array_merge($groupingsData['course'], $groupingsData['event']);
    }

    $unassignedUnlocked = 0;
    $lockedUnassigned   = 0;
    $teamCount          = 0;

    foreach ($precomputedAllGroupings as $gp) {
        if (!empty($gp['MyTeam'])) {
            $teamCount++;
        } elseif (empty($gp['LockStatus']['isLocked'])) {
            $unassignedUnlocked++;
        } else {
            $lockedUnassigned++;
        }
    }

    if ($unassignedUnlocked > 0) {
        return [
            'can_create'      => true,
            'reason'          => 'eligible',
            'title'           => 'Ready to Create Post',
            'message'         => '',
            'show_team_links' => false,
        ];
    }

    if (count($precomputedAllGroupings) === 0) {
        $enStmt = $conn->prepare("
            SELECT COUNT(*) AS cnt
            FROM ENROL e
            INNER JOIN OCC o ON o.Occ_ID = e.Occ_ID
            WHERE e.Student_ID = ? AND o.Term_ID = ? AND e.EnrolStatus = 'ACTIVE'
        ");
        $enStmt->bind_param('ss', $studentId, $termId);
        $enStmt->execute();
        $enrolCount = (int) ($enStmt->get_result()->fetch_assoc()['cnt'] ?? 0);
        $enStmt->close();

        if ($enrolCount === 0) {
            return [
                'can_create'      => false,
                'reason'          => 'not_enrolled',
                'title'           => 'No Enrolled Courses or Groupings',
                'message'         => 'You are not currently enrolled in any courses for this semester, and no targeted event groupings are open to you yet. Once an administrator enrolls you in your courses and your lecturer sets up a project grouping, you can create a recruitment post.',
                'show_team_links' => false,
            ];
        }

        return [
            'can_create'      => false,
            'reason'          => 'no_groupings',
            'title'           => 'No Project Groupings Available Yet',
            'message'         => "You are enrolled in {$enrolCount} course(s), but your lecturers have not created any group project formations yet (and no targeted event groupings match your profile).",
            'show_team_links' => false,
        ];
    }

    if ($teamCount > 0 && $lockedUnassigned === 0) {
        return [
            'can_create'      => false,
            'reason'          => 'all_assigned',
            'title'           => 'Already Assigned to All Groupings',
            'message'         => 'You have already created a recruitment post or joined a team in all of your active groupings. Each student can only belong to one team per grouping. You can manage, close, or repost an existing post from My Posts & Applications.',
            'show_team_links' => true,
        ];
    }

    if ($teamCount > 0 && $lockedUnassigned > 0) {
        return [
            'can_create'      => false,
            'reason'          => 'assigned_and_locked',
            'title'           => 'No Open Groupings Remaining',
            'message'         => "You are already in a team for {$teamCount} grouping(s), and any remaining grouping(s) are currently locked (by the lecturer or past deadline).",
            'show_team_links' => true,
        ];
    }

    return [
        'can_create'      => false,
        'reason'          => 'all_locked',
        'title'           => 'All Available Groupings Are Locked',
        'message'         => 'All project groupings assigned to you are currently locked (either locked by the lecturer or past their team formation deadline), so new recruitment posts cannot be created.',
        'show_team_links' => false,
    ];
}
