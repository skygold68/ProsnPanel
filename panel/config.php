<?php
/*
 * ProSn Panel | پنل مدیریت ProSn
 * Main configuration
 * installer replaces __DBUSER__ / __DBPASS__ / __SSHPORT__ / __MYSQLUSER__ / __MYSQLPASS__
 */

/* ---- Panel ---- */
$PANEL_TITLE   = 'پنل مدیریت ProSn';
$PANEL_VERSION = '1.0.0';

/* ---- Database (panel admin user is also the MySQL user, like original panel) ---- */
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
