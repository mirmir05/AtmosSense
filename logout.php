<?php
/**
 * AtmosSense — Session Logout Handler
 */

declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';

if (isLoggedIn()) {
    logActivity(
        $pdo,
        (int)$_SESSION['user_id'],
        null,
        'AUTH_LOGOUT',
        "User '{$_SESSION['username']}' logged out."
    );
}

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

header('Location: login.php');
exit;
