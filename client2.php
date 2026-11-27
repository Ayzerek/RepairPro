<?php
require_once 'db2.php';

if (!isset($_SESSION['user_id'])) { header('Location: login2.php'); exit; }
if ($_SESSION['role'] !== 'client') {
    if ($_SESSION['role'] === 'master') { header('Location: master2.php'); exit; }
    if ($_SESSION['role'] === 'admin') { header('Location: admin2.php'); exit; }
}

$user_id = $_SESSION['user_id'];
$message = '';

// 1. Р–Р°ТЈР° С‚Р°РїСЃС‹СЂС‹СЃ Р±РµСЂСѓ
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_request'])) {
    $device_type = trim($_POST['device_type']);
    $description = trim($_POST['description']);
    $bring_date = $_POST['bring_date'];
    $image_path = NULL;

    if (!empty($_FILES['image']['name'])) {
        $target_dir = "uploads/";
        if (!file_exists($target_dir)) { mkdir($target_dir, 0777, true); }
        $image_path = $target_dir . time() . '_' . basename($_FILES["image"]["name"]);
        move_uploaded_file($_FILES["image"]["tmp_name"], $image_path);
    }

    if (!empty($device_type) && !empty($description)) {
        $stmt = $pdo->prepare("INSERT INTO requests (client_id, device_type, description, image_path, bring_date, status) VALUES (?, ?, ?, ?, ?, 'Р–Р°ТЈР°')");
        $stmt->execute([$user_id, $device_type, $description, $image_path, $bring_date]);
        $message = 'РўР°РїСЃС‹СЂС‹СЃС‹ТЈС‹Р· СЃУ™С‚С‚С– Т›Р°Р±С‹Р»РґР°РЅРґС‹! Р‘РµР»РіС–Р»РµРЅРіРµРЅ РєТЇРЅС– СЃРµСЂРІРёСЃРєРµ Р°Р»С‹Рї РєРµР»С–ТЈС–Р·.';
    }
}

// 2. Р”РёР°РіРЅРѕСЃС‚РёРєР°РґР°РЅ СЃРѕТЈ РєР»РёРµРЅС‚С‚С–ТЈ РЅТ±СЃТ›Р°СѓР»С‹Т“С‹РЅ Р¶С–Р±РµСЂСѓС–
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['confirm_instruction'])) {
    $req_id = (int)$_POST['request_id'];
    $instruction = trim($_POST['client_instruction']);

    $stmt = $pdo->prepare("UPDATE requests SET client_instruction = ?, status = 'Р–У©РЅРґРµР»СѓРґРµ' WHERE id = ?");
    $stmt->execute([$instruction, $req_id]);
    $message = 'РќТ±СЃТ›Р°СѓР»С‹Т“С‹ТЈС‹Р· С€РµР±РµСЂРіРµ Р¶С–Р±РµСЂС–Р»РґС–! Р–У©РЅРґРµСѓ Р¶Т±РјС‹СЃС‹ Р±Р°СЃС‚Р°Р»РґС‹.';
}

// 3. РЁРµР±РµСЂРґС–ТЈ Р±Р°Т“Р° Т±СЃС‹РЅС‹СЃС‹РЅ Т›Р°Р±С‹Р»РґР°Сѓ
if (isset($_GET['accept_offer']) && isset($_GET['req_id'])) {
    $offer_id = (int)$_GET['accept_offer'];
    $req_id = (int)$_GET['req_id'];

    $stmt = $pdo->prepare("SELECT * FROM offers WHERE id = ?");
    $stmt->execute([$offer_id]);
    $offer = $stmt->fetch();

    if ($offer) {
        $stmt = $pdo->prepare("UPDATE requests SET master_id = ?, agreed_price = ?, status = 'РђР»С‹Рї РєРµР»СѓРґС– РєТЇС‚СѓРґРµ' WHERE id = ?");
        $stmt->execute([$offer['master_id'], $offer['price'], $req_id]);

        $pdo->prepare("UPDATE offers SET status = 'accepted' WHERE id = ?")->execute([$offer_id]);
        $pdo->prepare("UPDATE offers SET status = 'rejected' WHERE request_id = ? AND id != ?")->execute([$req_id, $offer_id]);

        header("Location: client2.php");
        exit;
    }
}

