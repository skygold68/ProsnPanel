<?php
/*
 * ProSn Panel | پنل مدیریت ProSn
 * System user management helpers (shell bridge)
 * All privileged commands run through sudo (sudoers entries installed by install.sh)
 */

/* Run a command via sudo (www-data). Returns output or false. */
function sx(string $cmd)
{
    return shell_exec('sudo ' . $cmd . ' 2>/dev/null');
}

/* ------------------------------------------------------------
 * Users
 * ---------------------------------------------------------- */

function create_system_user(string $username, string $password): bool
{
    $u = escapeshellarg($username);
    $p = escapeshellarg($password);

    /* preferred: root helper — creates the account with the tunnel-only
     * shell, adds it to the "jailed" group (sshd ForceCommand /bin/false),
     * sets the password and protects the DB credentials file */
    if (is_file('/usr/local/bin/prosn-useradd')) {
        $rc = 0; $out = [];
        exec('sudo /usr/local/bin/prosn-useradd ' . $u . ' ' . $p . ' 2>/dev/null', $out, $rc);
        if ($rc === 0 && system_user_exists($username)) {
            return true;
        }
    }

    /* fallback: direct commands (installs that have not been upgraded yet).
     * -M like the original panel: tunnel users get no home directory.
     * jailed group only if it exists (ForceCommand must be active too). */
    $jailed = trim((string)shell_exec('getent group jailed 2>/dev/null')) !== '';
    sx('/usr/sbin/useradd -M -s /bin/sh ' . ($jailed ? '-G jailed ' : '') . $u);
    if (!system_user_exists($username)) {
        return false;
    }
    set_system_password($username, $password);
    return true;
}

function set_system_password(string $username, string $password): bool
{
    $u  = escapeshellarg($username);
    $p  = escapeshellarg($password);
    // pipe user:pass into chpasswd (works under /bin/sh)
    $rc = 0;
    $out = [];
    exec('echo ' . $u . ':' . $p . ' | sudo /usr/sbin/chpasswd 2>/dev/null', $out, $rc);
    return $rc === 0;
}

function delete_system_user(string $username): bool
{
    $u = escapeshellarg($username);

    /* preferred: root helper — kills every session of the user first,
     * then userdel -f -r with retries.  Without the kill step userdel
     * refuses ("user is currently used by process N") whenever an SSH
     * tunnel session is still alive and the account silently survives. */
    if (is_file('/usr/local/bin/prosn-userdel')) {
        $rc = 0; $out = [];
        exec('sudo /usr/local/bin/prosn-userdel ' . $u . ' 2>/dev/null', $out, $rc);
        if ($rc === 0 && !system_user_exists($username)) {
            return true;
        }
    }

    /* fallback: kill everything of the user, wait, force remove, verify */
    sx('/usr/bin/pkill -KILL -u ' . $u);
    usleep(400000);
    sx('/usr/sbin/userdel -f -r ' . $u);
    if (system_user_exists($username)) {
        sx('/usr/bin/pkill -KILL -u ' . $u);
        usleep(400000);
        sx('/usr/sbin/userdel -f -r ' . $u);
    }
    return !system_user_exists($username);
}

function lock_system_user(string $username): void
{
    sx('/usr/bin/passwd -l ' . escapeshellarg($username));
}

function unlock_system_user(string $username): void
{
    sx('/usr/bin/passwd -u ' . escapeshellarg($username));
}

function kill_user_sessions(string $username): void
{
    sx('/usr/bin/pkill -KILL -u ' . escapeshellarg($username));
}

function get_system_uid(string $username): int
{
    $out = shell_exec('id -u ' . escapeshellarg($username) . ' 2>/dev/null');
    return (int)trim((string)$out);
}

