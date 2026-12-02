<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/includes/lecturer_helpers.php';
require_once __DIR__ . '/includes/lecturer_layout.php';

$user       = require_lecturer();
$conn       = get_db();
$lecturer   = get_lecturer_profile($conn, (string) $user['Account_ID']);
$activeTerm = get_active_term($conn);

$unreadStmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM NOTIFICATION WHERE Account_ID = ? AND IsRead = 0");
$unreadStmt->bind_param('s', $user['Account_ID']);
$unreadStmt->execute();
$unreadCount = (int) ($unreadStmt->get_result()->fetch_assoc()['cnt'] ?? 0);
$unreadStmt->close();

$fullName       = (string) ($lecturer['TutorName'] ?? 'Lecturer');
$initials       = get_user_initials($fullName);
$profilePicture = $lecturer['ProfilePicture'] ?? null;

render_lecturer_header([
    'title'       => 'My Profile',
    'activeNav'   => 'profile',
    'lecturer'    => $lecturer,
    'activeTerm'  => $activeTerm,
    'unreadCount' => $unreadCount,
]);
?>

<div class="page-header">
  <div>
    <h1 class="page-title">My Profile</h1>
    <p class="page-subtitle">View your campus record and update your office contact details.</p>
  </div>
</div>

<div class="profile-grid">
  <section class="card" style="text-align:center;">
    <div class="avatar-lg" id="profile-avatar-preview">
      <?php if (!empty($profilePicture)): ?>
        <img src="<?= e($profilePicture) ?>" alt="<?= e($fullName) ?>">
      <?php else: ?>
        <?= e($initials) ?>
      <?php endif; ?>
    </div>
    <h2 style="margin:0 0 4px;font-size:17px;font-weight:600;"><?= e($fullName) ?></h2>
    <p style="margin:0 0 12px;font-size:13px;color:var(--text-secondary);"><?= e($lecturer['StaffNumber'] ?? '') ?></p>
    <span class="badge badge--blue">Lecturer</span>

    <div style="margin-top:18px;">
      <label for="profile-picture-input" class="btn btn--secondary btn--sm" style="cursor:pointer;">
        Change Avatar
      </label>
      <input type="file" id="profile-picture-input" accept="image/png,image/jpeg,image/webp" style="display:none;">
      <p class="form-hint" style="margin-top:8px;">JPG, PNG, or WEBP up to 2 MB.</p>
    </div>
  </section>

  <section class="card">
    <h2 class="card-title" style="margin-bottom:16px;">Lecturer Information</h2>

    <div id="profile-alert" class="alert" role="alert" style="margin-bottom:16px;"></div>

    <form id="profile-form" style="display:flex;flex-direction:column;gap:14px;" novalidate>
      <div class="form-grid-2">
        <div class="form-group">
          <label class="form-label">Full Name</label>
          <input type="text" class="form-input" value="<?= e($lecturer['TutorName'] ?? '') ?>" readonly>
        </div>
        <div class="form-group">
          <label class="form-label">Staff Number</label>
          <input type="text" class="form-input" value="<?= e($lecturer['StaffNumber'] ?? '') ?>" readonly>
        </div>
      </div>

      <div class="form-grid-2">
        <div class="form-group">
          <label class="form-label">Campus Email</label>
          <input type="email" class="form-input" value="<?= e($lecturer['Email'] ?? '') ?>" readonly>
        </div>
        <div class="form-group">
          <label class="form-label">Faculty</label>
          <input type="text" class="form-input" value="<?= e($lecturer['FacultyName'] ?? '') ?>" readonly>
        </div>
      </div>

      <div class="form-grid-2">
        <div class="form-group">
          <label for="phone-no" class="form-label">Phone Number</label>
          <input type="text" id="phone-no" name="phone_no" class="form-input" maxlength="20" value="<?= e($lecturer['PhoneNo'] ?? '') ?>" placeholder="e.g. +60123456789">
        </div>
        <div class="form-group">
          <label for="office-location" class="form-label">Office Location</label>
          <input type="text" id="office-location" name="office_location" class="form-input" maxlength="100" value="<?= e($lecturer['OfficeLocation'] ?? '') ?>" placeholder="e.g. Block B, Level 3, Room B3-12">
        </div>
      </div>

      <div style="display:flex;justify-content:flex-end;margin-top:4px;">
        <button type="submit" id="save-profile-btn" class="btn btn--primary">Save Profile</button>
      </div>
    </form>
  </section>
</div>

<?php
$profileScript = <<<'HTML'
<script>
(function () {
  const fileInput = document.getElementById('profile-picture-input');
  const preview = document.getElementById('profile-avatar-preview');
  const form = document.getElementById('profile-form');
  const alertBox = document.getElementById('profile-alert');
  const saveBtn = document.getElementById('save-profile-btn');

  fileInput.addEventListener('change', () => {
    const file = fileInput.files && fileInput.files[0];
    if (!file) return;
    const reader = new FileReader();
    reader.onload = (e) => {
      preview.innerHTML = '<img src="' + e.target.result + '" alt="Preview">';
    };
    reader.readAsDataURL(file);
  });

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    alertBox.className = 'alert';
    alertBox.textContent = '';

    const fd = new FormData();
    fd.append('phone_no', document.getElementById('phone-no').value.trim());
    fd.append('office_location', document.getElementById('office-location').value.trim());
    if (fileInput.files && fileInput.files[0]) {
      fd.append('profile_picture', fileInput.files[0]);
    }

    const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    UniLinkUI.setButtonState(saveBtn, 'loading', 'Saving...');

    try {
      const res = await fetch('api/lecturer/update_profile.php', {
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
      alertBox.textContent = 'Network error. Please try again.';
    }
  });
})();
</script>
HTML;

render_lecturer_footer($profileScript);
