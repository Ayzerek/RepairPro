<?php
declare(strict_types=1);
require_once __DIR__.'/db2.php';
require_once __DIR__.'/auth.php';
require_once __DIR__.'/desktop_assets/payment_view.php';
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
header('Cache-Control: private, no-store, max-age=0');
header('Referrer-Policy: no-referrer');
$viewer = rpRequireRoles($pdo, ['client', 'master', 'admin']);
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
$type = $_GET['type'] ?? 'completion';
if (!$id || !in_array($type, ['agreement','payment','completion'], true)) {
    http_response_code(404);
    exit('Құжат табылмады.');
}
$scope = match ($viewer['role']) {
    'admin' => '',
    'master' => ' AND r.master_id = ?',
    'client' => ' AND r.client_id = ?',
};
$args = [$id];
if ($scope !== '') $args[] = $viewer['id'];
$stmt = $pdo->prepare("SELECT r.*,p.price_set_at,p.owner_price,c.full_name AS client_name,c.phone AS client_phone,
    m.full_name AS master_name,m.phone AS master_phone FROM requests r
    JOIN users c ON c.id=r.client_id LEFT JOIN users m ON m.id=r.master_id
    LEFT JOIN repair_payments p ON p.request_id=r.id
    WHERE r.id=?$scope");
$stmt->execute($args);
$req = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$req) {
    http_response_code(404);
    exit('Құжат табылмады.');
}
$amount = rpPayOrderPrice($req);
if ($type === 'agreement') {
    $doc_title = "ЖӨНДЕУГЕ КЕЛІСІМ ЖӘНЕ ҚҰРЫЛҒЫНЫ ҚАБЫЛДАУ АКТІСІ";
    $note_text = "Клиент қол қою арқылы диагностикаға және көрсетілген ақауларды жөндеуге келісім береді.";
} elseif ($type === 'payment') {
    $doc_title = "ЖӨНДЕУ ҮШІН ТӨЛЕМ ШОТЫ";
    $note_text = !rpPayNeedsPrice($req)
        ? "Жөндеу ақысын клиент кабинетіндегі банк сілтемесі арқылы төлеуге болады."
        : "Әкімші ақау сипаттамасын қарап, жөндеу бағасын енгізген соң төлем қолжетімді болады.";
} else {
    $type = 'completion';
    $doc_title = "ҚҰРЫЛҒЫНЫ ЖӨНДЕЛУЛІ КҮЙДЕ АЛҒАНЫ ТУРАЛЫ РАСТАУ АКТІСІ";
    $note_text = "Клиент қол қою арқылы жөнделген құрылғыны алғанын растайды. Кепілдік мерзімі берілген талонда көрсетіледі.";
}
?>
<!DOCTYPE html>
<html lang="kk">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?=$doc_title?> #<?=$req['id']?></title>
    <link href="desktop_assets/vendor/bootstrap/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="desktop_assets/vendor/fontawesome/css/solid.min.css">
    <link rel="stylesheet" href="desktop_assets/vendor/fontawesome/css/fontawesome.min.css">
    <link rel="stylesheet" href="desktop_assets/paper.css">
    <script defer src="desktop_assets/session-history.js"></script>
    <style>
        body { background-color: #f8fafc; color: #000; font-family: 'Times New Roman', Times, serif; }
        .act-card { background: #fff; border: 2px solid #000; padding: 40px; margin: 20px auto; max-width: 850px; }
        @media screen and (max-width: 575.98px) {
            .act-actions .btn-group, .act-actions .print-actions { display: grid; gap: 6px; }
            .act-actions .btn { padding: 10px; white-space: normal; }
            .act-actions .btn-group > .btn { margin: 0 !important; border-radius: var(--bs-btn-border-radius) !important; }
            .act-actions .print-actions .btn { margin-left: 0 !important; }
            .act-card { margin: 12px 8px; padding: 16px 12px; overflow-wrap: anywhere; }
            .act-card .act-parties { table-layout: fixed; }
            .act-parties td:first-child { width: 44%; }
            .act-items, .act-items tbody, .act-items tfoot, .act-items tr { display: block; }
            .act-items thead { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }
            .act-items tbody td, .act-items tfoot tr { display: grid; grid-template-columns: minmax(0, 2fr) minmax(0, 3fr); column-gap: 12px; text-align: left; }
            .act-items tbody td::before { content: attr(data-label); font-weight: bold; }
            .act-items tfoot td:first-child { text-align: left !important; }
            .act-card .act-signatures { margin-top: 18px !important; gap: 16px; }
            .act-signatures > div { width: 100%; text-align: left !important; }
        }
        @media print {
            .no-print { display: none !important; }
            .act-card { border: none; padding: 0; margin: 0; max-width: 100%; }
            body { background: #fff; }
        }
    </style>
</head>
<body>

<!-- Жоғарғы батырмалар мен 3 құжат арасында ауысу менюі -->
<div class="container text-center my-3 no-print act-actions">
    <div class="btn-group mb-3" role="group">
        <a href="act2.php?id=<?=$req['id']?>&type=agreement" class="btn btn-outline-primary <?=$type==='agreement'?'active':''?>">
            <i class="fa-solid fa-file-contract me-1"></i> 1. Жөндеуге келісім
        </a>
        <a href="act2.php?id=<?=$req['id']?>&type=payment" class="btn btn-outline-success <?=$type==='payment'?'active':''?>">
            <i class="fa-solid fa-receipt me-1"></i> 2. Төлемге шот
        </a>
        <a href="act2.php?id=<?=$req['id']?>&type=completion" class="btn btn-outline-dark <?=$type==='completion'?'active':''?>">
            <i class="fa-solid fa-file-signature me-1"></i> 3. Жөндеулі күйде алу актісі
        </a>
    </div>
    <div class="print-actions">
        <button onclick="window.print()" class="btn btn-primary fw-bold"><i class="fa-solid fa-print me-1"></i> Басып шығару / PDF жүктеу</button>
        <a href="javascript:history.back()" class="btn btn-secondary ms-2">Артқа қайту</a>
    </div>
</div>

<div class="act-card shadow-sm watermarked"><span class="paper-mark" aria-hidden="true">RepairPro</span>
    <div class="text-center mb-4">
        <h4 class="fw-bold text-uppercase"><?=$doc_title?> № <?=$req['id']?></h4>
        <p class="mb-0">Өтінім күні: <?=date('d.m.Y', strtotime($req['created_at']))?> ж.</p>
    </div>

    <table class="table table-bordered mb-4 act-parties">
        <tr>
            <td width="35%" class="fw-bold bg-light">Орындаушы (Сервис):</td>
            <td>RepairPro сервис орталығы</td>
        </tr>
        <tr>
            <td class="fw-bold bg-light">Жауапты шебер:</td>
            <td><?=htmlspecialchars($req['master_name'] ?? 'Тағайындалмаған')?> (Тел: <?=htmlspecialchars($req['master_phone'] ?? '-')?>)</td>
        </tr>
        <tr>
            <td class="fw-bold bg-light">Тапсырыс беруші (Клиент):</td>
            <td><?=htmlspecialchars($req['client_name'])?> (Тел: <?=htmlspecialchars($req['client_phone'] ?? '-')?>)</td>
        </tr>
    </table>

    <h6 class="fw-bold mb-2">Тапсырыс және құрылғы туралы ақпарат:</h6>
    <table class="table table-bordered text-center align-middle mb-4 act-items">
        <thead class="table-light">
            <tr>
                <th>№</th>
                <th>Құрылғы түрі</th>
                <th>Ақаулық сипаттамасы / Қызмет</th>
                <th>Мәртебесі</th>
                <th>Бағасы (₸)</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td data-label="№">1</td>
                <td data-label="Құрылғы түрі"><?=htmlspecialchars($req['device'] ?? $req['device_type'] ?? '', ENT_QUOTES, 'UTF-8')?></td>
                <td data-label="Ақаулық / қызмет"><?=htmlspecialchars($req['problem'] ?? $req['description'] ?? '', ENT_QUOTES, 'UTF-8')?></td>
                <td data-label="Мәртебесі"><?=htmlspecialchars($req['status'])?></td>
                <td data-label="Бағасы" class="fw-bold"><?=htmlspecialchars($amount, ENT_QUOTES, 'UTF-8')?></td>
            </tr>
        </tbody>
        <tfoot>
            <tr>
                <td colspan="4" class="text-end fw-bold">Жалпы сома</td>
                <td class="fw-bold text-success fs-5"><?=htmlspecialchars($amount, ENT_QUOTES, 'UTF-8')?></td>
            </tr>
        </tfoot>
    </table>

    <div class="mt-4 pt-2">
        <p class="fw-bold mb-1">Ескерту / Ережелер:</p>
        <p class="small text-muted"><?=$note_text?></p>
    </div>

    <div class="row mt-5 pt-4 act-signatures">
        <div class="col-6">
            <p class="mb-1"><strong>Орындаушы (Шебер):</strong></p>
            <p class="mb-0">Қолы: _______________ / <?=htmlspecialchars($req['master_name'] ?? '___________')?></p>
        </div>
        <div class="col-6 text-end">
            <p class="mb-1"><strong>Тапсырыс беруші (Клиент):</strong></p>
            <p class="mb-0">Қолы: _______________ / <?=htmlspecialchars($req['client_name'])?></p>
        </div>
    </div>
</div>

</body>
</html>
