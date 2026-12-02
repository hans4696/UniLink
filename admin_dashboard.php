<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/includes/lecturer_helpers.php';
require_once __DIR__ . '/includes/admin_helpers.php';
require_once __DIR__ . '/includes/admin_layout.php';

$user        = require_admin();
$conn        = get_db();
$admin       = get_admin_profile($conn, (string) $user['Account_ID']);
$allTerms    = get_all_academic_terms($conn);
$workingTerm = get_admin_working_term($conn);
$liveTerm    = get_active_term($conn);
$termId      = $workingTerm ? (string) $workingTerm['Term_ID'] : '';

// KPI 2: Students stats
$stuStats = $conn->query("
    SELECT
        COUNT(*) AS total_students,
        SUM(CASE WHEN AccountStatus = 'ACTIVE' THEN 1 ELSE 0 END) AS active_students,
        SUM(CASE WHEN IsRegistered = 1 THEN 1 ELSE 0 END) AS registered_students
    FROM ACCOUNT
    WHERE UserRole = 'STUDENT'
")->fetch_assoc();

// KPI 3: Lecturers stats + unassigned OCCs in Working Term
$lecStats = $conn->query("
    SELECT
        COUNT(*) AS total_lecturers,
        SUM(CASE WHEN AccountStatus = 'ACTIVE' THEN 1 ELSE 0 END) AS active_lecturers
    FROM ACCOUNT
    WHERE UserRole = 'LECTURER'
")->fetch_assoc();

$unassignedOccCount = 0;
$offeredCourses     = [];
$totalOccsInTerm    = 0;

if ($termId !== '') {
    $uStmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM OCC WHERE Term_ID = ? AND Tutor_ID IS NULL");
    $uStmt->bind_param('s', $termId);
    $uStmt->execute();
    $unassignedOccCount = (int) ($uStmt->get_result()->fetch_assoc()['cnt'] ?? 0);
    $uStmt->close();

    $oStmt = $conn->prepare("
        SELECT
            c.Course_ID,
            c.CourseCode,
            c.CourseName,
            COUNT(o.Occ_ID) AS OccCount,
            COALESCE(SUM(o.MaxStudents), 0) AS TotalCapacity,
            SUM(CASE WHEN o.Tutor_ID IS NULL THEN 1 ELSE 0 END) AS UnassignedLecturers,
            (
                SELECT COUNT(*)
                FROM ENROL e
                INNER JOIN OCC o2 ON o2.Occ_ID = e.Occ_ID
                WHERE o2.Course_ID = c.Course_ID AND o2.Term_ID = ? AND e.EnrolStatus = 'ACTIVE'
            ) AS EnrolledCount
        FROM COURSE_OFFERING co
        INNER JOIN COURSE c ON c.Course_ID = co.Course_ID
        LEFT JOIN OCC o ON o.Course_ID = co.Course_ID AND o.Term_ID = co.Term_ID
        WHERE co.Term_ID = ? AND co.IsActive = 1
        GROUP BY c.Course_ID, c.CourseCode, c.CourseName
        ORDER BY c.CourseCode ASC
    ");
    $oStmt->bind_param('ss', $termId, $termId);
    $oStmt->execute();
    $offeredCourses = $oStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $oStmt->close();

    foreach ($offeredCourses as $oc) {
        $totalOccsInTerm += (int) $oc['OccCount'];
    }
}

$isDraftView = ($workingTerm && $liveTerm && $workingTerm['Term_ID'] !== $liveTerm['Term_ID']);

render_admin_header([
    'title'       => 'Admin Dashboard',
    'activeNav'   => 'dashboard',
    'admin'       => $admin,
    'workingTerm' => $workingTerm,
    'allTerms'    => $allTerms,
]);
?>

<div class="page-header">
  <div>
    <h1 class="page-title">Admin Dashboard</h1>
    <p class="page-subtitle">
      Managing Working Term: <strong><?= $workingTerm ? e($workingTerm['AcademicYear'] . ' · ' . $workingTerm['Semester']) : 'None' ?></strong>
      <?php if ($isDraftView): ?>
        <span class="badge badge--blue" style="margin-left:6px;">Pre-preparing Draft Term</span>
      <?php endif; ?>
    </p>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap;">
    <a href="admin_offerings.php" class="btn btn--secondary">+ Offer Course</a>
    <a href="admin_enrollments.php" class="btn btn--primary">+ Bulk Enroll Students</a>
  </div>
</div>

<!-- Zone 1: 4 KPI Summary Cards -->
<section class="kpi-grid" aria-label="Admin summary KPIs">
  <div class="kpi-card">
    <div class="kpi-label">Current Live Term</div>
    <div class="kpi-value" style="font-size:20px;">
      <?= $liveTerm ? e($liveTerm['AcademicYear'] . ' · ' . $liveTerm['Semester']) : 'Not Set' ?>
    </div>
    <div class="kpi-meta">
      <?= $isDraftView ? 'Working view is on a Draft term' : 'All students &amp; lecturers see this term' ?>
    </div>
  </div>

  <div class="kpi-card">
    <div class="kpi-label">Total Students</div>
    <div class="kpi-value"><?= (int) ($stuStats['active_students'] ?? 0) ?></div>
    <div class="kpi-meta">
      <?= (int) ($stuStats['registered_students'] ?? 0) ?> registered · <?= (int) ($stuStats['total_students'] ?? 0) ?> total
    </div>
  </div>

  <div class="kpi-card">
    <div class="kpi-label">Total Lecturers</div>
    <div class="kpi-value <?= $unassignedOccCount > 0 ? 'kpi-value--amber' : '' ?>"><?= (int) ($lecStats['active_lecturers'] ?? 0) ?></div>
    <div class="kpi-meta">
      <?php if ($unassignedOccCount > 0): ?>
        <span style="color:#B45309;font-weight:600;"><?= $unassignedOccCount ?> OCC(s) need lecturer assignment</span>
      <?php else: ?>
        All OCCs assigned in Working Term
      <?php endif; ?>
    </div>
  </div>

  <div class="kpi-card">
    <div class="kpi-label">Courses &amp; OCCs Offered</div>
    <div class="kpi-value"><?= count($offeredCourses) ?> <span style="font-size:15px;font-weight:500;color:var(--text-secondary);">· <?= $totalOccsInTerm ?> OCCs</span></div>
    <div class="kpi-meta">In selected Working Term</div>
  </div>
</section>

<!-- Main Section: OCC Enrollment Capacity Progress Bars + Quick Action Shortcuts -->
<section class="dash-grid">
  <div class="card">
    <div class="card-header">
      <div>
        <h2 class="card-title">OCC Enrollment Capacity</h2>
        <p class="card-subtitle">Course offerings in <?= $workingTerm ? e($workingTerm['AcademicYear'] . ' · ' . $workingTerm['Semester']) : 'Working Term' ?></p>
      </div>
      <a href="admin_offerings.php" class="btn btn--ghost">Manage Offerings &rarr;</a>
    </div>

    <?php if (count($offeredCourses) === 0): ?>
      <div class="empty-state">
        No courses offered in this Working Term yet.
        <div style="margin-top:10px;">
          <a href="admin_offerings.php" class="btn btn--primary btn--sm">+ Offer Course &amp; Generate OCCs</a>
        </div>
      </div>
    <?php else: ?>
      <div class="progress-list">
        <?php foreach ($offeredCourses as $oc): ?>
          <?php
            $cap      = max(1, (int) $oc['TotalCapacity']);
            $enrolled = (int) $oc['EnrolledCount'];
            $pct      = (int) min(100, round(($enrolled / $cap) * 100));
            $unass    = (int) $oc['UnassignedLecturers'];
            $fillCls  = $pct >= 95 ? 'progress-fill--amber' : ($enrolled > 0 ? 'progress-fill--green' : '');
          ?>
          <div class="progress-item">
            <div class="progress-top">
              <div>
                <span class="progress-title"><?= e($oc['CourseCode'] . ' — ' . $oc['CourseName']) ?></span>
                <div style="font-size:12px;color:var(--text-secondary);margin-top:2px;">
                  <?= (int) $oc['OccCount'] ?> OCC(s)
                  <?php if ($unass > 0): ?>
                    · <span class="badge badge--amber"><?= $unass ?> unassigned lecturer</span>
                  <?php endif; ?>
                </div>
              </div>

              <div class="table-actions">
                <a href="admin_offerings.php#course-<?= e($oc['Course_ID']) ?>" class="btn btn--secondary btn--sm">Manage OCCs</a>
                <a href="admin_enrollments.php?course_id=<?= e($oc['Course_ID']) ?>" class="btn btn--primary btn--sm">Enroll Students</a>
              </div>
            </div>

            <div class="progress-track">
              <div class="progress-fill <?= $fillCls ?>" style="width:<?= $pct ?>%;"></div>
            </div>
            <div class="progress-meta">
              <span><?= $enrolled ?> / <?= (int) $oc['TotalCapacity'] ?> Enrolled</span>
              <span><?= $pct ?>% Capacity</span>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>

  <div class="card">
    <div class="card-header">
      <div>
        <h2 class="card-title">Quick Action Shortcuts</h2>
        <p class="card-subtitle">Common semester setup tasks</p>
      </div>
    </div>

    <div style="display:flex;flex-direction:column;gap:10px;">
      <a href="admin_terms.php" class="menu-link" style="border:1px solid var(--border);border-radius:10px;justify-content:space-between;">
        <span>Switch Live Term</span>
        <span style="color:var(--text-muted);">&rarr;</span>
      </a>
      <a href="admin_terms.php#clone-wizard" class="menu-link" style="border:1px solid var(--border);border-radius:10px;justify-content:space-between;">
        <span>Clone Previous Term</span>
        <span style="color:var(--text-muted);">&rarr;</span>
      </a>
      <a href="admin_enrollments.php" class="menu-link" style="border:1px solid var(--border);border-radius:10px;justify-content:space-between;">
        <span>Bulk Enroll Students</span>
        <span style="color:var(--text-muted);">&rarr;</span>
      </a>
      <a href="admin_users.php" class="menu-link" style="border:1px solid var(--border);border-radius:10px;justify-content:space-between;">
        <span>Add New User / Admin</span>
        <span style="color:var(--text-muted);">&rarr;</span>
      </a>
    </div>
  </div>
</section>

<?php render_admin_footer();
