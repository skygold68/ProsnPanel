<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';

session_start();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: login.php');
    exit;
}
if (!csrf_check($_POST['csrf'] ?? null)) {
    header('Location: login.php?error=2');
    exit;
}

$username = trim((string)($_POST['username'] ?? ''));
$password = (string)($_POST['password'] ?? '');

$s = get_setting();
$adminUser = (string)($s['adminuser'] ?? '');
$adminPass = (string)($s['adminpassword'] ?? '');

/* simple brute-force throttle: 5 tries per 10 minutes per session */
$_SESSION['login_tries'] = ($_SESSION['login_tries'] ?? 0) + 1;
if ($_SESSION['login_tries'] > 5 && ($_SESSION['first_try'] ?? 0) > (time() - 600)) {
    header('Location: login.php?error=1');
    exit;
}
if (($_SESSION['first_try'] ?? 0) < (time() - 600)) {
    $_SESSION['first_try'] = time();
    $_SESSION['login_tries'] = 1;
}

if (hash_equals($adminUser, $username) && hash_equals($adminPass, $password)) {
    session_regenerate_id(true);
    $_SESSION['admin_logged'] = true;
    $_SESSION['admin_user']   = $adminUser;
    $_SESSION['login_tries']  = 0;
    header('Location: index.php');
    exit;
}

header('Location: login.php?error=1');
exit;
