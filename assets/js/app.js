/**
 * AtmosSense — External Frontend Application Controller (assets/js/app.js)
 *
 * Uses DOM page-detection guards so only charts, tables, and polling loops
 * relevant to the active PHP page are initialized.
 */

if (typeof lucide !== 'undefined') {
    lucide.createIcons();
}

const bodyEl = document.body;
const isAdminUser = bodyEl?.getAttribute('data-is-admin') === '1';

// Resolve active device ID (URL query param -> sessionStorage -> PHP initial attribute)
const urlParams = new URLSearchParams(window.location.search);
const urlDeviceId = parseInt(urlParams.get('device_id') || '0', 10);
const storedDeviceId = parseInt(sessionStorage.getItem('atmossense_device_id') || '0', 10);
const defaultDeviceId = parseInt(bodyEl?.getAttribute('data-initial-device-id') || '0', 10);
const hasNoAssignedDevices = (defaultDeviceId === 0 && !isAdminUser);

let currentDeviceId = defaultDeviceId;
const selectorEl = document.getElementById('deviceSelector');
if (!hasNoAssignedDevices) {
    if (urlDeviceId > 0 && selectorEl && selectorEl.querySelector(`option[value="${urlDeviceId}"]`)) {
        currentDeviceId = urlDeviceId;
    } else if (storedDeviceId > 0 && selectorEl && selectorEl.querySelector(`option[value="${storedDeviceId}"]`)) {
        currentDeviceId = storedDeviceId;
    }
    if (selectorEl && currentDeviceId > 0) {
        selectorEl.value = String(currentDeviceId);
    }
    if (currentDeviceId > 0) {
        sessionStorage.setItem('atmossense_device_id', String(currentDeviceId));
    }
}

let currentDeviceCode = 'ATMOS-01';
let telemetryChart = null;
let analyticsTrendChart = null;
let analyticsStateChart = null;
let latestTelemetryCache = [];
let latestFleetCache = [];
let allAlertsCache = [];
let allRulesCache = [];
let currentAlertStatusFilter = 'Active';
let isEditingThresholds = false;
let aiSuggestedThresholds = null;
let aiLoadedDeviceId = 0;
let currentControlState = {
    control_mode: 'AUTO',
    manual_fan: 'OFF',
    manual_mist: 'OFF',
    isUpdating: false
};

// Guard threshold form inputs from being overwritten while user is typing
['inputTempThreshold', 'inputHumidityMin', 'inputHumidityMax', 'inputMaxMistSeconds'].forEach(id => {
    const el = document.getElementById(id);
    if (el) {
        el.addEventListener('focus', () => { isEditingThresholds = true; });
        el.addEventListener('blur', () => { isEditingThresholds = false; });
    }
});

/**
 * Toggle mobile off-canvas navigation drawer
 */
function toggleMobileSidebar(open) {
    const sidebar = document.getElementById('appSidebar');
    const backdrop = document.getElementById('sidebarBackdrop');
    if (!sidebar || !backdrop) return;
    if (open) {
        sidebar.classList.add('open');
        backdrop.classList.remove('hidden');
    } else {
        sidebar.classList.remove('open');
        backdrop.classList.add('hidden');
    }
}

/**
 * Show toast notification
 */
function showToast(title, message, type = 'info') {
    const container = document.getElementById('toastContainer');
    if (!container) return;
    const badgeClass = {
        success: 'badge-online',
        warning: 'badge-warning',
        error:   'badge-critical',
        info:    'badge-info'
    };
    const toast = document.createElement('div');
    toast.className = `toast-card ${badgeClass[type] || badgeClass.info}`;
    toast.innerHTML = `
        <div class="kpi-main-row">
            <div>
                <div class="text-white">${escapeHtml(title)}</div>
                <div class="card-subtitle">${escapeHtml(message)}</div>
            </div>
            <button onclick="this.parentElement.parentElement.remove()" class="modal-close">✕</button>
        </div>
    `;
    container.appendChild(toast);
    setTimeout(() => { if (toast.parentElement) toast.remove(); }, 4500);
}

