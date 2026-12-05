<?php
/*
 * ProSn Panel | autobackup (cron, hourly check, root)
 * Creates a mysqldump backup when the configured interval (6/12/24 h) has passed.
 * Keeps the newest 20 backups.
 */

require_once __DIR__ . '/db.php';

global $DB_USER, $DB_PASS, $DB_NAME, $PROSN_BACKUP_DIR;

$s = get_setting();
$interval = trim((string)($s['autobackup'] ?? 'off'));
if ($interval === 'off') {
    exit(0);
}
$hours = (int)$interval;
if ($hours < 1) {
    exit(0);
}

if (!is_dir($PROSN_BACKUP_DIR)) {
    @mkdir($PROSN_BACKUP_DIR, 0755, true);
}

/* newest backup age */
$latest = 0;
foreach (glob($PROSN_BACKUP_DIR . '/*.sql') ?: [] as $f) {
    $mtime = @filemtime($f);
    if ($mtime && $mtime > $latest) $latest = $mtime;
}

if ($latest > 0 && (time() - $latest) < $hours * 3600) {
    exit(0);   // interval not passed yet
}

$name = date('Y-m-d-H-i-s') . '-auto.sql';
$cmd  = 'mysqldump -u ' . escapeshellarg($DB_USER) . ' -p' . escapeshellarg($DB_PASS)
      . ' ' . escapeshellarg($DB_NAME) . ' > ' . escapeshellarg($PROSN_BACKUP_DIR . '/' . $name) . ' 2>/dev/null';
shell_exec($cmd);
@chmod($PROSN_BACKUP_DIR . '/' . $name, 0644);

/* keep newest 20 backups */
$files = glob($PROSN_BACKUP_DIR . '/*.sql') ?: [];
if (count($files) > 20) {
    usort($files, fn ($a, $b) => filemtime($a) <=> filemtime($b));
    foreach (array_slice($files, 0, count($files) - 20) as $old) {
        @unlink($old);
    }
}
