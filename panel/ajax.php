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
function random_password(int $len = 8): string
{
    $chars = 'abcdefghjkmnpqrstuvwxyz23456789';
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
        $count  = max(1, min(100, (int)($_POST['count'] ?? 1)));
        $prefix = preg_replace('/[^a-zA-Z0-9._-]/', '', (string)($_POST['prefix'] ?? 'user'));
        if ($prefix === '') json_out(['ok' => false, 'error' => 'Invalid Prefix']);
        $passmode = (string)($_POST['passmode'] ?? 'random');
        $fixed    = (string)($_POST['fixedpass'] ?? '');
        $trafficGB = (float)($_POST['traffic_gb'] ?? 0);
        $trafficMB = $trafficGB > 0 ? (int)round($trafficGB * 1024) : 0;
        $days = (int)($_POST['days'] ?? 0);
        $multi = max(1, (int)($_POST['multiuser'] ?? 1));

        $created = []; $failed = [];
        for ($i = 1; $i <= $count; $i++) {
            $username = $prefix . $i;
            if (check_user_exists($username) || system_user_exists($username)) { $failed[] = $username; continue; }
            $password = $passmode === 'same' ? $username : ($passmode === 'fixed' && $fixed !== '' ? $fixed : random_password());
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
        json_out(['ok' => true, 'users' => online_users()]);
    }

    default:
        json_out(['ok' => false, 'error' => 'Unknown Action'], 400);
}
