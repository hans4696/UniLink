<?php
declare(strict_types=1);

/**
 * Reusable In-App Change Password Modal for Students, Lecturers, and Admins.
 */
?>
<div id="change-password-modal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="cp-modal-title">
  <div class="modal modal--sm">
    <div class="modal-header">
      <h2 id="cp-modal-title" class="modal-title">Change Password</h2>
      <button type="button" class="icon-btn" data-close-modal="change-password-modal" aria-label="Close modal">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
        </svg>
      </button>
    </div>

    <form id="change-password-form" novalidate>
      <div class="modal-body">
        <div id="cp-alert" class="alert alert--error" role="alert"></div>

        <div class="form-group">
          <label for="cp-old" class="form-label">Current (Old) Password</label>
          <div style="position:relative;">
            <input type="password" id="cp-old" class="form-input" style="padding-right:42px;" autocomplete="current-password" required>
            <button type="button" class="cp-eye-btn" data-target="cp-old" aria-label="Toggle password visibility" style="position:absolute;right:8px;top:50%;transform:translateY(-50%);border:none;background:transparent;color:var(--text-secondary);cursor:pointer;padding:4px;">
              <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
            </button>
          </div>
        </div>

        <div class="form-group">
          <label for="cp-new" class="form-label">New Password</label>
          <div style="position:relative;">
            <input type="password" id="cp-new" class="form-input" style="padding-right:42px;" minlength="8" autocomplete="new-password" placeholder="Minimum 8 characters" required>
            <button type="button" class="cp-eye-btn" data-target="cp-new" aria-label="Toggle password visibility" style="position:absolute;right:8px;top:50%;transform:translateY(-50%);border:none;background:transparent;color:var(--text-secondary);cursor:pointer;padding:4px;">
              <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
            </button>
          </div>
        </div>

        <div class="form-group">
          <label for="cp-retype" class="form-label">Re-type New Password</label>
          <div style="position:relative;">
            <input type="password" id="cp-retype" class="form-input" style="padding-right:42px;" minlength="8" autocomplete="new-password" placeholder="Re-enter new password" required>
            <button type="button" class="cp-eye-btn" data-target="cp-retype" aria-label="Toggle password visibility" style="position:absolute;right:8px;top:50%;transform:translateY(-50%);border:none;background:transparent;color:var(--text-secondary);cursor:pointer;padding:4px;">
              <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
            </button>
          </div>
          <p id="cp-match-hint" class="form-hint" style="display:none;color:var(--danger);">Passwords do not match.</p>
        </div>
      </div>

      <div class="modal-footer">
        <button type="button" class="btn btn--secondary" data-close-modal="change-password-modal">Cancel</button>
        <button type="submit" id="cp-submit-btn" class="btn btn--primary">Change Password</button>
      </div>
    </form>
  </div>
</div>

<script>
(function () {
  const modal = document.getElementById('change-password-modal');
  const form = document.getElementById('change-password-form');
  const alertEl = document.getElementById('cp-alert');
  const oldEl = document.getElementById('cp-old');
  const newEl = document.getElementById('cp-new');
  const retypeEl = document.getElementById('cp-retype');
  const matchHint = document.getElementById('cp-match-hint');
  const submitBtn = document.getElementById('cp-submit-btn');

  window.openChangePasswordModal = function () {
    if (!modal) return;
    alertEl.classList.remove('is-visible');
    alertEl.textContent = '';
    form.reset();
    matchHint.style.display = 'none';
    UniLinkUI.setButtonState(submitBtn, 'idle', 'Change Password');
    const profileDropdown = document.getElementById('profile-dropdown');
    if (profileDropdown) profileDropdown.classList.remove('is-open');
    modal.classList.add('is-open');
    oldEl.focus();
  };

  document.querySelectorAll('.cp-eye-btn').forEach((btn) => {
    btn.addEventListener('click', () => {
      const target = document.getElementById(btn.getAttribute('data-target'));
      if (!target) return;
      target.type = target.type === 'password' ? 'text' : 'password';
    });
  });

  function checkMatch() {
    if (retypeEl.value && newEl.value !== retypeEl.value) {
      matchHint.style.display = 'block';
      return false;
    }
    matchHint.style.display = 'none';
    return true;
  }

  newEl.addEventListener('input', checkMatch);
  retypeEl.addEventListener('input', checkMatch);

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    alertEl.classList.remove('is-visible');

    if (!oldEl.value) {
      alertEl.textContent = 'Please enter your current password.';
      alertEl.classList.add('is-visible');
      return;
    }
    if (newEl.value.length < 8) {
      alertEl.textContent = 'New password must be at least 8 characters.';
      alertEl.classList.add('is-visible');
      return;
    }
    if (!checkMatch() || newEl.value !== retypeEl.value) {
      alertEl.textContent = 'New passwords do not match.';
      alertEl.classList.add('is-visible');
      return;
    }

    UniLinkUI.setButtonState(submitBtn, 'loading', 'Updating...');
    try {
      const data = await UniLinkUI.apiPost('api/change_password.php', {
        old_password: oldEl.value,
        new_password: newEl.value,
        retype_password: retypeEl.value,
      });

      if (!data.success) {
        UniLinkUI.setButtonState(submitBtn, 'idle');
        alertEl.textContent = data.message || 'Unable to change password.';
        alertEl.classList.add('is-visible');
        return;
      }

      UniLinkUI.setButtonState(submitBtn, 'success', 'Updated');
      const banner = document.getElementById('must-change-pw-banner');
      if (banner) banner.remove();

      await UniLinkUI.wait(700);
      modal.classList.remove('is-open');
      UniLinkUI.setButtonState(submitBtn, 'idle', 'Change Password');
      if (window.AdminUI) AdminUI.showToast('Password updated successfully!', 'success');
      else if (window.StudentUI) StudentUI.showToast('Password updated successfully!', 'success');
      else if (window.LecturerUI) LecturerUI.showToast('Password updated successfully!', 'success');
    } catch (err) {
      UniLinkUI.setButtonState(submitBtn, 'idle');
      alertEl.textContent = 'Network error. Please try again.';
      alertEl.classList.add('is-visible');
    }
  });
})();
</script>
