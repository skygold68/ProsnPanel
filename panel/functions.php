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
 * Stage report of the last system-user operation.  The API
 * (adduser) logs it so the admin can see the EXACT failing
 * stage instead of a bare "System User Create Failed".
 * ---------------------------------------------------------- */
function prosn_sys_report(?string $set = null): string
{
    if ($set !== null) {
        $GLOBALS['prosn_sys_report'] = $set;
    }
    return (string)($GLOBALS['prosn_sys_report'] ?? '');
}

/* one sudo attempt -> rc, with report line */
function prosn_sys_try(string $label, string $cmd, array &$lines, ?int &$rc): bool
{
    $lines[] = $label . ' rc=?';
    exec($cmd . ' 2>/dev/null', $out, $rc);
    $lines[count($lines) - 1] = $label . ' rc=' . $rc;
    return $rc === 0;
}

/* ------------------------------------------------------------
 * Users
 * ---------------------------------------------------------- */

function create_system_user(string $username, string $password): bool
{
    $u = escapeshellarg($username);
    $p = escapeshellarg($password);
    $stages = [];

    /* stage 1: root helper — creates the account with the tunnel-only
     * shell, adds it to the "jailed" group (sshd ForceCommand /bin/false),
     * sets the password and protects the DB credentials file */
    if (is_file('/usr/local/bin/prosn-useradd')) {
        $ok = prosn_sys_try('prosn-useradd', 'sudo -n /usr/local/bin/prosn-useradd ' . $u . ' ' . $p, $stages, $rc);
        if ($ok && system_user_exists($username)) {
            prosn_sys_report('OK stage1(prosn-useradd) | ' . implode(' | ', $stages));
            return true;
        }
    } else {
        $stages[] = 'prosn-useradd: missing';
    }

    /* fallback chain (installs without the helper / helper broken):
     * useradd + chpasswd.  Variants cover sudo quirks:
     *  - absolute path (sudoers entry)
     *  - bare name resolved by sudo's SECURE_PATH
     *  - --badname for digit-first/odd shop usernames (shadow >= 4.11,
     *    older useradd just rejects the option -> next variant) */
    $jailed = trim((string)shell_exec('getent group jailed 2>/dev/null')) !== '';
    $g      = $jailed ? '-G jailed ' : '';
    $made   = false;

    $variants = [
        'useradd(abs)'    => 'sudo -n /usr/sbin/useradd -M -s /bin/sh ' . $g . $u,
        'useradd(path)'   => 'sudo -n useradd -M -s /bin/sh ' . $g . $u,
        'useradd(badname)'=> 'sudo -n /usr/sbin/useradd --badname -M -s /bin/sh ' . $g . $u,
        'useradd(badname+path)' => 'sudo -n useradd --badname -M -s /bin/sh ' . $g . $u,
    ];
    foreach ($variants as $label => $cmd) {
        $ok = prosn_sys_try($label, $cmd, $stages, $rc);
        if ($ok && system_user_exists($username)) {
            $made = true;
            break;
        }
    }

    if (!$made) {
        prosn_sys_report('FAIL | ' . implode(' | ', $stages));
        return false;
    }

    /* password: absolute then bare-name chpasswd */
    $pw = false;
    foreach (['chpasswd(abs)' => 'echo ' . $u . ':' . $p . ' | sudo -n /usr/sbin/chpasswd',
              'chpasswd(path)' => 'echo ' . $u . ':' . $p . ' | sudo -n chpasswd'] as $label => $cmd) {
        $ok = prosn_sys_try($label, $cmd, $stages, $rc);
        if ($ok) { $pw = true; break; }
    }
    prosn_sys_report(($pw ? 'OK' : 'OK-no-pass') . ' | ' . implode(' | ', $stages));
    return true;
}

