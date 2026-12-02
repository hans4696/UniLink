<?php
declare(strict_types=1);

/**
 * Shared database query helpers for UniLink accounts, profiles, and skills.
 */

/**
 * Fetches full pre-inserted registration details for a Student or Lecturer account.
 */
function get_registration_profile(mysqli $conn, string $accountId): ?array
{
    $sql = "
        SELECT
            a.Account_ID,
            a.Email,
            a.UserRole,
            a.IsRegistered,
            s.Student_ID,
            s.StudentName,
            s.MatricNumber,
            s.Nationality,
            m.MajorName,
            d.DegreeName,
            d.StudyLevel,
            sf.FacultyName AS StudentFacultyName,
            st.AcademicYear AS StudentAcademicYear,
            st.Semester AS StudentSemester,
            t.Tutor_ID,
            t.TutorName,
            t.StaffNumber,
            t.OfficeLocation,
            tf.FacultyName AS TutorFacultyName
        FROM ACCOUNT a
        LEFT JOIN STUDENT s ON s.Account_ID = a.Account_ID
        LEFT JOIN MAJOR m ON m.Major_ID = s.Major_ID
        LEFT JOIN DEGREE d ON d.Degree_ID = m.Degree_ID
        LEFT JOIN FACULTY sf ON sf.Faculty_ID = d.Faculty_ID
        LEFT JOIN ACADEMIC_TERM st ON st.Term_ID = s.CurrentTerm_ID
        LEFT JOIN TUTOR t ON t.Account_ID = a.Account_ID
        LEFT JOIN FACULTY tf ON tf.Faculty_ID = t.Faculty_ID
        WHERE a.Account_ID = ?
        LIMIT 1
    ";

    $stmt = $conn->prepare($sql);
    $stmt->bind_param('s', $accountId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        return null;
    }

    // Resolve current academic term (for lecturers, fall back to the active ACADEMIC_TERM row)
    $termLabel = '';
    if (!empty($row['StudentAcademicYear']) && !empty($row['StudentSemester'])) {
        $termLabel = $row['StudentAcademicYear'] . ' — ' . $row['StudentSemester'];
    } else {
        $termStmt = $conn->prepare(
            "SELECT AcademicYear, Semester FROM ACADEMIC_TERM WHERE IsCurrent = 1 LIMIT 1"
        );
        $termStmt->execute();
        $termRow = $termStmt->get_result()->fetch_assoc();
        $termStmt->close();
        if ($termRow) {
            $termLabel = $termRow['AcademicYear'] . ' — ' . $termRow['Semester'];
        }
    }

    $isStudent = ($row['UserRole'] === 'STUDENT');
    $fullName  = $isStudent ? ($row['StudentName'] ?? '') : ($row['TutorName'] ?? '');

    return [
        'Account_ID'   => $row['Account_ID'],
        'Email'        => $row['Email'],
        'UserRole'     => $row['UserRole'],
        'RoleLabel'    => $isStudent ? 'Student' : ($row['UserRole'] === 'LECTURER' ? 'Lecturer' : 'Admin'),
        'FullName'     => $fullName,
        'Student_ID'   => $row['Student_ID'] ?? null,
        'Tutor_ID'     => $row['Tutor_ID'] ?? null,
        'IdLabel'      => $isStudent ? 'Matric Number' : 'Staff Number',
        'IdNumber'     => $isStudent ? ($row['MatricNumber'] ?? '-') : ($row['StaffNumber'] ?? '-'),
        'StudyLevel'   => $isStudent ? ($row['StudyLevel'] ?? '-') : null,
        'ProgramLabel' => $isStudent ? 'Program' : 'Faculty',
        'ProgramValue' => $isStudent
            ? trim(($row['DegreeName'] ?? '') . (!empty($row['MajorName']) ? ' — ' . $row['MajorName'] : ''))
            : ($row['TutorFacultyName'] ?? '-'),
        'AcademicTerm' => $termLabel !== '' ? $termLabel : '-',
    ];
}

/**
 * Fetches all pre-built skills ordered alphabetically.
 *
 * @return array<int, array{Skill_ID: string, SkillName: string}>
 */
function get_prebuilt_skills(mysqli $conn): array
{
    $stmt = $conn->prepare("SELECT Skill_ID, SkillName FROM SKILL WHERE IsPrebuilt = 1 ORDER BY SkillName ASC");
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}
