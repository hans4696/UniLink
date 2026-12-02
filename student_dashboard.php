<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/includes/student_helpers.php';
require_once __DIR__ . '/includes/student_layout.php';

$user       = require_student();
$conn       = get_db();
$studentId  = (string) $user['Student_ID'];
$student    = get_student_profile($conn, (string) $user['Account_ID']);
$activeTerm = get_active_term($conn);

process_expired_deadlines($conn);

$unreadStmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM NOTIFICATION WHERE Account_ID = ? AND IsRead = 0");
$unreadStmt->bind_param('s', $user['Account_ID']);
$unreadStmt->execute();
$unreadCount = (int) ($unreadStmt->get_result()->fetch_assoc()['cnt'] ?? 0);
$unreadStmt->close();

$groupingsData = $activeTerm
    ? get_student_active_groupings($conn, $student, (string) $activeTerm['Term_ID'])
    : ['course' => [], 'event' => []];

$courseGroupings = $groupingsData['course'];
$eventGroupings  = $groupingsData['event'];
$allGroupings    = array_merge($courseGroupings, $eventGroupings);

$unassignedGroupings = [];
$myTeams             = [];
$teamsCompletedCount = 0;

foreach ($allGroupings as $gp) {
    if ($gp['MyTeam']) {
        $gp['MyTeam']['Grouping'] = $gp;
        $myTeams[] = $gp['MyTeam'];
        if ($gp['MyTeam']['Evaluation']['isValid']) {
            $teamsCompletedCount++;
        }
    } elseif (!$gp['LockStatus']['isLocked']) {
        $unassignedGroupings[] = $gp;
    }
}

