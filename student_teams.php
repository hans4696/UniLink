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
$allGroupings = array_merge($groupingsData['course'], $groupingsData['event']);

$officialTeams = [];
$postLookupStmt = $conn->prepare("SELECT Post_ID, PostStatus FROM RECRUITMENT_POST WHERE Team_ID = ? ORDER BY CreatedAt DESC LIMIT 1");

foreach ($allGroupings as $gp) {
    if ($gp['MyTeam']) {
        $team = $gp['MyTeam'];
        $team['Grouping'] = $gp;

        foreach ($team['Members'] as &$mem) {
            $mem['Skills'] = array_column(get_student_skills($conn, (string) $mem['Student_ID']), 'SkillName');
        }
        unset($mem);

        $postLookupStmt->bind_param('s', $team['Team_ID']);
        $postLookupStmt->execute();
        $latestPost = $postLookupStmt->get_result()->fetch_assoc();
        $team['LatestPost'] = $latestPost ?: null;

        $officialTeams[] = $team;
    }
}
$postLookupStmt->close();

// Personal Groups (private self-reference)
$pgStmt = $conn->prepare("SELECT * FROM PERSONAL_GROUP WHERE Student_ID = ? ORDER BY CreatedAt DESC");
$pgStmt->bind_param('s', $studentId);
$pgStmt->execute();
$personalGroups = $pgStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$pgStmt->close();

$activeTab = ($_GET['tab'] ?? 'official') === 'personal' ? 'personal' : 'official';

render_student_header([
    'title'       => 'My Teams',
    'activeNav'   => 'teams',
    'student'     => $student,
    'activeTerm'  => $activeTerm,
    'unreadCount' => $unreadCount,
]);
?>

<div class="page-header">
  <div>
    <h1 class="page-title">My Teams</h1>
    <p class="page-subtitle">Manage your official course/event teams and private personal groups.</p>
  </div>

  <div class="tabs-bar" data-tab-group="teams-main">
    <button type="button" class="tab-btn <?= $activeTab === 'official' ? 'is-active' : '' ?>" data-tab-target="official">
      Official Teams (<?= count($officialTeams) ?>)
    </button>
    <button type="button" class="tab-btn <?= $activeTab === 'personal' ? 'is-active' : '' ?>" data-tab-target="personal">
      Personal Groups (<?= count($personalGroups) ?>)
    </button>
  </div>
</div>

