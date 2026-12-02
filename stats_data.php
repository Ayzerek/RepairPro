<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    echo '{"error":"GET required"}';
    exit;
}
try {
    require __DIR__.'/db2.php';
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    require_once __DIR__.'/repair_service.php';
    $wasSignedIn = !empty($_SESSION['user_id']);
    $viewer = rpWebUser($pdo);
    if (!$viewer) throw new RepairServiceError('Кабинетке қайта кіріңіз.', $wasSignedIn ? 403 : 401);
    $id = (int)$viewer['id'];
    $role = $viewer['role'];
    session_write_close();

    $period = $_GET['days'] ?? '7';
    if (!in_array($period, ['7','30'], true)) throw new RepairServiceError('7 немесе 30 күнді таңдаңыз.', 400);
    $days = (int)$period;
    $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Almaty'));
    $end = $now->setTime(0, 0)->modify('+1 day');
    $start = $end->modify("-$days days");
    // Match TIMESTAMP grouping and date boundaries to the service centre's day.
    $pdo->prepare('SET SESSION time_zone = ?')->execute([$now->format('P')]);
    $scope = match ($role) {
        'admin' => '',
        'master' => ' AND master_id = ?',
        'client' => ' AND client_id = ?',
    };
    $args = [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')];
    if ($scope !== '') $args[] = $id;
    $query = $pdo->prepare("SELECT DATE(created_at) AS day, status, COUNT(*) AS n
        FROM requests WHERE created_at >= ? AND created_at < ?$scope
        GROUP BY DATE(created_at),status ORDER BY day");
    $query->execute($args);
    $series = [];
    for ($date=$start; $date<$end; $date=$date->modify('+1 day')) $series[$date->format('Y-m-d')] = 0;
    $states = ['new'=>0,'other'=>0,'done'=>0];
    while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
        $n = (int)$row['n'];
        $series[$row['day']] += $n;
        $state = match (repairCanonicalStatus((string)$row['status'])) {
            'Жаңа' => 'new',
            'Дайын','Клиентке берілді' => 'done',
            default => 'other',
        };
        $states[$state] += $n;
    }
    echo json_encode(['days'=>$days, 'series'=>$series, 'states'=>$states, 'total'=>array_sum($states),
        'updated_at'=>$now->format(DATE_ATOM)], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    $safe = $error instanceof RepairServiceError;
    http_response_code($safe ? $error->getCode() : 500);
    echo json_encode(['error'=>$safe ? $error->getMessage() : 'Статистиканы жүктеу мүмкін болмады.'], JSON_UNESCAPED_UNICODE);
}
