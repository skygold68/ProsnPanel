-- ============================================================
--  ProSn Panel | پرو‌اس‌ن - پنل مدیریت کاربران SSH
--  Database Schema
-- ============================================================

CREATE DATABASE IF NOT EXISTS `prosn`
  DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

USE `prosn`;

-- ------------------------------------------------------------
-- Users table
-- traffic : traffic limit in MB (0 = unlimited)
-- upload/download : used traffic in MB
-- enable  : 'true' / 'false' / 'expired' (like the family panels)
-- startdate NULL + finishdate '2100-01-01' => activate on first connection
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `users` (
  `id`         INT          NOT NULL AUTO_INCREMENT,
  `username`   VARCHAR(100) NOT NULL,
  `password`   VARCHAR(128) NOT NULL,
  `email`      VARCHAR(100) NOT NULL DEFAULT '',
  `mobile`     VARCHAR(100) NOT NULL DEFAULT '',
  `multiuser`  INT          NOT NULL DEFAULT 1,
  `startdate`  DATE         DEFAULT NULL,
  `finishdate` DATE         DEFAULT NULL,
  `enable`     VARCHAR(20)  NOT NULL DEFAULT 'true',
  `traffic`    BIGINT       NOT NULL DEFAULT 0,
  `days`       INT          NOT NULL DEFAULT 0,
  `referral`   VARCHAR(100) NOT NULL DEFAULT '',
  `telegramid` VARCHAR(100) NOT NULL DEFAULT '',
  `upload`     BIGINT       NOT NULL DEFAULT 0,
  `download`   BIGINT       NOT NULL DEFAULT 0,
  `uid`        INT          NOT NULL DEFAULT 0,
  `lastonline` DATETIME     DEFAULT NULL,
  `createdate` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Settings table (single row, id = 1)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `setting` (
  `id`                INT          NOT NULL DEFAULT 1,
  `adminuser`         VARCHAR(64)  NOT NULL,
  `adminpassword`     VARCHAR(128) NOT NULL,
  `sshport`           INT          NOT NULL DEFAULT 22,
  `udpport`           INT          NOT NULL DEFAULT 7300,
  `dropbearport`      INT          NOT NULL DEFAULT 0,
  `subdomain`         VARCHAR(128) NOT NULL DEFAULT '',
  `botToken`          VARCHAR(128) NOT NULL DEFAULT '',
  `adminId`           VARCHAR(64)  NOT NULL DEFAULT '',
  `expireddays`       INT          NOT NULL DEFAULT 0,
  `connectionmessage` TEXT         NULL,
  `autobackup`        VARCHAR(8)   NOT NULL DEFAULT 'off',
  `tuicport`          INT          NOT NULL DEFAULT 0,
  `openvpnport`       INT          NOT NULL DEFAULT 0,
  `ovpndns`           VARCHAR(64)  NOT NULL DEFAULT '',
  `antihackermax`     INT          NOT NULL DEFAULT 5,
  `antihackerlock`    INT          NOT NULL DEFAULT 10,
  `webhooksecret`     VARCHAR(64)  NOT NULL DEFAULT '',
  `renewmsg`          TEXT         NULL,
  `trafficmsg`        TEXT         NULL,
  `expiremsg`         TEXT         NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- API tokens table
-- ip = '' means token allowed from any IP (plain IP or CIDR like 0.0.0.0/0)
-- description doubles as the allowed Host suffix (API compatibility)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tokens` (
  `id`          INT          NOT NULL AUTO_INCREMENT,
  `token`       VARCHAR(80)  NOT NULL,
  `ip`          VARCHAR(64)  NOT NULL DEFAULT '',
  `description` VARCHAR(255) NOT NULL DEFAULT '',
  `createdate`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `lastuse`     DATETIME     DEFAULT NULL,
  `status`      ENUM('true','false') NOT NULL DEFAULT 'true',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_token` (`token`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Daily traffic log (accumulated MB per day, filled by posttraffic.php)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `trafficlog` (
  `d`        DATE   NOT NULL,
  `upload`   BIGINT NOT NULL DEFAULT 0,
  `download` BIGINT NOT NULL DEFAULT 0,
  PRIMARY KEY (`d`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Default settings row  (installer replaces user/pass via SQL)
-- ------------------------------------------------------------
INSERT INTO `setting`
  (`id`, `adminuser`, `adminpassword`, `sshport`, `udpport`, `expireddays`, `autobackup`, `connectionmessage`)
VALUES
  (1, 'admin', 'admin', 22, 7300, 0, 'off',
   'Welcome To ProSn Panel Server | خوش آمدید');