function escapeHtml(str) {
    if (str === null || str === undefined) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

function getSeverityBadge(severity) {
    if (severity === 'Critical') {
        return '<span class="badge badge-critical"><span class="status-dot critical"></span>Critical</span>';
    }
    if (severity === 'Warning') {
        return '<span class="badge badge-warning"><span class="status-dot warning"></span>Warning</span>';
    }
    return '<span class="badge badge-info"><span class="status-dot bg-blue-400"></span>Info</span>';
}

function renderKvRow(label, valueHtml, valueClass = '') {
    return `
        <div class="kv-row">
            <span class="kv-label">${escapeHtml(label)}</span>
            <span class="kv-value ${valueClass}">${valueHtml}</span>
        </div>
    `;
}

function renderSingleLiveSnapshot(container, deviceName, deviceCode, latest) {
    if (!container || !latest) return;
    container.innerHTML = [
        renderKvRow('Node', `${escapeHtml(deviceName)} (${escapeHtml(deviceCode)})`),
        renderKvRow('Temperature', `${Number(latest.temperature).toFixed(1)}°C`),
        renderKvRow('Heat Index', `${Number(latest.heat_index).toFixed(1)}°C`, 'text-amber'),
        renderKvRow('Humidity', `${Number(latest.humidity).toFixed(1)}% RH`, 'text-cyan'),
        renderKvRow('Water / State', `${escapeHtml(latest.water_level)} • ${escapeHtml(latest.system_state)}`),
        renderKvRow('Actuators', `Fan ${escapeHtml(latest.fan_status)} / Mist ${escapeHtml(latest.mist_status)}`)
    ].join('');
}

// ============================================================================
// MODAL CONTROLLERS
// ============================================================================
function openSimulatorModal() {
    const m = document.getElementById('simulatorModal');
    if (m) {
        m.classList.remove('hidden');
        m.classList.add('flex');
    }
}
function closeSimulatorModal() {
    const m = document.getElementById('simulatorModal');
    if (m) {
        m.classList.add('hidden');
        m.classList.remove('flex');
    }
}
function openCreateRuleModal() {
    const m = document.getElementById('createRuleModal');
    if (m) {
        m.classList.remove('hidden');
        m.classList.add('flex');
    }
}
function closeCreateRuleModal() {
    const m = document.getElementById('createRuleModal');
    if (m) {
        m.classList.add('hidden');
        m.classList.remove('flex');
    }
}
function openManageRulesModal() {
    fetchAlertsData();
    const m = document.getElementById('manageRulesModal');
    if (m) {
        m.classList.remove('hidden');
        m.classList.add('flex');
    }
}
function closeManageRulesModal() {
    const m = document.getElementById('manageRulesModal');
    if (m) {
        m.classList.add('hidden');
        m.classList.remove('flex');
    }
}
const openRulesModal = openManageRulesModal;
const closeRulesModal = closeManageRulesModal;

function openCreateUserModal() {
    const m = document.getElementById('createUserModal');
    if (m) {
        m.classList.remove('hidden');
        m.classList.add('flex');
    }
}
function closeCreateUserModal() {
    const m = document.getElementById('createUserModal');
    if (m) {
        m.classList.add('hidden');
        m.classList.remove('flex');
    }
}
function openCreateDeviceModal() {
    const m = document.getElementById('createDeviceModal');
    if (m) {
        m.classList.remove('hidden');
        m.classList.add('flex');
    }
}
function closeCreateDeviceModal() {
    const m = document.getElementById('createDeviceModal');
    if (m) {
        m.classList.add('hidden');
        m.classList.remove('flex');
    }
}
function openEditDeviceModal(deviceId) {
    const node = latestFleetCache.find(d => Number(d.id) === Number(deviceId));
    if (!node) return;
    document.getElementById('editDevId').value = String(node.id);
    document.getElementById('editDevCode').value = node.device_code || '';
    document.getElementById('editDevName').value = node.device_name || '';
    document.getElementById('editDevType').value = node.device_type || 'ESP32 Climate Node';
    document.getElementById('editDevZone').value = node.zone || '';
    const m = document.getElementById('editDeviceModal');
    if (m) {
        m.classList.remove('hidden');
        m.classList.add('flex');
    }
}
function closeEditDeviceModal() {
    const m = document.getElementById('editDeviceModal');
    if (m) {
        m.classList.add('hidden');
        m.classList.remove('flex');
    }
}

// ============================================================================
// DEVICE SWITCHING & HEADER STATUS
// ============================================================================
function handleDeviceChange(deviceId) {
    currentDeviceId = parseInt(deviceId, 10);
    sessionStorage.setItem('atmossense_device_id', String(currentDeviceId));
    isEditingThresholds = false;

    const anSelect = document.getElementById('analyticsDeviceSelect');
    if (anSelect && anSelect.value !== 'all') {
        anSelect.value = String(currentDeviceId);
    }

    fetchDashboardData(true);
    if (document.getElementById('analyticsTrendChart') && anSelect && anSelect.value !== 'all') {
        analyticsHistoryPage = 1;
        fetchAnalyticsData();
    }
    const aiScope = document.getElementById('aiScopeSelect')?.value || 'device';
    if (document.getElementById('aiTrendText') && aiScope !== 'all') {
        fetchAiInsights(false);
    }
}

function refreshCurrentPage() {
    fetchDashboardData(true);
    if (document.getElementById('fullAlertsTableBody')) fetchAlertsData();
    if (document.getElementById('analyticsTrendChart')) fetchAnalyticsData();
    if (document.getElementById('aiTrendText')) fetchAiInsights(false);
    if (document.getElementById('teamTableBody')) fetchTeamData();
}

function selectNodeFromTable(deviceId) {
    sessionStorage.setItem('atmossense_device_id', String(deviceId));
    window.location.href = `dashboard.php?device_id=${encodeURIComponent(deviceId)}`;
}

// ============================================================================
// CHART INITIALIZERS (Guarded by DOM Presence)
// ============================================================================
function getBaseLineChartOptions() {
    return {
        responsive: true,
        maintainAspectRatio: false,
        interaction: { mode: 'index', intersect: false },
        plugins: {
            legend: { display: false },
            tooltip: {
                backgroundColor: '#0F172A',
                borderColor: '#1E293B',
                borderWidth: 1,
                titleColor: '#F8FAFC',
                bodyColor: '#CBD5E1',
                padding: 10
            }
        },
        scales: {
            x: {
                grid: { color: 'rgba(30, 41, 59, 0.45)' },
                ticks: { color: '#64748B', font: { size: 10, family: 'JetBrains Mono' }, autoSkip: true, maxTicksLimit: 10 }
            },
            y: {
                grid: { color: 'rgba(30, 41, 59, 0.45)' },
                ticks: { color: '#64748B', font: { size: 10, family: 'JetBrains Mono' } }
            }
        }
    };
}

function initOverviewChart() {
    const canvas = document.getElementById('telemetryChart');
    if (!canvas) return;
    const ctx = canvas.getContext('2d');

    const gradTemp = ctx.createLinearGradient(0, 0, 0, 280);
    gradTemp.addColorStop(0, 'rgba(37, 99, 235, 0.42)');
    gradTemp.addColorStop(1, 'rgba(37, 99, 235, 0.0)');

    const gradHi = ctx.createLinearGradient(0, 0, 0, 280);
    gradHi.addColorStop(0, 'rgba(245, 158, 11, 0.25)');
    gradHi.addColorStop(1, 'rgba(245, 158, 11, 0.0)');

    const gradHum = ctx.createLinearGradient(0, 0, 0, 280);
    gradHum.addColorStop(0, 'rgba(6, 182, 212, 0.22)');
    gradHum.addColorStop(1, 'rgba(6, 182, 212, 0.0)');

    telemetryChart = new Chart(ctx, {
        type: 'line',
        data: {
            labels: [],
            datasets: [
                { label: 'Temperature (°C)', data: [], borderColor: '#3B82F6', backgroundColor: gradTemp, borderWidth: 2.5, pointRadius: 2, tension: 0.35, fill: true },
                { label: 'Heat Index (°C)', data: [], borderColor: '#F59E0B', backgroundColor: gradHi, borderWidth: 2, borderDash: [4, 4], pointRadius: 1.5, tension: 0.35, fill: true },
                { label: 'Humidity (%)', data: [], borderColor: '#06B6D4', backgroundColor: gradHum, borderWidth: 2, pointRadius: 1.5, tension: 0.35, fill: true }
            ]
        },
        options: getBaseLineChartOptions()
    });
}

function initAnalyticsCharts() {
    const trendCanvas = document.getElementById('analyticsTrendChart');
    if (trendCanvas) {
        const anCtx = trendCanvas.getContext('2d');
        const gradTemp = anCtx.createLinearGradient(0, 0, 0, 280);
        gradTemp.addColorStop(0, 'rgba(37, 99, 235, 0.42)');
        gradTemp.addColorStop(1, 'rgba(37, 99, 235, 0.0)');

        const gradHi = anCtx.createLinearGradient(0, 0, 0, 280);
        gradHi.addColorStop(0, 'rgba(168, 85, 247, 0.25)');
        gradHi.addColorStop(1, 'rgba(168, 85, 247, 0.0)');

        const gradHum = anCtx.createLinearGradient(0, 0, 0, 280);
        gradHum.addColorStop(0, 'rgba(16, 185, 129, 0.22)');
        gradHum.addColorStop(1, 'rgba(16, 185, 129, 0.0)');

        analyticsTrendChart = new Chart(anCtx, {
            type: 'line',
            data: {
                labels: [],
                datasets: [
                    { label: 'Temperature (°C)', data: [], borderColor: '#3B82F6', backgroundColor: gradTemp, borderWidth: 2.5, pointRadius: 2, tension: 0.35, fill: true },
                    { label: 'Heat Index (°C)', data: [], borderColor: '#A855F7', backgroundColor: gradHi, borderWidth: 2, pointRadius: 2, tension: 0.35, fill: true },
                    { label: 'Humidity (%)', data: [], borderColor: '#10B981', backgroundColor: gradHum, borderWidth: 2, pointRadius: 2, tension: 0.35, fill: true }
                ]
            },
            options: getBaseLineChartOptions()
        });
    }

    const stateCanvas = document.getElementById('analyticsStateChart');
    if (stateCanvas) {
        const stateCtx = stateCanvas.getContext('2d');
        analyticsStateChart = new Chart(stateCtx, {
            type: 'doughnut',
            data: {
                labels: ['IDLE', 'ACTIVE', 'FAULT'],
                datasets: [{
                    data: [60, 30, 10],
                    backgroundColor: ['#64748B', '#10B981', '#EF4444'],
                    borderColor: '#111827',
                    borderWidth: 3
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                cutout: '72%',
                plugins: { legend: { display: false } }
            }
        });
    }
}

// ============================================================================
// DASHBOARD & DEVICES POLLING (api/dashboard_data.php)
// ============================================================================
async function fetchDashboardData(forceFormSync = false) {
    if (hasNoAssignedDevices) return;
    try {
        const res = await fetch(`api/dashboard_data.php?device_id=${encodeURIComponent(currentDeviceId)}`, {
            headers: { 'Accept': 'application/json' }
        });
        const data = await res.json();
        if (!res.ok || !data.success) return;
        renderDashboard(data, forceFormSync);
    } catch (err) {
        console.error(err);
    }
}

function renderDashboard(data, forceFormSync = false) {
    const dev = data.device;
    const latest = data.latest;
    const settings = data.settings;
    const stats = data.stats;
    const logs = data.logs || [];
    const alerts = data.alerts || [];
    const fleet = data.fleet || [];
    const fleetSum = data.fleet_summary || {};

    currentDeviceCode = dev.device_code;
    latestTelemetryCache = logs;
    latestFleetCache = fleet;

    // Keep top header device selector synchronized after Admin Device CRUD changes
    if (selectorEl && fleet.length > 0) {
        const currentOpts = Array.from(selectorEl.options).map(o => `${o.value}:${o.textContent.trim()}`).join('|');
        const nextOpts = fleet.map(d => `${d.id}:${d.device_code} • ${d.device_name}`).join('|');
        if (currentOpts !== nextOpts) {
            selectorEl.innerHTML = fleet.map(d =>
                `<option value="${d.id}" data-code="${escapeHtml(d.device_code)}">${escapeHtml(d.device_code)} • ${escapeHtml(d.device_name)}</option>`
            ).join('');
            if (fleet.some(d => Number(d.id) === Number(currentDeviceId))) {
                selectorEl.value = String(currentDeviceId);
            } else {
                currentDeviceId = Number(fleet[0].id);
                sessionStorage.setItem('atmossense_device_id', String(currentDeviceId));
                selectorEl.value = String(currentDeviceId);
            }
        }
    }

    // 1. Shared Header Connection Status Pill & Sidebar Alert Badge
    const pill = document.getElementById('headerConnectionPill');
    const dot = document.getElementById('headerConnectionDot');
    const text = document.getElementById('headerConnectionText');

    if (pill && dot && text) {
        if (dev.is_stale) {
            pill.className = 'badge badge-critical';
            dot.className = 'status-dot critical';
            text.textContent = 'Offline';
        } else {
            pill.className = 'badge badge-online';
            dot.className = 'status-dot online animate-pulse';
            text.textContent = 'Online';
        }
    }

    const activeAlertsCount = alerts.filter(a => a.status === 'Active').length;
    const sbBadge = document.getElementById('sidebarAlertBadge');
    if (sbBadge) {
        if (activeAlertsCount > 0) {
            sbBadge.textContent = String(activeAlertsCount);
            sbBadge.classList.remove('hidden');
        } else {
            sbBadge.classList.add('hidden');
        }
    }

    // 2. Overview Page Elements (dashboard.php)
    const overviewTitle = document.getElementById('overviewTitle');
    if (overviewTitle) {
        overviewTitle.textContent = dev.device_name;
        document.getElementById('overviewSubtitle').textContent = `${dev.device_code} • ${dev.zone}`;

        // KPI 1: Temperature
        document.getElementById('kpiTempValue').textContent = `${Number(latest.temperature).toFixed(1)}°C`;
        document.getElementById('kpiHeatIndexValue').textContent = `${Number(latest.heat_index).toFixed(1)}°C`;
        document.getElementById('kpiTempLimitPill').textContent = `≤ ${Number(settings.temp_threshold).toFixed(1)}°C`;
        document.getElementById('kpiTempSqlStats').textContent = `Avg ${Number(stats.avg_temp).toFixed(1)}°C`;

        const tempBadge = document.getElementById('kpiTempBadge');
        if (Number(latest.temperature) > Number(settings.temp_threshold)) {
            tempBadge.className = 'badge badge-critical';
            tempBadge.textContent = 'High';
        } else {
            tempBadge.className = 'badge badge-online';
            tempBadge.textContent = 'Normal';
        }

        // KPI 2: Humidity
        document.getElementById('kpiHumidityValue').textContent = `${Number(latest.humidity).toFixed(1)}%`;
        document.getElementById('kpiHumidityZone').textContent = `${Number(settings.humidity_min).toFixed(0)}–${Number(settings.humidity_max).toFixed(0)}%`;
        document.getElementById('kpiHumiditySqlStats').textContent = `${Number(stats.min_humidity).toFixed(0)}–${Number(stats.max_humidity).toFixed(0)}%`;
        document.getElementById('kpiHumidityAvgText').textContent = `Avg ${Number(stats.avg_humidity).toFixed(1)}%`;

        const humStatusPill = document.getElementById('kpiHumidityStatusPill');
        if (Number(latest.humidity) < Number(settings.humidity_min)) {
            humStatusPill.className = 'badge badge-warning';
            humStatusPill.textContent = 'Low';
        } else if (Number(latest.humidity) > Number(settings.humidity_max)) {
            humStatusPill.className = 'badge badge-warning';
            humStatusPill.textContent = 'High';
        } else {
            humStatusPill.className = 'badge badge-online';
            humStatusPill.textContent = 'Optimal';
        }

        // KPI 3: Water Level & State
        const waterEl = document.getElementById('kpiWaterLevelValue');
        waterEl.textContent = latest.water_level;
        waterEl.className = latest.water_level === 'LOW'
            ? 'kpi-value text-red'
            : 'kpi-value text-emerald';

        const stateBadge = document.getElementById('kpiSystemStateBadge');
        const stateText = document.getElementById('kpiSystemStateText');
        stateBadge.textContent = latest.system_state;
        stateText.textContent = latest.system_state;

        if (latest.system_state === 'FAULT') {
            stateBadge.className = 'badge badge-critical font-mono-tech';
            stateText.className = 'kpi-sub-value text-red';
        } else if (latest.system_state === 'ACTIVE') {
            stateBadge.className = 'badge badge-online font-mono-tech';
            stateText.className = 'kpi-sub-value text-emerald';
        } else {
            stateBadge.className = 'badge badge-offline font-mono-tech';
            stateText.className = 'kpi-sub-value text-white';
        }

        document.getElementById('kpiFaultReasonText').textContent = latest.fault_reason ? latest.fault_reason : 'Reservoir normal';
        document.getElementById('kpiFaultSqlCount').textContent = `${stats.fault_count} faults`;

        // KPI 4: Actuators & Sync
        const fanState = document.getElementById('kpiFanState');
        const fanDot = document.getElementById('kpiFanDot');
        fanState.textContent = latest.fan_status;
        fanState.className = latest.fan_status === 'ON' ? 'kpi-sub-value text-emerald' : 'kpi-sub-value text-muted';
        fanDot.className = latest.fan_status === 'ON' ? 'status-dot online animate-ping' : 'status-dot offline';

        const mistState = document.getElementById('kpiMistState');
        const mistDot = document.getElementById('kpiMistDot');
        mistState.textContent = latest.mist_status;
        mistState.className = latest.mist_status === 'ON' ? 'kpi-sub-value text-cyan' : 'kpi-sub-value text-muted';
        mistDot.className = latest.mist_status === 'ON' ? 'status-dot cyan animate-ping' : 'status-dot offline';

        document.getElementById('kpiActiveCyclesText').textContent = `${stats.active_count} active cycles`;
        const lastSyncEl = document.getElementById('kpiLastSyncTime');
        if (lastSyncEl) {
            lastSyncEl.textContent = latest.created_at ? String(latest.created_at) : '--';
        }

        const isPending = settings.ack_status === 'PENDING';
        const kpiAckBadge = document.getElementById('kpiAckBadge');
        const formAckBadge = document.getElementById('formAckStatusBadge');
        if (isPending) {
            kpiAckBadge.className = 'badge badge-warning font-mono-tech';
            kpiAckBadge.textContent = 'PENDING';
            formAckBadge.className = 'badge badge-warning font-mono-tech';
            formAckBadge.textContent = 'PENDING';
            document.getElementById('syncBannerTitle').textContent = 'Awaiting ESP32 sync';
            document.getElementById('syncBannerTime').textContent = settings.updated_at || '';
        } else {
            kpiAckBadge.className = 'badge badge-online font-mono-tech';
            kpiAckBadge.textContent = 'ACKNOWLEDGED';
            formAckBadge.className = 'badge badge-online font-mono-tech';
            formAckBadge.textContent = 'ACKNOWLEDGED';
            document.getElementById('syncBannerTitle').textContent = 'Synchronized';
            document.getElementById('syncBannerTime').textContent = settings.acknowledged_at || '';
        }

        if (!isEditingThresholds || forceFormSync) {
            document.getElementById('inputTempThreshold').value = Number(settings.temp_threshold).toFixed(1);
            document.getElementById('inputHumidityMin').value = Number(settings.humidity_min).toFixed(1);
            document.getElementById('inputHumidityMax').value = Number(settings.humidity_max).toFixed(1);
            document.getElementById('inputMaxMistSeconds').value = parseInt(settings.max_mist_seconds, 10);
        }

        if (!currentControlState.isUpdating) {
            syncActuatorOverrideUI(settings);
        }

        // Summary Stats
        document.getElementById('sqlTotalSamplesBadge').textContent = `${stats.total_logs} samples`;
        document.getElementById('statTempMinMax').textContent = `${Number(stats.min_temp).toFixed(1)}° – ${Number(stats.max_temp).toFixed(1)}°C`;
        document.getElementById('statTempAvg').textContent = `${Number(stats.avg_temp).toFixed(1)}°C`;
        document.getElementById('statHumMinMax').textContent = `${Number(stats.min_humidity).toFixed(1)}% – ${Number(stats.max_humidity).toFixed(1)}%`;
        document.getElementById('statHeatIndexAvg').textContent = `${Number(stats.avg_heat_index).toFixed(1)}°C`;
        document.getElementById('statActiveCount').textContent = String(stats.active_count);
        document.getElementById('statFaultCount').textContent = String(stats.fault_count);

        // Update Overview Chart
        if (telemetryChart) {
            const chronological = [...logs].reverse();
            telemetryChart.data.labels = chronological.map(r => {
                const parts = String(r.created_at || '').split(' ');
                return parts[1] ? parts[1].substring(0, 8) : r.created_at;
            });
            telemetryChart.data.datasets[0].data = chronological.map(r => Number(r.temperature));
            telemetryChart.data.datasets[1].data = chronological.map(r => Number(r.heat_index));
            telemetryChart.data.datasets[2].data = chronological.map(r => Number(r.humidity));
            telemetryChart.update('none');
        }

        // Telemetry Table
        document.getElementById('telemetryLogCountBadge').textContent = `${logs.length} records`;
        document.getElementById('telemetryTableBody').innerHTML = logs.map(row => {
            const waterBadge = row.water_level === 'LOW'
                ? '<span class="badge badge-critical font-mono-tech">LOW</span>'
                : '<span class="badge badge-online font-mono-tech">OK</span>';

            let stateBadgeHtml = '<span class="badge badge-offline font-mono-tech">IDLE</span>';
            if (row.system_state === 'ACTIVE') {
                stateBadgeHtml = '<span class="badge badge-online font-mono-tech">ACTIVE</span>';
            } else if (row.system_state === 'FAULT') {
                stateBadgeHtml = '<span class="badge badge-critical font-mono-tech">FAULT</span>';
            }

            return `
                <tr class="searchable-row">
                    <td class="font-mono-tech text-muted">${escapeHtml(row.created_at)}</td>
                    <td class="font-mono-tech text-white">${Number(row.temperature).toFixed(1)}°C</td>
                    <td class="font-mono-tech text-cyan">${Number(row.humidity).toFixed(1)}%</td>
                    <td class="font-mono-tech text-amber">${Number(row.heat_index).toFixed(1)}°C</td>
                    <td>${waterBadge}</td>
                    <td class="font-mono-tech">Fan: ${row.fan_status} • Mist: ${row.mist_status}</td>
                    <td>${stateBadgeHtml}</td>
                </tr>
            `;
        }).join('');

        document.getElementById('overviewAlertsTableBody').innerHTML = alerts.slice(0, 6).map(a => `
            <tr class="searchable-row">
                <td>
                    <div class="text-white">${escapeHtml(a.alert_title)}</div>
                    <div class="card-subtitle">${escapeHtml(a.alert_details)}</div>
                </td>
                <td>${getSeverityBadge(a.severity)}</td>
                <td class="table-cell-right ${a.status === 'Active' ? 'text-emerald' : 'text-muted'}">${escapeHtml(a.status)}</td>
            </tr>
        `).join('');
    }

    // 3. AI Insights Page Live Readings Card (ai_insights.php)
    const aiLiveEl = document.getElementById('aiLiveSnapshot');
    const aiScope = document.getElementById('aiScopeSelect')?.value || 'device';
    if (aiLiveEl && aiScope !== 'all') {
        const liveTitleEl = document.getElementById('aiLiveCardTitle');
        if (liveTitleEl) liveTitleEl.textContent = 'Live Chamber Readings';
        renderSingleLiveSnapshot(aiLiveEl, dev.device_name, dev.device_code, latest);
        if (aiLoadedDeviceId !== dev.id) {
            aiLoadedDeviceId = dev.id;
            fetchAiInsights(false);
        }
    }

    // 4. Devices Page Elements (devices.php)
    if (document.getElementById('authorizedDevicesTableBody')) {
        renderDevicesPage(fleet, fleetSum);
    }
}

function renderDevicesPage(fleet, fleetSum) {
    const pad2 = n => String(n || 0).padStart(2, '0');
    document.getElementById('devKpiTotal').textContent = pad2(fleetSum.total_authorized);
    document.getElementById('devKpiOnline').textContent = pad2(fleetSum.online_count);
    document.getElementById('devKpiWarning').textContent = pad2(fleetSum.warning_count);
    document.getElementById('devKpiStale').textContent = pad2(fleetSum.stale_count);

    const zoneGrid = document.getElementById('zoneHealthGrid');
    const ringColors = ['#3B82F6', '#06B6D4', '#A855F7'];

    let zoneCardsHtml = fleet.map((node, idx) => {
        const color = ringColors[idx % ringColors.length];
        const pct = node.health_pct || 94;
        const dashArray = 226;
        const dashOffset = Math.round(dashArray - (dashArray * pct) / 100);

        return `
            <div class="zone-gauge-card">
                <div class="form-group">
                    <div class="kpi-label">
                        <i data-lucide="map-pin" class="w-3.5 h-3.5 text-muted"></i>
                        <span>${escapeHtml(node.zone)}</span>
                    </div>
                    <div>
                        <span class="kpi-value">${Number(node.latest.temperature).toFixed(1)}°C</span>
                        <span class="card-subtitle">${Number(node.latest.humidity).toFixed(0)}% RH</span>
                    </div>
                    <div class="page-actions">
                        <span class="badge ${node.is_stale ? 'badge-offline' : 'badge-online'}">
                            <span class="status-dot ${node.is_stale ? 'offline' : 'online'}"></span>
                            ${node.is_stale ? 'Offline' : 'Online'}
                        </span>
                        <span class="badge ${node.ack_status === 'PENDING' ? 'badge-warning' : 'badge-info'}">
                            ${escapeHtml(node.ack_status)}
                        </span>
                    </div>
                </div>
                <div class="gauge-ring">
                    <svg class="w-20 h-20 -rotate-90" viewBox="0 0 84 84">
                        <circle cx="42" cy="42" r="36" stroke="#1E293B" stroke-width="6" fill="transparent"></circle>
                        <circle cx="42" cy="42" r="36" stroke="${color}" stroke-width="6" stroke-linecap="round" fill="transparent"
                            stroke-dasharray="${dashArray}" stroke-dashoffset="${dashOffset}"></circle>
                    </svg>
                    <div class="gauge-center">
                        <span class="stat-mini-value">${pct}%</span>
                        <span class="kpi-sub-label">Health</span>
                    </div>
                </div>
            </div>
        `;
    }).join('');

    const avgFleetHealth = fleet.length
        ? Math.round(fleet.reduce((acc, n) => acc + (n.health_pct || 92), 0) / fleet.length)
        : 96;
    const fleetOffset = Math.round(226 - (226 * avgFleetHealth) / 100);
    zoneCardsHtml += `
        <div class="zone-gauge-card">
            <div class="form-group">
                <div class="kpi-label">
                    <i data-lucide="shield-check" class="w-3.5 h-3.5 text-muted"></i>
                    <span>Fleet Integrity</span>
                </div>
                <div>
                    <span class="kpi-value">${fleet.length}</span>
                    <span class="card-subtitle">Nodes</span>
                </div>
                <div class="page-actions">
                    <span class="badge badge-online">${fleetSum.online_count || 0} Online</span>
                    <span class="badge badge-warning">${fleetSum.warning_count || 0} Warning</span>
                </div>
            </div>
            <div class="gauge-ring">
                <svg class="w-20 h-20 -rotate-90" viewBox="0 0 84 84">
                    <circle cx="42" cy="42" r="36" stroke="#1E293B" stroke-width="6" fill="transparent"></circle>
                    <circle cx="42" cy="42" r="36" stroke="#A855F7" stroke-width="6" stroke-linecap="round" fill="transparent"
                        stroke-dasharray="226" stroke-dashoffset="${fleetOffset}"></circle>
                </svg>
                <div class="gauge-center">
                    <span class="stat-mini-value">${avgFleetHealth}%</span>
                    <span class="kpi-sub-label">Health</span>
                </div>
            </div>
        </div>
    `;
    zoneGrid.innerHTML = zoneCardsHtml;

    document.getElementById('authorizedDevicesTableBody').innerHTML = fleet.map(node => {
        const statusPill = node.is_stale
            ? '<span class="badge badge-offline"><span class="status-dot offline"></span>Offline</span>'
            : '<span class="badge badge-online"><span class="status-dot online"></span>Online</span>';

        const ackPill = node.ack_status === 'PENDING'
            ? '<span class="badge badge-warning font-mono-tech">PENDING</span>'
            : '<span class="badge badge-online font-mono-tech">ACK</span>';

        const adminCrudBtns = isAdminUser
            ? `<button type="button" onclick="openEditDeviceModal(${node.id})" class="btn btn-secondary btn-sm">Edit</button>
               <button type="button" onclick="deleteDevice(${node.id}, '${escapeHtml(node.device_code)}')" class="btn btn-danger btn-sm">Delete</button>`
            : '';

        return `
            <tr class="searchable-row">
                <td>
                    <div class="text-white">${escapeHtml(node.device_name)}</div>
                    <div class="card-subtitle font-mono-tech">${escapeHtml(node.device_code)}</div>
                </td>
                <td>${escapeHtml(node.device_type)}</td>
                <td>${escapeHtml(node.zone)}</td>
                <td>${statusPill}</td>
                <td>${ackPill}</td>
                <td class="font-mono-tech text-white">${node.health_pct}%</td>
                <td class="font-mono-tech">${node.uptime_pct}%</td>
                <td class="font-mono-tech text-white">${Number(node.latest.temperature).toFixed(1)}°C / ${Number(node.latest.humidity).toFixed(0)}%</td>
                <td class="font-mono-tech">Fan: ${node.latest.fan_status} • Mist: ${node.latest.mist_status}</td>
                <td class="table-cell-right">
                    <button type="button" onclick="simulateEsp32Sync('${escapeHtml(node.device_code)}')" class="btn btn-success btn-sm">Sync</button>
                    <button type="button" onclick="selectNodeFromTable(${node.id})" class="btn btn-secondary btn-sm">View</button>
                    ${adminCrudBtns}
                </td>
            </tr>
        `;
    }).join('');

    if (typeof lucide !== 'undefined') {
        lucide.createIcons();
    }
}

async function submitCreateDevice(event) {
    event.preventDefault();
    const payload = {
        action: 'create_device',
        device_code: document.getElementById('newDevCode').value,
        device_name: document.getElementById('newDevName').value,
        device_type: document.getElementById('newDevType').value,
        zone: document.getElementById('newDevZone').value
    };
    const res = await fetch('api/admin_api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
    });
    const data = await res.json();
    if (res.ok && data.success) {
        showToast('Prototype Created', data.message, 'success');
        document.getElementById('newDevCode').value = '';
        document.getElementById('newDevName').value = '';
        document.getElementById('newDevZone').value = '';
        closeCreateDeviceModal();
        fetchDashboardData(false);
    } else {
        showToast('Error', data.error || 'Could not create prototype.', 'error');
    }
}

async function submitEditDevice(event) {
    event.preventDefault();
    const payload = {
        action: 'update_device',
        device_id: parseInt(document.getElementById('editDevId').value, 10),
        device_name: document.getElementById('editDevName').value,
        device_type: document.getElementById('editDevType').value,
        zone: document.getElementById('editDevZone').value
    };
    const res = await fetch('api/admin_api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
    });
    const data = await res.json();
    if (res.ok && data.success) {
        showToast('Prototype Updated', data.message, 'success');
        closeEditDeviceModal();
        fetchDashboardData(false);
    } else {
        showToast('Error', data.error || 'Could not update prototype.', 'error');
    }
}

async function deleteDevice(deviceId, deviceCode) {
    const confirmed = window.confirm(
        `Delete prototype ${deviceCode}?\n\n` +
        `This permanently removes the device along with its settings, sensor logs, alert rules, and alerts.`
    );
    if (!confirmed) return;

    const res = await fetch('api/admin_api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'delete_device', device_id: deviceId })
    });
    const data = await res.json();
    if (res.ok && data.success) {
        showToast('Prototype Deleted', data.message, 'warning');
        if (Number(currentDeviceId) === Number(deviceId)) {
            sessionStorage.removeItem('atmossense_device_id');
        }
        fetchDashboardData(false);
    } else {
        showToast('Delete Failed', data.error || 'Could not delete prototype.', 'error');
    }
}

