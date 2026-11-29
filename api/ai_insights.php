<?php
/**
 * AtmosSense — Phase 3+: Gemini AI Climate Diagnostics Endpoint
 *
 * 1. Enforces requireAuth() & verifyDeviceAccess() (or requireAdmin() for scope='all')
 * 2. Computes all numerical statistics in SQL/PHP first (single-device or fleet-wide)
 * 3. Caches insights in $_SESSION['ai_cache'] unless force_refresh = 1
 * 4. Calls Google Gemini REST API (generateContent) or returns a clean data-driven fallback
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';

requireAuth();

$userId = (int)$_SESSION['user_id'];
$role   = (string)$_SESSION['role'];

// Accept parameters from GET or POST
$rawBody   = file_get_contents('php://input');
$jsonInput = is_string($rawBody) && trim($rawBody) !== '' ? (json_decode($rawBody, true) ?: []) : [];
$input     = array_merge($_GET, $_POST, $jsonInput);

$rawDeviceId  = trim((string)($input['device_id'] ?? '0'));
$scope        = trim((string)($input['scope'] ?? 'device'));
$timeframe    = trim((string)($input['timeframe'] ?? 'last_20'));
$forceRefresh = isset($input['force_refresh']) ? (int)$input['force_refresh'] : 0;

if (strtolower($rawDeviceId) === 'all') {
    $scope = 'all';
}
if (!in_array($scope, ['device', 'all'], true)) {
    $scope = 'device';
}
if (!in_array($timeframe, ['last_20', '24h', '7d'], true)) {
    $timeframe = 'last_20';
}

// Admin-only gate for System-Wide AI Analysis
if ($scope === 'all') {
    requireAdmin($pdo);
}

$apiKey = defined('GEMINI_API_KEY') ? trim((string)GEMINI_API_KEY) : '';
$model  = defined('GEMINI_MODEL') ? trim((string)GEMINI_MODEL) : 'gemini-3.5-flash-lite';
if ($model === '') {
    $model = 'gemini-3.5-flash-lite';
}

/**
 * Enforce a per-session hourly rate limit on forced AI refreshes.
 */
function isAiRefreshRateLimited(int $limit = 15, int $windowSec = 3600): bool
{
    $now = time();
    $raw = $_SESSION['ai_refresh_timestamps'] ?? [];
    $pruned = [];

    if (is_array($raw)) {
        foreach ($raw as $ts) {
            $tsInt = (int)$ts;
            if ($tsInt > 0 && ($now - $tsInt) < $windowSec) {
                $pruned[] = $tsInt;
            }
        }
    }

    if (count($pruned) >= $limit) {
        $_SESSION['ai_refresh_timestamps'] = $pruned;
        return true;
    }

    $pruned[] = $now;
    $_SESSION['ai_refresh_timestamps'] = $pruned;
    return false;
}

/**
 * Resolve rate-limited forced refresh using session cache if available,
 * or return the deterministic local SQL diagnostic summary.
 */
function buildRateLimitedAiResult(string $cacheKey, string $model, callable $fallbackBuilder): array
{
    $notice = 'Hourly AI refresh limit reached (15/hr) — showing local diagnostic summary.';
    if (isset($_SESSION['ai_cache'][$cacheKey]) && is_array($_SESSION['ai_cache'][$cacheKey])) {
        $cached = $_SESSION['ai_cache'][$cacheKey];
        $cached['status_notice'] = $notice;
        return ['cached' => true, 'ai' => $cached];
    }

    $fallback = $fallbackBuilder();
    return [
        'cached' => false,
        'ai'     => [
            'trend_summary'        => $fallback['trend_summary'],
            'anomaly_explanation'  => $fallback['anomaly_explanation'],
            'recommendation'       => $fallback['recommendation'],
            'suggested_thresholds' => $fallback['suggested_thresholds'],
            'source'               => 'fallback',
            'model'                => $model,
            'status_notice'        => $notice,
            'generated_at'         => date('Y-m-d H:i:s'),
        ],
    ];
}

/**
 * Call Google Gemini REST API (generateContent) with structured JSON instructions,
 * falling back cleanly to pre-computed deterministic diagnostics if unavailable.
 */
