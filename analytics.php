<?php
/**
 * AtmosSense — Operational Analytics & Telemetry Trends (analytics.php)
 * Enforces requireAuth(). Displays Analytics filter bar, Export CSV button,
 * Comfort KPIs, Trend Chart, Actuator Breakdown bars, and Operating State Doughnut Chart.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';

requireAuth();

$pageTitle = 'AtmosSense — Analytics Dashboard';
require_once __DIR__ . '/includes/header.php';

$analyticsUsers = [];
if ($userRole === 'admin') {
    $analyticsUsers = $pdo->query("SELECT id, username, role FROM users ORDER BY username ASC")->fetchAll();
}
?>

<?php if ($hasNoAssignedDevice): ?>
    <?php renderUnassignedDeviceCard(); ?>
<?php else: ?>
<section id="tab-analytics" class="page-section">
    <!-- Top Section Title + Filter Bar -->
    <div class="page-header">
        <div>
            <h1 class="page-title">Analytics Dashboard</h1>
            <p class="page-subtitle">Comprehensive operational analytics and cross-prototype comparison</p>
        </div>

        <div class="page-actions">
            <select
                id="analyticsDeviceSelect"
                onchange="handleAnalyticsFilterChange()"
                class="form-select-pill"
            >
                <?php if ($userRole === 'admin'): ?>
                    <option value="all">All Prototypes (System-Wide)</option>
                <?php endif; ?>
                <?php foreach ($authorizedDevices as $dev): ?>
                    <option value="<?= (int)$dev['id'] ?>" <?= (int)$dev['id'] === $initialDeviceId ? 'selected' : '' ?>>
                        <?= htmlspecialchars($dev['device_code'] . ' • ' . $dev['device_name'], ENT_QUOTES, 'UTF-8') ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <?php if ($userRole === 'admin'): ?>
                <select
                    id="analyticsUserSelect"
                    onchange="handleAnalyticsFilterChange()"
                    class="form-select-pill"
                >
                    <option value="0">All Users</option>
                    <?php foreach ($analyticsUsers as $au): ?>
                        <option value="<?= (int)$au['id'] ?>">
                            <?= htmlspecialchars($au['username'] . ' (' . $au['role'] . ')', ENT_QUOTES, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>

            <select
                id="analyticsRangeSelect"
                onchange="handleAnalyticsRangeChange()"
                class="form-select-pill"
            >
                <option value="all">All Samples</option>
                <option value="24h">Last 24 Hours</option>
                <option value="7d">Last 7 Days</option>
                <option value="30d">Last 30 Days</option>
                <option value="custom">Custom Dates</option>
            </select>

            <div id="analyticsCustomDateGroup" class="date-range-group hidden">
                <span class="date-range-label">From</span>
                <input
                    type="date"
                    id="analyticsStartDate"
                    onchange="handleAnalyticsDateChange('start')"
                    class="date-range-input"
                    title="Start Date"
                >
                <span class="date-range-sep" aria-hidden="true">&rarr;</span>
                <span class="date-range-label">To</span>
                <input
                    type="date"
                    id="analyticsEndDate"
                    onchange="handleAnalyticsDateChange('end')"
                    class="date-range-input"
                    title="End Date"
                >
            </div>

            <button type="button" onclick="downloadAnalyticsCsv()" class="btn btn-primary">
                <i data-lucide="download" class="w-3.5 h-3.5"></i>
                <span>Export CSV</span>
            </button>
        </div>
    </div>

    <!-- Active Scope & Time Range Metadata Strip -->
    <div class="scope-meta-bar">
        <span id="analyticsScopeBadge" class="badge badge-info">Scope: Loading...</span>
        <span id="analyticsRangeBadge" class="badge badge-offline font-mono-tech">Time Range: All Time</span>
    </div>

    <!-- 4 KPI Cards Row (Mobile-First Responsive Grid) -->
    <div class="kpi-grid-4">
        <div class="kpi-card">
            <div class="kpi-header">
                <span class="kpi-label"><i data-lucide="gauge" class="w-4 h-4 text-emerald"></i>Comfort Score</span>
            </div>
            <div class="kpi-well">
                <div id="anKpiComfort" class="kpi-value">--%</div>
                <div class="kpi-meta text-emerald">Target compliance</div>
            </div>
        </div>

        <div class="kpi-card">
            <div class="kpi-header">
                <span class="kpi-label"><i data-lucide="thermometer" class="w-4 h-4 text-blue"></i>Avg Temperature</span>
            </div>
            <div class="kpi-well">
                <div id="anKpiAvgTemp" class="kpi-value">--°C</div>
                <div id="anKpiTempRange" class="kpi-meta font-mono-tech">Range: --</div>
            </div>
        </div>

        <div class="kpi-card">
            <div class="kpi-header">
                <span class="kpi-label"><i data-lucide="droplets" class="w-4 h-4 text-cyan"></i>Avg Humidity</span>
            </div>
            <div class="kpi-well">
                <div id="anKpiAvgHum" class="kpi-value">--%</div>
                <div id="anKpiHumRange" class="kpi-meta font-mono-tech">Range: --</div>
            </div>
        </div>

        <div class="kpi-card">
            <div class="kpi-header">
                <span class="kpi-label"><i data-lucide="alert-octagon" class="w-4 h-4 text-red"></i>Fault Incidents</span>
            </div>
            <div class="kpi-well">
                <div id="anKpiFaults" class="kpi-value">00</div>
                <div id="anKpiSamples" class="kpi-meta font-mono-tech">0 total samples</div>
            </div>
        </div>
    </div>

    <!-- Middle Row: Trend Chart (8 cols) + Actuator Breakdown (4 cols) -->
    <div class="analytics-grid">
        <div class="grid-col-8 ios-card">
            <div class="card-header">
                <div>
                    <h2 class="card-title">Climate &amp; Comfort Trend</h2>
                    <p class="card-subtitle">Historical temperature, heat index, and humidity</p>
                </div>
            </div>
            <div class="chart-box">
                <canvas id="analyticsTrendChart"></canvas>
            </div>
        </div>

        <div class="grid-col-4 ios-card">
            <div>
                <h2 class="card-title">Actuator Breakdown</h2>
                <p class="card-subtitle">Duty cycle distribution</p>

                <div class="kpi-meta">
                    <span>Analyzed Readings</span>
                    <span id="anBreakdownTotal" class="stat-mini-value">0</span>
                </div>

                <div class="progress-stack">
                    <div>
                        <div class="progress-header">
                            <span>Cooling Fan</span>
                            <span id="anBarFanText" class="text-white font-mono-tech">0%</span>
                        </div>
                        <div class="progress-track">
                            <div id="anBarFanFill" class="progress-fill blue" style="width: 0%"></div>
                        </div>
                    </div>

                    <div>
                        <div class="progress-header">
                            <span>Mist Maker</span>
                            <span id="anBarMistText" class="text-white font-mono-tech">0%</span>
                        </div>
                        <div class="progress-track">
                            <div id="anBarMistFill" class="progress-fill cyan" style="width: 0%"></div>
                        </div>
                    </div>

                    <div>
                        <div class="progress-header">
                            <span>Standby (IDLE)</span>
                            <span id="anBarStandbyText" class="text-white font-mono-tech">0%</span>
                        </div>
                        <div class="progress-track">
                            <div id="anBarStandbyFill" class="progress-fill emerald" style="width: 0%"></div>
                        </div>
                    </div>

                    <div>
                        <div class="progress-header">
                            <span>Water Reservoir OK</span>
                            <span id="anBarWaterText" class="text-white font-mono-tech">0%</span>
                        </div>
                        <div class="progress-track">
                            <div id="anBarWaterFill" class="progress-fill emerald" style="width: 0%"></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Bottom Row: Operating State Distribution & Doughnut Chart -->
    <div class="analytics-grid">
        <div class="grid-col-8 ios-card">
            <div class="card-header">
                <h2 class="card-title">Operating State Summary</h2>
            </div>
            <div class="state-summary-grid">
                <div class="kpi-well">
                    <div class="stat-mini-label">IDLE State</div>
                    <div id="anStateIdleText" class="kpi-value">0</div>
                    <div class="kpi-meta">Normal monitoring</div>
                </div>
                <div class="kpi-well">
                    <div class="stat-mini-label">ACTIVE State</div>
                    <div id="anStateActiveText" class="kpi-value text-emerald">0</div>
                    <div class="kpi-meta">Fan or mist engaged</div>
                </div>
                <div class="kpi-well">
                    <div class="stat-mini-label">FAULT State</div>
                    <div id="anStateFaultText" class="kpi-value text-red">0</div>
                    <div class="kpi-meta">Safety interlock triggered</div>
                </div>
            </div>
        </div>

        <div class="grid-col-4 ios-card">
            <div>
                <h2 class="card-title">State Distribution</h2>
                <div class="chart-box-sm">
                    <canvas id="analyticsStateChart"></canvas>
                </div>
            </div>
            <div class="kpi-meta">
                <div>
                    <span class="stat-mini-label">Mean Heat Index</span>
                    <div id="anMeanHeatIndex" class="stat-mini-value text-amber">--°C</div>
                </div>
                <div class="table-cell-right">
                    <span class="stat-mini-label">Reservoir OK</span>
                    <div id="anReservoirUptime" class="stat-mini-value text-emerald">--%</div>
                </div>
            </div>
        </div>
    </div>

    <!-- Cross-Device Comparison Table -->
    <div id="analyticsComparisonCard" class="ios-card">
        <div class="card-header">
            <div>
                <h2 class="card-title">Cross-Device Comparison</h2>
                <p class="card-subtitle">Side-by-side performance across climate chambers</p>
            </div>
        </div>
        <div class="table-responsive">
            <table class="ios-table">
                <thead>
                    <tr>
                        <th>Prototype</th>
                        <th>Zone</th>
                        <th>Samples</th>
                        <th>Avg Temp</th>
                        <th>Min / Max Temp</th>
                        <th>Avg Humidity</th>
                        <th>Comfort Score</th>
                        <th class="table-cell-right">Faults</th>
                    </tr>
                </thead>
                <tbody id="analyticsComparisonBody">
                    <tr><td colspan="8" class="text-muted">Loading device comparison...</td></tr>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Detailed Telemetry History Table (Server-Side Paginated) -->
    <div id="analyticsHistoryCard" class="ios-card">
        <div class="card-header">
            <div>
                <h2 class="card-title">Detailed Telemetry History</h2>
                <p class="card-subtitle">Complete timestamped sensor inventory matching active filters</p>
            </div>
            <div class="page-actions">
                <select
                    id="analyticsHistoryStateSelect"
                    class="form-select-pill"
                    onchange="handleAnalyticsHistoryFilterChange()"
                    title="Filter history by operating state"
                >
                    <option value="ALL">All States</option>
                    <option value="IDLE">IDLE</option>
                    <option value="ACTIVE">ACTIVE</option>
                    <option value="FAULT">FAULT</option>
                </select>
                <select
                    id="analyticsHistoryPerPage"
                    class="form-select-pill"
                    onchange="handleAnalyticsHistoryFilterChange()"
                    title="Rows per page"
                >
                    <option value="15">15 / page</option>
                    <option value="25" selected>25 / page</option>
                    <option value="50">50 / page</option>
                    <option value="100">100 / page</option>
                </select>
                <span id="analyticsHistoryCountBadge" class="badge badge-offline font-mono-tech">0 records</span>
            </div>
        </div>
        <div class="table-responsive">
            <table class="ios-table">
                <thead>
                    <tr>
                        <th>Timestamp</th>
                        <th>Prototype</th>
                        <th>Temp</th>
                        <th>Humidity</th>
                        <th>Heat Index</th>
                        <th>Water</th>
                        <th>Fan / Mist</th>
                        <th>State / Fault</th>
                    </tr>
                </thead>
                <tbody id="analyticsHistoryBody">
                    <tr><td colspan="8" class="text-muted">Loading telemetry history...</td></tr>
                </tbody>
            </table>
        </div>
        <div class="pagination-bar">
            <span id="analyticsHistoryRangeText" class="card-subtitle font-mono-tech">Showing 0-0 of 0 records</span>
            <div class="pagination-controls">
                <button
                    type="button"
                    id="analyticsHistoryPrevBtn"
                    class="btn btn-secondary btn-sm"
                    onclick="changeAnalyticsHistoryPage(-1)"
                    disabled
                >
                    Prev
                </button>
                <span id="analyticsHistoryPageText" class="font-mono-tech text-muted">Page 1 of 1</span>
                <button
                    type="button"
                    id="analyticsHistoryNextBtn"
                    class="btn btn-secondary btn-sm"
                    onclick="changeAnalyticsHistoryPage(1)"
                    disabled
                >
                    Next
                </button>
            </div>
        </div>
    </div>
</section>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