function set_system_password(string $username, string $password): bool
{
    $u  = escapeshellarg($username);
    $p  = escapeshellarg($password);
    $rc = 1;
    // pipe user:pass into chpasswd (works under /bin/sh); bare-name
    // variant covers sudo installs where /usr/sbin is not in the
    // sudoers-allow list of the current file version
    foreach (['sudo -n /usr/sbin/chpasswd', 'sudo -n chpasswd'] as $c) {
        exec('echo ' . $u . ':' . $p . ' | ' . $c . ' 2>/dev/null', $out, $rc);
        if ($rc === 0) return true;
    }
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
        exec('sudo -n /usr/local/bin/prosn-userdel ' . $u . ' 2>/dev/null', $out, $rc);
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
    if (system_user_exists($username)) {
        sx('userdel -f -r ' . $u);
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
 * source 0 (preferred): the unified online-status file
 *   /var/lib/prosn/online.json written by the ROOT collector
 *   prosn-online (SSH + OpenVPN, every protocol, every server)
 * fallback 1: established sshd connections via lsof
 *   (works for SSH-tunnel users without PTY — `who` never shows them)
 * fallback 2: `who` (PTY / console sessions), merged and deduped
 * fallback 3: OpenVPN status files + management sockets
 * return: [ ['username' => .., 'ip' => .., 'pid' => .., 'proto' => ..], ... ]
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

/* ------------------------------------------------------------
 * OpenVPN status sources + parsers (shared by online detection
 * and diagnostics).  Designed so that ANY OpenVPN server on this
 * machine — the unified ProSn server AND self-installed ones
 * (e.g. a manual setup on port 443) — shows its live sessions:
 *   status files : common defaults + the `status <path>` directive
 *                  of every server config found in /etc/openvpn
 *                  (and in running processes) — BOTH formats parsed:
 *                  v3 "CLIENT_LIST,..." and v1 "Common Name,Real
 *                  Address,..." rows
 *   mgmt sockets : every `management 127.0.0.1 <port>` directive —
 *                  live `status 3` query as the bulletproof fallback
 *                  when a status file is missing, stale (long update
 *                  interval) or written in the v1 format
 * ---------------------------------------------------------- */

/* every OpenVPN server config on this machine: /etc/openvpn dirs
 * plus any --config path of the running processes (ps), so servers
 * started manually from any location are covered too */
function prosn_ovpn_confs(): array
{
    $confs = [];
    foreach (['/etc/openvpn/server', '/etc/openvpn'] as $dir) {
        $list = @scandir($dir);
        if (!$list) continue;
        foreach ($list as $f) {
            if ($f === '.' || $f === '..') continue;
            if (!preg_match('/\.(conf|ovpn)$/', $f)) continue;
            if (is_file($dir . '/' . $f)) $confs[] = $dir . '/' . $f;
        }
    }
    $ps = @shell_exec('/usr/bin/ps -eo args 2>/dev/null') ?: '';
    foreach (preg_split('/\r?\n/', (string)$ps) as $cl) {
        if (stripos((string)$cl, 'openvpn') === false) continue;
        if (preg_match('/--config(?:=|\s+)"?([^"\s]+)"?/', (string)$cl, $m) && is_file($m[1])) {
            if (!in_array($m[1], $confs, true)) $confs[] = $m[1];
        }
    }
    return $confs;
}

/* status-file paths + management ports declared by every local server */
function prosn_ovpn_sources(): array
{
    $files = [
        '/var/log/openvpn/status.log',
        '/var/log/openvpn/openvpn-status.log',
        '/etc/openvpn/openvpn-status.log',
    ];
    $mgmt = [];
    foreach (prosn_ovpn_confs() as $cf) {
        $cfg = sx('/usr/bin/cat ' . escapeshellarg($cf));
        if (!$cfg) continue;
        if (preg_match('/^\s*status\s+(?:"([^"]+)"|([^\s#]+))/m', $cfg, $m)) {
            $p = ($m[1] ?? '') !== '' ? $m[1] : ($m[2] ?? '');
            if ($p !== '' && $p[0] === '/') $files[] = $p;
        }
        if (preg_match('/^\s*management\s+(\S+)\s+([0-9]+)/m', $cfg, $mm)) {
            if (in_array($mm[1], ['127.0.0.1', 'localhost'], true)) $mgmt[] = $mm[2];
        }
    }
    /* servers started WITHOUT a config file (--status/--management on the CLI) */
    $ps = @shell_exec('/usr/bin/ps -eo args 2>/dev/null') ?: '';
    foreach (preg_split('/\r?\n/', (string)$ps) as $cl) {
        if (stripos((string)$cl, 'openvpn') === false) continue;
        if (preg_match('/--status(?:=|\s+)"?([^"\s]+)"?/', (string)$cl, $m) && ($m[1][0] ?? '') === '/') $files[] = $m[1];
        if (preg_match('/--management(?:=|\s+)\s*"?([0-9.]+)"?\s+([0-9]+)/', (string)$cl, $m2)
            && in_array($m2[1] ?? '', ['127.0.0.1', 'localhost'], true)) {
            $mgmt[] = $m2[2];
        }
    }
    return ['files' => array_values(array_unique($files)), 'mgmt' => array_values(array_unique($mgmt))];
}

/* parse ONE status file or management response — both formats:
 *   v3: CLIENT_LIST,<cn>,<real addr:port>,<virtual>,...
 *   v1: "OpenVPN CLIENT LIST" section with "Common Name,Real Address,..." rows
 * IMPORTANT: status-version 3 FILES are TAB-separated (only the
 * management `status 3` reply uses commas) — tabs are normalized to
 * commas first, so one parser handles both.
 * returns [ ['username' =>, 'ip' =>, 'realaddr' =>], ... ] */
function prosn_parse_ovpn_sessions(string $data): array
{
    $out = [];
    $v1  = false;
    foreach (preg_split('/\r?\n/', $data) as $line) {
        $line = trim($line);
        if ($line === '') { $v1 = false; continue; }
        if (strpos($line, "\t") !== false) $line = str_replace("\t", ',', $line);
        if (strncmp($line, 'CLIENT_LIST,', 12) === 0) {          /* v3 */
            $f = explode(',', $line);
            if (count($f) >= 3 && ($f[1] ?? '') !== '') {
                $ra = (string)$f[2];
                $out[] = ['username' => (string)$f[1], 'ip' => preg_replace('/:[0-9]+$/', '', $ra), 'realaddr' => $ra];
            }
            continue;
        }
        if (strpos($line, 'OpenVPN CLIENT LIST') === 0) { $v1 = true; continue; }
        if (!$v1) continue;
        if (strpos($line, 'Updated') === 0) continue;                       /* v1 rows */
        if (strpos($line, 'Common Name,Real Address') === 0) continue;      /* column header */
        if (preg_match('/^(ROUTING TABLE|GLOBAL STATS|END)/', $line)) { $v1 = false; continue; }
        $f = explode(',', $line);
        if (count($f) < 2 || trim($f[0]) === '' || trim($f[1]) === '') continue;
        $cn = trim($f[0]);
        $ra = trim($f[1]);
        $ip = preg_replace('/:[0-9]+$/', '', $ra);
        if ($ip === $ra && !filter_var($ip, FILTER_VALIDATE_IP)) continue;  /* not an addr row */
        $out[] = ['username' => $cn, 'ip' => $ip, 'realaddr' => $ra];
    }
    return $out;
}

/* live session query through a management socket (127.0.0.1:<port>) —
 * returns ['ok' => bool, 'sessions' => [...]] ; the `status 3` reply uses
 * the same CLIENT_LIST rows as a status-version-3 file */
function prosn_query_ovpn_mgmt(string $port): array
{
    $none = ['ok' => false, 'sessions' => []];
    if (!function_exists('fsockopen') || $port === '' || !ctype_digit($port)) return $none;
    $err = 0; $msg = '';
    $fp = @fsockopen('127.0.0.1', (int)$port, $err, $msg, 1.0);
    if (!$fp) return $none;
    stream_set_timeout($fp, 1);
    fwrite($fp, "status 3\nquit\n");
    $data = '';
    $t0 = microtime(true);
    while (!feof($fp) && strlen($data) < 262144 && (microtime(true) - $t0) < 2.0) {
        $chunk = @fread($fp, 8192);
        if ($chunk === false || $chunk === '') break;
        $data .= $chunk;
        if (preg_match('/\nEND\s*$/', $data)) break;
    }
    fclose($fp);
    if ($data === '') return $none;
    return ['ok' => true, 'sessions' => prosn_parse_ovpn_sessions($data)];
}

/* ------------------------------------------------------------
 * Unified online-status file — written by the ROOT collector
 * /usr/local/bin/prosn-online (minute cron + on-demand sudo
 * refresh below).  The panel ONLY READS this file: www-data
 * never needs lsof/who/status.log permissions.  Root has those
 * rights and hands over a ready-made list — this is the root
 * fix for "online users are never shown".
 *   ssh[i]     = {proto, username, ip, pid}
 *   openvpn[i] = {proto, username, ip, realaddr, virtual, since}
 *   users[]    = ssh + openvpn merged
 * ------------------------------------------------------------ */
function prosn_online_file_path(): string
{
    return '/var/lib/prosn/online.json';
}

/* read + json-decode the collector file; NULL when missing/broken */
function prosn_read_online_file(): ?array
{
    $raw = @file_get_contents(prosn_online_file_path());
    if ($raw === false || trim($raw) === '') return null;
    $d = json_decode($raw, true);
    if (!is_array($d) || !isset($d['users']) || !is_array($d['users'])) return null;
    return $d;
}

/* collector file status for the online-diagnostics modal */
function prosn_collector_info(?array $data = null): array
{
    if ($data === null) $data = prosn_read_online_file();
    if ($data === null) {
        return ['present' => false, 'path' => prosn_online_file_path()];
    }
    $age = time() - (int)($data['updated'] ?? 0);
    return [
        'present'   => true,
        'path'      => prosn_online_file_path(),
        'age'       => max(0, $age),
        'generated' => (string)($data['generated'] ?? ''),
        'ssh'       => is_array($data['ssh'] ?? null) ? count($data['ssh']) : 0,
        'openvpn'   => is_array($data['openvpn'] ?? null) ? count($data['openvpn']) : 0,
    ];
}

function online_users(): array
{
    /* ---- preferred source: unified collector file ---- */
    $coll = prosn_read_online_file();
    if ($coll !== null) {
        $age = time() - (int)($coll['updated'] ?? 0);
        /* stale (> 2 min): one on-demand root refresh via sudo, then re-read */
        if ($age < 0 || $age > 120) {
            if (is_file('/usr/local/bin/prosn-online')) {
                @shell_exec('sudo /usr/local/bin/prosn-online >/dev/null 2>&1');
                $coll = prosn_read_online_file();
            }
        }
        if ($coll !== null) {
            $users = [];
            $seen  = [];
            foreach ($coll['users'] as $s) {
                if (!is_array($s)) continue;
                $u = (string)($s['username'] ?? '');
                if ($u === '' || strcasecmp($u, 'root') === 0) continue;
                $proto = (($s['proto'] ?? '') === 'openvpn') ? 'openvpn' : 'ssh';
                /* openvpn sessions must stay separate per real addr:port
                 * (multiuser counts); ssh dedupes on user|ip like before */
                $key = $proto . '|' . $u . '|' . (string)($proto === 'openvpn'
                    ? ($s['realaddr'] ?? ($s['ip'] ?? ''))
                    : ($s['ip'] ?? ''));
                if (isset($seen[$key])) continue;
                $seen[$key] = true;
                $users[] = [
                    'username' => $u,
                    'ip'       => (string)($s['ip'] ?? ''),
                    'pid'      => (string)($s['pid'] ?? ''),
                    'proto'    => $proto,
                ];
            }
            return $users;
        }
    }

    /* ---- fallback: legacy sudo-based detection (collector not
     *     installed yet) ---- */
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
        $users[] = ['username' => $owner, 'ip' => $ip, 'pid' => (string)$f[1], 'proto' => 'ssh'];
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
            'proto'    => 'ssh',
        ];
    }

    /* ---- source 3: OpenVPN (ANY server on this machine) ----
     * 3a. every status file (common defaults + `status` directive of
     *     every config + --status CLI paths) — BOTH formats parsed
     *     (v3 CLIENT_LIST rows and v1 Common Name rows), so foreign /
     *     self-installed servers (e.g. port 443) are visible too
     * 3b. fallback when the status files yielded NOTHING: live
     *     `status 3` query on every management socket — covers stale
     *     status files (long update interval) and v1 files */
    $src = prosn_ovpn_sources();
    $ovpnFound = 0;
    if ($src['files']) {
        $ovlog = sx('/usr/bin/cat ' . implode(' ', array_map('escapeshellarg', $src['files'])));
        foreach (prosn_parse_ovpn_sessions((string)$ovlog) as $s) {
            $key = 'ovpn|' . $s['username'] . '|' . $s['realaddr'];
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $users[] = ['username' => $s['username'], 'ip' => $s['ip'], 'pid' => '', 'proto' => 'openvpn'];
            $ovpnFound++;
        }
    }
    if ($ovpnFound === 0) {
        foreach ($src['mgmt'] as $mp) {
            $mr = prosn_query_ovpn_mgmt($mp);
            foreach ($mr['sessions'] as $s) {
                $key = 'ovpn|' . $s['username'] . '|' . $s['realaddr'];
                if (isset($seen[$key])) continue;
                $seen[$key] = true;
                $users[] = ['username' => $s['username'], 'ip' => $s['ip'], 'pid' => '', 'proto' => 'openvpn'];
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
 * OpenVPN session diagnostics (shown in the online-users modal)
 * Reports exactly WHAT the panel sees so an "empty online list"
 * is never a mystery again:
 *   collector    : the unified online file (/var/lib/prosn/online.json)
 *                  — present? how fresh? how many SSH / OpenVPN sessions?
 *                  When present, IT is the source of truth.
 *   file_details : every status file candidate — exists? readable?
 *                  which format (v3/v1)? how many sessions?
 *   mgmt_details : every management socket — did it answer? how
 *                  many live sessions via `status 3`?
 *   sessions     : total de-duplicated live sessions (files + mgmt)
 *   matched      / unmatched - session names that are / are not
 *                  panel usernames (foreign certificate CNs)
 *   client_remote / server_port - the port the downloaded client.ovpn
 *                  points at vs the port the unified server actually
 *                  listens on (reinstall => stale client.ovpn!)
 * ------------------------------------------------------------ */
function ovpn_session_diagnostics(): array
{
    /* ---- preferred source: unified online file (root collector) ---- */
    $coll = prosn_read_online_file();
    if ($coll !== null && is_array($coll['openvpn'] ?? null)) {
        $uniq = [];
        foreach ($coll['openvpn'] as $s) {
            if (!is_array($s)) continue;
            $u  = (string)($s['username'] ?? '');
            if ($u === '') continue;
            $ra = (string)($s['realaddr'] ?? ($s['ip'] ?? ''));
            $uniq[$u . '|' . $ra] = ['username' => $u, 'ip' => (string)($s['ip'] ?? ''), 'realaddr' => $ra];
        }
        $uniq = array_values($uniq);

        $matched = $unmatched = [];
        foreach ($uniq as $s) {
            $exists = function_exists('db_fetch_value')
                ? (bool)db_fetch_value("SELECT 1 FROM users WHERE username = ?", 's', [$s['username']])
                : false;
            if ($exists) {
                if (!in_array($s['username'], $matched, true)) $matched[] = $s['username'];
            } else {
                if (!in_array($s['username'], $unmatched, true)) $unmatched[] = $s['username'];
            }
        }

        /* unified client.ovpn remote vs unified server port (stale config) */
        $clientRemote = '';
        $cc = @file_get_contents('/var/www/html/p/openvpn/client.ovpn');
        if ($cc && preg_match('/^\s*remote\s+(\S+)\s+([0-9]+)/m', $cc, $cm)) {
            $clientRemote = $cm[1] . ':' . $cm[2];
        }
        $serverPort = '';
        $sc = sx('/usr/bin/cat /etc/openvpn/server/prosn.conf');
        if ($sc && preg_match('/^\s*port\s+([0-9]+)/m', $sc, $sm)) $serverPort = $sm[1];

        return [
            'status_files'  => ['/var/log/openvpn/status.log'],
            'file_details'  => [],
            'mgmt_details'  => [],
            'sessions'      => count($uniq),
            'matched'       => $matched,
            'unmatched'     => $unmatched,
            'client_ovpn'   => is_file('/var/www/html/p/openvpn/client.ovpn'),
            'client_remote' => $clientRemote,
            'server_port'   => $serverPort,
            'collector'     => prosn_collector_info($coll),
        ];
    }

    /* ---- fallback: legacy direct probing (collector not installed yet) ---- */
    $src = prosn_ovpn_sources();

    $all         = [];
    $fileDetails = [];
    foreach ($src['files'] as $fp) {
        $exists = @is_file($fp);
        $data   = $exists ? (string)sx('/usr/bin/cat ' . escapeshellarg($fp)) : '';
        $sess   = $data !== '' ? prosn_parse_ovpn_sessions($data) : [];
        $format = '';
        if ($data !== '') {
            if (strpos($data, 'CLIENT_LIST') !== false) $format = 'v3';
            elseif (strpos($data, 'OpenVPN CLIENT LIST') !== false) $format = 'v1';
            else $format = 'unknown';
        }
        $fileDetails[] = [
            'path'     => $fp,
            'exists'   => (bool)$exists,
            'readable' => $data !== '',
            'format'   => $format,
            'sessions' => count($sess),
        ];
        foreach ($sess as $s) $all[] = $s;
    }

    $mgmtDetails = [];
    foreach ($src['mgmt'] as $mp) {
        $mr = prosn_query_ovpn_mgmt($mp);
        $mgmtDetails[] = [
            'port'      => (int)$mp,
            'responded' => $mr['ok'],
            'sessions'  => count($mr['sessions']),
        ];
        foreach ($mr['sessions'] as $s) $all[] = $s;
    }

    /* de-duplicate (status files + live mgmt queries may overlap) */
    $uniq = [];
    foreach ($all as $s) $uniq[$s['username'] . '|' . $s['realaddr']] = $s;
    $uniq = array_values($uniq);

    $matched = $unmatched = [];
    foreach ($uniq as $s) {
        $exists = function_exists('db_fetch_value')
            ? (bool)db_fetch_value("SELECT 1 FROM users WHERE username = ?", 's', [$s['username']])
            : false;
        if ($exists) {
            if (!in_array($s['username'], $matched, true)) $matched[] = $s['username'];
        } else {
            if (!in_array($s['username'], $unmatched, true)) $unmatched[] = $s['username'];
        }
    }

    /* unified client.ovpn remote vs unified server port (stale config) */
    $clientRemote = '';
    $cc = @file_get_contents('/var/www/html/p/openvpn/client.ovpn');
    if ($cc && preg_match('/^\s*remote\s+(\S+)\s+([0-9]+)/m', $cc, $cm)) {
        $clientRemote = $cm[1] . ':' . $cm[2];
    }
    $serverPort = '';
    $sc = sx('/usr/bin/cat /etc/openvpn/server/prosn.conf');
    if ($sc && preg_match('/^\s*port\s+([0-9]+)/m', $sc, $sm)) $serverPort = $sm[1];

    $existing = [];
    foreach ($fileDetails as $f) {
        if ($f['exists']) $existing[] = $f['path'];
    }

    return [
        'status_files'  => $existing,           /* backward-compatible list */
        'file_details'  => $fileDetails,
        'mgmt_details'  => $mgmtDetails,
        'sessions'      => count($uniq),
        'matched'       => $matched,
        'unmatched'     => $unmatched,
        'client_ovpn'   => is_file('/var/www/html/p/openvpn/client.ovpn'),
        'client_remote' => $clientRemote,
        'server_port'   => $serverPort,
        'collector'     => prosn_collector_info(),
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
    /* letter or digit first — bot/reseller usernames often start with
     * a digit ("12ali34"); all-digit names stay rejected (useradd
     * refuses them).  Max 32 chars, only [a-z0-9._-]. */
    if (ctype_digit($username) || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{1,31}$/', $username)) {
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
