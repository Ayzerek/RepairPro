<?php
declare(strict_types=1);
require_once __DIR__ . '/db2.php';
require_once __DIR__ . '/repair_service.php';
require_once __DIR__ . '/desktop_assets/payment_view.php';

if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
$viewer = rpRequireRoles($pdo, ['client']);
header('Cache-Control: private, no-store');
header('Referrer-Policy: same-origin');
$clientId = (int)$viewer['id'];
$_SESSION['rp_service_csrf'] ??= bin2hex(random_bytes(32));
$csrf = $_SESSION['rp_service_csrf'];

function rpText($value): string {
    return is_string($value) ? trim($value) : '';
}
function rpHtml($value): string {
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function rpTicket(int $id): string {
    return 'RP-' . str_pad((string)$id, 4, '0', STR_PAD_LEFT);
}
function rpIcon(string $name): string {
    return '<svg class="svc-icon" aria-hidden="true" focusable="false"><use href="desktop_assets/staff-icons.svg#' . rpHtml($name) . '"></use></svg>';
}
function rpStamp($value): string {
    return $value ? rpDate($value) . ' · ' . substr((string)$value,11,5) : '—';
}
function rpDate($value): string {
    $date = substr((string)$value, 0, 10);
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    return $d && $d->format('Y-m-d') === $date ? $d->format('d.m.Y') : 'Белгіленбеген';
}
function rpRedirect(int $id = 0): void {
    $route = $id ? '?id=' . $id : '?tab=requests';
    header('Location: client_service.php' . $route, true, 303);
    exit;
}
function rpPhoto(array $file): ?string {
    $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($error === UPLOAD_ERR_NO_FILE) { return null; }
    if ($error !== UPLOAD_ERR_OK || (int)($file['size'] ?? 0) > 5 * 1024 * 1024) {
        throw new RepairServiceError('Суретті жүктеу мүмкін болмады. Көлемі 5 МБ-тан аспауы керек.');
    }
    $tmp = rpText($file['tmp_name'] ?? '');
    if (!is_uploaded_file($tmp)) { throw new RepairServiceError('Файл қабылданбады.'); }
    $type = @getimagesize($tmp);
    $ext = [IMAGETYPE_JPEG=>'jpeg', IMAGETYPE_PNG=>'png', IMAGETYPE_GIF=>'gif', IMAGETYPE_WEBP=>'webp'][$type[2] ?? 0] ?? null;
    if (!$ext) { throw new RepairServiceError('JPEG, PNG, GIF немесе WebP суретін таңдаңыз.'); }
    $dir = __DIR__ . '/uploads';
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new RepairServiceError('Суретті сақтау мүмкін болмады.');
    }
    $path = 'uploads/device_' . bin2hex(random_bytes(16)) . '.' . $ext;
    if (!move_uploaded_file($tmp, __DIR__ . '/' . $path)) { throw new RepairServiceError('Суретті сақтау мүмкін болмады.'); }
    return $path;
}

$branches = [
    'power' => ['Қосылмайды', 'Қуат шамы қалай жанады?', ['Жанбайды', 'Жыпылықтайды', 'Тұрақты жанады', 'Белгісіз']],
    'charge' => ['Заряд алмайды', 'Басқа қуаттағышпен тексердіңіз бе?', ['Басқасымен заряд алады', 'Екеуімен де заряд алмайды', 'Тексермедім']],
    'screen' => ['Экран ақауы', 'Экранда не көрінеді?', ['Экран қара', 'Жолақтар бар', 'Кескін бар, сенсор істемейді', 'Басқа белгі']],
    'software' => ['Жүйе немесе бағдарлама', 'Қате қашан шығады?', ['Жүйе жүктелгенде', 'Бағдарлама ашылғанда', 'Жұмыс кезінде', 'Белгісіз']],
    'other' => ['Басқа ақау', 'Ақау қаншалықты жиі байқалады?', ['Әр қолданғанда', 'Кейде', 'Бір рет', 'Белгісіз']],
];
$today = (string)$pdo->query('SELECT CURRENT_DATE')->fetchColumn();
$id = max(0, (int)($_GET['id'] ?? 0));
$tab = rpText($_GET['tab'] ?? '');
$view = $id ? ($tab === 'change' ? 'change' : 'ticket') : ($tab === 'requests' ? 'requests' : 'new');
$error = '';
$post = $_SERVER['REQUEST_METHOD'] === 'POST';

