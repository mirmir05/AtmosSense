<?php
/**
 * AtmosSense — Device Management Page (devices.php)
 * Enforces requireAuth(). Displays Device Management KPI cards,
 * System Performance gauges, and All Authorized Devices table.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';

requireAuth();

$pageTitle = 'AtmosSense — Device Management';
require_once __DIR__ . '/includes/header.php';
?>

<?php if ($hasNoAssignedDevice): ?>
    <?php renderUnassignedDeviceCard(); ?>
<?php else: ?>
<section id="tab-devices" class="page-section">
    <!-- Top Section Title + Action Buttons -->
    <div class="page-header">
        <div>
            <h1 class="page-title">Device Management</h1>
            <p class="page-subtitle">Monitor and manage all connected IoT devices</p>
        </div>
        <div class="page-actions">
            <button type="button" onclick="exportTelemetryCsv()" class="btn btn-secondary">
                <i data-lucide="download" class="w-3.5 h-3.5"></i>
                <span>Export</span>
            </button>
            <?php if ($userRole === 'admin'): ?>
                <button type="button" onclick="openCreateDeviceModal()" class="btn btn-primary">
                    <i data-lucide="plus" class="w-3.5 h-3.5"></i>
                    <span>Add Device</span>
                </button>
            <?php endif; ?>
        </div>
    </div>

    <!-- 4 KPI Cards Row (Mobile-First Responsive Grid) -->
    <div class="kpi-grid-4">
        <div class="kpi-card">
            <div class="kpi-header">
                <span class="kpi-label"><i data-lucide="radio" class="w-4 h-4 text-blue"></i>Active Devices</span>
            </div>
            <div class="kpi-well">
                <div id="devKpiTotal" class="kpi-value">00</div>
                <div class="kpi-meta text-emerald">Assigned nodes</div>
            </div>
        </div>

        <div class="kpi-card">
            <div class="kpi-header">
                <span class="kpi-label"><i data-lucide="wifi" class="w-4 h-4 text-emerald"></i>Online</span>
            </div>
            <div class="kpi-well">
                <div id="devKpiOnline" class="kpi-value text-emerald">00</div>
                <div class="kpi-meta">Heartbeat &le; 15s</div>
            </div>
        </div>

        <div class="kpi-card">
            <div class="kpi-header">
                <span class="kpi-label"><i data-lucide="alert-triangle" class="w-4 h-4 text-amber"></i>Warning</span>
            </div>
            <div class="kpi-well">
                <div id="devKpiWarning" class="kpi-value text-amber">00</div>
                <div class="kpi-meta">Active / Fault</div>
            </div>
        </div>

        <div class="kpi-card">
            <div class="kpi-header">
                <span class="kpi-label"><i data-lucide="wifi-off" class="w-4 h-4 text-muted"></i>Offline</span>
            </div>
            <div class="kpi-well">
                <div id="devKpiStale" class="kpi-value">00</div>
                <div class="kpi-meta">Heartbeat &gt; 15s</div>
            </div>
        </div>
    </div>

    <!-- System Performance Gauges -->
    <div class="ios-card">
        <div class="card-header">
            <h2 class="card-title">System Performance</h2>
        </div>
        <div id="zoneHealthGrid" class="zone-health-grid">
            <!-- Populated by assets/js/app.js -->
        </div>
    </div>

    <!-- All Authorized Devices Table -->
    <div class="ios-card">
        <div class="card-header">
            <h2 class="card-title">All Devices</h2>
        </div>
        <div class="table-responsive">
            <table class="ios-table">
                <thead>
                    <tr>
                        <th>Device</th>
                        <th>Type</th>
                        <th>Zone</th>
                        <th>Status</th>
                        <th>Sync ACK</th>
                        <th>Health</th>
                        <th>Uptime</th>
                        <th>Temp / RH</th>
                        <th>Actuators</th>
                        <th class="table-cell-right">Action</th>
                    </tr>
                </thead>
                <tbody id="authorizedDevicesTableBody">
                    <tr><td colspan="10" class="text-muted">Loading devices...</td></tr>
                </tbody>
            </table>
        </div>
    </div>
</section>

<?php if ($userRole === 'admin'): ?>
<!-- Admin Create Prototype Modal -->
<div id="createDeviceModal" class="modal-backdrop hidden">
    <div class="modal-card">
        <div class="modal-header">
            <h3 class="modal-title">Add Prototype Device</h3>
            <button type="button" onclick="closeCreateDeviceModal()" class="modal-close">
                <i data-lucide="x" class="w-5 h-5"></i>
            </button>
        </div>
        <form onsubmit="submitCreateDevice(event)" class="modal-body">
            <div class="form-group">
                <label for="newDevCode" class="form-label">Device Code</label>
                <input type="text" id="newDevCode" required placeholder="e.g. ATMOS-03" class="form-input font-mono-tech">
            </div>
            <div class="form-group">
                <label for="newDevName" class="form-label">Device Name</label>
                <input type="text" id="newDevName" required placeholder="e.g. Chamber Gamma-03" class="form-input">
            </div>
            <div class="form-group">
                <label for="newDevType" class="form-label">Device Type</label>
                <input type="text" id="newDevType" required value="ESP32 Climate Node" class="form-input">
            </div>
            <div class="form-group">
                <label for="newDevZone" class="form-label">Zone / Location</label>
                <input type="text" id="newDevZone" required placeholder="e.g. Cleanroom East" class="form-input">
            </div>
            <button type="submit" class="btn btn-primary btn-block">
                Create Prototype
            </button>
        </form>
    </div>
</div>

<!-- Admin Edit Prototype Modal -->
<div id="editDeviceModal" class="modal-backdrop hidden">
    <div class="modal-card">
        <div class="modal-header">
            <h3 class="modal-title">Edit Prototype Device</h3>
            <button type="button" onclick="closeEditDeviceModal()" class="modal-close">
                <i data-lucide="x" class="w-5 h-5"></i>
            </button>
        </div>
        <form onsubmit="submitEditDevice(event)" class="modal-body">
            <input type="hidden" id="editDevId">
            <div class="form-group">
                <label for="editDevCode" class="form-label">Device Code</label>
                <input type="text" id="editDevCode" readonly class="form-input font-mono-tech text-muted">
            </div>
            <div class="form-group">
                <label for="editDevName" class="form-label">Device Name</label>
                <input type="text" id="editDevName" required class="form-input">
            </div>
            <div class="form-group">
                <label for="editDevType" class="form-label">Device Type</label>
                <input type="text" id="editDevType" required class="form-input">
            </div>
            <div class="form-group">
                <label for="editDevZone" class="form-label">Zone / Location</label>
                <input type="text" id="editDevZone" required class="form-input">
            </div>
            <button type="submit" class="btn btn-primary btn-block">
                Save Changes
            </button>
        </form>
    </div>
</div>
<?php endif; ?>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