// 4. Р§Р°С‚
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_msg'])) {
    $req_id = (int)$_POST['request_id'];
    $msg_text = trim($_POST['message']);
    if (!empty($msg_text)) {
        $stmt = $pdo->prepare("INSERT INTO messages (request_id, sender_id, message) VALUES (?, ?, ?)");
        $stmt->execute([$req_id, $user_id, $msg_text]);
        header("Location: client2.php?chat=$req_id");
        exit;
    }
}

// РљР»РёРµРЅС‚С‚С–ТЈ Р±Р°СЂР»С‹Т› С‚Р°РїСЃС‹СЂС‹СЃС‚Р°СЂС‹РЅ Р¶ТЇРєС‚РµСѓ
$stmt = $pdo->prepare("SELECT * FROM requests WHERE client_id = ? ORDER BY created_at DESC");
$stmt->execute([$user_id]);
$requests = $stmt->fetchAll();
$hasOffers = $requests && (bool)$pdo->query(
    "SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'offers'"
)->fetchColumn();

// Р•СЃРµРїС‚С–Рє СЃС‚Р°С‚РёСЃС‚РёРєР°
$total_reqs = count($requests);
$active_reqs = 0;
$done_reqs = 0;
$total_spent = 0;

foreach ($requests as $r) {
    if ($r['status'] === 'Р”Р°Р№С‹РЅ') {
        $done_reqs++;
        $total_spent += $r['agreed_price'];
    } else {
        $active_reqs++;
    }
}

