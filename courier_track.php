<?php
declare(strict_types=1);
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('Permissions-Policy: geolocation=(self), camera=(), microphone=()');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
$fromProxy = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
$tls = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
    ($fromProxy && ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
session_name('RPCOURIERID');
session_set_cookie_params(['path' => rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\') . '/',
    'httponly' => true, 'secure' => $tls, 'samesite' => 'Lax']);
ini_set('session.use_strict_mode', '1');
require __DIR__ . '/db2.php';
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
require_once __DIR__ . '/courier_tracking.php';

function driverValue(array $input, string $key): string {
    return is_string($input[$key] ?? null) ? $input[$key] : '';
}
function driverEsc($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function driverGo(string $job): never {
    header('Location: courier_track.php?j=' . rawurlencode($job), true, 303);
    exit;
}
function driverInvitationToken(string $input): string {
    $input = trim($input);
    if (preg_match('/^[a-f0-9]{64}$/D', $input)) return $input;
    if (strlen($input) > 2048) return '';
    $url = parse_url($input);
    if (!$url || isset($url['user']) || isset($url['pass']) || isset($url['fragment']) ||
        !in_array(strtolower($url['scheme'] ?? 'https'), ['http','https'], true) ||
        basename($url['path'] ?? '') !== 'courier_track.php') return '';
    return preg_match('/^t=([a-f0-9]{64})$/D', $url['query'] ?? '', $match) ? $match[1] : '';
}
function driverOpen(PDO $pdo, string $token): never {
    $grant = courierPortalGrant($pdo, $token);
    if (!$grant) throw new RepairServiceError('Шақыру жарамсыз немесе мерзімі өткен.', 404);
    $job = substr(hash('sha256', $token), 0, 20);
    $_SESSION['driver_jobs'][$job] ??= ['token'=>$token, 'csrf'=>bin2hex(random_bytes(32))];
    $_SESSION['driver_jobs'][$job]['grant'] = $grant;
    foreach ($_SESSION['driver_jobs'] as $key => $_) {
        if (count($_SESSION['driver_jobs']) <= 24) break;
        if ($key !== $job) unset($_SESSION['driver_jobs'][$key]);
    }
    driverGo($job);
}
function driverActiveReceipt(array $state): ?array {
    if ($state['courier_status'] !== 'picked_up') return null;
    foreach (array_reverse($state['events']) as $event) {
        if ($event['event'] === 'picked_up') return ['request_id'=>$state['request_id'],
            'picked_up_at'=>$event['at'], 'delivered_at'=>null];
    }
    return null;
}
$method = $_SERVER['REQUEST_METHOD'];
$json = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
$job = driverValue($_GET, 'j');
$error = '';
$state = null;
$receipt = null;
$doc = driverValue($_GET, 'doc');
$hub = !isset($_GET['j']) && !isset($_GET['t']) && !isset($_GET['doc']);
$jobs = [];
$receipts = [];
$_SESSION['driver_hub_csrf'] ??= bin2hex(random_bytes(32));
try {
    if ($method === 'GET') {
        $invite = driverValue($_GET, 't');
        if ($invite === '' && $fromProxy) $invite = driverValue($_SERVER, 'HTTP_X_REPAIRPRO_COURIER_TOKEN');
        if ($invite !== '' || isset($_GET['t'])) driverOpen($pdo, $invite);
    }
    if ($hub) {
        foreach (array_reverse($_SESSION['driver_jobs'] ?? [], true) as $key => $saved) {
            $row = isset($saved['token']) ? courierPortalRow($pdo, $saved['token'], false) : null;
            if ($row) {
                if (empty($saved['grant'])) $_SESSION['driver_jobs'][$key]['grant'] = courierPortalGrant($pdo, $saved['token']);
                $jobs[$key] = $row;
                continue;
            }
            $completed = isset($saved['grant']) ? courierCompletedReceipt($pdo, $saved['grant']) : null;
            if ($completed) {
                $receipts[$key] = $completed;
                $_SESSION['driver_jobs'][$key] = ['grant'=>$saved['grant']];
            } else {
                unset($_SESSION['driver_jobs'][$key]);
            }
        }
        if ($method === 'POST') {
            if (!hash_equals($_SESSION['driver_hub_csrf'], driverValue($_POST, 'csrf'))) throw new RepairServiceError('Бетті қайта ашыңыз.', 403);
            if (driverValue($_POST, 'action') !== 'open') throw new RepairServiceError('Әрекет табылмады.', 400);
            driverOpen($pdo, driverInvitationToken(driverValue($_POST, 'invite')));
        }
        if ($method !== 'GET') throw new RepairServiceError('Әдіс қолжетімсіз.', 405);
    } else {
        $entry = $_SESSION['driver_jobs'][$job] ?? null;
        if (!$entry) throw new RepairServiceError('Курьерге берілген жеке сілтемені ашыңыз.', 404);
        if (isset($_GET['doc']) && !in_array($doc, ['route','handoff'], true)) throw new RepairServiceError('Құжат табылмады.', 404);
        if ($method !== 'GET' && ($doc !== '' || $method !== 'POST')) throw new RepairServiceError('Әдіс қолжетімсіз.', 405);
        $token = $entry['token'] ?? '';
        if ($token !== '') {
            // Upgrade an active job first opened by the previous version.
            if (empty($entry['grant'])) $_SESSION['driver_jobs'][$job]['grant'] = $entry['grant'] = courierPortalGrant($pdo, $token);
            $state = courierPortalState($pdo, $token);
        }
        if ($state) {
            $receipt = driverActiveReceipt($state);
        } elseif (!empty($entry['grant'])) {
            $receipt = courierCompletedReceipt($pdo, $entry['grant']);
        }
        if (!$state && (!$receipt || $method !== 'GET' || $doc === 'route')) throw new RepairServiceError('Тапсырма аяқталған немесе шақырудың мерзімі өткен.', 410);
        if ($doc === 'handoff' && !$receipt) throw new RepairServiceError('Құрылғының тапсырылғаны әлі тіркелген жоқ.', 409);
        if ($method === 'POST') {
            if (!hash_equals($entry['csrf'], driverValue($_POST, 'csrf'))) throw new RepairServiceError('Бетті қайта ашыңыз.', 403);
            $action = driverValue($_POST, 'action');
            switch ($action) {
                case 'start': case 'stop':
                    courierPortalShare($pdo, $token, $action === 'start');
                    break;
                case 'position':
                    $coords = [];
                    foreach (['lat', 'lon', 'accuracy'] as $key) {
                        $v = driverValue($_POST, $key);
                        if (!is_numeric($v)) throw new RepairServiceError('Координаттар жарамсыз.', 422);
                        $coords[] = (float)$v;
                    }
                    courierPortalLocation($pdo, $token, ...$coords);
                    break;
                case 'pickup': courierPortalPickup($pdo, $token, driverValue($_POST, 'code')); break;
                case 'deliver':
                    courierPortalDeliver($pdo, $token);
                    $_SESSION['driver_jobs'][$job] = ['grant'=>$entry['grant']];
                    break;
                default: throw new RepairServiceError('Әрекет табылмады.', 400);
            }
            if ($json) { header('Content-Type: application/json'); echo '{"ok":true}'; exit; }
            driverGo($job);
        }
    }
} catch (Throwable $e) {
    $known = $e instanceof RepairServiceError;
    http_response_code($known && $e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 500);
    $error = $known ? $e->getMessage() : 'Қосылымды тексеріп, бетті қайта ашыңыз.';
    if ($json) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => $error], JSON_UNESCAPED_UNICODE);
        exit;
    }
}
function driverContact(array $state): void { ?>
<dl class="route-details">
<dt>Алып кету мекенжайы</dt><dd><?= driverEsc($state['address']) ?></dd>
<dt>Белгіленген уақыт</dt><dd><?= driverEsc(substr((string)$state['booking_at'], 0, 16)) ?></dd>
<dt>Байланыс телефоны</dt><dd><a href="tel:<?= driverEsc(preg_replace('/[^0-9+]/', '', $state['phone'])) ?>"><?= driverEsc($state['phone']) ?></a></dd>
<?php if ($state['note']): ?><dt>Клиенттің ескертпесі</dt><dd><?= driverEsc($state['note']) ?></dd><?php endif; ?>
</dl>
<?php }
$docTitle = $doc === 'route' ? 'Маршрут парағы' : 'Құрылғыны тапсыру актісі';
$title = $hub ? 'Курьер кабинеті' : ($doc === '' ? 'Курьер тапсырмасы' : $docTitle);
$jobUrl = 'courier_track.php?j=' . rawurlencode($job);
?>
<!doctype html><html lang="kk"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= driverEsc($title) ?> · RepairPro</title><link rel="stylesheet" href="desktop_assets/theme.css"><link rel="stylesheet" href="desktop_assets/courier.css"><script defer src="desktop_assets/courier.js"></script></head>
<body><header><div class="rp-wordmark"><span class="rp-symbol" aria-hidden="true"></span>RepairPro</div>
<?php if (!$hub): ?><a class="desk-back" href="courier_track.php">Курьер кабинеті</a>
<?php elseif (!$fromProxy || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') !== 'https' || ($_SERVER['HTTP_X_REPAIRPRO_SITE'] ?? '') === '1'): ?><a class="desk-back" href="login2.php">Кіру беті</a><?php endif; ?></header>
<main>
<?php if ($doc !== '' && !$error): ?>
<nav class="doc-tools" aria-label="Құжат әрекеттері"><a href="<?= driverEsc($jobUrl) ?>">← Тапсырмаға оралу</a><button id="print-document" type="button" hidden>Басып шығару / PDF</button></nav>
<article class="courier-document watermarked">
<span class="paper-mark" aria-hidden="true">RepairPro</span>
<div class="doc-head"><span class="rp-wordmark"><span class="rp-symbol" aria-hidden="true"></span>RepairPro</span>
<b><?= sprintf('RP-%04d', ($state ?? $receipt)['request_id']) ?></b></div>
<h1><?= driverEsc($docTitle) ?></h1>
<?php if ($doc === 'route'): ?>
<p class="doc-device"><?= driverEsc($state['device']) ?></p>
<?php driverContact($state); ?>
<dl><dt>Жеткізу орны</dt><dd>RepairPro сервис орталығы</dd></dl>
<?php else: ?>
<dl class="transfer-log">
<?php if ($receipt['picked_up_at']): ?><dt>Курьер құрылғыны клиенттен қабылдады</dt><dd><?= driverEsc($receipt['picked_up_at']) ?></dd><?php endif; ?>
<?php if ($receipt['delivered_at']): ?><dt>Құрылғы сервис орталығына жеткізілді</dt><dd><?= driverEsc($receipt['delivered_at']) ?></dd><?php endif; ?>
</dl>
<?php endif; ?></article>
<?php else: ?>
<h1><?= driverEsc($title) ?></h1>
<?php if ($error): ?><p class="error" role="alert"><?= driverEsc($error) ?></p><?php endif; ?>
<?php if ($hub): ?>
<section><h2>Ашық тапсырмалар</h2>
<?php if (!$jobs): ?><p>Ашық тапсырма жоқ. Жаңа тапсырманы қызметкер берген шақыру арқылы ашыңыз.</p>
<?php else: ?><ul class="job-list"><?php foreach ($jobs as $key => $row): ?>
<li><a href="courier_track.php?j=<?= rawurlencode((string)$key) ?>"><small><?= sprintf('RP-%04d', $row['request_id']) ?> · <?= $row['courier_status'] === 'picked_up' ? 'Сервиске жеткізу' : 'Алып кету' ?></small>
<strong><?= driverEsc($row['device']) ?></strong><time><?= driverEsc(substr((string)$row['booking_at'],0,16)) ?></time></a></li>
<?php endforeach; ?></ul><?php endif; ?></section>
<?php if ($receipts): ?><section><h2>Тапсыру актілері</h2>
<ul class="job-list"><?php foreach ($receipts as $key => $completed): ?>
<li><a href="courier_track.php?j=<?= rawurlencode((string)$key) ?>&amp;doc=handoff">
<strong><?= sprintf('RP-%04d', $completed['request_id']) ?></strong><time><?= driverEsc($completed['delivered_at']) ?></time></a></li>
<?php endforeach; ?></ul></section><?php endif; ?>
<section><h2>Шақыруды ашу</h2>
<form method="post" action="courier_track.php"><input type="hidden" name="action" value="open"><input type="hidden" name="csrf" value="<?= driverEsc($_SESSION['driver_hub_csrf']) ?>">
<label for="courier-invite">Шақыру сілтемесі немесе шақыру кілті</label>
<input id="courier-invite" type="text" name="invite" maxlength="2048" autocomplete="off" autocapitalize="none" spellcheck="false" required>
<button type="submit">Тапсырманы ашу</button></form></section>
<?php elseif (!$error && !$state && $receipt): ?><section><h2>Құрылғы сервиске жеткізілді</h2>
<p>Жеткізілген уақыты · <?= driverEsc($receipt['delivered_at']) ?></p>
<a class="doc-link" href="<?= driverEsc($jobUrl) ?>&amp;doc=handoff">Құрылғыны тапсыру актісі</a></section>
<?php elseif ($state && $doc === ''): ?>
<section><small><?= sprintf('RP-%04d', $state['request_id']) ?></small><h2><?= driverEsc($state['device']) ?></h2>
<?php driverContact($state); ?>
<a class="doc-link" href="<?= driverEsc($jobUrl) ?>&amp;doc=route">Маршрут парағы</a></section>
<section id="sharing" data-csrf="<?= driverEsc($entry['csrf']) ?>" data-sharing="<?= $state['sharing'] ? '1' : '0' ?>"><h2>Орналасқан жер</h2>
<p>Бөлісуді қоссаңыз, осы өтінімнің клиенті мен жауапты қызметкері картадан соңғы орныңызды көреді. Жеткізу кезінде осы бетті ашық ұстаңыз.</p>
<button type="button" id="geo-start" hidden>Орнымды бөлісу</button><button type="button" id="geo-stop" class="secondary" hidden>Бөлісуді тоқтату</button>
<p id="geo-status" aria-live="polite"></p><noscript>Орналасқан жерді бөлісу үшін браузерде JavaScript қосыңыз.</noscript></section>
<section id="handoff-step"><form method="post"><input type="hidden" name="csrf" value="<?= driverEsc($entry['csrf']) ?>">
<?php if ($state['courier_status'] === 'assigned'): ?><h2>Құрылғыны алып кету</h2>
<label for="handoff">Клиенттің талонындағы 6 таңбалы код</label><input id="handoff" name="code" type="text" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required autocomplete="off">
<button name="action" value="pickup">Құрылғыны алғанымды растау</button>
<?php else: ?><h2>Сервиске жеткізу</h2><p>Құрылғыны сервис қызметкеріне берген соң жеткізуді аяқтаңыз.</p><button name="action" value="deliver">Сервиске жеткіздім</button><?php endif; ?>
</form><?php if ($receipt): ?><a class="doc-link" href="<?= driverEsc($jobUrl) ?>&amp;doc=handoff">Құрылғыны тапсыру актісі</a><?php endif; ?>
</section><?php endif; endif; ?></main></body></html>
