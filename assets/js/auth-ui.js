/**
 * Shared UI helpers for UniLink Auth:
 * - Button micro-interactions: Idle -> Loading (spinner) -> Success (animated SVG tick) -> Reset/Redirect
 * - Password visibility toggles
 * - 6-digit OTP input grid with paste & keyboard navigation
 * - Fetch wrapper with CSRF header
 */
(function () {
  'use strict';

  const CHECK_SVG =
    '<svg class="btn-check-svg" viewBox="0 0 24 24" aria-hidden="true">' +
    '<path class="btn-check-path" d="M5 13l4 4L19 7" />' +
    '</svg>';

  /**
   * Manages button visual state transitions.
   * @param {HTMLButtonElement} btn
   * @param {'idle'|'loading'|'success'} state
   * @param {string} [label]
   */
  function setButtonState(btn, state, label) {
    if (!btn) return;

    if (!btn.dataset.originalHtml) {
      btn.dataset.originalHtml = btn.innerHTML;
    }

    if (state === 'idle') {
      btn.disabled = false;
      btn.classList.remove('is-loading', 'is-success');
      btn.innerHTML = label ? escapeHtml(label) : btn.dataset.originalHtml;
      return;
    }

    if (state === 'loading') {
      btn.disabled = true;
      btn.classList.remove('is-success');
      btn.classList.add('is-loading');
      const text = label || 'Please wait...';
      btn.innerHTML = '<span class="btn-spinner" aria-hidden="true"></span><span>' + escapeHtml(text) + '</span>';
      return;
    }

    if (state === 'success') {
      btn.disabled = true;
      btn.classList.remove('is-loading');
      btn.classList.add('is-success');
      const text = label ? '<span>' + escapeHtml(label) + '</span>' : '';
      btn.innerHTML = CHECK_SVG + text;
    }
  }

  function wait(ms) {
    return new Promise((resolve) => setTimeout(resolve, ms));
  }

  function escapeHtml(str) {
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function getCsrfToken() {
    const meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.getAttribute('content') || '' : '';
  }

  async function apiPost(url, payload) {
    const response = await fetch(url, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-CSRF-Token': getCsrfToken(),
      },
      body: JSON.stringify(payload || {}),
      credentials: 'same-origin',
    });

    let data = null;
    try {
      data = await response.json();
    } catch (_) {
      data = { success: false, message: 'Unexpected server response.' };
    }

    if (!response.ok && (!data || data.success !== false)) {
      return { success: false, message: 'Request failed. Please try again.' };
    }

    return data;
  }

  function showAlert(el, message, type) {
    if (!el) return;
    el.classList.remove('alert--error', 'alert--success', 'alert--info');
    el.classList.add('alert--' + (type || 'error'), 'is-visible');
    const textEl = el.querySelector('.alert-text');
    if (textEl) {
      textEl.textContent = message;
    } else {
      el.textContent = message;
    }
  }

  function clearAlert(el) {
    if (!el) return;
    el.classList.remove('is-visible');
  }

  function setFieldError(inputEl, errorEl, message) {
    if (inputEl) {
      inputEl.classList.toggle('is-invalid', Boolean(message));
    }
    if (errorEl) {
      errorEl.textContent = message || '';
      errorEl.classList.toggle('is-visible', Boolean(message));
    }
  }

  function initPasswordToggles() {
    const EYE_OPEN =
      '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' +
      '<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>';
    const EYE_CLOSED =
      '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' +
      '<path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"/>' +
      '<path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"/>' +
      '<line x1="1" y1="1" x2="23" y2="23"/></svg>';

    document.querySelectorAll('[data-pw-toggle]').forEach((btn) => {
      const targetId = btn.getAttribute('data-pw-toggle');
      const input = document.getElementById(targetId);
      if (!input) return;

      btn.innerHTML = EYE_OPEN;
      btn.addEventListener('click', () => {
        const isPassword = input.type === 'password';
        input.type = isPassword ? 'text' : 'password';
        btn.innerHTML = isPassword ? EYE_CLOSED : EYE_OPEN;
        btn.setAttribute('aria-label', isPassword ? 'Hide password' : 'Show password');
      });
    });
  }

  function initOtpGrid(container) {
    if (!container) return null;
    const inputs = Array.from(container.querySelectorAll('.otp-digit'));

    inputs.forEach((input, idx) => {
      input.addEventListener('input', (e) => {
        const cleaned = e.target.value.replace(/\D/g, '');
        if (cleaned.length > 1) {
          // Handle pasted or autofilled multi-digit input
          cleaned.split('').slice(0, inputs.length - idx).forEach((ch, offset) => {
            inputs[idx + offset].value = ch;
          });
          const nextFocus = Math.min(idx + cleaned.length, inputs.length - 1);
          inputs[nextFocus].focus();
          return;
        }
        e.target.value = cleaned;
        if (cleaned && idx < inputs.length - 1) {
          inputs[idx + 1].focus();
        }
      });

      input.addEventListener('keydown', (e) => {
        if (e.key === 'Backspace' && !input.value && idx > 0) {
          inputs[idx - 1].value = '';
          inputs[idx - 1].focus();
        } else if (e.key === 'ArrowLeft' && idx > 0) {
          inputs[idx - 1].focus();
        } else if (e.key === 'ArrowRight' && idx < inputs.length - 1) {
          inputs[idx + 1].focus();
        }
      });

      input.addEventListener('paste', (e) => {
        const text = (e.clipboardData || window.clipboardData).getData('text').replace(/\D/g, '');
        if (!text) return;
        e.preventDefault();
        text.split('').slice(0, inputs.length).forEach((ch, i) => {
          inputs[i].value = ch;
        });
        const focusIdx = Math.min(text.length, inputs.length - 1);
        inputs[focusIdx].focus();
      });
    });

    return {
      getValue() {
        return inputs.map((i) => i.value.trim()).join('');
      },
      clear() {
        inputs.forEach((i) => {
          i.value = '';
          i.classList.remove('is-invalid');
        });
      },
      setInvalid(flag) {
        inputs.forEach((i) => i.classList.toggle('is-invalid', flag));
      },
      focusFirst() {
        if (inputs[0]) inputs[0].focus();
      },
    };
  }

  document.addEventListener('DOMContentLoaded', initPasswordToggles);

  window.UniLinkUI = {
    setButtonState,
    wait,
    apiPost,
    showAlert,
    clearAlert,
    setFieldError,
    initOtpGrid,
    escapeHtml,
  };
})();
