<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/student_helpers.php';

$user       = require_student_api();
$conn       = get_db();
$activeTerm = get_active_term($conn);

if (!$activeTerm) {
    json_response(['success' => true, 'students' => []]);
}

$q       = trim((string) ($_GET['q'] ?? ''));
$occId   = trim((string) ($_GET['occ_id'] ?? ''));
$skillId = trim((string) ($_GET['skill_id'] ?? ''));
$limit   = min(40, max(1, (int) ($_GET['limit'] ?? 24)));
$termId  = (string) $activeTerm['Term_ID'];

$where  = ["s.CurrentTerm_ID = ?", "a.IsRegistered = 1"];
$types  = 's';
$params = [$termId];

if ($q !== '') {
    $like     = '%' . $q . '%';
    $where[]  = "(s.StudentName LIKE ? OR s.MatricNumber LIKE ?)";
    $types   .= 'ss';
    $params[] = $like;
    $params[] = $like;
}

if ($occId !== '') {
    $where[]  = "EXISTS (SELECT 1 FROM ENROL e WHERE e.Student_ID = s.Student_ID AND e.Occ_ID = ? AND e.EnrolStatus = 'ACTIVE')";
    $types   .= 's';
    $params[] = $occId;
}

if ($skillId !== '') {
    $where[]  = "EXISTS (SELECT 1 FROM STUDENT_SKILL ss WHERE ss.Student_ID = s.Student_ID AND ss.Skill_ID = ?)";
    $types   .= 's';
    $params[] = $skillId;
}

$sql = "
    SELECT
        s.Student_ID,
        s.StudentName,
        s.MatricNumber,
        s.Gender,
        s.Nationality,
        a.ProfilePicture,
        m.MajorName,
        d.StudyLevel
    FROM STUDENT s
    INNER JOIN ACCOUNT a ON a.Account_ID = s.Account_ID
    INNER JOIN MAJOR m ON m.Major_ID = s.Major_ID
    INNER JOIN DEGREE d ON d.Degree_ID = m.Degree_ID
    WHERE " . implode(' AND ', $where) . "
    ORDER BY s.StudentName ASC
    LIMIT ?
";
$types   .= 'i';
$params[] = $limit;

try {
    $stmt = $conn->prepare($sql);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    foreach ($rows as &$r) {
        $r['Initials'] = get_user_initials((string) $r['StudentName']);
        $r['Skills']   = array_column(get_student_skills($conn, (string) $r['Student_ID']), 'SkillName');
    }
    unset($r);

    json_response(['success' => true, 'students' => $rows]);
} catch (Throwable $e) {
    json_response(['success' => false, 'message' => 'Failed to search students.'], 500);
}