/* ------------------------------------------------------------
 * Online users
 * source 1: established sshd connections via lsof
 *   (works for SSH-tunnel users without PTY — `who` never shows them)
 * source 2: `who` (PTY / console sessions), merged and deduped
 * source 3: OpenVPN unified server — /var/log/openvpn/status.log
 *   (OpenVPN sessions are owned by the daemon, not by a system
 *   user, so lsof/who never show them; status-version 3 lists
 *   every live session as CLIENT_LIST,<username>,<ip:port>,...)
 * return: [ ['username' => .., 'ip' => .., 'pid' => ..], ... ]
 * ---------------------------------------------------------- */

/* SSH port: DB setting first, then config.php global, fallback 22 */
function prosn_ssh_port(): string
{
    $port = '';
    if (function_exists('db_fetch_value')) {
        $port = (string)(db_fetch_value("SELECT sshport FROM setting WHERE id = 1") ?: '');
    }
    if ($port === '' && isset($GLOBALS['SSH_PORT'])) {
        $port = (string)$GLOBALS['SSH_PORT'];
    }
    return ($port === '' || !ctype_digit($port)) ? '22' : $port;
}

/* client IP from lsof NAME field "local:port->remote:port" (IPv4 + [IPv6]) */
function prosn_lsof_remote_ip(string $name): string
{
    $p = strpos($name, '->');
    if ($p === false) return '';
    $remote = substr($name, $p + 2);
    if ($remote === '') return '';
    if ($remote[0] === '[') {                    // [2001:db8::7]:5555
        $e = strpos($remote, ']');
        return $e === false ? '' : substr($remote, 1, $e - 1);
    }
    return preg_replace('/:[0-9]+$/', '', $remote);
}

function online_users(): array
{
    $users = [];
    $seen  = [];

    /* ---- source 1: established connections on the SSH port ---- */
    $out = sx('/usr/bin/lsof -nP -iTCP:' . prosn_ssh_port() . ' -sTCP:ESTABLISHED') ?? '';
    foreach (preg_split('/\r?\n/', trim($out)) as $line) {
        if (strpos($line, 'ESTABLISHED') === false) continue;
        $f = preg_split('/\s+/', trim($line));
        if (count($f) < 9) continue;
        if (strncasecmp($f[0], 'sshd', 4) !== 0) continue;
        $owner = $f[2];                          /* authenticated session runs as the user */
        if ($owner === '' || strcasecmp($owner, 'root') === 0) continue;
        $ip  = prosn_lsof_remote_ip($f[8]);
        $key = $owner . '|' . $ip;
        if (isset($seen[$key])) continue;
        $seen[$key] = true;
        $users[] = ['username' => $owner, 'ip' => $ip, 'pid' => (string)$f[1]];
    }

    /* ---- source 2: who (PTY / console sessions) ---- */
    $wout = sx('/usr/bin/who') ?? '';
    foreach (preg_split('/\r?\n/', trim($wout)) as $line) {
        if ($line === '') continue;
        if (!preg_match('/^(\S+)\s+/', $line, $m)) continue;
        $username = $m[1];
        if (in_array($username, ['root', 'reboot', 'wtmp'], true)) continue;
        $ip = '';
        if (preg_match('/\(([\d\.]+|[\dA-Fa-f:]+)\)/', $line, $m2)) {
            $ip = $m2[1];
        }
        $key = $username . '|' . $ip;
        if (isset($seen[$key])) continue;
        $seen[$key] = true;
        $pid = '';
        $pgrep = sx('/usr/bin/pgrep -u ' . escapeshellarg($username) . ' -o') ?? '';
        $pid   = trim(explode("\n", trim($pgrep))[0] ?? '');
        $users[] = [
            'username' => $username,
            'ip'       => $ip,
            'pid'      => (string)$pid,
        ];
    }

    /* ---- source 3: OpenVPN (ANY server, unified or self-installed) ----
     * Candidate status files: the unified ProSn server log, the common
     * defaults, plus the `status <path>` directive parsed out of every
     * OpenVPN server config found on this machine.  This way OpenVPN
     * sessions are visible in the panel even when the OpenVPN server
     * was installed outside the panel (e.g. a manual setup on port 443). */
    $stFiles = [
        '/var/log/openvpn/status.log',
        '/var/log/openvpn/openvpn-status.log',
        '/etc/openvpn/openvpn-status.log',
    ];
    foreach (['/etc/openvpn/server', '/etc/openvpn'] as $ovDir) {
        $list = @scandir($ovDir);
        if (!$list) continue;
        foreach ($list as $f) {
            if ($f === '.' || $f === '..') continue;
            if (!preg_match('/\.(conf|ovpn)$/', $f)) continue;
            $cfg = sx('/usr/bin/cat ' . escapeshellarg($ovDir . '/' . $f));
            if (!$cfg) continue;
            if (preg_match('/^\s*status\s+(?:"([^"]+)"|([^\s#]+))/m', $cfg, $m)) {
                $p = ($m[1] ?? '') !== '' ? $m[1] : ($m[2] ?? '');
                if ($p !== '' && $p[0] === '/') $stFiles[] = $p;
            }
        }
    }
    $stFiles = array_values(array_unique($stFiles));
    if ($stFiles) {
        $ovlog = sx('/usr/bin/cat ' . implode(' ', array_map('escapeshellarg', $stFiles)));
        if ($ovlog) {
            foreach (preg_split('/\r?\n/', $ovlog) as $line) {
                if (strncmp($line, 'CLIENT_LIST,', 12) !== 0) continue;
                $f = explode(',', $line);
                if (count($f) < 4 || ($f[1] ?? '') === '') continue;
                $username = $f[1];                          /* username-as-common-name */
                $realaddr = $f[2];                          /* 1.2.3.4:50000 */
                $ip       = preg_replace('/:[0-9]+$/', '', $realaddr);
                /* one entry per live session (duplicate-cn = several devices) */
                $key = 'ovpn|' . $username . '|' . $realaddr;
                if (isset($seen[$key])) continue;
                $seen[$key] = true;
                $users[] = ['username' => $username, 'ip' => $ip, 'pid' => ''];
            }
        }
    }
    return $users;
}

