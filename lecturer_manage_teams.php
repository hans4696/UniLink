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

$groupingId = trim((string) ($_GET['grouping_id'] ?? ''));
$grouping   = $groupingId !== '' ? get_grouping_with_ownership($conn, $groupingId, $tutorId) : null;

if (!$grouping) {
    header('Location: lecturer_dashboard.php');
    exit;
}

$unreadStmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM NOTIFICATION WHERE Account_ID = ? AND IsRead = 0");
$unreadStmt->bind_param('s', $user['Account_ID']);
$unreadStmt->execute();
$unreadCount = (int) ($unreadStmt->get_result()->fetch_assoc()['cnt'] ?? 0);
$unreadStmt->close();

$teams            = get_grouping_teams_with_members($conn, $grouping);
$eligibleStudents = get_eligible_students_for_grouping($conn, $grouping);

$assignedIds = [];
foreach ($teams as $t) {
    foreach ($t['Members'] as $m) {
        $assignedIds[$m['Student_ID']] = true;
    }
}

$unassigned = [];
$occFilterOptions = [];
foreach ($eligibleStudents as $es) {
    if (!empty($es['OccName'])) {
        $occFilterOptions[$es['OccName']] = true;
    }
    if (!isset($assignedIds[$es['Student_ID']])) {
        $unassigned[] = $es;
    }
}
ksort($occFilterOptions);

$lockStatus = compute_effective_lock_status($grouping);
$ruleBadges = get_grouping_rule_badges($grouping);
$isCourse   = ($grouping['GroupingType'] === 'COURSE');

render_lecturer_header([
    'title'       => 'Manage Teams — ' . $grouping['Title'],
    'activeNav'   => $isCourse ? 'courses' : 'events',
    'lecturer'    => $lecturer,
    'activeTerm'  => $activeTerm,
    'unreadCount' => $unreadCount,
]);
?>

<!-- Top Action Bar -->
<div class="card" style="margin-bottom:18px;">
  <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:16px;flex-wrap:wrap;">
    <div>
      <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:6px;">
        <a href="<?= $isCourse ? 'lecturer_courses.php?course_id=' . e($grouping['Course_ID']) : 'lecturer_events.php' ?>" class="btn btn--ghost" style="padding-left:0;">
          &larr; Back
        </a>
        <?php if ($isCourse): ?>
          <span class="badge badge--blue"><?= e(($grouping['CourseCode'] ?? '') . ' · ' . ($grouping['OccNames'] ?? '')) ?></span>
        <?php else: ?>
          <span class="badge badge--blue">Event · <?= e(format_event_audience_label($grouping)) ?></span>
        <?php endif; ?>
        <span id="grouping-lock-badge" class="badge <?= e($lockStatus['badgeClass']) ?>"><?= e($lockStatus['label']) ?></span>
      </div>

      <h1 class="page-title" style="margin-bottom:4px;"><?= e($grouping['Title']) ?></h1>
      <?php if (!empty($grouping['Deadline'])): ?>
        <p class="page-subtitle">Deadline: <?= e(date('d M Y, h:i A', strtotime((string) $grouping['Deadline']))) ?></p>
      <?php endif; ?>

      <div class="rule-pills">
        <?php foreach ($ruleBadges as $b): ?>
          <span class="rule-pill"><?= e($b) ?></span>
        <?php endforeach; ?>
      </div>
    </div>

    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
      <button
        type="button"
        id="toggle-lock-btn"
        class="btn btn--secondary"
        data-locked="<?= $lockStatus['isLocked'] ? '1' : '0' ?>"
      >
        <?= $lockStatus['isLocked'] ? 'Unlock Grouping' : 'Lock Grouping' ?>
      </button>

      <button type="button" class="btn btn--primary" onclick="LecturerUI.openModal('create-team-modal')">
        + Create Team
      </button>

      <a href="api/lecturer/export_csv.php?grouping_id=<?= e($groupingId) ?>" class="btn btn--secondary">
        Export CSV
      </a>
    </div>
  </div>
</div>

