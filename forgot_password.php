<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/session.php';

start_secure_session();
redirect_if_logged_in();

$pageTitle = 'Forgot Password';
require __DIR__ . '/includes/auth_head.php';
?>
<body>
  <main class="auth-shell">
    <section class="auth-card" aria-labelledby="fp-heading">
      <div class="auth-brand">
        <img src="assets/images/unilink-logo.jpg" alt="UniLink Logo" class="auth-logo">
        <h1 id="fp-heading" class="auth-title">Reset your password</h1>
        <p class="auth-subtitle" id="fp-subtitle">Enter your registered campus email to receive a 6-digit code.</p>
      </div>

      <!-- 3-Step Indicator -->
      <nav class="stepper" aria-label="Password reset steps">
        <div class="stepper-item is-active" data-step-ind="1">
          <div class="stepper-circle">1</div>
          <div class="stepper-label">Campus Email</div>
        </div>
        <div class="stepper-item" data-step-ind="2">
          <div class="stepper-circle">2</div>
          <div class="stepper-label">Verify OTP</div>
        </div>
        <div class="stepper-item" data-step-ind="3">
          <div class="stepper-circle">3</div>
          <div class="stepper-label">New Password</div>
        </div>
      </nav>

      <div id="fp-alert" class="alert alert--error" role="alert">
        <svg class="alert-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <circle cx="12" cy="12" r="10"/>
          <line x1="12" y1="8" x2="12" y2="12"/>
          <line x1="12" y1="16" x2="12.01" y2="16"/>
        </svg>
        <span class="alert-text"></span>
      </div>

      <!-- STEP 1: Enter Email & Send OTP -->
      <div class="step-panel is-active" data-step-panel="1">
        <form id="fp-step1-form" class="form-stack" novalidate>
          <div class="form-group">
            <label for="fp-email" class="form-label">Campus Email</label>
            <input
              type="email"
              id="fp-email"
              class="form-input"
              placeholder="e.g. u2101234@siswa.um.edu.my"
              autocomplete="email"
              required
            >
            <p id="fp-email-error" class="field-error"></p>
          </div>

          <button type="submit" id="fp-send-btn" class="btn btn--primary btn--full">
            Send OTP
          </button>
        </form>
      </div>

      <!-- STEP 2: Verify 6-Digit OTP -->
      <div class="step-panel" data-step-panel="2">
        <form id="fp-step2-form" class="form-stack" novalidate>
          <div class="form-group">
            <div class="form-label-row">
              <label class="form-label">6-Digit Verification Code</label>
              <button type="button" id="fp-change-email" class="auth-link">Change email</button>
            </div>
            <p class="form-hint">Sent to <strong id="fp-sent-email"></strong>. Expires in 5 minutes.</p>

            <div class="otp-grid" id="fp-otp-grid" aria-label="6-digit OTP">
              <input type="text" inputmode="numeric" maxlength="1" class="otp-digit" aria-label="Digit 1">
              <input type="text" inputmode="numeric" maxlength="1" class="otp-digit" aria-label="Digit 2">
              <input type="text" inputmode="numeric" maxlength="1" class="otp-digit" aria-label="Digit 3">
              <input type="text" inputmode="numeric" maxlength="1" class="otp-digit" aria-label="Digit 4">
              <input type="text" inputmode="numeric" maxlength="1" class="otp-digit" aria-label="Digit 5">
              <input type="text" inputmode="numeric" maxlength="1" class="otp-digit" aria-label="Digit 6">
            </div>
            <p id="fp-otp-error" class="field-error"></p>

            <div class="otp-resend-row">
              <span>Didn't receive the code?</span>
              <button type="button" id="fp-resend-btn" class="auth-link">Resend OTP</button>
            </div>
          </div>

          <button type="submit" id="fp-verify-btn" class="btn btn--primary btn--full">
            Verify OTP
          </button>
        </form>
      </div>

      <!-- STEP 3: New Password -->
      <div class="step-panel" data-step-panel="3">
        <form id="fp-step3-form" class="form-stack" novalidate>
          <div class="form-group">
            <label for="fp-password" class="form-label">New Password</label>
            <div class="input-wrap">
              <input
                type="password"
                id="fp-password"
                class="form-input form-input--with-toggle"
                placeholder="Minimum 8 characters"
                autocomplete="new-password"
                required
              >
              <button type="button" class="pw-toggle" data-pw-toggle="fp-password" aria-label="Show password"></button>
            </div>
            <p id="fp-password-error" class="field-error"></p>
            <div class="pw-rules">
              <div class="pw-rule" id="fp-rule-len"><span class="pw-rule-dot"></span>At least 8 characters</div>
              <div class="pw-rule" id="fp-rule-mix"><span class="pw-rule-dot"></span>Contains at least one letter and one number</div>
            </div>
          </div>

          <div class="form-group">
            <label for="fp-confirm-password" class="form-label">Re-type Password</label>
            <div class="input-wrap">
              <input
                type="password"
                id="fp-confirm-password"
                class="form-input form-input--with-toggle"
                placeholder="Re-enter your new password"
                autocomplete="new-password"
                required
              >
              <button type="button" class="pw-toggle" data-pw-toggle="fp-confirm-password" aria-label="Show password"></button>
            </div>
            <p id="fp-confirm-error" class="field-error"></p>
          </div>

          <button type="submit" id="fp-reset-btn" class="btn btn--primary btn--full">
            Reset Password
          </button>
        </form>
      </div>

      <div class="auth-footer">
        Remembered your password? <a href="login.php" class="auth-link">Back to Sign in</a>
      </div>
    </section>

    <p class="auth-meta">Faculty of Computer Science &amp; Information Technology · Universiti Malaya</p>
  </main>

  <script src="assets/js/auth-ui.js"></script>
  <script>
    (function () {
      let currentEmail = '';
      let resendTimer = null;

      const alertBox = document.getElementById('fp-alert');
      const subtitle = document.getElementById('fp-subtitle');
      const emailInput = document.getElementById('fp-email');
      const emailError = document.getElementById('fp-email-error');
      const sendBtn = document.getElementById('fp-send-btn');

      const sentEmailLabel = document.getElementById('fp-sent-email');
      const otpGrid = UniLinkUI.initOtpGrid(document.getElementById('fp-otp-grid'));
      const otpError = document.getElementById('fp-otp-error');
      const verifyBtn = document.getElementById('fp-verify-btn');
      const resendBtn = document.getElementById('fp-resend-btn');
      const changeEmailBtn = document.getElementById('fp-change-email');

      const pwInput = document.getElementById('fp-password');
      const pwConfirmInput = document.getElementById('fp-confirm-password');
      const pwError = document.getElementById('fp-password-error');
      const confirmError = document.getElementById('fp-confirm-error');
      const ruleLen = document.getElementById('fp-rule-len');
      const ruleMix = document.getElementById('fp-rule-mix');
      const resetBtn = document.getElementById('fp-reset-btn');

      function goToStep(step) {
        UniLinkUI.clearAlert(alertBox);
        document.querySelectorAll('[data-step-panel]').forEach((panel) => {
          panel.classList.toggle('is-active', Number(panel.dataset.stepPanel) === step);
        });
        document.querySelectorAll('[data-step-ind]').forEach((item) => {
          const n = Number(item.dataset.stepInd);
          item.classList.toggle('is-active', n === step);
          item.classList.toggle('is-completed', n < step);
        });

        if (step === 1) {
          subtitle.textContent = 'Enter your registered campus email to receive a 6-digit code.';
        } else if (step === 2) {
          subtitle.textContent = 'Enter the 6-digit verification code sent to your inbox.';
          otpGrid.focusFirst();
        } else if (step === 3) {
          subtitle.textContent = 'Create a strong new password for your UniLink account.';
          pwInput.focus();
        }
      }

      function startResendCooldown() {
        let secs = 30;
        clearInterval(resendTimer);
        resendBtn.disabled = true;
        resendBtn.textContent = `Resend in ${secs}s`;
        resendTimer = setInterval(() => {
          secs -= 1;
          if (secs <= 0) {
            clearInterval(resendTimer);
            resendBtn.disabled = false;
            resendBtn.textContent = 'Resend OTP';
          } else {
            resendBtn.textContent = `Resend in ${secs}s`;
          }
        }, 1000);
      }

      // Step 1: Send OTP
      document.getElementById('fp-step1-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        UniLinkUI.clearAlert(alertBox);
        UniLinkUI.setFieldError(emailInput, emailError, '');

        const email = emailInput.value.trim();
        if (!email) {
          UniLinkUI.setFieldError(emailInput, emailError, 'Please enter your campus email.');
          return;
        }

        UniLinkUI.setButtonState(sendBtn, 'loading', 'Sending OTP...');
        try {
          const data = await UniLinkUI.apiPost('api/send_otp.php', {
            email,
            purpose: 'FORGOT_PASSWORD',
          });

          if (!data.success) {
            UniLinkUI.setButtonState(sendBtn, 'idle');
            if (data.field === 'email') {
              UniLinkUI.setFieldError(emailInput, emailError, data.message);
            } else {
              UniLinkUI.showAlert(alertBox, data.message || 'Unable to send OTP.', 'error');
            }
            return;
          }

          currentEmail = data.email || email;
          sentEmailLabel.textContent = currentEmail;
          UniLinkUI.setButtonState(sendBtn, 'success', 'OTP Sent');
          await UniLinkUI.wait(650);
          UniLinkUI.setButtonState(sendBtn, 'idle');
          otpGrid.clear();
          goToStep(2);
          startResendCooldown();
        } catch (err) {
          UniLinkUI.setButtonState(sendBtn, 'idle');
          UniLinkUI.showAlert(alertBox, 'Network error. Please try again.', 'error');
        }
      });

      changeEmailBtn.addEventListener('click', () => {
        clearInterval(resendTimer);
        goToStep(1);
      });

      resendBtn.addEventListener('click', async () => {
        if (!currentEmail || resendBtn.disabled) return;
        UniLinkUI.clearAlert(alertBox);
        resendBtn.disabled = true;
        resendBtn.textContent = 'Sending...';
        try {
          const data = await UniLinkUI.apiPost('api/send_otp.php', {
            email: currentEmail,
            purpose: 'FORGOT_PASSWORD',
          });
          if (!data.success) {
            resendBtn.disabled = false;
            resendBtn.textContent = 'Resend OTP';
            UniLinkUI.showAlert(alertBox, data.message || 'Failed to resend OTP.', 'error');
            return;
          }
          otpGrid.clear();
          otpGrid.focusFirst();
          UniLinkUI.showAlert(alertBox, 'A new 6-digit code has been sent to ' + currentEmail + '.', 'success');
          startResendCooldown();
        } catch (err) {
          resendBtn.disabled = false;
          resendBtn.textContent = 'Resend OTP';
          UniLinkUI.showAlert(alertBox, 'Network error while resending code.', 'error');
        }
      });

      // Step 2: Verify OTP
      document.getElementById('fp-step2-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        UniLinkUI.clearAlert(alertBox);
        otpGrid.setInvalid(false);
        UniLinkUI.setFieldError(null, otpError, '');

        const otp = otpGrid.getValue();
        if (!/^\d{6}$/.test(otp)) {
          otpGrid.setInvalid(true);
          UniLinkUI.setFieldError(null, otpError, 'Please enter all 6 digits.');
          return;
        }

        UniLinkUI.setButtonState(verifyBtn, 'loading', 'Verifying...');
        try {
          const data = await UniLinkUI.apiPost('api/verify_otp.php', {
            email: currentEmail,
            otp,
            purpose: 'FORGOT_PASSWORD',
          });

          if (!data.success) {
            UniLinkUI.setButtonState(verifyBtn, 'idle');
            otpGrid.setInvalid(true);
            UniLinkUI.setFieldError(null, otpError, data.message || 'Invalid OTP code.');
            return;
          }

          clearInterval(resendTimer);
          UniLinkUI.setButtonState(verifyBtn, 'success', 'Verified');
          await UniLinkUI.wait(650);
          UniLinkUI.setButtonState(verifyBtn, 'idle');
          goToStep(3);
        } catch (err) {
          UniLinkUI.setButtonState(verifyBtn, 'idle');
          UniLinkUI.showAlert(alertBox, 'Network error. Please try again.', 'error');
        }
      });

      // Live password checklist
      pwInput.addEventListener('input', () => {
        const val = pwInput.value;
        ruleLen.classList.toggle('is-met', val.length >= 8);
        ruleMix.classList.toggle('is-met', /[A-Za-z]/.test(val) && /\d/.test(val));
        UniLinkUI.setFieldError(pwInput, pwError, '');
      });

      pwConfirmInput.addEventListener('input', () => {
        UniLinkUI.setFieldError(pwConfirmInput, confirmError, '');
      });

      // Step 3: Reset Password
      document.getElementById('fp-step3-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        UniLinkUI.clearAlert(alertBox);
        UniLinkUI.setFieldError(pwInput, pwError, '');
        UniLinkUI.setFieldError(pwConfirmInput, confirmError, '');

        const password = pwInput.value;
        const confirmPassword = pwConfirmInput.value;

        let valid = true;
        if (password.length < 8 || !/[A-Za-z]/.test(password) || !/\d/.test(password)) {
          UniLinkUI.setFieldError(pwInput, pwError, 'Use at least 8 characters including a letter and a number.');
          valid = false;
        }
        if (password !== confirmPassword) {
          UniLinkUI.setFieldError(pwConfirmInput, confirmError, 'Passwords do not match.');
          valid = false;
        }
        if (!valid) return;

        UniLinkUI.setButtonState(resetBtn, 'loading', 'Resetting password...');
        try {
          const data = await UniLinkUI.apiPost('api/reset_password.php', {
            password,
            confirm_password: confirmPassword,
          });

          if (!data.success) {
            UniLinkUI.setButtonState(resetBtn, 'idle');
            if (data.field === 'password') {
              UniLinkUI.setFieldError(pwInput, pwError, data.message);
            } else if (data.field === 'confirm_password') {
              UniLinkUI.setFieldError(pwConfirmInput, confirmError, data.message);
            } else {
              UniLinkUI.showAlert(alertBox, data.message || 'Unable to reset password.', 'error');
            }
            return;
          }

          UniLinkUI.setButtonState(resetBtn, 'success', 'Password Reset');
          await UniLinkUI.wait(700);
          window.location.href = data.redirect || 'login.php?reset=1';
        } catch (err) {
          UniLinkUI.setButtonState(resetBtn, 'idle');
          UniLinkUI.showAlert(alertBox, 'Network error. Please try again.', 'error');
        }
      });
    })();
  </script>
</body>
</html>