function callGeminiDiagnostic(
    string $apiKey,
    string $model,
    string $systemInstruction,
    array $promptPayload,
    array $fallbackData,
    bool $allowSuggestedThresholds
): array {
    $aiResult     = null;
    $aiSource     = 'fallback';
    $statusNotice = null;

    if ($apiKey !== '' && $apiKey !== 'your_gemini_api_key_here') {
        $endpoint = "https://generativelanguage.googleapis.com/v1beta/models/" . rawurlencode($model) . ":generateContent";

        $requestBody = json_encode([
            'contents' => [
                [
                    'role'  => 'user',
                    'parts' => [
                        ['text' => $systemInstruction . "\n\nTelemetry Summary JSON:\n" . json_encode($promptPayload, JSON_UNESCAPED_UNICODE)],
                    ],
                ],
            ],
            'generationConfig' => [
                'temperature'      => 0.2,
                'responseMimeType' => 'application/json',
            ],
        ]);

        if (function_exists('curl_init')) {
            $ch = curl_init($endpoint);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $requestBody,
                CURLOPT_HTTPHEADER     => [
                    'Content-Type: application/json',
                    'x-goog-api-key: ' . $apiKey,
                ],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 12,
                CURLOPT_CONNECTTIMEOUT => 5,
            ]);
            $rawResponse = curl_exec($ch);
            $httpCode    = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($rawResponse !== false && $httpCode >= 200 && $httpCode < 300) {
                $decodedResp = json_decode((string)$rawResponse, true);
                $textContent = $decodedResp['candidates'][0]['content']['parts'][0]['text'] ?? '';
                if ($textContent !== '') {
                    $parsedJson = json_decode($textContent, true);
                    if (is_array($parsedJson) && !empty($parsedJson['trend_summary'])) {
                        $sugClean = null;
                        if ($allowSuggestedThresholds) {
                            $sug = $parsedJson['suggested_thresholds'] ?? $fallbackData['suggested_thresholds'];
                            if (is_array($sug) && isset($sug['temp_threshold'], $sug['humidity_min'], $sug['humidity_max'])) {
                                $sugClean = [
                                    'temp_threshold' => round((float)$sug['temp_threshold'], 1),
                                    'humidity_min'   => round((float)$sug['humidity_min'], 1),
                                    'humidity_max'   => round((float)$sug['humidity_max'], 1),
                                ];
                            } else {
                                $sugClean = $fallbackData['suggested_thresholds'];
                            }
                        }

                        $aiResult = [
                            'trend_summary'        => (string)$parsedJson['trend_summary'],
                            'anomaly_explanation'  => (string)($parsedJson['anomaly_explanation'] ?? $fallbackData['anomaly_explanation']),
                            'recommendation'       => (string)($parsedJson['recommendation'] ?? $fallbackData['recommendation']),
                            'suggested_thresholds' => $sugClean,
                        ];
                        $aiSource = 'gemini';
                    }
                }
                if ($aiResult === null) {
                    $statusNotice = 'AI service temporarily unavailable — showing local diagnostic summary.';
                }
            } elseif ($httpCode === 429) {
                $statusNotice = 'AI service rate limit reached — showing local diagnostic summary.';
            } else {
                $statusNotice = 'AI service temporarily unavailable — showing local diagnostic summary.';
            }
        } else {
            $statusNotice = 'AI service temporarily unavailable — showing local diagnostic summary.';
        }
    } else {
        $statusNotice = 'AI service not configured — showing local diagnostic summary.';
    }

    if ($aiResult === null) {
        $aiResult = $fallbackData;
    }

    return [
        'trend_summary'        => $aiResult['trend_summary'],
        'anomaly_explanation'  => $aiResult['anomaly_explanation'],
        'recommendation'       => $aiResult['recommendation'],
        'suggested_thresholds' => $aiResult['suggested_thresholds'],
        'source'               => $aiSource,
        'model'                => $model,
        'status_notice'        => $statusNotice,
        'generated_at'         => date('Y-m-d H:i:s'),
    ];
}

/**
 * Build deterministic single-device fallback insights.
 */
function buildFallbackInsights(array $device, array $stats, array $latest, float $tempThreshold, float $humidityMin, float $humidityMax): array
{
    $name = $device['device_name'];
    $code = $device['device_code'];

    $trendSummary = sprintf(
        "Across %d readings (%s to %s), %s averaged %.1f°C (range %.1f°C–%.1f°C) with %.1f%% mean RH (range %.1f%%–%.1f%%) and an average Heat Index of %.1f°C.",
        $stats['sample_count'],
        substr((string)$stats['period_start'], 11, 5) ?: 'start',
        substr((string)$stats['period_end'], 11, 5) ?: 'now',
        $name,
        $stats['temp_avg'],
        $stats['temp_min'],
        $stats['temp_max'],
        $stats['humidity_avg'],
        $stats['humidity_min'],
        $stats['humidity_max'],
        $stats['heat_index_avg']
    );

    $anomalies = [];
    if (($latest['fault_reason'] ?? '') === 'MISSING_DHT22_DATA') {
        $anomalies[] = "Latest packet reported MISSING_DHT22_DATA; mist maker relay was locked OFF under fail-safe protection.";
    }
    if ($stats['low_water_count'] > 0 || ($latest['water_level'] ?? 'OK') === 'LOW') {
        $anomalies[] = sprintf(
            "Reservoir float sensor reported LOW water %d time(s), automatically interlocking the 5V ultrasonic mist maker into FAULT state.",
            max(1, $stats['low_water_count'])
        );
    }
    if ($stats['temp_max'] > $tempThreshold) {
        $anomalies[] = sprintf(
            "Peak temperature reached %.1f°C (exceeding the %.1f°C threshold), engaging the 40mm cooling fan for %d cycle(s).",
            $stats['temp_max'],
            $tempThreshold,
            $stats['fan_active_count']
        );
    }
    if ($stats['humidity_min'] < $humidityMin) {
        $anomalies[] = sprintf(
            "Relative humidity dipped to %.1f%% (below %.1f%% floor), activating the mist relay for %d cycle(s).",
            $stats['humidity_min'],
            $humidityMin,
            $stats['mist_active_count']
        );
    }
    $anomalyExplanation = !empty($anomalies)
        ? implode(' ', $anomalies)
        : "No critical thermal excursions or reservoir faults occurred during this window; chamber remained stable.";

    $sugTemp = round(max(24.0, min(35.0, $stats['temp_avg'] + 0.5)), 1);
    $sugHMin = round(max(40.0, min(65.0, $stats['humidity_avg'] - 4.0)), 1);
    $sugHMax = round(max($sugHMin + 10.0, min(85.0, $stats['humidity_avg'] + 12.0)), 1);

    if (($latest['fault_reason'] ?? '') === 'MISSING_DHT22_DATA') {
        $recommendation = "Inspect DHT22 wiring on {$code} before clearing the sensor fault and resuming automated misting.";
    } elseif (($latest['water_level'] ?? 'OK') === 'LOW') {
        $recommendation = "Refill the ultrasonic reservoir on {$code} first, then apply tightened comfort thresholds (Temp <= {$sugTemp}°C, Humidity {$sugHMin}%–{$sugHMax}%) to stabilize Heat Index.";
    } else {
        $recommendation = "Optimize fan and mist relay duty cycles by tuning the thermal trigger to {$sugTemp}°C and narrowing the humidity band to {$sugHMin}%–{$sugHMax}% RH.";
    }

    return [
        'trend_summary'        => $trendSummary,
        'anomaly_explanation'  => $anomalyExplanation,
        'recommendation'       => $recommendation,
        'suggested_thresholds' => [
            'temp_threshold' => $sugTemp,
            'humidity_min'   => $sugHMin,
            'humidity_max'   => $sugHMax,
        ],
    ];
}

