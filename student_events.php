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

$lecturerEvents = [];
$studentEvents  = [];
$unassignedGroupings = [];

foreach ($groupingsData['event'] as $ev) {
    if (!empty($ev['CreatedByStudent_ID'])) {
        $studentEvents[] = $ev;
    } else {
        $lecturerEvents[] = $ev;
        if (!$ev['MyTeam'] && !$ev['LockStatus']['isLocked']) {
            $unassignedGroupings[] = $ev;
        }
    }
}

$allSkills              = get_all_skills($conn);
$includeCreateTeamModal = true;

render_student_header([
    'title'       => 'Competitions & Events',
    'activeNav'   => 'events',
    'student'     => $student,
    'activeTerm'  => $activeTerm,
    'unreadCount' => $unreadCount,
]);
?>

<div class="page-header">
  <div>
    <h1 class="page-title">Competitions &amp; Events</h1>
    <p class="page-subtitle">Join faculty competitions targeted to your program or organize your own custom event team.</p>
  </div>
  <button type="button" class="btn btn--primary" onclick="openCustomEventModal()">
    + Create Custom Event / Competition
  </button>
</div>

<div style="margin-bottom:18px;">
  <div class="tabs-bar" data-tab-group="events-main">
    <button type="button" class="tab-btn is-active" data-tab-target="lecturer">Lecturer-Hosted Events (<?= count($lecturerEvents) ?>)</button>
    <button type="button" class="tab-btn" data-tab-target="student">Student-Created Events (<?= count($studentEvents) ?>)</button>
  </div>
</div>

<!-- Sub-Tab 1: Lecturer-Hosted Events -->
<div class="tab-panel is-active" data-tab-panel="events-main" data-tab-name="lecturer">
  <div class="card">
    <?php if (count($lecturerEvents) === 0): ?>
      <div class="empty-state">No lecturer-hosted competitions or events targeted to you right now.</div>
    <?php else: ?>
      <div class="grouping-list">
        <?php foreach ($lecturerEvents as $ev): ?>
          <?php $ls = $ev['LockStatus']; $mt = $ev['MyTeam']; ?>
          <div class="grouping-row-card">
            <div style="flex:1;min-width:250px;">
              <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:4px;">
                <span class="badge badge--blue"><?= e(format_event_audience_label($ev)) ?></span>
                <span class="badge <?= e($ls['badgeClass']) ?>"><?= e($ls['label']) ?></span>
              </div>
              <h3 style="margin:4px 0;font-size:16px;font-weight:600;"><?= e($ev['Title']) ?></h3>
              <?php if (!empty($ev['Description'])): ?>
                <p style="margin:0 0 6px;font-size:13px;color:var(--text-secondary);"><?= e($ev['Description']) ?></p>
              <?php endif; ?>
              <div class="rule-pills">
                <?php foreach ($ev['RuleBadges'] as $rb): ?>
                  <span class="rule-pill"><?= e($rb) ?></span>
                <?php endforeach; ?>
              </div>
            </div>

            <div class="table-actions">
              <?php if ($mt): ?>
                <a href="student_teams.php" class="btn btn--primary btn--sm">View My Team</a>
              <?php else: ?>
                <a href="student_explore.php?grouping_id=<?= e($ev['Grouping_ID']) ?>" class="btn btn--secondary btn--sm">Browse Posts</a>
                <?php if (!$ls['isLocked']): ?>
                  <button type="button" class="btn btn--primary btn--sm" onclick="openCreateStudentTeamModal('post', '<?= e($ev['Grouping_ID']) ?>')">+ Create Post</button>
                  <button type="button" class="btn btn--secondary btn--sm" onclick="openCreateStudentTeamModal('private_team', '<?= e($ev['Grouping_ID']) ?>')">+ Private Team</button>
                <?php endif; ?>
              <?php endif; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</div>

