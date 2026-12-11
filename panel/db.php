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
    $en = (string)($u['enable'] ?? 'true');
    if ($en === 'expired') {
        return 'Expired';
    }
    if ($en !== 'true') {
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

/* ------------------------------------------------------------
 * Lightweight self-migration (idempotent)
 *  - ensures new setting columns exist on upgraded installs
 *  - makes users table compatible with backups exported by other
 *    panels of this family: `enable` may also be 'expired' and
 *    identity/contact columns are widened to varchar(100)
 * ---------------------------------------------------------- */
try {
    /* tokens table MUST always exist — the API dies with a blank 500
     * when it is missing (DB restored from an older/different panel
     * without tokens).  Idempotent, same definition as schema.sql. */
    db_exec("CREATE TABLE IF NOT EXISTS tokens (
        id          INT          NOT NULL AUTO_INCREMENT,
        token       VARCHAR(80)  NOT NULL,
        ip          VARCHAR(64)  NOT NULL DEFAULT '',
        description VARCHAR(255) NOT NULL DEFAULT '',
        createdate  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        lastuse     DATETIME     DEFAULT NULL,
        status      ENUM('true','false') NOT NULL DEFAULT 'true',
        PRIMARY KEY (id),
        UNIQUE KEY uniq_token (token)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $prosnCols = array_column(db_fetch_all("SHOW COLUMNS FROM setting"), 'Field');
    if (!in_array('tuicport', $prosnCols, true))       db_exec("ALTER TABLE setting ADD COLUMN tuicport INT NOT NULL DEFAULT 0");
    if (!in_array('antihackermax', $prosnCols, true))  db_exec("ALTER TABLE setting ADD COLUMN antihackermax INT NOT NULL DEFAULT 5");
    if (!in_array('antihackerlock', $prosnCols, true)) db_exec("ALTER TABLE setting ADD COLUMN antihackerlock INT NOT NULL DEFAULT 10");
    if (!in_array('webhooksecret', $prosnCols, true))  db_exec("ALTER TABLE setting ADD COLUMN webhooksecret VARCHAR(64) NOT NULL DEFAULT ''");
    if (!in_array('openvpnport', $prosnCols, true))    db_exec("ALTER TABLE setting ADD COLUMN openvpnport INT NOT NULL DEFAULT 0");
    if (!in_array('ovpndns', $prosnCols, true))        db_exec("ALTER TABLE setting ADD COLUMN ovpndns VARCHAR(64) NOT NULL DEFAULT ''");

    /* users table compatibility widening (idempotent) */
    $userCols = array_column(db_fetch_all("SHOW COLUMNS FROM users"), 'Field', 'Field');
    $userTypes = [];
    foreach (db_fetch_all("SHOW COLUMNS FROM users") as $c) {
        $userTypes[$c['Field']] = strtolower((string)$c['Type']);
    }
    if (isset($userTypes['enable']) && strpos($userTypes['enable'], 'enum') === 0) {
        db_exec("ALTER TABLE users MODIFY enable VARCHAR(20) NOT NULL DEFAULT 'true'");
    }
    if (isset($userTypes['username']) && strpos($userTypes['username'], 'varchar(100)') === false) {
        db_exec("ALTER TABLE users MODIFY username VARCHAR(100) NOT NULL");
    }
    if (isset($userTypes['email']) && strpos($userTypes['email'], 'varchar(100)') === false) {
        db_exec("ALTER TABLE users MODIFY email VARCHAR(100) NOT NULL DEFAULT ''");
    }
    if (isset($userTypes['mobile']) && strpos($userTypes['mobile'], 'varchar(100)') === false) {
        db_exec("ALTER TABLE users MODIFY mobile VARCHAR(100) NOT NULL DEFAULT ''");
    }
    if (isset($userTypes['referral']) && strpos($userTypes['referral'], 'varchar(100)') === false) {
        db_exec("ALTER TABLE users MODIFY referral VARCHAR(100) NOT NULL DEFAULT ''");
    }
    if (isset($userTypes['telegramid']) && strpos($userTypes['telegramid'], 'varchar(100)') === false) {
        db_exec("ALTER TABLE users MODIFY telegramid VARCHAR(100) NOT NULL DEFAULT ''");
    }
    if (!isset($userCols['createdate'])) {
        db_exec("ALTER TABLE users ADD COLUMN createdate DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP");
    }
} catch (Throwable $e) {
    /* best-effort migration; never break the panel on older schemas */
}
