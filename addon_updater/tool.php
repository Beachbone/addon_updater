<?php
/**
 * Addon Updater — admin tool page.
 *
 * Loaded by admin/admintools/tool.php of WBCE 1.6 and 1.7 ($admin exists,
 * permission for this tool already checked by the core).
 * With no_page=no_page the core sends no page frame; that is used for the
 * background check, which answers with JSON.
 */
defined('WB_PATH') or die('No direct access');
require_once __DIR__ . '/functions.php';

$txt     = au_lang();
$isAdmin = au_is_admin();
$toolUrl = ADMIN_URL . '/admintools/tool.php?tool=addon_updater';
$method  = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';
$action  = ($method === 'POST' && isset($_POST['action'])) ? (string) $_POST['action'] : '';

// ── background check (JSON, no page) ────────────────────────────────────
if ($action === 'bg_check') {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $token = isset($_POST['au_token']) ? (string) $_POST['au_token'] : '';
    if (!$isAdmin || empty($_SESSION['addon_updater_token']) || !hash_equals($_SESSION['addon_updater_token'], $token)) {
        http_response_code(403);
        echo json_encode(array('ok' => false));
        exit;
    }
    if (function_exists('session_write_close')) {
        session_write_close();   // do not block other backend tabs while checking
    }
    $ran = false;
    if (au_check_due()) {
        $checker = new AuChecker();
        $checker->run(false);
        $ran = true;
    }
    $n = AuDb::row("SELECT COUNT(*) AS `n` FROM `" . AuDb::TABLE . "` WHERE `status` = 'update'");
    echo json_encode(array('ok' => true, 'ran' => $ran, 'updates' => $n ? (int) $n['n'] : 0));
    exit;
}

// ── form actions ────────────────────────────────────────────────────────
$messages     = array();
$errors       = array();
$updateOutput = '';

