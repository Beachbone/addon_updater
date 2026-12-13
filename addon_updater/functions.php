<?php
/**
 * Addon Updater — loads the classes and small helpers.
 */
defined('WB_PATH') or die('No direct access');

foreach (array('AuDb', 'AuInfo', 'AuHttp', 'AuChecker', 'AuUpdater') as $auClass) {
    if (!class_exists($auClass, false)) {
        require_once __DIR__ . '/classes/' . $auClass . '.php';
    }
}
unset($auClass);

if (!function_exists('au_lang')) {
    /** Module texts: lang/EN.php, overlaid by lang/<LANGUAGE>.php */
    function au_lang()
    {
        static $cache = array();
        // WBCE 1.6 defines LANGUAGE only after the module initialize files
        if (defined('LANGUAGE')) {
            $code = LANGUAGE;
        } elseif (!empty($_SESSION['LANGUAGE'])) {
            $code = $_SESSION['LANGUAGE'];
        } else {
            $code = defined('DEFAULT_LANGUAGE') ? DEFAULT_LANGUAGE : 'EN';
        }
        $code = preg_replace('~[^A-Z]~', '', strtoupper((string) $code));
        if (!isset($cache[$code])) {
            $txt = (array) require __DIR__ . '/lang/EN.php';
            if ($code !== 'EN' && is_file(__DIR__ . '/lang/' . $code . '.php')) {
                $txt = array_merge($txt, (array) require __DIR__ . '/lang/' . $code . '.php');
            }
            $cache[$code] = $txt;
        }
        return $cache[$code];
    }

    function au_h($s)
    {
        return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    }

    /** Is the logged-in user in the administrators group (1)? */
    function au_is_admin()
    {
        if (!isset($_SESSION['GROUP_ID'])) {
            return false;
        }
        if ((string) $_SESSION['GROUP_ID'] === '1') {
            return true;
        }
        return in_array('1', explode(',', (string) (isset($_SESSION['GROUPS_ID']) ? $_SESSION['GROUPS_ID'] : '')), true);
    }

    /** Token for the background check request (own, so the page FTAN is not used up). */
    function au_token()
    {
        if (empty($_SESSION['addon_updater_token'])) {
            $_SESSION['addon_updater_token'] = bin2hex(random_bytes(16));
        }
        return $_SESSION['addon_updater_token'];
    }

    function au_check_due()
    {
        $last    = (int) AuDb::meta('last_check', 0);
        $running = (int) AuDb::meta('running', 0);
        return $last < time() - 86400 && $running < time() - 600;
    }
}
