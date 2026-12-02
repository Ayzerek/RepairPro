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
$method = $_SERVER['REQUEST_METHOD'];
$json = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
$job = driverValue($_GET, 'j');
$error = '';
$state = null;
$done = false;
try {
    if ($method === 'GET') {
        $invite = driverValue($_GET, 't');
        if ($invite === '' && $fromProxy) $invite = driverValue($_SERVER, 'HTTP_X_REPAIRPRO_COURIER_TOKEN');
        if ($invite !== '') {
            if (!courierPortalState($pdo, $invite)) throw new RepairServiceError('Бұл шақыру аяқталған немесе кері қайтарылған.', 404);
            $job = substr(hash('sha256', $invite), 0, 20);
            $_SESSION['driver_jobs'][$job] ??= ['token' => $invite, 'csrf' => bin2hex(random_bytes(32))];
            foreach ($_SESSION['driver_jobs'] as $key => $entry) {
                if (count($_SESSION['driver_jobs']) <= 24) break;
                if ($key !== $job) unset($_SESSION['driver_jobs'][$key]);
            }
            driverGo($job);
        }
    }
    $entry = $_SESSION['driver_jobs'][$job] ?? null;
    if (!$entry) throw new RepairServiceError('Курьерге берілген жеке сілтемені ашыңыз.', 404);
    if (!empty($entry['done'])) {
        $done = true;
        if ($method !== 'GET') throw new RepairServiceError('Жеткізу аяқталды.', 410);
    } else {
        $token = $entry['token'];
        $state = courierPortalState($pdo, $token);
        if (!$state) throw new RepairServiceError('Бұл тапсырма аяқталған немесе шақырудың мерзімі өткен.', 410);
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
                    $_SESSION['driver_jobs'][$job] = ['done' => true];
                    break;
                default: throw new RepairServiceError('Әрекет табылмады.', 400);
            }
            if ($json) { header('Content-Type: application/json'); echo '{"ok":true}'; exit; }
            driverGo($job);
        } elseif ($method !== 'GET') {
            throw new RepairServiceError('Әдіс қолжетімсіз.', 405);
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
?>
<!doctype html><html lang="kk"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Курьер тапсырмасы · RepairPro</title><link rel="stylesheet" href="desktop_assets/theme.css"><link rel="stylesheet" href="desktop_assets/courier.css"><script defer src="desktop_assets/courier.js"></script></head>
<body><header><div class="rp-wordmark"><span class="rp-symbol" aria-hidden="true"></span>RepairPro</div></header>
<main><h1>Курьер тапсырмасы</h1>
<?php if ($error): ?><p class="error" role="alert"><?= driverEsc($error) ?></p><?php endif; ?>
<?php if ($done): ?><section><h2>Құрылғы сервиске жеткізілді</h2><p>Жеткізу аяқталды. Орналасқан жерді бөлісу жабылды.</p></section>
<?php elseif ($state): ?>
<section><small><?= sprintf('RP-%04d', $state['request_id']) ?></small><h2><?= driverEsc($state['device']) ?></h2>
<dl><dt>Алып кету мекенжайы</dt><dd><?= driverEsc($state['address']) ?></dd><dt>Белгіленген уақыт</dt><dd><?= driverEsc(substr((string)$state['booking_at'], 0, 16)) ?></dd>
<dt>Байланыс телефоны</dt><dd><a href="tel:<?= driverEsc(preg_replace('/[^0-9+]/', '', $state['phone'])) ?>"><?= driverEsc($state['phone']) ?></a></dd>
<?php if ($state['note']): ?><dt>Клиенттің ескертпесі</dt><dd><?= driverEsc($state['note']) ?></dd><?php endif; ?></dl></section>
<section id="sharing" data-csrf="<?= driverEsc($entry['csrf']) ?>" data-sharing="<?= $state['sharing'] ? '1' : '0' ?>"><h2>Орналасқан жер</h2>
<p>Бөлісуді қоссаңыз, осы өтінімнің клиенті мен жауапты қызметкері картадан соңғы орныңызды көреді. Жеткізу кезінде осы бетті ашық ұстаңыз.</p>
<button type="button" id="geo-start" hidden>Орнымды бөлісу</button><button type="button" id="geo-stop" class="secondary" hidden>Бөлісуді тоқтату</button>
<p id="geo-status" aria-live="polite"></p><noscript>Орналасқан жерді бөлісу үшін браузерде JavaScript қосыңыз.</noscript></section>
<section id="handoff-step"><form method="post"><input type="hidden" name="csrf" value="<?= driverEsc($entry['csrf']) ?>">
<?php if ($state['courier_status'] === 'assigned'): ?><h2>Құрылғыны алып кету</h2>
<label for="handoff">Клиенттің талонындағы 6 таңбалы код</label><input id="handoff" name="code" type="text" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required autocomplete="off">
<button name="action" value="pickup">Құрылғыны алғанымды растау</button>
<?php else: ?><h2>Сервиске жеткізу</h2><p>Құрылғыны сервис қызметкеріне берген соң жеткізуді аяқтаңыз.</p><button name="action" value="deliver">Сервиске жеткіздім</button><?php endif; ?>
</form></section><?php endif; ?></main></body></html>
