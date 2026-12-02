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

// Active lecturers dropdown list
$lecturers = $conn->query("
    SELECT t.Tutor_ID, t.TutorName, t.StaffNumber
    FROM TUTOR t
    INNER JOIN ACCOUNT a ON a.Account_ID = t.Account_ID
    WHERE a.AccountStatus = 'ACTIVE'
    ORDER BY t.TutorName ASC
")->fetch_all(MYSQLI_ASSOC);

// Courses NOT yet offered in Working Term
$unofferedCourses = [];
$offerings        = [];

if ($termId !== '') {
    $uStmt = $conn->prepare("
        SELECT c.Course_ID, c.CourseCode, c.CourseName
        FROM COURSE c
        WHERE NOT EXISTS (
            SELECT 1 FROM COURSE_OFFERING co WHERE co.Course_ID = c.Course_ID AND co.Term_ID = ?
        )
        ORDER BY c.CourseCode ASC
    ");
    $uStmt->bind_param('s', $termId);
    $uStmt->execute();
    $unofferedCourses = $uStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $uStmt->close();

    $oStmt = $conn->prepare("
        SELECT co.Offering_ID, c.Course_ID, c.CourseCode, c.CourseName, c.CreditHours
        FROM COURSE_OFFERING co
        INNER JOIN COURSE c ON c.Course_ID = co.Course_ID
        WHERE co.Term_ID = ? AND co.IsActive = 1
        ORDER BY c.CourseCode ASC
    ");
    $oStmt->bind_param('s', $termId);
    $oStmt->execute();
    $offerings = $oStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $oStmt->close();

    $occStmt = $conn->prepare("
        SELECT o.*,
               (SELECT COUNT(*) FROM ENROL e WHERE e.Occ_ID = o.Occ_ID AND e.EnrolStatus = 'ACTIVE') AS EnrolledCount
        FROM OCC o
        WHERE o.Course_ID = ? AND o.Term_ID = ?
        ORDER BY LPAD(o.OccName, 10, '0') ASC, o.OccName ASC
    ");

    foreach ($offerings as &$off) {
        $occStmt->bind_param('ss', $off['Course_ID'], $termId);
        $occStmt->execute();
        $off['OCCs'] = $occStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    }
    unset($off);
    $occStmt->close();
}

render_admin_header([
    'title'       => 'Semester Offerings & OCCs',
    'activeNav'   => 'offerings',
    'admin'       => $admin,
    'workingTerm' => $workingTerm,
    'allTerms'    => $allTerms,
]);
?>

<div class="page-header">
  <div>
    <h1 class="page-title">Semester Offerings &amp; OCCs</h1>
    <p class="page-subtitle">
      Bulk-generate OCCs and assign lecturers inline for <strong><?= $workingTerm ? e($workingTerm['AcademicYear'] . ' · ' . $workingTerm['Semester']) : '' ?></strong>.
    </p>
  </div>
  <button type="button" class="btn btn--primary" onclick="AdminUI.openModal('offer-course-modal')" <?= count($unofferedCourses) === 0 ? 'disabled' : '' ?>>
    + Offer Course in Working Term
  </button>
</div>

<?php if (count($offerings) === 0): ?>
  <div class="card empty-state">
    No courses offered in this Working Term yet. Click <strong>+ Offer Course in Working Term</strong> to bulk-generate OCCs.
  </div>
<?php else: ?>
  <div style="display:flex;flex-direction:column;gap:20px;">
    <?php foreach ($offerings as $off): ?>
      <section id="course-<?= e($off['Course_ID']) ?>" class="card offering-card" data-course-id="<?= e($off['Course_ID']) ?>">
        <div class="card-header" style="flex-wrap:wrap;">
          <div>
            <h2 class="card-title"><?= e($off['CourseCode'] . ' — ' . $off['CourseName']) ?></h2>
            <p class="card-subtitle"><?= count($off['OCCs']) ?> OCC(s) · Edit any lecturer or schedule inline and click Save All Changes</p>
          </div>
          <div class="table-actions">
            <button type="button" class="btn btn--secondary btn--sm" onclick="openAddMoreOccModal('<?= e($off['Course_ID']) ?>', '<?= e($off['CourseCode']) ?>')">+ Add More OCCs</button>
            <button type="button" class="btn btn--primary btn--sm save-all-occs-btn">Save All Changes</button>
            <button type="button" class="btn btn--danger-outline btn--sm remove-offering-btn" data-course-id="<?= e($off['Course_ID']) ?>">Remove</button>
          </div>
        </div>

        <div class="table-wrap">
          <table class="data-table">
            <thead>
              <tr>
                <th style="min-width:110px;">OCC Name</th>
                <th style="min-width:210px;">Assigned Lecturer</th>
                <th style="width:95px;">Max Cap</th>
                <th style="min-width:120px;">Venue</th>
                <th style="min-width:115px;">Day</th>
                <th style="min-width:155px;">Time</th>
                <th>Enrolled</th>
                <th>Action</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($off['OCCs'] as $occ): ?>
                <tr class="occ-edit-row" data-occ-id="<?= e($occ['Occ_ID']) ?>">
                  <td>
                    <input type="text" class="form-input occ-name-in" style="height:34px;font-size:12.5px;" value="<?= e($occ['OccName']) ?>">
                  </td>
                  <td>
                    <select class="form-select occ-tutor-in" style="height:34px;font-size:12.5px;">
                      <option value="">-- Unassigned --</option>
                      <?php foreach ($lecturers as $lec): ?>
                        <option value="<?= e($lec['Tutor_ID']) ?>" <?= ($occ['Tutor_ID'] === $lec['Tutor_ID']) ? 'selected' : '' ?>>
                          <?= e($lec['TutorName'] . ' (' . $lec['StaffNumber'] . ')') ?>
                        </option>
                      <?php endforeach; ?>
                    </select>
                  </td>
                  <td>
                    <input type="number" class="form-input occ-max-in" style="height:34px;font-size:12.5px;" min="1" value="<?= (int) $occ['MaxStudents'] ?>">
                  </td>
                  <td>
                    <input type="text" class="form-input occ-venue-in" style="height:34px;font-size:12.5px;" value="<?= e($occ['Venue'] ?? '') ?>" placeholder="e.g. DK1">
                  </td>
                  <td>
                    <input type="text" class="form-input occ-day-in" style="height:34px;font-size:12.5px;" value="<?= e($occ['ScheduleDay'] ?? '') ?>" placeholder="e.g. Monday">
                  </td>
                  <td>
                    <input type="text" class="form-input occ-time-in" style="height:34px;font-size:12.5px;" value="<?= e($occ['ScheduleTime'] ?? '') ?>" placeholder="10:00 AM - 12:00 PM">
                  </td>
                  <td>
                    <span class="badge <?= (int) $occ['EnrolledCount'] > 0 ? 'badge--green' : 'badge--slate' ?>">
                      <?= (int) $occ['EnrolledCount'] ?>
                    </span>
                  </td>
                  <td>
                    <button
                      type="button"
                      class="btn btn--danger-outline btn--sm del-occ-btn"
                      data-occ-id="<?= e($occ['Occ_ID']) ?>"
                      <?= (int) $occ['EnrolledCount'] > 0 ? 'disabled title="Cannot delete OCC with active enrollments"' : '' ?>
                    >
                      Delete
                    </button>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </section>
    <?php endforeach; ?>
  </div>
<?php endif; ?>

<!-- Offer Course + Bulk OCC Generator Modal -->
<div id="offer-course-modal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="ocm-title">
  <div class="modal modal--sm">
    <div class="modal-header">
      <h2 id="ocm-title" class="modal-title">Offer Course &amp; Generate OCCs</h2>
      <button type="button" class="icon-btn" data-close-modal="offer-course-modal" aria-label="Close modal">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
      </button>
    </div>
    <form id="offer-course-form" novalidate>
      <div class="modal-body">
        <div id="ocm-alert" class="alert alert--error" role="alert"></div>

        <div class="form-group">
          <label class="form-label">Select Course(s) from Catalog</label>
          <div style="max-height:180px;overflow-y:auto;display:flex;flex-direction:column;gap:6px;">
            <?php foreach ($unofferedCourses as $uc): ?>
              <label class="check-card">
                <input type="checkbox" class="ocm-course-cb" value="<?= e($uc['Course_ID']) ?>">
                <span><strong><?= e($uc['CourseCode']) ?></strong> · <?= e($uc['CourseName']) ?></span>
              </label>
            <?php endforeach; ?>
          </div>
        </div>

        <div class="form-grid-2">
          <div class="form-group">
            <label for="ocm-num" class="form-label">Number of OCCs</label>
            <input type="number" id="ocm-num" class="form-input" min="1" max="30" value="5" required>
          </div>
          <div class="form-group">
            <label for="ocm-max" class="form-label">Default Max Students</label>
            <input type="number" id="ocm-max" class="form-input" min="1" max="500" value="35" required>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn--secondary" data-close-modal="offer-course-modal">Cancel</button>
        <button type="submit" id="ocm-submit-btn" class="btn btn--primary">Generate OCCs</button>
      </div>
    </form>
  </div>
</div>

<!-- Add More OCCs Modal -->
<div id="add-occ-modal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="aom-title">
  <div class="modal modal--sm">
    <div class="modal-header">
      <h2 id="aom-title" class="modal-title">Add More OCCs</h2>
      <button type="button" class="icon-btn" data-close-modal="add-occ-modal" aria-label="Close modal">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
      </button>
    </div>
    <form id="add-occ-form" novalidate>
      <div class="modal-body">
        <div id="aom-alert" class="alert alert--error" role="alert"></div>
        <input type="hidden" id="aom-course-id" value="">
        <p class="form-hint">Adding extra auto-numbered OCCs to <strong id="aom-course-label"></strong>.</p>
        <div class="form-grid-2">
          <div class="form-group">
            <label for="aom-count" class="form-label">How many OCCs?</label>
            <input type="number" id="aom-count" class="form-input" min="1" max="20" value="2" required>
          </div>
          <div class="form-group">
            <label for="aom-max" class="form-label">Default Max Students</label>
            <input type="number" id="aom-max" class="form-input" min="1" max="500" value="35" required>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn--secondary" data-close-modal="add-occ-modal">Cancel</button>
        <button type="submit" id="aom-submit-btn" class="btn btn--primary">Add OCCs</button>
      </div>
    </form>
  </div>
</div>

<?php
$offeringsScript = <<<'HTML'
<script>
(function () {
  // Offer Course + Bulk Generate OCCs
  const ocmForm = document.getElementById('offer-course-form');
  const ocmAlert = document.getElementById('ocm-alert');
  const ocmBtn = document.getElementById('ocm-submit-btn');

  ocmForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    ocmAlert.classList.remove('is-visible');
    const courseIds = Array.from(document.querySelectorAll('.ocm-course-cb:checked')).map((c) => c.value);
    if (courseIds.length === 0) {
      ocmAlert.textContent = 'Please select at least one course.';
      ocmAlert.classList.add('is-visible');
      return;
    }

    UniLinkUI.setButtonState(ocmBtn, 'loading', 'Generating...');
    try {
      const data = await UniLinkUI.apiPost('api/admin/offerings.php', {
        action: 'offer_course_bulk_occ',
        course_ids: courseIds,
        num_occs: document.getElementById('ocm-num').value,
        default_max_students: document.getElementById('ocm-max').value,
      });
      if (!data.success) {
        UniLinkUI.setButtonState(ocmBtn, 'idle');
        ocmAlert.textContent = data.message || 'Unable to generate OCCs.';
        ocmAlert.classList.add('is-visible');
        return;
      }
      UniLinkUI.setButtonState(ocmBtn, 'success', 'Generated');
      await UniLinkUI.wait(650);
      window.location.reload();
    } catch (err) {
      UniLinkUI.setButtonState(ocmBtn, 'idle');
      ocmAlert.textContent = 'Network error.';
      ocmAlert.classList.add('is-visible');
    }
  });

  // Add More OCCs
  window.openAddMoreOccModal = function (courseId, courseCode) {
    document.getElementById('aom-alert').classList.remove('is-visible');
    document.getElementById('aom-course-id').value = courseId;
    document.getElementById('aom-course-label').textContent = courseCode;
    UniLinkUI.setButtonState(document.getElementById('aom-submit-btn'), 'idle', 'Add OCCs');
    AdminUI.openModal('add-occ-modal');
  };

  document.getElementById('add-occ-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    const alertEl = document.getElementById('aom-alert');
    const btn = document.getElementById('aom-submit-btn');
    alertEl.classList.remove('is-visible');
    UniLinkUI.setButtonState(btn, 'loading', 'Adding...');
    try {
      const data = await UniLinkUI.apiPost('api/admin/offerings.php', {
        action: 'add_more_occs',
        course_id: document.getElementById('aom-course-id').value,
        count: document.getElementById('aom-count').value,
        default_max_students: document.getElementById('aom-max').value,
      });
      if (!data.success) {
        UniLinkUI.setButtonState(btn, 'idle');
        alertEl.textContent = data.message || 'Failed to add OCCs.';
        alertEl.classList.add('is-visible');
        return;
      }
      UniLinkUI.setButtonState(btn, 'success', 'Added');
      await UniLinkUI.wait(600);
      window.location.reload();
    } catch (err) {
      UniLinkUI.setButtonState(btn, 'idle');
      alertEl.textContent = 'Network error.';
      alertEl.classList.add('is-visible');
    }
  });

  // Save All Changes per course card in ONE API call
  document.querySelectorAll('.save-all-occs-btn').forEach((btn) => {
    btn.addEventListener('click', async () => {
      const card = btn.closest('.offering-card');
      const courseId = card.dataset.courseId;
      const occs = Array.from(card.querySelectorAll('.occ-edit-row')).map((tr) => ({
        occ_id: tr.dataset.occId,
        occ_name: tr.querySelector('.occ-name-in').value.trim(),
        tutor_id: tr.querySelector('.occ-tutor-in').value,
        max_students: tr.querySelector('.occ-max-in').value,
        venue: tr.querySelector('.occ-venue-in').value.trim(),
        schedule_day: tr.querySelector('.occ-day-in').value.trim(),
        schedule_time: tr.querySelector('.occ-time-in').value.trim(),
      }));

      UniLinkUI.setButtonState(btn, 'loading', 'Saving All...');
      try {
        const data = await UniLinkUI.apiPost('api/admin/offerings.php', {
          action: 'save_course_occs',
          course_id: courseId,
          occs,
        });
        if (!data.success) {
          UniLinkUI.setButtonState(btn, 'idle');
          AdminUI.showToast(data.message || 'Failed to save OCC changes.', 'error');
          return;
        }
        UniLinkUI.setButtonState(btn, 'success', 'All Saved');
        AdminUI.showToast(data.message || 'Saved all OCCs!', 'success');
        await UniLinkUI.wait(700);
        UniLinkUI.setButtonState(btn, 'idle', 'Save All Changes');
      } catch (err) {
        UniLinkUI.setButtonState(btn, 'idle');
        AdminUI.showToast('Network error.', 'error');
      }
    });
  });

  // Delete single OCC & Remove Course Offering
  document.querySelectorAll('.del-occ-btn').forEach((b) => {
    b.addEventListener('click', async () => {
      if (!window.confirm('Delete this OCC?')) return;
      UniLinkUI.setButtonState(b, 'loading', 'Deleting...');
      const data = await UniLinkUI.apiPost('api/admin/offerings.php', { action: 'delete_occ', occ_id: b.dataset.occId });
      if (!data.success) {
        UniLinkUI.setButtonState(b, 'idle');
        AdminUI.showToast(data.message || 'Cannot delete OCC.', 'error');
        return;
      }
      UniLinkUI.setButtonState(b, 'success', 'Deleted');
      await UniLinkUI.wait(500);
      window.location.reload();
    });
  });

  document.querySelectorAll('.remove-offering-btn').forEach((b) => {
    b.addEventListener('click', async () => {
      if (!window.confirm('Remove this course offering and all its OCCs from the Working Term?')) return;
      UniLinkUI.setButtonState(b, 'loading', 'Removing...');
      const data = await UniLinkUI.apiPost('api/admin/offerings.php', { action: 'remove_offering', course_id: b.dataset.courseId });
      if (!data.success) {
        UniLinkUI.setButtonState(b, 'idle');
        AdminUI.showToast(data.message || 'Cannot remove offering.', 'error');
        return;
      }
      UniLinkUI.setButtonState(b, 'success', 'Removed');
      await UniLinkUI.wait(500);
      window.location.reload();
    });
  });
})();
</script>
HTML;

render_admin_footer($offeringsScript);