// ============================================================================
// ALERTS PAGE FUNCTIONS (alerts.php -> api/alerts_api.php)
// ============================================================================
async function fetchAlertsData() {
    if (hasNoAssignedDevices || !document.getElementById('fullAlertsTableBody')) return;
    try {
        const res = await fetch('api/alerts_api.php', { headers: { 'Accept': 'application/json' } });
        const data = await res.json();
        if (!res.ok || !data.success) return;

        const pad2 = n => String(n || 0).padStart(2, '0');
        document.getElementById('alertKpiTotal').textContent = pad2(data.kpi.total_alerts);
        document.getElementById('alertKpiCritical').textContent = pad2(data.kpi.critical_count);
        document.getElementById('alertKpiWarning').textContent = pad2(data.kpi.warning_count);
        document.getElementById('alertKpiResolved').textContent = pad2(data.kpi.resolved_count);

        allAlertsCache = data.alerts || [];
        allRulesCache = data.rules || [];
        renderAlertsTable();
        renderRulesModalList();
    } catch (e) {
        console.error(e);
    }
}
const loadAlertsModule = fetchAlertsData;

function setAlertStatusFilter(status) {
    currentAlertStatusFilter = status;
    document.querySelectorAll('.filter-tab').forEach(btn => {
        btn.className = 'filter-tab';
    });
    const activeTab = document.getElementById('alertFilter-' + status);
    if (activeTab) {
        activeTab.className = 'filter-tab active';
    }
    renderAlertsTable();
}