/**
 * Build deterministic fleet-wide (System-Wide) fallback insights for Admins.
 */
function buildSystemFallbackInsights(array $fleetLive, array $stats, array $perDevice): array
{
    $totalNodes   = (int)($fleetLive['total_prototypes'] ?? 0);
    $onlineNodes  = (int)($fleetLive['online_devices'] ?? 0);
    $offlineNodes = (int)($fleetLive['offline_devices'] ?? 0);

    $trendSummary = sprintf(
        "Across %d prototypes (%d online, %d offline) and %d fleet readings, system-wide average temperature was %.1f°C (range %.1f°C–%.1f°C) with %.1f%% mean RH and %.1f°C mean Heat Index.",
        $totalNodes,
        $onlineNodes,
        $offlineNodes,
        $stats['sample_count'],
        $stats['temp_avg'],
        $stats['temp_min'],
        $stats['temp_max'],
        $stats['humidity_avg'],
        $stats['heat_index_avg']
    );

    $faultNodes = array_filter($perDevice, static fn($d) => (int)$d['fault_count'] > 0);
    if ($stats['fault_count'] > 0 && !empty($faultNodes)) {
        $faultLabels = array_map(
            static fn($d) => "{$d['device_code']} ({$d['fault_count']} faults)",
            $faultNodes
        );
        $anomalyExplanation = sprintf(
            "Fleet recorded %d total FAULT event(s) and %d LOW water condition(s) concentrated in: %s.",
            $stats['fault_count'],
            $stats['low_water_count'],
            implode(', ', $faultLabels)
        );
    } elseif ($offlineNodes > 0) {
        $anomalyExplanation = "No sensor fault rows in the analyzed window, though {$offlineNodes} prototype(s) currently exceed the " . ATMOS_STALE_SECONDS . "s stale heartbeat threshold.";
    } else {
        $anomalyExplanation = "All prototypes operated within safety bounds with zero reservoir or DHT22 sensor faults.";
    }

    $recommendation = $offlineNodes > 0 || $stats['fault_count'] > 0
        ? "Prioritize inspecting offline or faulted nodes (check ultrasonic reservoir levels and DHT22 connections) before calibrating chamber thresholds individually."
        : "Fleet thermal and humidity envelopes are well-balanced; maintain current per-chamber schedules and review Analytics Cross-Device Comparison for seasonal drift.";

    return [
        'trend_summary'        => $trendSummary,
        'anomaly_explanation'  => $anomalyExplanation,
        'recommendation'       => $recommendation,
        'suggested_thresholds' => null,
    ];
}

if (!isset($_SESSION['ai_cache']) || !is_array($_SESSION['ai_cache'])) {
    $_SESSION['ai_cache'] = [];
}

