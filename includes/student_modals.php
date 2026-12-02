<?php
declare(strict_types=1);

/**
 * Shared Apply Modal + Create Recruitment Post / Private Team Modal for Student pages.
 * Expects $allSkills (array) and $unassignedGroupings (array) optionally set.
 */
$modalSkills              = $allSkills ?? [];
$modalUnassignedGroupings = $unassignedGroupings ?? [];
?>

<!-- Apply to Recruitment Post Modal -->
<div id="apply-post-modal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="apply-modal-title">
  <div class="modal modal--sm">
    <div class="modal-header">
      <h2 id="apply-modal-title" class="modal-title">Apply to Join Team</h2>
      <button type="button" class="icon-btn" data-close-modal="apply-post-modal" aria-label="Close modal">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
        </svg>
      </button>
    </div>

    <form id="apply-post-form" novalidate>
      <div class="modal-body">
        <div id="apply-alert" class="alert alert--error" role="alert"></div>
        <input type="hidden" id="apply-post-id" value="">

        <div style="background:var(--bg-page);border:1px solid var(--border);border-radius:10px;padding:12px;">
          <div style="font-size:12px;color:var(--text-secondary);">Applying to</div>
          <div id="apply-post-summary" style="font-size:14px;font-weight:600;color:var(--text-primary);margin-top:2px;"></div>
        </div>

        <div class="form-group">
          <label for="apply-role" class="form-label">Preferred Role <span style="color:var(--text-muted);font-weight:400;">(Optional)</span></label>
          <input type="text" id="apply-role" class="form-input" maxlength="80" placeholder="e.g. Backend Developer, UI/UX Designer">
        </div>

        <div class="form-group">
          <label for="apply-note" class="form-label">Cover Note <span style="color:var(--text-muted);font-weight:400;">(Optional)</span></label>
          <textarea id="apply-note" class="form-textarea" placeholder="Briefly introduce your skills or availability..."></textarea>
        </div>
      </div>

      <div class="modal-footer">
        <button type="button" class="btn btn--secondary" data-close-modal="apply-post-modal">Cancel</button>
        <button type="submit" id="apply-submit-btn" class="btn btn--primary">Submit Application</button>
      </div>
    </form>
  </div>
</div>

<?php if (isset($includeCreateTeamModal) && $includeCreateTeamModal): ?>
<!-- Create Recruitment Post / Private Team Modal -->
<div id="create-student-team-modal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="cst-title">
  <div class="modal">
    <div class="modal-header">
      <h2 id="cst-title" class="modal-title">Create Recruitment Post</h2>
      <button type="button" class="icon-btn" data-close-modal="create-student-team-modal" aria-label="Close modal">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
        </svg>
      </button>
    </div>

    <form id="cst-form" novalidate>
      <div class="modal-body">
        <div id="cst-alert" class="alert alert--error" role="alert"></div>
        <input type="hidden" id="cst-mode" value="post">

        <div class="form-group">
          <label for="cst-grouping" class="form-label">Project / Event Grouping</label>
          <select id="cst-grouping" class="form-select" required>
            <?php if (count($modalUnassignedGroupings) === 0): ?>
              <option value="">No unlocked unassigned groupings available</option>
            <?php else: ?>
              <?php foreach ($modalUnassignedGroupings as $ug): ?>
                <?php
                  $lbl = ($ug['GroupingType'] === 'COURSE' ? ($ug['CourseCode'] . ' · ' . $ug['OccNames'] . ' — ') : 'Event — ') . $ug['Title'];
                ?>
                <option value="<?= e($ug['Grouping_ID']) ?>"><?= e($lbl) ?></option>
              <?php endforeach; ?>
            <?php endif; ?>
          </select>
        </div>

        <div class="form-group">
          <label for="cst-team-name" class="form-label">Team Name</label>
          <input type="text" id="cst-team-name" class="form-input" maxlength="100" placeholder="e.g. ByteBuilders" required>
        </div>

        <div id="cst-post-fields" style="display:flex;flex-direction:column;gap:14px;">
          <div class="form-group">
            <label for="cst-post-title" class="form-label">Recruitment Post Title</label>
            <input type="text" id="cst-post-title" class="form-input" maxlength="150" placeholder="e.g. Looking for 2 Backend & UI/UX teammates">
          </div>

          <div class="form-group">
            <label for="cst-desc" class="form-label">Description <span style="color:var(--text-muted);font-weight:400;">(Optional)</span></label>
            <textarea id="cst-desc" class="form-textarea" placeholder="Share your project goals, meeting schedule, or preferences..."></textarea>
          </div>

          <div class="form-group">
            <label class="form-label">Looking for Skills <span style="color:var(--text-muted);font-weight:400;">(Reference only — does not block applicants)</span></label>
            <div class="skill-chips" id="cst-skill-chips">
              <?php foreach ($modalSkills as $sk): ?>
                <button type="button" class="skill-chip skill-chip--clickable cst-skill-btn" data-skill-id="<?= e($sk['Skill_ID']) ?>">
                  <?= e($sk['SkillName']) ?>
                </button>
              <?php endforeach; ?>
            </div>
          </div>
        </div>
      </div>

      <div class="modal-footer">
        <button type="button" class="btn btn--secondary" data-close-modal="create-student-team-modal">Cancel</button>
        <button type="submit" id="cst-submit-btn" class="btn btn--primary" <?= count($modalUnassignedGroupings) === 0 ? 'disabled' : '' ?>>Create Post</button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<script>
