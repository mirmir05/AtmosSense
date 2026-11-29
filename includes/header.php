<?php
/**
 * AtmosSense — Shared Top Header Bar, <head>, and ESP32 Simulator Modal (includes/header.php)
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/auth.php';

requireAuth();

$userId   = (int)$_SESSION['user_id'];
$username = (string)$_SESSION['username'];
$userRole = (string)$_SESSION['role'];

$authorizedDevices = getAuthorizedDevices($pdo, $userId, $userRole);
$assignedDeviceIds = array_map(static fn($d) => (int)$d['id'], $authorizedDevices);
$allSystemDevices  = $pdo->query("SELECT id, device_code, device_name, zone FROM devices ORDER BY device_code ASC")->fetchAll();

$requestedDeviceId = isset($_GET['device_id']) ? (int)$_GET['device_id'] : 0;
if ($requestedDeviceId > 0 && in_array($requestedDeviceId, $assignedDeviceIds, true)) {
    $initialDeviceId = $requestedDeviceId;
} else {
    $initialDeviceId = !empty($authorizedDevices) ? (int)$authorizedDevices[0]['id'] : 0;
}

$hasNoAssignedDevice = (empty($authorizedDevices) && $userRole !== 'admin');
$pageTitle = $pageTitle ?? 'AtmosSense — AI Monitoring';
?>
<!DOCTYPE html>
<html lang="en" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></title>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
    <script src="https://unpkg.com/lucide@latest"></script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body
    data-initial-device-id="<?= (int)$initialDeviceId ?>"
    data-is-admin="<?= $userRole === 'admin' ? '1' : '0' ?>"
>
    <?php require __DIR__ . '/sidebar.php'; ?>

    <!-- Main Content Shell -->
    <div class="app-shell">

        <!-- Top Header Bar -->
        <header class="top-header">
            <div class="top-header-inner">
                <!-- Left: Mobile Hamburger + Search -->
                <div class="header-left">
                    <button
                        type="button"
                        onclick="toggleMobileSidebar(true)"
                        class="hamburger-btn"
                        aria-label="Open navigation menu"
                    >
                        <i data-lucide="menu" class="w-5 h-5"></i>
                    </button>

                    <div class="header-search">
                        <i data-lucide="search" class="header-search-icon"></i>
                        <input
                            type="text"
                            id="globalSearchInput"
                            oninput="filterTablesBySearch(this.value)"
                            placeholder="Search..."
                            class="header-search-input"
                        >
                    </div>
                </div>

                <!-- Right: Device Selector, Connection Pill, Small Simulator Icon Button, User Profile -->
                <div class="header-actions">
                    <div class="device-selector-pill">
                        <i data-lucide="cpu" class="w-3.5 h-3.5 text-blue"></i>
                        <select
                            id="deviceSelector"
                            onchange="handleDeviceChange(this.value)"
                            class="device-selector-select"
                        >
                            <?php if (empty($authorizedDevices)): ?>
                                <option value="0" disabled selected>No Prototype Assigned</option>
                            <?php else: ?>
                                <?php foreach ($authorizedDevices as $dev): ?>
                                    <option
                                        value="<?= (int)$dev['id'] ?>"
                                        data-code="<?= htmlspecialchars($dev['device_code'], ENT_QUOTES, 'UTF-8') ?>"
                                        <?= (int)$dev['id'] === $initialDeviceId ? 'selected' : '' ?>
                                    >
                                        <?= htmlspecialchars($dev['device_code'] . ' • ' . $dev['device_name'], ENT_QUOTES, 'UTF-8') ?>
                                    </option>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </select>
                    </div>

                    <!-- Live Online / Offline Pill -->
                    <?php if ($hasNoAssignedDevice): ?>
                        <div id="headerConnectionPill" class="badge badge-offline">
                            <span id="headerConnectionDot" class="status-dot offline"></span>
                            <span id="headerConnectionText">Unassigned</span>
                        </div>
                    <?php else: ?>
                        <div id="headerConnectionPill" class="badge badge-online">
                            <span id="headerConnectionDot" class="status-dot online animate-pulse"></span>
                            <span id="headerConnectionText">Online</span>
                        </div>
                    <?php endif; ?>

                    <!-- Small Simulator Icon Button -->
                    <button
                        type="button"
                        onclick="openSimulatorModal()"
                        class="btn-icon"
                        title="ESP32 Simulator"
                    >
                        <i data-lucide="sliders-horizontal" class="w-4 h-4"></i>
                    </button>

                    <!-- User Profile Chip -->
                    <div class="user-profile-chip">
                        <div class="user-avatar">
                            <?= htmlspecialchars(substr($username, 0, 2), ENT_QUOTES, 'UTF-8') ?>
                        </div>
                        <div class="user-profile-info">
                            <div class="user-meta-name"><?= htmlspecialchars($username, ENT_QUOTES, 'UTF-8') ?></div>
                            <div class="user-meta-role"><?= htmlspecialchars($userRole, ENT_QUOTES, 'UTF-8') ?></div>
                        </div>
                    </div>
                </div>
            </div>
        </header>

        <!-- Toast Notifications -->
        <div id="toastContainer" class="toast-container"></div>

        <!-- Shared ESP32 Telemetry Simulator Modal -->
        <div id="simulatorModal" class="modal-backdrop hidden">
            <div class="modal-card">
                <div class="modal-header">
                    <h3 class="modal-title">
                        <i data-lucide="cpu" class="w-5 h-5 text-blue"></i>
                        <span>ESP32 Telemetry Simulator</span>
                    </h3>
                    <button type="button" onclick="closeSimulatorModal()" class="modal-close">
                        <i data-lucide="x" class="w-5 h-5"></i>
                    </button>
                </div>

                <div class="modal-body">
                    <div class="preset-grid-3">
                        <button type="button" onclick="runPresetSync('NORMAL')" class="btn btn-success btn-sm">
                            Normal IDLE
                        </button>
                        <button type="button" onclick="runPresetSync('HIGH_TEMP')" class="btn btn-warning btn-sm">
                            High Temp
                        </button>
                        <button type="button" onclick="runPresetSync('LOW_WATER')" class="btn btn-danger btn-sm">
                            Low Water
                        </button>
                    </div>

                    <form onsubmit="submitCustomSync(event)" class="form-stack">
                        <div class="form-group">
                            <label class="form-label">Device</label>
                            <select id="simDeviceCode" class="form-select font-mono-tech">
                                <?php foreach ($allSystemDevices as $sysDev): ?>
                                    <?php $isAuthDev = in_array((int)$sysDev['id'], $assignedDeviceIds, true); ?>
                                    <option
                                        value="<?= htmlspecialchars($sysDev['device_code'], ENT_QUOTES, 'UTF-8') ?>"
                                        data-device-id="<?= (int)$sysDev['id'] ?>"
                                    >
                                        <?= htmlspecialchars($sysDev['device_code'] . ' • ' . $sysDev['device_name'] . ($isAuthDev ? '' : ' (Unauthorized Test)'), ENT_QUOTES, 'UTF-8') ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-row-2">
                            <div class="form-group">
                                <label class="form-label">Temperature (°C)</label>
                                <input type="number" step="0.1" id="simTemp" value="28.6" class="form-input font-mono-tech">
                            </div>
                            <div class="form-group">
                                <label class="form-label">Humidity (%)</label>
                                <input type="number" step="0.1" id="simHumidity" value="61.5" class="form-input font-mono-tech">
                            </div>
                        </div>
                        <div class="form-row-2">
                            <div class="form-group">
                                <label class="form-label">Water Level</label>
                                <select id="simWater" class="form-select font-mono-tech">
                                    <option value="OK">OK</option>
                                    <option value="LOW">LOW</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Settings ACK</label>
                                <select id="simAck" class="form-select font-mono-tech">
                                    <option value="1">1 (Acknowledge)</option>
                                    <option value="0">0 (No Change)</option>
                                </select>
                            </div>
                        </div>
                        <button type="submit" class="btn btn-primary btn-block">
                            Send Packet
                        </button>
                    </form>

                    <div class="kpi-meta">
                        <span>Access Control Verification</span>
                        <button
                            type="button"
                            onclick="testRestrictedAccess403()"
                            class="btn btn-danger btn-sm"
                        >
                            Test Restricted Access (403)
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Main Page Content Container -->
        <main class="page-container">
