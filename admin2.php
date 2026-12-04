<?php
require_once 'db2.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__.'/auth.php';
header('Cache-Control: private, no-store, max-age=0');
$owner = rpWebUser($pdo);
if (!$owner || $owner['role'] !== 'admin') {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Бет табылмады.');
}

function h($v) {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

$page = $_GET['page'] ?? 'dashboard';

$pages = [
    'dashboard',
    'orders',
    'masters',
    'inventory',
    'clients',
    'finance',
    'stages',
    'notifications',
    'reports',
    'logs'
];

if (!in_array($page, $pages, true)) {
    $page = 'dashboard';
}

$csrf = $_SESSION['csrf_token'] ??= bin2hex(random_bytes(32));

$error = '';
$success = '';

require_once __DIR__.'/inventory_service.php';
$stockAction = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
$isStockPost = $_SERVER['REQUEST_METHOD']==='POST' && in_array($stockAction,['add_item','update_item','delete_item'],true);
$stockForm = [];
$inventoryInvalid = false;
if ($page==='inventory' && isset($_SESSION['stock_flash'])) {
    $success = $_SESSION['stock_flash'];
    unset($_SESSION['stock_flash']);
}
if ($isStockPost) {
    $page = 'inventory';
    foreach (['item_name','quantity','target_quantity','price','id'] as $field) {
        if (is_string($_POST[$field] ?? null)) $stockForm[$field] = $_POST[$field];
    }
    try {
        if (!is_string($_POST['csrf_token'] ?? null) || !hash_equals($csrf,$_POST['csrf_token'])) {
            throw new RepairInventoryError('Қауіпсіздік коды жарамсыз. Бетті жаңартыңыз.',403);
        }
        $submission = $_POST['submission'] ?? null;
        $addToken = $stockAction==='add_item' && is_string($submission) && preg_match('/^[a-f0-9]{32}$/D',$submission) ? $submission : null;
        $completed = $_SESSION['stock_add_completed'] ?? [];
        if ($addToken===null || !in_array($addToken,$completed,true)) {
            rpInventoryMutate($pdo,$owner['id'],$stockAction,$_POST);
            if ($addToken!==null) {
                $completed[]=$addToken;
                $_SESSION['stock_add_completed']=array_slice($completed,-32);
            }
        }
        $_SESSION['stock_flash'] = ['add_item'=>'Бөлшек қоймаға қосылды.','update_item'=>'Қоймадағы бөлшек жаңартылды.','delete_item'=>'Бөлшек қоймадан өшірілді.'][$stockAction];
        header('Location: admin2.php?page=inventory',true,303);
        exit;
    } catch (RepairInventoryError $e) {
        http_response_code($e->getCode());
        $error=$e->getMessage();
        $inventoryInvalid=$e->getCode()===422;
    } catch (Throwable $e) {
        http_response_code(500);
        $error='Қойма өзгерісі сақталмады. Бетті жаңартып, қайта көріңіз.';
    }
}

if (!$isStockPost && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, $_POST['csrf_token'] ?? '')) {
        $error = 'Қауіпсіздік қатесі. Бетті жаңартыңыз.';
    } else {
        try {
            $action = $_POST['action'] ?? '';

            if ($action === 'status') {
                $id = (int)($_POST['id'] ?? 0);
                $status = $_POST['status'] ?? '';
                $allowed = [
                    'Жаңа', 'Диагностика', 'Жөнделуде',
                    'Тексерілуде', 'Дайын', 'Клиентке берілді'
                ];

                if ($id <= 0 || !in_array($status, $allowed, true)) {
                    throw new Exception('Деректер дұрыс емес');
                }

                require_once __DIR__.'/repair_service.php';
                repairTransaction($pdo, function () use ($pdo, $id, $status) {
                    repairLockStatusChange($pdo, $id, $status);
                    repairStatement($pdo, 'UPDATE requests SET status=? WHERE id=?', [$status, $id]);
                });
                $success = 'Тапсырыс статусы өзгертілді.';
            }

            elseif ($action === 'assign') {
                $id = (int)($_POST['id'] ?? 0);
                $master = (int)($_POST['master_id'] ?? 0);

                if ($id <= 0 || !rpApprovedStaff($pdo, $master, 'master')) {
                    throw new Exception('Мастер табылмады');
                }

                $s = $pdo->prepare(
                    "UPDATE requests SET master_id=? WHERE id=?"
                );
                $s->execute([$master, $id]);
                $success = 'Мастер тағайындалды.';
            }

            else {
                throw new Exception('Белгісіз әрекет');
            }

            // Әрекеттер журналы
            try {
                $s = $pdo->prepare(
                    "INSERT INTO admin_logs(admin_id, action_text, created_at)
                     VALUES(?,?,NOW())"
                );
                $s->execute([
                    $owner['id'],
                    $action
                ]);
            } catch (PDOException $ignored) {
                // Журнал кестесі әлі жасалмаған болуы мүмкін.
            }

        } catch (RepairServiceError $e) {
            http_response_code($e->getCode());
            $error = $e->getMessage();
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    }
}

