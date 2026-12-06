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

/* trafficlog exists? (upgraded installs from older schema) */
db_exec("CREATE TABLE IF NOT EXISTS trafficlog (
    d DATE NOT NULL,
    upload BIGINT NOT NULL DEFAULT 0,
    download BIGINT NOT NULL DEFAULT 0,
    PRIMARY KEY (d)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$lines = @file(DAT_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
$noticeUsers = [];
$dayUpMB = 0.0;   // total added traffic this run -> daily log
$dayDownMB = 0.0;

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
    $dayUpMB   += $addUpMB;
    $dayDownMB += $addDownMB;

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

/* daily traffic log (dashboard chart) */
if ($dayUpMB > 0 || $dayDownMB > 0) {
    db_exec(
        "INSERT INTO trafficlog (d, upload, download) VALUES (CURDATE(), ?, ?)
         ON DUPLICATE KEY UPDATE upload = upload + VALUES(upload), download = download + VALUES(download)",
        'dd', [round($dayUpMB, 2), round($dayDownMB, 2)]
    );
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
