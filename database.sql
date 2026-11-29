-- ============================================================================
-- AtmosSense — AI Climate Monitoring System
-- Phase 1: Database Schema & Realistic Seed Data
-- Database: atmossense
-- ============================================================================

SET NAMES utf8mb4;
SET CHARACTER SET utf8mb4;

CREATE DATABASE IF NOT EXISTS `atmossense`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `atmossense`;

SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS `activity_logs`;
DROP TABLE IF EXISTS `system_alerts`;
DROP TABLE IF EXISTS `alert_rules`;
DROP TABLE IF EXISTS `sensor_logs`;
DROP TABLE IF EXISTS `device_settings`;
DROP TABLE IF EXISTS `device_assignments`;
DROP TABLE IF EXISTS `devices`;
DROP TABLE IF EXISTS `users`;

SET FOREIGN_KEY_CHECKS = 1;

-- ----------------------------------------------------------------------------
-- 1. users
-- ----------------------------------------------------------------------------
CREATE TABLE `users` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `username` VARCHAR(50) NOT NULL UNIQUE,
  `email` VARCHAR(100) NOT NULL UNIQUE,
  `password_hash` VARCHAR(255) NOT NULL,
  `role` ENUM('admin','user') NOT NULL DEFAULT 'user',
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 2. devices
-- ----------------------------------------------------------------------------
CREATE TABLE `devices` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `device_code` VARCHAR(50) NOT NULL UNIQUE,
  `device_name` VARCHAR(100) NOT NULL,
  `device_type` VARCHAR(100) NOT NULL DEFAULT 'ESP32 Climate Node',
  `zone` VARCHAR(100) NOT NULL,
  `last_seen` TIMESTAMP NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 3. device_assignments
-- ----------------------------------------------------------------------------
CREATE TABLE `device_assignments` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT NOT NULL,
  `device_id` INT NOT NULL,
  `assigned_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `uq_user_device` (`user_id`, `device_id`),
  CONSTRAINT `fk_da_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_da_device` FOREIGN KEY (`device_id`) REFERENCES `devices` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 4. device_settings
-- ----------------------------------------------------------------------------
CREATE TABLE `device_settings` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `device_id` INT NOT NULL UNIQUE,
  `temp_threshold` FLOAT NOT NULL DEFAULT 30.0,
  `humidity_min` FLOAT NOT NULL DEFAULT 50.0,
  `humidity_max` FLOAT NOT NULL DEFAULT 75.0,
  `max_mist_seconds` INT NOT NULL DEFAULT 180,
  `control_mode` ENUM('AUTO','MANUAL') NOT NULL DEFAULT 'AUTO',
  `manual_fan` ENUM('ON','OFF') NOT NULL DEFAULT 'OFF',
  `manual_mist` ENUM('ON','OFF') NOT NULL DEFAULT 'OFF',
  `ack_status` ENUM('PENDING','ACKNOWLEDGED') NOT NULL DEFAULT 'ACKNOWLEDGED',
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `acknowledged_at` TIMESTAMP NULL DEFAULT NULL,
  CONSTRAINT `fk_ds_device` FOREIGN KEY (`device_id`) REFERENCES `devices` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 5. sensor_logs
-- ----------------------------------------------------------------------------
CREATE TABLE `sensor_logs` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `device_id` INT NOT NULL,
  `temperature` FLOAT NOT NULL,
  `humidity` FLOAT NOT NULL,
  `heat_index` FLOAT NOT NULL,
  `water_level` ENUM('OK','LOW') NOT NULL DEFAULT 'OK',
  `fan_status` ENUM('ON','OFF') NOT NULL DEFAULT 'OFF',
  `mist_status` ENUM('ON','OFF') NOT NULL DEFAULT 'OFF',
  `system_state` ENUM('IDLE','ACTIVE','FAULT') NOT NULL DEFAULT 'IDLE',
  `fault_reason` VARCHAR(100) NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_sensor_device_time` (`device_id`, `created_at`),
  CONSTRAINT `fk_sl_device` FOREIGN KEY (`device_id`) REFERENCES `devices` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 6. alert_rules
