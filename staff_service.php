<?php
declare(strict_types=1);

require_once __DIR__ . '/db2.php';
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
require_once __DIR__ . '/repair_service.php';
header('Cache-Control: private, no-store, max-age=0');
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['tracking'] ?? '') === '1') {
    $viewer = rpWebUser($pdo);
    if (!$viewer || !in_array($viewer['role'], ['admin','master'], true)) {
        http_response_code($viewer ? 403 : 401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error'=>'Курьер деректеріне рұқсат жоқ.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
} else {
    $viewer = rpRequireRoles($pdo, ['admin','master']);
}
$role = $viewer['role'];
$staffId = (int)$viewer['id'];
require_once __DIR__ . '/courier_tracking.php';
require_once __DIR__ . '/desktop_assets/staff_shell.php';
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');

function e($value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function field(array $data, string $name): string {
    return isset($data[$name]) && is_string($data[$name]) ? trim($data[$name]) : '';
}
function serviceLink(array $query): string {
    return 'staff_service.php?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
}
function ticketNumber(int $id): string {
    return 'RP-' . str_pad((string)$id, 4, '0', STR_PAD_LEFT);
}
function ticketLink(int $id): string {
    return serviceLink(['view' => 'orders', 'id' => $id]);
}
function serviceRedirect(array $query): void {
    header('Location: ' . serviceLink($query), true, 303);
    exit;
}
function ticketToken(string $value): string {
    if (preg_match('/\A(?:RP1:)?([a-f0-9]{64})\z/', $value, $m)) return $m[1];
    $url = parse_url($value);
    if (is_array($url) && basename($url['path'] ?? '') === 'staff_service.php' &&
        !isset($url['fragment']) && preg_match('/\Atoken=([a-f0-9]{64})\z/', $url['query'] ?? '', $m)) {
        return $m[1];
    }
    return '';
}
function serviceFail(string $message, int $status = 422): void {
    throw new RepairServiceError($message, $status);
}
function openScannedRequest(PDO $pdo, int $staffId, string $role, string $code): void {
    $token = ticketToken($code);
    if ($token === '') serviceFail('RepairPro өтінімінің толық QR-кодын енгізіңіз.');
    $found = repairStaffLookup($pdo, $staffId, $role, $token);
    if (!$found) serviceFail('Өтінім табылмады немесе оған кіруге рұқсат жоқ.', 404);
    $_SESSION['service_scan'] = ['token' => $token, 'id' => (int)$found['id'], 'staff' => $staffId, 'role' => $role, 'time' => time()];
    serviceRedirect(['view' => 'intake', 'id' => $found['id']]);
}
function scanned(int $id, int $staffId, string $role): bool {
    $scan = $_SESSION['service_scan'] ?? [];
    return ($scan['id'] ?? 0) === $id && ($scan['staff'] ?? 0) === $staffId &&
        ($scan['role'] ?? '') === $role && (int)($scan['time'] ?? 0) >= time() - 900;
}
function hiddenFields(string $csrf, string $action, int $id): void { ?>
  <input type="hidden" name="csrf_token" value="<?=e($csrf)?>">
  <input type="hidden" name="action" value="<?=e($action)?>">
  <input type="hidden" name="id" value="<?=$id?>">
<?php }
function fact(string $title, $value): void {
    if ($value === null || $value === '') return;
    echo '<dt>' . e($title) . '</dt><dd>' . e($value) . '</dd>';
}
function listTable(array $rows, string $view, array $courierStates): void {
    if (!$rows) {
        echo '<p class="empty">Көрсетілетін өтінім жоқ.</p>';
        return;
    } ?>
    <div class="scroll"><table><caption>Қызметкерге қолжетімді өтінімдер</caption>
    <thead><tr><th>Өтінім</th><th>Клиент</th><th><?= $view === 'courier' ? 'Мекенжай' : 'Келу уақыты' ?></th><th><?= $view === 'warranty' ? 'Кепілдік' : 'Күйі' ?></th></tr></thead><tbody>
    <?php foreach ($rows as $r):
        $id = (int)$r['id']; $day = substr((string)($r['bring_date'] ?? ''), 0, 10);
        $when = trim($day . ' ' . ($r['slot_time'] ?? '')); ?>
      <tr><td><a href="<?=e(serviceLink(['view'=>$view,'id'=>$id]))?>"><?=e(ticketNumber($id))?> · <?=e($r['device'])?></a></td>
      <td><?=e($r['client_name'])?></td>
      <td><?=e($view === 'courier' ? ($r['courier_address'] ?? '—') : ($when ?: '—'))?></td>
      <td><?php if ($view === 'courier'): ?><?=e($courierStates[$r['courier_status'] ?? ''] ?? '—')?>
      <?php elseif ($view === 'warranty' && !empty($r['warranty_parent_id'])): ?>Қайта жүгіну <small><?=e(ticketNumber((int)$r['warranty_parent_id']))?></small>
      <?php elseif ($view === 'warranty'): ?><?=e($r['warranty_until'] ?: 'Кепілдік берілмеген')?>
      <?php else: ?><?=e($r['status'])?><?php endif ?></td></tr>
    <?php endforeach ?></tbody></table></div>
<?php }

$tabs = ['schedule'=>'Қабылдау кестесі','courier'=>'Курьер кезегі','intake'=>'QR қабылдау','warranty'=>'Кепілдік','orders'=>'Өтінімдер'];
$courierStates = ['requested'=>'Курьер сұралды','assigned'=>'Курьер тағайындалды','picked_up'=>'Құрылғы алынды','delivered'=>'Сервиске жеткізілді'];
$nextStates = ['requested'=>'assigned','picked_up'=>'delivered'];
$courierActions = ['assigned'=>'Курьерді тағайындау','delivered'=>'Сервиске жеткізілгенін белгілеу'];
$view = field($_GET, 'view');
if (!isset($tabs[$view])) $view = 'schedule';
$source = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;
$id = filter_var($source['id'] ?? 0, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) ?: 0;
$csrf = $_SESSION['csrf_token'] ??= bin2hex(random_bytes(32));
$today = (new DateTimeImmutable('today', new DateTimeZone('Asia/Almaty')))->format('Y-m-d');
$day = field($_GET, 'day') ?: $today;
$active = null; $courier = null; $rows = []; $free = []; $error = '';
$trackingRequest = $_SERVER['REQUEST_METHOD'] === 'GET' && field($_GET, 'tracking') === '1';
$notice = $_SESSION['service_notice'] ?? '';
unset($_SESSION['service_notice']);

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals($csrf, field($_POST, 'csrf_token'))) serviceFail('Сессия жаңарды. Бетті қайта ашып көріңіз.', 403);
        $action = field($_POST, 'action');
        if ($action === 'lookup') {
            $view = 'intake';
            openScannedRequest($pdo, $staffId, $role, field($_POST, 'code'));
        }
        if (!$id) serviceFail('Өтінім нөмірін тексеріңіз.');
        switch ($action) {
            case 'receive':
                if (!scanned($id, $staffId, $role)) serviceFail('Қабылдауды растау үшін QR-кодты қайта оқытыңыз.', 409);
                repairStaffReceive($pdo, $staffId, $role, $_SESSION['service_scan']['token']);
                unset($_SESSION['service_scan']);
                $message = 'Құрылғы қабылданды.';
                break;
            case 'courier':
                $next = field($_POST, 'next');
                if (!in_array($next, $nextStates, true)) serviceFail('Құрылғыны алу үшін курьер клиенттің кодын енгізуі керек.', 409);
                if ($next === 'delivered') courierStaffState($pdo, $staffId, $role, $id);
                repairStaffCourier($pdo, $staffId, $role, $id, $next);
                $message = 'Курьердің күйі жаңартылды.';
                break;
            case 'invite':
                courierStaffInvite($pdo, $staffId, $role, $id);
                $message = 'Курьердің жеке сілтемесі жасалды.';
                break;
            case 'revoke_invite':
                courierStaffRevoke($pdo, $staffId, $role, $id);
                $message = 'Курьер сілтемесінің күші жойылды.';
                break;
            case 'warranty':
                repairStaffWarranty($pdo, $staffId, $role, $id, field($_POST, 'until'), field($_POST, 'terms'), field($_POST, 'part'));
                $message = 'Кепілдік сақталды.';
                break;
            default:
                serviceFail('Әрекет танылмады.');
        }
        $_SESSION['service_notice'] = $message;
        serviceRedirect(['view'=>$view,'id'=>$id]);
    }
    if ($trackingRequest) {
        if (!$id) serviceFail('Өтінім нөмірін тексеріңіз.');
        $state = courierStaffState($pdo, $staffId, $role, $id);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['location'=>$state['location'],'sharing'=>$state['sharing'],'courier_status'=>$state['courier_status']], JSON_THROW_ON_ERROR);
        exit;
    }
    if (isset($_GET['token'])) {
        $view = 'intake';
        openScannedRequest($pdo, $staffId, $role, field($_GET, 'token'));
    }
    if ($id) {
        $active = repairStaffRequest($pdo, $staffId, $role, $id);
        if (!$active) serviceFail('Өтінім табылмады немесе оған кіруге рұқсат жоқ.', 404);
        if ($active['delivery_method'] === 'courier' && ($role === 'admin' || (int)$active['master_id'] === $staffId)) {
            $courier = courierStaffState($pdo, $staffId, $role, $id);
        }
    } elseif ($view === 'schedule') {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $day);
        if (!$parsed || $parsed->format('Y-m-d') !== $day) serviceFail('Күнді дұрыс таңдаңыз.');
        $rows = repairStaffRequests($pdo, $staffId, $role, $day);
        $free = $day >= $today ? repairSlots($pdo, $day) : [];
    } elseif ($view !== 'intake') {
        $rows = repairStaffRequests($pdo, $staffId, $role);
        if ($view === 'courier') $rows = array_filter($rows, static fn($r) => $r['delivery_method'] === 'courier');
        if ($view === 'warranty') {
            $parent = filter_var($_GET['parent'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
            $rows = $parent ? array_filter($rows, static fn($r) => (int)$r['warranty_parent_id'] === $parent)
                : array_filter($rows, static fn($r) => $r['is_finished'] || !empty($r['warranty_parent_id']) || !empty($r['warranty_until']));
        }
    }
} catch (RepairServiceError $e) {
    $status = (int)$e->getCode();
    http_response_code($status >= 400 && $status <= 599 ? $status : 400);
    $error = $e->getMessage();
} catch (Throwable $e) {
    http_response_code(500);
    $error = 'Сервис деректерін ашу мүмкін болмады. Бетті жаңартып көріңіз.';
}
if ($trackingRequest) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error'=>$error], JSON_UNESCAPED_UNICODE);
    exit;
}
$home = $role === 'admin' ? 'admin2.php' : 'master2.php';
$roleLabel = $role === 'admin' ? 'Әкімші кабинеті' : 'Шебер кабинеті';
$navItems = [];
foreach ($tabs as $key=>$title) $navItems[] = [$key, $title, serviceLink(['view'=>$key]), $key];
if ($role === 'master') $navItems[] = ['documents','Құжаттар','master_documents.php','reports'];
?>
<!doctype html><html lang="kk"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?=e($active ? ticketNumber($id) : $tabs[$view])?> · RepairPro</title><link rel="stylesheet" href="desktop_assets/theme.css"><link rel="stylesheet" href="desktop_assets/admin.css"><link rel="stylesheet" href="staff_assets/service.css?v=2"><script defer src="desktop_assets/staff-nav.js"></script><script defer src="desktop_assets/session-history.js"></script>
<?php if ($courier !== null && in_array($courier['courier_status'], ['assigned','picked_up'], true)): require __DIR__.'/desktop_assets/map_include.php'; endif ?>
<?php if ($view === 'intake' && !$active): ?><script defer src="staff_assets/jsqr/jsQR-1.4.0.js"></script><script defer src="staff_assets/scanner.js?v=2"></script><?php endif ?>
</head><body class="staff-app"><div class="staff-layout">
<?php rpStaffSidebar(['Сервис орталығы'=>$navItems], $view, $home, $roleLabel, $home, 'Кабинетке оралу'); ?>
<main class="staff-main service-main"><div class="staff-crumb"><span><a href="<?=e($home)?>">RepairPro</a> <i>/</i> Сервис орталығы</span></div>
<header class="staff-title"><h1><?=e($active ? ticketNumber($id) : $tabs[$view])?></h1>
<?php if (!$active && $role === 'admin'):
    $reportQuery = ['section' => $view === 'orders' ? 'service_orders' : $view];
    if ($view === 'schedule') $reportQuery['day'] = $day;
    if ($view === 'warranty' && !empty($parent)) $reportQuery['parent'] = $parent;
