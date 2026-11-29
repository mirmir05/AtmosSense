<?php
/**
 * AtmosSense — Climate Analytics, Cross-Device Comparison, Actuator Breakdown & CSV Export API
 *
 * Strictly aggregates from sensor_logs (never joining device_assignments into metric queries)
 * so shared prototypes are never double-counted.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';

requireAuth();

$userId       = (int)$_SESSION['user_id'];
$role         = (string)$_SESSION['role'];
$rawDeviceId  = trim((string)($_GET['device_id'] ?? ''));
$filterUserId = isset($_GET['user_id']) ? max(0, (int)$_GET['user_id']) : 0;
$range        = trim((string)($_GET['range'] ?? ($_GET['timeframe'] ?? 'all')));
$startDate    = trim((string)($_GET['start_date'] ?? ''));
$endDate      = trim((string)($_GET['end_date'] ?? ''));
$export       = trim((string)($_GET['export'] ?? ''));

$page       = max(1, isset($_GET['page']) ? (int)$_GET['page'] : 1);
$rawPerPage = isset($_GET['per_page']) ? (int)$_GET['per_page'] : 25;
$perPage    = in_array($rawPerPage, [15, 25, 50, 100], true) ? $rawPerPage : 25;
$rawState   = strtoupper(trim((string)($_GET['state'] ?? 'ALL')));
$stateFilter = in_array($rawState, ['ALL', 'IDLE', 'ACTIVE', 'FAULT'], true) ? $rawState : 'ALL';

$deviceId = ($rawDeviceId !== '' && $rawDeviceId !== 'all' && ctype_digit($rawDeviceId))
    ? (int)$rawDeviceId
    : 0;

// Validate optional YYYY-MM-DD date range bounds
if ($startDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) {
    $startDate = '';
}
if ($endDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
    $endDate = '';
}
if ($startDate !== '' && $endDate !== '' && $startDate > $endDate) {
    if ($export === 'csv') {
        http_response_code(400);
        echo "Invalid date range: start date cannot be after end date.\n";
        exit;
    }
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Start date cannot be after end date.']);
    exit;
}

// Strict Backend RBAC & Independent Prototype / User Filter Resolution
$selectedDevice = null;
$filterUser     = null;
$authDevs       = [];

if ($role !== 'admin') {
    // Standard users cannot filter by arbitrary users; restrict strictly to their own assigned prototypes
    $filterUserId  = 0;
    $authDevs      = getAuthorizedDevices($pdo, $userId, $role);
    $authorizedMap = [];
    foreach ($authDevs as $ad) {
        $authorizedMap[(int)$ad['id']] = $ad;
    }

    if ($deviceId > 0 && !isset($authorizedMap[$deviceId])) {
        $username = $_SESSION['username'] ?? "user#{$userId}";
        logActivity(
            $pdo,
            $userId,
            $deviceId,
            'UNAUTHORIZED_DEVICE_ACCESS',
            "Analytics RBAC block: User '{$username}' (ID: {$userId}, role: {$role}) attempted unauthorized analytics filter for Device ID #{$deviceId}; restricted to assigned devices."
        );
        $deviceId = 0;
    }

    if ($deviceId > 0 && isset($authorizedMap[$deviceId])) {
        $selectedDevice = $authorizedMap[$deviceId];
    } elseif ($deviceId === 0 && count($authDevs) === 1) {
        $selectedDevice = $authDevs[0];
        $deviceId       = (int)$selectedDevice['id'];
    }
} else {
    if ($deviceId > 0) {
        $devStmt = $pdo->prepare("
            SELECT d.*, ds.temp_threshold, ds.humidity_min, ds.humidity_max
            FROM devices d
            LEFT JOIN device_settings ds ON ds.device_id = d.id
            WHERE d.id = ?
            LIMIT 1
        ");
        $devStmt->execute([$deviceId]);
        $selectedDevice = $devStmt->fetch() ?: null;
    }

    if ($filterUserId > 0) {
        $uStmt = $pdo->prepare("SELECT id, username, role FROM users WHERE id = ? LIMIT 1");
        $uStmt->execute([$filterUserId]);
        $filterUser = $uStmt->fetch() ?: null;
    }
}

$scope = ($deviceId > 0) ? 'device' : 'all';

// Resolve Scope Badge Label reflecting all active filters
if ($role === 'admin') {
    $devLabel  = $selectedDevice ? (string)$selectedDevice['device_code'] : "Device #{$deviceId}";
    $userLabel = $filterUser ? (string)$filterUser['username'] : "User #{$filterUserId}";

    if ($deviceId > 0 && $filterUserId > 0) {
        $scopeLabel = "{$devLabel} • Filtered by {$userLabel}";
    } elseif ($deviceId === 0 && $filterUserId > 0) {
        $scopeLabel = "All Prototypes • Filtered by {$userLabel}";
    } elseif ($deviceId > 0) {
        $scopeLabel = $selectedDevice
            ? "{$selectedDevice['device_code']} • {$selectedDevice['device_name']}"
            : $devLabel;
    } else {
        $scopeLabel = 'All Prototypes (System-Wide)';
    }
} else {
    if ($selectedDevice) {
        $scopeLabel = "{$selectedDevice['device_code']} • {$selectedDevice['device_name']}";
    } elseif (!empty($authDevs)) {
        $scopeLabel = 'Assigned Prototypes (' . count($authDevs) . ')';
    } else {
        $scopeLabel = 'No Assigned Prototypes';
    }
}

// Build Date/Time Filter Clause (strictly positional ? params)
$dateConditions = [];
$dateParams     = [];
$timeRangeLabel = 'All Time';

if ($startDate !== '' || $endDate !== '') {
    if ($startDate !== '') {
        $dateConditions[] = 'sl.created_at >= ?';
        $dateParams[]     = $startDate . ' 00:00:00';
    }
    if ($endDate !== '') {
        $dateConditions[] = 'sl.created_at <= ?';
        $dateParams[]     = $endDate . ' 23:59:59';
    }
    if ($startDate !== '' && $endDate !== '') {
        $timeRangeLabel = "{$startDate} to {$endDate}";
    } elseif ($startDate !== '') {
        $timeRangeLabel = "From {$startDate}";
    } else {
        $timeRangeLabel = "Until {$endDate}";
    }
} elseif ($range === '24h') {
    $dateConditions[] = 'sl.created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)';
    $timeRangeLabel   = 'Last 24 Hours';
} elseif ($range === '7d') {
    $dateConditions[] = 'sl.created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)';
    $timeRangeLabel   = 'Last 7 Days';
} elseif ($range === '30d') {
    $dateConditions[] = 'sl.created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)';
    $timeRangeLabel   = 'Last 30 Days';
}

$dateSqlWhere = empty($dateConditions) ? '' : ' AND ' . implode(' AND ', $dateConditions);

// Build Independent SQL WHERE Conditions combined with AND (never joining device_assignments directly so readings never double-count)
$logConditions = [];
$logParams     = [];
$devConditions = [];
$devParams     = [];

if ($role !== 'admin') {
    $logConditions[] = 'sl.device_id IN (SELECT da.device_id FROM device_assignments da WHERE da.user_id = ?)';
    $logParams[]     = $userId;
    $devConditions[] = 'd.id IN (SELECT da.device_id FROM device_assignments da WHERE da.user_id = ?)';
    $devParams[]     = $userId;
}

if ($deviceId > 0) {
    $logConditions[] = 'sl.device_id = ?';
    $logParams[]     = $deviceId;
    $devConditions[] = 'd.id = ?';
    $devParams[]     = $deviceId;
}

if ($role === 'admin' && $filterUserId > 0) {
    $logConditions[] = 'sl.device_id IN (SELECT da.device_id FROM device_assignments da WHERE da.user_id = ?)';
    $logParams[]     = $filterUserId;
    $devConditions[] = 'd.id IN (SELECT da.device_id FROM device_assignments da WHERE da.user_id = ?)';
    $devParams[]     = $filterUserId;
}

if (!empty($dateConditions)) {
    $logConditions = array_merge($logConditions, $dateConditions);
    $logParams     = array_merge($logParams, $dateParams);
}

$logWhereSql = empty($logConditions) ? '1=1' : implode(' AND ', $logConditions);
$devWhereSql = empty($devConditions) ? '1=1' : implode(' AND ', $devConditions);

// CSV Export Handler (respecting combined prototype, user & date filters)
if ($export === 'csv') {
    $csvStmt = $pdo->prepare("
        SELECT sl.id, d.device_code, sl.created_at, sl.temperature, sl.humidity, sl.heat_index,
               sl.water_level, sl.fan_status, sl.mist_status, sl.system_state, sl.fault_reason
        FROM sensor_logs sl
        INNER JOIN devices d ON d.id = sl.device_id
        WHERE {$logWhereSql}
        ORDER BY sl.created_at DESC, sl.id DESC
    ");
    $csvStmt->execute($logParams);
    $rows = $csvStmt->fetchAll();

    $code = ($deviceId > 0 && $selectedDevice) ? $selectedDevice['device_code'] : 'SYSTEM_WIDE';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $code . '_analytics_' . date('Ymd_His') . '.csv"');

    $out = fopen('php://output', 'w');
    fputcsv($out, ['ID', 'Device Code', 'Timestamp', 'Temperature (C)', 'Humidity (% RH)', 'Heat Index (C)', 'Water Level', 'Fan Status', 'Mist Status', 'System State', 'Fault Reason']);
    foreach ($rows as $r) {
        fputcsv($out, [
            $r['id'],
            $r['device_code'],
            $r['created_at'],
            $r['temperature'],
            $r['humidity'],
            $r['heat_index'],
            $r['water_level'],
            $r['fan_status'],
            $r['mist_status'],
            $r['system_state'],
            $r['fault_reason'] ?? '',
        ]);
    }
    fclose($out);
    exit;
}

header('Content-Type: application/json; charset=utf-8');

// 1. Overall Aggregated SQL Metrics (grouped strictly on sensor_logs + 1:1 device_settings; NO device_assignments join)
$aggStmt = $pdo->prepare("
    SELECT
        COUNT(*) AS total_samples,
        MIN(sl.created_at) AS period_start,
        MAX(sl.created_at) AS period_end,
        ROUND(AVG(sl.temperature), 1) AS avg_temp,
        ROUND(MIN(sl.temperature), 1) AS min_temp,
        ROUND(MAX(sl.temperature), 1) AS max_temp,
        ROUND(AVG(sl.humidity), 1) AS avg_humidity,
        ROUND(MIN(sl.humidity), 1) AS min_humidity,
        ROUND(MAX(sl.humidity), 1) AS max_humidity,
        ROUND(AVG(sl.heat_index), 1) AS avg_heat_index,
        SUM(CASE WHEN sl.temperature <= COALESCE(ds.temp_threshold, 30.0)
                  AND sl.humidity BETWEEN COALESCE(ds.humidity_min, 50.0) AND COALESCE(ds.humidity_max, 75.0)
                  AND sl.water_level = 'OK' THEN 1 ELSE 0 END) AS comfort_count,
        SUM(CASE WHEN sl.fan_status = 'ON' THEN 1 ELSE 0 END) AS fan_count,
        SUM(CASE WHEN sl.mist_status = 'ON' THEN 1 ELSE 0 END) AS mist_count,
        SUM(CASE WHEN sl.water_level = 'OK' THEN 1 ELSE 0 END) AS water_ok_count,
        SUM(CASE WHEN sl.system_state = 'IDLE' THEN 1 ELSE 0 END) AS idle_count,
        SUM(CASE WHEN sl.system_state = 'ACTIVE' THEN 1 ELSE 0 END) AS active_count,
        SUM(CASE WHEN sl.system_state = 'FAULT' THEN 1 ELSE 0 END) AS fault_count
    FROM sensor_logs sl
    LEFT JOIN device_settings ds ON ds.device_id = sl.device_id
    WHERE {$logWhereSql}
");
$aggStmt->execute($logParams);
$agg = $aggStmt->fetch() ?: [];

$rawTotalSamples = (int)($agg['total_samples'] ?? 0);
$divisor         = max(1, $rawTotalSamples);

$comfortScore = $rawTotalSamples > 0 ? round(((int)($agg['comfort_count'] ?? 0) / $divisor) * 100, 1) : 0.0;
$fanPct       = $rawTotalSamples > 0 ? round(((int)($agg['fan_count'] ?? 0) / $divisor) * 100, 1) : 0.0;
$mistPct      = $rawTotalSamples > 0 ? round(((int)($agg['mist_count'] ?? 0) / $divisor) * 100, 1) : 0.0;
$standbyPct   = $rawTotalSamples > 0 ? round(((int)($agg['idle_count'] ?? 0) / $divisor) * 100, 1) : 0.0;
$waterOkPct   = $rawTotalSamples > 0 ? round(((int)($agg['water_ok_count'] ?? 0) / $divisor) * 100, 1) : 0.0;

$idleCount   = (int)($agg['idle_count'] ?? 0);
$activeCount = (int)($agg['active_count'] ?? 0);
$faultCount  = (int)($agg['fault_count'] ?? 0);

// 2. Per-Device Cross-Device Comparison Query (GROUP BY device_id; NO device_assignments join)
$compStmt = $pdo->prepare("
    SELECT
        d.id AS device_id,
        d.device_code,
        d.device_name,
        d.zone,
        COUNT(sl.id) AS total_samples,
        ROUND(AVG(sl.temperature), 1) AS avg_temp,
        ROUND(MIN(sl.temperature), 1) AS min_temp,
        ROUND(MAX(sl.temperature), 1) AS max_temp,
        ROUND(AVG(sl.humidity), 1) AS avg_humidity,
        ROUND(AVG(sl.heat_index), 1) AS avg_heat_index,
        SUM(CASE WHEN sl.id IS NOT NULL
                  AND sl.temperature <= COALESCE(ds.temp_threshold, 30.0)
                  AND sl.humidity BETWEEN COALESCE(ds.humidity_min, 50.0) AND COALESCE(ds.humidity_max, 75.0)
                  AND sl.water_level = 'OK' THEN 1 ELSE 0 END) AS comfort_count,
        SUM(CASE WHEN sl.system_state = 'FAULT' THEN 1 ELSE 0 END) AS fault_count
    FROM devices d
    LEFT JOIN device_settings ds ON ds.device_id = d.id
    LEFT JOIN sensor_logs sl ON sl.device_id = d.id {$dateSqlWhere}
    WHERE {$devWhereSql}
    GROUP BY d.id, d.device_code, d.device_name, d.zone
    ORDER BY d.device_code ASC
");
$compStmt->execute(array_merge($dateParams, $devParams));
$compRows = $compStmt->fetchAll();

$deviceComparison = [];
foreach ($compRows as $cr) {
    $cTotal = (int)($cr['total_samples'] ?? 0);
    $cScore = $cTotal > 0 ? round(((int)($cr['comfort_count'] ?? 0) / $cTotal) * 100, 1) : 0.0;
    $deviceComparison[] = [
        'device_id'      => (int)$cr['device_id'],
        'device_code'    => $cr['device_code'],
        'device_name'    => $cr['device_name'],
        'zone'           => $cr['zone'],
        'total_samples'  => $cTotal,
        'avg_temp'       => $cTotal > 0 ? (float)$cr['avg_temp'] : 0.0,
        'min_temp'       => $cTotal > 0 ? (float)$cr['min_temp'] : 0.0,
        'max_temp'       => $cTotal > 0 ? (float)$cr['max_temp'] : 0.0,
        'avg_humidity'   => $cTotal > 0 ? (float)$cr['avg_humidity'] : 0.0,
        'avg_heat_index' => $cTotal > 0 ? (float)$cr['avg_heat_index'] : 0.0,
        'comfort_score'  => $cScore,
        'fault_count'    => (int)($cr['fault_count'] ?? 0),
    ];
}

// 3. Time-Series Points for Analytics Chart (Full-Range Chronological + Date-Aware Max 40-Bucket Downsampling)
$seriesStmt = $pdo->prepare("
    SELECT sl.created_at, sl.temperature, sl.humidity, sl.heat_index
    FROM sensor_logs sl
    WHERE {$logWhereSql}
    ORDER BY sl.created_at ASC, sl.id ASC
");
$seriesStmt->execute($logParams);
$seriesRows = $seriesStmt->fetchAll();

$labels = [];
$temps  = [];
$hums   = [];
$his    = [];

if (!empty($seriesRows)) {
    $totalRows  = count($seriesRows);
    $firstTs    = (string)$seriesRows[0]['created_at'];
    $lastTs     = (string)$seriesRows[$totalRows - 1]['created_at'];
    $firstEpoch = strtotime($firstTs) ?: 0;
    $lastEpoch  = strtotime($lastTs) ?: 0;

    $isMultiDay  = substr($firstTs, 0, 10) !== substr($lastTs, 0, 10);
    $isSub15Min  = !$isMultiDay && (($lastEpoch - $firstEpoch) < 900);
    $labelFormat = $isMultiDay ? 'M d H:i' : ($isSub15Min ? 'H:i:s' : 'H:i');

    $downsampleRows = static function (array $rows, int $maxBuckets): array {
        $count = count($rows);
        if ($count === 0 || $maxBuckets <= 0) {
            return [];
        }
        if ($count <= $maxBuckets) {
            return array_values($rows);
        }

        $buckets = [];
        $idx     = 0;
        foreach ($rows as $row) {
            $bucketIdx = min($maxBuckets - 1, (int)floor(($idx * $maxBuckets) / $count));
            if (!isset($buckets[$bucketIdx])) {
                $buckets[$bucketIdx] = [
                    'temp_sum'   => 0.0,
                    'hum_sum'    => 0.0,
                    'hi_sum'     => 0.0,
                    'timestamps' => [],
                ];
            }
            $buckets[$bucketIdx]['temp_sum']    += (float)$row['temperature'];
            $buckets[$bucketIdx]['hum_sum']     += (float)$row['humidity'];
            $buckets[$bucketIdx]['hi_sum']      += (float)$row['heat_index'];
            $buckets[$bucketIdx]['timestamps'][] = (string)$row['created_at'];
            $idx++;
        }
        ksort($buckets);

        $result = [];
        foreach ($buckets as $b) {
            $cnt = count($b['timestamps']);
            if ($cnt === 0) {
                continue;
            }
            $midIdx   = (int)floor(($cnt - 1) / 2);
            $result[] = [
                'created_at'  => $b['timestamps'][$midIdx],
                'temperature' => round($b['temp_sum'] / $cnt, 1),
                'humidity'    => round($b['hum_sum'] / $cnt, 1),
                'heat_index'  => round($b['hi_sum'] / $cnt, 1),
            ];
        }
        return $result;
    };

    $chartPoints = [];
    if ($totalRows <= 40) {
        $chartPoints = $seriesRows;
    } else {
        // Group chronologically by calendar date so distinct days never merge together into sub-day buckets
        $rowsByDay = [];
        foreach ($seriesRows as $sr) {
            $dayKey               = substr((string)$sr['created_at'], 0, 10);
            $rowsByDay[$dayKey][] = $sr;
        }

        $dayCount = count($rowsByDay);
        if ($dayCount >= 40) {
            $dailyPoints = [];
            foreach ($rowsByDay as $dayRows) {
                $collapsed = $downsampleRows($dayRows, 1);
                if (!empty($collapsed)) {
                    $dailyPoints[] = $collapsed[0];
                }
            }
            $chartPoints = (count($dailyPoints) > 40)
                ? $downsampleRows($dailyPoints, 40)
                : $dailyPoints;
        } else {
            // Allocate 1 base bucket per day, then distribute remaining buckets proportionally by row count
            $alloc = [];
            foreach ($rowsByDay as $dayKey => $dayRows) {
                $alloc[$dayKey] = 1;
            }
            $remaining = 40 - $dayCount;

            while ($remaining > 0) {
                $eligibleKeys      = [];
                $eligibleTotalRows = 0;
                foreach ($rowsByDay as $dayKey => $dayRows) {
                    if ($alloc[$dayKey] < count($dayRows)) {
                        $eligibleKeys[]     = $dayKey;
                        $eligibleTotalRows += count($dayRows);
                    }
                }
                if (empty($eligibleKeys) || $eligibleTotalRows <= 0) {
                    break;
                }

                $addedInPass = 0;
                $remainders  = [];
                foreach ($eligibleKeys as $dayKey) {
                    $dayLen   = count($rowsByDay[$dayKey]);
                    $capacity = $dayLen - $alloc[$dayKey];
                    $exact    = $remaining * ($dayLen / $eligibleTotalRows);
                    $share    = min($capacity, (int)floor($exact));
                    if ($share > 0) {
                        $alloc[$dayKey] += $share;
                        $addedInPass    += $share;
                    }
                    $remainders[] = [
                        'day'     => $dayKey,
                        'frac'    => $exact - floor($exact),
                        'rem_cap' => $dayLen - $alloc[$dayKey],
                    ];
                }
                $remaining -= $addedInPass;

                if ($addedInPass === 0 && $remaining > 0) {
                    usort($remainders, static function (array $a, array $b): int {
                        $cmp = $b['frac'] <=> $a['frac'];
                        return $cmp !== 0 ? $cmp : ($b['rem_cap'] <=> $a['rem_cap']);
                    });
                    foreach ($remainders as $item) {
                        if ($remaining <= 0) {
                            break;
                        }
                        if ($item['rem_cap'] > 0) {
                            $alloc[$item['day']]++;
                            $remaining--;
                        }
                    }
                }
            }

            foreach ($rowsByDay as $dayKey => $dayRows) {
                foreach ($downsampleRows($dayRows, $alloc[$dayKey]) as $pt) {
                    $chartPoints[] = $pt;
                }
            }
        }
    }

    foreach ($chartPoints as $pt) {
        $epoch    = strtotime((string)$pt['created_at']);
        $labels[] = ($epoch !== false) ? date($labelFormat, $epoch) : (string)$pt['created_at'];
        $temps[]  = round((float)$pt['temperature'], 1);
        $hums[]   = round((float)$pt['humidity'], 1);
        $his[]    = round((float)$pt['heat_index'], 1);
    }
}

// 4. Paginated Detailed Telemetry History (isolated state filter, prepared LIMIT/OFFSET binding)
$histConditions = $logConditions;
$histParams     = $logParams;
if ($stateFilter !== 'ALL') {
    $histConditions[] = 'sl.system_state = ?';
    $histParams[]     = $stateFilter;
}
$histWhereSql = empty($histConditions) ? '1=1' : implode(' AND ', $histConditions);

$histCountStmt = $pdo->prepare("SELECT COUNT(*) FROM sensor_logs sl WHERE {$histWhereSql}");
$histCountStmt->execute($histParams);
$totalHistoryRows = (int)$histCountStmt->fetchColumn();

$totalPages = max(1, (int)ceil($totalHistoryRows / $perPage));
$page       = min($page, $totalPages);
$offset     = ($page - 1) * $perPage;

$histStmt = $pdo->prepare("
    SELECT sl.id, d.device_code, d.device_name, d.zone,
           sl.temperature, sl.humidity, sl.heat_index,
           sl.water_level, sl.fan_status, sl.mist_status,
           sl.system_state, sl.fault_reason, sl.created_at
    FROM sensor_logs sl
    INNER JOIN devices d ON d.id = sl.device_id
    WHERE {$histWhereSql}
    ORDER BY sl.created_at DESC, sl.id DESC
    LIMIT ? OFFSET ?
");
$bindIdx = 1;
foreach ($histParams as $val) {
    $histStmt->bindValue($bindIdx++, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
}
$histStmt->bindValue($bindIdx++, $perPage, PDO::PARAM_INT);
$histStmt->bindValue($bindIdx, $offset, PDO::PARAM_INT);
$histStmt->execute();
$rawHistoryRows = $histStmt->fetchAll();

$historyLogs = [];
foreach ($rawHistoryRows as $hr) {
    $historyLogs[] = [
        'id'           => (int)$hr['id'],
        'device_code'  => (string)$hr['device_code'],
        'device_name'  => (string)$hr['device_name'],
        'zone'         => (string)$hr['zone'],
        'temperature'  => round((float)$hr['temperature'], 1),
        'humidity'     => round((float)$hr['humidity'], 1),
        'heat_index'   => round((float)$hr['heat_index'], 1),
        'water_level'  => (string)$hr['water_level'],
        'fan_status'   => (string)$hr['fan_status'],
        'mist_status'  => (string)$hr['mist_status'],
        'system_state' => (string)$hr['system_state'],
        'fault_reason' => $hr['fault_reason'] !== null ? (string)$hr['fault_reason'] : null,
        'created_at'   => (string)$hr['created_at'],
    ];
}

$deviceMeta = $selectedDevice
    ? [
        'id'          => (int)$selectedDevice['id'],
        'device_code' => $selectedDevice['device_code'],
        'device_name' => $selectedDevice['device_name'],
        'zone'        => $selectedDevice['zone'],
    ]
    : [
        'id'          => 0,
        'device_code' => 'ALL',
        'device_name' => $scopeLabel,
        'zone'        => count($deviceComparison) . ' Prototype(s)',
    ];

echo json_encode([
    'success'          => true,
    'scope'            => $scope,
    'scope_label'      => $scopeLabel,
    'time_range_label' => $timeRangeLabel,
    'period_start'     => $agg['period_start'] ?? null,
    'period_end'       => $agg['period_end'] ?? null,
    'device'           => $deviceMeta,
    'kpi'              => [
        'comfort_score'   => $comfortScore,
        'avg_temp'        => $rawTotalSamples > 0 ? (float)($agg['avg_temp'] ?? 0) : 0.0,
        'min_temp'        => $rawTotalSamples > 0 ? (float)($agg['min_temp'] ?? 0) : 0.0,
        'max_temp'        => $rawTotalSamples > 0 ? (float)($agg['max_temp'] ?? 0) : 0.0,
        'avg_humidity'    => $rawTotalSamples > 0 ? (float)($agg['avg_humidity'] ?? 0) : 0.0,
        'min_humidity'    => $rawTotalSamples > 0 ? (float)($agg['min_humidity'] ?? 0) : 0.0,
        'max_humidity'    => $rawTotalSamples > 0 ? (float)($agg['max_humidity'] ?? 0) : 0.0,
        'avg_heat_index'  => $rawTotalSamples > 0 ? (float)($agg['avg_heat_index'] ?? 0) : 0.0,
        'fault_incidents' => $faultCount,
        'total_samples'   => $rawTotalSamples,
    ],
    'series' => [
        'labels'      => $labels,
        'temperature' => $temps,
        'humidity'    => $hums,
        'heat_index'  => $his,
    ],
    'actuator_breakdown' => [
        'fan_pct'      => $fanPct,
        'fan_count'    => (int)($agg['fan_count'] ?? 0),
        'mist_pct'     => $mistPct,
        'mist_count'   => (int)($agg['mist_count'] ?? 0),
        'standby_pct'  => $standbyPct,
        'water_ok_pct' => $waterOkPct,
    ],
    'state_distribution' => [
        'idle_count'   => $idleCount,
        'active_count' => $activeCount,
        'fault_count'  => $faultCount,
        'idle_pct'     => $rawTotalSamples > 0 ? round(($idleCount / $divisor) * 100, 1) : 0.0,
        'active_pct'   => $rawTotalSamples > 0 ? round(($activeCount / $divisor) * 100, 1) : 0.0,
        'fault_pct'    => $rawTotalSamples > 0 ? round(($faultCount / $divisor) * 100, 1) : 0.0,
    ],
    'device_comparison'  => $deviceComparison,
    'history_logs'       => $historyLogs,
    'history_pagination' => [
        'page'         => $page,
        'per_page'     => $perPage,
        'total_rows'   => $totalHistoryRows,
        'total_pages'  => $totalPages,
        'state_filter' => $stateFilter,
    ],
]);
