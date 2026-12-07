<?php
/*
 * ProSn Panel | Backup restore with cross-panel import
 *
 * prosn_restore_backup_file($path) handles BOTH:
 *   1. native ProSn dumps  -> statements executed as-is
 *   2. family-panel dumps  -> detected and MAPPED into ProSn schema
 *
 * Family dumps are plain MariaDB dumps without CREATE DATABASE/USE
 * whose `users` table has the all-varchar shape with info/userport/
 * usersub/shadowport/guid/signbox/signbox2 columns, usage counters
 * in a separate `Traffic` table and API tokens in `ApiToken`.
 * Restoring such a file unmodified replaces ProSn tables and breaks
 * the panel (HTTP 500) — the mapping below prevents that.
 *
 * Mapping notes (verified against real family dumps):
 *   - users.traffic holds the traffic LIMIT in GIGABYTES ('70' = 70 GB,
 *     the API speaks MB, usage counters in `Traffic` are MB) -> x1024
 *     into ProSn's MB column. '' / 0 / NULL all mean unlimited -> 0.
 *   - Traffic(id, user, download, upload, total) rows are UPDATEs on
 *     usernames, so users rows MUST be inserted first (two passes).
 *   - after the mapping every imported user gets a real system account
 *     (useradd + password) so the restored users can actually connect;
 *     disabled/expired ones are created locked.
 *
 * CREATE DATABASE / USE lines are always stripped so the import
 * lands in the ProSn database regardless of dump origin.
 */

require_once __DIR__ . '/db.php';

/* ------------------------------------------------------------
 * Detection
 * ---------------------------------------------------------- */
function prosn_backup_is_family(string $sql): bool
{
    if (preg_match('/CREATE TABLE[^(]*`(?:ApiToken|Traffic)`/i', $sql)) return true;
    if (strpos($sql, '`signbox2`') !== false) return true;
    return false;
}

/* remove CREATE DATABASE / USE statements (keep everything else) */
function prosn_backup_strip_db_lines(string $sql): string
{
    $sql = preg_replace('/^\\s*CREATE DATABASE[^;]*;\\s*$/mi', '', $sql);
    $sql = preg_replace('/^\\s*USE\\s+`?[A-Za-z0-9_]+`?\\s*;\\s*$/mi', '', $sql);
    return (string)$sql;
}

/* ------------------------------------------------------------
 * Minimal SQL tokenizer helpers
 * ---------------------------------------------------------- */
function prosn_sql_split(string $sql): array
{
    $stmts = [];
    $buf = '';
    $len = strlen($sql);
    $inS = false; $esc = false;
    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];
        $buf .= $ch;
        if ($esc) { $esc = false; continue; }
        if ($inS && $ch === '\\') { $esc = true; continue; }
        if ($ch === "'") { $inS = !$inS; continue; }
        if ($ch === ';' && !$inS) {
            if (trim($buf) !== '') $stmts[] = $buf;
            $buf = '';
        }
    }
    if (trim($buf) !== '') $stmts[] = $buf;
    return $stmts;
}

/* extract (...) tuples from a VALUES part */
function prosn_sql_tuples(string $vals): array
{
    $tuples = [];
    $cur = '';
    $depth = 0; $inS = false; $esc = false;
    $len = strlen($vals);
    for ($i = 0; $i < $len; $i++) {
        $ch = $vals[$i];
        if ($esc) { $cur .= $ch; $esc = false; continue; }
        if ($inS && $ch === '\\') { $cur .= $ch; $esc = true; continue; }
        if ($ch === "'") { $inS = !$inS; if ($depth >= 1) $cur .= $ch; continue; }
        if (!$inS) {
            if ($ch === '(') {
                $depth++;
                if ($depth === 1) { $cur = ''; continue; }
            } elseif ($ch === ')') {
                $depth--;
                if ($depth === 0) { $tuples[] = $cur; $cur = ''; continue; }
            }
        }
        if ($depth >= 1) $cur .= $ch;
    }
    return $tuples;
}

