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

$courses = [];
$mStmt = $conn->prepare("SELECT Major_ID, MajorName FROM MAJOR ORDER BY MajorName ASC");
$mStmt->execute();
$allMajors = $mStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$mStmt->close();

$unreadStmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM NOTIFICATION WHERE Account_ID = ? AND IsRead = 0");
$unreadStmt->bind_param('s', $user['Account_ID']);
$unreadStmt->execute();
$unreadCount = (int) ($unreadStmt->get_result()->fetch_assoc()['cnt'] ?? 0);
$unreadStmt->close();

$events = [];
if ($activeTerm) {
    $evStmt = $conn->prepare("
        SELECT gp.*
        FROM GROUPING_PROJECT gp
        WHERE gp.Tutor_ID = ?
          AND gp.Term_ID = ?
          AND gp.GroupingType = 'EVENT'
        ORDER BY gp.CreatedAt DESC
    ");
    $evStmt->bind_param('ss', $tutorId, $activeTerm['Term_ID']);
    $evStmt->execute();
    $rows = $evStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $evStmt->close();

    foreach ($rows as $ev) {
        $tmStmt = $conn->prepare("
            SELECT m.Major_ID, m.MajorName
            FROM GROUPING_TARGET_MAJOR gtm
            INNER JOIN MAJOR m ON m.Major_ID = gtm.Major_ID
            WHERE gtm.Grouping_ID = ?
            ORDER BY m.MajorName ASC
        ");
        $tmStmt->bind_param('s', $ev['Grouping_ID']);
        $tmStmt->execute();
        $ev['TargetMajors'] = $tmStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $tmStmt->close();

        $eligible = get_eligible_students_for_grouping($conn, $ev);
        $teams    = get_grouping_teams_with_members($conn, $ev);
        $grouped  = [];
        foreach ($teams as $t) {
            foreach ($t['Members'] as $m) {
                $grouped[$m['Student_ID']] = true;
            }
        }

        $ev['Stats'] = [
            'eligible'   => count($eligible),
            'grouped'    => count($grouped),
            'teams'      => count($teams),
            'lockStatus' => compute_effective_lock_status($ev),
        ];
        $events[] = $ev;
    }
}

render_lecturer_header([
    'title'       => 'Competitions & Events',
    'activeNav'   => 'events',
    'lecturer'    => $lecturer,
    'activeTerm'  => $activeTerm,
    'unreadCount' => $unreadCount,
]);
?>

<div class="page-header">
  <div>
    <h1 class="page-title">Competitions &amp; Events</h1>
    <p class="page-subtitle">Create faculty-wide hackathons, competitions, or research group formations with targeted student audiences.</p>
  </div>
  <button type="button" class="btn btn--primary" onclick="openCreateEventModal()">
    + Create Competition / Event
  </button>
</div>

<div class="card">
  <?php if (count($events) === 0): ?>
    <div class="empty-state">
      No competitions or events created for the current term yet.
      <div style="margin-top:10px;">
        <button type="button" class="btn btn--primary btn--sm" onclick="openCreateEventModal()">+ Create Competition / Event</button>
      </div>
    </div>
  <?php else: ?>
    <div class="grouping-list">
      <?php foreach ($events as $ev): ?>
        <?php
          $st     = $ev['Stats'];
          $ls     = $st['lockStatus'];
          $badges = get_grouping_rule_badges($ev);
        ?>
        <div class="grouping-row-card">
          <div style="flex:1;min-width:250px;">
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:4px;">
              <span class="badge badge--blue"><?= e(format_event_audience_label($ev)) ?></span>
              <span class="badge <?= e($ls['badgeClass']) ?>"><?= e($ls['label']) ?></span>
              <?php if (!empty($ev['Deadline'])): ?>
                <span style="font-size:12px;color:var(--text-secondary);">Due <?= e(date('d M Y, h:i A', strtotime((string) $ev['Deadline']))) ?></span>
              <?php endif; ?>
            </div>

            <h3 style="margin:4px 0;font-size:16px;font-weight:600;"><?= e($ev['Title']) ?></h3>
            <?php if (!empty($ev['Description'])): ?>
              <p style="margin:0 0 6px;font-size:13px;color:var(--text-secondary);"><?= e($ev['Description']) ?></p>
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
              <strong><?= $st['grouped'] ?>/<?= $st['eligible'] ?></strong> targeted students grouped
            </div>

            <div class="table-actions">
              <a href="lecturer_manage_teams.php?grouping_id=<?= e($ev['Grouping_ID']) ?>" class="btn btn--primary btn--sm">Manage Teams</a>
              <button type="button" class="btn btn--secondary btn--sm" onclick='openEditGroupingModal(<?= json_encode($ev, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>)'>Edit Rules</button>
              <a href="api/lecturer/export_csv.php?grouping_id=<?= e($ev['Grouping_ID']) ?>" class="btn btn--secondary btn--sm">Export CSV</a>
            </div>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</div>

<?php require __DIR__ . '/includes/grouping_modal.php'; ?>
<?php render_lecturer_footer(); ?>