if ($action !== '') {
    if (!$isAdmin) {
        $errors[] = $txt['ERR_ADMIN_ONLY'];
    } elseif (!$admin->checkFTAN()) {
        $errors[] = $txt['ERR_FTAN'];
    } elseif (!AuHttp::available()) {
        $errors[] = $txt['ERR_CURL'];
    } else {
        $checker = new AuChecker();
        switch ($action) {
            case 'check_now':
            case 'remap':
                $log = $checker->run($action === 'remap');
                $messages[] = $txt['MSG_CHECKED'];
                foreach ($log as $l) {
                    $errors[] = $l;
                }
                break;

            case 'save_source':
                $dir = isset($_POST['directory']) ? (string) $_POST['directory'] : '';
                $url = trim(isset($_POST['url']) ? (string) $_POST['url'] : '');
                $installed = AuDb::installedModules();
                if (!isset($installed[$dir])) {
                    $errors[] = $txt['ERR_UNKNOWN_MODULE'];
                    break;
                }
                if ($url === '') {
                    // back to automatic source
                    AuDb::save($dir, array('source' => 'none', 'source_ref' => '', 'mapped' => 0, 'latest' => '', 'info_url' => '', 'error' => ''));
                    $checker->runOne($dir);
                    $messages[] = sprintf($txt['MSG_SOURCE_CLEARED'], $dir);
                    break;
                }
                $err = AuHttp::checkUrl($url);
                if ($err !== '') {
                    $errors[] = $txt['ERR_URL'] . ' ' . $err;
                    break;
                }
                AuDb::save($dir, array('source' => 'custom', 'source_ref' => $url));
                $checker->runOne($dir);
                $messages[] = sprintf($txt['MSG_SOURCE_SAVED'], $dir);
                break;

            case 'save_core_ref':
                $ref = trim(isset($_POST['core_ref']) ? (string) $_POST['core_ref'] : '');
                if ($ref !== '' && !AuChecker::validRef($ref)) {
                    $errors[] = $txt['ERR_CORE_REF'] . ' ' . $txt['ERR_CORE_REF_NAME'];
                    break;
                }
                if ($ref !== '' && ($err = AuChecker::checkCoreRef($ref)) !== '') {
                    $errors[] = $txt['ERR_CORE_REF'] . ' ' . sprintf($txt['ERR_CORE_REF_MISSING'], $ref, $err);
                    break;
                }
                AuDb::setMeta('core_ref', $ref);
                foreach ($checker->run(false) as $l) {
                    $errors[] = $l;
                }
                $messages[] = sprintf($txt[$ref === '' ? 'MSG_CORE_REF_AUTO' : 'MSG_CORE_REF'], AuChecker::coreRef());
                break;

            case 'restore':
                if ((int) AuDb::meta('updating', 0) > time() - 600) {
                    $errors[] = $txt['ERR_BUSY'];
                    break;
                }
                AuDb::setMeta('updating', time());
                $res = AuUpdater::restore(isset($_POST['backup']) ? (string) $_POST['backup'] : '', AuDb::installedModules());
                AuDb::setMeta('updating', 0);
                if (isset($res['error'])) {
                    $errors[] = sprintf($txt['ERR_RESTORE'], $res['error']);
                    break;
                }
                $messages[] = sprintf($txt['MSG_RESTORED'], $res['dir'], $res['version']);
                $messages[] = sprintf($txt['MSG_BACKUP'], substr($res['backup'], strlen(WB_PATH) + 1));
                $checker->runOne($res['dir']);
                break;

            case 'update':
            case 'update_all':
                // Runs in global scope on purpose: the module's upgrade.php
                // (WBCE 1.6 path) expects $database, $admin … as globals.
                // Variables get an $au_ prefix so upgrade.php cannot clobber them.
                $au_installed = AuDb::installedModules();
                $au_rows      = AuDb::all();
                $au_list      = array();
                $au_all       = ($action === 'update_all');
                if (!$au_all) {
                    $au_list[] = isset($_POST['directory']) ? (string) $_POST['directory'] : '';
                } else {
                    foreach ($au_rows as $au_d => $au_r) {
                        if (isset($au_installed[$au_d]) && $au_r['status'] === 'update' && AuUpdater::blockedReason($au_r) === '') {
                            $au_list[] = $au_d;
                        }
                    }
                    sort($au_list);
                    // this module last: the run goes on with the code already loaded
                    if (($au_k = array_search('addon_updater', $au_list, true)) !== false) {
                        unset($au_list[$au_k]);
                        $au_list[] = 'addon_updater';
                    }
                    if (!$au_list) {
                        $errors[] = $txt['ERR_NOTHING'];
                    }
                }
                if ($au_list && (int) AuDb::meta('updating', 0) > time() - 600) {
                    $errors[] = $txt['ERR_BUSY'];
                    break;
                }
                $au_outputs = array();
                $au_done    = 0;
                foreach ($au_list as $au_dir) {
                    $au_row = isset($au_rows[$au_dir]) ? $au_rows[$au_dir] : null;
                    if (!isset($au_installed[$au_dir]) || $au_row === null) {
                        $errors[] = $txt['ERR_UNKNOWN_MODULE'];
                        continue;
                    }
                    if (($au_why = AuUpdater::blockedReason($au_row)) !== '') {
                        $errors[] = $au_dir . ': ' . $txt[$au_why];
                        continue;
                    }
                    AuDb::setMeta('updating', time());
                    if (function_exists('set_time_limit')) {
                        @set_time_limit(300);
                    }
                    $au_from = $au_installed[$au_dir]['version'];

                    $au_prep = AuUpdater::prepare($au_dir, $au_row, $au_from);
                    if (isset($au_prep['error'])) {
                        $errors[] = sprintf($txt['ERR_UPDATE'], $au_dir, $au_prep['error']);
                        continue;
                    }
                    $au_backup = AuUpdater::backup($au_dir, $au_from);
                    if (isset($au_backup['error'])) {
                        @unlink($au_prep['package']);
                        $errors[] = sprintf($txt['ERR_UPDATE'], $au_dir, $au_backup['error']);
                        continue;
                    }
                    $au_backupRel = substr($au_backup['file'], strlen(WB_PATH) + 1);
                    $au_output    = '';
                    $au_ok        = false;

                    if (AuUpdater::isWbce17() && class_exists('AddonService') && method_exists('AddonService', 'stageFromZip')) {
                        // WBCE 1.7: the core does the rest (CodeVet, precheck, copy, DB, upgrade.php)
                        $au_res = AuUpdater::install17($au_prep['package'], $au_dir);
                        $au_ok  = $au_res['ok'];
                        $au_output = $au_res['output'];
                        foreach ($au_res['messages'] as $au_m) {
                            $errors[] = $au_m;
                        }
                        AuUpdater::invalidateOpcache(WB_PATH . '/modules/' . $au_dir);
                        if (!$au_res['staged']) {
                            // refused before anything was copied (e.g. CodeVet): the backup is not needed
                            @unlink($au_backup['file']);
                            $au_backupRel = '';
                        }
                    } else {
                        // WBCE 1.6: steps of admin/modules/install.php
                        $au_stage = AuUpdater::stage16($au_prep['package']);   // precheck may stop here (core error page)
                        if (isset($au_stage['error'])) {
                            $errors[] = sprintf($txt['ERR_UPDATE'], $au_dir, $au_stage['error']);
                        } elseif (($au_err = AuUpdater::copy16($au_prep['package'], $au_dir, $au_backup['file'])) !== '') {
                            $errors[] = sprintf($txt['ERR_UPDATE'], $au_dir, $au_err);
                            AuUpdater::cleanup16();
                        } else {
                            // DB entry from the staged copy (as the core does, avoids opcache issues)
                            upgrade_module($au_stage['stage'], false);
                            AuUpdater::cleanup16();
                            if (is_file(WB_PATH . '/modules/' . $au_dir . '/upgrade.php')) {
                                ob_start();
                                try {
                                    require WB_PATH . '/modules/' . $au_dir . '/upgrade.php';
                                } catch (Throwable $au_e) {
                                    $errors[] = sprintf($txt['ERR_UPDATE'], $au_dir, 'upgrade.php: ' . $au_e->getMessage());
                                }
                                $au_output = (string) ob_get_clean();
                            }
                            AuUpdater::invalidateOpcache(WB_PATH . '/modules/' . $au_dir);
                            $au_ok = true;
                        }
                    }
                    @unlink($au_prep['package']);

                    $txt = au_lang();   // in case upgrade.php used the same names
                    // green only for a success; after a failure the backup path belongs to the error
                    if ($au_ok) {
                        $au_done++;
                        $messages[] = sprintf($txt['MSG_UPDATED'], $au_dir, $au_from, $au_prep['to']);
                        $messages[] = sprintf($txt['MSG_BACKUP'], $au_backupRel);
                    } else {
                        $errors[] = sprintf($txt['ERR_NOT_UPDATED'], $au_dir)
                                  . ($au_backupRel !== '' ? ' ' . sprintf($txt['MSG_BACKUP'], $au_backupRel) : '');
                    }
                    $au_checker = new AuChecker();
                    $au_checker->runOne($au_dir);
                    $au_output = trim(strip_tags($au_output));
                    if ($au_output !== '') {
                        $au_outputs[] = '── ' . $au_dir . " ──\n" . $au_output;
                    }
                }
                AuDb::setMeta('updating', 0);
                if ($au_all && count($au_list) > 1) {
                    if ($au_done === count($au_list)) {
                        array_unshift($messages, sprintf($txt['MSG_UPDATED_ALL'], $au_done, count($au_list)));
                    } else {
                        array_unshift($errors, sprintf($txt['MSG_UPDATED_ALL'], $au_done, count($au_list)));
                    }
                }
                $updateOutput = implode("\n\n", $au_outputs);
                break;
        }
    }
}