/* split one tuple into raw field tokens */
function prosn_sql_fields(string $tuple): array
{
    $fields = [];
    $cur = ''; $inS = false; $esc = false;
    $len = strlen($tuple);
    for ($i = 0; $i < $len; $i++) {
        $ch = $tuple[$i];
        if ($esc) { $cur .= $ch; $esc = false; continue; }
        if ($inS && $ch === '\\') { $cur .= $ch; $esc = true; continue; }
        if ($ch === "'") { $inS = !$inS; $cur .= $ch; continue; }
        if ($ch === ',' && !$inS) { $fields[] = trim($cur); $cur = ''; continue; }
        $cur .= $ch;
    }
    $fields[] = trim($cur);
    return $fields;
}

/* "NULL" -> null, 'text' -> unescaped text, bare token -> raw string */
function prosn_sql_value(string $v)
{
    if (strcasecmp($v, 'NULL') === 0) return null;
    $len = strlen($v);
    if ($len >= 2 && $v[0] === "'" && $v[$len - 1] === "'") {
        $v = substr($v, 1, -1);
        return strtr($v, [
            "\\'" => "'",
            "\\\"" => '"',
            "\\\\" => "\\",
            "\\n"  => "\n",
            "\\r"  => "\r",
            "\\0"  => "\0",
            "\\Z"  => "\x1a",
            "\\;"  => ";",
        ]);
    }
    return $v;
}

function prosn_sql_date($v): ?string
{
    if ($v === null) return null;
    $v = trim((string)$v);
    if ($v === '' || $v === '0000-00-00') return null;
    if (preg_match('/^(\\d{4}-\\d{2}-\\d{2})/', $v, $m)) return $m[1];
    return null;
}

function prosn_sql_int($v, int $def = 0): int
{
    if ($v === null) return $def;
    $v = trim((string)$v);
    if ($v === '' || strcasecmp($v, 'NULL') === 0) return $def;
    return (int)round((float)$v);
}

/* raw token (still quoted / NULL) -> PHP value */
function prosn_sql_value_if($v)
{
    if ($v === null) return null;
    if (is_string($v)) {
        $len = strlen($v);
        if ($len >= 2 && $v[0] === "'" && $v[$len - 1] === "'") {
            return prosn_sql_value($v);
        }
        if (strcasecmp($v, 'NULL') === 0) return null;
        return $v;
    }
    return $v;
}

/* ------------------------------------------------------------
 * Schema guard: users.enable must accept 'expired' etc. before
 * mapped rows are inserted (idempotent)
 * ---------------------------------------------------------- */
