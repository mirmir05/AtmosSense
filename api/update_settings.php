<?php
/**
 * AtmosSense — Update Device Climate Thresholds API
 *
 * Validates threshold inputs, enforces verifyDeviceAccess(),
 * updates device_settings with ack_status = 'PENDING' until ESP32 acknowledges via api/device_sync.php,
 * and records the operator action in activity_logs.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';

requireAuth();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'error'   => 'Method Not Allowed. Use POST.',
    ]);
    exit;
}

$rawBody = file_get_contents('php://input');
$jsonInput = [];
if (is_string($rawBody) && trim($rawBody) !== '') {
    $decoded = json_decode($rawBody, true);
    if (is_array($decoded)) {
        $jsonInput = $decoded;
    }
}
$input = array_merge($_POST, $jsonInput);

$userId   = (int)$_SESSION['user_id'];
$username = (string)$_SESSION['username'];
$role     = (string)$_SESSION['role'];
$deviceId = isset($input['device_id']) ? (int)$input['device_id'] : 0;

// Enforce Data Isolation (HTTP 403 + Audit Log on unauthorized access)
verifyDeviceAccess($pdo, $userId, $role, $deviceId);

// Fetch device info and existing settings row
$devStmt = $pdo->prepare("SELECT device_code, device_name FROM devices WHERE id = :id LIMIT 1");
$devStmt->execute([':id' => $deviceId]);
$device = $devStmt->fetch();
$deviceCode = $device ? $device['device_code'] : "Device #{$deviceId}";

$existStmt = $pdo->prepare("SELECT * FROM device_settings WHERE device_id = :id LIMIT 1");
$existStmt->execute([':id' => $deviceId]);
$existing = $existStmt->fetch();

/**
 * Format device_settings row for JSON response.
 */
function formatSettingsResponse(array $fresh): array
{
    return [
        'device_id'        => (int)$fresh['device_id'],
        'temp_threshold'   => (float)$fresh['temp_threshold'],
        'humidity_min'     => (float)$fresh['humidity_min'],
        'humidity_max'     => (float)$fresh['humidity_max'],
        'max_mist_seconds' => (int)$fresh['max_mist_seconds'],
        'control_mode'     => $fresh['control_mode'] ?? 'AUTO',
        'manual_fan'       => $fresh['manual_fan'] ?? 'OFF',
        'manual_mist'      => $fresh['manual_mist'] ?? 'OFF',
        'ack_status'       => $fresh['ack_status'],
        'updated_at'       => $fresh['updated_at'],
        'acknowledged_at'  => $fresh['acknowledged_at'],
    ];
}

// Validate optional AUTO / MANUAL override fields (preserve existing values when omitted)
$controlMode = isset($input['control_mode'])
    ? strtoupper(trim((string)$input['control_mode']))
    : (string)($existing['control_mode'] ?? 'AUTO');
$manualFan = isset($input['manual_fan'])
    ? strtoupper(trim((string)$input['manual_fan']))
    : (string)($existing['manual_fan'] ?? 'OFF');
$manualMist = isset($input['manual_mist'])
    ? strtoupper(trim((string)$input['manual_mist']))
    : (string)($existing['manual_mist'] ?? 'OFF');

if (!in_array($controlMode, ['AUTO', 'MANUAL'], true)) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error'   => 'Control mode must be either AUTO or MANUAL.',
    ]);
    exit;
}

if (!in_array($manualFan, ['ON', 'OFF'], true) || !in_array($manualMist, ['ON', 'OFF'], true)) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error'   => 'Manual actuator states must be ON or OFF.',
    ]);
    exit;
}

$action = trim((string)($input['action'] ?? ''));

if ($action === 'update_control_mode') {
    if ($existing) {
        $updModeStmt = $pdo->prepare("
            UPDATE device_settings
            SET control_mode = :cm,
                manual_fan   = :mf,
                manual_mist  = :mm,
                ack_status   = 'PENDING',
                updated_at   = NOW()
            WHERE device_id  = :id
        ");
        $updModeStmt->execute([
            ':cm' => $controlMode,
            ':mf' => $manualFan,
            ':mm' => $manualMist,
            ':id' => $deviceId,
        ]);
    } else {
        $insModeStmt = $pdo->prepare("
            INSERT INTO device_settings (
                device_id, temp_threshold, humidity_min, humidity_max, max_mist_seconds,
                control_mode, manual_fan, manual_mist, ack_status, updated_at
            ) VALUES (
                :id, 30.0, 50.0, 75.0, 180, :cm, :mf, :mm, 'PENDING', NOW()
            )
        ");
        $insModeStmt->execute([
            ':id' => $deviceId,
            ':cm' => $controlMode,
            ':mf' => $manualFan,
            ':mm' => $manualMist,
        ]);
    }

    logActivity(
        $pdo,
        $userId,
        $deviceId,
        'UPDATE_CONTROL_MODE',
        "Actuator control updated for {$deviceCode}: Mode={$controlMode}, Fan={$manualFan}, Mist={$manualMist} -> Status: PENDING."
    );

    $freshStmt = $pdo->prepare("SELECT * FROM device_settings WHERE device_id = :id LIMIT 1");
    $freshStmt->execute([':id' => $deviceId]);
    $fresh = $freshStmt->fetch();

    echo json_encode([
        'success'     => true,
        'message'     => "Actuator control updated for {$deviceCode} (Mode: {$controlMode}, Status: PENDING ESP32 ACK).",
        'device_id'   => $deviceId,
        'device_code' => $deviceCode,
        'settings'    => formatSettingsResponse($fresh),
    ]);
    exit;
}

$tempThreshold  = isset($input['temp_threshold']) && is_numeric($input['temp_threshold']) ? round((float)$input['temp_threshold'], 1) : null;
$humidityMin    = isset($input['humidity_min']) && is_numeric($input['humidity_min']) ? round((float)$input['humidity_min'], 1) : null;
$humidityMax    = isset($input['humidity_max']) && is_numeric($input['humidity_max']) ? round((float)$input['humidity_max'], 1) : null;
$maxMistSeconds = isset($input['max_mist_seconds']) && is_numeric($input['max_mist_seconds']) ? (int)$input['max_mist_seconds'] : null;

// Validation rules
if ($tempThreshold === null || $humidityMin === null || $humidityMax === null || $maxMistSeconds === null) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error'   => 'All threshold fields (Temperature, Humidity Min/Max, Max Mist Duration) are required.',
    ]);
    exit;
}

