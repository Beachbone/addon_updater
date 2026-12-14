<?php
/**
 * Addon Updater — finds the latest version of every installed module.
 *
 * Order of sources per module:
 *   1. custom   an address the administrator entered (info.php, GitHub repo, ZIP)
 *   2. core     the module ships with WBCE: info.php in the WBCE repository on
 *               GitHub (branch of the running WBCE line)
 *   3. aor      WBCE Add-On Repository. The AOR shows no directory names, so a
 *               module is matched once by name and confirmed by the ZIP file
 *               name on its item page; only if that is unclear the ZIP is
 *               downloaded and its info.php read. Only installed modules are
 *               matched. The match is stored; later checks need just the
 *               overview page.
 */
defined('WB_PATH') or die('No direct access');

class AuChecker
{
    const AOR_BASE     = 'https://addons.wbce.org';
    const AOR_OVERVIEW = 'https://addons.wbce.org/pages/overview.php';
    const CORE_REPO    = 'WBCE/WBCE_CMS';
    const REMAP_AFTER  = 604800;   // retry unmatched modules weekly
    const ZIP_LIMIT    = 41943040; // 40 MB

    private $log = array();
    private $aor = null;           // item id => [title, version]
    private $aorError = '';

    /**
     * Branch in the WBCE repository the core modules are checked against.
     * Order: setting in the tool, ADDON_UPDATER_CORE_REF in config.php,
     * then the branch that matches the running WBCE line.
     */
    public static function coreRef()
    {
        $set = (string) AuDb::meta('core_ref', '');
        if ($set !== '') {
            return $set;
        }
        if (defined('ADDON_UPDATER_CORE_REF') && ADDON_UPDATER_CORE_REF !== '') {
            return (string) ADDON_UPDATER_CORE_REF;
        }
        return self::coreRefAuto();
    }

    /** Branch that matches the running WBCE line: '1.7.0' for 1.7.x, else 'main'. */
    public static function coreRefAuto()
    {
        $v = defined('WBCE_VERSION') ? WBCE_VERSION : (defined('NEW_WBCE_VERSION') ? NEW_WBCE_VERSION : '1.6');
        return version_compare(self::normVersion($v), '1.7', '>=') ? '1.7.0' : 'main';
    }

    /** Valid branch name for the setting (no slash: the download link takes a plain name). */
    public static function validRef($ref)
    {
        return (bool) preg_match('~^[A-Za-z0-9._-]{1,100}$~', $ref) && strpos($ref, '..') === false;
    }

    /** '' if the branch exists in the WBCE repository, otherwise the reason. */
    public static function checkCoreRef($ref)
    {
        list($b, $err) = AuHttp::getJson('https://api.github.com/repos/' . self::CORE_REPO . '/branches/' . rawurlencode($ref));
        if ($b === null || empty($b['name'])) {
            return $err !== '' ? $err : 'not found';
        }
        return '';
    }

    public static function normVersion($v)
    {
        $v = trim((string) $v);
        $v = ltrim($v, 'vV');
        $v = str_replace(array('_', ' '), array('.', ''), $v);
        return $v;
    }

    public static function compare($latest, $installed)
    {
        if ($latest === '' || $latest === null) {
            return 'unknown';
        }
        $c = version_compare(self::normVersion($latest), self::normVersion($installed));
        return $c > 0 ? 'update' : ($c < 0 ? 'newer' : 'current');
    }

    public function log()
    {
        return $this->log;
    }

