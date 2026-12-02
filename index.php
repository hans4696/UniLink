<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/session.php';

start_secure_session();
if (is_logged_in()) {
    header('Location: ' . get_home_route_for_role());
} else {
    header('Location: login.php');
}
exit;
