<?php
/*
 * ============================================================
 *  ProSn Panel API v1  |  POST /apiV1/api.php
 *  Fully compatible with ShahanPanel API (method + response format)
 *
 *  Auth: token in body (form-urlencoded or JSON) or query string (?token=...)
 *  Traffic values are in MB (20000 = 20 GB)
 *  First-connection users: finishdate="2100-01-01" + days
 *
 *  Methods:
 *    adduser, edituser, deleteuser, suspenduser, unsuspenduser,
 *    userinfo, getusertraffic, alluser, changepassword, online,
 *    newbackup, serverinfo, resettraffic
 * ============================================================
 */

$PROSN_PANEL_DIR = '/var/www/html/p';
require_once $PROSN_PANEL_DIR . '/db.php';
require_once $PROSN_PANEL_DIR . '/functions.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

/* ------------------------------------------------------------
 * Collect params: JSON body + form POST + GET query
 * ---------------------------------------------------------- */
$input = [];
$raw = file_get_contents('php://input');
$j = json_decode((string)$raw, true);
if (is_array($j)) {
    $input = array_merge($input, $j);
}
$input = array_merge($input, $_POST);
foreach ($_GET as $k => $v) {
    if (!isset($input[$k])) $input[$k] = $v;
}

/* ------------------------------------------------------------
 * Response helpers — two formats exactly like original panel:
 *  legacy: {"data":..., "response_code":200, "response_desc":"..."}
 *  newer : {"status":200, "data":..., "message":"..."}
 * ---------------------------------------------------------- */
function respond_legacy($data, int $code, string $desc = null): void
{
    $out = ['data' => $data, 'response_code' => $code];
    if ($desc !== null) $out['response_desc'] = $desc;
    echo json_encode($out, JSON_UNESCAPED_UNICODE);
    exit;
}

