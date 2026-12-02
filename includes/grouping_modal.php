<?php
declare(strict_types=1);

/**
 * Reusable Create / Edit Grouping Modal (supports both Course Groupings and Events).
 * Expects $courses (array) and $allMajors (array) to be available in scope (default empty arrays).
 */
$modalCourses = $courses ?? [];
$modalMajors  = $allMajors ?? [];
?>
<div id="grouping-modal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="gm-title">
  <div class="modal">
    <div class="modal-header">
      <h2 id="gm-title" class="modal-title">Create Grouping</h2>
      <button type="button" class="icon-btn" data-close-modal="grouping-modal" aria-label="Close modal">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <line x1="18" y1="6" x2="6" y2="18"/>
          <line x1="6" y1="6" x2="18" y2="18"/>
        </svg>
      </button>
    </div>

    <form id="grouping-modal-form" novalidate>
      <div class="modal-body">
        <div id="gm-alert" class="alert alert--error" role="alert"></div>

        <input type="hidden" id="gm-mode" value="create_course">
        <input type="hidden" id="gm-grouping-id" value="">
        <input type="hidden" id="gm-grouping-type" value="COURSE">

        <!-- Course & OCC Selection (Course mode only) -->
        <div id="gm-course-section" class="form-group">
          <div class="form-group" style="margin-bottom:10px;">
            <label for="gm-course-select" class="form-label">Course</label>
            <select id="gm-course-select" class="form-select">
              <?php foreach ($modalCourses as $mc): ?>
                <option value="<?= e($mc['Course_ID']) ?>">
                  <?= e($mc['CourseCode'] . ' — ' . $mc['CourseName']) ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>

          <div id="gm-occ-create-wrap">
            <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:6px;">
              <label class="form-label">Target OCCs</label>
              <label style="font-size:12.5px;color:var(--accent);cursor:pointer;display:inline-flex;align-items:center;gap:5px;">
                <input type="checkbox" id="gm-apply-all-occs" style="accent-color:var(--accent);">
                Apply to all OCCs in this course
              </label>
            </div>
            <div id="gm-occ-checkboxes" class="check-grid"></div>
          </div>

          <div class="form-group" style="margin-top:12px;">
            <label class="form-label">OCC Mixing Rule</label>
            <div class="radio-row">
              <label class="radio-pill">
                <input type="radio" name="gm_occ_rule" value="SAME_OCC" checked>
                <span>Same OCC Only</span>
              </label>
              <label class="radio-pill">
                <input type="radio" name="gm_occ_rule" value="ANY_OCC">
                <span>Different OCC Allowed</span>
              </label>
            </div>
            <p class="form-hint" id="gm-occ-rule-hint">
              Same OCC Only creates one independent grouping per selected OCC. Different OCC Allowed merges selected OCCs into one shared grouping.
            </p>
          </div>
        </div>

        <!-- Event Target Audience (Event mode only) -->
        <div id="gm-event-section" class="form-group" style="display:none;">
          <label class="form-label">Target Audience</label>
          <div class="radio-row" style="margin-bottom:8px;">
            <label class="radio-pill"><input type="radio" name="gm_audience" value="ALL" checked><span>All Students</span></label>
            <label class="radio-pill"><input type="radio" name="gm_audience" value="STUDY_LEVEL"><span>By Study Level</span></label>
            <label class="radio-pill"><input type="radio" name="gm_audience" value="MAJOR"><span>By Major</span></label>
            <label class="radio-pill"><input type="radio" name="gm_audience" value="COMBINED"><span>Study Level + Majors</span></label>
          </div>

          <div id="gm-study-level-box" class="sub-box" style="margin-bottom:8px;">
            <label for="gm-study-level" class="form-label">Study Level</label>
            <select id="gm-study-level" class="form-select" style="margin-top:6px;">
              <option value="Undergraduate">Undergraduate</option>
              <option value="Postgraduate">Postgraduate</option>
            </select>
          </div>

          <div id="gm-majors-box" class="sub-box">
            <label class="form-label" style="display:block;margin-bottom:8px;">Target Programs / Majors</label>
            <div class="check-grid">
              <?php foreach ($modalMajors as $maj): ?>
                <label class="check-card">
                  <input type="checkbox" class="gm-major-cb" value="<?= e($maj['Major_ID']) ?>">
                  <span><?= e($maj['MajorName']) ?></span>
                </label>
              <?php endforeach; ?>
            </div>
          </div>
        </div>

        <!-- Title, Description, Deadline -->
        <div class="form-group">
          <label for="gm-title-input" class="form-label">Grouping Title</label>
          <input type="text" id="gm-title-input" class="form-input" placeholder="e.g. Final Group Project" maxlength="150" required>
        </div>

        <div class="form-group">
          <label for="gm-desc-input" class="form-label">Description <span style="color:var(--text-muted);font-weight:400;">(Optional)</span></label>
          <textarea id="gm-desc-input" class="form-textarea" placeholder="Instructions, deliverables, or theme..."></textarea>
        </div>

        <div class="form-grid-2">
          <div class="form-group">
            <label for="gm-min-size" class="form-label">Min Group Size</label>
            <input type="number" id="gm-min-size" class="form-input" min="1" value="3" required>
          </div>
          <div class="form-group">
            <label for="gm-max-size" class="form-label">Max Group Size</label>
            <input type="number" id="gm-max-size" class="form-input" min="1" value="5" required>
          </div>
        </div>

        <div class="form-group">
          <label for="gm-deadline" class="form-label">Team Formation Deadline <span style="color:var(--text-muted);font-weight:400;">(Optional)</span></label>
          <input type="datetime-local" id="gm-deadline" class="form-input">
        </div>

        <!-- Gender Rule -->
        <div class="form-group">
          <label class="form-label">Gender Rule</label>
          <div class="radio-row">
            <label class="radio-pill"><input type="radio" name="gm_gender" value="NONE" checked><span>No Restriction</span></label>
            <label class="radio-pill"><input type="radio" name="gm_gender" value="MIXED"><span>Mixed Gender Required</span></label>
            <label class="radio-pill"><input type="radio" name="gm_gender" value="SPECIFIC"><span>Specific Counts</span></label>
          </div>
          <div id="gm-gender-specific-box" class="sub-box" style="margin-top:6px;">
            <div class="form-grid-2">
              <div class="form-group">
                <label for="gm-min-male" class="form-label">Min Male</label>
                <input type="number" id="gm-min-male" class="form-input" min="0" placeholder="Optional">
              </div>
              <div class="form-group">
                <label for="gm-max-male" class="form-label">Max Male</label>
                <input type="number" id="gm-max-male" class="form-input" min="0" placeholder="Optional">
              </div>
              <div class="form-group">
                <label for="gm-min-female" class="form-label">Min Female</label>
                <input type="number" id="gm-min-female" class="form-input" min="0" placeholder="Optional">
              </div>
              <div class="form-group">
                <label for="gm-max-female" class="form-label">Max Female</label>
                <input type="number" id="gm-max-female" class="form-input" min="0" placeholder="Optional">
              </div>
            </div>
          </div>
        </div>

        <!-- Nationality Rule -->
        <div class="form-group">
          <label class="form-label">Nationality Rule</label>
          <div class="radio-row">
            <label class="radio-pill"><input type="radio" name="gm_nat" value="NONE" checked><span>No Restriction</span></label>
            <label class="radio-pill"><input type="radio" name="gm_nat" value="MULTI_NATIONAL"><span>Multi-National Required</span></label>
            <label class="radio-pill"><input type="radio" name="gm_nat" value="LIMITS"><span>Local / Foreign Limits</span></label>
          </div>
          <div id="gm-nat-limits-box" class="sub-box" style="margin-top:6px;">
            <div class="form-grid-2">
              <div class="form-group">
                <label for="gm-max-local" class="form-label">Max Local (Malaysian)</label>
                <input type="number" id="gm-max-local" class="form-input" min="0" placeholder="Optional">
              </div>
              <div class="form-group">
                <label for="gm-max-foreign" class="form-label">Max Foreign</label>
                <input type="number" id="gm-max-foreign" class="form-input" min="0" placeholder="Optional">
              </div>
            </div>
          </div>
        </div>
      </div>

      <div class="modal-footer">
        <button type="button" class="btn btn--secondary" data-close-modal="grouping-modal">Cancel</button>
        <button type="submit" id="gm-submit-btn" class="btn btn--primary">Create Grouping</button>
      </div>
    </form>
  </div>
