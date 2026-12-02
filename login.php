<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/session.php';

start_secure_session();
redirect_if_logged_in();

$flashMessage = '';
$flashType    = 'success';

if (isset($_GET['registered']) && $_GET['registered'] === '1') {
    $flashMessage = 'Your UniLink account is now active. Please sign in below.';
} elseif (isset($_GET['reset']) && $_GET['reset'] === '1') {
    $flashMessage = 'Your password has been reset. You can now sign in with your new password.';
} elseif (isset($_GET['logged_out']) && $_GET['logged_out'] === '1') {
    $flashMessage = 'You have been signed out cleanly.';
    $flashType    = 'info';
}

$pageTitle = 'Sign In';
require __DIR__ . '/includes/auth_head.php';
?>
<body>
  <main class="auth-shell">
    <section class="auth-card" aria-labelledby="login-heading">
      <div class="auth-brand">
        <img src="assets/images/unilink-logo.jpg" alt="UniLink Logo" class="auth-logo">
        <h1 id="login-heading" class="auth-title">Welcome back</h1>
        <p class="auth-subtitle">Sign in to find teammates and manage your FCSIT group projects.</p>
      </div>

      <?php if ($flashMessage !== ''): ?>
        <div id="flash-alert" class="alert alert--<?= e($flashType) ?> is-visible" role="status">
          <svg class="alert-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <circle cx="12" cy="12" r="10"/>
            <path d="M9 12l2 2 4-4"/>
          </svg>
          <span class="alert-text"><?= e($flashMessage) ?></span>
        </div>
      <?php endif; ?>

      <div id="login-alert" class="alert alert--error" role="alert">
        <svg class="alert-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <circle cx="12" cy="12" r="10"/>
          <line x1="12" y1="8" x2="12" y2="12"/>
          <line x1="12" y1="16" x2="12.01" y2="16"/>
        </svg>
        <div>
          <span class="alert-text"></span>
          <span id="register-cta" style="display:none;margin-top:4px;">
            <a href="register.php" class="auth-link">Go to Register Account &rarr;</a>
          </span>
          <span id="admin-cta" style="display:none;margin-top:4px;">
            <a href="admin_login.php" class="auth-link">Sign in via Admin Portal &rarr;</a>
          </span>
        </div>
      </div>

      <form id="login-form" class="form-stack" novalidate>
        <div class="form-group">
          <label for="identifier" class="form-label">Email, Matric Number, or Staff Number</label>
          <input
            type="text"
            id="identifier"
            name="identifier"
            class="form-input"
            placeholder="e.g. u2101234@siswa.um.edu.my or U2101234"
            autocomplete="username"
            required
          >
          <p id="identifier-error" class="field-error"></p>
        </div>

        <div class="form-group">
          <div class="form-label-row">
            <label for="password" class="form-label">Password</label>
            <a href="forgot_password.php" class="auth-link">Forgot Password?</a>
          </div>
          <div class="input-wrap">
            <input
              type="password"
              id="password"
              name="password"
              class="form-input form-input--with-toggle"
              placeholder="Enter your password"
              autocomplete="current-password"
              required
            >
            <button
              type="button"
              class="pw-toggle"
              data-pw-toggle="password"
              aria-label="Show password"
            ></button>
          </div>
          <p id="password-error" class="field-error"></p>
        </div>

        <button type="submit" id="login-btn" class="btn btn--primary btn--full">
          Sign in
        </button>
      </form>

      <div class="auth-footer">
        New to UniLink? <a href="register.php" class="auth-link">Register Account</a>
      </div>
    </section>

    <p class="auth-meta">Faculty of Computer Science &amp; Information Technology · Universiti Malaya</p>
  </main>

  <script src="assets/js/auth-ui.js"></script>
  <script>
    (function () {
      const form = document.getElementById('login-form');
      const identifierInput = document.getElementById('identifier');
      const passwordInput = document.getElementById('password');
      const identifierError = document.getElementById('identifier-error');
      const passwordError = document.getElementById('password-error');
      const loginAlert = document.getElementById('login-alert');
      const registerCta = document.getElementById('register-cta');
      const adminCta = document.getElementById('admin-cta');
      const loginBtn = document.getElementById('login-btn');

      function clearErrors() {
        UniLinkUI.clearAlert(loginAlert);
        registerCta.style.display = 'none';
        adminCta.style.display = 'none';
        UniLinkUI.setFieldError(identifierInput, identifierError, '');
        UniLinkUI.setFieldError(passwordInput, passwordError, '');
      }

      identifierInput.addEventListener('input', () => UniLinkUI.setFieldError(identifierInput, identifierError, ''));
      passwordInput.addEventListener('input', () => UniLinkUI.setFieldError(passwordInput, passwordError, ''));

      form.addEventListener('submit', async (e) => {
        e.preventDefault();
        clearErrors();

        const identifier = identifierInput.value.trim();
        const password = passwordInput.value;

        let hasError = false;
        if (!identifier) {
          UniLinkUI.setFieldError(identifierInput, identifierError, 'Please enter your email, matric number, or staff number.');
          hasError = true;
        }
        if (!password) {
          UniLinkUI.setFieldError(passwordInput, passwordError, 'Please enter your password.');
          hasError = true;
        }
        if (hasError) return;

        UniLinkUI.setButtonState(loginBtn, 'loading', 'Signing in...');

        try {
          const data = await UniLinkUI.apiPost('api/auth_login.php', { identifier, password });

          if (!data.success) {
            UniLinkUI.setButtonState(loginBtn, 'idle');
            if (data.field === 'identifier') {
              UniLinkUI.setFieldError(identifierInput, identifierError, data.message);
            } else if (data.field === 'password') {
              UniLinkUI.setFieldError(passwordInput, passwordError, data.message);
            } else {
              UniLinkUI.showAlert(loginAlert, data.message || 'Unable to sign in.', 'error');
              if (data.needsRegistration) {
                registerCta.style.display = 'block';
              }
              if (data.isAdmin) {
                adminCta.style.display = 'block';
              }
            }
            return;
          }

          UniLinkUI.setButtonState(loginBtn, 'success', 'Signed in');
          await UniLinkUI.wait(650);
          window.location.href = data.redirect || 'dashboard.php';
        } catch (err) {
          UniLinkUI.setButtonState(loginBtn, 'idle');
          UniLinkUI.showAlert(loginAlert, 'Network error. Please check your connection and try again.', 'error');
        }
      });
    })();
  </script>
</body>
</html>