// ── Post/Redirect/Get: results go into the session, then back to the page ──
if ($action !== '') {
    $toolUrl = ADMIN_URL . '/admintools/tool.php?tool=addon_updater';
    au_flash_store($messages, $errors, $updateOutput);
    if (!headers_sent()) {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Location: ' . $toolUrl, true, 303);
        exit;
    }
    // headers already sent (unusual theme/OPF setup): the results show below
}
$flash = au_flash_take();

// ── data for the page ───────────────────────────────────────────────────
// (re-set: a module's upgrade.php runs in this scope and may reuse the names)
$isAdmin   = au_is_admin();
$toolUrl   = ADMIN_URL . '/admintools/tool.php?tool=addon_updater';
$isWbce17  = AuUpdater::isWbce17();
$rows      = AuDb::all();
$installed = AuDb::installedModules();
$lastCheck = (int) AuDb::meta('last_check', 0);
$counts    = array('update' => 0, 'current' => 0, 'newer' => 0, 'unknown' => 0, 'error' => 0);
foreach ($installed as $dir => $mod) {
    $st = isset($rows[$dir]) ? $rows[$dir]['status'] : 'unknown';
    $counts[isset($counts[$st]) ? $st : 'unknown']++;
}
$backups = $isAdmin ? AuUpdater::listBackups($installed) : array();
// what "update all" would do: modules with an update and a download source
$updatable = array();
$anyCore   = false;
foreach ($installed as $dir => $mod) {
    if (isset($rows[$dir]) && $rows[$dir]['status'] === 'update' && AuUpdater::blockedReason($rows[$dir]) === '') {
        $updatable[] = $mod['name'];
        $anyCore = $anyCore || $rows[$dir]['source'] === 'core';
    }
}
// updates first, then problems, then the rest; alphabetical inside
$order = array('update' => 0, 'error' => 1, 'unknown' => 2, 'newer' => 3, 'current' => 4);
uksort($installed, function ($a, $b) use ($rows, $order) {
    $sa = isset($rows[$a]) ? $rows[$a]['status'] : 'unknown';
    $sb = isset($rows[$b]) ? $rows[$b]['status'] : 'unknown';
    $oa = isset($order[$sa]) ? $order[$sa] : 9;
    $ob = isset($order[$sb]) ? $order[$sb] : 9;
    return $oa === $ob ? strcasecmp($a, $b) : $oa - $ob;
});

