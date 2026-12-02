<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/includes/lecturer_helpers.php';
require_once __DIR__ . '/includes/lecturer_layout.php';

$user     = require_lecturer();
$conn     = get_db();
$tutorId  = (string) $user['Tutor_ID'];
$lecturer = get_lecturer_profile($conn, (string) $user['Account_ID']);
$activeTerm = get_active_term($conn);

// Run lazy deadline processor automatically
process_expired_deadlines($conn);

$courses = $activeTerm ? get_lecturer_courses_and_occs($conn, $tutorId, (string) $activeTerm['Term_ID']) : [];

$majorsStmt = $conn->prepare("SELECT Major_ID, MajorName FROM MAJOR ORDER BY MajorName ASC");
$majorsStmt->execute();
$allMajors = $majorsStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$majorsStmt->close();

$unreadStmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM NOTIFICATION WHERE Account_ID = ? AND IsRead = 0");
$unreadStmt->bind_param('s', $user['Account_ID']);
$unreadStmt->execute();
$unreadCount = (int) ($unreadStmt->get_result()->fetch_assoc()['cnt'] ?? 0);
$unreadStmt->close();

// Fetch all groupings owned by this lecturer in the active term
$courseGroupings = [];
$eventGroupings  = [];

if ($activeTerm) {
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
        LEFT JOIN COURSE c ON c.Course_ID = gp.Course_ID
        WHERE gp.Tutor_ID = ? AND gp.Term_ID = ?
        ORDER BY gp.GroupingType ASC, c.CourseCode ASC, OccNames ASC, gp.CreatedAt DESC
    ");
    $gpStmt->bind_param('ss', $tutorId, $activeTerm['Term_ID']);
    $gpStmt->execute();
    $allGroupings = $gpStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $gpStmt->close();

    foreach ($allGroupings as $gp) {
        if ($gp['GroupingType'] === 'EVENT') {
            $mStmt = $conn->prepare("
                SELECT m.Major_ID, m.MajorName
                FROM GROUPING_TARGET_MAJOR gtm
                INNER JOIN MAJOR m ON m.Major_ID = gtm.Major_ID
                WHERE gtm.Grouping_ID = ?
                ORDER BY m.MajorName ASC
            ");
            $mStmt->bind_param('s', $gp['Grouping_ID']);
            $mStmt->execute();
            $gp['TargetMajors'] = $mStmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $mStmt->close();
        } else {
            $gp['TargetMajors'] = [];
        }

        $eligible  = get_eligible_students_for_grouping($conn, $gp);
        $teams     = get_grouping_teams_with_members($conn, $gp);
        $groupedIds = [];
        $validTeams = 0;
        $hasWarnings = false;

        foreach ($teams as $t) {
            foreach ($t['Members'] as $m) {
                $groupedIds[$m['Student_ID']] = true;
            }
            if ($t['Evaluation']['isValid']) {
                $validTeams++;
            }
            if (count($t['Evaluation']['warnings']) > 0) {
                $hasWarnings = true;
            }
        }

        $eligibleCount   = count($eligible);
        $groupedCount    = count($groupedIds);
        $unassignedCount = max(0, $eligibleCount - $groupedCount);
        $percentGrouped  = $eligibleCount > 0 ? (int) min(100, round(($groupedCount / $eligibleCount) * 100)) : 0;

        $gp['Metrics'] = [
            'eligibleCount'   => $eligibleCount,
            'groupedCount'    => $groupedCount,
            'unassignedCount' => $unassignedCount,
            'percentGrouped'  => $percentGrouped,
            'totalTeams'      => count($teams),
            'validTeams'      => $validTeams,
            'hasWarnings'     => $hasWarnings,
            'lockStatus'      => compute_effective_lock_status($gp),
        ];

        if ($gp['GroupingType'] === 'COURSE') {
            $courseGroupings[] = $gp;
        } else {
            $eventGroupings[] = $gp;
        }
    }
}

// Compute 4 KPI totals across active course groupings
$kpiCourses         = count($courses);
$kpiActiveGroupings = count($courseGroupings) + count($eventGroupings);
$kpiTotalStudents   = 0;
$kpiGroupedStudents = 0;
$kpiUnassigned      = 0;

foreach ($courseGroupings as $cg) {
    $kpiTotalStudents   += $cg['Metrics']['eligibleCount'];
    $kpiGroupedStudents += $cg['Metrics']['groupedCount'];
    $kpiUnassigned      += $cg['Metrics']['unassignedCount'];
}

$chartLabels     = [];
$chartGrouped    = [];
$chartUnassigned = [];
foreach ($courseGroupings as $cg) {
    $occTag = !empty($cg['OccNames']) ? $cg['OccNames'] : 'OCC';
    $chartLabels[]     = ($cg['CourseCode'] ?? '') . ' · ' . $occTag . ' — ' . $cg['Title'];
    $chartGrouped[]    = $cg['Metrics']['groupedCount'];
    $chartUnassigned[] = $cg['Metrics']['unassignedCount'];
}

$extraHead = '<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js"></script>';
render_lecturer_header([
    'title'       => 'Lecturer Dashboard',
    'activeNav'   => 'dashboard',
    'lecturer'    => $lecturer,
    'activeTerm'  => $activeTerm,
    'unreadCount' => $unreadCount,
    'extraHead'   => $extraHead,
]);
?>

<div class="page-header">
  <div>
    <h1 class="page-title">Welcome back, <?= e($lecturer['TutorName'] ?? 'Lecturer') ?></h1>
    <p class="page-subtitle">Real-time team formation overview across your FCSIT courses and competitions.</p>
  </div>
  <div style="display:flex;gap:10px;flex-wrap:wrap;">
    <button type="button" class="btn btn--secondary" onclick="openCreateEventModal()">+ New Event</button>
    <?php if (count($courses) > 0): ?>
      <button type="button" class="btn btn--primary" onclick="openCreateCourseGroupingModal()">+ New Course Grouping</button>
    <?php endif; ?>
  </div>
</div>

<!-- Zone 1: 4 KPI Summary Cards -->
<section class="kpi-grid" aria-label="Dashboard summary metrics">
  <div class="kpi-card">
    <div class="kpi-label">Courses Taught</div>
    <div class="kpi-value"><?= $kpiCourses ?></div>
    <div class="kpi-meta"><?= $activeTerm ? e($activeTerm['AcademicYear'] . ' · ' . $activeTerm['Semester']) : 'No active term' ?></div>
  </div>

  <div class="kpi-card">
    <div class="kpi-label">Active Groupings</div>
    <div class="kpi-value"><?= $kpiActiveGroupings ?></div>
    <div class="kpi-meta"><?= count($courseGroupings) ?> course · <?= count($eventGroupings) ?> event</div>
  </div>

  <div class="kpi-card">
    <div class="kpi-label">Students Grouped</div>
    <div class="kpi-value"><?= $kpiGroupedStudents ?> <span style="font-size:16px;font-weight:500;color:var(--text-secondary);">/ <?= $kpiTotalStudents ?></span></div>
    <div class="kpi-meta">Across active course groupings</div>
  </div>

  <div class="kpi-card">
    <div class="kpi-label">Unassigned Students</div>
    <div class="kpi-value <?= $kpiUnassigned > 0 ? 'kpi-value--amber' : '' ?>"><?= $kpiUnassigned ?></div>
    <div class="kpi-meta"><?= $kpiUnassigned > 0 ? 'Pending team assignment' : 'All course students grouped' ?></div>
  </div>
</section>

<!-- Middle Row: Chart.js (Wide) + Project Readiness Progress Bars (Narrow) -->
<section class="dash-grid">
  <div class="card">
    <div class="card-header">
      <div>
        <h2 class="card-title">Grouping Completion Overview</h2>
        <p class="card-subtitle">Grouped vs. unassigned students per active course grouping</p>
      </div>
    </div>
    <?php if (count($courseGroupings) > 0): ?>
      <div style="position:relative;height:280px;">
        <canvas id="groupingChart"></canvas>
      </div>
    <?php else: ?>
      <div class="empty-state">
        No course groupings yet. Click <strong>+ New Course Grouping</strong> to set up team rules for your OCCs.
      </div>
    <?php endif; ?>
  </div>

  <div class="card">
    <div class="card-header">
      <div>
        <h2 class="card-title">Project Readiness</h2>
        <p class="card-subtitle">Completion &amp; rule compliance</p>
      </div>
    </div>
    <?php if (count($courseGroupings) + count($eventGroupings) > 0): ?>
      <div class="progress-list">
        <?php foreach (array_merge($courseGroupings, $eventGroupings) as $gp): ?>
          <?php
            $m = $gp['Metrics'];
            $fillClass = $m['hasWarnings'] ? 'progress-fill--amber' : ($m['percentGrouped'] >= 100 ? 'progress-fill--green' : '');
          ?>
          <div class="progress-item">
            <div class="progress-top">
              <span class="progress-title">
                <?= $gp['GroupingType'] === 'COURSE' ? e(($gp['CourseCode'] ?? '') . ' (' . ($gp['OccNames'] ?? '') . ') · ') : 'Event · ' ?>
                <?= e($gp['Title']) ?>
              </span>
              <a href="lecturer_manage_teams.php?grouping_id=<?= e($gp['Grouping_ID']) ?>" class="btn btn--ghost">Manage</a>
            </div>
            <div class="progress-track">
              <div class="progress-fill <?= $fillClass ?>" style="width:<?= $m['percentGrouped'] ?>%;"></div>
            </div>
            <div class="progress-meta">
              <span><?= $m['percentGrouped'] ?>% Grouped (<?= $m['groupedCount'] ?>/<?= $m['eligibleCount'] ?>)</span>
              <span>
                <?= $m['validTeams'] ?>/<?= $m['totalTeams'] ?> Valid Teams
                <?php if ($m['hasWarnings']): ?>
                  <span class="badge badge--amber" style="margin-left:4px;">Rule Alert</span>
                <?php endif; ?>
              </span>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php else: ?>
      <div class="empty-state">No active groupings to track yet.</div>
    <?php endif; ?>
  </div>
</section>

<!-- Bottom Row: Active Groupings Table (Wide) + Active Competitions & Events (Narrow) -->
<section class="dash-grid">
  <div class="card">
    <div class="card-header">
      <div>
        <h2 class="card-title">Active Course Groupings</h2>
        <p class="card-subtitle">Same-OCC groupings appear individually per OCC for direct management</p>
      </div>
      <a href="lecturer_courses.php" class="btn btn--ghost">View all courses &rarr;</a>
    </div>

    <?php if (count($courseGroupings) > 0): ?>
      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>Course &amp; OCC</th>
              <th>Grouping Title</th>
              <th>Deadline &amp; Status</th>
              <th>Teams</th>
              <th>Unassigned</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($courseGroupings as $gp): ?>
              <?php
                $m = $gp['Metrics'];
                $ls = $m['lockStatus'];
                $deadlineText = !empty($gp['Deadline']) ? date('d M Y, h:i A', strtotime((string) $gp['Deadline'])) : 'No deadline';
              ?>
              <tr>
                <td>
                  <strong><?= e($gp['CourseCode'] ?? '-') ?></strong><br>
                  <span style="font-size:12px;color:var(--text-secondary);"><?= e($gp['OccNames'] ?? '-') ?></span>
                </td>
                <td>
                  <div style="font-weight:500;"><?= e($gp['Title']) ?></div>
                  <div style="font-size:12px;color:var(--text-secondary);">Size <?= (int) $gp['MinGroupSize'] ?>–<?= (int) $gp['MaxGroupSize'] ?></div>
                </td>
                <td>
                  <div style="font-size:12.5px;margin-bottom:4px;"><?= e($deadlineText) ?></div>
                  <span class="badge <?= e($ls['badgeClass']) ?>"><?= e($ls['label']) ?></span>
                </td>
                <td><?= $m['totalTeams'] ?></td>
                <td>
                  <?php if ($m['unassignedCount'] > 0): ?>
                    <span class="badge badge--amber"><?= $m['unassignedCount'] ?> unassigned</span>
                  <?php else: ?>
                    <span class="badge badge--green">0</span>
                  <?php endif; ?>
                </td>
                <td>
                  <div class="table-actions">
                    <a href="lecturer_manage_teams.php?grouping_id=<?= e($gp['Grouping_ID']) ?>" class="btn btn--primary btn--sm">Manage Teams</a>
                    <button type="button" class="btn btn--secondary btn--sm" onclick='openEditGroupingModal(<?= json_encode($gp, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>)'>Edit Rules</button>
                    <a href="api/lecturer/export_csv.php?grouping_id=<?= e($gp['Grouping_ID']) ?>" class="btn btn--secondary btn--sm">Export CSV</a>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php else: ?>
      <div class="empty-state">No course groupings created in the active term yet.</div>
    <?php endif; ?>
  </div>

  <div class="card">
    <div class="card-header">
      <div>
        <h2 class="card-title">Competitions &amp; Events</h2>
        <p class="card-subtitle">Non-course faculty events</p>
      </div>
      <a href="lecturer_events.php" class="btn btn--ghost">Manage all &rarr;</a>
    </div>

    <?php if (count($eventGroupings) > 0): ?>
      <div class="progress-list">
        <?php foreach ($eventGroupings as $ev): ?>
          <?php $em = $ev['Metrics']; ?>
          <div class="progress-item">
            <div class="progress-top">
              <div>
                <div class="progress-title"><?= e($ev['Title']) ?></div>
                <div style="margin-top:4px;display:flex;gap:6px;flex-wrap:wrap;">
                  <span class="badge badge--blue"><?= e(format_event_audience_label($ev)) ?></span>
                  <span class="badge <?= e($em['lockStatus']['badgeClass']) ?>"><?= e($em['lockStatus']['label']) ?></span>
                </div>
              </div>
              <a href="lecturer_manage_teams.php?grouping_id=<?= e($ev['Grouping_ID']) ?>" class="btn btn--secondary btn--sm">Manage</a>
            </div>
            <div class="progress-meta">
              <span><?= $em['totalTeams'] ?> Teams Formed</span>
              <span><?= $em['groupedCount'] ?>/<?= $em['eligibleCount'] ?> Students</span>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php else: ?>
      <div class="empty-state">
        No competitions or events yet.
        <div style="margin-top:10px;">
          <button type="button" class="btn btn--secondary btn--sm" onclick="openCreateEventModal()">+ Create Event</button>
        </div>
      </div>
    <?php endif; ?>
  </div>
</section>

<?php require __DIR__ . '/includes/grouping_modal.php'; ?>

<?php
$chartScript = '';
if (count($courseGroupings) > 0) {
    $labelsJson     = json_encode($chartLabels, JSON_UNESCAPED_UNICODE);
    $groupedJson    = json_encode($chartGrouped);
    $unassignedJson = json_encode($chartUnassigned);

    $chartScript = <<<JS
<script>
(function () {
  const ctx = document.getElementById('groupingChart');
  if (!ctx || typeof Chart === 'undefined') return;
  new Chart(ctx, {
    type: 'bar',
    data: {
      labels: {$labelsJson},
      datasets: [
        {
          label: 'Grouped',
          data: {$groupedJson},
          backgroundColor: '#2563EB',
          borderRadius: 6,
          barPercentage: 0.55
        },
        {
          label: 'Unassigned',
          data: {$unassignedJson},
          backgroundColor: '#FDE68A',
          borderColor: '#F59E0B',
          borderWidth: 1,
          borderRadius: 6,
          barPercentage: 0.55
        }
      ]
    },
    options: {
      responsive: true,
      maintainAspectRatio: false,
      plugins: {
        legend: {
          position: 'top',
          align: 'end',
          labels: { boxWidth: 12, usePointStyle: true, pointStyle: 'circle', font: { family: 'Google Sans, sans-serif', size: 12 } }
        }
      },
      scales: {
        x: {
          stacked: true,
          grid: { display: false },
          ticks: { font: { family: 'Google Sans, sans-serif', size: 11 } }
        },
        y: {
          stacked: true,
          beginAtZero: true,
          ticks: { precision: 0, font: { family: 'Google Sans, sans-serif', size: 11 } },
          grid: { color: '#F1F5F9' }
        }
      }
    }
  });
})();
</script>
JS;
}

render_lecturer_footer($chartScript);