function prosn_import_ensure_schema(): void
{
    $cols = [];
    foreach (db_fetch_all("SHOW COLUMNS FROM users") as $c) {
        $cols[$c['Field']] = strtolower((string)$c['Type']);
    }
    if (isset($cols['enable']) && strpos($cols['enable'], 'enum') === 0) {
        db_exec("ALTER TABLE users MODIFY enable VARCHAR(20) NOT NULL DEFAULT 'true'");
    }
    if (isset($cols['username']) && strpos($cols['username'], 'varchar(100)') === false) {
        db_exec("ALTER TABLE users MODIFY username VARCHAR(100) NOT NULL");
    }
    if (isset($cols['email']) && strpos($cols['email'], 'varchar(100)') === false) {
        db_exec("ALTER TABLE users MODIFY email VARCHAR(100) NOT NULL DEFAULT ''");
    }
    if (isset($cols['mobile']) && strpos($cols['mobile'], 'varchar(100)') === false) {
        db_exec("ALTER TABLE users MODIFY mobile VARCHAR(100) NOT NULL DEFAULT ''");
    }
    if (isset($cols['referral']) && strpos($cols['referral'], 'varchar(100)') === false) {
        db_exec("ALTER TABLE users MODIFY referral VARCHAR(100) NOT NULL DEFAULT ''");
    }
    if (isset($cols['telegramid']) && strpos($cols['telegramid'], 'varchar(100)') === false) {
        db_exec("ALTER TABLE users MODIFY telegramid VARCHAR(100) NOT NULL DEFAULT ''");
    }

    /* setting table: guarantees every column the panel queries exists.
     * Older or foreign dumps restore a settings row written by an older
     * schema — without these columns the settings/OpenVPN/webhook pages
     * break and the online status stops working after a restore. */
    try {
        $scols = [];
        foreach (db_fetch_all("SHOW COLUMNS FROM setting") as $c) {
            $scols[$c['Field']] = true;
        }
        $want = [
            'sshport'           => "INT NOT NULL DEFAULT 22",
            'udpport'           => "INT NOT NULL DEFAULT 7300",
            'dropbearport'      => "INT NOT NULL DEFAULT 0",
            'tuicport'          => "INT NOT NULL DEFAULT 0",
            'openvpnport'       => "INT NOT NULL DEFAULT 0",
            'ovpndns'           => "VARCHAR(64) NOT NULL DEFAULT ''",
            'subdomain'         => "VARCHAR(128) NOT NULL DEFAULT ''",
            'botToken'          => "VARCHAR(128) NOT NULL DEFAULT ''",
            'adminId'           => "VARCHAR(64) NOT NULL DEFAULT ''",
            'expireddays'       => "INT NOT NULL DEFAULT 0",
            'connectionmessage' => "TEXT NULL",
            'autobackup'        => "VARCHAR(8) NOT NULL DEFAULT 'off'",
            'antihackermax'     => "INT NOT NULL DEFAULT 5",
            'antihackerlock'    => "INT NOT NULL DEFAULT 10",
            'webhooksecret'     => "VARCHAR(64) NOT NULL DEFAULT ''",
            'renewmsg'          => "TEXT NULL",
            'trafficmsg'        => "TEXT NULL",
            'expiremsg'         => "TEXT NULL",
        ];
        foreach ($want as $col => $def) {
            if (!isset($scols[$col])) {
                db_exec("ALTER TABLE setting ADD COLUMN " . $col . " " . $def);
            }
        }
        /* the single settings row (id=1) must always exist */
        if ((int)(db_fetch_value("SELECT COUNT(*) FROM setting WHERE id = 1") ?? 0) === 0) {
            db_exec("INSERT INTO setting (id, adminuser, adminpassword) VALUES (1, 'admin', 'admin')");
        }
    } catch (Throwable $e) {
        /* setting table itself missing — the dump's own CREATE TABLE covers it */
    }
}

/* tolerant statement runner (collects errors, keeps going) */
function prosn_import_run(string $stmt, array &$errors): bool
{
    try {
        db()->query($stmt);
        return true;
    } catch (Throwable $e) {
        $errors[] = substr((string)$e->getMessage(), 0, 120);
        return false;
    }
}

/* ------------------------------------------------
 * Family dump mapping
 * Two passes: users must be fully inserted BEFORE
 * the Traffic counters are applied (in the dump the
 * Traffic table comes before users, and the counters
 * are UPDATE ... WHERE username queries).
 * ------------------------------------------------ */
