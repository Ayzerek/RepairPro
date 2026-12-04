<?php
declare(strict_types=1);
require_once __DIR__ . '/db2.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/payment_service.php';
require_once __DIR__ . '/desktop_assets/payment_view.php';
header('Cache-Control: private, no-store, max-age=0');
header('Referrer-Policy: no-referrer');
$viewer = rpRequireRoles($pdo, ['client', 'admin']);
$owner = $viewer['role'] === 'admin';
$id = isset($_GET['id']) ? filter_var($_GET['id'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) : null;
$banks = ['kaspi'=>'Kaspi', 'halyk'=>'Halyk'];
$reasons = ['not_found'=>'Банк көшірмесінен төлем табылмады.', 'amount_mismatch'=>'Төлем сомасы шотқа сәйкес келмейді.', 'reference_mismatch'=>'Операция нөмірі сәйкес келмейді.'];
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
function paymentInputs(string $csrf, int $version, string $action, ?string $quote = null): void { ?>
<input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
<input type="hidden" name="version" value="<?= $version ?>">
<input type="hidden" name="action" value="<?= $action ?>">
<?php if ($quote !== null): ?><input type="hidden" name="quote" value="<?= htmlspecialchars($quote, ENT_QUOTES, 'UTF-8') ?>"><?php endif; ?>
<?php }
$ticket = static fn($n) => sprintf('RP-%04d', $n);
$state = null;
$queue = [];
$error = '';
$flash = '';
try {
    if ($id === false || ($id === null && !$owner)) throw new RepairServiceError('Төлем беті табылмады.', 404);
    if (!in_array($_SERVER['REQUEST_METHOD'], ['GET','HEAD','POST'], true)) {
        header('Allow: GET, HEAD, POST');
        throw new RepairServiceError('Бұл әрекет қолжетімсіз.', 405);
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!$id) throw new RepairServiceError('Төлем өтінімін таңдаңыз.', 400);
        try {
            payApply($pdo, $id, $_POST);
            $_SESSION['rp_payment_flash'] = $id;
            header('Location: payment.php?id=' . $id, true, 303);
            exit;
        } catch (RepairServiceError $e) {
            http_response_code($e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 400);
            $error = $e->getMessage();
        }
    }
    if ($id) {
        $state = payState($pdo, $id);
        if (($_SESSION['rp_payment_flash'] ?? null) === $id) {
            unset($_SESSION['rp_payment_flash']);
            $flash = 'Өзгеріс сақталды.';
        }
    } else {
        $queue = payOwnerQueue($pdo);
    }
    $csrf = payCsrf();
} catch (Throwable $e) {
    $code = $e instanceof RepairServiceError ? $e->getCode() : 500;
    http_response_code($code >= 400 && $code < 600 ? $code : 500);
    $error = $e instanceof RepairServiceError ? $e->getMessage() : 'Төлем деректерін қазір ашу мүмкін болмады.';
}
$title = !$id && $owner ? 'Төлемдер' : 'Жөндеу төлемі';
$return = $owner ? 'admin2.php?page=orders' : 'client2.php';
?>
<!doctype html><html lang="kk"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= $title ?> · RepairPro</title><link rel="stylesheet" href="desktop_assets/theme.css"><link rel="stylesheet" href="desktop_assets/payment.css">
<script defer src="desktop_assets/session-history.js"></script></head>
<body class="pay-page"><header class="pay-mast"><div class="pay-wrap">
<a class="rp-wordmark" href="<?= $return ?>"><span class="rp-symbol" aria-hidden="true"></span>RepairPro</a>
<a class="pay-home" href="<?= $return ?>"><?= $owner ? 'Иеленуші кабинеті' : 'Клиент кабинеті' ?></a>
</div></header>
<main class="pay-wrap pay-main"><nav class="pay-back" aria-label="Қайту"><a href="<?= $owner && $id ? 'payment.php' : (!$owner && $id ? 'client_service.php?id='.$id : $return) ?>">← <?= $owner && $id ? 'Төлемдер' : (!$owner && $id ? 'Өтінімге оралу' : 'Тапсырыстар') ?></a></nav>
<h1><?= $title ?></h1>
<?php if ($error): ?><p class="pay-notice warn" role="alert"><?= $h($error) ?></p><?php endif; ?>
<?php if ($flash): ?><p class="pay-notice" role="status"><?= $h($flash) ?></p><?php endif; ?>
<?php if ($owner && $id === null && !$error): ?>
<div class="pay-queue" aria-label="Төлем өтінімдері">
<?php if (!$queue): ?><p class="pay-card">Әзірге өтінім жоқ.</p><?php endif; ?>
<?php foreach ($queue as $row): $hasPrice = !$row['needs_price']; ?><a class="pay-row" href="payment.php?id=<?= (int)$row['id'] ?>">
<span><small><?= $ticket((int)$row['id']) ?></small><strong><?= $h($row['device']) ?></strong><span class="pay-problem-preview"><?= $h($row['problem']) ?></span></span>
<span class="pay-status <?= $h($row['state']) ?>"><?= $h(rpPayOrderLabel($row)) ?></span>
<span class="pay-row-amount"><?= $hasPrice ? $h(rpPayPriceText($row['amount'])) : ($row['can_set_price'] ? 'Баға қою' : 'Өтінімді көру') ?> <span aria-hidden="true">›</span></span></a><?php endforeach; ?>
</div>
<?php elseif ($state):
    $status = $state['state'];
    $bank = $state['bank'];
    $version = (int)$state['version'];
    $positive = rpPayHasPrice($state['amount']);
    $editable = !in_array($status, ['submitted','confirmed'], true);
    $external = ($status === 'ready' && !$state['needs_price'] && !$state['price_changed'] && isset($banks[$bank])) ? ($state['links'][$bank] ?? null) : null;
