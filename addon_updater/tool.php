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

            case 'update':
                // Runs in global scope on purpose: the module's upgrade.php
                // (WBCE 1.6 path) expects $database, $admin … as globals.
                // Variables get an $au_ prefix so upgrade.php cannot clobber them.
                $au_dir       = isset($_POST['directory']) ? (string) $_POST['directory'] : '';
                $au_installed = AuDb::installedModules();
                $au_rows      = AuDb::all();
                $au_row       = isset($au_rows[$au_dir]) ? $au_rows[$au_dir] : null;
                if (!isset($au_installed[$au_dir]) || $au_row === null) {
                    $errors[] = $txt['ERR_UNKNOWN_MODULE'];
                    break;
                }
                if (($au_why = AuUpdater::blockedReason($au_row)) !== '') {
                    $errors[] = $au_dir . ': ' . $txt[$au_why];
                    break;
                }
                if ((int) AuDb::meta('updating', 0) > time() - 600) {
                    $errors[] = $txt['ERR_BUSY'];
                    break;
                }
                AuDb::setMeta('updating', time());
                if (function_exists('set_time_limit')) {
                    @set_time_limit(300);
                }
                $au_from = $au_installed[$au_dir]['version'];

                $au_prep = AuUpdater::prepare($au_dir, $au_row, $au_from);
                if (isset($au_prep['error'])) {
                    AuDb::setMeta('updating', 0);
                    $errors[] = sprintf($txt['ERR_UPDATE'], $au_dir, $au_prep['error']);
                    break;
                }
                $au_backup = AuUpdater::backup($au_dir, $au_from);
                if (isset($au_backup['error'])) {
                    @unlink($au_prep['package']);
                    AuDb::setMeta('updating', 0);
                    $errors[] = sprintf($txt['ERR_UPDATE'], $au_dir, $au_backup['error']);
                    break;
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
                        $au_ok = true;
                    }
                }
                @unlink($au_prep['package']);
                AuDb::setMeta('updating', 0);

                $txt = au_lang();   // in case upgrade.php used the same names
                if ($au_ok) {
                    $messages[] = sprintf($txt['MSG_UPDATED'], $au_dir, $au_from, $au_prep['to']);
                }
                $messages[] = sprintf($txt['MSG_BACKUP'], $au_backupRel);
                $au_checker = new AuChecker();
                $au_checker->runOne($au_dir);
                $updateOutput = trim(strip_tags($au_output));
                break;
        }
    }
}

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
?>
<style>
.au-wrap{font-size:14px}
.au-bar{display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin:0 0 14px}
.au-bar form{margin:0}
.au-sum{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 12px}
.au-pill{display:inline-block;padding:2px 10px;border-radius:12px;font-size:12px;font-weight:600;background:#eceff1;color:#37474f;white-space:nowrap}
.au-pill.update{background:#b3261e;color:#fff}.au-pill.current{background:#2e7d32;color:#fff}
.au-pill.newer{background:#1565c0;color:#fff}.au-pill.error{background:#ef6c00;color:#fff}
.au-msg{padding:8px 12px;margin:0 0 10px;border-radius:4px;background:#e8f5e9;border-left:4px solid #2e7d32}
.au-err{padding:8px 12px;margin:0 0 10px;border-radius:4px;background:#fff3e0;border-left:4px solid #ef6c00}
table.au-table{width:100%;border-collapse:collapse}
table.au-table th,table.au-table td{padding:7px 8px;border-bottom:1px solid #e0e0e0;text-align:left;vertical-align:top}
table.au-table th{background:#f5f5f5;font-weight:600}
table.au-table tr.st-update td{background:#fdecea}
.au-dir{color:#757575;font-size:12px}
.au-src{font-size:12px;color:#555}
.au-errtxt{font-size:12px;color:#b3261e}
.au-url{display:flex;gap:6px;margin-top:4px}.au-url input[type=text]{flex:1;min-width:180px}
.au-note{font-size:12px;color:#666;margin-top:14px;line-height:1.5}
.au-stat{display:flex;flex-direction:column;align-items:flex-start}.au-upd{margin-top:6px}.au-upd button{font-weight:600}
.au-hint{font-size:11px;color:#757575;margin-top:4px;max-width:180px}
.au-scroll{overflow-x:auto}
@media (max-width:700px){
 table.au-table thead{display:none}
 table.au-table,table.au-table tbody,table.au-table tr,table.au-table td{display:block;width:auto}
 table.au-table tr{border:1px solid #e0e0e0;border-radius:6px;margin:0 0 10px;padding:6px 10px}
 table.au-table td{border:0;padding:3px 0}
 table.au-table td[data-label]{display:flex;gap:10px;align-items:flex-start}
 table.au-table td[data-label]::before{content:attr(data-label);flex:0 0 92px;color:#757575;font-size:12px;padding-top:2px}
 table.au-table td.au-c-mod{font-weight:600;padding-bottom:6px}
 .au-url{flex-wrap:wrap}
}
.au-out{margin:0 0 10px}.au-out pre{white-space:pre-wrap;max-height:240px;overflow:auto;background:#f5f5f5;padding:8px;font-size:12px}
</style>
<div class="au-wrap">
<?php foreach ($messages as $m): ?><div class="au-msg"><?= au_h($m) ?></div><?php endforeach ?>
<?php foreach ($errors as $e): ?><div class="au-err"><?= au_h($e) ?></div><?php endforeach ?>
<?php if ($updateOutput !== ''): ?><details class="au-out"><summary><?= au_h($txt['OUTPUT_LABEL']) ?></summary><pre><?= au_h($updateOutput) ?></pre></details><?php endif ?>
<?php if (!AuHttp::available()): ?><div class="au-err"><?= au_h($txt['ERR_CURL']) ?></div><?php endif ?>

<div class="au-bar">
    <span><?= au_h($txt['LAST_CHECK']) ?>: <strong><?= au_h($fmtTime($lastCheck)) ?></strong></span>
    <?php if ($isAdmin): ?>
    <form method="post" action="<?= au_h($toolUrl) ?>"><?= $ftan ?>
        <input type="hidden" name="action" value="check_now">
        <button type="submit" class="button"><?= au_h($txt['BTN_CHECK']) ?></button>
    </form>
    <form method="post" action="<?= au_h($toolUrl) ?>"><?= $ftan ?>
        <input type="hidden" name="action" value="remap">
        <button type="submit" class="button" title="<?= au_h($txt['BTN_REMAP_TITLE']) ?>"><?= au_h($txt['BTN_REMAP']) ?></button>
    </form>
    <?php endif ?>
    <label><input type="checkbox" id="au-only-updates"> <?= au_h($txt['ONLY_UPDATES']) ?></label>
</div>

<div class="au-sum">
    <span class="au-pill update"><?= (int) $counts['update'] ?> <?= au_h($txt['SUM_update']) ?></span>
    <span class="au-pill current"><?= (int) $counts['current'] ?> <?= au_h($txt['SUM_current']) ?></span>
    <span class="au-pill newer"><?= (int) $counts['newer'] ?> <?= au_h($txt['SUM_newer']) ?></span>
    <span class="au-pill"><?= (int) $counts['unknown'] ?> <?= au_h($txt['SUM_unknown']) ?></span>
    <?php if ($counts['error']): ?><span class="au-pill error"><?= (int) $counts['error'] ?> <?= au_h($txt['SUM_error']) ?></span><?php endif ?>
</div>

<?php if ($lastCheck === 0): ?>
<div class="au-msg"><?= au_h($txt['FIRST_RUN']) ?></div>
<?php endif ?>

<div class="au-scroll"><table class="au-table" id="au-table">
<thead><tr>
    <th><?= au_h($txt['COL_MODULE']) ?></th>
    <th><?= au_h($txt['COL_INSTALLED']) ?></th>
    <th><?= au_h($txt['COL_LATEST']) ?></th>
    <th><?= au_h($txt['COL_STATUS']) ?></th>
    <th><?= au_h($txt['COL_SOURCE']) ?></th>
</tr></thead>
<tbody>
<?php foreach ($installed as $dir => $mod):
    $r      = isset($rows[$dir]) ? $rows[$dir] : array();
    $status = isset($r['status']) ? $r['status'] : 'unknown';
    $source = isset($r['source']) ? $r['source'] : 'none';
    $info   = isset($r['info_url']) ? (string) $r['info_url'] : '';
?>
<tr class="st-<?= au_h($status) ?>">
    <td class="au-c-mod"><?= au_h($mod['name']) ?><br><span class="au-dir"><?= au_h($dir) ?></span></td>
    <td data-label="<?= au_h($txt['COL_INSTALLED']) ?>"><?= au_h($mod['version']) ?></td>
    <td data-label="<?= au_h($txt['COL_LATEST']) ?>"><?= au_h(isset($r['latest']) && $r['latest'] !== '' ? $r['latest'] : '–') ?></td>
    <td data-label="<?= au_h($txt['COL_STATUS']) ?>"><div class="au-stat"><span class="au-pill <?= au_h($status) ?>"><?= au_h(isset($txt['ST_' . $status]) ? $txt['ST_' . $status] : $status) ?></span>
    <?php if ($status === 'update' && $isAdmin):
        $why = AuUpdater::blockedReason($r);
        if ($why === ''):
            $confirm = sprintf($txt['CONFIRM_UPDATE'], $mod['name'], $mod['version'], $r['latest'])
                     . "\n\n" . $txt['CONFIRM_BACKUP']
                     . (($source === 'core' && $isWbce17) ? "\n\n" . $txt['CONFIRM_CORE_DEV'] : '');
    ?>
        <form method="post" action="<?= au_h($toolUrl) ?>" class="au-upd" onsubmit="return confirm(<?= au_h(json_encode($confirm)) ?>);"><?= $ftan ?>
            <input type="hidden" name="action" value="update">
            <input type="hidden" name="directory" value="<?= au_h($dir) ?>">
            <button type="submit" class="button"><?= au_h($txt['BTN_UPDATE']) ?></button>
        </form>
        <?php else: ?>
        <div class="au-hint"><?= au_h($txt[$why]) ?></div>
        <?php endif ?>
    <?php endif ?>
    </div></td>
    <td class="au-src" data-label="<?= au_h($txt['COL_SOURCE']) ?>"><div>
        <?= au_h(isset($txt['SRC_' . $source]) ? $txt['SRC_' . $source] : $source) ?>
        <?php if ($info !== '' && preg_match('~^https://~', $info)): ?>
            · <a href="<?= au_h($info) ?>" target="_blank" rel="noopener noreferrer"><?= au_h($txt['LINK_DETAILS']) ?></a>
        <?php endif ?>
        <?php if (!empty($r['error'])): ?><div class="au-errtxt"><?= au_h($r['error']) ?></div><?php endif ?>
        <?php if ($isAdmin && ($source === 'none' || $source === 'custom' || $status === 'error')): ?>
        <form method="post" action="<?= au_h($toolUrl) ?>" class="au-url"><?= $ftan ?>
            <input type="hidden" name="action" value="save_source">
            <input type="hidden" name="directory" value="<?= au_h($dir) ?>">
            <input type="text" name="url" maxlength="500" placeholder="<?= au_h($txt['URL_PLACEHOLDER']) ?>"
                   value="<?= au_h($source === 'custom' ? (isset($r['source_ref']) ? $r['source_ref'] : '') : '') ?>">
            <button type="submit" class="button"><?= au_h($txt['BTN_SAVE']) ?></button>
        </form>
        <?php endif ?>
    </div></td>
</tr>
<?php endforeach ?>
</tbody>
</table></div>

<div class="au-note"><?= au_h($txt['NOTE']) ?></div>
</div>
<script>
(function () {
    var cb = document.getElementById('au-only-updates');
    if (!cb) return;
    cb.addEventListener('change', function () {
        var rows = document.querySelectorAll('#au-table tbody tr');
        for (var i = 0; i < rows.length; i++) {
            rows[i].style.display = (cb.checked && !rows[i].classList.contains('st-update')) ? 'none' : '';
        }
    });
})();
</script>
