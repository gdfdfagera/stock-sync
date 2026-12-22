CREATE TABLE products (
    sku        VARCHAR(64) PRIMARY KEY,
    title      VARCHAR(255) NOT NULL DEFAULT '',
    qty        INT NOT NULL DEFAULT 0,
    updated_at INT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB;

CREATE TABLE listings (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    sku         VARCHAR(64) NOT NULL,
    channel     VARCHAR(32) NOT NULL,
    external_id VARCHAR(64) NOT NULL,
    active      TINYINT(1) NOT NULL DEFAULT 1,
    UNIQUE KEY uq_sku_channel (sku, channel),
    CONSTRAINT fk_listings_sku FOREIGN KEY (sku) REFERENCES products (sku)
) ENGINE=InnoDB;

CREATE TABLE sync_queue (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    sku             VARCHAR(64) NOT NULL,
    channel         VARCHAR(32) NOT NULL,
    external_id     VARCHAR(64) NOT NULL,
    qty             INT NOT NULL,
    status          ENUM('pending', 'done', 'failed') NOT NULL DEFAULT 'pending',
    attempts        TINYINT UNSIGNED NOT NULL DEFAULT 0,
    next_attempt_at INT UNSIGNED NOT NULL,
    last_error      TEXT NULL,
    created_at      INT UNSIGNED NOT NULL,
    updated_at      INT UNSIGNED NOT NULL,
    -- the code keeps one pending row per sku+channel, this makes the DB enforce it too
    pending_key     VARCHAR(100) GENERATED ALWAYS AS (IF(status = 'pending', CONCAT(sku, '|', channel), NULL)) STORED,
    UNIQUE KEY uq_one_pending (pending_key),
    KEY idx_due (status, next_attempt_at),
    KEY idx_sku_channel (sku, channel, status)
) ENGINE=InnoDB;