$fmtTime = function ($ts) {
    if ($ts <= 0) {
        return '–';
    }
    $off = (defined('TIMEZONE') && is_numeric(TIMEZONE)) ? (int) TIMEZONE : 0;
    return gmdate('d.m.Y H:i', $ts + $off);
};
$ftan = $isAdmin ? $admin->getFTAN() : '';
// WBCE 1.6 has neither the cp-* classes nor the colour tokens of 1.7:
// the module brings a fallback with the same class names.
if (!$isWbce17 && class_exists('I')) {
    I::insertCssFile(WB_URL . '/modules/addon_updater/css/fallback16.css', 'HEAD BTM-', 'addon_updater_fallback16');
}
?>
<section class="cp-main addon_updater-tool">
<div class="cp-pane-inlay">
<div class="alertbox_info au-busy" id="au-busy" role="status" aria-live="polite" hidden>
    <span class="signal-icon"><span class="cp-spinner" aria-hidden="true"></span></span>
    <span class="au-busy-text"></span> <?= au_h($txt['BUSY_NOTE']) ?>
</div>
<?php
// Results of the last action (Post/Redirect/Get). WBCE 1.7 shows them as core
// toasts (au_flash_store); what is left here is shown as core alert boxes.
foreach ($flash['messages'] as $m): ?>
    <div class="alertbox_success" role="status"><span class="signal-icon"><i class="fa fa-check-circle" aria-hidden="true"></i></span> <?= au_h($m) ?></div>
<?php endforeach;
foreach ($flash['errors'] as $e): ?>
    <div class="alertbox_error" role="alert"><span class="signal-icon"><i class="fa fa-exclamation-triangle" aria-hidden="true"></i></span> <?= au_h($e) ?></div>
<?php endforeach;
if (!AuHttp::available()): ?>
    <div class="alertbox_error" role="alert"><span class="signal-icon"><i class="fa fa-exclamation-triangle" aria-hidden="true"></i></span> <?= au_h($txt['ERR_CURL']) ?></div>
<?php endif;
if ($lastCheck === 0): ?>
    <div class="alertbox_info"><span class="signal-icon"><i class="fa fa-info-circle" aria-hidden="true"></i></span> <?= au_h($txt['FIRST_RUN']) ?></div>
