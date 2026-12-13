<?php
/**
 * Addon Updater — fetch, check, back up and install a newer module version.
 *
 *   prepare()  download the source, cut out the module folder, write a clean
 *              package (files at the archive root) and check it: same
 *              directory, really newer, platform fits
 *   backup()   current module folder as ZIP in var/addon_updater/backups/
 *   install17  WBCE 1.7: hand the package to the core AddonService
 *              (CodeVet scan, precheck, copy, DB, upgrade.php)
 *   stage16 / copy16
 *              WBCE 1.6: same steps as admin/modules/install.php; the
 *              upgrade.php of the module is then required by tool.php in
 *              global scope (module scripts expect globals like $database)
 */
defined('WB_PATH') or die('No direct access');

class AuUpdater
{
    const DL_LIMIT     = 157286400; // 150 MB
    const CORE_CACHE   = 3600;      // reuse the downloaded WBCE repository for an hour
    const KEEP_BACKUPS = 3;

    public static function workDir()
    {
        $dir = WB_PATH . '/temp/addon_updater';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        if (!is_file($dir . '/index.php')) {
            @file_put_contents($dir . '/index.php', "<?php\nheader('Location: ../../index.php');\n");
        }
        return $dir;
    }

    public static function backupDir()
    {
        $dir = WB_PATH . '/var/addon_updater/backups';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        foreach (array(WB_PATH . '/var/addon_updater', $dir) as $d) {
            if (!is_file($d . '/.htaccess')) {
                @file_put_contents($d . '/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
            }
            if (!is_file($d . '/index.php')) {
                @file_put_contents($d . '/index.php', "<?php\nheader('Location: ../../index.php');\n");
            }
        }
        return $dir;
    }

    public static function isWbce17()
    {
        $v = defined('WBCE_VERSION') ? WBCE_VERSION : (defined('NEW_WBCE_VERSION') ? NEW_WBCE_VERSION : '1.6');
        return version_compare(AuChecker::normVersion($v), '1.7', '>=');
    }

    /** Can this row be updated from its source? '' = yes, else the reason (language key). */
    public static function blockedReason(array $row)
    {
        if (empty($row['source']) || $row['source'] === 'none') {
            return 'UPD_NO_SOURCE';
        }
        if ($row['source'] === 'custom') {
            $url = (string) $row['source_ref'];
            if (!preg_match('~\.zip(\?.*)?$~i', $url) && !preg_match('~^https://github\.com/[^/]+/[^/]+/?$~i', $url)
                && AuChecker::githubInfoLink($url) === null) {
                return 'UPD_INFO_ONLY';
            }
        }
        return '';
    }

    // ── prepare ──────────────────────────────────────────────────────────

    /**
     * @return array either ['error' => text] or
     *               ['package' => zip, 'info' => [...], 'from' => ver, 'to' => ver]
     */
    public static function prepare($dir, array $row, $installedVersion)
    {
        $src = self::download($dir, $row);
        if (isset($src['error'])) {
            return $src;
        }
        $pkg = self::buildPackage($src['zip'], $dir, $src['prefix']);
        if (!empty($src['temporary'])) {
            @unlink($src['zip']);
        }
        if (isset($pkg['error'])) {
            return $pkg;
        }
        $info = $pkg['info'];

        $err = '';
        if (empty($info['module_version'])) {
            $err = 'no $module_version in the downloaded info.php';
        } elseif (version_compare(AuChecker::normVersion($info['module_version']), AuChecker::normVersion($installedVersion), '<=')) {
            $err = 'downloaded version ' . $info['module_version'] . ' is not newer than ' . $installedVersion;
        } elseif (!self::platformFits(isset($info['module_platform']) ? $info['module_platform'] : '')) {
            $err = 'module needs WBCE ' . $info['module_platform'] . ', running ' . (defined('WBCE_VERSION') ? WBCE_VERSION : '?');
        }
        if ($err !== '') {
            @unlink($pkg['package']);
            return array('error' => $err);
        }
        return array('package' => $pkg['package'], 'info' => $info, 'from' => $installedVersion, 'to' => $info['module_version']);
    }

    /**
     * WBCE versions are 1.x. A platform of 2.x or more is a WebsiteBaker
     * version from old modules (2.8 …) — not comparable, so not blocking.
     */
    private static function platformFits($platform)
    {
        $p = AuChecker::normVersion($platform);
        if ($p === '' || !preg_match('~^1\.\d~', $p)) {
            return true;
        }
        $running = AuChecker::normVersion(defined('WBCE_VERSION') ? WBCE_VERSION : (defined('NEW_WBCE_VERSION') ? NEW_WBCE_VERSION : '0'));
        // compare major.minor only: '1.7.0' runs on 1.7.x, also on DEV builds
        $pm = implode('.', array_slice(explode('.', $p), 0, 2));
        $rm = implode('.', array_slice(explode('.', $running), 0, 2));
        return version_compare($pm, $rm, '<=');
    }

    /** @return array ['zip' => path, 'prefix' => ?string, 'temporary' => bool] or ['error' => text] */
    private static function download($dir, array $row)
    {
        $source = (string) $row['source'];
        $ref    = (string) $row['source_ref'];

        if ($source === 'core') {
            $branch = AuChecker::coreRef();
            $cache  = self::workDir() . '/core_' . preg_replace('~[^A-Za-z0-9._-]~', '_', $branch) . '.zip';
            if (!is_file($cache) || filemtime($cache) < time() - self::CORE_CACHE) {
                $r = AuHttp::get('https://codeload.github.com/' . AuChecker::CORE_REPO . '/zip/refs/heads/' . rawurlencode($branch),
                    self::DL_LIMIT, $cache . '.part', array(), 180);
                if ($r['error'] !== '') {
                    @unlink($cache . '.part');
                    return array('error' => 'GitHub: ' . $r['error']);
                }
                @rename($cache . '.part', $cache);
            }
            // folder inside the archive: <Repo>-<branch>/wbce/modules/<dir>/
            return array('zip' => $cache, 'prefix' => '*/wbce/modules/' . $dir . '/', 'temporary' => false);
        }

        if ($source === 'aor') {
            $page = AuHttp::get('https://addons.wbce.org/pages/addons.php?do=item&item=' . (int) $ref, 2097152);
            if ($page['error'] !== '') {
                return array('error' => 'AOR: ' . $page['error']);
            }
            if (!preg_match('~href="([^"]*download\.php\?[^"]*)"[^>]*>\s*Download\s+[A-Za-z0-9_.\-]+\.zip~i', $page['body'], $m)) {
                return array('error' => 'AOR: no ZIP file on the item page');
            }
            $url = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
            if (strpos($url, 'http') !== 0) {
                $url = AuChecker::AOR_BASE . '/' . ltrim($url, '/');
            }
            if (strpos($url, AuChecker::AOR_BASE . '/') !== 0) {
                return array('error' => 'AOR: download link points to another site');
            }
            return self::fetchZip($url);
        }

        if ($source === 'custom') {
            if (preg_match('~^https://github\.com/([A-Za-z0-9_.\-]+)/([A-Za-z0-9_.\-]+?)(?:\.git)?/?$~', $ref, $gm)) {
                list($rel) = AuHttp::getJson('https://api.github.com/repos/' . $gm[1] . '/' . $gm[2] . '/releases/latest');
                if ($rel !== null && !empty($rel['tag_name'])) {
                    // a ZIP attached to the release is usually the ready module package
                    if (!empty($rel['assets']) && is_array($rel['assets'])) {
                        foreach ($rel['assets'] as $a) {
                            if (!empty($a['browser_download_url']) && preg_match('~\.zip$~i', (string) $a['name'])) {
                                return self::fetchZip($a['browser_download_url']);
                            }
                        }
                    }
                    return self::fetchZip('https://codeload.github.com/' . $gm[1] . '/' . $gm[2] . '/zip/refs/tags/' . rawurlencode($rel['tag_name']));
                }
                return self::fetchZip('https://github.com/' . $gm[1] . '/' . $gm[2] . '/archive/HEAD.zip');
            }
            if (preg_match('~\.zip(\?.*)?$~i', $ref)) {
                return self::fetchZip($ref);
            }
            if (($gh = AuChecker::githubInfoLink($ref)) !== null) {
                // ZIP of the branch/tag; the module is the folder that holds the linked info.php
                $src = self::fetchZip('https://codeload.github.com/' . $gh['owner'] . '/' . $gh['repo'] . '/zip/' . rawurlencode($gh['ref']));
                if (!isset($src['error'])) {
                    $src['prefix'] = '*/' . ($gh['folder'] === '' ? '' : $gh['folder'] . '/');
                }
                return $src;
            }
            return array('error' => 'this address only tells the version, it offers no download');
        }

        return array('error' => 'no source');
    }

    private static function fetchZip($url)
    {
        $tmp = self::workDir() . '/dl_' . bin2hex(random_bytes(6)) . '.zip';
        $r = AuHttp::get($url, self::DL_LIMIT, $tmp, array(), 180);
        if ($r['error'] !== '') {
            @unlink($tmp);
            return array('error' => 'download: ' . $r['error']);
        }
        return array('zip' => $tmp, 'prefix' => null, 'temporary' => true);
    }

    // ── package ──────────────────────────────────────────────────────────

    /** Entry name usable as a relative path? (no zip slip) */
    private static function safeName($name)
    {
        $name = str_replace('\\', '/', (string) $name);
        if ($name === '' || $name[0] === '/' || strpos($name, ':') !== false || strpos($name, "\0") !== false) {
            return false;
        }
        foreach (explode('/', $name) as $part) {
            if ($part === '..') {
                return false;
            }
        }
        return true;
    }

    /**
     * Cut the module folder out of $zipFile into a new ZIP with the files at
     * its root. $prefix: folder of the module inside the archive ('*' = any
     * first folder); null = find the info.php that names $dir.
     */
    private static function buildPackage($zipFile, $dir, $prefix)
    {
        if (!class_exists('ZipArchive')) {
            return array('error' => 'PHP extension zip missing');
        }
        $zip = new ZipArchive();
        if ($zip->open($zipFile) !== true) {
            return array('error' => 'downloaded file is not a ZIP archive');
        }

        $root = null;
        $best = 99;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (basename($name) !== 'info.php' || !self::safeName($name)) {
                continue;
            }
            $folder = (dirname($name) === '.') ? '' : dirname($name) . '/';
            if ($prefix !== null) {
                $re = '~^' . str_replace('\*', '[^/]+', preg_quote($prefix, '~')) . '$~';
                if (!preg_match($re, $folder)) {
                    continue;
                }
            }
            $depth = substr_count($folder, '/');
            if ($depth >= $best) {
                continue;
            }
            $info = AuInfo::parse((string) $zip->getFromIndex($i, 524288));
            if (!empty($info['module_directory']) && $info['module_directory'] === $dir) {
                $root = $folder;
                $best = $depth;
            }
        }
        if ($root === null) {
            $zip->close();
            return array('error' => 'no info.php for module "' . $dir . '" in the download');
        }

        $out = self::workDir() . '/pkg_' . preg_replace('~[^A-Za-z0-9_-]~', '_', $dir) . '_' . bin2hex(random_bytes(4)) . '.zip';
        $pkg = new ZipArchive();
        if ($pkg->open($out, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            $zip->close();
            return array('error' => 'cannot write package');
        }
        $count = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if ($root !== '' && strpos($name, $root) !== 0) {
                continue;
            }
            $rel = substr($name, strlen($root));
            if ($rel === '' || substr($rel, -1) === '/') {
                continue;
            }
            if (!self::safeName($rel)) {
                $zip->close();
                $pkg->close();
                @unlink($out);
                return array('error' => 'unsafe path in archive: ' . $rel);
            }
            $data = $zip->getFromIndex($i);
            if ($data === false) {
                continue;
            }
            $pkg->addFromString($rel, $data);
            $count++;
        }
        $zip->close();
        $pkg->close();
        if ($count === 0) {
            @unlink($out);
            return array('error' => 'module folder in the download is empty');
        }
        return array('package' => $out, 'info' => AuInfo::fromZip($out));
    }

