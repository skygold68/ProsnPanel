<?php
/*
 * ProSn Panel | پنل مدیریت ProSn
 * Database layer (mysqli, prepared statements)
 */

require_once __DIR__ . '/config.php';

function db(): mysqli
{
    static $conn = null;
    if ($conn instanceof mysqli) {
        return $conn;
    }
    global $DB_HOST, $DB_USER, $DB_PASS, $DB_NAME;
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    try {
        $conn = new mysqli($DB_HOST, $DB_USER, $DB_PASS, $DB_NAME);
        $conn->set_charset('utf8mb4');
    } catch (mysqli_sql_exception $e) {
        http_response_code(500);
        die(json_encode([
            'data'          => null,
            'response_code' => 500,
            'response_desc' => 'Database Connection Failed',
        ], JSON_UNESCAPED_UNICODE));
    }
    return $conn;
}

/** Prepare + bind + execute. $types is a mysqli type string. */
function db_exec(string $sql, string $types = '', array $params = []): mysqli_stmt
{
    $stmt = db()->prepare($sql);
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    return $stmt;
}

/** Fetch all rows as associative arrays */
function db_fetch_all(string $sql, string $types = '', array $params = []): array
{
    $stmt = db_exec($sql, $types, $params);
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/** Fetch single row or null */
function db_fetch_one(string $sql, string $types = '', array $params = []): ?array
{
    $stmt = db_exec($sql, $types, $params);
    $row  = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row === false ? null : $row;
}

/** Fetch single scalar value */
function db_fetch_value(string $sql, string $types = '', array $params = [])
{
    $row = db_fetch_one($sql, $types, $params);
    return $row === null ? null : reset($row);
}

/** Affected rows of an UPDATE/INSERT/DELETE */
function db_affected(string $sql, string $types = '', array $params = []): int
{
    $stmt = db_exec($sql, $types, $params);
    $n = $stmt->affected_rows;
    $stmt->close();
    return $n;
}

/* ------------------------------------------------------------
 * Common helpers
 * ---------------------------------------------------------- */

function get_setting(): array
{
    static $s = null;
    if ($s === null) {
        $s = db_fetch_one("SELECT * FROM setting WHERE id = 1") ?? [];
    }
    return $s;
}

function server_ip(): string
{
    $ip = shell_exec("curl -4 -s --max-time 5 ipv4.icanhazip.com 2>/dev/null");
    $ip = trim((string)$ip);
    if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP)) {
        $ip = getHostByName(getHostName());
    }
    return $ip;
}

function user_status(array $u): string
{
    if (($u['enable'] ?? 'true') !== 'true') {
        return 'Deactive';
    }
    $fd = $u['finishdate'] ?? null;
    if ($fd && $fd !== '2100-01-01' && strtotime((string)$fd) < strtotime(date('Y-m-d'))) {
        return 'Expired';
    }
    return 'Active';
}

function check_user_exists(string $username): ?array
{
    return db_fetch_one("SELECT * FROM users WHERE username = ?", 's', [$username]);
}

function system_user_exists(string $username): bool
{
    $out = shell_exec('getent passwd ' . escapeshellarg($username) . ' 2>/dev/null');
    return trim((string)$out) !== '';
}

/** UTC-safe local "today" (panel timezone = Asia/Tehran) */
function today(): string
{
    return date('Y-m-d');
}