<?php endif ?>

<div class="cp-toolbar">
<?php if ($isAdmin): ?>
    <form method="post" data-busy="<?= au_h($txt['BUSY_CHECK']) ?>" action="<?= au_h($toolUrl) ?>" class="au-inline"><?= $ftan ?>
        <input type="hidden" name="action" value="check_now">
        <button type="submit" class="button toggler"><i class="fa fa-refresh" aria-hidden="true"></i> <?= au_h($txt['BTN_CHECK']) ?></button>
    </form>
    <form method="post" data-busy="<?= au_h($txt['BUSY_REMAP']) ?>" action="<?= au_h($toolUrl) ?>" class="au-inline"><?= $ftan ?>
        <input type="hidden" name="action" value="remap">
        <button type="submit" class="button toggler" aria-describedby="au-remap-hint"><i class="fa fa-random" aria-hidden="true"></i> <?= au_h($txt['BTN_REMAP']) ?></button>
        <span id="au-remap-hint" class="au-sr-only"><?= au_h($txt['BTN_REMAP_TITLE']) ?></span>
    </form>
<?php endif ?>
    <label class="au-filter"><input type="checkbox" id="au-only-updates"> <?= au_h($txt['ONLY_UPDATES']) ?></label>
<?php if ($isAdmin && count($updatable) > 1):
    $confirmAll = sprintf($txt['CONFIRM_ALL'], count($updatable)) . "\n\n– " . implode("\n– ", $updatable)
                . "\n\n" . $txt['CONFIRM_ALL_BACKUP']
                . (($anyCore && $isWbce17) ? "\n\n" . $txt['CONFIRM_CORE_DEV'] : '');
?>
    <form method="post" data-busy="<?= au_h($txt['BUSY_UPDATE_ALL']) ?>" action="<?= au_h($toolUrl) ?>" class="au-inline pull-right" data-confirm="<?= au_h($confirmAll) ?>"><?= $ftan ?>
        <input type="hidden" name="action" value="update_all">
        <button type="submit" class="button ico-save"><i class="fa fa-download" aria-hidden="true"></i> <?= au_h(sprintf($txt['BTN_UPDATE_ALL'], count($updatable))) ?></button>
    </form>
<?php endif ?>
</div>

<div class="cp-card">
    <div class="cp-card-head"><h2 class="au-card-title"><i class="fa fa-cubes" aria-hidden="true"></i> <?= au_h($txt['CARD_MODULES']) ?></h2></div>
    <div class="cp-card-body">
        <p class="au-sum au-pad">
            <span class="cp-badge cp-badge--stop"><?= (int) $counts['update'] ?> <?= au_h($txt[$counts['update'] === 1 ? 'SUM_update_one' : 'SUM_update']) ?></span>
            <span class="cp-badge cp-badge--live"><?= (int) $counts['current'] ?> <?= au_h($txt['SUM_current']) ?></span>
            <span class="cp-badge cp-badge--draft"><?= (int) $counts['newer'] ?> <?= au_h($txt['SUM_newer']) ?></span>
            <span class="cp-badge cp-badge--muted"><?= (int) $counts['unknown'] ?> <?= au_h($txt['SUM_unknown']) ?></span>
            <?php if ($counts['error']): ?><span class="cp-badge cp-badge--warn"><?= (int) $counts['error'] ?> <?= au_h($txt['SUM_error']) ?></span><?php endif ?>
            <span class="au-last"><?= au_h($txt['LAST_CHECK']) ?>: <strong><?= au_h($fmtTime($lastCheck)) ?></strong></span>
        </p>
        <div class="au-table-wrap">
        <table class="cp-table" id="au-table">
            <caption class="au-sr-only"><?= au_h($txt['TABLE_CAPTION']) ?></caption>
            <thead><tr>
                <th scope="col"><?= au_h($txt['COL_MODULE']) ?></th>
                <th scope="col" class="md-hide"><?= au_h($txt['COL_SOURCE']) ?></th>
                <th scope="col" class="sm-hide"><?= au_h($txt['COL_INSTALLED']) ?></th>
                <th scope="col" class="sm-hide"><?= au_h($txt['COL_LATEST']) ?></th>
                <th scope="col"><?= au_h($txt['COL_STATUS']) ?></th>
            </tr></thead>
            <tbody>
