<?php
require_once 'db2.php';
require_once __DIR__ . '/repair_service.php';
if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }

if (!isset($_SESSION['user_id'])) { header('Location: login2.php'); exit; }
if ($_SESSION['role'] !== 'client') {
    if ($_SESSION['role'] === 'master') { header('Location: master2.php'); exit; }
    if ($_SESSION['role'] === 'admin') { header('Location: admin2.php'); exit; }
}

$user_id = $_SESSION['user_id'];
$message = '';

// 1. Жаңа тапсырыс беру
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_request'])) {
    header('Location: client_service.php', true, 303);
    exit;
}

// 2. Диагностикадан соң клиенттің нұсқаулығын жіберуі
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['confirm_instruction'])) {
    $req_id = (int)$_POST['request_id'];
    $instruction = trim($_POST['client_instruction']);

    $stmt = $pdo->prepare("UPDATE requests SET client_instruction = ?, status = 'Жөнделуде' WHERE id = ?");
    $stmt->execute([$instruction, $req_id]);
    $message = 'Нұсқаулығыңыз шеберге жіберілді! Жөндеу жұмысы басталды.';
}

// 3. Шебердің баға ұсынысын қабылдау
if (isset($_GET['accept_offer']) && isset($_GET['req_id'])) {
    $offer_id = (int)$_GET['accept_offer'];
    $req_id = (int)$_GET['req_id'];

    $stmt = $pdo->prepare("SELECT * FROM offers WHERE id = ?");
    $stmt->execute([$offer_id]);
    $offer = $stmt->fetch();

    if ($offer) {
        $stmt = $pdo->prepare("UPDATE requests SET master_id = ?, agreed_price = ?, status = 'Алып келуді күтуде' WHERE id = ?");
        $stmt->execute([$offer['master_id'], $offer['price'], $req_id]);

        $pdo->prepare("UPDATE offers SET status = 'accepted' WHERE id = ?")->execute([$offer_id]);
        $pdo->prepare("UPDATE offers SET status = 'rejected' WHERE request_id = ? AND id != ?")->execute([$req_id, $offer_id]);

        header("Location: client2.php");
        exit;
    }
}

// 4. Чат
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

// Клиенттің барлық тапсырыстарын жүктеу
$stmt = $pdo->prepare("SELECT * FROM requests WHERE client_id = ? ORDER BY created_at DESC");
$stmt->execute([$user_id]);
$requests = $stmt->fetchAll();
foreach ($requests as &$requestRow) {
    $requestRow['status'] = repairCanonicalStatus((string)$requestRow['status']);
}
unset($requestRow);
$hasMessages = (bool)$pdo->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'messages'")->fetchColumn();

$hasOffers = $requests && (bool)$pdo->query(
    "SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'offers'"
)->fetchColumn();

// Есептік статистика
$total_reqs = count($requests);
$active_reqs = 0;
$done_reqs = 0;
$total_spent = 0;

foreach ($requests as $r) {
    if (in_array($r['status'], ['Дайын', 'Клиентке берілді'], true)) {
        $done_reqs++;
        $total_spent += $r['agreed_price'];
    } else {
        $active_reqs++;
    }
}

// ЭТАПТАРДЫ ЕСЕПТЕУ ФУНКЦИЯСЫ (Kazpost стилі)
function getStepIndex($status) {
    switch ($status) {
        case 'Жаңа': return 1;
        case 'Алып келуді күтуде': return 2;
        case 'Диагностика жасалды': return 3;
        case 'Жөнделуде':
        case 'Орындалуда': return 4;
        case 'Клиентке берілді':
        case 'Дайын': return 5;
        default: return 1;
    }
}
?>
<!DOCTYPE html>
<html lang="kk">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Клиент кабинеті · RepairPro</title>
    <link rel="stylesheet" href="desktop_assets/vendor/bootstrap/bootstrap.min.css">
    <link rel="stylesheet" href="desktop_assets/vendor/fontawesome/css/fontawesome.min.css">
    <link rel="stylesheet" href="desktop_assets/vendor/fontawesome/css/solid.min.css">
    <link rel="stylesheet" href="desktop_assets/theme.css">
    <link rel="stylesheet" href="desktop_assets/cabinets.css">
    <link rel="stylesheet" href="desktop_assets/carousel.css"><script defer src="desktop_assets/carousel.js"></script>
<link rel="stylesheet" href="desktop_assets/stats.css"><script defer src="desktop_assets/stats.js"></script>
</head>
<body class="rp-cabinet cab-client">

