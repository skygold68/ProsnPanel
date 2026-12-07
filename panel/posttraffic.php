<?php
/*
 * ProSn Panel | posttraffic (cron, every minute, root)
 * 1. samples per-user traffic with nethogs (10s window, extrapolated to 60s)
 * 2. adds usage to DB (upload/download in MB)
 * 3. adds OpenVPN per-session traffic from the client-disconnect hook
 * 4. disables users who exceeded their traffic limit (+ telegram notice)
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';

const DAT_FILE        = '/var/www/prosn-traffic.dat';
const OVPN_TRAFFIC_LOG = '/var/log/openvpn/traffic.log';
const SAMPLE_SECONDS  = 10;   // sampling window used by prosn-traffic.sh
const EXTRAPOLATE     = 6;    // 60 / 10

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
    $f = explode("\\t", trim($line));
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

/* ---- OpenVPN per-session traffic (client-disconnect hook) ----
 * /etc/openvpn/prosn/disconnect.sh appends one line per finished
 * session:  <username> <bytes_received> <bytes_sent>
 * posttraffic runs as root, so the file is read and truncated here.
 * OpenVPN traffic is invisible to nethogs per-user accounting (the
 * tunnel daemon runs as root), so this is the ONLY source of
 * per-user OpenVPN traffic. */
if (is_file(OVPN_TRAFFIC_LOG)) {
    $fp = @fopen(OVPN_TRAFFIC_LOG, 'r+');
    if ($fp) {
        @flock($fp, LOCK_EX);
        $ovpnLines = [];
        while (($l = fgets($fp)) !== false) {
            $l = trim($l);
            if ($l !== '') $ovpnLines[] = $l;
        }
        ftruncate($fp, 0);
        fflush($fp);
        @flock($fp, LOCK_UN);
        fclose($fp);

        foreach ($ovpnLines as $l) {
            $f = preg_split('/\\s+/', $l);
            if (count($f) < 3) continue;
            [$uname, $rxB, $txB] = $f;
            if ($uname === '' || $uname === 'root' || $uname === 'UNDEF' || $uname === 'openvpn') continue;
            if (!ctype_digit((string)$rxB)) $rxB = '0';
            if (!ctype_digit((string)$txB)) $txB = '0';
            if ($rxB === '0' && $txB === '0') continue;

            $user = check_user_exists($uname);
            if (!$user) continue;

            $addUpMB   = ((int)$txB) / 1048576;      // client upload = bytes sent by client
            $addDownMB = ((int)$rxB) / 1048576;      // client download = bytes received by client

            db_exec(
                "UPDATE users SET upload = upload + ?, download = download + ?, lastonline = NOW() WHERE username = ?",
                'dds', [round($addUpMB, 2), round($addDownMB, 2), $uname]
            );
            $dayUpMB   += $addUpMB;
            $dayDownMB += $addDownMB;

            /* traffic limit check */
            $limit = (int)$user['traffic'];
            if ($limit > 0) {
                $used = (int)$user['upload'] + (int)$user['download'] + $addUpMB + $addDownMB;
                if ($used >= $limit && $user['enable'] === 'true') {
                    db_exec("UPDATE users SET enable = 'false' WHERE username = ?", 's', [$uname]);
                    $noticeUsers[] = $uname;
                }
            }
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
