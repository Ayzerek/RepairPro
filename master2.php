<?php
require_once 'db2.php';
require_once __DIR__ . '/repair_service.php';
require_once __DIR__ . '/payment_service.php';
require_once __DIR__ . '/desktop_assets/payment_view.php';

require_once __DIR__.'/auth.php';
$viewer = rpRequireRoles($pdo, ['master']);
$master_id = $viewer['id'];
$message = $_SESSION['repair_offer_notice'] ?? '';
unset($_SESSION['repair_offer_notice']);
$offerError = '';

$hasOffers = (bool)$pdo->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'offers'")->fetchColumn();
// 1. Шебер баға ұсынады
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_offer'])) {
    try {
        paySendOffer($pdo, (int)($_POST['request_id'] ?? 0),
            is_string($_POST['price'] ?? null) ? $_POST['price'] : '',
            is_string($_POST['comment'] ?? null) ? $_POST['comment'] : '',
            is_string($_POST['csrf'] ?? null) ? $_POST['csrf'] : '');
        $_SESSION['repair_offer_notice'] = 'Баға ұсынысы клиентке жіберілді.';
        header('Location: master2.php', true, 303);
        exit;
    } catch (RepairServiceError $e) {
        http_response_code($e->getCode());
        $offerError = $e->getMessage();
    }
}

// 2. Шебер Диагностика сақтайды
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_diagnosis'])) {
    $req_id = (int)$_POST['request_id'];
    $diagnosis_note = trim($_POST['diagnosis_note']);

    try {
        payCheckCsrf($_POST['csrf'] ?? null);
        repairTransaction($pdo, function () use ($pdo, $req_id, $master_id, $diagnosis_note) {
            repairLockStatusChange($pdo, $req_id, 'Диагностика жасалды', $master_id);
            repairStatement($pdo, "UPDATE requests SET diagnosis_note=?, status='Диагностика жасалды' WHERE id=?", [$diagnosis_note, $req_id]);
        });
        $message = 'Диагностика нәтижесі сақталды!';
    } catch (RepairServiceError $e) {
        http_response_code($e->getCode());
        $offerError = $e->getMessage();
    }
}

// 3. Жөндеуді Аяқтау
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['finish_req'])) {
    try {
        payCheckCsrf($_POST['csrf'] ?? null);
        $req_id = (int)$_POST['finish_req'];
        repairTransaction($pdo, function () use ($pdo, $req_id, $master_id) {
            repairLockStatusChange($pdo, $req_id, 'Дайын', $master_id);
            repairStatement($pdo, "UPDATE requests SET status='Дайын' WHERE id=?", [$req_id]);
        });
        $message = 'Тапсырыс дайын деп белгіленді!';
    } catch (RepairServiceError $e) {
        http_response_code($e->getCode());
        $offerError = $e->getMessage();
    }
}

// 4. Складқа жаңа деталь қосу
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_inventory'])) {
    $item_name = trim($_POST['item_name']);
    $quantity = (int)$_POST['quantity'];
    $price = (float)$_POST['price'];

    if (!empty($item_name) && $quantity > 0) {
        $columns = $pdo->query("SHOW COLUMNS FROM inventory")->fetchAll(PDO::FETCH_COLUMN);
        $nameColumn = in_array('name', $columns, true) ? 'name' : 'item_name';
        $stmt = $pdo->prepare("INSERT INTO inventory ($nameColumn, quantity, price) VALUES (?, ?, ?)");
        $stmt->execute([$item_name, $quantity, $price]);
        $message = 'Қоймаға бөлшек қосылды!';
    }
}

// 5. Чат
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_msg'])) {
    $req_id = (int)$_POST['request_id'];
    $msg_text = trim($_POST['message']);
    if (!empty($msg_text)) {
        $stmt = $pdo->prepare("INSERT INTO messages (request_id, sender_id, message) VALUES (?, ?, ?)");
        $stmt->execute([$req_id, $master_id, $msg_text]);
        header("Location: master2.php?chat=$req_id");
        exit;
    }
}

