<?php
/**
 * AtmosSense — Application Entry Router (index.php)
 * Checks authentication session status and routes to dashboard.php or login.php.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

if (isLoggedIn()) {
    header('Location: dashboard.php');
    exit;
}

header('Location: login.php');
exit;
