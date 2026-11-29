# AtmosSense

AtmosSense is an end-to-end IoT climate monitoring, automated chamber regulation, and AI analytics platform built on an ESP32 microcontroller, a role-based PHP 8 / MySQL web application (XAMPP), and Google Gemini (gemini-3.5-flash-lite) diagnostics.

## Features

### User
- **Dashboard:** live readings (temperature, Heat Index, humidity, water level), relay states, and threshold/manual controls with `PENDING` → `ACKNOWLEDGED` sync
- **Alerts:** custom alert rules and active/resolved/archived incident management
- **Analytics:** filtered charts, paginated telemetry history, and CSV export
- **AI Insights:** trend summary, anomaly explanation, and human-confirmed threshold advice

### Admin
- Manage user accounts, roles, account status, and prototype assignments
- Add, edit, and delete prototypes (devices) with 15-second heartbeat monitoring
- System-wide analytics and AI diagnostics across all prototypes and users
- Filterable, paginated system audit trail with CSV export

## How It Works
- The ESP32 reads sensors every 2 seconds and syncs telemetry + settings via `POST /api/device_sync.php` every 4 seconds.
- The dashboard polls live updates with JavaScript every 3 seconds.
- Threshold or manual override changes show as `PENDING` until the ESP32 applies them, then `ACKNOWLEDGED`.
- Safety logic (`DHT22_FAIL`, `LOW WATER`, `MIST_TIMEOUT`, and Wi-Fi loss auto-revert to `AUTO`) runs directly on the ESP32.

## AI Analytics
- Generates a trend summary, anomaly explanation, and threshold recommendations (`gemini-3.5-flash-lite`).
- All statistics are computed in MySQL/PHP first. Only those numbers and recent alerts are sent to the AI.
- With no valid `GEMINI_API_KEY` (or API outage), it falls back to a local `SQL Baseline` summary.
- The AI only gives advice. Applying suggested thresholds always requires manual confirmation.

## Main API Routes

| Who | Routes |
| :--- | :--- |
| **ESP32** (`X-Device-Key`) | `POST /api/device_sync.php` |
| **Logged-in User** | `GET /api/dashboard_data.php`, `POST /api/update_settings.php`, `GET/POST /api/alerts_api.php`, `GET /api/analytics_api.php`, `GET/POST /api/ai_insights.php` |
| **Admin** | `GET/POST /api/admin_api.php` (+ system-wide scope on `analytics_api.php` and `ai_insights.php`) |

## Database
`users`, `devices`, `device_assignments`, `device_settings`, `sensor_logs`, `alert_rules`, `system_alerts`, `activity_logs`

## Hardware Pinout (ESP32)
- **DHT22:** `GPIO 13` (3.3V PWR), `GPIO 14` (DAT)
- **Water Level Probe:** `GPIO 27` (10 ms pulsed 3.3V PWR), `GPIO 34` (ADC1 SIG)
- **2-Ch Active-LOW Relay:** `GPIO 25` (Fan K1), `GPIO 26` (Mist K2) — isolated external 5V load circuit
- **16×2 I2C LCD (`0x27`):** `GPIO 32` (SDA), `GPIO 33` (SCL)

## Quick Setup
1. Copy the project into `C:\xampp\htdocs\atmossense`, start **Apache** and **MySQL**, and import `database.sql` into an `atmossense` database.
2. Copy `config/secrets.example.php` to `config/secrets.php` and set `GEMINI_API_KEY` and `DEVICE_API_KEY`.
3. Open `firmware/AtmosSense/AtmosSense.ino`, fill in your Wi-Fi, host IPv4, and `DEVICE_API_KEY`, then flash to the ESP32.
4. Open `http://localhost/atmossense/` in your browser.
