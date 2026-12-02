<?php
declare(strict_types=1);
require __DIR__ . '/db2.php';
require_once __DIR__ . '/repair_service.php';
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
header('Cache-Control: private, no-store');
header('Referrer-Policy: same-origin');
$viewer = rpRequireRoles($pdo, ['client','master','admin']);
$user = (int)$viewer['id'];
$role = $viewer['role'];
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
$type = $_GET['type'] ?? '';
$staff = in_array($role, ['admin', 'master'], true);
$warranty = $type === 'warranty';
$document = null;
$title = $warranty ? 'Кепілдік талоны' : 'Құрылғыны қабылдау актісі';
try {
    if (!$id || !in_array($type, ['intake', 'warranty'], true)) throw new RepairServiceError('Құжат табылмады.', 404);
    $document = $staff ? repairStaffRequest($pdo, $user, $role, $id) : repairClientRequest($pdo, $user, $id);
    if (!$document || ($role === 'master' && (int)$document['master_id'] !== $user)
        || empty($document[$warranty ? 'warranty_until' : 'received_at'])) {
        throw new RepairServiceError('Бұл өтінімге құжат әлі берілмеген немесе қолжетімсіз.', 404);
    }
} catch (Throwable $e) {
    $document = null;
    $code = $e instanceof RepairServiceError ? $e->getCode() : 500;
    http_response_code($code >= 400 && $code < 600 ? $code : 500);
    $error = $e instanceof RepairServiceError ? $e->getMessage() : 'Құжатты ашу мүмкін болмады.';
}
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$date = static fn($v, bool $withTime = false) => $v ? (new DateTimeImmutable($v))->format($withTime ? 'd.m.Y H:i' : 'd.m.Y') : '—';
$return = $staff ? 'staff_service.php' : 'client_service.php';
?>
<!doctype html><html lang="kk"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $title ?> · RepairPro</title><script defer src="desktop_assets/session-history.js"></script><link rel="stylesheet" href="desktop_assets/theme.css"><link rel="stylesheet" href="desktop_assets/document.css"><link rel="stylesheet" href="desktop_assets/paper.css"></head>
<body><nav><a href="<?= $return ?>?id=<?= (int)$id ?>">← Өтінімге оралу</a><?php if ($document): ?><button type="button" id="print">Басып шығару / PDF</button><?php endif; ?></nav>
<main<?=$document ? ' class="watermarked"' : ''?>><?php if ($document): ?><span class="paper-mark" aria-hidden="true">RepairPro</span><?php endif ?><header><span class="rp-wordmark"><span class="rp-symbol" aria-hidden="true"></span>RepairPro</span><span>Сервис орталығы</span></header>
<?php if (!$document): ?><h1>Құжат қолжетімсіз</h1><p><?= $h($error) ?></p>
<?php else: $d = $document; ?>
<h1><?= $title ?></h1><p class="ref">Өтінім <?= sprintf('RP-%04d', $id) ?></p>
<dl><dt>Клиент</dt><dd><?= $h($d['client_name']) ?></dd><dt>Құрылғы</dt><dd><?= $h($d['device']) ?></dd>
<?php if ($warranty): ?>
<dt>Кепілдік берілген күн</dt><dd><?= $date($d['warranty_issued_at']) ?></dd><dt>Кепілдік мерзімінің соңы</dt><dd><?= $date($d['warranty_until']) ?></dd>
<dt>Бөлшек немесе жұмыс</dt><dd><?= $h($d['warranty_part']) ?></dd></dl>
<h2>Кепілдік шарттары</h2><p class="details"><?= $h($d['warranty_terms']) ?></p>
<p>Осы ақау қайталанса, клиент өтінім карточкасынан кепілдік бойынша қайта жүгіне алады.</p>
<?php else: ?>
<dt>Қабылданған уақыт</dt><dd><?= $date($d['received_at'], true) ?></dd><dt>Тапсыру тәсілі</dt><dd><?= $d['delivery_method'] === 'courier' ? 'Курьер арқылы' : 'Сервис орталығында' ?></dd></dl>
<h2>Қабылдау кезіндегі ақау сипаттамасы</h2><p class="details"><?= $h($d['problem']) ?></p>
<div class="sign"><p>Құрылғыны тапсырған адам</p><p>Қабылдаған қызметкер</p></div>
<?php endif; endif; ?></main>
<script>document.getElementById('print')?.addEventListener('click', () => window.print());</script></body></html>