// Тапсырыстарды алу
$stmt = $pdo->query("SELECT r.*, p.price_set_at, p.owner_price, u.full_name as client_name, u.phone as client_phone
    FROM requests r JOIN users u ON r.client_id = u.id LEFT JOIN repair_payments p ON p.request_id=r.id ORDER BY r.created_at DESC");
$requests = $stmt->fetchAll();
foreach ($requests as &$requestRow) {
    $requestRow['status'] = repairCanonicalStatus((string)$requestRow['status']);
}
unset($requestRow);
$hasMessages = (bool)$pdo->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'messages'")->fetchColumn();


// Статистика есептеу
$total_count = count($requests);
$new_count = 0;
$diag_count = 0;
$in_progress_count = 0;
$done_count = 0;
$total_revenue = 0;

foreach ($requests as $r) {
    if ($r['status'] === 'Жаңа') $new_count++;
    if ($r['status'] === 'Диагностика жасалды') $diag_count++;
    if ($r['status'] === 'Жөнделуде' || $r['status'] === 'Орындалуда' || $r['status'] === 'Алып келуді күтуде') $in_progress_count++;
    if (in_array($r['status'], ['Дайын', 'Клиентке берілді'], true)) {
        $done_count++;
        if (!rpPayNeedsPrice($r)) $total_revenue += $r['agreed_price'];
    }
}

// 10% Шеберге, 90% Компанияға
$master_share = $total_revenue * 0.10;
$company_share = $total_revenue * 0.90;

// Складтағы бөлшектерді алу
$inventory_stmt = $pdo->query("SELECT * FROM inventory ORDER BY created_at DESC");
$inventory_items = $inventory_stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="kk">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Шебер кабинеті · RepairPro</title>
    <link rel="stylesheet" href="desktop_assets/vendor/bootstrap/bootstrap.min.css">
    <link rel="stylesheet" href="desktop_assets/vendor/fontawesome/css/fontawesome.min.css">
    <link rel="stylesheet" href="desktop_assets/vendor/fontawesome/css/solid.min.css">
    <link rel="stylesheet" href="desktop_assets/theme.css">
    <link rel="stylesheet" href="desktop_assets/cabinets.css">
<link rel="stylesheet" href="desktop_assets/stats.css"><script defer src="desktop_assets/stats.js"></script>
</head>
<body class="rp-cabinet cab-master">

<header class="cab-header"><div class="cab-wrap cab-top">
        <a class="cab-brand" href="master2.php"><span class="rp-symbol" aria-hidden="true"></span>RepairPro</a>
        <nav class="cab-navigation" aria-label="Кабинет бөлімдері"><a href="master2.php" aria-current="page">Шолу</a><a href="staff_service.php">Сервис орталығы</a><a href="master_documents.php">Құжаттар</a></nav>
        <div class="cab-account"><span class="cab-user"><i class="fa-solid fa-circle-user" aria-hidden="true"></i><?=htmlspecialchars($_SESSION['full_name'] ?? '', ENT_QUOTES, 'UTF-8')?></span>
        <a href="logout2.php" class="cab-exit"><i class="fa-solid fa-arrow-right-from-bracket" aria-hidden="true"></i><span>Шығу</span></a></div>
    </div></header>

<main class="cab-wrap cab-main">
    <div class="cab-hero"><div><p class="cab-role">Шебер кабинеті</p><h1>Жұмыс үстелі</h1></div><a class="btn cab-action" href="staff_service.php?view=orders"><i class="fa-solid fa-clipboard-list" aria-hidden="true"></i>Қабылдау кезегі</a></div>
    <?php if ($message): ?><div class="alert alert-success border-0 shadow-sm mb-4"><i class="fa-solid fa-circle-check me-2"></i><?=htmlspecialchars($message, ENT_QUOTES, 'UTF-8')?></div><?php endif; ?>
    <?php if ($offerError !== ''): ?><p role="alert" class="alert alert-warning"><?=htmlspecialchars($offerError, ENT_QUOTES, 'UTF-8')?></p><?php endif; ?>

    <!-- СТАТИСТИКА НӘТИЖЕЛЕРІ (DASHBOARD) -->
    <section class="cab-kpis" aria-label="Жөндеу көрсеткіштері">
        <article class="cab-kpi dark"><div class="cab-kpi-title"><i class="fa-solid fa-layer-group" aria-hidden="true"></i><span>Барлық өтінімдер</span></div><div class="cab-kpi-val"><?= (int)$total_count ?></div></article>
        <article class="cab-kpi sage"><div class="cab-kpi-title"><i class="fa-solid fa-screwdriver-wrench" aria-hidden="true"></i><span>Жұмыс кезегі</span></div><div class="cab-kpi-val"><?= (int)$in_progress_count ?></div><p>Жаңа <?= (int)$new_count ?> · Диагностика <?= (int)$diag_count ?></p></article>
        <article class="cab-kpi plain"><div class="cab-kpi-title"><i class="fa-solid fa-circle-check" aria-hidden="true"></i><span>Дайын өтінімдер</span></div><div class="cab-kpi-val"><?= (int)$done_count ?></div></article>
        <article class="cab-kpi cream"><div class="cab-kpi-title"><i class="fa-solid fa-wallet" aria-hidden="true"></i><span>Шебер үлесі · 10%</span></div><div class="cab-kpi-val"><?= number_format($master_share, 0, '', ' ') ?> <small>₸</small></div><p>Компания · 90% · <?= number_format($company_share, 0, '', ' ') ?> ₸</p></article>
    </section>
    <?php if (!isset($_GET['chat'])) require __DIR__.'/desktop_assets/stats.php'; ?>
    <ul class="nav nav-pills mb-4 bg-white p-2 rounded-3 shadow-sm" id="pills-tab" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link active fw-bold" aria-controls="orders" id="orders-tab" data-bs-toggle="pill" data-bs-target="#orders" type="button"><i class="fa-solid fa-list-check me-2"></i>Тапсырыстар</button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link fw-bold" aria-controls="warehouse" id="warehouse-tab" data-bs-toggle="pill" data-bs-target="#warehouse" type="button"><i class="fa-solid fa-warehouse me-2"></i>Қойма</button>
        </li>
    </ul>

    <div class="tab-content" id="pills-tabContent">
        <!-- ВКАЛАДКА 1: ТАПСЫРЫСТАР -->
        <div class="tab-pane fade show active" id="orders">
            <?php if ($hasMessages && isset($_GET['chat'])):
                $chat_req_id = (int)$_GET['chat'];
                $msgs = $pdo->prepare("SELECT m.*, u.full_name FROM messages m JOIN users u ON m.sender_id = u.id WHERE m.request_id = ? ORDER BY m.created_at ASC");
                $msgs->execute([$chat_req_id]);
                $chat_data = $msgs->fetchAll();
            ?>
                <!-- ЧАТ -->
                <div class="card card-custom p-4 bg-white">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h5 class="fw-bold m-0"><i class="fa-solid fa-comments text-success me-2"></i>Клиентпен чат (Тапсырыс #<?=$chat_req_id?>)</h5>
                        <a href="master2.php" class="btn btn-sm btn-outline-secondary">Артқа</a>
                    </div>
                    <div class="chat-box mb-3">
                        <?php if (empty($chat_data)): ?><div class="text-center text-muted small py-4">Хабарламалар жоқ.</div><?php endif; ?>
                        <?php foreach($chat_data as $m): ?>
                            <div class="msg <?=$m['sender_id']==$master_id ? 'msg-my' : 'msg-other'?>">
                                <div class="small fw-bold"><?=$m['full_name']?></div>
                                <div><?=htmlspecialchars($m['message'])?></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <form method="POST" class="d-flex gap-2">
                        <input type="hidden" name="request_id" value="<?=$chat_req_id?>">
                        <input type="text" name="message" class="form-control" placeholder="Хабарлама жазыңыз..." required>
                        <button type="submit" name="send_msg" aria-label="Хабарламаны жіберу" class="btn btn-success"><i class="fa-solid fa-paper-plane"></i></button>
                    </form>
                </div>
            <?php else: ?>
                <div class="card card-custom p-4 bg-white">
                    <h5 class="fw-bold mb-4"><i class="fa-solid fa-briefcase text-primary me-2"></i>Жөндеу кезегі</h5>
                    <?php if (!$requests): ?><p class="cab-empty">Қазір жөндеуге өтінім жоқ.</p><?php endif; ?>
                    <div class="row g-3">
                        <?php foreach ($requests as $req): ?>
                            <div class="col-md-6">
                                <div class="border rounded-3 p-3 position-relative bg-light cab-request <?=$req['master_id']==$master_id ? 'border-success' : ''?>">

                                    <div class="d-flex justify-content-between align-items-center mb-2">
                                        <h6 class="fw-bold text-dark m-0"><?php if (empty($req['master_id']) || $req['master_id']==$master_id): ?><a href="staff_service.php?view=orders&amp;id=<?=(int)$req['id']?>">#<?=(int)$req['id']?></a><?php else: ?>#<?=(int)$req['id']?><?php endif ?> <?=htmlspecialchars($req['device'] ?? $req['device_type'] ?? '')?></h6>
                                        <span class="badge bg-primary"><?=htmlspecialchars($req['status'], ENT_QUOTES, 'UTF-8')?></span>
                                    </div>
                                    <p class="small text-muted mb-1"><strong>Клиент:</strong> <?=htmlspecialchars($req['client_name'])?> (<?=htmlspecialchars((string)$req['client_phone'], ENT_QUOTES, 'UTF-8')?>)</p>
                                    <p class="small text-secondary mb-1"><strong>Сипаттамасы:</strong> <?=htmlspecialchars($req['problem'] ?? $req['description'] ?? '')?></p>

                                    <?php if ($req['bring_date']): ?>
                                        <p class="small text-danger mb-2"><i class="fa-solid fa-calendar-day me-1"></i>Алып келу мерзімі: <strong><?=date('d.m.Y H:i', strtotime($req['bring_date']))?></strong></p>
                                    <?php endif; ?>

                                    <?php if (!empty($req['image_path'])): ?>
                                        <div class="mb-2"><a href="<?=$req['image_path']?>" target="_blank" class="btn btn-sm btn-outline-info"><i class="fa-solid fa-image me-1"></i>Суретті көру</a></div>
                                    <?php endif; ?>

                                    <!-- Егер Тапсырыс Жаңа болса -->
                                    <?php if ($hasOffers && empty($req['payment_required']) && $req['status'] === 'Жаңа'): ?>
                                        <form method="POST" class="mt-3 bg-white p-2 rounded border">
                                            <input type="hidden" name="csrf" value="<?=htmlspecialchars(payCsrf(), ENT_QUOTES, 'UTF-8')?>">
                                            <input type="hidden" name="request_id" value="<?=$req['id']?>">
                                            <div class="input-group input-group-sm mb-2">
                                                <input type="number" name="price" min="0.01" max="99999999.99" step="0.01" class="form-control" placeholder="Баға ұсыну (₸)" required>
                                                <button type="submit" name="send_offer" class="btn btn-warning fw-bold">Жіберу</button>
                                            </div>
                                            <input type="text" name="comment" maxlength="1000" class="form-control form-control-sm" placeholder="Түсіндірме">
                                        </form>

                                    <!-- Егер Алып келуді күтуде болса -> ДИАГНОСТИКА -->
                                    <?php elseif ($req['master_id'] == $master_id && $req['status'] === 'Алып келуді күтуде'): ?>
                                        <form method="POST" class="mt-3 bg-white p-2 rounded border">
                                            <input type="hidden" name="csrf" value="<?=htmlspecialchars(payCsrf(), ENT_QUOTES, 'UTF-8')?>">
                                            <input type="hidden" name="request_id" value="<?=$req['id']?>">
                                            <label class="form-label small fw-bold text-dark"><i class="fa-solid fa-stethoscope me-1 text-danger"></i>Диагностика ақауларын жазу:</label>
                                            <textarea name="diagnosis_note" class="form-control form-control-sm mb-2" rows="2" placeholder="Экран сынған, платада ақау бар..." required></textarea>
                                            <button type="submit" name="save_diagnosis" class="btn btn-sm btn-primary w-100 fw-bold">Диагностиканы сақтау</button>
                                        </form>

                                    <!-- Басқа кезеңдерде -->
                                    <?php elseif ($req['master_id'] == $master_id): ?>
                                        <div class="mt-3 bg-white p-2 rounded border">
                                            <div class="small fw-bold mb-1"><?=htmlspecialchars(rpPayOrderPrice($req), ENT_QUOTES, 'UTF-8')?></div>
                                            <?php if (!rpPayNeedsPrice($req)): ?>
                                                <div class="small text-muted mb-2">
                                                    Шебер сыйақысы (10%): <strong><?=number_format($req['agreed_price']*0.10, 0, '', ' ')?> ₸</strong>
                                                </div>
                                            <?php endif; ?>

                                            <div class="d-flex justify-content-between align-items-center mt-2">
                                                <a href="master_documents.php?id=<?=(int)$req['id']?>" class="btn btn-sm btn-outline-dark"><i class="fa-solid fa-file-invoice me-1"></i>Жұмыс парағы</a>
                                                <?php if (in_array($req['status'], ['Дайын','Клиентке берілді'], true)): ?><a href="act2.php?type=completion&amp;id=<?=(int)$req['id']?>" class="btn btn-sm btn-outline-dark">Алу актісі</a><?php endif; ?>
                                                <?php if ($hasMessages): ?><a href="master2.php?chat=<?=$req['id']?>" class="btn btn-sm btn-primary"><i class="fa-solid fa-comments me-1"></i>Чат</a><?php endif; ?>
                                                <?php if (!in_array($req['status'], ['Дайын','Клиентке берілді'], true)): ?>
                                                    <form method="post" class="d-inline">
                                                        <input type="hidden" name="csrf" value="<?=htmlspecialchars(payCsrf(), ENT_QUOTES, 'UTF-8')?>">
                                                        <button name="finish_req" value="<?=(int)$req['id']?>" class="btn btn-sm btn-success fw-bold"><i class="fa-solid fa-check me-1"></i>Дайын ету</button>
                                                    </form>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    <?php endif; ?>

                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>

        <!-- ВКАЛАДКА 2: СКЛАД (ҚОЙМА) -->
        <div class="tab-pane fade" id="warehouse">
            <div class="row g-4">
                <!-- Жаңа бөлшек қосу -->
                <div class="col-lg-4">
                    <div class="card card-custom p-4 bg-white">
                        <h6 class="fw-bold mb-3"><i class="fa-solid fa-plus-circle text-primary me-2"></i>Қоймаға бөлшек қосу</h6>
                        <form method="POST">
                            <div class="mb-3">
                                <label class="form-label small fw-bold">Бөлшек атауы</label>
                                <input type="text" name="item_name" class="form-control" required placeholder="Мысалы: iPhone 11 Батарея">
                            </div>
                            <div class="mb-3">
                                <label class="form-label small fw-bold">Саны, дана</label>
                                <input type="number" name="quantity" class="form-control" required placeholder="5">
                            </div>
                            <div class="mb-3">
                                <label class="form-label small fw-bold">Бағасы (₸)</label>
                                <input type="number" name="price" class="form-control" required placeholder="12000">
                            </div>
                            <button type="submit" name="add_inventory" class="btn btn-primary w-100 fw-bold"><i class="fa-solid fa-save me-2"></i>Сақтау</button>
                        </form>
                    </div>
                </div>

                <!-- Бөлшектер тізімі -->
                <div class="col-lg-8">
                    <div class="card card-custom p-4 bg-white">
                        <h6 class="fw-bold mb-3"><i class="fa-solid fa-boxes-stacked me-2"></i>Қоймадағы бөлшектер</h6>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle">
                                <thead class="table-light">
                                    <tr>
                                        <th>#</th>
                                        <th>Бөлшек атауы</th>
                                        <th>Саны</th>
                                        <th>Бағасы</th>
                                        <th>Түскен күні</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($inventory_items)): ?>
                                        <tr><td colspan="5" class="text-center text-muted">Қоймаға бөлшек қосылмаған.</td></tr>
                                    <?php else: ?>
                                        <?php foreach ($inventory_items as $idx => $item): ?>
                                            <tr>
                                                <td><?=$idx+1?></td>
                                                <td class="fw-bold text-dark"><?=htmlspecialchars($item['name'] ?? $item['item_name'] ?? '')?></td>
                                                <td><span class="badge bg-info text-dark"><?=$item['quantity']?> дана</span></td>
                                                <td class="fw-bold text-success"><?=number_format($item['price'], 0, '', ' ')?> ₸</td>
                                                <td class="small text-muted"><?=date('d.m.Y', strtotime($item['created_at']))?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</main>
<script src="desktop_assets/vendor/bootstrap/bootstrap.bundle.min.js"></script>
</body>
</html>
