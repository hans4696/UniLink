<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/includes/student_helpers.php';
require_once __DIR__ . '/includes/student_post_helper.php';
require_once __DIR__ . '/includes/student_layout.php';

$user       = require_student();
$conn       = get_db();
$studentId  = (string) $user['Student_ID'];
$student    = get_student_profile($conn, (string) $user['Account_ID']);
$activeTerm = get_active_term($conn);
$termId     = $activeTerm ? (string) $activeTerm['Term_ID'] : '';

process_expired_deadlines($conn);

$unreadStmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM NOTIFICATION WHERE Account_ID = ? AND IsRead = 0");
$unreadStmt->bind_param('s', $user['Account_ID']);
$unreadStmt->execute();
$unreadCount = (int) ($unreadStmt->get_result()->fetch_assoc()['cnt'] ?? 0);
$unreadStmt->close();

$enrolledOccs = $termId !== '' ? get_student_enrolled_occs($conn, $studentId, $termId) : [];
$viewerOccIds = array_column($enrolledOccs, 'Occ_ID');
$allSkills    = get_all_skills($conn);

$groupingsData = $termId !== ''
    ? get_student_active_groupings($conn, $student, $termId)
    : ['course' => [], 'event' => []];
$filterGroupings = array_merge($groupingsData['course'], $groupingsData['event']);

$filterGroupingId = trim((string) ($_GET['grouping_id'] ?? ''));
$filterSkillId    = trim((string) ($_GET['skill_id'] ?? ''));
$filterQuery      = trim((string) ($_GET['q'] ?? ''));
$activeTab        = ($_GET['tab'] ?? 'posts') === 'students' ? 'students' : 'posts';

$posts = $termId !== ''
    ? fetch_open_posts_enriched($conn, $student, $viewerOccIds, $termId, [
        'grouping_id' => $filterGroupingId,
        'skill_id'    => $filterSkillId,
        'q'           => $filterQuery,
    ])
    : [];

$availablePosts   = [];
$ineligiblePosts  = [];
foreach ($posts as $p) {
    if ($p['Eligibility']['eligible']) {
        $availablePosts[] = $p;
    } else {
        $ineligiblePosts[] = $p;
    }
}

render_student_header([
    'title'       => 'Explore Teams & Students',
    'activeNav'   => 'explore',
    'student'     => $student,
    'activeTerm'  => $activeTerm,
    'unreadCount' => $unreadCount,
]);
?>

<div class="page-header">
  <div>
    <h1 class="page-title">Explore</h1>
    <p class="page-subtitle">Discover open recruitment posts filtered by live eligibility or find classmates by skill.</p>
  </div>

  <div class="tabs-bar" data-tab-group="explore-main">
    <button type="button" class="tab-btn <?= $activeTab === 'posts' ? 'is-active' : '' ?>" data-tab-target="posts">Recruitment Posts</button>
    <button type="button" class="tab-btn <?= $activeTab === 'students' ? 'is-active' : '' ?>" data-tab-target="students">Find Students</button>
  </div>
</div>

<!-- TAB 1: Recruitment Posts -->
<div class="tab-panel <?= $activeTab === 'posts' ? 'is-active' : '' ?>" data-tab-panel="explore-main" data-tab-name="posts">
  <form method="GET" action="student_explore.php" class="card" style="margin-bottom:18px;padding:16px 18px;">
    <input type="hidden" name="tab" value="posts">
    <div class="filter-bar" style="margin-bottom:10px;">
      <select name="grouping_id" class="form-select">
        <option value="">All Courses &amp; Events</option>
        <?php foreach ($filterGroupings as $fg): ?>
          <?php $lbl = ($fg['GroupingType'] === 'COURSE' ? $fg['CourseCode'] . ' (' . ($fg['OccNames'] ?? '') . ') — ' : 'Event — ') . $fg['Title']; ?>
          <option value="<?= e($fg['Grouping_ID']) ?>" <?= $filterGroupingId === $fg['Grouping_ID'] ? 'selected' : '' ?>>
            <?= e($lbl) ?>
          </option>
        <?php endforeach; ?>
      </select>

      <select name="skill_id" class="form-select">
        <option value="">Any Desired Skill</option>
        <?php foreach ($allSkills as $sk): ?>
          <option value="<?= e($sk['Skill_ID']) ?>" <?= $filterSkillId === $sk['Skill_ID'] ? 'selected' : '' ?>>
            <?= e($sk['SkillName']) ?>
          </option>
        <?php endforeach; ?>
      </select>

      <input type="search" name="q" class="form-input" value="<?= e($filterQuery) ?>" placeholder="Keyword, post title, or publisher...">

      <button type="submit" class="btn btn--primary">Filter</button>
      <?php if ($filterGroupingId !== '' || $filterSkillId !== '' || $filterQuery !== ''): ?>
        <a href="student_explore.php" class="btn btn--secondary">Reset</a>
      <?php endif; ?>
    </div>

    <label class="switch-label">
      <input type="checkbox" id="hide-ineligible-toggle" class="switch-input">
      <span>Hide ineligible posts</span>
    </label>
  </form>

  <!-- Section 1: Available for You -->
  <section style="margin-bottom:26px;">
    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;">
      <h2 class="card-title">Available for You <span class="badge badge--green" style="margin-left:6px;"><?= count($availablePosts) ?> posts</span></h2>
    </div>

    <?php if (count($availablePosts) === 0): ?>
      <div class="card empty-state">
        No matching eligible recruitment posts found right now. You can create your own post from the Dashboard!
      </div>
    <?php else: ?>
      <div class="posts-grid">
        <?php foreach ($availablePosts as $p): ?>
          <?php render_student_post_card($p); ?>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>

  <!-- Section 2: Other Open Posts (Conditions Not Matched) -->
  <section id="ineligible-section">
    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;">
      <h2 class="card-title" style="color:var(--text-secondary);">
        Other Open Posts (Conditions Not Matched)
        <span class="badge badge--slate" style="margin-left:6px;"><?= count($ineligiblePosts) ?> posts</span>
      </h2>
    </div>

    <?php if (count($ineligiblePosts) === 0): ?>
      <div class="card empty-state" style="padding:24px;">No ineligible open posts in this view.</div>
    <?php else: ?>
      <div class="posts-grid">
        <?php foreach ($ineligiblePosts as $p): ?>
          <?php render_student_post_card($p); ?>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>
