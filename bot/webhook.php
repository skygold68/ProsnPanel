<?php
/*
 * ProSn Panel | Telegram bot webhook (interactive)
 * Callback URL: /bot/webhook.php?s=<webhooksecret>
 * Users are matched by their telegramid column.
 * Commands:
 *   /start   — welcome + link status
 *   /status  — account status, traffic, dates
 *   /link    — SSH connection link
 *   /help    — command list
 */
require_once __DIR__ . '/../p/db.php';
require_once __DIR__ . '/../p/functions.php';

$s      = get_setting();
$secret = trim((string)($_GET['s'] ?? ''));
if ($secret === '' || $secret !== trim((string)($s['webhooksecret'] ?? ''))) {
    http_response_code(403);
    exit('forbidden');
}

$update = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($update)) exit('ok');

$chatId = (string)($update['message']['chat']['id'] ?? '');
$text   = trim((string)($update['message']['text'] ?? ''));
if ($chatId === '' || $text === '') exit('ok');

$cmd = '/' . mb_strtolower((string)explode('@', ltrim($text, '/'))[0]);

$user = db_fetch_one("SELECT * FROM users WHERE telegramid = ? LIMIT 1", 's', [$chatId]);

if ($text === '/start' || $cmd === '/help') {
    $msg = "به ربات پنل مدیریت خوش آمدید 👋\n\n"
         . "/status — وضعیت حساب و ترافیک\n"
         . "/link — لینک اتصال SSH\n"
         . "/help — راهنما";
    if ($user === null) {
        $msg .= "\n\n⚠️ حساب تلگرام شما به هیچ کاربر پنل متصل نیست؛ از مدیر بخواهید شناسه {$chatId} را به حساب شما اضافه کند.";
    } else {
        $msg .= "\n\nحساب شما: {$user['username']}";
    }
    tg_send($chatId, $msg);
    exit('ok');
}

if ($user === null) {
    tg_send($chatId, 'حساب تلگرام شما به هیچ کاربر پنل متصل نیست. از مدیر بخواهید شناسه تلگرام شما را در پنل ثبت کند.');
    exit('ok');
}

if ($cmd === '/status') {
    $usedMB   = (int)$user['upload'] + (int)$user['download'];
    $limitMB  = (int)$user['traffic'];
    $st       = user_status($user);
    $statusFa = $st === 'Active' ? 'فعال ✅' : ($st === 'Expired' ? 'منقضی ⏳' : 'غیرفعال 🚫');
    $limitTxt = $limitMB > 0 ? number_format($limitMB / 1024, 2) . ' GB' : 'نامحدود';
    $msg = "📊 وضعیت حساب {$user['username']}\n"
         . "━━━━━━━━━━━━━━━\n"
         . "وضعیت: {$statusFa}\n"
         . "مصرف: " . number_format($usedMB / 1024, 2) . " GB از {$limitTxt}\n"
         . "اتصال همزمان مجاز: {$user['multiuser']}\n"
         . "تاریخ شروع: " . (($user['startdate'] ?? '') !== '' ? $user['startdate'] : '—') . "\n"
         . "تاریخ پایان: " . (($user['finishdate'] ?? '') !== '' ? $user['finishdate'] : '—');
    tg_send($chatId, $msg);
} elseif ($cmd === '/link') {
    $port = (int)($s['sshport'] ?? 22);
    $link = 'ssh://' . $user['username'] . '@' . server_ip() . ':' . $port;
    tg_send($chatId, "🔗 لینک اتصال SSH شما:\n{$link}");
} else {
    tg_send($chatId, "دستور ناشناخته. از /help استفاده کنید.");
}

echo 'ok';
