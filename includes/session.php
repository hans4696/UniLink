<?php
declare(strict_types=1);

/**
 * Session, CSRF, and JSON response utilities for UniLink.
 */

function start_secure_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_start();
}

function get_csrf_token(): string
{
    start_secure_session();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verify_csrf_token(?string $token = null): bool
{
    start_secure_session();
    $provided = $token ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if ($provided === '' || empty($_SESSION['csrf_token'])) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $provided);
}

function json_response(array $payload, int $statusCode = 200): never
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function get_json_input(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function require_post_and_csrf(array $body = []): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        json_response(['success' => false, 'message' => 'Method not allowed.'], 405);
    }

    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($body['csrf_token'] ?? '');
    if (!verify_csrf_token(is_string($token) ? $token : '')) {
        json_response(['success' => false, 'message' => 'Your session expired. Please refresh the page and try again.'], 403);
    }
}

function is_logged_in(): bool
{
    start_secure_session();
    return !empty($_SESSION['user']['Account_ID']);
}

function get_user_role(): string
{
    start_secure_session();
    return (string) ($_SESSION['UserRole'] ?? $_SESSION['user']['UserRole'] ?? '');
}

function get_home_route_for_role(?string $role = null): string
{
    $resolved = $role ?? get_user_role();
    if ($resolved === 'ADMIN') {
        return 'admin_dashboard.php';
    }
    if ($resolved === 'LECTURER') {
        return 'lecturer_dashboard.php';
    }
    if ($resolved === 'STUDENT') {
        return 'student_dashboard.php';
    }
    return 'dashboard.php';
}

function require_login(): array
{
    start_secure_session();
    if (empty($_SESSION['user']['Account_ID'])) {
        header('Location: login.php');
        exit;
    }
    return $_SESSION['user'];
}

function require_student(): array
{
    $user = require_login();
    if (get_user_role() !== 'STUDENT' || empty($user['Student_ID'])) {
        header('Location: ' . get_home_route_for_role());
        exit;
    }
    return $user;
}

function require_student_api(): array
{
    start_secure_session();
    if (empty($_SESSION['user']['Account_ID'])) {
        json_response(['success' => false, 'message' => 'Authentication required. Please sign in.'], 401);
    }
    if (get_user_role() !== 'STUDENT' || empty($_SESSION['user']['Student_ID'])) {
        json_response(['success' => false, 'message' => 'Access denied. Student role required.'], 403);
    }
    return $_SESSION['user'];
}

function require_admin(): array
{
    start_secure_session();
    if (empty($_SESSION['user']['Account_ID'])) {
        header('Location: admin_login.php');
        exit;
    }
    if (get_user_role() !== 'ADMIN' || empty($_SESSION['user']['Admin_ID'])) {
        header('Location: ' . get_home_route_for_role());
        exit;
    }
    return $_SESSION['user'];
}

function require_admin_api(): array
{
    start_secure_session();
    if (empty($_SESSION['user']['Account_ID'])) {
        json_response(['success' => false, 'message' => 'Admin authentication required.'], 401);
    }
    if (get_user_role() !== 'ADMIN' || empty($_SESSION['user']['Admin_ID'])) {
        json_response(['success' => false, 'message' => 'Access denied. Administrator role required.'], 403);
    }
    return $_SESSION['user'];
}

function require_any_api_user(): array
{
    start_secure_session();
    if (empty($_SESSION['user']['Account_ID'])) {
        json_response(['success' => false, 'message' => 'Authentication required. Please sign in.'], 401);
    }
    return $_SESSION['user'];
}

function require_lecturer(): array
{
    $user = require_login();
    if (get_user_role() !== 'LECTURER' || empty($user['Tutor_ID'])) {
        header('Location: dashboard.php');
        exit;
    }
    return $user;
}

function require_lecturer_api(): array
{
    start_secure_session();
    if (empty($_SESSION['user']['Account_ID'])) {
        json_response(['success' => false, 'message' => 'Authentication required. Please sign in.'], 401);
    }
    if (get_user_role() !== 'LECTURER' || empty($_SESSION['user']['Tutor_ID'])) {
        json_response(['success' => false, 'message' => 'Access denied. Lecturer role required.'], 403);
    }
    return $_SESSION['user'];
}

function redirect_if_logged_in(): void
{
    if (is_logged_in()) {
        header('Location: ' . get_home_route_for_role());
        exit;
    }
}

function e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function get_user_initials(string $fullName): string
{
    $parts = preg_split('/\s+/', trim($fullName)) ?: [];
    $filtered = array_values(array_filter($parts, static fn(string $p): bool => $p !== ''));

    if (count($filtered) === 0) {
        return 'UL';
    }
    if (count($filtered) === 1) {
        return mb_strtoupper(mb_substr($filtered[0], 0, 2));
    }
    return mb_strtoupper(mb_substr($filtered[0], 0, 1) . mb_substr($filtered[count($filtered) - 1], 0, 1));
}
