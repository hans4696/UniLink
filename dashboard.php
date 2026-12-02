<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/includes/account_queries.php';

$user = require_login();
if (get_user_role() === 'LECTURER') {
    header('Location: lecturer_dashboard.php');
    exit;
}
if (get_user_role() === 'STUDENT') {
    header('Location: student_dashboard.php');
    exit;
}
$conn = get_db();

$profile = get_registration_profile($conn, (string) $user['Account_ID']);
$skills  = [];

if (($user['UserRole'] ?? '') === 'STUDENT' && !empty($user['Student_ID'])) {
    $skillStmt = $conn->prepare("
        SELECT s.SkillName
        FROM STUDENT_SKILL ss
        INNER JOIN SKILL s ON s.Skill_ID = ss.Skill_ID
        WHERE ss.Student_ID = ?
        ORDER BY s.SkillName ASC
    ");
    $skillStmt->bind_param('s', $user['Student_ID']);
    $skillStmt->execute();
    $skills = $skillStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $skillStmt->close();
}

$fullName       = (string) ($user['FullName'] ?? $profile['FullName'] ?? 'UniLink User');
$roleLabel      = (string) ($profile['RoleLabel'] ?? $user['UserRole'] ?? 'Member');
$profilePicture = $user['ProfilePicture'] ?? null;
$initials       = get_user_initials($fullName);

$pageTitle = 'Dashboard';
require __DIR__ . '/includes/auth_head.php';
?>
<body>
  <div class="dash-shell">
    <header class="dash-nav">
      <a href="dashboard.php" class="dash-nav-brand">
        <img src="assets/images/unilink-logo.jpg" alt="UniLink Logo" class="dash-nav-logo">
      </a>
      <a href="logout.php" class="btn btn--secondary" style="height:38px;padding:0 14px;font-size:13.5px;">
        Log out
      </a>
    </header>

    <main class="dash-main">
      <section class="profile-card" aria-label="Signed in user profile">
        <div class="avatar-circle" aria-hidden="true">
          <?php if (!empty($profilePicture)): ?>
            <img src="<?= e($profilePicture) ?>" alt="<?= e($fullName) ?>">
          <?php else: ?>
            <?= e($initials) ?>
          <?php endif; ?>
        </div>

        <div class="profile-meta">
          <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:4px;">
            <h1 class="profile-name" style="margin:0;"><?= e($fullName) ?></h1>
            <span class="role-pill"><?= e($roleLabel) ?></span>
          </div>
          <p class="profile-sub"><?= e((string) ($user['Email'] ?? '')) ?></p>
        </div>
      </section>

      <div class="dash-info-grid">
        <div class="dash-stat">
          <div class="dash-stat-label"><?= e($profile['IdLabel'] ?? 'University ID') ?></div>
          <div class="dash-stat-value"><?= e($profile['IdNumber'] ?? '-') ?></div>
        </div>

        <div class="dash-stat">
          <div class="dash-stat-label"><?= e($profile['ProgramLabel'] ?? 'Program') ?></div>
          <div class="dash-stat-value"><?= e($profile['ProgramValue'] ?? '-') ?></div>
        </div>

        <div class="dash-stat">
          <div class="dash-stat-label">Academic Term</div>
          <div class="dash-stat-value"><?= e($profile['AcademicTerm'] ?? '-') ?></div>
        </div>
      </div>

      <?php if (($user['UserRole'] ?? '') === 'STUDENT'): ?>
        <section class="dash-stat" style="margin-top:14px;">
          <div class="dash-stat-label" style="margin-bottom:10px;">Registered Skills</div>
          <?php if (count($skills) > 0): ?>
            <div class="skills-cloud" style="margin-bottom:0;">
              <?php foreach ($skills as $sk): ?>
                <span class="skill-chip is-selected" style="cursor:default;">
                  <?= e($sk['SkillName']) ?>
                </span>
              <?php endforeach; ?>
            </div>
          <?php else: ?>
            <p class="form-hint">No skills added yet. You will be able to manage your skills portfolio in Module 1/2.</p>
          <?php endif; ?>
        </section>
      <?php endif; ?>
    </main>
  </div>
</body>
</html>
