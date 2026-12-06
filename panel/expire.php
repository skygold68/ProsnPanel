<?php
/*
 * ProSn Panel | expire (cron, every minute, root)
 * 1. activates first-connection users when they log in for the first time
 * 2. updates lastonline for currently-online users
 * 3. disables expired users (+ telegram notice)
 * 4. auto-deletes expired users after N days (setting.expireddays)
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';

$today = today();
$onlineMap = online_count_map();
$onlineNames = array_keys($onlineMap);
$expiredNow = [];

/* ---------- 1. first-connection activation ---------- */
$pending = db_fetch_all(
    "SELECT username, days FROM users
     WHERE startdate IS NULL AND finishdate = '2100-01-01' AND days > 0 AND enable = 'true'"
);
foreach ($pending as $u) {
    if (in_array($u['username'], $onlineNames, true)) {
        $finish = date('Y-m-d', strtotime('+' . (int)$u['days'] . ' day'));
        db_exec(
            "UPDATE users SET startdate = ?, finishdate = ? WHERE username = ?",
            'ss', [$today, $finish, $u['username']]
        );
    }
}

/* ---------- 2. lastonline ---------- */
foreach ($onlineNames as $name) {
    if (check_user_exists($name)) {
        db_exec("UPDATE users SET lastonline = NOW() WHERE username = ?", 's', [$name]);
    }
}

/* ---------- 3. expire users ---------- */
$toExpire = db_fetch_all(
    "SELECT username, telegramid, finishdate FROM users
     WHERE enable = 'true'
       AND finishdate IS NOT NULL
       AND finishdate <> '2100-01-01'
       AND finishdate < CURDATE()"
);
$s = get_setting();
foreach ($toExpire as $u) {
    /* enable='expired' — same state name the family panels use,
     * so imported/expired users read identically from the API too */
    db_exec("UPDATE users SET enable = 'expired' WHERE username = ?", 's', [$u['username']]);
    $expiredNow[] = $u['username'];
    if (!empty($s['botToken']) && !empty($u['telegramid'])) {
        $msg = (string)($s['expiremsg'] ?? 'اشتراک شما منقضی شد ⏳');
        $msg = str_replace('{finishdate}', (string)$u['finishdate'], $msg);
        tg_send((string)$u['telegramid'], $msg);
    }
}

/* ---------- 4. auto-delete expired users ---------- */
$delDays = (int)($s['expireddays'] ?? 0);
if ($delDays > 0) {
    $rows = db_fetch_all(
        "SELECT username FROM users
         WHERE finishdate IS NOT NULL
           AND finishdate <> '2100-01-01'
           AND finishdate < DATE_SUB(CURDATE(), INTERVAL ? DAY)",
        'i', [$delDays]
    );
    foreach ($rows as $u) {
        prosn_delete_user((string)$u['username']);
    }
}

/* optional log */
@file_put_contents(
    __DIR__ . '/log/expire.log',
    date('Y-m-d H:i:s') . " expired=" . count($expiredNow) . " online=" . count($onlineNames) . "\n",
    FILE_APPEND
);