?>
<section class="pay-summary" aria-label="Шот туралы"><div><small><?= $ticket((int)$id) ?></small>
<h2><?= $h($state['device']) ?></h2><span class="pay-status <?= $h($status) ?>"><?= $h(rpPayOrderLabel($state)) ?></span></div>
<div class="pay-sum"><span>Жөндеу бағасы</span><strong><?= $h(rpPayOrderPrice($state)) ?></strong></div></section>
<?php if ($owner): ?><section class="pay-card"><h2>Клиент көрсеткен ақау</h2>
<p class="pay-problem"><?= $h(trim((string)$state['problem']) !== '' ? $state['problem'] : 'Ақаудың сипаттамасы көрсетілмеген.') ?></p>
<?php if ($state['can_set_price']): ?><form method="post" id="set-price" class="pay-form pay-divider">
<?php paymentInputs($csrf, $version, 'set_price', $state['quote']); ?>
<label>Жөндеу бағасы, ₸<input name="price" inputmode="decimal" type="number" min="0.01" max="99999999.99" step="0.01" required value="<?= $positive ? $h($state['amount']) : '' ?>"></label>
<button type="submit" class="pay-btn"><?= $state['needs_price'] ? 'Баға қою' : 'Бағаны сақтау' ?></button></form><?php endif; ?>
</section><?php endif; ?>
<?php if ($state['price_changed']): ?><p class="pay-notice warn">Өтінімнің бағасы өзгерді. Бұрынғы шоттағы сома — <?= $h(rpPayPriceText($state['invoice_amount'])) ?>.</p><?php endif; ?>
<?php if ($status === 'rejected'): ?><p class="pay-notice warn"><strong>Тексеру нәтижесі.</strong> <?= $h($reasons[$state['reason']] ?? 'Шот деректерін қайта тексеріңіз.') ?></p><?php endif; ?>
<?php if (!$owner): ?>
<?php if ($state['needs_price'] && $editable): ?><section class="pay-card"><h2>Өтінім жіберілді</h2><p>Орталық иесі құрылғы мен ақаудың сипаттамасын қарап, жөндеу бағасын қояды. Содан кейін осы беттен банкті таңдай аласыз.</p></section>
<?php elseif ($editable): ?>
<section class="pay-card"><h2>Төлейтін банк</h2><form method="post" class="pay-form">
<?php paymentInputs($csrf, $version, 'choose', $state['quote']); ?><fieldset class="pay-banks"><legend class="visually-hidden">Банкті таңдаңыз</legend>
<?php foreach ($banks as $key=>$name): ?><label><input required type="radio" name="bank" value="<?= $key ?>" <?= $bank === $key ? 'checked' : '' ?>><span><?= $name ?></span></label><?php endforeach; ?>
</fieldset><button type="submit" class="pay-btn secondary">Банкті таңдау</button></form></section>
<?php endif; ?>
<?php if ($external): ?><section class="pay-card"><h2><?= $bank === 'kaspi' ? 'Kaspi Pay арқылы төлеу' : 'Halyk шоты' ?></h2>
<?php if ($bank === 'kaspi'): ?><p>Kaspi.kz қолданбасында алушыны тексеріп, келісілген <strong><?= $h(rpPayPriceText($state['amount'])) ?></strong> сомасын енгізіңіз. Төлеген соң түбіртектегі операция нөмірін осы бетке жазыңыз.</p>
<?php else: ?><p>Halyk шотын ашып, алушыны және <strong><?= $h(rpPayPriceText($state['amount'])) ?></strong> сомасын тексеріңіз.</p><?php endif; ?>
<a class="pay-btn" href="<?= $h($external) ?>" rel="noreferrer"><?= $bank === 'kaspi' ? 'Kaspi Pay сілтемесін ашу' : 'Halyk шотын ашу' ?> <span aria-hidden="true">↗</span></a>
<form method="post" class="pay-form pay-divider"><?php paymentInputs($csrf, $version, 'submit'); ?>
<label>Түбіртектегі операция нөмірі<input name="receipt_ref" required minlength="4" maxlength="80" autocomplete="off"></label>
<button type="submit" class="pay-btn secondary">Төлемді тексеруге жіберу</button></form></section>
<?php elseif ($status === 'awaiting_link' || ($status === 'ready' && $state['price_changed'])): ?><section class="pay-card"><h2>Төлем сілтемесі күтілуде</h2><p>Сервис орталығы сілтемені қосқанда, оны осы беттен аша аласыз.</p></section><?php endif; ?>
<?php endif; ?>
<?php if ($status === 'submitted' || $status === 'confirmed'): ?>
<section class="pay-card"><h2><?= $status === 'submitted' ? 'Көшірме бойынша тексеру' : 'Расталған төлем' ?></h2>
<p><?= $status === 'submitted' ? 'Түбіртек нөмірі жіберілді. Орталық иесі оны банктің шот көшірмесімен салыстырады.' : (!empty($state['accepted_at']) ? 'Орталық иесі төлемді растады. Тапсырыс сервис орталығына қабылданды.' : 'Орталық иесі банк көшірмесінен төлемнің түскенін растады.') ?></p>
<dl class="pay-facts"><dt>Банк</dt><dd><?= $h($banks[$bank] ?? '—') ?></dd><dt>Шот сомасы</dt><dd><?= $h(rpPayPriceText($state['invoice_amount'])) ?></dd>
<dt>Түбіртек нөмірі</dt><dd><?= $h($state['receipt_ref']) ?></dd>
<?php if ($status==='confirmed'): ?><dt>Расталған уақыт</dt><dd><?= $h($state['reviewed_at']) ?></dd><?php endif; ?></dl></section><?php endif; ?>
<?php if ($owner && !$state['needs_price'] && $editable): ?>
<section class="pay-card"><h2>Төлем сілтемелері</h2><p>Kaspi Pay үшін сауда орнының сілтемесін енгізіңіз. Осы сілтемені басқа өтінімдерге де қолдана аласыз. Halyk үшін осы өтінімнің келісілген сомасына шығарылған жеке шот сілтемесін қосыңыз.</p>
<?php if ($bank): ?><p><strong>Клиент таңдаған банк</strong> · <?= $h($banks[$bank]) ?></p><?php endif; ?>
<div class="pay-providers"><?php foreach ($banks as $key=>$name): ?><form method="post" class="pay-form">
<?php paymentInputs($csrf, $version, 'attach', $state['quote']); ?><input type="hidden" name="bank" value="<?= $key ?>">
<label><?= $key === 'kaspi' ? 'Kaspi Pay сауда орнының сілтемесі' : 'Halyk шотының сілтемесі' ?><input type="url" name="url" required placeholder="https://…" value="<?= $h($state['links'][$key] ?? '') ?>" autocomplete="off" spellcheck="false"></label>
<button type="submit" class="pay-btn secondary"><?= $key === 'kaspi' ? 'Kaspi Pay сілтемесін сақтау' : 'Halyk шотын сақтау' ?></button></form><?php endforeach; ?></div></section>
<?php endif; ?>
<?php if ($owner && $status === 'submitted'): ?>
<section class="pay-card"><h2>Банк көшірмесімен салыстыру</h2><p>Банк, түскен сома және операция нөмірі осы шотқа сәйкес келетінін тексеріңіз.</p>
<?php if (!$state['price_changed']): ?><form method="post" class="pay-form">
<?php paymentInputs($csrf, $version, 'confirm'); ?><label>Көшірмедегі операция нөмірі<input name="bank_ref" required minlength="4" maxlength="80" autocomplete="off"></label>
<button type="submit" class="pay-btn">Ақша түскенін растау</button></form><?php endif; ?>
<form method="post" class="pay-form pay-divider"><?php paymentInputs($csrf, $version, 'reject'); ?>
<label>Расталмау себебі<select name="reason" required><option value="">Себебін таңдаңыз</option><?php foreach($reasons as $key=>$why): ?><option value="<?= $key ?>"><?= $h($why) ?></option><?php endforeach; ?></select></label>
<button type="submit" class="pay-btn secondary">Төлемді растаудан бас тарту</button></form></section><?php endif; ?>
<?php endif; ?></main></body></html>
