CREATE DATABASE IF NOT EXISTS ssp_inventory CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE ssp_inventory;

-- Inventário Planning (base principal de referência)
CREATE TABLE IF NOT EXISTS planning_screens (
    id INT AUTO_INCREMENT PRIMARY KEY,
    planning_code VARCHAR(100) NOT NULL,
    display_name VARCHAR(255) NULL,
    network VARCHAR(100) NULL,
    venue VARCHAR(255) NULL,
    city VARCHAR(100) NULL,
    state VARCHAR(50) NULL,
    address TEXT NULL,
    postal_code VARCHAR(10) NULL,
    neighborhood VARCHAR(150) NULL,
    country VARCHAR(80) NULL DEFAULT 'Brasil',
    street VARCHAR(255) NULL,
    street_number VARCHAR(30) NULL,
    complement VARCHAR(120) NULL,
    latitude DECIMAL(12,8) NULL,
    longitude DECIMAL(12,8) NULL,
    screen_type VARCHAR(100) NULL,
    format VARCHAR(100) NULL,
    slots_per_loop INT NULL,
    loop_seconds INT NULL,
    spots_per_hour INT NULL,
    resolution_width INT NULL,
    resolution_height INT NULL,
    panel_width_ft DECIMAL(10,4) NULL,
    panel_height_ft DECIMAL(10,4) NULL,
    width_cm DECIMAL(10,2) NULL,
    height_cm DECIMAL(10,2) NULL,
    cpm DECIMAL(12,4) NULL,
    monthly_rate DECIMAL(12,2) NULL,
    raw_data JSON NOT NULL,
    data_hash CHAR(64) NOT NULL,
    is_active TINYINT(1) DEFAULT 1,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_planning_code (planning_code),
    INDEX idx_network (network),
    INDEX idx_city (city),
    INDEX idx_coords (latitude, longitude)
) ENGINE=InnoDB;

-- Inventário OnSign
CREATE TABLE IF NOT EXISTS onsign_screens (
    id INT AUTO_INCREMENT PRIMARY KEY,
    player_name VARCHAR(255) NOT NULL,
    player_id VARCHAR(50) NULL,
    legacy_player_id VARCHAR(50) NULL,
    network VARCHAR(100) NULL,
    venue_name VARCHAR(255) NULL,
    location VARCHAR(255) NULL,
    postal_code VARCHAR(10) NULL,
    neighborhood VARCHAR(150) NULL,
    country VARCHAR(80) NULL DEFAULT 'Brasil',
    street VARCHAR(255) NULL,
    street_number VARCHAR(30) NULL,
    complement VARCHAR(120) NULL,
    city VARCHAR(100) NULL,
    state VARCHAR(50) NULL,
    latitude DECIMAL(12,8) NULL,
    longitude DECIMAL(12,8) NULL,
    screen_brand VARCHAR(100) NULL,
    screen_model VARCHAR(100) NULL,
    resolution VARCHAR(50) NULL,
    width_cm DECIMAL(10,2) NULL,
    height_cm DECIMAL(10,2) NULL,
    resolution_width INT NULL,
    resolution_height INT NULL,
    adsmovil_uuid VARCHAR(100) NULL,
    hivestack_api_key VARCHAR(100) NULL,
    outcon_publisher_id VARCHAR(100) NULL,
    outcon_screen_id VARCHAR(100) NULL,
    raw_data JSON NOT NULL,
    data_hash CHAR(64) NOT NULL,
    is_active TINYINT(1) DEFAULT 1,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_player_name (player_name),
    INDEX idx_player_id (player_id),
    INDEX idx_network (network)
) ENGINE=InnoDB;

-- Inventário Invian (unificado de todas as redes)
CREATE TABLE IF NOT EXISTS invian_screens (
    id INT AUTO_INCREMENT PRIMARY KEY,
    player_id VARCHAR(50) NOT NULL,
    unit_code VARCHAR(255) NOT NULL,
    face VARCHAR(100) NULL,
    network VARCHAR(100) NULL,
    city VARCHAR(100) NULL,
    screen_type VARCHAR(100) NULL,
    address TEXT NULL,
    postal_code VARCHAR(10) NULL,
    neighborhood VARCHAR(150) NULL,
    state VARCHAR(50) NULL,
    country VARCHAR(80) NULL DEFAULT 'Brasil',
    street VARCHAR(255) NULL,
    street_number VARCHAR(30) NULL,
    complement VARCHAR(120) NULL,
    schedule VARCHAR(100) NULL,
    latitude DECIMAL(12,8) NULL,
    longitude DECIMAL(12,8) NULL,
    width_cm DECIMAL(10,2) NULL,
    height_cm DECIMAL(10,2) NULL,
    enabled TINYINT(1) DEFAULT 1,
    raw_data JSON NOT NULL,
    data_hash CHAR(64) NOT NULL,
    is_active TINYINT(1) DEFAULT 1,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_player_id (player_id),
    INDEX idx_unit_code (unit_code),
    INDEX idx_network (network)
) ENGINE=InnoDB;

