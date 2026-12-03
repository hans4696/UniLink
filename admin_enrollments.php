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

// Offered courses & their OCCs in Working Term
$offeredCourses = [];
$occsByCourse   = [];
if ($termId !== '') {
    $cStmt = $conn->prepare("
        SELECT c.Course_ID, c.CourseCode, c.CourseName
        FROM COURSE_OFFERING co
        INNER JOIN COURSE c ON c.Course_ID = co.Course_ID
        WHERE co.Term_ID = ? AND co.IsActive = 1
        ORDER BY c.CourseCode ASC
    ");
    $cStmt->bind_param('s', $termId);
    $cStmt->execute();
    $offeredCourses = $cStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $cStmt->close();

    $oStmt = $conn->prepare("
        SELECT o.Occ_ID, o.Course_ID, o.OccName, o.MaxStudents,
               (SELECT COUNT(*) FROM ENROL e WHERE e.Occ_ID = o.Occ_ID AND e.EnrolStatus = 'ACTIVE') AS ActiveCount
        FROM OCC o
        WHERE o.Term_ID = ?
        ORDER BY LPAD(o.OccName, 10, '0') ASC, o.OccName ASC
    ");
    $oStmt->bind_param('s', $termId);
    $oStmt->execute();
    foreach ($oStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $or) {
        $occsByCourse[$or['Course_ID']][] = $or;
    }
    $oStmt->close();
}

$filterCourseId     = trim((string) ($_GET['course_id'] ?? ($offeredCourses[0]['Course_ID'] ?? '')));
$filterOccId        = trim((string) ($_GET['occ_id'] ?? ''));
$preselectStudentId = trim((string) ($_GET['enroll_student'] ?? ''));

// Current enrollments
$enrollments = [];
if ($termId !== '' && $filterCourseId !== '') {
    $eWhere  = ["o.Term_ID = ?", "o.Course_ID = ?", "e.EnrolStatus = 'ACTIVE'"];
    $eTypes  = 'ss';
    $eParams = [$termId, $filterCourseId];

    if ($filterOccId !== '') {
        $eWhere[]  = "o.Occ_ID = ?";
        $eTypes   .= 's';
        $eParams[] = $filterOccId;
    }

    $eSql = "
        SELECT e.Enrol_ID, e.EnrolStatus, e.EnrolledAt,
               s.Student_ID, s.MatricNumber, s.StudentName,
               m.MajorName, o.Occ_ID, o.OccName, o.Course_ID
        FROM ENROL e
        INNER JOIN STUDENT s ON s.Student_ID = e.Student_ID
        INNER JOIN MAJOR m ON m.Major_ID = s.Major_ID
        INNER JOIN OCC o ON o.Occ_ID = e.Occ_ID
        WHERE " . implode(' AND ', $eWhere) . "
        ORDER BY o.OccName ASC, s.MatricNumber ASC
    ";
    $eStmt = $conn->prepare($eSql);
    $eStmt->bind_param($eTypes, ...$eParams);
    $eStmt->execute();
    $enrollments = $eStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $eStmt->close();
}

// Active students + their enrolled course IDs in Working Term (for fast client filtering in Bulk Enroll)
$allStudents = [];
$sStmt = $conn->prepare("
    SELECT s.Student_ID, s.MatricNumber, s.StudentName, s.Major_ID, m.MajorName, d.StudyLevel
    FROM STUDENT s
    INNER JOIN ACCOUNT a ON a.Account_ID = s.Account_ID
    INNER JOIN MAJOR m ON m.Major_ID = s.Major_ID
    INNER JOIN DEGREE d ON d.Degree_ID = m.Degree_ID
    WHERE a.AccountStatus = 'ACTIVE'
    ORDER BY s.MatricNumber ASC
");
$sStmt->execute();
$allStudents = $sStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$sStmt->close();

$enrolledCourseMap = [];
if ($termId !== '') {
    $ecStmt = $conn->prepare("
        SELECT e.Student_ID, o.Course_ID
        FROM ENROL e
        INNER JOIN OCC o ON o.Occ_ID = e.Occ_ID
        WHERE o.Term_ID = ? AND e.EnrolStatus = 'ACTIVE'
    ");
    $ecStmt->bind_param('s', $termId);
    $ecStmt->execute();
    foreach ($ecStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $ec) {
        $enrolledCourseMap[$ec['Student_ID']][] = $ec['Course_ID'];
    }
    $ecStmt->close();
}
foreach ($allStudents as &$st) {
    $st['EnrolledCourseIds'] = $enrolledCourseMap[$st['Student_ID']] ?? [];
}
unset($st);

$majors = $conn->query("SELECT Major_ID, MajorName FROM MAJOR ORDER BY MajorName ASC")->fetch_all(MYSQLI_ASSOC);
$isLiveWorkingTerm = ($workingTerm && (int) $workingTerm['IsCurrent'] === 1);

render_admin_header([
    'title'       => 'Student Enrollments',
    'activeNav'   => 'enrollments',
    'admin'       => $admin,
    'workingTerm' => $workingTerm,
    'allTerms'    => $allTerms,
]);
?>

<div class="page-header">
  <div>
    <h1 class="page-title">Student Enrollments</h1>
    <p class="page-subtitle">
      Manage enrollments or bulk-assign students across OCCs for <strong><?= $workingTerm ? e($workingTerm['AcademicYear'] . ' · ' . $workingTerm['Semester']) : '' ?></strong>.
    </p>
  </div>
  <div class="table-actions">
    <button type="button" id="open-single-enroll-btn" class="btn btn--primary" onclick="if (window.openSingleEnrollModal) window.openSingleEnrollModal();" <?= count($offeredCourses) === 0 ? 'disabled' : '' ?>>
      + Enroll Student
    </button>
    <button type="button" class="btn btn--secondary" onclick="AdminUI.openModal('bulk-enroll-modal')" <?= count($offeredCourses) === 0 ? 'disabled' : '' ?>>
      + Bulk Enroll Students
    </button>
  </div>
</div>

<!-- Filter Bar -->
<form method="GET" action="admin_enrollments.php" class="card" style="margin-bottom:18px;padding:16px 18px;">
  <div class="filter-bar" style="margin-bottom:0;">
    <select name="course_id" id="filter-course-select" class="form-select" onchange="this.form.submit()">
      <?php if (count($offeredCourses) === 0): ?>
        <option value="">No offered courses in Working Term</option>
      <?php else: ?>
        <?php foreach ($offeredCourses as $oc): ?>
          <option value="<?= e($oc['Course_ID']) ?>" <?= $filterCourseId === $oc['Course_ID'] ? 'selected' : '' ?>>
            <?= e($oc['CourseCode'] . ' — ' . $oc['CourseName']) ?>
          </option>
        <?php endforeach; ?>
      <?php endif; ?>
    </select>

    <select name="occ_id" class="form-select" onchange="this.form.submit()">
      <option value="">All OCCs</option>
      <?php foreach ($occsByCourse[$filterCourseId] ?? [] as $o): ?>
        <option value="<?= e($o['Occ_ID']) ?>" <?= $filterOccId === $o['Occ_ID'] ? 'selected' : '' ?>>
          <?= e($o['OccName']) ?> (<?= (int) $o['ActiveCount'] ?>/<?= (int) $o['MaxStudents'] ?>)
        </option>
      <?php endforeach; ?>
    </select>
  </div>
</form>

<!-- Current Enrollments Table -->
<section class="card">
  <div class="card-header" style="flex-wrap:wrap;">
    <div>
      <h2 class="card-title">Active Enrollments (<?= count($enrollments) ?>)</h2>
      <?php if ($isLiveWorkingTerm): ?>
        <p class="card-subtitle">Move OCC is locked while viewing the <strong>LIVE</strong> term. Switch to a non-live / draft term to move student OCCs.</p>
      <?php else: ?>
        <p class="card-subtitle">Select a new OCC and click <strong>Save</strong> on a row, or use <strong>Save All Moves</strong> for batch changes.</p>
      <?php endif; ?>
    </div>
    <?php if ($isLiveWorkingTerm): ?>
      <span class="badge badge--amber">Move OCC Locked (Live Term)</span>
    <?php else: ?>
      <button type="button" id="save-all-moves-btn" class="btn btn--primary btn--sm" style="display:none;">
        Save All Moves (<span id="pending-moves-count">0</span>)
      </button>
    <?php endif; ?>
  </div>

  <?php if ($isLiveWorkingTerm): ?>
    <div class="rule-alert-banner" style="margin-bottom:14px;">
      <strong>Live Term Protection:</strong> Moving students between OCCs is only allowed on non-current (draft/future) academic terms so active group project formations are not disrupted.
    </div>
  <?php endif; ?>

  <div class="table-wrap">
    <table class="data-table">
      <thead>
        <tr>
          <th>Matric No.</th>
          <th>Student Name</th>
          <th>Major</th>
          <th>Current OCC</th>
          <th>Move OCC</th>
          <th>Action</th>
        </tr>
      </thead>
      <tbody>
        <?php if (count($enrollments) === 0): ?>
          <tr><td colspan="6" class="empty-state">No active enrollments matching this filter.</td></tr>
        <?php else: ?>
          <?php $courseOccs = $occsByCourse[$filterCourseId] ?? []; ?>
          <?php foreach ($enrollments as $en): ?>
            <tr>
              <td><strong><?= e($en['MatricNumber']) ?></strong></td>
              <td><?= e($en['StudentName']) ?></td>
              <td><?= e($en['MajorName']) ?></td>
              <td><span class="badge badge--blue"><?= e($en['OccName']) ?></span></td>
              <td>
                <?php if ($isLiveWorkingTerm): ?>
                  <span class="badge badge--slate" title="Move OCC is only available on non-live terms">Locked (Live Term)</span>
                <?php else: ?>
                  <div style="display:flex;align-items:center;gap:6px;">
                    <select
                      class="select-sm move-occ-sel"
                      style="max-width:190px;"
                      data-enrol-id="<?= e($en['Enrol_ID']) ?>"
                      data-current-occ-id="<?= e($en['Occ_ID']) ?>"
                    >
                      <?php foreach ($courseOccs as $co): ?>
                        <option value="<?= e($co['Occ_ID']) ?>" <?= $co['Occ_ID'] === $en['Occ_ID'] ? 'selected' : '' ?>>
                          <?= e($co['OccName']) ?> (<?= (int) $co['ActiveCount'] ?>/<?= (int) $co['MaxStudents'] ?>)
                        </option>
                      <?php endforeach; ?>
                    </select>
                    <button
                      type="button"
                      class="btn btn--secondary btn--sm save-move-btn"
                      data-enrol-id="<?= e($en['Enrol_ID']) ?>"
                    >
                      Save
                    </button>
                  </div>
                <?php endif; ?>
              </td>
              <td>
                <button type="button" class="btn btn--danger-outline btn--sm drop-enrol-btn" data-enrol-id="<?= e($en['Enrol_ID']) ?>">Drop</button>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</section>

<!-- Bulk Enroll Students 3-Tab Modal -->
<div id="bulk-enroll-modal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="bem-title">
  <div class="modal" style="max-width:780px;">
    <div class="modal-header">
      <h2 id="bem-title" class="modal-title">Bulk Enroll Students</h2>
      <button type="button" class="icon-btn" data-close-modal="bulk-enroll-modal" aria-label="Close modal">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
      </button>
    </div>

    <div class="modal-body">
      <div class="tabs-bar" data-tab-group="bulk-enroll-tabs" style="align-self:flex-start;">
        <button type="button" class="tab-btn is-active" data-tab-target="select">1. Filter &amp; Multi-Select</button>
        <button type="button" class="tab-btn" data-tab-target="distribute">2. Auto-Distribute Across OCCs</button>
        <button type="button" class="tab-btn" data-tab-target="paste">3. Quick Paste / CSV Upload</button>
      </div>

      <!-- TAB 1: Filter & Multi-Select -->
      <div class="tab-panel is-active" data-tab-panel="bulk-enroll-tabs" data-tab-name="select">
        <div id="be1-alert" class="alert alert--error" role="alert" style="margin-bottom:10px;"></div>
        <div class="form-grid-2" style="margin-bottom:10px;">
          <div class="form-group">
            <label class="form-label">Course</label>
            <select id="be1-course" class="form-select">
              <?php foreach ($offeredCourses as $oc): ?>
                <option value="<?= e($oc['Course_ID']) ?>" <?= $filterCourseId === $oc['Course_ID'] ? 'selected' : '' ?>><?= e($oc['CourseCode'] . ' — ' . $oc['CourseName']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group">
            <label class="form-label">Target OCC</label>
            <select id="be1-occ" class="form-select"></select>
          </div>
        </div>

        <div class="filter-bar" style="margin-bottom:8px;">
          <select id="be1-major" class="form-select">
            <option value="">All Majors</option>
            <?php foreach ($majors as $mj): ?>
              <option value="<?= e($mj['Major_ID']) ?>"><?= e($mj['MajorName']) ?></option>
            <?php endforeach; ?>
          </select>
          <select id="be1-level" class="form-select">
            <option value="">All Study Levels</option>
            <option value="Undergraduate">Undergraduate</option>
            <option value="Postgraduate">Postgraduate</option>
          </select>
          <input type="search" id="be1-search" class="form-input" placeholder="Search name or matric...">
        </div>

        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;flex-wrap:wrap;gap:8px;">
          <label style="font-size:12.5px;display:inline-flex;align-items:center;gap:6px;cursor:pointer;">
            <input type="checkbox" id="be1-only-unenrolled" checked style="accent-color:var(--accent);">
            Show only students NOT yet enrolled in this course
          </label>
          <button type="button" id="be1-select-all" class="btn btn--ghost">Select All</button>
        </div>

        <div id="be1-list" style="max-height:220px;overflow-y:auto;border:1px solid var(--border);border-radius:10px;padding:8px;display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));align-content:start;gap:6px;"></div>

        <div style="display:flex;justify-content:flex-end;margin-top:12px;">
          <button type="button" id="be1-submit-btn" class="btn btn--primary">Enroll Selected</button>
        </div>
      </div>

      <!-- TAB 2: Auto-Distribute Across OCCs -->
      <div class="tab-panel" data-tab-panel="bulk-enroll-tabs" data-tab-name="distribute">
        <div id="be2-alert" class="alert alert--error" role="alert" style="margin-bottom:10px;"></div>
        <div class="form-group" style="margin-bottom:10px;">
          <label class="form-label">Course</label>
          <select id="be2-course" class="form-select">
            <?php foreach ($offeredCourses as $oc): ?>
              <option value="<?= e($oc['Course_ID']) ?>" <?= $filterCourseId === $oc['Course_ID'] ? 'selected' : '' ?>><?= e($oc['CourseCode'] . ' — ' . $oc['CourseName']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="form-group" style="margin-bottom:10px;">
          <label class="form-label">Target OCCs to Balance Evenly</label>
          <div id="be2-occ-boxes" class="check-grid"></div>
        </div>

        <div class="filter-bar" style="margin-bottom:8px;">
          <select id="be2-major" class="form-select">
            <option value="">All Majors</option>
            <?php foreach ($majors as $mj): ?>
              <option value="<?= e($mj['Major_ID']) ?>"><?= e($mj['MajorName']) ?></option>
            <?php endforeach; ?>
          </select>
          <input type="search" id="be2-search" class="form-input" placeholder="Search unenrolled students...">
          <button type="button" id="be2-select-all" class="btn btn--ghost">Select All</button>
        </div>

        <div id="be2-list" style="max-height:190px;overflow-y:auto;border:1px solid var(--border);border-radius:10px;padding:8px;display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));align-content:start;gap:6px;"></div>

        <div style="display:flex;justify-content:flex-end;margin-top:12px;">
          <button type="button" id="be2-submit-btn" class="btn btn--primary">Auto-Distribute Evenly</button>
        </div>
      </div>

      <!-- TAB 3: Quick Paste / CSV Upload -->
      <div class="tab-panel" data-tab-panel="bulk-enroll-tabs" data-tab-name="paste">
        <div id="be3-alert" class="alert alert--error" role="alert" style="margin-bottom:10px;"></div>

        <div style="border:1px solid var(--border);border-radius:12px;padding:14px;margin-bottom:14px;">
          <h3 style="margin:0 0 10px;font-size:14.5px;font-weight:600;">Option A: Quick Paste Matric Numbers</h3>
          <div class="form-grid-2" style="margin-bottom:8px;">
            <div class="form-group">
              <label class="form-label">Course</label>
              <select id="be3-course" class="form-select">
                <?php foreach ($offeredCourses as $oc): ?>
                  <option value="<?= e($oc['Course_ID']) ?>"><?= e($oc['CourseCode'] . ' — ' . $oc['CourseName']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="form-group">
              <label class="form-label">Target OCC</label>
              <select id="be3-occ" class="form-select"></select>
            </div>
          </div>
          <textarea id="be3-matric-text" class="form-textarea" placeholder="Paste matric numbers separated by newline or comma (e.g. U2101234, U2103333)"></textarea>
          <div style="display:flex;gap:8px;justify-content:flex-end;margin-top:8px;">
            <button type="button" id="be3-preview-paste-btn" class="btn btn--secondary btn--sm">Preview &amp; Validate</button>
            <button type="button" id="be3-confirm-paste-btn" class="btn btn--primary btn--sm" style="display:none;">Confirm Enroll</button>
          </div>
          <div id="be3-paste-preview" style="margin-top:8px;font-size:12.5px;"></div>
        </div>

        <div style="border:1px solid var(--border);border-radius:12px;padding:14px;">
          <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;flex-wrap:wrap;gap:8px;">
            <h3 style="margin:0;font-size:14.5px;font-weight:600;">Option B: Upload Enrollment CSV</h3>
            <button type="button" id="download-enrol-csv-sample" class="btn btn--ghost">Download Sample CSV</button>
          </div>
          <p class="form-hint" style="margin-bottom:8px;">Columns: <code>MatricNumber, CourseCode, OccName</code></p>
          <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
            <input type="file" id="be3-csv-file" accept=".csv,text/csv" class="form-input" style="flex:1;padding:7px;">
            <button type="button" id="be3-preview-csv-btn" class="btn btn--secondary btn--sm">Preview &amp; Validate</button>
            <button type="button" id="be3-confirm-csv-btn" class="btn btn--primary btn--sm" style="display:none;">Confirm Enroll</button>
          </div>
          <div id="be3-csv-preview" style="margin-top:8px;font-size:12.5px;"></div>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- Enroll Individual Student Modal -->
<div id="single-enroll-modal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="sem-title">
  <div class="modal" style="max-width:600px;">
    <div class="modal-header">
      <h2 id="sem-title" class="modal-title">Enroll Individual Student</h2>
      <button type="button" class="icon-btn" data-close-modal="single-enroll-modal" aria-label="Close modal">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
      </button>
    </div>

    <form id="single-enroll-form" novalidate>
      <div class="modal-body">
        <div id="se-alert" class="alert alert--error" role="alert"></div>
        <input type="hidden" id="se-student-id" value="">

        <div class="form-grid-2">
          <div class="form-group">
            <label for="se-course" class="form-label">Course</label>
            <select id="se-course" class="form-select" required>
              <?php foreach ($offeredCourses as $oc): ?>
                <option value="<?= e($oc['Course_ID']) ?>" <?= $filterCourseId === $oc['Course_ID'] ? 'selected' : '' ?>>
                  <?= e($oc['CourseCode'] . ' — ' . $oc['CourseName']) ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group">
            <label for="se-occ" class="form-label">Target OCC</label>
            <select id="se-occ" class="form-select" required></select>
          </div>
        </div>

        <div class="form-group">
          <label for="se-search" class="form-label">Select Student</label>
          <input type="search" id="se-search" class="form-input" placeholder="Search by matric number or name (e.g. S2184696)...">
          <div id="se-selected-banner" style="display:none;margin-top:4px;padding:8px 11px;border-radius:10px;background:var(--accent-soft);border:1px solid #BFDBFE;font-size:12.5px;color:#1E40AF;"></div>
        </div>

        <div id="se-list" style="height:230px;min-height:160px;flex-shrink:0;overflow-y:auto;border:1px solid var(--border);border-radius:10px;padding:8px;display:grid;grid-template-columns:1fr;align-content:start;gap:6px;"></div>
      </div>

      <div class="modal-footer">
        <button type="button" class="btn btn--secondary" data-close-modal="single-enroll-modal">Cancel</button>
        <button type="submit" id="se-submit-btn" class="btn btn--primary">Enroll Student</button>
      </div>
    </form>
  </div>
</div>

<?php
$occsJson             = json_encode($occsByCourse, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
$studentsJson         = json_encode($allStudents, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
$preselectStudentJson = json_encode($preselectStudentId, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);

$enrollScript = <<<HTML
<script>
(function () {
  const occsByCourse = {$occsJson};
  const allStudents = {$studentsJson};
  const preselectStudentId = {$preselectStudentJson};

  // Inline Move OCC (with explicit per-row Save button + batch Save All Moves button) & Drop
  const saveAllMovesBtn = document.getElementById('save-all-moves-btn');
  const pendingMovesCount = document.getElementById('pending-moves-count');

  function updatePendingMovesUI() {
    let pending = 0;
    document.querySelectorAll('.move-occ-sel').forEach((sel) => {
      const changed = sel.value !== sel.dataset.currentOccId;
      const rowBtn = sel.parentElement?.querySelector('.save-move-btn');
      if (rowBtn) {
        rowBtn.classList.toggle('btn--primary', changed);
        rowBtn.classList.toggle('btn--secondary', !changed);
      }
      if (changed) pending++;
    });
    if (saveAllMovesBtn && pendingMovesCount) {
      pendingMovesCount.textContent = String(pending);
      saveAllMovesBtn.style.display = pending > 1 ? 'inline-flex' : 'none';
    }
  }

  document.querySelectorAll('.move-occ-sel').forEach((sel) => {
    sel.addEventListener('change', updatePendingMovesUI);
    sel.addEventListener('input', updatePendingMovesUI);
  });

  document.querySelectorAll('.save-move-btn').forEach((btn) => {
    btn.addEventListener('click', async () => {
      const sel = btn.parentElement?.querySelector('.move-occ-sel');
      if (!sel) return;
      if (sel.value === sel.dataset.currentOccId) {
        AdminUI.showToast('Select a different OCC in the dropdown before clicking Save.', 'warning');
        return;
      }

      UniLinkUI.setButtonState(btn, 'loading', 'Saving...');
      try {
        const data = await UniLinkUI.apiPost('api/admin/enrollments.php', {
          action: 'move_occ',
          enrol_id: btn.dataset.enrolId,
          target_occ_id: sel.value,
        });
        if (!data.success) {
          UniLinkUI.setButtonState(btn, 'idle', 'Save');
          AdminUI.showToast(data.message || 'Move failed.', 'error');
          return;
        }
        UniLinkUI.setButtonState(btn, 'success', 'Moved');
        AdminUI.showToast(data.message, 'success');
        await UniLinkUI.wait(600);
        window.location.reload();
      } catch (err) {
        UniLinkUI.setButtonState(btn, 'idle', 'Save');
        AdminUI.showToast('Network error while moving OCC.', 'error');
      }
    });
  });

  if (saveAllMovesBtn) {
    saveAllMovesBtn.addEventListener('click', async () => {
      const moves = [];
      document.querySelectorAll('.move-occ-sel').forEach((sel) => {
        if (sel.value !== sel.dataset.currentOccId) {
          moves.push({ enrol_id: sel.dataset.enrolId, target_occ_id: sel.value });
        }
      });
      if (moves.length === 0) return;

      UniLinkUI.setButtonState(saveAllMovesBtn, 'loading', 'Saving Moves...');
      try {
        const data = await UniLinkUI.apiPost('api/admin/enrollments.php', {
          action: 'move_occ_batch',
          moves,
        });
        if (!data.success) {
          UniLinkUI.setButtonState(saveAllMovesBtn, 'idle');
          AdminUI.showToast(data.message || 'Batch move failed.', 'error');
          return;
        }
        UniLinkUI.setButtonState(saveAllMovesBtn, 'success', 'All Moved');
        AdminUI.showToast(data.message, 'success');
        await UniLinkUI.wait(650);
        window.location.reload();
      } catch (err) {
        UniLinkUI.setButtonState(saveAllMovesBtn, 'idle');
        AdminUI.showToast('Network error while saving moves.', 'error');
      }
    });
  }

  document.querySelectorAll('.drop-enrol-btn').forEach((b) => {
    b.addEventListener('click', async () => {
      if (!window.confirm('Drop this student from the OCC?')) return;
      UniLinkUI.setButtonState(b, 'loading', 'Dropping...');
      const data = await UniLinkUI.apiPost('api/admin/enrollments.php', { action: 'drop', enrol_id: b.dataset.enrolId });
      if (!data.success) {
        UniLinkUI.setButtonState(b, 'idle');
        AdminUI.showToast(data.message || 'Failed.', 'error');
        return;
      }
      UniLinkUI.setButtonState(b, 'success', 'Dropped');
      await UniLinkUI.wait(500);
      window.location.reload();
    });
  });

  function populateOccSelect(courseId, selectEl) {
    if (!selectEl) return;
    const list = occsByCourse[courseId] || [];
    if (list.length === 0) {
      selectEl.innerHTML = '<option value="">No OCCs created for this course</option>';
      return;
    }
    selectEl.innerHTML = list.map((o) =>
      '<option value="' + UniLinkUI.escapeHtml(o.Occ_ID) + '">' + UniLinkUI.escapeHtml(o.OccName) + ' (' + o.ActiveCount + '/' + o.MaxStudents + ')</option>'
    ).join('');
  }

  // TAB 1: Filter & Multi-Select
  const be1Course = document.getElementById('be1-course');
  const be1Occ = document.getElementById('be1-occ');
  const be1Major = document.getElementById('be1-major');
  const be1Level = document.getElementById('be1-level');
  const be1Search = document.getElementById('be1-search');
  const be1OnlyUn = document.getElementById('be1-only-unenrolled');
  const be1List = document.getElementById('be1-list');

  function renderBe1() {
    const cid = be1Course.value;
    const maj = be1Major.value;
    const lvl = be1Level.value;
    const q = be1Search.value.trim().toLowerCase();
    const onlyUn = be1OnlyUn.checked;

    const filtered = allStudents.filter((s) => {
      if (onlyUn && (s.EnrolledCourseIds || []).includes(cid)) return false;
      if (maj && s.Major_ID !== maj) return false;
      if (lvl && s.StudyLevel !== lvl) return false;
      if (q && !(String(s.StudentName || '').toLowerCase().includes(q) || String(s.MatricNumber || '').toLowerCase().includes(q))) return false;
      return true;
    });

    if (filtered.length === 0) {
      be1List.innerHTML = '<div class="form-hint" style="grid-column:1/-1;padding:12px;">No matching students found.</div>';
      return;
    }
    const moreHint = filtered.length > 120
      ? '<div class="form-hint" style="grid-column:1/-1;padding:6px 4px;">Showing first 120 of ' + filtered.length + ' students — type in Search above to filter.</div>'
      : '';
    be1List.innerHTML = filtered.slice(0, 120).map((s) =>
      '<label class="check-card" style="padding:7px 9px;font-size:12px;">' +
      '<input type="checkbox" class="be1-stu-cb" value="' + UniLinkUI.escapeHtml(s.Student_ID) + '">' +
      '<span><strong>' + UniLinkUI.escapeHtml(s.MatricNumber) + '</strong> · ' + UniLinkUI.escapeHtml(s.StudentName) + '</span>' +
      '</label>'
    ).join('') + moreHint;
  }

  if (be1Course) {
    be1Course.addEventListener('change', () => { populateOccSelect(be1Course.value, be1Occ); renderBe1(); });
    [be1Major, be1Level, be1OnlyUn].forEach((el) => el.addEventListener('change', renderBe1));
    be1Search.addEventListener('input', renderBe1);
    document.getElementById('be1-select-all').addEventListener('click', () => {
      const cbs = document.querySelectorAll('.be1-stu-cb');
      const allOn = Array.from(cbs).every((c) => c.checked);
      cbs.forEach((c) => (c.checked = !allOn));
    });
    document.getElementById('be1-submit-btn').addEventListener('click', async () => {
      const btn = document.getElementById('be1-submit-btn');
      const alertEl = document.getElementById('be1-alert');
      alertEl.classList.remove('is-visible');
      const ids = Array.from(document.querySelectorAll('.be1-stu-cb:checked')).map((c) => c.value);
      if (!be1Course.value || !be1Occ.value) {
        alertEl.textContent = 'Please select a course with an available OCC.';
        alertEl.classList.add('is-visible');
        return;
      }
      if (ids.length === 0) {
        alertEl.textContent = 'Please select at least one student to enroll.';
        alertEl.classList.add('is-visible');
        return;
      }
      UniLinkUI.setButtonState(btn, 'loading', 'Enrolling...');
      try {
        const data = await UniLinkUI.apiPost('api/admin/enrollments.php', {
          action: 'bulk_select',
          course_id: be1Course.value,
          target_occ_id: be1Occ.value,
          student_ids: ids,
        });
        if (!data.success) {
          UniLinkUI.setButtonState(btn, 'idle');
          alertEl.textContent = data.message;
          alertEl.classList.add('is-visible');
          return;
        }
        UniLinkUI.setButtonState(btn, 'success', 'Enrolled');
        AdminUI.showToast(data.message, 'success');
        await UniLinkUI.wait(650);
        window.location.href = 'admin_enrollments.php?course_id=' + encodeURIComponent(be1Course.value);
      } catch (err) {
        UniLinkUI.setButtonState(btn, 'idle');
        alertEl.textContent = 'Network error while enrolling students.';
        alertEl.classList.add('is-visible');
      }
    });
    populateOccSelect(be1Course.value, be1Occ);
    renderBe1();
  }

  // TAB 2: Auto-Distribute
  const be2Course = document.getElementById('be2-course');
  const be2OccBoxes = document.getElementById('be2-occ-boxes');
  const be2Major = document.getElementById('be2-major');
  const be2Search = document.getElementById('be2-search');
  const be2List = document.getElementById('be2-list');

  function renderBe2Occs() {
    const list = occsByCourse[be2Course.value] || [];
    if (list.length === 0) {
      be2OccBoxes.innerHTML = '<div class="form-hint" style="grid-column:1/-1;padding:6px 0;">No OCCs created for this course yet.</div>';
      return;
    }
    be2OccBoxes.innerHTML = list.map((o) =>
      '<label class="check-card" style="padding:7px 9px;font-size:12px;">' +
      '<input type="checkbox" class="be2-occ-cb" value="' + UniLinkUI.escapeHtml(o.Occ_ID) + '" checked>' +
      '<span>' + UniLinkUI.escapeHtml(o.OccName) + ' (' + o.ActiveCount + '/' + o.MaxStudents + ')</span>' +
      '</label>'
    ).join('');
  }

  function renderBe2Students() {
    const cid = be2Course.value;
    const maj = be2Major.value;
    const q = be2Search.value.trim().toLowerCase();
    const filtered = allStudents.filter((s) => {
      if ((s.EnrolledCourseIds || []).includes(cid)) return false;
      if (maj && s.Major_ID !== maj) return false;
      if (q && !(String(s.StudentName || '').toLowerCase().includes(q) || String(s.MatricNumber || '').toLowerCase().includes(q))) return false;
      return true;
    });
    if (filtered.length === 0) {
      be2List.innerHTML = '<div class="form-hint" style="grid-column:1/-1;padding:12px;">No matching unenrolled students found.</div>';
      return;
    }
    const moreHint = filtered.length > 120
      ? '<div class="form-hint" style="grid-column:1/-1;padding:6px 4px;">Showing first 120 of ' + filtered.length + ' students — type in Search above to filter.</div>'
      : '';
    be2List.innerHTML = filtered.slice(0, 120).map((s) =>
      '<label class="check-card" style="padding:7px 9px;font-size:12px;">' +
      '<input type="checkbox" class="be2-stu-cb" value="' + UniLinkUI.escapeHtml(s.Student_ID) + '">' +
      '<span><strong>' + UniLinkUI.escapeHtml(s.MatricNumber) + '</strong> · ' + UniLinkUI.escapeHtml(s.StudentName) + '</span>' +
      '</label>'
    ).join('') + moreHint;
  }

  if (be2Course) {
    be2Course.addEventListener('change', () => { renderBe2Occs(); renderBe2Students(); });
    be2Major.addEventListener('change', renderBe2Students);
    be2Search.addEventListener('input', renderBe2Students);
    document.getElementById('be2-select-all').addEventListener('click', () => {
      const cbs = document.querySelectorAll('.be2-stu-cb');
      const allOn = Array.from(cbs).every((c) => c.checked);
      cbs.forEach((c) => (c.checked = !allOn));
    });
    document.getElementById('be2-submit-btn').addEventListener('click', async () => {
      const btn = document.getElementById('be2-submit-btn');
      const alertEl = document.getElementById('be2-alert');
      alertEl.classList.remove('is-visible');
      const occIds = Array.from(document.querySelectorAll('.be2-occ-cb:checked')).map((c) => c.value);
      const stuIds = Array.from(document.querySelectorAll('.be2-stu-cb:checked')).map((c) => c.value);
      UniLinkUI.setButtonState(btn, 'loading', 'Distributing...');
      try {
        const data = await UniLinkUI.apiPost('api/admin/enrollments.php', {
          action: 'auto_distribute',
          course_id: be2Course.value,
          target_occ_ids: occIds,
          student_ids: stuIds,
        });
        if (!data.success) {
          UniLinkUI.setButtonState(btn, 'idle');
          alertEl.textContent = data.message;
          alertEl.classList.add('is-visible');
          return;
        }
        UniLinkUI.setButtonState(btn, 'success', 'Distributed');
        AdminUI.showToast(data.message, 'success');
        await UniLinkUI.wait(700);
        window.location.href = 'admin_enrollments.php?course_id=' + encodeURIComponent(be2Course.value);
      } catch (err) {
        UniLinkUI.setButtonState(btn, 'idle');
        alertEl.textContent = 'Network error while distributing students.';
        alertEl.classList.add('is-visible');
      }
    });
    renderBe2Occs();
    renderBe2Students();
  }

  // TAB 3: Quick Paste & CSV
  const be3Course = document.getElementById('be3-course');
  const be3Occ = document.getElementById('be3-occ');
  let validatedPasteIds = [];
  let validatedCsvRows = [];

  if (be3Course) {
    be3Course.addEventListener('change', () => populateOccSelect(be3Course.value, be3Occ));
    populateOccSelect(be3Course.value, be3Occ);
  }

  document.getElementById('be3-preview-paste-btn').addEventListener('click', async () => {
    const alertEl = document.getElementById('be3-alert');
    const previewEl = document.getElementById('be3-paste-preview');
    const confirmBtn = document.getElementById('be3-confirm-paste-btn');
    alertEl.classList.remove('is-visible');
    try {
      const data = await UniLinkUI.apiPost('api/admin/enrollments.php', {
        action: 'preview_paste',
        course_id: be3Course.value,
        matric_text: document.getElementById('be3-matric-text').value,
      });
      if (!data.success) {
        alertEl.textContent = data.message;
        alertEl.classList.add('is-visible');
        return;
      }
      validatedPasteIds = (data.ready || []).map((r) => r.student_id);
      previewEl.innerHTML =
        '<span class="badge badge--green">' + (data.ready || []).length + ' ready to enroll</span> ' +
        '<span class="badge badge--amber">' + (data.skipped || []).length + ' already enrolled (skipped)</span> ' +
        '<span class="badge badge--red">' + (data.invalid || []).length + ' invalid matric</span>';
      confirmBtn.style.display = validatedPasteIds.length > 0 ? 'inline-flex' : 'none';
    } catch (err) {
      alertEl.textContent = 'Network error while validating matric numbers.';
      alertEl.classList.add('is-visible');
    }
  });

  document.getElementById('be3-confirm-paste-btn').addEventListener('click', async () => {
    const btn = document.getElementById('be3-confirm-paste-btn');
    const alertEl = document.getElementById('be3-alert');
    alertEl.classList.remove('is-visible');
    if (!be3Occ.value) {
      alertEl.textContent = 'Please select a target OCC.';
      alertEl.classList.add('is-visible');
      return;
    }
    UniLinkUI.setButtonState(btn, 'loading', 'Enrolling...');
    try {
      const data = await UniLinkUI.apiPost('api/admin/enrollments.php', {
        action: 'confirm_paste',
        course_id: be3Course.value,
        target_occ_id: be3Occ.value,
        student_ids: validatedPasteIds,
      });
      if (!data.success) {
        UniLinkUI.setButtonState(btn, 'idle');
        AdminUI.showToast(data.message, 'error');
        return;
      }
      UniLinkUI.setButtonState(btn, 'success', 'Enrolled');
      await UniLinkUI.wait(600);
      window.location.href = 'admin_enrollments.php?course_id=' + encodeURIComponent(be3Course.value);
    } catch (err) {
      UniLinkUI.setButtonState(btn, 'idle');
      AdminUI.showToast('Network error while enrolling pasted students.', 'error');
    }
  });

  document.getElementById('download-enrol-csv-sample').addEventListener('click', () => {
    const csv = "MatricNumber,CourseCode,OccName\\nU2101234,WIA2001,OCC 1\\nU2103333,WIA2001,OCC 1\\n";
    const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = 'unilink_enrollments_sample.csv';
    a.click();
  });

  document.getElementById('be3-preview-csv-btn').addEventListener('click', async () => {
    const fileIn = document.getElementById('be3-csv-file');
    const previewEl = document.getElementById('be3-csv-preview');
    const confirmBtn = document.getElementById('be3-confirm-csv-btn');
    const alertEl = document.getElementById('be3-alert');
    alertEl.classList.remove('is-visible');
    if (!fileIn.files || !fileIn.files[0]) {
      alertEl.textContent = 'Please select a CSV file first.';
      alertEl.classList.add('is-visible');
      return;
    }
    try {
      const fd = new FormData();
      fd.append('action', 'preview_csv');
      fd.append('csv_file', fileIn.files[0]);
      const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
      const res = await fetch('api/admin/enrollments.php', {
        method: 'POST', headers: { 'X-CSRF-Token': csrf }, body: fd, credentials: 'same-origin'
      });
      const data = await res.json();
      if (!data.success) {
        alertEl.textContent = data.message;
        alertEl.classList.add('is-visible');
        return;
      }
      validatedCsvRows = data.ready || [];
      previewEl.innerHTML =
        '<span class="badge badge--green">' + validatedCsvRows.length + ' ready to enroll</span> ' +
        '<span class="badge badge--amber">' + (data.skipped || []).length + ' skipped</span> ' +
        '<span class="badge badge--red">' + (data.invalid || []).length + ' invalid</span>';
      confirmBtn.style.display = validatedCsvRows.length > 0 ? 'inline-flex' : 'none';
    } catch (err) {
      alertEl.textContent = 'Network error while reading CSV file.';
      alertEl.classList.add('is-visible');
    }
  });

  document.getElementById('be3-confirm-csv-btn').addEventListener('click', async () => {
    const btn = document.getElementById('be3-confirm-csv-btn');
    UniLinkUI.setButtonState(btn, 'loading', 'Importing...');
    try {
      const data = await UniLinkUI.apiPost('api/admin/enrollments.php', {
        action: 'confirm_csv',
        rows: validatedCsvRows,
      });
      if (!data.success) {
        UniLinkUI.setButtonState(btn, 'idle');
        AdminUI.showToast(data.message, 'error');
        return;
      }
      UniLinkUI.setButtonState(btn, 'success', 'Enrolled');
      await UniLinkUI.wait(600);
      window.location.reload();
    } catch (err) {
      UniLinkUI.setButtonState(btn, 'idle');
      AdminUI.showToast('Network error while importing CSV enrollments.', 'error');
    }
  });
})();
</script>
<script>
(function () {
  const occsByCourse = {$occsJson};
  const allStudents = {$studentsJson};
  const preselectStudentId = {$preselectStudentJson};

  const openBtn = document.getElementById('open-single-enroll-btn');
  const seForm = document.getElementById('single-enroll-form');
  const seCourse = document.getElementById('se-course');
  const seOcc = document.getElementById('se-occ');
  const seSearch = document.getElementById('se-search');
  const seList = document.getElementById('se-list');
  const seStudentId = document.getElementById('se-student-id');
  const seBanner = document.getElementById('se-selected-banner');
  const seAlert = document.getElementById('se-alert');
  const seSubmitBtn = document.getElementById('se-submit-btn');

  function showSeError(msg) {
    if (seAlert) {
      seAlert.textContent = msg;
      seAlert.classList.add('is-visible');
      seAlert.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }
    if (window.AdminUI && AdminUI.showToast) {
      AdminUI.showToast(msg, 'error');
    }
  }

  function populateSeOccs(courseId) {
    if (!seOcc) return;
    const list = occsByCourse[courseId] || [];
    if (list.length === 0) {
      seOcc.innerHTML = '<option value="">No OCCs created for this course</option>';
      return;
    }
    seOcc.innerHTML = list.map((o) =>
      '<option value="' + UniLinkUI.escapeHtml(o.Occ_ID) + '">' + UniLinkUI.escapeHtml(o.OccName) + ' (' + o.ActiveCount + '/' + o.MaxStudents + ')</option>'
    ).join('');
  }

  function updateSelectedBanner() {
    if (!seBanner || !seStudentId || !seCourse) return;
    const stu = allStudents.find((s) => s.Student_ID === seStudentId.value);
    if (!stu) {
      seBanner.style.display = 'none';
      seBanner.textContent = '';
      return;
    }
    const alreadyEnrolled = (stu.EnrolledCourseIds || []).includes(seCourse.value);
    seBanner.style.display = 'block';
    seBanner.innerHTML = 'Selected: <strong>' + UniLinkUI.escapeHtml(stu.MatricNumber) + ' — ' + UniLinkUI.escapeHtml(stu.StudentName) + '</strong> (' + UniLinkUI.escapeHtml(stu.MajorName) + ')' +
      (alreadyEnrolled ? ' <span class="badge badge--amber" style="margin-left:6px;">Already enrolled in this course</span>' : '');
  }

  function highlightSelectedCard() {
    if (!seList) return;
    seList.querySelectorAll('.se-stu-card').forEach((card) => {
      const radio = card.querySelector('.se-stu-radio');
      const active = Boolean(radio && radio.checked);
      card.style.borderColor = active ? 'var(--accent)' : '';
      card.style.background = active ? 'var(--accent-soft)' : '';
    });
  }

  function renderSingleEnrollList() {
    if (!seList || !seCourse) return;
    const cid = seCourse.value;
    const q = (seSearch ? seSearch.value : '').trim().toLowerCase();
    const matched = allStudents.filter((s) => {
      if (!q) return true;
      return String(s.StudentName || '').toLowerCase().includes(q) || String(s.MatricNumber || '').toLowerCase().includes(q);
    });

    if (matched.length === 0) {
      seList.innerHTML = '<div class="form-hint" style="padding:12px;">No matching active students found.</div>';
      return;
    }

    // Auto-select exact matric number match if not already enrolled in selected course
    if (q) {
      const exact = matched.find((s) => String(s.MatricNumber || '').toLowerCase() === q && !(s.EnrolledCourseIds || []).includes(cid));
      if (exact) {
        seStudentId.value = exact.Student_ID;
        updateSelectedBanner();
      }
    }

    const slice = matched.slice(0, 100);
    const moreHint = matched.length > 100
      ? '<div class="form-hint" style="padding:6px 4px;">Showing first 100 of ' + matched.length + ' students — search by matric no. or name above.</div>'
      : '';

    seList.innerHTML = slice.map((s) => {
      const enrolled = (s.EnrolledCourseIds || []).includes(cid);
      const checked = !enrolled && seStudentId.value === s.Student_ID ? 'checked' : '';
      const activeStyle = checked ? 'border-color:var(--accent);background:var(--accent-soft);' : '';
      return (
        '<label class="check-card se-stu-card" style="padding:8px 10px;justify-content:space-between;opacity:' + (enrolled ? '0.65' : '1') + ';' + activeStyle + '">' +
          '<span style="display:flex;align-items:center;gap:8px;min-width:0;">' +
            '<input type="radio" name="se_student_radio" class="se-stu-radio" value="' + UniLinkUI.escapeHtml(s.Student_ID) + '" ' + checked + ' ' + (enrolled ? 'disabled' : '') + '>' +
            '<span style="font-size:13px;"><strong>' + UniLinkUI.escapeHtml(s.MatricNumber) + '</strong> · ' + UniLinkUI.escapeHtml(s.StudentName) + ' <span style="color:var(--text-secondary);font-size:11.5px;">(' + UniLinkUI.escapeHtml(s.MajorName) + ')</span></span>' +
          '</span>' +
          (enrolled ? '<span class="badge badge--amber">Already Enrolled</span>' : '') +
        '</label>'
      );
    }).join('') + moreHint;

    seList.querySelectorAll('.se-stu-radio').forEach((radio) => {
      radio.addEventListener('change', () => {
        seStudentId.value = radio.value;
        if (seAlert) seAlert.classList.remove('is-visible');
        updateSelectedBanner();
        highlightSelectedCard();
      });
    });
  }

  window.openSingleEnrollModal = function (presetId) {
    const modalEl = document.getElementById('single-enroll-modal');
    if (modalEl) modalEl.classList.add('is-open');
    if (!seForm) return;
    if (seAlert) seAlert.classList.remove('is-visible');
    UniLinkUI.setButtonState(seSubmitBtn, 'idle', 'Enroll Student');
    if (seCourse) populateSeOccs(seCourse.value);

    if (presetId) {
      const stu = allStudents.find((s) => s.Student_ID === presetId);
      if (stu) {
        seStudentId.value = stu.Student_ID;
        if (seSearch) seSearch.value = stu.MatricNumber;
        if (seCourse && (stu.EnrolledCourseIds || []).includes(seCourse.value)) {
          const freeOpt = Array.from(seCourse.options).find((o) => !(stu.EnrolledCourseIds || []).includes(o.value));
          if (freeOpt) {
            seCourse.value = freeOpt.value;
            populateSeOccs(seCourse.value);
          }
        }
      }
    } else {
      seStudentId.value = '';
      if (seSearch) seSearch.value = '';
    }

    updateSelectedBanner();
    renderSingleEnrollList();
  };

  if (openBtn) {
    openBtn.addEventListener('click', (e) => {
      e.preventDefault();
      window.openSingleEnrollModal();
    });
  }

  if (seCourse && seForm) {
    populateSeOccs(seCourse.value);
    seCourse.addEventListener('change', () => {
      populateSeOccs(seCourse.value);
      const stu = allStudents.find((s) => s.Student_ID === seStudentId.value);
      if (stu && (stu.EnrolledCourseIds || []).includes(seCourse.value)) {
        seStudentId.value = '';
      }
      updateSelectedBanner();
      renderSingleEnrollList();
    });
    if (seSearch) seSearch.addEventListener('input', renderSingleEnrollList);

    seForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (seAlert) seAlert.classList.remove('is-visible');
      if (!seCourse.value || !seOcc.value) {
        showSeError('Please select a course with an available OCC.');
        return;
      }
      if (!seStudentId.value) {
        showSeError('Please select a student from the list.');
        return;
      }
      UniLinkUI.setButtonState(seSubmitBtn, 'loading', 'Enrolling...');
      try {
        const data = await UniLinkUI.apiPost('api/admin/enrollments.php', {
          action: 'single_enroll',
          course_id: seCourse.value,
          target_occ_id: seOcc.value,
          student_id: seStudentId.value,
        });
        if (!data.success) {
          UniLinkUI.setButtonState(seSubmitBtn, 'idle', 'Enroll Student');
          showSeError(data.message || 'Unable to enroll student.');
          return;
        }
        UniLinkUI.setButtonState(seSubmitBtn, 'success', 'Enrolled');
        if (window.AdminUI && AdminUI.showToast) AdminUI.showToast(data.message, 'success');
        await UniLinkUI.wait(600);
        window.location.href = 'admin_enrollments.php?course_id=' + encodeURIComponent(seCourse.value);
      } catch (err) {
        UniLinkUI.setButtonState(seSubmitBtn, 'idle', 'Enroll Student');
        showSeError('Network error while enrolling student.');
      }
    });
  }

  if (preselectStudentId) {
    window.openSingleEnrollModal(preselectStudentId);
  }
})();
</script>
HTML;

render_admin_footer($enrollScript);
