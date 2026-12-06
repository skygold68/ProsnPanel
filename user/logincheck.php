<?php
/*
 * ProSn Panel | user login check
 * verifies SSH credentials against /etc/shadow
 * (www-data has NOPASSWD sudo for /bin/cat)
 * brute-force guard: 3 wrong tries -> 5 minute lock
 */
require_once __DIR__ . '/../p/db.php';
require_once __DIR__ . '/../p/functions.php';

session_start();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: login.php');
    exit;
}

/* brute-force guard */
$now = time();
if (!empty($_SESSION['ulock_until']) && $now < (int)$_SESSION['ulock_until']) {
    header('Location: login.php?error=3');
    exit;
}

$username = trim((string)($_POST['username'] ?? ''));
$password = (string)($_POST['password'] ?? '');

if ($username === '' || $password === '') {
    header('Location: login.php?error=1');
    exit;
}

/* limit username charset (defense in depth) */
if (!preg_match('/^[a-zA-Z][a-zA-Z0-9._-]{0,31}$/', $username)) {
    header('Location: login.php?error=1');
    exit;
}

$shadow = shell_exec('sudo /usr/bin/cat /etc/shadow 2>/dev/null');
$hash = null;
foreach (preg_split('/\r?\n/', (string)$shadow) as $line) {
    $f = explode(':', $line, 3);
    if (($f[0] ?? '') === $username) {
        $hash = $f[1] ?? null;
        break;
    }
}

$valid = false;
if (is_string($hash) && strlen($hash) > 10) {
    $valid = hash_equals(crypt($password, $hash), $hash);
}

if (!$valid) {
    $_SESSION['ufails'] = (int)($_SESSION['ufails'] ?? 0) + 1;
    if ((int)$_SESSION['ufails'] >= 3) {
        $_SESSION['ulock_until'] = $now + 300;   // 5 minutes
        $_SESSION['ufails'] = 0;
    }
    header('Location: login.php?error=1');
    exit;
}

$_SESSION['ufails'] = 0;
unset($_SESSION['ulock_until']);

$user = check_user_exists($username);
if (!$user) {
    /* system user not registered in panel yet */
    header('Location: login.php?error=2');
    exit;
}
if ($user['enable'] !== 'true') {
    header('Location: login.php?error=2');
    exit;
}

session_regenerate_id(true);
$_SESSION['vpn_user'] = $username;
header('Location: index.php');
exit;
