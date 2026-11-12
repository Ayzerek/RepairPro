
<?php
require_once 'db2.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email'] ?? '');
    $password = trim($_POST['password'] ?? '');

    // Дайын админ логині мен паролі
    $admin_email = 'admin@gmail.com';
    $admin_password = 'Admin123';

    if ($email === $admin_email && $password === $admin_password) {

        session_regenerate_id(true);

        $_SESSION['user_id'] = 1;
        $_SESSION['full_name'] = 'Администратор';
        $_SESSION['role'] = 'admin';

        header('Location: admin2.php');
        exit;
    }

    // Қалған қолданушыларды дерекқордан тексеру
    if (!empty($email) && !empty($password)) {
        $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
        $stmt->execute([$email]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (
            $user &&
            ($password === $user['password'] ||
            password_verify($password, $user['password']))
        ) {
            session_regenerate_id(true);

            $_SESSION['user_id'] = $user['id'];
            $_SESSION['full_name'] = $user['full_name'];
            $_SESSION['role'] = $user['role'];

            if ($user['role'] === 'admin') {
                header('Location: admin2.php');
            } elseif ($user['role'] === 'master') {
                header('Location: master2.php');
            } else {
                header('Location: client2.php');
            }
            exit;
        } else {
            $error = 'Email немесе пароль қате!';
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
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Жүйеге кіру</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">

    <style>
        body {
            background: #0f172a;
            min-height: 100vh;
            color: #fff;
        }

        .auth-card {
            background: rgba(30, 41, 59, 0.85);
            border: 1px solid rgba(255,255,255,0.1);
            border-radius: 16px;
        }

        .form-control {
            background: #1e293b;
            border: 1px solid #334155;
            color: #fff;
        }

        .form-control:focus {
            background: #1e293b;
            color: #fff;
            border-color: #3b82f6;
        }

        .admin-info {
            background: #1e293b;
            border-radius: 8px;
            padding: 12px;
            font-size: 13px;
            margin-top: 20px;
        }
    </style>
</head>

<body class="d-flex align-items-center justify-content-center min-vh-100">

<div class="container" style="max-width: 400px;">

    <div class="auth-card p-4 p-md-5 shadow-lg">

        <div class="text-center mb-4">
            <i class="fa-solid fa-screwdriver-wrench text-primary fs-1 mb-2"></i>
            <h3 class="fw-bold">Жүйеге кіру</h3>
        </div>

        <?php if ($error): ?>
            <div class="alert alert-danger py-2 small">
                <?= htmlspecialchars($error) ?>
            </div>
        <?php endif; ?>

        <form method="POST">

            <div class="mb-3">
                <label class="form-label small fw-bold">Email</label>
                <input
                    type="email"
                    name="email"
                    class="form-control"
                    required
                    placeholder="example@gmail.com"
                >
            </div>

            <div class="mb-4">
                <label class="form-label small fw-bold">Пароль</label>
                <input
                    type="password"
                    name="password"
                    class="form-control"
                    required
                    placeholder="******"
                >
            </div>

            <button type="submit" class="btn btn-primary w-100 fw-bold py-2">
                Кіру
            </button>

        </form>

        <div class="admin-info">
            <div class="text-info fw-bold mb-2">
                <i class="fa-solid fa-user-shield"></i> Администратор
            </div>
            Email: admin@gmail.com<br>
            Пароль: Admin123
        </div>

        <div class="text-center mt-3">
            <small class="text-muted">
                Аккаунтыңыз жоқ па?
                <a href="register.php" class="text-primary fw-bold">Тіркелу</a>
            </small>
        </div>

    </div>
</div>

</body>
</html>
