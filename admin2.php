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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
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

                $s = $pdo->prepare(
                    "UPDATE requests SET status=? WHERE id=?"
                );
                $s->execute([$status, $id]);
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

            elseif ($action === 'add_item') {
                $name = trim($_POST['item_name'] ?? '');
                $qty = filter_var($_POST['quantity'] ?? null, FILTER_VALIDATE_INT);
                $price = filter_var($_POST['price'] ?? null, FILTER_VALIDATE_FLOAT);

                if ($name === '' || $qty === false || $qty < 0 ||
                    $price === false || $price < 0) {
                    throw new Exception('Қойма мәліметтерін тексеріңіз');
                }

                $columns = $pdo->query("SHOW COLUMNS FROM inventory")->fetchAll(PDO::FETCH_COLUMN);
                $partColumn = in_array("item_name", $columns, true) ? "item_name" : "name";
                $s = $pdo->prepare(
                    "INSERT INTO inventory($partColumn,quantity,price) VALUES(?,?,?)"
                );
                $s->execute([$name, $qty, $price]);
                $success = 'Тауар қосылды.';
            }

            elseif ($action === 'delete_item') {
                $id = (int)($_POST['id'] ?? 0);
                $s = $pdo->prepare("DELETE FROM inventory WHERE id=?");
                $s->execute([$id]);
                $success = 'Тауар өшірілді.';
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

        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    }
}

// Негізгі статистика
$totalOrders = (int)$pdo->query("SELECT COUNT(*) FROM requests")->fetchColumn();
$newOrders = (int)$pdo->query("SELECT COUNT(*) FROM requests WHERE status='Жаңа'")->fetchColumn();
$doneOrders = (int)$pdo->query("SELECT COUNT(*) FROM requests WHERE status IN ('Дайын','Клиентке берілді')")->fetchColumn();
$totalClients = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='client'")->fetchColumn();


$masters = $pdo->query(
    "SELECT u.id,u.full_name,u.email,u.phone FROM users u
     JOIN repair_staff_access a ON a.user_id=u.id AND a.role=u.role
     WHERE u.role='master' ORDER BY u.id DESC"
)->fetchAll(PDO::FETCH_ASSOC);
$totalMasters = count($masters);

$clients = $pdo->query(
    "SELECT id,full_name,email,phone FROM users WHERE role='client' ORDER BY id DESC"
)->fetchAll(PDO::FETCH_ASSOC);

$inventory = $pdo->query(
    "SELECT * FROM inventory ORDER BY id DESC"
)->fetchAll(PDO::FETCH_ASSOC);

$requests = $pdo->query(
    "SELECT r.*, c.full_name AS client_name, m.full_name AS master_name
     FROM requests r
     LEFT JOIN users c ON r.client_id=c.id
     LEFT JOIN users m ON r.master_id=m.id
     ORDER BY r.id DESC" . ($page === 'dashboard' ? ' LIMIT 5' : '')
)->fetchAll(PDO::FETCH_ASSOC);

$revenue = (float)$pdo->query(
    "SELECT COALESCE(SUM(agreed_price),0) FROM requests
     WHERE status IN ('Дайын','Клиентке берілді')"
)->fetchColumn();