<!-- Main Workspace: Teams Grid + Unassigned Students Side Panel -->
<div class="teams-workspace">
  <!-- Teams Grid -->
  <div>
    <?php if (count($teams) === 0): ?>
      <div class="card empty-state">
        No teams formed in this grouping yet. Click <strong>+ Create Team</strong> to form a team manually, or wait for students to create recruitment teams.
      </div>
    <?php else: ?>
      <div class="teams-grid">
        <?php foreach ($teams as $team): ?>
          <?php
            $ev = $team['Evaluation'];
            $barClass = $ev['status'] === 'valid'
                ? 'progress-fill--green'
                : ($ev['status'] === 'warning' ? 'progress-fill--red' : '');
          ?>
          <article class="team-card <?= $ev['status'] === 'warning' ? 'team-card--warning' : '' ?>">
            <div class="team-card-head">
              <h2 class="team-card-title"><?= e($team['TeamName']) ?></h2>
              <span class="badge <?= $ev['isValid'] ? 'badge--green' : ($ev['status'] === 'warning' ? 'badge--red' : 'badge--blue') ?>">
                <?= $ev['currentCount'] ?> / <?= $ev['maxSize'] ?> members
              </span>
            </div>

            <div class="progress-track">
              <div class="progress-fill <?= $barClass ?>" style="width:<?= $ev['progressPercent'] ?>%;"></div>
            </div>

            <!-- Live Condition Checklist Pills (active rules only) -->
            <div class="check-pills">
              <?php foreach ($ev['checks'] as $chk): ?>
                <?php
                  $pillClass = $chk['severity'] === 'ok'
                      ? 'check-pill--ok'
                      : ($chk['severity'] === 'error' ? 'check-pill--error' : 'check-pill--pending');
                  $icon = $chk['met'] ? '✓' : ($chk['severity'] === 'error' ? '⚠' : '✗');
                ?>
                <span class="check-pill <?= $pillClass ?>"><?= $icon ?> <?= e($chk['label']) ?></span>
              <?php endforeach; ?>
            </div>

            <!-- Member List -->
            <div class="member-list">
              <?php if (count($team['Members']) === 0): ?>
                <div class="form-hint" style="padding:10px 0;">No members assigned to this team yet.</div>
              <?php else: ?>
                <?php foreach ($team['Members'] as $m): ?>
                  <div class="member-row">
                    <div class="member-top">
                      <div>
                        <div class="member-name"><?= e($m['StudentName']) ?></div>
                        <div class="member-sub">
                          <?= e($m['MatricNumber']) ?> · <?= e($m['OccName'] ?? '-') ?> · <?= e($m['Gender']) ?> · <?= e($m['Nationality']) ?>
                        </div>
                      </div>
                      <div class="member-badges">
                        <?php if ((int) $m['IsLeader'] === 1): ?>
                          <span class="badge badge--blue">Leader</span>
                        <?php endif; ?>
                        <?php if ((int) $m['AssignedByLecturer'] === 1): ?>
                          <span class="badge badge--slate" title="Protected lecturer assignment">🔒 Lecturer Assigned</span>
                        <?php endif; ?>
                      </div>
                    </div>

                    <div class="member-controls">
                      <select
                        class="select-sm move-target-select"
                        aria-label="Move <?= e($m['StudentName']) ?> to another team"
                        data-student-id="<?= e($m['Student_ID']) ?>"
                        data-from-team-id="<?= e($team['Team_ID']) ?>"
                      >
                        <option value="">Move to...</option>
                        <?php foreach ($teams as $dest): ?>
                          <?php if ($dest['Team_ID'] !== $team['Team_ID']): ?>
                            <option value="<?= e($dest['Team_ID']) ?>">
                              <?= e($dest['TeamName']) ?> (<?= $dest['Evaluation']['currentCount'] ?>/<?= $dest['Evaluation']['maxSize'] ?>)
                            </option>
                          <?php endif; ?>
                        <?php endforeach; ?>
                      </select>

                      <button
                        type="button"
                        class="btn btn--danger-outline btn--sm remove-member-btn"
                        data-student-id="<?= e($m['Student_ID']) ?>"
                        data-student-name="<?= e($m['StudentName']) ?>"
                        data-team-id="<?= e($team['Team_ID']) ?>"
                      >
                        Remove
                      </button>
                    </div>
                  </div>
                <?php endforeach; ?>
              <?php endif; ?>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>

  <!-- Right Side Panel: Unassigned Students -->
  <aside class="card unassigned-panel" aria-label="Unassigned students">
    <div class="card-header" style="margin-bottom:10px;">
      <div>
        <h2 class="card-title">Unassigned Students</h2>
        <p class="card-subtitle"><?= count($unassigned) ?> remaining</p>
      </div>
    </div>

    <div class="form-group" style="margin-bottom:8px;">
      <input type="search" id="unassigned-search" class="form-input" placeholder="Search name or matric no...">
    </div>

    <?php if (count($occFilterOptions) > 1): ?>
      <div class="form-group" style="margin-bottom:4px;">
        <select id="unassigned-occ-filter" class="form-select">
          <option value="">All <?= $isCourse ? 'OCCs' : 'Majors' ?></option>
          <?php foreach (array_keys($occFilterOptions) as $opt): ?>
            <option value="<?= e($opt) ?>"><?= e($opt) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    <?php endif; ?>

    <div class="unassigned-list" id="unassigned-list">
      <?php if (count($unassigned) === 0): ?>
        <div class="empty-state" style="padding:20px 10px;">All eligible students are currently in teams.</div>
      <?php else: ?>
        <?php foreach ($unassigned as $stu): ?>
          <div
            class="unassigned-item"
            data-search="<?= e(strtolower($stu['StudentName'] . ' ' . $stu['MatricNumber'])) ?>"
            data-occ="<?= e($stu['OccName'] ?? '') ?>"
          >
            <div>
              <div class="member-name"><?= e($stu['StudentName']) ?></div>
              <div class="member-sub">
                <?= e($stu['MatricNumber']) ?> · <?= e($stu['OccName'] ?? '-') ?> · <?= e($stu['Gender']) ?> · <?= e($stu['Nationality']) ?>
              </div>
            </div>

            <?php if (count($teams) > 0): ?>
              <div class="member-controls">
                <select class="select-sm add-team-select" aria-label="Select team for <?= e($stu['StudentName']) ?>">
                  <?php foreach ($teams as $tOpt): ?>
                    <option value="<?= e($tOpt['Team_ID']) ?>">
                      <?= e($tOpt['TeamName']) ?> (<?= $tOpt['Evaluation']['currentCount'] ?>/<?= $tOpt['Evaluation']['maxSize'] ?>)
                    </option>
                  <?php endforeach; ?>
                </select>
                <button
                  type="button"
                  class="btn btn--primary btn--sm add-to-team-btn"
                  data-student-id="<?= e($stu['Student_ID']) ?>"
                >
                  + Add
                </button>
              </div>
            <?php else: ?>
              <div class="form-hint">Create a team first to add students.</div>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>
  </aside>
