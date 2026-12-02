<?php
require_once 'db2.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (
    empty($_SESSION['user_id']) ||
    ($_SESSION['role'] ?? '') !== 'admin'
) {
    header('Location: login2.php');
    exit;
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

                $s = $pdo->prepare(
                    "SELECT id FROM users WHERE id=? AND role='master'"
                );
                $s->execute([$master]);

                if ($id <= 0 || !$s->fetch()) {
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

                $s = $pdo->prepare(
                    "INSERT INTO inventory(item_name,quantity,price) VALUES(?,?,?)"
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
                    $_SESSION['user_id'],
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
$totalMasters = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='master'")->fetchColumn();

$masters = $pdo->query(
    "SELECT id,full_name,email,phone FROM users WHERE role='master' ORDER BY id DESC"
)->fetchAll(PDO::FETCH_ASSOC);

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
     ORDER BY r.id DESC"
)->fetchAll(PDO::FETCH_ASSOC);

$revenue = (float)$pdo->query(
    "SELECT COALESCE(SUM(agreed_price),0) FROM requests
     WHERE status IN ('Дайын','Клиентке берілді')"
)->fetchColumn();

$titles = [
    'dashboard'=>'Статистика және аналитика',
    'orders'=>'Тапсырыстарды басқару',
    'masters'=>'Мастерлерді басқару',
    'inventory'=>'Қойма жүйесі',
    'clients'=>'Клиенттер базасы',
    'finance'=>'Қаржы бөлімі',
    'stages'=>'Жөндеу кезеңдері',
    'notifications'=>'Хабарландырулар',
    'reports'=>'Есеп беру',
    'logs'=>'Әкімшілік бақылау'
];
?>

<!DOCTYPE html>
<html lang="kk">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>RepairPro Admin</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet">

<style>
body {background:#f1f5f9;color:#1e293b;font-family:Arial,sans-serif}
.sidebar {background:#101827;color:white;min-height:100vh;padding:24px 14px}
.logo {font-size:23px;font-weight:bold;margin-bottom:30px}
.menu a {display:flex;gap:12px;align-items:center;padding:13px 14px;color:#bdc8d9;text-decoration:none;border-radius:9px;margin-bottom:6px}
.menu a:hover,.menu a.active {background:#2563eb;color:white}
.content {padding:30px}
.topbar {background:white;padding:17px 22px;border-radius:12px;margin-bottom:24px}
.card-box {border:0;border-radius:13px;padding:22px;box-shadow:0 4px 15px #0f172a0d;height:100%}
.card-box h2 {font-weight:bold;margin:10px 0 0}
.section {background:white;padding:23px;border-radius:13px;box-shadow:0 4px 15px #0f172a0a}
.icon {font-size:24px;color:#2563eb}
.table th {background:#f8fafc;white-space:nowrap}
@media(max-width:767px){.sidebar{min-height:auto}.content{padding:14px}}
.hero-3d {
    background: linear-gradient(120deg, #101827, #243b70);
    border-radius: 18px;
    padding: 20px;
    color: white;
    display: flex;
    align-items: center;
    min-height: 300px;
    overflow: hidden;
    margin-bottom: 25px;
}

.hero-text {
    flex: 1;
    padding: 20px;
}

.hero-text h2 {
    font-size: 30px;
    font-weight: bold;
}

#hero3d {
    flex: 1;
    min-width: 0;
    height: 280px;
}

@media(max-width:700px) {
    .hero-3d {
        flex-direction: column;
    }
    #hero3d {
        width: 100%;
        height: 250px;
    }
}
</style>
</head>

<body>
<div class="container-fluid">
<div class="row">

<!-- ЖЕКЕ МӘЗІР -->
<aside class="col-md-2 sidebar">
<div class="logo"><i class="fa-solid fa-screwdriver-wrench"></i> RepairPro</div>

<nav class="menu">
<a class="<?= $page==='dashboard'?'active':'' ?>" href="?page=dashboard"><i class="fa-solid fa-chart-pie"></i> Dashboard</a>
<a class="<?= $page==='orders'?'active':'' ?>" href="?page=orders"><i class="fa-solid fa-list"></i> Тапсырыстар</a>
<a href="staff_service.php"><i class="fa-solid fa-calendar-check"></i> Сервис орталығы</a>
<a class="<?= $page==='masters'?'active':'' ?>" href="?page=masters"><i class="fa-solid fa-user-gear"></i> Мастерлер</a>
<a class="<?= $page==='inventory'?'active':'' ?>" href="?page=inventory"><i class="fa-solid fa-box"></i> Қойма</a>
<a class="<?= $page==='clients'?'active':'' ?>" href="?page=clients"><i class="fa-solid fa-users"></i> Клиенттер</a>
<a class="<?= $page==='finance'?'active':'' ?>" href="?page=finance"><i class="fa-solid fa-wallet"></i> Қаржы</a>
<a class="<?= $page==='stages'?'active':'' ?>" href="?page=stages"><i class="fa-solid fa-list-check"></i> Жөндеу кезеңдері</a>
<a class="<?= $page==='notifications'?'active':'' ?>" href="?page=notifications"><i class="fa-solid fa-bell"></i> Хабарландырулар</a>
<a class="<?= $page==='reports'?'active':'' ?>" href="?page=reports"><i class="fa-solid fa-file-pdf"></i> Есеп беру</a>
<a class="<?= $page==='logs'?'active':'' ?>" href="?page=logs"><i class="fa-solid fa-clock-rotate-left"></i> Әрекеттер тарихы</a>
<hr>
<a href="login2.php"><i class="fa-solid fa-right-from-bracket"></i> Шығу</a>
</nav>
</aside>

<!-- НЕГІЗГІ БӨЛІМ -->
<main class="col-md-10 content">

<div class="topbar d-flex justify-content-between align-items-center">
<div>
<h4 class="fw-bold mb-1"><?= h($titles[$page]) ?></h4>
<small class="text-muted">RepairPro басқару жүйесі</small>
</div>
<span class="badge bg-primary p-2">ADMIN</span>
</div>

<?php if($error): ?><div class="alert alert-danger"><?=h($error)?></div><?php endif; ?>
<?php if($success): ?><div class="alert alert-success"><?=h($success)?></div><?php endif; ?>

<?php if($page==='dashboard'): ?>
<div class="row g-3">
<?php
$stats = [
 ['Барлық тапсырыс',$totalOrders,'fa-clipboard-list'],
 ['Жаңа тапсырыс',$newOrders,'fa-bell'],
 ['Аяқталған',$doneOrders,'fa-circle-check'],
 ['Клиенттер',$totalClients,'fa-users'],
 ['Мастерлер',$totalMasters,'fa-user-gear'],
 ['Жалпы табыс',number_format($revenue,0,'.',' ').' ₸','fa-wallet']
];
foreach($stats as $st):
?>
<div class="col-sm-6 col-lg-4">
<div class="card card-box">
<i class="fa-solid <?=h($st[2])?> icon"></i>
<div class="text-muted mt-3"><?=h($st[0])?></div>
<h2><?=h($st[1])?></h2>
</div>
</div>
<?php endforeach; ?>
</div>

<div class="section mt-4">
<h5>Соңғы тапсырыстар</h5>
<div class="table-responsive">
<table class="table">
<tr><th>ID</th><th>Клиент</th><th>Құрылғы</th><th>Статус</th></tr>
<?php foreach(array_slice($requests,0,5) as $r): ?>
<tr>
<td><?= (int)$r['id'] ?></td>
<td><?=h($r['client_name'])?></td>
<td><?=h($r['device'])?></td>
<td><?=h($r['status'])?></td>
</tr>
<?php endforeach; ?>
</table>
</div>
</div>

<?php elseif($page==='orders'): ?>
<div class="section">
<h5>Барлық тапсырыстар</h5>
<div class="table-responsive">
<table class="table table-hover">
<tr><th>ID</th><th>Клиент</th><th>Құрылғы</th><th>Мәселе</th><th>Мастер</th><th>Статус</th><th>Басқару</th></tr>
<?php foreach($requests as $r): ?>
<tr>
<td><a href="staff_service.php?view=orders&amp;id=<?=(int)$r['id']?>">#<?=(int)$r['id']?></a></td>
<td><?=h($r['client_name'])?></td>
<td><?=h($r['device'])?></td>
<td><?=h($r['problem'])?></td>
<td><?=h($r['master_name']??'Тағайындалмаған')?></td>
<td><?=h($r['status'])?></td>
<td>
<form method="post" class="d-flex gap-1 mb-2">
<input type="hidden" name="csrf_token" value="<?=h($csrf)?>">
<input type="hidden" name="action" value="status">
<input type="hidden" name="id" value="<?=$r['id']?>">
<select name="status" class="form-select form-select-sm">
<?php foreach(['Жаңа','Диагностика','Жөнделуде','Тексерілуде','Дайын','Клиентке берілді'] as $s): ?>
<option <?=($r['status']===$s?'selected':'')?> value="<?=h($s)?>"><?=h($s)?></option>
<?php endforeach; ?>
</select><button class="btn btn-sm btn-primary">OK</button>
</form>
<form method="post" class="d-flex gap-1">
<input type="hidden" name="csrf_token" value="<?=h($csrf)?>">
<input type="hidden" name="action" value="assign">
<input type="hidden" name="id" value="<?=$r['id']?>">
<select name="master_id" class="form-select form-select-sm">
<?php foreach($masters as $m): ?>
<option value="<?=$m['id']?>" <?=((int)$r['master_id']===(int)$m['id']?'selected':'')?>><?=h($m['full_name'])?></option>
<?php endforeach; ?>
</select><button class="btn btn-sm btn-success">+</button>
</form>
</td>
</tr>
<?php endforeach; ?>
</table>
</div>
</div>

<?php elseif($page==='masters'): ?>
<div class="section">
<h5>Мастерлер тізімі</h5>
<table class="table">
<tr><th>ID</th><th>Аты-жөні</th><th>Email</th><th>Телефон</th><th>Тапсырыс саны</th></tr>
<?php foreach($masters as $m):
$s=$pdo->prepare("SELECT COUNT(*) FROM requests WHERE master_id=?");
$s->execute([$m['id']]);
$count=$s->fetchColumn();
?>
<tr><td><?=$m['id']?></td><td><?=h($m['full_name'])?></td><td><?=h($m['email'])?></td><td><?=h($m['phone'])?></td><td><?=$count?></td></tr>
<?php endforeach; ?>
</table>
</div>

<?php elseif($page==='inventory'): ?>
<div class="section">
<h5>Қоймаға тауар қосу</h5>
<form method="post" class="row g-2 mb-4">
<input type="hidden" name="csrf_token" value="<?=h($csrf)?>">
<input type="hidden" name="action" value="add_item">
<div class="col-md-5"><input name="item_name" class="form-control" placeholder="Бөлшек атауы" required></div>
<div class="col-md-2"><input type="number" name="quantity" class="form-control" placeholder="Саны" min="0" required></div>
<div class="col-md-3"><input type="number" name="price" class="form-control" placeholder="Бағасы" min="0" step=".01" required></div>
<div class="col-md-2"><button class="btn btn-primary w-100">Қосу</button></div>
</form>
<table class="table">
<tr><th>ID</th><th>Атауы</th><th>Саны</th><th>Бағасы</th><th>Әрекет</th></tr>
<?php foreach($inventory as $i): ?>
<tr>
<td><?=$i['id']?></td><td><?=h($i['item_name'])?></td>
<td><?=$i['quantity']?> <?php if($i['quantity']<=3): ?><span class="badge bg-danger">Аз қалды</span><?php endif; ?></td>
<td><?=h($i['price'])?> ₸</td>
<td>
<form method="post" onsubmit="return confirm('Өшіресіз бе?')">
<input type="hidden" name="csrf_token" value="<?=h($csrf)?>">
<input type="hidden" name="action" value="delete_item">
<input type="hidden" name="id" value="<?=$i['id']?>">
<button class="btn btn-sm btn-danger">Өшіру</button>
</form>
</td>
</tr>
<?php endforeach; ?>
</table>
</div>

<?php elseif($page==='clients'): ?>
<div class="section">
<h5>Клиенттер базасы</h5>
<table class="table">
<tr><th>ID</th><th>Аты-жөні</th><th>Email</th><th>Телефон</th></tr>
<?php foreach($clients as $c): ?>
<tr><td><?=$c['id']?></td><td><?=h($c['full_name'])?></td><td><?=h($c['email'])?></td><td><?=h($c['phone'])?></td></tr>
<?php endforeach; ?>
</table>
</div>

<?php elseif($page==='finance'): ?>
<div class="section">
<h5>Қаржы есебі</h5>
<div class="card card-box mt-3">
<div class="text-muted">Аяқталған тапсырыстар сомасы</div>
<h2><?=number_format($revenue,2,'.',' ')?> ₸</h2>
</div>
<p class="text-muted mt-3">Шығындар мен таза пайда үшін жеке қаржы жазбалары кестесі қажет.</p>
</div>

<?php elseif($page==='stages'): ?>
<div class="section">
<h5>Жөндеу кезеңдері</h5>
<div class="row g-3">
<?php foreach(['Қабылданды','Диагностика','Жөнделуде','Тексерілуде','Дайын','Клиентке берілді'] as $stage): ?>
<div class="col-md-4"><div class="card card-box"><i class="fa-solid fa-gears icon"></i><h5 class="mt-3"><?=h($stage)?></h5></div></div>
<?php endforeach; ?>
</div>
<p class="text-muted mt-3">Тапсырыстың нақты кезеңін өзгерту үшін «Тапсырыстар» бөліміне өтіңіз.</p>
</div>

<?php elseif($page==='notifications'): ?>
<div class="section">
<h5>Хабарландырулар</h5>
<?php if($newOrders>0): ?>
<div class="alert alert-info">Сізде <?=$newOrders?> жаңа тапсырыс бар.</div>
<?php endif; ?>
<?php
$low = array_filter($inventory,fn($i)=>(int)$i['quantity']<=3);
foreach($low as $i):
?>
<div class="alert alert-warning">Қоймада <?=h($i['item_name'])?> аз қалды: <?=$i['quantity']?> дана.</div>
<?php endforeach; ?>
<?php if($newOrders===0 && !$low): ?>
<p class="text-muted">Қазір жаңа хабарландыру жоқ.</p>
<?php endif; ?>
</div>

<?php elseif($page==='reports'): ?>
<div class="section">
<h5>Есеп беру</h5>
<p>Тапсырыстар саны: <?=$totalOrders?></p>
<p>Аяқталған тапсырыстар: <?=$doneOrders?></p>
<p>Жалпы табыс: <?=number_format($revenue,2)?> ₸</p>
<button onclick="window.print()" class="btn btn-primary"><i class="fa-solid fa-print"></i> Есепті басып шығару / PDF сақтау</button>
<p class="text-muted mt-3">Excel экспорты бұл нұсқада әлі қосылған жоқ.</p>
</div>

<?php elseif($page==='logs'): ?>
<div class="section">
<h5>Әкімшілік әрекеттер тарихы</h5>
<?php
try {
$logs=$pdo->query(
"SELECT l.*,u.full_name FROM admin_logs l
LEFT JOIN users u ON l.admin_id=u.id
ORDER BY l.id DESC"
)->fetchAll(PDO::FETCH_ASSOC);
?>
<table class="table">
<tr><th>Админ</th><th>Әрекет</th><th>Уақыты</th></tr>
<?php foreach($logs as $l): ?>
<tr><td><?=h($l['full_name'])?></td><td><?=h($l['action_text'])?></td><td><?=h($l['created_at'])?></td></tr>
<?php endforeach; ?>
</table>
<?php } catch(Throwable $e) { ?>
<p class="text-muted">Әрекеттер журналының кестесін жасау қажет.</p>
<?php } ?>
</div>
<?php endif; ?>

<footer class="text-center text-muted mt-5">
RepairPro © <?=date('Y')?> | Admin Panel
</footer>

</main>
</div>
</div>
</body>
</html>
