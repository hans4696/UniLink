/**
 * Shared client utilities for UniLink Lecturer Module:
 * - Collapsible sidebar persistence
 * - Notification bell dropdown & Mark all as read
 * - Profile menu dropdown
 * - Modal helpers & toast notifications
 * - Frontend Grouping Condition Conflict Validator (mirrors backend PHP rules)
 */
(function () {
  'use strict';

  const SIDEBAR_KEY = 'unilink_lecturer_sidebar_collapsed';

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

  function initDropdowns() {
    const notifBtn = document.getElementById('notif-bell-btn');
    const notifPanel = document.getElementById('notif-dropdown');
    const profileBtn = document.getElementById('profile-menu-btn');
    const profilePanel = document.getElementById('profile-dropdown');

    function closeAll() {
      if (notifPanel) notifPanel.classList.remove('is-open');
      if (profilePanel) profilePanel.classList.remove('is-open');
    }

    if (notifBtn && notifPanel) {
      notifBtn.addEventListener('click', (e) => {
        e.stopPropagation();
        const willOpen = !notifPanel.classList.contains('is-open');
        closeAll();
        if (willOpen) {
          notifPanel.classList.add('is-open');
          loadNotifications();
        }
      });
    }

    if (profileBtn && profilePanel) {
      profileBtn.addEventListener('click', (e) => {
        e.stopPropagation();
        const willOpen = !profilePanel.classList.contains('is-open');
        closeAll();
        if (willOpen) profilePanel.classList.add('is-open');
      });
    }

    document.addEventListener('click', (e) => {
      if (notifPanel && !notifPanel.contains(e.target) && e.target !== notifBtn) {
        notifPanel.classList.remove('is-open');
      }
      if (profilePanel && !profilePanel.contains(e.target) && e.target !== profileBtn) {
        profilePanel.classList.remove('is-open');
      }
    });

    const markAllBtn = document.getElementById('mark-all-read-btn');
    if (markAllBtn) {
      markAllBtn.addEventListener('click', async () => {
        await UniLinkUI.apiPost('api/lecturer/notifications.php', { action: 'mark_all_read' });
        loadNotifications();
      });
    }
  }

  async function loadNotifications() {
    const listEl = document.getElementById('notif-list');
    const badgeEl = document.getElementById('notif-badge');
    if (!listEl && !badgeEl) return;

    try {
      const res = await fetch('api/lecturer/notifications.php', { credentials: 'same-origin' });
      const data = await res.json();
      if (!data.success) return;

      if (badgeEl) {
        const count = Number(data.unread_count || 0);
        badgeEl.textContent = count > 99 ? '99+' : String(count);
        badgeEl.classList.toggle('is-visible', count > 0);
      }

      if (listEl) {
        const items = data.notifications || [];
        if (items.length === 0) {
          listEl.innerHTML = '<div class="empty-state" style="padding:24px;">No notifications yet.</div>';
          return;
        }
        listEl.innerHTML = items
          .map((n) => {
            const unreadClass = Number(n.IsRead) === 0 ? ' is-unread' : '';
            const dot = Number(n.IsRead) === 0 ? '<span class="notif-unread-dot"></span>' : '';
            const href = n.ActionURL ? UniLinkUI.escapeHtml(n.ActionURL) : '#';
            return (
              '<a class="notif-item' + unreadClass + '" href="' + href + '" data-notif-id="' + UniLinkUI.escapeHtml(n.Notification_ID) + '">' +
              '<div class="notif-item-title"><span>' + UniLinkUI.escapeHtml(n.Title) + '</span>' + dot + '</div>' +
              '<div class="notif-item-msg">' + UniLinkUI.escapeHtml(n.Message) + '</div>' +
              '<div class="notif-item-time">' + UniLinkUI.escapeHtml(n.CreatedAt) + '</div>' +
              '</a>'
            );
          })
          .join('');

        listEl.querySelectorAll('.notif-item').forEach((item) => {
          item.addEventListener('click', () => {
            const id = item.getAttribute('data-notif-id');
            if (id) {
              UniLinkUI.apiPost('api/lecturer/notifications.php', { action: 'mark_read', notification_id: id });
            }
          });
        });
      }
    } catch (_) {
      // Ignore background poll error
    }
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
    }, 4200);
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

  function optInt(val) {
    if (val === null || val === undefined || String(val).trim() === '') return null;
    const n = Number(val);
    return Number.isInteger(n) ? n : NaN;
  }

  /**
   * Validates grouping rule conflicts on the client before hitting PHP.
   * Mirrors validate_grouping_conditions() in includes/lecturer_helpers.php.
   */
  function validateGroupingConditions(cfg) {
    const errors = [];
    const title = (cfg.title || '').trim();
    const minSize = optInt(cfg.min_group_size);
    const maxSize = optInt(cfg.max_group_size);

    if (!title) errors.push('Grouping title is required.');
    if (minSize === null || Number.isNaN(minSize) || minSize < 1) {
      errors.push('Minimum group size must be at least 1.');
    }
    if (maxSize === null || Number.isNaN(maxSize) || maxSize < 1) {
      errors.push('Maximum group size must be at least 1.');
    }
    if (minSize !== null && maxSize !== null && !Number.isNaN(minSize) && !Number.isNaN(maxSize) && maxSize < minSize) {
      errors.push('Maximum group size cannot be smaller than minimum group size.');
    }

    if (cfg.gender_rule === 'MIXED' && maxSize !== null && maxSize < 2) {
      errors.push('Mixed gender requires a maximum group size of at least 2.');
    }

    if (cfg.gender_rule === 'SPECIFIC') {
      const minM = optInt(cfg.min_male);
      const maxM = optInt(cfg.max_male);
      const minF = optInt(cfg.min_female);
      const maxF = optInt(cfg.max_female);

      [
        ['Minimum Male', minM],
        ['Maximum Male', maxM],
        ['Minimum Female', minF],
        ['Maximum Female', maxF],
      ].forEach(([label, val]) => {
        if (val !== null) {
          if (Number.isNaN(val) || val < 0) errors.push(`${label} cannot be negative.`);
          if (maxSize !== null && val > maxSize) errors.push(`${label} (${val}) cannot exceed maximum group size (${maxSize}).`);
        }
      });

      if (minM !== null && maxM !== null && minM > maxM) {
        errors.push('Minimum Male cannot be greater than Maximum Male.');
      }
      if (minF !== null && maxF !== null && minF > maxF) {
        errors.push('Minimum Female cannot be greater than Maximum Female.');
      }
      if (maxSize !== null && (minM || 0) + (minF || 0) > maxSize) {
        errors.push('Sum of Minimum Male and Minimum Female exceeds Maximum group size.');
      }
      if (minSize !== null && maxM !== null && maxF !== null && maxM + maxF < minSize) {
        errors.push('Combined Maximum Male and Maximum Female cannot be less than Minimum group size.');
      }
      if (minM === null && maxM === null && minF === null && maxF === null) {
        errors.push('Specify at least one Male or Female limit when using Specific Gender Counts.');
      }
    }

    if (cfg.nationality_rule === 'MULTI_NATIONAL' && maxSize !== null && maxSize < 2) {
      errors.push('Multi-national requires a maximum group size of at least 2.');
    }

    if (cfg.nationality_rule === 'LIMITS') {
      const maxL = optInt(cfg.max_local);
      const maxF = optInt(cfg.max_foreign);
      if (maxL !== null) {
        if (Number.isNaN(maxL) || maxL < 0) errors.push('Maximum Local students cannot be negative.');
        if (maxSize !== null && maxL > maxSize) errors.push(`Maximum Local (${maxL}) cannot exceed maximum group size (${maxSize}).`);
      }
      if (maxF !== null) {
        if (Number.isNaN(maxF) || maxF < 0) errors.push('Maximum Foreign students cannot be negative.');
        if (maxSize !== null && maxF > maxSize) errors.push(`Maximum Foreign (${maxF}) cannot exceed maximum group size (${maxSize}).`);
      }
      if (minSize !== null && maxL !== null && maxF !== null && maxL + maxF < minSize) {
        errors.push('Combined Maximum Local and Maximum Foreign cannot be less than Minimum group size.');
      }
      if (maxL === null && maxF === null) {
        errors.push('Specify Maximum Local and/or Maximum Foreign when using Nationality Limits.');
      }
    }

    return errors;
  }

  document.addEventListener('DOMContentLoaded', () => {
    initSidebar();
    initDropdowns();
    initModals();
    loadNotifications();
  });

  window.LecturerUI = {
    openModal,
    closeModal,
    showToast,
    loadNotifications,
    validateGroupingConditions,
  };
})();
