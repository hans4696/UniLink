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
$termId      = $workingTerm ? (string) $workingTerm['Term_ID'] : '';

$faculties = $conn->query("SELECT Faculty_ID, FacultyName FROM FACULTY ORDER BY FacultyName ASC")->fetch_all(MYSQLI_ASSOC);

$q         = trim((string) ($_GET['q'] ?? ''));
$facultyId = trim((string) ($_GET['faculty_id'] ?? ''));

$where  = [];
$types  = '';
$params = [];

if ($q !== '') {
    $like     = '%' . $q . '%';
    $where[]  = "(c.CourseCode LIKE ? OR c.CourseName LIKE ?)";
    $types   .= 'ss';
    $params[] = $like;
    $params[] = $like;
}
if ($facultyId !== '') {
    $where[]  = "c.Faculty_ID = ?";
    $types   .= 's';
    $params[] = $facultyId;
}

$sql = "
    SELECT c.*, f.FacultyName,
           EXISTS(SELECT 1 FROM COURSE_OFFERING co WHERE co.Course_ID = c.Course_ID AND co.Term_ID = ? AND co.IsActive = 1) AS IsOfferedInWorkingTerm
    FROM COURSE c
    INNER JOIN FACULTY f ON f.Faculty_ID = c.Faculty_ID
    " . (count($where) > 0 ? 'WHERE ' . implode(' AND ', $where) : '') . "
    ORDER BY c.CourseCode ASC
";

$bindTypes  = 's' . $types;
$bindParams = array_merge([$termId], $params);
$stmt       = $conn->prepare($sql);
$stmt->bind_param($bindTypes, ...$bindParams);
$stmt->execute();
$courses = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

render_admin_header([
    'title'       => 'Course Catalog',
    'activeNav'   => 'courses',
    'admin'       => $admin,
    'workingTerm' => $workingTerm,
    'allTerms'    => $allTerms,
]);
?>

<div class="page-header">
  <div>
    <h1 class="page-title">Master Course Catalog</h1>
    <p class="page-subtitle">Reusable courses across all academic terms and semesters.</p>
  </div>
  <button type="button" class="btn btn--primary" onclick="openCourseModal()">+ Add Course</button>
</div>

<form method="GET" action="admin_courses.php" class="card" style="margin-bottom:18px;padding:16px 18px;">
  <div class="filter-bar" style="margin-bottom:0;">
    <input type="search" name="q" class="form-input" value="<?= e($q) ?>" placeholder="Search by Course Code or Name...">
    <select name="faculty_id" class="form-select">
      <option value="">All Faculties</option>
      <?php foreach ($faculties as $f): ?>
        <option value="<?= e($f['Faculty_ID']) ?>" <?= $facultyId === $f['Faculty_ID'] ? 'selected' : '' ?>><?= e($f['FacultyName']) ?></option>
      <?php endforeach; ?>
    </select>
    <button type="submit" class="btn btn--primary">Filter</button>
    <?php if ($q !== '' || $facultyId !== ''): ?>
      <a href="admin_courses.php" class="btn btn--secondary">Reset</a>
    <?php endif; ?>
  </div>
</form>

<section class="card">
  <div class="table-wrap">
    <table class="data-table">
      <thead>
        <tr>
          <th>Code</th>
          <th>Course Name</th>
          <th>Credits</th>
          <th>Faculty</th>
          <th>Working Term</th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if (count($courses) === 0): ?>
          <tr><td colspan="6" class="empty-state">No courses found.</td></tr>
        <?php else: ?>
          <?php foreach ($courses as $c): ?>
            <tr>
              <td><strong><?= e($c['CourseCode']) ?></strong></td>
              <td><?= e($c['CourseName']) ?></td>
              <td><?= (int) $c['CreditHours'] ?></td>
              <td><?= e($c['FacultyName']) ?></td>
              <td>
                <?php if ((int) $c['IsOfferedInWorkingTerm'] === 1): ?>
                  <span class="badge badge--green">Offered</span>
                <?php else: ?>
                  <span class="badge badge--slate">Not Offered</span>
                <?php endif; ?>
              </td>
              <td>
                <div class="table-actions">
                  <button type="button" class="btn btn--secondary btn--sm" onclick='openCourseModal(<?= json_encode($c, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>Edit</button>
                  <button type="button" class="btn btn--danger-outline btn--sm crs-del-btn" data-id="<?= e($c['Course_ID']) ?>">Delete</button>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</section>

