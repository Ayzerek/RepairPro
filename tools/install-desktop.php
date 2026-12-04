<?php
declare(strict_types=1);

// Run once from the command line on the same installation as the website.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$site = dirname(__DIR__);
require $site . '/db2.php';
if (!isset($pdo) || !($pdo instanceof PDO)) {
    fwrite(STDERR, "RepairPro database configuration missing.\n");
    exit(1);
}
foreach (['001_repair_service.sql', '002_courier_tracking.sql', '003_owner_access.sql', '004_owner_mobile_client.sql', '005_inventory_targets.sql', '006_repair_payments.sql', '007_owner_acceptance.sql'] as $name) {
    $migration = file_get_contents($site . '/migrations/' . $name);
    if ($migration === false) {
        fwrite(STDERR, "Migration missing: $name\n");
        exit(1);
    }
    $pdo->exec($migration);
}
$pdo->query('SELECT request_id, qr_token, booking_at, courier_status, warranty_until
             FROM repair_service_details LIMIT 0');
echo "RepairPro desktop service is ready.\n";
