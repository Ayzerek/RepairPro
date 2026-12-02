<?php
declare(strict_types=1);

// Run once from the command line on the same installation as the website.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$site = dirname(__DIR__);
require $site . '/db2.php';
$migration = file_get_contents($site . '/migrations/001_repair_service.sql');
if ($migration === false || !isset($pdo) || !($pdo instanceof PDO)) {
    fwrite(STDERR, "RepairPro configuration or migration missing.\n");
    exit(1);
}
$pdo->exec($migration);
$pdo->query('SELECT request_id, qr_token, booking_at, courier_status, warranty_until
             FROM repair_service_details LIMIT 0');
echo "RepairPro desktop service is ready.\n";
