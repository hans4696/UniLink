<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/includes/account_queries.php';

start_secure_session();
redirect_if_logged_in();

// Resume Step 4 only if a Student already activated their account in this session and hasn't finished Step 4 yet.
$resumeStep4 = false;
$initialSkills = [];
if (
    !empty($_SESSION['register']['password_set']) &&
    ($_SESSION['register']['UserRole'] ?? '') === 'STUDENT' &&
    !empty($_SESSION['register']['Student_ID'])
) {
    $resumeStep4 = true;
    $initialSkills = get_prebuilt_skills(get_db());
} else {
    unset($_SESSION['register']);
}

$pageTitle = 'Register Account';
require __DIR__ . '/includes/auth_head.php';
?>
<body>
  <main class="auth-shell">
    <section class="auth-card auth-card--wide" aria-labelledby="reg-heading">
      <div class="auth-brand">
        <img src="assets/images/unilink-logo.jpg" alt="UniLink Logo" class="auth-logo">
        <h1 id="reg-heading" class="auth-title">Activate your UniLink account</h1>
        <p class="auth-subtitle" id="reg-subtitle">Verify your UM campus email to retrieve your university profile.</p>
      </div>

      <!-- 4-Step Wizard Indicator -->
      <nav class="stepper" aria-label="Registration steps" id="reg-stepper">
        <div class="stepper-item <?= $resumeStep4 ? 'is-completed' : 'is-active' ?>" data-step-ind="1">
          <div class="stepper-circle">1</div>
          <div class="stepper-label">Verify Email</div>
        </div>
        <div class="stepper-item <?= $resumeStep4 ? 'is-completed' : '' ?>" data-step-ind="2">
          <div class="stepper-circle">2</div>
          <div class="stepper-label">Confirm Details</div>
        </div>
        <div class="stepper-item <?= $resumeStep4 ? 'is-completed' : '' ?>" data-step-ind="3">
          <div class="stepper-circle">3</div>
          <div class="stepper-label">Set Password</div>
        </div>
        <div class="stepper-item <?= $resumeStep4 ? 'is-active' : '' ?>" data-step-ind="4" id="step-ind-skills">
          <div class="stepper-circle">4</div>
          <div class="stepper-label">Skills</div>
        </div>
      </nav>

      <div id="reg-alert" class="alert alert--error" role="alert">
        <svg class="alert-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <circle cx="12" cy="12" r="10"/>
          <line x1="12" y1="8" x2="12" y2="12"/>
          <line x1="12" y1="16" x2="12.01" y2="16"/>
        </svg>
        <span class="alert-text"></span>
      </div>

      <!-- STEP 1: Campus Email & OTP Verification -->
      <div class="step-panel <?= $resumeStep4 ? '' : 'is-active' ?>" data-step-panel="1">
        <form id="reg-send-otp-form" class="form-stack" novalidate>
          <div class="form-group">
            <label for="reg-email" class="form-label">UM Campus Email</label>
            <div class="input-action-row">
              <input
                type="email"
                id="reg-email"
                class="form-input"
                placeholder="e.g. s2184696@siswa.um.edu.my"
                autocomplete="email"
                required
              >
              <button type="submit" id="reg-send-btn" class="btn btn--primary">
                Verify
              </button>
            </div>
            <p class="form-hint">Use your pre-registered Universiti Malaya email address.</p>
            <p id="reg-email-error" class="field-error"></p>
          </div>
        </form>

        <div id="reg-otp-subpanel" class="otp-subpanel">
          <form id="reg-verify-otp-form" class="form-stack" novalidate>
            <div class="form-group">
              <div class="form-label-row">
                <label class="form-label">Enter 6-Digit Verification Code</label>
                <span class="form-hint" id="reg-sent-to"></span>
              </div>
              <div class="otp-grid" id="reg-otp-grid" aria-label="6-digit OTP">
                <input type="text" inputmode="numeric" maxlength="1" class="otp-digit" aria-label="Digit 1">
                <input type="text" inputmode="numeric" maxlength="1" class="otp-digit" aria-label="Digit 2">
                <input type="text" inputmode="numeric" maxlength="1" class="otp-digit" aria-label="Digit 3">
                <input type="text" inputmode="numeric" maxlength="1" class="otp-digit" aria-label="Digit 4">
                <input type="text" inputmode="numeric" maxlength="1" class="otp-digit" aria-label="Digit 5">
                <input type="text" inputmode="numeric" maxlength="1" class="otp-digit" aria-label="Digit 6">
              </div>
              <p id="reg-otp-error" class="field-error"></p>
              <div class="otp-resend-row">
                <span>Code expires in 5 minutes.</span>
                <button type="button" id="reg-resend-btn" class="auth-link">Resend OTP</button>
              </div>
            </div>

            <button type="submit" id="reg-verify-btn" class="btn btn--primary btn--full">
              Verify OTP
            </button>
          </form>
        </div>
      </div>

      <!-- STEP 2: Confirm Pre-Inserted Campus Details -->
      <div class="step-panel" data-step-panel="2">
        <div class="details-card">
          <div class="details-row">
            <span class="details-key">Role</span>
            <span class="details-val"><span id="det-role" class="role-pill"></span></span>
          </div>
          <div class="details-row">
            <span class="details-key" id="det-id-label">Matric Number</span>
            <span class="details-val" id="det-id-val"></span>
          </div>
          <div class="details-row">
            <span class="details-key">Full Name</span>
            <span class="details-val" id="det-name"></span>
          </div>
          <div class="details-row" id="det-study-row">
            <span class="details-key">Study Level</span>
            <span class="details-val" id="det-study"></span>
          </div>
          <div class="details-row">
            <span class="details-key" id="det-program-label">Program</span>
            <span class="details-val" id="det-program-val"></span>
          </div>
          <div class="details-row">
            <span class="details-key">Current Academic Term</span>
            <span class="details-val" id="det-term"></span>
          </div>
        </div>

        <p class="form-hint" style="margin-bottom:16px;">
          Please confirm that your university record above is accurate before setting a password.
        </p>

        <button type="button" id="reg-next-btn" class="btn btn--primary btn--full">
          Next
        </button>
      </div>

      <!-- STEP 3: Set Password -->
      <div class="step-panel" data-step-panel="3">
        <form id="reg-password-form" class="form-stack" novalidate>
          <div class="form-group">
            <label for="reg-password" class="form-label">Password</label>
            <div class="input-wrap">
              <input
                type="password"
                id="reg-password"
                class="form-input form-input--with-toggle"
                placeholder="Create a strong password"
                autocomplete="new-password"
                required
              >
              <button type="button" class="pw-toggle" data-pw-toggle="reg-password" aria-label="Show password"></button>
            </div>
            <p id="reg-password-error" class="field-error"></p>
            <div class="pw-rules">
              <div class="pw-rule" id="reg-rule-len"><span class="pw-rule-dot"></span>At least 8 characters</div>
              <div class="pw-rule" id="reg-rule-mix"><span class="pw-rule-dot"></span>Contains at least one letter and one number</div>
            </div>
          </div>

          <div class="form-group">
            <label for="reg-confirm-password" class="form-label">Re-type Password</label>
            <div class="input-wrap">
              <input
                type="password"
                id="reg-confirm-password"
                class="form-input form-input--with-toggle"
                placeholder="Re-enter your password"
                autocomplete="new-password"
                required
              >
              <button type="button" class="pw-toggle" data-pw-toggle="reg-confirm-password" aria-label="Show password"></button>
            </div>
            <p id="reg-confirm-error" class="field-error"></p>
          </div>

          <button type="submit" id="reg-confirm-pw-btn" class="btn btn--primary btn--full">
            Confirm
          </button>
        </form>
      </div>

      <!-- STEP 4: Add Skills (Optional — Students Only) -->
      <div class="step-panel <?= $resumeStep4 ? 'is-active' : '' ?>" data-step-panel="4">
        <div class="form-stack">
          <div class="form-group">
            <label class="form-label">Select your skills (Optional)</label>
            <p class="form-hint">Pick from common FCSIT project skills or add your own below.</p>
          </div>

          <div id="skills-cloud" class="skills-cloud" aria-label="Available skills"></div>

          <div class="form-group">
            <label for="custom-skill-input" class="form-label">Add a custom skill</label>
            <div class="input-action-row">
              <input
                type="text"
                id="custom-skill-input"
                class="form-input"
                placeholder="e.g. Flutter, PyTorch, Figma"
                maxlength="100"
              >
              <button type="button" id="add-skill-btn" class="btn btn--secondary">
                Add
              </button>
            </div>
            <p id="custom-skill-error" class="field-error"></p>
          </div>

          <div class="btn-row">
            <button type="button" id="skip-skills-btn" class="btn btn--secondary">
              Skip
            </button>
            <button type="button" id="save-skills-btn" class="btn btn--primary">
              Save &amp; Finish
            </button>
          </div>
        </div>
      </div>

      <div class="auth-footer">
        Already have an active account? <a href="login.php" class="auth-link">Sign in</a>
      </div>
    </section>

    <p class="auth-meta">Faculty of Computer Science &amp; Information Technology · Universiti Malaya</p>
  </main>

  <script src="assets/js/auth-ui.js"></script>
  <script>
    (function () {
      const initialSkills = <?= json_encode($initialSkills, JSON_UNESCAPED_UNICODE) ?>;
      const resumeStep4 = <?= $resumeStep4 ? 'true' : 'false' ?>;

      let verifiedEmail = '';
      let userRole = '';
      let resendTimer = null;

      // Track selected pre-built IDs and custom skill names
      const selectedPrebuiltIds = new Set();
      const customSkills = []; // Array of lowercase-deduped strings preserving display casing
      let prebuiltSkills = Array.isArray(initialSkills) ? initialSkills : [];

      const alertBox = document.getElementById('reg-alert');
      const subtitle = document.getElementById('reg-subtitle');
      const skillsStepInd = document.getElementById('step-ind-skills');

      // Step 1 refs
      const emailInput = document.getElementById('reg-email');
      const emailError = document.getElementById('reg-email-error');
      const sendBtn = document.getElementById('reg-send-btn');
      const otpSubpanel = document.getElementById('reg-otp-subpanel');
      const sentToSpan = document.getElementById('reg-sent-to');
      const otpGrid = UniLinkUI.initOtpGrid(document.getElementById('reg-otp-grid'));
      const otpError = document.getElementById('reg-otp-error');
      const resendBtn = document.getElementById('reg-resend-btn');
      const verifyBtn = document.getElementById('reg-verify-btn');

      // Step 2 refs
      const nextBtn = document.getElementById('reg-next-btn');

      // Step 3 refs
      const pwInput = document.getElementById('reg-password');
      const pwConfirmInput = document.getElementById('reg-confirm-password');
      const pwError = document.getElementById('reg-password-error');
      const confirmError = document.getElementById('reg-confirm-error');
      const ruleLen = document.getElementById('reg-rule-len');
      const ruleMix = document.getElementById('reg-rule-mix');
      const confirmPwBtn = document.getElementById('reg-confirm-pw-btn');

      // Step 4 refs
      const skillsCloud = document.getElementById('skills-cloud');
      const customSkillInput = document.getElementById('custom-skill-input');
      const customSkillError = document.getElementById('custom-skill-error');
      const addSkillBtn = document.getElementById('add-skill-btn');
      const skipSkillsBtn = document.getElementById('skip-skills-btn');
      const saveSkillsBtn = document.getElementById('save-skills-btn');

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
          subtitle.textContent = 'Verify your UM campus email to retrieve your university profile.';
        } else if (step === 2) {
          subtitle.textContent = 'Review your pre-inserted university details.';
        } else if (step === 3) {
          subtitle.textContent = 'Set a password to activate your UniLink account.';
          pwInput.focus();
        } else if (step === 4) {
          subtitle.textContent = 'Highlight your strengths so teammates can find you easily.';
          renderSkillsCloud();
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

      function populateDetails(profile) {
        userRole = profile.UserRole || '';
        document.getElementById('det-role').textContent = profile.RoleLabel || userRole;
        document.getElementById('det-id-label').textContent = profile.IdLabel || 'ID Number';
        document.getElementById('det-id-val').textContent = profile.IdNumber || '-';
        document.getElementById('det-name').textContent = profile.FullName || '-';

        const studyRow = document.getElementById('det-study-row');
        if (profile.StudyLevel) {
          studyRow.style.display = 'flex';
          document.getElementById('det-study').textContent = profile.StudyLevel;
        } else {
          studyRow.style.display = 'none';
        }

        document.getElementById('det-program-label').textContent = profile.ProgramLabel || 'Program';
        document.getElementById('det-program-val').textContent = profile.ProgramValue || '-';
        document.getElementById('det-term').textContent = profile.AcademicTerm || '-';

        // Lecturers finish after Step 3
        if (userRole !== 'STUDENT' && skillsStepInd) {
          skillsStepInd.style.display = 'none';
        } else if (skillsStepInd) {
          skillsStepInd.style.display = 'flex';
        }
      }

      function renderSkillsCloud() {
        skillsCloud.innerHTML = '';

        const chipCheckSvg =
          '<svg class="skill-chip-check" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' +
          '<polyline points="20 6 9 17 4 12"></polyline></svg>';

        prebuiltSkills.forEach((skill) => {
          const btn = document.createElement('button');
          btn.type = 'button';
          btn.className = 'skill-chip' + (selectedPrebuiltIds.has(skill.Skill_ID) ? ' is-selected' : '');
          btn.innerHTML = chipCheckSvg + '<span>' + UniLinkUI.escapeHtml(skill.SkillName) + '</span>';
          btn.addEventListener('click', () => {
            if (selectedPrebuiltIds.has(skill.Skill_ID)) {
              selectedPrebuiltIds.delete(skill.Skill_ID);
            } else {
              selectedPrebuiltIds.add(skill.Skill_ID);
            }
            btn.classList.toggle('is-selected');
          });
          skillsCloud.appendChild(btn);
        });

        customSkills.forEach((name, idx) => {
          const btn = document.createElement('button');
          btn.type = 'button';
          btn.className = 'skill-chip is-selected';
          btn.title = 'Click to remove';
          btn.innerHTML =
            chipCheckSvg +
            '<span>' + UniLinkUI.escapeHtml(name) + '</span>' +
            '<span class="skill-chip-remove" aria-hidden="true">&times;</span>';
          btn.addEventListener('click', () => {
            customSkills.splice(idx, 1);
            renderSkillsCloud();
          });
          skillsCloud.appendChild(btn);
        });
      }

      function addCustomSkill() {
        UniLinkUI.setFieldError(customSkillInput, customSkillError, '');
        const raw = customSkillInput.value.replace(/\s+/g, ' ').trim();
        if (!raw) {
          UniLinkUI.setFieldError(customSkillInput, customSkillError, 'Enter a skill name first.');
          return;
        }
        const lower = raw.toLowerCase();

        // Check against prebuilt skills case-insensitively
        const matchedPrebuilt = prebuiltSkills.find((s) => s.SkillName.toLowerCase() === lower);
        if (matchedPrebuilt) {
          selectedPrebuiltIds.add(matchedPrebuilt.Skill_ID);
          customSkillInput.value = '';
          renderSkillsCloud();
          return;
        }

        // Check against already-added custom skills
        if (customSkills.some((s) => s.toLowerCase() === lower)) {
          UniLinkUI.setFieldError(customSkillInput, customSkillError, 'This skill has already been added.');
          return;
        }

        customSkills.push(raw);
        customSkillInput.value = '';
        renderSkillsCloud();
      }

      // Step 1A: Send Registration OTP
      document.getElementById('reg-send-otp-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        UniLinkUI.clearAlert(alertBox);
        UniLinkUI.setFieldError(emailInput, emailError, '');

        const email = emailInput.value.trim();
        if (!email) {
          UniLinkUI.setFieldError(emailInput, emailError, 'Please enter your campus email address.');
          return;
        }

        UniLinkUI.setButtonState(sendBtn, 'loading', 'Sending OTP...');
        try {
          const data = await UniLinkUI.apiPost('api/send_otp.php', {
            email,
            purpose: 'REGISTER',
          });

          if (!data.success) {
            UniLinkUI.setButtonState(sendBtn, 'idle');
            if (data.field === 'email') {
              UniLinkUI.setFieldError(emailInput, emailError, data.message);
            } else {
              UniLinkUI.showAlert(alertBox, data.message || 'Could not send OTP.', 'error');
            }
            return;
          }

          verifiedEmail = data.email || email;
          sentToSpan.textContent = verifiedEmail;
          UniLinkUI.setButtonState(sendBtn, 'success', 'Sent');
          await UniLinkUI.wait(650);
          UniLinkUI.setButtonState(sendBtn, 'idle', 'Verify');

          otpSubpanel.classList.add('is-visible');
          otpGrid.clear();
          otpGrid.focusFirst();
          startResendCooldown();
        } catch (err) {
          UniLinkUI.setButtonState(sendBtn, 'idle');
          UniLinkUI.showAlert(alertBox, 'Network error. Please try again.', 'error');
        }
      });

      resendBtn.addEventListener('click', async () => {
        if (!verifiedEmail || resendBtn.disabled) return;
        UniLinkUI.clearAlert(alertBox);
        resendBtn.disabled = true;
        resendBtn.textContent = 'Sending...';
        try {
          const data = await UniLinkUI.apiPost('api/send_otp.php', {
            email: verifiedEmail,
            purpose: 'REGISTER',
          });
          if (!data.success) {
            resendBtn.disabled = false;
            resendBtn.textContent = 'Resend OTP';
            UniLinkUI.showAlert(alertBox, data.message || 'Failed to resend OTP.', 'error');
            return;
          }
          otpGrid.clear();
          otpGrid.focusFirst();
          UniLinkUI.showAlert(alertBox, 'A new verification code was sent to ' + verifiedEmail + '.', 'success');
          startResendCooldown();
        } catch (err) {
          resendBtn.disabled = false;
          resendBtn.textContent = 'Resend OTP';
          UniLinkUI.showAlert(alertBox, 'Network error while resending code.', 'error');
        }
      });

      // Step 1B: Verify Registration OTP
      document.getElementById('reg-verify-otp-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        UniLinkUI.clearAlert(alertBox);
        otpGrid.setInvalid(false);
        UniLinkUI.setFieldError(null, otpError, '');

        const otp = otpGrid.getValue();
        if (!/^\d{6}$/.test(otp)) {
          otpGrid.setInvalid(true);
          UniLinkUI.setFieldError(null, otpError, 'Please enter the 6-digit verification code.');
          return;
        }

        UniLinkUI.setButtonState(verifyBtn, 'loading', 'Verifying...');
        try {
          const data = await UniLinkUI.apiPost('api/verify_otp.php', {
            email: verifiedEmail,
            otp,
            purpose: 'REGISTER',
          });

          if (!data.success) {
            UniLinkUI.setButtonState(verifyBtn, 'idle');
            otpGrid.setInvalid(true);
            UniLinkUI.setFieldError(null, otpError, data.message || 'Invalid verification code.');
            return;
          }

          clearInterval(resendTimer);
          populateDetails(data.profile || {});
          UniLinkUI.setButtonState(verifyBtn, 'success', 'Verified');
          await UniLinkUI.wait(650);
          UniLinkUI.setButtonState(verifyBtn, 'idle');
          goToStep(2);
        } catch (err) {
          UniLinkUI.setButtonState(verifyBtn, 'idle');
          UniLinkUI.showAlert(alertBox, 'Network error. Please try again.', 'error');
        }
      });

      // Step 2: Confirm Details -> Next
      nextBtn.addEventListener('click', async () => {
        UniLinkUI.clearAlert(alertBox);
        UniLinkUI.setButtonState(nextBtn, 'loading', 'Confirming...');
        try {
          const data = await UniLinkUI.apiPost('api/register_confirm_details.php', {});
          if (!data.success) {
            UniLinkUI.setButtonState(nextBtn, 'idle');
            UniLinkUI.showAlert(alertBox, data.message || 'Unable to proceed.', 'error');
            return;
          }
          UniLinkUI.setButtonState(nextBtn, 'success', 'Confirmed');
          await UniLinkUI.wait(600);
          UniLinkUI.setButtonState(nextBtn, 'idle');
          goToStep(3);
        } catch (err) {
          UniLinkUI.setButtonState(nextBtn, 'idle');
          UniLinkUI.showAlert(alertBox, 'Network error. Please try again.', 'error');
        }
      });

      // Step 3: Live Password Checklist + Submit
      pwInput.addEventListener('input', () => {
        const val = pwInput.value;
        ruleLen.classList.toggle('is-met', val.length >= 8);
        ruleMix.classList.toggle('is-met', /[A-Za-z]/.test(val) && /\d/.test(val));
        UniLinkUI.setFieldError(pwInput, pwError, '');
      });

      pwConfirmInput.addEventListener('input', () => {
        UniLinkUI.setFieldError(pwConfirmInput, confirmError, '');
      });

      document.getElementById('reg-password-form').addEventListener('submit', async (e) => {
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

        UniLinkUI.setButtonState(confirmPwBtn, 'loading', 'Activating...');
        try {
          const data = await UniLinkUI.apiPost('api/register_password.php', {
            password,
            confirm_password: confirmPassword,
          });

          if (!data.success) {
            UniLinkUI.setButtonState(confirmPwBtn, 'idle');
            if (data.field === 'password') {
              UniLinkUI.setFieldError(pwInput, pwError, data.message);
            } else if (data.field === 'confirm_password') {
              UniLinkUI.setFieldError(pwConfirmInput, confirmError, data.message);
            } else {
              UniLinkUI.showAlert(alertBox, data.message || 'Unable to set password.', 'error');
            }
            return;
          }

          UniLinkUI.setButtonState(confirmPwBtn, 'success', 'Activated');
          await UniLinkUI.wait(700);

          if (data.nextStep === 4) {
            prebuiltSkills = Array.isArray(data.skills) ? data.skills : [];
            UniLinkUI.setButtonState(confirmPwBtn, 'idle');
            goToStep(4);
          } else {
            window.location.href = data.redirect || 'login.php?registered=1';
          }
        } catch (err) {
          UniLinkUI.setButtonState(confirmPwBtn, 'idle');
          UniLinkUI.showAlert(alertBox, 'Network error. Please try again.', 'error');
        }
      });

      // Step 4: Skills interactions
      addSkillBtn.addEventListener('click', addCustomSkill);
      customSkillInput.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
          e.preventDefault();
          addCustomSkill();
        }
      });
      customSkillInput.addEventListener('input', () => UniLinkUI.setFieldError(customSkillInput, customSkillError, ''));

      skipSkillsBtn.addEventListener('click', async () => {
        UniLinkUI.clearAlert(alertBox);
        saveSkillsBtn.disabled = true;
        UniLinkUI.setButtonState(skipSkillsBtn, 'loading', 'Finishing...');
        try {
          const data = await UniLinkUI.apiPost('api/save_skills.php', { skip: true });
          if (!data.success) {
            saveSkillsBtn.disabled = false;
            UniLinkUI.setButtonState(skipSkillsBtn, 'idle');
            UniLinkUI.showAlert(alertBox, data.message || 'Unable to finish.', 'error');
            return;
          }
          UniLinkUI.setButtonState(skipSkillsBtn, 'success', 'Done');
          await UniLinkUI.wait(650);
          window.location.href = data.redirect || 'login.php?registered=1';
        } catch (err) {
          saveSkillsBtn.disabled = false;
          UniLinkUI.setButtonState(skipSkillsBtn, 'idle');
          UniLinkUI.showAlert(alertBox, 'Network error. Please try again.', 'error');
        }
      });

      saveSkillsBtn.addEventListener('click', async () => {
        UniLinkUI.clearAlert(alertBox);
        skipSkillsBtn.disabled = true;
        UniLinkUI.setButtonState(saveSkillsBtn, 'loading', 'Saving skills...');
        try {
          const data = await UniLinkUI.apiPost('api/save_skills.php', {
            skip: false,
            selected_skill_ids: Array.from(selectedPrebuiltIds),
            custom_skills: customSkills,
          });
          if (!data.success) {
            skipSkillsBtn.disabled = false;
            UniLinkUI.setButtonState(saveSkillsBtn, 'idle');
            UniLinkUI.showAlert(alertBox, data.message || 'Failed to save skills.', 'error');
            return;
          }
          UniLinkUI.setButtonState(saveSkillsBtn, 'success', 'Saved');
          await UniLinkUI.wait(700);
          window.location.href = data.redirect || 'login.php?registered=1';
        } catch (err) {
          skipSkillsBtn.disabled = false;
          UniLinkUI.setButtonState(saveSkillsBtn, 'idle');
          UniLinkUI.showAlert(alertBox, 'Network error. Please try again.', 'error');
        }
      });

      if (resumeStep4) {
        subtitle.textContent = 'Highlight your strengths so teammates can find you easily.';
        renderSkillsCloud();
      }
    })();
  </script>
</body>
</html>
