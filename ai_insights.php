<?php
/**
 * AtmosSense — Gemini AI Climate Diagnostics & Advisory (ai_insights.php)
 * Enforces requireAuth(). Visually separates Measured Facts (Live Chamber Readings),
 * Calculated Statistics (Statistical Baseline), and AI Interpretations (Diagnostic Recommendation).
 */

declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';

requireAuth();

$pageTitle = 'AtmosSense — AI Insights';
require_once __DIR__ . '/includes/header.php';
?>

<?php if ($hasNoAssignedDevice): ?>
    <?php renderUnassignedDeviceCard(); ?>
<?php else: ?>
<section id="tab-ai" class="page-section">
    <!-- Top Section Title + Timeframe Selector + Refresh Button -->
    <div class="page-header">
        <div>
            <h1 class="page-title">AI Insights</h1>
            <p id="aiSubtitleMeta" class="page-subtitle">Climate diagnostics and operational recommendations</p>
        </div>

        <div class="page-actions">
            <?php if ($userRole === 'admin'): ?>
                <select
                    id="aiScopeSelect"
                    onchange="refreshAiPanel(false)"
                    class="form-select-pill"
                >
                    <option value="device">Selected Prototype</option>
                    <option value="all">System-Wide (All Prototypes)</option>
                </select>
            <?php endif; ?>

            <select
                id="aiTimeframeSelect"
                onchange="refreshAiPanel(false)"
                class="form-select-pill"
            >
                <option value="last_20">Last 20 Samples</option>
                <option value="24h">Last 24 Hours</option>
                <option value="7d">Last 7 Days</option>
            </select>

            <button
                type="button"
                id="aiRefreshBtn"
                onclick="refreshAiPanel(true)"
                class="btn btn-primary"
            >
                <i data-lucide="sparkles" class="w-3.5 h-3.5"></i>
                <span>Refresh Analysis</span>
            </button>
        </div>
    </div>

    <!-- 3-Column Card Layout: Measured Facts | Calculated Statistics | AI Interpretations -->
    <div class="ai-insights-grid">
        <!-- Card 1: Measured Facts (Live Chamber Readings) -->
        <div class="ios-card">
            <div class="card-header">
                <div class="kpi-label text-blue">
                    <i data-lucide="radio" class="w-4 h-4"></i>
                    <span id="aiLiveCardTitle">Live Chamber Readings</span>
                </div>
            </div>
            <div id="aiLiveSnapshot" class="form-stack">
                <!-- Populated by assets/js/app.js -->
            </div>
        </div>

        <!-- Card 2: Calculated Statistics (Statistical Baseline) -->
        <div class="ios-card">
            <div class="card-header">
                <div class="kpi-label text-cyan">
                    <i data-lucide="calculator" class="w-4 h-4"></i>
                    <span>Statistical Baseline</span>
                </div>
            </div>
            <div id="aiStatsSnapshot" class="form-stack">
                <!-- Populated by assets/js/app.js -->
            </div>
        </div>

        <!-- Card 3: AI Interpretations (Diagnostic Recommendation) -->
        <div class="ios-card">
            <div class="card-header">
                <div class="kpi-label text-purple">
                    <i data-lucide="sparkles" class="w-4 h-4"></i>
                    <span>Diagnostic Recommendation</span>
                </div>
                <span id="aiSourceBadge" class="badge badge-purple font-mono-tech">Ready</span>
            </div>

            <div class="form-stack">
                <div class="kpi-well">
                    <div class="kpi-sub-label">Trend Summary</div>
                    <div id="aiTrendText" class="card-subtitle text-white">Loading trend summary...</div>
                </div>

                <div class="kpi-well">
                    <div class="kpi-sub-label">Anomaly Explanation</div>
                    <div id="aiAnomalyText" class="card-subtitle text-white">Loading anomaly analysis...</div>
                </div>

                <div class="kpi-well">
                    <div class="kpi-sub-label">Recommendation</div>
                    <div id="aiAdvisoryText" class="card-subtitle text-white">Loading operational recommendation...</div>
                </div>
            </div>

            <div class="modal-body">
                <p id="aiNoticeText" class="card-subtitle hidden"></p>
                <button
                    type="button"
                    id="aiApplyThresholdsBtn"
                    onclick="applyAiSuggestedThresholds()"
                    class="btn btn-primary btn-block hidden"
                >
                    <i data-lucide="sliders-horizontal" class="w-3.5 h-3.5"></i>
                    <span>Apply Suggested Thresholds</span>
                </button>
            </div>
        </div>
    </div>
</section>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
