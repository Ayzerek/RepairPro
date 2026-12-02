CREATE TABLE IF NOT EXISTS repair_staff_access (
    user_id INT NOT NULL,
    role ENUM('admin','master') NOT NULL,
    grant_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    owner_slot TINYINT AS (CASE WHEN role='admin' THEN 1 ELSE NULL END) STORED,
    PRIMARY KEY (user_id),
    UNIQUE KEY one_repairpro_owner (owner_slot),
    CONSTRAINT repair_staff_account FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