<?php
$badgeClass = array('update' => 'stop', 'current' => 'live', 'newer' => 'draft', 'unknown' => 'muted', 'error' => 'warn');
foreach ($installed as $dir => $mod):
    $r      = isset($rows[$dir]) ? $rows[$dir] : array();
    $status = isset($r['status']) ? $r['status'] : 'unknown';
    $source = isset($r['source']) ? $r['source'] : 'none';
    $info   = isset($r['info_url']) ? (string) $r['info_url'] : '';
    $why    = ($status === 'update') ? AuUpdater::blockedReason($r) : '';
    $canSet = $isAdmin && ($source === 'none' || $source === 'custom' || $status === 'error' || $why === 'UPD_INFO_ONLY');
?>
            <tr class="au-row<?= $status === 'update' ? ' au-row-update' : '' ?>">
                <td><strong><?= au_h($mod['name']) ?></strong><div class="au-dir"><?= au_h($dir) ?></div>
                    <div class="au-small-only au-ver"><?= au_h($mod['version']) ?><?php if (isset($r['latest']) && $r['latest'] !== '' && $r['latest'] !== $mod['version']): ?> → <?= au_h($r['latest']) ?><?php endif ?></div></td>
                <td class="md-hide">
                    <?= au_h(isset($txt['SRC_' . $source]) ? $txt['SRC_' . $source] : $source) ?>
                    <?php if ($info !== '' && preg_match('~^https://~', $info)): ?>
                        · <a href="<?= au_h($info) ?>" target="_blank" rel="noopener noreferrer"><?= au_h($txt['LINK_DETAILS']) ?><span class="au-sr-only"> <?= au_h($mod['name']) ?></span></a>
                    <?php endif ?>
                    <?php if (!empty($r['error'])): ?><div class="au-note-err"><?= au_h($r['error']) ?></div><?php endif ?>
                </td>
                <td class="au-ver sm-hide"><?= au_h($mod['version']) ?></td>
                <td class="au-ver sm-hide"><?= au_h(isset($r['latest']) && $r['latest'] !== '' ? $r['latest'] : '–') ?></td>
                <td>
                    <div class="au-stat">
                    <span class="cp-badge cp-badge--<?= $badgeClass[isset($badgeClass[$status]) ? $status : 'unknown'] ?>"><?= au_h(isset($txt['ST_' . $status]) ? $txt['ST_' . $status] : $status) ?></span>
                    <?php if ($status === 'update' && $isAdmin && $why === ''):
                        $confirm = sprintf($txt['CONFIRM_UPDATE'], $mod['name'], $mod['version'], $r['latest'])
                                 . "\n\n" . $txt['CONFIRM_BACKUP']
                                 . (($source === 'core' && $isWbce17) ? "\n\n" . $txt['CONFIRM_CORE_DEV'] : '');
                    ?>
                        <form method="post" data-busy="<?= au_h($txt['BUSY_UPDATE']) ?>" action="<?= au_h($toolUrl) ?>" class="au-inline" data-confirm="<?= au_h($confirm) ?>"><?= $ftan ?>
                            <input type="hidden" name="action" value="update">
                            <input type="hidden" name="directory" value="<?= au_h($dir) ?>">
                            <button type="submit" class="btn-inline <?= $isWbce17 ? 'green' : 'au-btn-go' ?>"><i class="fa fa-download" aria-hidden="true"></i> <?= au_h($txt['BTN_UPDATE']) ?><span class="au-sr-only"> <?= au_h($mod['name']) ?></span></button>
                        </form>
                    <?php elseif ($why !== ''): ?>
                        <span class="au-note"><?= au_h($txt[$why]) ?></span>
                    <?php endif ?>
                    <?php if ($canSet): ?>
                        <a href="<?= au_h($toolUrl . '&src=' . rawurlencode($dir)) ?>#au-source"><?= au_h($source === 'custom' ? $txt['LINK_EDIT_SOURCE'] : $txt['LINK_SET_SOURCE']) ?><span class="au-sr-only"> <?= au_h($mod['name']) ?></span></a>
                    <?php endif ?>
                    <?php if (!empty($r['error'])): ?><span class="au-note-err au-narrow-only"><?= au_h($r['error']) ?></span><?php endif ?>
                    </div>
                </td>
            </tr>
