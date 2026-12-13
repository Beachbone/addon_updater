<?php
/**
 * Addon Updater — notification in the backend.
 *
 * Runs on every request (module function 'initialize'), but does real work
 * only for administrators on normal backend pages, and then only one small
 * database query. Nothing here goes over the network: if the last check is
 * older than a day, a small script on the page asks for a check in the
 * background (tool.php, action bg_check).
 *
 * WBCE 1.7 defines BACKEND_CONTEXT; WBCE 1.6 does not, there the script
 * path tells whether this is a backend request.
 */
defined('WB_PATH') or die('No direct access');

call_user_func(function () {
    if (PHP_SAPI === 'cli' || defined('FRONTEND_CONTEXT') || defined('WB_FRONTEND')) {
        return;
    }
    if (!defined('BACKEND_CONTEXT')) {
        $script = isset($_SERVER['SCRIPT_FILENAME']) ? realpath($_SERVER['SCRIPT_FILENAME']) : false;
        $admin  = defined('ADMIN_PATH') ? realpath(ADMIN_PATH) : false;
        if (!$script || !$admin || strpos($script, $admin . DIRECTORY_SEPARATOR) !== 0) {
            return;
        }
    }
    if (strtolower(isset($_SERVER['HTTP_X_REQUESTED_WITH']) ? $_SERVER['HTTP_X_REQUESTED_WITH'] : '') === 'xmlhttprequest'
        || (isset($_GET['no_page']) || isset($_POST['no_page']))
        || (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] !== 'GET')) {
        return;
    }
    if (strpos(isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : '', '/login/') !== false) {
        return;
    }

    require_once __DIR__ . '/functions.php';
    if (!au_is_admin() || !class_exists('I')) {
        return;
    }

    $row = AuDb::row("SELECT COUNT(*) AS `n` FROM `" . AuDb::TABLE . "` WHERE `status` = 'update'");
    if ($row === null) {
        return;   // table missing (module half installed)
    }
    $count   = (int) $row['n'];
    $txt     = au_lang();
    $toolUrl = (defined('ADMIN_URL') ? ADMIN_URL : WB_URL . '/admin') . '/admintools/tool.php?tool=addon_updater';
    $js      = '';

    if ($count > 0) {
        I::insertCssCode(
            '#au-badge{position:fixed;right:14px;bottom:14px;z-index:9999;display:inline-flex;align-items:center;gap:6px;'
            . 'background:#b3261e;color:#fff!important;padding:7px 14px;border-radius:18px;font:600 13px/1.2 sans-serif;'
            . 'text-decoration:none!important;box-shadow:0 2px 8px rgba(0,0,0,.25)}#au-badge:hover{background:#8c1d18}',
            'HEAD BTM-', 'addon_updater_css'
        );
        $label = sprintf($count === 1 ? $txt['BADGE_ONE'] : $txt['BADGE_MANY'], $count);
        $js .= 'var a=document.createElement("a");a.id="au-badge";a.href=' . json_encode($toolUrl)
            . ';a.textContent=' . json_encode('⬆ ' . $label) . ';document.body.appendChild(a);';

        // WBCE 1.7: additionally a toast, once per session and count
        if (class_exists('Alerts') && method_exists('Alerts', 'sessionToast')
            && (!isset($_SESSION['addon_updater_toast']) || $_SESSION['addon_updater_toast'] !== $count)) {
            $_SESSION['addon_updater_toast'] = $count;
            try {
                (new Alerts())->sessionToast($label, 'warning', 8000);
            } catch (Throwable $e) {
                // notification only — never break the backend for it
            }
        }
    }

    if (au_check_due()) {
        $js .= 'var f=new FormData();f.append("action","bg_check");f.append("au_token",' . json_encode(au_token()) . ');'
            . 'fetch(' . json_encode($toolUrl . '&no_page=no_page') . ',{method:"POST",body:f,credentials:"same-origin"});';
    }

    if ($js !== '') {
        I::insertJsCode('document.addEventListener("DOMContentLoaded",function(){' . $js . '});', 'BODY BTM-', 'addon_updater_js');
    }
});
