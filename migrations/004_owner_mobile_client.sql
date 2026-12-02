-- This flag records the first proprietor's explicit continuation of a pre-existing client account.
SET @rp_mobile_owner_ddl = IF(
    EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='repair_staff_access' AND COLUMN_NAME='retain_mobile_client'),
    'DO 0',
    'ALTER TABLE repair_staff_access ADD COLUMN retain_mobile_client TINYINT UNSIGNED NOT NULL DEFAULT 0'
);
PREPARE rp_mobile_owner_statement FROM @rp_mobile_owner_ddl;
EXECUTE rp_mobile_owner_statement;
DEALLOCATE PREPARE rp_mobile_owner_statement;