// ============================================================================
// BRANCH A: ADMIN SYSTEM-WIDE (ALL PROTOTYPES) AI ANALYSIS
// ============================================================================
if ($scope === 'all') {
    $allDevices = $pdo->query("
        SELECT d.*,
               TIMESTAMPDIFF(SECOND, d.last_seen, NOW()) AS seconds_since_seen,
               ds.temp_threshold, ds.humidity_min, ds.humidity_max, ds.max_mist_seconds
        FROM devices d
        LEFT JOIN device_settings ds ON ds.device_id = d.id
        ORDER BY d.device_code ASC
    ")->fetchAll();

    $onlineCount  = 0;
    $offlineCount = 0;
    $fleetDevices = [];

    $latestOneStmt = $pdo->prepare("
        SELECT temperature, humidity, heat_index, water_level, fan_status, mist_status, system_state, fault_reason, created_at
        FROM sensor_logs
        WHERE device_id = :id
        ORDER BY created_at DESC, id DESC
        LIMIT 1
    ");

    foreach ($allDevices as $d) {
        $dId     = (int)$d['id'];
        $secSeen = $d['last_seen'] !== null ? max(0, (int)$d['seconds_since_seen']) : null;
        $isStale = ($secSeen === null || $secSeen > ATMOS_STALE_SECONDS);
        if ($isStale) {
            $offlineCount++;
        } else {
            $onlineCount++;
        }

        $latestOneStmt->execute([':id' => $dId]);
        $dLatest = $latestOneStmt->fetch() ?: null;

        $fleetDevices[] = [
            'id'          => $dId,
            'device_code' => $d['device_code'],
            'device_name' => $d['device_name'],
            'zone'        => $d['zone'],
            'is_stale'    => $isStale,
            'latest'      => $dLatest,
        ];
    }

    $activeFleetAlerts = (int)$pdo->query("SELECT COUNT(*) FROM system_alerts WHERE status = 'Active'")->fetchColumn();
    $fleetLive = [
        'total_prototypes' => count($allDevices),
        'online_devices'   => $onlineCount,
        'offline_devices'  => $offlineCount,
        'active_alerts'    => $activeFleetAlerts,
        'devices'          => $fleetDevices,
    ];

    // Pre-compute fleet-wide SQL stats directly from sensor_logs (NO device_assignments join)
    if ($timeframe === '24h') {
        $fleetStatsSql = "
            SELECT
                COUNT(*) AS sample_count,
                MIN(created_at) AS period_start,
                MAX(created_at) AS period_end,
                ROUND(MIN(temperature), 1) AS temp_min,
                ROUND(MAX(temperature), 1) AS temp_max,
                ROUND(AVG(temperature), 1) AS temp_avg,
                ROUND(MIN(humidity), 1) AS humidity_min,
                ROUND(MAX(humidity), 1) AS humidity_max,
                ROUND(AVG(humidity), 1) AS humidity_avg,
                ROUND(AVG(heat_index), 1) AS heat_index_avg,
                SUM(CASE WHEN fan_status = 'ON' THEN 1 ELSE 0 END) AS fan_active_count,
                SUM(CASE WHEN mist_status = 'ON' THEN 1 ELSE 0 END) AS mist_active_count,
                SUM(CASE WHEN system_state = 'FAULT' THEN 1 ELSE 0 END) AS fault_count,
                SUM(CASE WHEN water_level = 'LOW' THEN 1 ELSE 0 END) AS low_water_count
            FROM sensor_logs
            WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
        ";
        $perDeviceSql = "
            SELECT d.device_code, d.device_name, d.zone,
                   COUNT(sl.id) AS sample_count,
                   ROUND(AVG(sl.temperature), 1) AS temp_avg,
                   ROUND(AVG(sl.humidity), 1) AS humidity_avg,
                   SUM(CASE WHEN sl.system_state = 'FAULT' THEN 1 ELSE 0 END) AS fault_count
            FROM devices d
            LEFT JOIN sensor_logs sl ON sl.device_id = d.id AND sl.created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
            GROUP BY d.id, d.device_code, d.device_name, d.zone
            ORDER BY d.device_code ASC
        ";
    } elseif ($timeframe === '7d') {
        $fleetStatsSql = "
            SELECT
                COUNT(*) AS sample_count,
                MIN(created_at) AS period_start,
                MAX(created_at) AS period_end,
                ROUND(MIN(temperature), 1) AS temp_min,
                ROUND(MAX(temperature), 1) AS temp_max,
                ROUND(AVG(temperature), 1) AS temp_avg,
                ROUND(MIN(humidity), 1) AS humidity_min,
                ROUND(MAX(humidity), 1) AS humidity_max,
                ROUND(AVG(humidity), 1) AS humidity_avg,
                ROUND(AVG(heat_index), 1) AS heat_index_avg,
                SUM(CASE WHEN fan_status = 'ON' THEN 1 ELSE 0 END) AS fan_active_count,
                SUM(CASE WHEN mist_status = 'ON' THEN 1 ELSE 0 END) AS mist_active_count,
                SUM(CASE WHEN system_state = 'FAULT' THEN 1 ELSE 0 END) AS fault_count,
                SUM(CASE WHEN water_level = 'LOW' THEN 1 ELSE 0 END) AS low_water_count
            FROM sensor_logs
            WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
        ";
        $perDeviceSql = "
            SELECT d.device_code, d.device_name, d.zone,
                   COUNT(sl.id) AS sample_count,
                   ROUND(AVG(sl.temperature), 1) AS temp_avg,
                   ROUND(AVG(sl.humidity), 1) AS humidity_avg,
                   SUM(CASE WHEN sl.system_state = 'FAULT' THEN 1 ELSE 0 END) AS fault_count
            FROM devices d
            LEFT JOIN sensor_logs sl ON sl.device_id = d.id AND sl.created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
            GROUP BY d.id, d.device_code, d.device_name, d.zone
            ORDER BY d.device_code ASC
        ";
    } else {
        $fleetStatsSql = "
            SELECT
                COUNT(*) AS sample_count,
                MIN(created_at) AS period_start,
                MAX(created_at) AS period_end,
                ROUND(MIN(temperature), 1) AS temp_min,
                ROUND(MAX(temperature), 1) AS temp_max,
                ROUND(AVG(temperature), 1) AS temp_avg,
                ROUND(MIN(humidity), 1) AS humidity_min,
                ROUND(MAX(humidity), 1) AS humidity_max,
                ROUND(AVG(humidity), 1) AS humidity_avg,
                ROUND(AVG(heat_index), 1) AS heat_index_avg,
                SUM(CASE WHEN fan_status = 'ON' THEN 1 ELSE 0 END) AS fan_active_count,
                SUM(CASE WHEN mist_status = 'ON' THEN 1 ELSE 0 END) AS mist_active_count,
                SUM(CASE WHEN system_state = 'FAULT' THEN 1 ELSE 0 END) AS fault_count,
                SUM(CASE WHEN water_level = 'LOW' THEN 1 ELSE 0 END) AS low_water_count
            FROM (
                SELECT * FROM sensor_logs
                ORDER BY created_at DESC, id DESC
                LIMIT 20
            ) AS recent_fleet_logs
        ";
        $perDeviceSql = "
            SELECT d.device_code, d.device_name, d.zone,
                   COUNT(sl.id) AS sample_count,
                   ROUND(AVG(sl.temperature), 1) AS temp_avg,
                   ROUND(AVG(sl.humidity), 1) AS humidity_avg,
                   SUM(CASE WHEN sl.system_state = 'FAULT' THEN 1 ELSE 0 END) AS fault_count
            FROM devices d
            LEFT JOIN (
                SELECT * FROM sensor_logs
                ORDER BY created_at DESC, id DESC
                LIMIT 20
            ) sl ON sl.device_id = d.id
            GROUP BY d.id, d.device_code, d.device_name, d.zone
            ORDER BY d.device_code ASC
        ";
    }

    $row               = $pdo->query($fleetStatsSql)->fetch() ?: [];
    $perDeviceBreakdown = $pdo->query($perDeviceSql)->fetchAll();
    $sampleCount       = (int)($row['sample_count'] ?? 0);

    $stats = [
        'sample_count'      => $sampleCount,
        'period_start'      => $row['period_start'] ?? null,
        'period_end'        => $row['period_end'] ?? null,
        'temp_min'          => (float)($row['temp_min'] ?? 0),
        'temp_max'          => (float)($row['temp_max'] ?? 0),
        'temp_avg'          => (float)($row['temp_avg'] ?? 0),
        'humidity_min'      => (float)($row['humidity_min'] ?? 0),
        'humidity_max'      => (float)($row['humidity_max'] ?? 0),
        'humidity_avg'      => (float)($row['humidity_avg'] ?? 0),
        'heat_index_avg'    => (float)($row['heat_index_avg'] ?? 0),
        'fan_active_count'  => (int)($row['fan_active_count'] ?? 0),
        'mist_active_count' => (int)($row['mist_active_count'] ?? 0),
        'fault_count'       => (int)($row['fault_count'] ?? 0),
        'low_water_count'   => (int)($row['low_water_count'] ?? 0),
    ];

    $fleetAlerts = $pdo->query("
        SELECT sa.alert_title, sa.alert_details, sa.severity, sa.status, sa.created_at, d.device_code
        FROM system_alerts sa
        INNER JOIN devices d ON d.id = sa.device_id
        ORDER BY sa.created_at DESC, sa.id DESC
        LIMIT 8
    ")->fetchAll();

    $fleetMeta = [
        'id'          => 0,
        'device_code' => 'ALL',
        'device_name' => 'All Prototypes (System-Wide)',
        'zone'        => count($allDevices) . ' Prototypes',
    ];

    if ($sampleCount < 3) {
        echo json_encode([
            'success'              => true,
            'scope'                => 'all',
            'insufficient_data'    => true,
            'cached'               => false,
            'device'               => $fleetMeta,
            'timeframe'            => $timeframe,
            'latest'               => null,
            'fleet_live'           => $fleetLive,
            'stats'                => $stats,
            'per_device_breakdown' => $perDeviceBreakdown,
            'settings'             => null,
            'ai'                   => [
                'trend_summary'        => 'Insufficient fleet telemetry samples in the selected timeframe (minimum 3 readings required).',
                'anomaly_explanation'  => 'Wait for additional ESP32 sync packets or switch to a broader timeframe.',
                'recommendation'       => 'Trigger a telemetry sync or select "Last 20 Samples" to run fleet-wide diagnostic analysis.',
                'suggested_thresholds' => null,
                'source'               => 'insufficient_data',
                'status_notice'        => "Only {$sampleCount} reading(s) found across all prototypes for this timeframe.",
                'generated_at'         => date('Y-m-d H:i:s'),
            ],
        ]);
        exit;
    }

    $cacheKey = "system_all_{$timeframe}";
    if ($forceRefresh !== 1 && isset($_SESSION['ai_cache'][$cacheKey])) {
        echo json_encode([
            'success'              => true,
            'scope'                => 'all',
            'insufficient_data'    => false,
            'cached'               => true,
            'device'               => $fleetMeta,
            'timeframe'            => $timeframe,
            'latest'               => null,
            'fleet_live'           => $fleetLive,
            'stats'                => $stats,
            'per_device_breakdown' => $perDeviceBreakdown,
            'settings'             => null,
            'ai'                   => $_SESSION['ai_cache'][$cacheKey],
        ]);
        exit;
    }

    if ($forceRefresh === 1 && isAiRefreshRateLimited(15, 3600)) {
        $limited = buildRateLimitedAiResult(
            $cacheKey,
            $model,
            static fn() => buildSystemFallbackInsights($fleetLive, $stats, $perDeviceBreakdown)
        );
        echo json_encode([
            'success'              => true,
            'scope'                => 'all',
            'insufficient_data'    => false,
            'cached'               => $limited['cached'],
            'device'               => $fleetMeta,
            'timeframe'            => $timeframe,
            'latest'               => null,
            'fleet_live'           => $fleetLive,
            'stats'                => $stats,
            'per_device_breakdown' => $perDeviceBreakdown,
            'settings'             => null,
            'ai'                   => $limited['ai'],
        ]);
        exit;
    }

    $fallbackData = buildSystemFallbackInsights($fleetLive, $stats, $perDeviceBreakdown);

    $promptPayload = [
        'scope'                => 'system_wide_all_prototypes',
        'timeframe'            => $timeframe,
        'fleet_live_status'    => [
            'total_prototypes' => $fleetLive['total_prototypes'],
            'online_devices'   => $fleetLive['online_devices'],
            'offline_devices'  => $fleetLive['offline_devices'],
            'active_alerts'    => $fleetLive['active_alerts'],
        ],
        'precomputed_sql_stats'=> $stats,
        'per_device_summary'   => $perDeviceBreakdown,
        'recent_fleet_alerts'  => $fleetAlerts,
    ];

    $systemInstruction = "You are AtmosSense AI, an industrial multi-chamber climate supervisor. "
        . "Analyze the fleet-wide pre-computed SQL statistics, per-device comparison breakdown, and active alerts across all prototypes. "
        . "Return ONLY valid JSON with these exact keys:\n"
        . "{\n"
        . '  "trend_summary": "1-2 concise sentences summarizing fleet-wide temperature, humidity, and Heat Index trends.",' . "\n"
        . '  "anomaly_explanation": "1-2 concise sentences comparing faulted, offline, or high-stress prototypes.",' . "\n"
        . '  "recommendation": "1-2 concise sentences with actionable system-wide operational recommendations.",' . "\n"
        . '  "suggested_thresholds": null' . "\n"
        . "}";

    $finalAiPayload = callGeminiDiagnostic($apiKey, $model, $systemInstruction, $promptPayload, $fallbackData, false);
    $_SESSION['ai_cache'][$cacheKey] = $finalAiPayload;

    echo json_encode([
        'success'              => true,
        'scope'                => 'all',
        'insufficient_data'    => false,
        'cached'               => false,
        'device'               => $fleetMeta,
        'timeframe'            => $timeframe,
        'latest'               => null,
        'fleet_live'           => $fleetLive,
        'stats'                => $stats,
        'per_device_breakdown' => $perDeviceBreakdown,
        'settings'             => null,
        'ai'                   => $finalAiPayload,
    ]);
    exit;
}

// ============================================================================
// BRANCH B: SINGLE-DEVICE AI ANALYSIS (RBAC ISOLATED)
// ============================================================================
$deviceId = ctype_digit($rawDeviceId) ? (int)$rawDeviceId : 0;

if ($deviceId <= 0) {
    $authDevs = getAuthorizedDevices($pdo, $userId, $role);
    if (empty($authDevs)) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'No authorized climate nodes found.']);
        exit;
    }
    $deviceId = (int)$authDevs[0]['id'];
}