if (isset($_GET['tracking'])) {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $state = courierClientState($pdo,$clientId,$id);
        echo json_encode(['sharing'=>$state['sharing'],'courier_status'=>$state['courier_status'],'location'=>$state['location']],
            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    } catch (RepairServiceError $e) {
        http_response_code($e->getCode() ?: 404);
        echo json_encode(['error'=>$e->getMessage()],JSON_UNESCAPED_UNICODE);
    }
    exit;
}
if (isset($_GET['slots'])) {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $slots = repairSlots($pdo, rpText($_GET['date'] ?? ''), $id ?: null, $clientId);
        echo json_encode(['slots' => array_values($slots)], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    } catch (RepairServiceError $e) {
        http_response_code(422);
        echo json_encode(['error'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}
$item = $id ? repairClientRequest($pdo, $clientId, $id) : null;
if ($id && !$item) { http_response_code(404); $view = 'missing'; }
if ($item && $view === 'change' && empty($item['can_edit'])) { $view = 'ticket'; }
$draft = [
    'device' => $item['device'] ?? '', 'problem' => $item['problem'] ?? '',
    'bring_date' => substr((string)($item['bring_date'] ?? $today), 0, 10) ?: $today,
    'slot_time' => $item['slot_time'] ?? '', 'delivery_method' => $item['delivery_method'] ?? 'dropoff',
    'courier_address' => $item['courier_address'] ?? '', 'courier_phone' => $item['courier_phone'] ?? '',
    'courier_note' => $item['courier_note'] ?? '', 'category' => '', 'started' => '', 'tried' => '',
    'claim_problem'=>'',
];
$answers = [];
if (!$post && $view === 'new' && ($_GET['delivery'] ?? '') === 'courier') {
    $draft['delivery_method'] = 'courier';
}
if ($post) {
    if (!hash_equals($csrf, rpText($_POST['csrf'] ?? ''))) {
        http_response_code(403); exit('Сессия тексерілмеді. Бетті жаңартыңыз.');
    }
    foreach (array_keys($draft) as $key) {
        if (isset($_POST[$key])) { $draft[$key] = rpText($_POST[$key]); }
    }
    if (is_array($_POST['answers'] ?? null)) { $answers = array_map('rpText', $_POST['answers']); }
    $action = rpText($_POST['action'] ?? '');
    $photo = null;
    try {
        if ($action === 'create' && !$id) {
            $branch = $branches[$draft['category']] ?? null;
            $answer = $answers[$draft['category']] ?? '';
            if (!$branch || !in_array($answer, $branch[2], true)) {
                throw new RepairServiceError('Ақау түрін таңдап, соған қатысты сұраққа жауап беріңіз.');
            }
            $photo = rpPhoto(is_array($_FILES['image'] ?? null) ? $_FILES['image'] : []);
            $fields = $draft;
            $fields['questionnaire'] = ['symptom'=>$branch[0] . '. ' . $branch[1] . ' ' . $answer,
                'started'=>$draft['started'], 'tried'=>$draft['tried']];
            if ($fields['problem'] === '') {
                $parts = [$fields['questionnaire']['symptom']];
                if ($draft['started'] !== '') { $parts[] = 'Басталуы: ' . $draft['started']; }
                if ($draft['tried'] !== '') { $parts[] = 'Жасалған әрекет: ' . $draft['tried']; }
                $fields['problem'] = implode("\n", $parts);
            }
            $fields['image_path'] = $photo;
            $newId = repairCreate($pdo, $clientId, $fields);
            $photo = null;
            $_SESSION['rp_service_flash'] = 'Өтінім тіркелді. Орталық иесі ақауды қарап, жөндеу бағасын қояды.';
            rpRedirect($newId);
        } elseif ($action === 'change' && $item && $view === 'change') {
            $fields = $draft;
            $fields['device'] = $item['device']; $fields['problem'] = $item['problem'];
            $fields['questionnaire'] = $item['questionnaire'] ?? [];
            repairUpdate($pdo, $clientId, $id, $fields);
            $_SESSION['rp_service_flash'] = 'Қабылдау деректері жаңартылды.';
            rpRedirect($id);
        } elseif ($action === 'claim' && $item && $view === 'ticket') {
            $claimId = repairClaim($pdo, $clientId, $id, $draft['claim_problem']);
            $_SESSION['rp_service_flash'] = 'Кепілдік бойынша қайталама өтінім тіркелді.';
            rpRedirect($claimId);
        } elseif ($action !== 'slots') {
            throw new RepairServiceError('Әрекет қолжетімсіз.');
        }
    } catch (RepairServiceError $e) {
        $error = $e->getMessage();
    } finally {
        if ($photo !== null && is_file(__DIR__ . '/' . $photo)) { unlink(__DIR__ . '/' . $photo); }
    }
}
$slots = [];
if ($view === 'new' || $view === 'change') {
    try {
        $slots = repairSlots($pdo, $draft['bring_date'], $id ?: null, $clientId);
        if (!$slots && !$post && $view === 'new') {
            $cursor = new DateTimeImmutable($today, new DateTimeZone('Asia/Almaty'));
            for ($i = 0; $i < 7 && !$slots; $i++) {
                $cursor = $cursor->modify('+1 day');
                $date = $cursor->format('Y-m-d');
                $slots = repairSlots($pdo, $date, null, $clientId);
                if ($slots) { $draft['bring_date'] = $date; }
            }
        }
    }
    catch (RepairServiceError $e) { $error = $error ?: $e->getMessage(); }
}
$requests = $view === 'requests' ? repairClientRequests($pdo, $clientId) : [];
$flash = rpText($_SESSION['rp_service_flash'] ?? '');
unset($_SESSION['rp_service_flash']);
$titles = ['new'=>'Жөндеуге жазылу','change'=>'Қабылдауды өзгерту','ticket'=>'Қабылдау талоны','requests'=>'Менің өтінімдерім','missing'=>'Өтінім табылмады'];
$courierLabels = ['requested'=>'Сұраныс берілді','assigned'=>'Курьер тағайындалды','picked_up'=>'Құрылғы алынды','delivered'=>'Сервиске жеткізілді'];
$tracking = $view==='ticket' && $item['delivery_method']==='courier' ? courierClientState($pdo,$clientId,$id) : null;
$eventLabels = $courierLabels + ['received'=>'Сервис құрылғыны қабылдады','cancelled'=>'Курьерден бас тартылды',
    'sharing_started'=>'Курьер орналасқан жерін бөлісе бастады','sharing_stopped'=>'Орналасқан жерді бөлісу тоқтатылды',
    'invite_issued'=>'Курьерге сілтеме берілді','invite_revoked'=>'Курьер сілтемесі жабылды',
    'pickup_reopened'=>'Құрылғыны алып кету қайта ашылды'];
?>
<!doctype html>
<html lang="kk">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= rpHtml($titles[$view]) ?> · RepairPro</title>
<link rel="stylesheet" href="desktop_assets/theme.css">
<link rel="stylesheet" href="service_assets/client.css">
<?php if ($tracking): require_once __DIR__.'/desktop_assets/map_include.php'; endif; ?>
<script defer src="service_assets/qrcodegen-1.8.0.js"></script>
<script defer src="service_assets/client.js"></script>
</head>
<body>
<a class="skip" href="#content">Мазмұнға өту</a>
<header class="mast"><div class="wrap bar"><a class="rp-wordmark brand" href="client2.php"><span class="rp-symbol" aria-hidden="true"></span>RepairPro</a><span class="account"><?= rpIcon('user') ?><?= rpHtml($_SESSION['full_name'] ?? 'Клиент') ?></span></div></header>
<main class="wrap" id="content">
<nav class="crumb" aria-label="Навигация"><a href="client2.php">Клиент кабинеті</a><span aria-hidden="true">›</span><span><?= rpHtml($titles[$view]) ?></span></nav>
<div class="heading"><h1><?= rpHtml($titles[$view]) ?></h1>
<?php if ($view === 'new'): ?><a class="btn ghost" href="?tab=requests"><?= rpIcon('orders') ?>Менің өтінімдерім</a><?php else: ?><a class="btn ghost" href="client_service.php"><?= rpIcon('schedule') ?>Жаңа өтінім</a><?php endif; ?></div>
<?php if ($error): ?><p role="alert" class="notice error"><?= rpHtml($error) ?></p><?php endif; ?>
<?php if ($flash): ?><p role="status" class="notice ok"><?= rpHtml($flash) ?></p><?php endif; ?>
<?php if ($view === 'new' || $view === 'change'): ?>
<form id="booking" method="post" enctype="multipart/form-data" class="bookgrid">
<input type="hidden" name="csrf" value="<?= rpHtml($csrf) ?>">
<?php if ($view === 'new'): ?>
<div class="form-column"><section class="card device"><h2 class="section-title"><span class="title-icon"><?= rpIcon('inventory') ?></span>Құрылғы және ақау</h2>
<label>Құрылғы атауы мен моделі<input name="device" required minlength="2" maxlength="150" placeholder="Мысалы, Lenovo ThinkPad T14" value="<?= rpHtml($draft['device']) ?>"></label>
<label>Қосымша сипаттама <small>Міндетті емес</small><textarea name="problem" minlength="5" maxlength="1000" rows="3" placeholder="Қандай мәселе туындады?"><?= rpHtml($draft['problem']) ?></textarea></label>
<label>Құрылғының суреті <small>Міндетті емес · 5 МБ дейін</small><input name="image" type="file" accept="image/jpeg,image/png,image/webp,image/gif"></label>
</section><section class="card diagnosis"><h2 class="section-title"><span class="title-icon"><?= rpIcon('masters') ?></span>Алдын ала диагностика</h2>
<label>Ақау түрі<select name="category" id="category" required><option value="">Түрін таңдаңыз</option>
<?php foreach ($branches as $key=>$branch): ?><option value="<?= $key ?>" <?= $draft['category'] === $key ? 'selected' : '' ?>><?= rpHtml($branch[0]) ?></option><?php endforeach; ?>
</select></label>
<?php foreach ($branches as $key=>$branch): ?>
<label class="followup" data-branch="<?= $key ?>"><?= rpHtml($branch[1]) ?><select name="answers[<?= $key ?>]"><option value="">Жауапты таңдаңыз</option>
<?php foreach ($branch[2] as $answer): ?><option <?= ($answers[$key] ?? '') === $answer ? 'selected' : '' ?>><?= rpHtml($answer) ?></option><?php endforeach; ?></select></label>
<?php endforeach; ?>
<label>Ақау қашан басталды?<input name="started" list="when-options" maxlength="200" placeholder="Мысалы, кеше жаңартудан кейін" value="<?= rpHtml($draft['started']) ?>"></label>
<label>Не істеп көрдіңіз?<input name="tried" list="tried-options" maxlength="200" placeholder="Мысалы, құрылғыны қайта қостым" value="<?= rpHtml($draft['tried']) ?>"></label>
<datalist id="when-options"><option>Бүгін</option><option>Кеше</option><option>Соңғы аптада</option><option>Бір айдан бұрын</option></datalist>
<datalist id="tried-options"><option>Қайта қостым</option><option>Қуат көзін тексердім</option><option>Ештеңе істемедім</option></datalist>
<div id="compiled-preview" hidden><strong>Шеберге жіберілетін сипаттама</strong><p id="compiled-text" class="pre"></p></div>
</section></div>
<?php else: ?><section class="card device compact"><p class="eyebrow"><?= rpTicket($id) ?></p><h2><?= rpHtml($item['device']) ?></h2><p class="muted"><?= rpHtml($item['problem']) ?></p><a href="?id=<?= $id ?>">Талонға қайту</a></section><?php endif; ?>
<section class="card appointment"><h2 class="section-title"><span class="title-icon"><?= rpIcon('schedule') ?></span>Құрылғыны тапсыру</h2>
<fieldset class="choicegroup"><legend>Тапсыру тәсілі</legend><div class="methods">
<label><input type="radio" name="delivery_method" value="dropoff" <?= $draft['delivery_method'] !== 'courier' ? 'checked' : '' ?>><?= rpIcon('intake') ?><span>Сервиске әкелемін</span></label>
<label><input type="radio" name="delivery_method" value="courier" <?= $draft['delivery_method'] === 'courier' ? 'checked' : '' ?>><?= rpIcon('courier') ?><span>Курьер шақырамын</span></label></div></fieldset>
<div id="courier-fields"><label>Алып кету мекенжайы<input name="courier_address" maxlength="250" value="<?= rpHtml($draft['courier_address']) ?>"></label>
<label>Байланыс телефоны<input name="courier_phone" type="tel" maxlength="30" value="<?= rpHtml($draft['courier_phone']) ?>"></label>
<label>Курьерге ескертпе <small>Міндетті емес</small><input name="courier_note" maxlength="200" value="<?= rpHtml($draft['courier_note']) ?>"></label></div>
<label>Қабылдау күні<input id="booking-date" name="bring_date" type="date" required min="<?= rpHtml(min($today, $view === 'change' ? $draft['bring_date'] : $today)) ?>" value="<?= rpHtml($draft['bring_date']) ?>"></label>
<noscript><button class="btn ghost" name="action" value="slots" formnovalidate>Осы күннің уақыттарын көрсету</button></noscript>
<fieldset class="choicegroup"><legend>Бос уақыттар</legend>
<div id="slots" class="slots" data-request="<?= $id ?>" aria-live="polite">
<?php foreach ($slots as $time): ?><label class="slot"><input name="slot_time" type="radio" required value="<?= rpHtml($time) ?>" <?= $draft['slot_time'] === $time ? 'checked' : '' ?>><span><?= rpHtml($time) ?></span></label><?php endforeach; ?>
<?php if (!$slots): ?><p class="muted">Бұл күнге бос уақыт жоқ. Басқа күнді таңдаңыз.</p><?php endif; ?>
</div></fieldset>
<button class="btn primary wide" id="save-booking" type="submit" name="action" value="<?= $view==='new'?'create':'change' ?>" <?= !$slots?'disabled':'' ?>><?= $view === 'new' ? 'Жазылуды растау' : 'Өзгерісті сақтау' ?></button>
</section>
</form>
<?php elseif ($view === 'requests'): ?>
<section class="card list">
<?php if (!$requests): ?><h2>Әзірге өтінім жоқ</h2><p class="muted">Сервиске қабылдау уақытын «Жаңа өтінім» арқылы таңдаңыз.</p><?php endif; ?>
<?php foreach ($requests as $r): ?><a class="requestrow" href="?id=<?= (int)$r['id'] ?>"><span class="list-icon"><?= rpIcon($r['delivery_method']==='courier'?'courier':'orders') ?></span><div class="list-device"><small><?= rpTicket((int)$r['id']) ?></small><strong><?= rpHtml($r['device']) ?></strong><span><?= rpHtml(rpPayOrderPrice($r)) ?></span></div><span class="list-date"><?= rpHtml(rpDate($r['bring_date'])) ?> <?= rpHtml($r['slot_time'] ?? '') ?></span><span class="badge"><?= rpHtml(!empty($r['payment_required']) ? rpPayOrderLabel($r) : $r['status']) ?></span><span class="list-arrow" aria-hidden="true"><?= rpIcon('arrow') ?></span></a><?php endforeach; ?>
</section>
<?php elseif ($view === 'ticket'): ?>
<div class="ticketgrid"><div>
<section class="card ticket-main"><div class="ticketline"><p class="eyebrow"><?= rpTicket($id) ?></p><span class="badge"><?= rpHtml($item['status']) ?></span></div>
<h2 class="device-name"><?= rpHtml($item['device']) ?></h2><p class="pre"><?= rpHtml($item['problem']) ?></p>
<?php $image = $item['image_path'] ?? ''; if (is_string($image) && preg_match('~^uploads/([\p{L}\p{N}_. -]+\.(?:jpe?g|png|gif|webp))$~iuD', $image, $photoMatch)): ?>
<a href="uploads/<?= rawurlencode($photoMatch[1]) ?>"><img class="device-photo" src="uploads/<?= rawurlencode($photoMatch[1]) ?>" alt="Өтінімге тіркелген құрылғының суреті" loading="lazy"></a>
<?php endif; ?>
<dl><dt>Жөндеу бағасы</dt><dd><?= rpHtml(rpPayOrderPrice($item)) ?></dd>
<?php if (!rpPayNeedsPrice($item)): ?><dt>Тапсырыс күйі</dt><dd><?= rpHtml(rpPayOrderLabel($item)) ?></dd><?php endif; ?>
<dt>Тапсыру тәсілі</dt><dd><?= $item['delivery_method']==='courier'?'Курьер арқылы':'Сервиске әкелу' ?></dd>
<dt>Қабылдау күні мен уақыты</dt><dd><?= rpHtml(rpDate($item['bring_date'])) ?> <?= rpHtml($item['slot_time'] ?? '') ?></dd>
<?php if (!empty($item['received_at'])): ?><dt>Сервис қабылдады</dt><dd><?= rpHtml($item['received_at']) ?></dd><?php endif; ?>
<?php if ($item['delivery_method']==='courier'): ?><dt>Курьердің күйі</dt><dd><?= rpHtml($courierLabels[$item['courier_status'] ?? ''] ?? 'Сұраныс берілді') ?></dd><dt>Мекенжай</dt><dd><?= rpHtml($item['courier_address']) ?></dd><dt>Телефон</dt><dd><?= rpHtml($item['courier_phone']) ?></dd><?php if ($item['courier_note']): ?><dt>Ескертпе</dt><dd><?= rpHtml($item['courier_note']) ?></dd><?php endif; endif; ?></dl>
<div class="actions"><a class="btn ghost" href="payment.php?id=<?= $id ?>">Жөндеу төлемі</a><?php if (!empty($item['can_edit'])): ?><a class="btn ghost" href="?id=<?= $id ?>&amp;tab=change"><?= rpIcon('schedule') ?>Қабылдауды өзгерту</a><?php endif; ?>
<?php if (!empty($item['received_at'])): ?><a class="btn ghost" href="service_document.php?id=<?= $id ?>&amp;type=intake"><?= rpIcon('reports') ?>Қабылдау актісі</a><?php endif; ?></div>
</section>
<?php if ($tracking): ?><section class="card tracking"><h2 class="section-title"><span class="title-icon"><?= rpIcon('courier') ?></span>Курьерді бақылау</h2>
<?php if ($tracking['pickup_code']!==null): ?><div class="handoff"><div><strong>Тапсыру коды</strong><p>Құрылғыны бергенде курьерге айтыңыз.</p></div><span aria-label="<?= rpHtml(implode(' ',str_split($tracking['pickup_code']))) ?>"><?= rpHtml($tracking['pickup_code']) ?></span></div><?php endif; ?>
<div class="rp-courier-map" data-rp-map data-lat="<?= rpHtml($tracking['location']['lat'] ?? '') ?>" data-lon="<?= rpHtml($tracking['location']['lon'] ?? '') ?>" data-accuracy="<?= rpHtml($tracking['location']['accuracy'] ?? '') ?>" data-map-url="client_service.php?tracking=1&amp;id=<?= $id ?>"></div>
<?php if ($tracking['events']): ?><details class="history"><summary>Жеткізу тарихы</summary><ol><?php foreach($tracking['events'] as $event): ?>
<li><span><?= rpHtml($eventLabels[$event['event']] ?? 'Күй жаңартылды') ?></span><time datetime="<?= rpHtml(str_replace(' ','T',$event['at'])) ?>"><?= rpHtml(rpStamp($event['at'])) ?></time></li>
<?php endforeach; ?></ol></details><?php endif; ?></section><?php endif; ?>
<?php $q = $item['questionnaire'] ?? []; if (array_filter($q)): ?><section class="card"><h2>Диагностика жауаптары</h2><dl>
<?php foreach (['symptom'=>'Белгісі','started'=>'Қашан басталды','tried'=>'Жасалған әрекет'] as $k=>$label): if (!empty($q[$k])): ?><dt><?= rpHtml($label) ?></dt><dd><?= rpHtml($q[$k]) ?></dd><?php endif; endforeach; ?></dl></section><?php endif; ?>
<section class="card warranty"><h2 class="section-title"><span class="title-icon"><?= rpIcon('warranty') ?></span>Кепілдік</h2>
<?php if (!empty($item['warranty_parent_id'])): ?><p>Бастапқы жөндеу <a href="?id=<?= (int)$item['warranty_parent_id'] ?>"><?= rpTicket((int)$item['warranty_parent_id']) ?></a></p><?php endif; ?>
<?php if (!empty($item['warranty_until'])): ?>
<dl><dt>Жарамды мерзімі</dt><dd><?= rpHtml(rpDate($item['warranty_until'])) ?> дейін</dd>
<?php if (!empty($item['warranty_part'])): ?><dt>Бөлшек немесе жұмыс</dt><dd><?= rpHtml($item['warranty_part']) ?></dd><?php endif; ?>
<dt>Шарттары</dt><dd class="pre"><?= rpHtml($item['warranty_terms'] ?? '') ?></dd></dl>
<p><a class="btn ghost" href="service_document.php?id=<?= $id ?>&amp;type=warranty"><?= rpIcon('reports') ?>Кепілдік талоны</a></p>
<?php if (!empty($item['warranty_claim_id'])): ?><a href="?id=<?= (int)$item['warranty_claim_id'] ?>">Соңғы кепілдік өтінімі <?= rpTicket((int)$item['warranty_claim_id']) ?></a> <span class="muted">(барлығы <?= (int)$item['warranty_claim_count'] ?>)</span><?php endif; ?>
<?php if (!empty($item['can_claim'])): ?><form method="post"><input type="hidden" name="csrf" value="<?= rpHtml($csrf) ?>">
<label>Қайталанған ақау<textarea name="claim_problem" required minlength="5" maxlength="1000" rows="2"><?= rpHtml($draft['claim_problem']) ?></textarea></label>
<button class="btn primary" name="action" value="claim">Кепілдік бойынша өтінім беру</button></form>
<?php elseif ($item['warranty_until'] < $today): ?><p class="muted">Кепілдік мерзімі аяқталды.</p><?php elseif (!empty($item['warranty_active_claim_count'])): ?><p class="muted">Алдыңғы кепілдік өтінімі қаралуда.</p><?php else: ?><p class="muted">Осы өтінім бойынша кепілдік сұранысы қазір қолжетімсіз.</p><?php endif; ?>
<?php else: ?><p class="muted">Бұл жөндеуге кепілдік әлі берілген жоқ.</p><?php endif; ?>
</section></div>
<aside class="card checkin"><h2>Қабылдау QR-коды</h2><p class="muted">Құрылғыны тапсырғанда қызметкерге осы кодты көрсетіңіз.</p>
<?php if (preg_match('/^[a-f0-9]{64}$/D', (string)($item['qr_token'] ?? ''))): $token = 'RP1:' . $item['qr_token']; ?>
<div class="qr-sheet"><canvas id="ticket-qr" aria-label="Қабылдау талонының QR-коды" role="img" hidden></canvas><strong><?= rpTicket($id) ?></strong></div>
<label>Қолмен енгізу коды<textarea id="qr-value" class="token" rows="2" readonly spellcheck="false"><?= rpHtml($token) ?></textarea></label><div class="actions"><button type="button" class="btn ghost" id="copy-qr" hidden>Кодты көшіру</button><button type="button" class="btn primary" id="print-qr" hidden><?= rpIcon('print') ?>Басып шығару</button></div>
<?php else: ?><p role="status">Талон кодын ашу үшін бетті жаңартыңыз.</p><?php endif; ?>
</aside></div><a href="?tab=requests">← Менің өтінімдерім</a>
<?php else: ?><p class="notice">Өтінім қолжетімсіз. <a href="?tab=requests">Өтінімдеріме өту</a></p><?php endif; ?>
</main></body></html>
