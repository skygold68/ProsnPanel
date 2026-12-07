<?php
/*
 * ProSn Panel | unified OpenVPN client config download
 * One .ovpn file for ALL users - each user logs in with their own
 * panel username/password (PAM). The server's DNS is inside the file
 * and is also pushed by the server.
 * Access: logged-in admin OR logged-in panel user.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$isAdmin = !empty($_SESSION['admin_logged']) && $_SESSION['admin_logged'] === true;
$isUser  = !empty($_SESSION['vpn_user']);

if (!$isAdmin && !$isUser) {
    header('Location: login.php');
    exit;
}

$ovpnFile = '/var/www/html/p/openvpn/client.ovpn';

if (!is_file($ovpnFile) || filesize($ovpnFile) === 0) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'کانفیگ OpenVPN ساخته نشده است.';
    echo "\nOpenVPN config not found.";
    echo "\nاز کنسول سرور، گزینه 13 (Install OpenVPN) را اجرا کنید یا در تنظیمات > پورت‌ها، پورت OpenVPN را فعال کنید.";
    exit;
}

$s   = get_setting();
$ovp = (int)($s['openvpnport'] ?? 0);
if ($ovp <= 0) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'OpenVPN در تنظیمات غیرفعال است (پورت OpenVPN = 0).';
    exit;
}

header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="prosn-openvpn.ovpn"');
header('Content-Length: ' . filesize($ovpnFile));
header('X-Content-Type-Options: nosniff');
readfile($ovpnFile);
exit;
