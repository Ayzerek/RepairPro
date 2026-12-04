CREATE TABLE IF NOT EXISTS offers (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    request_id INT NOT NULL,
    master_id INT NOT NULL,
    price DECIMAL(10,2) NOT NULL,
    comment VARCHAR(1000) NOT NULL DEFAULT '',
    status ENUM('pending','accepted','rejected') NOT NULL DEFAULT 'pending',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY ix_offer_request (request_id,status),
    KEY ix_offer_master (master_id),
    CONSTRAINT fk_offer_request FOREIGN KEY (request_id) REFERENCES requests(id) ON DELETE CASCADE,
    CONSTRAINT fk_offer_master FOREIGN KEY (master_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS repair_payments (
    request_id INT NOT NULL PRIMARY KEY,
    version INT UNSIGNED NOT NULL DEFAULT 0,
    stage ENUM('unselected','selected','submitted','confirmed','rejected') NOT NULL DEFAULT 'unselected',
    bank ENUM('kaspi','halyk') NULL,
    invoice_amount DECIMAL(16,2) NULL,
    currency CHAR(3) CHARACTER SET ascii NOT NULL DEFAULT 'KZT',
    receipt_ref VARCHAR(80) CHARACTER SET ascii NULL,
    bank_ref VARCHAR(80) CHARACTER SET ascii NULL,
    reason ENUM('not_found','amount_mismatch','reference_mismatch') NULL,
    submitted_at DATETIME NULL,
    reviewed_at DATETIME NULL,
    UNIQUE KEY uq_payment_bank_ref (bank,bank_ref),
    CONSTRAINT fk_payment_request FOREIGN KEY (request_id) REFERENCES requests(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS repair_payment_links (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    request_id INT NOT NULL,
    bank ENUM('kaspi','halyk') NOT NULL,
    amount DECIMAL(16,2) NOT NULL,
    currency CHAR(3) CHARACTER SET ascii NOT NULL DEFAULT 'KZT',
    invoice_url VARCHAR(2048) CHARACTER SET ascii NOT NULL,
    url_hash BINARY(32) NOT NULL,
    issued_by INT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_payment_url (url_hash),
    KEY ix_payment_link_request (request_id,bank,id),
    CONSTRAINT fk_payment_link_request FOREIGN KEY (request_id) REFERENCES requests(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS repair_payment_reviews (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    request_id INT NOT NULL,
    actor_id INT NOT NULL,
    event ENUM('submitted','confirmed','rejected') NOT NULL,
    bank ENUM('kaspi','halyk') NOT NULL,
    amount DECIMAL(16,2) NOT NULL,
    currency CHAR(3) CHARACTER SET ascii NOT NULL DEFAULT 'KZT',
    receipt_ref VARCHAR(80) CHARACTER SET ascii NOT NULL,
    bank_ref VARCHAR(80) CHARACTER SET ascii NULL,
    reason ENUM('not_found','amount_mismatch','reference_mismatch') NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY ix_payment_review_request (request_id,id),
    CONSTRAINT fk_reviewed_payment_request FOREIGN KEY (request_id) REFERENCES requests(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