// Негізгі статистика
require_once __DIR__.'/admin_report_data.php';
require_once __DIR__.'/desktop_assets/payment_view.php';
require_once __DIR__.'/payment_service.php';
$statusGroups = rpReportStatusGroups($pdo);
$totalOrders = array_sum(array_column($statusGroups, 'count'));
$newOrders = $statusGroups['Жаңа']['count'] ?? 0;
$doneOrders = ($statusGroups['Дайын']['count'] ?? 0) + ($statusGroups['Клиентке берілді']['count'] ?? 0);


$masters = $pdo->query(
    "SELECT u.id,u.full_name,u.email,u.phone FROM users u
     JOIN repair_staff_access a ON a.user_id=u.id AND a.role=u.role
     WHERE u.role='master' ORDER BY u.id DESC"
)->fetchAll(PDO::FETCH_ASSOC);
$totalMasters = count($masters);

$clients = $pdo->query(
    "SELECT u.id,u.full_name,u.email,u.phone FROM users u WHERE u.role IN ('client','user')
     OR EXISTS (SELECT 1 FROM requests r WHERE r.client_id=u.id) ORDER BY u.id DESC"
)->fetchAll(PDO::FETCH_ASSOC);
$totalClients = count($clients);

$warehouse = in_array($page, ['inventory','notifications'], true) ? rpInventoryOverview($pdo) : null;
$inventory = $warehouse['items'] ?? [];

$requests = $pdo->query(
    "SELECT r.*, r.status AS repair_status, c.full_name AS client_name, m.full_name AS master_name,
        p.price_set_at, p.owner_price, COALESCE(p.stage,'unselected') AS stage, d.courier_status, d.received_at, d.warranty_parent_id
     FROM requests r
     LEFT JOIN users c ON r.client_id=c.id
     LEFT JOIN users m ON r.master_id=m.id
     LEFT JOIN repair_payments p ON p.request_id=r.id
     LEFT JOIN repair_service_details d ON d.request_id=r.id
     ORDER BY r.id DESC" . ($page === 'dashboard' ? ' LIMIT 5' : '')
)->fetchAll(PDO::FETCH_ASSOC);

$finished = array_merge($statusGroups['Дайын']['raw'] ?? [], $statusGroups['Клиентке берілді']['raw'] ?? []);
$revenue = $finished ? repairStatement($pdo, 'SELECT COALESCE(SUM(agreed_price),0) FROM requests WHERE status IN ('.
    implode(',', array_fill(0, count($finished), '?')).')', $finished)->fetchColumn() : '0.00';

