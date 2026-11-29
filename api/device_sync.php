<?php
/**
 * AtmosSense — Two-Way ESP32 Hardware Telemetry & Threshold Sync Endpoint
 *
 * Accepts POST (application/json or form data) from ESP32 nodes (e.g., ATMOS-01)
 * or the browser-based Hardware Sync Simulator.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'error'   => 'Method Not Allowed. Use POST to sync ESP32 telemetry.',
    ]);
    exit;
}

$isBrowserSession = isLoggedIn();

// When called directly by hardware (without an authenticated browser session),
// enforce X-Device-Key HTTP header authentication against DEVICE_API_KEY.
if (!$isBrowserSession && defined('DEVICE_API_KEY') && trim((string)DEVICE_API_KEY) !== '') {
    $expectedKey = trim((string)DEVICE_API_KEY);
    $providedKey = '';

    if (!empty($_SERVER['HTTP_X_DEVICE_KEY'])) {
        $providedKey = trim((string)$_SERVER['HTTP_X_DEVICE_KEY']);
    } elseif (function_exists('getallheaders')) {
        foreach (getallheaders() as $hName => $hVal) {
            if (strcasecmp((string)$hName, 'X-Device-Key') === 0) {
                $providedKey = trim((string)$hVal);
                break;
            }
        }
    }

    if ($providedKey === '' || !hash_equals($expectedKey, $providedKey)) {
        logActivity(
            $pdo,
            null,
            null,
            'UNAUTHORIZED_DEVICE_SYNC',
            'Rejected unauthenticated ESP32 sync request: missing or invalid X-Device-Key header.'
        );
        http_response_code(401);
        echo json_encode([
            'success' => false,
            'error'   => 'HTTP 401 Unauthorized: Missing or invalid X-Device-Key header.',
            'code'    => 401,
        ]);
        exit;
    }
}

// Parse JSON body or standard POST form data
$rawBody = file_get_contents('php://input');
$jsonInput = [];
if (is_string($rawBody) && trim($rawBody) !== '') {
    $decoded = json_decode($rawBody, true);
    if (is_array($decoded)) {
        $jsonInput = $decoded;
    }
}
$input = array_merge($_POST, $jsonInput);

$deviceCode = trim((string)($input['device_code'] ?? ''));
$deviceId   = isset($input['device_id']) ? (int)$input['device_id'] : 0;

if ($deviceCode === '' && $deviceId <= 0) {
    $deviceCode = 'ATMOS-01';
}

// Lookup device using PDO prepared statement
if ($deviceId > 0) {
    $devStmt = $pdo->prepare("SELECT * FROM devices WHERE id = :id LIMIT 1");
    $devStmt->execute([':id' => $deviceId]);
} else {
    $devStmt = $pdo->prepare("SELECT * FROM devices WHERE device_code = :code LIMIT 1");
    $devStmt->execute([':code' => $deviceCode]);
}
$device = $devStmt->fetch();

if (!$device) {
    http_response_code(404);
    echo json_encode([
        'success' => false,
        'error'   => 'Unknown climate node device_code or device_id.',
    ]);
    exit;
}

$deviceId   = (int)$device['id'];
$deviceCode = (string)$device['device_code'];

// If invoked from an authenticated browser session, enforce device access isolation
if ($isBrowserSession) {
    verifyDeviceAccess($pdo, (int)$_SESSION['user_id'], (string)$_SESSION['role'], $deviceId);
}

// Fetch current device_settings for threshold evaluation & response
$setStmt = $pdo->prepare("SELECT * FROM device_settings WHERE device_id = :id LIMIT 1");
$setStmt->execute([':id' => $deviceId]);
$settings = $setStmt->fetch();

if (!$settings) {
    $pdo->prepare("
        INSERT INTO device_settings (device_id, temp_threshold, humidity_min, humidity_max, max_mist_seconds, ack_status, acknowledged_at)
        VALUES (:id, 30.0, 50.0, 75.0, 180, 'ACKNOWLEDGED', NOW())
    ")->execute([':id' => $deviceId]);
    $setStmt->execute([':id' => $deviceId]);
    $settings = $setStmt->fetch();
}

$tempThreshold = (float)$settings['temp_threshold'];
$humidityMin   = (float)$settings['humidity_min'];
$humidityMax   = (float)$settings['humidity_max'];
$controlMode   = $settings['control_mode'] ?? 'AUTO';
$manualFan     = $settings['manual_fan'] ?? 'OFF';
$manualMist    = $settings['manual_mist'] ?? 'OFF';

// Gate simulated random readings strictly to authenticated sessions explicitly passing simulate=true
$rawSimulate     = $input['simulate'] ?? false;
$allowSimulation = $isBrowserSession && (
    $rawSimulate === true
    || $rawSimulate === 1
    || $rawSimulate === '1'
    || (is_string($rawSimulate) && strtolower(trim($rawSimulate)) === 'true')
);

// Safely parse and validate sensor readings
$missingSensorFault = false;
$sensorFaultReason  = null;
$rawTemp            = $input['temperature'] ?? null;
$rawHum             = $input['humidity'] ?? null;

$tempMissingOrNonNumeric = ($rawTemp === null || $rawTemp === '' || !is_numeric($rawTemp));
$humMissingOrNonNumeric  = ($rawHum === null || $rawHum === '' || !is_numeric($rawHum));

if (!$allowSimulation && ($tempMissingOrNonNumeric || $humMissingOrNonNumeric)) {
    // Real missing/corrupted DHT22 sensor payload -> log FAULT without inventing readings
    $missingSensorFault = true;
    $sensorFaultReason  = 'MISSING_DHT22_DATA';
    $temperature        = $tempMissingOrNonNumeric ? 0.0 : round((float)$rawTemp, 1);
    $humidity           = $humMissingOrNonNumeric ? 0.0 : round((float)$rawHum, 1);
    $heatIndex          = 0.0;
} else {
    if ($allowSimulation && ($rawTemp === null || $rawTemp === '')) {
        $lastLogStmt = $pdo->prepare("SELECT temperature, humidity FROM sensor_logs WHERE device_id = :id ORDER BY id DESC LIMIT 1");
        $lastLogStmt->execute([':id' => $deviceId]);
        $lastLog      = $lastLogStmt->fetch();
        $fallbackTemp = $lastLog ? (float)$lastLog['temperature'] : 28.5;
        $temperature  = round($fallbackTemp + (mt_rand(-6, 8) / 10), 1);
    } elseif (!is_numeric($rawTemp) || (float)$rawTemp < -40.0 || (float)$rawTemp > 85.0) {
        $temperature       = 0.0;
        $sensorFaultReason = 'INVALID_DHT22_TEMP';
    } else {
        $temperature = round((float)$rawTemp, 1);
    }

    if ($allowSimulation && ($rawHum === null || $rawHum === '')) {
        if (!isset($lastLog)) {
            $lastLogStmt = $pdo->prepare("SELECT temperature, humidity FROM sensor_logs WHERE device_id = :id ORDER BY id DESC LIMIT 1");
            $lastLogStmt->execute([':id' => $deviceId]);
            $lastLog = $lastLogStmt->fetch();
        }
        $fallbackHum = $lastLog ? (float)$lastLog['humidity'] : 60.0;
        $humidity    = round(max(30.0, min(95.0, $fallbackHum + (mt_rand(-15, 15) / 10))), 1);
    } elseif (!is_numeric($rawHum) || (float)$rawHum < 0.0 || (float)$rawHum > 100.0) {
        $humidity          = 0.0;
        $sensorFaultReason = $sensorFaultReason ? ($sensorFaultReason . ' & HUMIDITY') : 'INVALID_DHT22_HUMIDITY';
    } else {
        $humidity = round((float)$rawHum, 1);
    }

    $heatIndex = ($sensorFaultReason === null) ? calculateHeatIndex($temperature, $humidity) : 0.0;
}

// Sanitize water_level ENUM('OK','LOW')
$waterLevel = strtoupper(trim((string)($input['water_level'] ?? 'OK')));
if (!in_array($waterLevel, ['OK', 'LOW'], true)) {
    $waterLevel = 'OK';
}

// Determine or sanitize fan_status, mist_status, system_state, fault_reason
$fanStatus = isset($input['fan_status']) ? strtoupper(trim((string)$input['fan_status'])) : '';
if (!in_array($fanStatus, ['ON', 'OFF'], true)) {
    if ($controlMode === 'MANUAL') {
        $fanStatus = (!$missingSensorFault && $sensorFaultReason === null) ? $manualFan : 'OFF';
    } else {
        $fanStatus = (!$missingSensorFault && $sensorFaultReason === null && $temperature > $tempThreshold) ? 'ON' : 'OFF';
    }
}

$mistStatus = isset($input['mist_status']) ? strtoupper(trim((string)$input['mist_status'])) : '';
if (!in_array($mistStatus, ['ON', 'OFF'], true)) {
    if ($controlMode === 'MANUAL') {
        $mistStatus = (!$missingSensorFault && $sensorFaultReason === null && $waterLevel === 'OK') ? $manualMist : 'OFF';
    } else {
        $mistStatus = (!$missingSensorFault && $sensorFaultReason === null && $humidity < $humidityMin && $waterLevel === 'OK') ? 'ON' : 'OFF';
    }
}

$faultReason = isset($input['fault_reason']) && trim((string)$input['fault_reason']) !== ''
    ? substr(trim((string)$input['fault_reason']), 0, 100)
    : $sensorFaultReason;

// Hardware & sensor protection rules: Missing DHT22 data or LOW water forces FAULT & disables mist maker
if ($missingSensorFault) {
    $mistStatus  = 'OFF';
    $systemState = 'FAULT';
    $faultReason = 'MISSING_DHT22_DATA';
} elseif ($waterLevel === 'LOW') {
    $mistStatus  = 'OFF';
    $systemState = 'FAULT';
    $faultReason = $faultReason ?: 'LOW WATER';
} elseif ($sensorFaultReason !== null) {
    $mistStatus  = 'OFF';
    $systemState = 'FAULT';
} else {
    $reqState = isset($input['system_state']) ? strtoupper(trim((string)$input['system_state'])) : '';
    if (in_array($reqState, ['IDLE', 'ACTIVE', 'FAULT'], true)) {
        $systemState = $reqState;
    } else {
        $systemState = ($fanStatus === 'ON' || $mistStatus === 'ON') ? 'ACTIVE' : 'IDLE';
    }
}

// 1. Update devices.last_seen = NOW()
$updDev = $pdo->prepare("UPDATE devices SET last_seen = NOW() WHERE id = :id");
$updDev->execute([':id' => $deviceId]);

// 2. Insert new telemetry row into sensor_logs
$insLog = $pdo->prepare("
    INSERT INTO sensor_logs (
        device_id, temperature, humidity, heat_index,
        water_level, fan_status, mist_status, system_state, fault_reason, created_at
    ) VALUES (
        :device_id, :temperature, :humidity, :heat_index,
        :water_level, :fan_status, :mist_status, :system_state, :fault_reason, NOW()
    )
");
$insLog->execute([
    ':device_id'    => $deviceId,
    ':temperature'  => $temperature,
    ':humidity'     => $humidity,
    ':heat_index'   => $heatIndex,
    ':water_level'  => $waterLevel,
    ':fan_status'   => $fanStatus,
    ':mist_status'  => $mistStatus,
    ':system_state' => $systemState,
    ':fault_reason' => $faultReason,
]);
$newLogId = (int)$pdo->lastInsertId();

/**
 * Insert an Active system alert only if no Active alert with the same title
 * was recorded for this device within the past 60 seconds.
 */
