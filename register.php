<?php
declare(strict_types=1);
require_once __DIR__.'/db2.php';
$error = '';
$success = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $text = static fn(string $name): string => is_string($_POST[$name] ?? null) ? trim($_POST[$name]) : '';
    $name = $text('full_name');
    $email = $text('email');
    $phone = $text('phone');
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    if ($name === '' || mb_strlen($name) > 100 || !filter_var($email, FILTER_VALIDATE_EMAIL) ||
        strlen($email) > 150 || mb_strlen($phone) > 20 || $password === '' || strlen($password) > 72 || str_contains($password, "\0")) {
        $error = 'Аты-жөніңізді, электрондық поштаны және құпиясөзді тексеріңіз.';
    } else {
        $add = $pdo->prepare("INSERT INTO users (full_name, email, phone, password, role) VALUES (?, ?, ?, ?, 'client')");
        try {
            $add->execute([$name, $email, $phone, password_hash($password, PASSWORD_DEFAULT)]);
            $success = 'Клиент аккаунтыңыз ашылды.';
        } catch (PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0) !== 1062) throw $e;
            $error = 'Бұл электрондық пошта бұрын тіркелген.';
        }
    }
}
$authRegister = true;
require __DIR__.'/auth_view.php';
