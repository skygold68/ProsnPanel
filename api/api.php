<?php
/*
 * ============================================================
 *  ProSn Panel API v1  |  POST /apiV1/api.php
 *  Wire-compatible with the reference panel API (apiV1)
 *  Every response below was verified against the live API.
 *
 *  Auth contract (verified):
 *    - token is read from the QUERY STRING first (?token=...),
 *      then form body, then JSON body
 *    - the token "description" restricts the Host ONLY when it is a
 *      real domain ("example.com" also accepts "panel.example.com");
 *      free text (shop name, Persian note, ...) is just a label and
 *      NEVER rejects a request — a domain-like description keeps the
 *      reference-API host-suffix behaviour
 *    - tokens.ip may be empty (any IP), a plain IP or a CIDR
 *  Traffic values are in MB (20000 = 20 GB), 0/'' = unlimited
 *  First-connection users: finishdate="2100-01-01" + days
 *
 *  Troubleshooting:
 *    - append &debug=1 to the request -> the exact rejection reason
 *      is added to response_desc (default bodies stay identical)
 *    - every auth failure / adduser result is appended to
 *      /var/www/html/p/log/api.log (capped at ~256 KB)
 *
 *  Methods:
 *    adduser, edituser, deleteuser, suspenduser, unsuspenduser,
 *    userinfo, getusertraffic, alluser, changepassword, online,
 *    newbackup, serverinfo, resettraffic
 *  Unknown method => EMPTY response body (like the reference API)
 * ============================================================
 */

$PROSN_PANEL_DIR = '/var/www/html/p';
require_once $PROSN_PANEL_DIR . '/db.php';
require_once $PROSN_PANEL_DIR . '/functions.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

/* ------------------------------------------------------------
 * Collect params: query string, JSON body, form POST
 * (token itself is resolved from query first, like the reference)
 * ---------------------------------------------------------- */
$input = [];
$j = json_decode((string)file_get_contents('php://input'), true);
if (is_array($j)) {
    $input = array_merge($input, $j);
}
$input = array_merge($input, $_POST);
foreach ($_GET as $k => $v) {
    if (!isset($input[$k])) $input[$k] = $v;
}

/* ------------------------------------------------------------
 * Response helpers — legacy format everywhere (verified live):
 *   {"data":..., "response_code":200, "response_desc":"..."}
 * ---------------------------------------------------------- */
function respond($data, int $code, string $desc = ''): void
{
    $out = ['data' => $data, 'response_code' => $code];
    if ($desc !== '') $out['response_desc'] = $desc;
    echo json_encode($out, JSON_UNESCAPED_UNICODE);
    exit;
}

/* debug=1 -> the rejection reason is included in response_desc */
$PROSN_API_DEBUG = trim((string)($input['debug'] ?? '')) !== '';

/* failure log — the admin must be able to see WHY a request was
 * rejected (auth failures + adduser results).  Simple capped file
 * log, best-effort: never breaks the API response. */
function prosn_api_log(string $reason): void
{
    $line = date('Y-m-d H:i:s') . ' | ip=' . ($_SERVER['REMOTE_ADDR'] ?? '-')
          . ' | host=' . ($_SERVER['HTTP_HOST'] ?? '-')
          . ' | ' . $reason . "\n";
    $logDir = '/var/www/html/p/log';
    if (!is_dir($logDir)) @mkdir($logDir, 0775, true);
    $log = $logDir . '/api.log';
    if (is_file($log) && @filesize($log) > 262144) @unlink($log);
    @file_put_contents($log, $line, FILE_APPEND | LOCK_EX);
}

/* the reference API answers "Token is empty" for missing AND
 * unknown tokens, always with code 200.  $why only shows up when
 * the caller asked for debug=1 (wire-compatible by default). */
function respond_token_empty(string $why = ''): void
{
    global $PROSN_API_DEBUG, $token;
    $tokHint = $token !== '' ? ' token=' . substr($token, 0, 8) . '…' : '';
    prosn_api_log('auth failed' . ($why !== '' ? ' — ' . $why : '') . $tokHint
        . ' ip=' . ($_SERVER['REMOTE_ADDR'] ?? '-'));
    respond('Token is empty', 200,
        ($PROSN_API_DEBUG && $why !== '') ? 'Token is empty — ' . $why : 'Token is empty');
}

/* unknown methods: reference API sends an EMPTY body */
function respond_empty(): void
{
    http_response_code(200);
    exit;
}

/* ------------------------------------------------------------
 * Authentication
 * ---------------------------------------------------------- */
