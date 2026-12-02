<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/session.php';

start_secure_session();
$wasAdmin = (get_user_role() === 'ADMIN');

$_SESSION = [];

if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params['path'],
        $params['domain'],
        $params['secure'],
        $params['httponly']
    );
}

session_destroy();

$target = $wasAdmin ? 'admin_login.php?logged_out=1' : 'login.php?logged_out=1';
header('Location: ' . $target);
exit;
