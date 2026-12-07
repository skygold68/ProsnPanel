<?php
/*
 * ProSn Panel | پنل مدیریت ProSn
 * Main configuration
 * installer replaces __DBUSER__ / __DBPASS__ / __SSHPORT__ / __MYSQLUSER__ / __MYSQLPASS__
 */

/* ---- Panel ---- */
$PANEL_TITLE   = 'پنل مدیریت ProSn';
/* Real version comes from versionp.txt (written by install.sh from the
 * repo version.txt) so the UI badge always matches the DEPLOYED release.
 * Hard-coding here made a fresh 1.6 install display "v1.4.0" and misled
 * the admin into thinking the upgrade never arrived. */
$PANEL_VERSION = '1.7.0';
$_prosnVerFile = '/var/www/html/p/versionp.txt';
if (!is_file($_prosnVerFile)) {
    $_prosnVerFile = __DIR__ . '/../versionp.txt';
}
if (is_file($_prosnVerFile)) {
    $_prosnVer = trim((string)@file_get_contents($_prosnVerFile));
    if (preg_match('/^\d+\.\d+(\.\d+)?$/', $_prosnVer)) {
        $PANEL_VERSION = $_prosnVer;
    }
}
unset($_prosnVerFile, $_prosnVer);

/* ---- Database (panel admin user is also the MySQL user) ---- */
$DB_HOST = 'localhost';
$DB_NAME = 'prosn';
$DB_USER = '__MYSQLUSER__';
$DB_PASS = '__MYSQLPASS__';

/* ---- SSH ---- */
$SSH_PORT = '__SSHPORT__';

/* ---- Paths ---- */
$PROSN_BACKUP_DIR = __DIR__ . '/backup';
$PROSN_BANNER     = __DIR__ . '/banner.txt';
$PROSN_LOG_DIR    = __DIR__ . '/log';

/* ---- Misc ---- */
date_default_timezone_set('Asia/Tehran');
mb_internal_encoding('UTF-8');
