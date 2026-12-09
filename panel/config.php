<?php
/*
 * ProSn Panel | پنل مدیریت ProSn
 * Local configuration (placeholders are rewritten by install.sh)
 */

$PANEL_VERSION = '1.8.0';

/* read the deployed version file (written by install.sh) when present */
$_prosnVer = @file_get_contents(dirname(__DIR__) . '/html/p/versionp.txt');
if (!$_prosnVer && is_file('/var/www/html/p/versionp.txt')) {
    $_prosnVer = @file_get_contents('/var/www/html/p/versionp.txt');
}
if ($_prosnVer) {
    $_prosnVer = trim($_prosnVer);
    if ($_prosnVer !== '') {
        $PANEL_VERSION = $_prosnVer;
    }
}

$DB_HOST = 'localhost';
$DB_NAME = 'prosn';
$DB_USER = '__MYSQLUSER__';
$DB_PASS = '__MYSQLPASS__';
$SSH_PORT = __SSHPORT__;

$PANEL_TITLE = 'ProSn Panel';
