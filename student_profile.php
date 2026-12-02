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

$unreadStmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM NOTIFICATION WHERE Account_ID = ? AND IsRead = 0");
$unreadStmt->bind_param('s', $user['Account_ID']);
$unreadStmt->execute();
$unreadCount = (int) ($unreadStmt->get_result()->fetch_assoc()['cnt'] ?? 0);
$unreadStmt->close();

$presetSkills = get_all_skills($conn);
$mySkills     = get_student_skills($conn, $studentId);
$mySkillIdMap = [];
$allSkills    = $presetSkills;
$seenSkillIds = [];

foreach ($presetSkills as $ps) {
    $seenSkillIds[$ps['Skill_ID']] = true;
}
foreach ($mySkills as $ms) {
    $mySkillIdMap[$ms['Skill_ID']] = true;
    // Include only THIS student's own custom skills (IsPrebuilt = 0) in their profile picker
    if (!isset($seenSkillIds[$ms['Skill_ID']])) {
        $allSkills[] = $ms;
        $seenSkillIds[$ms['Skill_ID']] = true;
    }
}

$fullName       = (string) ($student['StudentName'] ?? 'Student');
$initials       = get_user_initials($fullName);
$profilePicture = $student['ProfilePicture'] ?? null;

render_student_header([
    'title'       => 'My Profile & Skills',
    'activeNav'   => 'profile',
    'student'     => $student,
    'activeTerm'  => $activeTerm,
    'unreadCount' => $unreadCount,
]);
?>

<div class="page-header">
  <div>
    <h1 class="page-title">My Profile &amp; Skills</h1>
    <p class="page-subtitle">Keep your contact details and technical skills up to date so teammates can find you.</p>
  </div>
</div>

<div class="profile-grid">
  <section class="card" style="text-align:center;">
    <div class="avatar-lg" id="stu-avatar-preview">
      <?php if (!empty($profilePicture)): ?>
        <img src="<?= e($profilePicture) ?>" alt="<?= e($fullName) ?>">
      <?php else: ?>
        <?= e($initials) ?>
      <?php endif; ?>
    </div>
    <h2 style="margin:0 0 4px;font-size:17px;font-weight:600;"><?= e($fullName) ?></h2>
    <p style="margin:0 0 10px;font-size:13px;color:var(--text-secondary);"><?= e($student['MatricNumber'] ?? '') ?></p>
    <span class="badge badge--blue"><?= e($student['StudyLevel'] ?? 'Student') ?></span>

    <div style="margin-top:18px;">
      <label for="stu-avatar-input" class="btn btn--secondary btn--sm" style="cursor:pointer;">Change Avatar</label>
      <input type="file" id="stu-avatar-input" accept="image/png,image/jpeg,image/webp" style="display:none;">
      <p class="form-hint" style="margin-top:8px;">JPG, PNG, or WEBP up to 2 MB.</p>
    </div>
  </section>

  <section class="card">
    <h2 class="card-title" style="margin-bottom:16px;">Student Record &amp; Skills</h2>

    <div id="stu-profile-alert" class="alert" role="alert" style="margin-bottom:16px;"></div>

    <form id="stu-profile-form" style="display:flex;flex-direction:column;gap:14px;" novalidate>
      <div class="form-grid-2">
        <div class="form-group">
          <label class="form-label">Full Name</label>
          <input type="text" class="form-input" value="<?= e($student['StudentName'] ?? '') ?>" readonly>
        </div>
        <div class="form-group">
          <label class="form-label">Matric Number</label>
          <input type="text" class="form-input" value="<?= e($student['MatricNumber'] ?? '') ?>" readonly>
        </div>
      </div>

      <div class="form-grid-2">
        <div class="form-group">
          <label class="form-label">Campus Email</label>
          <input type="email" class="form-input" value="<?= e($student['Email'] ?? '') ?>" readonly>
        </div>
        <div class="form-group">
          <label class="form-label">Study Level</label>
          <input type="text" class="form-input" value="<?= e($student['StudyLevel'] ?? '') ?>" readonly>
        </div>
      </div>

      <div class="form-grid-2">
        <div class="form-group">
          <label class="form-label">Degree &amp; Major</label>
          <input type="text" class="form-input" value="<?= e(($student['DegreeName'] ?? '') . ' — ' . ($student['MajorName'] ?? '')) ?>" readonly>
        </div>
        <div class="form-group">
          <label class="form-label">Gender &amp; Nationality</label>
          <input type="text" class="form-input" value="<?= e(($student['Gender'] ?? '') . ' · ' . ($student['Nationality'] ?? '')) ?>" readonly>
        </div>
      </div>

      <div class="form-group">
        <label for="stu-phone" class="form-label">Phone Number</label>
        <input type="text" id="stu-phone" class="form-input" maxlength="20" value="<?= e($student['PhoneNo'] ?? '') ?>" placeholder="e.g. +60123456789">
      </div>

      <div class="form-group" style="padding-top:8px;border-top:1px solid var(--border);">
        <label class="form-label">My Skills Portfolio</label>
        <p class="form-hint" style="margin-bottom:8px;">Click to toggle skills or add a custom skill below.</p>
        <div id="stu-skills-cloud" class="skill-chips"></div>

        <div style="display:flex;gap:8px;margin-top:10px;">
          <input type="text" id="stu-custom-skill" class="form-input" maxlength="100" placeholder="Add a custom skill (e.g. React, Docker)">
          <button type="button" id="stu-add-skill-btn" class="btn btn--secondary">Add</button>
        </div>
      </div>

      <div style="display:flex;justify-content:flex-end;margin-top:6px;">
        <button type="submit" id="stu-save-btn" class="btn btn--primary">Save Profile &amp; Skills</button>
      </div>
    </form>
  </section>
