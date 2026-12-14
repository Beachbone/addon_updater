<?php
defined('WB_PATH') or die('No direct access');
// table layout unchanged since 0.1.0; install.php only creates what is missing
require __DIR__ . '/install.php';

// The core installer has just copied the new files. With opcache
// (revalidate_freq) the next requests may otherwise mix new and old files
// of this module for a moment (e.g. new tool.php, old language file).
if (function_exists('opcache_invalidate')) {
    $au_it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__, FilesystemIterator::SKIP_DOTS));
    foreach ($au_it as $au_f) {
        if ($au_f->isFile() && substr($au_f->getFilename(), -4) === '.php') {
            @opcache_invalidate($au_f->getPathname(), true);
        }
    }
    unset($au_it, $au_f);
}