</div>

<script>
(function () {
  const coursesData = <?= json_encode($modalCourses, JSON_UNESCAPED_UNICODE) ?>;

  const form = document.getElementById('grouping-modal-form');
  const alertEl = document.getElementById('gm-alert');
  const titleEl = document.getElementById('gm-title');
  const submitBtn = document.getElementById('gm-submit-btn');

  const modeInput = document.getElementById('gm-mode');
  const idInput = document.getElementById('gm-grouping-id');
  const typeInput = document.getElementById('gm-grouping-type');

  const courseSection = document.getElementById('gm-course-section');
  const courseSelect = document.getElementById('gm-course-select');
  const occCreateWrap = document.getElementById('gm-occ-create-wrap');
  const occCheckboxes = document.getElementById('gm-occ-checkboxes');
  const applyAllOccs = document.getElementById('gm-apply-all-occs');

  const eventSection = document.getElementById('gm-event-section');
  const studyLevelBox = document.getElementById('gm-study-level-box');
  const majorsBox = document.getElementById('gm-majors-box');
  const studyLevelSelect = document.getElementById('gm-study-level');

  const titleInput = document.getElementById('gm-title-input');
  const descInput = document.getElementById('gm-desc-input');
  const minSizeInput = document.getElementById('gm-min-size');
  const maxSizeInput = document.getElementById('gm-max-size');
  const deadlineInput = document.getElementById('gm-deadline');

  const genderBox = document.getElementById('gm-gender-specific-box');
  const natBox = document.getElementById('gm-nat-limits-box');

  function showModalError(msg) {
    alertEl.textContent = msg;
    alertEl.classList.add('is-visible');
    alertEl.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  }

  function clearModalError() {
    alertEl.textContent = '';
    alertEl.classList.remove('is-visible');
  }

  function renderOccCheckboxes(courseId, preselectAll) {
    const course = coursesData.find((c) => c.Course_ID === courseId) || coursesData[0];
    if (!course) {
      occCheckboxes.innerHTML = '<div class="form-hint">No OCCs found.</div>';
      return;
    }
    occCheckboxes.innerHTML = (course.OCCs || [])
      .map((occ, idx) => {
        const checked = preselectAll || idx === 0 ? 'checked' : '';
        return (
          '<label class="check-card">' +
          '<input type="checkbox" class="gm-occ-cb" value="' + UniLinkUI.escapeHtml(occ.Occ_ID) + '" ' + checked + '>' +
          '<span>' + UniLinkUI.escapeHtml(occ.OccName) + ' (' + occ.EnrolledCount + ')</span>' +
          '</label>'
        );
      })
      .join('');
    applyAllOccs.checked = Boolean(preselectAll);
  }

  if (courseSelect) {
    courseSelect.addEventListener('change', () => {
      renderOccCheckboxes(courseSelect.value, false);
    });
  }

  if (applyAllOccs) {
    applyAllOccs.addEventListener('change', () => {
      document.querySelectorAll('.gm-occ-cb').forEach((cb) => {
        cb.checked = applyAllOccs.checked;
      });
    });
  }

  document.querySelectorAll('input[name="gm_gender"]').forEach((r) => {
    r.addEventListener('change', () => {
      genderBox.classList.toggle('is-visible', r.value === 'SPECIFIC' && r.checked);
    });
  });

  document.querySelectorAll('input[name="gm_nat"]').forEach((r) => {
    r.addEventListener('change', () => {
      natBox.classList.toggle('is-visible', r.value === 'LIMITS' && r.checked);
    });
  });

  document.querySelectorAll('input[name="gm_audience"]').forEach((r) => {
    r.addEventListener('change', syncAudienceBoxes);
  });

  function syncAudienceBoxes() {
    const aud = document.querySelector('input[name="gm_audience"]:checked')?.value || 'ALL';
    studyLevelBox.classList.toggle('is-visible', aud === 'STUDY_LEVEL' || aud === 'COMBINED');
    majorsBox.classList.toggle('is-visible', aud === 'MAJOR' || aud === 'COMBINED');
  }

  function resetFields() {
    clearModalError();
    titleInput.value = '';
    descInput.value = '';
    minSizeInput.value = '3';
    maxSizeInput.value = '5';
    deadlineInput.value = '';
    document.querySelector('input[name="gm_gender"][value="NONE"]').checked = true;
    genderBox.classList.remove('is-visible');
    ['gm-min-male', 'gm-max-male', 'gm-min-female', 'gm-max-female', 'gm-max-local', 'gm-max-foreign'].forEach((id) => {
      document.getElementById(id).value = '';
    });
    document.querySelector('input[name="gm_nat"][value="NONE"]').checked = true;
    natBox.classList.remove('is-visible');
    document.querySelector('input[name="gm_occ_rule"][value="SAME_OCC"]').checked = true;
    document.querySelector('input[name="gm_audience"][value="ALL"]').checked = true;
    document.querySelectorAll('.gm-major-cb').forEach((cb) => (cb.checked = false));
    syncAudienceBoxes();
  }

  window.openCreateCourseGroupingModal = function (courseId) {
    resetFields();
    modeInput.value = 'create_course';
    idInput.value = '';
    typeInput.value = 'COURSE';
    titleEl.textContent = 'Create Course Grouping';
    submitBtn.textContent = 'Create Grouping';
    submitBtn.dataset.originalHtml = 'Create Grouping';

    courseSection.style.display = 'block';
    courseSelect.disabled = false;
    occCreateWrap.style.display = 'block';
    eventSection.style.display = 'none';

    if (courseId && courseSelect.querySelector(`option[value="${courseId}"]`)) {
      courseSelect.value = courseId;
    }
    renderOccCheckboxes(courseSelect.value, false);
    LecturerUI.openModal('grouping-modal');
  };

  window.openCreateEventModal = function () {
    resetFields();
    modeInput.value = 'create_event';
    idInput.value = '';
    typeInput.value = 'EVENT';
    titleEl.textContent = 'Create Competition / Event';
    submitBtn.textContent = 'Create Event';
    submitBtn.dataset.originalHtml = 'Create Event';

    courseSection.style.display = 'none';
    eventSection.style.display = 'block';
    LecturerUI.openModal('grouping-modal');
  };

  window.openEditGroupingModal = function (gp) {
    resetFields();
    const isEvent = gp.GroupingType === 'EVENT';
    modeInput.value = isEvent ? 'edit_event' : 'edit_course';
    idInput.value = gp.Grouping_ID;
    typeInput.value = gp.GroupingType;
    titleEl.textContent = 'Edit Grouping Rules';
    submitBtn.textContent = 'Save Rules';
    submitBtn.dataset.originalHtml = 'Save Rules';

    if (isEvent) {
      courseSection.style.display = 'none';
      eventSection.style.display = 'block';
      const aud = gp.TargetAudienceType || 'ALL';
      const audRadio = document.querySelector(`input[name="gm_audience"][value="${aud}"]`);
      if (audRadio) audRadio.checked = true;
      if (gp.TargetStudyLevel) studyLevelSelect.value = gp.TargetStudyLevel;
      const majorIds = (gp.TargetMajors || []).map((m) => m.Major_ID);
      document.querySelectorAll('.gm-major-cb').forEach((cb) => {
        cb.checked = majorIds.includes(cb.value);
      });
      syncAudienceBoxes();
    } else {
      courseSection.style.display = 'block';
      if (gp.Course_ID && courseSelect.querySelector(`option[value="${gp.Course_ID}"]`)) {
        courseSelect.value = gp.Course_ID;
      }
      courseSelect.disabled = true;
      occCreateWrap.style.display = 'none';
      eventSection.style.display = 'none';
      const occRuleRadio = document.querySelector(`input[name="gm_occ_rule"][value="${gp.OccRule || 'SAME_OCC'}"]`);
      if (occRuleRadio) occRuleRadio.checked = true;
    }

    titleInput.value = gp.Title || '';
    descInput.value = gp.Description || '';
    minSizeInput.value = gp.MinGroupSize || 3;
    maxSizeInput.value = gp.MaxGroupSize || 5;
    if (gp.Deadline) {
      deadlineInput.value = String(gp.Deadline).replace(' ', 'T').slice(0, 16);
    }

    const gRule = gp.GenderRule || 'NONE';
    document.querySelector(`input[name="gm_gender"][value="${gRule}"]`).checked = true;
    genderBox.classList.toggle('is-visible', gRule === 'SPECIFIC');
    document.getElementById('gm-min-male').value = gp.MinMale ?? '';
    document.getElementById('gm-max-male').value = gp.MaxMale ?? '';
    document.getElementById('gm-min-female').value = gp.MinFemale ?? '';
    document.getElementById('gm-max-female').value = gp.MaxFemale ?? '';

    const nRule = gp.NationalityRule || 'NONE';
    document.querySelector(`input[name="gm_nat"][value="${nRule}"]`).checked = true;
    natBox.classList.toggle('is-visible', nRule === 'LIMITS');
    document.getElementById('gm-max-local').value = gp.MaxLocal ?? '';
    document.getElementById('gm-max-foreign').value = gp.MaxForeign ?? '';

    LecturerUI.openModal('grouping-modal');
  };

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    clearModalError();

    const mode = modeInput.value;
    const isEdit = mode.startsWith('edit_');
    const gType = typeInput.value;

    const payload = {
      grouping_id: idInput.value,
      grouping_type: gType,
      title: titleInput.value.trim(),
      description: descInput.value.trim(),
      min_group_size: minSizeInput.value,
      max_group_size: maxSizeInput.value,
      deadline: deadlineInput.value,
      gender_rule: document.querySelector('input[name="gm_gender"]:checked')?.value || 'NONE',
      min_male: document.getElementById('gm-min-male').value,
      max_male: document.getElementById('gm-max-male').value,
      min_female: document.getElementById('gm-min-female').value,
      max_female: document.getElementById('gm-max-female').value,
      nationality_rule: document.querySelector('input[name="gm_nat"]:checked')?.value || 'NONE',
      max_local: document.getElementById('gm-max-local').value,
      max_foreign: document.getElementById('gm-max-foreign').value,
    };

    if (gType === 'COURSE') {
      payload.course_id = courseSelect.value;
      payload.occ_rule = document.querySelector('input[name="gm_occ_rule"]:checked')?.value || 'SAME_OCC';
      if (!isEdit) {
        payload.occ_ids = Array.from(document.querySelectorAll('.gm-occ-cb:checked')).map((cb) => cb.value);
        if (payload.occ_ids.length === 0) {
          showModalError('Please select at least one OCC.');
          return;
        }
      }
    } else {
      payload.target_audience_type = document.querySelector('input[name="gm_audience"]:checked')?.value || 'ALL';
      payload.target_study_level = studyLevelSelect.value;
      payload.target_major_ids = Array.from(document.querySelectorAll('.gm-major-cb:checked')).map((cb) => cb.value);
      if ((payload.target_audience_type === 'MAJOR' || payload.target_audience_type === 'COMBINED') && payload.target_major_ids.length === 0) {
        showModalError('Please select at least one target program/major.');
        return;
      }
    }

    const clientErrors = LecturerUI.validateGroupingConditions(payload);
    if (clientErrors.length > 0) {
      showModalError(clientErrors[0]);
      return;
    }

    const endpoint = isEdit ? 'api/lecturer/update_grouping.php' : 'api/lecturer/create_grouping.php';
    UniLinkUI.setButtonState(submitBtn, 'loading', isEdit ? 'Saving rules...' : 'Creating...');

    try {
      const data = await UniLinkUI.apiPost(endpoint, payload);
      if (!data.success) {
        UniLinkUI.setButtonState(submitBtn, 'idle');
        showModalError(data.message || 'Unable to save grouping.');
        return;
      }

      UniLinkUI.setButtonState(submitBtn, 'success', isEdit ? 'Saved' : 'Created');
      await UniLinkUI.wait(650);
      window.location.reload();
    } catch (err) {
      UniLinkUI.setButtonState(submitBtn, 'idle');
      showModalError('Network error. Please try again.');
    }
  });
})();
</script>
