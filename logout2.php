<?php
declare(strict_types=1);
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
header('Cache-Control: private, no-store, max-age=0');
$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $cookie = session_get_cookie_params();
    setcookie(session_name(), '', ['expires'=>time()-3600, 'path'=>$cookie['path'],
        'domain'=>$cookie['domain'], 'secure'=>$cookie['secure'], 'httponly'=>$cookie['httponly'],
        'samesite'=>$cookie['samesite'] ?: 'Lax']);
}
session_destroy();
header('Location: login2.php', true, 303);
exit;