function adminStatus($value): string {
    $value = rpReportStatus($value);
    $style = match ($value) {
        'Жаңа' => 'new',
        'Дайын', 'Клиентке берілді' => 'done',
        'Диагностика', 'Жөнделуде', 'Тексерілуде' => 'progress',
        default => 'other'
    };
    return '<span class="order-state ' . $style . '">' . h($value) . '</span>';
}
function noRows(int $span, string $text): void {
    echo '<tr><td class="no-rows" colspan="' . $span . '">' . h($text) . '</td></tr>';
}
require_once __DIR__.'/desktop_assets/staff_shell.php';
require_once __DIR__.'/desktop_assets/report_catalog.php';
$groups = [
    'Жұмыс орны' => [
        ['dashboard','Шолу','?page=dashboard','dashboard'],
        ['orders','Тапсырыстар','?page=orders','orders'],
        ['service','Сервис орталығы','staff_service.php','schedule'],
        ['stages','Жөндеу кезеңдері','?page=stages','stages'],
        ['notifications','Хабарландырулар','?page=notifications','notifications']
    ],
    'Ресурстар' => [
        ['masters','Шеберлер','?page=masters','masters'],
        ['clients','Клиенттер','?page=clients','clients'],
        ['inventory','Қойма','?page=inventory','inventory']
    ],
    'Есеп және бақылау' => [
        ['finance','Қаржы','?page=finance','finance'],
        ['payments','Төлемдер','payment.php','finance'],
        ['reports','Есеп беру','?page=reports','reports'],
        ['logs','Әрекеттер тарихы','?page=logs','logs']
    ]
];
$titles = [
    'dashboard'=>'Жұмыс үстелі','orders'=>'Тапсырыстар','masters'=>'Шеберлер',
    'inventory'=>'Қойма','clients'=>'Клиенттер','finance'=>'Қаржы','stages'=>'Жөндеу кезеңдері',
    'notifications'=>'Хабарландырулар','reports'=>'Есеп беру','logs'=>'Әрекеттер тарихы'
];
$today = new DateTimeImmutable('today', new DateTimeZone('Asia/Almaty'));
$months = ['қаңтар','ақпан','наурыз','сәуір','мамыр','маусым','шілде','тамыз','қыркүйек','қазан','қараша','желтоқсан'];
$localDate = $today->format('j').' '.$months[(int)$today->format('n') - 1].' '.$today->format('Y');
?>
<!doctype html>
<html lang="kk"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?=h($titles[$page])?> · RepairPro</title>
<link rel="stylesheet" href="desktop_assets/theme.css"><link rel="stylesheet" href="desktop_assets/admin.css"><script src="desktop_assets/staff-nav.js" defer></script><script src="desktop_assets/session-history.js" defer></script>
<link rel="stylesheet" href="desktop_assets/report-links.css">
<?php if ($page==='inventory'): ?><link rel="stylesheet" href="desktop_assets/inventory.css"><?php endif ?>
<?php if ($page==='reports'): ?><link rel="stylesheet" href="desktop_assets/paper.css"><?php endif ?>
<?php if ($page==='dashboard'): ?><link rel="stylesheet" href="desktop_assets/stats.css"><script defer src="desktop_assets/stats.js"></script><?php endif ?>
</head><body class="staff-app"><div class="staff-layout">
<?php rpStaffSidebar($groups, $page, '?page=dashboard', 'Әкімші кабинеті', 'logout2.php', 'Шығу'); ?>
<main class="staff-main"><div class="staff-crumb"><span>RepairPro <i>/</i> Әкімші кабинеті</span><time datetime="<?=h($today->format('Y-m-d'))?>"><?=rpStaffIcon('schedule')?> <?=h($localDate)?></time></div>
<header class="staff-title"><h1><?=h($titles[$page])?></h1>
<?php if (!in_array($page, ['inventory','reports'], true)): ?><div class="section-actions">
<a class="section-report-link" href="admin_report.php?section=<?=h($page)?>"><?=rpStaffIcon('print')?> Бөлім есебі</a>
<?php if ($page==='dashboard'): ?><a class="action" href="staff_service.php?view=intake"><?=rpStaffIcon('intake')?> QR арқылы қабылдау</a><?php endif ?>
</div><?php endif ?>
</header>
<?php if ($error): ?><div class="staff-alert danger" role="alert"><?=h($error)?></div><?php endif ?>
<?php if ($success): ?><div class="staff-alert" role="status"><?=h($success)?></div><?php endif ?>

<?php if ($page==='dashboard'):
    $otherOrders = max(0, $totalOrders - $newOrders - $doneOrders);
    $newPct = $totalOrders ? round($newOrders * 100 / $totalOrders, 2) : 0;
    $activeEnd = $totalOrders ? round(($newOrders + $otherOrders) * 100 / $totalOrders, 2) : 0;
?>
<div class="dashboard-grid"><section class="status-panel" data-stats-admin-ring>
  <div class="panel-top"><h2>Тапсырыстарға шолу</h2><?=rpStaffIcon('orders')?></div>
  <div class="status-body"><div class="status-ring<?=$totalOrders ? '' : ' none'?>" style="--new-end:<?=$newPct?>%;--active-end:<?=$activeEnd?>%">
    <div><strong><?=$totalOrders?></strong><small>барлық уақыт</small></div></div>
    <ul class="legend"><li><span>Жаңа</span><b data-state="new"><?=$newOrders?></b></li><li><span>Өзге күйлер</span><b data-state="other"><?=$otherOrders?></b></li><li><span>Аяқталған</span><b data-state="done"><?=$doneOrders?></b></li></ul>
  </div>