// Enforce Data Isolation (HTTP 403 on unauthorized device)
verifyDeviceAccess($pdo, $userId, $role, $deviceId);

$devStmt = $pdo->prepare("
    SELECT d.*,
           ds.temp_threshold, ds.humidity_min, ds.humidity_max, ds.max_mist_seconds, ds.ack_status
    FROM devices d
    LEFT JOIN device_settings ds ON ds.device_id = d.id
    WHERE d.id = :id
    LIMIT 1
");
$devStmt->execute([':id' => $deviceId]);
$device = $devStmt->fetch();

if (!$device) {
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => 'Climate node not found.']);
    exit;
}

$tempThreshold  = (float)($device['temp_threshold'] ?? 30.0);
$humidityMin    = (float)($device['humidity_min'] ?? 50.0);
$humidityMax    = (float)($device['humidity_max'] ?? 75.0);
$maxMistSeconds = (int)($device['max_mist_seconds'] ?? 180);

$latestStmt = $pdo->prepare("
    SELECT temperature, humidity, heat_index, water_level, fan_status, mist_status, system_state, fault_reason, created_at
    FROM sensor_logs
    WHERE device_id = :id
    ORDER BY created_at DESC, id DESC
    LIMIT 1
");
$latestStmt->execute([':id' => $deviceId]);
$latest = $latestStmt->fetch() ?: null;

if ($timeframe === '24h') {
    $statsSql = "
        SELECT
            COUNT(*) AS sample_count,
            MIN(created_at) AS period_start,
            MAX(created_at) AS period_end,
            ROUND(MIN(temperature), 1) AS temp_min,
            ROUND(MAX(temperature), 1) AS temp_max,
            ROUND(AVG(temperature), 1) AS temp_avg,
            ROUND(MIN(humidity), 1) AS humidity_min,
            ROUND(MAX(humidity), 1) AS humidity_max,
            ROUND(AVG(humidity), 1) AS humidity_avg,
            ROUND(AVG(heat_index), 1) AS heat_index_avg,
            SUM(CASE WHEN fan_status = 'ON' THEN 1 ELSE 0 END) AS fan_active_count,
            SUM(CASE WHEN mist_status = 'ON' THEN 1 ELSE 0 END) AS mist_active_count,
            SUM(CASE WHEN system_state = 'FAULT' THEN 1 ELSE 0 END) AS fault_count,
            SUM(CASE WHEN water_level = 'LOW' THEN 1 ELSE 0 END) AS low_water_count
        FROM sensor_logs
        WHERE device_id = :id AND created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
    ";
} elseif ($timeframe === '7d') {
    $statsSql = "
        SELECT
            COUNT(*) AS sample_count,
            MIN(created_at) AS period_start,
            MAX(created_at) AS period_end,
            ROUND(MIN(temperature), 1) AS temp_min,
            ROUND(MAX(temperature), 1) AS temp_max,
            ROUND(AVG(temperature), 1) AS temp_avg,
            ROUND(MIN(humidity), 1) AS humidity_min,
            ROUND(MAX(humidity), 1) AS humidity_max,
            ROUND(AVG(humidity), 1) AS humidity_avg,
            ROUND(AVG(heat_index), 1) AS heat_index_avg,
            SUM(CASE WHEN fan_status = 'ON' THEN 1 ELSE 0 END) AS fan_active_count,
            SUM(CASE WHEN mist_status = 'ON' THEN 1 ELSE 0 END) AS mist_active_count,
            SUM(CASE WHEN system_state = 'FAULT' THEN 1 ELSE 0 END) AS fault_count,
            SUM(CASE WHEN water_level = 'LOW' THEN 1 ELSE 0 END) AS low_water_count
        FROM sensor_logs
        WHERE device_id = :id AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
    ";
} else {
    $statsSql = "
        SELECT
            COUNT(*) AS sample_count,
            MIN(created_at) AS period_start,
            MAX(created_at) AS period_end,
            ROUND(MIN(temperature), 1) AS temp_min,
            ROUND(MAX(temperature), 1) AS temp_max,
            ROUND(AVG(temperature), 1) AS temp_avg,
            ROUND(MIN(humidity), 1) AS humidity_min,
            ROUND(MAX(humidity), 1) AS humidity_max,
            ROUND(AVG(humidity), 1) AS humidity_avg,
            ROUND(AVG(heat_index), 1) AS heat_index_avg,
            SUM(CASE WHEN fan_status = 'ON' THEN 1 ELSE 0 END) AS fan_active_count,
            SUM(CASE WHEN mist_status = 'ON' THEN 1 ELSE 0 END) AS mist_active_count,
            SUM(CASE WHEN system_state = 'FAULT' THEN 1 ELSE 0 END) AS fault_count,
            SUM(CASE WHEN water_level = 'LOW' THEN 1 ELSE 0 END) AS low_water_count
        FROM (
            SELECT * FROM sensor_logs
            WHERE device_id = :id
            ORDER BY created_at DESC, id DESC
            LIMIT 20
        ) AS recent_logs
    ";
}

$statsStmt = $pdo->prepare($statsSql);
$statsStmt->execute([':id' => $deviceId]);
$row = $statsStmt->fetch() ?: [];

$sampleCount = (int)($row['sample_count'] ?? 0);

$stats = [
    'sample_count'      => $sampleCount,
    'period_start'      => $row['period_start'] ?? null,
    'period_end'        => $row['period_end'] ?? null,
    'temp_min'          => (float)($row['temp_min'] ?? 0),
    'temp_max'          => (float)($row['temp_max'] ?? 0),
    'temp_avg'          => (float)($row['temp_avg'] ?? 0),
    'humidity_min'      => (float)($row['humidity_min'] ?? 0),
    'humidity_max'      => (float)($row['humidity_max'] ?? 0),
    'humidity_avg'      => (float)($row['humidity_avg'] ?? 0),
    'heat_index_avg'    => (float)($row['heat_index_avg'] ?? 0),
    'fan_active_count'  => (int)($row['fan_active_count'] ?? 0),
    'mist_active_count' => (int)($row['mist_active_count'] ?? 0),
    'fault_count'       => (int)($row['fault_count'] ?? 0),
    'low_water_count'   => (int)($row['low_water_count'] ?? 0),
];

$alertsStmt = $pdo->prepare("
    SELECT alert_title, alert_details, severity, status, created_at
    FROM system_alerts
    WHERE device_id = :id
    ORDER BY created_at DESC, id DESC
    LIMIT 5
");
$alertsStmt->execute([':id' => $deviceId]);
$recentAlerts = $alertsStmt->fetchAll();

$devicePayload = [
    'id'          => (int)$device['id'],
    'device_code' => $device['device_code'],
    'device_name' => $device['device_name'],
    'zone'        => $device['zone'],
];

$settingsPayload = [
    'temp_threshold'   => $tempThreshold,
    'humidity_min'     => $humidityMin,
    'humidity_max'     => $humidityMax,
    'max_mist_seconds' => $maxMistSeconds,
];

if ($sampleCount < 3) {
    echo json_encode([
        'success'           => true,
        'scope'             => 'device',
        'insufficient_data' => true,
        'cached'            => false,
        'device'            => $devicePayload,
        'timeframe'         => $timeframe,
        'latest'            => $latest,
        'stats'             => $stats,
        'settings'          => $settingsPayload,
        'ai'                => [
            'trend_summary'        => 'Insufficient telemetry samples in the selected timeframe (minimum 3 readings required).',
            'anomaly_explanation'  => 'Wait for additional ESP32 sync packets or switch to a broader timeframe.',
            'recommendation'       => 'Trigger a telemetry sync or select "Last 20 Samples" to run diagnostic analysis.',
            'suggested_thresholds' => null,
            'source'               => 'insufficient_data',
            'status_notice'        => "Only {$sampleCount} reading(s) found for this timeframe.",
            'generated_at'         => date('Y-m-d H:i:s'),
        ],
    ]);
    exit;
}

$cacheKey = "{$deviceId}_{$timeframe}";
if ($forceRefresh !== 1 && isset($_SESSION['ai_cache'][$cacheKey])) {
    echo json_encode([
        'success'           => true,
        'scope'             => 'device',
        'insufficient_data' => false,
        'cached'            => true,
        'device'            => $devicePayload,
        'timeframe'         => $timeframe,
        'latest'            => $latest,
        'stats'             => $stats,
        'settings'          => $settingsPayload,
        'ai'                => $_SESSION['ai_cache'][$cacheKey],
    ]);
    exit;
}

if ($forceRefresh === 1 && isAiRefreshRateLimited(15, 3600)) {
    $limited = buildRateLimitedAiResult(
        $cacheKey,
        $model,
        static fn() => buildFallbackInsights($device, $stats, $latest ?: [], $tempThreshold, $humidityMin, $humidityMax)
    );
    echo json_encode([
        'success'           => true,
        'scope'             => 'device',
        'insufficient_data' => false,
        'cached'            => $limited['cached'],
        'device'            => $devicePayload,
        'timeframe'         => $timeframe,
        'latest'            => $latest,
        'stats'             => $stats,
        'settings'          => $settingsPayload,
        'ai'                => $limited['ai'],
    ]);
    exit;
}

$fallbackData = buildFallbackInsights($device, $stats, $latest ?: [], $tempThreshold, $humidityMin, $humidityMax);

$promptPayload = [
    'device' => [
        'code' => $device['device_code'],
        'name' => $device['device_name'],
        'zone' => $device['zone'],
    ],
    'timeframe'            => $timeframe,
    'current_settings'     => $settingsPayload,
    'latest_reading'       => $latest,
    'precomputed_sql_stats'=> $stats,
    'recent_alerts'        => $recentAlerts,
];

$systemInstruction = "You are AtmosSense AI, an industrial climate chamber diagnostic assistant. "
    . "Analyze the pre-computed SQL statistics, current thresholds, and latest reading. "
    . "Return ONLY valid JSON with these exact keys:\n"
    . "{\n"
    . '  "trend_summary": "1-2 concise sentences summarizing temperature, humidity, and Heat Index trends.",' . "\n"
    . '  "anomaly_explanation": "1-2 concise sentences explaining any LOW WATER faults or threshold breaches.",' . "\n"
    . '  "recommendation": "1-2 concise sentences with an actionable operational recommendation.",' . "\n"
    . '  "suggested_thresholds": { "temp_threshold": float, "humidity_min": float, "humidity_max": float }' . "\n"
    . "}";

$finalAiPayload = callGeminiDiagnostic($apiKey, $model, $systemInstruction, $promptPayload, $fallbackData, true);
$_SESSION['ai_cache'][$cacheKey] = $finalAiPayload;

echo json_encode([
    'success'           => true,
    'scope'             => 'device',
    'insufficient_data' => false,
    'cached'            => false,
    'device'            => $devicePayload,
    'timeframe'         => $timeframe,
    'latest'            => $latest,
    'stats'             => $stats,
    'settings'          => $settingsPayload,
    'ai'                => $finalAiPayload,
]);
