<?php
/**
 * AtmosSense — Team & Device Assignment Administration API
 * Enforces requireAdmin($pdo) with HTTP 403 block for non-admin users.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';

requireAdmin($pdo);

$currentAdminId = (int)$_SESSION['user_id'];

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $executeAuditQuery = static function (PDOStatement $stmt, array $params, ?int $limit = null, ?int $offset = null): void {
        $idx = 1;
        foreach ($params as $val) {
            $stmt->bindValue($idx++, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        if ($limit !== null && $offset !== null) {
            $stmt->bindValue($idx++, $limit, PDO::PARAM_INT);
            $stmt->bindValue($idx, $offset, PDO::PARAM_INT);
        }
        $stmt->execute();
    };

    $actPage       = max(1, isset($_GET['activity_page']) ? (int)$_GET['activity_page'] : 1);
    $rawActPerPage = isset($_GET['activity_per_page']) ? (int)$_GET['activity_per_page'] : 15;
    $actPerPage    = in_array($rawActPerPage, [15, 25, 50, 100], true) ? $rawActPerPage : 15;
    $rawActUserId  = isset($_GET['activity_user_id']) ? (int)$_GET['activity_user_id'] : 0;
    $actUserId     = ($rawActUserId === -1 || $rawActUserId > 0) ? $rawActUserId : 0;
    $actAction     = trim((string)($_GET['activity_action'] ?? 'ALL'));
    if ($actAction === '') {
        $actAction = 'ALL';
    }
    $rawActRange = trim((string)($_GET['activity_range'] ?? 'all'));
    $actRange    = in_array($rawActRange, ['all', '24h', '7d', '30d'], true) ? $rawActRange : 'all';
    $export      = trim((string)($_GET['export'] ?? ''));

    // Build parameterized WHERE clause for activity_logs
    $actConditions = [];
    $actParams     = [];

    if ($actUserId === -1) {
        $actConditions[] = 'al.user_id IS NULL';
    } elseif ($actUserId > 0) {
        $actConditions[] = 'al.user_id = ?';
        $actParams[]     = $actUserId;
    }

    if ($actAction !== 'ALL') {
        $actConditions[] = 'al.action = ?';
        $actParams[]     = $actAction;
    }

    if ($actRange === '24h') {
        $actConditions[] = 'al.created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)';
    } elseif ($actRange === '7d') {
        $actConditions[] = 'al.created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)';
    } elseif ($actRange === '30d') {
        $actConditions[] = 'al.created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)';
    }

    $actWhereSql = empty($actConditions) ? '1=1' : implode(' AND ', $actConditions);

    // CSV Export Handler (all matching rows ignoring pagination)
    if ($export === 'activity_csv') {
        $csvStmt = $pdo->prepare("
            SELECT al.id, al.created_at, u.username, d.device_code, al.action, al.details
            FROM activity_logs al
            LEFT JOIN users u ON u.id = al.user_id
            LEFT JOIN devices d ON d.id = al.device_id
            WHERE {$actWhereSql}
            ORDER BY al.created_at DESC, al.id DESC
        ");
        $executeAuditQuery($csvStmt, $actParams);
        $csvRows = $csvStmt->fetchAll();

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="atmossense_activity_logs_' . date('Ymd_His') . '.csv"');

        $out = fopen('php://output', 'w');
        fputcsv($out, ['ID', 'Timestamp', 'User', 'Device', 'Action', 'Details']);
        foreach ($csvRows as $row) {
            fputcsv($out, [
                $row['id'],
                $row['created_at'],
                $row['username'] ?: 'System / Hardware',
                $row['device_code'] ?: '—',
                $row['action'],
                $row['details'] ?? '',
            ]);
        }
        fclose($out);
        exit;
    }

    header('Content-Type: application/json; charset=utf-8');

    $users = $pdo->query("
        SELECT id, username, email, role, is_active, created_at
        FROM users
        ORDER BY id ASC
    ")->fetchAll();

    $devices = $pdo->query("
        SELECT id, device_code, device_name, device_type, zone, last_seen, created_at,
               TIMESTAMPDIFF(SECOND, last_seen, NOW()) AS seconds_since_seen
        FROM devices
        ORDER BY device_code ASC
    ")->fetchAll();

    $assignRows = $pdo->query("
        SELECT da.user_id, da.device_id, d.device_code, d.device_name, d.zone
        FROM device_assignments da
        INNER JOIN devices d ON d.id = da.device_id
        ORDER BY d.device_code ASC
    ")->fetchAll();

    $byUser = [];
    foreach ($assignRows as $ar) {
        $uid = (int)$ar['user_id'];
        $byUser[$uid][] = [
            'device_id'   => (int)$ar['device_id'],
            'device_code' => $ar['device_code'],
            'device_name' => $ar['device_name'],
            'zone'        => $ar['zone'],
        ];
    }

    $activeUsers = 0;
    foreach ($users as &$u) {
        $uid = (int)$u['id'];
        $u['id']        = $uid;
        $u['is_active'] = (int)$u['is_active'];
        $u['devices']   = $byUser[$uid] ?? [];
        if ($u['is_active'] === 1) {
            $activeUsers++;
        }
    }
    unset($u);

    $onlineStmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM devices
        WHERE last_seen IS NOT NULL
          AND TIMESTAMPDIFF(SECOND, last_seen, NOW()) <= :stale
    ");
    $onlineStmt->execute([':stale' => ATMOS_STALE_SECONDS]);
    $onlineDevices = (int)$onlineStmt->fetchColumn();

    $totalPrototypes = count($devices);
    $offlineDevices  = max(0, $totalPrototypes - $onlineDevices);
    $activeAlerts    = (int)$pdo->query("SELECT COUNT(*) FROM system_alerts WHERE status = 'Active'")->fetchColumn();

    // 1. Distinct actions for frontend filter synchronization
    $activityActions = $pdo->query("SELECT DISTINCT action FROM activity_logs ORDER BY action ASC")->fetchAll(PDO::FETCH_COLUMN);

    // 2. Total filtered audit row count
    $actCountStmt = $pdo->prepare("SELECT COUNT(*) FROM activity_logs al WHERE {$actWhereSql}");
    $executeAuditQuery($actCountStmt, $actParams);
    $actTotalRows = (int)$actCountStmt->fetchColumn();

    $actTotalPages = max(1, (int)ceil($actTotalRows / $actPerPage));
    $actPage       = min($actPage, $actTotalPages);
    $actOffset     = ($actPage - 1) * $actPerPage;

    // 3. Paginated activity_logs rows (native prepared LIMIT/OFFSET bound as PDO::PARAM_INT)
    $actStmt = $pdo->prepare("
        SELECT al.id, al.action, al.details, al.created_at,
               u.username, d.device_code, d.device_name
        FROM activity_logs al
        LEFT JOIN users u ON u.id = al.user_id
        LEFT JOIN devices d ON d.id = al.device_id
        WHERE {$actWhereSql}
        ORDER BY al.created_at DESC, al.id DESC
        LIMIT ? OFFSET ?
    ");
    $executeAuditQuery($actStmt, $actParams, $actPerPage, $actOffset);
    $activityLogs = $actStmt->fetchAll();

    echo json_encode([
        'success'         => true,
        'system_overview' => [
            'total_users'      => count($users),
            'active_users'     => $activeUsers,
            'total_prototypes' => $totalPrototypes,
            'online_devices'   => $onlineDevices,
            'offline_devices'  => $offlineDevices,
            'active_alerts'    => $activeAlerts,
        ],
        'recent_activity'     => $activityLogs,
        'activity_logs'       => $activityLogs,
        'activity_actions'    => array_values(array_map('strval', $activityActions ?: [])),
        'activity_pagination' => [
            'page'        => $actPage,
            'per_page'    => $actPerPage,
            'total_rows'  => $actTotalRows,
            'total_pages' => $actTotalPages,
            'user_id'     => $actUserId,
            'action'      => $actAction,
            'range'       => $actRange,
        ],
        'users'               => $users,
        'devices'             => $devices,
    ]);
    exit;
}

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method Not Allowed.']);
    exit;
}

$rawBody = file_get_contents('php://input');
$jsonInput = is_string($rawBody) && trim($rawBody) !== '' ? (json_decode($rawBody, true) ?: []) : [];
$input = array_merge($_POST, $jsonInput);

$action = trim((string)($input['action'] ?? ''));

if ($action === 'toggle_active') {
    $targetUserId = (int)($input['user_id'] ?? 0);
    if ($targetUserId === $currentAdminId) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'You cannot deactivate your own account.']);
        exit;
    }

    $uStmt = $pdo->prepare("SELECT id, username, is_active FROM users WHERE id = ? LIMIT 1");
    $uStmt->execute([$targetUserId]);
    $u = $uStmt->fetch();
    if (!$u) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'User not found.']);
        exit;
    }

    $newStatus = ((int)$u['is_active'] === 1) ? 0 : 1;
    $pdo->prepare("UPDATE users SET is_active = ? WHERE id = ?")->execute([$newStatus, $targetUserId]);

    logActivity($pdo, $currentAdminId, null, 'ADMIN_TOGGLE_USER', "Set user '{$u['username']}' active={$newStatus}.");

    echo json_encode(['success' => true, 'is_active' => $newStatus]);
    exit;
}

if ($action === 'update_role') {
    $targetUserId = (int)($input['user_id'] ?? 0);
    $newRole      = trim((string)($input['role'] ?? 'user'));

    if (!in_array($newRole, ['admin', 'user'], true)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid role.']);
        exit;
    }
    if ($targetUserId === $currentAdminId && $newRole !== 'admin') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'You cannot remove your own admin privileges.']);
        exit;
    }

    $uStmt = $pdo->prepare("SELECT id, username FROM users WHERE id = ? LIMIT 1");
    $uStmt->execute([$targetUserId]);
    $u = $uStmt->fetch();
    if (!$u) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'User not found.']);
        exit;
    }

    $pdo->prepare("UPDATE users SET role = ? WHERE id = ?")->execute([$newRole, $targetUserId]);
    logActivity($pdo, $currentAdminId, null, 'ADMIN_UPDATE_ROLE', "Updated user '{$u['username']}' role to {$newRole}.");

    echo json_encode(['success' => true, 'role' => $newRole]);
    exit;
}

if ($action === 'assign_device') {
    $targetUserId = (int)($input['user_id'] ?? 0);
    $deviceId     = (int)($input['device_id'] ?? 0);

    if ($targetUserId <= 0 || $deviceId <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Valid user and device are required.']);
        exit;
    }

    $ins = $pdo->prepare("INSERT IGNORE INTO device_assignments (user_id, device_id, assigned_at) VALUES (?, ?, NOW())");
    $ins->execute([$targetUserId, $deviceId]);

    logActivity($pdo, $currentAdminId, $deviceId, 'ADMIN_ASSIGN_DEVICE', "Assigned Device #{$deviceId} to User #{$targetUserId}.");

    echo json_encode(['success' => true, 'message' => 'Device assigned.']);
    exit;
}

if ($action === 'unassign_device') {
    $targetUserId = (int)($input['user_id'] ?? 0);
    $deviceId     = (int)($input['device_id'] ?? 0);

    $del = $pdo->prepare("DELETE FROM device_assignments WHERE user_id = ? AND device_id = ?");
    $del->execute([$targetUserId, $deviceId]);

    logActivity($pdo, $currentAdminId, $deviceId, 'ADMIN_UNASSIGN_DEVICE', "Unassigned Device #{$deviceId} from User #{$targetUserId}.");

    echo json_encode(['success' => true, 'message' => 'Device unassigned.']);
    exit;
}

if ($action === 'create_user') {
    $username = trim((string)($input['username'] ?? ''));
    $email    = trim((string)($input['email'] ?? ''));
    $password = (string)($input['password'] ?? '');
    $newRole  = in_array($input['role'] ?? 'user', ['admin', 'user'], true) ? $input['role'] : 'user';
    $deviceId = (int)($input['device_id'] ?? 0);

    if ($username === '' || $email === '' || strlen($password) < 6) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Username, valid email, and password (min 6 chars) are required.']);
        exit;
    }

    $chk = $pdo->prepare("SELECT id FROM users WHERE username = ? OR email = ? LIMIT 1");
    $chk->execute([$username, $email]);
    if ($chk->fetchColumn()) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Username or email already exists.']);
        exit;
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);
    $ins = $pdo->prepare("INSERT INTO users (username, email, password_hash, role, is_active, created_at) VALUES (?, ?, ?, ?, 1, NOW())");
    $ins->execute([$username, $email, $hash, $newRole]);
    $newUid = (int)$pdo->lastInsertId();

    if ($deviceId > 0) {
        $pdo->prepare("INSERT IGNORE INTO device_assignments (user_id, device_id, assigned_at) VALUES (?, ?, NOW())")->execute([$newUid, $deviceId]);
    }

    logActivity($pdo, $currentAdminId, $deviceId ?: null, 'ADMIN_CREATE_USER', "Created user '{$username}' ({$newRole}).");

    echo json_encode(['success' => true, 'message' => 'User created.']);
    exit;
}

if ($action === 'create_device') {
    $deviceCode = strtoupper(trim((string)($input['device_code'] ?? '')));
    $deviceName = trim((string)($input['device_name'] ?? ''));
    $deviceType = trim((string)($input['device_type'] ?? ''));
    $zone       = trim((string)($input['zone'] ?? ''));

    if ($deviceType === '') {
        $deviceType = 'ESP32 Climate Node';
    }

    if (!preg_match('/^[A-Za-z0-9_-]{2,50}$/', $deviceCode)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Device code must be 2–50 characters (letters, numbers, hyphens, or underscores).']);
        exit;
    }

    if ($deviceName === '' || mb_strlen($deviceName) > 100 || mb_strlen($deviceType) > 100 || $zone === '' || mb_strlen($zone) > 100) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Valid device name, type, and zone (max 100 chars each) are required.']);
        exit;
    }

    $chk = $pdo->prepare("SELECT id FROM devices WHERE device_code = ? LIMIT 1");
    $chk->execute([$deviceCode]);
    if ($chk->fetchColumn()) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => "Prototype code '{$deviceCode}' already exists."]);
        exit;
    }

    try {
        $pdo->beginTransaction();

        $insDev = $pdo->prepare("
            INSERT INTO devices (device_code, device_name, device_type, zone, last_seen, created_at)
            VALUES (?, ?, ?, ?, NULL, NOW())
        ");
        $insDev->execute([$deviceCode, $deviceName, $deviceType, $zone]);
        $newDeviceId = (int)$pdo->lastInsertId();

        $insSet = $pdo->prepare("
            INSERT INTO device_settings (
                device_id, temp_threshold, humidity_min, humidity_max, max_mist_seconds,
                ack_status, updated_at, acknowledged_at
            ) VALUES (?, 30.0, 50.0, 75.0, 180, 'ACKNOWLEDGED', NOW(), NOW())
        ");
        $insSet->execute([$newDeviceId]);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Database error while creating prototype.']);
        exit;
    }

    logActivity(
        $pdo,
        $currentAdminId,
        $newDeviceId,
        'ADMIN_CREATE_DEVICE',
        "Created prototype '{$deviceCode}' ({$deviceName}, Type: {$deviceType}, Zone: {$zone}) with default settings."
    );

    echo json_encode([
        'success'   => true,
        'message'   => "Prototype {$deviceCode} created.",
        'device_id' => $newDeviceId,
    ]);
    exit;
}

if ($action === 'update_device') {
    $deviceId   = (int)($input['device_id'] ?? 0);
    $deviceName = trim((string)($input['device_name'] ?? ''));
    $deviceType = trim((string)($input['device_type'] ?? ''));
    $zone       = trim((string)($input['zone'] ?? ''));

    if ($deviceType === '') {
        $deviceType = 'ESP32 Climate Node';
    }

    if ($deviceId <= 0 || $deviceName === '' || mb_strlen($deviceName) > 100 || mb_strlen($deviceType) > 100 || $zone === '' || mb_strlen($zone) > 100) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Valid device ID, name, type, and zone (max 100 chars each) are required.']);
        exit;
    }

    $dStmt = $pdo->prepare("SELECT id, device_code FROM devices WHERE id = ? LIMIT 1");
    $dStmt->execute([$deviceId]);
    $existing = $dStmt->fetch();

    if (!$existing) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Prototype not found.']);
        exit;
    }

    $upd = $pdo->prepare("UPDATE devices SET device_name = ?, device_type = ?, zone = ? WHERE id = ?");
    $upd->execute([$deviceName, $deviceType, $zone, $deviceId]);

    logActivity(
        $pdo,
        $currentAdminId,
        $deviceId,
        'ADMIN_UPDATE_DEVICE',
        "Updated prototype '{$existing['device_code']}': name='{$deviceName}', type='{$deviceType}', zone='{$zone}'."
    );

    echo json_encode([
        'success' => true,
        'message' => "Prototype {$existing['device_code']} updated.",
    ]);
    exit;
}

if ($action === 'delete_device') {
    $deviceId = (int)($input['device_id'] ?? 0);
    if ($deviceId <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Valid device ID is required.']);
        exit;
    }

    $dStmt = $pdo->prepare("SELECT id, device_code, device_name, zone FROM devices WHERE id = ? LIMIT 1");
    $dStmt->execute([$deviceId]);
    $existing = $dStmt->fetch();

    if (!$existing) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Prototype not found.']);
        exit;
    }

    $del = $pdo->prepare("DELETE FROM devices WHERE id = ?");
    $del->execute([$deviceId]);

    logActivity(
        $pdo,
        $currentAdminId,
        null,
        'ADMIN_DELETE_DEVICE',
        "Deleted prototype '{$existing['device_code']}' ({$existing['device_name']}, Zone: {$existing['zone']}, ID #{$deviceId})."
    );

    echo json_encode([
        'success' => true,
        'message' => "Prototype {$existing['device_code']} deleted.",
    ]);
    exit;
}

http_response_code(400);
echo json_encode(['success' => false, 'error' => 'Unknown admin action.']);