<!-- Add / Edit Course Modal -->
<div id="course-modal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="cm-title">
  <div class="modal modal--sm">
    <div class="modal-header">
      <h2 id="cm-title" class="modal-title">Add Course</h2>
      <button type="button" class="icon-btn" data-close-modal="course-modal" aria-label="Close modal">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
      </button>
    </div>
    <form id="course-form" novalidate>
      <div class="modal-body">
        <div id="cm-alert" class="alert alert--error" role="alert"></div>
        <input type="hidden" id="cm-id" value="">

        <div class="form-grid-2">
          <div class="form-group">
            <label for="cm-code" class="form-label">Course Code</label>
            <input type="text" id="cm-code" class="form-input" maxlength="20" placeholder="e.g. WIA2006" required>
          </div>
          <div class="form-group">
            <label for="cm-credits" class="form-label">Credit Hours</label>
            <input type="number" id="cm-credits" class="form-input" min="1" max="12" value="3" required>
          </div>
        </div>

        <div class="form-group">
          <label for="cm-name" class="form-label">Course Name</label>
          <input type="text" id="cm-name" class="form-input" maxlength="150" placeholder="e.g. Systems Analysis and Design" required>
        </div>

        <div class="form-group">
          <label for="cm-faculty" class="form-label">Faculty</label>
          <select id="cm-faculty" class="form-select">
            <?php foreach ($faculties as $f): ?>
              <option value="<?= e($f['Faculty_ID']) ?>"><?= e($f['FacultyName']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn--secondary" data-close-modal="course-modal">Cancel</button>
        <button type="submit" id="cm-submit-btn" class="btn btn--primary">Save Course</button>
      </div>
    </form>
  </div>
</div>

<?php
$coursesScript = <<<'HTML'
<script>
(function () {
  const form = document.getElementById('course-form');
  const alertEl = document.getElementById('cm-alert');
  const btn = document.getElementById('cm-submit-btn');

  window.openCourseModal = function (c) {
    alertEl.classList.remove('is-visible');
    document.getElementById('cm-id').value = c ? c.Course_ID : '';
    document.getElementById('cm-title').textContent = c ? 'Edit Course' : 'Add Course';
    document.getElementById('cm-code').value = c ? c.CourseCode : '';
    document.getElementById('cm-name').value = c ? c.CourseName : '';
    document.getElementById('cm-credits').value = c ? c.CreditHours : 3;
    if (c && c.Faculty_ID) document.getElementById('cm-faculty').value = c.Faculty_ID;
    UniLinkUI.setButtonState(btn, 'idle', c ? 'Update Course' : 'Add Course');
    AdminUI.openModal('course-modal');
  };

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    alertEl.classList.remove('is-visible');
    const id = document.getElementById('cm-id').value;
    UniLinkUI.setButtonState(btn, 'loading', 'Saving...');
    try {
      const data = await UniLinkUI.apiPost('api/admin/courses.php', {
        action: id ? 'update' : 'create',
        course_id: id,
        course_code: document.getElementById('cm-code').value.trim(),
        course_name: document.getElementById('cm-name').value.trim(),
        credit_hours: document.getElementById('cm-credits').value,
        faculty_id: document.getElementById('cm-faculty').value,
      });
      if (!data.success) {
        UniLinkUI.setButtonState(btn, 'idle');
        alertEl.textContent = data.message || 'Unable to save course.';
        alertEl.classList.add('is-visible');
        return;
      }
      UniLinkUI.setButtonState(btn, 'success', 'Saved');
      await UniLinkUI.wait(600);
      window.location.reload();
    } catch (err) {
      UniLinkUI.setButtonState(btn, 'idle');
      alertEl.textContent = 'Network error.';
      alertEl.classList.add('is-visible');
    }
  });

  document.querySelectorAll('.crs-del-btn').forEach((b) => {
    b.addEventListener('click', async () => {
      if (!window.confirm('Delete this course from the master catalog?')) return;
      UniLinkUI.setButtonState(b, 'loading', 'Deleting...');
      const data = await UniLinkUI.apiPost('api/admin/courses.php', {
        action: 'delete',
        course_id: b.dataset.id,
      });
      if (!data.success) {
        UniLinkUI.setButtonState(b, 'idle');
        AdminUI.showToast(data.message || 'Cannot delete course.', 'error');
        return;
      }
      UniLinkUI.setButtonState(b, 'success', 'Deleted');
      await UniLinkUI.wait(500);
      window.location.reload();
    });
  });
})();
</script>
HTML;

render_admin_footer($coursesScript);