</section>
<div class="metric-grid">
  <a class="metric" href="?page=clients"><span class="metric-icon"><?=rpStaffIcon('clients')?></span><span>Клиенттер</span><strong><?=$totalClients?></strong></a>
  <a class="metric" href="?page=masters"><span class="metric-icon sage"><?=rpStaffIcon('masters')?></span><span>Шеберлер</span><strong><?=$totalMasters?></strong></a>
  <a class="metric wide" href="?page=finance"><span class="metric-icon"><?=rpStaffIcon('finance')?></span><span>Аяқталған жөндеулердің келісілген сомасы</span><strong><?=h(rpReportMoney((string)$revenue))?></strong></a>
</div></div>
<?php require __DIR__.'/desktop_assets/stats.php'; ?>
<section class="staff-panel"><div class="panel-heading"><h2>Соңғы тапсырыстар</h2><a class="text-link" href="?page=orders">Барлығын көру <?=rpStaffIcon('arrow')?></a></div>
<div class="table-wrap"><table><thead><tr><th>Нөмірі</th><th>Клиент</th><th>Құрылғы</th><th>Күйі</th></tr></thead><tbody>
<?php foreach(array_slice($requests,0,5) as $r): ?><tr>
  <td><a class="order-id" href="staff_service.php?view=orders&amp;id=<?=(int)$r['id']?>">RP-<?=str_pad((string)$r['id'],4,'0',STR_PAD_LEFT)?></a></td><td><?=h($r['client_name'])?></td><td><?=h($r['device'] ?? $r['device_type'] ?? '')?></td><td><?=adminStatus($r['status'])?></td>
</tr><?php endforeach; if (!$requests) noRows(4,'Әзірге тапсырыс жоқ.'); ?>
</tbody></table></div></section>

<?php elseif ($page==='orders'): ?>
<section class="staff-panel"><div class="panel-heading"><h2>Барлық тапсырыстар</h2><span class="record-count"><?=$totalOrders?> тапсырыс</span></div>
<div class="table-wrap"><table class="orders-table"><thead><tr><th>Нөмірі</th><th>Клиент</th><th>Құрылғы және ақау</th><th>Жөндеу бағасы</th><th>Шебер</th><th>Күйі</th><th>Басқару</th></tr></thead><tbody>
<?php foreach($requests as $r): $id=(int)$r['id']; $needsQuote=rpPayNeedsPrice($r) && payCanPrice($r); ?><tr>
<td><a class="order-id" href="staff_service.php?view=orders&amp;id=<?=$id?>">RP-<?=str_pad((string)$id,4,'0',STR_PAD_LEFT)?></a><div class="cell-note"><a class="<?= $needsQuote ? 'action' : 'text-link' ?>" href="payment.php?id=<?=$id?>"><?= $needsQuote ? 'Баға қою' : 'Төлемді көру' ?></a></div></td>
<td><?=h($r['client_name'])?></td><td><strong><?=h($r['device'] ?? $r['device_type'] ?? '')?></strong><small class="cell-note"><?=h($r['problem'] ?? $r['description'] ?? '')?></small></td><td><?= h(rpPayOrderPrice($r)) ?></td><td><?=h($r['master_name']??'Тағайындалмаған')?></td><td><?=adminStatus($r['status'])?></td><td>
<form method="post" class="table-form"><input type="hidden" name="csrf_token" value="<?=h($csrf)?>"><input type="hidden" name="action" value="status"><input type="hidden" name="id" value="<?=$id?>">
<select name="status" aria-label="Тапсырыстың күйі"><?php foreach(['Жаңа','Диагностика','Жөнделуде','Тексерілуде','Дайын','Клиентке берілді'] as $s): ?><option <?= $r['status']===$s ? 'selected' : '' ?> value="<?=h($s)?>"><?=h($s)?></option><?php endforeach ?></select><button>Сақтау</button></form>
<form method="post" class="table-form"><input type="hidden" name="csrf_token" value="<?=h($csrf)?>"><input type="hidden" name="action" value="assign"><input type="hidden" name="id" value="<?=$id?>">
<select name="master_id" aria-label="Шебер"><?php foreach($masters as $m): ?><option value="<?=(int)$m['id']?>" <?= ((int)$r['master_id']===(int)$m['id']) ? 'selected' : '' ?>><?=h($m['full_name'])?></option><?php endforeach ?></select><button <?=!$masters ? 'disabled' : ''?>>Бекіту</button></form>
</td></tr><?php endforeach; if (!$requests) noRows(7,'Әзірге тапсырыс жоқ.'); ?>
</tbody></table></div></section>