<!-- TAB 1: Official Teams -->
<div class="tab-panel <?= $activeTab === 'official' ? 'is-active' : '' ?>" data-tab-panel="teams-main" data-tab-name="official">
  <?php if (count($officialTeams) === 0): ?>
    <div class="card empty-state">
      You are not in any official teams for this semester yet. Browse open teams on <a href="student_explore.php" class="btn btn--ghost">Explore</a> or create one from your <a href="student_dashboard.php" class="btn btn--ghost">Dashboard</a>.
    </div>
  <?php else: ?>
    <div style="display:flex;flex-direction:column;gap:20px;">
      <?php foreach ($officialTeams as $team): ?>
        <?php
          $gp        = $team['Grouping'];
          $ev        = $team['Evaluation'];
          $ls        = $gp['LockStatus'];
          $isLeader  = ($team['LeaderStudent_ID'] === $studentId);
          $meAssignedByLecturer = ((int) ($team['AssignedByLecturer'] ?? 0) === 1);

          $allLecturerAssigned = count($team['Members']) > 0;
          foreach ($team['Members'] as $m) {
              if ((int) $m['AssignedByLecturer'] !== 1) {
                  $allLecturerAssigned = false;
                  break;
              }
          }

          $barClass = $ev['status'] === 'valid'
              ? 'progress-fill--green'
              : ($ev['status'] === 'warning' ? 'progress-fill--red' : '');

          $courseBadge = $gp['GroupingType'] === 'COURSE'
              ? ($gp['CourseCode'] . ' · ' . ($gp['OccNames'] ?? ''))
              : ('Event · ' . format_event_audience_label($gp));
        ?>
        <article class="card">
          <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:14px;flex-wrap:wrap;margin-bottom:14px;">
            <div>
              <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:6px;">
                <span class="badge badge--blue"><?= e($courseBadge) ?></span>
                <span class="badge <?= e($ls['badgeClass']) ?>"><?= e($ls['label']) ?></span>
                <?php if ($isLeader): ?>
                  <span class="badge badge--indigo">You are Team Leader</span>
                <?php endif; ?>
              </div>
              <h2 class="card-title" style="font-size:18px;"><?= e($team['TeamName']) ?> — <span style="font-weight:500;color:var(--text-secondary);"><?= e($gp['Title']) ?></span></h2>
            </div>

            <div class="table-actions">
              <?php if ($isLeader && !$ls['isLocked'] && $ev['currentCount'] < $ev['maxSize']): ?>
                <?php if ($team['LatestPost'] && $team['LatestPost']['PostStatus'] !== 'OPEN'): ?>
                  <button type="button" class="btn btn--primary btn--sm team-republish-btn" data-post-id="<?= e($team['LatestPost']['Post_ID']) ?>">
                    Re-publish Post
                  </button>
                <?php endif; ?>
              <?php endif; ?>

              <?php if (!$ls['isLocked']): ?>
                <?php if ($meAssignedByLecturer): ?>
                  <button type="button" class="btn btn--secondary btn--sm" disabled title="Assigned by lecturer — cannot leave without lecturer permission">
                    Leave Team (Locked)
                  </button>
                <?php else: ?>
                  <button type="button" class="btn btn--danger-outline btn--sm leave-team-btn" data-team-id="<?= e($team['Team_ID']) ?>" data-team-name="<?= e($team['TeamName']) ?>">
                    Leave Team
                  </button>
                <?php endif; ?>
              <?php endif; ?>
            </div>
          </div>

          <!-- Progress Bar + Condition Pills -->
          <div style="margin-bottom:14px;">
            <div style="display:flex;justify-content:space-between;font-size:12.5px;color:var(--text-secondary);margin-bottom:6px;">
              <span>Team Formation Progress</span>
              <strong><?= $ev['currentCount'] ?> / <?= $ev['maxSize'] ?> members</strong>
            </div>
            <div class="progress-track" style="margin-bottom:10px;">
              <div class="progress-fill <?= $barClass ?>" style="width:<?= $ev['progressPercent'] ?>%;"></div>
            </div>
            <div class="check-pills">
              <?php foreach ($ev['checks'] as $chk): ?>
                <?php
                  $cls  = $chk['severity'] === 'ok' ? 'check-pill--ok' : ($chk['severity'] === 'error' ? 'check-pill--error' : 'check-pill--pending');
                  $icon = $chk['met'] ? '✓' : ($chk['severity'] === 'error' ? '⚠' : '✗');
                ?>
                <span class="check-pill <?= $cls ?>"><?= $icon ?> <?= e($chk['label']) ?></span>
              <?php endforeach; ?>
            </div>
          </div>

          <!-- Rule-Change Warning Banner -->
          <?php if (count($ev['warnings']) > 0): ?>
            <div class="rule-alert-banner <?= $ev['hasHardViolation'] ? 'rule-alert-banner--danger' : '' ?>" style="margin-bottom:14px;">
              <?php if ($ev['isOverMax'] && $allLecturerAssigned): ?>
                <strong>Lecturer-Assigned Limit Notice:</strong> Team exceeds limit with lecturer-assigned members; please contact your lecturer to adjust.
              <?php else: ?>
                <strong>Condition Notice:</strong> <?= e(implode(' · ', $ev['warnings'])) ?>
              <?php endif; ?>
            </div>
          <?php endif; ?>

          <!-- Private Group Chat Card (Members-Only) -->
          <div class="chat-box" style="margin-bottom:16px;">
            <div class="chat-box-head">
              <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                <strong style="font-size:13.5px;">Private Team Chat</strong>
                <?php if (!empty($team['ChatPlatform'])): ?>
                  <span class="badge badge--green"><?= e($team['ChatPlatform']) ?></span>
                <?php else: ?>
                  <span class="badge badge--slate">Not set yet</span>
                <?php endif; ?>
              </div>

              <div class="table-actions">
                <?php if (!empty($team['ChatLink'])): ?>
                  <a href="<?= e($team['ChatLink']) ?>" target="_blank" rel="noopener noreferrer" class="btn btn--primary btn--sm">Join Group</a>
                  <button type="button" class="btn btn--secondary btn--sm copy-chat-btn" data-link="<?= e($team['ChatLink']) ?>">Copy Link</button>
                <?php endif; ?>
                <?php if ($isLeader): ?>
                  <button
                    type="button"
                    class="btn btn--secondary btn--sm"
                    onclick='openChatModal(<?= json_encode([
                        "team_id"       => $team["Team_ID"],
                        "chat_platform" => $team["ChatPlatform"] ?? "",
                        "chat_link"     => $team["ChatLink"] ?? "",
                        "team_note"     => $team["TeamNote"] ?? "",
                    ], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>)'
                  >
                    Edit Group Chat
                  </button>
                <?php endif; ?>
              </div>
            </div>

            <?php if (!empty($team['ChatLink'])): ?>
              <div style="font-size:12.5px;color:var(--text-secondary);word-break:break-all;">
                Link: <?= e($team['ChatLink']) ?>
              </div>
            <?php endif; ?>
            <?php if (!empty($team['TeamNote'])): ?>
              <div style="font-size:13px;color:var(--text-primary);"><?= nl2br(e($team['TeamNote'])) ?></div>
            <?php endif; ?>
          </div>

          <!-- Leader Invite by Matric Number -->
          <?php if ($isLeader && !$ls['isLocked'] && $ev['currentCount'] < $ev['maxSize']): ?>
            <form class="invite-matric-form" data-team-id="<?= e($team['Team_ID']) ?>" style="margin-bottom:16px;">
              <label class="form-label" style="display:block;margin-bottom:6px;">Invite Classmate by Matric Number</label>
              <div style="display:flex;gap:8px;flex-wrap:wrap;">
                <input type="text" class="form-input invite-matric-input" placeholder="e.g. U2104444" style="max-width:260px;" required>
                <button type="submit" class="btn btn--primary btn--sm invite-matric-btn" style="height:40px;padding:0 16px;">+ Invite by Matric No.</button>
              </div>
              <p class="field-error invite-matric-err"></p>
            </form>
          <?php endif; ?>

          <!-- Member Roster -->
          <div class="member-list">
            <?php foreach ($team['Members'] as $m): ?>
              <div class="member-row" style="flex-direction:row;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;">
                <div>
                  <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                    <a href="student_view_profile.php?student_id=<?= e($m['Student_ID']) ?>" class="member-name" style="color:var(--accent);text-decoration:none;">
                      <?= e($m['StudentName']) ?>
                    </a>
                    <?php if ((int) $m['IsLeader'] === 1): ?>
                      <span class="badge badge--blue">Leader</span>
                    <?php endif; ?>
                    <?php if ((int) $m['AssignedByLecturer'] === 1): ?>
                      <span class="badge badge--slate">🔒 Lecturer Assigned</span>
                    <?php endif; ?>
                    <?php if (!empty($m['RoleName'])): ?>
                      <span class="badge badge--slate"><?= e($m['RoleName']) ?></span>
                    <?php endif; ?>
                  </div>
                  <div class="member-sub">
                    <?= e($m['MatricNumber']) ?> · <?= e($m['OccName'] ?? '-') ?> · <?= e($m['Gender']) ?> · <?= e($m['Nationality']) ?>
                  </div>
                  <?php if (count($m['Skills']) > 0): ?>
                    <div class="skill-chips" style="margin-top:6px;">
                      <?php foreach ($m['Skills'] as $sk): ?>
                        <span class="skill-chip"><?= e($sk) ?></span>
                      <?php endforeach; ?>
                    </div>
                  <?php endif; ?>
                </div>

                <?php if ($isLeader && !$ls['isLocked'] && $m['Student_ID'] !== $studentId): ?>
                  <div>
                    <?php if ((int) $m['AssignedByLecturer'] === 1): ?>
                      <button type="button" class="btn btn--secondary btn--sm" disabled title="Assigned by lecturer — cannot be removed">
                        Remove
                      </button>
                    <?php else: ?>
                      <button
                        type="button"
                        class="btn btn--danger-outline btn--sm leader-remove-btn"
                        data-team-id="<?= e($team['Team_ID']) ?>"
                        data-student-id="<?= e($m['Student_ID']) ?>"
                        data-student-name="<?= e($m['StudentName']) ?>"
                      >
                        Remove
                      </button>
                    <?php endif; ?>
                  </div>
                <?php endif; ?>
              </div>
            <?php endforeach; ?>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</div>

