<?php
require_once 'db2.php';
session_destroy();
header('Location: login2.php');
exit;
?>