<?php elseif ($page==='clients' || $page==='masters'):
    $isMaster = $page==='masters'; $people = $isMaster ? $masters : $clients; ?>
<section class="staff-panel"><div class="panel-heading"><h2><?=$isMaster ? 'Шеберлер тізімі' : 'Клиенттер тізімі'?></h2><span class="record-count"><?=count($people)?> адам</span></div>
<div class="table-wrap"><table><thead><tr><th>ID</th><th>Аты-жөні</th><th>Электрондық пошта</th><th>Телефон</th><?php if ($isMaster): ?><th>Тапсырыс саны</th><?php endif ?></tr></thead><tbody>
<?php foreach($people as $person): ?><tr><td class="cell-id">#<?=(int)$person['id']?></td><td><strong><?=h($person['full_name'])?></strong></td><td><?=h($person['email'])?></td><td><?=h($person['phone'])?></td>
<?php if ($isMaster): $s=$pdo->prepare('SELECT COUNT(*) FROM requests WHERE master_id=?'); $s->execute([$person['id']]); ?><td><?=(int)$s->fetchColumn()?></td><?php endif ?></tr>
<?php endforeach; if (!$people) noRows($isMaster ? 5 : 4, $isMaster ? 'Тіркелген шебер жоқ.' : 'Тіркелген клиент жоқ.'); ?>
</tbody></table></div></section>

<?php elseif ($page==='inventory'):
$totals = $warehouse['totals'];
function stockInputs(array $values): void { ?>
<label class="stock-name">Бөлшек атауы<input name="item_name" maxlength="150" value="<?=h($values['item_name']??'')?>" required></label>
<label>Нақты қалдық, дана<input type="number" inputmode="numeric" min="0" max="2147483647" step="1" name="quantity" value="<?=h($values['quantity']??'')?>" required></label>
<label>Мақсатты қор, дана<input type="number" inputmode="numeric" min="0" max="4294967295" step="1" name="target_quantity" value="<?=h($values['target_quantity']??'')?>" placeholder="Белгіленбеген"></label>
<label>Бірлік бағасы, ₸<input type="number" inputmode="decimal" min="0" max="99999999.99" step="0.01" name="price" value="<?=h($values['price']??'')?>" required></label>
<?php } ?>
<div class="stock-overview">
<article class="stock-stat"><span>Қоймадағы қалдық</span><strong><?=$totals['quantity']?> <small>дана</small></strong><p><?=$totals['item_count']?> бөлшек атауы</p></article>
<article class="stock-stat"><span>Қордың жалпы құны</span><strong><?=h(rpInventoryMoney($totals['stock_value']))?></strong><p>Нақты қалдық × бірлік бағасы</p></article>
<article class="stock-stat stock-buy"><span>Сатып алуға қажет</span><strong><?=h(rpInventoryMoney($totals['reorder_cost']))?></strong><p><?=$totals['shortage_items']?> атау бойынша <?=$totals['shortage']?> дана</p></article>
</div>
<nav class="stock-links" aria-label="Қойма есептері"><a href="admin_report.php?section=inventory"><?=rpStaffIcon('reports')?> Қойма есебі</a><a href="admin_report.php?section=purchase"><?=rpStaffIcon('inventory')?> Сатып алу тізімі</a></nav>
<section class="staff-panel stock-add"><div class="panel-heading"><h2>Қоймаға бөлшек қосу</h2></div>
<form method="post" action="admin2.php?page=inventory" id="stock-add" class="stock-form">
<input type="hidden" name="csrf_token" value="<?=h($csrf)?>"><input type="hidden" name="action" value="add_item"><input type="hidden" name="submission" value="<?=bin2hex(random_bytes(16))?>">
<?php stockInputs($inventoryInvalid && $stockAction==='add_item' ? $stockForm : []); ?>
<button class="action" type="submit">Қосу</button></form></section>

