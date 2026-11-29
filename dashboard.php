<?php
/**
 * AtmosSense — Main Climate Overview Dashboard (dashboard.php)
 * Enforces requireAuth(). Displays KPI cards, Climate Telemetry Chart,
 * Summary Statistics, Threshold Control form, Recent Telemetry, and Recent Alerts.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';

requireAuth();

$pageTitle = 'AtmosSense — Overview Dashboard';
require_once __DIR__ . '/includes/header.php';
?>

<?php if ($hasNoAssignedDevice): ?>
    <?php renderUnassignedDeviceCard(); ?>
<?php else: ?>
<section id="tab-overview" class="page-section">
    <!-- Top Section Title + Action Buttons -->
    <div class="page-header">
        <div>
            <h1 id="overviewTitle" class="page-title">Chamber Alpha-01</h1>
            <p id="overviewSubtitle" class="page-subtitle">Real-time climate monitoring and threshold control</p>
        </div>

        <div class="page-actions">
            <button type="button" onclick="refreshCurrentPage()" class="btn btn-secondary">
                <i data-lucide="refresh-cw" class="w-3.5 h-3.5 text-muted"></i>
                <span>Refresh</span>
            </button>

            <button type="button" onclick="exportTelemetryCsv()" class="btn btn-primary">
                <i data-lucide="download" class="w-3.5 h-3.5"></i>
                <span>Export CSV</span>
            </button>
        </div>
    </div>

    <!-- 4 KPI Cards Row (Mobile-First Responsive Grid) -->
    <div class="kpi-grid-4">
        <!-- KPI 1: Temperature -->
        <div class="kpi-card">
            <div class="kpi-header">
                <div class="kpi-label">
                    <i data-lucide="thermometer" class="w-4 h-4 text-blue"></i>
                    <span>Temperature</span>
                </div>
                <span id="kpiTempLimitPill" class="kpi-limit-tag">Limit: 30.0°C</span>
            </div>
            <div class="kpi-well">
                <div class="kpi-main-row">
                    <div id="kpiTempValue" class="kpi-value">--°C</div>
                    <div class="table-cell-right">
                        <div class="kpi-sub-label">Heat Index</div>
                        <div id="kpiHeatIndexValue" class="kpi-sub-value text-amber">--°C</div>
                    </div>
                </div>
                <div class="kpi-meta">
                    <span id="kpiTempBadge" class="badge badge-online">Normal</span>
                    <span id="kpiTempSqlStats" class="font-mono-tech">Avg: --°C</span>
                </div>
            </div>
        </div>

        <!-- KPI 2: Humidity -->
        <div class="kpi-card">
            <div class="kpi-header">
                <div class="kpi-label">
                    <i data-lucide="droplets" class="w-4 h-4 text-cyan"></i>
                    <span>Humidity</span>
                </div>
                <span id="kpiHumidityZone" class="kpi-limit-tag">50–75%</span>
            </div>
            <div class="kpi-well">
                <div class="kpi-main-row">
                    <div id="kpiHumidityValue" class="kpi-value">--%</div>
                    <div class="table-cell-right">
                        <div class="kpi-sub-label">Range</div>
                        <div id="kpiHumiditySqlStats" class="kpi-sub-value text-cyan">--% – --%</div>
                    </div>
                </div>
                <div class="kpi-meta">
                    <span id="kpiHumidityStatusPill" class="badge badge-online">Optimal</span>
                    <span id="kpiHumidityAvgText" class="font-mono-tech">Avg: --%</span>
                </div>
            </div>
        </div>

        <!-- KPI 3: Water Level -->
        <div class="kpi-card">
            <div class="kpi-header">
                <div class="kpi-label">
                    <i data-lucide="waves" class="w-4 h-4 text-blue"></i>
                    <span>Water Level</span>
                </div>
                <span id="kpiSystemStateBadge" class="badge badge-offline">IDLE</span>
            </div>
            <div class="kpi-well">
                <div class="kpi-main-row">
                    <div id="kpiWaterLevelValue" class="kpi-value text-emerald">OK</div>
                    <div class="table-cell-right">
                        <div class="kpi-sub-label">State</div>
                        <div id="kpiSystemStateText" class="kpi-sub-value text-white">IDLE</div>
                    </div>
                </div>
                <div class="kpi-meta">
                    <span id="kpiFaultReasonText">Reservoir normal</span>
                    <span id="kpiFaultSqlCount" class="font-mono-tech">0 Faults</span>
                </div>
            </div>
        </div>

        <!-- KPI 4: Actuators -->
        <div class="kpi-card">
            <div class="kpi-header">
                <div class="kpi-label">
                    <i data-lucide="fan" class="w-4 h-4 text-emerald"></i>
                    <span>Actuators</span>
                </div>
                <span id="kpiAckBadge" class="badge badge-online">ACKNOWLEDGED</span>
            </div>
            <div class="kpi-well">
                <div class="actuator-pair-grid">
                    <div class="actuator-mini-box">
                        <div>
                            <div class="kpi-sub-label">Fan</div>
                            <div id="kpiFanState" class="kpi-sub-value text-muted">OFF</div>
                        </div>
                        <span id="kpiFanDot" class="status-dot offline"></span>
                    </div>
                    <div class="actuator-mini-box">
                        <div>
                            <div class="kpi-sub-label">Mist</div>
                            <div id="kpiMistState" class="kpi-sub-value text-muted">OFF</div>
                        </div>
                        <span id="kpiMistDot" class="status-dot offline"></span>
                    </div>
                </div>
                <div class="kpi-meta">
                    <span id="kpiActiveCyclesText" class="font-mono-tech">Fan: 0 • Mist: 0</span>
                    <span id="kpiLastSyncTime" class="font-mono-tech">--</span>
                </div>
            </div>
        </div>
    </div>

    <!-- Middle Grid: Chart + Summary Statistics (Left 8 cols) & Threshold Control (Right 4 cols) -->
    <div class="dashboard-main-grid">
        <div class="grid-col-8">
            <!-- Climate Telemetry Chart -->
            <div class="ios-card">
                <div class="card-header">
                    <div>
                        <h2 class="card-title">Climate Telemetry</h2>
                        <p class="card-subtitle">Temperature (°C), Heat Index (°C), and Humidity (%)</p>
                    </div>
                    <div class="chart-legend">
                        <span class="chart-legend-item"><span class="status-dot bg-blue-500"></span>Temp</span>
                        <span class="chart-legend-item"><span class="status-dot warning"></span>Heat Index</span>
                        <span class="chart-legend-item"><span class="status-dot cyan"></span>Humidity</span>
                    </div>
                </div>
                <div class="chart-box">
                    <canvas id="telemetryChart"></canvas>
                </div>
            </div>

            <!-- Summary Statistics Card -->
            <div class="ios-card">
                <div class="card-header">
                    <h3 class="card-title">Summary Statistics</h3>
                    <span id="sqlTotalSamplesBadge" class="font-mono-tech text-muted">0 Samples</span>
                </div>
                <div class="stat-mini-grid">
                    <div class="stat-mini-card">
                        <div class="stat-mini-label">Temp Min / Max</div>
                        <div id="statTempMinMax" class="stat-mini-value">-- / --</div>
                    </div>
                    <div class="stat-mini-card">
                        <div class="stat-mini-label">Temp Avg</div>
                        <div id="statTempAvg" class="stat-mini-value text-blue">--°C</div>
                    </div>
                    <div class="stat-mini-card">
                        <div class="stat-mini-label">Humidity Min / Max</div>
                        <div id="statHumMinMax" class="stat-mini-value">-- / --</div>
                    </div>
                    <div class="stat-mini-card">
                        <div class="stat-mini-label">Mean Heat Index</div>
                        <div id="statHeatIndexAvg" class="stat-mini-value text-amber">--°C</div>
                    </div>
                    <div class="stat-mini-card">
                        <div class="stat-mini-label">Active Cycles</div>
                        <div id="statActiveCount" class="stat-mini-value text-emerald">0</div>
                    </div>
                    <div class="stat-mini-card">
                        <div class="stat-mini-label">Fault Events</div>
                        <div id="statFaultCount" class="stat-mini-value text-red">0</div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Threshold Control & Actuator Override Stack -->
        <div class="grid-col-4 dashboard-side-stack">
            <div class="ios-card">
                <div class="card-header">
                    <div>
                        <h2 class="card-title">Threshold Control</h2>
                        <p class="card-subtitle">Node configuration parameters</p>
                    </div>
                    <span id="formAckStatusBadge" class="badge badge-online">ACKNOWLEDGED</span>
                </div>

                <form id="thresholdForm" onsubmit="saveThresholds(event)" class="form-stack">
                    <div class="form-group">
                        <div class="form-label-row">
                            <label for="inputTempThreshold" class="form-label">Temperature Limit (°C)</label>
                            <span class="form-hint">Fan Trigger</span>
                        </div>
                        <input type="number" step="0.1" min="15" max="50" id="inputTempThreshold" required class="form-input font-mono-tech">
                    </div>

                    <div class="form-row-2">
                        <div class="form-group">
                            <label for="inputHumidityMin" class="form-label">Humidity Min (%)</label>
                            <input type="number" step="0.5" min="20" max="90" id="inputHumidityMin" required class="form-input font-mono-tech">
                        </div>
                        <div class="form-group">
                            <label for="inputHumidityMax" class="form-label">Humidity Max (%)</label>
                            <input type="number" step="0.5" min="25" max="95" id="inputHumidityMax" required class="form-input font-mono-tech">
                        </div>
                    </div>

                    <div class="form-group">
                        <div class="form-label-row">
                            <label for="inputMaxMistSeconds" class="form-label">Max Mist Duration (sec)</label>
                            <span class="form-hint">10–600s</span>
                        </div>
                        <input type="number" step="5" min="10" max="600" id="inputMaxMistSeconds" required class="form-input font-mono-tech">
                    </div>

                    <button type="submit" id="saveSettingsBtn" class="btn btn-primary btn-block">
                        <i data-lucide="save" class="w-4 h-4"></i>
                        <span>Update Thresholds</span>
                    </button>
                </form>

                <div class="kpi-meta">
                    <span id="syncBannerTitle">Sync Status</span>
                    <span id="syncBannerTime" class="font-mono-tech text-white">--</span>
                </div>
            </div>

            <!-- Actuator Override Card -->
            <div class="ios-card">
                <div class="card-header">
                    <div>
                        <h2 class="card-title">Actuator Override</h2>
                        <p class="card-subtitle">Manual relay command channel</p>
                    </div>
                    <span id="overrideModeBadge" class="badge badge-info font-mono-tech">AUTO</span>
                </div>

                <div class="mode-segmented" role="group" aria-label="Actuator control mode">
                    <button type="button" id="btnModeAuto" class="mode-segment active" onclick="setControlMode('AUTO')">
                        AUTO
                    </button>
                    <button type="button" id="btnModeManual" class="mode-segment" onclick="setControlMode('MANUAL')">
                        MANUAL
                    </button>
                </div>

                <p id="overrideModeNote" class="override-note">Automatic threshold control active</p>

                <div class="override-list">
                    <div id="overrideFanRow" class="override-row disabled">
                        <div class="override-row-info">
                            <span class="override-row-title">Cooling Fan</span>
                            <span class="override-row-sub">Relay K1</span>
                        </div>
                        <div class="override-control-wrap">
                            <span id="toggleManualFanLabel" class="toggle-state-text font-mono-tech text-muted">OFF</span>
                            <button
                                type="button"
                                id="toggleManualFan"
                                class="toggle-switch"
                                role="switch"
                                aria-checked="false"
                                aria-label="Toggle Cooling Fan"
                                disabled
                                onclick="toggleManualActuator('fan')"
                            >
                                <span class="toggle-switch-thumb"></span>
                            </button>
                        </div>
                    </div>

                    <div id="overrideMistRow" class="override-row disabled">
                        <div class="override-row-info">
                            <span class="override-row-title">Mist Maker</span>
                            <span class="override-row-sub">Relay K2</span>
                        </div>
                        <div class="override-control-wrap">
                            <span id="toggleManualMistLabel" class="toggle-state-text font-mono-tech text-muted">OFF</span>
                            <button
                                type="button"
                                id="toggleManualMist"
                                class="toggle-switch"
                                role="switch"
                                aria-checked="false"
                                aria-label="Toggle Mist Maker"
                                disabled
                                onclick="toggleManualActuator('mist')"
                            >
                                <span class="toggle-switch-thumb"></span>
                            </button>
                        </div>
                    </div>
                </div>

                <div class="override-safety-note">
                    <i data-lucide="shield-alert" class="w-3.5 h-3.5 text-amber shrink-0"></i>
                    <span>Low-water and sensor fail-safes remain active in Manual Mode.</span>
                </div>
            </div>
        </div>
    </div>

    <!-- Bottom Grid: Recent Telemetry & Recent Alerts -->
    <div class="bottom-tables-grid">
        <div class="grid-col-8 ios-card">
            <div class="card-header">
                <h2 class="card-title">Recent Telemetry</h2>
                <span id="telemetryLogCountBadge" class="font-mono-tech text-muted">20 rows</span>
            </div>
            <div class="table-responsive">
                <table class="ios-table">
                    <thead>
                        <tr>
                            <th>Timestamp</th>
                            <th>Temp</th>
                            <th>Humidity</th>
                            <th>Heat Index</th>
                            <th>Water</th>
                            <th>Fan / Mist</th>
                            <th>State</th>
                        </tr>
                    </thead>
                    <tbody id="telemetryTableBody">
                        <tr><td colspan="7" class="text-muted">Loading telemetry...</td></tr>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="grid-col-4 ios-card">
            <div class="card-header">
                <h2 class="card-title">Recent Alerts</h2>
                <a href="alerts.php" class="auth-link">View All</a>
            </div>
            <div class="table-responsive">
                <table class="ios-table">
                    <thead>
                        <tr>
                            <th>Alert</th>
                            <th>Severity</th>
                            <th class="table-cell-right">Status</th>
                        </tr>
                    </thead>
                    <tbody id="overviewAlertsTableBody">
                        <tr><td colspan="3" class="text-muted">Loading alerts...</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</section>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
