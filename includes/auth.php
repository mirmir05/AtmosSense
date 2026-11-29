<?php
/**
 * AtmosSense — Authentication, Role-Based Access Control & Data Isolation
 */

declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/**
 * Determine whether the current request expects a JSON API response.
 */
function isApiRequest(): bool
{
    $script = $_SERVER['SCRIPT_NAME'] ?? '';
    $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
    $xhr    = $_SERVER['HTTP_X_REQUESTED_WITH'] ?? '';
    return str_contains($script, '/api/')
        || str_contains($accept, 'application/json')
        || strtolower($xhr) === 'xmlhttprequest';
}

/**
 * Check if a user session is currently authenticated.
 */
function isLoggedIn(): bool
{
    return !empty($_SESSION['user_id']) && !empty($_SESSION['username']) && !empty($_SESSION['role']);
}

/**
 * Log an audit event into activity_logs using PDO prepared statements.
 */
function logActivity(PDO $pdo, ?int $user_id, ?int $device_id, string $action, string $details): void
{
    try {
        // Verify device_id exists before inserting FK if provided
        if ($device_id !== null) {
            $chk = $pdo->prepare("SELECT id FROM devices WHERE id = ? LIMIT 1");
            $chk->execute([$device_id]);
            if (!$chk->fetchColumn()) {
                $device_id = null;
            }
        }
        $stmt = $pdo->prepare("
            INSERT INTO activity_logs (user_id, device_id, action, details, created_at)
            VALUES (:user_id, :device_id, :action, :details, NOW())
        ");
        $stmt->execute([
            ':user_id'   => $user_id,
            ':device_id' => $device_id,
            ':action'    => $action,
            ':details'   => $details,
        ]);
    } catch (Throwable $e) {
        // Avoid crashing request if audit logging encounters an edge case
    }
}

/**
 * Enforce user authentication and live account active/role state.
 * Redirects browser pages to login.php or returns HTTP 401 JSON for API endpoints.
 */
function requireAuth(?PDO $pdo = null): void
{
    if (!isLoggedIn()) {
        if (isApiRequest()) {
            http_response_code(401);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'success' => false,
                'error'   => 'Authentication required. Please log in.',
                'code'    => 401,
            ]);
            exit;
        }
        header('Location: login.php');
        exit;
    }

    if ($pdo === null && isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) {
        $pdo = $GLOBALS['pdo'];
    }

    if ($pdo instanceof PDO) {
        $stmt = $pdo->prepare("SELECT is_active, role FROM users WHERE id = ? LIMIT 1");
        $stmt->execute([(int)($_SESSION['user_id'] ?? 0)]);
        $row = $stmt->fetch();

        if (!$row || (int)$row['is_active'] !== 1) {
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

            if (isApiRequest()) {
                http_response_code(401);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode([
                    'success' => false,
                    'error'   => 'Your account has been deactivated.',
                    'code'    => 401,
                ]);
                exit;
            }
            header('Location: login.php?deactivated=1');
            exit;
        }

        $_SESSION['role'] = (string)$row['role'];
    }
}

/**
 * Enforce administrator role ('admin').
 * Logs unauthorized privilege escalation attempts and rejects with HTTP 403.
 */
function requireAdmin(?PDO $pdo = null): void
{
    requireAuth($pdo);

    $role   = $_SESSION['role'] ?? 'user';
    $userId = (int)($_SESSION['user_id'] ?? 0);

    if ($role !== 'admin') {
        if ($pdo instanceof PDO) {
            logActivity(
                $pdo,
                $userId ?: null,
                null,
                'UNAUTHORIZED_ADMIN_ACCESS',
                "User '{$_SESSION['username']}' (ID: {$userId}, role: {$role}) attempted an admin-only operation."
            );
        }

        if (isApiRequest()) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'success' => false,
                'error'   => 'HTTP 403 Forbidden: Administrator privileges required.',
                'code'    => 403,
            ]);
            exit;
        }
        header('Location: dashboard.php?error=unauthorized');
        exit;
    }
}

