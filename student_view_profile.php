<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/includes/student_helpers.php';
require_once __DIR__ . '/includes/student_post_helper.php';
require_once __DIR__ . '/includes/student_layout.php';

$user       = require_student();
$conn       = get_db();
$viewerId   = (string) $user['Student_ID'];
$viewer     = get_student_profile($conn, (string) $user['Account_ID']);
$activeTerm = get_active_term($conn);
$termId     = $activeTerm ? (string) $activeTerm['Term_ID'] : '';

process_expired_deadlines($conn);

$targetStudentId = trim((string) ($_GET['student_id'] ?? $viewerId));
$viewedStudent   = get_student_by_id($conn, $targetStudentId);

if (!$viewedStudent) {
    header('Location: student_explore.php?tab=students');
    exit;
}

$unreadStmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM NOTIFICATION WHERE Account_ID = ? AND IsRead = 0");
$unreadStmt->bind_param('s', $user['Account_ID']);
$unreadStmt->execute();
$unreadCount = (int) ($unreadStmt->get_result()->fetch_assoc()['cnt'] ?? 0);
$unreadStmt->close();

$viewedSkills = get_student_skills($conn, $targetStudentId);
$viewedOccs   = $termId !== '' ? get_student_enrolled_occs($conn, $targetStudentId, $termId) : [];
$viewerOccs   = $termId !== '' ? get_student_enrolled_occs($conn, $viewerId, $termId) : [];

$viewerOccMap    = [];
$viewerCourseMap = [];
$viewerOccIds    = [];
foreach ($viewerOccs as $vo) {
    $viewerOccIds[]                  = $vo['Occ_ID'];
    $viewerOccMap[$vo['Occ_ID']]     = true;
    $viewerCourseMap[$vo['Course_ID']] = true;
}

$viewedOccIds = array_column($viewedOccs, 'Occ_ID');

// Active OPEN posts published by this student (evaluated for the viewer via canStudentApply)
$publishedPosts = $termId !== ''
    ? fetch_open_posts_enriched($conn, $viewer, $viewerOccIds, $termId, ['publisher_student_id' => $targetStudentId])
    : [];

