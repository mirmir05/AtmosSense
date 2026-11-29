<?php
/**
 * AtmosSense — Sign In (login.php)
 */

declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';

if (isLoggedIn()) {
    header('Location: dashboard.php');
    exit;
}

$error = '';
$identityInput = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $identityInput = trim((string)($_POST['identity'] ?? ''));
    $password      = (string)($_POST['password'] ?? '');

    if ($identityInput === '' || $password === '') {
        $error = 'Please enter both your username/email and password.';
    } else {
        $stmt = $pdo->prepare("
            SELECT id, username, email, password_hash, role, is_active
            FROM users
            WHERE username = :u1 OR email = :u2
            LIMIT 1
        ");
        $stmt->execute([
            ':u1' => $identityInput,
            ':u2' => $identityInput,
        ]);
        $user = $stmt->fetch();

        if (!$user || !password_verify($password, $user['password_hash'])) {
            $error = 'Invalid credentials. Please verify your username and password.';
            logActivity(
                $pdo,
                $user ? (int)$user['id'] : null,
                null,
                'AUTH_LOGIN_FAILED',
                "Failed login attempt for identifier '{$identityInput}'."
            );
        } elseif ((int)$user['is_active'] !== 1) {
            $error = 'Your account has been deactivated by an administrator.';
        } else {
            session_regenerate_id(true);
            $_SESSION['user_id']  = (int)$user['id'];
            $_SESSION['username'] = $user['username'];
            $_SESSION['email']    = $user['email'];
            $_SESSION['role']     = $user['role'];

            logActivity(
                $pdo,
                (int)$user['id'],
                null,
                'AUTH_LOGIN_SUCCESS',
                "User '{$user['username']}' ({$user['role']}) signed in."
            );

            header('Location: dashboard.php');
            exit;
        }
    }
} elseif (isset($_GET['deactivated']) && $error === '') {
    $error = 'Your account has been deactivated by an administrator.';
}
?>
<!DOCTYPE html>
<html lang="en" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sign In — AtmosSense</title>
    <script src="https://unpkg.com/lucide@latest"></script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body class="auth-wrapper">
    <div class="auth-container">
        <!-- Brand Header -->
        <div class="auth-brand">
            <div class="auth-brand-logo">
                <i data-lucide="activity" class="w-6 h-6"></i>
            </div>
            <div>
                <h1 class="sidebar-brand-title">AtmosSense</h1>
                <p class="sidebar-brand-sub">AI Climate Monitoring</p>
            </div>
        </div>

        <!-- Clean Login Card -->
        <div class="auth-card">
            <div class="auth-header">
                <h2 class="auth-title">Sign In</h2>
                <p class="auth-subtitle">Enter your credentials to access your dashboard.</p>
            </div>

            <?php if ($error !== ''): ?>
                <div class="auth-alert">
                    <i data-lucide="alert-circle" class="w-4 h-4 text-red shrink-0"></i>
                    <span><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></span>
                </div>
            <?php endif; ?>

            <form method="POST" action="login.php" class="form-stack">
                <div class="form-group">
                    <label for="identity" class="form-label">Username or Email</label>
                    <div class="form-input-icon-wrap">
                        <i data-lucide="user" class="form-input-icon"></i>
                        <input
                            type="text"
                            id="identity"
                            name="identity"
                            value="<?= htmlspecialchars($identityInput, ENT_QUOTES, 'UTF-8') ?>"
                            required
                            autocomplete="username"
                            placeholder="Enter username or email"
                            class="form-input with-icon"
                        >
                    </div>
                </div>

                <div class="form-group">
                    <label for="password" class="form-label">Password</label>
                    <div class="form-input-icon-wrap">
                        <i data-lucide="lock" class="form-input-icon"></i>
                        <input
                            type="password"
                            id="password"
                            name="password"
                            required
                            autocomplete="current-password"
                            placeholder="••••••••"
                            class="form-input with-icon"
                        >
                    </div>
                </div>

                <button type="submit" class="btn btn-primary btn-block">
                    <i data-lucide="log-in" class="w-4 h-4"></i>
                    <span>Sign In</span>
                </button>
            </form>

            <div class="auth-footer">
                Don't have an account?
                <a href="register.php" class="auth-link">Register</a>
            </div>
        </div>
    </div>

    <script>
        lucide.createIcons();
    </script>
</body>
</html>
