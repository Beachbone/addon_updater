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

    if ($count > 0) {
        // One notice only: a compact badge (same on 1.6 and 1.7). On narrow
        // screens just a round dot with the number. "×" hides it for this
        // browser session — until the number of updates changes.
        I::insertCssCode(
            '#au-badge{position:fixed;right:12px;bottom:12px;z-index:9999;display:flex;align-items:stretch;'
            . 'background:#b3261e;border-radius:16px;box-shadow:0 2px 8px rgba(0,0,0,.25);font:600 13px/1.2 sans-serif}'
            . '#au-badge a{color:#fff!important;text-decoration:none!important;padding:6px 4px 6px 12px;display:flex;align-items:center;gap:5px}'
            . '#au-badge button{background:none;border:0;color:#fff;opacity:.75;cursor:pointer;font:inherit;padding:0 10px 0 6px}'
            . '#au-badge button:hover{opacity:1}#au-badge:hover{background:#8c1d18}'
            . '@media (max-width:600px){#au-badge .au-t{display:none}#au-badge a{padding:7px 2px 7px 11px}#au-badge button{padding:0 9px 0 4px}}',
            'HEAD BTM-', 'addon_updater_css'
        );
        $label = sprintf($count === 1 ? $txt['BADGE_ONE'] : $txt['BADGE_MANY'], $count);
        $js .= '(function(){var k="au_badge_hidden",c=' . json_encode((string) $count) . ';'
            . 'try{if(sessionStorage.getItem(k)===c)return;}catch(e){}'
            . 'var d=document.createElement("div");d.id="au-badge";'
            . 'var a=document.createElement("a");a.href=' . json_encode($toolUrl) . ';a.title=' . json_encode($label) . ';'
            . 'var n=document.createElement("span");n.textContent=' . json_encode('⬆ ' . $count) . ';'
            . 'var t=document.createElement("span");t.className="au-t";t.textContent=' . json_encode(trim(preg_replace('~^\d+~', '', $label))) . ';'
            . 'a.appendChild(n);a.appendChild(t);'
            . 'var b=document.createElement("button");b.type="button";b.textContent="×";b.title=' . json_encode($txt['BADGE_HIDE']) . ';'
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
