<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/session.php';

start_secure_session();
redirect_if_logged_in();

$flashMessage = '';
if (isset($_GET['logged_out']) && $_GET['logged_out'] === '1') {
    $flashMessage = 'You have been signed out of the Admin Portal.';
}

$pageTitle = 'Admin Sign In';
require __DIR__ . '/includes/auth_head.php';
?>
<body>
  <main class="auth-shell">
    <section class="auth-card" aria-labelledby="admin-login-heading">
      <div class="auth-brand">
        <img src="assets/images/unilink-logo.jpg" alt="UniLink Logo" class="auth-logo">
        <span class="role-pill" style="margin-bottom:10px;">Admin Portal</span>
        <h1 id="admin-login-heading" class="auth-title">Administrator Sign In</h1>
        <p class="auth-subtitle">Restricted to authorized FCSIT academic &amp; system administrators.</p>
      </div>

      <?php if ($flashMessage !== ''): ?>
        <div class="alert alert--info is-visible" role="status">
          <span class="alert-text"><?= e($flashMessage) ?></span>
        </div>
      <?php endif; ?>

      <div id="admin-login-alert" class="alert alert--error" role="alert">
        <svg class="alert-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <circle cx="12" cy="12" r="10"/>
          <line x1="12" y1="8" x2="12" y2="12"/>
          <line x1="12" y1="16" x2="12.01" y2="16"/>
        </svg>
        <span class="alert-text"></span>
      </div>

      <form id="admin-login-form" class="form-stack" novalidate>
        <div class="form-group">
          <label for="admin-identifier" class="form-label">Admin Email or Staff Number</label>
          <input
            type="text"
            id="admin-identifier"
            class="form-input"
            placeholder="e.g. admin@um.edu.my or ADM001"
            autocomplete="username"
            required
          >
          <p id="admin-identifier-error" class="field-error"></p>
        </div>

        <div class="form-group">
          <label for="admin-password" class="form-label">Password</label>
          <div class="input-wrap">
            <input
              type="password"
              id="admin-password"
              class="form-input form-input--with-toggle"
              placeholder="Enter administrator password"
              autocomplete="current-password"
              required
            >
            <button type="button" class="pw-toggle" data-pw-toggle="admin-password" aria-label="Show password"></button>
          </div>
          <p id="admin-password-error" class="field-error"></p>
        </div>

        <button type="submit" id="admin-login-btn" class="btn btn--primary btn--full">
          Sign in to Admin Portal
        </button>
      </form>

      <div class="auth-footer">
        Student or Lecturer? <a href="login.php" class="auth-link">Go to Campus Login</a>
      </div>
    </section>

    <p class="auth-meta">Faculty of Computer Science &amp; Information Technology · Universiti Malaya</p>
  </main>

  <script src="assets/js/auth-ui.js"></script>
  <script>
    (function () {
      const form = document.getElementById('admin-login-form');
      const idInput = document.getElementById('admin-identifier');
      const pwInput = document.getElementById('admin-password');
      const idErr = document.getElementById('admin-identifier-error');
      const pwErr = document.getElementById('admin-password-error');
      const alertBox = document.getElementById('admin-login-alert');
      const btn = document.getElementById('admin-login-btn');

      idInput.addEventListener('input', () => UniLinkUI.setFieldError(idInput, idErr, ''));
      pwInput.addEventListener('input', () => UniLinkUI.setFieldError(pwInput, pwErr, ''));

      form.addEventListener('submit', async (e) => {
        e.preventDefault();
        UniLinkUI.clearAlert(alertBox);
        UniLinkUI.setFieldError(idInput, idErr, '');
        UniLinkUI.setFieldError(pwInput, pwErr, '');

        const identifier = idInput.value.trim();
        const password = pwInput.value;

        let bad = false;
        if (!identifier) {
          UniLinkUI.setFieldError(idInput, idErr, 'Please enter your Admin Email or Staff Number.');
          bad = true;
        }
        if (!password) {
          UniLinkUI.setFieldError(pwInput, pwErr, 'Please enter your password.');
          bad = true;
        }
        if (bad) return;

        UniLinkUI.setButtonState(btn, 'loading', 'Signing in...');
        try {
          const data = await UniLinkUI.apiPost('api/admin/auth_login.php', { identifier, password });
          if (!data.success) {
            UniLinkUI.setButtonState(btn, 'idle');
            if (data.field === 'identifier') {
              UniLinkUI.setFieldError(idInput, idErr, data.message);
            } else if (data.field === 'password') {
              UniLinkUI.setFieldError(pwInput, pwErr, data.message);
            } else {
              UniLinkUI.showAlert(alertBox, data.message || 'Unable to sign in.', 'error');
            }
            return;
          }

          UniLinkUI.setButtonState(btn, 'success', 'Signed in');
          await UniLinkUI.wait(650);
          window.location.href = data.redirect || 'admin_dashboard.php';
        } catch (err) {
          UniLinkUI.setButtonState(btn, 'idle');
          UniLinkUI.showAlert(alertBox, 'Network error. Please try again.', 'error');
        }
      });
    })();
  </script>
</body>
</html>
