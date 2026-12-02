<?php
declare(strict_types=1);
require_once __DIR__.'/db2.php';
require_once __DIR__.'/auth.php';

$portal = $_GET['portal'] ?? null;
if ($portal !== null && !in_array($portal, ['client', 'master'], true)) {
    http_response_code(404);
    exit;
}
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    $viewer = rpPasswordLogin($pdo, $email, $password, $portal);
    if ($viewer) {
        $home = ['admin' => 'admin2.php', 'master' => 'master2.php', 'client' => 'client2.php'];
        header('Location: ' . $home[$viewer['role']], true, 302);
        exit;
    }
    $error = 'Электрондық пошта немесе құпиясөз қате.';
}
$authRegister = false;
require __DIR__.'/auth_view.php';