function adminStatus($value): string {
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
<?php if ($page==='reports'): ?><link rel="stylesheet" href="desktop_assets/paper.css"><?php endif ?>
<?php if ($page==='dashboard'): ?><link rel="stylesheet" href="desktop_assets/stats.css"><script defer src="desktop_assets/stats.js"></script><?php endif ?>
</head><body class="staff-app"><div class="staff-layout">
<?php rpStaffSidebar($groups, $page, '?page=dashboard', 'Әкімші кабинеті', 'logout2.php', 'Шығу'); ?>
<main class="staff-main"><div class="staff-crumb"><span>RepairPro <i>/</i> Әкімші кабинеті</span><time datetime="<?=h($today->format('Y-m-d'))?>"><?=rpStaffIcon('schedule')?> <?=h($localDate)?></time></div>
<header class="staff-title"><h1><?=h($titles[$page])?></h1>
<?php if ($page==='dashboard'): ?><a class="action" href="staff_service.php?view=intake"><?=rpStaffIcon('intake')?> QR арқылы қабылдау</a><?php endif ?>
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
  <a class="metric wide" href="?page=finance"><span class="metric-icon"><?=rpStaffIcon('finance')?></span><span>Жалпы табыс</span><strong><?=number_format($revenue,0,'.',' ')?> <small>₸</small></strong></a>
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
<div class="table-wrap"><table class="orders-table"><thead><tr><th>Нөмірі</th><th>Клиент</th><th>Құрылғы және ақау</th><th>Шебер</th><th>Күйі</th><th>Басқару</th></tr></thead><tbody>
<?php foreach($requests as $r): $id=(int)$r['id']; ?><tr>
<td><a class="order-id" href="staff_service.php?view=orders&amp;id=<?=$id?>">RP-<?=str_pad((string)$id,4,'0',STR_PAD_LEFT)?></a></td>
<td><?=h($r['client_name'])?></td><td><strong><?=h($r['device'] ?? $r['device_type'] ?? '')?></strong><small class="cell-note"><?=h($r['problem'] ?? $r['description'] ?? '')?></small></td><td><?=h($r['master_name']??'Тағайындалмаған')?></td><td><?=adminStatus($r['status'])?></td><td>
<form method="post" class="table-form"><input type="hidden" name="csrf_token" value="<?=h($csrf)?>"><input type="hidden" name="action" value="status"><input type="hidden" name="id" value="<?=$id?>">
<select name="status" aria-label="Тапсырыстың күйі"><?php foreach(['Жаңа','Диагностика','Жөнделуде','Тексерілуде','Дайын','Клиентке берілді'] as $s): ?><option <?= $r['status']===$s ? 'selected' : '' ?> value="<?=h($s)?>"><?=h($s)?></option><?php endforeach ?></select><button>Сақтау</button></form>
<form method="post" class="table-form"><input type="hidden" name="csrf_token" value="<?=h($csrf)?>"><input type="hidden" name="action" value="assign"><input type="hidden" name="id" value="<?=$id?>">
<select name="master_id" aria-label="Шебер"><?php foreach($masters as $m): ?><option value="<?=(int)$m['id']?>" <?= ((int)$r['master_id']===(int)$m['id']) ? 'selected' : '' ?>><?=h($m['full_name'])?></option><?php endforeach ?></select><button <?=!$masters ? 'disabled' : ''?>>Бекіту</button></form>
</td></tr><?php endforeach; if (!$requests) noRows(6,'Әзірге тапсырыс жоқ.'); ?>
</tbody></table></div></section>

<?php elseif ($page==='clients' || $page==='masters'):
    $isMaster = $page==='masters'; $people = $isMaster ? $masters : $clients; ?>
<section class="staff-panel"><div class="panel-heading"><h2><?=$isMaster ? 'Шеберлер тізімі' : 'Клиенттер тізімі'?></h2><span class="record-count"><?=count($people)?> адам</span></div>
<div class="table-wrap"><table><thead><tr><th>ID</th><th>Аты-жөні</th><th>Электрондық пошта</th><th>Телефон</th><?php if ($isMaster): ?><th>Тапсырыс саны</th><?php endif ?></tr></thead><tbody>
<?php foreach($people as $person): ?><tr><td class="cell-id">#<?=(int)$person['id']?></td><td><strong><?=h($person['full_name'])?></strong></td><td><?=h($person['email'])?></td><td><?=h($person['phone'])?></td>
<?php if ($isMaster): $s=$pdo->prepare('SELECT COUNT(*) FROM requests WHERE master_id=?'); $s->execute([$person['id']]); ?><td><?=(int)$s->fetchColumn()?></td><?php endif ?></tr>
<?php endforeach; if (!$people) noRows($isMaster ? 5 : 4, $isMaster ? 'Тіркелген шебер жоқ.' : 'Тіркелген клиент жоқ.'); ?>
</tbody></table></div></section>

<?php elseif ($page==='inventory'): ?>
<section class="staff-panel"><div class="panel-heading"><h2>Қоймаға бөлшек қосу</h2></div>
<form method="post" class="inventory-form"><input type="hidden" name="csrf_token" value="<?=h($csrf)?>"><input type="hidden" name="action" value="add_item">
<label>Бөлшек атауы<input name="item_name" required></label><label>Саны<input type="number" name="quantity" min="0" required></label>
<label>Бағасы, ₸<input type="number" name="price" min="0" step=".01" required></label><button class="action">Қосу</button></form></section>
<section class="staff-panel"><div class="panel-heading"><h2>Қоймадағы бөлшектер</h2><span class="record-count"><?=count($inventory)?> атау</span></div>
<div class="table-wrap"><table><thead><tr><th>ID</th><th>Атауы</th><th>Саны</th><th>Бағасы</th><th>Басқару</th></tr></thead><tbody>
<?php foreach($inventory as $i): ?><tr><td class="cell-id">#<?=(int)$i['id']?></td><td><?=h($i['item_name']??$i['name'])?></td>
<td><?=(int)$i['quantity']?> <?php if($i['quantity']<=3): ?><span class="stock-low">Аз қалды</span><?php endif ?></td>
<td><?=number_format((float)$i['price'],2,'.',' ')?> ₸</td><td><form method="post" onsubmit="return confirm('Өшіресіз бе?')">
<input type="hidden" name="csrf_token" value="<?=h($csrf)?>"><input type="hidden" name="action" value="delete_item"><input type="hidden" name="id" value="<?=(int)$i['id']?>"><button class="delete-btn">Өшіру</button></form></td></tr>
<?php endforeach; if (!$inventory) noRows(5,'Қоймаға бөлшек қосылмаған.'); ?></tbody></table></div></section>

<?php elseif ($page==='finance' || $page==='reports'): ?>
<section class="staff-panel<?=$page==='reports' ? ' report-paper watermarked' : ''?>"><?php if ($page==='reports'): ?><span class="paper-mark" aria-hidden="true">RepairPro</span><p class="report-issue">RepairPro <span>·</span> <?=h($localDate)?></p><?php endif ?><div class="panel-heading"><h2><?=$page==='finance' ? 'Аяқталған тапсырыстар' : 'Тапсырыстар есебі'?></h2><?php if ($page==='reports'): ?><button class="action" onclick="window.print()"><?=rpStaffIcon('print')?> Басып шығару / PDF</button><?php endif ?></div>
<div class="report-numbers"><?php if ($page==='reports'): ?><div><span>Барлық тапсырыс</span><strong><?=$totalOrders?></strong></div><?php endif ?>
<div><span>Аяқталған тапсырыс</span><strong><?=$doneOrders?></strong></div><div><span>Жалпы табыс</span><strong><?=number_format($revenue,2,'.',' ')?> ₸</strong></div></div></section>

<?php elseif ($page==='stages'): ?>
<section class="staff-panel"><div class="panel-heading"><h2>Жөндеу реті</h2><a class="text-link" href="?page=orders">Тапсырыстарға өту <?=rpStaffIcon('arrow')?></a></div>
<ol class="stage-list"><?php foreach(['Қабылданды','Диагностика','Жөнделуде','Тексерілуде','Дайын','Клиентке берілді'] as $stage): ?><li><?=h($stage)?></li><?php endforeach ?></ol></section>

<?php elseif ($page==='notifications'): $low=array_filter($inventory,fn($i)=>(int)$i['quantity']<=3); ?>
<section class="staff-panel"><div class="panel-heading"><h2>Соңғы хабарламалар</h2></div><div class="message-list">
<?php if ($newOrders>0): ?><a href="?page=orders"><?=rpStaffIcon('orders')?><span><strong>Жаңа тапсырыстар</strong><small><?=$newOrders?> тапсырыс келіп түсті.</small></span><?=rpStaffIcon('arrow')?></a><?php endif ?>
<?php foreach($low as $i): ?><a href="?page=inventory"><?=rpStaffIcon('inventory')?><span><strong><?=h($i['item_name'] ?? $i['name'])?></strong><small>Қоймада <?=(int)$i['quantity']?> дана қалды.</small></span><?=rpStaffIcon('arrow')?></a><?php endforeach ?>
<?php if(!$newOrders && !$low): ?><p class="empty-note">Қазір жаңа хабарландыру жоқ.</p><?php endif ?></div></section>

<?php elseif ($page==='logs'): ?>
<section class="staff-panel"><div class="panel-heading"><h2>Әкімшілік әрекеттер</h2></div>
<?php try { $logs=$pdo->query('SELECT l.*,u.full_name FROM admin_logs l LEFT JOIN users u ON l.admin_id=u.id ORDER BY l.id DESC')->fetchAll(PDO::FETCH_ASSOC); ?>
<div class="table-wrap"><table><thead><tr><th>Әкімші</th><th>Әрекет</th><th>Уақыты</th></tr></thead><tbody>
<?php $actions=['status'=>'Тапсырыстың күйін өзгерту','assign'=>'Шебер тағайындау','add_item'=>'Қоймаға бөлшек қосу','delete_item'=>'Қоймадан бөлшек өшіру']; foreach($logs as $l): ?><tr><td><?=h($l['full_name'] ?: '#'.(int)$l['admin_id'])?></td><td><?=h($actions[$l['action_text']] ?? $l['action_text'])?></td><td><?=h($l['created_at'])?></td></tr><?php endforeach; if (!$logs) noRows(3,'Әзірге әрекет тіркелмеген.'); ?></tbody></table></div>
<?php } catch (Throwable $e) { ?><p class="empty-note">Әрекеттер журналы қолжетімсіз.</p><?php } ?></section>
<?php endif ?>
</main></div></body></html>