?><a class="text-link" href="admin_report.php?<?=e(http_build_query($reportQuery))?>"><?=rpStaffIcon('print')?> Бөлім есебі</a><?php endif ?>
<?php if ($active): ?><a class="text-link" href="<?=e(serviceLink(['view'=>$view]))?>"><?=rpStaffIcon('back')?> <?=e($tabs[$view])?></a><?php endif ?></header>
    <?php if ($notice): ?><p class="notice" role="status"><?=e($notice)?></p><?php endif ?>
<?php if ($error): ?><p class="notice error" role="alert"><?=e($error)?></p>
<?php if ($id): ?><a href="<?=e(ticketLink($id))?>">Өтінімді қайта ашу</a><?php endif ?>
<?php endif ?>
<?php if ($active): $r = $active; $id = (int)$r['id']; ?>
  <section class="box ticket-summary"><div class="row split"><h2><?=e($r['device'])?></h2><span class="pill"><?=e($r['status'])?></span></div>
  <dl><?php fact('Клиент', $r['client_name']); fact('Ақау сипаттамасы', $r['problem']);
      fact('Қабылдау уақыты', trim(substr((string)($r['bring_date'] ?? ''),0,10).' '.($r['slot_time'] ?? '')));
      fact('Жеткізу әдісі', $r['delivery_method'] === 'courier' ? 'Курьер' : 'Клиент әкеледі');
      fact('Құрылғы қабылданған уақыт', $r['received_at'] ?? null); ?></dl>
  <?php if (!empty($r['warranty_parent_id'])): ?><p class="linkrow">Кепілдік бойынша қайталау · <a href="<?=e(ticketLink((int)$r['warranty_parent_id']))?>">Бастапқы <?=e(ticketNumber((int)$r['warranty_parent_id']))?></a></p><?php endif ?>
  <?php if (!empty($r['received_at'])): ?><p class="linkrow"><a class="document-link" href="service_document.php?id=<?=$id?>&amp;type=intake"><?=rpStaffIcon('print')?> Қабылдау актісі / PDF</a></p><?php endif ?>
  </section>
  <div class="grid"><section class="box"><h2>Диагностика сауалнамасы</h2>
  <?php $answers = array_filter($r['questionnaire'] ?? [], static fn($v) => is_string($v) && trim($v) !== '');
      if ($answers): ?><dl><?php foreach (['symptom'=>'Негізгі белгісі','started'=>'Қашан басталды?','tried'=>'Не істеп көрдіңіз?'] as $key=>$title) fact($title, $answers[$key] ?? ''); ?></dl>
  <?php else: ?><p class="empty">Клиент сауалнаманы толтырмаған.</p><?php endif ?>
  <?php if (!empty($r['image_path']) && preg_match('~\Auploads/[a-zA-Z0-9_.-]+\.(?:jpe?g|png|gif|webp)\z~i',$r['image_path'])): ?>
  <p class="linkrow"><a href="<?=e($r['image_path'])?>" target="_blank" rel="noopener">Құрылғы суретін ашу</a></p><?php endif ?></section>
  <?php if ($r['delivery_method'] === 'courier'): $courierState = $r['courier_status'] ?? 'requested'; ?>
    <section class="box"><h2>Курьер тапсырмасы</h2><dl><?php fact('Күйі', $courierStates[$courierState] ?? $courierState); fact('Мекенжай',$r['courier_address']); fact('Байланыс телефоны',$r['courier_phone']); fact('Нұсқау',$r['courier_note']); ?></dl>
    <?php if (!empty($r['can_update_courier']) && isset($nextStates[$courierState]) && ($courier !== null || ($courierState==='requested' && empty($r['master_id'])))): $next = $nextStates[$courierState]; ?>
      <form class="gap" method="post" action="<?=e(serviceLink(['view'=>'courier']))?>"><?php hiddenFields($csrf,'courier',$id); ?><input type="hidden" name="next" value="<?=e($next)?>"><button><?=e($courierActions[$next])?></button></form>
    <?php endif ?></section>
  <?php endif ?></div>
  <?php if ($courier !== null): require __DIR__.'/staff_assets/courier_panel.php'; endif ?>
  <?php if ($view === 'intake' && scanned($id, $staffId, $role)): ?>
    <section class="box"><h2>Құрылғыны қабылдау</h2>
    <?php if ($r['can_receive']): ?><form method="post" action="<?=e(serviceLink(['view'=>'intake']))?>"><?php hiddenFields($csrf,'receive',$id); ?><p class="hint">Клиент пен құрылғы сәйкес келсе, сервиске қабылдауды растаңыз.</p><button class="gap">Қабылдауды растау</button></form>
    <?php else: ?><p><?= !empty($r['received_at']) ? 'Құрылғы бұрын қабылданған.' : 'Өтінімнің қазіргі күйінде қабылдау қолжетімсіз.' ?></p><?php endif ?>
    </section>
  <?php elseif ($r['can_receive']): ?><p class="linkrow"><a href="<?=e(serviceLink(['view'=>'intake']))?>">Қабылдау үшін QR-кодты оқу</a></p><?php endif ?>
  <?php if ($r['is_finished'] || !empty($r['warranty_until']) || !empty($r['warranty_claim_id'])): ?>
  <section class="box"><h2>Жөндеу кепілдігі</h2>
    <?php if (!empty($r['warranty_until'])): ?><dl><?php fact('Кепілдік мерзімінің соңы',$r['warranty_until']); fact('Ауыстырылған бөлшек',$r['warranty_part'] ?? null); fact('Кепілдік шарттары',$r['warranty_terms']); ?></dl><p class="linkrow"><a class="document-link" href="service_document.php?id=<?=$id?>&amp;type=warranty"><?=rpStaffIcon('print')?> Кепілдік талоны / PDF</a></p><?php endif ?>
    <?php if (!empty($r['warranty_claim_id'])): ?><p class="linkrow"><a href="<?=e(ticketLink((int)$r['warranty_claim_id']))?>">Кепілдік өтінімін ашу · <?=e(ticketNumber((int)$r['warranty_claim_id']))?></a></p>
      <?php if (($r['warranty_claim_count'] ?? 0) > 1): ?><p class="linkrow"><a href="<?=e(serviceLink(['view'=>'warranty','parent'=>$id]))?>">Осы жөндеуге қатысты барлық өтінімдер (<?=(int)$r['warranty_claim_count']?>)</a></p><?php endif ?>
    <?php elseif ($r['is_finished'] && empty($r['warranty_until']) && ($role === 'admin' || (int)$r['master_id'] === $staffId)): ?>
      <form method="post" action="<?=e(serviceLink(['view'=>'warranty']))?>"><?php hiddenFields($csrf,'warranty',$id); ?>
        <div class="row"><label class="grow">Ауыстырылған бөлшек<input name="part" required maxlength="200" placeholder="Мысалы, экран модулі"></label><label>Кепілдік аяқталатын күн<input type="date" name="until" min="<?=e($today)?>" required></label></div>
        <label class="field">Кепілдік шарттары<textarea rows="3" name="terms" minlength="5" maxlength="2000" required></textarea></label><button>Кепілдік беру</button>
      </form>
    <?php elseif (empty($r['warranty_until'])): ?><p class="hint">Кепілдікті жауапты шебер немесе әкімші береді.</p><?php endif ?>
  </section><?php endif ?>
