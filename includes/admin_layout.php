<?php
declare(strict_types=1);

require_once __DIR__ . '/session.php';
require_once __DIR__ . '/admin_helpers.php';

/**
 * Renders the shared Admin topbar (Working Term Switcher + LIVE/DRAFT pill) and 7-item collapsible sidebar.
 *
 * @param array{
 *   title: string,
 *   activeNav: string,
 *   admin: array<string, mixed>,
 *   workingTerm: ?array<string, mixed>,
 *   allTerms: array<int, array<string, mixed>>,
 *   extraHead?: string
 * } $ctx
 */
function render_admin_header(array $ctx): void
{
    $title       = e($ctx['title'] ?? 'Admin Portal') . ' — UniLink Admin';
    $activeNav   = (string) ($ctx['activeNav'] ?? 'dashboard');
    $admin       = $ctx['admin'] ?? [];
    $workingTerm = $ctx['workingTerm'] ?? null;
    $allTerms    = $ctx['allTerms'] ?? [];
    $csrfToken   = get_csrf_token();

    $fullName       = (string) ($admin['AdminName'] ?? $_SESSION['FullName'] ?? 'Administrator');
    $initials       = get_user_initials($fullName);
    $profilePicture = $admin['ProfilePicture'] ?? null;
    $isWorkingLive  = $workingTerm && ((int) $workingTerm['IsCurrent'] === 1);

    $navItems = [
        [
            'key'   => 'dashboard',
            'href'  => 'admin_dashboard.php',
            'label' => 'Dashboard',
            'icon'  => '<rect x="3" y="3" width="7" height="9" rx="1.5"/><rect x="14" y="3" width="7" height="5" rx="1.5"/><rect x="14" y="12" width="7" height="9" rx="1.5"/><rect x="3" y="16" width="7" height="5" rx="1.5"/>',
        ],
        [
            'key'   => 'terms',
            'href'  => 'admin_terms.php',
            'label' => 'Academic Terms',
            'icon'  => '<rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/>',
        ],
        [
            'key'   => 'structure',
            'href'  => 'admin_structure.php',
            'label' => 'Academic Structure',
            'icon'  => '<polygon points="12 2 2 7 12 12 22 7 12 2"/><polyline points="2 17 12 22 22 17"/><polyline points="2 12 12 17 22 12"/>',
        ],
        [
            'key'   => 'courses',
            'href'  => 'admin_courses.php',
            'label' => 'Course Catalog',
            'icon'  => '<path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/>',
        ],
        [
            'key'   => 'offerings',
            'href'  => 'admin_offerings.php',
            'label' => 'Semester Offerings & OCCs',
            'icon'  => '<rect x="3" y="3" width="18" height="18" rx="2"/><path d="M3 9h18"/><path d="M9 21V9"/>',
        ],
        [
            'key'   => 'enrollments',
            'href'  => 'admin_enrollments.php',
            'label' => 'Student Enrollments',
            'icon'  => '<path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/><polyline points="17 11 19 13 23 9"/>',
        ],
        [
            'key'   => 'users',
            'href'  => 'admin_users.php',
            'label' => 'User Accounts',
            'icon'  => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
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

        <a href="admin_dashboard.php" class="topbar-brand">
          <img src="assets/images/unilink-logo.jpg" alt="UniLink Logo" class="topbar-logo">
          <span class="badge badge--blue">Admin</span>
        </a>

        <?php if (count($allTerms) > 0): ?>
          <div style="display:flex;align-items:center;gap:8px;margin-left:6px;">
            <label for="admin-working-term-select" style="font-size:12px;font-weight:600;color:var(--text-secondary);white-space:nowrap;">Working Term:</label>
            <select id="admin-working-term-select" class="form-select" style="height:34px;font-size:12.5px;width:auto;min-width:190px;padding:0 10px;">
              <?php foreach ($allTerms as $tm): ?>
                <option value="<?= e($tm['Term_ID']) ?>" <?= ($workingTerm && $tm['Term_ID'] === $workingTerm['Term_ID']) ? 'selected' : '' ?>>
                  <?= e($tm['AcademicYear'] . ' · ' . $tm['Semester']) ?><?= ((int) $tm['IsCurrent'] === 1) ? ' (Live)' : '' ?>
                </option>
              <?php endforeach; ?>
            </select>
            <?php if ($isWorkingLive): ?>
              <span class="badge badge--green">LIVE</span>
            <?php else: ?>
              <span class="badge badge--blue">UPCOMING / DRAFT</span>
            <?php endif; ?>
          </div>
        <?php endif; ?>
      </div>

      <div class="topbar-right">
        <!-- Profile Dropdown -->
        <div class="dropdown-wrap">
          <button type="button" id="profile-menu-btn" class="profile-trigger" aria-label="Admin menu">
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
            <div style="padding:10px 14px;border-bottom:1px solid var(--border);font-size:12px;color:var(--text-secondary);">
              <?= e($admin['Department'] ?? 'FCSIT Academic Office') ?>
            </div>
            <button type="button" class="menu-link" style="width:100%;border:none;background:transparent;text-align:left;cursor:pointer;font-family:inherit;" onclick="openChangePasswordModal()">Change Password</button>
            <a href="logout.php" class="menu-link menu-link--danger">Logout</a>
          </div>
        </div>
      </div>
    </header>

    <div class="app-body">
      <aside class="sidebar" aria-label="Admin navigation">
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
          <div class="sidebar-footer-text">UniLink Admin · FCSIT UM</div>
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

function render_admin_footer(string $extraScripts = ''): void
{
    ?>
      </main>
    </div>
  </div>
  <script src="assets/js/auth-ui.js"></script>
  <script src="assets/js/admin-ui.js"></script>
  <?php require __DIR__ . '/change_password_modal.php'; ?>
  <?= $extraScripts ?>
</body>
</html>
<?php
}
