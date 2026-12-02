<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/includes/lecturer_helpers.php';
require_once __DIR__ . '/includes/lecturer_layout.php';

$user       = require_lecturer();
$conn       = get_db();
$tutorId    = (string) $user['Tutor_ID'];
$lecturer   = get_lecturer_profile($conn, (string) $user['Account_ID']);
$activeTerm = get_active_term($conn);

process_expired_deadlines($conn);

$courses = $activeTerm ? get_lecturer_courses_and_occs($conn, $tutorId, (string) $activeTerm['Term_ID']) : [];
$allMajors = [];

$unreadStmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM NOTIFICATION WHERE Account_ID = ? AND IsRead = 0");
$unreadStmt->bind_param('s', $user['Account_ID']);
$unreadStmt->execute();
$unreadCount = (int) ($unreadStmt->get_result()->fetch_assoc()['cnt'] ?? 0);
$unreadStmt->close();

$selectedCourseId = trim((string) ($_GET['course_id'] ?? ($courses[0]['Course_ID'] ?? '')));
$selectedCourse   = null;
foreach ($courses as $c) {
    if ($c['Course_ID'] === $selectedCourseId) {
        $selectedCourse = $c;
        break;
    }
}
if (!$selectedCourse && count($courses) > 0) {
    $selectedCourse   = $courses[0];
    $selectedCourseId = $selectedCourse['Course_ID'];
}

