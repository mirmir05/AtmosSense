<?php
/**
 * AtmosSense — Admin System Overview, Team Management & Device Assignments (admin.php)
 * Strictly enforces requireAdmin($pdo) at the top of the file (redirects non-admins to dashboard.php).
 */

declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';

requireAdmin($pdo);

$pageTitle = 'AtmosSense — System & Team Management';
require_once __DIR__ . '/includes/header.php';
?>

<section id="tab-team" class="page-section">
    <!-- Top Section Title + Add Operator Button -->
    <div class="page-header">
        <div>
            <h1 class="page-title">System &amp; Team Management</h1>
            <p class="page-subtitle">Fleet-wide overview, operator roles, device assignments, and audit trail</p>
        </div>
        <button type="button" onclick="openCreateUserModal()" class="btn btn-primary">
            <i data-lucide="user-plus" class="w-3.5 h-3.5"></i>
            <span>Add Operator</span>
        </button>
    </div>

    <!-- System Overview 4 KPI Cards Row -->
    <div class="kpi-grid-4">
        <div class="kpi-card">
            <div class="kpi-header">
                <span class="kpi-label"><i data-lucide="users" class="w-4 h-4 text-blue"></i>Registered Users</span>
            </div>
            <div class="kpi-well">
                <div id="adminKpiTotalUsers" class="kpi-value">00</div>
                <div id="adminKpiActiveUsers" class="kpi-meta text-emerald">0 active operators</div>
            </div>
        </div>

        <div class="kpi-card">
            <div class="kpi-header">
                <span class="kpi-label"><i data-lucide="cpu" class="w-4 h-4 text-cyan"></i>Total Prototypes</span>
            </div>
            <div class="kpi-well">
                <div id="adminKpiTotalDevices" class="kpi-value">00</div>
                <div class="kpi-meta">Registered ESP32 nodes</div>
            </div>
        </div>

        <div class="kpi-card">
            <div class="kpi-header">
                <span class="kpi-label"><i data-lucide="wifi" class="w-4 h-4 text-emerald"></i>Online Devices</span>
            </div>
            <div class="kpi-well">
                <div id="adminKpiOnlineDevices" class="kpi-value text-emerald">00</div>
                <div class="kpi-meta">Heartbeat &le; 15s</div>
            </div>
        </div>

        <div class="kpi-card">
            <div class="kpi-header">
                <span class="kpi-label"><i data-lucide="alert-triangle" class="w-4 h-4 text-amber"></i>Active Alerts</span>
            </div>
            <div class="kpi-well">
                <div id="adminKpiActiveAlerts" class="kpi-value text-amber">00</div>
                <div id="adminKpiOfflineDevices" class="kpi-meta">0 offline devices</div>
            </div>
        </div>
    </div>

    <!-- Operators Table -->
    <div class="ios-card">
        <div class="card-header">
            <div>
                <h2 class="card-title">Operators &amp; Device Assignments</h2>
                <p class="card-subtitle">Manage RBAC accounts and per-device authorization boundaries</p>
            </div>
        </div>
        <div class="table-responsive">
            <table class="ios-table">
                <thead>
                    <tr>
                        <th>Operator</th>
                        <th>Role</th>
                        <th>Status</th>
                        <th>Assigned Devices</th>
                        <th class="table-cell-right">Actions</th>
                    </tr>
                </thead>
                <tbody id="teamTableBody">
                    <tr><td colspan="5" class="text-muted">Loading users...</td></tr>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Recent System Activity Card -->
    <div class="ios-card">
        <div class="card-header">
            <div>
                <h2 class="card-title">Recent System Activity</h2>
                <p class="card-subtitle">Latest audit entries across authentication, hardware sync, and administration</p>
            </div>
            <div class="page-actions">
                <select
                    id="adminActivityUserSelect"
                    class="form-select-pill"
                    onchange="handleAdminActivityFilterChange()"
                    title="Filter by user"
                >
                    <option value="0">All Users</option>
                    <option value="-1">System / Hardware</option>
                </select>
                <select
                    id="adminActivityActionSelect"
                    class="form-select-pill"
                    onchange="handleAdminActivityFilterChange()"
                    title="Filter by action type"
                >
                    <option value="ALL">All Actions</option>
                </select>
                <select
                    id="adminActivityRangeSelect"
                    class="form-select-pill"
                    onchange="handleAdminActivityFilterChange()"
                    title="Filter by timeframe"
                >
                    <option value="all">All Time</option>
                    <option value="24h">Last 24 Hours</option>
                    <option value="7d">Last 7 Days</option>
                    <option value="30d">Last 30 Days</option>
                </select>
                <select
                    id="adminActivityPerPage"
                    class="form-select-pill"
                    onchange="handleAdminActivityFilterChange()"
                    title="Rows per page"
                >
                    <option value="15" selected>15 / page</option>
                    <option value="25">25 / page</option>
                    <option value="50">50 / page</option>
                    <option value="100">100 / page</option>
                </select>
                <span id="adminActivityCountBadge" class="badge badge-offline font-mono-tech">0 logs</span>
                <button
                    type="button"
                    onclick="downloadAdminActivityCsv()"
                    class="btn btn-secondary btn-sm"
                >
                    <i data-lucide="download" class="w-3.5 h-3.5"></i>
                    <span>Export CSV</span>
                </button>
            </div>
        </div>
        <div class="table-responsive">
            <table class="ios-table">
                <thead>
                    <tr>
                        <th>Timestamp</th>
                        <th>User</th>
                        <th>Device</th>
                        <th>Action</th>
                        <th>Details</th>
                    </tr>
                </thead>
                <tbody id="adminActivityTableBody">
                    <tr><td colspan="5" class="text-muted">Loading activity logs...</td></tr>
                </tbody>
            </table>
        </div>
        <div class="pagination-bar">
            <span id="adminActivityRangeText" class="card-subtitle font-mono-tech">Showing 0-0 of 0 entries</span>
            <div class="pagination-controls">
                <button
                    type="button"
                    id="adminActivityPrevBtn"
                    class="btn btn-secondary btn-sm"
                    onclick="changeAdminActivityPage(-1)"
                    disabled
                >
                    Prev
                </button>
                <span id="adminActivityPageText" class="font-mono-tech text-muted">Page 1 of 1</span>
                <button
                    type="button"
                    id="adminActivityNextBtn"
                    class="btn btn-secondary btn-sm"
                    onclick="changeAdminActivityPage(1)"
                    disabled
                >
                    Next
                </button>
            </div>
        </div>
    </div>
