<?php
/*
 * ProSn Panel | posttraffic (cron, every minute, root)
 * 1. samples per-user traffic with nethogs (10s window, extrapolated to 60s)
 * 2. adds usage to DB (upload/download in MB)
 * 3. disables users who exceeded their traffic limit (+ telegram notice)
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';

const DAT_FILE     = '/var/www/prosn-traffic.dat';
const SAMPLE_SECONDS = 10;   // sampling window used by prosn-traffic.sh
const EXTRAPOLATE    = 6;    // 60 / 10

/* run sampler */
shell_exec('bash ' . escapeshellarg(__DIR__ . '/prosn-traffic.sh'));

if (!is_file(DAT_FILE)) {
    exit(0);
}

$lines = @file(DAT_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
$noticeUsers = [];

foreach ($lines as $line) {
    $f = explode("\t", trim($line));
    if (count($f) < 3) continue;
    [$username, $sentKB, $recvKB] = $f;
    if ($username === '' || $username === 'root') continue;

    $user = check_user_exists($username);
    if (!$user) continue;

    $addUpMB   = ((float)$sentKB / 1024) * EXTRAPOLATE;
    $addDownMB = ((float)$recvKB / 1024) * EXTRAPOLATE;

    db_exec(
        "UPDATE users SET upload = upload + ?, download = download + ?, lastonline = NOW() WHERE username = ?",
        'dds', [round($addUpMB, 2), round($addDownMB, 2), $username]
    );

    /* traffic limit check */
    $limit = (int)$user['traffic'];
    if ($limit > 0) {
        $used = (int)$user['upload'] + (int)$user['download'] + $addUpMB + $addDownMB;
        if ($used >= $limit && $user['enable'] === 'true') {
            db_exec("UPDATE users SET enable = 'false' WHERE username = ?", 's', [$username]);
            $noticeUsers[] = $username;
        }
    }
}

/* telegram notice for users who hit the limit */
$s = get_setting();
if ($noticeUsers && !empty($s['botToken'])) {
    foreach ($noticeUsers as $username) {
        $u = check_user_exists($username);
        if ($u && !empty($u['telegramid'])) {
            $msg = (string)($s['trafficmsg'] ?? 'ترافیک اشتراک شما به پایان رسید ❌');
            tg_send((string)$u['telegramid'], $msg);
        }
    }
}
