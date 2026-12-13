<?php
defined('WB_PATH') or die('No direct access');
require_once __DIR__ . '/functions.php';

AuDb::exec("CREATE TABLE IF NOT EXISTS `" . AuDb::TABLE . "` (
    `directory`  VARCHAR(64)  NOT NULL,
    `name`       VARCHAR(255) NOT NULL DEFAULT '',
    `installed`  VARCHAR(32)  NOT NULL DEFAULT '',
    `source`     VARCHAR(16)  NOT NULL DEFAULT 'none',
    `source_ref` VARCHAR(500) NOT NULL DEFAULT '',
    `info_url`   VARCHAR(500) NOT NULL DEFAULT '',
    `latest`     VARCHAR(32)  NOT NULL DEFAULT '',
    `status`     VARCHAR(16)  NOT NULL DEFAULT 'unknown',
    `checked`    INT          NOT NULL DEFAULT 0,
    `mapped`     INT          NOT NULL DEFAULT 0,
    `error`      TEXT,
    PRIMARY KEY (`directory`)
)");
