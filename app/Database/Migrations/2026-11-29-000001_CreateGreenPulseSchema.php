<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateGreenPulseSchema extends Migration
{
    public function up()
    {
        $statements = [
            "CREATE TABLE users (
                id INT AUTO_INCREMENT PRIMARY KEY,
                full_name VARCHAR(100) NOT NULL,
                email VARCHAR(150) NOT NULL UNIQUE,
                password VARCHAR(255) NOT NULL,
                role VARCHAR(24) NOT NULL DEFAULT 'Farm Staff',
                status VARCHAR(16) NOT NULL DEFAULT 'Active',
                session_version INT UNSIGNED NOT NULL DEFAULT 1,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE remember_tokens (
                token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
                user_id INT NOT NULL,
                expires_at DATETIME NOT NULL,
                INDEX idx_remember_user (user_id),
                INDEX idx_remember_expiry (expires_at),
                CONSTRAINT fk_remember_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB",
            "CREATE TABLE password_resets (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
                expires_at DATETIME NOT NULL,
                attempt_count TINYINT UNSIGNED NOT NULL DEFAULT 0,
                verified_at DATETIME NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_password_resets_user_id (user_id),
                INDEX idx_password_resets_expires_at (expires_at),
                CONSTRAINT fk_password_resets_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB",
            "CREATE TABLE sensor_thresholds (
                sensor_key VARCHAR(32) PRIMARY KEY,
                display_name VARCHAR(64) NOT NULL,
                unit VARCHAR(16) NOT NULL DEFAULT '',
                scale_min DECIMAL(10,2) NOT NULL,
                scale_max DECIMAL(10,2) NOT NULL,
                ideal_min DECIMAL(10,2) NOT NULL,
                ideal_max DECIMAL(10,2) NOT NULL,
                decimals TINYINT UNSIGNED NOT NULL DEFAULT 0,
                display_order TINYINT UNSIGNED NOT NULL DEFAULT 0
            ) ENGINE=InnoDB",
            "CREATE TABLE devices (
                id INT AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(100) NOT NULL,
                type VARCHAR(40) NOT NULL DEFAULT 'ESP32',
                api_key_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL UNIQUE,
                last_seen_at DATETIME NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB",
            "CREATE TABLE telemetry (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                device_id INT NOT NULL,
                temperature DECIMAL(7,2) NOT NULL,
                humidity DECIMAL(7,2) NOT NULL,
                ph DECIMAL(9,6) NOT NULL,
                tds DECIMAL(9,2) NOT NULL,
                recorded_at DATETIME NOT NULL,
                INDEX idx_telemetry_device_time (device_id, recorded_at, id),
                CONSTRAINT fk_telemetry_device FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE
            ) ENGINE=InnoDB",
            "CREATE TABLE alerts (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                device_id INT NOT NULL,
                sensor_key VARCHAR(32) NOT NULL,
                level VARCHAR(1) NOT NULL DEFAULT 'w',
                message VARCHAR(255) NOT NULL,
                status VARCHAR(16) NOT NULL DEFAULT 'Active',
                updated_by INT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                INDEX idx_alert_device_status (device_id, sensor_key, status),
                CONSTRAINT fk_alert_device FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE,
                CONSTRAINT fk_alert_user FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB",
            "CREATE TABLE actuators (
                id INT AUTO_INCREMENT PRIMARY KEY,
                device_id INT NOT NULL,
                name VARCHAR(100) NOT NULL,
                mode VARCHAR(8) NOT NULL DEFAULT 'auto',
                reported_on TINYINT(1) NULL,
                reported_at DATETIME NULL,
                max_seconds SMALLINT UNSIGNED NOT NULL,
                cooldown_seconds SMALLINT UNSIGNED NOT NULL,
                cooldown_until DATETIME NULL,
                CONSTRAINT fk_actuator_device FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE
            ) ENGINE=InnoDB",
            "CREATE TABLE actuator_commands (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                actuator_id INT NOT NULL,
                requested_by INT NULL,
                mode VARCHAR(8) NOT NULL,
                desired_on TINYINT(1) NOT NULL,
                duration_seconds SMALLINT UNSIGNED NOT NULL,
                status VARCHAR(16) NOT NULL DEFAULT 'pending',
                created_at DATETIME NOT NULL,
                expires_at DATETIME NOT NULL,
                acknowledged_at DATETIME NULL,
                INDEX idx_command_pending (actuator_id, status, expires_at),
                CONSTRAINT fk_command_actuator FOREIGN KEY (actuator_id) REFERENCES actuators(id) ON DELETE CASCADE,
                CONSTRAINT fk_command_user FOREIGN KEY (requested_by) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB",
            "CREATE TABLE rate_limits (
                bucket CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
                attempts INT UNSIGNED NOT NULL,
                resets_at DATETIME NOT NULL,
                INDEX idx_rate_expiry (resets_at)
            ) ENGINE=InnoDB",
            "CREATE TABLE activity_log (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                actor_id INT NULL,
                actor_name VARCHAR(100) NOT NULL,
                action VARCHAR(64) NOT NULL,
                entity_type VARCHAR(32) NOT NULL,
                entity_id VARCHAR(64) NOT NULL,
                before_json LONGTEXT NULL,
                after_json LONGTEXT NULL,
                created_at DATETIME NOT NULL,
                INDEX idx_activity_time (created_at, id)
            ) ENGINE=InnoDB",
            "CREATE TABLE telemetry_ranges (
                telemetry_id BIGINT UNSIGNED NOT NULL,
                sensor_key VARCHAR(32) NOT NULL,
                ideal_min DECIMAL(10,2) NOT NULL,
                ideal_max DECIMAL(10,2) NOT NULL,
                outside_range TINYINT(1) NOT NULL,
                PRIMARY KEY (telemetry_id, sensor_key),
                CONSTRAINT fk_range_telemetry FOREIGN KEY (telemetry_id) REFERENCES telemetry(id) ON DELETE CASCADE
            ) ENGINE=InnoDB",
            "CREATE TABLE actuator_state_history (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                actuator_id INT NOT NULL,
                reported_on TINYINT(1) NOT NULL,
                mode VARCHAR(8) NOT NULL,
                recorded_at DATETIME NOT NULL,
                INDEX idx_state_time (actuator_id, recorded_at, id),
                CONSTRAINT fk_state_actuator FOREIGN KEY (actuator_id) REFERENCES actuators(id) ON DELETE CASCADE
            ) ENGINE=InnoDB",
            "CREATE TABLE notification_incidents (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                incident_key VARCHAR(100) NOT NULL UNIQUE,
                kind VARCHAR(24) NOT NULL,
                device_id INT NOT NULL,
                message VARCHAR(500) NOT NULL,
                started_at DATETIME NOT NULL,
                resolved_at DATETIME NULL,
                send_count INT UNSIGNED NOT NULL DEFAULT 0,
                generation INT UNSIGNED NOT NULL DEFAULT 1,
                last_queued_at DATETIME NULL,
                CONSTRAINT fk_incident_device FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE
            ) ENGINE=InnoDB",
            "CREATE TABLE notification_deliveries (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                incident_id BIGINT UNSIGNED NOT NULL,
                recipient VARCHAR(150) NOT NULL,
                repeat_number INT UNSIGNED NOT NULL,
                generation INT UNSIGNED NOT NULL,
                status VARCHAR(16) NOT NULL DEFAULT 'pending',
                attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
                next_attempt_at DATETIME NOT NULL,
                sent_at DATETIME NULL,
                last_error VARCHAR(255) NULL,
                UNIQUE KEY unique_delivery (incident_id, generation, recipient, repeat_number),
                INDEX idx_delivery_recipient_time (recipient, sent_at),
                CONSTRAINT fk_delivery_incident FOREIGN KEY (incident_id) REFERENCES notification_incidents(id) ON DELETE CASCADE
            ) ENGINE=InnoDB",
            "CREATE TABLE maintenance_runs (
                job VARCHAR(32) PRIMARY KEY,
                last_run_at DATETIME NOT NULL,
                status VARCHAR(16) NOT NULL,
                detail VARCHAR(500) NOT NULL
            ) ENGINE=InnoDB",
        ];

        foreach ($statements as $statement) {
            $this->db->query($statement);
        }
    }

    public function down()
    {
        foreach ([
            'maintenance_runs',
            'notification_deliveries',
            'notification_incidents',
            'actuator_state_history',
            'telemetry_ranges',
            'activity_log',
            'rate_limits',
            'actuator_commands',
            'actuators',
            'alerts',
            'telemetry',
            'devices',
            'sensor_thresholds',
            'password_resets',
            'remember_tokens',
            'users',
        ] as $table) {
            $this->db->query('DROP TABLE IF EXISTS ' . $this->db->escapeIdentifiers($table));
        }
    }
}