    /**
     * Check all installed modules.
     * @param bool $remap  match all non-core modules against the AOR again
     */
    public function run($remap = false)
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(240);
        }
        AuDb::setMeta('running', time());

        $installed = AuDb::installedModules();
        $stored    = AuDb::all();

        // forget modules that are no longer installed
        foreach (array_diff(array_keys($stored), array_keys($installed)) as $gone) {
            AuDb::exec("DELETE FROM `" . AuDb::TABLE . "` WHERE `directory` = " . AuDb::q($gone));
        }

        list($coreList, $coreError) = $this->coreModules();
        if ($coreError !== '') {
            $this->log[] = 'GitHub: ' . $coreError;
        }

        foreach ($installed as $dir => $mod) {
            $row = isset($stored[$dir]) ? $stored[$dir] : array();
            $res = array(
                'name'      => $mod['name'],
                'installed' => $mod['version'],
                'error'     => '',
            );

            if (!empty($row['source']) && $row['source'] === 'custom' && !empty($row['source_ref'])) {
                $res = array_merge($res, $this->checkCustom($dir, $row['source_ref']));
            } elseif (($coreList !== null && isset($coreList[$dir]))
                || ($coreList === null && !empty($row['source']) && $row['source'] === 'core')) {
                $res = array_merge($res, $this->checkCore($dir));
            } else {
                $res = array_merge($res, $this->checkAor($dir, $mod, $row, $remap));
            }

            $res['status']  = ($res['error'] !== '' && $res['latest'] === '') ? 'error'
                : ($res['source'] === 'none' ? 'unknown' : self::compare($res['latest'], $mod['version']));
            $res['checked'] = time();
            AuDb::save($dir, $res);
        }

        AuDb::setMeta('running', 0);
        AuDb::setMeta('last_check', time());
        AuDb::setMeta('last_log', $this->log);
        return $this->log;
    }

    /** Re-check a single module (after an address was entered). */
    public function runOne($dir)
    {
        $installed = AuDb::installedModules();
        if (!isset($installed[$dir])) {
            return;
        }
        $all = AuDb::all();
        $row = isset($all[$dir]) ? $all[$dir] : array();
        $mod = $installed[$dir];
        $res = array('name' => $mod['name'], 'installed' => $mod['version'], 'error' => '');
        if (!empty($row['source']) && $row['source'] === 'custom' && !empty($row['source_ref'])) {
            $res = array_merge($res, $this->checkCustom($dir, $row['source_ref']));
        } else {
            list($coreList) = $this->coreModules();
            $res = array_merge($res, ($coreList !== null && isset($coreList[$dir]))
                ? $this->checkCore($dir)
                : $this->checkAor($dir, $mod, $row, true));
        }
        $res['status']  = ($res['error'] !== '' && $res['latest'] === '') ? 'error'
            : ($res['source'] === 'none' ? 'unknown' : self::compare($res['latest'], $mod['version']));
        $res['checked'] = time();
        AuDb::save($dir, $res);
    }

    // ── core modules (GitHub) ────────────────────────────────────────────

    /** @return array{0:?array,1:string} directory => true, or null on error */
    private function coreModules()
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $url = 'https://api.github.com/repos/' . self::CORE_REPO . '/contents/wbce/modules?ref=' . rawurlencode(self::coreRef());
        list($data, $err) = AuHttp::getJson($url);
        if ($data === null) {
            return $cache = array(null, $err);
        }
        $list = array();
        foreach ($data as $entry) {
            if (is_array($entry) && isset($entry['type'], $entry['name']) && $entry['type'] === 'dir') {
                $list[$entry['name']] = true;
            }
        }
        return $cache = array($list, '');
    }

    private function checkCore($dir)
    {
        $ref = self::coreRef();
        $out = array(
            'source'     => 'core',
            'source_ref' => self::CORE_REPO . '@' . $ref,
            'info_url'   => 'https://github.com/' . self::CORE_REPO . '/tree/' . rawurlencode($ref) . '/wbce/modules/' . rawurlencode($dir),
            'latest'     => '',
            'error'      => '',
        );
        $r = AuHttp::get('https://raw.githubusercontent.com/' . self::CORE_REPO . '/' . rawurlencode($ref)
            . '/wbce/modules/' . rawurlencode($dir) . '/info.php', 524288);
        if ($r['error'] !== '') {
            $out['error'] = 'GitHub: ' . $r['error'];
            return $out;
        }
        $info = AuInfo::parse($r['body']);
        if (empty($info['module_version'])) {
            $out['error'] = 'no version in info.php';
            return $out;
        }
        $out['latest'] = $info['module_version'];
        return $out;
    }

    // ── AOR ──────────────────────────────────────────────────────────────

    private function aorList()
    {
        if ($this->aor !== null || $this->aorError !== '') {
            return $this->aor;
        }
        $r = AuHttp::get(self::AOR_OVERVIEW, 4194304);
        if ($r['error'] !== '') {
            $this->aorError = $r['error'];
            $this->log[] = 'AOR: ' . $r['error'];
            return null;
        }
        $items = array();
        preg_match_all('~<tr[^>]*>(.*?)</tr>~si', $r['body'], $rows);
        foreach ($rows[1] as $tr) {
            if (!preg_match('~do=item&(?:amp;)?item=(\d+)[^>]*>(.*?)</a>~si', $tr, $m)) {
                continue;
            }
            preg_match_all('~<td[^>]*>(.*?)</td>~si', $tr, $cells);
            $title = trim(html_entity_decode(strip_tags($m[2]), ENT_QUOTES, 'UTF-8'));
            $ver   = isset($cells[1][1]) ? trim(html_entity_decode(strip_tags($cells[1][1]), ENT_QUOTES, 'UTF-8')) : '';
            if ($title !== '' && !isset($items[(int) $m[1]])) {
                $items[(int) $m[1]] = array('title' => $title, 'version' => $ver);
            }
        }
        if (!$items) {
            $this->aorError = 'overview could not be read (layout changed?)';
            $this->log[] = 'AOR: ' . $this->aorError;
            return null;
        }
        return $this->aor = $items;
    }

    private static function itemUrl($id)
    {
        return self::AOR_BASE . '/pages/addons.php?do=item&item=' . (int) $id;
    }

    private function checkAor($dir, array $mod, array $row, $remap)
    {
        $out = array('source' => 'none', 'source_ref' => '', 'info_url' => '', 'latest' => '', 'error' => '');
        $aor = $this->aorList();
        if ($aor === null) {
            // keep what we knew, report the error
            foreach (array('source', 'source_ref', 'info_url', 'latest') as $k) {
                if (isset($row[$k]) && $row[$k] !== null) {
                    $out[$k] = (string) $row[$k];
                }
            }
            $out['error'] = 'AOR: ' . $this->aorError;
            return $out;
        }

        $item = 0;
        if (!$remap && !empty($row['source']) && $row['source'] === 'aor' && (int) $row['source_ref'] > 0) {
            $item = (int) $row['source_ref'];
        } elseif ($remap || empty($row['mapped']) || (int) $row['mapped'] < time() - self::REMAP_AFTER) {
            $item = $this->matchAor($dir, $mod['name'], $aor);
            $out['mapped'] = time();
        } else {
            return $out + array('mapped' => (int) $row['mapped']);   // tried recently, nothing found
        }

        if ($item > 0 && isset($aor[$item])) {
            $out['source']     = 'aor';
            $out['source_ref'] = (string) $item;
            $out['info_url']   = self::itemUrl($item);
            $out['latest']     = $aor[$item]['version'];
            if ($out['latest'] === '') {
                $out['error'] = 'AOR shows no version';
            }
            // an update is only possible with a ZIP on the item page (some only offer a manual)
            if ($out['latest'] !== '' && self::compare($out['latest'], $mod['version']) === 'update') {
                $page  = AuHttp::get(self::itemUrl($item), 2097152);
                if ($page['error'] === '') {
                    $noZip = (array) AuDb::meta('aor_nozip', array());
                    if (preg_match('~href="[^"]*download\.php\?[^"]*"[^>]*>\s*Download\s+[A-Za-z0-9_.\-]+\.zip~i', $page['body'])) {
                        unset($noZip[(string) $item]);
                    } else {
                        $noZip[(string) $item] = time();
                    }
                    AuDb::setMeta('aor_nozip', $noZip);
                }
            }
        }
        return $out;
    }

    private static function norm($s)
    {
        return preg_replace('~[^a-z0-9]~', '', strtolower((string) $s));
    }

    /** @return int AOR item id, 0 if none */
    private function matchAor($dir, $name, array $aor)
    {
        $nName = self::norm($name);
        $nDir  = self::norm($dir);
        $exact = array();
        $fuzzy = array();
        foreach ($aor as $id => $it) {
            $nt = self::norm($it['title']);
            if ($nt === '') {
                continue;
            }
            if ($nt === $nName || $nt === $nDir) {
                $exact[] = $id;
                continue;
            }
            similar_text($nt, $nName, $p1);
            similar_text($nt, $nDir, $p2);
            $p = max($p1, $p2);
            if ($p >= 80) {
                $fuzzy[$id] = $p;
            }
        }
        arsort($fuzzy);
        $candidates = array_merge($exact, array_slice(array_keys($fuzzy), 0, 2));

        foreach ($candidates as $id) {
            $page = AuHttp::get(self::itemUrl($id), 2097152);
            usleep(300000);   // be gentle with the AOR
            if ($page['error'] !== '') {
                continue;
            }
            // 1) ZIP file name on the item page starts with the directory name
            $hasZip = (bool) preg_match('~Download\s+([A-Za-z0-9_.\-]+\.zip)~i', $page['body'], $zm);
            if ($hasZip) {
                $zipName = strtolower($zm[1]);
                $d = strtolower($dir);
                if (strpos($zipName, $d) === 0 && in_array(substr($zipName, strlen($d), 1), array('_', '-', '.'), true)) {
                    return (int) $id;
                }
            } elseif (self::norm($aor[$id]['title']) === $nDir) {
                // no ZIP on the page (e.g. only a manual): the title IS the directory name
                return (int) $id;
            }
            // 2) unclear, but the name matched exactly: read info.php from the ZIP
            //    (only a link whose text names a .zip file)
            if (in_array($id, $exact, true)
                && preg_match('~href="([^"]*download\.php\?[^"]*)"[^>]*>\s*Download\s+[A-Za-z0-9_.\-]+\.zip~i', $page['body'], $hm)) {
                $href = html_entity_decode($hm[1], ENT_QUOTES, 'UTF-8');
                if (strpos($href, 'http') !== 0) {
                    $href = self::AOR_BASE . '/' . ltrim($href, '/');
                }
                $info = $this->infoFromZipUrl($href);
                if (!empty($info['module_directory']) && $info['module_directory'] === $dir) {
                    return (int) $id;
                }
            }
        }
        return 0;
    }

    // ── custom address ───────────────────────────────────────────────────

    private function infoFromZipUrl($url)
    {
        $tmp = AuHttp::tempFile();
        $r = AuHttp::get($url, self::ZIP_LIMIT, $tmp, array(), 90);
        $info = ($r['error'] === '') ? AuInfo::fromZip($tmp) : array_fill_keys(AuInfo::$vars, null);
        @unlink($tmp);
        $info['_error'] = $r['error'];
        return $info;
    }

    /**
     * A link to an info.php inside a GitHub repository:
     *   https://github.com/<owner>/<repo>/blob/<ref>/<path>/info.php
     *   https://raw.githubusercontent.com/<owner>/<repo>/<ref>/<path>/info.php
     *   (also .../refs/heads/<ref>/...). The ref is a single segment.
     * @return array|null owner, repo, ref, folder ('' = repo root), raw (URL), page (URL)
     */
    public static function githubInfoLink($url)
    {
        $seg = '[A-Za-z0-9_.\-]+';
        if (preg_match('~^https://github\.com/(' . $seg . ')/(' . $seg . ')/blob/(' . $seg . ')/((?:' . $seg . '/)*)info\.php$~', $url, $m)
            || preg_match('~^https://raw\.githubusercontent\.com/(' . $seg . ')/(' . $seg . ')/(?:refs/heads/)?(' . $seg . ')/((?:' . $seg . '/)*)info\.php$~', $url, $m)) {
            $folder = rtrim($m[4], '/');
            $path   = ($folder === '' ? '' : $folder . '/') . 'info.php';
            return array(
                'owner'  => $m[1],
                'repo'   => $m[2],
                'ref'    => $m[3],
                'folder' => $folder,
                'raw'    => 'https://raw.githubusercontent.com/' . $m[1] . '/' . $m[2] . '/' . $m[3] . '/' . $path,
                'page'   => 'https://github.com/' . $m[1] . '/' . $m[2] . '/blob/' . $m[3] . '/' . $path,
            );
        }
        return null;
    }

    private function checkCustom($dir, $url)
    {
        $out = array('source' => 'custom', 'source_ref' => $url, 'info_url' => $url, 'latest' => '', 'error' => '');
        $info = null;

        if (preg_match('~^https://github\.com/([A-Za-z0-9_.\-]+)/([A-Za-z0-9_.\-]+?)(?:\.git)?/?$~', $url, $gm)) {
            // GitHub repository: latest release, otherwise info.php on the default branch
            list($rel, $err) = AuHttp::getJson('https://api.github.com/repos/' . $gm[1] . '/' . $gm[2] . '/releases/latest');
            $ref = 'HEAD';
            $tag = '';
            if ($rel !== null && !empty($rel['tag_name'])) {
                $tag = (string) $rel['tag_name'];
                $ref = rawurlencode($tag);
                if (!empty($rel['html_url']) && strpos($rel['html_url'], 'https://github.com/') === 0) {
                    $out['info_url'] = $rel['html_url'];
                }
            }
            // info.php (of the release, if any) — also tells whether the repo belongs to this module
            foreach (array('info.php', rawurlencode($dir) . '/info.php', 'wbce/modules/' . rawurlencode($dir) . '/info.php') as $path) {
                $r = AuHttp::get('https://raw.githubusercontent.com/' . $gm[1] . '/' . $gm[2] . '/' . $ref . '/' . $path, 524288);
                if ($r['error'] === '') {
                    $info = AuInfo::parse($r['body']);
                    break;
                }
            }
            if ($tag !== '' && ($info === null || empty($info['module_version']))) {
                // release without a readable info.php: trust the tag
                $out['latest'] = self::normVersion($tag);
                return $out;
            }
            if ($info === null) {
                $out['error'] = 'no release and no info.php found in the repository';
                return $out;
            }
        } elseif (preg_match('~\.zip(\?.*)?$~i', $url)) {
            $info = $this->infoFromZipUrl($url);
            if ($info['_error'] !== '') {
                $out['error'] = $info['_error'];
                return $out;
            }
        } elseif (($gh = self::githubInfoLink($url)) !== null) {
            // info.php in a GitHub repository: read the raw file, the update takes the branch ZIP
            $out['info_url'] = $gh['page'];
            $r = AuHttp::get($gh['raw'], 524288);
            if ($r['error'] !== '') {
                $out['error'] = $r['error'] . ' (private repository?)';
                return $out;
            }
            $info = AuInfo::parse($r['body']);
        } else {
            $r = AuHttp::get($url, 524288);
            if ($r['error'] !== '') {
                $out['error'] = $r['error'];
                return $out;
            }
            $info = AuInfo::parse($r['body']);
        }

        if (empty($info['module_version'])) {
            $out['error'] = 'no $module_version found at this address';
            return $out;
        }
        if (!empty($info['module_directory']) && $info['module_directory'] !== $dir) {
            $out['error'] = 'address belongs to module "' . $info['module_directory'] . '"';
            return $out;
        }
        $out['latest'] = $info['module_version'];
        return $out;
    }
}