</div>

<?php
$allSkillsJson = json_encode($allSkills, JSON_UNESCAPED_UNICODE);
$mySkillIdsJson = json_encode(array_keys($mySkillIdMap), JSON_UNESCAPED_UNICODE);

$profileScript = <<<HTML
<script>
(function () {
  const allSkills = {$allSkillsJson};
  const selectedIds = new Set({$mySkillIdsJson});
  const customSkills = [];

  const cloud = document.getElementById('stu-skills-cloud');
  const customInput = document.getElementById('stu-custom-skill');
  const addBtn = document.getElementById('stu-add-skill-btn');
  const fileInput = document.getElementById('stu-avatar-input');
  const preview = document.getElementById('stu-avatar-preview');
  const form = document.getElementById('stu-profile-form');
  const alertBox = document.getElementById('stu-profile-alert');
  const saveBtn = document.getElementById('stu-save-btn');

  function renderSkills() {
    cloud.innerHTML = '';
    allSkills.forEach((sk) => {
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'skill-chip skill-chip--clickable' + (selectedIds.has(sk.Skill_ID) ? ' skill-chip--selected' : '');
      btn.textContent = (selectedIds.has(sk.Skill_ID) ? '✓ ' : '') + sk.SkillName;
      btn.addEventListener('click', () => {
        if (selectedIds.has(sk.Skill_ID)) selectedIds.delete(sk.Skill_ID);
        else selectedIds.add(sk.Skill_ID);
        renderSkills();
      });
      cloud.appendChild(btn);
    });

    customSkills.forEach((name, idx) => {
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'skill-chip skill-chip--clickable skill-chip--selected';
      btn.textContent = '✓ ' + name + ' ×';
      btn.addEventListener('click', () => {
        customSkills.splice(idx, 1);
        renderSkills();
      });
      cloud.appendChild(btn);
    });
  }

  function addCustom() {
    const raw = customInput.value.replace(/\s+/g, ' ').trim();
    if (!raw) return;
    const lower = raw.toLowerCase();
    const existing = allSkills.find((s) => s.SkillName.toLowerCase() === lower);
    if (existing) {
      selectedIds.add(existing.Skill_ID);
      customInput.value = '';
      renderSkills();
      return;
    }
    if (!customSkills.some((s) => s.toLowerCase() === lower)) {
      customSkills.push(raw);
    }
    customInput.value = '';
    renderSkills();
  }

  addBtn.addEventListener('click', addCustom);
  customInput.addEventListener('keydown', (e) => {
    if (e.key === 'Enter') {
      e.preventDefault();
      addCustom();
    }
  });

  fileInput.addEventListener('change', () => {
    const f = fileInput.files && fileInput.files[0];
    if (!f) return;
    const r = new FileReader();
    r.onload = (ev) => { preview.innerHTML = '<img src="' + ev.target.result + '" alt="Preview">'; };
    r.readAsDataURL(f);
  });

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    alertBox.className = 'alert';
    alertBox.textContent = '';

    const fd = new FormData();
    fd.append('phone_no', document.getElementById('stu-phone').value.trim());
    fd.append('selected_skill_ids', JSON.stringify(Array.from(selectedIds)));
    fd.append('custom_skills', JSON.stringify(customSkills));
    if (fileInput.files && fileInput.files[0]) {
      fd.append('profile_picture', fileInput.files[0]);
    }

    const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    UniLinkUI.setButtonState(saveBtn, 'loading', 'Saving...');

    try {
      const res = await fetch('api/student/update_profile.php', {
        method: 'POST',
        headers: { 'X-CSRF-Token': csrf },
        body: fd,
        credentials: 'same-origin',
      });
      const data = await res.json();
      if (!data.success) {
        UniLinkUI.setButtonState(saveBtn, 'idle');
        alertBox.className = 'alert alert--error is-visible';
        alertBox.textContent = data.message || 'Unable to save profile.';
        return;
      }
      UniLinkUI.setButtonState(saveBtn, 'success', 'Saved');
      await UniLinkUI.wait(650);
      window.location.reload();
    } catch (err) {
      UniLinkUI.setButtonState(saveBtn, 'idle');
      alertBox.className = 'alert alert--error is-visible';
      alertBox.textContent = 'Network error.';
    }
  });

  renderSkills();
})();
</script>
HTML;

render_student_footer($profileScript);
