-- A null target leaves existing stock unplanned. Zero is an explicit target.
SET @rp_inventory_target_ddl = IF(
    EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='inventory' AND COLUMN_NAME='target_quantity'),
    'DO 0',
    'ALTER TABLE inventory ADD COLUMN target_quantity INT UNSIGNED NULL DEFAULT NULL'
);
PREPARE rp_inventory_target_statement FROM @rp_inventory_target_ddl;
EXECUTE rp_inventory_target_statement;
DEALLOCATE PREPARE rp_inventory_target_statement;