// Р­РўРђРџРўРђР Р”Р« Р•РЎР•РџРўР•РЈ Р¤РЈРќРљР¦РРЇРЎР« (Kazpost СЃС‚РёР»С–)
function getStepIndex($status) {
    switch ($status) {
        case 'Р–Р°ТЈР°': return 1;
        case 'РђР»С‹Рї РєРµР»СѓРґС– РєТЇС‚СѓРґРµ': return 2;
        case 'Р”РёР°РіРЅРѕСЃС‚РёРєР° Р¶Р°СЃР°Р»РґС‹': return 3;
        case 'Р–У©РЅРґРµР»СѓРґРµ':
        case 'РћСЂС‹РЅРґР°Р»СѓРґР°': return 4;
        case 'Р”Р°Р№С‹РЅ': return 5;
        default: return 1;
    }
}
?>
<!DOCTYPE html>
<html lang="kk">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>РљР»РёРµРЅС‚ РљР°Р±РёРЅРµС‚С– - РўСЂРµРєРёРЅРі</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        body { background-color: #f8fafc; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
        .navbar-custom { background: linear-gradient(135deg, #0f172a, #1e293b); }
        .card-custom { border: none; border-radius: 20px; box-shadow: 0 10px 25px rgba(0,0,0,0.03); background: #fff; }

        .stat-card { border: none; border-radius: 18px; color: #fff; transition: transform 0.2s; }
        .stat-card:hover { transform: translateY(-3px); }
        .bg-gradient-blue { background: linear-gradient(135deg, #3b82f6, #1d4ed8); }
        .bg-gradient-green { background: linear-gradient(135deg, #10b981, #047857); }
        .bg-gradient-purple { background: linear-gradient(135deg, #8b5cf6, #6d28d9); }

        .chat-box { height: 350px; overflow-y: auto; background: #f1f5f9; border-radius: 16px; padding: 15px; }
        .msg { max-width: 75%; padding: 10px 16px; border-radius: 16px; margin-bottom: 12px; font-size: 0.95rem; }
        .msg-my { background: #3b82f6; color: #fff; margin-left: auto; border-bottom-right-radius: 2px; }
        .msg-other { background: #fff; color: #0f172a; border-bottom-left-radius: 2px; box-shadow: 0 2px 5px rgba(0,0,0,0.05); }

        /* KAZPOST РЎРўРР›Р†РќР”Р•Р“Р† РЎРўР•Рџ-РўР Р•РљР•Р  (Р­РўРђРџРўРђР ) */
        .track-steps { display: flex; justify-content: space-between; position: relative; margin: 25px 0 15px 0; }
        .track-steps::before {
            content: '';
            position: absolute;
            top: 18px;
            left: 5%;
            right: 5%;
            height: 4px;
            background: #e2e8f0;
            z-index: 1;
        }
        .track-step {
            position: relative;
            z-index: 2;
            text-align: center;
            flex: 1;
        }
        .step-icon {
            width: 40px;
            height: 40px;
            border-radius: 50%;
            background: #fff;
            border: 3px solid #cbd5e1;
            color: #94a3b8;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 8px auto;
            font-size: 0.9rem;
            font-weight: bold;
            transition: all 0.3s;
        }
        .track-step.completed .step-icon {
            background: #10b981;
            border-color: #10b981;
            color: #fff;
        }
        .track-step.active .step-icon {
            background: #3b82f6;
            border-color: #3b82f6;
            color: #fff;
            box-shadow: 0 0 0 5px rgba(59, 130, 246, 0.2);
        }
        .step-label {
            font-size: 0.72rem;
            font-weight: 600;
            color: #64748b;
        }
        .track-step.active .step-label { color: #3b82f6; font-weight: 700; }
        .track-step.completed .step-label { color: #10b981; }
    </style>
</head>
<body>

<nav class="navbar navbar-dark navbar-custom py-3 mb-4 shadow-sm">
    <div class="container">
        <a class="navbar-brand fw-bold fs-4" href="client2.php">
            <i class="fa-solid fa-laptop-medical text-primary me-2"></i> РЎРµСЂРІРёСЃ РћСЂС‚Р°Р»С‹Т“С‹
        </a>
        <div class="d-flex align-items-center gap-3 text-light">
            <span class="fw-semibold"><i class="fa-solid fa-circle-user me-1 text-primary fs-5"></i> <?=htmlspecialchars($_SESSION['full_name'])?></span>
            <a href="logout2.php" class="btn btn-outline-light btn-sm rounded-pill px-3"><i class="fa-solid fa-right-from-bracket me-1"></i> РЁС‹Т“Сѓ</a>
        </div>
    </div>
</nav>

<div class="container pb-5">
    <?php if ($message): ?>
        <div class="alert alert-success border-0 shadow-sm mb-4 rounded-3"><i class="fa-solid fa-circle-check me-2"></i><?=$message?></div>
    <?php endif; ?>

    <!-- Р’РР”Р–Р•РўРўР•Р  (РЎРўРђРўРРЎРўРРљРђ) -->
    <div class="row g-3 mb-4">
        <div class="col-md-4">
            <div class="card stat-card bg-gradient-blue p-3 shadow-sm">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <div class="small text-white-50 fw-bold">Р‘Р•Р›РЎР•РќР”Р† РўРђРџРЎР«Р Р«РЎРўРђР </div>
                        <h2 class="fw-bold m-0"><?=$active_reqs?></h2>
                    </div>
                    <i class="fa-solid fa-clock-rotate-left fs-1 opacity-50"></i>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card stat-card bg-gradient-green p-3 shadow-sm">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <div class="small text-white-50 fw-bold">РћР РћРќР”РђР›Т’РђРќ (Р”РђР™Р«Рќ)</div>
                        <h2 class="fw-bold m-0"><?=$done_reqs?></h2>
                    </div>
                    <i class="fa-solid fa-circle-check fs-1 opacity-50"></i>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card stat-card bg-gradient-purple p-3 shadow-sm">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <div class="small text-white-50 fw-bold">Р–РђР›РџР« РўУЁР›Р•РќР“Р•Рќ РЎРћРњРђ</div>
                        <h2 class="fw-bold m-0"><?=number_format($total_spent, 0, '', ' ')?> в‚ё</h2>
                    </div>
                    <i class="fa-solid fa-receipt fs-1 opacity-50"></i>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-4">
        <!-- РўРђРџРЎР«Р Р«РЎ Р‘Р•Р РЈ Р¤РћР РњРђРЎР« -->
        <div class="col-lg-5">
            <div class="card card-custom p-4">
                <h5 class="fw-bold mb-3 text-dark"><i class="fa-solid fa-plus-circle text-primary me-2"></i>Р–Р°ТЈР° С‚Р°РїСЃС‹СЂС‹СЃ Р±РµСЂРµРјС–РЅ</h5>
                <form method="POST" enctype="multipart/form-data">
                    <div class="mb-3">
                        <label class="form-label small fw-bold text-secondary">ТљТ±СЂС‹Р»Т“С‹ С‚ТЇСЂС– & РњРѕРґРµР»С–</label>
                        <input type="text" name="device_type" class="form-control form-control-lg fs-6" required placeholder="РњС‹СЃР°Р»С‹: Asus ROG / iPhone 13 Pro">
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold text-secondary">РђТ›Р°СѓР»С‹Т› СЃРёРїР°С‚С‚Р°РјР°СЃС‹</label>
                        <textarea name="description" class="form-control" rows="3" required placeholder="РќРµРЅС– Р¶У©РЅРґРµСѓ РєРµСЂРµРє? РЎРёРїР°С‚С‚Р°Рї Р¶Р°Р·С‹ТЈС‹Р·..."></textarea>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold text-secondary"><i class="fa-solid fa-camera me-1"></i>ТљТ±СЂС‹Р»Т“С‹ СЃСѓСЂРµС‚С–РЅ Р¶ТЇРєС‚РµСѓ</label>
                        <input type="file" name="image" class="form-control" accept="image/*">
                    </div>
                    <div class="mb-4">
                        <label class="form-label small fw-bold text-secondary"><i class="fa-solid fa-calendar-day me-1 text-primary"></i>РЎРµСЂРІРёСЃРєРµ Р°Р»С‹Рї РєРµР»РµС‚С–РЅ РєТЇРЅ & СѓР°Т›С‹С‚</label>
                        <input type="datetime-local" name="bring_date" class="form-control" required>
                    </div>
                    <button type="submit" name="add_request" class="btn btn-primary w-100 fw-bold py-2 shadow-sm rounded-3"><i class="fa-solid fa-paper-plane me-2"></i>РўР°РїСЃС‹СЂС‹СЃС‚С‹ Р–С–Р±РµСЂСѓ</button>
                </form>
            </div>
        </div>

        <!-- РўРђРџРЎР«Р Р«РЎРўРђР  РўР†Р—Р†РњР† РњР•Рќ РўР Р•РљРРќР“ -->
        <div class="col-lg-7">
            <?php if (isset($_GET['chat'])):
                $chat_req_id = (int)$_GET['chat'];
                $msgs = $pdo->prepare("SELECT m.*, u.full_name FROM messages m JOIN users u ON m.sender_id = u.id WHERE m.request_id = ? ORDER BY m.created_at ASC");
                $msgs->execute([$chat_req_id]);
                $chat_data = $msgs->fetchAll();
            ?>
                <!-- Р§РђРў Р‘УЁР›Р†РњР† -->
                <div class="card card-custom p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h5 class="fw-bold m-0"><i class="fa-solid fa-comments text-success me-2"></i>РЁРµР±РµСЂРјРµРЅ РѕРЅР»Р°Р№РЅ-С‡Р°С‚ (#<?=$chat_req_id?>)</h5>
                        <a href="client2.php" class="btn btn-sm btn-outline-secondary rounded-pill">РђСЂС‚Т›Р° Т›Р°Р№С‚Сѓ</a>
                    </div>
                    <div class="chat-box mb-3">
                        <?php if (empty($chat_data)): ?><div class="text-center text-muted small py-5">РҐР°Р±Р°СЂР»Р°РјР°Р»Р°СЂ Р¶РѕТ›. РЁРµР±РµСЂРіРµ СЃТ±СЂР°Т“С‹ТЈС‹Р·РґС‹ Р¶Р°Р·С‹ТЈС‹Р·!</div><?php endif; ?>
                        <?php foreach($chat_data as $m): ?>
                            <div class="msg <?=$m['sender_id']==$user_id ? 'msg-my' : 'msg-other'?>">
                                <div class="small fw-bold opacity-75 mb-1"><?=$m['full_name']?></div>
                                <div><?=htmlspecialchars($m['message'])?></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <form method="POST" class="d-flex gap-2">
                        <input type="hidden" name="request_id" value="<?=$chat_req_id?>">
                        <input type="text" name="message" class="form-control" placeholder="РҐР°Р±Р°СЂР»Р°РјР°ТЈС‹Р·РґС‹ РµРЅРіС–Р·С–ТЈС–Р·..." required>
                        <button type="submit" name="send_msg" class="btn btn-success px-4"><i class="fa-solid fa-paper-plane"></i></button>
                    </form>
                </div>
            <?php else: ?>
                <div class="card card-custom p-4">
                    <h5 class="fw-bold mb-4 text-dark"><i class="fa-solid fa-bars-staggered me-2 text-primary"></i>РўР°РїСЃС‹СЂС‹СЃС‚Р°СЂС‹Рј & Р–У©РЅРґРµСѓ Р±Р°СЂС‹СЃС‹ (РўСЂРµРєРёРЅРі)</h5>
                    <?php if (empty($requests)): ?>
                        <div class="text-center py-5 text-muted"><i class="fa-solid fa-box-open fs-1 d-block mb-2 opacity-50"></i>РЎС–Р·РґРµ У™Р»С– С‚Р°РїСЃС‹СЂС‹СЃС‚Р°СЂ Р¶РѕТ›.</div>
                    <?php endif; ?>

                    <?php foreach ($requests as $req):
                        $step = getStepIndex($req['status']);
                    ?>
                        <div class="border rounded-4 p-3 mb-4 bg-light shadow-sm">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <h6 class="fw-bold text-dark fs-5 m-0">#<?=$req['id']?> <?=htmlspecialchars($req['device'] ?? $req['device_type'] ?? '')?></h6>
                                <span class="badge bg-primary px-3 py-2 rounded-pill fs-7"><?=$req['status']?></span>
                            </div>

                            <p class="small text-secondary mb-2"><strong>РђТ›Р°СѓР»С‹Т“С‹:</strong> <?=htmlspecialchars($req['problem'] ?? $req['description'] ?? '')?></p>

                            <?php if ($req['bring_date']): ?>
                                <p class="small text-danger fw-semibold mb-2"><i class="fa-solid fa-clock me-1"></i>РЎРµСЂРІРёСЃРєРµ Р°Р»С‹Рї РєРµР»Сѓ РєТЇРЅС–: <?=date('d.m.Y H:i', strtotime($req['bring_date']))?></p>
                            <?php endif; ?>

                            <!-- РРќРўР•Р РђРљРўРР’РўР† РЎРўР•Рџ-РўР Р•РљР•Р  (Р­РўРђРџРўРђР ) -->
                            <div class="track-steps my-4">
                                <div class="track-step <?=$step > 1 ? 'completed' : ($step == 1 ? 'active' : '')?>">
                                    <div class="step-icon"><i class="fa-solid <?=$step > 1 ? 'fa-check' : 'fa-file-signature'?>"></i></div>
                                    <div class="step-label">1. РўР°РїСЃС‹СЂС‹СЃ</div>
                                </div>
                                <div class="track-step <?=$step > 2 ? 'completed' : ($step == 2 ? 'active' : '')?>">
                                    <div class="step-icon"><i class="fa-solid <?=$step > 2 ? 'fa-check' : 'fa-truck-ramp-box'?>"></i></div>
                                    <div class="step-label">2. РђР»С‹Рї РєРµР»Сѓ</div>
                                </div>
                                <div class="track-step <?=$step > 3 ? 'completed' : ($step == 3 ? 'active' : '')?>">
                                    <div class="step-icon"><i class="fa-solid <?=$step > 3 ? 'fa-check' : 'fa-stethoscope'?>"></i></div>
                                    <div class="step-label">3. Р”РёР°РіРЅРѕСЃС‚РёРєР°</div>
                                </div>
                                <div class="track-step <?=$step > 4 ? 'completed' : ($step == 4 ? 'active' : '')?>">
                                    <div class="step-icon"><i class="fa-solid <?=$step > 4 ? 'fa-check' : 'fa-screwdriver-wrench'?>"></i></div>
                                    <div class="step-label">4. Р–У©РЅРґРµСѓРґРµ</div>
                                </div>
                                <div class="track-step <?=$step == 5 ? 'completed active' : ''?>">
                                    <div class="step-icon"><i class="fa-solid fa-circle-check"></i></div>
                                    <div class="step-label">5. Р”Р°Р№С‹РЅ</div>
                                </div>
                            </div>

                            <?php if (!empty($req['image_path'])): ?>
                                <a href="<?=$req['image_path']?>" target="_blank" class="btn btn-sm btn-outline-info rounded-pill my-1"><i class="fa-solid fa-image me-1"></i>РЎСѓСЂРµС‚С‚С– Р°С€Сѓ</a>
                            <?php endif; ?>

                            <!-- Р­РўРђРџ 1: РЁРµР±РµСЂР»РµСЂ Т±СЃС‹РЅС‹СЃС‹ -->
                            <?php if ($hasOffers && $req['status'] === 'Р–Р°ТЈР°'):
                                $offers = $pdo->prepare("SELECT o.*, u.full_name FROM offers o JOIN users u ON o.master_id = u.id WHERE request_id = ?");
                                $offers->execute([$req['id']]);
                                $all_offers = $offers->fetchAll();
                            ?>
                                <div class="mt-3 bg-white p-3 rounded-3 border">
                                    <div class="small fw-bold text-primary mb-2"><i class="fa-solid fa-tags me-1"></i>РЁРµР±РµСЂР»РµСЂРґС–ТЈ Р±Р°Т“Р° Т±СЃС‹РЅС‹СЃС‚Р°СЂС‹:</div>
                                    <?php if (empty($all_offers)): ?>
                                        <div class="small text-muted py-2">РЁРµР±РµСЂР»РµСЂ С‚Р°РїСЃС‹СЂС‹СЃС‚С‹ Т›Р°СЂР°СЃС‚С‹СЂСѓРґР°... РџР°РЅРµР»СЊРґС– Р¶Р°ТЈР°СЂС‚С‹Рї С‚Т±СЂС‹ТЈС‹Р·.</div>
                                    <?php else: ?>
                                        <?php foreach ($all_offers as $off): ?>
                                            <div class="d-flex justify-content-between align-items-center mb-2 pb-2 border-bottom">
                                                <div>
                                                    <span class="fw-bold text-dark"><?=htmlspecialchars($off['full_name'])?></span>
                                                    <div class="small text-muted"><?=$off['comment'] ? htmlspecialchars($off['comment']) : 'РљРѕРјРјРµРЅС‚Р°СЂРёР№ Р¶РѕТ›'?></div>
                                                </div>
                                                <div class="d-flex align-items-center gap-2">
                                                    <span class="text-success fw-bold fs-6"><?=$off['price']?> в‚ё</span>
                                                    <a href="client2.php?accept_offer=<?=$off['id']?>&req_id=<?=$req['id']?>" class="btn btn-sm btn-success fw-bold rounded-pill">РўР°ТЈРґР°Сѓ</a>
                                                </div>
                                            </div>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </div>

                            <!-- Р­РўРђРџ 3: Р”РРђР“РќРћРЎРўРРљРђ Р–УРќР• РќТ°РЎТљРђРЈР›Р«Тљ -->
                            <?php elseif ($req['status'] === 'Р”РёР°РіРЅРѕСЃС‚РёРєР° Р¶Р°СЃР°Р»РґС‹'): ?>
                                <div class="mt-3 bg-warning bg-opacity-10 border border-warning p-3 rounded-3">
                                    <h6 class="fw-bold text-dark mb-2"><i class="fa-solid fa-stethoscope text-warning me-1"></i>РЁРµР±РµСЂ РґРёР°РіРЅРѕСЃС‚РёРєР°СЃС‹:</h6>
                                    <p class="small text-dark mb-3"><strong>РђРЅС‹Т›С‚Р°Р»Т“Р°РЅ Р°Т›Р°СѓР»С‹Т›:</strong> <?=htmlspecialchars($req['diagnosis_note'])?></p>

                                    <form method="POST">
                                        <input type="hidden" name="request_id" value="<?=$req['id']?>">
                                        <label class="form-label small fw-bold text-dark">РЎС–Р·РґС–ТЈ РЅТ±СЃТ›Р°СѓС‹ТЈС‹Р· (РњС‹СЃР°Р»С‹: РўРµРє СЌРєСЂР°РЅС‹РЅ Р°СѓС‹СЃС‚С‹СЂС‹ТЈС‹Р·):</label>
                                        <textarea name="client_instruction" class="form-control form-control-sm mb-2" rows="2" placeholder="РќТ±СЃТ›Р°СѓР»С‹Т›С‚С‹ Р¶Р°Р·С‹ТЈС‹Р·..." required></textarea>
                                        <button type="submit" name="confirm_instruction" class="btn btn-sm btn-warning fw-bold text-dark rounded-pill"><i class="fa-solid fa-paper-plane me-1"></i>РќТ±СЃТ›Р°СѓР»С‹Т›С‚С‹ Р¶С–Р±РµСЂСѓ & Р–У©РЅРґРµСѓРґС– Р±Р°СЃС‚Р°Сѓ</button>
                                    </form>
                                </div>

                            <!-- Р‘РђРЎТљРђ Р­РўРђРџРўРђР Р”Рђ: РђРљРў РњР•Рќ Р§РђРў -->
                            <?php else: ?>
                                <div class="mt-3 bg-white p-3 rounded-3 border">
                                    <?php if ($req['client_instruction']): ?>
                                        <p class="small mb-2 text-primary"><strong>РЎС–Р·РґС–ТЈ РЅТ±СЃТ›Р°СѓС‹ТЈС‹Р·:</strong> <?=htmlspecialchars($req['client_instruction'])?></p>
                                    <?php endif; ?>
                                    <div class="d-flex justify-content-between align-items-center mt-2 pt-2 border-top">
                                        <span class="fw-bold text-success fs-6">РљРµР»С–СЃС–Р»РіРµРЅ Р±Р°Т“Р°: <?=$req['agreed_price']?> в‚ё</span>
                                        <div class="d-flex gap-2">
                                            <div class="dropdown">
                                                <button class="btn btn-sm btn-outline-dark dropdown-toggle rounded-pill" type="button" data-bs-toggle="dropdown">
                                                    <i class="fa-solid fa-file-invoice me-1"></i> РђРєС‚ (ТљТ±Р¶Р°С‚С‚Р°СЂ)
                                                </button>
                                                <ul class="dropdown-menu shadow">
                                                    <li><a class="dropdown-item small" href="act2.php?id=<?=$req['id']?>&type=agreement" target="_blank"><i class="fa-solid fa-file-contract text-primary me-2"></i>1. РљРµР»С–СЃС–Рј РђРєС‚С–СЃС–</a></li>
                                                    <li><a class="dropdown-item small" href="act2.php?id=<?=$req['id']?>&type=payment" target="_blank"><i class="fa-solid fa-receipt text-success me-2"></i>2. РўУ©Р»РµРј Р§РµРіС–</a></li>
                                                    <li><a class="dropdown-item small" href="act2.php?id=<?=$req['id']?>&type=completion" target="_blank"><i class="fa-solid fa-file-signature text-dark me-2"></i>3. ТљР°Р±С‹Р»РґР°Сѓ РђРєС‚С–СЃС–</a></li>
                                                </ul>
                                            </div>
                                            <a href="client2.php?chat=<?=$req['id']?>" class="btn btn-sm btn-primary rounded-pill"><i class="fa-solid fa-comments me-1"></i>Р§Р°С‚</a>
                                        </div>
                                    </div>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