</div>

<!-- Create Team Modal -->
<div id="create-team-modal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="ct-title">
  <div class="modal modal--sm">
    <div class="modal-header">
      <h2 id="ct-title" class="modal-title">Create Team</h2>
      <button type="button" class="icon-btn" data-close-modal="create-team-modal" aria-label="Close modal">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
        </svg>
      </button>
    </div>

    <form id="create-team-form" novalidate>
      <div class="modal-body">
        <div id="ct-alert" class="alert alert--error" role="alert"></div>

        <div class="form-group">
          <label for="ct-name" class="form-label">Team Name</label>
          <input type="text" id="ct-name" class="form-input" placeholder="e.g. Team Alpha" maxlength="100" required>
        </div>

        <div class="form-group">
          <label class="form-label">Initial Members <span style="color:var(--text-muted);font-weight:400;">(Optional — first selected becomes Leader)</span></label>
          <?php if (count($unassigned) > 0): ?>
            <div style="max-height:220px;overflow-y:auto;display:flex;flex-direction:column;gap:6px;padding:4px 0;">
              <?php foreach ($unassigned as $stu): ?>
                <label class="check-card">
                  <input type="checkbox" class="ct-student-cb" value="<?= e($stu['Student_ID']) ?>">
                  <span><?= e($stu['StudentName'] . ' (' . $stu['MatricNumber'] . ' · ' . ($stu['OccName'] ?? '-') . ')') ?></span>
                </label>
              <?php endforeach; ?>
            </div>
          <?php else: ?>
            <p class="form-hint">No unassigned students available; you can create an empty team now.</p>
          <?php endif; ?>
        </div>
      </div>

      <div class="modal-footer">
        <button type="button" class="btn btn--secondary" data-close-modal="create-team-modal">Cancel</button>
        <button type="submit" id="ct-submit-btn" class="btn btn--primary">Create Team</button>
      </div>
    </form>
  </div>
