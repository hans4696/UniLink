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

$faculties = $conn->query("SELECT Faculty_ID, FacultyName FROM FACULTY ORDER BY FacultyName ASC")->fetch_all(MYSQLI_ASSOC);
$degrees   = $conn->query("
    SELECT d.Degree_ID, d.Faculty_ID, d.DegreeName, d.StudyLevel, f.FacultyName
    FROM DEGREE d
    INNER JOIN FACULTY f ON f.Faculty_ID = d.Faculty_ID
    ORDER BY d.DegreeName ASC
")->fetch_all(MYSQLI_ASSOC);
$majors    = $conn->query("
    SELECT m.Major_ID, m.Degree_ID, m.MajorName, d.DegreeName, d.StudyLevel
    FROM MAJOR m
    INNER JOIN DEGREE d ON d.Degree_ID = m.Degree_ID
    ORDER BY d.DegreeName ASC, m.MajorName ASC
")->fetch_all(MYSQLI_ASSOC);
$skills    = $conn->query("
    SELECT sk.Skill_ID, sk.SkillName, sk.IsPrebuilt,
           (SELECT COUNT(*) FROM STUDENT_SKILL ss WHERE ss.Skill_ID = sk.Skill_ID) AS UsageCount
    FROM SKILL sk
    ORDER BY sk.IsPrebuilt DESC, sk.SkillName ASC
")->fetch_all(MYSQLI_ASSOC);

$activeTab = in_array($_GET['tab'] ?? 'faculties', ['faculties', 'degrees', 'majors', 'skills'], true)
    ? $_GET['tab']
    : 'faculties';

render_admin_header([
    'title'       => 'Academic Structure',
    'activeNav'   => 'structure',
    'admin'       => $admin,
    'workingTerm' => $workingTerm,
    'allTerms'    => $allTerms,
]);
?>

<div class="page-header">
  <div>
    <h1 class="page-title">Academic Structure</h1>
    <p class="page-subtitle">Configure faculties, degrees, majors, and system preset skills.</p>
  </div>

  <div class="tabs-bar" data-tab-group="struct-tabs">
    <button type="button" class="tab-btn <?= $activeTab === 'faculties' ? 'is-active' : '' ?>" data-tab-target="faculties">Faculties (<?= count($faculties) ?>)</button>
    <button type="button" class="tab-btn <?= $activeTab === 'degrees' ? 'is-active' : '' ?>" data-tab-target="degrees">Degrees (<?= count($degrees) ?>)</button>
    <button type="button" class="tab-btn <?= $activeTab === 'majors' ? 'is-active' : '' ?>" data-tab-target="majors">Majors (<?= count($majors) ?>)</button>
    <button type="button" class="tab-btn <?= $activeTab === 'skills' ? 'is-active' : '' ?>" data-tab-target="skills">Preset Skills (<?= count($skills) ?>)</button>
  </div>
</div>

<!-- TAB 1: Faculties -->
<div class="tab-panel <?= $activeTab === 'faculties' ? 'is-active' : '' ?>" data-tab-panel="struct-tabs" data-tab-name="faculties">
  <div class="card">
    <div class="card-header">
      <h2 class="card-title">Faculties</h2>
      <button type="button" class="btn btn--primary btn--sm" onclick="openStructModal('faculty')">+ Add Faculty</button>
    </div>
    <div class="table-wrap">
      <table class="data-table">
        <thead><tr><th>Faculty Name</th><th>Actions</th></tr></thead>
        <tbody>
          <?php foreach ($faculties as $f): ?>
            <tr>
              <td><strong><?= e($f['FacultyName']) ?></strong></td>
              <td>
                <div class="table-actions">
                  <button type="button" class="btn btn--secondary btn--sm" onclick='openStructModal("faculty", <?= json_encode($f, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>Edit</button>
                  <button type="button" class="btn btn--danger-outline btn--sm struct-del-btn" data-action="delete_faculty" data-id="<?= e($f['Faculty_ID']) ?>">Delete</button>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<!-- TAB 2: Degrees -->
<div class="tab-panel <?= $activeTab === 'degrees' ? 'is-active' : '' ?>" data-tab-panel="struct-tabs" data-tab-name="degrees">
  <div class="card">
    <div class="card-header">
      <h2 class="card-title">Degrees</h2>
      <button type="button" class="btn btn--primary btn--sm" onclick="openStructModal('degree')">+ Add Degree</button>
    </div>
    <div class="table-wrap">
      <table class="data-table">
        <thead><tr><th>Degree Name</th><th>Study Level</th><th>Faculty</th><th>Actions</th></tr></thead>
        <tbody>
          <?php foreach ($degrees as $d): ?>
            <tr>
              <td><strong><?= e($d['DegreeName']) ?></strong></td>
              <td><span class="badge badge--blue"><?= e($d['StudyLevel']) ?></span></td>
              <td><?= e($d['FacultyName']) ?></td>
              <td>
                <div class="table-actions">
                  <button type="button" class="btn btn--secondary btn--sm" onclick='openStructModal("degree", <?= json_encode($d, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>Edit</button>
                  <button type="button" class="btn btn--danger-outline btn--sm struct-del-btn" data-action="delete_degree" data-id="<?= e($d['Degree_ID']) ?>">Delete</button>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<!-- TAB 3: Majors -->
<div class="tab-panel <?= $activeTab === 'majors' ? 'is-active' : '' ?>" data-tab-panel="struct-tabs" data-tab-name="majors">
  <div class="card">
    <div class="card-header">
      <h2 class="card-title">Majors</h2>
      <button type="button" class="btn btn--primary btn--sm" onclick="openStructModal('major')">+ Add Major</button>
    </div>
    <div class="table-wrap">
      <table class="data-table">
        <thead><tr><th>Major Name</th><th>Parent Degree</th><th>Study Level</th><th>Actions</th></tr></thead>
        <tbody>
          <?php foreach ($majors as $m): ?>
            <tr>
              <td><strong><?= e($m['MajorName']) ?></strong></td>
              <td><?= e($m['DegreeName']) ?></td>
              <td><span class="badge badge--slate"><?= e($m['StudyLevel']) ?></span></td>
              <td>
                <div class="table-actions">
                  <button type="button" class="btn btn--secondary btn--sm" onclick='openStructModal("major", <?= json_encode($m, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>Edit</button>
                  <button type="button" class="btn btn--danger-outline btn--sm struct-del-btn" data-action="delete_major" data-id="<?= e($m['Major_ID']) ?>">Delete</button>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<!-- TAB 4: Preset Skills -->
<div class="tab-panel <?= $activeTab === 'skills' ? 'is-active' : '' ?>" data-tab-panel="struct-tabs" data-tab-name="skills">
  <div class="card">
    <div class="card-header">
      <div>
        <h2 class="card-title">Skills Catalog</h2>
        <p class="card-subtitle">Promote student custom skills to System Preset or manage existing preset skills</p>
      </div>
      <button type="button" class="btn btn--primary btn--sm" onclick="openStructModal('skill')">+ Add Preset Skill</button>
    </div>
    <div class="table-wrap">
      <table class="data-table">
        <thead><tr><th>Skill Name</th><th>Type</th><th>Student Usage</th><th>Actions</th></tr></thead>
        <tbody>
          <?php foreach ($skills as $sk): ?>
            <tr>
              <td><strong><?= e($sk['SkillName']) ?></strong></td>
              <td>
                <?php if ((int) $sk['IsPrebuilt'] === 1): ?>
                  <span class="badge badge--green">System Preset</span>
                <?php else: ?>
                  <span class="badge badge--amber">User Custom</span>
                <?php endif; ?>
              </td>
              <td><?= (int) $sk['UsageCount'] ?> student(s)</td>
              <td>
                <div class="table-actions">
                  <?php if ((int) $sk['IsPrebuilt'] === 0): ?>
                    <button type="button" class="btn btn--primary btn--sm promote-skill-btn" data-id="<?= e($sk['Skill_ID']) ?>">Promote to Preset</button>
                  <?php endif; ?>
                  <button type="button" class="btn btn--secondary btn--sm" onclick='openStructModal("skill", <?= json_encode($sk, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>Rename</button>
                  <button type="button" class="btn btn--danger-outline btn--sm struct-del-btn" data-action="delete_skill" data-id="<?= e($sk['Skill_ID']) ?>">Delete</button>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<!-- Shared Structure Modal -->
<div id="struct-modal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="sm-title">
  <div class="modal modal--sm">
    <div class="modal-header">
      <h2 id="sm-title" class="modal-title">Edit Item</h2>
      <button type="button" class="icon-btn" data-close-modal="struct-modal" aria-label="Close modal">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
      </button>
    </div>
    <form id="struct-form" novalidate>
      <div class="modal-body">
        <div id="sm-alert" class="alert alert--error" role="alert"></div>
        <input type="hidden" id="sm-type" value="">
        <input type="hidden" id="sm-id" value="">

        <div id="sm-faculty-wrap" class="form-group" style="display:none;">
          <label for="sm-faculty-id" class="form-label">Faculty</label>
          <select id="sm-faculty-id" class="form-select">
            <?php foreach ($faculties as $f): ?>
              <option value="<?= e($f['Faculty_ID']) ?>"><?= e($f['FacultyName']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div id="sm-study-wrap" class="form-group" style="display:none;">
          <label for="sm-study-level" class="form-label">Study Level</label>
          <select id="sm-study-level" class="form-select">
            <option value="Undergraduate">Undergraduate</option>
            <option value="Postgraduate">Postgraduate</option>
          </select>
        </div>

        <div id="sm-degree-wrap" class="form-group" style="display:none;">
          <label for="sm-degree-id" class="form-label">Parent Degree</label>
          <select id="sm-degree-id" class="form-select">
            <?php foreach ($degrees as $d): ?>
              <option value="<?= e($d['Degree_ID']) ?>"><?= e($d['DegreeName'] . ' (' . $d['StudyLevel'] . ')') ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="form-group">
          <label for="sm-name" class="form-label" id="sm-name-label">Name</label>
          <input type="text" id="sm-name" class="form-input" maxlength="150" required>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn--secondary" data-close-modal="struct-modal">Cancel</button>
        <button type="submit" id="sm-submit-btn" class="btn btn--primary">Save</button>
      </div>
    </form>
  </div>
</div>

<?php
$structScript = <<<'HTML'
<script>
(function () {
  const form = document.getElementById('struct-form');
  const alertEl = document.getElementById('sm-alert');
  const btn = document.getElementById('sm-submit-btn');

  window.openStructModal = function (type, item) {
    alertEl.classList.remove('is-visible');
    document.getElementById('sm-type').value = type;
    document.getElementById('sm-faculty-wrap').style.display = type === 'degree' ? 'flex' : 'none';
    document.getElementById('sm-study-wrap').style.display = type === 'degree' ? 'flex' : 'none';
    document.getElementById('sm-degree-wrap').style.display = type === 'major' ? 'flex' : 'none';

    const titleMap = { faculty: 'Faculty', degree: 'Degree', major: 'Major', skill: 'Skill' };
    document.getElementById('sm-title').textContent = (item ? 'Edit ' : 'Add ') + titleMap[type];
    document.getElementById('sm-name-label').textContent = titleMap[type] + ' Name';

    let id = '';
    let name = '';
    if (item) {
      if (type === 'faculty') { id = item.Faculty_ID; name = item.FacultyName; }
      if (type === 'degree') {
        id = item.Degree_ID; name = item.DegreeName;
        document.getElementById('sm-faculty-id').value = item.Faculty_ID;
        document.getElementById('sm-study-level').value = item.StudyLevel;
      }
      if (type === 'major') {
        id = item.Major_ID; name = item.MajorName;
        document.getElementById('sm-degree-id').value = item.Degree_ID;
      }
      if (type === 'skill') { id = item.Skill_ID; name = item.SkillName; }
    }
    document.getElementById('sm-id').value = id;
    document.getElementById('sm-name').value = name;
    UniLinkUI.setButtonState(btn, 'idle', 'Save');
    AdminUI.openModal('struct-modal');
  };

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    alertEl.classList.remove('is-visible');
    const type = document.getElementById('sm-type').value;
    const id = document.getElementById('sm-id').value;
    const action = (id ? 'update_' : 'create_') + type;

    UniLinkUI.setButtonState(btn, 'loading', 'Saving...');
    try {
      const data = await UniLinkUI.apiPost('api/admin/structure.php', {
        action,
        id,
        name: document.getElementById('sm-name').value.trim(),
        faculty_id: document.getElementById('sm-faculty-id').value,
        study_level: document.getElementById('sm-study-level').value,
        degree_id: document.getElementById('sm-degree-id').value,
      });
      if (!data.success) {
        UniLinkUI.setButtonState(btn, 'idle');
        alertEl.textContent = data.message || 'Unable to save.';
        alertEl.classList.add('is-visible');
        return;
      }
      UniLinkUI.setButtonState(btn, 'success', 'Saved');
      await UniLinkUI.wait(600);
      const tabMap = { faculty: 'faculties', degree: 'degrees', major: 'majors', skill: 'skills' };
      window.location.href = 'admin_structure.php?tab=' + tabMap[type];
    } catch (err) {
      UniLinkUI.setButtonState(btn, 'idle');
      alertEl.textContent = 'Network error.';
      alertEl.classList.add('is-visible');
    }
  });

  document.querySelectorAll('.struct-del-btn').forEach((b) => {
    b.addEventListener('click', async () => {
      if (!window.confirm('Delete this item?')) return;
      UniLinkUI.setButtonState(b, 'loading', 'Deleting...');
      const data = await UniLinkUI.apiPost('api/admin/structure.php', {
        action: b.dataset.action,
        id: b.dataset.id,
      });
      if (!data.success) {
        UniLinkUI.setButtonState(b, 'idle');
        AdminUI.showToast(data.message || 'Delete blocked.', 'error');
        return;
      }
      UniLinkUI.setButtonState(b, 'success', 'Deleted');
      await UniLinkUI.wait(500);
      window.location.reload();
    });
  });

  document.querySelectorAll('.promote-skill-btn').forEach((b) => {
    b.addEventListener('click', async () => {
      UniLinkUI.setButtonState(b, 'loading', 'Promoting...');
      const data = await UniLinkUI.apiPost('api/admin/structure.php', {
        action: 'promote_skill',
        id: b.dataset.id,
      });
      if (!data.success) {
        UniLinkUI.setButtonState(b, 'idle');
        AdminUI.showToast(data.message || 'Failed.', 'error');
        return;
      }
      UniLinkUI.setButtonState(b, 'success', 'Promoted');
      await UniLinkUI.wait(600);
      window.location.href = 'admin_structure.php?tab=skills';
    });
  });
})();
</script>
HTML;

render_admin_footer($structScript);
