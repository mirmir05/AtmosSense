<?php
/**
 * AtmosSense — Alerts & Alert Rules Management API
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';

requireAuth();

$userId = (int)$_SESSION['user_id'];
$role   = (string)$_SESSION['role'];

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $deviceId = isset($_GET['device_id']) ? (int)$_GET['device_id'] : 0;

    if ($deviceId > 0) {
        verifyDeviceAccess($pdo, $userId, $role, $deviceId);
        $deviceIds = [$deviceId];
    } else {
        $authDevs = getAuthorizedDevices($pdo, $userId, $role);
        $deviceIds = array_map(static fn($d) => (int)$d['id'], $authDevs);
    }

    if (empty($deviceIds)) {
        echo json_encode([
            'success' => true,
            'kpi'     => ['total_alerts' => 0, 'critical_count' => 0, 'warning_count' => 0, 'resolved_count' => 0],
            'alerts'  => [],
            'rules'   => [],
        ]);
        exit;
    }

    $placeholders = implode(',', array_fill(0, count($deviceIds), '?'));

    // KPI counts
    $kpiStmt = $pdo->prepare("
        SELECT
            COUNT(*) AS total_alerts,
            SUM(CASE WHEN severity = 'Critical' AND status = 'Active' THEN 1 ELSE 0 END) AS critical_count,
            SUM(CASE WHEN severity = 'Warning'  AND status = 'Active' THEN 1 ELSE 0 END) AS warning_count,
            SUM(CASE WHEN status = 'Resolved' THEN 1 ELSE 0 END) AS resolved_count
        FROM system_alerts
        WHERE device_id IN ({$placeholders})
    ");
    $kpiStmt->execute($deviceIds);
    $kpiRow = $kpiStmt->fetch() ?: [];

    // Alerts list
    $alertsStmt = $pdo->prepare("
        SELECT sa.*, d.device_code, d.device_name, d.zone
        FROM system_alerts sa
        INNER JOIN devices d ON d.id = sa.device_id
        WHERE sa.device_id IN ({$placeholders})
        ORDER BY sa.created_at DESC, sa.id DESC
        LIMIT 50
    ");
    $alertsStmt->execute($deviceIds);
    $alerts = $alertsStmt->fetchAll();

    // Alert rules list
    $rulesStmt = $pdo->prepare("
        SELECT ar.*, d.device_code, d.device_name, d.zone
        FROM alert_rules ar
        INNER JOIN devices d ON d.id = ar.device_id
        WHERE ar.device_id IN ({$placeholders})
        ORDER BY ar.id DESC
    ");
    $rulesStmt->execute($deviceIds);
    $rules = $rulesStmt->fetchAll();

    echo json_encode([
        'success' => true,
        'kpi'     => [
            'total_alerts'   => (int)($kpiRow['total_alerts'] ?? 0),
            'critical_count' => (int)($kpiRow['critical_count'] ?? 0),
            'warning_count'  => (int)($kpiRow['warning_count'] ?? 0),
            'resolved_count' => (int)($kpiRow['resolved_count'] ?? 0),
        ],
        'alerts'  => $alerts,
        'rules'   => $rules,
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method Not Allowed.']);
    exit;
}

$rawBody = file_get_contents('php://input');
$jsonInput = is_string($rawBody) && trim($rawBody) !== '' ? (json_decode($rawBody, true) ?: []) : [];
$input = array_merge($_POST, $jsonInput);

$action = trim((string)($input['action'] ?? ''));

if ($action === 'create_rule') {
    $deviceId  = (int)($input['device_id'] ?? 0);
    $ruleName  = trim((string)($input['rule_name'] ?? ''));
    $metric    = trim((string)($input['metric'] ?? ''));
    $operator  = trim((string)($input['operator'] ?? ''));
    $threshold = trim((string)($input['threshold_value'] ?? ''));
    $severity  = trim((string)($input['severity'] ?? 'Warning'));

    verifyDeviceAccess($pdo, $userId, $role, $deviceId);

    if ($ruleName === '' || $threshold === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Rule name and threshold value are required.']);
        exit;
    }
    if (!in_array($metric, ['temperature', 'humidity', 'water_level'], true)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid metric.']);
        exit;
    }
    if (!in_array($operator, ['>', '<', '='], true)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid operator.']);
        exit;
    }
    if (!in_array($severity, ['Info', 'Warning', 'Critical'], true)) {
        $severity = 'Warning';
    }

    $ins = $pdo->prepare("
        INSERT INTO alert_rules (device_id, rule_name, metric, operator, threshold_value, severity, is_active, created_at)
        VALUES (:did, :name, :metric, :op, :val, :sev, 1, NOW())
    ");
    $ins->execute([
        ':did'    => $deviceId,
        ':name'   => $ruleName,
        ':metric' => $metric,
        ':op'     => $operator,
        ':val'    => $threshold,
        ':sev'    => $severity,
    ]);

    logActivity($pdo, $userId, $deviceId, 'CREATE_ALERT_RULE', "Created rule '{$ruleName}' ({$metric} {$operator} {$threshold}, {$severity}).");

    echo json_encode(['success' => true, 'message' => 'Alert rule created.']);
    exit;
}

if ($action === 'toggle_rule') {
    $ruleId = (int)($input['rule_id'] ?? 0);
    $rStmt = $pdo->prepare("SELECT id, device_id, rule_name, is_active FROM alert_rules WHERE id = ? LIMIT 1");
    $rStmt->execute([$ruleId]);
    $rule = $rStmt->fetch();

    if (!$rule) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Alert rule not found.']);
        exit;
    }

    verifyDeviceAccess($pdo, $userId, $role, (int)$rule['device_id']);

    $newState = ((int)$rule['is_active'] === 1) ? 0 : 1;
    $upd = $pdo->prepare("UPDATE alert_rules SET is_active = ? WHERE id = ?");
    $upd->execute([$newState, $ruleId]);

    logActivity($pdo, $userId, (int)$rule['device_id'], 'TOGGLE_ALERT_RULE', "Toggled rule '{$rule['rule_name']}' active={$newState}.");

    echo json_encode(['success' => true, 'is_active' => $newState]);
    exit;
}

if ($action === 'delete_rule') {
    $ruleId = (int)($input['rule_id'] ?? 0);
    $rStmt = $pdo->prepare("SELECT id, device_id, rule_name FROM alert_rules WHERE id = ? LIMIT 1");
    $rStmt->execute([$ruleId]);
    $rule = $rStmt->fetch();

    if (!$rule) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Alert rule not found.']);
        exit;
    }

    verifyDeviceAccess($pdo, $userId, $role, (int)$rule['device_id']);

    $del = $pdo->prepare("DELETE FROM alert_rules WHERE id = ?");
    $del->execute([$ruleId]);

    logActivity($pdo, $userId, (int)$rule['device_id'], 'DELETE_ALERT_RULE', "Deleted rule '{$rule['rule_name']}'.");

    echo json_encode(['success' => true, 'message' => 'Alert rule deleted.']);
    exit;
}

if ($action === 'update_alert_status') {
    $alertId = (int)($input['alert_id'] ?? 0);
    $status  = trim((string)($input['status'] ?? 'Resolved'));

    if (!in_array($status, ['Active', 'Resolved', 'Archived'], true)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid status.']);
        exit;
    }

    $aStmt = $pdo->prepare("SELECT id, device_id, alert_title FROM system_alerts WHERE id = ? LIMIT 1");
    $aStmt->execute([$alertId]);
    $alert = $aStmt->fetch();

    if (!$alert) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Alert not found.']);
        exit;
    }

    verifyDeviceAccess($pdo, $userId, $role, (int)$alert['device_id']);

    $upd = $pdo->prepare("UPDATE system_alerts SET status = ? WHERE id = ?");
    $upd->execute([$status, $alertId]);

    logActivity($pdo, $userId, (int)$alert['device_id'], 'UPDATE_ALERT_STATUS', "Marked alert '{$alert['alert_title']}' as {$status}.");

    echo json_encode(['success' => true, 'message' => "Alert marked {$status}."]);
    exit;
}

http_response_code(400);
echo json_encode(['success' => false, 'error' => 'Unknown action.']);