<!-- TAB 2: Personal Groups (Private Self-Reference) -->
<div class="tab-panel <?= $activeTab === 'personal' ? 'is-active' : '' ?>" data-tab-panel="teams-main" data-tab-name="personal">
  <div class="card">
    <div class="card-header">
      <div>
        <h2 class="card-title">Personal Groups (Private Self-Reference)</h2>
        <p class="card-subtitle">Completely private to you — never visible to lecturers or classmates and never sends notifications.</p>
      </div>
      <button type="button" class="btn btn--primary btn--sm" onclick="openPersonalGroupModal()">+ Add Personal Group</button>
    </div>

    <?php if (count($personalGroups) === 0): ?>
      <div class="empty-state">No personal groups saved yet. Use this space for study buddies, FYP circles, or social groups!</div>
    <?php else: ?>
      <div class="grouping-list">
        <?php foreach ($personalGroups as $pg): ?>
          <div class="grouping-row-card">
            <div style="flex:1;min-width:240px;">
              <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-bottom:4px;">
                <?php if (!empty($pg['Category'])): ?>
                  <span class="badge badge--blue"><?= e($pg['Category']) ?></span>
                <?php endif; ?>
                <?php if (!empty($pg['ChatPlatform'])): ?>
                  <span class="badge badge--green"><?= e($pg['ChatPlatform']) ?></span>
                <?php endif; ?>
              </div>
              <h3 style="margin:4px 0;font-size:15.5px;font-weight:600;"><?= e($pg['GroupName']) ?></h3>
              <div style="font-size:13px;color:var(--text-secondary);margin-bottom:4px;">
                Members: <strong><?= e($pg['MemberNames']) ?></strong>
              </div>
              <?php if (!empty($pg['ChatLink'])): ?>
                <div style="font-size:12.5px;margin-bottom:4px;">
                  <a href="<?= e($pg['ChatLink']) ?>" target="_blank" rel="noopener noreferrer" style="color:var(--accent);"><?= e($pg['ChatLink']) ?></a>
                </div>
              <?php endif; ?>
              <?php if (!empty($pg['Notes'])): ?>
                <div style="font-size:12.5px;color:var(--text-secondary);"><?= nl2br(e($pg['Notes'])) ?></div>
              <?php endif; ?>
            </div>

            <div class="table-actions">
              <button type="button" class="btn btn--secondary btn--sm" onclick='openPersonalGroupModal(<?= json_encode($pg, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>)'>Edit</button>
              <button type="button" class="btn btn--danger-outline btn--sm pg-delete-btn" data-pg-id="<?= e($pg['PersonalGroup_ID']) ?>">Delete</button>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</div>