/* online session count per username */
function online_count_map(): array
{
    $map = [];
    foreach (online_users() as $o) {
        $map[$o['username']] = ($map[$o['username']] ?? 0) + 1;
    }
    return $map;
}

/* ------------------------------------------------------------
 * OpenVPN online-diagnostics (shown in the online-users modal)
 * Reports WHICH status files exist on the machine, whether they
 * are readable by the panel and how many live sessions each one
 * holds — so the admin can see exactly why an OpenVPN session
 * is (or is not) visible in the panel instead of guessing.
 * ------------------------------------------------------------ */
function ovpn_status_diagnostics(): array
{
    /* server configs found on this machine (both layouts) */
    $confs = [];
    foreach (['/etc/openvpn/server', '/etc/openvpn'] as $ovDir) {
        $list = @scandir($ovDir);
        if (!$list) continue;
        foreach ($list as $f) {
            if ($f === '.' || $f === '..') continue;
            if (!preg_match('/\.(conf|ovpn)$/', $f)) continue;
            $confs[] = $ovDir . '/' . $f;
        }
    }
    sort($confs);

    /* candidate status files: common defaults + the `status <path>`
     * directive of every config (mirrors online_users() source 3) */
    $files = [
        '/var/log/openvpn/status.log',
        '/var/log/openvpn/openvpn-status.log',
        '/etc/openvpn/openvpn-status.log',
    ];
    foreach ($confs as $cf) {
        $cfg = sx('/usr/bin/cat ' . escapeshellarg($cf));
        if (!$cfg) continue;
        if (preg_match('/^\s*status\s+(?:"([^"]+)"|([^\s#]+))/m', $cfg, $m)) {
            $p = ($m[1] ?? '') !== '' ? $m[1] : ($m[2] ?? '');
            if ($p !== '' && $p[0] === '/') $files[] = $p;
        }
    }
    $files = array_values(array_unique($files));

    $out    = [];
    $total  = 0;
    $names  = [];
    $readableFiles = 0;
    foreach ($files as $fp) {
        $exists   = @file_exists($fp);
        $data     = sx('/usr/bin/cat ' . escapeshellarg($fp));
        $readable = is_string($data) && trim($data) !== '';
        $n        = 0;
        if ($readable) {
            $readableFiles++;
            foreach (preg_split('/\r?\n/', $data) as $line) {
                if (strncmp($line, 'CLIENT_LIST,', 12) !== 0) continue;
                $f2 = explode(',', $line);
                if (($f2[1] ?? '') === '') continue;
                $n++;
                $names[] = $f2[1];
            }
        }
        $total += $n;
        $out[] = ['path' => $fp, 'exists' => (bool)$exists, 'readable' => $readable, 'sessions' => $n];
    }
    $names = array_values(array_unique($names));
    return [
        'configs'         => $confs,
        'files'           => $out,
        'readable_files'  => $readableFiles,
        'sessions'        => $total,
        'session_names'   => $names,
    ];
}