function handleRuleMetricChange() {
    const metric = document.getElementById('ruleMetric')?.value;
    const op = document.getElementById('ruleOperator');
    const thresh = document.getElementById('ruleThreshold');
    if (!metric || !op || !thresh) return;
    if (metric === 'water_level') {
        op.value = '=';
        thresh.value = 'LOW';
    } else if (metric === 'humidity') {
        op.value = '<';
        thresh.value = '50.0';
    } else {
        op.value = '>';
        thresh.value = '30.0';
    }
}

function renderAlertsTable() {
    const tbody = document.getElementById('fullAlertsTableBody');
    if (!tbody) return;
    const q = (document.getElementById('alertSearchInput')?.value || '').toLowerCase().trim();
    const filtered = allAlertsCache.filter(a => {
        const matchStatus = currentAlertStatusFilter === 'ALL' || a.status === currentAlertStatusFilter;
        const matchQuery = q === '' || (a.alert_title + ' ' + a.alert_details + ' ' + a.device_name).toLowerCase().includes(q);
        return matchStatus && matchQuery;
    });

    if (!filtered.length) {
        tbody.innerHTML = '<tr><td colspan="6" class="text-muted">No alerts match the selected filter.</td></tr>';
        return;
    }

    tbody.innerHTML = filtered.map(a => {
        let actionsHtml = '';
        if (a.status === 'Active') {
            actionsHtml = `
                <button onclick="updateAlertStatus(${a.id}, 'Resolved')" class="btn btn-success btn-sm">Resolve</button>
                <button onclick="updateAlertStatus(${a.id}, 'Archived')" class="btn btn-secondary btn-sm">Archive</button>
            `;
        } else if (a.status === 'Resolved') {
            actionsHtml = `
                <button onclick="updateAlertStatus(${a.id}, 'Archived')" class="btn btn-secondary btn-sm">Archive</button>
            `;
        } else {
            actionsHtml = `<span class="text-muted">Archived</span>`;
        }

        return `
            <tr class="searchable-row">
                <td>
                    <div class="text-white">${escapeHtml(a.alert_title)}</div>
                    <div class="card-subtitle">${escapeHtml(a.alert_details)}</div>
                </td>
                <td>
                    <div class="text-white">${escapeHtml(a.device_name)}</div>
                    <div class="card-subtitle">${escapeHtml(a.zone)}</div>
                </td>
                <td class="font-mono-tech text-muted">${escapeHtml(a.created_at)}</td>
                <td>${getSeverityBadge(a.severity)}</td>
                <td class="${a.status === 'Active' ? 'text-white' : 'text-muted'}">${escapeHtml(a.status)}</td>
                <td class="table-cell-right">${actionsHtml}</td>
            </tr>
        `;
    }).join('');
}

async function updateAlertStatus(alertId, status) {
    const res = await fetch('api/alerts_api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'update_alert_status', alert_id: alertId, status })
    });
    const data = await res.json();
    if (data.success) {
        showToast('Alert Updated', data.message, 'success');
        fetchAlertsData();
        fetchDashboardData(false);
    }
}

async function submitCreateRule(event) {
    event.preventDefault();
    const payload = {
        action: 'create_rule',
        device_id: parseInt(document.getElementById('ruleDeviceId').value, 10),
        rule_name: document.getElementById('ruleName').value,
        metric: document.getElementById('ruleMetric').value,
        operator: document.getElementById('ruleOperator').value,
        threshold_value: document.getElementById('ruleThreshold').value,
        severity: document.getElementById('ruleSeverity').value
    };
    const res = await fetch('api/alerts_api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
    });
    const data = await res.json();
    if (data.success) {
        showToast('Rule Created', data.message, 'success');
        document.getElementById('ruleName').value = '';
        document.getElementById('ruleThreshold').value = '30.0';
        closeCreateRuleModal();
        fetchAlertsData();
    } else {
        showToast('Error', data.error || 'Could not create rule', 'error');
    }
}
const submitNewRule = submitCreateRule;

function renderRulesModalList() {
    const container = document.getElementById('rulesModalList');
    if (!container) return;
    if (!allRulesCache.length) {
        container.innerHTML = '<div class="text-muted">No alert rules configured.</div>';
        return;
    }
    container.innerHTML = allRulesCache.map(r => `
        <div class="kpi-well kpi-main-row">
            <div>
                <div class="text-white">${escapeHtml(r.rule_name)} <span class="text-muted">(${escapeHtml(r.device_code)})</span></div>
                <div class="card-subtitle font-mono-tech">${escapeHtml(r.metric)} ${escapeHtml(r.operator)} ${escapeHtml(r.threshold_value)} • ${escapeHtml(r.severity)}</div>
            </div>
            <div class="page-actions">
                <button
                    onclick="toggleAlertRule(${r.id})"
                    class="btn btn-sm ${Number(r.is_active) === 1 ? 'btn-success' : 'btn-secondary'}"
                >
                    ${Number(r.is_active) === 1 ? 'Active' : 'Paused'}
                </button>
                <button
                    onclick="deleteAlertRule(${r.id})"
                    class="btn btn-danger btn-sm"
                >
                    Delete
                </button>
            </div>
        </div>
    `).join('');
}

async function toggleAlertRule(ruleId) {
    await fetch('api/alerts_api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'toggle_rule', rule_id: ruleId })
    });
    fetchAlertsData();
}

async function deleteAlertRule(ruleId) {
    await fetch('api/alerts_api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'delete_rule', rule_id: ruleId })
    });
    fetchAlertsData();
}

// ============================================================================
// ANALYTICS PAGE FUNCTIONS (analytics.php -> api/analytics_api.php)
// ============================================================================
let analyticsAbortController = null;
let analyticsRequestSeq = 0;
let analyticsHistoryPage = 1;
let analyticsHistoryTotalPages = 1;

function buildAnalyticsQueryParams(includeHistoryPagination = true) {
    const devVal    = document.getElementById('analyticsDeviceSelect')?.value || String(currentDeviceId);
    const userVal   = document.getElementById('analyticsUserSelect')?.value || '0';
    const rangeVal  = document.getElementById('analyticsRangeSelect')?.value || 'all';
    const startDate = document.getElementById('analyticsStartDate')?.value || '';
    const endDate   = document.getElementById('analyticsEndDate')?.value || '';

    const scope = (devVal === 'all') ? 'all' : 'device';
    const params = new URLSearchParams();
    params.set('scope', scope);
    params.set('device_id', devVal);
    if (userVal && userVal !== '0') {
        params.set('user_id', userVal);
    }
    params.set('range', rangeVal);
    if (startDate) params.set('start_date', startDate);
    if (endDate) params.set('end_date', endDate);

    if (includeHistoryPagination) {
        const perPageVal = document.getElementById('analyticsHistoryPerPage')?.value || '25';
        const stateVal   = document.getElementById('analyticsHistoryStateSelect')?.value || 'ALL';
        params.set('page', String(analyticsHistoryPage));
        params.set('per_page', perPageVal);
        params.set('state', stateVal);
    }

    return params;
}

