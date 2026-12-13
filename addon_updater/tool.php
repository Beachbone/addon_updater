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
$messages = array();
$errors   = array();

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
        }
    }
}

// ── data for the page ───────────────────────────────────────────────────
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
</style>
<div class="au-wrap">
<?php foreach ($messages as $m): ?><div class="au-msg"><?= au_h($m) ?></div><?php endforeach ?>
<?php foreach ($errors as $e): ?><div class="au-err"><?= au_h($e) ?></div><?php endforeach ?>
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
    <span class="au-pill update"><?= (int) $counts['update'] ?> <?= au_h($txt['ST_update']) ?></span>
    <span class="au-pill current"><?= (int) $counts['current'] ?> <?= au_h($txt['ST_current']) ?></span>
    <span class="au-pill newer"><?= (int) $counts['newer'] ?> <?= au_h($txt['ST_newer']) ?></span>
    <span class="au-pill"><?= (int) $counts['unknown'] ?> <?= au_h($txt['ST_unknown']) ?></span>
    <?php if ($counts['error']): ?><span class="au-pill error"><?= (int) $counts['error'] ?> <?= au_h($txt['ST_error']) ?></span><?php endif ?>
</div>

<?php if ($lastCheck === 0): ?>
<div class="au-msg"><?= au_h($txt['FIRST_RUN']) ?></div>
<?php endif ?>

<table class="au-table" id="au-table">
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
    <td><?= au_h($mod['name']) ?><br><span class="au-dir"><?= au_h($dir) ?></span></td>
    <td><?= au_h($mod['version']) ?></td>
    <td><?= au_h(isset($r['latest']) && $r['latest'] !== '' ? $r['latest'] : '–') ?></td>
    <td><span class="au-pill <?= au_h($status) ?>"><?= au_h(isset($txt['ST_' . $status]) ? $txt['ST_' . $status] : $status) ?></span></td>
    <td class="au-src">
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
    </td>
</tr>
<?php endforeach ?>
</tbody>
</table>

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