// Sent Applications
$sentStmt = $conn->prepare("
    SELECT
        a.*,
        rp.Title AS PostTitle,
        t.TeamName,
        gp.Title AS GroupingTitle,
        gp.GroupingType,
        c.CourseCode
    FROM APPLICATION a
    INNER JOIN RECRUITMENT_POST rp ON rp.Post_ID = a.Post_ID
    INNER JOIN TEAM t ON t.Team_ID = rp.Team_ID
    INNER JOIN GROUPING_PROJECT gp ON gp.Grouping_ID = a.Grouping_ID
    LEFT JOIN COURSE c ON c.Course_ID = gp.Course_ID
    WHERE a.Student_ID = ?
    ORDER BY a.AppliedAt DESC
    LIMIT 20
");
$sentStmt->bind_param('s', $studentId);
$sentStmt->execute();
$sentApps = $sentStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$sentStmt->close();

$pendingSentCount = count(array_filter($sentApps, static fn(array $a): bool => $a['ApplicationStatus'] === 'PENDING'));

// Incoming Applicants to teams led by this student
$incStmt = $conn->prepare("
    SELECT
        a.*,
        rp.Title AS PostTitle,
        t.Team_ID,
        t.TeamName,
        gp.Title AS GroupingTitle,
        gp.GroupingType,
        c.CourseCode,
        s.StudentName AS ApplicantName,
        s.MatricNumber AS ApplicantMatric,
        s.Gender AS ApplicantGender,
        s.Nationality AS ApplicantNationality
    FROM APPLICATION a
    INNER JOIN RECRUITMENT_POST rp ON rp.Post_ID = a.Post_ID
    INNER JOIN TEAM t ON t.Team_ID = rp.Team_ID
    INNER JOIN GROUPING_PROJECT gp ON gp.Grouping_ID = a.Grouping_ID
    LEFT JOIN COURSE c ON c.Course_ID = gp.Course_ID
    INNER JOIN STUDENT s ON s.Student_ID = a.Student_ID
    WHERE t.LeaderStudent_ID = ? AND a.ApplicationStatus = 'PENDING'
    ORDER BY a.AppliedAt ASC
");
$incStmt->bind_param('s', $studentId);
$incStmt->execute();
$incomingApps = $incStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$incStmt->close();

foreach ($incomingApps as &$ia) {
    $gpObj = get_grouping_by_id($conn, (string) $ia['Grouping_ID']);
    $mem   = $gpObj ? get_team_members_enriched($conn, (string) $ia['Team_ID'], $gpObj) : [];
    $ia['Skills'] = array_column(get_student_skills($conn, (string) $ia['Student_ID']), 'SkillName');
    $ia['FulfillmentBadges'] = $gpObj
        ? get_applicant_fulfillment_badges($gpObj, $mem, [
            'Gender'      => $ia['ApplicantGender'],
            'Nationality' => $ia['ApplicantNationality'],
        ])
        : [];
}
unset($ia);

// Received Team Invitations
$invStmt = $conn->prepare("
    SELECT
        ti.*,
        t.TeamName,
        gp.Title AS GroupingTitle,
        gp.GroupingType,
        c.CourseCode,
        invBy.StudentName AS InviterName,
        invBy.MatricNumber AS InviterMatric
    FROM TEAM_INVITATION ti
    INNER JOIN TEAM t ON t.Team_ID = ti.Team_ID
    INNER JOIN GROUPING_PROJECT gp ON gp.Grouping_ID = ti.Grouping_ID
    LEFT JOIN COURSE c ON c.Course_ID = gp.Course_ID
    INNER JOIN STUDENT invBy ON invBy.Student_ID = ti.InvitedByStudent_ID
    WHERE ti.InvitedStudent_ID = ? AND ti.InvitationStatus = 'PENDING'
    ORDER BY ti.CreatedAt DESC
");
$invStmt->bind_param('s', $studentId);
$invStmt->execute();
$receivedInvites = $invStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$invStmt->close();

$actionRequiredCount = count($incomingApps) + count($receivedInvites);

// Upcoming Deadlines & Rule Alerts
$upcomingDeadlines = [];
foreach ($allGroupings as $gp) {
    if (!empty($gp['Deadline']) && !$gp['LockStatus']['isLocked']) {
        $upcomingDeadlines[] = $gp;
    }
}
usort($upcomingDeadlines, static fn(array $a, array $b): int => strtotime((string) $a['Deadline']) <=> strtotime((string) $b['Deadline']));
$upcomingDeadlines = array_slice($upcomingDeadlines, 0, 5);

$ruleAlertsStmt = $conn->prepare("
    SELECT Title, Message, ActionURL, CreatedAt
    FROM NOTIFICATION
    WHERE Account_ID = ? AND NotificationType IN ('RULE_CHANGED', 'TEAM_OPENED_REPOST') AND IsRead = 0
    ORDER BY CreatedAt DESC
    LIMIT 4
");
$ruleAlertsStmt->bind_param('s', $user['Account_ID']);
$ruleAlertsStmt->execute();
$ruleAlerts = $ruleAlertsStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$ruleAlertsStmt->close();

$allSkills              = get_all_skills($conn);
$includeCreateTeamModal = true;
$autoOpenCreatePost     = (isset($_GET['action']) && $_GET['action'] === 'create_post');
$createPostStatus       = get_student_create_post_status($conn, $student, $activeTerm, $allGroupings);

render_student_header([
    'title'            => 'Student Dashboard',
    'activeNav'        => 'dashboard',
    'student'          => $student,
    'activeTerm'       => $activeTerm,
    'unreadCount'      => $unreadCount,
    'createPostStatus' => $createPostStatus,
]);
?>

<div class="page-header">
  <div>
    <h1 class="page-title">Welcome back, <?= e($student['StudentName'] ?? 'Student') ?></h1>
    <p class="page-subtitle"><?= e($student['MatricNumber'] ?? '') ?> · <?= e($student['MajorName'] ?? '') ?></p>
  </div>
  <?php if (count($unassignedGroupings) > 0): ?>
    <div style="display:flex;gap:10px;flex-wrap:wrap;">
      <button type="button" class="btn btn--secondary" onclick="openCreateStudentTeamModal('private_team')">+ Form Private Team</button>
      <button type="button" class="btn btn--primary" onclick="openCreateStudentTeamModal('post')">+ Create Recruitment Post</button>
    </div>
  <?php endif; ?>
</div>

<!-- Zone 1: 4 KPI Cards -->
<section class="kpi-grid" aria-label="Student dashboard metrics">
  <div class="kpi-card">
    <div class="kpi-label">Active Projects</div>
    <div class="kpi-value"><?= count($allGroupings) ?></div>
    <div class="kpi-meta"><?= count($courseGroupings) ?> course · <?= count($eventGroupings) ?> targeted events</div>
  </div>

  <div class="kpi-card">
    <div class="kpi-label">Teams Completed</div>
    <div class="kpi-value"><?= $teamsCompletedCount ?> <span style="font-size:16px;font-weight:500;color:var(--text-secondary);">/ <?= count($allGroupings) ?></span></div>
    <div class="kpi-meta">All grouping rules satisfied</div>
  </div>

  <div class="kpi-card">
    <div class="kpi-label">Pending Applications (Sent)</div>
    <div class="kpi-value"><?= $pendingSentCount ?></div>
    <div class="kpi-meta">Awaiting team leader response</div>
  </div>

  <div class="kpi-card">
    <div class="kpi-label">Action Required (Incoming)</div>
    <div class="kpi-value <?= $actionRequiredCount > 0 ? 'kpi-value--amber' : '' ?>"><?= $actionRequiredCount ?></div>
    <div class="kpi-meta"><?= count($incomingApps) ?> applicants · <?= count($receivedInvites) ?> invites</div>
  </div>
</section>

<!-- Zone 2: Middle Row (My Courses & Active Groupings + Team Formation Progress Bars) -->
<section class="dash-grid">
  <div class="card">
    <div class="card-header" style="flex-wrap:wrap;">
      <div>
        <h2 class="card-title">My Courses &amp; Active Groupings</h2>
        <p class="card-subtitle">Current semester project formations assigned to your OCCs &amp; events</p>
      </div>
      <div class="tabs-bar" data-tab-group="dash-groupings">
        <button type="button" class="tab-btn is-active" data-tab-target="course">Course Projects (<?= count($courseGroupings) ?>)</button>
        <button type="button" class="tab-btn" data-tab-target="event">Targeted Events (<?= count($eventGroupings) ?>)</button>
      </div>
    </div>

    <?php foreach (['course' => $courseGroupings, 'event' => $eventGroupings] as $tabKey => $list): ?>
      <div class="tab-panel <?= $tabKey === 'course' ? 'is-active' : '' ?>" data-tab-panel="dash-groupings" data-tab-name="<?= $tabKey ?>">
        <?php if (count($list) === 0): ?>
          <div class="empty-state">
            <?= $tabKey === 'course' ? 'No active course groupings found for your enrolled OCCs yet.' : 'No targeted competitions or events found.' ?>
          </div>
        <?php else: ?>
          <div class="grouping-list">
            <?php foreach ($list as $gp): ?>
              <?php
                $mt = $gp['MyTeam'];
                $ls = $gp['LockStatus'];
                $dl = format_deadline_countdown($gp['Deadline'] ?? null);
                $courseBadge = $gp['GroupingType'] === 'COURSE'
                    ? ($gp['CourseCode'] . ' · ' . ($gp['OccNames'] ?? ''))
                    : ('Event · ' . format_event_audience_label($gp));
              ?>
              <div class="grouping-row-card">
                <div style="flex:1;min-width:240px;">
                  <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-bottom:4px;">
                    <span class="badge badge--blue"><?= e($courseBadge) ?></span>
                    <span class="badge <?= e($ls['badgeClass']) ?>"><?= e($ls['label']) ?></span>
                    <?php if (!empty($gp['Deadline'])): ?>
                      <span class="badge <?= $dl['isSoon'] ? 'badge--red' : 'badge--slate' ?>"><?= e($dl['label']) ?></span>
                    <?php endif; ?>
                  </div>

                  <h3 style="margin:4px 0;font-size:15.5px;font-weight:600;"><?= e($gp['Title']) ?></h3>

                  <div class="rule-pills">
                    <?php foreach ($gp['RuleBadges'] as $rb): ?>
                      <span class="rule-pill"><?= e($rb) ?></span>
                    <?php endforeach; ?>
                  </div>
                </div>

                <div style="display:flex;flex-direction:column;align-items:flex-end;gap:8px;">
                  <?php if ($mt): ?>
                    <?php
                      $ev = $mt['Evaluation'];
                      if ($ev['isValid']) {
                          echo '<span class="badge badge--green">Team Complete (' . $ev['currentCount'] . '/' . $ev['maxSize'] . ')</span>';
                      } elseif ($ev['hasHardViolation']) {
                          echo '<span class="badge badge--red">⚠ Rule Warning (' . $ev['currentCount'] . '/' . $ev['maxSize'] . ')</span>';
                      } else {
                          echo '<span class="badge badge--blue">Recruiting ' . $ev['currentCount'] . '/' . $ev['maxSize'] . '</span>';
                      }
                    ?>
                    <a href="student_teams.php" class="btn btn--primary btn--sm">View My Team</a>
                  <?php else: ?>
                    <span class="badge badge--amber">Unassigned</span>
                    <div class="table-actions">
                      <a href="student_explore.php?grouping_id=<?= e($gp['Grouping_ID']) ?>" class="btn btn--secondary btn--sm">Browse Posts</a>
                      <?php if (!$ls['isLocked']): ?>
                        <button type="button" class="btn btn--primary btn--sm" onclick="openCreateStudentTeamModal('post', '<?= e($gp['Grouping_ID']) ?>')">+ Create Post</button>
                        <button type="button" class="btn btn--secondary btn--sm" onclick="openCreateStudentTeamModal('private_team', '<?= e($gp['Grouping_ID']) ?>')">+ Private Team</button>
                      <?php endif; ?>
                    </div>
                  <?php endif; ?>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
  </div>

  <!-- Middle Right: Team Formation Progress Bars -->
  <div class="card">
    <div class="card-header">
      <div>
        <h2 class="card-title">Team Formation Progress</h2>
        <p class="card-subtitle">Live status across your official teams</p>
      </div>
      <a href="student_teams.php" class="btn btn--ghost">My Teams &rarr;</a>
    </div>

    <?php if (count($myTeams) === 0): ?>
      <div class="empty-state">You have not joined any official teams yet.</div>
    <?php else: ?>
      <div class="progress-list">
        <?php foreach ($myTeams as $mt): ?>
          <?php
            $ev  = $mt['Evaluation'];
            $gp  = $mt['Grouping'];
            $fill = $ev['status'] === 'valid'
                ? 'progress-fill--green'
                : ($ev['status'] === 'warning' ? 'progress-fill--red' : '');
          ?>
          <div class="progress-item">
            <div class="progress-top">
              <div>
                <div class="progress-title"><?= e($mt['TeamName']) ?></div>
                <div style="font-size:12px;color:var(--text-secondary);">
                  <?= e($gp['GroupingType'] === 'COURSE' ? ($gp['CourseCode'] . ' · ' . $gp['Title']) : $gp['Title']) ?>
                </div>
              </div>
              <span class="badge <?= $ev['isValid'] ? 'badge--green' : ($ev['status'] === 'warning' ? 'badge--red' : 'badge--blue') ?>">
                <?= $ev['currentCount'] ?>/<?= $ev['maxSize'] ?>
              </span>
            </div>
            <div class="progress-track">
              <div class="progress-fill <?= $fill ?>" style="width:<?= $ev['progressPercent'] ?>%;"></div>
            </div>
            <div class="progress-meta">
              <span><?= $ev['isValid'] ? 'All rules met ✓' : (count($ev['warnings']) > 0 ? e($ev['warnings'][0]) : 'Recruiting') ?></span>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</section>

<!-- Zone 3: Bottom Row (Applications & Invitations Tracker + Upcoming Deadlines & Rule Alerts) -->
<section class="dash-grid">
  <div class="card">
    <div class="card-header" style="flex-wrap:wrap;">
      <div>
        <h2 class="card-title">Applications &amp; Invitations Tracker</h2>
        <p class="card-subtitle">Manage your outgoing requests, applicants, and team invitations</p>
      </div>
      <div class="tabs-bar" data-tab-group="dash-tracker">
        <button type="button" class="tab-btn is-active" data-tab-target="sent">My Applications (<?= count($sentApps) ?>)</button>
        <button type="button" class="tab-btn" data-tab-target="incoming">Incoming (<?= count($incomingApps) ?>)</button>
        <button type="button" class="tab-btn" data-tab-target="invites">Invites (<?= count($receivedInvites) ?>)</button>
      </div>
    </div>

    <!-- Tab 1: My Applications (Sent) -->
    <div class="tab-panel is-active" data-tab-panel="dash-tracker" data-tab-name="sent">
      <?php if (count($sentApps) === 0): ?>
        <div class="empty-state">No applications sent yet. Visit <a href="student_explore.php" class="btn btn--ghost">Explore</a> to apply to open teams.</div>
      <?php else: ?>
        <div class="table-wrap">
          <table class="data-table">
            <thead>
              <tr>
                <th>Post &amp; Team</th>
                <th>Course / Event</th>
                <th>Status</th>
                <th>Action</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($sentApps as $app): ?>
                <?php
                  $stBadge = match ($app['ApplicationStatus']) {
                      'ACCEPTED'  => 'badge--green',
                      'REJECTED'  => 'badge--red',
                      'WITHDRAWN' => 'badge--slate',
                      default     => 'badge--amber',
                  };
                ?>
                <tr>
                  <td>
                    <div style="font-weight:600;"><?= e($app['PostTitle']) ?></div>
                    <div style="font-size:12px;color:var(--text-secondary);">Team <?= e($app['TeamName']) ?></div>
                  </td>
                  <td><?= e(($app['CourseCode'] ? $app['CourseCode'] . ' · ' : '') . $app['GroupingTitle']) ?></td>
                  <td><span class="badge <?= $stBadge ?>"><?= e($app['ApplicationStatus']) ?></span></td>
                  <td>
                    <?php if ($app['ApplicationStatus'] === 'PENDING'): ?>
                      <button type="button" class="btn btn--secondary btn--sm dash-withdraw-btn" data-app-id="<?= e($app['Application_ID']) ?>">Withdraw</button>
                    <?php else: ?>
                      <span style="font-size:12px;color:var(--text-muted);">—</span>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>

    <!-- Tab 2: Incoming Applicants -->
    <div class="tab-panel" data-tab-panel="dash-tracker" data-tab-name="incoming">
      <?php if (count($incomingApps) === 0): ?>
        <div class="empty-state">No pending incoming applications right now.</div>
      <?php else: ?>
        <div class="grouping-list">
          <?php foreach ($incomingApps as $ia): ?>
            <div class="grouping-row-card">
              <div style="flex:1;min-width:220px;">
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                  <a href="student_view_profile.php?student_id=<?= e($ia['Student_ID']) ?>" style="font-size:15px;font-weight:600;color:var(--accent);text-decoration:none;">
                    <?= e($ia['ApplicantName']) ?>
                  </a>
                  <span style="font-size:12.5px;color:var(--text-secondary);"><?= e($ia['ApplicantMatric']) ?></span>
                  <?php foreach ($ia['FulfillmentBadges'] as $fb): ?>
                    <span class="badge badge--green"><?= e($fb) ?></span>
                  <?php endforeach; ?>
                </div>
                <div style="font-size:12.5px;color:var(--text-secondary);margin-top:3px;">
                  For <strong><?= e($ia['TeamName']) ?></strong> · <?= e(($ia['CourseCode'] ? $ia['CourseCode'] . ' · ' : '') . $ia['GroupingTitle']) ?>
                  <?php if (!empty($ia['PreferredRole'])): ?> · Role: <strong><?= e($ia['PreferredRole']) ?></strong><?php endif; ?>
                </div>
                <?php if (count($ia['Skills']) > 0): ?>
                  <div class="skill-chips" style="margin-top:7px;">
                    <?php foreach ($ia['Skills'] as $sk): ?>
                      <span class="skill-chip"><?= e($sk) ?></span>
                    <?php endforeach; ?>
                  </div>
                <?php endif; ?>
              </div>

              <div class="table-actions">
                <button type="button" class="btn btn--primary btn--sm dash-accept-app-btn" data-app-id="<?= e($ia['Application_ID']) ?>">Accept</button>
                <button type="button" class="btn btn--danger-outline btn--sm dash-reject-app-btn" data-app-id="<?= e($ia['Application_ID']) ?>">Reject</button>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>

    <!-- Tab 3: Team Invitations Received -->
    <div class="tab-panel" data-tab-panel="dash-tracker" data-tab-name="invites">
      <?php if (count($receivedInvites) === 0): ?>
        <div class="empty-state">No pending team invitations.</div>
      <?php else: ?>
        <div class="grouping-list">
          <?php foreach ($receivedInvites as $inv): ?>
            <div class="grouping-row-card">
              <div>
                <div style="font-weight:600;font-size:15px;"><?= e($inv['TeamName']) ?></div>
                <div style="font-size:12.5px;color:var(--text-secondary);margin-top:2px;">
                  Invited by
                  <a href="student_view_profile.php?student_id=<?= e($inv['InvitedByStudent_ID']) ?>" style="color:var(--accent);text-decoration:none;font-weight:500;">
                    <?= e($inv['InviterName']) ?>
                  </a>
                  · <?= e(($inv['CourseCode'] ? $inv['CourseCode'] . ' · ' : '') . $inv['GroupingTitle']) ?>
                </div>
              </div>
              <div class="table-actions">
                <button type="button" class="btn btn--primary btn--sm dash-accept-inv-btn" data-inv-id="<?= e($inv['Invitation_ID']) ?>">Accept</button>
                <button type="button" class="btn btn--secondary btn--sm dash-decline-inv-btn" data-inv-id="<?= e($inv['Invitation_ID']) ?>">Decline</button>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
  </div>

  <!-- Bottom Right: Upcoming Deadlines & Rule Alerts -->
  <div class="card">
    <div class="card-header">
      <div>
        <h2 class="card-title">Deadlines &amp; Rule Alerts</h2>
        <p class="card-subtitle">Urgent updates and due dates</p>
      </div>
    </div>

    <?php if (count($ruleAlerts) > 0): ?>
      <div style="display:flex;flex-direction:column;gap:8px;margin-bottom:14px;">
        <?php foreach ($ruleAlerts as $ra): ?>
          <a href="<?= e($ra['ActionURL'] ?: 'student_teams.php') ?>" class="rule-alert-banner" style="text-decoration:none;display:block;">
            <strong style="display:block;margin-bottom:2px;"><?= e($ra['Title']) ?></strong>
            <?= e($ra['Message']) ?>
          </a>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <?php if (count($upcomingDeadlines) === 0): ?>
      <div class="empty-state" style="padding:20px 10px;">No upcoming deadlines.</div>
    <?php else: ?>
      <div class="progress-list">
        <?php foreach ($upcomingDeadlines as $ud): ?>
          <?php $dl = format_deadline_countdown($ud['Deadline']); ?>
          <div class="progress-item">
            <div class="progress-top">
              <span class="progress-title"><?= e(($ud['CourseCode'] ? $ud['CourseCode'] . ' · ' : '') . $ud['Title']) ?></span>
              <span class="badge <?= $dl['isSoon'] ? 'badge--red' : 'badge--amber' ?>"><?= e($dl['label']) ?></span>
            </div>
            <div style="font-size:12px;color:var(--text-secondary);">
              <?= e(date('d M Y, h:i A', strtotime((string) $ud['Deadline']))) ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</section>

<?php require __DIR__ . '/includes/student_modals.php'; ?>

<?php
$autoScript = '';
if ($autoOpenCreatePost) {
    if (count($unassignedGroupings) > 0) {
        $autoScript = "openCreateStudentTeamModal('post');\n";
    } else {
        $autoScript = "openCreatePostUnavailableModal();\n";
    }
    $autoScript .= "if (window.history && window.history.replaceState) { window.history.replaceState({}, '', 'student_dashboard.php'); }\n";
}

$dashScript = <<<HTML
<script>
(function () {
  {$autoScript}
  async function handleAction(btn, url, payload, loadingTxt, successTxt) {
    UniLinkUI.setButtonState(btn, 'loading', loadingTxt);
    try {
      const data = await UniLinkUI.apiPost(url, payload);
      if (!data.success) {
        UniLinkUI.setButtonState(btn, 'idle');
        StudentUI.showToast(data.message || 'Action failed.', 'error');
        return;
      }
      UniLinkUI.setButtonState(btn, 'success', successTxt);
      await UniLinkUI.wait(650);
      window.location.reload();
    } catch (err) {
      UniLinkUI.setButtonState(btn, 'idle');
      StudentUI.showToast('Network error. Please try again.', 'error');
    }
  }

  document.querySelectorAll('.dash-withdraw-btn').forEach((btn) => {
    btn.addEventListener('click', () => handleAction(btn, 'api/student/respond_application.php', {
      action: 'withdraw', application_id: btn.dataset.appId
    }, 'Withdrawing...', 'Withdrawn'));
  });

  document.querySelectorAll('.dash-accept-app-btn').forEach((btn) => {
    btn.addEventListener('click', () => handleAction(btn, 'api/student/respond_application.php', {
      action: 'accept', application_id: btn.dataset.appId
    }, 'Accepting...', 'Accepted'));
  });

  document.querySelectorAll('.dash-reject-app-btn').forEach((btn) => {
    btn.addEventListener('click', () => handleAction(btn, 'api/student/respond_application.php', {
      action: 'reject', application_id: btn.dataset.appId
    }, 'Rejecting...', 'Rejected'));
  });

  document.querySelectorAll('.dash-accept-inv-btn').forEach((btn) => {
    btn.addEventListener('click', () => handleAction(btn, 'api/student/team_invitation.php', {
      action: 'accept', invitation_id: btn.dataset.invId
    }, 'Joining...', 'Joined'));
  });

  document.querySelectorAll('.dash-decline-inv-btn').forEach((btn) => {
    btn.addEventListener('click', () => handleAction(btn, 'api/student/team_invitation.php', {
      action: 'decline', invitation_id: btn.dataset.invId
    }, 'Declining...', 'Declined'));
  });
})();
</script>
HTML;

render_student_footer($dashScript);