<?php endforeach ?>
            </tbody>
        </table>
        </div>
<?php if ($flash['output'] !== ''): ?>
        <details class="au-output"><summary><?= au_h($txt['OUTPUT_LABEL']) ?></summary><pre class="cp-code"><?= au_h($flash['output']) ?></pre></details>
<?php endif ?>
    </div>
</div>

<?php if ($isAdmin):
    $srcDir = (isset($_GET['src']) && isset($installed[(string) $_GET['src']])) ? (string) $_GET['src'] : '';
    $srcVal = ($srcDir !== '' && isset($rows[$srcDir]) && $rows[$srcDir]['source'] === 'custom') ? (string) $rows[$srcDir]['source_ref'] : '';
    $names  = array();
    foreach ($installed as $dir => $mod) {
        $names[$dir] = $mod['name'];
    }
    uasort($names, 'strcasecmp');
?>
<form method="post" data-busy="<?= au_h($txt['BUSY_SAVE']) ?>" action="<?= au_h($toolUrl) ?>" id="au-source"><?= $ftan ?>
<input type="hidden" name="action" value="save_source">
<div class="cp-card">
    <div class="cp-card-head"><h2 class="au-card-title"><i class="fa fa-link" aria-hidden="true"></i> <?= au_h($txt['CARD_SOURCE']) ?></h2></div>
    <div class="cp-card-body">
        <div class="cp-setting-row">
            <div class="cp-setting-name"><label for="au-src-dir"><?= au_h($txt['LBL_MODULE']) ?></label></div>
            <div class="cp-setting-value">
                <select name="directory" id="au-src-dir" class="au-select au-select">
                <?php foreach ($names as $dir => $name): ?>
                    <option value="<?= au_h($dir) ?>"<?= $dir === $srcDir ? ' selected' : '' ?>><?= au_h($name . ' (' . $dir . ')') ?></option>
                <?php endforeach ?>
                </select>
            </div>
        </div>
        <div class="cp-setting-row">
            <div class="cp-setting-name"><label for="au-src-url"><?= au_h($txt['LBL_URL']) ?></label></div>
            <div class="cp-setting-value">
                <input type="url" name="url" id="au-src-url" class="au-input-url au-input-url" maxlength="500" inputmode="url"
                       placeholder="https://…" value="<?= au_h($srcVal) ?>" aria-describedby="au-src-hint">
                <div class="cp-setting-hint" id="au-src-hint"><?= au_h($txt['HINT_URL']) ?></div>
            </div>
        </div>
    </div>
    <div class="cp-card-foot">
        <button type="submit" class="button ico-save pos-right"><i class="fa fa-floppy-o" aria-hidden="true"></i> <?= au_h($txt['BTN_SAVE']) ?></button>
    </div>
</div>
</form>
<?php endif ?>

<?php if ($isAdmin):
    $refSet  = (string) AuDb::meta('core_ref', '');
    $refAuto = AuChecker::coreRefAuto();
    $refConf = (defined('ADDON_UPDATER_CORE_REF') && ADDON_UPDATER_CORE_REF !== '') ? (string) ADDON_UPDATER_CORE_REF : '';