-- ----------------------------------------------------------------------------
CREATE TABLE `alert_rules` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `device_id` INT NOT NULL,
  `rule_name` VARCHAR(100) NOT NULL,
  `metric` ENUM('temperature','humidity','water_level') NOT NULL,
  `operator` ENUM('>','<','=') NOT NULL,
  `threshold_value` VARCHAR(50) NOT NULL,
  `severity` ENUM('Info','Warning','Critical') NOT NULL DEFAULT 'Warning',
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT `fk_ar_device` FOREIGN KEY (`device_id`) REFERENCES `devices` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 7. system_alerts
-- ----------------------------------------------------------------------------
CREATE TABLE `system_alerts` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `device_id` INT NOT NULL,
  `alert_title` VARCHAR(150) NOT NULL,
  `alert_details` TEXT NOT NULL,
  `severity` ENUM('Info','Warning','Critical') NOT NULL DEFAULT 'Warning',
  `status` ENUM('Active','Resolved','Archived') NOT NULL DEFAULT 'Active',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_alerts_device_status` (`device_id`, `status`),
  CONSTRAINT `fk_sa_device` FOREIGN KEY (`device_id`) REFERENCES `devices` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 8. activity_logs
-- ----------------------------------------------------------------------------
CREATE TABLE `activity_logs` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT NULL DEFAULT NULL,
  `device_id` INT NULL DEFAULT NULL,
  `action` VARCHAR(100) NOT NULL,
  `details` TEXT NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT `fk_al_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_al_device` FOREIGN KEY (`device_id`) REFERENCES `devices` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- SEED DATA
-- ============================================================================

-- 1. Seed Users
-- admin -> admin123 ($2y$10$TAflabpdgIKjjsYtXBEIGuPstHUCnmSE1J8Tq6Pphr9FsUoWuv2Yi)
-- user1 -> user123  ($2y$10$mdVSILP2yMwuON4xwusZeOscQnxO/QmPMZKlsujKPO8Dpz4I8kvkC)
-- user2 -> user123  ($2y$10$mdVSILP2yMwuON4xwusZeOscQnxO/QmPMZKlsujKPO8Dpz4I8kvkC)
INSERT INTO `users` (`id`, `username`, `email`, `password_hash`, `role`, `is_active`, `created_at`) VALUES
(1, 'admin', 'admin@atmossense.io', '$2y$10$TAflabpdgIKjjsYtXBEIGuPstHUCnmSE1J8Tq6Pphr9FsUoWuv2Yi', 'admin', 1, DATE_SUB(NOW(), INTERVAL 7 DAY)),
(2, 'user1', 'user1@atmossense.io', '$2y$10$mdVSILP2yMwuON4xwusZeOscQnxO/QmPMZKlsujKPO8Dpz4I8kvkC', 'user',  1, DATE_SUB(NOW(), INTERVAL 5 DAY)),
(3, 'user2', 'user2@atmossense.io', '$2y$10$mdVSILP2yMwuON4xwusZeOscQnxO/QmPMZKlsujKPO8Dpz4I8kvkC', 'user',  1, DATE_SUB(NOW(), INTERVAL 4 DAY));

-- 2. Seed Devices
INSERT INTO `devices` (`id`, `device_code`, `device_name`, `device_type`, `zone`, `last_seen`, `created_at`) VALUES
(1, 'ATMOS-01', 'Chamber Alpha-01', 'ESP32 Climate Node', 'Main Lab', NOW(), DATE_SUB(NOW(), INTERVAL 7 DAY)),
(2, 'ATMOS-02', 'Chamber Beta-02',  'ESP32 Climate Node', 'Storage',  DATE_SUB(NOW(), INTERVAL 45 SECOND), DATE_SUB(NOW(), INTERVAL 6 DAY));

-- 3. Seed Device Assignments
-- user1 -> ATMOS-01, user2 -> ATMOS-02, admin -> both
INSERT INTO `device_assignments` (`user_id`, `device_id`, `assigned_at`) VALUES
(1, 1, DATE_SUB(NOW(), INTERVAL 7 DAY)),
(1, 2, DATE_SUB(NOW(), INTERVAL 6 DAY)),
(2, 1, DATE_SUB(NOW(), INTERVAL 5 DAY)),
(3, 2, DATE_SUB(NOW(), INTERVAL 4 DAY));

-- 4. Seed Device Settings
INSERT INTO `device_settings` (`device_id`, `temp_threshold`, `humidity_min`, `humidity_max`, `max_mist_seconds`, `ack_status`, `updated_at`, `acknowledged_at`) VALUES
(1, 30.0, 50.0, 75.0, 180, 'ACKNOWLEDGED', DATE_SUB(NOW(), INTERVAL 10 MINUTE), DATE_SUB(NOW(), INTERVAL 9 MINUTE)),
(2, 29.5, 48.0, 72.0, 150, 'ACKNOWLEDGED', DATE_SUB(NOW(), INTERVAL 25 MINUTE), DATE_SUB(NOW(), INTERVAL 24 MINUTE));

-- 5. Seed Sensor Logs (20 for ATMOS-01, 10 for ATMOS-02)
-- ATMOS-01 (device_id = 1): 20 realistic logs covering IDLE, ACTIVE (Fan/Mist), and FAULT (LOW WATER)
INSERT INTO `sensor_logs` (`device_id`, `temperature`, `humidity`, `heat_index`, `water_level`, `fan_status`, `mist_status`, `system_state`, `fault_reason`, `created_at`) VALUES
(1, 27.2, 58.0, 28.1, 'OK',  'OFF', 'OFF', 'IDLE',   NULL,        DATE_SUB(NOW(), INTERVAL 57 MINUTE)),
(1, 27.6, 57.5, 28.6, 'OK',  'OFF', 'OFF', 'IDLE',   NULL,        DATE_SUB(NOW(), INTERVAL 54 MINUTE)),
(1, 28.1, 56.2, 29.3, 'OK',  'OFF', 'OFF', 'IDLE',   NULL,        DATE_SUB(NOW(), INTERVAL 51 MINUTE)),
(1, 28.8, 54.0, 30.1, 'OK',  'OFF', 'OFF', 'IDLE',   NULL,        DATE_SUB(NOW(), INTERVAL 48 MINUTE)),
(1, 29.6, 51.5, 31.0, 'OK',  'OFF', 'OFF', 'IDLE',   NULL,        DATE_SUB(NOW(), INTERVAL 45 MINUTE)),
(1, 30.4, 49.2, 31.8, 'OK',  'ON',  'ON',  'ACTIVE', NULL,        DATE_SUB(NOW(), INTERVAL 42 MINUTE)),
(1, 31.1, 47.8, 32.6, 'OK',  'ON',  'ON',  'ACTIVE', NULL,        DATE_SUB(NOW(), INTERVAL 39 MINUTE)),
(1, 31.5, 48.5, 33.4, 'OK',  'ON',  'ON',  'ACTIVE', NULL,        DATE_SUB(NOW(), INTERVAL 36 MINUTE)),
(1, 30.8, 52.4, 32.7, 'OK',  'ON',  'OFF', 'ACTIVE', NULL,        DATE_SUB(NOW(), INTERVAL 33 MINUTE)),
(1, 30.2, 55.1, 32.1, 'OK',  'ON',  'OFF', 'ACTIVE', NULL,        DATE_SUB(NOW(), INTERVAL 30 MINUTE)),
(1, 29.4, 57.8, 31.2, 'OK',  'OFF', 'OFF', 'IDLE',   NULL,        DATE_SUB(NOW(), INTERVAL 27 MINUTE)),
(1, 29.1, 53.0, 30.4, 'OK',  'OFF', 'OFF', 'IDLE',   NULL,        DATE_SUB(NOW(), INTERVAL 24 MINUTE)),
(1, 29.8, 48.4, 30.9, 'LOW', 'OFF', 'OFF', 'FAULT',  'LOW WATER', DATE_SUB(NOW(), INTERVAL 21 MINUTE)),
(1, 30.3, 47.2, 31.4, 'LOW', 'ON',  'OFF', 'FAULT',  'LOW WATER', DATE_SUB(NOW(), INTERVAL 18 MINUTE)),
(1, 29.7, 51.0, 31.1, 'OK',  'OFF', 'ON',  'ACTIVE', NULL,        DATE_SUB(NOW(), INTERVAL 15 MINUTE)),
(1, 29.1, 56.4, 30.7, 'OK',  'OFF', 'OFF', 'IDLE',   NULL,        DATE_SUB(NOW(), INTERVAL 12 MINUTE)),
(1, 30.5, 58.2, 33.1, 'OK',  'ON',  'OFF', 'ACTIVE', NULL,        DATE_SUB(NOW(), INTERVAL 9 MINUTE)),
(1, 29.6, 60.1, 31.8, 'OK',  'OFF', 'OFF', 'IDLE',   NULL,        DATE_SUB(NOW(), INTERVAL 6 MINUTE)),
(1, 28.9, 61.5, 30.8, 'OK',  'OFF', 'OFF', 'IDLE',   NULL,        DATE_SUB(NOW(), INTERVAL 3 MINUTE)),
(1, 28.4, 62.0, 30.0, 'OK',  'OFF', 'OFF', 'IDLE',   NULL,        NOW());

-- ATMOS-02 (device_id = 2): 10 realistic logs covering IDLE, ACTIVE, and FAULT (LOW WATER)
INSERT INTO `sensor_logs` (`device_id`, `temperature`, `humidity`, `heat_index`, `water_level`, `fan_status`, `mist_status`, `system_state`, `fault_reason`, `created_at`) VALUES
(2, 26.8, 55.0, 27.4, 'OK',  'OFF', 'OFF', 'IDLE',   NULL,        DATE_SUB(NOW(), INTERVAL 45 MINUTE)),
(2, 27.4, 53.2, 28.1, 'OK',  'OFF', 'OFF', 'IDLE',   NULL,        DATE_SUB(NOW(), INTERVAL 40 MINUTE)),
(2, 28.5, 49.5, 29.4, 'OK',  'OFF', 'OFF', 'IDLE',   NULL,        DATE_SUB(NOW(), INTERVAL 35 MINUTE)),
(2, 29.8, 46.8, 30.7, 'OK',  'ON',  'ON',  'ACTIVE', NULL,        DATE_SUB(NOW(), INTERVAL 30 MINUTE)),
(2, 30.4, 49.0, 31.7, 'OK',  'ON',  'OFF', 'ACTIVE', NULL,        DATE_SUB(NOW(), INTERVAL 25 MINUTE)),
(2, 29.2, 52.5, 30.5, 'OK',  'OFF', 'OFF', 'IDLE',   NULL,        DATE_SUB(NOW(), INTERVAL 20 MINUTE)),
(2, 29.6, 47.0, 30.5, 'LOW', 'ON',  'OFF', 'FAULT',  'LOW WATER', DATE_SUB(NOW(), INTERVAL 15 MINUTE)),
(2, 28.9, 51.8, 30.0, 'OK',  'OFF', 'ON',  'ACTIVE', NULL,        DATE_SUB(NOW(), INTERVAL 10 MINUTE)),
(2, 28.1, 56.0, 29.3, 'OK',  'OFF', 'OFF', 'IDLE',   NULL,        DATE_SUB(NOW(), INTERVAL 5 MINUTE)),
(2, 27.9, 57.4, 29.1, 'OK',  'OFF', 'OFF', 'IDLE',   NULL,        DATE_SUB(NOW(), INTERVAL 45 SECOND));

-- 6. Seed Alert Rules (3 rules)
INSERT INTO `alert_rules` (`id`, `device_id`, `rule_name`, `metric`, `operator`, `threshold_value`, `severity`, `is_active`, `created_at`) VALUES
(1, 1, 'Thermal Ceiling Breach',      'temperature', '>', '30.0', 'Critical', 1, DATE_SUB(NOW(), INTERVAL 7 DAY)),
(2, 1, 'Low Relative Humidity Floor', 'humidity',    '<', '50.0', 'Warning',  1, DATE_SUB(NOW(), INTERVAL 7 DAY)),
(3, 1, 'Ultrasonic Reservoir Empty',  'water_level', '=', 'LOW',  'Critical', 1, DATE_SUB(NOW(), INTERVAL 7 DAY));

-- 7. Seed System Alerts (5 alerts)
INSERT INTO `system_alerts` (`id`, `device_id`, `alert_title`, `alert_details`, `severity`, `status`, `created_at`) VALUES
(1, 1, 'Temperature Exceeded Threshold', 'Chamber Alpha-01 recorded 31.5°C (Heat Index 33.4°C), exceeding limit 30.0°C. 40mm Cooling Fan engaged.', 'Critical', 'Active',   DATE_SUB(NOW(), INTERVAL 36 MINUTE)),
(2, 1, 'Low Water Reservoir Fault',      'Ultrasonic mist maker disabled automatically: water_level reported LOW on ATMOS-01.',                     'Critical', 'Resolved', DATE_SUB(NOW(), INTERVAL 21 MINUTE)),
(3, 1, 'Humidity Dropped Below Minimum', 'Relative humidity dipped to 47.8% RH (minimum comfort threshold: 50.0% RH). Mist cycle triggered.',      'Warning',  'Resolved', DATE_SUB(NOW(), INTERVAL 39 MINUTE)),
(4, 2, 'Low Water Reservoir Fault',      'Chamber Beta-02 (ATMOS-02) reported LOW reservoir level during misting request.',                         'Critical', 'Active',   DATE_SUB(NOW(), INTERVAL 15 MINUTE)),
(5, 1, 'Two-Way Hardware Sync Verified', 'ESP32 node ATMOS-01 acknowledged threshold profile v1.4 (settings_ack = 1).',                             'Info',     'Active',   DATE_SUB(NOW(), INTERVAL 9 MINUTE));

-- 8. Seed Activity Logs
INSERT INTO `activity_logs` (`user_id`, `device_id`, `action`, `details`, `created_at`) VALUES
(1, 1, 'SYSTEM_INIT',           'Initialized AtmosSense climate monitoring node ATMOS-01 (Chamber Alpha-01 / Main Lab).', DATE_SUB(NOW(), INTERVAL 2 HOUR)),
(2, 1, 'UPDATE_THRESHOLDS',     'Updated ATMOS-01 thresholds: Temp<=30.0°C, Humidity 50.0%-75.0%, Max Mist 180s (ack_status=PENDING).', DATE_SUB(NOW(), INTERVAL 10 MINUTE)),
(NULL, 1, 'HARDWARE_SETTINGS_ACK', 'ESP32 node ATMOS-01 synced with settings_ack=1. Flipped ack_status to ACKNOWLEDGED.', DATE_SUB(NOW(), INTERVAL 9 MINUTE));
