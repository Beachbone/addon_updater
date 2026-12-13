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

// A named function keeps the variables out of the global scope (no
// call_user_func() with a closure: CodeVet in WBCE 1.7 flags dynamic calls).
if (!function_exists('au_backend_notice')) {
function au_backend_notice()
{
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

    // not on the updater's own page: it shows the same information in full
    $onTool = isset($_GET['tool']) && $_GET['tool'] === 'addon_updater';
    if ($count > 0 && !$onTool) {
        // One notice only: a compact badge (same on 1.6 and 1.7). On narrow
        // screens just the icon with the number. The close button hides it for
        // this browser session — until the number of updates changes.
        if (!AuUpdater::isWbce17()) {
            I::insertCssFile(WB_URL . '/modules/addon_updater/css/fallback16.css', 'HEAD BTM-', 'addon_updater_fallback16');
        }
        I::insertCssFile(WB_URL . '/modules/addon_updater/css/badge.css', 'HEAD BTM-', 'addon_updater_badge');
        $label = sprintf($count === 1 ? $txt['BADGE_ONE'] : $txt['BADGE_MANY'], $count);
        $js .= '(function(){var k="au_badge_hidden",c=' . json_encode((string) $count) . ';'
            . 'try{if(sessionStorage.getItem(k)===c)return;}catch(e){}'
            . 'function el(t,cl){var x=document.createElement(t);if(cl)x.className=cl;return x;}'
            . 'var d=el("div");d.id="au-badge";d.setAttribute("role","status");'
            . 'var a=el("a","au-badge-link");a.href=' . json_encode($toolUrl) . ';a.setAttribute("aria-label",' . json_encode($label) . ');'
            . 'var i=el("i","fa fa-arrow-circle-up");i.setAttribute("aria-hidden","true");'
            . 'var n=el("span");n.setAttribute("aria-hidden","true");n.textContent=' . json_encode((string) $count) . ';'
            . 'var t=el("span","au-badge-text");t.setAttribute("aria-hidden","true");t.textContent=' . json_encode(trim(preg_replace('~^\d+~', '', $label))) . ';'
            . 'a.appendChild(i);a.appendChild(n);a.appendChild(t);'
            . 'var b=el("button","au-badge-close");b.type="button";b.setAttribute("aria-label",' . json_encode($txt['BADGE_HIDE']) . ');'
            . 'var x=el("i","fa fa-times");x.setAttribute("aria-hidden","true");b.appendChild(x);'
            . 'b.onclick=function(){try{sessionStorage.setItem(k,c);}catch(e){}d.remove();};'
            . 'd.appendChild(a);d.appendChild(b);document.body.appendChild(d);})();';
    }

    if (au_check_due()) {
        $js .= 'var f=new FormData();f.append("action","bg_check");f.append("au_token",' . json_encode(au_token()) . ');'
            . 'fetch(' . json_encode($toolUrl . '&no_page=no_page') . ',{method:"POST",body:f,credentials:"same-origin"});';
    }

    if ($js !== '') {
        I::insertJsCode('document.addEventListener("DOMContentLoaded",function(){' . $js . '});', 'BODY BTM-', 'addon_updater_js');
    }
}
}
au_backend_notice();