</section>

<!-- Add Operator Modal -->
<div id="createUserModal" class="modal-backdrop hidden">
    <div class="modal-card">
        <div class="modal-header">
            <h3 class="modal-title">Add Operator</h3>
            <button type="button" onclick="closeCreateUserModal()" class="modal-close">
                <i data-lucide="x" class="w-5 h-5"></i>
            </button>
        </div>
        <form onsubmit="submitNewOperator(event)" class="modal-body">
            <div class="form-group">
                <label class="form-label">Username</label>
                <input type="text" id="newOpUsername" required class="form-input">
            </div>
            <div class="form-group">
                <label class="form-label">Email</label>
                <input type="email" id="newOpEmail" required class="form-input">
            </div>
            <div class="form-group">
                <label class="form-label">Password</label>
                <input type="password" id="newOpPassword" required minlength="6" class="form-input">
            </div>
            <div class="form-row-2">
                <div class="form-group">
                    <label class="form-label">Role</label>
                    <select id="newOpRole" class="form-select">
                        <option value="user">User</option>
                        <option value="admin">Admin</option>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label">Initial Device</label>
                    <select id="newOpDevice" class="form-select">
                        <option value="0">None</option>
                        <?php foreach ($allSystemDevices as $sysDev): ?>
                            <option value="<?= (int)$sysDev['id'] ?>"><?= htmlspecialchars($sysDev['device_code'], ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <button type="submit" class="btn btn-primary btn-block">
                Create Operator
            </button>
        </form>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
