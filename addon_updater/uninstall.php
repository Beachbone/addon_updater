<?php
defined('WB_PATH') or die('No direct access');
require_once __DIR__ . '/functions.php';
AuDb::exec("DROP TABLE IF EXISTS `" . AuDb::TABLE . "`");
if (is_dir(WB_PATH . '/temp/addon_updater')) {
    foreach ((array) glob(WB_PATH . '/temp/addon_updater/*') as $f) {
        @unlink($f);
    }
    @rmdir(WB_PATH . '/temp/addon_updater');
}
