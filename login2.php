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

$authRegister = false;
require __DIR__ . '/auth_view.php';