function prosn_import_family(array $stmts, array &$errors): array
{
    $nUsers = 0; $nTokens = 0; $maxId = 0;

    /* users full-replace */
    db_exec("DELETE FROM users");
    db_exec("DELETE FROM tokens");

    /* canonical family users column order (matches SHOW CREATE TABLE) */
    $order = ['id','username','password','email','mobile','multiuser','startdate','finishdate',
              'enable','traffic','referral','info','days','telegramid','userport',
              'usersub','shadowport','guid','signbox','signbox2'];

    /* ---------- pass 1: users rows ---------- */
    foreach ($stmts as $stmt) {
        $t = ltrim($stmt);
        if ($t === '' || stripos($t, 'INSERT') !== 0) continue;
        if (!preg_match('/^INSERT\\s+(IGNORE\\s+)?INTO\\s+`?users`?\\s*(\\([^)]*\\))?\\s*VALUES\\s*(.*)$/is', $t, $m)) continue;
        $colstr = trim((string)$m[2]);
        $vals   = (string)$m[3];

        $named = $colstr !== '';
        foreach (prosn_sql_tuples($vals) as $tuple) {
            $f = prosn_sql_fields($tuple);
            if ($named) {
                /* map by column names when the dump lists them */
                preg_match_all('/`?([A-Za-z0-9_]+)`?/', $colstr, $cm);
                if (count($cm[1]) !== count($f)) continue;
                $row = array_combine($cm[1], $f);
            } else {
                if (count($f) !== 20) continue;
                $row = array_combine($order, $f);
            }
            $g = function ($k) use ($row) { return $row[$k] ?? null; };

            $id = prosn_sql_int($g('id'), 0);
            $username = trim((string)prosn_sql_value_if($g('username')));
            if ($username === '') continue;
            $password = (string)prosn_sql_value_if($g('password'));
            $enable   = trim((string)prosn_sql_value_if($g('enable')));
            if (!in_array($enable, ['true', 'false', 'expired'], true)) {
                $enable = ($enable === 'expired') ? 'expired' : (($enable === 'true') ? 'true' : 'false');
            }
            $finish = prosn_sql_date(prosn_sql_value_if($g('finishdate')));
            $start  = prosn_sql_date(prosn_sql_value_if($g('startdate')));
            /* family dumps store the traffic LIMIT in GB (API speaks MB,
             * usage counters in the Traffic table are MB) -> x1024 into
             * ProSn's MB column.  '' / 0 / NULL all mean unlimited -> 0. */
            $limitGB = prosn_sql_int(prosn_sql_value_if($g('traffic')), 0);
            $limitMB = $limitGB > 0 ? $limitGB * 1024 : 0;
            try {
                db_exec(
                    "INSERT INTO users (id, username, password, email, mobile, multiuser, startdate, finishdate, enable, traffic, days, referral, telegramid, uid, upload, download, createdate)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,0,0,0,NOW())",
                    'issssisssiiss',
                    [
                        $id > 0 ? $id : null,
                        $username,
                        $password,
                        (string)prosn_sql_value_if($g('email')),
                        (string)prosn_sql_value_if($g('mobile')),
                        max(1, prosn_sql_int(prosn_sql_value_if($g('multiuser')), 1)),
                        $start,
                        $finish,
                        $enable,
                        $limitMB,
                        max(0, prosn_sql_int(prosn_sql_value_if($g('days')), 0)),
                        (string)prosn_sql_value_if($g('referral')),
                        (string)prosn_sql_value_if($g('telegramid')),
                    ]
                );
                $nUsers++;
                if ($id > $maxId) $maxId = $id;
            } catch (Throwable $e) {
                $errors[] = 'users: ' . $username . ' — ' . substr((string)$e->getMessage(), 0, 100);
            }
        }
    }

    /* ---------- pass 2: Traffic counters, ApiToken, setting ---------- */
    foreach ($stmts as $stmt) {
        $t = ltrim($stmt);
        if ($t === '' || stripos($t, 'INSERT') !== 0) continue;
        if (!preg_match('/^INSERT\\s+(IGNORE\\s+)?INTO\\s+`?(Traffic|ApiToken|setting)`?\\s*(\\([^)]*\\))?\\s*VALUES\\s*(.*)$/is', $t, $m)) continue;
        $table = strtolower($m[2]);
        $vals  = (string)$m[4];

        if ($table === 'traffic') {
            /* Traffic(id, user, download, upload, total) -> users.upload/download */
            foreach (prosn_sql_tuples($vals) as $tuple) {
                $f = prosn_sql_fields($tuple);
                if (count($f) < 5) continue;
                $user = trim((string)prosn_sql_value_if($f[1]));
                if ($user === '') continue;
                try {
                    db_exec(
                        "UPDATE users SET download = ?, upload = ? WHERE username = ?",
                        'iis',
                        [prosn_sql_int(prosn_sql_value_if($f[2]), 0), prosn_sql_int(prosn_sql_value_if($f[3]), 0), $user]
                    );
                } catch (Throwable $e) {
                    $errors[] = 'traffic: ' . $user . ' — ' . substr((string)$e->getMessage(), 0, 100);
                }
            }
        } elseif ($table === 'apitoken') {
            /* ApiToken(id, Token, Description, Allowips, enable) -> tokens */
            foreach (prosn_sql_tuples($vals) as $tuple) {
                $f = prosn_sql_fields($tuple);
                if (count($f) < 5) continue;
                $tok = trim((string)prosn_sql_value_if($f[1]));
                if ($tok === '') continue;
                $enable = strtolower(trim((string)prosn_sql_value_if($f[4])));
                try {
                    db_exec(
                        "INSERT IGNORE INTO tokens (token, ip, description, status) VALUES (?,?,?,?)",
                        'ssss',
                        [$tok, (string)prosn_sql_value_if($f[3]), (string)prosn_sql_value_if($f[2]),
                         $enable === 'false' ? 'false' : 'true']
                    );
                    $nTokens++;
                } catch (Throwable $e) {
                    $errors[] = 'tokens: ' . substr((string)$e->getMessage(), 0, 100);
                }
            }
        } elseif ($table === 'setting') {
            /* family setting(id, adminuser, adminpassword, sshport, tgtoken, tgid, ...) */
            foreach (prosn_sql_tuples($vals) as $tuple) {
                $f = prosn_sql_fields($tuple);
                if (count($f) < 6) continue;
                $adminuser = trim((string)prosn_sql_value_if($f[1]));
                $adminpass = (string)prosn_sql_value_if($f[2]);
                $sshport   = prosn_sql_int(prosn_sql_value_if($f[3]), 0);
                $tgtoken   = (string)prosn_sql_value_if($f[4]);
                $tgid      = (string)prosn_sql_value_if($f[5]);
                try {
                    if ($adminuser !== '') {
                        db_exec("UPDATE setting SET adminuser = ?, adminpassword = ? WHERE id = 1", 'ss', [$adminuser, $adminpass]);
                    }
                    if ($sshport > 0) {
                        db_exec("UPDATE setting SET sshport = ? WHERE id = 1", 'i', [$sshport]);
                    }
                    if ($tgtoken !== '') {
                        db_exec("UPDATE setting SET botToken = ? WHERE id = 1", 's', [$tgtoken]);
                    }
                    if ($tgid !== '') {
                        db_exec("UPDATE setting SET adminId = ? WHERE id = 1", 's', [$tgid]);
                    }
                } catch (Throwable $e) {
                    $errors[] = 'setting: ' . substr((string)$e->getMessage(), 0, 100);
                }
            }
        }
    }

    if ($maxId > 0) {
        try { db_exec("ALTER TABLE users AUTO_INCREMENT = " . ((int)$maxId + 1)); } catch (Throwable $e) {}
    }
    return ['users' => $nUsers, 'tokens' => $nTokens];
}

