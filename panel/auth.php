<?php
/*
 * ProSn Panel | auth guard for admin pages
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
if (empty($_SESSION['admin_logged']) || $_SESSION['admin_logged'] !== true) {
    if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
        json_out(['ok' => false, 'error' => 'Not Logged In'], 401);
    }
    header('Location: login.php');
    exit;
}

$ADMIN_USER = (string)$_SESSION['admin_user'];