/* ------------------------------------------------------------
 * Server health
 * ---------------------------------------------------------- */
function server_memory_percent(): int
{
    $info = @file_get_contents('/proc/meminfo');
    if (!$info) return 0;
    preg_match('/MemTotal:\s+(\d+)/', $info, $t);
    preg_match('/MemAvailable:\s+(\d+)/', $info, $a);
    if (empty($t[1]) || empty($a[1])) return 0;
    return (int)round((($t[1] - $a[1]) / $t[1]) * 100);
}

function server_cpu_percent(): int
{
    $s1 = @file_get_contents('/proc/stat');
    usleep(200000);
    $s2 = @file_get_contents('/proc/stat');
    $parse = function ($stat) {
        preg_match('/^cpu\s+(.*)$/m', $stat, $m);
        $f = preg_split('/\s+/', trim($m[1] ?? ''));
        $idle = (int)($f[3] ?? 0) + (int)($f[4] ?? 0);
        $total = array_sum(array_map('intval', $f));
        return [$idle, $total];
    };
    [$i1, $t1] = $parse($s1);
    [$i2, $t2] = $parse($s2);
    $dTotal = $t2 - $t1;
    $dIdle  = $i2 - $i1;
    if ($dTotal <= 0) return 0;
    return (int)round((1 - $dIdle / $dTotal) * 100);
}

function server_disk_percent(): int
{
    $total = @disk_total_space('/');
    $free  = @disk_free_space('/');
    if (!$total || !$free) return 0;
    return (int)round((($total - $free) / $total) * 100);
}