<header class="cab-header"><div class="cab-wrap cab-top">
        <a class="cab-brand" href="client2.php"><span class="rp-symbol" aria-hidden="true"></span>RepairPro</a>
        <nav class="cab-navigation" aria-label="Кабинет бөлімдері"><a href="client2.php" aria-current="page">Шолу</a><a href="client_service.php?tab=requests">Талондар мен кепілдіктер</a></nav>
        <div class="cab-account"><span class="cab-user"><i class="fa-solid fa-circle-user" aria-hidden="true"></i><?=htmlspecialchars($_SESSION['full_name'] ?? '', ENT_QUOTES, 'UTF-8')?></span>
        <a href="logout2.php" class="cab-exit"><i class="fa-solid fa-arrow-right-from-bracket" aria-hidden="true"></i><span>Шығу</span></a></div>
    </div></header>

<main class="cab-wrap cab-main">
    <div class="cab-hero"><div><p class="cab-role">Клиент кабинеті</p><h1>Жөндеу өтінімдері</h1></div><a class="btn cab-action" href="client_service.php"><i class="fa-solid fa-plus" aria-hidden="true"></i>Жөндеуге жазылу</a></div>
    <?php require_once __DIR__.'/desktop_assets/carousel.php'; rpServiceCarousel(false); ?>
    <?php if ($message): ?>
        <div class="alert alert-success border-0 shadow-sm mb-4 rounded-3"><i class="fa-solid fa-circle-check me-2"></i><?=$message?></div>
    <?php endif; ?>

    <!-- ВИДЖЕТТЕР (СТАТИСТИКА) -->
    <section class="cab-kpis" aria-label="Жөндеу көрсеткіштері">
        <article class="cab-kpi dark"><div class="cab-kpi-title"><i class="fa-solid fa-clock-rotate-left" aria-hidden="true"></i><span>Белсенді өтінімдер</span></div><div class="cab-kpi-val"><?= (int)$active_reqs ?></div></article>
        <article class="cab-kpi sage"><div class="cab-kpi-title"><i class="fa-solid fa-circle-check" aria-hidden="true"></i><span>Дайын өтінімдер</span></div><div class="cab-kpi-val"><?= (int)$done_reqs ?></div></article>
        <article class="cab-kpi cream"><div class="cab-kpi-title"><i class="fa-solid fa-receipt" aria-hidden="true"></i><span>Дайын жөндеулердің құны</span></div><div class="cab-kpi-val"><?= number_format($total_spent, 0, '', ' ') ?> <small>₸</small></div></article>
    </section>
    <?php if (!isset($_GET['chat'])) require __DIR__.'/desktop_assets/stats.php'; ?>
    <div class="cab-content"><div>

            <?php if ($hasMessages && isset($_GET['chat'])):
                $chat_req_id = (int)$_GET['chat'];
                $msgs = $pdo->prepare("SELECT m.*, u.full_name FROM messages m JOIN users u ON m.sender_id = u.id WHERE m.request_id = ? ORDER BY m.created_at ASC");
                $msgs->execute([$chat_req_id]);
                $chat_data = $msgs->fetchAll();
            ?>
                <!-- ЧАТ БӨЛІМІ -->
                <div class="card card-custom p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h5 class="fw-bold m-0"><i class="fa-solid fa-comments text-success me-2"></i>Шебермен онлайн-чат (#<?=$chat_req_id?>)</h5>
                        <a href="client2.php" class="btn btn-sm btn-outline-secondary rounded-pill">Артқа қайту</a>
                    </div>
                    <div class="chat-box mb-3">
                        <?php if (empty($chat_data)): ?><div class="text-center text-muted small py-5">Хабарламалар жоқ. Шеберге сұрағыңызды жазыңыз!</div><?php endif; ?>
                        <?php foreach($chat_data as $m): ?>
                            <div class="msg <?=$m['sender_id']==$user_id ? 'msg-my' : 'msg-other'?>">
                                <div class="small fw-bold opacity-75 mb-1"><?=$m['full_name']?></div>
                                <div><?=htmlspecialchars($m['message'])?></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <form method="POST" class="d-flex gap-2">
                        <input type="hidden" name="request_id" value="<?=$chat_req_id?>">
                        <input type="text" name="message" class="form-control" placeholder="Хабарламаңызды енгізіңіз..." required>
                        <button type="submit" name="send_msg" aria-label="Хабарламаны жіберу" class="btn btn-success px-4"><i class="fa-solid fa-paper-plane"></i></button>
                    </form>
                </div>
            <?php else: ?>
                <div class="card card-custom p-4">
                    <h5 class="fw-bold mb-4 text-dark"><i class="fa-solid fa-bars-staggered me-2 text-primary"></i>Өтінімдер және жөндеу барысы</h5>
                    <?php if (empty($requests)): ?>
                        <div class="text-center py-5 text-muted"><i class="fa-solid fa-box-open fs-1 d-block mb-2 opacity-50"></i>Сізде әлі тапсырыстар жоқ.</div>
                    <?php endif; ?>

                    <div class="cab-order-grid">
                    <?php foreach ($requests as $req):
                        $step = getStepIndex($req['status']);
                    ?>
                        <div class="cab-request border rounded-4 p-3 mb-4 bg-light">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <h6 class="fw-bold text-dark fs-5 m-0">#<?=$req['id']?> <?=htmlspecialchars($req['device'] ?? $req['device_type'] ?? '')?></h6>
                                <span class="badge bg-primary px-3 py-2 rounded-pill fs-7"><?=htmlspecialchars($req['status'], ENT_QUOTES, 'UTF-8')?></span>
                            </div>

                            <a class="btn btn-outline-primary btn-sm rounded-pill mb-2" href="client_service.php?id=<?= (int)$req['id'] ?>">Талон және кепілдік</a>
                            <p class="small text-secondary mb-2"><strong>Ақаулығы:</strong> <?=htmlspecialchars($req['problem'] ?? $req['description'] ?? '')?></p>

                            <?php if ($req['bring_date']): ?>
                                <p class="small text-danger fw-semibold mb-2"><i class="fa-solid fa-clock me-1"></i>Сервиске алып келу күні: <?=date('d.m.Y H:i', strtotime($req['bring_date']))?></p>
                            <?php endif; ?>

                            <!-- ИНТЕРАКТИВТІ СТЕП-ТРЕКЕР (ЭТАПТАР) -->
                            <div class="track-steps my-4">
                                <div class="track-step <?=$step > 1 ? 'completed' : ($step == 1 ? 'active' : '')?>">
                                    <div class="step-icon"><i class="fa-solid <?=$step > 1 ? 'fa-check' : 'fa-file-signature'?>"></i></div>
                                    <div class="step-label">1. Тапсырыс</div>
                                </div>
                                <div class="track-step <?=$step > 2 ? 'completed' : ($step == 2 ? 'active' : '')?>">
                                    <div class="step-icon"><i class="fa-solid <?=$step > 2 ? 'fa-check' : 'fa-truck-ramp-box'?>"></i></div>
                                    <div class="step-label">2. Алып келу</div>
                                </div>
                                <div class="track-step <?=$step > 3 ? 'completed' : ($step == 3 ? 'active' : '')?>">
                                    <div class="step-icon"><i class="fa-solid <?=$step > 3 ? 'fa-check' : 'fa-stethoscope'?>"></i></div>
                                    <div class="step-label">3. Диагностика</div>
                                </div>
                                <div class="track-step <?=$step > 4 ? 'completed' : ($step == 4 ? 'active' : '')?>">
                                    <div class="step-icon"><i class="fa-solid <?=$step > 4 ? 'fa-check' : 'fa-screwdriver-wrench'?>"></i></div>
                                    <div class="step-label">4. Жөндеуде</div>
                                </div>
                                <div class="track-step <?=$step == 5 ? 'completed active' : ''?>">
                                    <div class="step-icon"><i class="fa-solid fa-circle-check"></i></div>
                                    <div class="step-label">5. Дайын</div>
                                </div>
                            </div>

                            <?php if (!empty($req['image_path'])): ?>
                                <a href="<?=$req['image_path']?>" target="_blank" class="btn btn-sm btn-outline-info rounded-pill my-1"><i class="fa-solid fa-image me-1"></i>Суретті ашу</a>
                            <?php endif; ?>

                            <!-- ЭТАП 1: Шеберлер ұсынысы -->
                            <?php if ($hasOffers && $req['status'] === 'Жаңа'):
                                $offers = $pdo->prepare("SELECT o.*, u.full_name FROM offers o JOIN users u ON o.master_id = u.id WHERE request_id = ?");
                                $offers->execute([$req['id']]);
                                $all_offers = $offers->fetchAll();
                            ?>
                                <div class="mt-3 bg-white p-3 rounded-3 border">
                                    <div class="small fw-bold text-primary mb-2"><i class="fa-solid fa-tags me-1"></i>Шеберлердің баға ұсыныстары:</div>
                                    <?php if (empty($all_offers)): ?>
                                        <div class="small text-muted py-2">Шеберлер тапсырысты қарастыруда... Панельді жаңартып тұрыңыз.</div>
                                    <?php else: ?>
                                        <?php foreach ($all_offers as $off): ?>
                                            <div class="d-flex justify-content-between align-items-center mb-2 pb-2 border-bottom">
                                                <div>
                                                    <span class="fw-bold text-dark"><?=htmlspecialchars($off['full_name'])?></span>
                                                    <div class="small text-muted"><?=$off['comment'] ? htmlspecialchars($off['comment']) : 'Түсіндірме жоқ'?></div>
                                                </div>
                                                <div class="d-flex align-items-center gap-2">
                                                    <span class="text-success fw-bold fs-6"><?=$off['price']?> ₸</span>
                                                    <a href="client2.php?accept_offer=<?=$off['id']?>&req_id=<?=$req['id']?>" class="btn btn-sm btn-success fw-bold rounded-pill">Таңдау</a>
                                                </div>
                                            </div>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </div>

                            <!-- ЭТАП 3: ДИАГНОСТИКА ЖӘНЕ НҰСҚАУЛЫҚ -->
                            <?php elseif ($req['status'] === 'Диагностика жасалды'): ?>
                                <div class="mt-3 bg-warning bg-opacity-10 border border-warning p-3 rounded-3">
                                    <h6 class="fw-bold text-dark mb-2"><i class="fa-solid fa-stethoscope text-warning me-1"></i>Шебер диагностикасы:</h6>
                                    <p class="small text-dark mb-3"><strong>Анықталған ақаулық:</strong> <?=htmlspecialchars((string)($req['diagnosis_note'] ?? ''))?></p>

                                    <form method="POST">
                                        <input type="hidden" name="request_id" value="<?=$req['id']?>">
                                        <label class="form-label small fw-bold text-dark">Сіздің нұсқауыңыз (Мысалы: Тек экранын ауыстырыңыз):</label>
                                        <textarea name="client_instruction" class="form-control form-control-sm mb-2" rows="2" placeholder="Нұсқаулықты жазыңыз..." required></textarea>
                                        <button type="submit" name="confirm_instruction" class="btn btn-sm btn-warning fw-bold text-dark rounded-pill"><i class="fa-solid fa-paper-plane me-1"></i>Нұсқаулықты жіберу & Жөндеуді бастау</button>
                                    </form>
                                </div>

                            <!-- БАСҚА ЭТАПТАРДА: АКТ МЕН ЧАТ -->
                            <?php else: ?>
                                <div class="mt-3 bg-white p-3 rounded-3 border">
                                    <?php if (!empty($req['client_instruction'])): ?>
                                        <p class="small mb-2 text-primary"><strong>Сіздің нұсқауыңыз:</strong> <?=htmlspecialchars($req['client_instruction'])?></p>
                                    <?php endif; ?>
                                    <div class="d-flex justify-content-between align-items-center mt-2 pt-2 border-top">
                                        <span class="fw-bold text-success fs-6">Келісілген баға: <?=$req['agreed_price']?> ₸</span>
                                        <div class="d-flex gap-2">
                                            <div class="dropdown">
                                                <button class="btn btn-sm btn-outline-dark dropdown-toggle rounded-pill" type="button" data-bs-toggle="dropdown">
                                                    <i class="fa-solid fa-file-invoice me-1"></i> Акт (Құжаттар)
                                                </button>
                                                <ul class="dropdown-menu shadow">
                                                    <li><a class="dropdown-item small" href="act2.php?id=<?=$req['id']?>&type=agreement" target="_blank"><i class="fa-solid fa-file-contract text-primary me-2"></i>1. Келісім Актісі</a></li>
                                                    <li><a class="dropdown-item small" href="act2.php?id=<?=$req['id']?>&type=payment" target="_blank"><i class="fa-solid fa-receipt text-success me-2"></i>2. Төлем Чегі</a></li>
                                                    <li><a class="dropdown-item small" href="act2.php?id=<?=$req['id']?>&type=completion" target="_blank"><i class="fa-solid fa-file-signature text-dark me-2"></i>3. Қабылдау Актісі</a></li>
                                                </ul>
                                            </div>
                                            <?php if ($hasMessages): ?><a href="client2.php?chat=<?=$req['id']?>" class="btn btn-sm btn-primary rounded-pill"><i class="fa-solid fa-comments me-1"></i>Чат</a><?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>
</main>
<script src="desktop_assets/vendor/bootstrap/bootstrap.bundle.min.js"></script>
</body>
</html>