/**
 * Verify that the authenticated user is allowed to view or configure $device_id.
 * Standard users (role = 'user') can only access devices assigned to them in device_assignments.
 * Logs unauthorized access attempts into activity_logs and blocks with HTTP 403.
 */
function verifyDeviceAccess(PDO $pdo, int $user_id, string $role, int $device_id): bool
{
    if ($device_id <= 0) {
        http_response_code(400);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success' => false,
            'error'   => 'Invalid device ID specified.',
            'code'    => 400,
        ]);
        exit;
    }

    // Admins have global device access across all chambers
    if ($role === 'admin') {
        $stmt = $pdo->prepare("SELECT id FROM devices WHERE id = ? LIMIT 1");
        $stmt->execute([$device_id]);
        if (!$stmt->fetchColumn()) {
            http_response_code(404);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'success' => false,
                'error'   => 'Requested climate node does not exist.',
                'code'    => 404,
            ]);
            exit;
        }
        return true;
    }

    // Standard users must have an explicit row in device_assignments
    $stmt = $pdo->prepare("
        SELECT id
        FROM device_assignments
        WHERE user_id = :user_id AND device_id = :device_id
        LIMIT 1
    ");
    $stmt->execute([
        ':user_id'   => $user_id,
        ':device_id' => $device_id,
    ]);

    $assigned = $stmt->fetchColumn();
    if (!$assigned) {
        $username = $_SESSION['username'] ?? "user#{$user_id}";
        logActivity(
            $pdo,
            $user_id,
            $device_id,
            'UNAUTHORIZED_DEVICE_ACCESS',
            "HTTP 403 Data Isolation Block: User '{$username}' (ID: {$user_id}, role: {$role}) attempted unauthorized access to Device ID #{$device_id}."
        );

        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success' => false,
            'error'   => "HTTP 403 Forbidden: Data isolation enforced. Your account ('{$username}') is not assigned to Device #{$device_id}. This attempt has been logged.",
            'code'    => 403,
        ]);
        exit;
    }

    return true;
}

/**
 * Return all devices the user is authorized to view, ordered by device_code.
 */
function getAuthorizedDevices(PDO $pdo, int $user_id, string $role): array
{
    if ($role === 'admin') {
        $stmt = $pdo->query("
            SELECT d.*,
                   TIMESTAMPDIFF(SECOND, d.last_seen, NOW()) AS seconds_since_seen,
                   ds.temp_threshold, ds.humidity_min, ds.humidity_max, ds.max_mist_seconds,
                   ds.ack_status, ds.updated_at AS settings_updated_at, ds.acknowledged_at
            FROM devices d
            LEFT JOIN device_settings ds ON ds.device_id = d.id
            ORDER BY d.device_code ASC
        ");
        return $stmt->fetchAll();
    }

    $stmt = $pdo->prepare("
        SELECT d.*,
               TIMESTAMPDIFF(SECOND, d.last_seen, NOW()) AS seconds_since_seen,
               ds.temp_threshold, ds.humidity_min, ds.humidity_max, ds.max_mist_seconds,
               ds.ack_status, ds.updated_at AS settings_updated_at, ds.acknowledged_at
        FROM devices d
        INNER JOIN device_assignments da ON da.device_id = d.id AND da.user_id = :user_id
        LEFT JOIN device_settings ds ON ds.device_id = d.id
        ORDER BY d.device_code ASC
    ");
    $stmt->execute([':user_id' => $user_id]);
    return $stmt->fetchAll();
}

/**
 * Render shared empty state when a standard operator has no assigned prototypes.
 */
function renderUnassignedDeviceCard(): void
{
    echo <<<HTML
<section class="page-section">
    <div class="ios-card empty-state-card">
        <div class="empty-state-icon">
            <i data-lucide="cpu" class="w-6 h-6 text-blue"></i>
        </div>
        <h2 class="card-title">No Climate Node Assigned Yet</h2>
        <p class="card-subtitle">
            Your operator account is active, but an administrator has not assigned a prototype to you yet.
        </p>
    </div>
</section>
HTML;
}