</div>

<?php
$groupingIdJson = json_encode($groupingId);
$teamsScripts = <<<HTML
<script>
(function () {
  const groupingId = {$groupingIdJson};

  // Lock / Unlock Grouping Toggle
  const lockBtn = document.getElementById('toggle-lock-btn');
  if (lockBtn) {
    lockBtn.addEventListener('click', async () => {
      const isCurrentlyLocked = lockBtn.dataset.locked === '1';
      const nextOverride = isCurrentlyLocked ? 'UNLOCKED' : 'LOCKED';
      UniLinkUI.setButtonState(lockBtn, 'loading', isCurrentlyLocked ? 'Unlocking...' : 'Locking...');
      try {
        const data = await UniLinkUI.apiPost('api/lecturer/toggle_lock.php', {
          grouping_id: groupingId,
          lock_override: nextOverride,
        });
        if (!data.success) {
          UniLinkUI.setButtonState(lockBtn, 'idle');
          LecturerUI.showToast(data.message || 'Failed to update lock status.', 'error');
          return;
        }
        UniLinkUI.setButtonState(lockBtn, 'success', nextOverride === 'LOCKED' ? 'Locked' : 'Unlocked');
        await UniLinkUI.wait(650);
        window.location.reload();
      } catch (err) {
        UniLinkUI.setButtonState(lockBtn, 'idle');
        LecturerUI.showToast('Network error while updating lock.', 'error');
      }
    });
  }

  // Create Team
  const createTeamForm = document.getElementById('create-team-form');
  const ctAlert = document.getElementById('ct-alert');
  const ctName = document.getElementById('ct-name');
  const ctBtn = document.getElementById('ct-submit-btn');

  createTeamForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    ctAlert.classList.remove('is-visible');
    const name = ctName.value.trim();
    if (!name) {
      ctAlert.textContent = 'Please enter a team name.';
      ctAlert.classList.add('is-visible');
      return;
    }

    const studentIds = Array.from(document.querySelectorAll('.ct-student-cb:checked')).map((cb) => cb.value);
    UniLinkUI.setButtonState(ctBtn, 'loading', 'Creating...');

    try {
      const data = await UniLinkUI.apiPost('api/lecturer/create_team.php', {
        grouping_id: groupingId,
        team_name: name,
        student_ids: studentIds,
      });
      if (!data.success) {
        UniLinkUI.setButtonState(ctBtn, 'idle');
        ctAlert.textContent = data.message || 'Failed to create team.';
        ctAlert.classList.add('is-visible');
        return;
      }
      if (data.warnings && data.warnings.length > 0) {
        LecturerUI.showToast('Team created with rule alerts: ' + data.warnings.join('; '), 'warning');
      }
      UniLinkUI.setButtonState(ctBtn, 'success', 'Created');
      await UniLinkUI.wait(650);
      window.location.reload();
    } catch (err) {
      UniLinkUI.setButtonState(ctBtn, 'idle');
      ctAlert.textContent = 'Network error. Please try again.';
      ctAlert.classList.add('is-visible');
    }
  });

  // Add Unassigned Student to Team (with Lecturer Override)
  document.querySelectorAll('.add-to-team-btn').forEach((btn) => {
    btn.addEventListener('click', async () => {
      const studentId = btn.dataset.studentId;
      const select = btn.closest('.member-controls')?.querySelector('.add-team-select');
      const targetTeamId = select ? select.value : '';
      if (!targetTeamId) return;

      UniLinkUI.setButtonState(btn, 'loading', 'Adding...');
      try {
        const data = await UniLinkUI.apiPost('api/lecturer/team_member_action.php', {
          action: 'add',
          grouping_id: groupingId,
          student_id: studentId,
          target_team_id: targetTeamId,
        });
        if (!data.success) {
          UniLinkUI.setButtonState(btn, 'idle');
          LecturerUI.showToast(data.message || 'Unable to add member.', 'error');
          return;
        }
        if (data.warnings && data.warnings.length > 0) {
          LecturerUI.showToast('Added (Lecturer Override) — Rule Alert: ' + data.warnings.join('; '), 'warning');
        }
        UniLinkUI.setButtonState(btn, 'success', 'Added');
        await UniLinkUI.wait(650);
        window.location.reload();
      } catch (err) {
        UniLinkUI.setButtonState(btn, 'idle');
        LecturerUI.showToast('Network error while adding member.', 'error');
      }
    });
  });

  // Move Member to Another Team
  document.querySelectorAll('.move-target-select').forEach((sel) => {
    sel.addEventListener('change', async () => {
      const targetTeamId = sel.value;
      if (!targetTeamId) return;

      sel.disabled = true;
      try {
        const data = await UniLinkUI.apiPost('api/lecturer/team_member_action.php', {
          action: 'move',
          grouping_id: groupingId,
          student_id: sel.dataset.studentId,
          from_team_id: sel.dataset.fromTeamId,
          target_team_id: targetTeamId,
        });
        if (!data.success) {
          sel.disabled = false;
          sel.value = '';
          LecturerUI.showToast(data.message || 'Failed to move member.', 'error');
          return;
        }
        if (data.warnings && data.warnings.length > 0) {
          LecturerUI.showToast('Moved (Lecturer Override) — Rule Alert: ' + data.warnings.join('; '), 'warning');
        } else {
          LecturerUI.showToast(data.message || 'Member moved.', 'success');
        }
        await UniLinkUI.wait(450);
        window.location.reload();
      } catch (err) {
        sel.disabled = false;
        sel.value = '';
        LecturerUI.showToast('Network error while moving member.', 'error');
      }
    });
  });

  // Remove Member
  document.querySelectorAll('.remove-member-btn').forEach((btn) => {
    btn.addEventListener('click', async () => {
      const name = btn.dataset.studentName || 'this student';
      if (!window.confirm('Remove ' + name + ' from this team?')) return;

      UniLinkUI.setButtonState(btn, 'loading', 'Removing...');
      try {
        const data = await UniLinkUI.apiPost('api/lecturer/team_member_action.php', {
          action: 'remove',
          grouping_id: groupingId,
          student_id: btn.dataset.studentId,
          team_id: btn.dataset.teamId,
        });
        if (!data.success) {
          UniLinkUI.setButtonState(btn, 'idle');
          LecturerUI.showToast(data.message || 'Failed to remove member.', 'error');
          return;
        }
        UniLinkUI.setButtonState(btn, 'success', 'Removed');
        await UniLinkUI.wait(600);
        window.location.reload();
      } catch (err) {
        UniLinkUI.setButtonState(btn, 'idle');
        LecturerUI.showToast('Network error while removing member.', 'error');
      }
    });
  });

  // Unassigned Search & OCC Filter
  const searchInput = document.getElementById('unassigned-search');
  const occFilter = document.getElementById('unassigned-occ-filter');
  function filterUnassigned() {
    const q = (searchInput?.value || '').trim().toLowerCase();
    const occ = occFilter?.value || '';
    document.querySelectorAll('.unassigned-item').forEach((item) => {
      const matchesText = !q || (item.dataset.search || '').includes(q);
      const matchesOcc = !occ || item.dataset.occ === occ;
      item.style.display = matchesText && matchesOcc ? 'flex' : 'none';
    });
  }
  if (searchInput) searchInput.addEventListener('input', filterUnassigned);
  if (occFilter) occFilter.addEventListener('change', filterUnassigned);
})();
</script>
HTML;

render_lecturer_footer($teamsScripts);
