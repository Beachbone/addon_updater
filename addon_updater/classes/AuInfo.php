<?php
/**
 * Addon Updater — read variables from an info.php WITHOUT executing it.
 *
 * Downloaded info.php files are foreign code: never include() them. This
 * walks the PHP tokens and picks up simple assignments like
 * $module_version = '1.2.3'; (same idea as AddonService::readInfoVars()
 * in WBCE 1.7, which is protected and does not exist in 1.6).
 */
defined('WB_PATH') or die('No direct access');

class AuInfo
{
    public static $vars = array('module_directory', 'module_name', 'module_version', 'module_platform', 'module_function');

    /** @return array<string,string|null> */
    public static function parse($source)
    {
        $result = array_fill_keys(self::$vars, null);
        if (!is_string($source) || $source === '' || !function_exists('token_get_all')) {
            return $result;
        }
        $wanted = array_flip(self::$vars);
        $tokens = @token_get_all($source);
        $count  = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_VARIABLE) {
                continue;
            }
            $name = ltrim($tokens[$i][1], '$');
            if (!isset($wanted[$name]) || $result[$name] !== null) {
                continue;
            }
            $j = self::skipWs($tokens, $i + 1, $count);
            if (!isset($tokens[$j]) || $tokens[$j] !== '=') {
                continue;
            }
            $j = self::skipWs($tokens, $j + 1, $count);
            if (isset($tokens[$j]) && is_array($tokens[$j]) && $tokens[$j][0] === T_CONSTANT_ENCAPSED_STRING) {
                $raw = $tokens[$j][1];
                $result[$name] = stripcslashes(substr($raw, 1, -1));
            }
        }
        return $result;
    }

    public static function fromFile($file)
    {
        if (!is_file($file) || !is_readable($file) || filesize($file) > 512 * 1024) {
            return array_fill_keys(self::$vars, null);
        }
        return self::parse((string) file_get_contents($file));
    }

    /**
     * Read info.php from a ZIP archive without extracting anything.
     * Takes the info.php closest to the root (GitHub archives nest one level).
     */
    public static function fromZip($zipFile)
    {
        $empty = array_fill_keys(self::$vars, null);
        if (!class_exists('ZipArchive')) {
            return $empty;
        }
        $zip = new ZipArchive();
        if ($zip->open($zipFile) !== true) {
            return $empty;
        }
        $best = null;
        $bestDepth = 99;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (basename($name) !== 'info.php') {
                continue;
            }
            $depth = substr_count(trim($name, '/'), '/');
            if ($depth < $bestDepth) {
                $best = $i;
                $bestDepth = $depth;
            }
        }
        $data = ($best !== null) ? $zip->getFromIndex($best, 512 * 1024) : false;
        $zip->close();
        return is_string($data) ? self::parse($data) : $empty;
    }

    private static function skipWs(array $tokens, $j, $count)
    {
        while ($j < $count && is_array($tokens[$j]) && in_array($tokens[$j][0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) {
            $j++;
        }
        return $j;
    }
}
