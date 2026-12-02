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

$authRegister = true;
require __DIR__ . '/auth_view.php';
