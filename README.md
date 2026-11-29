# AtmosSense — Dual-Relay IoT Climate Monitoring, Automated Chamber Control & AI Diagnostics System

**AtmosSense** is an end-to-end IoT climate monitoring, automated chamber regulation, and AI analytics platform built on an **ESP32** microcontroller, a role-based **PHP 8 / MySQL** web application (XAMPP), and **Google Gemini (`gemini-3.5-flash-lite`)** diagnostics.

Housed inside a partitioned dual-bay miniature enclosure that separates dry electronics from the humidified sensing chamber, the ESP32 autonomously regulates temperature and relative humidity with local hardware fail-safes while synchronizing telemetry and two-way configuration updates every 4 seconds with the web dashboard.

---

## Key Features

### Autonomous ESP32 Edge Controller (`firmware/AtmosSense/AtmosSense.ino`)
- **Non-Blocking `millis()` Architecture:** Independent 2-second local sensor/control loop, 4-second HTTP JSON backend sync, and 10-second background Wi-Fi reconnection routine.
- **AUTO Climate Regulation:** Cooling fan (`K1`) activates above `temp_threshold` (default `30.0 C`); ultrasonic mist maker (`K2`) uses a humidity hysteresis band (`humidity_min` `50.0%` ON to `humidity_max` `75.0%` OFF) to prevent relay chatter.
- **MANUAL Override & Hardware Fail-Safes:** Supports remote relay toggling from the web dashboard with automatic revert to `AUTO` if Wi-Fi drops. Enforces local hardware interlocks in both modes for `DHT22_FAIL` (both relays OFF), `LOW WATER` (`ADC < 500`, mist locked OFF), and `MIST_TIMEOUT` (configurable `10-600s`, default `180s` + `60s` safety cooldown).
- **Pulsed Water Probe & Flicker-Free 16x2 I2C LCD:** Energizes the analog water level sensor at `3.3V` for only `10 ms` per reading to prevent electrolytic corrosion, and renders live telemetry and status flags on the `0x27` LCD using fixed-width buffers.

### Role-Based Web Application (PHP 8 / MySQL / Vanilla JS)
- **Backend-Enforced RBAC (`admin` & `user`):** Bcrypt password hashing (`password_hash()`), concurrent multi-user sessions, per-user prototype assignments, unassigned operator landing state (*"No Climate Node Assigned Yet"*), immediate session termination on account deactivation, and `HTTP 403 Forbidden` enforcement logged to `activity_logs`.
- **Live Chamber Overview (`dashboard.php`):** Real-time Temperature, NOAA Steadman-Rothfusz Heat Index, Humidity, Water Level, Actuator states, rolling 20-sample Chart.js graph, 15-second heartbeat Online/Offline detection, built-in ESP32 Telemetry Simulator modal, and two-way threshold/override synchronization (`PENDING` to `ACKNOWLEDGED`).
- **Device Management (`devices.php`):** Fleet status KPIs, circular zone health gauges, live sync triggers, and full administrator CRUD for climate prototypes.
- **Alerts & Rules Engine (`alerts.php`):** Configurable per-device alert rules (`temperature`, `humidity`, `water_level`), 60-second duplicate-alert cooldown, and incident lifecycle management (`Active`, `Resolved`, `Archived`).
- **Historical Analytics & Paginated Telemetry Inventory (`analytics.php`):** Combined Prototype (including Admin System-Wide), User, and Preset/Custom Date filtering with `AbortController` race-condition guards, anti-double-counting SQL subqueries for shared prototypes, date-aware chart downsampling (up to 40 points), Cross-Device Comparison, server-side paginated **Detailed Telemetry History** (`15/25/50/100` rows per page + `ALL/IDLE/ACTIVE/FAULT` state filter), and full filtered CSV export.
- **Administrator Portal & Paginated Audit Trail (`admin.php`):** Fleet KPIs, operator creation, role updates, soft account activation/deactivation (with self-lockout protection), live device assignment management, and server-side paginated **Recent System Activity** audit logs filterable by User (including `System / Hardware`), Action, and Timeframe with filtered CSV export.

### SQL-First Google Gemini AI Insights (`ai_insights.php` & `api/ai_insights.php`)
- **Measured vs. Calculated vs. AI Separation:** Computes verified metrics in MySQL/PHP first, then sends compact statistical summaries, active thresholds, and recent alerts to `gemini-3.5-flash-lite` (`temperature: 0.2`, JSON response mode) for Single-Prototype and Admin System-Wide diagnostics.
- **Human-in-the-Loop Control Boundary:** AI has zero direct write access to hardware or settings; **Apply Suggested Thresholds** always opens a confirmation dialog before queuing a standard `PENDING` update.
- **Caching, Rate Limiting & Graceful Fallback:** Session caching (`$_SESSION['ai_cache']`), 15-per-hour forced-refresh limit, insufficient-data protection (`< 3` samples), and automatic fallback to deterministic **SQL Baseline** diagnostics if the API key is unconfigured, rate-limited, or unreachable.

