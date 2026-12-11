<?php
/*
 * ProSn Panel | internal AJAX endpoints (admin, session protected)
 */
require_once __DIR__ . '/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_out(['ok' => false, 'error' => 'POST Required'], 405);
}
if (!csrf_check($_POST['csrf'] ?? null)) {
    json_out(['ok' => false, 'error' => 'Invalid CSRF Token'], 403);
}

$action = (string)($_POST['action'] ?? '');

/* ---------- helpers for ajax ---------- */
function random_password(int $len = 8, string $type = 'alnum'): string
{
    $chars = 'abcdefghjkmnpqrstuvwxyz23456789';
    if ($type === 'num')   $chars = '0123456789';
    if ($type === 'alpha') $chars = 'abcdefghjkmnpqrstuvwxyz';
    $p = '';
    for ($i = 0; $i < $len; $i++) $p .= $chars[random_int(0, strlen($chars) - 1)];
    return $p;
}

switch ($action) {

    /* ================= add single user ================= */
    case 'adduser': {
        $trafficGB = (float)($_POST['traffic_gb'] ?? 0);
        $trafficMB = $trafficGB > 0 ? (int)round($trafficGB * 1024) : 0;
        $days      = (int)($_POST['days'] ?? 0);
        $opts = [
            'email'      => (string)($_POST['email'] ?? ''),
            'mobile'     => (string)($_POST['mobile'] ?? ''),
            'multiuser'  => (int)($_POST['multiuser'] ?? 1),
            'traffic'    => $trafficMB,
            'days'       => $days,
        ];
        if (!empty($_POST['firstconn'])) {
            $opts['finishdate'] = '2100-01-01';   // activate on first connection
        } elseif (!empty($_POST['finishdate'])) {
            $opts['finishdate'] = (string)$_POST['finishdate'];
        }
        $res = prosn_create_user(trim((string)$_POST['username']), (string)$_POST['password'], $opts);
        if (!$res['ok']) json_out(['ok' => false, 'error' => $res['error']]);
        json_out(['ok' => true, 'message' => 'کاربر با موفقیت ساخته شد']);
    }

    /* ================= bulk users ================= */
    case 'addbulk': {
        $count    = max(1, min(100, (int)($_POST['count'] ?? 1)));
        $prefix   = preg_replace('/[^a-zA-Z0-9._-]/', '', (string)($_POST['prefix'] ?? 'user'));
        $startnum = max(1, (int)($_POST['startnum'] ?? 1));
        if ($prefix === '') json_out(['ok' => false, 'error' => 'Invalid Prefix']);
        $passmode = (string)($_POST['passmode'] ?? 'random');
        $passtype = (string)($_POST['passtype'] ?? 'alnum');   // alnum | num | alpha
        $passlen  = max(4, min(32, (int)($_POST['passlen'] ?? 8)));
        $fixed    = (string)($_POST['fixedpass'] ?? '');
        $trafficGB = (float)($_POST['traffic_gb'] ?? 0);
        $trafficMB = $trafficGB > 0 ? (int)round($trafficGB * 1024) : 0;
        $days = (int)($_POST['days'] ?? 0);
        $multi = max(1, (int)($_POST['multiuser'] ?? 1));

        $created = []; $failed = [];
        for ($i = 0; $i < $count; $i++) {
            $username = $prefix . ($startnum + $i);
            if (check_user_exists($username) || system_user_exists($username)) { $failed[] = $username; continue; }
            $password = $passmode === 'same' ? $username : ($passmode === 'fixed' && $fixed !== '' ? $fixed : random_password($passlen, $passtype));
            $res = prosn_create_user($username, $password, ['traffic' => $trafficMB, 'days' => $days, 'multiuser' => $multi]);
            if ($res['ok']) $created[] = ['username' => $username, 'password' => $password];
            else $failed[] = $username;
        }
        json_out(['ok' => true, 'created' => $created, 'failed' => $failed,
                  'message' => count($created) . ' کاربر ساخته شد']);
    }

    /* ================= edit user ================= */
    case 'edituser': {
        $username = trim((string)($_POST['username'] ?? ''));
        $user = check_user_exists($username);
        if (!$user) json_out(['ok' => false, 'error' => 'User Not Found']);
        $fields = [];
        foreach (['password', 'email', 'mobile', 'finishdate'] as $f) {
            if (isset($_POST[$f]) && $_POST[$f] !== '') $fields[$f] = $_POST[$f];
        }
        if (isset($_POST['multiuser']) && $_POST['multiuser'] !== '') $fields['multiuser'] = (int)$_POST['multiuser'];
        if (isset($_POST['traffic_gb']) && $_POST['traffic_gb'] !== '') {
            $gb = (float)$_POST['traffic_gb'];
            $fields['traffic'] = $gb > 0 ? (int)round($gb * 1024) : 0;
        }
        prosn_edit_user($user, $fields);
        json_out(['ok' => true, 'message' => 'تغییرات ذخیره شد']);
    }

    /* ================= renew user ================= */
    case 'renewuser': {
        $username = trim((string)($_POST['username'] ?? ''));
        $months   = (int)($_POST['months'] ?? 0);
        $user = check_user_exists($username);
        if (!$user) json_out(['ok' => false, 'error' => 'User Not Found']);
        if ($months < 1 || $months > 12) json_out(['ok' => false, 'error' => 'Invalid Months']);
        $base = $user['finishdate'] ? strtotime((string)$user['finishdate']) : time();
        if ($user['finishdate'] === '2100-01-01' || $base < time()) $base = time();
        $newFinish = date('Y-m-d', strtotime('+' . $months . ' month', $base));
        db_exec("UPDATE users SET finishdate = ?, enable = 'true' WHERE username = ?", 'ss', [$newFinish, $username]);
        unlock_system_user($username);
        /* telegram notice */
        $s = get_setting();
        if (!empty($s['botToken']) && !empty($user['telegramid'])) {
            $msg = $s['renewmsg'] ?? 'اشتراک شما تا {finishdate} تمدید شد.';
            $msg = str_replace('{finishdate}', $newFinish, (string)$msg);
            tg_send((string)$user['telegramid'], $msg);
        }
        json_out(['ok' => true, 'message' => 'اشتراک تا ' . $newFinish . ' تمدید شد']);
    }

    /* ================= suspend / unsuspend ================= */
    case 'suspenduser': {
        $username = trim((string)($_POST['username'] ?? ''));
        $user = check_user_exists($username);
        if (!$user) json_out(['ok' => false, 'error' => 'User Not Found']);
        prosn_suspend_user($username);
        json_out(['ok' => true, 'message' => 'کاربر معلق شد']);
    }
    case 'unsuspenduser': {
        $username = trim((string)($_POST['username'] ?? ''));
        $user = check_user_exists($username);
        if (!$user) json_out(['ok' => false, 'error' => 'User Not Found']);
        prosn_unsuspend_user($username);
        json_out(['ok' => true, 'message' => 'تعلیق کاربر برداشته شد']);
    }

    /* ================= reset traffic ================= */
    case 'resettraffic': {
        $username = trim((string)($_POST['username'] ?? ''));
        $user = check_user_exists($username);
        if (!$user) json_out(['ok' => false, 'error' => 'User Not Found']);
        db_exec("UPDATE users SET upload = 0, download = 0 WHERE username = ?", 's', [$username]);
        json_out(['ok' => true, 'message' => 'ترافیک کاربر بازنشانی شد']);
    }

    /* ================= delete user ================= */
    case 'deleteuser': {
        $username = trim((string)($_POST['username'] ?? ''));
        $user = check_user_exists($username);
        if (!$user) json_out(['ok' => false, 'error' => 'User Not Found']);
        prosn_delete_user($username);
        json_out(['ok' => true, 'message' => 'کاربر حذف شد']);
    }

    /* ================= QR code ================= */
    case 'qr': {
        $username = trim((string)($_POST['username'] ?? ''));
        $user = check_user_exists($username);
        if (!$user) json_out(['ok' => false, 'error' => 'User Not Found']);
        $s = get_setting();
        $ip   = server_ip();
        $port = (int)($s['sshport'] ?? 22);
        $link = 'ssh://' . $username . '@' . $ip . ':' . $port;
        $img  = shell_exec('qrencode -t PNG -s 6 -o - ' . escapeshellarg($link) . ' 2>/dev/null');
        if (!$img) json_out(['ok' => false, 'error' => 'qrencode failed']);
        json_out(['ok' => true, 'link' => $link, 'img' => 'data:image/png;base64,' . base64_encode($img)]);
    }

    /* ================= online users ================= */
    case 'online': {
        $users = online_users();

        /* merge connected-since from the unified collector file
         * (www-data readable) so the online modal can show the live
         * connection duration without any extra sudo call */
        $sinceMap = [];
        $coll = json_decode((string)@file_get_contents('/var/lib/prosn/online.json'), true);
        if (is_array($coll) && isset($coll['users']) && is_array($coll['users'])) {
            foreach ($coll['users'] as $s) {
                if (!is_array($s)) continue;
                $su = (string)($s['username'] ?? '');
                $sn = (string)($s['since'] ?? '');
                if ($su !== '' && $sn !== '') $sinceMap[$su . '|' . (string)($s['ip'] ?? '')] = $sn;
            }
        }
        foreach ($users as &$o) {
            $k = (string)$o['username'] . '|' . (string)($o['ip'] ?? '');
            if (isset($sinceMap[$k])) $o['since'] = $sinceMap[$k];
        }
        unset($o);

        /* ---- live per-user dashboard state (10-second auto refresh) ----
         * the browser updates the users table IN PLACE: online badge,
         * remaining-time cell, traffic bar and status badge — connect /
         * disconnect / first-connection activation become visible
         * without a page reload. */
        $cnt = [];
        foreach ($users as $o) {
            $cnt[$o['username']] = ($cnt[$o['username']] ?? 0) + 1;
        }
        $states = [];
        $rows = db_fetch_all(
            "SELECT username, multiuser, traffic, upload, download, startdate, finishdate, enable FROM users"
        );
        foreach ($rows as $r) {
            $u     = (string)$r['username'];
            $on    = (int)($cnt[$u] ?? 0);
            $multi = max(1, (int)$r['multiuser']);
            $used  = (int)$r['upload'] + (int)$r['download'];
            $limit = (int)$r['traffic'];
            $pct   = $limit > 0 ? min(100, (int)round($used / $limit * 100)) : 0;
            $stTxt = user_status($r);
            $over  = $on > $multi;

            /* remaining-time text — EXACTLY the index.php rendering */
            $fd = (string)($r['finishdate'] ?? '');
            if ($fd === '2100-01-01') {
                $remTxt = 'شروع نشده (اولین اتصال)'; $remCls = '';
                $remTitle = 'finishdate: 2100-01-01 — از اولین اتصال محاسبه می‌شود';
            } elseif ($fd === '') {
                $remTxt = 'بدون انقضا'; $remCls = 'text-success';
                $remTitle = 'تاریخ پایانی تعیین نشده است';
            } else {
                $diff = (int)strtotime($fd . ' 23:59:59') - time();
                if ($diff >= 0) {
                    $d = intdiv($diff, 86400);
                    $h = intdiv($diff % 86400, 3600);
                    $remTxt = $d . ' روز و ' . $h . ' ساعت';
                    $remCls = 'text-success fw-bold';
                } else {
                    $a = abs($diff);
                    $d = intdiv($a, 86400);
                    $h = intdiv($a % 86400, 3600);
                    $remTxt = '-' . $d . ' روز و -' . $h . ' ساعت';
                    $remCls = 'text-danger fw-bold';
                }
                $remTitle = 'تاریخ پایان: ' . $fd;
            }

            $states[$u] = [
                'online'    => $on,
                'multi'     => $multi,
                'over'      => $over,
                'rem'       => $remTxt,
                'remCls'    => $remCls,
                'remTitle'  => $remTitle,
                'usedGB'    => number_format($used / 1024, 2),
                'limitGB'   => $limit > 0 ? number_format($limit / 1024, 2) : '',
                'pct'       => $pct,
                'barCls'    => $pct > 90 ? 'bg-danger' : ($pct > 70 ? 'bg-warning' : 'bg-primary'),
                'status'    => $stTxt === 'Active' ? 'فعال' : ($stTxt === 'Expired' ? 'منقضی' : 'غیرفعال'),
                'statusCls' => 'bg-' . ($stTxt === 'Active' ? 'success' : ($stTxt === 'Expired' ? 'danger' : 'secondary')),
            ];
        }

        $srvB = server_traffic_bytes();
        json_out([
            'ok'          => true,
            'users'       => $users,
            'states'      => $states,
            'onlineCount' => count($users),
            /* live server stats — the dashboard cards / health bars /
             * traffic cards refresh in place every 10 seconds without
             * a page reload */
            'stats'       => [
                'totalUsers'     => (int)db_fetch_value("SELECT COUNT(*) FROM users"),
                'activeUsers'    => (int)db_fetch_value("SELECT COUNT(*) FROM users WHERE enable = 'true' AND (finishdate IS NULL OR finishdate >= CURDATE() OR finishdate = '2100-01-01')"),
                'memPct'         => server_memory_percent(),
                'cpuPct'         => server_cpu_percent(),
                'hddPct'         => server_disk_percent(),
                'serverRxGB'     => number_format($srvB['rx'] / 1073741824, 2),
                'serverTxGB'     => number_format($srvB['tx'] / 1073741824, 2),
                'usersTrafficGB' => number_format(((int)db_fetch_value("SELECT COALESCE(SUM(upload + download), 0) FROM users")) / 1024, 2),
            ],
            /* diagnostics: live OpenVPN sessions from the status files,
             * classified into panel usernames (matched) and foreign
             * certificate CNs (unmatched) — the modal shows WHY a
             * session is or is not visible in the users table */
            'diag'        => ovpn_session_diagnostics(),
        ]);
    }

    /* ================= reset ALL users traffic ================= */
    case 'resetalltraffic': {
        db_exec("UPDATE users SET upload = 0, download = 0");
        json_out(['ok' => true, 'message' => 'ترافیک همه کاربران بازنشانی شد']);
    }

    /* ================= export users CSV ================= */
    case 'exportusers': {
        $rows = db_fetch_all("SELECT * FROM users ORDER BY id");
        $head = ['id', 'username', 'password', 'email', 'mobile', 'multiuser',
                 'startdate', 'finishdate', 'traffic_limit_MB', 'upload_MB', 'download_MB',
                 'status', 'createdate'];
        $out = fopen('php://temp', 'r+');
        fputcsv($out, $head);
        foreach ($rows as $r) {
            fputcsv($out, [
                $r['id'], $r['username'], $r['password'], $r['email'], $r['mobile'],
                $r['multiuser'], (string)($r['startdate'] ?? ''), (string)($r['finishdate'] ?? ''),
                $r['traffic'], $r['upload'], $r['download'],
                user_status($r), $r['createdate'],
            ]);
        }
        rewind($out);
        $csv = stream_get_contents($out) ?: '';
        fclose($out);
        json_out(['ok' => true, 'csv' => $csv, 'filename' => 'prosn-users-' . date('Y-m-d') . '.csv']);
    }

    /* ================= user login log ================= */
    case 'userlog': {
        $username = trim((string)($_POST['username'] ?? ''));
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9._-]{0,31}$/', $username)) {
            json_out(['ok' => false, 'error' => 'Invalid Username']);
        }
        $out = sx('/usr/bin/last -n 30 -F ' . escapeshellarg($username));
        $lines = array_filter(preg_split('/\r?\n/', trim((string)$out)) ?: [], fn ($l) => $l !== '' && !str_starts_with($l, 'wtmp begins'));
        json_out(['ok' => true, 'username' => $username, 'lines' => array_values($lines)]);
    }

    default:
        json_out(['ok' => false, 'error' => 'Unknown Action'], 400);
}
