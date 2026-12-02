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

// Preload offerings + OCC counts per term for the Clone Wizard
$termOfferings = [];
$offStmt = $conn->prepare("
    SELECT
        co.Term_ID,
        c.Course_ID,
        c.CourseCode,
        c.CourseName,
        (SELECT COUNT(*) FROM OCC o WHERE o.Course_ID = c.Course_ID AND o.Term_ID = co.Term_ID) AS OccCount
    FROM COURSE_OFFERING co
    INNER JOIN COURSE c ON c.Course_ID = co.Course_ID
    ORDER BY c.CourseCode ASC
");
$offStmt->execute();
foreach ($offStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
    $termOfferings[$r['Term_ID']][] = $r;
}
$offStmt->close();

render_admin_header([
    'title'       => 'Academic Terms',
    'activeNav'   => 'terms',
    'admin'       => $admin,
    'workingTerm' => $workingTerm,
    'allTerms'    => $allTerms,
]);
?>

<div class="page-header">
  <div>
    <h1 class="page-title">Academic Terms</h1>
    <p class="page-subtitle">Manage semesters, switch the platform's LIVE term, and clone course structures ahead of time.</p>
  </div>
  <button type="button" class="btn btn--primary" onclick="openTermModal()">+ Add Academic Term</button>
</div>

<!-- Terms List -->
<section class="card" style="margin-bottom:20px;">
  <div class="card-header">
    <div>
      <h2 class="card-title">All Academic Terms</h2>
      <p class="card-subtitle">Only one term can be LIVE at a time for Students and Lecturers</p>
    </div>
  </div>

  <div class="table-wrap">
    <table class="data-table">
      <thead>
        <tr>
          <th>Academic Year</th>
          <th>Semester</th>
          <th>Status</th>
          <th>Offerings</th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($allTerms as $tm): ?>
          <?php
            $isLive   = ((int) $tm['IsCurrent'] === 1);
            $offCount = count($termOfferings[$tm['Term_ID']] ?? []);
          ?>
          <tr>
            <td><strong><?= e($tm['AcademicYear']) ?></strong></td>
            <td><?= e($tm['Semester']) ?></td>
            <td>
              <?php if ($isLive): ?>
                <span class="badge badge--green">LIVE TERM</span>
              <?php else: ?>
                <span class="badge badge--slate">Draft / Inactive</span>
              <?php endif; ?>
            </td>
            <td><?= $offCount ?> course(s)</td>
            <td>
              <div class="table-actions">
                <button type="button" class="btn btn--secondary btn--sm" onclick='openTermModal(<?= json_encode($tm, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>Edit</button>
                <?php if (!$isLive): ?>
                  <button type="button" class="btn btn--primary btn--sm" onclick='openSetLiveModal(<?= json_encode($tm, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>Set as Live Term</button>
                <?php endif; ?>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>

<!-- Clone Structure from Previous Term Wizard -->
<section id="clone-wizard" class="card">
  <div class="card-header">
    <div>
      <h2 class="card-title">Clone Structure from Previous Term</h2>
      <p class="card-subtitle">Copy course offerings, OCCs, capacities, schedules, and default lecturers into a target term in one transaction</p>
    </div>
  </div>

  <div id="clone-alert" class="alert alert--error" role="alert" style="margin-bottom:14px;"></div>

  <div class="form-grid-2" style="margin-bottom:16px;">
    <div class="form-group">
      <label for="clone-source" class="form-label">Source Term (Copy From)</label>
      <select id="clone-source" class="form-select">
        <?php foreach ($allTerms as $tm): ?>
          <option value="<?= e($tm['Term_ID']) ?>" <?= ((int) $tm['IsCurrent'] === 1) ? 'selected' : '' ?>>
            <?= e($tm['AcademicYear'] . ' · ' . $tm['Semester']) ?><?= ((int) $tm['IsCurrent'] === 1) ? ' (Live)' : '' ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>

    <div class="form-group">
      <label for="clone-target" class="form-label">Target Term (Copy Into)</label>
      <select id="clone-target" class="form-select">
        <?php foreach ($allTerms as $tm): ?>
          <option value="<?= e($tm['Term_ID']) ?>" <?= ($workingTerm && $tm['Term_ID'] === $workingTerm['Term_ID']) ? 'selected' : '' ?>>
            <?= e($tm['AcademicYear'] . ' · ' . $tm['Semester']) ?><?= ((int) $tm['IsCurrent'] === 1) ? ' (Live)' : '' ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>
  </div>

  <div class="form-group" style="margin-bottom:16px;">
    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:6px;">
      <label class="form-label">Courses Offered in Source Term</label>
      <button type="button" id="clone-select-all" class="btn btn--ghost">Select All</button>
    </div>
    <div id="clone-courses-grid" class="check-grid"></div>
  </div>

  <div style="display:flex;justify-content:flex-end;">
    <button type="button" id="clone-submit-btn" class="btn btn--primary">Clone Selected Structure</button>
  </div>
</section>

<!-- Add / Edit Term Modal -->
<div id="term-modal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="tm-modal-title">
  <div class="modal modal--sm">
    <div class="modal-header">
      <h2 id="tm-modal-title" class="modal-title">Add Academic Term</h2>
      <button type="button" class="icon-btn" data-close-modal="term-modal" aria-label="Close modal">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
      </button>
    </div>
    <form id="term-form" novalidate>
      <div class="modal-body">
        <div id="tm-alert" class="alert alert--error" role="alert"></div>
        <input type="hidden" id="tm-id" value="">

        <div class="form-group">
          <label for="tm-year" class="form-label">Academic Year</label>
          <input type="text" id="tm-year" class="form-input" placeholder="e.g. 2027/2028" required>
        </div>
        <div class="form-group">
          <label for="tm-sem" class="form-label">Semester</label>
          <select id="tm-sem" class="form-select">
            <option value="Semester 1">Semester 1</option>
            <option value="Semester 2">Semester 2</option>
            <option value="Special Semester">Special Semester</option>
          </select>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn--secondary" data-close-modal="term-modal">Cancel</button>
        <button type="submit" id="tm-submit-btn" class="btn btn--primary">Save Term</button>
      </div>
    </form>
  </div>
</div>

<!-- Set Live Confirmation Modal -->
<div id="live-modal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="live-modal-title">
  <div class="modal modal--sm">
    <div class="modal-header">
      <h2 id="live-modal-title" class="modal-title">Switch Live Term?</h2>
      <button type="button" class="icon-btn" data-close-modal="live-modal" aria-label="Close modal">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
      </button>
    </div>
    <div class="modal-body">
      <div class="rule-alert-banner">
        <strong>Important:</strong> All Students and Lecturers across UniLink will immediately switch to <strong id="live-term-name"></strong>.
      </div>
      <input type="hidden" id="live-term-id" value="">
    </div>
    <div class="modal-footer">
      <button type="button" class="btn btn--secondary" data-close-modal="live-modal">Cancel</button>
      <button type="button" id="confirm-live-btn" class="btn btn--primary">Confirm &amp; Set Live</button>
    </div>
  </div>
</div>

<?php
$offeringsJson = json_encode($termOfferings, JSON_UNESCAPED_UNICODE);
$termsScript = <<<HTML
<script>
(function () {
  const termOfferings = {$offeringsJson};

  window.openTermModal = function (tm) {
    document.getElementById('tm-alert').classList.remove('is-visible');
    document.getElementById('tm-id').value = tm ? tm.Term_ID : '';
    document.getElementById('tm-modal-title').textContent = tm ? 'Edit Academic Term' : 'Add Academic Term';
    document.getElementById('tm-year').value = tm ? tm.AcademicYear : '';
    document.getElementById('tm-sem').value = tm ? tm.Semester : 'Semester 1';
    const btn = document.getElementById('tm-submit-btn');
    UniLinkUI.setButtonState(btn, 'idle', tm ? 'Update Term' : 'Create Term');
    AdminUI.openModal('term-modal');
  };

  document.getElementById('term-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    const alertEl = document.getElementById('tm-alert');
    const btn = document.getElementById('tm-submit-btn');
    const id = document.getElementById('tm-id').value;
    alertEl.classList.remove('is-visible');
    UniLinkUI.setButtonState(btn, 'loading', 'Saving...');
    try {
      const data = await UniLinkUI.apiPost('api/admin/terms.php', {
        action: id ? 'update' : 'create',
        term_id: id,
        academic_year: document.getElementById('tm-year').value.trim(),
        semester: document.getElementById('tm-sem').value,
      });
      if (!data.success) {
        UniLinkUI.setButtonState(btn, 'idle');
        alertEl.textContent = data.message || 'Failed to save term.';
        alertEl.classList.add('is-visible');
        return;
      }
      UniLinkUI.setButtonState(btn, 'success', 'Saved');
      await UniLinkUI.wait(650);
      window.location.reload();
    } catch (err) {
      UniLinkUI.setButtonState(btn, 'idle');
      alertEl.textContent = 'Network error.';
      alertEl.classList.add('is-visible');
    }
  });

  window.openSetLiveModal = function (tm) {
    document.getElementById('live-term-id').value = tm.Term_ID;
    document.getElementById('live-term-name').textContent = tm.AcademicYear + ' · ' + tm.Semester;
    UniLinkUI.setButtonState(document.getElementById('confirm-live-btn'), 'idle', 'Confirm & Set Live');
    AdminUI.openModal('live-modal');
  };

  document.getElementById('confirm-live-btn').addEventListener('click', async () => {
    const btn = document.getElementById('confirm-live-btn');
    UniLinkUI.setButtonState(btn, 'loading', 'Switching...');
    try {
      const data = await UniLinkUI.apiPost('api/admin/terms.php', {
        action: 'set_live',
        term_id: document.getElementById('live-term-id').value,
      });
      if (!data.success) {
        UniLinkUI.setButtonState(btn, 'idle');
        AdminUI.showToast(data.message || 'Failed to switch live term.', 'error');
        return;
      }
      UniLinkUI.setButtonState(btn, 'success', 'Live Updated');
      await UniLinkUI.wait(650);
      window.location.reload();
    } catch (err) {
      UniLinkUI.setButtonState(btn, 'idle');
      AdminUI.showToast('Network error.', 'error');
    }
  });

  // Clone Wizard
  const sourceSel = document.getElementById('clone-source');
  const targetSel = document.getElementById('clone-target');
  const coursesGrid = document.getElementById('clone-courses-grid');
  const cloneAlert = document.getElementById('clone-alert');
  const cloneBtn = document.getElementById('clone-submit-btn');

  function renderCloneCourses() {
    const list = termOfferings[sourceSel.value] || [];
    if (list.length === 0) {
      coursesGrid.innerHTML = '<div class="form-hint">No courses offered in selected source term.</div>';
      return;
    }
    coursesGrid.innerHTML = list.map((c) =>
      '<label class="check-card">' +
      '<input type="checkbox" class="clone-crs-cb" value="' + UniLinkUI.escapeHtml(c.Course_ID) + '" checked>' +
      '<span><strong>' + UniLinkUI.escapeHtml(c.CourseCode) + '</strong> · ' + UniLinkUI.escapeHtml(c.CourseName) + ' (' + c.OccCount + ' OCCs)</span>' +
      '</label>'
    ).join('');
  }

  sourceSel.addEventListener('change', renderCloneCourses);
  document.getElementById('clone-select-all').addEventListener('click', () => {
    const cbs = document.querySelectorAll('.clone-crs-cb');
    const allChecked = Array.from(cbs).every((c) => c.checked);
    cbs.forEach((c) => (c.checked = !allChecked));
  });

  cloneBtn.addEventListener('click', async () => {
    cloneAlert.classList.remove('is-visible');
    const courseIds = Array.from(document.querySelectorAll('.clone-crs-cb:checked')).map((c) => c.value);
    UniLinkUI.setButtonState(cloneBtn, 'loading', 'Cloning...');
    try {
      const data = await UniLinkUI.apiPost('api/admin/terms.php', {
        action: 'clone_term',
        source_term_id: sourceSel.value,
        target_term_id: targetSel.value,
        course_ids: courseIds,
      });
      if (!data.success) {
        UniLinkUI.setButtonState(cloneBtn, 'idle');
        cloneAlert.textContent = data.message || 'Clone failed.';
        cloneAlert.classList.add('is-visible');
        return;
      }
      UniLinkUI.setButtonState(cloneBtn, 'success', 'Cloned');
      AdminUI.showToast(data.message, 'success');
      await UniLinkUI.wait(700);
      window.location.reload();
    } catch (err) {
      UniLinkUI.setButtonState(cloneBtn, 'idle');
      cloneAlert.textContent = 'Network error.';
      cloneAlert.classList.add('is-visible');
    }
  });

  renderCloneCourses();
})();
</script>
HTML;

render_admin_footer($termsScript);
