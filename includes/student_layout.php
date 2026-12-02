<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/student_helpers.php';

/**
 * Renders the shared Student topbar (with global quick student search) and collapsible left sidebar.
 *
 * @param array{
 *   title: string,
 *   activeNav: string,
 *   student: array<string, mixed>,
 *   activeTerm: ?array<string, mixed>,
 *   unreadCount?: int,
 *   extraHead?: string
 * } $ctx
 */
function render_student_header(array $ctx): void
{
    $title       = e($ctx['title'] ?? 'Student Portal') . ' — UniLink';
    $activeNav   = (string) ($ctx['activeNav'] ?? 'dashboard');
    $student     = $ctx['student'] ?? [];
    $activeTerm  = $ctx['activeTerm'] ?? null;
    $unreadCount = (int) ($ctx['unreadCount'] ?? 0);
    $csrfToken   = get_csrf_token();

    $fullName       = (string) ($student['StudentName'] ?? $_SESSION['FullName'] ?? 'Student');
    $initials       = get_user_initials($fullName);
    $profilePicture = $student['ProfilePicture'] ?? null;
    $termLabel      = $activeTerm
        ? $activeTerm['AcademicYear'] . ' · ' . $activeTerm['Semester']
        : 'No Active Term';

    $createPostStatus = $ctx['createPostStatus'] ?? null;
    if (!is_array($createPostStatus)) {
        if (!empty($student['Student_ID'])) {
            $createPostStatus = get_student_create_post_status(get_db(), $student, $activeTerm);
        } else {
            $createPostStatus = [
                'can_create'      => false,
                'reason'          => 'no_profile',
                'title'           => 'Cannot Create Post',
                'message'         => 'No eligible groupings are currently available for creating a recruitment post.',
                'show_team_links' => false,
            ];
        }
    }
    $GLOBALS['__unilink_create_post_status'] = $createPostStatus;

    $navItems = [
        [
            'key'   => 'dashboard',
            'href'  => 'student_dashboard.php',
            'label' => 'Dashboard',
            'icon'  => '<rect x="3" y="3" width="7" height="9" rx="1.5"/><rect x="14" y="3" width="7" height="5" rx="1.5"/><rect x="14" y="12" width="7" height="9" rx="1.5"/><rect x="3" y="16" width="7" height="5" rx="1.5"/>',
        ],
        [
            'key'   => 'explore',
            'href'  => 'student_explore.php',
            'label' => 'Explore',
            'icon'  => '<circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>',
        ],
        [
            'key'   => 'applications',
            'href'  => 'student_applications.php',
            'label' => 'My Posts & Applications',
            'icon'  => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/>',
        ],
        [
            'key'   => 'teams',
            'href'  => 'student_teams.php',
            'label' => 'My Teams',
            'icon'  => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
        ],
        [
            'key'   => 'events',
            'href'  => 'student_events.php',
            'label' => 'Competitions & Events',
            'icon'  => '<path d="M6 9H4.5a2.5 2.5 0 0 1 0-5H6"/><path d="M18 9h1.5a2.5 2.5 0 0 0 0-5H18"/><path d="M4 22h16"/><path d="M10 14.66V17c0 .55-.47.98-.97 1.21C7.85 18.75 7 20.24 7 22"/><path d="M14 14.66V17c0 .55.47.98.97 1.21C16.15 18.75 17 20.24 17 22"/><path d="M18 2H6v7a6 6 0 0 0 12 0V2Z"/>',
        ],
        [
            'key'   => 'profile',
            'href'  => 'student_profile.php',
            'label' => 'My Profile & Skills',
            'icon'  => '<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>',
        ],
    ];
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="csrf-token" content="<?= e($csrfToken) ?>">
  <title><?= $title ?></title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Google+Sans:ital,wght@0,400..700;1,400..700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="assets/css/lecturer.css">
  <link rel="stylesheet" href="assets/css/student.css">
  <?= $ctx['extraHead'] ?? '' ?>
</head>
<body>
  <div class="app-shell">
    <header class="topbar">
      <div class="topbar-left">
        <button type="button" id="sidebar-toggle" class="icon-btn" aria-label="Toggle navigation sidebar" title="Toggle sidebar">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <line x1="3" y1="6" x2="21" y2="6"/>
            <line x1="3" y1="12" x2="21" y2="12"/>
            <line x1="3" y1="18" x2="21" y2="18"/>
          </svg>
        </button>

        <a href="student_dashboard.php" class="topbar-brand">
          <img src="assets/images/unilink-logo.jpg" alt="UniLink Logo" class="topbar-logo">
        </a>

        <span class="term-pill" title="Active Academic Term">
          <span class="term-pill-dot" aria-hidden="true"></span>
          <?= e($termLabel) ?>
        </span>
      </div>

      <div class="topbar-right">
        <!-- Global Quick Student Search -->
        <div class="topbar-search-wrap">
          <svg class="topbar-search-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>
          </svg>
          <input
            type="search"
            id="global-student-search"
            class="topbar-search-input"
            placeholder="Search student by name or matric..."
            autocomplete="off"
          >
          <div id="global-search-dropdown" class="search-dropdown" role="listbox" aria-label="Student search results"></div>
        </div>

        <a
          href="student_dashboard.php?action=create_post"
          class="btn btn--primary btn--sm js-create-post-trigger"
          id="topbar-create-post-btn"
          data-can-create="<?= !empty($createPostStatus['can_create']) ? '1' : '0' ?>"
        >
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
            <line x1="12" y1="5" x2="12" y2="19"/>
            <line x1="5" y1="12" x2="19" y2="12"/>
          </svg>
          <span>Create Post</span>
        </a>

        <!-- Notification Bell -->
        <div class="dropdown-wrap">
          <button type="button" id="notif-bell-btn" class="icon-btn" aria-label="Notifications">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/>
              <path d="M13.73 21a2 2 0 0 1-3.46 0"/>
            </svg>
            <span id="notif-badge" class="notif-badge <?= $unreadCount > 0 ? 'is-visible' : '' ?>">
              <?= $unreadCount > 99 ? '99+' : $unreadCount ?>
            </span>
          </button>

          <div id="notif-dropdown" class="dropdown-panel" role="region" aria-label="Recent notifications">
            <div class="dropdown-header">
              <span class="dropdown-title">Notifications</span>
              <button type="button" id="mark-all-read-btn" class="btn btn--ghost">Mark all as read</button>
            </div>
            <div id="notif-list" class="notif-list">
              <div class="empty-state" style="padding:24px;">Loading...</div>
            </div>
          </div>
        </div>

        <!-- Profile Dropdown -->
        <div class="dropdown-wrap">
          <button type="button" id="profile-menu-btn" class="profile-trigger" aria-label="User menu">
            <span class="avatar-sm">
              <?php if (!empty($profilePicture)): ?>
                <img src="<?= e($profilePicture) ?>" alt="<?= e($fullName) ?>">
              <?php else: ?>
                <?= e($initials) ?>
              <?php endif; ?>
            </span>
            <span class="profile-trigger-name"><?= e($fullName) ?></span>
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <polyline points="6 9 12 15 18 9"/>
            </svg>
          </button>

          <div id="profile-dropdown" class="dropdown-panel dropdown-panel--sm">
            <a href="student_profile.php" class="menu-link">My Profile &amp; Skills</a>
            <button type="button" class="menu-link" style="width:100%;border:none;background:transparent;text-align:left;cursor:pointer;font-family:inherit;" onclick="openChangePasswordModal()">Change Password</button>
            <a href="logout.php" class="menu-link menu-link--danger">Logout</a>
          </div>
        </div>
      </div>
    </header>

    <div class="app-body">
      <aside class="sidebar" aria-label="Student navigation">
        <nav class="sidebar-nav">
          <?php foreach ($navItems as $item): ?>
            <a
              href="<?= e($item['href']) ?>"
              class="nav-item <?= $activeNav === $item['key'] ? 'is-active' : '' ?>"
              title="<?= e($item['label']) ?>"
            >
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <?= $item['icon'] ?>
              </svg>
              <span class="nav-label"><?= e($item['label']) ?></span>
            </a>
          <?php endforeach; ?>
        </nav>

        <div class="sidebar-footer">
          <div class="sidebar-footer-text">FCSIT · Universiti Malaya</div>
        </div>
      </aside>

      <main class="main-content">
      <?php if (!empty($_SESSION['MustChangePassword'])): ?>
        <div id="must-change-pw-banner" class="rule-alert-banner" style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:18px;">
          <div>
            <strong>Security Notice:</strong> Your password was reset by an administrator. Please update your password now.
          </div>
          <button type="button" class="btn btn--primary btn--sm" onclick="openChangePasswordModal()">Change Password</button>
        </div>
      <?php endif; ?>
<?php
}

