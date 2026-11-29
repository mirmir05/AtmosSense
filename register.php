<?php
/**
 * AtmosSense — Operator Registration Page (register.php)
 */

declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';

if (isLoggedIn()) {
    header('Location: dashboard.php');
    exit;
}

$error = '';
$username = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username        = trim((string)($_POST['username'] ?? ''));
    $email           = trim((string)($_POST['email'] ?? ''));
    $password        = (string)($_POST['password'] ?? '');
    $confirmPassword = (string)($_POST['confirm_password'] ?? '');

    if ($username === '' || $email === '' || $password === '') {
        $error = 'All fields are required.';
    } elseif (!preg_match('/^[a-zA-Z0-9_]{3,30}$/', $username)) {
        $error = 'Username must be 3–30 characters (letters, numbers, underscores).';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } elseif (strlen($password) < 6) {
        $error = 'Password must be at least 6 characters long.';
    } elseif ($password !== $confirmPassword) {
        $error = 'Passwords do not match.';
    } else {
        $chk = $pdo->prepare("SELECT id FROM users WHERE username = :u OR email = :e LIMIT 1");
        $chk->execute([':u' => $username, ':e' => $email]);
        if ($chk->fetchColumn()) {
            $error = 'That username or email is already registered.';
        } else {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $ins = $pdo->prepare("
                INSERT INTO users (username, email, password_hash, role, is_active, created_at)
                VALUES (:u, :e, :p, 'user', 1, NOW())
            ");
            $ins->execute([
                ':u' => $username,
                ':e' => $email,
                ':p' => $hash,
            ]);
            $newUserId = (int)$pdo->lastInsertId();

            logActivity(
                $pdo,
                $newUserId,
                null,
                'USER_REGISTERED',
                "New operator '{$username}' registered (awaiting administrator prototype assignment)."
            );

            session_regenerate_id(true);
            $_SESSION['user_id']  = $newUserId;
            $_SESSION['username'] = $username;
            $_SESSION['email']    = $email;
            $_SESSION['role']     = 'user';

            header('Location: dashboard.php');
            exit;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Register Operator — AtmosSense</title>
    <script src="https://unpkg.com/lucide@latest"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body class="auth-wrapper">
    <div class="auth-container">
        <div class="auth-brand">
            <div class="auth-brand-logo">
                <i data-lucide="activity" class="w-6 h-6"></i>
            </div>
            <div>
                <h1 class="sidebar-brand-title">AtmosSense</h1>
                <p class="sidebar-brand-sub">Operator Provisioning &amp; Chamber Assignment</p>
            </div>
        </div>

        <div class="auth-card">
            <div class="auth-header">
                <h2 class="auth-title">Create Operator Account</h2>
                <p class="auth-subtitle">New operator accounts require administrator prototype assignment.</p>
            </div>

            <?php if ($error !== ''): ?>
                <div class="auth-alert">
                    <i data-lucide="alert-circle" class="w-4 h-4 text-red shrink-0"></i>
                    <span><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></span>
                </div>
            <?php endif; ?>

            <form method="POST" action="register.php" class="form-stack">
                <div class="form-group">
                    <label for="username" class="form-label">Username</label>
                    <input
                        type="text"
                        id="username"
                        name="username"
                        value="<?= htmlspecialchars($username, ENT_QUOTES, 'UTF-8') ?>"
                        required
                        placeholder="e.g. lab_operator3"
                        class="form-input"
                    >
                </div>

                <div class="form-group">
                    <label for="email" class="form-label">Email Address</label>
                    <input
                        type="email"
                        id="email"
                        name="email"
                        value="<?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?>"
                        required
                        placeholder="operator@atmossense.io"
                        class="form-input"
                    >
                </div>

                <div class="form-row-2">
                    <div class="form-group">
                        <label for="password" class="form-label">Password</label>
                        <input
                            type="password"
                            id="password"
                            name="password"
                            required
                            placeholder="Min 6 chars"
                            class="form-input"
                        >
                    </div>
                    <div class="form-group">
                        <label for="confirm_password" class="form-label">Confirm Password</label>
                        <input
                            type="password"
                            id="confirm_password"
                            name="confirm_password"
                            required
                            placeholder="Repeat password"
                            class="form-input"
                        >
                    </div>
                </div>

                <button type="submit" class="btn btn-primary btn-block">
                    <i data-lucide="user-plus" class="w-4 h-4"></i>
                    <span>Register &amp; Sign In</span>
                </button>
            </form>

            <div class="auth-footer">
                Already have an operator account?
                <a href="login.php" class="auth-link">Sign In</a>
            </div>
        </div>
    </div>

    <script>lucide.createIcons();</script>
</body>
</html>
