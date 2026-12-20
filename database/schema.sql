-- Database schema for Topic 24: Order Delay Tracking and Prediction System
-- Target RDBMS: MySQL 8.x (utf8mb4)

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

CREATE TABLE IF NOT EXISTS users (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(50) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    full_name VARCHAR(100) NOT NULL,
    role ENUM('leader', 'staff') NOT NULL DEFAULT 'staff',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS import_batches (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    filename VARCHAR(255) NOT NULL,
    uploaded_by INT UNSIGNED NOT NULL,
    total_rows INT UNSIGNED NOT NULL DEFAULT 0,
    valid_orders INT UNSIGNED NOT NULL DEFAULT 0,
    error_rows INT UNSIGNED NOT NULL DEFAULT 0,
    error_details TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_import_batches_user
        FOREIGN KEY (uploaded_by) REFERENCES users(id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS orders (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_code VARCHAR(64) NOT NULL UNIQUE,
    import_batch_id BIGINT UNSIGNED NULL,

    -- 5 features available at order placement time (no data leakage)
    purchased_at DATETIME NOT NULL,
    promised_date DATE NOT NULL,
    promised_days INT NOT NULL,
    item_count INT UNSIGNED NOT NULL DEFAULT 1,
    total_price DECIMAL(12, 2) NOT NULL DEFAULT 0.00,
    total_freight DECIMAL(12, 2) NOT NULL DEFAULT 0.00,

    -- Delivery tracking fields
    delivery_status ENUM('shipping', 'delivered', 'canceled') NOT NULL DEFAULT 'shipping',
    delivered_at DATETIME NULL,
    is_late TINYINT(1) NULL COMMENT 'NULL: not delivered, 0: on-time (DATE <= promised), 1: late (DATE > promised)',

    -- Risk prediction fields from Python service
    risk_score DECIMAL(5, 4) NULL,
    risk_level ENUM('low', 'medium', 'high') NULL,
    risk_reasons VARCHAR(255) NULL,
    scoring_status ENUM('pending', 'scored', 'failed') NOT NULL DEFAULT 'pending',
    scoring_error VARCHAR(255) NULL,
    scored_at DATETIME NULL,

    -- Current assignee (history is preserved in order_logs)
    assigned_to INT UNSIGNED NULL,

    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    INDEX idx_orders_watchlist (delivery_status, risk_score DESC),
    INDEX idx_orders_promised_date (promised_date),
    INDEX idx_orders_assigned_to (assigned_to),
    INDEX idx_orders_scoring_status (scoring_status),

    CONSTRAINT fk_orders_batch
        FOREIGN KEY (import_batch_id) REFERENCES import_batches(id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_orders_assignee
        FOREIGN KEY (assigned_to) REFERENCES users(id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS order_items (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id BIGINT UNSIGNED NOT NULL,
    item_seq INT UNSIGNED NOT NULL DEFAULT 1,
    product_code VARCHAR(64) NOT NULL,
    price DECIMAL(12, 2) NOT NULL DEFAULT 0.00,
    freight_value DECIMAL(12, 2) NOT NULL DEFAULT 0.00,
    CONSTRAINT fk_order_items_order
        FOREIGN KEY (order_id) REFERENCES orders(id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    INDEX idx_order_items_order_id (order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS order_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id BIGINT UNSIGNED NOT NULL,
    actor_id INT UNSIGNED NOT NULL,
    action_type ENUM('assign', 'note', 'status_change', 'retry_score') NOT NULL,
    assigned_to_id INT UNSIGNED NULL,
    next_check_at DATETIME NULL,
    note TEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_order_logs_order
        FOREIGN KEY (order_id) REFERENCES orders(id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_order_logs_actor
        FOREIGN KEY (actor_id) REFERENCES users(id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_order_logs_assignee
        FOREIGN KEY (assigned_to_id) REFERENCES users(id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    INDEX idx_order_logs_order_created (order_id, created_at DESC)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;