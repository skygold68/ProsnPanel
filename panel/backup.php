<?php
/*
 * ProSn Panel | backup download / create helper
 */
require_once __DIR__ . '/auth.php';

global $DB_USER, $DB_PASS, $DB_NAME, $PROSN_BACKUP_DIR;
if (!is_dir($PROSN_BACKUP_DIR)) @mkdir($PROSN_BACKUP_DIR, 0755, true);

$act  = (string)($_GET['act'] ?? '');
$file = basename((string)($_GET['file'] ?? ''));

if ($act === 'new') {
    $name = date('Y-m-d-H-i-s') . '-manual.sql';
    $cmd  = 'mysqldump -u ' . escapeshellarg($DB_USER) . ' -p' . escapeshellarg($DB_PASS)
          . ' ' . escapeshellarg($DB_NAME) . ' > ' . escapeshellarg($PROSN_BACKUP_DIR . '/' . $name) . ' 2>/dev/null';
    shell_exec($cmd);
    @chmod($PROSN_BACKUP_DIR . '/' . $name, 0644);
    header('Location: setting.php');
    exit;
}

if ($act === 'download' && $file !== '') {
    $path = $PROSN_BACKUP_DIR . '/' . $file;
    if (is_file($path)) {
        header('Content-Type: application/sql');
        header('Content-Disposition: attachment; filename="' . $file . '"');
        header('Content-Length: ' . filesize($path));
        readfile($path);
        exit;
    }
}

header('Location: setting.php');
exit;
