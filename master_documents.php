<?php
declare(strict_types=1);

require_once __DIR__.'/db2.php';
require_once __DIR__.'/repair_service.php';
require_once __DIR__.'/desktop_assets/payment_view.php';

header('Cache-Control: private, no-store, max-age=0');
header('Referrer-Policy: same-origin');
$viewer = rpRequireRoles($pdo, ['master']);
if (!in_array($_SERVER['REQUEST_METHOD'], ['GET','HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}

function masterDocText($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function masterDocDate(?string $value, bool $withTime = false): string
{
    if (!$value || str_starts_with($value, '0000-00-00')) return 'Белгіленбеген';
    return (new DateTimeImmutable($value))->format($withTime ? 'd.m.Y H:i' : 'd.m.Y');
}

$sheet = array_key_exists('id', $_GET);
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
if ($sheet && !$id) {
    http_response_code(404);
    exit('Құжат табылмады.');
}

try {
    [$pairs] = repairColumns($pdo);
    $device = repairDeviceSelect($pairs, 0);
    if ($sheet) {
        $problem = repairDeviceSelect($pairs, 1);
        $diagnosis = $pdo->query("SHOW COLUMNS FROM requests LIKE 'diagnosis_note'")->fetchColumn()
            ? 'r.diagnosis_note' : 'NULL';
        $job = repairStatement($pdo, "SELECT r.id, r.status, r.created_at, r.bring_date, r.agreed_price,
            r.payment_required,p.price_set_at,p.owner_price,
            $device AS device, $problem AS problem, $diagnosis AS diagnosis_note, u.full_name AS client,
            d.booking_at, d.received_at, d.symptom, d.started, d.tried FROM requests r
            LEFT JOIN repair_payments p ON p.request_id=r.id
            LEFT JOIN users u ON u.id=r.client_id LEFT JOIN repair_service_details d ON d.request_id=r.id
            WHERE r.id=? AND r.master_id=?", [$id, $viewer['id']])->fetch(PDO::FETCH_ASSOC);
        if (!$job) {
            http_response_code(404);
            exit('Құжат табылмады.');
        }
    } else {
        $jobs = repairStatement($pdo, "SELECT r.id, r.status, $device AS device, u.full_name AS client,
            d.received_at, d.warranty_until FROM requests r LEFT JOIN users u ON u.id=r.client_id
            LEFT JOIN repair_service_details d ON d.request_id=r.id WHERE r.master_id=?
            ORDER BY r.created_at DESC, r.id DESC", [$viewer['id']])->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (PDOException $e) {
    http_response_code(500);
    exit('Құжаттарды жүктеу мүмкін болмады.');
}
$title = $sheet ? 'Жұмыс парағы' : 'Құжаттар';
?>
<!doctype html><html lang="kk"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?=$title?><?=$sheet ? ' · '.sprintf('RP-%04d',$id) : ''?> · RepairPro</title>
<link rel="stylesheet" href="desktop_assets/theme.css">
<?php if ($sheet): ?><link rel="stylesheet" href="desktop_assets/document.css"><link rel="stylesheet" href="desktop_assets/paper.css">
<?php else: ?><link rel="stylesheet" href="desktop_assets/cabinets.css"><?php endif ?>
<link rel="stylesheet" href="desktop_assets/master-documents.css">
<script defer src="desktop_assets/session-history.js"></script></head>
<?php if ($sheet): ?>
<body><nav aria-label="Құжат әрекеттері"><a href="master_documents.php">← Құжаттарға оралу</a><button type="button" onclick="window.print()">Басып шығару / PDF</button></nav>
<main class="watermarked master-sheet"><span class="paper-mark" aria-hidden="true">RepairPro</span>
<header><span class="rp-wordmark"><span class="rp-symbol" aria-hidden="true"></span>RepairPro</span><span>Шебер құжаты</span></header>
<h1>Жұмыс парағы</h1><p class="ref">Өтінім <?=sprintf('RP-%04d',$id)?></p>
<dl><dt>Құрылғы</dt><dd><?=masterDocText($job['device'])?></dd>
<dt>Клиент</dt><dd><?=masterDocText($job['client'] ?? 'Көрсетілмеген')?></dd>
<dt>Жауапты шебер</dt><dd><?=masterDocText($viewer['full_name'])?></dd>
<dt>Жөндеу күйі</dt><dd><?=masterDocText(repairCanonicalStatus((string)$job['status']))?></dd>
<dt>Өтінім ашылған уақыт</dt><dd><?=masterDocDate($job['created_at'], true)?></dd>
<dt>Жоспарланған қабылдау</dt><dd><?=masterDocDate($job['booking_at'] ?? $job['bring_date'], !empty($job['booking_at']))?></dd>
<?php if ($job['received_at']): ?><dt>Нақты қабылданған уақыт</dt><dd><?=masterDocDate($job['received_at'], true)?></dd><?php endif ?>
<dt>Жөндеу бағасы</dt><dd><?=htmlspecialchars(rpPayOrderPrice($job), ENT_QUOTES, 'UTF-8')?></dd></dl>
<h2>Клиент сипаттаған ақау</h2><p class="details"><?=masterDocText($job['problem'])?></p>
<?php $answers = array_filter(['Белгісі'=>$job['symptom'], 'Қашан басталды'=>$job['started'], 'Клиент тексерген әрекет'=>$job['tried']], static fn($v) => $v !== null && $v !== ''); ?>
<?php if ($answers): ?><h2>Диагностика сауалнамасы</h2><dl><?php foreach ($answers as $question=>$answer): ?><dt><?=masterDocText($question)?></dt><dd><?=masterDocText($answer)?></dd><?php endforeach ?></dl><?php endif ?>
<h2>Тексеру нәтижесі</h2>
<?php if (trim((string)$job['diagnosis_note']) !== ''): ?><p class="details"><?=masterDocText($job['diagnosis_note'])?></p>
<?php else: ?><div class="write-line"></div><?php endif ?>
<h2>Орындалған жұмыс және қолданылған бөлшектер</h2><div class="write-line"></div><div class="write-line"></div>
<div class="sign"><p>Шебердің қолы</p><p>Күні</p></div>
</main></body>
<?php else: ?>
<body class="rp-cabinet cab-master"><header class="cab-header"><div class="cab-wrap cab-top">
<a class="cab-brand" href="master2.php"><span class="rp-symbol" aria-hidden="true"></span>RepairPro</a>
<nav class="cab-navigation" aria-label="Кабинет бөлімдері"><a href="master2.php">Шолу</a><a href="staff_service.php">Сервис орталығы</a><a href="master_documents.php" aria-current="page">Құжаттар</a></nav>
<div class="cab-account"><span class="cab-user"><?=masterDocText($viewer['full_name'])?></span><a class="cab-exit" href="logout2.php">Шығу</a></div>
</div></header>
<main class="cab-wrap cab-main master-documents"><header class="cab-hero"><div><p class="cab-role">Шебер кабинеті</p><h1>Құжаттар</h1></div></header>
<?php if (!$jobs): ?><p class="cab-empty">Сізге әзірге тапсырыс бекітілмеген.</p>
<?php else: ?><h2>Маған бекітілген тапсырыстар</h2>
<ul class="master-job-list">
<?php foreach ($jobs as $r): $n = (int)$r['id']; $status = repairCanonicalStatus((string)$r['status']); ?>
<li><div><h3><span><?=sprintf('RP-%04d',$n)?></span> <?=masterDocText($r['device'])?></h3><p><?=masterDocText($r['client'])?> · <?=masterDocText($status)?></p></div>
<div class="master-job-links"><a href="master_documents.php?id=<?=$n?>">Жұмыс парағы</a>
<?php if ($r['received_at']): ?><a href="service_document.php?type=intake&amp;id=<?=$n?>">Қабылдау актісі</a><?php endif ?>
<?php if ($r['warranty_until']): ?><a href="service_document.php?type=warranty&amp;id=<?=$n?>">Кепілдік талоны</a><?php endif ?>
<?php if (in_array($status,['Дайын','Клиентке берілді'],true)): ?><a href="act2.php?type=completion&amp;id=<?=$n?>">Жөндеулі күйде алу актісі</a><?php endif ?>
</div></li>
<?php endforeach ?></ul><?php endif ?></main></body>
<?php endif ?></html>