<!-- Sub-Tab 2: Student-Created Competitions & Events -->
<div class="tab-panel" data-tab-panel="events-main" data-tab-name="student">
  <div class="card">
    <?php if (count($studentEvents) === 0): ?>
      <div class="empty-state">
        No student-created competitions or events yet. Click <strong>+ Create Custom Event / Competition</strong> to launch one!
      </div>
    <?php else: ?>
      <div class="grouping-list">
        <?php foreach ($studentEvents as $ev): ?>
          <?php $isCreator = ($ev['CreatedByStudent_ID'] === $studentId); $mt = $ev['MyTeam']; ?>
          <div class="grouping-row-card">
            <div style="flex:1;min-width:250px;">
              <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:4px;">
                <span class="badge badge--indigo">Student-Created Event</span>
                <?php if ($isCreator): ?><span class="badge badge--green">Organized by You</span><?php endif; ?>
                <?php if (!empty($ev['Deadline'])): ?>
                  <span class="badge badge--slate">Due <?= e(date('d M Y, h:i A', strtotime((string) $ev['Deadline']))) ?></span>
                <?php endif; ?>
              </div>
              <h3 style="margin:4px 0;font-size:16px;font-weight:600;"><?= e($ev['Title']) ?></h3>
              <?php if (!empty($ev['Description'])): ?>
                <p style="margin:0 0 6px;font-size:13px;color:var(--text-secondary);"><?= e($ev['Description']) ?></p>
              <?php endif; ?>
              <div class="rule-pills">
                <?php foreach ($ev['RuleBadges'] as $rb): ?>
                  <span class="rule-pill"><?= e($rb) ?></span>
                <?php endforeach; ?>
              </div>
            </div>

            <div class="table-actions">
              <?php if ($mt): ?>
                <a href="student_teams.php" class="btn btn--primary btn--sm">Manage Team</a>
              <?php else: ?>
                <a href="student_explore.php?grouping_id=<?= e($ev['Grouping_ID']) ?>" class="btn btn--primary btn--sm">View Post</a>
              <?php endif; ?>

              <?php if ($isCreator): ?>
                <button type="button" class="btn btn--secondary btn--sm" onclick='openCustomEventModal(<?= json_encode($ev, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>)'>Edit Conditions</button>
                <button type="button" class="btn btn--danger-outline btn--sm del-stu-event-btn" data-gid="<?= e($ev['Grouping_ID']) ?>">Delete</button>
              <?php endif; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</div>

<!-- Create / Edit Student Custom Event Modal -->
<div id="custom-event-modal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="ce-modal-title">
  <div class="modal">
    <div class="modal-header">
      <h2 id="ce-modal-title" class="modal-title">Create Custom Event / Competition</h2>
      <button type="button" class="icon-btn" data-close-modal="custom-event-modal" aria-label="Close modal">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
        </svg>
      </button>
    </div>

    <form id="custom-event-form" novalidate>
      <div class="modal-body">
        <div id="ce-alert" class="alert alert--error" role="alert"></div>
        <input type="hidden" id="ce-gid" value="">

        <div class="form-group">
          <label for="ce-title" class="form-label">Event / Competition Title</label>
          <input type="text" id="ce-title" class="form-input" maxlength="150" placeholder="e.g. Varsity Hackathon 2026" required>
        </div>

        <div id="ce-create-only" class="form-grid-2">
          <div class="form-group">
            <label for="ce-team-name" class="form-label">Your Team Name</label>
            <input type="text" id="ce-team-name" class="form-input" maxlength="100" placeholder="e.g. CodeCrafters">
          </div>
          <div class="form-group">
            <label for="ce-post-title" class="form-label">Recruitment Post Title</label>
            <input type="text" id="ce-post-title" class="form-input" maxlength="150" placeholder="e.g. Seeking 2 devs for Hackathon">
          </div>
        </div>

        <div class="form-group">
          <label for="ce-desc" class="form-label">Description</label>
          <textarea id="ce-desc" class="form-textarea" placeholder="Competition details, track, goals..."></textarea>
        </div>

        <div class="form-grid-2">
          <div class="form-group">
            <label for="ce-min" class="form-label">Min Group Size</label>
            <input type="number" id="ce-min" class="form-input" min="1" value="3" required>
          </div>
          <div class="form-group">
            <label for="ce-max" class="form-label">Max Group Size</label>
            <input type="number" id="ce-max" class="form-input" min="1" value="5" required>
          </div>
        </div>

        <div class="form-group">
          <label for="ce-deadline" class="form-label">Optional Deadline</label>
          <input type="datetime-local" id="ce-deadline" class="form-input">
        </div>

        <!-- Gender Rule -->
        <div class="form-group">
          <label class="form-label">Gender Rule</label>
          <div class="radio-row">
            <label class="radio-pill"><input type="radio" name="ce_gender" value="NONE" checked><span>No Restriction</span></label>
            <label class="radio-pill"><input type="radio" name="ce_gender" value="MIXED"><span>Mixed Gender Required</span></label>
            <label class="radio-pill"><input type="radio" name="ce_gender" value="SPECIFIC"><span>Specific Counts</span></label>
          </div>
          <div id="ce-gender-box" class="sub-box" style="margin-top:6px;">
            <div class="form-grid-2">
              <div class="form-group"><label class="form-label">Min Male</label><input type="number" id="ce-min-m" class="form-input" min="0"></div>
              <div class="form-group"><label class="form-label">Max Male</label><input type="number" id="ce-max-m" class="form-input" min="0"></div>
              <div class="form-group"><label class="form-label">Min Female</label><input type="number" id="ce-min-f" class="form-input" min="0"></div>
              <div class="form-group"><label class="form-label">Max Female</label><input type="number" id="ce-max-f" class="form-input" min="0"></div>
            </div>
          </div>
        </div>

        <!-- Nationality Rule -->
        <div class="form-group">
          <label class="form-label">Nationality Rule</label>
          <div class="radio-row">
            <label class="radio-pill"><input type="radio" name="ce_nat" value="NONE" checked><span>No Restriction</span></label>
            <label class="radio-pill"><input type="radio" name="ce_nat" value="MULTI_NATIONAL"><span>Multi-National Required</span></label>
            <label class="radio-pill"><input type="radio" name="ce_nat" value="LIMITS"><span>Local / Foreign Limits</span></label>
          </div>
          <div id="ce-nat-box" class="sub-box" style="margin-top:6px;">
            <div class="form-grid-2">
              <div class="form-group"><label class="form-label">Max Local</label><input type="number" id="ce-max-l" class="form-input" min="0"></div>
              <div class="form-group"><label class="form-label">Max Foreign</label><input type="number" id="ce-max-f-nat" class="form-input" min="0"></div>
            </div>
          </div>
        </div>

        <div id="ce-skills-wrap" class="form-group">
          <label class="form-label">Desired Skills (Reference only)</label>
          <div class="skill-chips">
            <?php foreach ($allSkills as $sk): ?>
              <button type="button" class="skill-chip skill-chip--clickable ce-skill-btn" data-skill-id="<?= e($sk['Skill_ID']) ?>">
                <?= e($sk['SkillName']) ?>
              </button>
            <?php endforeach; ?>
          </div>
        </div>
      </div>

      <div class="modal-footer">
        <button type="button" class="btn btn--secondary" data-close-modal="custom-event-modal">Cancel</button>
        <button type="submit" id="ce-submit-btn" class="btn btn--primary">Create Event &amp; Post</button>
      </div>
    </form>
  </div>