    // ── backup ───────────────────────────────────────────────────────────

    /** @return array ['file' => path] or ['error' => text] */
    public static function backup($dir, $version)
    {
        $src = WB_PATH . '/modules/' . $dir;
        if (!is_dir($src)) {
            return array('error' => 'module folder not found');
        }
        $bdir = self::backupDir();
        $file = $bdir . '/' . $dir . '-' . preg_replace('~[^A-Za-z0-9._-]~', '_', $version) . '-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            return array('error' => 'cannot create backup');
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile()) {
                $zip->addFile($f->getPathname(), substr($f->getPathname(), strlen($src) + 1));
            }
        }
        if (!$zip->close() || !is_file($file)) {
            return array('error' => 'cannot write backup');
        }
        // keep only the newest backups of this module
        $all = glob($bdir . '/' . $dir . '-*.zip') ?: array();
        usort($all, function ($a, $b) { return filemtime($b) - filemtime($a); });
        foreach (array_slice($all, self::KEEP_BACKUPS) as $old) {
            @unlink($old);
        }
        return array('file' => $file);
    }

    /** Extract a (backup or package) ZIP over a folder, zip-slip safe. */
    public static function extractTo($zipFile, $target)
    {
        $zip = new ZipArchive();
        if ($zip->open($zipFile) !== true) {
            return false;
        }
        $ok = true;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (substr($name, -1) === '/') {
                continue;
            }
            if (!self::safeName($name)) {
                $ok = false;
                continue;
            }
            $dest = $target . '/' . $name;
            if (!is_dir(dirname($dest)) && !@mkdir(dirname($dest), 0755, true)) {
                $ok = false;
                continue;
            }
            $data = $zip->getFromIndex($i);
            if ($data === false || @file_put_contents($dest, $data) === false) {
                $ok = false;
            }
        }
        $zip->close();
        return $ok;
    }

    public static function invalidateOpcache($folder)
    {
        if (!function_exists('opcache_invalidate') || !is_dir($folder)) {
            return;
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile() && substr($f->getFilename(), -4) === '.php') {
                @opcache_invalidate($f->getPathname(), true);
            }
        }
    }

    // ── install: WBCE 1.7 ────────────────────────────────────────────────

    /** @return array ['ok' => bool, 'messages' => string[], 'output' => string] */
    public static function install17($package, $dir)
    {
        global $SIGNAL;
        $out = array('ok' => false, 'messages' => array(), 'output' => '');
        $service = new AddonService();
        $signals = $service->stageFromZip($package, true);
        $staged  = null;
        foreach ($signals as $s) {
            if ($s['signal'] === 'ADDON_STAGED') {
                $staged = $s['label'];
            } elseif (!$service->isOkSignal($s['signal']) || $s['signal'] === 'ADDON_SECURITY_WARNING') {
                $out['messages'][] = self::signalText($s);
            }
        }
        if ($staged === null || $service->hasError()) {
            return $out;
        }
        if ($staged !== $dir) {
            $out['messages'][] = 'staged folder "' . $staged . '" does not match "' . $dir . '"';
            return $out;
        }
        $ok = true;
        foreach ($service->installFromStaged($staged, 'module') as $s) {
            if (!empty($s['raw'])) {
                $out['output'] .= $s['raw'];
            }
            if (!$service->isOkSignal($s['signal'])) {
                $ok = false;
                $out['messages'][] = self::signalText($s);
            } elseif ($s['signal'] === 'ADDON_ALREADY_CURRENT') {
                $ok = false;
                $out['messages'][] = self::signalText($s);
            }
        }
        $out['ok'] = $ok && !$service->hasError();
        return $out;
    }

    private static function signalText(array $s)
    {
        global $SIGNAL;
        if (isset($SIGNAL[$s['signal']])) {
            return @sprintf($SIGNAL[$s['signal']], 'module', $s['label']);
        }
        return $s['signal'] . ': ' . $s['label'];
    }

    // ── install: WBCE 1.6 ────────────────────────────────────────────────

    /**
     * Extract into temp/unzip (where the 1.6 precheck looks), run the precheck.
     * On a failed precheck WBCE 1.6 prints its own error page and stops —
     * nothing has been copied at that point.
     */
    public static function stage16($package)
    {
        $stage = WB_PATH . '/temp/unzip';
        if (function_exists('rm_full_dir')) {
            rm_full_dir($stage);
        }
        @mkdir($stage, 0755, true);
        if (!self::extractTo($package, $stage) || !is_file($stage . '/info.php')) {
            return array('error' => 'cannot extract package');
        }
        if (!function_exists('preCheckAddon') && is_file(WB_PATH . '/framework/addon.precheck.inc.php')) {
            require_once WB_PATH . '/framework/addon.precheck.inc.php';
        }
        if (function_exists('preCheckAddon')) {
            preCheckAddon($package);
        }
        return array('stage' => $stage);
    }

    /** Copy the package over the module folder; restore the backup if that fails. */
    public static function copy16($package, $dir, $backupFile)
    {
        $target = WB_PATH . '/modules/' . $dir;
        if (!is_writable($target)) {
            return 'module folder not writable';
        }
        if (!self::extractTo($package, $target)) {
            self::extractTo($backupFile, $target);
            return 'copying failed, previous version restored from backup';
        }
        if (function_exists('change_mode')) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($target, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->isFile()) {
                    @change_mode($f->getPathname());
                }
            }
        }
        self::invalidateOpcache($target);
        return '';
    }

    public static function cleanup16()
    {
        if (function_exists('rm_full_dir')) {
            rm_full_dir(WB_PATH . '/temp/unzip');
        }
    }
}
