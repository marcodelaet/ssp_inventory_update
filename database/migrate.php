<?php

require_once __DIR__ . '/../vendor/autoload.php';

use App\Database;

$db = Database::getConnection();

$migrations = [
    "ALTER TABLE import_batches ADD COLUMN file_path VARCHAR(500) NULL AFTER file_hash",
    "ALTER TABLE planning_screens ADD COLUMN postal_code VARCHAR(10) NULL AFTER address, ADD COLUMN neighborhood VARCHAR(150) NULL AFTER postal_code, ADD COLUMN country VARCHAR(80) NULL DEFAULT 'Brasil' AFTER neighborhood, ADD COLUMN street VARCHAR(255) NULL AFTER country, ADD COLUMN street_number VARCHAR(30) NULL AFTER street, ADD COLUMN width_cm DECIMAL(10,2) NULL AFTER panel_height_ft, ADD COLUMN height_cm DECIMAL(10,2) NULL AFTER width_cm",
    "ALTER TABLE onsign_screens ADD COLUMN postal_code VARCHAR(10) NULL AFTER location, ADD COLUMN neighborhood VARCHAR(150) NULL AFTER postal_code, ADD COLUMN country VARCHAR(80) NULL DEFAULT 'Brasil' AFTER neighborhood, ADD COLUMN street VARCHAR(255) NULL AFTER country, ADD COLUMN street_number VARCHAR(30) NULL AFTER street, ADD COLUMN width_cm DECIMAL(10,2) NULL AFTER resolution, ADD COLUMN height_cm DECIMAL(10,2) NULL AFTER width_cm, ADD COLUMN resolution_width INT NULL AFTER height_cm, ADD COLUMN resolution_height INT NULL AFTER resolution_width",
    "ALTER TABLE invian_screens ADD COLUMN postal_code VARCHAR(10) NULL AFTER address, ADD COLUMN neighborhood VARCHAR(150) NULL AFTER postal_code, ADD COLUMN state VARCHAR(50) NULL AFTER neighborhood, ADD COLUMN country VARCHAR(80) NULL DEFAULT 'Brasil' AFTER state, ADD COLUMN street VARCHAR(255) NULL AFTER country, ADD COLUMN street_number VARCHAR(30) NULL AFTER street",
    "ALTER TABLE planning_screens ADD COLUMN complement VARCHAR(120) NULL AFTER street_number",
    "ALTER TABLE onsign_screens ADD COLUMN complement VARCHAR(120) NULL AFTER street_number",
    "ALTER TABLE invian_screens ADD COLUMN complement VARCHAR(120) NULL AFTER street_number",
    "CREATE TABLE IF NOT EXISTS checking_suppressions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        source_system ENUM('planning', 'onsign', 'invian') NOT NULL,
        screen_id INT NOT NULL,
        check_type VARCHAR(50) NOT NULL,
        context_hash CHAR(64) NULL,
        reason TEXT NULL,
        ignored_by VARCHAR(100) DEFAULT 'user',
        ignored_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uk_suppression (source_system, screen_id, check_type),
        INDEX idx_check_type (check_type)
    ) ENGINE=InnoDB",
    "CREATE TABLE IF NOT EXISTS users (
        id INT AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(50) NOT NULL,
        email VARCHAR(255) NULL,
        phone VARCHAR(20) NULL,
        password_hash VARCHAR(255) NOT NULL,
        role ENUM('admin', 'user') NOT NULL DEFAULT 'user',
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        totp_secret VARCHAR(64) NULL,
        totp_enabled TINYINT(1) NOT NULL DEFAULT 0,
        two_factor_method ENUM('none', 'totp', 'sms', 'whatsapp', 'email') NOT NULL DEFAULT 'none',
        must_change_password TINYINT(1) NOT NULL DEFAULT 0,
        failed_login_attempts INT NOT NULL DEFAULT 0,
        locked_until DATETIME NULL,
        last_login_at DATETIME NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uk_username (username),
        UNIQUE KEY uk_email (email),
        INDEX idx_phone (phone),
        INDEX idx_active (is_active)
    ) ENGINE=InnoDB",
    "CREATE TABLE IF NOT EXISTS auth_challenges (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        challenge_type ENUM('login_2fa', 'password_reset', 'totp_setup') NOT NULL,
        token_hash CHAR(64) NOT NULL,
        code_hash CHAR(64) NULL,
        delivery_channel ENUM('email', 'sms', 'whatsapp', 'totp') NULL,
        expires_at DATETIME NOT NULL,
        used_at DATETIME NULL,
        ip_address VARCHAR(45) NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
        INDEX idx_token (token_hash),
        INDEX idx_expires (expires_at)
    ) ENGINE=InnoDB",
    "CREATE TABLE IF NOT EXISTS auth_audit (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NULL,
        event_type VARCHAR(50) NOT NULL,
        ip_address VARCHAR(45) NULL,
        user_agent VARCHAR(500) NULL,
        details JSON NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_user (user_id),
        INDEX idx_event (event_type),
        INDEX idx_created (created_at)
    ) ENGINE=InnoDB",
];

foreach ($migrations as $sql) {
    try {
        $db->exec($sql);
        echo "OK: $sql\n";
    } catch (PDOException $e) {
        if (str_contains($e->getMessage(), 'Duplicate column')) {
            echo "SKIP (já existe): $sql\n";
        } else {
            echo "ERRO: {$e->getMessage()}\n";
        }
    }
}

echo "Migração concluída.\n";