/* query string first, but fall through to the body when the query
 * value is empty (some clients send "?token=" plus form token) */
$token = trim((string)($_GET['token'] ?? ''));
if ($token === '') {
    $token = trim((string)($input['token'] ?? ''));
}
if ($token === '') {
    respond_token_empty('no token in request');
}

$tokenRow = db_fetch_one("SELECT * FROM tokens WHERE token = ? LIMIT 1", 's', [$token]);
if (!$tokenRow || $tokenRow['status'] !== 'true') {
    respond_token_empty('token not found or disabled');
}

/* Host suffix check — ONLY when the description is a real domain.
 * Free text ("shop", "my app", ...) is just a label: the Settings
 * UI invites free-text descriptions, and treating them as a host
 * suffix made every token with a description unusable via the
 * server IP (the bug behind "users are not created via API"). */
$desc = trim((string)($tokenRow['description'] ?? ''));
if ($desc !== '' && isset($_SERVER['HTTP_HOST'])) {
    $host = strtolower(preg_replace('/:\d+$/', '', (string)$_SERVER['HTTP_HOST']));
    $descLower = strtolower($desc);
    if (preg_match('/^[a-z0-9]([a-z0-9.\-]*[a-z0-9])?\.[a-z]{2,}$/i', $desc)) {
        if ($host !== $descLower && substr($host, -strlen($descLower) - 1) !== '.' . $descLower) {
            respond_token_empty('host mismatch (description=' . $desc . ', host=' . $host . ')');
        }
    }
}

/* IP check: '' = any, plain IP = exact, a/b/c/d = CIDR range */
$clientIp  = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? ($_SERVER['REMOTE_ADDR'] ?? '');
$clientIp  = trim(explode(',', (string)$clientIp)[0]);
$allowedIp = trim((string)$tokenRow['ip']);
if ($allowedIp !== '' && $clientIp !== '') {
    $ok = false;
    if (strpos($allowedIp, '/') !== false) {
        list($net, $mask) = explode('/', $allowedIp, 2);
        $netL = ip2long($net);
        $ipL  = ip2long($clientIp);
        if ($netL !== false && $ipL !== false && ctype_digit($mask)) {
            $maskI = (int)$mask;
            if ($maskI >= 0 && $maskI <= 32) {
                $m = $maskI === 0 ? 0 : (~0 << (32 - $maskI)) & ~0;
                $ok = (($netL & $m) === ($ipL & $m));
            }
        }
    } else {
        $ok = ($allowedIp === $clientIp);
    }
    if (!$ok) {
        respond_token_empty('ip not allowed (token ip=' . $allowedIp . ', client=' . $clientIp . ')');
    }
}

db_exec("UPDATE tokens SET lastuse = NOW() WHERE id = ?", 'i', [(int)$tokenRow['id']]);

/* ------------------------------------------------------------
 * Helpers for row shaping (reference API echoes raw columns)
 * ---------------------------------------------------------- */
function prosn_api_host(): string
{
    $h = preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? ''));
    if ($h === '' || !preg_match('/^[a-zA-Z0-9.\-]+$/', $h)) {
        $h = server_ip();
    }
    return $h;
}

/* date column -> reference API string ("", null or "Y-m-d") */
function prosn_api_date($v)
{
    if ($v === null || $v === '' || $v === '0000-00-00') return '';
    return (string)$v;
}