function handleAnalyticsFilterChange() {
    analyticsHistoryPage = 1;
    fetchAnalyticsData();
}
const handleAnalyticsDeviceChange = handleAnalyticsFilterChange;
const handleAnalyticsUserChange = handleAnalyticsFilterChange;

function handleAnalyticsHistoryFilterChange() {
    analyticsHistoryPage = 1;
    fetchAnalyticsData();
}

function changeAnalyticsHistoryPage(delta) {
    const nextPage = Math.max(1, Math.min(analyticsHistoryTotalPages, analyticsHistoryPage + delta));
    if (nextPage === analyticsHistoryPage) return;
    analyticsHistoryPage = nextPage;
    fetchAnalyticsData();
}

function getLocalIsoDate() {
    const now = new Date();
    const year = now.getFullYear();
    const month = String(now.getMonth() + 1).padStart(2, '0');
    const day = String(now.getDate()).padStart(2, '0');
    return `${year}-${month}-${day}`;
}

function handleAnalyticsRangeChange() {
    const rangeSel  = document.getElementById('analyticsRangeSelect');
    const dateGroup = document.getElementById('analyticsCustomDateGroup');
    const startEl   = document.getElementById('analyticsStartDate');
    const endEl     = document.getElementById('analyticsEndDate');
    const isCustom  = Boolean(rangeSel && rangeSel.value === 'custom');

    if (dateGroup) {
        dateGroup.classList.toggle('hidden', !isCustom);
    }

    if (!isCustom) {
        if (startEl) {
            startEl.value = '';
            startEl.removeAttribute('max');
        }
        if (endEl) {
            endEl.value = '';
            endEl.removeAttribute('min');
        }
    } else if (startEl && endEl) {
        if (!startEl.value && !endEl.value) {
            const today = getLocalIsoDate();
            startEl.value = today;
            endEl.value = today;
        }
        endEl.min = startEl.value || '';
        startEl.max = endEl.value || '';
    }

    analyticsHistoryPage = 1;
    fetchAnalyticsData();
}

function handleAnalyticsDateChange(changedField = null) {
    const rangeSel  = document.getElementById('analyticsRangeSelect');
    const dateGroup = document.getElementById('analyticsCustomDateGroup');
    const startEl   = document.getElementById('analyticsStartDate');
    const endEl     = document.getElementById('analyticsEndDate');

    if (startEl && endEl) {
        if (startEl.value && endEl.value && startEl.value > endEl.value) {
            if (changedField === 'start') {
                endEl.value = startEl.value;
            } else {
                startEl.value = endEl.value;
            }
        }
        endEl.min = startEl.value || '';
        startEl.max = endEl.value || '';
    }

    const startVal = startEl?.value || '';
    const endVal   = endEl?.value || '';
    if (rangeSel && (startVal || endVal)) {
        rangeSel.value = 'custom';
        if (dateGroup) {
            dateGroup.classList.remove('hidden');
        }
    }
    analyticsHistoryPage = 1;
    fetchAnalyticsData();
}

async function fetchAnalyticsData() {
    if (hasNoAssignedDevices || !document.getElementById('analyticsTrendChart')) return;

    if (analyticsAbortController) {
        analyticsAbortController.abort();
    }
    analyticsAbortController = new AbortController();
    const requestId = ++analyticsRequestSeq;

    const params = buildAnalyticsQueryParams();
    try {
        const res = await fetch(`api/analytics_api.php?${params.toString()}`, {
            headers: { 'Accept': 'application/json' },
            signal: analyticsAbortController.signal
        });
        const data = await res.json();
        if (requestId !== analyticsRequestSeq) return;

        if (!res.ok || !data.success) {
            showToast('Analytics Filter Error', data.error || 'Could not load analytics.', 'error');
            return;
        }

        const scopeBadge = document.getElementById('analyticsScopeBadge');
        if (scopeBadge) {
            scopeBadge.textContent = `Scope: ${data.scope_label || data.device?.device_name || 'Selected Prototype'}`;
        }
        const rangeBadge = document.getElementById('analyticsRangeBadge');
        if (rangeBadge) {
            const pWindow = (data.period_start && data.period_end)
                ? ` (${data.period_start} – ${data.period_end})`
                : '';
            rangeBadge.textContent = `Time Range: ${data.time_range_label || 'All Time'}${pWindow}`;
        }

        const kpi = data.kpi;
        const hasSamples = Number(kpi.total_samples) > 0;
        document.getElementById('anKpiComfort').textContent = hasSamples ? `${Number(kpi.comfort_score).toFixed(1)}%` : '0.0%';
        document.getElementById('anKpiAvgTemp').textContent = hasSamples ? `${Number(kpi.avg_temp).toFixed(1)}°C` : 'N/A';
        document.getElementById('anKpiTempRange').textContent = hasSamples ? `${Number(kpi.min_temp).toFixed(1)}° – ${Number(kpi.max_temp).toFixed(1)}°C` : 'N/A';
        document.getElementById('anKpiAvgHum').textContent = hasSamples ? `${Number(kpi.avg_humidity).toFixed(1)}%` : 'N/A';
        document.getElementById('anKpiHumRange').textContent = hasSamples ? `${Number(kpi.min_humidity).toFixed(1)}% – ${Number(kpi.max_humidity).toFixed(1)}%` : 'N/A';
        document.getElementById('anKpiFaults').textContent = String(kpi.fault_incidents).padStart(2, '0');
        document.getElementById('anKpiSamples').textContent = `Across ${kpi.total_samples} samples`;

        document.getElementById('anBreakdownTotal').textContent = String(kpi.total_samples);
        const ab = data.actuator_breakdown;
        document.getElementById('anBarFanText').textContent = `${ab.fan_pct}%`;
        document.getElementById('anBarFanFill').style.width = `${ab.fan_pct}%`;
        document.getElementById('anBarMistText').textContent = `${ab.mist_pct}%`;
        document.getElementById('anBarMistFill').style.width = `${ab.mist_pct}%`;
        document.getElementById('anBarStandbyText').textContent = `${ab.standby_pct}%`;
        document.getElementById('anBarStandbyFill').style.width = `${ab.standby_pct}%`;
        document.getElementById('anBarWaterText').textContent = `${ab.water_ok_pct}%`;
        document.getElementById('anBarWaterFill').style.width = `${ab.water_ok_pct}%`;

        document.getElementById('anMeanHeatIndex').textContent = hasSamples ? `${Number(kpi.avg_heat_index).toFixed(1)}°C` : 'N/A';
        document.getElementById('anReservoirUptime').textContent = `${ab.water_ok_pct}%`;

        const sd = data.state_distribution;
        document.getElementById('anStateIdleText').textContent = `${sd.idle_pct}% (${sd.idle_count})`;
        document.getElementById('anStateActiveText').textContent = `${sd.active_pct}% (${sd.active_count})`;
        document.getElementById('anStateFaultText').textContent = `${sd.fault_pct}% (${sd.fault_count})`;

        if (analyticsTrendChart) {
            analyticsTrendChart.data.labels = data.series.labels;
            analyticsTrendChart.data.datasets[0].data = data.series.temperature;
            analyticsTrendChart.data.datasets[1].data = data.series.heat_index;
            analyticsTrendChart.data.datasets[2].data = data.series.humidity;
            analyticsTrendChart.update('none');
        }
        if (analyticsStateChart) {
            analyticsStateChart.data.datasets[0].data = [sd.idle_count, sd.active_count, sd.fault_count];
            analyticsStateChart.update('none');
        }

        const compBody = document.getElementById('analyticsComparisonBody');
        if (compBody) {
            const comp = data.device_comparison || [];
            if (!comp.length) {
                compBody.innerHTML = '<tr><td colspan="8" class="text-muted">No prototype telemetry found for the selected filter.</td></tr>';
            } else {
                compBody.innerHTML = comp.map(row => `
                    <tr class="searchable-row">
                        <td>
                            <div class="text-white">${escapeHtml(row.device_name)}</div>
                            <div class="card-subtitle font-mono-tech">${escapeHtml(row.device_code)}</div>
                        </td>
                        <td>${escapeHtml(row.zone)}</td>
                        <td class="font-mono-tech text-white">${row.total_samples}</td>
                        <td class="font-mono-tech text-blue">${Number(row.avg_temp).toFixed(1)}°C</td>
                        <td class="font-mono-tech">${Number(row.min_temp).toFixed(1)}° – ${Number(row.max_temp).toFixed(1)}°C</td>
                        <td class="font-mono-tech text-cyan">${Number(row.avg_humidity).toFixed(1)}%</td>
                        <td>
                            <span class="badge ${Number(row.comfort_score) >= 75 ? 'badge-online' : 'badge-warning'} font-mono-tech">
                                ${Number(row.comfort_score).toFixed(1)}%
                            </span>
                        </td>
                        <td class="table-cell-right font-mono-tech ${Number(row.fault_count) > 0 ? 'text-red' : 'text-emerald'}">
                            ${row.fault_count}
                        </td>
                    </tr>
                `).join('');
            }
        }

        renderAnalyticsHistoryTable(data.history_logs || [], data.history_pagination || null);
    } catch (e) {
        if (e && e.name === 'AbortError') return;
        console.error(e);
    }
}
const loadAnalyticsModule = fetchAnalyticsData;