function respond_new($data, int $code, string $message): void
{
    echo json_encode(['status' => $code, 'data' => $data, 'message' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ------------------------------------------------------------
 * Authentication
 * ---------------------------------------------------------- */
$token = trim((string)($input['token'] ?? ''));
if ($token === '') {
    respond_legacy(null, 401, 'Token Required');
}

$tokenRow = db_fetch_one("SELECT * FROM tokens WHERE token = ? LIMIT 1", 's', [$token]);
if (!$tokenRow || $tokenRow['status'] !== 'true') {
    respond_legacy(null, 403, 'Invalid Token');
}

$clientIp  = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? ($_SERVER['REMOTE_ADDR'] ?? '');
$clientIp  = trim(explode(',', (string)$clientIp)[0]);
$allowedIp = trim((string)$tokenRow['ip']);
if ($allowedIp !== '' && $allowedIp !== $clientIp) {
    respond_legacy(null, 403, 'IP Not Allowed');
}

db_exec("UPDATE tokens SET lastuse = NOW() WHERE id = ?", 'i', [(int)$tokenRow['id']]);

/* ------------------------------------------------------------
 * Dispatch
 * ---------------------------------------------------------- */
$method = strtolower(trim((string)($input['method'] ?? '')));

switch ($method) {

    /* ==================== adduser ==================== */
    case 'adduser': {
        $username = trim((string)($input['username'] ?? ''));
        $password = trim((string)($input['password'] ?? ''));
        if ($username === '' || $password === '') {
            respond_legacy(null, 400, 'username and password Required');
        }
        $res = prosn_create_user($username, $password, [
            'email'      => $input['email']      ?? '',
            'mobile'     => $input['mobile']     ?? '',
            'multiuser'  => $input['multiuser']  ?? 1,
            'finishdate' => $input['finishdate'] ?? '',
            'traffic'    => $input['traffic']    ?? 0,   // MB
            'days'       => $input['days']       ?? 0,
            'referral'   => $input['referral']   ?? '',
            'telegramid' => $input['telegramid'] ?? '',
        ]);
        if (!$res['ok']) {
            respond_legacy(null, 400, $res['error']);
        }
        respond_legacy('true', 200, 'User Created Success');
    }

    /* ==================== edituser ==================== */
    case 'edituser': {
        $username = trim((string)($input['username'] ?? ''));
        if ($username === '') {
            respond_legacy(null, 400, 'username Required');
        }
        $user = check_user_exists($username);
        if (!$user) {
            respond_legacy(null, 400, 'User Not Found');
        }
        $fields = [];
        foreach (['password', 'email', 'mobile', 'multiuser', 'finishdate', 'traffic', 'days', 'referral', 'telegramid', 'enable'] as $f) {
            if (isset($input[$f])) $fields[$f] = $input[$f];
        }
        prosn_edit_user($user, $fields);
        respond_legacy('true', 200, 'User Edited Success');
    }

    /* ==================== deleteuser ==================== */
    case 'deleteuser': {
        $username = trim((string)($input['username'] ?? ''));
        if ($username === '') {
            respond_legacy(null, 400, 'username Required');
        }
        $user = check_user_exists($username);
        if (!$user) {
            respond_legacy(null, 400, 'User Not Found');
        }
        prosn_delete_user($username);
        respond_legacy('true', 200, 'User deleted Success');
    }

    /* ==================== suspenduser ==================== */
    case 'suspenduser': {
        $username = trim((string)($input['username'] ?? ''));
        $user = check_user_exists($username);
        if (!$user) {
            respond_legacy(null, 400, 'User Not Found');
        }
        prosn_suspend_user($username);
        respond_legacy(null, 200, 'User Suspend Success');
    }

    /* ==================== unsuspenduser ==================== */
    case 'unsuspenduser': {
        $username = trim((string)($input['username'] ?? ''));
        $user = check_user_exists($username);
        if (!$user) {
            respond_legacy(null, 400, 'User Not Found');
        }
        prosn_unsuspend_user($username);
        respond_legacy(null, 200, 'User unsuspend Success');
    }

    /* ==================== changepassword ==================== */
    case 'changepassword': {
        $username = trim((string)($input['username'] ?? ''));
        $password = trim((string)($input['password'] ?? ''));
        if ($username === '' || $password === '') {
            respond_legacy(null, 400, 'username and password Required');
        }
        $user = check_user_exists($username);
        if (!$user) {
            respond_legacy(null, 400, 'User Not Found');
        }
        set_system_password($username, $password);
        db_exec("UPDATE users SET password = ? WHERE username = ?", 'ss', [$password, $username]);
        respond_legacy(null, 200, 'password changed');
    }

    /* ==================== userinfo ==================== */
    case 'userinfo': {
        $username = trim((string)($input['username'] ?? ''));
        $user = check_user_exists($username);
        if (!$user) {
            respond_legacy(null, 400, 'User Not Found');
        }
        $s   = get_setting();
        $ip  = server_ip();
        $port = (int)($s['sshport'] ?? $GLOBALS['SSH_PORT'] ?? 22);
        $status = user_status($user);
        $onlineMap = online_count_map();

        $data = [
            'username'   => (string)$user['username'],
            'password'   => (string)$user['password'],
            'email'      => (string)$user['email'],
            'mobile'     => (string)$user['mobile'],
            'multiuser'  => (string)$user['multiuser'],
            'startdate'  => (string)($user['startdate'] ?? ''),
            'finishdate' => (string)($user['finishdate'] ?? ''),
            'enable'     => (string)$user['enable'],
            'traffic'    => (string)(int)$user['traffic'],          // MB limit
            'days'       => (string)(int)$user['days'],
            'referral'   => (string)$user['referral'],
            'telegramid' => (string)$user['telegramid'],
            'upload'     => (string)(int)$user['upload'],           // MB used
            'download'   => (string)(int)$user['download'],
            'totalused'  => (string)((int)$user['upload'] + (int)$user['download']),
            'status'     => $status,
            'online'     => (string)($onlineMap[$username] ?? 0),
            'ip'         => $ip,
            'port'       => (string)$port,
            'sshlink'    => 'ssh://' . $user['username'] . '@' . $ip . ':' . $port,
            'tuiclink'         => '',
            'shadowsockslink'  => '',
            'wireguardlink'    => '',
        ];
        respond_legacy($data, 200, 'user info retuned');
    }

    /* ==================== getusertraffic ==================== */
    case 'getusertraffic': {
        $username = trim((string)($input['username'] ?? ''));
        if ($username === '') {
            respond_legacy(null, 400, 'username Required');
        }
        $user = check_user_exists($username);
        if (!$user) {
            respond_legacy(null, 400, 'User Not Found');
        }
        $upload   = (int)$user['upload'];
        $download = (int)$user['download'];
        $data = [[
            'user'     => (string)$user['username'],
            'upload'   => (string)$upload,
            'download' => (string)$download,
            'total'    => (string)($upload + $download),
        ]];
        respond_legacy($data, 200);
    }

    /* ==================== alluser ==================== */
    case 'alluser': {
        $rows = db_fetch_all("SELECT * FROM users ORDER BY id");
        $data = [];
        foreach ($rows as $u) {
            $data[] = [
                'id'         => (string)$u['id'],
                'username'   => (string)$u['username'],
                'password'   => (string)$u['password'],
                'email'      => (string)$u['email'],
                'mobile'     => (string)$u['mobile'],
                'multiuser'  => (string)$u['multiuser'],
                'startdate'  => (string)($u['startdate'] ?? ''),
                'finishdate' => (string)($u['finishdate'] ?? ''),
                'enable'     => (string)$u['enable'],
                'traffic'    => (string)((int)$u['traffic'] * 1048576),   // bytes like original output
                'days'       => (string)(int)$u['days'],
                'referral'   => (string)$u['referral'],
                'telegramid' => (string)$u['telegramid'],
            ];
        }
        respond_new($data, 200, 'all users');
    }

    /* ==================== online ==================== */
    case 'online': {
        $data = [];
        foreach (online_users() as $o) {
            $data[] = [
                'username' => $o['username'],
                'ip'       => $o['ip'],
                'pid'      => $o['pid'],
            ];
        }
        respond_legacy($data, 200);
    }

    /* ==================== newbackup ==================== */
    case 'newbackup': {
        global $PROSN_BACKUP_DIR, $DB_USER, $DB_PASS, $DB_NAME;
        if (!is_dir($PROSN_BACKUP_DIR)) {
            @mkdir($PROSN_BACKUP_DIR, 0755, true);
        }
        $file = date('Y-m-d-H-i-s') . '-api.sql';
        $path = $PROSN_BACKUP_DIR . '/' . $file;
        $cmd  = 'mysqldump -u ' . escapeshellarg($DB_USER) . ' -p' . escapeshellarg($DB_PASS)
              . ' ' . escapeshellarg($DB_NAME) . ' > ' . escapeshellarg($path) . ' 2>/dev/null';
        shell_exec($cmd);
        if (!is_file($path) || filesize($path) === 0) {
            respond_new(null, 500, 'Backup Failed');
        }
        @chmod($path, 0644);
        $data = [[
            'status'   => 'Success',
            'link'     => 'http://' . server_ip() . '/p/backup/' . $file,
            'filename' => $file,
            'type'     => 'database',
        ]];
        respond_new($data, 200, 'New Backup Created');
    }

    /* ==================== serverinfo ==================== */
    case 'serverinfo': {
        $data = [[
            'memory' => server_memory_percent(),
            'cpu'    => server_cpu_percent(),
            'disk'   => server_disk_percent(),
        ]];
        respond_new($data, 200, 'server info');
    }

    /* ==================== resettraffic ==================== */
    case 'resettraffic': {
        $username = trim((string)($input['username'] ?? ''));
        $user = check_user_exists($username);
        if (!$user) {
            respond_new(null, 400, 'User Not Found');
        }
        db_exec("UPDATE users SET upload = 0, download = 0 WHERE username = ?", 's', [$username]);
        respond_new(null, 200, 'User Traffic Reset Success');
    }

    /* ==================== unknown ==================== */
    default: {
        respond_legacy(null, 400, 'Method Not Found');
    }
}
