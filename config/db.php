<?php
/**
 * AtmosSense — Database Connection, Constants & Climate Math Helpers (config/db.php)
 */

declare(strict_types=1);
date_default_timezone_set('Asia/Manila');

// Standard Database Credentials
$host     = '127.0.0.1';
$dbname   = 'atmossense';
$username = 'root';
$password = '';

// Load local gitignored secrets if present
if (file_exists(__DIR__ . '/secrets.php')) {
    require_once __DIR__ . '/secrets.php';
}

// Application, Hardware Security & Gemini AI Fallback Constants
if (!defined('GEMINI_API_KEY')) {
    define('GEMINI_API_KEY', '');
}
if (!defined('DEVICE_API_KEY')) {
    define('DEVICE_API_KEY', '');
}
if (!defined('GEMINI_MODEL')) {
    define('GEMINI_MODEL', 'gemini-3.5-flash-lite');
}
if (!defined('ATMOS_STALE_SECONDS')) {
    define('ATMOS_STALE_SECONDS', 15);
}

if (!function_exists('getAtmosPDO')) {
    /**
     * Establish PDO connection to the AtmosSense database.
     * Automatically bootstraps database.sql if the schema is not yet initialized.
     */
    function getAtmosPDO(string $host, string $dbname, string $username, string $password): PDO
    {
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci",
        ];

        try {
            $dsn = "mysql:host={$host};dbname={$dbname};charset=utf8mb4";
            $pdo = new PDO($dsn, $username, $password, $options);
            $pdo->exec("SET NAMES utf8mb4");

            $check = $pdo->query("SHOW TABLES LIKE 'users'")->fetchColumn();
            if (!$check) {
                bootstrapDatabaseSchema($pdo, $dbname);
            }
            ensureControlModeColumns($pdo);
            return $pdo;
        } catch (PDOException $e) {
            $rootDsn = "mysql:host={$host};charset=utf8mb4";
            $pdo = new PDO($rootDsn, $username, $password, $options);
            $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbname}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $pdo->exec("USE `{$dbname}`");
            bootstrapDatabaseSchema($pdo, $dbname);
            ensureControlModeColumns($pdo);
            return $pdo;
        }
    }

    /**
     * Lightweight auto-migration ensuring AUTO / MANUAL actuator override columns exist on device_settings.
     */
    function ensureControlModeColumns(PDO $pdo): void
    {
        try {
            $hasControlMode = $pdo->query("SHOW COLUMNS FROM device_settings LIKE 'control_mode'")->fetchColumn();
            if (!$hasControlMode) {
                $pdo->exec("
                    ALTER TABLE device_settings
                        ADD COLUMN control_mode ENUM('AUTO', 'MANUAL') NOT NULL DEFAULT 'AUTO' AFTER max_mist_seconds,
                        ADD COLUMN manual_fan ENUM('ON', 'OFF') NOT NULL DEFAULT 'OFF' AFTER control_mode,
                        ADD COLUMN manual_mist ENUM('ON', 'OFF') NOT NULL DEFAULT 'OFF' AFTER manual_fan
                ");
                return;
            }

            $hasManualFan = $pdo->query("SHOW COLUMNS FROM device_settings LIKE 'manual_fan'")->fetchColumn();
            if (!$hasManualFan) {
                $pdo->exec("ALTER TABLE device_settings ADD COLUMN manual_fan ENUM('ON', 'OFF') NOT NULL DEFAULT 'OFF' AFTER control_mode");
            }

            $hasManualMist = $pdo->query("SHOW COLUMNS FROM device_settings LIKE 'manual_mist'")->fetchColumn();
            if (!$hasManualMist) {
                $pdo->exec("ALTER TABLE device_settings ADD COLUMN manual_mist ENUM('ON', 'OFF') NOT NULL DEFAULT 'OFF' AFTER manual_fan");
            }
        } catch (PDOException $e) {
            // Ignore duplicate/already-migrated column errors so live requests stay resilient
        }
    }

    /**
     * Execute database.sql into the target database to create tables and seed initial data
     */
    function bootstrapDatabaseSchema(PDO $pdo, string $dbname): void
    {
        $sqlFile = dirname(__DIR__) . '/database.sql';
        if (!is_readable($sqlFile)) {
            return;
        }
        $sql = file_get_contents($sqlFile);
        if ($sql === false) {
            return;
        }

        // Replace database name references in database.sql so it seeds into $dbname
        $sql = str_replace(['`atmossense_db`', '`atmossense`'], '`' . $dbname . '`', $sql);

        $lines = explode("\n", $sql);
        $cleanLines = [];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '--')) {
                continue;
            }
            $cleanLines[] = $line;
        }
        $cleanSql = implode("\n", $cleanLines);
        $statements = array_filter(array_map('trim', explode(';', $cleanSql)));
        foreach ($statements as $stmt) {
            if ($stmt !== '') {
                $pdo->exec($stmt);
            }
        }
    }
}

if (!function_exists('calculateHeatIndex')) {
    /**
     * Calculate Heat Index in Celsius (°C) from Temperature (°C) and Relative Humidity (% RH)
     * Uses NOAA Steadman & Rothfusz regression formulas.
     */
    function calculateHeatIndex(float $tempC, float $humidity): float
    {
        $rh = max(0.0, min(100.0, $humidity));
        $tempF = ($tempC * 9.0 / 5.0) + 32.0;

        $hiF = 0.5 * ($tempF + 61.0 + (($tempF - 68.0) * 1.2) + ($rh * 0.094));
        $avgHiF = ($hiF + $tempF) / 2.0;

        if ($avgHiF >= 80.0) {
            $hiF = -42.379
                + 2.04901523 * $tempF
                + 10.14333127 * $rh
                - 0.22475541 * $tempF * $rh
                - 0.00683783 * $tempF * $tempF
                - 0.05481717 * $rh * $rh
                + 0.00122874 * $tempF * $tempF * $rh
                + 0.00085282 * $tempF * $rh * $rh
                - 0.00000199 * $tempF * $tempF * $rh * $rh;

            if ($rh < 13.0 && $tempF >= 80.0 && $tempF <= 112.0) {
                $hiF -= ((13.0 - $rh) / 4.0) * sqrt((17.0 - abs($tempF - 95.0)) / 17.0);
            } elseif ($rh > 85.0 && $tempF >= 80.0 && $tempF <= 87.0) {
                $hiF += (($rh - 85.0) / 10.0) * ((87.0 - $tempF) / 5.0);
            }
        } else {
            $hiF = $avgHiF;
        }

        $hiC = ($hiF - 32.0) * 5.0 / 9.0;
        return round($hiC, 1);
    }
}

$pdo = getAtmosPDO($host, $dbname, $username, $password);