-- Cruzamentos / vínculos entre bases
CREATE TABLE IF NOT EXISTS screen_links (
    id INT AUTO_INCREMENT PRIMARY KEY,
    planning_id INT NULL,
    onsign_id INT NULL,
    invian_id INT NULL,
    link_type ENUM('auto', 'manual', 'rule', 'learned') DEFAULT 'auto',
    confidence DECIMAL(5,2) DEFAULT 0,
    rule_id INT NULL,
    notes TEXT NULL,
    created_by VARCHAR(100) DEFAULT 'system',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (planning_id) REFERENCES planning_screens(id) ON DELETE SET NULL,
    FOREIGN KEY (onsign_id) REFERENCES onsign_screens(id) ON DELETE SET NULL,
    FOREIGN KEY (invian_id) REFERENCES invian_screens(id) ON DELETE SET NULL,
    INDEX idx_planning (planning_id),
    INDEX idx_onsign (onsign_id),
    INDEX idx_invian (invian_id)
) ENGINE=InnoDB;

-- Regras de cruzamento (fórmulas tipo Excel)
CREATE TABLE IF NOT EXISTS matching_rules (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(150) NOT NULL,
    source_system ENUM('onsign', 'invian') NOT NULL,
    formula TEXT NOT NULL,
    description TEXT NULL,
    success_count INT DEFAULT 0,
    fail_count INT DEFAULT 0,
    is_active TINYINT(1) DEFAULT 1,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- Aprendizado de mapeamentos manuais
CREATE TABLE IF NOT EXISTS learned_mappings (
    id INT AUTO_INCREMENT PRIMARY KEY,
    source_system ENUM('onsign', 'invian') NOT NULL,
    source_field VARCHAR(100) NOT NULL,
    source_pattern VARCHAR(255) NOT NULL,
    planning_code VARCHAR(100) NOT NULL,
    pattern_type ENUM('exact', 'contains', 'regex', 'formula') DEFAULT 'exact',
    use_count INT DEFAULT 1,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_learned (source_system, source_field, source_pattern)
) ENGINE=InnoDB;

-- Uploads e importações
CREATE TABLE IF NOT EXISTS import_batches (
    id INT AUTO_INCREMENT PRIMARY KEY,
    source_system ENUM('planning', 'onsign', 'invian') NOT NULL,
    filename VARCHAR(255) NOT NULL,
    network VARCHAR(100) NULL,
    file_hash CHAR(64) NOT NULL,
    file_path VARCHAR(500) NULL,
    total_rows INT DEFAULT 0,
    status ENUM('pending', 'review', 'approved', 'rejected', 'applied') DEFAULT 'pending',
    uploaded_by VARCHAR(100) DEFAULT 'user',
    uploaded_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    reviewed_at DATETIME NULL,
    reviewed_by VARCHAR(100) NULL,
    review_notes TEXT NULL,
    INDEX idx_status (status),
    INDEX idx_source (source_system)
) ENGINE=InnoDB;

-- Detalhes de mudanças detectadas
CREATE TABLE IF NOT EXISTS import_changes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    batch_id INT NOT NULL,
    change_type ENUM('new', 'modified', 'removed', 'unchanged') NOT NULL,
    record_key VARCHAR(255) NOT NULL,
    field_name VARCHAR(100) NULL,
    old_value TEXT NULL,
    new_value TEXT NULL,
    record_data JSON NULL,
    FOREIGN KEY (batch_id) REFERENCES import_batches(id) ON DELETE CASCADE,
    INDEX idx_batch (batch_id),
    INDEX idx_type (change_type)
) ENGINE=InnoDB;

-- Log de auditoria
CREATE TABLE IF NOT EXISTS audit_log (
    id INT AUTO_INCREMENT PRIMARY KEY,
    action VARCHAR(100) NOT NULL,
    entity_type VARCHAR(50) NULL,
    entity_id INT NULL,
    details JSON NULL,
    user_name VARCHAR(100) DEFAULT 'user',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_action (action),
    INDEX idx_created (created_at)
) ENGINE=InnoDB;

-- Supressões de checking (ignorar correções por unidade)
CREATE TABLE IF NOT EXISTS checking_suppressions (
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
) ENGINE=InnoDB;

-- Exportações SSP
CREATE TABLE IF NOT EXISTS ssp_exports (
    id INT AUTO_INCREMENT PRIMARY KEY,
    ssp_name ENUM('adsmovil', 'hivestack', 'admooh', 'outcon') NOT NULL,
    filename VARCHAR(255) NOT NULL,
    total_rows INT DEFAULT 0,
    filters JSON NULL,
    exported_by VARCHAR(100) DEFAULT 'user',
    exported_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- Configuração de mapeamento de colunas por sistema
CREATE TABLE IF NOT EXISTS column_mappings (
    id INT AUTO_INCREMENT PRIMARY KEY,
    source_system ENUM('planning', 'onsign', 'invian') NOT NULL,
    source_column VARCHAR(150) NOT NULL,
    target_field VARCHAR(100) NOT NULL,
    header_row INT DEFAULT 1,
    UNIQUE KEY uk_mapping (source_system, target_field)
) ENGINE=InnoDB;

-- Usuários e autenticação
CREATE TABLE IF NOT EXISTS users (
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
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS auth_challenges (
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
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS auth_audit (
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
) ENGINE=InnoDB;
