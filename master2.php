<?php
require_once 'db2.php';

if (session_status() !== PHP_SESSION_ACTIVE) session_start();

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'master') {
    header('Location: login2.php');
    exit;
}

$master_id = $_SESSION['user_id'];
$message = '';

// 1. РЁРµР±РµСЂ Р±Р°Т“Р° Т±СЃС‹РЅР°РґС‹
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_offer'])) {
    $req_id = (int)$_POST['request_id'];
    $price = (float)$_POST['price'];
    $comment = trim($_POST['comment']);

    if ($price > 0) {
        $stmt = $pdo->prepare("INSERT INTO offers (request_id, master_id, price, comment) VALUES (?, ?, ?, ?)");
        $stmt->execute([$req_id, $master_id, $price, $comment]);
        $message = 'Р‘Р°Т“Р° Т±СЃС‹РЅС‹СЃС‹ Р¶С–Р±РµСЂС–Р»РґС–!';
    }
}

// 2. РЁРµР±РµСЂ Р”РёР°РіРЅРѕСЃС‚РёРєР° СЃР°Т›С‚Р°Р№РґС‹
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_diagnosis'])) {
    $req_id = (int)$_POST['request_id'];
    $diagnosis_note = trim($_POST['diagnosis_note']);

    $stmt = $pdo->prepare("UPDATE requests SET diagnosis_note = ?, status = 'Р”РёР°РіРЅРѕСЃС‚РёРєР° Р¶Р°СЃР°Р»РґС‹' WHERE id = ?");
    $stmt->execute([$diagnosis_note, $req_id]);
    $message = 'Р”РёР°РіРЅРѕСЃС‚РёРєР° РЅУ™С‚РёР¶РµСЃС– СЃР°Т›С‚Р°Р»РґС‹!';
}

// 3. Р–У©РЅРґРµСѓРґС– РђСЏТ›С‚Р°Сѓ
if (isset($_GET['finish_req'])) {
    $req_id = (int)$_GET['finish_req'];
    $pdo->prepare("UPDATE requests SET status = 'Р”Р°Р№С‹РЅ' WHERE id = ?")->execute([$req_id]);
    $message = 'РўР°РїСЃС‹СЂС‹СЃ РґР°Р№С‹РЅ РґРµРї Р±РµР»РіС–Р»РµРЅРґС–!';
}

// 4. РЎРєР»Р°РґТ›Р° Р¶Р°ТЈР° РґРµС‚Р°Р»СЊ Т›РѕСЃСѓ
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_inventory'])) {
    $item_name = trim($_POST['item_name']);
    $quantity = (int)$_POST['quantity'];
    $price = (float)$_POST['price'];

    if (!empty($item_name) && $quantity > 0) {
        $stmt = $pdo->prepare("INSERT INTO inventory (item_name, quantity, price) VALUES (?, ?, ?)");
        $stmt->execute([$item_name, $quantity, $price]);
        $message = 'РЎРєР»Р°РґТ›Р° Р±У©Р»С€РµРє СЃУ™С‚С‚С– Т›РѕСЃС‹Р»РґС‹!';
    }
}

// 5. Р§Р°С‚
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

// РўР°РїСЃС‹СЂС‹СЃС‚Р°СЂРґС‹ Р°Р»Сѓ
$stmt = $pdo->query("SELECT r.*, u.full_name as client_name, u.phone as client_phone FROM requests r JOIN users u ON r.client_id = u.id ORDER BY r.created_at DESC");
$requests = $stmt->fetchAll();

// РЎС‚Р°С‚РёСЃС‚РёРєР° РµСЃРµРїС‚РµСѓ
$total_count = count($requests);
$new_count = 0;
$diag_count = 0;
$in_progress_count = 0;
$done_count = 0;
$total_revenue = 0;

foreach ($requests as $r) {
    if ($r['status'] === 'Р–Р°ТЈР°') $new_count++;
    if ($r['status'] === 'Р”РёР°РіРЅРѕСЃС‚РёРєР° Р¶Р°СЃР°Р»РґС‹') $diag_count++;
    if ($r['status'] === 'Р–У©РЅРґРµР»СѓРґРµ' || $r['status'] === 'РћСЂС‹РЅРґР°Р»СѓРґР°' || $r['status'] === 'РђР»С‹Рї РєРµР»СѓРґС– РєТЇС‚СѓРґРµ') $in_progress_count++;
    if ($r['status'] === 'Р”Р°Р№С‹РЅ') {
        $done_count++;
        $total_revenue += $r['agreed_price'];
    }
}

