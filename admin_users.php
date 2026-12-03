<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/includes/admin_helpers.php';
require_once __DIR__ . '/includes/admin_layout.php';

$user        = require_admin();
$conn        = get_db();
$admin       = get_admin_profile($conn, (string) $user['Account_ID']);
$allTerms    = get_all_academic_terms($conn);
$workingTerm = get_admin_working_term($conn);

$rawTab     = (string) ($_GET['tab'] ?? 'students');
$activeTab  = in_array($rawTab, ['students', 'lecturers', 'admins'], true) ? $rawTab : 'students';
$q          = trim((string) ($_GET['q'] ?? ''));
$fMajor     = trim((string) ($_GET['major_id'] ?? ''));
$fFaculty   = trim((string) ($_GET['faculty_id'] ?? ''));
$fReg       = trim((string) ($_GET['reg'] ?? ''));
$fStatus    = trim((string) ($_GET['status'] ?? ''));

$faculties = $conn->query("SELECT Faculty_ID, FacultyName FROM FACULTY ORDER BY FacultyName ASC")->fetch_all(MYSQLI_ASSOC);
$degrees   = $conn->query("SELECT Degree_ID, Faculty_ID, DegreeName, StudyLevel FROM DEGREE ORDER BY StudyLevel ASC, DegreeName ASC")->fetch_all(MYSQLI_ASSOC);
$majors    = $conn->query("
    SELECT m.Major_ID, m.Degree_ID, m.MajorName, d.Faculty_ID, d.DegreeName, d.StudyLevel
    FROM MAJOR m
    INNER JOIN DEGREE d ON d.Degree_ID = m.Degree_ID
    ORDER BY m.MajorName ASC
")->fetch_all(MYSQLI_ASSOC);

// Fetch Students
$sWhere  = ["a.UserRole = 'STUDENT'"];
$sTypes  = '';
$sParams = [];
if ($q !== '') {
    $like     = '%' . $q . '%';
    $sWhere[] = "(s.StudentName LIKE ? OR s.MatricNumber LIKE ? OR a.Email LIKE ?)";
    $sTypes  .= 'sss';
    array_push($sParams, $like, $like, $like);
}
if ($fMajor !== '') {
    $sWhere[]  = "s.Major_ID = ?";
    $sTypes   .= 's';
    $sParams[] = $fMajor;
}
if ($fReg !== '') {
    $sWhere[]  = "a.IsRegistered = ?";
    $sTypes   .= 'i';
    $sParams[] = (int) $fReg;
}
if ($fStatus !== '') {
    $sWhere[]  = "a.AccountStatus = ?";
    $sTypes   .= 's';
    $sParams[] = $fStatus;
}

$sSql = "
    SELECT a.Account_ID, a.Email, a.PhoneNo, a.IsRegistered, a.AccountStatus, a.MustChangePassword,
           s.Student_ID, s.StudentName, s.MatricNumber, s.Gender, s.Nationality,
           s.Major_ID, m.MajorName,
           d.Degree_ID, d.DegreeName, d.StudyLevel,
           f.Faculty_ID, f.FacultyName
    FROM ACCOUNT a
    INNER JOIN STUDENT s ON s.Account_ID = a.Account_ID
    INNER JOIN MAJOR m ON m.Major_ID = s.Major_ID
    INNER JOIN DEGREE d ON d.Degree_ID = m.Degree_ID
    INNER JOIN FACULTY f ON f.Faculty_ID = d.Faculty_ID
    WHERE " . implode(' AND ', $sWhere) . "
    ORDER BY s.MatricNumber ASC
";
$sStmt = $conn->prepare($sSql);
if ($sTypes !== '') $sStmt->bind_param($sTypes, ...$sParams);
$sStmt->execute();
$students = $sStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$sStmt->close();

// Fetch Lecturers
$lWhere  = ["a.UserRole = 'LECTURER'"];
$lTypes  = '';
$lParams = [];
if ($q !== '') {
    $like     = '%' . $q . '%';
    $lWhere[] = "(t.TutorName LIKE ? OR t.StaffNumber LIKE ? OR a.Email LIKE ?)";
    $lTypes  .= 'sss';
    array_push($lParams, $like, $like, $like);
}
if ($fFaculty !== '') {
    $lWhere[]  = "t.Faculty_ID = ?";
    $lTypes   .= 's';
    $lParams[] = $fFaculty;
}
if ($fReg !== '') {
    $lWhere[]  = "a.IsRegistered = ?";
    $lTypes   .= 'i';
    $lParams[] = (int) $fReg;
}
if ($fStatus !== '') {
    $lWhere[]  = "a.AccountStatus = ?";
    $lTypes   .= 's';
    $lParams[] = $fStatus;
}

$lSql = "
    SELECT a.Account_ID, a.Email, a.PhoneNo, a.IsRegistered, a.AccountStatus, a.MustChangePassword,
           t.Tutor_ID, t.TutorName, t.StaffNumber, t.Faculty_ID, t.OfficeLocation, f.FacultyName
    FROM ACCOUNT a
    INNER JOIN TUTOR t ON t.Account_ID = a.Account_ID
    INNER JOIN FACULTY f ON f.Faculty_ID = t.Faculty_ID
    WHERE " . implode(' AND ', $lWhere) . "
    ORDER BY t.StaffNumber ASC
";
$lStmt = $conn->prepare($lSql);
if ($lTypes !== '') $lStmt->bind_param($lTypes, ...$lParams);
$lStmt->execute();
$lecturers = $lStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$lStmt->close();

// Fetch Admins
$aWhere  = ["a.UserRole = 'ADMIN'"];
$aTypes  = '';
$aParams = [];
if ($q !== '') {
    $like     = '%' . $q . '%';
    $aWhere[] = "(ad.AdminName LIKE ? OR ad.StaffNumber LIKE ? OR a.Email LIKE ?)";
    $aTypes  .= 'sss';
    array_push($aParams, $like, $like, $like);
}
if ($fStatus !== '') {
    $aWhere[]  = "a.AccountStatus = ?";
    $aTypes   .= 's';
    $aParams[] = $fStatus;
}
$aSql = "
    SELECT a.Account_ID, a.Email, a.PhoneNo, a.IsRegistered, a.AccountStatus, a.MustChangePassword,
           ad.Admin_ID, ad.AdminName, ad.StaffNumber, ad.Department
    FROM ACCOUNT a
    INNER JOIN ADMIN ad ON ad.Account_ID = a.Account_ID
    WHERE " . implode(' AND ', $aWhere) . "
    ORDER BY ad.StaffNumber ASC
";
$aStmt = $conn->prepare($aSql);
if ($aTypes !== '') $aStmt->bind_param($aTypes, ...$aParams);
$aStmt->execute();
$admins = $aStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$aStmt->close();

render_admin_header([
    'title'       => 'User Accounts',
    'activeNav'   => 'users',
    'admin'       => $admin,
    'workingTerm' => $workingTerm,
    'allTerms'    => $allTerms,
]);
?>

<div class="page-header">
  <div>
    <h1 class="page-title">User Accounts</h1>
    <p class="page-subtitle">Manage Students, Lecturers, and Administrators across UniLink.</p>
  </div>
  <div class="tabs-bar" data-tab-group="user-role-tabs">
    <button type="button" class="tab-btn <?= $activeTab === 'students' ? 'is-active' : '' ?>" data-tab-target="students">Students (<?= count($students) ?>)</button>
    <button type="button" class="tab-btn <?= $activeTab === 'lecturers' ? 'is-active' : '' ?>" data-tab-target="lecturers">Lecturers (<?= count($lecturers) ?>)</button>
    <button type="button" class="tab-btn <?= $activeTab === 'admins' ? 'is-active' : '' ?>" data-tab-target="admins">Admins (<?= count($admins) ?>)</button>
  </div>
</div>

<!-- Search & Filter Bar -->
<form method="GET" action="admin_users.php" class="card" style="margin-bottom:18px;padding:16px 18px;">
  <input type="hidden" name="tab" id="filter-tab-input" value="<?= e($activeTab) ?>">
  <div class="filter-bar" style="margin-bottom:0;">
    <input type="search" name="q" class="form-input" value="<?= e($q) ?>" placeholder="Search name, email, matric or staff no...">
    <select name="major_id" class="form-select">
      <option value="">All Majors</option>
      <?php foreach ($majors as $mj): ?>
        <option value="<?= e($mj['Major_ID']) ?>" <?= $fMajor === $mj['Major_ID'] ? 'selected' : '' ?>><?= e($mj['MajorName']) ?></option>
      <?php endforeach; ?>
    </select>
    <select name="reg" class="form-select">
      <option value="">All Registration</option>
      <option value="1" <?= $fReg === '1' ? 'selected' : '' ?>>Registered</option>
      <option value="0" <?= $fReg === '0' ? 'selected' : '' ?>>Pending Registration</option>
    </select>
    <select name="status" class="form-select">
      <option value="">All Account Status</option>
      <option value="ACTIVE" <?= $fStatus === 'ACTIVE' ? 'selected' : '' ?>>ACTIVE</option>
      <option value="INACTIVE" <?= $fStatus === 'INACTIVE' ? 'selected' : '' ?>>INACTIVE</option>
    </select>
    <button type="submit" class="btn btn--primary">Filter</button>
    <?php if ($q !== '' || $fMajor !== '' || $fReg !== '' || $fStatus !== ''): ?>
      <a href="admin_users.php?tab=<?= e($activeTab) ?>" class="btn btn--secondary">Reset</a>
    <?php endif; ?>
  </div>
</form>

<!-- TAB 1: STUDENTS -->
<div class="tab-panel <?= $activeTab === 'students' ? 'is-active' : '' ?>" data-tab-panel="user-role-tabs" data-tab-name="students">
  <section class="card">
    <div class="card-header">
      <h2 class="card-title">Students</h2>
      <div class="table-actions">
        <button type="button" class="btn btn--secondary btn--sm" onclick="AdminUI.openModal('csv-import-modal')">Bulk Import CSV</button>
        <button type="button" class="btn btn--primary btn--sm" onclick="openUserModal('STUDENT')">+ Add Student</button>
      </div>
    </div>
    <div class="table-wrap">
      <table class="data-table">
        <thead><tr><th>Matric No.</th><th>Name &amp; Email</th><th>Major</th><th>Registration</th><th>Status</th><th>Actions</th></tr></thead>
        <tbody>
          <?php foreach ($students as $st): ?>
            <tr>
              <td><strong><?= e($st['MatricNumber']) ?></strong></td>
              <td>
                <div style="font-weight:500;"><?= e($st['StudentName']) ?></div>
                <div style="font-size:12px;color:var(--text-secondary);"><?= e($st['Email']) ?></div>
              </td>
              <td>
                <div style="font-weight:500;"><?= e($st['MajorName']) ?></div>
                <div style="font-size:12px;color:var(--text-secondary);"><?= e($st['StudyLevel'] . ' · ' . $st['DegreeName']) ?></div>
              </td>
              <td>
                <span class="badge <?= (int) $st['IsRegistered'] === 1 ? 'badge--green' : 'badge--amber' ?>">
                  <?= (int) $st['IsRegistered'] === 1 ? 'Registered' : 'Pending OTP' ?>
                </span>
              </td>
              <td>
                <span class="badge <?= $st['AccountStatus'] === 'ACTIVE' ? 'badge--green' : 'badge--red' ?>">
                  <?= e($st['AccountStatus']) ?>
                </span>
              </td>
              <td>
                <div class="table-actions">
                  <?php if ($st['AccountStatus'] === 'ACTIVE'): ?>
                    <a href="admin_enrollments.php?enroll_student=<?= urlencode((string) $st['Student_ID']) ?>" class="btn btn--primary btn--sm">Enroll</a>
                  <?php endif; ?>
                  <button type="button" class="btn btn--secondary btn--sm" onclick='openUserModal("STUDENT", <?= json_encode($st, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>Edit</button>
                  <button type="button" class="btn btn--secondary btn--sm" onclick='openResetPwModal(<?= json_encode(["Account_ID" => $st["Account_ID"], "Name" => $st["StudentName"], "Email" => $st["Email"]], JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>Reset Password</button>
                  <button type="button" class="btn <?= $st['AccountStatus'] === 'ACTIVE' ? 'btn--danger-outline' : 'btn--primary' ?> btn--sm toggle-status-btn" data-acc-id="<?= e($st['Account_ID']) ?>">
                    <?= $st['AccountStatus'] === 'ACTIVE' ? 'Deactivate' : 'Reactivate' ?>
                  </button>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>
</div>

<!-- TAB 2: LECTURERS -->
<div class="tab-panel <?= $activeTab === 'lecturers' ? 'is-active' : '' ?>" data-tab-panel="user-role-tabs" data-tab-name="lecturers">
  <section class="card">
    <div class="card-header">
      <h2 class="card-title">Lecturers</h2>
      <button type="button" class="btn btn--primary btn--sm" onclick="openUserModal('LECTURER')">+ Add Lecturer</button>
    </div>
    <div class="table-wrap">
      <table class="data-table">
        <thead><tr><th>Staff No.</th><th>Name &amp; Email</th><th>Faculty &amp; Office</th><th>Registration</th><th>Status</th><th>Actions</th></tr></thead>
        <tbody>
          <?php foreach ($lecturers as $lec): ?>
            <tr>
              <td><strong><?= e($lec['StaffNumber']) ?></strong></td>
              <td>
                <div style="font-weight:500;"><?= e($lec['TutorName']) ?></div>
                <div style="font-size:12px;color:var(--text-secondary);"><?= e($lec['Email']) ?></div>
              </td>
              <td>
                <div><?= e($lec['FacultyName']) ?></div>
                <div style="font-size:12px;color:var(--text-secondary);"><?= e($lec['OfficeLocation'] ?? '-') ?></div>
              </td>
              <td>
                <span class="badge <?= (int) $lec['IsRegistered'] === 1 ? 'badge--green' : 'badge--amber' ?>">
                  <?= (int) $lec['IsRegistered'] === 1 ? 'Registered' : 'Pending OTP' ?>
                </span>
              </td>
              <td><span class="badge <?= $lec['AccountStatus'] === 'ACTIVE' ? 'badge--green' : 'badge--red' ?>"><?= e($lec['AccountStatus']) ?></span></td>
              <td>
                <div class="table-actions">
                  <button type="button" class="btn btn--secondary btn--sm" onclick='openUserModal("LECTURER", <?= json_encode($lec, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>Edit</button>
                  <button type="button" class="btn btn--secondary btn--sm" onclick='openResetPwModal(<?= json_encode(["Account_ID" => $lec["Account_ID"], "Name" => $lec["TutorName"], "Email" => $lec["Email"]], JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>Reset Password</button>
                  <button type="button" class="btn <?= $lec['AccountStatus'] === 'ACTIVE' ? 'btn--danger-outline' : 'btn--primary' ?> btn--sm toggle-status-btn" data-acc-id="<?= e($lec['Account_ID']) ?>">
                    <?= $lec['AccountStatus'] === 'ACTIVE' ? 'Deactivate' : 'Reactivate' ?>
                  </button>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>
</div>

<!-- TAB 3: ADMINS -->
<div class="tab-panel <?= $activeTab === 'admins' ? 'is-active' : '' ?>" data-tab-panel="user-role-tabs" data-tab-name="admins">
  <section class="card">
    <div class="card-header">
      <h2 class="card-title">Administrators</h2>
      <button type="button" class="btn btn--primary btn--sm" onclick="openUserModal('ADMIN')">+ Add Admin</button>
    </div>
    <div class="table-wrap">
      <table class="data-table">
        <thead><tr><th>Staff No.</th><th>Name &amp; Email</th><th>Department</th><th>Status</th><th>Actions</th></tr></thead>
        <tbody>
          <?php foreach ($admins as $ad): ?>
            <?php $isSelf = ($ad['Account_ID'] === $user['Account_ID']); ?>
            <tr>
              <td><strong><?= e($ad['StaffNumber'] ?? '-') ?></strong></td>
              <td>
                <div style="font-weight:500;"><?= e($ad['AdminName']) ?> <?= $isSelf ? '<span class="badge badge--blue">You</span>' : '' ?></div>
                <div style="font-size:12px;color:var(--text-secondary);"><?= e($ad['Email']) ?></div>
              </td>
              <td><?= e($ad['Department'] ?? '-') ?></td>
              <td><span class="badge <?= $ad['AccountStatus'] === 'ACTIVE' ? 'badge--green' : 'badge--red' ?>"><?= e($ad['AccountStatus']) ?></span></td>
              <td>
                <div class="table-actions">
                  <button type="button" class="btn btn--secondary btn--sm" onclick='openUserModal("ADMIN", <?= json_encode($ad, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>Edit</button>
                  <button type="button" class="btn btn--secondary btn--sm" onclick='openResetPwModal(<?= json_encode(["Account_ID" => $ad["Account_ID"], "Name" => $ad["AdminName"], "Email" => $ad["Email"]], JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>Reset Password</button>
                  <button type="button" class="btn <?= $ad['AccountStatus'] === 'ACTIVE' ? 'btn--danger-outline' : 'btn--primary' ?> btn--sm toggle-status-btn" data-acc-id="<?= e($ad['Account_ID']) ?>" <?= $isSelf ? 'disabled title="Cannot deactivate your own account"' : '' ?>>
                    <?= $ad['AccountStatus'] === 'ACTIVE' ? 'Deactivate' : 'Reactivate' ?>
                  </button>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>
</div>

<!-- Add / Edit User Modal -->
<div id="user-modal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="um-title">
  <div class="modal">
    <div class="modal-header">
      <h2 id="um-title" class="modal-title">Add User</h2>
      <button type="button" class="icon-btn" data-close-modal="user-modal" aria-label="Close modal">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
      </button>
    </div>
    <form id="user-form" novalidate>
      <div class="modal-body">
        <div id="um-alert" class="alert alert--error" role="alert"></div>
        <input type="hidden" id="um-acc-id" value="">
        <input type="hidden" id="um-role" value="STUDENT">

        <div class="form-grid-2">
          <div class="form-group">
            <label for="um-id-num" class="form-label" id="um-id-label">Matric Number</label>
            <input type="text" id="um-id-num" class="form-input" required>
          </div>
          <div class="form-group">
            <label for="um-name" class="form-label">Full Name</label>
            <input type="text" id="um-name" class="form-input" required>
          </div>
        </div>

        <div class="form-grid-2">
          <div class="form-group">
            <label for="um-email" class="form-label">Campus Email</label>
            <input type="email" id="um-email" class="form-input" required>
          </div>
          <div class="form-group">
            <label for="um-phone" class="form-label">Phone Number</label>
            <input type="text" id="um-phone" class="form-input">
          </div>
        </div>

        <!-- Student Fields -->
        <div id="um-student-fields" class="form-grid-2">
          <div class="form-group">
            <label for="um-stu-faculty" class="form-label">Faculty</label>
            <select id="um-stu-faculty" class="form-select">
              <?php foreach ($faculties as $f): ?>
                <option value="<?= e($f['Faculty_ID']) ?>"><?= e($f['FacultyName']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group">
            <label for="um-stu-level" class="form-label">Study Level</label>
            <select id="um-stu-level" class="form-select"></select>
          </div>
          <div class="form-group">
            <label for="um-stu-degree" class="form-label">Degree</label>
            <select id="um-stu-degree" class="form-select"></select>
          </div>
          <div class="form-group">
            <label for="um-major" class="form-label">Major</label>
            <select id="um-major" class="form-select"></select>
          </div>
          <div class="form-group">
            <label for="um-gender" class="form-label">Gender</label>
            <select id="um-gender" class="form-select">
              <option value="Male">Male</option>
              <option value="Female">Female</option>
            </select>
          </div>
          <div class="form-group">
            <label for="um-nationality" class="form-label">Nationality</label>
            <input type="text" id="um-nationality" class="form-input" value="Malaysian">
          </div>
        </div>

        <!-- Lecturer Fields -->
        <div id="um-lecturer-fields" class="form-grid-2" style="display:none;">
          <div class="form-group">
            <label for="um-faculty" class="form-label">Faculty</label>
            <select id="um-faculty" class="form-select">
              <?php foreach ($faculties as $f): ?>
                <option value="<?= e($f['Faculty_ID']) ?>"><?= e($f['FacultyName']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group">
            <label for="um-office" class="form-label">Office Location</label>
            <input type="text" id="um-office" class="form-input" placeholder="Block B, Room B3-12">
          </div>
        </div>

        <!-- Admin Fields -->
        <div id="um-admin-fields" class="form-group" style="display:none;">
          <label for="um-dept" class="form-label">Department</label>
          <input type="text" id="um-dept" class="form-input" value="FCSIT Academic Office">
        </div>

        <!-- Activation Mode (Create only) -->
        <div id="um-activation-wrap" class="form-group" style="padding-top:8px;border-top:1px solid var(--border);">
          <label class="form-label">Account Activation</label>
          <div id="um-otp-radio-row" class="radio-row">
            <label class="radio-pill"><input type="radio" name="um_act_mode" value="otp" checked><span>Pre-insert for OTP Self-Registration</span></label>
            <label class="radio-pill"><input type="radio" name="um_act_mode" value="immediate"><span>Activate Immediately with Password</span></label>
          </div>
          <div id="um-pw-box" class="sub-box" style="margin-top:8px;">
            <div class="form-group" style="margin-bottom:8px;">
              <label for="um-init-pw" class="form-label">Initial Password</label>
              <div style="display:flex;gap:8px;">
                <input type="text" id="um-init-pw" class="form-input" placeholder="Min 8 characters">
                <button type="button" id="um-gen-pw-btn" class="btn btn--secondary btn--sm">Auto-Generate</button>
              </div>
            </div>
            <label style="font-size:12.5px;display:inline-flex;align-items:center;gap:6px;">
              <input type="checkbox" id="um-send-email" checked style="accent-color:var(--accent);">
              Send initial password via PHPMailer email
            </label>
          </div>
        </div>
      </div>

      <div class="modal-footer">
        <button type="button" class="btn btn--secondary" data-close-modal="user-modal">Cancel</button>
        <button type="submit" id="um-submit-btn" class="btn btn--primary">Save User</button>
      </div>
    </form>
  </div>
</div>

<!-- Help Reset Password Modal -->
<div id="reset-pw-modal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="rpw-title">
  <div class="modal modal--sm">
    <div class="modal-header">
      <h2 id="rpw-title" class="modal-title">Help Reset Password</h2>
      <button type="button" class="icon-btn" data-close-modal="reset-pw-modal" aria-label="Close modal">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
      </button>
    </div>
    <form id="reset-pw-form" novalidate>
      <div class="modal-body">
        <div id="rpw-alert" class="alert alert--error" role="alert"></div>
        <input type="hidden" id="rpw-acc-id" value="">
        <p class="form-hint">Issuing a temporary password for <strong id="rpw-user-label"></strong>. User will be prompted to change it after login.</p>

        <div class="form-group">
          <label for="rpw-password" class="form-label">Temporary Password</label>
          <div style="display:flex;gap:8px;">
            <input type="text" id="rpw-password" class="form-input" placeholder="Min 8 characters" required>
            <button type="button" id="rpw-autogen-btn" class="btn btn--secondary btn--sm">Auto-Generate</button>
          </div>
        </div>

        <label style="font-size:13px;display:inline-flex;align-items:center;gap:6px;cursor:pointer;">
          <input type="checkbox" id="rpw-send-email" checked style="accent-color:var(--accent);">
          Send new temporary password to user's email via PHPMailer
        </label>

        <div id="rpw-result-box" style="display:none;background:var(--success-soft);border:1px solid var(--success-border);border-radius:10px;padding:12px;">
          <div style="font-size:12px;color:#065F46;margin-bottom:4px;">Temporary Password Ready:</div>
          <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;">
            <code id="rpw-temp-display" style="font-size:15px;font-weight:700;color:#047857;"></code>
            <button type="button" id="rpw-copy-btn" class="btn btn--secondary btn--sm">Copy</button>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn--secondary" data-close-modal="reset-pw-modal">Close</button>
        <button type="submit" id="rpw-submit-btn" class="btn btn--primary">Reset Password</button>
      </div>
    </form>
  </div>
</div>

<!-- Bulk Import Students CSV Modal -->
<div id="csv-import-modal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="cim-title">
  <div class="modal">
    <div class="modal-header">
      <h2 id="cim-title" class="modal-title">Bulk Import Students via CSV</h2>
      <button type="button" class="icon-btn" data-close-modal="csv-import-modal" aria-label="Close modal">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
      </button>
    </div>
    <div class="modal-body">
      <div id="cim-alert" class="alert alert--error" role="alert"></div>
      <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;">
        <p class="form-hint">Columns: <code>MatricNumber, StudentName, Email, PhoneNo, Gender, Nationality, MajorName</code></p>
        <button type="button" id="download-stu-csv-sample" class="btn btn--ghost">Download Sample CSV</button>
      </div>
      <div style="display:flex;gap:8px;align-items:center;">
        <input type="file" id="cim-file" accept=".csv,text/csv" class="form-input" style="flex:1;padding:7px;">
        <button type="button" id="cim-preview-btn" class="btn btn--secondary btn--sm">Preview</button>
      </div>
      <div id="cim-preview-summary" style="font-size:13px;"></div>
    </div>
    <div class="modal-footer">
      <button type="button" class="btn btn--secondary" data-close-modal="csv-import-modal">Cancel</button>
      <button type="button" id="cim-confirm-btn" class="btn btn--primary" style="display:none;">Import Valid Students</button>
    </div>
  </div>
</div>

<?php
$degreesJson = json_encode($degrees, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
$majorsJson  = json_encode($majors, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);

$academicDataScript = "<script>window.__USER_ACADEMIC_DATA__ = { degrees: {$degreesJson}, majors: {$majorsJson} };</script>\n";

$usersScript = $academicDataScript . <<<'HTML'
<script>
(function () {
  const academicData = window.__USER_ACADEMIC_DATA__ || { degrees: [], majors: [] };
  const stuFacultyEl = document.getElementById('um-stu-faculty');
  const stuLevelEl   = document.getElementById('um-stu-level');
  const stuDegreeEl  = document.getElementById('um-stu-degree');
  const stuMajorEl   = document.getElementById('um-major');

  function populateStuMajors(degreeId, desiredMajorId) {
    if (!stuMajorEl) return;
    const list = academicData.majors.filter((m) => m.Degree_ID === degreeId);
    if (list.length === 0) {
      stuMajorEl.innerHTML = '<option value="">No majors offered under this degree</option>';
      stuMajorEl.value = '';
      return;
    }
    stuMajorEl.innerHTML = list.map((m) =>
      '<option value="' + UniLinkUI.escapeHtml(m.Major_ID) + '">' + UniLinkUI.escapeHtml(m.MajorName) + '</option>'
    ).join('');
    if (desiredMajorId && list.some((m) => m.Major_ID === desiredMajorId)) {
      stuMajorEl.value = desiredMajorId;
    } else {
      stuMajorEl.value = list[0].Major_ID;
    }
  }

  function populateStuDegrees(facultyId, level, desiredDegreeId, desiredMajorId) {
    if (!stuDegreeEl) return;
    const list = academicData.degrees.filter((d) => d.Faculty_ID === facultyId && d.StudyLevel === level);
    if (list.length === 0) {
      stuDegreeEl.innerHTML = '<option value="">No degrees available</option>';
      stuDegreeEl.value = '';
      populateStuMajors('', '');
      return;
    }
    stuDegreeEl.innerHTML = list.map((d) =>
      '<option value="' + UniLinkUI.escapeHtml(d.Degree_ID) + '">' + UniLinkUI.escapeHtml(d.DegreeName) + '</option>'
    ).join('');
    const chosenDegreeId = (desiredDegreeId && list.some((d) => d.Degree_ID === desiredDegreeId))
      ? desiredDegreeId
      : list[0].Degree_ID;
    stuDegreeEl.value = chosenDegreeId;
    populateStuMajors(chosenDegreeId, desiredMajorId);
  }

  function populateStuLevels(facultyId, desiredLevel, desiredDegreeId, desiredMajorId) {
    if (!stuLevelEl) return;
    const levels = Array.from(new Set(
      academicData.degrees
        .filter((d) => d.Faculty_ID === facultyId)
        .map((d) => d.StudyLevel)
    ));
    if (levels.length === 0) {
      stuLevelEl.innerHTML = '<option value="">No study levels offered</option>';
      stuLevelEl.value = '';
      populateStuDegrees('', '', '', '');
      return;
    }
    stuLevelEl.innerHTML = levels.map((lvl) =>
      '<option value="' + UniLinkUI.escapeHtml(lvl) + '">' + UniLinkUI.escapeHtml(lvl) + '</option>'
    ).join('');
    const chosenLevel = (desiredLevel && levels.includes(desiredLevel)) ? desiredLevel : levels[0];
    stuLevelEl.value = chosenLevel;
    populateStuDegrees(facultyId, chosenLevel, desiredDegreeId, desiredMajorId);
  }

  function initStudentHierarchy(facultyId, level, degreeId, majorId) {
    if (!stuFacultyEl) return;
    const fallbackFac = stuFacultyEl.options.length > 0 ? stuFacultyEl.options[0].value : '';
    const chosenFac = (facultyId && Array.from(stuFacultyEl.options).some((o) => o.value === facultyId))
      ? facultyId
      : fallbackFac;
    stuFacultyEl.value = chosenFac;
    populateStuLevels(chosenFac, level || '', degreeId || '', majorId || '');
  }

  if (stuFacultyEl) {
    stuFacultyEl.addEventListener('change', () => populateStuLevels(stuFacultyEl.value, '', '', ''));
  }
  if (stuLevelEl) {
    stuLevelEl.addEventListener('change', () => populateStuDegrees(stuFacultyEl.value, stuLevelEl.value, '', ''));
  }
  if (stuDegreeEl) {
    stuDegreeEl.addEventListener('change', () => populateStuMajors(stuDegreeEl.value, ''));
  }

  function genRandomPass() {
    const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789!@#$';
    let out = '';
    for (let i = 0; i < 12; i++) out += chars[Math.floor(Math.random() * chars.length)];
    return out;
  }

  document.querySelectorAll('[data-tab-group="user-role-tabs"] .tab-btn').forEach((b) => {
    b.addEventListener('click', () => {
      document.getElementById('filter-tab-input').value = b.dataset.tabTarget;
    });
  });

  document.querySelectorAll('input[name="um_act_mode"]').forEach((r) => {
    r.addEventListener('change', () => {
      document.getElementById('um-pw-box').classList.toggle('is-visible', r.value === 'immediate' && r.checked);
    });
  });

  document.getElementById('um-gen-pw-btn').addEventListener('click', () => {
    document.getElementById('um-init-pw').value = genRandomPass();
  });

  window.openUserModal = function (role, item) {
    document.getElementById('um-alert').classList.remove('is-visible');
    const isEdit = Boolean(item);
    document.getElementById('um-role').value = role;
    document.getElementById('um-acc-id').value = isEdit ? item.Account_ID : '';
    document.getElementById('um-title').textContent = (isEdit ? 'Edit ' : 'Add ') + role.charAt(0) + role.slice(1).toLowerCase();

    document.getElementById('um-id-label').textContent = role === 'STUDENT' ? 'Matric Number' : 'Staff Number';
    document.getElementById('um-student-fields').style.display = role === 'STUDENT' ? 'grid' : 'none';
    document.getElementById('um-lecturer-fields').style.display = role === 'LECTURER' ? 'grid' : 'none';
    document.getElementById('um-admin-fields').style.display = role === 'ADMIN' ? 'flex' : 'none';

    const actWrap = document.getElementById('um-activation-wrap');
    actWrap.style.display = isEdit ? 'none' : 'flex';
    if (!isEdit) {
      if (role === 'ADMIN') {
        document.getElementById('um-otp-radio-row').style.display = 'none';
        document.querySelector('input[name="um_act_mode"][value="immediate"]').checked = true;
        document.getElementById('um-pw-box').classList.add('is-visible');
      } else {
        document.getElementById('um-otp-radio-row').style.display = 'flex';
        document.querySelector('input[name="um_act_mode"][value="otp"]').checked = true;
        document.getElementById('um-pw-box').classList.remove('is-visible');
      }
      document.getElementById('um-init-pw').value = '';
    }

    document.getElementById('um-email').value = item ? item.Email : '';
    document.getElementById('um-phone').value = item ? (item.PhoneNo || '') : '';
    if (role === 'STUDENT') {
      document.getElementById('um-id-num').value = item ? item.MatricNumber : '';
      document.getElementById('um-name').value = item ? item.StudentName : '';
      if (item) {
        initStudentHierarchy(item.Faculty_ID, item.StudyLevel, item.Degree_ID, item.Major_ID);
        document.getElementById('um-gender').value = item.Gender;
        document.getElementById('um-nationality').value = item.Nationality;
      } else {
        initStudentHierarchy('', '', '', '');
        document.getElementById('um-gender').value = 'Male';
        document.getElementById('um-nationality').value = 'Malaysian';
      }
    } else if (role === 'LECTURER') {
      document.getElementById('um-id-num').value = item ? item.StaffNumber : '';
      document.getElementById('um-name').value = item ? item.TutorName : '';
      if (item) {
        document.getElementById('um-faculty').value = item.Faculty_ID;
        document.getElementById('um-office').value = item.OfficeLocation || '';
      }
    } else {
      document.getElementById('um-id-num').value = item ? (item.StaffNumber || '') : '';
      document.getElementById('um-name').value = item ? item.AdminName : '';
      document.getElementById('um-dept').value = item ? (item.Department || 'FCSIT Academic Office') : 'FCSIT Academic Office';
    }

    UniLinkUI.setButtonState(document.getElementById('um-submit-btn'), 'idle', 'Save User');
    AdminUI.openModal('user-modal');
  };

  document.getElementById('user-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    const alertEl = document.getElementById('um-alert');
    const btn = document.getElementById('um-submit-btn');
    const accId = document.getElementById('um-acc-id').value;
    const role = document.getElementById('um-role').value;
    alertEl.classList.remove('is-visible');

    if (role === 'STUDENT' && !document.getElementById('um-major').value) {
      alertEl.textContent = 'Please select a valid Faculty, Study Level, Degree, and Major.';
      alertEl.classList.add('is-visible');
      return;
    }

    UniLinkUI.setButtonState(btn, 'loading', 'Saving User...');
    const payload = {
      action: accId ? 'update_user' : 'create_user',
      account_id: accId,
      role,
      id_number: document.getElementById('um-id-num').value.trim(),
      full_name: document.getElementById('um-name').value.trim(),
      email: document.getElementById('um-email').value.trim(),
      phone_no: document.getElementById('um-phone').value.trim(),
      major_id: document.getElementById('um-major').value,
      gender: document.getElementById('um-gender').value,
      nationality: document.getElementById('um-nationality').value.trim(),
      faculty_id: document.getElementById('um-faculty').value,
      office_location: document.getElementById('um-office').value.trim(),
      department: document.getElementById('um-dept').value.trim(),
      activation_mode: document.querySelector('input[name="um_act_mode"]:checked')?.value || 'otp',
      password: document.getElementById('um-init-pw').value,
      send_email: document.getElementById('um-send-email').checked,
    };

    try {
      const data = await UniLinkUI.apiPost('api/admin/users.php', payload);
      if (!data.success) {
        UniLinkUI.setButtonState(btn, 'idle');
        alertEl.textContent = data.message;
        alertEl.classList.add('is-visible');
        return;
      }
      UniLinkUI.setButtonState(btn, 'success', 'Saved');
      await UniLinkUI.wait(650);
      const tabMap = { STUDENT: 'students', LECTURER: 'lecturers', ADMIN: 'admins' };
      window.location.href = 'admin_users.php?tab=' + tabMap[role];
    } catch (err) {
      UniLinkUI.setButtonState(btn, 'idle');
      alertEl.textContent = 'Network error.';
      alertEl.classList.add('is-visible');
    }
  });

  // Soft Deactivate / Reactivate
  document.querySelectorAll('.toggle-status-btn').forEach((b) => {
    b.addEventListener('click', async () => {
      UniLinkUI.setButtonState(b, 'loading', 'Updating...');
      const data = await UniLinkUI.apiPost('api/admin/users.php', {
        action: 'toggle_status',
        account_id: b.dataset.accId,
      });
      if (!data.success) {
        UniLinkUI.setButtonState(b, 'idle');
        AdminUI.showToast(data.message || 'Action blocked.', 'error');
        return;
      }
      UniLinkUI.setButtonState(b, 'success', 'Updated');
      await UniLinkUI.wait(550);
      window.location.reload();
    });
  });

  // Help Reset Password Modal
  window.openResetPwModal = function (u) {
    document.getElementById('rpw-alert').classList.remove('is-visible');
    document.getElementById('rpw-result-box').style.display = 'none';
    document.getElementById('rpw-acc-id').value = u.Account_ID;
    document.getElementById('rpw-user-label').textContent = u.Name + ' (' + u.Email + ')';
    document.getElementById('rpw-password').value = genRandomPass();
    document.getElementById('rpw-send-email').checked = true;
    UniLinkUI.setButtonState(document.getElementById('rpw-submit-btn'), 'idle', 'Reset Password');
    AdminUI.openModal('reset-pw-modal');
  };

  document.getElementById('rpw-autogen-btn').addEventListener('click', () => {
    document.getElementById('rpw-password').value = genRandomPass();
  });

  document.getElementById('rpw-copy-btn').addEventListener('click', async () => {
    try {
      await navigator.clipboard.writeText(document.getElementById('rpw-temp-display').textContent || '');
      AdminUI.showToast('Temporary password copied!', 'success');
    } catch (_) {}
  });

  document.getElementById('reset-pw-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    const alertEl = document.getElementById('rpw-alert');
    const btn = document.getElementById('rpw-submit-btn');
    alertEl.classList.remove('is-visible');

    UniLinkUI.setButtonState(btn, 'loading', 'Resetting...');
    try {
      const data = await UniLinkUI.apiPost('api/admin/users.php', {
        action: 'reset_password',
        account_id: document.getElementById('rpw-acc-id').value,
        password: document.getElementById('rpw-password').value,
        send_email: document.getElementById('rpw-send-email').checked,
      });
      if (!data.success) {
        UniLinkUI.setButtonState(btn, 'idle');
        alertEl.textContent = data.message || 'Reset failed.';
        alertEl.classList.add('is-visible');
        return;
      }
      UniLinkUI.setButtonState(btn, 'success', 'Reset Done');
      document.getElementById('rpw-temp-display').textContent = data.temp_password || '';
      document.getElementById('rpw-result-box').style.display = 'block';
      AdminUI.showToast(data.message, 'success');
      await UniLinkUI.wait(700);
      UniLinkUI.setButtonState(btn, 'idle', 'Reset Password');
    } catch (err) {
      UniLinkUI.setButtonState(btn, 'idle');
      alertEl.textContent = 'Network error.';
      alertEl.classList.add('is-visible');
    }
  });

  // Bulk Import Students CSV
  let validatedImportRows = [];
  document.getElementById('download-stu-csv-sample').addEventListener('click', () => {
    const csv = "MatricNumber,StudentName,Email,PhoneNo,Gender,Nationality,MajorName\nU2309001,Nurul Izzah,u2309001@siswa.um.edu.my,+60123456789,Female,Malaysian,Software Engineering\n";
    const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = 'unilink_students_sample.csv';
    a.click();
  });

  document.getElementById('cim-preview-btn').addEventListener('click', async () => {
    const fileIn = document.getElementById('cim-file');
    const alertEl = document.getElementById('cim-alert');
    const sumEl = document.getElementById('cim-preview-summary');
    const confirmBtn = document.getElementById('cim-confirm-btn');
    alertEl.classList.remove('is-visible');

    if (!fileIn.files || !fileIn.files[0]) {
      alertEl.textContent = 'Please select a CSV file first.';
      alertEl.classList.add('is-visible');
      return;
    }
    const fd = new FormData();
    fd.append('action', 'preview_csv_students');
    fd.append('csv_file', fileIn.files[0]);
    const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    const res = await fetch('api/admin/users.php', {
      method: 'POST', headers: { 'X-CSRF-Token': csrf }, body: fd, credentials: 'same-origin'
    });
    const data = await res.json();
    if (!data.success) {
      alertEl.textContent = data.message;
      alertEl.classList.add('is-visible');
      return;
    }
    validatedImportRows = data.ready || [];
    sumEl.innerHTML =
      '<div style="margin-bottom:8px;">' +
      '<span class="badge badge--green">' + validatedImportRows.length + ' valid ready</span> ' +
      '<span class="badge badge--red">' + (data.invalid || []).length + ' invalid</span>' +
      '</div>' +
      (data.invalid && data.invalid.length > 0
        ? '<div class="form-hint">' + data.invalid.slice(0, 5).map((r) => UniLinkUI.escapeHtml(r.matric + ': ' + r.reason)).join('<br>') + '</div>'
        : '');
    confirmBtn.style.display = validatedImportRows.length > 0 ? 'inline-flex' : 'none';
  });

  document.getElementById('cim-confirm-btn').addEventListener('click', async () => {
    const btn = document.getElementById('cim-confirm-btn');
    UniLinkUI.setButtonState(btn, 'loading', 'Importing...');
    const data = await UniLinkUI.apiPost('api/admin/users.php', {
      action: 'import_csv_students',
      rows: validatedImportRows,
    });
    if (!data.success) {
      UniLinkUI.setButtonState(btn, 'idle');
      AdminUI.showToast(data.message, 'error');
      return;
    }
    UniLinkUI.setButtonState(btn, 'success', 'Imported');
    await UniLinkUI.wait(650);
    window.location.href = 'admin_users.php?tab=students';
  });
})();
</script>
HTML;

render_admin_footer($usersScript);