---

## Hardware Architecture & ESP32 Pinout

AtmosSense uses a **left-side-only breadboard layout** (`VIN` on Row 2, `GPIO 12` left unconnected for clean ESP32 boot) and splits logic power (laptop USB-C) from actuator load power (external 5V adapter via a 2-in-4-out dual-rail lever wire splitter where load GND never enters the relay screw terminals).

| Component | ESP32 / Rail Pin | Signal / Notes |
| :--- | :--- | :--- |
| **DHT22 Sensor** | `GPIO 13` (3.3V PWR), `GPIO 14` (DAT), `GND` | Software-powered `3.3V` isolation; Temperature (C) & Relative Humidity (%) |
| **Water Level Sensor** | `GPIO 27` (3.3V PWR), `GPIO 34` (ADC1 SIG), `GND` | Pulsed `HIGH` for `10 ms` per read (`>= 500` = `OK`, `< 500` = `LOW`) |
| **Relay 1 — Cooling Fan (`K1`)** | `GPIO 25` (IN1), 5V Rail, `GND` | **Active-LOW** (`LOW = ON`, `HIGH = OFF`); switches external 5V fan via `COM`/`NO` |
| **Relay 2 — Mist Maker (`K2`)** | `GPIO 26` (IN2), 5V Rail, `GND` | **Active-LOW** (`LOW = ON`, `HIGH = OFF`); switches external 5V mist USB-C via `COM`/`NO` |
| **16x2 I2C LCD** | `GPIO 32` (SDA), `GPIO 33` (SCL), 5V Rail, `GND` | Custom I2C bus (`Wire.begin(32, 33)`), I2C address `0x27` |
| **Boot Safety** | `GPIO 12`, `GPIO 35` | Intentionally left unconnected |

### 16x2 I2C LCD Indicator Legend
- **Line 1:** `T:XX.XC` (Temperature), `H: XX%` (Humidity), `*` (Wi-Fi Connected) / `!` (Wi-Fi Offline — local AUTO active)
- **Line 2:** `IDLE` / `ACT` / `MAN` / `FLT` (Operating State), `F:0` or `F:1` (Fan Relay), `M:0` or `M:1` (Mist Relay), `WOK` (Water OK) / `WLO` (Low Water Lockout)
- **Full-Screen Fault:** `DHT22 FAULT!` (both relays forced OFF immediately)

---

## Project Structure

```text
AtmosSense/
├── api/
│   ├── admin_api.php          # Fleet overview, user/role/device CRUD, paginated audit logs & CSV
│   ├── ai_insights.php        # SQL-first Gemini API integration, caching & SQL Baseline fallback
│   ├── alerts_api.php         # Alert rules CRUD & incident lifecycle transitions
│   ├── analytics_api.php      # Combined filters, trends, paginated telemetry history & CSV export
│   ├── dashboard_data.php     # Live telemetry, 15s heartbeat, SQL stats & fleet summary
│   ├── device_sync.php        # ESP32 4-second bidirectional JSON sync (X-Device-Key)
│   └── update_settings.php    # Threshold & AUTO/MANUAL override updates (sets PENDING)
├── assets/
│   ├── css/style.css          # Responsive dark-mode styling & pagination components
│   └── js/app.js              # Page-guarded AJAX polling, Chart.js & AbortController pagination
├── config/
│   ├── db.php                 # PDO connection (native prepares), auto-bootstrap & Heat Index math
│   ├── secrets.example.php    # Safe template for API & device keys (tracked in Git)
│   └── secrets.php            # Local credentials (excluded via .gitignore — do NOT commit)
├── firmware/
│   └── AtmosSense/
│       └── AtmosSense.ino     # Non-blocking ESP32 firmware with fail-safes & I2C LCD
├── includes/
│   ├── auth.php               # Session verification, RBAC guards & audit logging
│   ├── header.php             # Shared topbar, device switcher & ESP32 telemetry simulator modal
│   ├── sidebar.php            # Role-aware collapsible navigation drawer
│   └── footer.php             # Shared layout closing tags & app.js loader
├── admin.php                  # Team & prototype management + paginated audit trail (Admin only)
├── ai_insights.php            # Three-column Measured / Calculated / AI diagnostics page
├── alerts.php                 # System alerts table & alert rules management modals
├── analytics.php              # Historical trends, comparison & paginated Detailed Telemetry History
├── dashboard.php              # Live chamber overview, thresholds & manual relay override
├── database.sql               # 8-table MySQL InnoDB schema & seed records
├── devices.php                # Fleet health gauges, sync triggers & admin device CRUD
├── index.php                  # Authenticated session router
├── login.php                  # User & Admin bcrypt sign-in
├── logout.php                 # Secure session teardown
├── register.php               # Standard operator registration
├── .gitignore                 # Excludes config/secrets.php and config/.env
└── README.md                  # Project documentation
```

---

## Database Schema Overview (`database.sql`)