// 10% РЁРµР±РµСЂРіРµ, 90% РљРѕРјРїР°РЅРёСЏТ“Р°
$master_share = $total_revenue * 0.10;
$company_share = $total_revenue * 0.90;

// РЎРєР»Р°РґС‚Р°Т“С‹ Р±У©Р»С€РµРєС‚РµСЂРґС– Р°Р»Сѓ
$inventory_stmt = $pdo->query("SELECT * FROM inventory ORDER BY created_at DESC");
$inventory_items = $inventory_stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="kk">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>РЁРµР±РµСЂ РљР°Р±РёРЅРµС‚С– & РђРЅР°Р»РёС‚РёРєР°</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        body { background-color: #f1f5f9; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
        .navbar-custom { background: #0f172a; }
        .card-custom { border: none; border-radius: 16px; box-shadow: 0 4px 15px rgba(0,0,0,0.05); }
        .stat-card { border: none; border-radius: 16px; color: #fff; transition: transform 0.2s; }
        .stat-card:hover { transform: translateY(-3px); }
        .bg-gradient-blue { background: linear-gradient(135deg, #3b82f6, #1d4ed8); }
        .bg-gradient-orange { background: linear-gradient(135deg, #f97316, #c2410c); }
        .bg-gradient-purple { background: linear-gradient(135deg, #a855f7, #6b21a8); }
        .bg-gradient-green { background: linear-gradient(135deg, #10b981, #047857); }
        .chat-box { height: 320px; overflow-y: auto; background: #e2e8f0; border-radius: 12px; padding: 15px; }
        .msg { max-width: 75%; padding: 8px 14px; border-radius: 12px; margin-bottom: 10px; }
        .msg-my { background: #10b981; color: #fff; margin-left: auto; }
        .msg-other { background: #fff; color: #0f172a; }
        .nav-pills .nav-link.active { background-color: #3b82f6; border-radius: 10px; }
    </style>
</head>
<body>

<nav class="navbar navbar-dark navbar-custom py-3 mb-4">
    <div class="container">
        <a class="navbar-brand fw-bold" href="master2.php"><i class="fa-solid fa-screwdriver-wrench text-warning me-2"></i> РЁРµР±РµСЂ РџР°РЅРµР»С–</a>
        <div class="d-flex align-items-center gap-3 text-light">
            <span><i class="fa-solid fa-user-gear text-warning me-1"></i> <?=htmlspecialchars($_SESSION['full_name'])?></span>
            <a href="staff_service.php" class="btn btn-outline-light btn-sm rounded-pill">Сервис орталығы</a>
            <a href="logout2.php" class="btn btn-outline-light btn-sm rounded-pill"><i class="fa-solid fa-right-from-bracket"></i> РЁС‹Т“Сѓ</a>
        </div>
    </div>
</nav>

<div class="container pb-5">
    <?php if ($message): ?><div class="alert alert-success border-0 shadow-sm mb-4"><i class="fa-solid fa-circle-check me-2"></i><?=$message?></div><?php endif; ?>

    <!-- РЎРўРђРўРРЎРўРРљРђ РќУРўРР–Р•Р›Р•Р Р† (DASHBOARD) -->
    <div class="row g-3 mb-4">
        <div class="col-md-3">
            <div class="card stat-card bg-gradient-blue p-3">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <div class="small text-white-50 fw-bold">Р‘РђР Р›Р«Тљ РўРђРџРЎР«Р Р«РЎ</div>
                        <h3 class="fw-bold m-0"><?=$total_count?></h3>
                    </div>
                    <i class="fa-solid fa-boxes-stacked fs-1 opacity-50"></i>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card stat-card bg-gradient-orange p-3">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <div class="small text-white-50 fw-bold">ТљРђР™ РљР•Р—Р•ТўР”Р•?</div>
                        <div class="small mt-1">
                            Р–Р°ТЈР°: <strong><?=$new_count?></strong> | Р”РёР°Рі: <strong><?=$diag_count?></strong><br>
                            Р–У©РЅРґРµР»СѓРґРµ: <strong><?=$in_progress_count?></strong>
                        </div>
                    </div>
                    <i class="fa-solid fa-spinner fs-1 opacity-50"></i>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card stat-card bg-gradient-green p-3">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <div class="small text-white-50 fw-bold">Р”РђР™Р«Рќ РўРђРџРЎР«Р Р«РЎ</div>
                        <h3 class="fw-bold m-0"><?=$done_count?></h3>
                    </div>
                    <i class="fa-solid fa-circle-check fs-1 opacity-50"></i>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card stat-card bg-gradient-purple p-3">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <div class="small text-white-50 fw-bold">РўРђР‘Р«РЎ Р‘УЁР›Р†РќР†РЎР†</div>
                        <div class="small mt-1">
                            РЁРµР±РµСЂ (10%): <strong class="text-warning"><?=number_format($master_share, 0, '', ' ')?> в‚ё</strong><br>
                            РљРѕРјРїР°РЅРёСЏ (90%): <strong><?=number_format($company_share, 0, '', ' ')?> в‚ё</strong>
                        </div>
                    </div>
                    <i class="fa-solid fa-wallet fs-1 opacity-50"></i>
                </div>
            </div>
        </div>
    </div>

    <!-- РўРђР‘ Р’Р«Р‘РћР : РўРђРџРЎР«Р Р«РЎРўРђР  РќР•РњР•РЎР• РЎРљР›РђР” -->
    <ul class="nav nav-pills mb-4 bg-white p-2 rounded-3 shadow-sm" id="pills-tab" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link active fw-bold" id="orders-tab" data-bs-toggle="pill" data-bs-target="#orders" type="button"><i class="fa-solid fa-list-check me-2"></i>РўР°РїСЃС‹СЂС‹СЃС‚Р°СЂРґС‹ Р‘Р°СЃТ›Р°СЂСѓ</button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link fw-bold" id="warehouse-tab" data-bs-toggle="pill" data-bs-target="#warehouse" type="button"><i class="fa-solid fa-warehouse me-2"></i>ТљРѕР№РјР° (РЎРєР»Р°Рґ)</button>
        </li>
    </ul>

    <div class="tab-content" id="pills-tabContent">
        <!-- Р’РљРђР›РђР”РљРђ 1: РўРђРџРЎР«Р Р«РЎРўРђР  -->
        <div class="tab-pane fade show active" id="orders">
            <?php if (isset($_GET['chat'])):
                $chat_req_id = (int)$_GET['chat'];
                $msgs = $pdo->prepare("SELECT m.*, u.full_name FROM messages m JOIN users u ON m.sender_id = u.id WHERE m.request_id = ? ORDER BY m.created_at ASC");
                $msgs->execute([$chat_req_id]);
                $chat_data = $msgs->fetchAll();
            ?>
                <!-- Р§РђРў -->
                <div class="card card-custom p-4 bg-white">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h5 class="fw-bold m-0"><i class="fa-solid fa-comments text-success me-2"></i>РљР»РёРµРЅС‚РїРµРЅ С‡Р°С‚ (РўР°РїСЃС‹СЂС‹СЃ #<?=$chat_req_id?>)</h5>
                        <a href="master2.php" class="btn btn-sm btn-outline-secondary">РђСЂС‚Т›Р°</a>
                    </div>
                    <div class="chat-box mb-3">
                        <?php if (empty($chat_data)): ?><div class="text-center text-muted small py-4">РҐР°Р±Р°СЂР»Р°РјР°Р»Р°СЂ Р¶РѕТ›.</div><?php endif; ?>
                        <?php foreach($chat_data as $m): ?>
                            <div class="msg <?=$m['sender_id']==$master_id ? 'msg-my' : 'msg-other'?>">
                                <div class="small fw-bold"><?=$m['full_name']?></div>
                                <div><?=htmlspecialchars($m['message'])?></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <form method="POST" class="d-flex gap-2">
                        <input type="hidden" name="request_id" value="<?=$chat_req_id?>">
                        <input type="text" name="message" class="form-control" placeholder="РҐР°Р±Р°СЂР»Р°РјР° Р¶Р°Р·С‹ТЈС‹Р·..." required>
                        <button type="submit" name="send_msg" class="btn btn-success"><i class="fa-solid fa-paper-plane"></i></button>
                    </form>
                </div>
            <?php else: ?>
                <div class="card card-custom p-4 bg-white">
                    <h5 class="fw-bold mb-4"><i class="fa-solid fa-briefcase text-primary me-2"></i>РўР°РїСЃС‹СЂС‹СЃС‚Р°СЂ С‚С–Р·С–РјС– & Р­С‚Р°РїС‚Р°СЂ</h5>
                    <div class="row g-3">
                        <?php foreach ($requests as $req): ?>
                            <div class="col-md-6">
                                <div class="border rounded-3 p-3 position-relative bg-light <?=$req['master_id']==$master_id ? 'border-success' : ''?>">

                                    <div class="d-flex justify-content-between align-items-center mb-2">
                                        <h6 class="fw-bold text-dark m-0"><?php if (empty($req['master_id']) || $req['master_id']==$master_id): ?><a href="staff_service.php?view=orders&amp;id=<?=(int)$req['id']?>">#<?=(int)$req['id']?></a><?php else: ?>#<?=(int)$req['id']?><?php endif ?> <?=htmlspecialchars($req['device'] ?? $req['device_type'] ?? '')?></h6>
                                        <span class="badge bg-primary"><?=$req['status']?></span>
                                    </div>
                                    <p class="small text-muted mb-1"><strong>РљР»РёРµРЅС‚:</strong> <?=htmlspecialchars($req['client_name'])?> (<?=$req['client_phone']?>)</p>
                                    <p class="small text-secondary mb-1"><strong>РЎРёРїР°С‚С‚Р°РјР°СЃС‹:</strong> <?=htmlspecialchars($req['problem'] ?? $req['description'] ?? '')?></p>

                                    <?php if ($req['bring_date']): ?>
                                        <p class="small text-danger mb-2"><i class="fa-solid fa-calendar-day me-1"></i>РђР»С‹Рї РєРµР»Сѓ РјРµСЂР·С–РјС–: <strong><?=date('d.m.Y H:i', strtotime($req['bring_date']))?></strong></p>
                                    <?php endif; ?>

                                    <?php if (!empty($req['image_path'])): ?>
                                        <div class="mb-2"><a href="<?=$req['image_path']?>" target="_blank" class="btn btn-sm btn-outline-info"><i class="fa-solid fa-image me-1"></i>РЎСѓСЂРµС‚С‚С– РєУ©СЂСѓ</a></div>
                                    <?php endif; ?>

                                    <!-- Р•РіРµСЂ РўР°РїСЃС‹СЂС‹СЃ Р–Р°ТЈР° Р±РѕР»СЃР° -->
                                    <?php if ($req['status'] === 'Р–Р°ТЈР°'): ?>
                                        <form method="POST" class="mt-3 bg-white p-2 rounded border">
                                            <input type="hidden" name="request_id" value="<?=$req['id']?>">
                                            <div class="input-group input-group-sm mb-2">
                                                <input type="number" name="price" class="form-control" placeholder="Р‘Р°Т“Р° Т±СЃС‹РЅСѓ (в‚ё)" required>
                                                <button type="submit" name="send_offer" class="btn btn-warning fw-bold">Р–С–Р±РµСЂСѓ</button>
                                            </div>
                                            <input type="text" name="comment" class="form-control form-control-sm" placeholder="РљРѕРјРјРµРЅС‚Р°СЂРёР№">
                                        </form>

                                    <!-- Р•РіРµСЂ РђР»С‹Рї РєРµР»СѓРґС– РєТЇС‚СѓРґРµ Р±РѕР»СЃР° -> Р”РРђР“РќРћРЎРўРРљРђ -->
                                    <?php elseif ($req['master_id'] == $master_id && $req['status'] === 'РђР»С‹Рї РєРµР»СѓРґС– РєТЇС‚СѓРґРµ'): ?>
                                        <form method="POST" class="mt-3 bg-white p-2 rounded border">
                                            <input type="hidden" name="request_id" value="<?=$req['id']?>">
                                            <label class="form-label small fw-bold text-dark"><i class="fa-solid fa-stethoscope me-1 text-danger"></i>Р”РёР°РіРЅРѕСЃС‚РёРєР° Р°Т›Р°СѓР»Р°СЂС‹РЅ Р¶Р°Р·Сѓ:</label>
                                            <textarea name="diagnosis_note" class="form-control form-control-sm mb-2" rows="2" placeholder="Р­РєСЂР°РЅ СЃС‹РЅТ“Р°РЅ, РїР»Р°С‚Р°РґР° Р°Т›Р°Сѓ Р±Р°СЂ..." required></textarea>
                                            <button type="submit" name="save_diagnosis" class="btn btn-sm btn-primary w-100 fw-bold">Р”РёР°РіРЅРѕСЃС‚РёРєР°РЅС‹ СЃР°Т›С‚Р°Сѓ</button>
                                        </form>

                                    <!-- Р‘Р°СЃТ›Р° РєРµР·РµТЈРґРµСЂРґРµ -->
                                    <?php elseif ($req['master_id'] == $master_id): ?>
                                        <div class="mt-3 bg-white p-2 rounded border">
                                            <?php if ($req['agreed_price']): ?>
                                                <div class="small fw-bold text-success mb-1">РљРµР»С–СЃС–Р»РіРµРЅ Р±Р°Т“Р°: <?=$req['agreed_price']?> в‚ё</div>
                                                <div class="small text-muted mb-2">
                                                    РЁРµР±РµСЂ СЃС‹Р№Р°Т›С‹СЃС‹ (10%): <strong><?=number_format($req['agreed_price']*0.10, 0, '', ' ')?> в‚ё</strong>
                                                </div>
                                            <?php endif; ?>

                                            <div class="d-flex justify-content-between align-items-center mt-2">
                                                <a href="act2.php?id=<?=$req['id']?>" target="_blank" class="btn btn-sm btn-outline-dark"><i class="fa-solid fa-file-invoice me-1"></i>РђРєС‚</a>
                                                <a href="master2.php?chat=<?=$req['id']?>" class="btn btn-sm btn-primary"><i class="fa-solid fa-comments me-1"></i>Р§Р°С‚</a>
                                                <?php if ($req['status'] !== 'Р”Р°Р№С‹РЅ'): ?>
                                                    <a href="master2.php?finish_req=<?=$req['id']?>" class="btn btn-sm btn-success fw-bold"><i class="fa-solid fa-check me-1"></i>Р”Р°Р№С‹РЅ РµС‚Сѓ</a>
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

        <!-- Р’РљРђР›РђР”РљРђ 2: РЎРљР›РђР” (ТљРћР™РњРђ) -->
        <div class="tab-pane fade" id="warehouse">
            <div class="row g-4">
                <!-- Р–Р°ТЈР° Р±У©Р»С€РµРє Т›РѕСЃСѓ -->
                <div class="col-lg-4">
                    <div class="card card-custom p-4 bg-white">
                        <h6 class="fw-bold mb-3"><i class="fa-solid fa-plus-circle text-primary me-2"></i>РЎРєР»Р°РґТ›Р° Р±У©Р»С€РµРє Т›РѕСЃСѓ</h6>
                        <form method="POST">
                            <div class="mb-3">
                                <label class="form-label small fw-bold">Р‘У©Р»С€РµРє Р°С‚Р°СѓС‹</label>
                                <input type="text" name="item_name" class="form-control" required placeholder="РњС‹СЃР°Р»С‹: iPhone 11 Р‘Р°С‚Р°СЂРµСЏ">
                            </div>
                            <div class="mb-3">
                                <label class="form-label small fw-bold">РЎР°РЅС‹ (С€С‚)</label>
                                <input type="number" name="quantity" class="form-control" required placeholder="5">
                            </div>
                            <div class="mb-3">
                                <label class="form-label small fw-bold">Р‘Р°Т“Р°СЃС‹ (в‚ё)</label>
                                <input type="number" name="price" class="form-control" required placeholder="12000">
                            </div>
                            <button type="submit" name="add_inventory" class="btn btn-primary w-100 fw-bold"><i class="fa-solid fa-save me-2"></i>РЎР°Т›С‚Р°Сѓ</button>
                        </form>
                    </div>
                </div>

                <!-- Р‘У©Р»С€РµРєС‚РµСЂ С‚С–Р·С–РјС– -->
                <div class="col-lg-8">
                    <div class="card card-custom p-4 bg-white">
                        <h6 class="fw-bold mb-3"><i class="fa-solid fa-boxes-stacked me-2"></i>РЎРєР»Р°РґС‚Р°Т“С‹ Т›РѕСЃР°Р»Т›С‹ Р±У©Р»С€РµРєС‚РµСЂ</h6>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle">
                                <thead class="table-light">
                                    <tr>
                                        <th>#</th>
                                        <th>Р‘У©Р»С€РµРє Р°С‚Р°СѓС‹</th>
                                        <th>РЎР°РЅС‹</th>
                                        <th>Р‘Р°Т“Р°СЃС‹</th>
                                        <th>РўТЇСЃРєРµРЅ РєТЇРЅС–</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($inventory_items)): ?>
                                        <tr><td colspan="5" class="text-center text-muted">РЎРєР»Р°РґС‚Р° Р±У©Р»С€РµРєС‚РµСЂ Р¶РѕТ›.</td></tr>
                                    <?php else: ?>
                                        <?php foreach ($inventory_items as $idx => $item): ?>
                                            <tr>
                                                <td><?=$idx+1?></td>
                                                <td class="fw-bold text-dark"><?=htmlspecialchars($item['name'] ?? $item['item_name'] ?? '')?></td>
                                                <td><span class="badge bg-info text-dark"><?=$item['quantity']?> С€С‚</span></td>
                                                <td class="fw-bold text-success"><?=number_format($item['price'], 0, '', ' ')?> в‚ё</td>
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
</div>

<script href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