<!-- Edit Group Chat Modal -->
<div id="edit-chat-modal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="chat-modal-title">
  <div class="modal modal--sm">
    <div class="modal-header">
      <h2 id="chat-modal-title" class="modal-title">Edit Group Chat</h2>
      <button type="button" class="icon-btn" data-close-modal="edit-chat-modal" aria-label="Close modal">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
        </svg>
      </button>
    </div>

    <form id="edit-chat-form" novalidate>
      <div class="modal-body">
        <div id="chat-alert" class="alert alert--error" role="alert"></div>
        <input type="hidden" id="chat-team-id" value="">

        <div class="form-group">
          <label for="chat-platform" class="form-label">Platform</label>
          <select id="chat-platform" class="form-select">
            <option value="">Select platform</option>
            <option value="WhatsApp">WhatsApp</option>
            <option value="Telegram">Telegram</option>
            <option value="WeChat">WeChat</option>
            <option value="Discord">Discord</option>
            <option value="Other">Other</option>
          </select>
        </div>

        <div class="form-group">
          <label for="chat-link" class="form-label">Invite Link</label>
          <input type="url" id="chat-link" class="form-input" placeholder="https://chat.whatsapp.com/...">
        </div>

        <div class="form-group">
          <label for="chat-note" class="form-label">Team Note <span style="color:var(--text-muted);font-weight:400;">(Optional)</span></label>
          <textarea id="chat-note" class="form-textarea" placeholder="Weekly standup timing, repo link, etc."></textarea>
        </div>
      </div>

      <div class="modal-footer">
        <button type="button" class="btn btn--secondary" data-close-modal="edit-chat-modal">Cancel</button>
        <button type="submit" id="chat-submit-btn" class="btn btn--primary">Save Chat Link</button>
      </div>
    </form>
  </div>