// Conditional "+ Invite to My Team" options when viewing another student
$invitableTeams = [];
if ($targetStudentId !== $viewerId && $termId !== '') {
    $leadStmt = $conn->prepare("
        SELECT t.Team_ID, t.TeamName, t.Grouping_ID
        FROM TEAM t
        INNER JOIN GROUPING_PROJECT gp ON gp.Grouping_ID = t.Grouping_ID
        WHERE t.LeaderStudent_ID = ? AND gp.Term_ID = ?
        ORDER BY gp.Title ASC
    ");
    $leadStmt->bind_param('ss', $viewerId, $termId);
    $leadStmt->execute();
    $ledTeams = $leadStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $leadStmt->close();

    foreach ($ledTeams as $lt) {
        $gp = get_grouping_by_id($conn, (string) $lt['Grouping_ID']);
        if (!$gp) continue;
        $members = get_team_members_enriched($conn, (string) $lt['Team_ID'], $gp);
        $targetExisting = get_student_team_in_grouping($conn, (string) $lt['Grouping_ID'], $targetStudentId);
        $targetExistingSize = $targetExisting ? (int) $targetExisting['MemberCount'] : 0;

        $elig = canStudentApply(
            $gp,
            $members,
            $viewedStudent,
            $viewedOccIds,
            $gp['GroupingOccIds'] ?? [],
            $targetExistingSize
        );
        if ($elig['eligible']) {
            $lt['Label'] = ($gp['CourseCode'] ? $gp['CourseCode'] . ' · ' : '') . $gp['Title'] . ' — ' . $lt['TeamName'];
            $invitableTeams[] = $lt;
        }
    }
}

$initials = get_user_initials((string) $viewedStudent['StudentName']);

render_student_header([
    'title'       => $viewedStudent['StudentName'] . ' — Student Profile',
    'activeNav'   => 'explore',
    'student'     => $viewer,
    'activeTerm'  => $activeTerm,
    'unreadCount' => $unreadCount,
]);
?>

<div style="margin-bottom:14px;">
  <a href="javascript:history.back()" class="btn btn--ghost" style="padding-left:0;">&larr; Back</a>
</div>

<!-- Profile Header Card -->
<section class="card" style="margin-bottom:18px;">
  <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:20px;flex-wrap:wrap;">
    <div style="display:flex;align-items:center;gap:18px;flex-wrap:wrap;">
      <div class="avatar-lg" style="margin:0;width:78px;height:78px;font-size:26px;">
        <?php if (!empty($viewedStudent['ProfilePicture'])): ?>
          <img src="<?= e($viewedStudent['ProfilePicture']) ?>" alt="<?= e($viewedStudent['StudentName']) ?>">
        <?php else: ?>
          <?= e($initials) ?>
        <?php endif; ?>
      </div>

      <div>
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
          <h1 class="page-title" style="margin:0;"><?= e($viewedStudent['StudentName']) ?></h1>
          <span class="badge badge--blue"><?= e($viewedStudent['MatricNumber']) ?></span>
          <span class="badge badge--slate"><?= e($viewedStudent['StudyLevel']) ?></span>
        </div>
        <p class="page-subtitle" style="margin-top:4px;">
          <?= e($viewedStudent['DegreeName'] . ' — ' . $viewedStudent['MajorName']) ?>
        </p>
        <div style="font-size:13px;color:var(--text-secondary);margin-top:6px;display:flex;gap:14px;flex-wrap:wrap;">
          <span>Email: <strong><?= e($viewedStudent['Email']) ?></strong></span>
          <?php if (!empty($viewedStudent['PhoneNo'])): ?>
            <span>Phone: <strong><?= e($viewedStudent['PhoneNo']) ?></strong></span>
          <?php endif; ?>
          <span>Gender: <strong><?= e($viewedStudent['Gender']) ?></strong></span>
          <span>Nationality: <strong><?= e($viewedStudent['Nationality']) ?></strong></span>
        </div>
      </div>
    </div>

    <?php if (count($invitableTeams) > 0): ?>
      <div style="background:var(--bg-page);border:1px solid var(--border);border-radius:12px;padding:12px 14px;min-width:270px;">
        <div style="font-size:12px;font-weight:600;color:var(--text-secondary);margin-bottom:6px;">Invite to My Team</div>
        <div style="display:flex;gap:8px;align-items:center;">
          <select id="profile-invite-team" class="form-select" style="height:36px;font-size:12.5px;">
            <?php foreach ($invitableTeams as $it): ?>
              <option value="<?= e($it['Team_ID']) ?>"><?= e($it['Label']) ?></option>
            <?php endforeach; ?>
          </select>
          <button type="button" id="profile-invite-btn" class="btn btn--primary btn--sm" data-student-id="<?= e($targetStudentId) ?>">
            + Invite
          </button>
        </div>
      </div>
    <?php endif; ?>
  </div>

  <!-- Skills -->
  <div style="margin-top:18px;padding-top:16px;border-top:1px solid var(--border);">
    <div style="font-size:12.5px;font-weight:600;color:var(--text-secondary);margin-bottom:8px;">Skills Portfolio</div>
    <?php if (count($viewedSkills) > 0): ?>
      <div class="skill-chips">
        <?php foreach ($viewedSkills as $sk): ?>
          <span class="skill-chip skill-chip--selected"><?= e($sk['SkillName']) ?></span>
        <?php endforeach; ?>
      </div>
    <?php else: ?>
      <p class="form-hint">No skills listed yet.</p>
    <?php endif; ?>
  </div>
</section>

<!-- Enrolled Current-Term Courses & OCCs -->
<section class="card" style="margin-bottom:18px;">
  <div class="card-header">
    <div>
      <h2 class="card-title">Enrolled Courses &amp; OCCs</h2>
      <p class="card-subtitle"><?= $activeTerm ? e($activeTerm['AcademicYear'] . ' · ' . $activeTerm['Semester']) : '' ?></p>
    </div>
  </div>

  <?php if (count($viewedOccs) === 0): ?>
    <div class="empty-state" style="padding:20px;">No active course enrollments found for the current term.</div>
  <?php else: ?>
    <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:12px;">
      <?php foreach ($viewedOccs as $vo): ?>
        <?php
          $sameOcc    = isset($viewerOccMap[$vo['Occ_ID']]);
          $sameCourse = isset($viewerCourseMap[$vo['Course_ID']]);
        ?>
        <div style="border:1px solid var(--border);border-radius:12px;padding:14px 16px;background:var(--bg-page);display:flex;flex-direction:column;gap:6px;">
          <div style="font-size:13px;font-weight:700;color:var(--accent);letter-spacing:0.01em;word-break:break-word;">
            <?= e($vo['CourseCode'] . ' · ' . $vo['OccName']) ?>
          </div>
          <div style="font-size:14px;font-weight:500;color:var(--text-primary);line-height:1.4;">
            <?= e($vo['CourseName']) ?>
          </div>
          <?php if ($targetStudentId !== $viewerId && ($sameOcc || $sameCourse)): ?>
            <div style="margin-top:auto;padding-top:6px;">
              <?php if ($sameOcc): ?>
                <span class="badge badge--green">Same Course &amp; OCC</span>
              <?php else: ?>
                <span class="badge badge--slate">Same Course, Different OCC</span>
              <?php endif; ?>
            </div>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>

<!-- Active Recruitment Posts by This Student -->
<section>
  <div style="margin-bottom:12px;">
    <h2 class="card-title">Active Recruitment Posts by <?= e($viewedStudent['StudentName']) ?></h2>
  </div>

  <?php if (count($publishedPosts) === 0): ?>
    <div class="card empty-state">This student has no open recruitment posts right now.</div>
  <?php else: ?>
    <div class="posts-grid">
      <?php foreach ($publishedPosts as $p): ?>
        <?php render_student_post_card($p); ?>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>

<?php require __DIR__ . '/includes/student_modals.php'; ?>

<?php
$profileViewScript = <<<'HTML'
<script>
(function () {
  const invBtn = document.getElementById('profile-invite-btn');
  const invSel = document.getElementById('profile-invite-team');
  if (invBtn && invSel) {
    invBtn.addEventListener('click', async () => {
      UniLinkUI.setButtonState(invBtn, 'loading', 'Sending...');
      try {
        const data = await UniLinkUI.apiPost('api/student/team_invitation.php', {
          action: 'send',
          team_id: invSel.value,
          student_id: invBtn.dataset.studentId,
        });
        if (!data.success) {
          UniLinkUI.setButtonState(invBtn, 'idle');
          StudentUI.showToast(data.message || 'Unable to send invitation.', 'error');
          return;
        }
        UniLinkUI.setButtonState(invBtn, 'success', 'Invited');
        StudentUI.showToast(data.message || 'Invitation sent!', 'success');
        await UniLinkUI.wait(800);
        UniLinkUI.setButtonState(invBtn, 'idle', '+ Invite');
      } catch (err) {
        UniLinkUI.setButtonState(invBtn, 'idle');
        StudentUI.showToast('Network error while sending invitation.', 'error');
      }
    });
  }
})();
</script>
HTML;

render_student_footer($profileViewScript);