if ($tempThreshold < 15.0 || $tempThreshold > 50.0) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error'   => 'Temperature threshold must be between 15.0°C and 50.0°C.',
    ]);
    exit;
}

if ($humidityMin < 20.0 || $humidityMin > 90.0 || $humidityMax < 25.0 || $humidityMax > 95.0) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error'   => 'Humidity thresholds must be within 20.0%–95.0% RH.',
    ]);
    exit;
}

if ($humidityMin >= $humidityMax) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error'   => 'Minimum humidity must be strictly lower than maximum humidity.',
    ]);
    exit;
}

if ($maxMistSeconds < 10 || $maxMistSeconds > 600) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error'   => 'Max mist duration must be between 10 and 600 seconds.',
    ]);
    exit;
}

// Upsert device_settings and set ack_status = 'PENDING'
if ($existing) {
    $updStmt = $pdo->prepare("
        UPDATE device_settings
        SET temp_threshold   = :temp,
            humidity_min     = :hmin,
            humidity_max     = :hmax,
            max_mist_seconds = :mist,
            control_mode     = :cm,
            manual_fan       = :mf,
            manual_mist      = :mm,
            ack_status       = 'PENDING',
            updated_at       = NOW()
        WHERE device_id      = :id
    ");
    $updStmt->execute([
        ':temp' => $tempThreshold,
        ':hmin' => $humidityMin,
        ':hmax' => $humidityMax,
        ':mist' => $maxMistSeconds,
        ':cm'   => $controlMode,
        ':mf'   => $manualFan,
        ':mm'   => $manualMist,
        ':id'   => $deviceId,
    ]);
} else {
    $insStmt = $pdo->prepare("
        INSERT INTO device_settings (
            device_id, temp_threshold, humidity_min, humidity_max, max_mist_seconds,
            control_mode, manual_fan, manual_mist, ack_status, updated_at
        ) VALUES (
            :id, :temp, :hmin, :hmax, :mist, :cm, :mf, :mm, 'PENDING', NOW()
        )
    ");
    $insStmt->execute([
        ':id'   => $deviceId,
        ':temp' => $tempThreshold,
        ':hmin' => $humidityMin,
        ':hmax' => $humidityMax,
        ':mist' => $maxMistSeconds,
        ':cm'   => $controlMode,
        ':mf'   => $manualFan,
        ':mm'   => $manualMist,
    ]);
}

// Keep alert_rules in sync with the updated temperature and humidity thresholds
$pdo->prepare("
    UPDATE alert_rules SET threshold_value = :val
    WHERE device_id = :id AND metric = 'temperature' AND operator = '>'
")->execute([':val' => (string)$tempThreshold, ':id' => $deviceId]);

$pdo->prepare("
    UPDATE alert_rules SET threshold_value = :val
    WHERE device_id = :id AND metric = 'humidity' AND operator = '<'
")->execute([':val' => (string)$humidityMin, ':id' => $deviceId]);

// Record in activity_logs
$details = sprintf(
    "Operator '%s' updated %s thresholds: Temp <= %.1f°C, RH %.1f%%–%.1f%%, Max Mist %ds. Sync status set to PENDING.",
    $username,
    $deviceCode,
    $tempThreshold,
    $humidityMin,
    $humidityMax,
    $maxMistSeconds
);
logActivity($pdo, $userId, $deviceId, 'UPDATE_THRESHOLDS', $details);

// Fetch updated settings row
$freshStmt = $pdo->prepare("SELECT * FROM device_settings WHERE device_id = :id LIMIT 1");
$freshStmt->execute([':id' => $deviceId]);
$fresh = $freshStmt->fetch();

echo json_encode([
    'success'     => true,
    'message'     => "Thresholds queued for {$deviceCode} (Status: PENDING ESP32 ACK).",
    'device_id'   => $deviceId,
    'device_code' => $deviceCode,
    'settings'    => formatSettingsResponse($fresh),
]);