</div>

<!-- Personal Group Modal -->
<div id="personal-group-modal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="pg-modal-title">
  <div class="modal modal--sm">
    <div class="modal-header">
      <h2 id="pg-modal-title" class="modal-title">Personal Group</h2>
      <button type="button" class="icon-btn" data-close-modal="personal-group-modal" aria-label="Close modal">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
        </svg>
      </button>
    </div>

    <form id="personal-group-form" novalidate>
      <div class="modal-body">
        <div id="pg-alert" class="alert alert--error" role="alert"></div>
        <input type="hidden" id="pg-id" value="">

        <div class="form-group">
          <label for="pg-name" class="form-label">Group Name</label>
          <input type="text" id="pg-name" class="form-input" maxlength="150" placeholder="e.g. Lunch Squad / Study Circle" required>
        </div>

        <div class="form-group">
          <label for="pg-category" class="form-label">Category <span style="color:var(--text-muted);font-weight:400;">(Optional)</span></label>
          <input type="text" id="pg-category" class="form-input" maxlength="60" placeholder="e.g. Social, Study, Side Project">
        </div>

        <div class="form-group">
          <label class="form-label">Member Names</label>
          <div style="display:flex;gap:8px;">
            <input type="text" id="pg-member-input" class="form-input" placeholder="Type name & click Add (or Enter)">
            <button type="button" id="pg-add-member-btn" class="btn btn--secondary">Add</button>
          </div>
          <div id="pg-members-chips" class="skill-chips" style="margin-top:6px;"></div>
        </div>

        <div class="form-grid-2">
          <div class="form-group">
            <label for="pg-platform" class="form-label">Chat Platform</label>
            <select id="pg-platform" class="form-select">
              <option value="">None</option>
              <option value="WhatsApp">WhatsApp</option>
              <option value="Telegram">Telegram</option>
              <option value="WeChat">WeChat</option>
              <option value="Discord">Discord</option>
              <option value="Other">Other</option>
            </select>
          </div>
          <div class="form-group">
            <label for="pg-link" class="form-label">Chat Link</label>
            <input type="url" id="pg-link" class="form-input" placeholder="https://...">
          </div>
        </div>

        <div class="form-group">
          <label for="pg-notes" class="form-label">Notes</label>
          <textarea id="pg-notes" class="form-textarea" placeholder="Private reminders..."></textarea>
        </div>
      </div>

      <div class="modal-footer">
        <button type="button" class="btn btn--secondary" data-close-modal="personal-group-modal">Cancel</button>
        <button type="submit" id="pg-submit-btn" class="btn btn--primary">Save Personal Group</button>
      </div>
    </form>
  </div>