function renderAnalyticsHistoryTable(historyLogs, pagination) {
    const tbody = document.getElementById('analyticsHistoryBody');
    if (!tbody) return;

    const page       = Math.max(1, Number(pagination?.page || 1));
    const perPage    = Math.max(1, Number(pagination?.per_page || 25));
    const totalRows  = Math.max(0, Number(pagination?.total_rows || 0));
    const totalPages = Math.max(1, Number(pagination?.total_pages || 1));

    analyticsHistoryPage       = page;
    analyticsHistoryTotalPages = totalPages;

    const countBadge = document.getElementById('analyticsHistoryCountBadge');
    if (countBadge) {
        countBadge.textContent = `${totalRows.toLocaleString()} ${totalRows === 1 ? 'record' : 'records'}`;
    }

    const rangeText = document.getElementById('analyticsHistoryRangeText');
    if (rangeText) {
        if (totalRows === 0) {
            rangeText.textContent = 'Showing 0-0 of 0 records';
        } else {
            const startRow = ((page - 1) * perPage) + 1;
            const endRow   = Math.min(page * perPage, totalRows);
            rangeText.textContent = `Showing ${startRow.toLocaleString()}-${endRow.toLocaleString()} of ${totalRows.toLocaleString()} records`;
        }
    }

    const pageText = document.getElementById('analyticsHistoryPageText');
    if (pageText) {
        pageText.textContent = `Page ${page} of ${totalPages}`;
    }

    const prevBtn = document.getElementById('analyticsHistoryPrevBtn');
    const nextBtn = document.getElementById('analyticsHistoryNextBtn');
    if (prevBtn) prevBtn.disabled = page <= 1;
    if (nextBtn) nextBtn.disabled = page >= totalPages;

    if (!historyLogs.length) {
        tbody.innerHTML = '<tr><td colspan="8" class="text-muted">No telemetry records match the selected filters.</td></tr>';
        return;
    }

    tbody.innerHTML = historyLogs.map(row => {
        const waterBadge = row.water_level === 'LOW'
            ? '<span class="badge badge-critical font-mono-tech">LOW</span>'
            : '<span class="badge badge-online font-mono-tech">OK</span>';

        let stateBadgeHtml = '<span class="badge badge-offline font-mono-tech">IDLE</span>';
        if (row.system_state === 'ACTIVE') {
            stateBadgeHtml = '<span class="badge badge-online font-mono-tech">ACTIVE</span>';
        } else if (row.system_state === 'FAULT') {
            stateBadgeHtml = '<span class="badge badge-critical font-mono-tech">FAULT</span>';
        }

        const faultHtml = row.fault_reason
            ? `<div class="card-subtitle font-mono-tech text-red">${escapeHtml(row.fault_reason)}</div>`
            : '';

        return `
            <tr class="searchable-row">
                <td class="font-mono-tech text-muted">${escapeHtml(row.created_at)}</td>
                <td>
                    <div class="text-white">${escapeHtml(row.device_name)}</div>
                    <div class="card-subtitle font-mono-tech">${escapeHtml(row.device_code)} • ${escapeHtml(row.zone)}</div>
                </td>
                <td class="font-mono-tech text-white">${Number(row.temperature).toFixed(1)}°C</td>
                <td class="font-mono-tech text-cyan">${Number(row.humidity).toFixed(1)}%</td>
                <td class="font-mono-tech text-amber">${Number(row.heat_index).toFixed(1)}°C</td>
                <td>${waterBadge}</td>
                <td class="font-mono-tech">Fan: ${escapeHtml(row.fan_status)} • Mist: ${escapeHtml(row.mist_status)}</td>
                <td>
                    ${stateBadgeHtml}
                    ${faultHtml}
                </td>
            </tr>
        `;
    }).join('');
}

function downloadAnalyticsCsv() {
    const params = buildAnalyticsQueryParams(false);
    params.set('export', 'csv');
    window.location.href = `api/analytics_api.php?${params.toString()}`;
}

// ============================================================================
// TEAM MANAGEMENT & SYSTEM OVERVIEW FUNCTIONS (admin.php -> api/admin_api.php)
// ============================================================================
let adminActivityPage = 1;
let adminActivityTotalPages = 1;
let adminTeamAbortController = null;
let adminTeamRequestSeq = 0;

function buildAdminActivityQueryParams(includePagination = true) {
    const userVal   = document.getElementById('adminActivityUserSelect')?.value || '0';
    const actionVal = document.getElementById('adminActivityActionSelect')?.value || 'ALL';
    const rangeVal  = document.getElementById('adminActivityRangeSelect')?.value || 'all';
    const perPage   = document.getElementById('adminActivityPerPage')?.value || '15';

    const params = new URLSearchParams();
    params.set('activity_user_id', userVal);
    params.set('activity_action', actionVal);
    params.set('activity_range', rangeVal);
    if (includePagination) {
        params.set('activity_page', String(adminActivityPage));
        params.set('activity_per_page', perPage);
    }
    return params;
}

function handleAdminActivityFilterChange() {
    adminActivityPage = 1;
    fetchTeamData();
}

function changeAdminActivityPage(delta) {
    const nextPage = Math.max(1, Math.min(adminActivityTotalPages, adminActivityPage + delta));
    if (nextPage === adminActivityPage) return;
    adminActivityPage = nextPage;
    fetchTeamData();
}

function downloadAdminActivityCsv() {
    const params = buildAdminActivityQueryParams(false);
    params.set('export', 'activity_csv');
    window.location.href = `api/admin_api.php?${params.toString()}`;
}

function syncAdminActivityFilterOptions(users, actions) {
    const userSelect = document.getElementById('adminActivityUserSelect');
    if (userSelect) {
        const selectedUser = userSelect.value || '0';
        const userOpts = [
            '<option value="0">All Users</option>',
            '<option value="-1">System / Hardware</option>',
            ...users.map(u => `<option value="${u.id}">${escapeHtml(u.username)} (${escapeHtml(u.role)})</option>`)
        ];
        userSelect.innerHTML = userOpts.join('');
        if (userSelect.querySelector(`option[value="${selectedUser}"]`)) {
            userSelect.value = selectedUser;
        }
    }

    const actionSelect = document.getElementById('adminActivityActionSelect');
    if (actionSelect) {
        const selectedAction = actionSelect.value || 'ALL';
        const actionOpts = [
            '<option value="ALL">All Actions</option>',
            ...(actions || []).map(act => `<option value="${escapeHtml(act)}">${escapeHtml(act)}</option>`)
        ];
        actionSelect.innerHTML = actionOpts.join('');
        if (Array.from(actionSelect.options).some(opt => opt.value === selectedAction)) {
            actionSelect.value = selectedAction;
        }
    }
}

async function fetchTeamData() {
    const tbody = document.getElementById('teamTableBody');
    if (!tbody || !isAdminUser) return;

    if (adminTeamAbortController) {
        adminTeamAbortController.abort();
    }
    adminTeamAbortController = new AbortController();
    const requestId = ++adminTeamRequestSeq;

    try {
        const params = buildAdminActivityQueryParams(true);
        const res = await fetch(`api/admin_api.php?${params.toString()}`, {
            headers: { 'Accept': 'application/json' },
            signal: adminTeamAbortController.signal
        });
        const data = await res.json();
        if (requestId !== adminTeamRequestSeq || !res.ok || !data.success) return;

        const overview = data.system_overview || {};
        const pad2 = n => String(n || 0).padStart(2, '0');
        const elTotalUsers = document.getElementById('adminKpiTotalUsers');
        if (elTotalUsers) {
            elTotalUsers.textContent = pad2(overview.total_users);
            document.getElementById('adminKpiActiveUsers').textContent = `${overview.active_users || 0} active operators`;
            document.getElementById('adminKpiTotalDevices').textContent = pad2(overview.total_prototypes);
            document.getElementById('adminKpiOnlineDevices').textContent = pad2(overview.online_devices);
            document.getElementById('adminKpiActiveAlerts').textContent = pad2(overview.active_alerts);
            document.getElementById('adminKpiOfflineDevices').textContent = `${overview.offline_devices || 0} offline devices`;
        }

        const users = data.users || [];
        const devices = data.devices || [];

        syncAdminActivityFilterOptions(users, data.activity_actions || []);

        tbody.innerHTML = users.map(u => {
            const assignedBadges = (u.devices || []).map(d => `
                <span class="badge badge-offline font-mono-tech">
                    <span>${escapeHtml(d.device_code)}</span>
                    <button onclick="unassignDeviceFromUser(${u.id}, ${d.device_id})" class="modal-close" title="Remove">×</button>
                </span>
            `).join(' ');

            const deviceOptions = devices.map(d => `<option value="${d.id}">${escapeHtml(d.device_code)} — ${escapeHtml(d.device_name)}</option>`).join('');

            return `
                <tr class="searchable-row">
                    <td>
                        <div class="text-white">${escapeHtml(u.username)}</div>
                        <div class="card-subtitle">${escapeHtml(u.email)}</div>
                    </td>
                    <td>
                        <select
                            onchange="updateUserRole(${u.id}, this.value)"
                            class="form-select-pill"
                        >
                            <option value="user" ${u.role === 'user' ? 'selected' : ''}>user</option>
                            <option value="admin" ${u.role === 'admin' ? 'selected' : ''}>admin</option>
                        </select>
                    </td>
                    <td>
                        <button
                            onclick="toggleUserActive(${u.id})"
                            class="badge ${u.is_active === 1 ? 'badge-online' : 'badge-critical'}"
                        >
                            ${u.is_active === 1 ? 'Active' : 'Inactive'}
                        </button>
                    </td>
                    <td>${assignedBadges || '<span class="text-muted">None</span>'}</td>
                    <td class="table-cell-right">
                        <div class="page-actions" style="justify-content: flex-end;">
                            <select id="assignSelect-${u.id}" class="form-select-pill">
                                ${deviceOptions}
                            </select>
                            <button
                                onclick="assignDeviceToUser(${u.id})"
                                class="btn btn-secondary btn-sm"
                            >
                                Assign
                            </button>
                        </div>
                    </td>
                </tr>
            `;
        }).join('');

        const actLogs = data.activity_logs || data.recent_activity || [];
        const actPag  = data.activity_pagination || null;
        const page       = Math.max(1, Number(actPag?.page || 1));
        const perPage    = Math.max(1, Number(actPag?.per_page || 15));
        const totalRows  = Math.max(0, Number(actPag?.total_rows ?? actLogs.length));
        const totalPages = Math.max(1, Number(actPag?.total_pages || 1));

        adminActivityPage       = page;
        adminActivityTotalPages = totalPages;

        const countBadge = document.getElementById('adminActivityCountBadge');
        if (countBadge) {
            countBadge.textContent = `${totalRows.toLocaleString()} ${totalRows === 1 ? 'log' : 'logs'}`;
        }

        const rangeText = document.getElementById('adminActivityRangeText');
        if (rangeText) {
            if (totalRows === 0) {
                rangeText.textContent = 'Showing 0-0 of 0 entries';
            } else {
                const startRow = ((page - 1) * perPage) + 1;
                const endRow   = Math.min(page * perPage, totalRows);
                rangeText.textContent = `Showing ${startRow.toLocaleString()}-${endRow.toLocaleString()} of ${totalRows.toLocaleString()} entries`;
            }
        }

        const pageText = document.getElementById('adminActivityPageText');
        if (pageText) {
            pageText.textContent = `Page ${page} of ${totalPages}`;
        }

        const prevBtn = document.getElementById('adminActivityPrevBtn');
        const nextBtn = document.getElementById('adminActivityNextBtn');
        if (prevBtn) prevBtn.disabled = page <= 1;
        if (nextBtn) nextBtn.disabled = page >= totalPages;

        const actBody = document.getElementById('adminActivityTableBody');
        if (actBody) {
            if (!actLogs.length) {
                actBody.innerHTML = '<tr><td colspan="5" class="text-muted">No activity logs match the selected filters.</td></tr>';
            } else {
                actBody.innerHTML = actLogs.map(log => {
                    const isAlertAction = String(log.action || '').includes('UNAUTHORIZED') || String(log.action || '').includes('DELETE');
                    return `
                        <tr class="searchable-row">
                            <td class="font-mono-tech text-muted">${escapeHtml(log.created_at)}</td>
                            <td class="text-white">${escapeHtml(log.username || 'System / Hardware')}</td>
                            <td class="font-mono-tech text-cyan">${escapeHtml(log.device_code || '—')}</td>
                            <td>
                                <span class="badge ${isAlertAction ? 'badge-critical' : 'badge-info'} font-mono-tech">
                                    ${escapeHtml(log.action)}
                                </span>
                            </td>
                            <td>${escapeHtml(log.details)}</td>
                        </tr>
                    `;
                }).join('');
            }
        }
    } catch (e) {
        if (e && e.name === 'AbortError') return;
        console.error(e);
    }
}

async function toggleUserActive(userId) {
    const res = await fetch('api/admin_api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'toggle_active', user_id: userId })
    });
    const data = await res.json();
    if (!res.ok || !data.success) {
        showToast('Action Blocked', data.error || 'Error', 'error');
    } else {
        showToast('User Updated', 'Account status updated.', 'success');
    }
    fetchTeamData();
}