<?php elseif ($view === 'intake'): ?>
  <section class="box"><h2>Құрылғыны QR арқылы табу</h2><p>Клиент талонындағы QR-кодты камераға көрсетіңіз немесе оның скриншотын ашыңыз. Өтінім ашылған соң құрылғыны қабылдауды бөлек растаңыз.</p>
    <div class="row gap"><button id="qr-start" type="button" hidden>Камераны ашу</button><button id="qr-stop" type="button" class="secondary" hidden>Камераны тоқтату</button><button id="qr-image" type="button" class="secondary" hidden>QR суретін ашу</button><input id="qr-file" type="file" accept="image/png,image/jpeg,image/webp" hidden></div>
    <label class="field" id="qr-camera-field" for="qr-camera" hidden>Камераны таңдау<select id="qr-camera"></select></label>
    <video class="scanner" id="qr-preview" autoplay muted playsinline hidden></video><p id="qr-message" class="hint gap" role="status"></p>
    <form class="row gap" method="post" data-ticket-lookup action="<?=e(serviceLink(['view'=>'intake']))?>"><input type="hidden" name="csrf_token" value="<?=e($csrf)?>"><input type="hidden" name="action" value="lookup">
      <label class="grow" for="ticket-code">Қолмен енгізу үшін толық код<input id="ticket-code" name="code" required maxlength="1024" autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="RP1:…"></label><button>Өтінімді табу</button></form>
  </section>
<?php elseif ($view === 'schedule'): ?>
  <section class="box"><div class="row split"><h2>Күннің жазбалары</h2><form method="get" class="row"><input type="hidden" name="view" value="schedule"><label>Күн<input type="date" name="day" value="<?=e($day)?>" required></label><button>Көрсету</button></form></div>
    <?php if (!$error): listTable($rows, $view, $courierStates); endif ?>
    <?php if (!$error && $day >= $today): ?><div class="slot-box"><h3>Бос уақыттар</h3><p class="hint slots"><?php if (!$free): ?>Бос уақыт жоқ<?php else: foreach($free as $hour): ?><span><?=e($hour)?></span><?php endforeach; endif ?></p></div><?php endif ?>
  </section>
<?php elseif (!$error): ?>
  <section class="box"><div class="row split"><h2><?=$view==='warranty' ? 'Кепілдік және қайта жүгіну' : ($view==='courier' ? 'Жеткізу тапсырмалары' : 'Қолжетімді өтінімдер')?></h2><span class="record-count"><?=count($rows)?> өтінім</span></div><?php listTable($rows, $view, $courierStates); ?></section>
<?php endif ?>
</main></div></body></html>
