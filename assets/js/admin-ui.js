/**
 * Shared client utilities for UniLink Admin Portal:
 * - Collapsible sidebar persistence
 * - Working Term switcher
 * - Profile menu dropdown, modals, tabs, and toasts
 */
(function () {
  'use strict';

  const SIDEBAR_KEY = 'unilink_admin_sidebar_collapsed';

  function initSidebar() {
    const toggleBtn = document.getElementById('sidebar-toggle');
    if (!toggleBtn) return;

    if (localStorage.getItem(SIDEBAR_KEY) === '1' && window.innerWidth > 720) {
      document.body.classList.add('sidebar-collapsed');
    }

    toggleBtn.addEventListener('click', () => {
      if (window.innerWidth <= 720) {
        document.body.classList.toggle('sidebar-mobile-open');
      } else {
        const collapsed = document.body.classList.toggle('sidebar-collapsed');
        localStorage.setItem(SIDEBAR_KEY, collapsed ? '1' : '0');
      }
    });
  }

  function initWorkingTermSwitcher() {
    const sel = document.getElementById('admin-working-term-select');
    if (!sel) return;

    sel.addEventListener('change', async () => {
      sel.disabled = true;
      try {
        const data = await UniLinkUI.apiPost('api/admin/switch_working_term.php', {
          term_id: sel.value,
        });
        if (!data.success) {
          sel.disabled = false;
          showToast(data.message || 'Failed to switch working term.', 'error');
          return;
        }
        window.location.reload();
      } catch (_) {
        sel.disabled = false;
        showToast('Network error while switching working term.', 'error');
      }
    });
  }

  function initDropdowns() {
    const profileBtn = document.getElementById('profile-menu-btn');
    const profilePanel = document.getElementById('profile-dropdown');
    if (!profileBtn || !profilePanel) return;

    profileBtn.addEventListener('click', (e) => {
      e.stopPropagation();
      profilePanel.classList.toggle('is-open');
    });

    document.addEventListener('click', (e) => {
      if (!profilePanel.contains(e.target) && e.target !== profileBtn) {
        profilePanel.classList.remove('is-open');
      }
    });
  }

  function showToast(message, type) {
    let container = document.getElementById('toast-container');
    if (!container) {
      container = document.createElement('div');
      container.id = 'toast-container';
      container.className = 'toast-container';
      document.body.appendChild(container);
    }
    const toast = document.createElement('div');
    toast.className = 'toast toast--' + (type || 'info');
    toast.textContent = message;
    container.appendChild(toast);
    setTimeout(() => {
      toast.style.opacity = '0';
      toast.style.transition = 'opacity 0.2s ease';
      setTimeout(() => toast.remove(), 220);
    }, 4500);
  }

  function openModal(id) {
    const el = document.getElementById(id);
    if (el) el.classList.add('is-open');
  }

  function closeModal(id) {
    const el = document.getElementById(id);
    if (el) el.classList.remove('is-open');
  }

  function initModals() {
    document.querySelectorAll('[data-close-modal]').forEach((btn) => {
      btn.addEventListener('click', () => closeModal(btn.getAttribute('data-close-modal')));
    });
    document.querySelectorAll('.modal-backdrop').forEach((backdrop) => {
      backdrop.addEventListener('click', (e) => {
        if (e.target === backdrop) backdrop.classList.remove('is-open');
      });
    });
  }

  function initTabs() {
    document.querySelectorAll('[data-tab-group]').forEach((group) => {
      const groupName = group.getAttribute('data-tab-group');
      const buttons = group.querySelectorAll('[data-tab-target]');
      buttons.forEach((btn) => {
        btn.addEventListener('click', () => {
          const target = btn.getAttribute('data-tab-target');
          buttons.forEach((b) => b.classList.toggle('is-active', b === btn));
          document.querySelectorAll('[data-tab-panel="' + groupName + '"]').forEach((panel) => {
            panel.classList.toggle('is-active', panel.getAttribute('data-tab-name') === target);
          });
        });
      });
    });
  }

  document.addEventListener('DOMContentLoaded', () => {
    initSidebar();
    initWorkingTermSwitcher();
    initDropdowns();
    initModals();
    initTabs();
  });

  window.AdminUI = {
    openModal,
    closeModal,
    showToast,
  };
})();
