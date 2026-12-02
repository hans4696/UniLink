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

$allSkills = get_all_skills($conn);

// Section A: My Posts (owned by student OR led by student)
$postsStmt = $conn->prepare("
    SELECT
        rp.*,
        t.TeamName,
        t.LeaderStudent_ID,
        t.TeamStatus,
        gp.GroupingType,
        gp.Title AS GroupingTitle,
        gp.MaxGroupSize,
        gp.Deadline,
        gp.LockOverride,
        gp.CreatedByStudent_ID,
        c.CourseCode
    FROM RECRUITMENT_POST rp
    INNER JOIN TEAM t ON t.Team_ID = rp.Team_ID
    INNER JOIN GROUPING_PROJECT gp ON gp.Grouping_ID = rp.Grouping_ID
    LEFT JOIN COURSE c ON c.Course_ID = gp.Course_ID
    WHERE rp.Student_ID = ? OR t.LeaderStudent_ID = ?
    ORDER BY rp.CreatedAt DESC
");
$postsStmt->bind_param('ss', $studentId, $studentId);
$postsStmt->execute();
$myPosts = $postsStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$postsStmt->close();

$activePosts = [];
$closedPosts = [];
$psStmt = $conn->prepare("SELECT Skill_ID FROM RECRUITMENT_POST_SKILL WHERE Post_ID = ?");
$mcStmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM TEAM_MEMBER WHERE Team_ID = ?");

foreach ($myPosts as &$mp) {
    $psStmt->bind_param('s', $mp['Post_ID']);
    $psStmt->execute();
    $mp['SkillIds'] = array_column($psStmt->get_result()->fetch_all(MYSQLI_ASSOC), 'Skill_ID');

    $mcStmt->bind_param('s', $mp['Team_ID']);
    $mcStmt->execute();
    $mp['MemberCount'] = (int) ($mcStmt->get_result()->fetch_assoc()['cnt'] ?? 0);

    $gpObj = get_grouping_by_id($conn, (string) $mp['Grouping_ID']);
    $mp['LockStatus'] = $gpObj ? compute_effective_lock_status($gpObj) : ['isLocked' => false];

    if ($mp['PostStatus'] === 'OPEN') {
        $activePosts[] = $mp;
    } else {
        $closedPosts[] = $mp;
    }
}
unset($mp);
$psStmt->close();
$mcStmt->close();

// Section B: Incoming Applicants
$incStmt = $conn->prepare("
    SELECT
        a.*,
        rp.Title AS PostTitle,
        t.Team_ID,
        t.TeamName,
        gp.Title AS GroupingTitle,
        c.CourseCode,
        s.StudentName AS ApplicantName,
        s.MatricNumber AS ApplicantMatric,
        s.Gender AS ApplicantGender,
        s.Nationality AS ApplicantNationality,
        acc.PhoneNo AS ApplicantPhone,
        acc.Email AS ApplicantEmail
    FROM APPLICATION a
    INNER JOIN RECRUITMENT_POST rp ON rp.Post_ID = a.Post_ID
    INNER JOIN TEAM t ON t.Team_ID = rp.Team_ID
    INNER JOIN GROUPING_PROJECT gp ON gp.Grouping_ID = a.Grouping_ID
    LEFT JOIN COURSE c ON c.Course_ID = gp.Course_ID
    INNER JOIN STUDENT s ON s.Student_ID = a.Student_ID
    INNER JOIN ACCOUNT acc ON acc.Account_ID = s.Account_ID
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
        ? get_applicant_fulfillment_badges($gpObj, $mem, ['Gender' => $ia['ApplicantGender'], 'Nationality' => $ia['ApplicantNationality']])
        : [];
}
unset($ia);

// Section C: Outgoing Applications + Received Invitations
$outStmt = $conn->prepare("
    SELECT a.*, rp.Title AS PostTitle, t.TeamName, gp.Title AS GroupingTitle, c.CourseCode
    FROM APPLICATION a
    INNER JOIN RECRUITMENT_POST rp ON rp.Post_ID = a.Post_ID
    INNER JOIN TEAM t ON t.Team_ID = rp.Team_ID
    INNER JOIN GROUPING_PROJECT gp ON gp.Grouping_ID = a.Grouping_ID
    LEFT JOIN COURSE c ON c.Course_ID = gp.Course_ID
    WHERE a.Student_ID = ?
    ORDER BY a.AppliedAt DESC
");
$outStmt->bind_param('s', $studentId);
$outStmt->execute();
$outgoingApps = $outStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$outStmt->close();

$invStmt = $conn->prepare("
    SELECT ti.*, t.TeamName, gp.Title AS GroupingTitle, c.CourseCode, invBy.StudentName AS InviterName
    FROM TEAM_INVITATION ti
    INNER JOIN TEAM t ON t.Team_ID = ti.Team_ID
    INNER JOIN GROUPING_PROJECT gp ON gp.Grouping_ID = ti.Grouping_ID
    LEFT JOIN COURSE c ON c.Course_ID = gp.Course_ID
    INNER JOIN STUDENT invBy ON invBy.Student_ID = ti.InvitedByStudent_ID
    WHERE ti.InvitedStudent_ID = ?
    ORDER BY ti.CreatedAt DESC
");
$invStmt->bind_param('s', $studentId);
$invStmt->execute();
$receivedInvites = $invStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$invStmt->close();

render_student_header([
    'title'       => 'My Posts & Applications',
    'activeNav'   => 'applications',
    'student'     => $student,
    'activeTerm'  => $activeTerm,
    'unreadCount' => $unreadCount,
]);
?>

<div class="page-header">
  <div>
    <h1 class="page-title">My Posts &amp; Applications</h1>
    <p class="page-subtitle">Manage your recruitment posts, review incoming applicants, and track invitations.</p>
  </div>
  <a href="student_dashboard.php?action=create_post" class="btn btn--primary js-create-post-trigger">+ Create New Post</a>
</div>

<!-- Section A: My Posts (Active | Closed / History) -->
<section class="card" style="margin-bottom:20px;">
  <div class="card-header" style="flex-wrap:wrap;">
    <div>
      <h2 class="card-title">My Recruitment Posts</h2>
      <p class="card-subtitle">Edit details, close posts, or re-publish when a slot opens</p>
    </div>
    <div class="tabs-bar" data-tab-group="my-posts">
      <button type="button" class="tab-btn is-active" data-tab-target="active">Active (<?= count($activePosts) ?>)</button>
      <button type="button" class="tab-btn" data-tab-target="closed">Closed / History (<?= count($closedPosts) ?>)</button>
    </div>
  </div>

  <div class="tab-panel is-active" data-tab-panel="my-posts" data-tab-name="active">
    <?php if (count($activePosts) === 0): ?>
      <div class="empty-state">No active OPEN recruitment posts right now.</div>
    <?php else: ?>
      <div class="grouping-list">
        <?php foreach ($activePosts as $ap): ?>
          <div class="grouping-row-card">
            <div style="flex:1;min-width:240px;">
              <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:4px;">
                <span class="badge badge--blue"><?= e(($ap['CourseCode'] ? $ap['CourseCode'] . ' · ' : 'Event · ') . $ap['GroupingTitle']) ?></span>
                <span class="badge badge--green">OPEN (<?= $ap['MemberCount'] ?>/<?= (int) $ap['MaxGroupSize'] ?>)</span>
                <?php if ((int) $ap['IsReposted'] === 1): ?>
                  <span class="badge badge--indigo">Reposted</span>
                <?php endif; ?>
              </div>
              <h3 style="margin:4px 0;font-size:15.5px;font-weight:600;"><?= e($ap['Title']) ?></h3>
              <div style="font-size:12.5px;color:var(--text-secondary);">Team <?= e($ap['TeamName']) ?></div>
            </div>

            <div class="table-actions">
              <button
                type="button"
                class="btn btn--secondary btn--sm"
                onclick='openEditPostModal(<?= json_encode($ap, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>)'
              >
                Edit Post
              </button>
              <button type="button" class="btn btn--danger-outline btn--sm close-post-btn" data-post-id="<?= e($ap['Post_ID']) ?>">
                Close Post
              </button>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>

  <div class="tab-panel" data-tab-panel="my-posts" data-tab-name="closed">
    <?php if (count($closedPosts) === 0): ?>
      <div class="empty-state">No closed or historical recruitment posts.</div>
    <?php else: ?>
      <div class="grouping-list">
        <?php foreach ($closedPosts as $cp): ?>
          <?php
            $reasonMap = [
                'TEAM_FULL'           => ['Closed — Team Full', 'badge--green'],
                'DEADLINE_PASSED'     => ['Closed — Deadline Passed', 'badge--amber'],
                'JOINED_ANOTHER_TEAM' => ['Closed — Joined Another Team', 'badge--slate'],
                'CLOSED_BY_LEADER'    => ['Closed by Leader', 'badge--slate'],
                'LECTURER_LOCKED'     => ['Locked by Lecturer', 'badge--red'],
            ];
            [$rLabel, $rClass] = $reasonMap[$cp['CloseReason']] ?? ['Closed (' . $cp['PostStatus'] . ')', 'badge--slate'];
            $canRepublish = (!$cp['LockStatus']['isLocked'] && $cp['MemberCount'] < (int) $cp['MaxGroupSize'] && $cp['CloseReason'] !== 'JOINED_ANOTHER_TEAM');
          ?>
          <div class="grouping-row-card">
            <div style="flex:1;min-width:240px;">
              <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:4px;">
                <span class="badge badge--blue"><?= e(($cp['CourseCode'] ? $cp['CourseCode'] . ' · ' : 'Event · ') . $cp['GroupingTitle']) ?></span>
                <span class="badge <?= $rClass ?>"><?= e($rLabel) ?></span>
              </div>
              <h3 style="margin:4px 0;font-size:15.5px;font-weight:600;"><?= e($cp['Title']) ?></h3>
              <div style="font-size:12.5px;color:var(--text-secondary);">Team <?= e($cp['TeamName']) ?> (<?= $cp['MemberCount'] ?>/<?= (int) $cp['MaxGroupSize'] ?>)</div>
            </div>

            <div class="table-actions">
              <?php if ($canRepublish): ?>
                <button type="button" class="btn btn--primary btn--sm republish-post-btn" data-post-id="<?= e($cp['Post_ID']) ?>">
                  Re-publish Post
                </button>
              <?php endif; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</section>

<!-- Section B: Incoming Applicants -->
<section class="card" style="margin-bottom:20px;">
  <div class="card-header">
    <div>
      <h2 class="card-title">Incoming Applicants (<?= count($incomingApps) ?>)</h2>
      <p class="card-subtitle">Click an applicant's name to view their full skills, contact details, and shared courses</p>
    </div>
  </div>

  <?php if (count($incomingApps) === 0): ?>
    <div class="empty-state">No pending applications to review right now.</div>
  <?php else: ?>
    <div class="grouping-list">
      <?php foreach ($incomingApps as $ia): ?>
        <div class="grouping-row-card">
          <div style="flex:1;min-width:250px;">
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
              <a href="student_view_profile.php?student_id=<?= e($ia['Student_ID']) ?>" style="font-size:15.5px;font-weight:600;color:var(--accent);text-decoration:none;">
                <?= e($ia['ApplicantName']) ?>
              </a>
              <span class="badge badge--slate"><?= e($ia['ApplicantMatric']) ?></span>
              <?php foreach ($ia['FulfillmentBadges'] as $fb): ?>
                <span class="badge badge--green"><?= e($fb) ?></span>
              <?php endforeach; ?>
            </div>
            <div style="font-size:12.5px;color:var(--text-secondary);margin-top:4px;">
              Applied to <strong><?= e($ia['TeamName']) ?></strong> (<?= e(($ia['CourseCode'] ? $ia['CourseCode'] . ' · ' : '') . $ia['GroupingTitle']) ?>)
              <?php if (!empty($ia['PreferredRole'])): ?> · Preferred Role: <strong><?= e($ia['PreferredRole']) ?></strong><?php endif; ?>
            </div>
            <?php if (!empty($ia['CoverNote'])): ?>
              <p style="margin:6px 0 0;font-size:13px;color:var(--text-primary);background:var(--bg-page);padding:8px 10px;border-radius:8px;border:1px solid var(--border);">
                <?= nl2br(e($ia['CoverNote'])) ?>
              </p>
            <?php endif; ?>
            <?php if (count($ia['Skills']) > 0): ?>
              <div class="skill-chips" style="margin-top:8px;">
                <?php foreach ($ia['Skills'] as $sk): ?>
                  <span class="skill-chip"><?= e($sk) ?></span>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
          </div>

          <div class="table-actions">
            <button type="button" class="btn btn--primary btn--sm app-accept-btn" data-app-id="<?= e($ia['Application_ID']) ?>">Accept</button>
            <button type="button" class="btn btn--danger-outline btn--sm app-reject-btn" data-app-id="<?= e($ia['Application_ID']) ?>">Reject</button>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>

<!-- Section C: My Outgoing Applications & Received Invitations -->
<section class="dash-grid">
  <div class="card">
    <div class="card-header">
      <div>
        <h2 class="card-title">My Outgoing Applications</h2>
        <p class="card-subtitle">Status of teams you applied to</p>
      </div>
    </div>
    <?php if (count($outgoingApps) === 0): ?>
      <div class="empty-state">No outgoing applications.</div>
    <?php else: ?>
      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr><th>Post / Team</th><th>Project</th><th>Status</th><th>Action</th></tr>
          </thead>
          <tbody>
            <?php foreach ($outgoingApps as $oa): ?>
              <?php
                $badge = match ($oa['ApplicationStatus']) {
                    'ACCEPTED' => 'badge--green',
                    'REJECTED' => 'badge--red',
                    'WITHDRAWN' => 'badge--slate',
                    default => 'badge--amber',
                };
              ?>
              <tr>
                <td><strong><?= e($oa['PostTitle']) ?></strong><br><span style="font-size:12px;color:var(--text-secondary);">Team <?= e($oa['TeamName']) ?></span></td>
                <td><?= e(($oa['CourseCode'] ? $oa['CourseCode'] . ' · ' : '') . $oa['GroupingTitle']) ?></td>
                <td><span class="badge <?= $badge ?>"><?= e($oa['ApplicationStatus']) ?></span></td>
                <td>
                  <?php if ($oa['ApplicationStatus'] === 'PENDING'): ?>
                    <button type="button" class="btn btn--secondary btn--sm app-withdraw-btn" data-app-id="<?= e($oa['Application_ID']) ?>">Withdraw</button>
                  <?php else: ?>
                    —
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>

  <div class="card">
    <div class="card-header">
      <div>
        <h2 class="card-title">Received Team Invitations</h2>
        <p class="card-subtitle">Invitations sent by team leaders</p>
      </div>
    </div>
    <?php if (count($receivedInvites) === 0): ?>
      <div class="empty-state">No team invitations received.</div>
    <?php else: ?>
      <div class="grouping-list">
        <?php foreach ($receivedInvites as $inv): ?>
          <div class="grouping-row-card">
            <div>
              <div style="font-weight:600;"><?= e($inv['TeamName']) ?></div>
              <div style="font-size:12px;color:var(--text-secondary);">
                From <a href="student_view_profile.php?student_id=<?= e($inv['InvitedByStudent_ID']) ?>" style="color:var(--accent);text-decoration:none;"><?= e($inv['InviterName']) ?></a>
                · <?= e(($inv['CourseCode'] ? $inv['CourseCode'] . ' · ' : '') . $inv['GroupingTitle']) ?>
              </div>
            </div>
            <?php if ($inv['InvitationStatus'] === 'PENDING'): ?>
              <div class="table-actions">
                <button type="button" class="btn btn--primary btn--sm inv-accept-btn" data-inv-id="<?= e($inv['Invitation_ID']) ?>">Accept</button>
                <button type="button" class="btn btn--secondary btn--sm inv-decline-btn" data-inv-id="<?= e($inv['Invitation_ID']) ?>">Decline</button>
              </div>
            <?php else: ?>
              <span class="badge badge--slate"><?= e($inv['InvitationStatus']) ?></span>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</section>

<!-- Edit Post Modal -->
<div id="edit-post-modal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="ep-title">
  <div class="modal">
    <div class="modal-header">
      <h2 id="ep-title" class="modal-title">Edit Recruitment Post</h2>
      <button type="button" class="icon-btn" data-close-modal="edit-post-modal" aria-label="Close modal">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
        </svg>
      </button>
    </div>

    <form id="edit-post-form" novalidate>
      <div class="modal-body">
        <div id="ep-alert" class="alert alert--error" role="alert"></div>
        <input type="hidden" id="ep-post-id" value="">

        <div class="form-group">
          <label for="ep-post-title" class="form-label">Post Title</label>
          <input type="text" id="ep-post-title" class="form-input" maxlength="150" required>
        </div>

        <div class="form-group">
          <label for="ep-post-desc" class="form-label">Description</label>
          <textarea id="ep-post-desc" class="form-textarea"></textarea>
        </div>

        <div class="form-group">
          <label class="form-label">Looking for Skills (Reference only)</label>
          <div class="skill-chips">
            <?php foreach ($allSkills as $sk): ?>
              <button type="button" class="skill-chip skill-chip--clickable ep-skill-btn" data-skill-id="<?= e($sk['Skill_ID']) ?>">
                <?= e($sk['SkillName']) ?>
              </button>
            <?php endforeach; ?>
          </div>
        </div>
      </div>

      <div class="modal-footer">
        <button type="button" class="btn btn--secondary" data-close-modal="edit-post-modal">Cancel</button>
        <button type="submit" id="ep-submit-btn" class="btn btn--primary">Save Changes</button>
      </div>
    </form>
  </div>
</div>

<?php
$appsScript = <<<'HTML'
<script>
(function () {
  const epForm = document.getElementById('edit-post-form');
  const epAlert = document.getElementById('ep-alert');
  const epPostId = document.getElementById('ep-post-id');
  const epTitle = document.getElementById('ep-post-title');
  const epDesc = document.getElementById('ep-post-desc');
  const epBtn = document.getElementById('ep-submit-btn');

  document.querySelectorAll('.ep-skill-btn').forEach((c) => {
    c.addEventListener('click', () => c.classList.toggle('skill-chip--selected'));
  });

  window.openEditPostModal = function (post) {
    epAlert.classList.remove('is-visible');
    epPostId.value = post.Post_ID;
    epTitle.value = post.Title || '';
    epDesc.value = post.Description || '';
    const sids = post.SkillIds || [];
    document.querySelectorAll('.ep-skill-btn').forEach((c) => {
      c.classList.toggle('skill-chip--selected', sids.includes(c.dataset.skillId));
    });
    UniLinkUI.setButtonState(epBtn, 'idle', 'Save Changes');
    StudentUI.openModal('edit-post-modal');
  };

  epForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    epAlert.classList.remove('is-visible');
    const skillIds = Array.from(document.querySelectorAll('.ep-skill-btn.skill-chip--selected')).map((c) => c.dataset.skillId);
    UniLinkUI.setButtonState(epBtn, 'loading', 'Saving...');
    try {
      const data = await UniLinkUI.apiPost('api/student/manage_post.php', {
        action: 'edit',
        post_id: epPostId.value,
        title: epTitle.value.trim(),
        description: epDesc.value.trim(),
        skill_ids: skillIds,
      });
      if (!data.success) {
        UniLinkUI.setButtonState(epBtn, 'idle');
        epAlert.textContent = data.message || 'Unable to update post.';
        epAlert.classList.add('is-visible');
        return;
      }
      UniLinkUI.setButtonState(epBtn, 'success', 'Saved');
      await UniLinkUI.wait(650);
      window.location.reload();
    } catch (err) {
      UniLinkUI.setButtonState(epBtn, 'idle');
      epAlert.textContent = 'Network error. Please try again.';
      epAlert.classList.add('is-visible');
    }
  });

  async function runAction(btn, url, payload, loadingTxt, successTxt) {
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

  document.querySelectorAll('.close-post-btn').forEach((b) => {
    b.addEventListener('click', () => {
      if (!window.confirm('Close this recruitment post?')) return;
      runAction(b, 'api/student/manage_post.php', { action: 'close', post_id: b.dataset.postId }, 'Closing...', 'Closed');
    });
  });

  document.querySelectorAll('.republish-post-btn').forEach((b) => {
    b.addEventListener('click', () => runAction(b, 'api/student/manage_post.php', { action: 'republish', post_id: b.dataset.postId }, 'Re-publishing...', 'Published'));
  });

  document.querySelectorAll('.app-accept-btn').forEach((b) => {
    b.addEventListener('click', () => runAction(b, 'api/student/respond_application.php', { action: 'accept', application_id: b.dataset.appId }, 'Accepting...', 'Accepted'));
  });

  document.querySelectorAll('.app-reject-btn').forEach((b) => {
    b.addEventListener('click', () => runAction(b, 'api/student/respond_application.php', { action: 'reject', application_id: b.dataset.appId }, 'Rejecting...', 'Rejected'));
  });

  document.querySelectorAll('.app-withdraw-btn').forEach((b) => {
    b.addEventListener('click', () => runAction(b, 'api/student/respond_application.php', { action: 'withdraw', application_id: b.dataset.appId }, 'Withdrawing...', 'Withdrawn'));
  });

  document.querySelectorAll('.inv-accept-btn').forEach((b) => {
    b.addEventListener('click', () => runAction(b, 'api/student/team_invitation.php', { action: 'accept', invitation_id: b.dataset.invId }, 'Joining...', 'Joined'));
  });

  document.querySelectorAll('.inv-decline-btn').forEach((b) => {
    b.addEventListener('click', () => runAction(b, 'api/student/team_invitation.php', { action: 'decline', invitation_id: b.dataset.invId }, 'Declining...', 'Declined'));
  });
})();
</script>
HTML;

render_student_footer($appsScript);
