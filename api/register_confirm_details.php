<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/session.php';

start_secure_session();
$body = get_json_input();
require_post_and_csrf($body);

if (empty($_SESSION['register']['otp_verified']) || empty($_SESSION['register']['Account_ID'])) {
    json_response([
        'success' => false,
        'message' => 'Please verify your campus email first.',
    ], 403);
}

$_SESSION['register']['details_confirmed'] = true;

json_response([
    'success' => true,
    'message' => 'Details confirmed.',
]);
