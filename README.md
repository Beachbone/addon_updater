# Addon Updater (WBCE CMS)

Shows which installed modules have a newer version and tells administrators
in the backend. Runs on WBCE 1.6.x and 1.7.x, no changes to the core.

Interim solution until the new Add-On Repository (AOR) brings its own update source.

## Sources (per module, first match wins)

1. **Own address**, entered in the tool: direct `info.php` URL, an `info.php`
   inside a GitHub repository (`github.com/<owner>/<repo>/blob/<branch>/<folder>/info.php`
   or the raw link), a GitHub repository (latest release, else `info.php`) or a
   ZIP file (only its `info.php` is read). Private repositories cannot be read.
2. **WBCE core**: modules that ship with WBCE are checked against `info.php` in
   `WBCE/WBCE_CMS` on GitHub, branch `main` (WBCE 1.6) or `1.7.0` (WBCE 1.7).
   Another branch can be set in the tool (card *Settings*); the constant
   `ADDON_UPDATER_CORE_REF` in config.php still works, the setting wins.
3. **AOR**: matched once per installed module — name against the AOR overview,
   confirmed by the ZIP file name on the item page; only if that is unclear the
   ZIP is downloaded and its `info.php` read. Later checks need one request
   (the overview page).

Downloaded `info.php` files are parsed token by token, never executed.

## Notification

`initialize.php` (backend, administrators only): red badge on every backend page
when updates exist (on phones just the icon with the number; the close button hides it for the
browser session until the number changes). No network access
there; if the last check is older than a day, the page triggers a background
check (`tool.php`, `no_page`, own session token).

## Install

Download `addon_updater-<version>.zip` from the
[latest release](https://github.com/Beachbone/addon_updater/releases/latest) and
install it under *Add-ons → Modules*.

Building the ZIP yourself: pack the **contents** of the folder `addon_updater/`
(files at the top level of the archive, no enclosing folder).
No top-level folder on purpose: the WBCE 1.6 installer strips every
`/<root folder>` from the target path, so a folder named like the module
extracts straight into `modules/`.

To let the module update itself, enter this as its own address in the tool:

    https://github.com/Beachbone/addon_updater/blob/main/addon_updater/info.php

## Update button

For modules with a newer version (administrators only, with confirmation):

1. download — core: archive of the WBCE repository (cached 1 h), AOR: the ZIP
   on the item page, own address: ZIP, GitHub release (attached ZIP or tag
   archive), the default branch, or for an `info.php` link on GitHub the ZIP
   of that branch (the module is the folder that holds the linked `info.php`)
2. cut out the module folder into a clean package and check it: same
   `$module_directory`, really newer, `$module_platform` fits the running WBCE
3. back up the current module folder to `var/addon_updater/backups/`
   (protected by .htaccess, the last 3 per module are kept)
4. install — WBCE 1.7: core `AddonService` (CodeVet scan, precheck, copy, DB,
   upgrade.php); WBCE 1.6: same steps as `admin/modules/install.php`, copying
   is rolled back from the backup if it fails

**Update all** (toolbar, shown when more than one module can be updated): one
confirmation listing the modules, then the same steps for each module in turn;
`addon_updater` itself goes last. Results come back after a redirect (WBCE 1.7:
core toast, WBCE 1.6: alert boxes); errors stay on the page.

## Backups and restore

Card *Backups* in the tool lists the saved module folders (version and date).
*Restore* puts one back after a confirmation: the current state is backed up
first, then the folders are swapped and the version in the database is set
from the backup's `info.php`. `upgrade.php` does not run, so database changes
of the newer version stay in place.

Note: backups and restore exist since 0.4.3. Restoring the Addon Updater itself
to an older version hides the card until it is updated again; the files stay.

## Backend layout

Follows the design system "WBCE 1.7 Backend" (`cp-*` classes, colour tokens, no
own colours). WBCE 1.6 lacks both, so `css/fallback16.css` brings the tokens and
the needed `cp-*` rules, scoped to the module, and is only loaded there.

## While an action runs

Update, update all, restore, check and save show the core spinner
(`cp-spinner`, on WBCE 1.6 a copy in `fallback16.css`) in the clicked button and
a status line, and lock the other buttons until the page is back.

## Not covered

- **Templates**: not checked for now; the new AOR is expected to bring its own
  source for templates.
- **Languages**: the language files come with the WBCE core and are updated
  with it.

- **elFinder on WBCE 1.7**: no update button, only a note. The core security
  scan (CodeVet) refuses the official update because of functions in the
  bundled elFinder library.

## License

GNU GPL 2 or any later version, see [LICENSE](LICENSE).