</div>

<?php
$teamsScript = <<<'HTML'
<script>
(function () {
  // Copy chat link
  document.querySelectorAll('.copy-chat-btn').forEach((btn) => {
    btn.addEventListener('click', async () => {
      try {
        await navigator.clipboard.writeText(btn.dataset.link || '');
        StudentUI.showToast('Group chat link copied to clipboard.', 'success');
      } catch (_) {
        StudentUI.showToast('Copy failed — please copy the link manually.', 'warning');
      }
    });
  });

  // Edit Group Chat Modal
  const chatForm = document.getElementById('edit-chat-form');
  const chatAlert = document.getElementById('chat-alert');
  const chatBtn = document.getElementById('chat-submit-btn');

  window.openChatModal = function (data) {
    chatAlert.classList.remove('is-visible');
    document.getElementById('chat-team-id').value = data.team_id || '';
    document.getElementById('chat-platform').value = data.chat_platform || '';
    document.getElementById('chat-link').value = data.chat_link || '';
    document.getElementById('chat-note').value = data.team_note || '';
    UniLinkUI.setButtonState(chatBtn, 'idle', 'Save Chat Link');
    StudentUI.openModal('edit-chat-modal');
  };

  chatForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    chatAlert.classList.remove('is-visible');
    UniLinkUI.setButtonState(chatBtn, 'loading', 'Saving...');
    try {
      const data = await UniLinkUI.apiPost('api/student/team_actions.php', {
        action: 'update_chat',
        team_id: document.getElementById('chat-team-id').value,
        chat_platform: document.getElementById('chat-platform').value,
        chat_link: document.getElementById('chat-link').value.trim(),
        team_note: document.getElementById('chat-note').value.trim(),
      });
      if (!data.success) {
        UniLinkUI.setButtonState(chatBtn, 'idle');
        chatAlert.textContent = data.message || 'Unable to save chat details.';
        chatAlert.classList.add('is-visible');
        return;
      }
      UniLinkUI.setButtonState(chatBtn, 'success', 'Saved');
      await UniLinkUI.wait(650);
      window.location.reload();
    } catch (err) {
      UniLinkUI.setButtonState(chatBtn, 'idle');
      chatAlert.textContent = 'Network error. Please try again.';
      chatAlert.classList.add('is-visible');
    }
  });

  // Invite by Matric Number
  document.querySelectorAll('.invite-matric-form').forEach((form) => {
    const input = form.querySelector('.invite-matric-input');
    const btn = form.querySelector('.invite-matric-btn');
    const errEl = form.querySelector('.invite-matric-err');

    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      errEl.textContent = '';
      errEl.classList.remove('is-visible');
      const matric = input.value.trim();
      if (!matric) return;

      UniLinkUI.setButtonState(btn, 'loading', 'Inviting...');
      try {
        const data = await UniLinkUI.apiPost('api/student/team_invitation.php', {
          action: 'send',
          team_id: form.dataset.teamId,
          matric_number: matric,
        });
        if (!data.success) {
          UniLinkUI.setButtonState(btn, 'idle', '+ Invite by Matric No.');
          errEl.textContent = data.message || 'Unable to send invitation.';
          errEl.classList.add('is-visible');
          return;
        }
        UniLinkUI.setButtonState(btn, 'success', 'Invited');
        StudentUI.showToast(data.message || 'Invitation sent!', 'success');
        input.value = '';
        await UniLinkUI.wait(800);
        UniLinkUI.setButtonState(btn, 'idle', '+ Invite by Matric No.');
      } catch (err) {
        UniLinkUI.setButtonState(btn, 'idle', '+ Invite by Matric No.');
        errEl.textContent = 'Network error. Please try again.';
        errEl.classList.add('is-visible');
      }
    });
  });

  // Leader Remove Member
  document.querySelectorAll('.leader-remove-btn').forEach((btn) => {
    btn.addEventListener('click', async () => {
      if (!window.confirm('Remove ' + (btn.dataset.studentName || 'this member') + ' from the team?')) return;
      UniLinkUI.setButtonState(btn, 'loading', 'Removing...');
      try {
        const data = await UniLinkUI.apiPost('api/student/team_actions.php', {
          action: 'remove_member',
          team_id: btn.dataset.teamId,
          student_id: btn.dataset.studentId,
        });
        if (!data.success) {
          UniLinkUI.setButtonState(btn, 'idle');
          StudentUI.showToast(data.message || 'Unable to remove member.', 'error');
          return;
        }
        UniLinkUI.setButtonState(btn, 'success', 'Removed');
        await UniLinkUI.wait(650);
        window.location.reload();
      } catch (err) {
        UniLinkUI.setButtonState(btn, 'idle');
        StudentUI.showToast('Network error.', 'error');
      }
    });
  });

  // Leave Team
  document.querySelectorAll('.leave-team-btn').forEach((btn) => {
    btn.addEventListener('click', async () => {
      if (!window.confirm('Are you sure you want to leave "' + (btn.dataset.teamName || 'this team') + '"?')) return;
      UniLinkUI.setButtonState(btn, 'loading', 'Leaving...');
      try {
        const data = await UniLinkUI.apiPost('api/student/team_actions.php', {
          action: 'leave_team',
          team_id: btn.dataset.teamId,
        });
        if (!data.success) {
          UniLinkUI.setButtonState(btn, 'idle');
          StudentUI.showToast(data.message || 'Unable to leave team.', 'error');
          return;
        }
        UniLinkUI.setButtonState(btn, 'success', 'Left Team');
        await UniLinkUI.wait(650);
        window.location.reload();
      } catch (err) {
        UniLinkUI.setButtonState(btn, 'idle');
        StudentUI.showToast('Network error.', 'error');
      }
    });
  });

  // Re-publish Post shortcut
  document.querySelectorAll('.team-republish-btn').forEach((btn) => {
    btn.addEventListener('click', async () => {
      UniLinkUI.setButtonState(btn, 'loading', 'Re-publishing...');
      try {
        const data = await UniLinkUI.apiPost('api/student/manage_post.php', {
          action: 'republish',
          post_id: btn.dataset.postId,
        });
        if (!data.success) {
          UniLinkUI.setButtonState(btn, 'idle');
          StudentUI.showToast(data.message || 'Unable to re-publish.', 'error');
          return;
        }
        UniLinkUI.setButtonState(btn, 'success', 'Published');
        await UniLinkUI.wait(650);
        window.location.reload();
      } catch (err) {
        UniLinkUI.setButtonState(btn, 'idle');
        StudentUI.showToast('Network error.', 'error');
      }
    });
  });

  // Personal Groups CRUD
  let pgMembers = [];
  const pgChips = document.getElementById('pg-members-chips');
  const pgMemberInput = document.getElementById('pg-member-input');
  const pgAddMemberBtn = document.getElementById('pg-add-member-btn');
  const pgForm = document.getElementById('personal-group-form');
  const pgAlert = document.getElementById('pg-alert');
  const pgSubmitBtn = document.getElementById('pg-submit-btn');

  function renderPgMembers() {
    pgChips.innerHTML = pgMembers.map((name, idx) =>
      '<span class="skill-chip skill-chip--selected">' +
      UniLinkUI.escapeHtml(name) +
      ' <button type="button" data-idx="' + idx + '" style="border:none;background:none;color:inherit;cursor:pointer;font-weight:700;padding:0 2px;">&times;</button>' +
      '</span>'
    ).join('');
    pgChips.querySelectorAll('button[data-idx]').forEach((b) => {
      b.addEventListener('click', () => {
        pgMembers.splice(Number(b.dataset.idx), 1);
        renderPgMembers();
      });
    });
  }

  function addPgMember() {
    const val = pgMemberInput.value.trim();
    if (!val) return;
    pgMembers.push(val);
    pgMemberInput.value = '';
    renderPgMembers();
  }

  pgAddMemberBtn.addEventListener('click', addPgMember);
  pgMemberInput.addEventListener('keydown', (e) => {
    if (e.key === 'Enter') {
      e.preventDefault();
      addPgMember();
    }
  });

  window.openPersonalGroupModal = function (pg) {
    pgAlert.classList.remove('is-visible');
    document.getElementById('pg-id').value = pg ? pg.PersonalGroup_ID : '';
    document.getElementById('pg-modal-title').textContent = pg ? 'Edit Personal Group' : 'Add Personal Group';
    document.getElementById('pg-name').value = pg ? pg.GroupName : '';
    document.getElementById('pg-category').value = pg ? (pg.Category || '') : '';
    document.getElementById('pg-platform').value = pg ? (pg.ChatPlatform || '') : '';
    document.getElementById('pg-link').value = pg ? (pg.ChatLink || '') : '';
    document.getElementById('pg-notes').value = pg ? (pg.Notes || '') : '';
    pgMembers = pg && pg.MemberNames ? pg.MemberNames.split(',').map((s) => s.trim()).filter(Boolean) : [];
    renderPgMembers();
    UniLinkUI.setButtonState(pgSubmitBtn, 'idle', 'Save Personal Group');
    StudentUI.openModal('personal-group-modal');
  };

  pgForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    pgAlert.classList.remove('is-visible');
    if (pgMemberInput.value.trim()) addPgMember();

    const pgId = document.getElementById('pg-id').value;
    UniLinkUI.setButtonState(pgSubmitBtn, 'loading', 'Saving...');
    try {
      const data = await UniLinkUI.apiPost('api/student/personal_group.php', {
        action: pgId ? 'update' : 'create',
        personal_group_id: pgId,
        group_name: document.getElementById('pg-name').value.trim(),
        category: document.getElementById('pg-category').value.trim(),
        member_names: pgMembers.join(', '),
        chat_platform: document.getElementById('pg-platform').value,
        chat_link: document.getElementById('pg-link').value.trim(),
        notes: document.getElementById('pg-notes').value.trim(),
      });
      if (!data.success) {
        UniLinkUI.setButtonState(pgSubmitBtn, 'idle');
        pgAlert.textContent = data.message || 'Unable to save personal group.';
        pgAlert.classList.add('is-visible');
        return;
      }
      UniLinkUI.setButtonState(pgSubmitBtn, 'success', 'Saved');
      await UniLinkUI.wait(650);
      window.location.href = 'student_teams.php?tab=personal';
    } catch (err) {
      UniLinkUI.setButtonState(pgSubmitBtn, 'idle');
      pgAlert.textContent = 'Network error.';
      pgAlert.classList.add('is-visible');
    }
  });

  document.querySelectorAll('.pg-delete-btn').forEach((btn) => {
    btn.addEventListener('click', async () => {
      if (!window.confirm('Delete this personal group?')) return;
      UniLinkUI.setButtonState(btn, 'loading', 'Deleting...');
      const data = await UniLinkUI.apiPost('api/student/personal_group.php', {
        action: 'delete',
        personal_group_id: btn.dataset.pgId,
      });
      if (!data.success) {
        UniLinkUI.setButtonState(btn, 'idle');
        StudentUI.showToast(data.message || 'Failed to delete.', 'error');
        return;
      }
      UniLinkUI.setButtonState(btn, 'success', 'Deleted');
      await UniLinkUI.wait(550);
      window.location.href = 'student_teams.php?tab=personal';
    });
  });
})();
</script>
HTML;

render_student_footer($teamsScript);