async function updateUserRole(userId, role) {
    const res = await fetch('api/admin_api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'update_role', user_id: userId, role })
    });
    const data = await res.json();
    if (!res.ok || !data.success) {
        showToast('Action Blocked', data.error || 'Error', 'error');
    } else {
        showToast('Role Updated', `Role set to ${role}.`, 'success');
    }
    fetchTeamData();
}

async function assignDeviceToUser(userId) {
    const sel = document.getElementById('assignSelect-' + userId);
    if (!sel) return;
    const res = await fetch('api/admin_api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'assign_device', user_id: userId, device_id: parseInt(sel.value, 10) })
    });
    const data = await res.json();
    if (data.success) {
        showToast('Assigned', 'Device assigned to operator.', 'success');
        fetchTeamData();
    }
}

async function unassignDeviceFromUser(userId, deviceId) {
    const res = await fetch('api/admin_api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'unassign_device', user_id: userId, device_id: deviceId })
    });
    const data = await res.json();
    if (data.success) {
        showToast('Unassigned', 'Device assignment removed.', 'info');
        fetchTeamData();
    }
}

async function submitCreateUser(event) {
    event.preventDefault();
    const payload = {
        action: 'create_user',
        username: document.getElementById('newOpUsername').value,
        email: document.getElementById('newOpEmail').value,
        password: document.getElementById('newOpPassword').value,
        role: document.getElementById('newOpRole').value,
        device_id: parseInt(document.getElementById('newOpDevice').value, 10)
    };
    const res = await fetch('api/admin_api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
    });
    const data = await res.json();
    if (data.success) {
        showToast('Operator Added', data.message, 'success');
        closeCreateUserModal();
        fetchTeamData();
    } else {
        showToast('Error', data.error || 'Failed to add operator', 'error');
    }
}
const submitNewOperator = submitCreateUser;

// ============================================================================
// AI INSIGHTS PAGE FUNCTIONS (ai_insights.php -> api/ai_insights.php)
// ============================================================================
async function fetchAiInsights(forceRefresh = false) {
    if (hasNoAssignedDevices || !document.getElementById('aiTrendText')) return;
    const scope     = document.getElementById('aiScopeSelect')?.value || 'device';
    const timeframe = document.getElementById('aiTimeframeSelect')?.value || 'last_20';
    const btn       = document.getElementById('aiRefreshBtn');
    const badge     = document.getElementById('aiSourceBadge');

    if (badge) {
        badge.textContent = 'Analyzing...';
        badge.className = 'badge badge-info font-mono-tech';
    }
    if (btn && forceRefresh) {
        btn.disabled = true;
    }

    try {
        const devParam = scope === 'all' ? 'all' : currentDeviceId;
        const url = `api/ai_insights.php?scope=${encodeURIComponent(scope)}&device_id=${encodeURIComponent(devParam)}&timeframe=${encodeURIComponent(timeframe)}&force_refresh=${forceRefresh ? 1 : 0}`;
        const res = await fetch(url, { headers: { 'Accept': 'application/json' } });
        const data = await res.json();

        if (!res.ok || !data.success) {
            showToast('AI Insights Error', data.error || 'Could not load AI analysis.', 'error');
            return;
        }

        const st = data.stats || {};
        const ai = data.ai || {};

        const liveTitleEl = document.getElementById('aiLiveCardTitle');
        const aiLiveEl = document.getElementById('aiLiveSnapshot');
        if (scope === 'all' && data.fleet_live && aiLiveEl) {
            if (liveTitleEl) liveTitleEl.textContent = 'Live Fleet Snapshot';
            const fl = data.fleet_live;
            const nodeSummaries = (fl.devices || []).map(d => {
                const lr = d.latest || {};
                const readingsStr = lr.temperature !== undefined
                    ? `${Number(lr.temperature).toFixed(1)}°C • ${Number(lr.humidity).toFixed(0)}% • ${d.is_stale ? 'Offline' : escapeHtml(lr.system_state)}`
                    : 'No telemetry';
                return renderKvRow(
                    `${d.device_code} • ${d.device_name}`,
                    readingsStr,
                    d.is_stale ? 'text-muted' : 'text-emerald'
                );
            }).join('');

            aiLiveEl.innerHTML = [
                renderKvRow('Prototypes', `${fl.total_prototypes} Total`),
                renderKvRow('Connectivity', `<span class="text-emerald">${fl.online_devices} Online</span> / <span class="text-muted">${fl.offline_devices} Offline</span>`),
                renderKvRow('Active Alerts', String(fl.active_alerts), Number(fl.active_alerts) > 0 ? 'text-amber' : 'text-emerald'),
                nodeSummaries
            ].join('');
        } else if (aiLiveEl && data.latest) {
            if (liveTitleEl) liveTitleEl.textContent = 'Live Chamber Readings';
            renderSingleLiveSnapshot(aiLiveEl, data.device.device_name, data.device.device_code, data.latest);
        }

        const startStr = st.period_start || '—';
        const endStr   = st.period_end || '—';
        const genStr   = ai.generated_at || '';
        const scopeTag = scope === 'all' ? 'System-Wide Fleet' : (data.device?.device_code || 'Chamber');
        document.getElementById('aiSubtitleMeta').textContent = st.sample_count > 0
            ? `[${scopeTag}] Analyzed ${st.sample_count} samples (${startStr} – ${endStr}) • Generated ${genStr}`
            : `[${scopeTag}] Insufficient telemetry samples for selected timeframe`;

        document.getElementById('aiStatsSnapshot').innerHTML = [
            renderKvRow('Scope', escapeHtml(data.device?.device_name || 'Chamber')),
            renderKvRow('Samples Analyzed', String(st.sample_count)),
            renderKvRow('Avg Temp (Range)', `${Number(st.temp_avg).toFixed(1)}°C (${Number(st.temp_min).toFixed(1)}°–${Number(st.temp_max).toFixed(1)}°)`, 'text-blue'),
            renderKvRow('Avg Humidity (Range)', `${Number(st.humidity_avg).toFixed(1)}% (${Number(st.humidity_min).toFixed(1)}%–${Number(st.humidity_max).toFixed(1)}%)`, 'text-cyan'),
            renderKvRow('Mean Heat Index', `${Number(st.heat_index_avg).toFixed(1)}°C`, 'text-amber'),
            renderKvRow('Relay Cycles', `Fan ${st.fan_active_count} / Mist ${st.mist_active_count}`),
            renderKvRow('Fault Events', String(st.fault_count), Number(st.fault_count) > 0 ? 'text-red' : 'text-emerald')
        ].join('');

        document.getElementById('aiTrendText').textContent = ai.trend_summary || '—';
        document.getElementById('aiAnomalyText').textContent = ai.anomaly_explanation || '—';
        document.getElementById('aiAdvisoryText').textContent = ai.recommendation || '—';

        if (badge) {
            if (ai.source === 'gemini') {
                badge.textContent = data.cached ? 'Gemini (Cached)' : 'Gemini AI';
                badge.className = 'badge badge-online font-mono-tech';
            } else if (ai.source === 'insufficient_data') {
                badge.textContent = 'Low Data';
                badge.className = 'badge badge-warning font-mono-tech';
            } else {
                badge.textContent = data.cached ? 'SQL Baseline (Cached)' : 'SQL Baseline';
                badge.className = 'badge badge-purple font-mono-tech';
            }
        }

        const noticeEl = document.getElementById('aiNoticeText');
        if (ai.status_notice) {
            noticeEl.textContent = ai.status_notice;
            noticeEl.classList.remove('hidden');
        } else {
            noticeEl.textContent = '';
            noticeEl.classList.add('hidden');
        }

        const applyBtn = document.getElementById('aiApplyThresholdsBtn');
        if (ai.suggested_thresholds && typeof ai.suggested_thresholds.temp_threshold !== 'undefined') {
            aiSuggestedThresholds = ai.suggested_thresholds;
            const t = Number(aiSuggestedThresholds.temp_threshold).toFixed(1);
            const hMin = Number(aiSuggestedThresholds.humidity_min).toFixed(1);
            const hMax = Number(aiSuggestedThresholds.humidity_max).toFixed(1);
            applyBtn.textContent = `Apply Suggested Thresholds (≤${t}°C, ${hMin}%–${hMax}%)`;
            applyBtn.classList.remove('hidden');
        } else {
            aiSuggestedThresholds = null;
            applyBtn.classList.add('hidden');
        }

        if (forceRefresh) {
            showToast('Analysis Updated', `Refreshed insights for ${data.device.device_code}.`, 'info');
        }
    } catch (e) {
        console.error(e);
    } finally {
        if (btn) btn.disabled = false;
    }
}
const refreshAiPanel = fetchAiInsights;

async function applyAiSuggestedThresholds() {
    if (!aiSuggestedThresholds) return;
    const t = Number(aiSuggestedThresholds.temp_threshold).toFixed(1);
    const hMin = Number(aiSuggestedThresholds.humidity_min).toFixed(1);
    const hMax = Number(aiSuggestedThresholds.humidity_max).toFixed(1);
    const mistSec = parseInt(document.getElementById('inputMaxMistSeconds')?.value || '180', 10);

    const confirmed = window.confirm(
        `Apply AI-suggested thresholds to ${currentDeviceCode}?\n\n` +
        `• Temperature Threshold: ${t}°C\n` +
        `• Humidity Range: ${hMin}% – ${hMax}% RH\n` +
        `• Max Mist Duration: ${mistSec}s\n\n` +
        `This will queue settings as PENDING until the ESP32 acknowledges.`
    );
    if (!confirmed) return;

    const res = await fetch('api/update_settings.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            device_id: currentDeviceId,
            temp_threshold: parseFloat(t),
            humidity_min: parseFloat(hMin),
            humidity_max: parseFloat(hMax),
            max_mist_seconds: mistSec
        })
    });
    const data = await res.json();
    if (res.ok && data.success) {
        showToast('Suggested Thresholds Applied', data.message, 'warning');
        fetchDashboardData(true);
    } else {
        showToast('Update Failed', data.error || 'Could not apply suggested thresholds.', 'error');
    }
}

// ============================================================================
// THRESHOLD & SIMULATOR FUNCTIONS
// ============================================================================
async function submitThresholds(event) {
    event.preventDefault();
    const payload = {
        device_id: currentDeviceId,
        temp_threshold: parseFloat(document.getElementById('inputTempThreshold').value),
        humidity_min: parseFloat(document.getElementById('inputHumidityMin').value),
        humidity_max: parseFloat(document.getElementById('inputHumidityMax').value),
        max_mist_seconds: parseInt(document.getElementById('inputMaxMistSeconds').value, 10)
    };

    const res = await fetch('api/update_settings.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
    });
    const data = await res.json();
    if (!res.ok || !data.success) {
        showToast('Update Failed', data.error || 'Invalid thresholds.', 'error');
        return;
    }
    isEditingThresholds = false;
    showToast('Thresholds Saved', data.message, 'warning');
    fetchDashboardData(true);
}
const saveThresholds = submitThresholds;

