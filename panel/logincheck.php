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

/* anti-hacker lock: configurable in Settings > Anti-hacker (max tries / lock minutes) */
$ahMax  = max(1, (int)($s['antihackermax'] ?? 5));
$ahLock = max(1, (int)($s['antihackerlock'] ?? 10)) * 60;
$_SESSION['login_tries'] = ($_SESSION['login_tries'] ?? 0) + 1;
if ($_SESSION['login_tries'] > $ahMax && ($_SESSION['first_try'] ?? 0) > (time() - $ahLock)) {
    header('Location: login.php?error=3');
    exit;
}
if (($_SESSION['first_try'] ?? 0) < (time() - $ahLock)) {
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