AtmosSense uses **8 normalized InnoDB tables** (`utf8mb4_unicode_ci`, `Asia/Manila` UTC+8):

1. **`users`** — RBAC accounts (`username`, `email`, bcrypt `password_hash`, `role` ENUM `admin`/`user`, `is_active`).
2. **`devices`** — Registered ESP32 prototypes (`device_code`, `device_name`, `device_type`, `zone`, `last_seen`).
3. **`device_assignments`** — Many-to-many authorization mapping (`UNIQUE(user_id, device_id)`, `ON DELETE CASCADE`).
4. **`device_settings`** — Strict 1-to-1 per-device thresholds, `control_mode`, manual states, `ack_status` (`PENDING`/`ACKNOWLEDGED`), `updated_at`, and `acknowledged_at`.
5. **`sensor_logs`** — Time-series telemetry (`temperature`, `humidity`, `heat_index`, `water_level`, actuator states, `system_state`, `fault_reason`) with composite index `(device_id, created_at)`.
6. **`alert_rules`** — Configurable per-device trigger rules (`metric`, `operator`, `threshold_value`, `severity`, `is_active`).
7. **`system_alerts`** — Triggered alert records (`Active`/`Resolved`/`Archived`) with composite index `(device_id, status)`.
8. **`activity_logs`** — Permanent security and operational audit trail (`ON DELETE SET NULL` on `user_id` and `device_id`).

---

## Setup & Installation Guide

### 1. Prerequisites
- **XAMPP** (Apache 2.4 + MySQL/MariaDB + PHP 8.x with `pdo_mysql` and `curl` enabled)
- **Arduino IDE 2.x** with **ESP32** board package (`DOIT ESP32 DEVKIT V1`) and libraries: `DHT sensor library`, `Adafruit Unified Sensor`, `ArduinoJson`, `LiquidCrystal I2C`
- A **Google Gemini API key** (optional — without a valid key, AI Insights degrades cleanly to `SQL Baseline` fallback)

### 2. Deploy the Web Application
1. Clone or copy this repository into your XAMPP web root:
   ```text
   C:\xampp\htdocs\atmossense
   ```
2. Start **Apache** and **MySQL** in the XAMPP Control Panel.
3. Open **phpMyAdmin** (`http://localhost/phpmyadmin`), create a database named `atmossense`, and import `database.sql` (or visit the app to trigger automatic schema bootstrapping in `config/db.php`).
4. Verify database credentials in `config/db.php` (default XAMPP: host `localhost`, user `root`, password `""`, database `atmossense`).

### 3. Configure Local Secrets (`config/secrets.php`)
1. Duplicate `config/secrets.example.php` and rename the copy to `config/secrets.php`.
2. Fill in your local keys inside `config/secrets.php`:
   ```php
   <?php
   define('GEMINI_API_KEY', 'YOUR_GEMINI_API_KEY_HERE');
   define('DEVICE_API_KEY', 'YOUR_DEVICE_API_KEY_HERE');
   ```
   > **Security Note:** Never commit `config/secrets.php` or real credentials to Git. `config/secrets.php` is excluded via `.gitignore`.

### 4. Configure & Flash the ESP32 (`firmware/AtmosSense/AtmosSense.ino`)
1. Open `firmware/AtmosSense/AtmosSense.ino` in the Arduino IDE.
2. Replace the placeholder constants at the top of the sketch:
   - `<YOUR_WIFI_SSID>` and `<YOUR_WIFI_PASSWORD>` (2.4 GHz Wi-Fi network shared with the XAMPP host)
   - `http://<HOST_IPV4>/atmossense/api/device_sync.php` (host laptop's local IPv4 address via `ipconfig`)
   - `<DEVICE_API_KEY>` matching `DEVICE_API_KEY` in `config/secrets.php`
3. Select **DOIT ESP32 DEVKIT V1** and your COM port, upload the sketch, and open Serial Monitor at `115200` baud to confirm HTTP `200` sync responses.

### 5. Access the Application
- Navigate to `http://localhost/atmossense/` in your browser.
- Sign in with an **Admin** or **User** account (change seeded default passwords immediately after initial setup).

---

## Security & Engineering Limitations

- **Server-Side RBAC & PDO Safety:** All endpoints enforce `requireAuth()`, `requireAdmin()`, and `verifyDeviceAccess()` via `includes/auth.php`, use native PDO prepared statements (`PDO::ATTR_EMULATE_PREPARES => false`) with explicit `PDO::PARAM_INT` pagination binds, and validate `X-Device-Key` via timing-safe `hash_equals()`.
- **Known Scope Limitations:**
  - The 5V DC exhaust fan provides passive ambient ventilation rather than active sub-ambient cooling below room temperature.
  - Local XAMPP deployment runs over LAN HTTP for academic evaluation rather than production HTTPS/TLS.
  - During Wi-Fi outages, the ESP32 continues autonomous local climate control and safety lockouts uninterrupted, but disconnected telemetry packets are not buffered to local flash/SD storage.

---