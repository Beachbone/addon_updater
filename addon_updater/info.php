<?php
/**
 * Addon Updater — shows which installed modules have a newer version.
 *
 * Sources: core modules from the WBCE repository on GitHub, other modules
 * from the WBCE Add-On Repository (AOR), or an address the administrator
 * enters (info.php, GitHub repository or ZIP file).
 *
 * Runs on WBCE 1.6.x and 1.7.x without changes to the core.
 *
 * @author  Jürgen Auerbach
 * @license GNU GPL2 (or any later version)
 */
$module_directory   = 'addon_updater';
$module_name        = 'Addon Updater';
$module_function    = 'tool,initialize';
$module_version     = '0.4.10';
$module_status      = 'beta';
$module_platform    = '1.6.0';
$module_author      = 'Jürgen Auerbach';
$module_license     = 'GNU GPL2 (or any later version)';
$module_description = 'Shows which installed modules have a newer version (core modules via GitHub, '
                    . 'others via the WBCE Add-On Repository or an address of your own) and '
                    . 'notifies administrators in the backend.';

/**
 * Version history
 *
 * 0.4.10 - author with full name
 * 0.4.9 - after an upload the module clears its files from opcache (no mixed old/new files)
 * 0.4.8 - core branch can be set in the tool (card Settings), no config.php needed
 * 0.4.6 - elFinder on WBCE 1.7: note instead of the update button (CodeVet blocks it)
 * 0.4.5 - updates, checks and restores show the core spinner and lock the other buttons
 * 0.4.4 - a failed update shows no green message; backup path goes into the error
 *
 * 0.4.3 - no leftover backup when the core refuses a package before copying (e.g. CodeVet)
 *
 * 0.4.2 - restore a backup from the tool; AOR entries without a ZIP get no update button;
 *         singular in the summary; no floating badge on the tool page; larger badges on 1.6
 *
 * 0.4.1 - "Update all" right in the toolbar, last check moved to the summary
 *
 * 0.4.0 - "Update all" button; a link to an info.php on GitHub is enough for updates
 *         (branch ZIP, module = folder of that info.php)
 *
 * 0.3.3 - table fits phones from 320px; update button readable under the 1.6 Flat theme
 *
 * 0.3.2 - versions under the name on phones; 1.6 button and select fixes
 *
 * 0.3.1 - slimmer module table: status, update button and address link stacked
 *
 * 0.3.0 - backend follows the design system "WBCE 1.7 Backend": cp-* components,
 *         colour tokens (fallback CSS for 1.6), Post/Redirect/Get, accessibility
 *
 * 0.2.3 - card view: status and update button stacked
 *
 * 0.2.2 - initialize.php without call_user_func() (CodeVet warning in WBCE 1.7)
 *
 * 0.2.1 - one notice only: compact badge (dot on phones, can be hidden for the
 *         session), no toast; confirm text line breaks; plural in the
 *         summary; table as cards on narrow screens
 *
 * 0.2.0 - update button: download, backup, install (WBCE 1.7 via AddonService,
 *         WBCE 1.6 like admin/modules/install.php)
 *
 * 0.1.3 - texts in the user's language on WBCE 1.6 too
 *
 * 0.1.2 - AOR: item pages without ZIP, ZIP check only on .zip links
 *
 * 0.1.1 - GitHub release: check that the repository belongs to the module
 *
 * 0.1.0 - first version: check and notification, no update yet
 */