function render_student_footer(string $extraScripts = ''): void
{
    $cpStatus = $GLOBALS['__unilink_create_post_status'] ?? [
        'can_create'      => false,
        'title'           => 'Create Post Unavailable',
        'message'         => 'No unlocked unassigned groupings are currently available to create a recruitment post.',
        'show_team_links' => false,
    ];
    $cpJson = json_encode($cpStatus, JSON_UNESCAPED_UNICODE);
    ?>
      </main>
    </div>
  </div>

  <!-- Create Post Unavailable Info Modal -->
  <div id="create-post-unavailable-modal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="cpu-title">
    <div class="modal modal--sm">
      <div class="modal-header">
        <h2 id="cpu-title" class="modal-title"><?= e((string) ($cpStatus['title'] ?? 'Cannot Create Post')) ?></h2>
        <button type="button" class="icon-btn" data-close-modal="create-post-unavailable-modal" aria-label="Close modal">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
          </svg>
        </button>
      </div>
      <div class="modal-body">
        <div class="rule-alert-banner" style="margin:0;">
          <p id="cpu-message" style="margin:0;line-height:1.55;"><?= e((string) ($cpStatus['message'] ?? '')) ?></p>
        </div>
      </div>
      <div class="modal-footer" style="flex-wrap:wrap;">
        <a
          href="student_teams.php"
          id="cpu-teams-link"
          class="btn btn--secondary btn--sm"
          style="<?= !empty($cpStatus['show_team_links']) ? '' : 'display:none;' ?>"
        >View My Teams</a>
        <a
          href="student_applications.php"
          id="cpu-posts-link"
          class="btn btn--secondary btn--sm"
          style="<?= !empty($cpStatus['show_team_links']) ? '' : 'display:none;' ?>"
        >My Posts &amp; Applications</a>
        <button type="button" class="btn btn--primary btn--sm" data-close-modal="create-post-unavailable-modal">Got It</button>
      </div>
    </div>
  </div>

  <script src="assets/js/auth-ui.js"></script>
  <script src="assets/js/student-ui.js"></script>
  <script>
  (function () {
    const cpStatus = <?= $cpJson ?>;
    window.openCreatePostUnavailableModal = function (title, message, showTeamLinks) {
      const titleEl = document.getElementById('cpu-title');
      const msgEl = document.getElementById('cpu-message');
      const teamsLink = document.getElementById('cpu-teams-link');
      const postsLink = document.getElementById('cpu-posts-link');
      if (titleEl) titleEl.textContent = title || cpStatus.title || 'Cannot Create Post';
      if (msgEl) msgEl.textContent = message || cpStatus.message || '';
      const show = (typeof showTeamLinks === 'boolean') ? showTeamLinks : Boolean(cpStatus.show_team_links);
      if (teamsLink) teamsLink.style.display = show ? 'inline-flex' : 'none';
      if (postsLink) postsLink.style.display = show ? 'inline-flex' : 'none';
      if (window.StudentUI) {
        StudentUI.openModal('create-post-unavailable-modal');
      } else {
        const el = document.getElementById('create-post-unavailable-modal');
        if (el) el.classList.add('is-open');
      }
    };

    document.querySelectorAll('.js-create-post-trigger').forEach((trigger) => {
      trigger.addEventListener('click', (e) => {
        if (!cpStatus.can_create) {
          e.preventDefault();
          window.openCreatePostUnavailableModal();
          return;
        }
        if (typeof window.openCreateStudentTeamModal === 'function') {
          e.preventDefault();
          window.openCreateStudentTeamModal('post');
        }
      });
    });
  })();
  </script>
  <?php require __DIR__ . '/change_password_modal.php'; ?>
  <?= $extraScripts ?>
</body>
</html>
<?php
}