function updateActuatorSwitchUI({ rowId, btnId, labelId, isOn, isManual, activeColorClass }) {
    const row = document.getElementById(rowId);
    const btn = document.getElementById(btnId);
    const lbl = document.getElementById(labelId);

    if (row) {
        row.classList.toggle('disabled', !isManual);
    }
    if (btn) {
        btn.disabled = !isManual;
        btn.classList.toggle('on', isOn);
        btn.setAttribute('aria-checked', isOn ? 'true' : 'false');
    }
    if (lbl) {
        lbl.textContent = isOn ? 'ON' : 'OFF';
        lbl.className = `toggle-state-text font-mono-tech ${isOn ? activeColorClass : 'text-muted'}`;
    }
}

function syncActuatorOverrideUI(settings) {
    const modeBadge = document.getElementById('overrideModeBadge');
    if (!modeBadge || !settings) return;

    const mode = String(settings.control_mode || 'AUTO').toUpperCase() === 'MANUAL' ? 'MANUAL' : 'AUTO';
    const fan  = String(settings.manual_fan || 'OFF').toUpperCase() === 'ON' ? 'ON' : 'OFF';
    const mist = String(settings.manual_mist || 'OFF').toUpperCase() === 'ON' ? 'ON' : 'OFF';

    currentControlState.control_mode = mode;
    currentControlState.manual_fan   = fan;
    currentControlState.manual_mist  = mist;

    const isManual = mode === 'MANUAL';
    modeBadge.textContent = mode;
    modeBadge.className = isManual
        ? 'badge badge-warning font-mono-tech'
        : 'badge badge-info font-mono-tech';

    const btnAuto = document.getElementById('btnModeAuto');
    const btnManual = document.getElementById('btnModeManual');
    if (btnAuto) btnAuto.classList.toggle('active', !isManual);
    if (btnManual) btnManual.classList.toggle('active', isManual);

    const modeNote = document.getElementById('overrideModeNote');
    if (modeNote) {
        modeNote.textContent = isManual
            ? 'Manual override active — switches queue commands to ESP32'
            : 'Automatic threshold control active';
    }

    updateActuatorSwitchUI({
        rowId: 'overrideFanRow',
        btnId: 'toggleManualFan',
        labelId: 'toggleManualFanLabel',
        isOn: fan === 'ON',
        isManual,
        activeColorClass: 'text-emerald'
    });
    updateActuatorSwitchUI({
        rowId: 'overrideMistRow',
        btnId: 'toggleManualMist',
        labelId: 'toggleManualMistLabel',
        isOn: mist === 'ON',
        isManual,
        activeColorClass: 'text-cyan'
    });
}

async function postControlOverrideUpdate(nextState, toastTitle, toastMessage) {
    if (!currentDeviceId || currentControlState.isUpdating) return;
    currentControlState.isUpdating = true;
    try {
        const res = await fetch('api/update_settings.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                action: 'update_control_mode',
                device_id: currentDeviceId,
                control_mode: nextState.control_mode,
                manual_fan: nextState.manual_fan,
                manual_mist: nextState.manual_mist
            })
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            showToast('Override Update Failed', data.error || 'Could not update actuator control.', 'error');
            return;
        }
        syncActuatorOverrideUI(data.settings);
        showToast(toastTitle, toastMessage, 'warning');
        fetchDashboardData(false);
    } catch (err) {
        showToast('Network Error', 'Failed to send actuator command.', 'error');
    } finally {
        currentControlState.isUpdating = false;
    }
}

async function setControlMode(mode) {
    const normalized = String(mode || 'AUTO').toUpperCase() === 'MANUAL' ? 'MANUAL' : 'AUTO';
    if (!currentDeviceId || currentControlState.isUpdating || currentControlState.control_mode === normalized) {
        return;
    }
    await postControlOverrideUpdate(
        {
            control_mode: normalized,
            manual_fan: currentControlState.manual_fan,
            manual_mist: currentControlState.manual_mist
        },
        'Control Mode Updated',
        `Switched to ${normalized} mode — status PENDING until ESP32 syncs.`
    );
}

async function toggleManualActuator(actuator) {
    if (!currentDeviceId || currentControlState.isUpdating || currentControlState.control_mode !== 'MANUAL') {
        return;
    }
    const nextFan = actuator === 'fan'
        ? (currentControlState.manual_fan === 'ON' ? 'OFF' : 'ON')
        : currentControlState.manual_fan;
    const nextMist = actuator === 'mist'
        ? (currentControlState.manual_mist === 'ON' ? 'OFF' : 'ON')
        : currentControlState.manual_mist;

    const targetLabel = actuator === 'fan' ? 'Cooling Fan (K1)' : 'Mist Maker (K2)';
    const targetVal   = actuator === 'fan' ? nextFan : nextMist;

    await postControlOverrideUpdate(
        {
            control_mode: 'MANUAL',
            manual_fan: nextFan,
            manual_mist: nextMist
        },
        'Actuator Command Queued',
        `${targetLabel} set to ${targetVal} — status PENDING until ESP32 syncs.`
    );
}

async function simulateEsp32Sync(targetDeviceCode = null) {
    const code = targetDeviceCode || currentDeviceCode || 'ATMOS-01';
    const res = await fetch('api/device_sync.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ device_code: code, settings_ack: 1, simulate: true })
    });
    const data = await res.json();
    if (res.ok && data.success) {
        showToast(`Synced ${data.device_code}`, `${data.telemetry.temperature}°C • ${data.telemetry.humidity}% RH • ${data.device_settings.ack_status}`, 'success');
        fetchDashboardData(false);
    } else {
        showToast('Sync Blocked', data.error || 'Error', 'error');
    }
}

async function runPresetSync(preset) {
    const code = document.getElementById('simDeviceCode')?.value || currentDeviceCode || 'ATMOS-01';
    let payload = { device_code: code, settings_ack: 1 };
    if (preset === 'NORMAL') {
        payload = { device_code: code, temperature: 28.2, humidity: 61.0, water_level: 'OK', fan_status: 'OFF', mist_status: 'OFF', system_state: 'IDLE', settings_ack: 1 };
    } else if (preset === 'HIGH_TEMP') {
        payload = { device_code: code, temperature: 32.4, humidity: 46.5, water_level: 'OK', fan_status: 'ON', mist_status: 'ON', system_state: 'ACTIVE', settings_ack: 1 };
    } else if (preset === 'LOW_WATER') {
        payload = { device_code: code, temperature: 30.8, humidity: 48.0, water_level: 'LOW', fan_status: 'ON', mist_status: 'OFF', system_state: 'FAULT', fault_reason: 'LOW WATER', settings_ack: 1 };
    }

    const res = await fetch('api/device_sync.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
    });
    const data = await res.json();
    if (res.ok && data.success) {
        showToast(`Simulated ${preset}`, `${data.device_code}: ${data.telemetry.temperature}°C, Water ${data.telemetry.water_level}`, 'success');
        closeSimulatorModal();
        fetchDashboardData(false);
        fetchAlertsData();
    } else {
        showToast(`Access Rejected (HTTP ${res.status})`, data.error || 'Unauthorized device access blocked.', 'error');
    }
}

async function submitCustomSync(event) {
    event.preventDefault();
    const payload = {
        device_code: document.getElementById('simDeviceCode').value,
        temperature: parseFloat(document.getElementById('simTemp').value),
        humidity: parseFloat(document.getElementById('simHumidity').value),
        water_level: document.getElementById('simWater').value,
        settings_ack: parseInt(document.getElementById('simAck').value, 10)
    };
    const res = await fetch('api/device_sync.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
    });
    const data = await res.json();
    if (res.ok && data.success) {
        showToast(`Packet Synced (${data.device_code})`, `${data.telemetry.temperature}°C, ${data.telemetry.humidity}% RH`, 'success');
        closeSimulatorModal();
        fetchDashboardData(false);
        fetchAlertsData();
    } else {
        showToast(`Access Rejected (HTTP ${res.status})`, data.error || 'Unauthorized device access blocked.', 'error');
    }
}

async function testRestrictedAccess403() {
    const sel = document.getElementById('simDeviceCode');
    const selectedOpt = sel ? sel.options[sel.selectedIndex] : null;
    const targetDevId = selectedOpt ? parseInt(selectedOpt.getAttribute('data-device-id') || '2', 10) : 2;

    const res = await fetch(`api/dashboard_data.php?device_id=${encodeURIComponent(targetDevId)}`, {
        headers: { 'Accept': 'application/json' }
    });
    const data = await res.json();
    if (res.status === 403) {
        showToast('HTTP 403 Forbidden (Data Isolation)', data.error, 'error');
        return;
    }

    const altDevId = targetDevId === 1 ? 2 : 1;
    const resAlt = await fetch(`api/dashboard_data.php?device_id=${encodeURIComponent(altDevId)}`, {
        headers: { 'Accept': 'application/json' }
    });
    const dataAlt = await resAlt.json();
    if (resAlt.status === 403) {
        showToast('HTTP 403 Forbidden (Data Isolation)', dataAlt.error, 'error');
        return;
    }

    showToast('Admin Authorized (HTTP 200)', 'Admin role has global access. Log in as user1 or user2 to trigger HTTP 403 Data Isolation.', 'info');
}

function exportTelemetryCsv() {
    window.location.href = `api/analytics_api.php?device_id=${encodeURIComponent(currentDeviceId)}&range=all&export=csv`;
}

function filterTablesBySearch(query) {
    const q = String(query || '').toLowerCase().trim();
    document.querySelectorAll('.searchable-row').forEach(row => {
        row.style.display = (q === '' || row.textContent.toLowerCase().includes(q)) ? '' : 'none';
    });
}

// ============================================================================
// PAGE BOOTSTRAP (Guarded per PHP Page)
// ============================================================================
document.addEventListener('DOMContentLoaded', () => {
    if (urlParams.get('error') === 'unauthorized') {
        showToast('HTTP 403 Forbidden', 'Administrator privileges are required to access Team Management.', 'error');
    }

    if (hasNoAssignedDevices) {
        return;
    }

    // 1. Overview Page (dashboard.php)
    if (document.getElementById('telemetryChart')) {
        initOverviewChart();
        fetchDashboardData(true);
        setInterval(() => fetchDashboardData(false), 3000);
        return;
    }

    // 2. Devices Page (devices.php)
    if (document.getElementById('authorizedDevicesTableBody')) {
        fetchDashboardData(false);
        setInterval(() => fetchDashboardData(false), 3000);
        return;
    }

    // 3. Alerts Page (alerts.php)
    if (document.getElementById('fullAlertsTableBody')) {
        fetchDashboardData(false);
        fetchAlertsData();
        setInterval(() => fetchAlertsData(), 5000);
        return;
    }

    // 4. Analytics Page (analytics.php)
    if (document.getElementById('analyticsTrendChart')) {
        const anSelect = document.getElementById('analyticsDeviceSelect');
        if (anSelect) {
            anSelect.value = String(currentDeviceId);
        }
        initAnalyticsCharts();
        fetchDashboardData(false);
        fetchAnalyticsData();
        return;
    }

    // 5. AI Insights Page (ai_insights.php)
    if (document.getElementById('aiTrendText')) {
        fetchDashboardData(false);
        fetchAiInsights(false);
        return;
    }

    // 6. Admin Team Management Page (admin.php)
    if (document.getElementById('teamTableBody')) {
        fetchDashboardData(false);
        fetchTeamData();
    }
});
