<?php
/**
 * Addon Updater — database access that works with the mysqli class of
 * WBCE 1.6 and the PDO class of WBCE 1.7.
 *
 * Only the methods both versions have are used: query(), fetchRow() on the
 * result and escapeString(). Values are always escaped here, never in the
 * callers.
 */
defined('WB_PATH') or die('No direct access');

class AuDb
{
    const TABLE = '{TP}mod_addon_updater';
    const META  = '#meta';   // reserved row, not a valid module directory

    /** @return array[] */
    public static function rows($sql)
    {
        global $database;
        $rows = array();
        try {
            $res = $database->query($sql);
        } catch (Throwable $e) {
            return $rows;
        }
        if (!is_object($res)) {
            return $rows;
        }
        $assoc = defined('MYSQLI_ASSOC') ? MYSQLI_ASSOC : 1;
        while ($row = $res->fetchRow($assoc)) {
            $rows[] = $row;
        }
        return $rows;
    }

    public static function row($sql)
    {
        $rows = self::rows($sql);
        return $rows ? $rows[0] : null;
    }

    public static function exec($sql)
    {
        global $database;
        try {
            $database->query($sql);
        } catch (Throwable $e) {
            return false;
        }
        return !(method_exists($database, 'is_error') && $database->is_error());
    }

    public static function q($value)
    {
        global $database;
        return "'" . $database->escapeString((string) $value) . "'";
    }

    public static function tableExists()
    {
        global $database;
        try {
            $res = $database->query("SELECT COUNT(*) FROM `" . self::TABLE . "`");
        } catch (Throwable $e) {
            return false;
        }
        return is_object($res) && !(method_exists($database, 'is_error') && $database->is_error());
    }

    /** Insert or update one row keyed by directory (no MySQL-only upsert). */
    public static function save($directory, array $data)
    {
        $exists = self::row("SELECT `directory` FROM `" . self::TABLE . "` WHERE `directory` = " . self::q($directory));
        if ($exists) {
            $set = array();
            foreach ($data as $k => $v) {
                $set[] = '`' . $k . '` = ' . ($v === null ? 'NULL' : self::q($v));
            }
            if (!$set) {
                return true;
            }
            return self::exec("UPDATE `" . self::TABLE . "` SET " . implode(', ', $set)
                . " WHERE `directory` = " . self::q($directory));
        }
        $data = array('directory' => $directory) + $data;
        $cols = array();
        $vals = array();
        foreach ($data as $k => $v) {
            $cols[] = '`' . $k . '`';
            $vals[] = ($v === null ? 'NULL' : self::q($v));
        }
        return self::exec("INSERT INTO `" . self::TABLE . "` (" . implode(', ', $cols) . ") VALUES (" . implode(', ', $vals) . ")");
    }

    /** @return array<string,array> keyed by directory, without the meta row */
    public static function all()
    {
        $out = array();
        foreach (self::rows("SELECT * FROM `" . self::TABLE . "` ORDER BY `directory`") as $r) {
            if ($r['directory'] !== self::META) {
                $out[$r['directory']] = $r;
            }
        }
        return $out;
    }

    public static function meta($key, $default = null)
    {
        $r = self::row("SELECT `error` FROM `" . self::TABLE . "` WHERE `directory` = " . self::q(self::META));
        if (!$r) {
            return $default;
        }
        $m = json_decode((string) $r['error'], true);
        return (is_array($m) && array_key_exists($key, $m)) ? $m[$key] : $default;
    }

    public static function setMeta($key, $value)
    {
        $r = self::row("SELECT `error` FROM `" . self::TABLE . "` WHERE `directory` = " . self::q(self::META));
        $m = $r ? json_decode((string) $r['error'], true) : array();
        if (!is_array($m)) {
            $m = array();
        }
        $m[$key] = $value;
        return self::save(self::META, array('error' => json_encode($m)));
    }

    /** Installed modules from the addons table: directory => [name, version]. */
    public static function installedModules()
    {
        $out = array();
        $rows = self::rows("SELECT `directory`, `name`, `version` FROM `{TP}addons` "
            . "WHERE `type` IN ('module', 'module_off') ORDER BY `directory`");
        foreach ($rows as $r) {
            $dir = (string) $r['directory'];
            $out[$dir] = array('name' => (string) $r['name'], 'version' => (string) $r['version']);
            // the version on disk wins: someone may have uploaded files without
            // running the upgrade yet
            $disk = AuInfo::fromFile(WB_PATH . '/modules/' . $dir . '/info.php');
            if (!empty($disk['module_version'])) {
                $out[$dir]['version'] = $disk['module_version'];
            }
        }
        return $out;
    }
}