function insertActiveAlertWithCooldown(PDO $pdo, int $deviceId, string $title, string $details, string $severity): void
{
    $dupStmt = $pdo->prepare("
        SELECT id FROM system_alerts
        WHERE device_id = :did AND alert_title = :title AND status = 'Active'
          AND created_at >= DATE_SUB(NOW(), INTERVAL 60 SECOND)
        LIMIT 1
    ");
    $dupStmt->execute([':did' => $deviceId, ':title' => $title]);

    if (!$dupStmt->fetchColumn()) {
        $insAlert = $pdo->prepare("
            INSERT INTO system_alerts (device_id, alert_title, alert_details, severity, status, created_at)
            VALUES (:did, :title, :details, :severity, 'Active', NOW())
        ");
        $insAlert->execute([
            ':did'      => $deviceId,
            ':title'    => $title,
            ':details'  => $details,
            ':severity' => $severity,
        ]);
    }
}

// 3. Evaluate alert_rules & fault states and trigger system_alerts when matched
$triggeredAlerts = [];
$rulesStmt = $pdo->prepare("SELECT * FROM alert_rules WHERE device_id = :id AND is_active = 1");
$rulesStmt->execute([':id' => $deviceId]);
$rules = $rulesStmt->fetchAll();

foreach ($rules as $rule) {
    $metric    = $rule['metric'];
    $operator  = $rule['operator'];
    $threshold = trim((string)$rule['threshold_value']);
    $matched   = false;
    $actualStr = '';

    // Avoid false temperature/humidity rule triggers when DHT22 sensor data is missing
    if ($missingSensorFault && in_array($metric, ['temperature', 'humidity'], true)) {
        continue;
    }

    if ($metric === 'temperature') {
        $tVal = (float)$threshold;
        $actualStr = "{$temperature}°C (limit {$operator} {$tVal}°C, Heat Index {$heatIndex}°C)";
        if ($operator === '>' && $temperature > $tVal) $matched = true;
        if ($operator === '<' && $temperature < $tVal) $matched = true;
        if ($operator === '=' && abs($temperature - $tVal) < 0.05) $matched = true;
    } elseif ($metric === 'humidity') {
        $hVal = (float)$threshold;
        $actualStr = "{$humidity}% RH (limit {$operator} {$hVal}% RH)";
        if ($operator === '>' && $humidity > $hVal) $matched = true;
        if ($operator === '<' && $humidity < $hVal) $matched = true;
        if ($operator === '=' && abs($humidity - $hVal) < 0.05) $matched = true;
    } elseif ($metric === 'water_level') {
        $wVal = strtoupper($threshold);
        $actualStr = "Water Level = {$waterLevel}";
        if ($operator === '=' && $waterLevel === $wVal) $matched = true;
    }

    if ($matched) {
        $alertTitle   = $rule['rule_name'];
        $alertDetails = "Node {$deviceCode} ({$device['device_name']}) triggered '{$rule['rule_name']}': {$actualStr}. State: {$systemState}.";
        $severity     = $rule['severity'];

        insertActiveAlertWithCooldown($pdo, $deviceId, $alertTitle, $alertDetails, $severity);

        $triggeredAlerts[] = [
            'title'    => $alertTitle,
            'severity' => $severity,
            'details'  => $alertDetails,
        ];
    }
}

// Trigger Critical alert for MISSING_DHT22_DATA or unhandled FAULT state (with 60s cooldown)
if ($missingSensorFault) {
    $faultTitle   = 'Hardware Fault: MISSING_DHT22_DATA';
    $faultDetails = "Node {$deviceCode} ({$device['device_name']}) reported missing or non-numeric DHT22 temperature/humidity data. Mist maker disabled and system entered FAULT state.";
    insertActiveAlertWithCooldown($pdo, $deviceId, $faultTitle, $faultDetails, 'Critical');
    $triggeredAlerts[] = [
        'title'    => $faultTitle,
        'severity' => 'Critical',
        'details'  => $faultDetails,
    ];
} elseif ($systemState === 'FAULT' && empty($triggeredAlerts)) {
    $faultTitle   = 'Hardware Fault: ' . ($faultReason ?: 'System Fault');
    $faultDetails = "Node {$deviceCode} entered FAULT state ({$faultReason}). Temp: {$temperature}°C, RH: {$humidity}%, Water: {$waterLevel}.";
    insertActiveAlertWithCooldown($pdo, $deviceId, $faultTitle, $faultDetails, 'Critical');
    $triggeredAlerts[] = [
        'title'    => $faultTitle,
        'severity' => 'Critical',
        'details'  => $faultDetails,
    ];
}

// 4. Two-Way Hardware Sync Acknowledgment: Flip ack_status = 'ACKNOWLEDGED' when settings_ack == 1
$settingsAck = isset($input['settings_ack']) ? (int)$input['settings_ack'] : 0;
$ackFlipped  = false;

if ($settingsAck === 1) {
    $ackUpd = $pdo->prepare("
        UPDATE device_settings
        SET ack_status = 'ACKNOWLEDGED',
            acknowledged_at = NOW()
        WHERE device_id = :id
    ");
    $ackUpd->execute([':id' => $deviceId]);
    $ackFlipped = true;

    logActivity(
        $pdo,
        isLoggedIn() ? (int)$_SESSION['user_id'] : null,
        $deviceId,
        'HARDWARE_SETTINGS_ACK',
        "ESP32 node {$deviceCode} synced telemetry (Temp: {$temperature}°C, RH: {$humidity}%, HI: {$heatIndex}°C) with settings_ack=1 -> ACKNOWLEDGED."
    );
}

// Reload fresh device_settings
$setStmt->execute([':id' => $deviceId]);
$freshSettings = $setStmt->fetch();

echo json_encode([
    'success'          => true,
    'message'          => "Telemetry synced for {$deviceCode}" . ($ackFlipped ? ' (Settings ACKNOWLEDGED by ESP32)' : ''),
    'device_id'        => $deviceId,
    'device_code'      => $deviceCode,
    'device_name'      => $device['device_name'],
    'zone'             => $device['zone'],
    'log_id'           => $newLogId,
    'telemetry'        => [
        'temperature'  => (float)$temperature,
        'humidity'     => (float)$humidity,
        'heat_index'   => (float)$heatIndex,
        'water_level'  => $waterLevel,
        'fan_status'   => $fanStatus,
        'mist_status'  => $mistStatus,
        'system_state' => $systemState,
        'fault_reason' => $faultReason,
        'synced_at'    => date('Y-m-d H:i:s'),
    ],
    'device_settings'  => [
        'temp_threshold'   => (float)$freshSettings['temp_threshold'],
        'humidity_min'     => (float)$freshSettings['humidity_min'],
        'humidity_max'     => (float)$freshSettings['humidity_max'],
        'max_mist_seconds' => (int)$freshSettings['max_mist_seconds'],
        'control_mode'     => $freshSettings['control_mode'] ?? 'AUTO',
        'manual_fan'       => $freshSettings['manual_fan'] ?? 'OFF',
        'manual_mist'      => $freshSettings['manual_mist'] ?? 'OFF',
        'ack_status'       => $freshSettings['ack_status'],
        'updated_at'       => $freshSettings['updated_at'],
        'acknowledged_at'  => $freshSettings['acknowledged_at'],
    ],
    'triggered_alerts' => $triggeredAlerts,
]);