/** total rx/tx bytes of the default interface since boot (from /proc/net/dev) */
function server_traffic_bytes(): array
{
    $iface = trim((string)shell_exec("ip route get 1.1.1.1 2>/dev/null | awk '{print $5; exit}'"));
    if ($iface === '') $iface = 'eth0';
    $lines = @file('/proc/net/dev', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    $rx = 0; $tx = 0;
    foreach ($lines as $line) {
        $c = explode(':', $line, 2);
        if (count($c) !== 2) continue;
        if (trim($c[0]) !== $iface) continue;
        $f = preg_split('/\s+/', trim($c[1]));
        $rx = (int)($f[0] ?? 0);
        $tx = (int)($f[8] ?? 0);
        break;
    }
    return ['rx' => $rx, 'tx' => $tx, 'iface' => $iface];
}

/* ------------------------------------------------------------
 * User lifecycle (DB + system)
 * ---------------------------------------------------------- */

/**
 * Creates DB row + system user.
 * $opts keys: email, mobile, multiuser, finishdate (Y-m-d), traffic (MB), days, referral, telegramid
 * finishdate == '2100-01-01' + days>0  => activate on first connection
 */
function prosn_create_user(string $username, string $password, array $opts = []): array
{
    /* returns ['ok' => bool, 'error' => string] */
    $username = trim($username);
    if ($username === '' || $password === '') {
        return ['ok' => false, 'error' => 'username and password Required'];
    }
    if (!preg_match('/^[a-zA-Z][a-zA-Z0-9._-]{1,31}$/', $username)) {
        return ['ok' => false, 'error' => 'Invalid Username'];
    }
    if (check_user_exists($username) || system_user_exists($username)) {
        return ['ok' => false, 'error' => 'User Already Exist'];
    }

    $email      = trim((string)($opts['email'] ?? ''));
    $mobile     = trim((string)($opts['mobile'] ?? ''));
    $multiuser  = max(1, (int)($opts['multiuser'] ?? 1));
    $trafficMB  = max(0, (int)round((float)($opts['traffic'] ?? 0)));
    $days       = max(0, (int)($opts['days'] ?? 0));
    $referral   = trim((string)($opts['referral'] ?? ''));
    $telegramid = trim((string)($opts['telegramid'] ?? ''));
    $finishdate = trim((string)($opts['finishdate'] ?? ''));

    $firstConn = false;
    if ($finishdate === '2100-01-01') {
        $firstConn = true;                       // start date on first connection
        $fd = '2100-01-01';
    } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $finishdate)) {
        $fd = $finishdate;
    } elseif ($days > 0) {
        $fd = date('Y-m-d', strtotime('+' . $days . ' day'));
    } else {
        $fd = null;                              // no expiry
    }

    if (!create_system_user($username, $password)) {
        return ['ok' => false, 'error' => 'System User Create Failed'];
    }
    $uid = get_system_uid($username);

    db_exec(
        "INSERT INTO users (username,password,email,mobile,multiuser,startdate,finishdate,enable,traffic,days,referral,telegramid,uid)
         VALUES (?,?,?,?,?,?,?,'true',?,?,?,?,?)",
        'ssssissiissi',
        [
            $username, $password, $email, $mobile, $multiuser,
            $firstConn ? null : today(),
            $fd,
            $trafficMB, $days, $referral, $telegramid, $uid,
        ]
    );
    return ['ok' => true, 'error' => ''];
}

/** Apply provided fields to an existing user (API edituser / panel edit) */
function prosn_edit_user(array $user, array $fields): bool
{
    $username = $user['username'];
    $sets = [];
    $params = [];
    $types = '';

    if (isset($fields['password']) && $fields['password'] !== '') {
        set_system_password($username, (string)$fields['password']);
        $sets[] = 'password = ?'; $types .= 's'; $params[] = (string)$fields['password'];
    }
    foreach (['email' => 's', 'mobile' => 's', 'referral' => 's', 'telegramid' => 's'] as $k => $t) {
        if (array_key_exists($k, $fields)) {
            $sets[] = "$k = ?"; $types .= $t; $params[] = trim((string)$fields[$k]);
        }
    }
    if (isset($fields['multiuser']) && $fields['multiuser'] !== '') {
        $sets[] = 'multiuser = ?'; $types .= 'i'; $params[] = max(1, (int)$fields['multiuser']);
    }
    if (isset($fields['traffic']) && $fields['traffic'] !== '') {
        $sets[] = 'traffic = ?'; $types .= 'i'; $params[] = max(0, (int)round((float)$fields['traffic']));
    }
    if (isset($fields['days']) && $fields['days'] !== '') {
        $sets[] = 'days = ?'; $types .= 'i'; $params[] = max(0, (int)$fields['days']);
    }
    if (isset($fields['finishdate']) && $fields['finishdate'] !== '') {
        $fd = trim((string)$fields['finishdate']);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $fd)) {
            if ($fd === '2100-01-01') {
                $sets[] = 'startdate = NULL';
            } else {
                if (empty($user['startdate'])) {
                    $sets[] = 'startdate = ?'; $types .= 's'; $params[] = today();
                }
            }
            $sets[] = 'finishdate = ?'; $types .= 's'; $params[] = $fd;
        }
    }
    if (isset($fields['enable']) && in_array($fields['enable'], ['true', 'false'], true)) {
        $sets[] = 'enable = ?'; $types .= 's'; $params[] = $fields['enable'];
    }
    if (!$sets) return true;

    $params[] = $username; $types .= 's';
    db_exec("UPDATE users SET " . implode(', ', $sets) . " WHERE username = ?", $types, $params);
    return true;
}

