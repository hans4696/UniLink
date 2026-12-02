<?php
declare(strict_types=1);

require_once __DIR__ . '/session.php';
require_once __DIR__ . '/lecturer_helpers.php';

/**
 * Renders the shared Lecturer topbar and collapsible left sidebar.
 *
 * @param array{
 *   title: string,
 *   activeNav: string,
 *   lecturer: array<string, mixed>,
 *   activeTerm: ?array<string, mixed>,
 *   unreadCount?: int,
 *   extraHead?: string
 * } $ctx
 */
function render_lecturer_header(array $ctx): void
{
    $title       = e($ctx['title'] ?? 'Lecturer Portal') . ' — UniLink';
    $activeNav   = (string) ($ctx['activeNav'] ?? 'dashboard');
    $lecturer    = $ctx['lecturer'] ?? [];
    $activeTerm  = $ctx['activeTerm'] ?? null;
    $unreadCount = (int) ($ctx['unreadCount'] ?? 0);
    $csrfToken   = get_csrf_token();

    $fullName       = (string) ($lecturer['TutorName'] ?? $_SESSION['FullName'] ?? 'Lecturer');
    $initials       = get_user_initials($fullName);
    $profilePicture = $lecturer['ProfilePicture'] ?? null;
    $termLabel      = $activeTerm
        ? $activeTerm['AcademicYear'] . ' · ' . $activeTerm['Semester']
        : 'No Active Term';

    $navItems = [
        [
            'key'   => 'dashboard',
            'href'  => 'lecturer_dashboard.php',
            'label' => 'Dashboard',
            'icon'  => '<rect x="3" y="3" width="7" height="9" rx="1.5"/><rect x="14" y="3" width="7" height="5" rx="1.5"/><rect x="14" y="12" width="7" height="9" rx="1.5"/><rect x="3" y="16" width="7" height="5" rx="1.5"/>',
        ],
        [
            'key'   => 'courses',
            'href'  => 'lecturer_courses.php',
            'label' => 'My Courses & Groupings',
            'icon'  => '<path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/>',
        ],
        [
            'key'   => 'events',
            'href'  => 'lecturer_events.php',
            'label' => 'Competitions & Events',
            'icon'  => '<path d="M6 9H4.5a2.5 2.5 0 0 1 0-5H6"/><path d="M18 9h1.5a2.5 2.5 0 0 0 0-5H18"/><path d="M4 22h16"/><path d="M10 14.66V17c0 .55-.47.98-.97 1.21C7.85 18.75 7 20.24 7 22"/><path d="M14 14.66V17c0 .55.47.98.97 1.21C16.15 18.75 17 20.24 17 22"/><path d="M18 2H6v7a6 6 0 0 0 12 0V2Z"/>',
        ],
        [
            'key'   => 'profile',
            'href'  => 'lecturer_profile.php',
            'label' => 'My Profile',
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

        <a href="lecturer_dashboard.php" class="topbar-brand">
          <img src="assets/images/unilink-logo.jpg" alt="UniLink Logo" class="topbar-logo">
        </a>

        <span class="term-pill" title="Active Academic Term">
          <span class="term-pill-dot" aria-hidden="true"></span>
          <?= e($termLabel) ?>
        </span>
      </div>

      <div class="topbar-right">
        <a href="lecturer_courses.php?action=create" class="btn btn--primary btn--sm" id="topbar-create-btn">
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
            <line x1="12" y1="5" x2="12" y2="19"/>
            <line x1="5" y1="12" x2="19" y2="12"/>
          </svg>
          <span>Create Grouping</span>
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
            <a href="lecturer_profile.php" class="menu-link">My Profile</a>
            <button type="button" class="menu-link" style="width:100%;border:none;background:transparent;text-align:left;cursor:pointer;font-family:inherit;" onclick="openChangePasswordModal()">Change Password</button>
            <a href="logout.php" class="menu-link menu-link--danger">Logout</a>
          </div>
        </div>
      </div>
    </header>

    <div class="app-body">
      <aside class="sidebar" aria-label="Lecturer navigation">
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
        <div id="must-change-pw-banner" style="background:var(--amber-soft);border:1px solid var(--amber-border);color:#92400E;border-radius:10px;padding:12px 16px;font-size:13.5px;display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:18px;">
          <div>
            <strong>Security Notice:</strong> Your password was reset by an administrator. Please update your password now.
          </div>
          <button type="button" class="btn btn--primary btn--sm" onclick="openChangePasswordModal()">Change Password</button>
        </div>
      <?php endif; ?>
<?php
}

function render_lecturer_footer(string $extraScripts = ''): void
{
    ?>
      </main>
    </div>
  </div>
  <script src="assets/js/auth-ui.js"></script>
  <script src="assets/js/lecturer-ui.js"></script>
  <?php require __DIR__ . '/change_password_modal.php'; ?>
  <?= $extraScripts ?>
</body>
</html>
<?php
}
