CREATE TABLE IF NOT EXISTS repair_courier_tracking (
    request_id INT NOT NULL,
    invite_token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    invite_until DATETIME NULL,
    pickup_code CHAR(6) CHARACTER SET ascii COLLATE ascii_bin NULL,
    pickup_failures TINYINT UNSIGNED NOT NULL DEFAULT 0,
    pickup_locked_until DATETIME NULL,
    shared_since DATETIME NULL,
    share_until DATETIME NULL,
    latitude DECIMAL(9,6) NULL,
    longitude DECIMAL(9,6) NULL,
    accuracy_m DECIMAL(8,2) NULL,
    located_at DATETIME NULL,
    PRIMARY KEY (request_id),
    UNIQUE KEY repair_courier_invite (invite_token),
    CONSTRAINT repair_tracking_request FOREIGN KEY (request_id)
        REFERENCES repair_service_details (request_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS repair_courier_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    request_id INT NOT NULL,
    event_key VARCHAR(32) NOT NULL,
    actor VARCHAR(12) NOT NULL,
    event_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY repair_courier_timeline (request_id,id),
    CONSTRAINT repair_courier_event_request FOREIGN KEY (request_id)
        REFERENCES repair_service_details (request_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
