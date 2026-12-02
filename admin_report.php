<?php
declare(strict_types=1);
require __DIR__.'/db2.php';
require_once __DIR__.'/auth.php';
require_once __DIR__.'/desktop_assets/report_catalog.php';
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
$viewer = rpWebUser($pdo);
$section = $_GET['section'] ?? null;
$labels = array_merge(...array_values(RP_REPORT_GROUPS));
if (!$viewer || $viewer['role'] !== 'admin' || !is_string($section) || !isset($labels[$section])) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Бет табылмады.');
}
$now = new DateTimeImmutable('now', new DateTimeZone('Asia/Almaty'));
$day = $now->format('Y-m-d');
$parent = null;
$service = array_key_exists($section, RP_REPORT_GROUPS['Сервис орталығы']);
$back = ['page' => $section === 'purchase' ? 'inventory' : $section];
try {
    if ($service) {
        require_once __DIR__.'/service_report_data.php';
        $back = ['view' => $section === 'service_orders' ? 'orders' : $section];
        if ($section === 'schedule') {
            $day = repairDay($_GET['day'] ?? $day);
            $back['day'] = $day;
        }
        if ($section === 'warranty' && isset($_GET['parent'])) {
            $parent = filter_var($_GET['parent'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
            if (!$parent) throw new RepairServiceError('Өтінім нөмірін тексеріңіз.',422);
            $back['parent'] = $parent;
        }
        $report = rpServiceDocumentList($pdo, $viewer['id'], $section, $day, $parent);
    } elseif ($section === 'inventory' || $section === 'purchase') {
        require_once __DIR__.'/service_report_data.php';
        $report = rpStockDocument($pdo, $section === 'purchase');
    } else {
        require_once __DIR__.'/admin_report_data.php';
        $report = rpDepartmentReport($pdo, $section);
    }
} catch (Throwable $error) {
    $badInput = $error instanceof RepairServiceError && $error->getCode() === 422;
    http_response_code($badInput ? 422 : 500);
    header('Content-Type: text/plain; charset=utf-8');
    exit($badInput ? $error->getMessage() : 'Есепті дайындау мүмкін болмады. Бетті жаңартып көріңіз.');
}
$backUrl = ($service ? 'staff_service.php?' : 'admin2.php?').http_build_query($back);
$h = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="kk"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= $h($report['title']) ?> · RepairPro</title>
<link rel="stylesheet" href="desktop_assets/theme.css"><link rel="stylesheet" href="desktop_assets/paper.css"><link rel="stylesheet" href="desktop_assets/section-report.css">
<?php if (count($report['columns']) >= 6): ?><style media="print">@page { size: A4 landscape; margin: 14mm; }</style><?php endif ?>
<script defer src="desktop_assets/session-history.js"></script>
</head><body class="report-view" data-section="<?= $h($section) ?>">
<nav class="report-tools" aria-label="Құжат әрекеттері">
    <a href="<?= $h($backUrl) ?>">← Бөлімге оралу</a>
    <div><a href="admin2.php?page=reports">Есептер тізімі</a><button id="print-report" type="button" onclick="window.print()">Басып шығару / PDF</button></div>
</nav>
<main class="report-sheet watermarked">
    <span class="paper-mark" aria-hidden="true">RepairPro</span>
    <header class="document-head"><strong class="rp-wordmark"><span class="rp-symbol" aria-hidden="true"></span>RepairPro</strong>
        <time datetime="<?= $h($now->format(DATE_ATOM)) ?>">Жасалған уақыты<br><b><?= $h($now->format('d.m.Y H:i')) ?></b></time></header>
    <h1 id="report-title"><?= $h($report['title']) ?></h1>
    <?php if ($report['metrics']): ?><dl class="report-metrics">
    <?php foreach ($report['metrics'] as $label => $value): ?><div><dt><?= $h($label) ?></dt><dd><?= $h($value) ?></dd></div><?php endforeach ?>
    </dl><?php endif ?>
    <?php if (!empty($report['note'])): ?><p class="report-note"><?= $h($report['note']) ?></p><?php endif ?>
    <?php if ($report['rows']): ?>
    <div class="report-scroll"><table class="report-table" aria-labelledby="report-title">
        <thead><tr><?php foreach ($report['columns'] as $column): ?><th scope="col"><?= $h($column) ?></th><?php endforeach ?></tr></thead>
        <tbody><?php foreach ($report['rows'] as $row): ?><tr><?php foreach ($row as $value): ?><td><?= $h($value) ?></td><?php endforeach ?></tr><?php endforeach ?></tbody>
    </table></div>
    <?php else: ?><p class="report-empty"><?= $h($report['empty']) ?></p><?php endif ?>
</main>
</body></html>