// Fetch course groupings for selected course
$courseGroupings = [];
if ($activeTerm && $selectedCourse) {
    $gpStmt = $conn->prepare("
        SELECT
            gp.*,
            c.CourseCode,
            c.CourseName,
            (
                SELECT GROUP_CONCAT(o.OccName ORDER BY o.OccName SEPARATOR ', ')
                FROM GROUPING_OCC go
                INNER JOIN OCC o ON o.Occ_ID = go.Occ_ID
                WHERE go.Grouping_ID = gp.Grouping_ID
            ) AS OccNames
        FROM GROUPING_PROJECT gp
        INNER JOIN COURSE c ON c.Course_ID = gp.Course_ID
        WHERE gp.Tutor_ID = ?
          AND gp.Term_ID = ?
          AND gp.GroupingType = 'COURSE'
          AND gp.Course_ID = ?
        ORDER BY OccNames ASC, gp.CreatedAt DESC
    ");
    $gpStmt->bind_param('sss', $tutorId, $activeTerm['Term_ID'], $selectedCourseId);
    $gpStmt->execute();
    $rows = $gpStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $gpStmt->close();

    foreach ($rows as $gp) {
        $eligible = get_eligible_students_for_grouping($conn, $gp);
        $teams    = get_grouping_teams_with_members($conn, $gp);
        $grouped  = [];
        foreach ($teams as $t) {
            foreach ($t['Members'] as $m) {
                $grouped[$m['Student_ID']] = true;
            }
        }
        $gp['TargetMajors'] = [];
        $gp['Stats'] = [
            'eligible'   => count($eligible),
            'grouped'    => count($grouped),
            'unassigned' => max(0, count($eligible) - count($grouped)),
            'teams'      => count($teams),
            'lockStatus' => compute_effective_lock_status($gp),
        ];
        $courseGroupings[] = $gp;
    }
}

$autoOpenCreate = (isset($_GET['action']) && $_GET['action'] === 'create');

render_lecturer_header([
    'title'       => 'My Courses & Groupings',
    'activeNav'   => 'courses',
    'lecturer'    => $lecturer,
    'activeTerm'  => $activeTerm,
    'unreadCount' => $unreadCount,
]);
?>

<div class="page-header">
  <div>
    <h1 class="page-title">My Courses &amp; Groupings</h1>
    <p class="page-subtitle">Manage group project rules and teams across your assigned OCCs.</p>
  </div>
  <?php if ($selectedCourse): ?>
    <button type="button" class="btn btn--primary" onclick="openCreateCourseGroupingModal('<?= e($selectedCourseId) ?>')">
      + Create New Grouping
    </button>
  <?php endif; ?>
</div>

<?php if (count($courses) === 0): ?>
  <div class="card empty-state">
    No courses or OCCs are assigned to you for the current active academic term.
  </div>
<?php else: ?>
  <!-- Course Selector Tabs -->
  <div class="course-tabs" role="tablist" aria-label="Assigned courses">
    <?php foreach ($courses as $c): ?>
      <?php
        $occLabels = array_map(static fn(array $o): string => $o['OccName'], $c['OCCs']);
        $isActive  = ($c['Course_ID'] === $selectedCourseId);
      ?>
      <a
        href="lecturer_courses.php?course_id=<?= e($c['Course_ID']) ?>"
        class="course-tab <?= $isActive ? 'is-active' : '' ?>"
        style="text-decoration:none;"
      >
        <div class="course-tab-code"><?= e($c['CourseCode']) ?> · <?= (int) $c['CreditHours'] ?> Credits</div>
        <div class="course-tab-name"><?= e($c['CourseName']) ?></div>
        <div class="course-tab-meta">
          <span class="badge badge--blue"><?= count($c['OCCs']) ?> OCC<?= count($c['OCCs']) > 1 ? 's' : '' ?>: <?= e(implode(', ', $occLabels)) ?></span>
          <span><?= $c['TotalEnrolled'] ?> enrolled</span>
        </div>
      </a>
    <?php endforeach; ?>
  </div>

  <!-- Selected Course OCC Schedule & Groupings -->
  <div class="card" style="margin-bottom:18px;">
    <div class="card-header">
      <div>
        <h2 class="card-title"><?= e($selectedCourse['CourseCode'] . ' — ' . $selectedCourse['CourseName']) ?></h2>
        <p class="card-subtitle">Assigned OCC sections for the active term</p>
      </div>
      <button type="button" class="btn btn--primary btn--sm" onclick="openCreateCourseGroupingModal('<?= e($selectedCourseId) ?>')">
        + Create New Grouping
      </button>
    </div>

    <div style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:18px;">
      <?php foreach ($selectedCourse['OCCs'] as $occ): ?>
        <div style="padding:10px 14px;border:1px solid var(--border);border-radius:10px;background:var(--bg-page);font-size:12.5px;">
          <strong><?= e($occ['OccName']) ?></strong> · <?= $occ['EnrolledCount'] ?> students
          <?php if (!empty($occ['ScheduleDay']) || !empty($occ['Venue'])): ?>
            <div style="color:var(--text-secondary);margin-top:2px;">
              <?= e(trim(($occ['ScheduleDay'] ?? '') . ' ' . ($occ['ScheduleTime'] ?? '') . (!empty($occ['Venue']) ? ' · ' . $occ['Venue'] : ''))) ?>
            </div>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>

    <?php if (count($courseGroupings) === 0): ?>
      <div class="empty-state">
        No grouping projects created for <strong><?= e($selectedCourse['CourseCode']) ?></strong> yet.
        <div style="margin-top:10px;">
          <button type="button" class="btn btn--primary btn--sm" onclick="openCreateCourseGroupingModal('<?= e($selectedCourseId) ?>')">
            + Create First Grouping
          </button>
        </div>
      </div>
    <?php else: ?>
      <div class="grouping-list">
        <?php foreach ($courseGroupings as $gp): ?>
          <?php
            $st   = $gp['Stats'];
            $ls   = $st['lockStatus'];
            $badges = get_grouping_rule_badges($gp);
          ?>
          <div class="grouping-row-card">
            <div style="flex:1;min-width:250px;">
              <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:4px;">
                <span class="badge badge--blue"><?= e($gp['OccNames'] ?? '-') ?></span>
                <span class="badge <?= e($ls['badgeClass']) ?>"><?= e($ls['label']) ?></span>
                <?php if (!empty($gp['Deadline'])): ?>
                  <span style="font-size:12px;color:var(--text-secondary);">Due <?= e(date('d M Y, h:i A', strtotime((string) $gp['Deadline']))) ?></span>
                <?php endif; ?>
              </div>

              <h3 style="margin:4px 0;font-size:16px;font-weight:600;"><?= e($gp['Title']) ?></h3>
              <?php if (!empty($gp['Description'])): ?>
                <p style="margin:0 0 6px;font-size:13px;color:var(--text-secondary);"><?= e($gp['Description']) ?></p>
              <?php endif; ?>

              <div class="rule-pills">
                <?php foreach ($badges as $b): ?>
                  <span class="rule-pill"><?= e($b) ?></span>
                <?php endforeach; ?>
              </div>
            </div>

            <div style="display:flex;flex-direction:column;align-items:flex-end;gap:10px;">
              <div style="font-size:13px;color:var(--text-secondary);">
                <strong><?= $st['teams'] ?></strong> teams ·
                <strong><?= $st['grouped'] ?>/<?= $st['eligible'] ?></strong> grouped ·
                <span style="color:<?= $st['unassigned'] > 0 ? '#B45309' : '#047857' ?>;font-weight:600;">
                  <?= $st['unassigned'] ?> unassigned
                </span>
              </div>

              <div class="table-actions">
                <a href="lecturer_manage_teams.php?grouping_id=<?= e($gp['Grouping_ID']) ?>" class="btn btn--primary btn--sm">Manage Teams</a>
                <button type="button" class="btn btn--secondary btn--sm" onclick='openEditGroupingModal(<?= json_encode($gp, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>)'>Edit Rules</button>
                <a href="api/lecturer/export_csv.php?grouping_id=<?= e($gp['Grouping_ID']) ?>" class="btn btn--secondary btn--sm">Export CSV</a>
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
<?php endif; ?>

<?php require __DIR__ . '/includes/grouping_modal.php'; ?>

<?php
$extraScript = '';
if ($autoOpenCreate && $selectedCourse) {
    $extraScript = "<script>document.addEventListener('DOMContentLoaded', () => openCreateCourseGroupingModal('" . e($selectedCourseId) . "'));</script>";
}
render_lecturer_footer($extraScript);
