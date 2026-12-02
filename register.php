<?php
require_once 'db2.php';

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $full_name = trim($_POST['full_name']);
    $email = trim($_POST['email']);
    $phone = trim($_POST['phone']);
    $password = trim($_POST['password']);
    $role = $_POST['role'] ?? 'client';

    if (!in_array($role, ['client', 'master'], true)) {
        $error = 'Тізімнен тіркелу рөлін таңдаңыз.';
    } elseif (!empty($full_name) && !empty($email) && !empty($password)) {
        $check = $pdo->prepare("SELECT id FROM users WHERE email = ?");
        $check->execute([$email]);

        if ($check->rowCount() > 0) {
            $error = 'Бұл Email бұрын тіркеліп қойған!';
        } else {
            $hashed_password = password_hash($password, PASSWORD_BCRYPT);
            
            $stmt = $pdo->prepare("INSERT INTO users (full_name, email, password, phone, role) VALUES (?, ?, ?, ?, ?)");
            if ($stmt->execute([$full_name, $email, $hashed_password, $phone, $role])) {
                $success = 'Сәтті тіркелдіңіз!';
            } else {
                $error = 'Тіркелу кезінде қате шықты!';
            }
        }
    } else {
        $error = 'Барлық өрістерді толтырыңыз!';
    }
}
?>
<!DOCTYPE html>
<html lang="kk">
<head>
    <meta charset="UTF-8">
    <title>Тіркелу</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        body { background: #0f172a; min-height: 100vh; color: #fff; }
        .auth-card { background: rgba(30, 41, 59, 0.85); border: 1px solid rgba(255,255,255,0.1); border-radius: 16px; }
        .form-control, .form-select { background: #1e293b; border: 1px solid #334155; color: #fff; }
        .form-control:focus, .form-select:focus { background: #1e293b; color: #fff; border-color: #3b82f6; }
    </style>
</head>
<body class="d-flex align-items-center justify-content-center py-5">
<div class="container" style="max-width: 420px;">
    <div class="auth-card p-4 p-md-5 shadow-lg">
        <div class="text-center mb-4">
            <i class="fa-solid fa-user-plus text-primary fs-1 mb-2"></i>
            <h3 class="fw-bold">Тіркелу</h3>
        </div>
        
        <?php if ($error): ?><div class="alert alert-danger py-2 small"><?=$error?></div><?php endif; ?>

        <?php if ($success): ?>
            <div class="alert alert-success text-center py-2">
                <?=$success?> <br>
                <a href="login2.php" class="btn btn-sm btn-light mt-2 fw-bold w-100">Кіру бетіне өту</a>
            </div>
        <?php else: ?>
            <form method="POST">
                <div class="mb-3">
                    <label class="form-label small fw-bold">Аты-жөніңіз (ФИО)</label>
                    <input type="text" name="full_name" class="form-control" required placeholder="Арман Серіков">
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-bold">Email</label>
                    <input type="email" name="email" class="form-control" required placeholder="example@gmail.com">
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-bold">Телефон нөмірі</label>
                    <input type="text" name="phone" class="form-control" placeholder="+7 707 123 45 67">
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-bold">Пароль</label>
                    <input type="password" name="password" class="form-control" required placeholder="******">
                </div>
                <div class="mb-4">
                    <label class="form-label small fw-bold">Аккаунт түрі (Рөлі)</label>
                    <select name="role" class="form-select" required>
                        <option value="client">Клиент (Тапсырыс беруші)</option>
                        <option value="master">Шебер (Мастер)</option>
                    </select>
                </div>
                <button type="submit" class="btn btn-primary w-100 fw-bold py-2">Тіркелу</button>
            </form>
            <div class="text-center mt-3">
                <small class="text-muted">Аккаунтыңыз бар ма? <a href="login2.php" class="text-primary fw-bold">Кіру</a></small>
            </div>
        <?php endif; ?>
    </div>
</div>
</body>
</html>