(function () {
  // Apply Modal logic
  const applyForm = document.getElementById('apply-post-form');
  const applyAlert = document.getElementById('apply-alert');
  const applyPostId = document.getElementById('apply-post-id');
  const applySummary = document.getElementById('apply-post-summary');
  const applyRole = document.getElementById('apply-role');
  const applyNote = document.getElementById('apply-note');
  const applyBtn = document.getElementById('apply-submit-btn');

  window.openApplyModal = function (info) {
    applyAlert.classList.remove('is-visible');
    applyPostId.value = info.post_id || '';
    applySummary.textContent = (info.title || '') + ' (' + (info.team_name || '') + ')';
    applyRole.value = '';
    applyNote.value = '';
    UniLinkUI.setButtonState(applyBtn, 'idle', 'Submit Application');
    StudentUI.openModal('apply-post-modal');
  };

  if (applyForm) {
    applyForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      applyAlert.classList.remove('is-visible');
      UniLinkUI.setButtonState(applyBtn, 'loading', 'Submitting...');

      try {
        const data = await UniLinkUI.apiPost('api/student/apply_post.php', {
          post_id: applyPostId.value,
          preferred_role: applyRole.value.trim(),
          cover_note: applyNote.value.trim(),
        });
        if (!data.success) {
          UniLinkUI.setButtonState(applyBtn, 'idle');
          applyAlert.textContent = data.message || 'Unable to submit application.';
          applyAlert.classList.add('is-visible');
          return;
        }
        UniLinkUI.setButtonState(applyBtn, 'success', 'Applied');
        await UniLinkUI.wait(650);
        window.location.reload();
      } catch (err) {
        UniLinkUI.setButtonState(applyBtn, 'idle');
        applyAlert.textContent = 'Network error. Please try again.';
        applyAlert.classList.add('is-visible');
      }
    });
  }

  // Create Recruitment Post / Private Team Modal logic
  const cstForm = document.getElementById('cst-form');
  if (cstForm) {
    const cstMode = document.getElementById('cst-mode');
    const cstTitle = document.getElementById('cst-title');
    const cstGrouping = document.getElementById('cst-grouping');
    const cstTeamName = document.getElementById('cst-team-name');
    const cstPostFields = document.getElementById('cst-post-fields');
    const cstPostTitle = document.getElementById('cst-post-title');
    const cstDesc = document.getElementById('cst-desc');
    const cstAlert = document.getElementById('cst-alert');
    const cstBtn = document.getElementById('cst-submit-btn');

    document.querySelectorAll('.cst-skill-btn').forEach((chip) => {
      chip.addEventListener('click', () => chip.classList.toggle('skill-chip--selected'));
    });

    window.openCreateStudentTeamModal = function (mode, groupingId) {
      cstAlert.classList.remove('is-visible');
      cstMode.value = mode === 'private_team' ? 'private_team' : 'post';
      const isPrivate = cstMode.value === 'private_team';

      cstTitle.textContent = isPrivate ? 'Form Private Team' : 'Create Recruitment Post';
      cstPostFields.style.display = isPrivate ? 'none' : 'flex';
      cstBtn.textContent = isPrivate ? 'Form Private Team' : 'Create Post';
      cstBtn.dataset.originalHtml = cstBtn.textContent;

      if (groupingId && cstGrouping.querySelector(`option[value="${groupingId}"]`)) {
        cstGrouping.value = groupingId;
      }
      cstTeamName.value = '';
      cstPostTitle.value = '';
      cstDesc.value = '';
      document.querySelectorAll('.cst-skill-btn').forEach((c) => c.classList.remove('skill-chip--selected'));
      StudentUI.openModal('create-student-team-modal');
    };

    cstForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      cstAlert.classList.remove('is-visible');

      const mode = cstMode.value;
      const skillIds = Array.from(document.querySelectorAll('.cst-skill-btn.skill-chip--selected')).map((b) => b.dataset.skillId);

      UniLinkUI.setButtonState(cstBtn, 'loading', mode === 'private_team' ? 'Creating team...' : 'Publishing...');
      try {
        const data = await UniLinkUI.apiPost('api/student/create_team_or_post.php', {
          mode,
          grouping_id: cstGrouping.value,
          team_name: cstTeamName.value.trim(),
          post_title: cstPostTitle.value.trim(),
          description: cstDesc.value.trim(),
          skill_ids: skillIds,
        });
        if (!data.success) {
          UniLinkUI.setButtonState(cstBtn, 'idle');
          cstAlert.textContent = data.message || 'Unable to create team.';
          cstAlert.classList.add('is-visible');
          return;
        }
        UniLinkUI.setButtonState(cstBtn, 'success', mode === 'private_team' ? 'Team Formed' : 'Published');
        await UniLinkUI.wait(650);
        if (data.redirect) {
          window.location.href = data.redirect;
        } else {
          window.location.reload();
        }
      } catch (err) {
        UniLinkUI.setButtonState(cstBtn, 'idle');
        cstAlert.textContent = 'Network error. Please try again.';
        cstAlert.classList.add('is-visible');
      }
    });
  }
})();
</script>
