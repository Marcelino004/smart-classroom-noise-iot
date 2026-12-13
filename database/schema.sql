-- Standalone Database Schema: Smart Classroom Noise Monitoring (IoT)
-- Compatible with MariaDB 10.6+ / MySQL 8.0+

CREATE DATABASE IF NOT EXISTS `smart_classroom_noise_db`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `smart_classroom_noise_db`;

CREATE TABLE IF NOT EXISTS `users` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `user_code` VARCHAR(32) NOT NULL UNIQUE,
  `username` VARCHAR(64) NOT NULL UNIQUE,
  `name` VARCHAR(120) NOT NULL,
  `email` VARCHAR(150) NOT NULL UNIQUE,
  `password` VARCHAR(255) NOT NULL,
  `role` VARCHAR(20) NOT NULL DEFAULT 'admin',
  `account_status` VARCHAR(20) NOT NULL DEFAULT 'active',
  `is_deleted` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `igts_user_sessions` (
  `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT NOT NULL,
  `token_hash` CHAR(64) NOT NULL UNIQUE,
  `role` VARCHAR(20) NOT NULL DEFAULT 'admin',
  `device_info` VARCHAR(255) NOT NULL DEFAULT '',
  `ip_address` VARCHAR(60) NOT NULL DEFAULT '',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_seen_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `expires_at` DATETIME NOT NULL,
  INDEX `idx_sess_user` (`user_id`),
  INDEX `idx_sess_exp` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `igts_rate_limits` (
  `bucket_key` CHAR(64) NOT NULL PRIMARY KEY,
  `attempts` INT UNSIGNED NOT NULL DEFAULT 0,
  `window_started_at` DATETIME NOT NULL,
  `blocked_until` DATETIME NULL DEFAULT NULL,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `noise_rooms` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `room_code` VARCHAR(40) NOT NULL UNIQUE,
  `room_name` VARCHAR(120) NOT NULL,
  `location_label` VARCHAR(150) NOT NULL DEFAULT '',
  `device_key_hash` CHAR(64) NOT NULL UNIQUE,
  `device_key_preview` VARCHAR(24) NOT NULL DEFAULT '',
  `threshold_warn` DECIMAL(5,1) NOT NULL DEFAULT 50.0,
  `threshold_danger` DECIMAL(5,1) NOT NULL DEFAULT 65.0,
  `calibration_offset` DECIMAL(5,1) NOT NULL DEFAULT 0.0,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `last_raw_db_avg` DECIMAL(5,1) NULL DEFAULT NULL,
  `last_db_avg` DECIMAL(5,1) NULL DEFAULT NULL,
  `last_db_max` DECIMAL(5,1) NULL DEFAULT NULL,
  `last_db_min` DECIMAL(5,1) NULL DEFAULT NULL,
  `last_status` VARCHAR(20) NOT NULL DEFAULT 'offline',
  `last_rssi` SMALLINT NULL DEFAULT NULL,
  `last_firmware` VARCHAR(40) NULL DEFAULT NULL,
  `last_seen_at` DATETIME NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_noise_rooms_active` (`is_active`, `room_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `noise_readings` (
  `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `room_id` INT NOT NULL,
  `raw_db_avg` DECIMAL(5,1) NOT NULL,
  `db_avg` DECIMAL(5,1) NOT NULL,
  `db_max` DECIMAL(5,1) NOT NULL,
  `db_min` DECIMAL(5,1) NOT NULL,
  `status` VARCHAR(20) NOT NULL DEFAULT 'quiet',
  `rssi` SMALLINT NULL DEFAULT NULL,
  `recorded_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_noise_room_time` (`room_id`, `recorded_at`),
  INDEX `idx_noise_recorded_at` (`recorded_at`),
  CONSTRAINT `fk_noise_readings_room`
    FOREIGN KEY (`room_id`) REFERENCES `noise_rooms`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `noise_settings` (
  `setting_key` VARCHAR(64) NOT NULL PRIMARY KEY,
  `setting_value` VARCHAR(255) NOT NULL,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `noise_settings` (`setting_key`, `setting_value`) VALUES
('access_mode', 'unlisted'),
('offline_timeout_sec', '15'),
('refresh_interval_sec', '2'),
('retention_days', '14');

-- Create your first admin account using a bcrypt hash generated via PHP:
--   php -r "echo password_hash('YOUR_STRONG_PASSWORD', PASSWORD_DEFAULT);"
-- INSERT INTO `users` (`user_code`, `username`, `name`, `email`, `password`, `role`)
-- VALUES ('ADM-001', 'admin', 'Administrator', 'admin@your-domain.example', '<BCRYPT_HASH>', 'admin');