<section class="staff-panel stock-register"><div class="panel-heading"><h2>Қоймадағы бөлшектер</h2><span class="record-count"><?=count($inventory)?> атау</span></div>
<?php if ($totals['unknown_targets']): ?><p class="stock-plan-note">Мақсатты қоры белгіленбеген бөлшек атауы — <strong><?=$totals['unknown_targets']?></strong>. Олардың сатып алу қажеттілігі әзірге есептелмейді.</p><?php endif ?>
<?php if (!$inventory): ?><p class="empty-note">Қоймаға бөлшек қосылмаған.</p><?php else: ?>
<div class="stock-columns" aria-hidden="true"><span>Бөлшек</span><span>Нақты қор</span><span>Мақсат</span><span>Бірлік бағасы</span><span>Қор құны</span><span>Жетіспейді</span><span>Сатып алу құны</span></div>
<?php foreach ($inventory as $item):
    $id = $item['id']; $isEditing = $stockAction==='update_item' && (string)$id===($stockForm['id']??'');
    $values = $inventoryInvalid && $isEditing ? $stockForm : ['item_name'=>$item['name'],'quantity'=>$item['quantity'],'target_quantity'=>$item['target_quantity'],'price'=>$item['price']];
?>
<article class="stock-record" id="stock-item-<?=$id?>">
<div class="stock-cells"><h3><?=h($item['name'])?></h3>
<div><span>Нақты қор</span><strong><?=$item['quantity']?> дана</strong></div>
<div><span>Мақсат</span><?= $item['target_quantity']===null ? '<em>Белгіленбеген</em>' : $item['target_quantity'].' дана' ?></div>
<div><span>Бірлік бағасы</span><?=h(rpInventoryMoney($item['price']))?></div>
<div><span>Қор құны</span><?=h(rpInventoryMoney($item['stock_value']))?></div>
<div><span>Жетіспейді</span><?php if ($item['shortage']===null): ?><em>—</em><?php elseif ($item['shortage']>0): ?><b class="stock-badge"><?=$item['shortage']?> дана</b><?php else: ?>0 дана<?php endif ?></div>
<div><span>Сатып алу құны</span><?= $item['reorder_cost']===null ? '<em>—</em>' : h(rpInventoryMoney($item['reorder_cost'])) ?></div></div>
<details class="stock-edit" <?= $isEditing ? 'open' : '' ?>><summary>Өзгерту</summary>
<div class="stock-controls"><form method="post" action="admin2.php?page=inventory" class="stock-form" id="stock-edit-<?=$id?>">
<input type="hidden" name="csrf_token" value="<?=h($csrf)?>"><input type="hidden" name="action" value="update_item">
<input type="hidden" name="id" value="<?=$id?>"><input type="hidden" name="version" value="<?=h($item['version'])?>">
<?php stockInputs($values); ?><button class="action" type="submit">Сақтау</button></form>
<form method="post" action="admin2.php?page=inventory" class="stock-delete" onsubmit="return confirm('Қоймадан осы бөлшекті өшіресіз бе?')">
<input type="hidden" name="csrf_token" value="<?=h($csrf)?>"><input type="hidden" name="action" value="delete_item">
<input type="hidden" name="id" value="<?=$id?>"><input type="hidden" name="version" value="<?=h($item['version'])?>">
<button type="submit">Бөлшекті өшіру</button></form></div></details></article>
<?php endforeach; endif ?></section>

<?php elseif ($page==='finance' || $page==='reports'): ?>
<section class="staff-panel<?=$page==='reports' ? ' report-paper watermarked' : ''?>"><?php if ($page==='reports'): ?><span class="paper-mark" aria-hidden="true">RepairPro</span><p class="report-issue">RepairPro <span>·</span> <?=h($localDate)?></p><?php endif ?><div class="panel-heading"><h2><?=$page==='finance' ? 'Аяқталған тапсырыстар' : 'Тапсырыстар есебі'?></h2><?php if ($page==='reports'): ?><button class="action" onclick="window.print()"><?=rpStaffIcon('print')?> Басып шығару / PDF</button><?php endif ?></div>
<div class="report-numbers"><?php if ($page==='reports'): ?><div><span>Барлық тапсырыс</span><strong><?=$totalOrders?></strong></div><?php endif ?>
<div><span>Аяқталған тапсырыс</span><strong><?=$doneOrders?></strong></div><div><span>Келісілген сома</span><strong><?=h(rpReportMoney((string)$revenue))?></strong></div></div></section>

