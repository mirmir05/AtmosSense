<?php
/**
 * AtmosSense — Shared Left Sidebar Navigation (includes/sidebar.php)
 * Highlights active page automatically via basename($_SERVER['PHP_SELF']).
 */

declare(strict_types=1);

$currentPage = basename($_SERVER['PHP_SELF'] ?? 'dashboard.php');
$userRole    = (string)($_SESSION['role'] ?? 'user');
?>
<!-- Mobile Backdrop Overlay -->
<div
    id="sidebarBackdrop"
    onclick="toggleMobileSidebar(false)"
    class="sidebar-backdrop hidden"
></div>

<!-- Sidebar Navigation -->
<aside id="appSidebar" class="sidebar">
    <!-- Brand Header -->
    <div class="sidebar-header">
        <a href="dashboard.php" class="sidebar-brand">
            <div class="sidebar-brand-icon">
                <i data-lucide="activity" class="w-5 h-5"></i>
            </div>
            <div>
                <div class="sidebar-brand-title">AtmosSense</div>
                <div class="sidebar-brand-sub">AI Monitoring</div>
            </div>
        </a>
        <button
            type="button"
            onclick="toggleMobileSidebar(false)"
            class="sidebar-close-btn"
            aria-label="Close menu"
        >
            <i data-lucide="x" class="w-5 h-5"></i>
        </button>
    </div>

    <!-- Navigation Links -->
    <nav class="sidebar-nav">
        <a
            href="dashboard.php"
            class="sidebar-link <?= $currentPage === 'dashboard.php' ? 'active' : '' ?>"
        >
            <i data-lucide="layout-grid" class="w-4 h-4"></i>
            <span>Overview</span>
        </a>

        <a
            href="devices.php"
            class="sidebar-link <?= $currentPage === 'devices.php' ? 'active' : '' ?>"
        >
            <i data-lucide="radio" class="w-4 h-4"></i>
            <span>Devices</span>
        </a>

        <a
            href="alerts.php"
            class="sidebar-link sidebar-link-between <?= $currentPage === 'alerts.php' ? 'active' : '' ?>"
        >
            <span class="kpi-label">
                <i data-lucide="alert-triangle" class="w-4 h-4"></i>
                <span>Alerts</span>
            </span>
            <span id="sidebarAlertBadge" class="badge badge-critical font-mono-tech hidden">0</span>
        </a>

        <a
            href="analytics.php"
            class="sidebar-link <?= $currentPage === 'analytics.php' ? 'active' : '' ?>"
        >
            <i data-lucide="trending-up" class="w-4 h-4"></i>
            <span>Analytics</span>
        </a>

        <?php if ($userRole === 'admin'): ?>
            <a
                href="admin.php"
                class="sidebar-link <?= $currentPage === 'admin.php' ? 'active' : '' ?>"
            >
                <i data-lucide="users" class="w-4 h-4"></i>
                <span>Team Management</span>
            </a>
        <?php endif; ?>

        <a
            href="ai_insights.php"
            class="sidebar-link <?= $currentPage === 'ai_insights.php' ? 'active' : '' ?>"
        >
            <i data-lucide="sparkles" class="w-4 h-4"></i>
            <span>AI Insights</span>
        </a>
    </nav>

    <!-- Bottom Log Out Link -->
    <div class="sidebar-footer">
        <a href="logout.php" class="sidebar-link">
            <i data-lucide="log-out" class="w-4 h-4"></i>
            <span>Log Out</span>
        </a>
    </div>
</aside>
