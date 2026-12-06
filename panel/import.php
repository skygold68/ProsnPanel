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
    $sql = preg_replace('/^\s*CREATE DATABASE[^;]*;\s*$/mi', '', $sql);
    $sql = preg_replace('/^\s*USE\s+`?[A-Za-z0-9_]+`?\s*;\s*$/mi', '', $sql);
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
    if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $v, $m)) return $m[1];
    return null;
}

function prosn_sql_int($v, int $def = 0): int
{
    if ($v === null) return $def;
    $v = trim((string)$v);
    if ($v === '') return $def;
    return (int)round((float)$v);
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

/* ------------------------------------------------------------
 * Family dump mapping
 * ---------------------------------------------------------- */
function prosn_import_family(array $stmts, array &$errors): array
{
    $nUsers = 0; $nTokens = 0; $maxId = 0;

    /* users full-replace */
    db_exec("DELETE FROM users");
    db_exec("DELETE FROM tokens");

    foreach ($stmts as $stmt) {
        $t = ltrim($stmt);
        if ($t === '' || stripos($t, 'INSERT') !== 0) {
            continue;                       /* CREATE/DROP/LOCK for mapped tables skipped */
        }
        if (!preg_match('/^INSERT\s+(IGNORE\s+)?INTO\s+`?(users|Traffic|ApiToken|setting)`?\s*(\([^)]*\))?\s*VALUES\s*(.*)$/is', $t, $m)) {
            continue;
        }
        $table  = strtolower($m[2]);
        $colstr = trim((string)$m[3]);
        $vals   = (string)$m[4];

        if ($table === 'users') {
            /* canonical family column order (matches SHOW CREATE TABLE) */
            $order = ['id','username','password','email','mobile','multiuser','startdate','finishdate',
                      'enable','traffic','referral','info','days','telegramid','userport',
                      'usersub','shadowport','guid','signbox','signbox2'];
            $named = $colstr !== '';
            foreach (prosn_sql_tuples($vals) as $tuple) {
                $f = prosn_sql_fields($tuple);
                if ($named) {
                    /* map by column names when the dump lists them */
                    preg_match_all('/`?([A-Za-z0-9_]+)`?/', $colstr, $cm);
                    if (count($cm[1]) !== count($f)) continue;
                    $row = array_combine($cm[1], $f);
                    $g = function ($k) use ($row) { return $row[$k] ?? null; };
                } else {
                    if (count($f) !== 20) continue;
                    $row = array_combine($order, $f);
                    $g = function ($k) use ($row) { return $row[$k] ?? null; };
                }
                $id = prosn_sql_int($g('id'), 0);
                $username = trim((string)prosn_sql_value_if($g('username')));
                if ($username === '') continue;
                $password = (string)prosn_sql_value_if($g('password'));
                $enable   = trim((string)prosn_sql_value_if($g('enable')));
                if (!in_array($enable, ['true', 'false', 'expired'], true)) {
                    $enable = ($enable === 'true') ? 'true' : (($enable === 'expired') ? 'expired' : 'false');
                }
                $finish = prosn_sql_date(prosn_sql_value_if($g('finishdate')));
                $start  = prosn_sql_date(prosn_sql_value_if($g('startdate')));
                try {
                    db_exec(
                        "INSERT INTO users (id, username, password, email, mobile, multiuser, startdate, finishdate, enable, traffic, days, referral, telegramid, uid, upload, download, createdate)
                         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,0,0,0,NOW())",
                        'issssissiiss',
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
                            max(0, prosn_sql_int(prosn_sql_value_if($g('traffic')), 0)),   /* MB, '' = unlimited -> 0 */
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
        } elseif ($table === 'traffic') {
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

/* value may arrive already raw (named columns are unquoted later) —
 * helper keeps the mapping readable */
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
 * Entry point
 * ---------------------------------------------------------- */
function prosn_restore_backup_file(string $path): array
{
    $sql = (string)@file_get_contents($path);
    if ($sql === '') {
        return ['ok' => false, 'error' => 'فایل خالی است یا خوانده نشد', 'users' => 0, 'tokens' => 0, 'mode' => 'none', 'errors' => []];
    }

    /* MariaDB sandbox-mode marker would fail on mysqli — drop it */
    $sql = preg_replace('/^\/\*M!999999\\\\- enable the sandbox mode \*\/\s*/i', '', $sql);
    $sql = prosn_backup_strip_db_lines($sql);

    /* widen schema BEFORE mapped rows arrive */
    try { prosn_import_ensure_schema(); } catch (Throwable $e) {}

    $errors = [];
    if (prosn_backup_is_family($sql)) {
        $stmts = prosn_sql_split($sql);
        $mapped = prosn_import_family($stmts, $errors);

        /* every non-mapped statement (aux tables: logs, iptables, signbox, bot tables, ...) */
        $mappedWords = '/^(INSERT\s+(IGNORE\s+)?INTO\s+`?(users|Traffic|ApiToken|setting)`\b|CREATE\s+TABLE\s+(IF\s+NOT\s+EXISTS\s+)?`?(users|Traffic|ApiToken|setting)`|DROP\s+TABLE\s+(IF\s+EXISTS\s+)?`?(users|Traffic|ApiToken|setting)`|LOCK\s+TABLES\s+`?(users|Traffic|ApiToken|setting)`|UNLOCK\s+TABLES)/i';
        foreach ($stmts as $stmt) {
            $t = ltrim($stmt);
            if ($t === '') continue;
            if (preg_match($mappedWords, $t)) continue;
            prosn_import_run($stmt, $errors);
        }
        return [
            'ok'     => true,
            'mode'   => 'family',
            'users'  => $mapped['users'],
            'tokens' => $mapped['tokens'],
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
    return [
        'ok'     => $okCount > 0 && empty($errors),
        'mode'   => 'native',
        'users'  => $nUsers,
        'tokens' => (int)(db_fetch_value("SELECT COUNT(*) FROM tokens") ?? 0),
        'errors' => array_slice($errors, 0, 8),
        'error'  => empty($errors) ? '' : substr(implode(' | ', $errors), 0, 200),
    ];
}