<?php if ($page==='reports'): ?><section class="report-index" aria-label="Бөлім құжаттары">
<?php foreach (RP_REPORT_GROUPS as $group=>$entries): ?><section class="staff-panel">
  <div class="panel-heading"><h2><?=h($group)?></h2></div>
  <ul><?php foreach ($entries as $key=>$label): ?><li><a href="admin_report.php?section=<?=h($key)?>"><?=h($label)?> <?=rpStaffIcon('arrow')?></a></li><?php endforeach ?></ul>
</section><?php endforeach ?></section><?php endif ?>
<?php elseif ($page==='stages'): ?>
<section class="staff-panel"><div class="panel-heading"><h2>Жөндеу реті</h2><a class="text-link" href="?page=orders">Тапсырыстарға өту <?=rpStaffIcon('arrow')?></a></div>
<ol class="stage-list"><?php foreach(['Қабылданды','Диагностика','Жөнделуде','Тексерілуде','Дайын','Клиентке берілді'] as $stage): ?><li><?=h($stage)?></li><?php endforeach ?></ol></section>

<?php elseif ($page==='notifications'): $low=array_filter($inventory,fn($i)=>$i['shortage']!==null && $i['shortage']>0); ?>
<section class="staff-panel"><div class="panel-heading"><h2>Соңғы хабарламалар</h2></div><div class="message-list">
<?php if ($newOrders>0): ?><a href="?page=orders"><?=rpStaffIcon('orders')?><span><strong>Жаңа тапсырыстар</strong><small><?=$newOrders?> тапсырыс келіп түсті.</small></span><?=rpStaffIcon('arrow')?></a><?php endif ?>
<?php foreach($low as $i): ?><a href="?page=inventory#stock-item-<?=$i['id']?>"><?=rpStaffIcon('inventory')?><span><strong><?=h($i['name'])?></strong><small>Нақты қор <?=$i['quantity']?> дана, мақсат <?=$i['target_quantity']?> дана. Тағы <?=$i['shortage']?> дана қажет.</small></span><?=rpStaffIcon('arrow')?></a><?php endforeach ?>
<?php if($warehouse['totals']['unknown_targets']): ?><a href="?page=inventory"><?=rpStaffIcon('inventory')?><span><strong>Мақсатты қор белгіленбеген</strong><small><?=$warehouse['totals']['unknown_targets']?> бөлшек атауы үшін қор мөлшерін көрсетіңіз.</small></span><?=rpStaffIcon('arrow')?></a><?php endif ?>
<?php if(!$newOrders && !$low && !$warehouse['totals']['unknown_targets']): ?><p class="empty-note">Қазір жаңа хабарландыру жоқ.</p><?php endif ?></div></section>

<?php elseif ($page==='logs'): ?>
<section class="staff-panel"><div class="panel-heading"><h2>Әкімшілік әрекеттер</h2></div>
<?php try { $logs=$pdo->query('SELECT l.*,u.full_name FROM admin_logs l LEFT JOIN users u ON l.admin_id=u.id ORDER BY l.id DESC')->fetchAll(PDO::FETCH_ASSOC); ?>
<div class="table-wrap"><table><thead><tr><th>Әкімші</th><th>Әрекет</th><th>Уақыты</th></tr></thead><tbody>
<?php $actions=['status'=>'Тапсырыстың күйін өзгерту','assign'=>'Шебер тағайындау','add_item'=>'Қоймаға бөлшек қосу','update_item'=>'Қойма қалдығы мен бағасын өзгерту','delete_item'=>'Қоймадан бөлшек өшіру']; foreach($logs as $l): ?><tr><td><?=h($l['full_name'] ?: '#'.(int)$l['admin_id'])?></td><td><?=h($actions[$l['action_text']] ?? $l['action_text'])?></td><td><?=h($l['created_at'])?></td></tr><?php endforeach; if (!$logs) noRows(3,'Әзірге әрекет тіркелмеген.'); ?></tbody></table></div>
<?php } catch (Throwable $e) { ?><p class="empty-note">Әрекеттер журналы қолжетімсіз.</p><?php } ?></section>
<?php endif ?>
</main></div></body></html>