</div>

<?php require __DIR__ . '/includes/student_modals.php'; ?>

<?php
$eventsScript = <<<'HTML'
<script>
(function () {
  const form = document.getElementById('custom-event-form');
  const alertEl = document.getElementById('ce-alert');
  const submitBtn = document.getElementById('ce-submit-btn');
  const gidInput = document.getElementById('ce-gid');
  const createOnly = document.getElementById('ce-create-only');
  const skillsWrap = document.getElementById('ce-skills-wrap');
  const genderBox = document.getElementById('ce-gender-box');
  const natBox = document.getElementById('ce-nat-box');

  document.querySelectorAll('input[name="ce_gender"]').forEach((r) => {
    r.addEventListener('change', () => genderBox.classList.toggle('is-visible', r.value === 'SPECIFIC' && r.checked));
  });
  document.querySelectorAll('input[name="ce_nat"]').forEach((r) => {
    r.addEventListener('change', () => natBox.classList.toggle('is-visible', r.value === 'LIMITS' && r.checked));
  });
  document.querySelectorAll('.ce-skill-btn').forEach((b) => {
    b.addEventListener('click', () => b.classList.toggle('skill-chip--selected'));
  });

  window.openCustomEventModal = function (ev) {
    alertEl.classList.remove('is-visible');
    const isEdit = Boolean(ev && ev.Grouping_ID);
    gidInput.value = isEdit ? ev.Grouping_ID : '';
    document.getElementById('ce-modal-title').textContent = isEdit ? 'Edit Event Conditions' : 'Create Custom Event / Competition';
    createOnly.style.display = isEdit ? 'none' : 'grid';
    skillsWrap.style.display = isEdit ? 'none' : 'flex';
    submitBtn.textContent = isEdit ? 'Save Conditions' : 'Create Event & Post';
    submitBtn.dataset.originalHtml = submitBtn.textContent;

    document.getElementById('ce-title').value = ev ? (ev.Title || '') : '';
    document.getElementById('ce-desc').value = ev ? (ev.Description || '') : '';
    document.getElementById('ce-min').value = ev ? ev.MinGroupSize : 3;
    document.getElementById('ce-max').value = ev ? ev.MaxGroupSize : 5;
    document.getElementById('ce-deadline').value = (ev && ev.Deadline) ? String(ev.Deadline).replace(' ', 'T').slice(0, 16) : '';

    const gRule = ev ? (ev.GenderRule || 'NONE') : 'NONE';
    document.querySelector(`input[name="ce_gender"][value="${gRule}"]`).checked = true;
    genderBox.classList.toggle('is-visible', gRule === 'SPECIFIC');
    document.getElementById('ce-min-m').value = ev ? (ev.MinMale ?? '') : '';
    document.getElementById('ce-max-m').value = ev ? (ev.MaxMale ?? '') : '';
    document.getElementById('ce-min-f').value = ev ? (ev.MinFemale ?? '') : '';
    document.getElementById('ce-max-f').value = ev ? (ev.MaxFemale ?? '') : '';

    const nRule = ev ? (ev.NationalityRule || 'NONE') : 'NONE';
    document.querySelector(`input[name="ce_nat"][value="${nRule}"]`).checked = true;
    natBox.classList.toggle('is-visible', nRule === 'LIMITS');
    document.getElementById('ce-max-l').value = ev ? (ev.MaxLocal ?? '') : '';
    document.getElementById('ce-max-f-nat').value = ev ? (ev.MaxForeign ?? '') : '';

    document.querySelectorAll('.ce-skill-btn').forEach((b) => b.classList.remove('skill-chip--selected'));
    StudentUI.openModal('custom-event-modal');
  };

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    alertEl.classList.remove('is-visible');
    const isEdit = Boolean(gidInput.value);

    const payload = {
      action: isEdit ? 'update' : 'create',
      grouping_id: gidInput.value,
      title: document.getElementById('ce-title').value.trim(),
      team_name: document.getElementById('ce-team-name').value.trim(),
      post_title: document.getElementById('ce-post-title').value.trim(),
      description: document.getElementById('ce-desc').value.trim(),
      min_group_size: document.getElementById('ce-min').value,
      max_group_size: document.getElementById('ce-max').value,
      deadline: document.getElementById('ce-deadline').value,
      gender_rule: document.querySelector('input[name="ce_gender"]:checked')?.value || 'NONE',
      min_male: document.getElementById('ce-min-m').value,
      max_male: document.getElementById('ce-max-m').value,
      min_female: document.getElementById('ce-min-f').value,
      max_female: document.getElementById('ce-max-f').value,
      nationality_rule: document.querySelector('input[name="ce_nat"]:checked')?.value || 'NONE',
      max_local: document.getElementById('ce-max-l').value,
      max_foreign: document.getElementById('ce-max-f-nat').value,
      skill_ids: Array.from(document.querySelectorAll('.ce-skill-btn.skill-chip--selected')).map((b) => b.dataset.skillId),
    };

    const errs = StudentUI.validateGroupingConditions(payload);
    if (errs.length > 0) {
      alertEl.textContent = errs[0];
      alertEl.classList.add('is-visible');
      return;
    }

    UniLinkUI.setButtonState(submitBtn, 'loading', isEdit ? 'Saving...' : 'Creating...');
    try {
      const data = await UniLinkUI.apiPost('api/student/student_event.php', payload);
      if (!data.success) {
        UniLinkUI.setButtonState(submitBtn, 'idle');
        alertEl.textContent = data.message || 'Unable to save event.';
        alertEl.classList.add('is-visible');
        return;
      }
      UniLinkUI.setButtonState(submitBtn, 'success', isEdit ? 'Saved' : 'Created');
      await UniLinkUI.wait(650);
      window.location.reload();
    } catch (err) {
      UniLinkUI.setButtonState(submitBtn, 'idle');
      alertEl.textContent = 'Network error.';
      alertEl.classList.add('is-visible');
    }
  });

  document.querySelectorAll('.del-stu-event-btn').forEach((btn) => {
    btn.addEventListener('click', async () => {
      if (!window.confirm('Delete this custom event and all its team/post records?')) return;
      UniLinkUI.setButtonState(btn, 'loading', 'Deleting...');
      const data = await UniLinkUI.apiPost('api/student/student_event.php', {
        action: 'delete',
        grouping_id: btn.dataset.gid,
      });
      if (!data.success) {
        UniLinkUI.setButtonState(btn, 'idle');
        StudentUI.showToast(data.message || 'Failed to delete event.', 'error');
        return;
      }
      UniLinkUI.setButtonState(btn, 'success', 'Deleted');
      await UniLinkUI.wait(600);
      window.location.reload();
    });
  });
})();
</script>
HTML;

render_student_footer($eventsScript);
