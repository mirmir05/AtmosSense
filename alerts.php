<?php
/**
 * AtmosSense — System Alerts & Incident Management (alerts.php)
 * Enforces requireAuth(). Displays System Alerts KPI cards, filter tabs,
 * Alerts table, and Create/Manage Alert Rules modals.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';

requireAuth();

$pageTitle = 'AtmosSense — System Alerts';
require_once __DIR__ . '/includes/header.php';
?>

<?php if ($hasNoAssignedDevice): ?>
    <?php renderUnassignedDeviceCard(); ?>
<?php else: ?>
<section id="tab-alerts" class="page-section">
    <!-- Top Section Title + Action Buttons -->
    <div class="page-header">
        <div>
            <h1 class="page-title">System Alerts</h1>
            <p class="page-subtitle">Real-time monitoring and incident management</p>
        </div>
        <div class="page-actions">
            <button type="button" onclick="openManageRulesModal()" class="btn btn-secondary">
                <i data-lucide="list-checks" class="w-3.5 h-3.5"></i>
                <span>Rules</span>
            </button>
            <button type="button" onclick="openCreateRuleModal()" class="btn btn-primary">
                <i data-lucide="plus" class="w-3.5 h-3.5"></i>
                <span>Create Alert Rule</span>
            </button>
        </div>
    </div>

    <!-- 4 KPI Cards Row (Mobile-First Responsive Grid) -->
    <div class="kpi-grid-4">
        <div class="kpi-card">
            <div class="kpi-header">
                <span class="kpi-label"><i data-lucide="bell" class="w-4 h-4 text-blue"></i>Total Alerts</span>
            </div>
            <div class="kpi-well">
                <div id="alertKpiTotal" class="kpi-value">00</div>
                <div class="kpi-meta text-emerald">All recorded incidents</div>
            </div>
        </div>

        <div class="kpi-card">
            <div class="kpi-header">
                <span class="kpi-label"><i data-lucide="flame" class="w-4 h-4 text-red"></i>Critical</span>
            </div>
            <div class="kpi-well">
                <div id="alertKpiCritical" class="kpi-value text-red">00</div>
                <div class="kpi-meta">Active critical</div>
            </div>
        </div>

        <div class="kpi-card">
            <div class="kpi-header">
                <span class="kpi-label"><i data-lucide="zap" class="w-4 h-4 text-amber"></i>Warnings</span>
            </div>
            <div class="kpi-well">
                <div id="alertKpiWarning" class="kpi-value text-amber">00</div>
                <div class="kpi-meta">Active warnings</div>
            </div>
        </div>

        <div class="kpi-card">
            <div class="kpi-header">
                <span class="kpi-label"><i data-lucide="check-circle-2" class="w-4 h-4 text-emerald"></i>Resolved</span>
            </div>
            <div class="kpi-well">
                <div id="alertKpiResolved" class="kpi-value text-emerald">00</div>
                <div class="kpi-meta text-emerald">Acknowledged</div>
            </div>
        </div>
    </div>

    <!-- Filter Bar + Alerts Table -->
    <div class="ios-card">
        <div class="filter-bar">
            <div class="filter-tabs">
                <button type="button" onclick="setAlertStatusFilter('Active')" id="alertFilter-Active" class="filter-tab active">Active</button>
                <button type="button" onclick="setAlertStatusFilter('Resolved')" id="alertFilter-Resolved" class="filter-tab">Resolved</button>
                <button type="button" onclick="setAlertStatusFilter('Archived')" id="alertFilter-Archived" class="filter-tab">Archived</button>
                <button type="button" onclick="setAlertStatusFilter('ALL')" id="alertFilter-ALL" class="filter-tab">All</button>
            </div>

            <div class="header-search">
                <i data-lucide="search" class="header-search-icon"></i>
                <input
                    type="text"
                    id="alertSearchInput"
                    oninput="renderAlertsTable()"
                    placeholder="Search Alert"
                    class="header-search-input"
                >
            </div>
        </div>

        <div class="table-responsive">
            <table class="ios-table">
                <thead>
                    <tr>
                        <th>Alert Details</th>
                        <th>Source / Device</th>
                        <th>Timestamp</th>
                        <th>Severity</th>
                        <th>Status</th>
                        <th class="table-cell-right">Action</th>
                    </tr>
                </thead>
                <tbody id="fullAlertsTableBody">
                    <tr><td colspan="6" class="text-muted">Loading alerts...</td></tr>
                </tbody>
            </table>
        </div>
    </div>
</section>

<!-- Create Alert Rule Modal -->
<div id="createRuleModal" class="modal-backdrop hidden">
    <div class="modal-card">
        <div class="modal-header">
            <h3 class="modal-title">Create Alert Rule</h3>
            <button type="button" onclick="closeCreateRuleModal()" class="modal-close">
                <i data-lucide="x" class="w-5 h-5"></i>
            </button>
        </div>

        <form onsubmit="submitNewRule(event)" class="modal-body">
            <div class="form-group">
                <label class="form-label">Device</label>
                <select id="ruleDeviceId" class="form-select">
                    <?php foreach ($authorizedDevices as $dev): ?>
                        <option value="<?= (int)$dev['id'] ?>"><?= htmlspecialchars($dev['device_code'] . ' • ' . $dev['device_name'], ENT_QUOTES, 'UTF-8') ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label class="form-label">Rule Name</label>
                <input type="text" id="ruleName" required placeholder="e.g. High Chamber Temp" class="form-input">
            </div>
            <div class="form-row-3">
                <div class="form-group">
                    <label class="form-label">Metric</label>
                    <select id="ruleMetric" onchange="handleRuleMetricChange()" class="form-select">
                        <option value="temperature">Temp (°C)</option>
                        <option value="humidity">Humidity (%)</option>
                        <option value="water_level">Water Level</option>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label">Operator</label>
                    <select id="ruleOperator" class="form-select font-mono-tech">
                        <option value=">">&gt;</option>
                        <option value="<">&lt;</option>
                        <option value="=">=</option>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label">Threshold</label>
                    <input type="text" id="ruleThreshold" required value="30.0" class="form-input font-mono-tech">
                </div>
            </div>
            <div class="form-group">
                <label class="form-label">Severity</label>
                <select id="ruleSeverity" class="form-select">
                    <option value="Warning">Warning</option>
                    <option value="Critical">Critical</option>
                    <option value="Info">Info</option>
                </select>
            </div>
            <button type="submit" class="btn btn-primary btn-block">
                Save Rule
            </button>
        </form>
    </div>
</div>

<!-- Manage Rules Modal -->
<div id="manageRulesModal" class="modal-backdrop hidden">
    <div class="modal-card modal-card-lg">
        <div class="modal-header">
            <h3 class="modal-title">Alert Rules</h3>
            <button type="button" onclick="closeManageRulesModal()" class="modal-close">
                <i data-lucide="x" class="w-5 h-5"></i>
            </button>
        </div>
        <div id="rulesModalList" class="modal-body">
            <!-- Populated by assets/js/app.js -->
        </div>
    </div>
</div>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