/* ------------------------------------------------------------
 * System account sync after a family restore: the dump carries
 * DB rows only — accounts must be recreated on THIS server so the
 * imported users can actually connect.  Disabled/expired accounts
 * are created locked and their (future) sessions killed.
 * ---------------------------------------------------------- */
function prosn_import_rebuild_system_users(array &$errors): int
{
    if (!function_exists('create_system_user')) {
        return 0;                       /* functions.php not loaded (CLI tests) */
    }
    $done = 0;
    $rows = db_fetch_all("SELECT username, password, enable, finishdate FROM users");
    $today = strtotime(date('Y-m-d'));
    foreach ($rows as $u) {
        $username = (string)$u['username'];
        if ($username === '' || !preg_match('/^[a-zA-Z][a-zA-Z0-9._-]{1,31}$/', $username)) continue;
        try {
            if (!system_user_exists($username)) {
                if (!create_system_user($username, (string)$u['password'])) {
                    $errors[] = 'system: ' . $username . ' — create failed';
                    continue;
                }
            } else {
                set_system_password($username, (string)$u['password']);
            }
            $expired = !empty($u['finishdate'])
                && $u['finishdate'] !== '2100-01-01'
                && strtotime((string)$u['finishdate']) < $today;
            if ($u['enable'] !== 'true' || $expired) {
                lock_system_user($username);
                kill_user_sessions($username);
            } else {
                unlock_system_user($username);
            }
            $uid = get_system_uid($username);
            if ($uid > 0) {
                db_exec("UPDATE users SET uid = ? WHERE username = ?", 'is', [$uid, $username]);
            }
            $done++;
        } catch (Throwable $e) {
            $errors[] = 'system: ' . $username . ' — ' . substr((string)$e->getMessage(), 0, 80);
        }
    }
    return $done;
}

