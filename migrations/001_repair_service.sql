CREATE TABLE IF NOT EXISTS repair_service_details (
    request_id INT NOT NULL,
    qr_token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    booking_at DATETIME NULL,
    symptom VARCHAR(200) NOT NULL DEFAULT '',
    started VARCHAR(200) NOT NULL DEFAULT '',
    tried VARCHAR(200) NOT NULL DEFAULT '',
    delivery_method VARCHAR(12) NOT NULL DEFAULT 'dropoff',
    courier_address VARCHAR(250) NOT NULL DEFAULT '',
    courier_phone VARCHAR(32) NOT NULL DEFAULT '',
    courier_note VARCHAR(350) NOT NULL DEFAULT '',
    courier_status VARCHAR(16) NULL,
    image_path VARCHAR(255) NULL,
    received_at DATETIME NULL,
    received_by INT NULL,
    warranty_part VARCHAR(200) NOT NULL DEFAULT '',
    warranty_terms VARCHAR(2000) NOT NULL DEFAULT '',
    warranty_issued_at DATETIME NULL,
    warranty_until DATE NULL,
    warranty_parent_id INT NULL,
    PRIMARY KEY (request_id),
    UNIQUE KEY repair_unique_qr (qr_token),
    UNIQUE KEY repair_unique_slot (booking_at),
    KEY repair_warranty_claims (warranty_parent_id, request_id),
    CONSTRAINT repair_details_request FOREIGN KEY (request_id)
        REFERENCES requests (id) ON DELETE CASCADE,
    CONSTRAINT repair_details_warranty_parent FOREIGN KEY (warranty_parent_id)
        REFERENCES requests (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
