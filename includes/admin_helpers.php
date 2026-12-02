<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

/**
 * Shared Admin Portal helpers: profile lookup, academic terms, and Working Term resolution.
 */

function get_admin_profile(mysqli $conn, string $accountId): ?array
{
    $stmt = $conn->prepare("
        SELECT
            a.Account_ID,
            a.Email,
            a.PhoneNo,
            a.ProfilePicture,
            a.UserRole,
            a.AccountStatus,
            a.MustChangePassword,
            ad.Admin_ID,
            ad.StaffNumber,
            ad.AdminName,
            ad.Department
        FROM ACCOUNT a
        INNER JOIN ADMIN ad ON ad.Account_ID = a.Account_ID
        WHERE a.Account_ID = ?
        LIMIT 1
    ");
    $stmt->bind_param('s', $accountId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

function get_all_academic_terms(mysqli $conn): array
{
    $stmt = $conn->prepare("
        SELECT Term_ID, AcademicYear, Semester, IsCurrent
        FROM ACADEMIC_TERM
        ORDER BY AcademicYear DESC, FIELD(Semester, 'Semester 1', 'Semester 2', 'Special Semester') ASC
    ");
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

function get_admin_working_term(mysqli $conn): ?array
{
    $terms = get_all_academic_terms($conn);
    if (count($terms) === 0) {
        return null;
    }

    $sessionTermId = (string) ($_SESSION['admin_working_term_id'] ?? '');
    if ($sessionTermId !== '') {
        foreach ($terms as $t) {
            if ($t['Term_ID'] === $sessionTermId) {
                return $t;
            }
        }
    }

    foreach ($terms as $t) {
        if ((int) $t['IsCurrent'] === 1) {
            $_SESSION['admin_working_term_id'] = $t['Term_ID'];
            return $t;
        }
    }

    $_SESSION['admin_working_term_id'] = $terms[0]['Term_ID'];
    return $terms[0];
}