function prosn_suspend_user(string $username): void
{
    db_exec("UPDATE users SET enable = 'false' WHERE username = ?", 's', [$username]);
    lock_system_user($username);
    kill_user_sessions($username);
}

function prosn_unsuspend_user(string $username): void
{
    db_exec("UPDATE users SET enable = 'true' WHERE username = ?", 's', [$username]);
    unlock_system_user($username);
}

function prosn_delete_user(string $username): bool
{
    /* cut the tunnel immediately so no new traffic flows during the delete,
     * remove the account (kill + userdel with retries), then cut again to
     * catch clients that reconnected inside the window.  A tunnel client
     * with live processes makes plain `userdel` fail silently — that was
     * the reason deleted users could still connect. */
    kill_user_sessions($username);
    $ok = delete_system_user($username);
    kill_user_sessions($username);
    db_exec("DELETE FROM users WHERE username = ?", 's', [$username]);
    return $ok;
}

/* ------------------------------------------------------------
 * Telegram helpers
 * ---------------------------------------------------------- */
function tg_send(string $chatId, string $text): bool
{
    $s = get_setting();
    $token = trim((string)($s['botToken'] ?? ''));
    if ($token === '' || $chatId === '') return false;
    $url = "https://api.telegram.org/bot{$token}/sendMessage";
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query(['chat_id' => $chatId, 'text' => $text]),
        CURLOPT_TIMEOUT        => 10,
    ]);
    $res = curl_exec($ch);
    curl_close($ch);
    if (!$res) return false;
    $j = json_decode((string)$res, true);
    return (bool)($j['ok'] ?? false);
}

function tg_send_admin(string $text): bool
{
    $s = get_setting();
    return tg_send(trim((string)($s['adminId'] ?? '')), $text);
}

function tg_send_all_users(string $text): int
{
    $rows = db_fetch_all("SELECT telegramid FROM users WHERE telegramid <> '' AND enable = 'true'");
    $ok = 0;
    foreach ($rows as $r) {
        if (tg_send($r['telegramid'], $text)) $ok++;
    }
    return $ok;
}

/* ensure a webhook secret exists (used to authenticate Telegram callbacks) */
function tg_ensure_secret(): string
{
    $s = get_setting();
    $secret = trim((string)($s['webhooksecret'] ?? ''));
    if ($secret !== '') return $secret;
    $secret = bin2hex(random_bytes(16));
    db_exec("UPDATE setting SET webhooksecret = ? WHERE id = 1", 's', [$secret]);
    return $secret;
}

/** register the bot webhook (Settings > Telegram bot > set webhook) */
function tg_set_webhook(): bool
{
    $s = get_setting();
    $token = trim((string)($s['botToken'] ?? ''));
    if ($token === '') return false;
    $secret = tg_ensure_secret();
    $url    = 'http://' . server_ip() . '/bot/webhook.php?s=' . $secret;
    $ch = curl_init("https://api.telegram.org/bot{$token}/setWebhook");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query(['url' => $url]),
        CURLOPT_TIMEOUT        => 10,
    ]);
    $res = curl_exec($ch);
    curl_close($ch);
    if (!$res) return false;
    $j = json_decode((string)$res, true);
    return (bool)($j['ok'] ?? false);
}

/** remove the bot webhook */
function tg_delete_webhook(): bool
{
    $s = get_setting();
    $token = trim((string)($s['botToken'] ?? ''));
    if ($token === '') return false;
    $ch = curl_init("https://api.telegram.org/bot{$token}/deleteWebhook");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
    $res = curl_exec($ch);
    curl_close($ch);
    if (!$res) return false;
    $j = json_decode((string)$res, true);
    return (bool)($j['ok'] ?? false);
}

/* ------------------------------------------------------------
 * Security
 * ---------------------------------------------------------- */
function csrf_token(): string
{
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
    }
    return $_SESSION['csrf'];
}

function csrf_check(?string $t): bool
{
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    return isset($_SESSION['csrf']) && is_string($t) && hash_equals($_SESSION['csrf'], $t);
}

function json_out($data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}