</div>

<!-- TAB 2: Find Students -->
<div class="tab-panel <?= $activeTab === 'students' ? 'is-active' : '' ?>" data-tab-panel="explore-main" data-tab-name="students">
  <div class="card" style="margin-bottom:18px;padding:16px 18px;">
    <div class="filter-bar" style="margin-bottom:0;">
      <input type="search" id="find-stu-q" class="form-input" placeholder="Search by student name or matric number...">
      <select id="find-stu-occ" class="form-select">
        <option value="">All Courses / OCCs</option>
        <?php foreach ($enrolledOccs as $eo): ?>
          <option value="<?= e($eo['Occ_ID']) ?>">
            <?= e($eo['CourseCode'] . ' · ' . $eo['OccName']) ?>
          </option>
        <?php endforeach; ?>
      </select>
      <select id="find-stu-skill" class="form-select">
        <option value="">Any Skill</option>
        <?php foreach ($allSkills as $sk): ?>
          <option value="<?= e($sk['Skill_ID']) ?>"><?= e($sk['SkillName']) ?></option>
        <?php endforeach; ?>
      </select>
      <button type="button" id="find-stu-btn" class="btn btn--primary">Search</button>
    </div>
  </div>

  <div id="find-stu-results" class="student-grid"></div>
</div>

<?php require __DIR__ . '/includes/student_modals.php'; ?>

<?php
$exploreScript = <<<'HTML'
<script>
(function () {
  const hideToggle = document.getElementById('hide-ineligible-toggle');
  const ineligibleSection = document.getElementById('ineligible-section');
  if (hideToggle && ineligibleSection) {
    hideToggle.addEventListener('change', () => {
      ineligibleSection.style.display = hideToggle.checked ? 'none' : 'block';
    });
  }

  const qInput = document.getElementById('find-stu-q');
  const occSelect = document.getElementById('find-stu-occ');
  const skillSelect = document.getElementById('find-stu-skill');
  const searchBtn = document.getElementById('find-stu-btn');
  const resultsEl = document.getElementById('find-stu-results');

  async function loadStudents() {
    if (!resultsEl) return;
    resultsEl.innerHTML = '<div class="card empty-state" style="grid-column:1/-1;">Searching students...</div>';

    const params = new URLSearchParams({
      q: qInput.value.trim(),
      occ_id: occSelect.value,
      skill_id: skillSelect.value,
      limit: '24',
    });

    try {
      const res = await fetch('api/student/search_students.php?' + params.toString(), { credentials: 'same-origin' });
      const data = await res.json();
      const list = data.students || [];
      if (list.length === 0) {
        resultsEl.innerHTML = '<div class="card empty-state" style="grid-column:1/-1;">No matching registered students found.</div>';
        return;
      }

      resultsEl.innerHTML = list.map((s) => {
        const avatar = s.ProfilePicture
          ? '<img src="' + UniLinkUI.escapeHtml(s.ProfilePicture) + '" alt="">'
          : UniLinkUI.escapeHtml(s.Initials || 'ST');
        const skillsHtml = (s.Skills || []).slice(0, 4).map((sk) =>
          '<span class="skill-chip">' + UniLinkUI.escapeHtml(sk) + '</span>'
        ).join('');
        return (
          '<a class="student-card" href="student_view_profile.php?student_id=' + encodeURIComponent(s.Student_ID) + '">' +
          '<div style="display:flex;align-items:center;gap:12px;">' +
          '<span class="avatar-md">' + avatar + '</span>' +
          '<div style="min-width:0;">' +
          '<div style="font-size:15px;font-weight:600;color:var(--text-primary);">' + UniLinkUI.escapeHtml(s.StudentName) + '</div>' +
          '<div style="font-size:12.5px;color:var(--text-secondary);">' + UniLinkUI.escapeHtml(s.MatricNumber) + ' · ' + UniLinkUI.escapeHtml(s.Gender) + '</div>' +
          '</div>' +
          '</div>' +
          '<div style="font-size:12.5px;color:var(--text-secondary);">' + UniLinkUI.escapeHtml(s.MajorName || '') + ' (' + UniLinkUI.escapeHtml(s.Nationality || '') + ')</div>' +
          '<div class="skill-chips">' + (skillsHtml || '<span class="form-hint">No skills listed yet</span>') + '</div>' +
          '</a>'
        );
      }).join('');
    } catch (err) {
      resultsEl.innerHTML = '<div class="card empty-state" style="grid-column:1/-1;">Unable to load students right now.</div>';
    }
  }

  if (searchBtn) searchBtn.addEventListener('click', loadStudents);
  if (occSelect) occSelect.addEventListener('change', loadStudents);
  if (skillSelect) skillSelect.addEventListener('change', loadStudents);
  if (qInput) {
    qInput.addEventListener('keydown', (e) => {
      if (e.key === 'Enter') {
        e.preventDefault();
        loadStudents();
      }
    });
  }

  loadStudents();
})();
</script>
HTML;

render_student_footer($exploreScript);