?>
<form method="post" data-busy="<?= au_h($txt['BUSY_CORE_REF']) ?>" action="<?= au_h($toolUrl) ?>" id="au-settings"><?= $ftan ?>
<input type="hidden" name="action" value="save_core_ref">
<div class="cp-card">
    <div class="cp-card-head"><h2 class="au-card-title"><i class="fa fa-cog" aria-hidden="true"></i> <?= au_h($txt['CARD_SETTINGS']) ?></h2></div>
    <div class="cp-card-body">
        <div class="cp-setting-row">
            <div class="cp-setting-name"><label for="au-core-ref"><?= au_h($txt['LBL_CORE_REF']) ?></label></div>
            <div class="cp-setting-value">
                <input type="text" name="core_ref" id="au-core-ref" class="au-input-url au-input-url" maxlength="100"
                       autocomplete="off" spellcheck="false" placeholder="<?= au_h($refConf !== '' ? $refConf : $refAuto) ?>"
                       value="<?= au_h($refSet) ?>" aria-describedby="au-core-ref-hint">
                <div class="cp-setting-hint" id="au-core-ref-hint"><?= au_h(sprintf($txt['HINT_CORE_REF'], $refAuto)) ?>
                    <?= au_h(sprintf($txt['HINT_CORE_REF_NOW'], AuChecker::coreRef())) ?><?php if ($refConf !== '' && $refSet === ''): ?>
                    <?= au_h(sprintf($txt['HINT_CORE_REF_CONF'], $refConf)) ?><?php endif ?></div>
            </div>
        </div>
    </div>
    <div class="cp-card-foot">
        <button type="submit" class="button ico-save pos-right"><i class="fa fa-floppy-o" aria-hidden="true"></i> <?= au_h($txt['BTN_SAVE']) ?></button>
    </div>
</div>
</form>
<?php endif ?>

<?php if ($backups):
    $names = array();
    foreach ($installed as $dir => $mod) {
        $names[$dir] = $mod['name'];
    }
?>
<div class="cp-card" id="au-backups">
    <div class="cp-card-head"><h2 class="au-card-title"><i class="fa fa-history" aria-hidden="true"></i> <?= au_h($txt['CARD_BACKUPS']) ?></h2></div>
    <div class="cp-card-body">
        <p class="au-pad au-note"><?= au_h($txt['BACKUPS_NOTE']) ?></p>
        <div class="au-table-wrap">
        <table class="cp-table">
            <caption class="au-sr-only"><?= au_h($txt['CARD_BACKUPS']) ?></caption>
            <thead><tr>
                <th scope="col"><?= au_h($txt['COL_MODULE']) ?></th>
                <th scope="col"><?= au_h($txt['COL_VERSION']) ?></th>
                <th scope="col" class="sm-hide"><?= au_h($txt['COL_DATE']) ?></th>
                <th scope="col"><span class="au-sr-only"><?= au_h($txt['COL_ACTIONS']) ?></span></th>
            </tr></thead>
            <tbody>
<?php foreach ($backups as $bk):
    $bName   = isset($names[$bk['dir']]) ? $names[$bk['dir']] : $bk['dir'];
    $confirm = sprintf($txt['CONFIRM_RESTORE'], $bName, $bk['version'], $installed[$bk['dir']]['version'])
             . "\n\n" . $txt['CONFIRM_RESTORE_NOTE'];
?>
            <tr>
                <td><strong><?= au_h($bName) ?></strong><div class="au-dir"><?= au_h($bk['dir']) ?></div>
                    <div class="au-small-only"><?= au_h($fmtTime($bk['time'])) ?></div></td>
                <td class="au-ver"><?= au_h($bk['version']) ?></td>
                <td class="sm-hide au-ver"><?= au_h($fmtTime($bk['time'])) ?></td>
                <td>
                    <form method="post" data-busy="<?= au_h($txt['BUSY_RESTORE']) ?>" action="<?= au_h($toolUrl) ?>" class="au-inline" data-confirm="<?= au_h($confirm) ?>"><?= $ftan ?>
                        <input type="hidden" name="action" value="restore">
                        <input type="hidden" name="backup" value="<?= au_h($bk['file']) ?>">
                        <button type="submit" class="button toggler"><i class="fa fa-undo" aria-hidden="true"></i> <?= au_h($txt['BTN_RESTORE']) ?><span class="au-sr-only"> <?= au_h($bName . ' ' . $bk['version']) ?></span></button>
                    </form>
                </td>
            </tr>
<?php endforeach ?>
            </tbody>
        </table>
        </div>
    </div>
</div>
<?php endif ?>

<p class="au-foot-note"><?= au_h($txt['NOTE']) ?></p>
</div>
</section>