/* base64 config for the NapsternetV-style app (verified format) */
function prosn_sshnapsternetv(array $u, string $host, int $port): string
{
    $payload = [
        'sshConfigType'        => 'SSH-Direct',
        'sni'                  => '',
        'tlsVersion'           => 'DEFAULT',
        'httpProxy'            => '',
        'authenticateProxy'    => false,
        'proxyUsername'        => '',
        'proxyPassword'        => '',
        'payload'              => '',
        'dnsTTMode'            => 'UDP',
        'dnsServer'            => '',
        'nameserver'           => '',
        'publicKey'            => '',
        'udpgwPort'            => 0,
        'remarks'              => (string)$u['username'],
        'sshHost'              => $host,
        'sshPort'              => $port,
        'sshUsername'          => (string)$u['username'],
        'sshPassword'          => (string)$u['password'],
        'udpgwTransparentDNS'  => true,
    ];
    return 'npvt-ssh://' . base64_encode(json_encode($payload, JSON_UNESCAPED_SLASHES));
}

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
            respond(null, 300, 'user empty');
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
            /* real reason logged + mapped: 'user empty' only for
             * empty params (reference behaviour), specific texts for
             * the other failure modes.  System-user failures carry
             * the exact failing stage (prosn-useradd / useradd
             * variants rc) in the log and — with debug=1 — in the
             * response itself. */
            $stage = '';
            if ($res['error'] === 'System User Create Failed' && function_exists('prosn_sys_report')) {
                $stage = prosn_sys_report();
            }
            $errMap = [
                'User Already Exist'            => 'user exists',
                'Invalid Username'              => 'invalid username',
                'System User Create Failed'     => 'system create failed',
                'username and password Required' => 'user empty',
            ];
            $desc = $errMap[$res['error']] ?? $res['error'];
            prosn_api_log('adduser failed — ' . $res['error'] . ' (username=' . $username . ')'
                . ($stage !== '' ? ' [' . $stage . ']' : ''));
            if ($PROSN_API_DEBUG && $stage !== '') {
                $desc .= ' — ' . $stage;
            }
            respond(null, 300, $desc);
        }
        prosn_api_log('adduser ok — username=' . $username
            . (function_exists('prosn_sys_report') ? ' [' . prosn_sys_report() . ']' : ''));
        respond('true', 200, 'User Created Success');
    }

    /* ==================== edituser ==================== */
    case 'edituser': {
        $username = trim((string)($input['username'] ?? ''));
        $user = check_user_exists($username);
        if ($username === '' || !$user) {
            respond_empty();                          // reference: empty body
        }
        $fields = [];
        foreach (['password', 'email', 'mobile', 'multiuser', 'finishdate', 'traffic', 'days', 'referral', 'telegramid', 'enable'] as $f) {
            if (isset($input[$f])) $fields[$f] = $input[$f];
        }
        prosn_edit_user($user, $fields);
        respond('true', 200, 'User Edited Success');
    }

    /* ==================== deleteuser ==================== */
    case 'deleteuser': {
        $username = trim((string)($input['username'] ?? ''));
        if ($username !== '') {
            prosn_delete_user($username);             // also removes system account
        }
        respond(true, 200, 'User deleted Success');   // boolean true, always
    }

    /* ==================== suspenduser ==================== */
    case 'suspenduser': {
        $username = trim((string)($input['username'] ?? ''));
        if ($username !== '') {
            prosn_suspend_user($username);
        }
        respond(null, 200, 'User Suspend Success');
    }

    /* ==================== unsuspenduser ==================== */
    case 'unsuspenduser': {
        $username = trim((string)($input['username'] ?? ''));
        if ($username === '') {
            respond_empty();                          // reference: empty body
        }
        prosn_unsuspend_user($username);
        respond(null, 200, 'User unsuspend Success');
    }

    /* ==================== changepassword ==================== */
    case 'changepassword': {
        $username = trim((string)($input['username'] ?? ''));
        $password = trim((string)($input['password'] ?? ''));
        if ($username === '' || $password === '') {
            respond_empty();                          // reference: empty body
        }
        set_system_password($username, $password);
        db_exec("UPDATE users SET password = ? WHERE username = ?", 'ss', [$password, $username]);
        respond(null, 200, 'password changed');
    }

    /* ==================== userinfo ==================== */
    case 'userinfo': {
        $username = trim((string)($input['username'] ?? ''));
        $user = check_user_exists($username);
        if ($username === '' || !$user) {
            respond(null, 200, 'user info retuned');  // data null like reference
        }
        $host = prosn_api_host();
        $port = (int)prosn_ssh_port();

        $data = [
            'id'         => (int)$user['id'],
            'username'   => (string)$user['username'],
            'password'   => (string)$user['password'],
            'email'      => (string)$user['email'],
            'mobile'     => (string)$user['mobile'],
            'multiuser'  => (string)(int)$user['multiuser'],
            'startdate'  => prosn_api_date($user['startdate'] ?? null),
            'finishdate' => prosn_api_date($user['finishdate'] ?? null),
            'enable'     => (string)$user['enable'],
            'traffic'    => (string)(int)$user['traffic'],    // MB, raw like reference
            'referral'   => ($user['referral'] ?? '') === '' ? null : (string)$user['referral'],
            'info'       => '',
            'days'       => (int)$user['days'] > 0 ? (string)(int)$user['days'] : null,
            'telegramid' => ($user['telegramid'] ?? '') === '' ? null : (string)$user['telegramid'],
            'userport'   => '',
            'usersub'    => null,
            'shadowport' => null,
            'guid'       => null,
            'signbox'    => null,
            'signbox2'   => null,
            'tuiclink'        => '',
            'shadowsockslink' => null,
            'wireguard'       => '',
            'sshnapsternetv'  => prosn_sshnapsternetv($user, $host, $port),
            'sshnetmod'       => 'ssh://' . $user['username'] . ':' . $user['password'] . '@' . $host . ':' . $port . '#' . $user['username'],
            'prosnak'         => 'server=shk' . abs(crc32(server_ip())) . '&username=' . $user['username'] . '&password=' . $user['password'],
        ];
        respond($data, 200, 'user info retuned');
    }

    /* ==================== getusertraffic ==================== */
    case 'getusertraffic': {
        $username = trim((string)($input['username'] ?? ''));
        $user = check_user_exists($username);
        if ($username === '' || !$user) {
            respond(['total' => 0], 200, 'all users traffic');
        }
        $download = (int)$user['download'];
        $upload   = (int)$user['upload'];
        $total    = $download + $upload;
        $data = new stdClass();                       // force {"0":...} object shape
        $data->{'0'} = [
            'id'       => (int)$user['id'],
            'user'     => (string)$user['username'],
            'download' => (string)$download,
            'upload'   => (string)$upload,
            'total'    => (string)$total,
        ];
        $data->total = $total;
        respond($data, 200, 'all users traffic');
    }

    /* ==================== alluser ==================== */
    case 'alluser': {
        $rows = db_fetch_all("SELECT * FROM users ORDER BY id");
        $data = [];
        foreach ($rows as $u) {
            $data[] = [
                'id'         => (int)$u['id'],
                'username'   => (string)$u['username'],
                'password'   => (string)$u['password'],
                'email'      => ($u['email'] ?? '') === '' ? (($u['email'] === null) ? null : '') : (string)$u['email'],
                'mobile'     => ($u['mobile'] ?? '') === '' ? (($u['mobile'] === null) ? null : '') : (string)$u['mobile'],
                'multiuser'  => (string)(int)$u['multiuser'],
                'startdate'  => prosn_api_date($u['startdate'] ?? null),
                'finishdate' => prosn_api_date($u['finishdate'] ?? null),
                'enable'     => (string)$u['enable'],
                'traffic'    => (string)(int)$u['traffic'],
                'referral'   => ($u['referral'] ?? '') === '' ? (($u['referral'] === null) ? null : '') : (string)$u['referral'],
                'info'       => '',
                'days'       => (int)$u['days'] > 0 ? (string)(int)$u['days'] : null,
                'telegramid' => ($u['telegramid'] ?? '') === '' ? (($u['telegramid'] === null) ? null : '') : (string)$u['telegramid'],
                'userport'   => '',
                'usersub'    => null,
                'shadowport' => null,
                'guid'       => null,
                'signbox'    => null,
                'signbox2'   => null,
            ];
        }
        respond($data, 200, 'all users');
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
        respond($data, 200, 'online users');
    }

    /* ==================== newbackup ==================== */
    case 'newbackup': {
        global $DB_USER, $DB_PASS, $DB_NAME;
        $backupDir = '/var/www/html/p/backup';
        if (!is_dir($backupDir)) {
            @mkdir($backupDir, 0775, true);
        }
        $file = date('Y-m-d-H-i-s') . '-api.sql';
        $path = $backupDir . '/' . $file;
        $cmd  = 'mysqldump -u ' . escapeshellarg((string)$DB_USER) . ' -p' . escapeshellarg((string)$DB_PASS)
              . ' ' . escapeshellarg((string)$DB_NAME) . ' > ' . escapeshellarg($path) . ' 2>/dev/null';
        shell_exec($cmd);
        if (!is_file($path) || filesize($path) === 0) {
            respond(null, 300, 'backup failed');
        }
        @chmod($path, 0644);
        $data = [[
            'status'   => 'Success',
            'link'     => 'http://' . prosn_api_host() . '/p/backup/' . $file,
            'filename' => $file,
            'type'     => 'database',
        ]];
        respond($data, 200, 'New Backup Created');
    }

    /* ==================== serverinfo ==================== */
    case 'serverinfo': {
        $data = [[
            'memory' => server_memory_percent(),
            'cpu'    => server_cpu_percent(),
            'disk'   => server_disk_percent(),
        ]];
        respond($data, 200, 'server info');
    }

    /* ==================== resettraffic ==================== */
    case 'resettraffic': {
        $username = trim((string)($input['username'] ?? ''));
        if ($username !== '') {
            db_exec("UPDATE users SET upload = 0, download = 0 WHERE username = ?", 's', [$username]);
        }
        respond(null, 200, 'User Traffic Reset Success');  // always success like reference
    }

    /* ==================== unknown ==================== */
    default: {
        respond_empty();                                   // reference: empty body
    }
}