/* ------------------------------------------------------------
 * Entry point
 * ---------------------------------------------------------- */
function prosn_restore_backup_file(string $path): array
{
    global $PROSN_BACKUP_DIR;
    $lockFile = (isset($PROSN_BACKUP_DIR) ? $PROSN_BACKUP_DIR : (__DIR__ . '/backup')) . '/.restoring';
    @touch($lockFile);                  /* pause the orphan sweep during restore */

    try {
        return prosn_restore_backup_file_inner($path);
    } finally {
        @unlink($lockFile);
    }
}

function prosn_restore_backup_file_inner(string $path): array
{
    $sql = (string)@file_get_contents($path);
    if ($sql === '') {
        return ['ok' => false, 'error' => 'فایل خالی است یا خوانده نشد', 'users' => 0, 'tokens' => 0, 'system' => 0, 'mode' => 'none', 'errors' => []];
    }

    /* MariaDB sandbox-mode marker would fail on mysqli — drop it */
    $sql = preg_replace('/^\\/\\*M!999999\\\\- enable the sandbox mode \\*\\/\\s*/i', '', $sql);
    $sql = prosn_backup_strip_db_lines($sql);

    /* widen schema BEFORE mapped rows arrive */
    try { prosn_import_ensure_schema(); } catch (Throwable $e) {}

    $errors = [];
    if (prosn_backup_is_family($sql)) {
        $stmts = prosn_sql_split($sql);
        $mapped = prosn_import_family($stmts, $errors);

        /* family dumps contain many auxiliary tables (logs, iptables,
         * packages, payments, bot tables, ...) that ProSn never reads —
         * they are intentionally NOT imported to keep the schema clean */
        $sysCreated = prosn_import_rebuild_system_users($errors);

        return [
            'ok'     => $mapped['users'] > 0 || empty($errors),
            'mode'   => 'family',
            'users'  => $mapped['users'],
            'tokens' => $mapped['tokens'],
            'system' => $sysCreated,
            'errors' => array_slice($errors, 0, 8),
            'error'  => '',
        ];
    }

    /* native ProSn dump: run everything through mysqli */
    $okCount = 0;
    foreach (prosn_sql_split($sql) as $stmt) {
        if (prosn_import_run($stmt, $errors)) $okCount++;
    }
    $nUsers = (int)(db_fetch_value("SELECT COUNT(*) FROM users") ?? 0);
    $sysCreated = prosn_import_rebuild_system_users($errors);
    return [
        'ok'     => $okCount > 0 && empty($errors),
        'mode'   => 'native',
        'users'  => $nUsers,
        'tokens' => (int)(db_fetch_value("SELECT COUNT(*) FROM tokens") ?? 0),
        'system' => $sysCreated,
        'errors' => array_slice($errors, 0, 8),
        'error'  => empty($errors) ? '' : substr(implode(' | ', $errors), 0, 200),
    ];
}
