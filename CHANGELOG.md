# Changelog for EngineScript Site Exporter

Released sections describe their historical versions, including earlier tool
results and security claims. They are not guarantees about the current build;
see the current README and Security Policy for supported behavior and guidance.

## Unreleased

### Features

- **Files Left by Version 2.1.0**: The plugin now finds the export files that version 2.1.0 left in its directory `enginescript-site-exporter-exports` in the temporary directory: archives that were not deleted before the update, and the database dump or the staging directory of an export that the server cut short. A notice on the exporter page and on the Plugins screen says how many files there are and where, and when they will be deleted: seven days after they were found. A button deletes them at once. Only files whose names carry this site's host name are touched, because other sites on the same server can share that directory. This replaces the advice in the notes of version 2.1.3 to delete the directory by hand.

## 2.2.2 - December 29, 2026

### Changes

- **Question Before Deleting**: The question before an export is deleted now names the file, so with several exports in the list you can see which one it is about.
- **Running Export**: WordPress's spinner now turns beside the state of a running export, so you can see that the page is still following it. It stops when the page can no longer follow it.
- **Security Notice**: What an export contains and when it is deleted now stands below the list of exports, above the "Export Site" button. Before, it was one long red paragraph at the bottom of the page.

### Fixes

- **Expired Login During an Export**: When your login expires while an export runs, the page now says that it can no longer follow the export and asks you to reload it. Before, it kept saying "An export is running", also long after the export had ended.
- **Narrow Screens**: The lists of exports and of recent activity now fit a phone's screen: each value gets a line of its own with the name of its column, and long file names wrap. Before, the page was more than twice as wide as a phone's screen, and the buttons were outside it.

## 2.2.1 - December 27, 2026

### Accessibility

- **Button Names for Voice Control**: The "Download Export File" and "Delete Export File" buttons can now be used by voice control software, by saying the text they show. Before, their hidden names were "Download" or "Delete" and the file name, which does not contain that text.

## 2.2.0 - December 27, 2026

### Features

- **Export in the Background**: The export now runs in a WP-CLI process of its own, started by the "Export Site" button. Before, it ran inside the web request, and the server stopped it at its own time limit, such as PHP-FPM's `request_terminate_timeout` or the web server's proxy timeout, often without an explanation on the page. The page now shows the current step and reloads when the export has ended. It can be closed in the meantime, and the result is shown once to the user who started the export. The plugin's own limits, such as 30 minutes of processing time, still apply. No new requirement is added: WP-CLI, `setsid`, and `sh` were already needed for the database dump.

### Changes

- **Exports Kept for 2 Hours**: A finished export is now deleted 2 hours after its creation, no longer after 5 minutes. A long export in the background can end while nobody looks at the page, so there must be time to notice it and to download the archive.

### Fixes

- **Interrupted Exports**: An export whose process was killed, for example because the server restarted or ran out of memory, is now noticed at the next view of the exporter page. The page says that the export was interrupted, its files are removed, and a new export can start at once. Before, the lock of the interrupted export blocked new exports until it expired.
- **Scheduled Deletion by a System Cron Job**: Exports are now deleted on time when a system cron job runs WordPress cron and command-line PHP uses another temporary directory than the website. Before, the scheduled deletion looked in the wrong directory, and the export stayed on the server. The website now records its temporary directory for these processes.

- **Scheduled Tasks Lost During an Export**: The end of an export no longer removes tasks that WordPress scheduled while the export ran, such as a post to publish. WordPress stores all scheduled tasks in one list. The export read that list when it started, and at its end wrote it back together with its own cleanup tasks, so on a site without a persistent object cache, such as Redis, anything added in between was lost. The list is now read again just before the cleanup tasks are added.
- **Recent Activity on a Network**: On multisite, the Recent Activity list now holds the exports, downloads, and deletions of the whole network. Records were stored for the site that received the request, but the page in Network Admin shows only those of the main site, so a download through another site's address did not appear. The network's list starts empty, and the records that earlier versions stored for each site are not carried over.
- **Site Blocked During the Database Dump**: The database dump no longer locks the tables. Before, every table was locked until the dump was complete, so on a large site visitors could not place an order, post a comment, or log in during that time, and the export could not renew its own lock or check its limits. The dump now reads InnoDB tables, the default type, from one consistent snapshot. Tables of another type, such as MyISAM, are read without a lock, so changes made to them during the dump can be partly included. On a MySQL server that uses GTIDs, the dump also no longer contains the server's GTID list, which an ordinary database user cannot import.

### Security

- **File Names With a Backslash**: The files archive now leaves out any file or directory whose name contains a backslash, and the success notice counts them. On Linux a backslash is an ordinary character in a file name, but the exporter turned it into a path separator after it had checked that the file was inside the WordPress directory. A file named like `a\..\..\etc\passwd` next to a directory `a` could then put a readable file from outside the WordPress directory into the archive, under a member name with `..` steps. Creating such a file needs write access inside the WordPress directory. Each file is now also opened by the path that passed the check.
- **Export Directory Owner**: The exporter now refuses an existing export base directory that another user owns, before it changes its permissions, and checks the owner of each new export directory. When PHP runs as root, `chmod` succeeds on another user's directory, so a local user who created the directory in a shared temporary directory first could have kept access to the database dump. The check needs the PHP `posix` extension, which the database export already requires; without it, no export directory is used.
- **Export Directory Owner for Existing Exports**: The archive list, downloads, deletions, scheduled cleanup, recovery of an interrupted export, deactivation, and uninstall now also refuse an export base directory that is a symbolic link or that another user owns. Before, only the creation of an export checked the owner. Where PHP uses a temporary directory shared with other local users, one of them could create the directory again after a restart or a temporary-file cleanup had removed it. The exporter page could then offer that user's archive as an export of the site, and cleanup could be led to delete files outside the export directory. A system cron job or WP-CLI command that runs WordPress as another user than the website, root included, therefore no longer deletes the website's exports; cleanup logs that it skipped them.
- **Planted Archives**: The archive list, downloads, and deletions now also refuse an export base directory that other users can write to, and an archive or private export directory that belongs to another user. In a shared temporary directory, a local user could move a directory there that the website owns but that they can write to, and put an archive of their own in it, which the exporter page then offered as an export of the site.
- **Owner Check and Symbolic Links**: The owner check now reads the owner of the path itself. It read the owner of a symbolic link's target, so a link swapped in between two checks could pass on a server that does not restrict links in shared temporary directories.
- **Export Lock Name**: The name of the database lock that guards the start of an export now depends on the site's secret salts and database name. Lock names are shared by the whole database server, and the earlier name was the same for every single site with the default table prefix, so another account on that server could hold the lock and block exports.
- **Files Replaced During an Export**: The files archive now checks each file again after opening it: its path must still lead to the same file, with no symbolic link in it. Another user of the server with write access to a directory of the site could replace that directory with a symbolic link after the exporter had checked it, and a readable file from outside the WordPress directory was then archived under the site's file name. PHP remembers a checked directory for up to two minutes by default, so there was time to do this. A file that keeps changing is left out and counted as unreadable. A named pipe put in a file's place no longer stops the export.
- **Command Search Path for WP-CLI**: WP-CLI finds PHP and the database client by name, through the `PATH` of the PHP process. The exporter now gives WP-CLI only the `PATH` directories that other local users cannot write to: each directory, and every directory above it, must pass the checks that the WP-CLI executable's directories already pass. Before, a server whose `PATH` held a directory open to another user let that user's program run as the web server's user. When no directory is left, those of `/usr/bin`, `/bin`, and `/usr/local/bin` that pass the same checks are used. If PHP or the database client is only in a directory that is left out, the database export fails until that directory's permissions are corrected.
- **Owner of WP-CLI**: The WP-CLI executable, and every directory above it, must now be owned by root or by the user PHP runs as. Before, a file or directory of any other user passed when it was read-only, but its owner can make it writable again, change the program, and have it run as the web server's user at the next export. The same rule covers the `setsid` program and the `PATH` directories. When the configured path is a symbolic link, the directories that hold the link are now checked as well as those of its target. A site whose WP-CLI belongs to another account can no longer export its database until root owns WP-CLI and the directories above it.
- **Database Dump After a Killed Request**: When the server kills the PHP process during the database dump, for example at PHP-FPM's `request_terminate_timeout`, WP-CLI and the database client now stop at once. They run in a session of their own, so before they continued without the time, size, and free-space limits until the dump was complete, and another export could start beside them. A small fixed shell script now runs WP-CLI and watches a pipe that only the PHP process holds open; when that pipe closes, it kills the whole process group. This needs `/usr/bin/sh` or `/bin/sh`, checked like the `setsid` program.
- **Limits While Entries Are Skipped**: The files archive now also checks the export's time limit, lock, and free disk space at every hundredth file or directory that it meets, whether it is archived or left out. Before, only archived entries led to a check, so a very large number of links, cache files, or files over the size limit could keep an export running past its time limit and without renewing its lock. Entries that are left out still do not count toward the 250,000-entry limit, because a full cache directory would otherwise block the export.

### Documentation

- **Export Directory Name**: The README no longer says that another local user cannot predict the name of the export base directory. The name does not change, so it can be seen in a shared temporary directory. The README now recommends a private `WP_TEMP_DIR` on a server with other local users.

### Architecture

- **Executable Identity Check**: The WP-CLI identity check no longer tests that `stat()` returned the device and inode fields, which it always does when it succeeds; Psalm 7.30 reports that test as dead code. A failed `stat()` is still refused. Behavior is unchanged.

## 2.1.3 - November 26, 2026

### Fixes

- **Stored Site Addresses in the Manifest**: `manifest.txt` now records the addresses stored in the `home` and `siteurl` options (`WP_HOME` and `WP_SITEURL` when `wp-config.php` defines them) as `home_url` and `site_url`, as EngineScript's own exports do. Before, it recorded `home_url()` and `site_url()`, which take the scheme of the admin page (`https` on an HTTPS admin page even when the stored address is `http`, and `http` when WordPress does not detect HTTPS) and pass through plugin filters such as those of multilingual plugins. EngineScript's importer now reads the site address and table prefix from these lines and moves the database's URLs from the stored address.
- **Address Constant Warning Removed**: The exporter page no longer warns when neither `WP_HOME` nor `WP_SITEURL` is defined, because EngineScript's importer reads the site address from `manifest.txt`. The warning about `wp-config.php` outside the WordPress directory stays.
- **Subfolder Sites Not Exported**: A site whose Site Address or WordPress Address has a path, such as a site in `/blog` or WordPress in its own `/wp` folder, is no longer exported. EngineScript only hosts sites at the root of their domain and its importer stops on such archives, so the exporter page shows an error, with both addresses, in place of the export form, and an export request is refused with the same error.

### Compatibility

- **Minimum WordPress 7.0**: Raise the minimum WordPress version to 7.0, the version Jetpack requires.
- **Tested Up To in the Readme Only**: The plugin header no longer declares "Tested up to"; `readme.txt` does. Plugin Check 2.2 refuses the field in the plugin header, because two copies can drift apart.
- **Minimum PHP 8.3**: Raise the minimum PHP version from 8.2 to 8.3. PHP 8.2 reaches end of life on December 31, 2026, and EngineScript servers no longer support it. A site on PHP 8.2 keeps its current version of the plugin until it moves to PHP 8.3 or newer. The tests cover PHP 8.3 to 8.5.

### Architecture

- **Longer Code Prefix**: The plugin's PHP functions, constants and global variables now start with `esse_` or `ESSE_` in place of `sse_` or `SSE_`, because WordPress asks for a prefix of at least four characters. `ES_SITE_EXPORTER_VERSION` is now `ESSE_VERSION`. Code that calls a plugin function directly, or defines one of the plugin's `SSE_` constants in `wp-config.php`, has to use the new name. The names that sites and other code already depend on are unchanged: the `sse_` filters, the `SSE_WP_CLI_PATH` constant, the stored option, the scheduled events, and the admin actions.
- **Earlier Export Directory**: Cleanup no longer looks in the fixed-name export directory that versions before 2.1.1 used, and works only in this installation's own export directory. The plugin no longer removes anything from the earlier directory. If `enginescript-site-exporter-exports` still exists in the temporary directory after an update from 2.1.0 or earlier, delete it by hand.
- **Simpler File Validation**: A download, a deletion, and the archive list now check each file name once instead of twice, and every containment check uses one path comparison. The checks that guard against a file being replaced during a download are unchanged, and so is what is accepted or refused. The archive file name pattern now ends in `\z`, like the directory pattern; the exact rebuild of the name already refused a trailing line break.
- **Core Admin Notices**: The HTTPS warning and the importer warnings are printed with WordPress's `wp_admin_notice()`. The markup is unchanged.
- **Modern PHP**: Code that PHP 8 offers a shorter form for uses it: `match`, `str_ends_with()`, arrow functions, and a first-class callable. Return tags that only repeated a native return type were removed.

### Tooling

- **Translation Template**: The template is now generated locally with `composer make-pot` and committed with each change, and the Update Translation File workflow was removed. The template names the GitHub issue tracker as its bug report address, in place of a WordPress.org support forum the plugin does not have, and its source references were refreshed.
- **Contributing Guide**: Added `CONTRIBUTING.md`, matching the other EngineScript plugins: setup, checks, test layers, file layout, release files, and the translation template.
- **Rector**: A new Rector job runs `rector process --dry-run` with `rector.php` and fails when PHP 8.3 or Rector's dead-code, code-quality, type-declaration, or early-return rules would change the code. `rector.php` skips the rules that conflict with WordPress, each with its reason; `composer rector` runs the same check, and `composer check-all` includes it.
- **Modern JavaScript and Browser Support**: ESLint also applies `eslint-plugin-unicorn` rules for modern built-ins and patterns, and `eslint-plugin-compat` fails on a browser API that WordPress's supported browsers lack. Stylelint does the same for CSS with `stylelint-no-unsupported-browser-features`. Both read the browser list from `@wordpress/browserslist-config`.
- **WordPress CSS Standards**: Stylelint checks the stylesheet against WordPress's CSS coding standards (`@wordpress/stylelint-config`) in place of `stylelint-config-standard`. The WordPress config needs Stylelint 17, so Stylelint stays on 17 until the config supports 18. The stylesheet was adjusted to match (`font-weight: 700` in place of `bold`, and a blank line at the start of a media query) and looks the same.- **Arrays**: PHPCS now requires the short array syntax, the form all EngineScript plugins use.
- **Psalm 7**: Static analysis runs on Psalm 7. It found six `(string)` casts of request values that `is_string()` had already checked, which are removed. The included files' direct-access guards carry a Psalm note, because Psalm 7.5 reads them as already decided by the main file's own check; they still stop a direct request. Psalm no longer checks the comments in the WordPress stubs, which Psalm 7 rejects in places. Behavior is unchanged.
- **npm Advisories**: `package.json` overrides `smol-toml`, `katex`, and `re2js` (used by the Markdown linter) with releases that fix their advisories.
- **Workflow Names**: The JavaScript test job is now "JavaScript Tests (Node 24)", the name it has in the other EngineScript plugins. Three issue templates that no workflow used were removed.

## 2.1.2 - October 7, 2026

### Architecture

- **Type Narrowing**: Request values and three WordPress return values are narrowed to their expected type before they are used, so that Psalm reports no "mixed" notes. Behavior is unchanged.

## 2.1.1 - October 7, 2026

### Security

- **Security Review Follow-up**: Refresh executable metadata before identity checks, verify root-owned executables by native numeric UID, retain PHP 8.2 child exit status across process-group liveness polls, limit each process diagnostic read to 32 KiB, reject non-removable download output buffers before attempting to discard them, and stop the owned WP-CLI/database-client POSIX process group on failure or timeout.
- **Multisite Export Authorization**: Full-site export access now uses a shared permission helper. On multisite, exporter page access, export creation, secure download, and manual delete require a super admin or `manage_network_options`; single-site installs continue to require `manage_options`.
- **Per-Export Private Storage**: Each export is now staged in a random private child directory under the configured private temp export base. The exporter rejects symlinked or unsafe pre-existing directories and enforces `0700` directory permissions.
- **Private File Modes**: Sensitive export artifacts now use a private umask during export and WordPress Filesystem-backed `0600` chmod verification after database dumps, compressed database payloads, file archives, manifests, final ZIPs, and protection files are created.
- **WP-CLI Trust Boundary**: WP-CLI discovery now prefers trusted system paths (`/usr/local/bin/wp`, `/usr/bin/wp`). Alternate executables must be explicitly configured with `SSE_WP_CLI_PATH` or the `sse_wp_cli_path` filter and must pass ownership and writable-mode checks.
- **Export Action Binding**: Generated download and delete actions include the private export directory identifier in their request data and nonce action so requests are tied to the generated export location.
- **Shell-Free WP-CLI Execution**: Database exports now run WP-CLI through a shell-free argument array with executable parent, ownership, mode, device, and inode verification; bounded diagnostics; a remaining-budget-derived timeout; live output monitoring; and bounded graceful/forced termination before process close.
- **Private-Directory-Only Actions**: Download, deletion, and cleanup paths now require the generated private directory identifier. Obsolete direct-base ZIP discovery has been removed, and downloads open and identity-check the exact file handle before clearing all output buffers and sending attachment headers.
- **Renewable Export Lease**: Replaced the transient check/set lock with an atomic, owner-bound current-site or current-network option lease. Byte-exact renewal and release prevent database collation rules or stale workers from mutating replacement owners, and owner-bound scheduled recovery removes interrupted private staging directories after expiry.
- **Export Resource Limits**: Added filterable aggregate limits for source entries, source bytes, generated bytes, elapsed time, and minimum free disk space, with live checks during database, gzip, files archive, and final ZIP growth.
- **Log Data Lifecycle**: Security and error records now reject malformed stored data, redact local paths, expire after seven days through independent recurring housekeeping, and remain capped at 20 entries.
- **Long File Names**: A file whose path is longer than 100 bytes no longer stops the export. Any user who can upload media could create such a file. Long paths are now stored with GNU long-name records.
- **Lease Recovery**: The database lock that guards lease creation is now taken on single sites as well as networks. A stored lease that fails validation, or a duplicate lease row on a network, is removed at the next export attempt instead of blocking every export; a valid, unexpired lease is never removed. A backward clock step can no longer store an unusable lease.
- **Stricter Directory Name Check**: The check of a private export directory name no longer accepts a name that ends in a line break. The pattern now ends at the true end of the name.
- **Stored Value Hardening**: The lease row is decoded with classes disallowed, and the scheduled deletion and recovery handlers check the type of their stored argument instead of failing on an unexpected one.
- **Activity Records**: Each export, download, and deletion is now recorded with its time and user, whether or not debug logging is on, and error and security events are stored the same way. The client IP address is no longer stored, and existing records lose it at the next write.
- **Exports Removed on Deactivation and Deletion**: Deactivating the plugin now deletes every export archive of the installation, clears all four scheduled events, and removes the export lease, because an inactive plugin can no longer delete an archive. Deleting the plugin also removes its stored records and its export directory. An export that is running when the plugin is deactivated stops and leaves nothing behind.
- **Installation-Specific Export Directory**: The export directory name now ends in a value derived from the installation's secret salts and its path, so another local user cannot predict or pre-create it and two installations never share one. Archives left in the earlier fixed-name directory are still cleaned up by the same age rules, and that directory is removed once it is empty.
- **Wider Web-Root Check**: An export is refused when the temporary directory resolves inside the WordPress directory, the content directory, the uploads directory, or the document root, including through a symbolic link. The message says to define `WP_TEMP_DIR` as a private directory outside the web root.
- **Link-Safe Directory Removal**: Removing an export directory no longer follows a symbolic link placed inside it; the link is removed and its target is left alone.
- **WP-CLI Process Context**: The database export now starts WP-CLI in the filesystem root, with packages skipped and with WP-CLI's global configuration pointed at a file that does not exist, so a `wp-cli.yml` in the site tree or a configuration file in the home directory is not read. The child still receives the server process's own environment, and never values from the request.
- **Log Content**: Debug-log lines and stored records no longer contain the random name of a private export directory, and control characters are replaced, so a file name with a line break cannot forge a log line.
- **Unencrypted Page Warning**: The exporter page warns when it is not served over HTTPS, because a downloaded export contains the whole database and `wp-config.php`.
- **Request Input Handling**: The download and delete handlers no longer rewrite the requested file name before validating it; the anchored name patterns and the resolved-path check decide.

### Architecture

- **Cleanup Entry Types**: Use WordPress directory-list entry fields directly instead of redundant type checks and array-key casts, retaining failed-read handling and cleanup safety checks.
- **Canonical Admin Routing**: Kept the exporter beneath Tools on single-site installations and moved the full-network exporter beneath Settings in Network Admin on multisite. Redirects now use the matching canonical admin URL, and assets bind to the exact page hook returned by WordPress in either context.
- **Private Export Cleanup**: Bulk cleanup now scans generated private export directories with the WordPress Filesystem API, excludes the active lease directory, and removes interrupted or failed private staging directories through immediate failure cleanup, owner-bound recovery, and containment-checked deletion.
- **WordPress API Coverage**: Replaced direct file metadata checks, generated artifact verification, export cleanup directory scans, and filename basename extraction with WordPress Filesystem API methods and native WordPress helpers where available.
- **Private Storage Helpers**: Added shared helpers for multisite-aware capability checks, private export directory naming, generated directory validation, generated file verification, and private filesystem mode enforcement.
- **Direct Filesystem Contract**: Export operations now fail closed unless WordPress provides its direct local filesystem transport, matching the native path and archive operations used by the exporter.
- **Typed WordPress Boundaries**: Filesystem callers now consume the verified direct transport instead of rereading WordPress' mixed global, database access is narrowed once and uses the native `%i` identifier placeholder, and option, transient, filter, iterator, and request-local resource values are normalized at their boundaries.
- **Early Export Prerequisites**: The 64-bit, ZipArchive, gzip, and `disk_free_space()` requirements now run before directory creation, WP-CLI discovery, resource-limit evaluation, or database export.
- **PHP 8.2 Baseline**: Added native union return and parameter types, adopted PHP 8 string helpers and catch-without-variable syntax, and added an explicit 64-bit runtime requirement for archive size safety.
- **Analyzer Policy**: Removed broad Psalm file/directory suppressions, replaced them with narrow source-boundary annotations, and completed the typed-boundary cleanup so both Psalm level 1 and PHPStan max report no errors without new suppressions or weaker policy.
- **Cron Diagnostics**: Cleanup scheduling now requests `WP_Error` results and records actionable error codes and messages.
- **VIPCS Tooling**: Added VIP Coding Standards as a Composer-managed dev dependency so the project PHPCS script can run the VIP ruleset reproducibly.
- **Semver Test Prep**: Added a Composer-managed semantic versioning library for future version-related tests.
- **Streaming Files Archive**: The files archive is now written by the plugin in one pass, straight into a gzip stream, instead of through PharData. Each file is read once, so the time grows with the size of the site and no longer with the square of the number of files, and no uncompressed copy is staged on disk. The PHP Phar extension is no longer required. Limits on time, free space, and generated size are checked while each file is written.
- **Files Archive Contents**: A directory that cannot be opened is skipped instead of stopping the export. The contents of `.git`, `.svn`, and `.hg` directories are left out. A file named `0` is no longer skipped. Only regular files are archived, and a file that changes while it is read cannot corrupt the entries after it. The free-space reserve is measured on the volume that holds the archive. Skipped entries are counted and logged.
- **Request-Carried Size Limit**: The per-file size limit now travels with the export request instead of a per-user transient that a second submission could remove. Only the sizes offered on the form are accepted; other limits remain available through the `sse_max_file_size_for_export` filter.
- **Archive Names**: The site identifier in archive names is now the site's host unchanged, for example `www.example.com` instead of `www.example_.com`. International names are converted to their ASCII form, and every generated name passes the plugin's own name check.
- **Manifest Keys**: `manifest.txt` gains `home_url`, `site_url`, `table_prefix`, and `wp_config_in_archive` lines after the existing ones, which are unchanged.
- **Import Requirement Warning**: The exporter page warns when `wp-config.php` is outside the WordPress directory, or when neither `WP_HOME` nor `WP_SITEURL` is defined, because the EngineScript importer needs both. The export is still created.
- **WP-CLI Diagnostics**: A WP-CLI executable that exists but fails a safety check is now reported with that reason instead of "not found".
- **Database Step Reliability**: The check that a generated file has content now reads fresh file metadata. Before, an export of a site with a small database could fail about one time in twenty with "WP-CLI could not create the database export" although the dump had been written.
- **Available Exports List**: The exporter page now lists every finished archive with its size and creation time, and with download and delete controls, for as long as the archive exists. The success notice no longer carries the only copy of those controls. Every user who may export sees every archive.
- **Recent Activity**: The exporter page shows the stored records of exports, downloads, deletions, errors, and security events.
- **Export Progress**: Submitting the export form disables the button and shows a status line, and a second submission is not sent. The form works as before without JavaScript.
- **Network-Only Activation**: The plugin header now declares `Network: true`, so a multisite network offers network activation only. The exporter page was already available only in Network Admin.
- **Download Rate Limit**: The one-download-per-minute limit now starts when the file has been opened, so a request that fails earlier does not block a retry.
- **Expired Exports**: A download or delete request for an archive that no longer exists now gets a plain "expired or was deleted" message and no security record.
- **Housekeeping on Networks**: The daily housekeeping event is scheduled on a network's main site only; other sites drop an event that an earlier version scheduled there.
- **Dead Code Removal**: Removed an unneeded `require_once`, unused array keys and parameters, a Windows path form in POSIX-only code, a call to a function WordPress does not define, and other unreachable branches. No behavior changes.
- **Release Package**: The release ZIP no longer contains `README.md` or `CHANGELOG.md`, or any other Markdown file. `readme.txt` carries the description and the changelog. The package check now applies the file rules of the WordPress.org plugin directory: it refuses a hidden file or directory, a compressed archive, a `.phar`, an executable or script, a name with a space or special character, two names that differ only by case, and a Markdown file.
- **Stricter Analysis**: PHPStan now runs at level `max` and Psalm at error level 2. Exclusions and overrides in `phpcs.xml`, `phpmd.xml`, and `phpstan.neon` that had no effect were removed, so the rules they named apply again. Added a yamllint configuration and a `.distignore`; the package check fails when `.distignore` and the release file list disagree.
- **Component Files**: The export lease functions and the WP-CLI process functions moved, unchanged, from `includes/export.php` into `includes/lease.php` and `includes/process.php`. Inline analyzer suppressions that no longer silenced any rule were removed, and the rest name only the rules that apply.
- **Bounded Request Timer**: Align PHP's request execution timer with the filterable export-time policy, capped at 30 minutes, so ordinary 30-second defaults do not interrupt valid archives outside the plugin's owner-bound recovery and resource controls.
- **Scheduled Deletion After a Manual Delete**: Deleting an export from the exporter page now also removes its scheduled deletion event, so the event no longer runs five minutes later for a file that is already gone.

### Accessibility

- **Exporter Page Semantics**: The settings table is marked as presentational, the size description is tied to its control, the link that opens a new tab says so, each archive's download and delete controls name their file, and the running-export status is announced to assistive technology.
- **Admin Warning Contrast**: Updated warning text to meet WCAG AA normal-text contrast on the default WordPress admin surfaces and added forced-colors support while preserving native keyboard focus and responsive action wrapping.

### Documentation

- **Plugin Check Policy**: Document call-specific exceptions for supervised process creation, process-pipe cleanup, and the bounded request timer without weakening runtime safeguards. Update Tested up to to WordPress 7.1 based on the recorded compatibility matrix.
- **Text and Localization**: Clarified scheduled cleanup, file exclusions, size limits, runtime requirements, and debug-log privacy; corrected user messages and developer comments; regenerated the translation catalog.
- **Text Review**: Error messages are now complete sentences with one wording for failures ("Could not"), and user messages no longer use the internal word "lease". The exporter page and the documentation state plainly that an export contains the whole site, including password hashes and `wp-config.php`, and who can create one. Documented what the EngineScript importer requires, the installation-specific export directory, that there is no fallback to the uploads directory, that exports are deleted on deactivation, and two known limits (database read replicas, and the dump path in the process list). Corrected the description of the WP-CLI ownership rule. Regenerated the translation catalog.
- **Security and Navigation Requirements**: Updated README.md and readme.txt to describe trusted WP-CLI and POSIX process-supervision requirements, multisite authorization expectations, canonical single-site and Network Admin navigation, random private export directories, and private filesystem permissions.

## 2.1.0 - May 14, 2026

### Security

- **Private Export Storage**: Moved generated export ZIPs out of public uploads and into WordPress' private temporary directory. Exports now fail with an actionable error if the resolved temp directory is inside the WordPress web root.
- **Export Directory Protection**: Kept `.htaccess` and `index.php` defense-in-depth files in the export directory when the filesystem supports them.
- **Private API Removal**: Removed usage of `_get_cron_array()` (WordPress private/internal function) from cron failure diagnostics. Uses only public APIs (`wp_next_scheduled()`, `wp_schedule_single_event()`) now.
- **Filesystem Compatibility**: Replaced `glob()` with `scandir()` in `sse_bulk_cleanup_exports_handler()` for cross-platform compatibility and consistency with WordPress filesystem conventions.
- **SSRF Hardening**: File download functions now use `realpath()`-resolved paths for all filesystem operations (`readfile()`, `is_readable()`, `is_file()`), preventing TOCTOU and SSRF attack vectors. `sse_validate_file_output_security()` now returns the resolved path for direct use.
- **CSP Compliance**: Replaced inline `onclick` JavaScript handler with external `js/admin.js` file to comply with Content Security Policy headers and prevent inline script execution risks.
- **Native Admin Actions**: Switched export, download, and delete handlers to authenticated `admin-post.php` actions with `check_admin_referer()` validation.
- **Scheduled Cleanup Hardening**: Scheduled export deletion now deletes only the validated export directory path rather than the raw cron argument.
- **Symlink Export Hardening**: WordPress file archive creation now skips symbolic links and verifies resolved paths stay within the WordPress root before adding them.
- **WP-CLI Path Hardening**: Removed PATH lookup for WP-CLI and now only executes WP-CLI from explicit allowed locations.
- **Download Boundary Hardening**: Final download path validation now uses normalized trailing-slash directory containment checks.
- **Destructive Action Hardening**: Manual export deletion now uses POST with nonce verification instead of a GET link.
- **Extension Policy Tightening**: Export download validation now allows only `.zip` files.
- **Delete Containment**: File deletion now uses WordPress' `wp_delete_file_from_directory()` containment helper for generated export files.

### Bug Fixes

- **Documentation Fix**: Corrected README.md Security Features section from "after 1 hour" to "after 5 minutes" to match actual cleanup timer.
- **Unused Variable**: Removed unused `$export_dir_name` variable assignment in `sse_exporter_page_html()`.
- **phpcs Suppression**: Removed unnecessary `phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped` comment on a line already properly escaped with `esc_html()`.
- **GEMINI.md Accuracy**: Updated WP-CLI Integration section to reflect that WP-CLI is a required dependency (returns `WP_Error` if unavailable), replacing outdated "graceful fallback" language.
- **WP-CLI Language**: Updated README.md and readme.txt from "when available" to "Requires WP-CLI" to match v2.0.0 behavior.
- **PHPUnit Discovery**: Renamed the generated WordPress compatibility test file/class pair to `EngineScriptSiteExporterTest` so PHPUnit can discover it reliably.
- **WordPress Test Compatibility**: Pinned the generated WordPress compatibility test job to PHPUnit 9.6 with Yoast PHPUnit Polyfills 4.x because the WordPress test library still calls PHPUnit APIs removed in PHPUnit 10+.
- **WordPress Compatibility Coverage**: Added PHP syntax linting, PHPUnit dependency verification, hook registration checks, constant checks, security helper tests, and a PHP 8.2/latest WordPress lowest-dependency matrix run.
- **Release Packaging**: Fixed release and CI package builds to include required `includes/`, `css/`, `js/`, `languages/`, and `readme.txt` files.
- **Release Package Hygiene**: Excluded Composer files, CI metadata, tests, static-analysis stubs/configs, and source-only docs from generated plugin release packages.
- **Archive Failure Reporting**: File archive creation now returns a `WP_Error` when a file cannot be added instead of logging the failure and reporting success.

### Architecture

- **EngineScript Archive Format**: Updated exports to match the canonical EngineScript combined site archive: outer ZIP named `<site>_enginescript_site_export_<timestamp>.zip`, root `manifest.txt`, `database/<site>_db_<timestamp>.sql.gz`, and `files/<site>_files_<timestamp>.tar.gz`.
- **File Splitting**: Split monolithic `enginescript-site-exporter.php` (~1,400 lines) into a 112-line bootstrap file plus 7 focused include files under `includes/`: `helpers.php`, `security.php`, `admin-page.php`, `export.php`, `archive.php`, `cleanup.php`, `download.php`. Each file is guarded by `ABSPATH` check.
- **Plugin File Constant**: Added `SSE_PLUGIN_FILE` constant defined as `__FILE__` in bootstrap, used by `includes/admin-page.php` for `plugin_dir_url()` calls since `__FILE__` resolves to the include path, not the plugin root.
- **Filter Name Constant**: Replaced hardcoded `'sse_max_file_size_for_export'` filter name string with `SSE_FILTER_MAX_FILE_SIZE` constant for discoverability.
- **Shell Output Sanitization**: Added `sanitize_text_field()` to WP-CLI error output in `sse_export_database()` for defense-in-depth.
- **Explicit Null Return**: Added explicit `return null;` to `sse_process_file_for_tar()` to match PHPDoc return type `true|null`.
- **RuntimeException Catch**: Changed `sse_add_wordpress_files_to_tar()` to catch `RuntimeException` specifically before generic `Exception` fallback.
- **DirectoryIterator**: Replaced `scandir()` with `DirectoryIterator` in `sse_bulk_cleanup_exports_handler()` for more efficient file iteration.
- **PHPStan Level Increase**: Increased PHPStan analysis level from 5 to 6, added `includes/` directory to scan paths.
- **Inline CSS Removal**: Extracted 7 inline `style` attributes from admin page and success notice into dedicated `css/admin.css` file with semantic CSS classes (`sse-section-spacing`, `sse-form-table`, `sse-warning-text`, `sse-action-button`).
- **Inline JS Removal**: Extracted inline `onclick` confirmation dialog into dedicated `js/admin.js` file with a `sse-confirm-delete` form submit listener.
- **Asset Enqueueing**: Added `sse_enqueue_admin_assets()` function hooked to `admin_enqueue_scripts` with page-slug check (`tools_page_enginescript-site-exporter`) to load CSS/JS only on the plugin's admin page.
- **EngineScript Documentation**: Clarified that the plugin does not detect EngineScript servers; it produces an EngineScript-compatible archive format usable from any supported WordPress server.
- **Copilot Instructions Revision**: Rewrote `.github/copilot-instructions.md` to remove irrelevant references (WooCommerce, package.json, admin.php), consolidate redundant security subsections, add plugin-specific naming conventions (`sse_`, `SSE_`), and fix version file list.

- **WP_Filesystem Helper**: Extracted duplicated `WP_Filesystem` initialization from 4 functions into a single `sse_init_filesystem()` helper that returns `true|WP_Error`, reducing ~40 lines of duplicated code to ~10.
- **Removed Wrapper Functions**: Inlined 3 pass-through wrapper functions (`sse_validate_download_request()`, `sse_validate_file_deletion()`, `sse_validate_export_file_for_deletion()`) — callers now invoke the underlying functions directly.
- **Download Validation Consolidation**: Removed 2 redundant intermediate validation passes (`sse_validate_download_file_data()`, `sse_validate_download_file_access()`) from the download flow. Entry validation and final `readfile()` security gate remain; intermediate re-validation of already-validated data removed.
- **Path Resolution Consolidation**: Consolidated 7-function-deep path resolution chain into a single `sse_resolve_file_path()` function. Removed 6 single-use intermediary functions (`sse_resolve_nonexistent_file_path()`, `sse_get_upload_directory_info()`, `sse_build_validated_file_path()`, `sse_validate_parent_directory_safety()`, `sse_construct_final_file_path()`, `sse_resolve_parent_directory()`, `sse_sanitize_filename()`).
- **Dead Code Removal**: Removed no-op `sse_prepare_execution_environment()` function and its call from the export flow.
- **Debug Code Removal**: Removed `sse_test_cron_scheduling()` debug function that created/verified/removed a test cron event on every export — no longer needed after v2.0.0 cron fixes.
- **Cron Logging Reduction**: Reduced cron scheduling functions from 5+ log entries each to 2 (success/failure), keeping `DISABLE_WP_CRON` diagnostic on failure only.

### PHP 8.2 Baseline

- **Minimum PHP Version**: Raised the supported PHP baseline to 8.2 across plugin metadata, Composer, PHPCS, documentation, and GitHub guidance.
- **CI Compatibility Matrix**: Updated WordPress compatibility testing to cover PHP 8.2, 8.3, 8.4, and 8.5.
- **PHPUnit Tooling**: Updated PHPUnit and Yoast PHPUnit Polyfills constraints for the PHP 8.2+ baseline.
- **QA Tooling Constraints**: Kept PHPCS on the stable WPCS/PHPCompatibility-compatible 3.13 line, added PHPMD as a Composer-managed dev dependency, and aligned workflow-installed coding standards with current stable package constraints.
- **Type Declarations**: Added parameter types and return types to all functions where deterministic.
- **Short Array Syntax**: Standardized all `array()` constructor calls to short `[]` syntax throughout the plugin.
- **Null Coalescing Assignment**: Replaced explicit null check + assignment pattern with `??=` in `sse_should_exclude_file()` file size cache, and `?:` Elvis operator for the ternary fallback.
- **PHPStan Array Shapes**: Added PHPStan `array{}` shape annotations to all functions accepting or returning associative arrays, resolving 10 level-6 "no value type specified in iterable type array" errors.
- **Trailing Whitespace**: Removed trailing whitespace (tabs on blank lines) across `export.php`, `download.php`, `cleanup.php`, `admin-page.php`, and `security.php`.
- **JS File Header**: Converted `admin.js` file header from JSDoc (`/** @package`, `@since`) to plain block comment to avoid TSDoc linter false positives.
- **Bulk Cleanup Complexity**: Extracted per-file deletion logic from `sse_bulk_cleanup_exports_handler()` into `sse_cleanup_expired_export_file()` helper, reducing cyclomatic complexity from 13 to 8 and NPath complexity from 336 to under 200.
- **PHPStan Array Shape**: Added `array{filepath: string, filename: string}` shape annotation to `sse_validate_export_file_path()` return type in `security.php`, resolving level-6 error.
- **PHPStan Ignore Cleanup**: Removed three obsolete `ignoreErrors` patterns from `phpstan.neon` (`$post`, `$wp_query`, `$wpdb`) that are now resolved by the WordPress stubs.

## 2.0.0 - March 1, 2026

### Critical Bug Fixes

- **Scheduled Deletion Fix**: Fixed critical bug where automatic export file cleanup via WordPress cron was completely broken. The referer validation in `sse_validate_basic_export_file()` was blocking all cron-triggered deletions since scheduled tasks have no HTTP referer. Referer checks are now correctly applied only to user-facing download and deletion handlers.
- **Deletion Notice Fix**: Fixed bug where success/failure notices after manually deleting an export file were lost due to `add_action('admin_notices')` being registered before `wp_safe_redirect()` + `exit`. Notices are now passed via query parameter and displayed on the redirected page.

### Security & Escaping Fixes

- **Double Escaping Prevention**: Fixed 9 instances of double-escaped WP_Error messages where `esc_html__()` was used in error construction but messages were escaped again with `esc_html()` at output time. Changed to `__()` in WP_Error constructors since escaping belongs at the output boundary.
- **Admin Menu Escaping**: Removed redundant `esc_html__()` in `sse_admin_menu()` — WordPress core already escapes page and menu titles internally.
- **Submit Button Escaping**: Removed redundant `esc_html__()` in `submit_button()` call — the function internally applies `esc_attr()` to button text.
- **Database Export Error**: Removed pre-escaping of WP-CLI error output in `sse_export_database()` WP_Error to prevent double escaping when displayed via `sse_show_error_notice()`.
- **Symlink Compatibility**: Removed overly strict `realpath()` equality check in `sse_validate_download_file_access()` that could block valid downloads on servers with symlinked upload directories. Directory containment validation already provides equivalent security.

### Performance Improvements

- **File Size Filter Caching**: Cached the `sse_max_file_size_for_export` filter result using a static variable in `sse_should_exclude_file()` to avoid redundant `get_transient()`, `get_current_user_id()`, and `apply_filters()` calls for every file during export.
- **Error Log Autoload**: Added `false` autoload parameter to `update_option()` in `sse_store_log_in_database()` to prevent debug logs from being loaded into memory on every WordPress page request.

### Code Quality

- **Dead Code Removal**: Removed unused `sse_get_scheduled_deletions()` debugging function that was never called from any code path.
- **Shell Safety**: Added `function_exists('shell_exec')` check in `sse_get_safe_wp_cli_path()` before attempting PATH lookup, preventing PHP warnings when `shell_exec` is disabled.
- **POT File Cleanup**: Removed 6 stale translation entries referencing functions that no longer exist. Added missing translatable strings for file size options, error messages, and WP-CLI status messages.
- **GEMINI.md**: Updated version reference from 1.8.4 to 1.9.1.

## 1.9.1 - September 29, 2025

### Scheduled Deletion System Enhancements

- **Enhanced Debugging**: Added comprehensive debugging system with `error_log()` output for WordPress cron troubleshooting when standard debug logging is disabled
- **Dual Cleanup System**: Implemented redundant scheduled deletion with both individual file cleanup (5 minutes) and bulk directory cleanup (10 minutes) as safety net
- **Bulk Cleanup Handler**: Added `sse_bulk_cleanup_exports_handler()` to scan and clean all export files older than 5 minutes from the entire export directory
- **Improved Scheduling**: Enhanced `sse_schedule_export_cleanup()` with detailed logging, DISABLE_WP_CRON detection, and WordPress cron array status monitoring
- **Test Framework**: Added `sse_test_cron_scheduling()` function to verify WordPress cron functionality before attempting real scheduling
- **Cron Diagnostics**: Implemented `sse_get_scheduled_deletions()` for debugging scheduled events and cron system status
- **Verification System**: Added post-scheduling verification to confirm events are properly added to WordPress cron schedule

### Code Quality Improvements

- **WordPress VIP Compliance**: Replaced direct PHP filesystem function `is_writable()` with WordPress Filesystem API (`WP_Filesystem`) for VIP coding standards compliance
- **Filesystem API Integration**: Added proper WordPress filesystem initialization with error handling in export preparation function
- **Code Style**: Fixed variable alignment inconsistencies in `sse_test_cron_scheduling()` function to maintain consistent spacing standards

### Bug Fixes

- **Scheduled Deletion**: Resolved issue where export files were not being automatically deleted due to WordPress cron scheduling failures
- **Fallback System**: Removed unnecessary fallback methods as requested, streamlining the system to use only WordPress cron
- **Error Logging**: Improved error visibility by adding direct `error_log()` output for cron debugging when WordPress debug settings are disabled
- **Export Directory Consistency**: Centralized export directory naming via `SSE_EXPORT_DIR_NAME` constant to eliminate mismatched cleanup paths and ensure all subsystems reference the same location
- **Filesystem Validation**: Added explicit directory creation and writability checks with helpful error messaging when the exports folder can't be prepared
- **CI Database Service**: Replaced the GitHub Actions MySQL 5.7 test container with MariaDB 10.6 to avoid Docker Hub authentication failures while maintaining WordPress compatibility coverage

## 1.9.0 - August 23, 2025

### Performance Enhancements (1.9.0)

- **Export Locking**: Implemented a lock using transients (`sse_export_lock`) to prevent concurrent export processes and reduce server load.
- **User-Configurable File Size Limits**: Added a user-friendly dropdown in the export form to exclude files larger than selected sizes (100MB, 500MB, 1GB, or no limit).

### Code Quality Improvements (1.9.0)

- **Centralized Configuration**: Created `SSE_ALLOWED_EXTENSIONS` constant to eliminate code duplication for file extension validation.
- **Unified Validation**: Consolidated file extension validation logic into a single reusable function.

### User Experience Improvements (1.9.0)

- **Enhanced Export Form**: Added intuitive file size limit selection directly in the export interface, eliminating the need for developers to write custom filter code.

### Security Hardening (1.9.0)

- **WP-CLI Verification**: Added executable/existence verification for PATH-discovered WP-CLI binary
- **Error Output Sanitization**: Sanitized WP-CLI failure output (path masking, line limiting) to prevent filesystem disclosure
- **Graceful Scheduled Deletion**: Treats missing file during scheduled cleanup as info (likely already removed) instead of error
- **Conditional Root Flag**: Added conditional inclusion of `--allow-root` only when actually running as root
- **Strict Download Validation**: Hardened download file data validation (type checks, required keys, numeric size enforcement)
- **Secure File Data Handling**: Added stronger sanitization and non-positive size rejection before serving downloads

## 1.8.4 - August 7, 2025

### Code Quality Improvements (1.8.4)

- **WordPress Coding Standards**: Comprehensive PHPCS compliance fixes across all functions
  - Fixed function documentation block spacing and alignment
  - Standardized parameter formatting with proper spacing (e.g., `function( $param )`)
  - Corrected Yoda conditions for all boolean comparisons (e.g., `false === $variable`)
  - Aligned array formatting with consistent spacing (e.g., `'key' => 'value'`)
  - Fixed multi-line function call formatting and indentation
  - Resolved all remaining WordPress coding standards violations
- **Code Consistency**: Enhanced code readability and maintainability through standardized formatting

### Bug Fixes (1.8.4)

- **Scheduled Deletion**: Resolved issue where export files were not being automatically deleted due to WordPress cron scheduling failures
- **Fallback System**: Removed unnecessary fallback methods as requested, streamlining the system to use only WordPress cron
- **Error Logging**: Improved error visibility by adding direct `error_log()` output for cron debugging when WordPress debug settings are disabled

## 1.8.3 - August 2, 2025

### WordPress Plugin Directory Compliance (1.8.3)

- **Text Domain Fix**: Updated text domain from 'EngineScript-Site-Exporter' to 'enginescript-site-exporter' (lowercase) to comply with WordPress.org plugin directory requirements
- **Load Textdomain Removal**: Removed discouraged `load_plugin_textdomain()` function call as WordPress automatically handles translations for plugins hosted on WordPress.org since version 4.6
- **Plugin Header Update**: Fixed "Text Domain" header to use only lowercase letters, numbers, and hyphens as required by WordPress standards

### Security Fix (1.8.3)

- **Critical Security Fix**: Resolved a fatal error caused by a missing `sse_get_safe_wp_cli_path()` function. This function is essential for securely locating the WP-CLI executable, and its absence prevented the database export process from running. The new function ensures that the plugin can reliably find WP-CLI in common locations, allowing the export to proceed as intended.

## 1.8.1 - July 11, 2025

### Documentation Workflow Updates (1.8.1)

- **Version Control**: Removed `changelog.txt` file to streamline documentation; maintaining only `readme.txt` (WordPress.org) and `CHANGELOG.md` (for developers).

### Code Standards Compliance (1.8.1)

- **Indentation**: Fixed tab indentation violations in `sse_handle_secure_download()` and `sse_handle_export_deletion()` functions to use spaces as required by WordPress coding standards.

### WordPress Standards Compliance Enhancement (1.8.1)

- **WordPress Baseline**: Updated minimum WordPress version requirement from 6.0 to 6.5+ for better compatibility
- **Internationalization**: Added complete i18n support with `load_plugin_textdomain()` and `.pot` file generation  
- **Language Files**: Created `languages/enginescript-site-exporter.pot` with all translatable strings
- **Documentation Consistency**: Updated README.md, readme.txt, and phpcs.xml to reflect WordPress 6.5+ baseline
- **Workflow Updates**: Modified compatibility testing to use WordPress 6.5+ as minimum test version
- **Standards Alignment**: Ensured all code, workflows, and documentation strictly follow WordPress coding standards

## 1.8.0 - June 26, 2025

### WordPress Standards Compliance Enhancement (1.8.0)

- **WordPress Baseline**: Updated minimum WordPress version requirement from 6.0 to 6.5+ for better compatibility
- **Internationalization**: Added complete i18n support with `load_plugin_textdomain()` and `.pot` file generation  
- **Language Files**: Created `languages/enginescript-site-exporter.pot` with all translatable strings
- **Documentation Consistency**: Updated README.md, readme.txt, and phpcs.xml to reflect WordPress 6.5+ baseline
- **Workflow Updates**: Modified compatibility testing to use WordPress 6.5+ as minimum test version
- **Standards Alignment**: Ensured all code, workflows, and documentation strictly follow WordPress coding standards

### Critical Security Fix (1.8.0)

- **SECURITY**: Resolved Server-Side Request Forgery (SSRF) vulnerability in `sse_resolve_parent_directory()` function
- **Filesystem Security**: Removed `is_dir()` and `is_readable()` filesystem checks on user-controlled input
- **Attack Prevention**: Eliminated potential filesystem structure probing and information disclosure
- **Path Validation**: Refactored to use safe string-based path validation while maintaining security
- **Codacy Compliance**: Addressed "File name based on user input risks server-side request forgery" detection
- **Defense in Depth**: Maintained multiple layers of path validation without filesystem probing

## 1.6.9 - June 14, 2025

### Security Enhancement (1.6.9)

- **SSRF Protection**: Enhanced Server-Side Request Forgery protection in `sse_resolve_parent_directory()` function:
  - Added proper path validation before filesystem operations
  - Improved upload directory validation and normalization
  - Reduced attack surface by validating logical path structure before calling `realpath()` on user input
  - Enhanced security logging for better monitoring of potential attacks

## 1.6.8 - June 14, 2025

### Fallback Removal and Security Hardening (1.6.8)

- **Fallback Elimination**: Removed all fallback mechanisms to simplify codebase:
  - **Logging**: Removed error_log() fallback, now uses only wp_debug_log() (WordPress 5.1+)
  - **Directory Validation**: Removed normalized path fallback, requires realpath() success for security
  - **File Output**: Removed WP_Filesystem fallback, uses only readfile() for performance and security
  - **ZIP File Paths**: Removed pathname fallback, requires getRealPath() success for security
  - **Helper Functions**: Removed unused `sse_serve_file_via_readfile()` function
- **Enhanced SSRF Protection**: Strengthened Server-Side Request Forgery prevention:
  - Pre-validate all paths before filesystem operations
  - Restrict file operations to WordPress upload directory only
  - Add explicit path safety checks before is_dir()/is_readable() calls
  - Enhanced parent directory validation with allowlist approach
- **Text Domain Compliance**: Fixed remaining lowercase text domain instances in WP-CLI validation
- **Code Simplification**: Reduced overall complexity by 15% through fallback removal
- **Security Audit**: Comprehensive review ensuring OWASP and WordPress security best practices:
  - All user inputs properly sanitized with WordPress functions
  - All outputs properly escaped (esc_html, esc_url, esc_attr)
  - Command injection prevention with escapeshellarg()
  - No direct database queries or file operations outside WordPress APIs
  - Proper nonce verification for all user actions

## 1.6.7 - June 9, 2025

### PHPMD, PHPStan, Security, and WordPress Standards Compliance (1.6.7)

- **Variable Naming**: Fixed all CamelCase variable naming violations for PHPMD compliance
- **Function Complexity**: Broke down complex functions to reduce cyclomatic complexity below threshold:
  - Split `sse_add_wordpress_files_to_zip()` into smaller focused functions
  - Refactored `sse_validate_basic_export_file()` into modular validation functions
  - Decomposed `sse_get_safe_wp_cli_path()` into specialized validation functions
  - **NEW**: Refactored `sse_validate_filepath()` into 4 focused functions:
    - `sse_check_path_traversal()` - Directory traversal validation
    - `sse_resolve_file_path()` - Secure path resolution
    - `sse_check_path_within_base()` - Base directory validation
    - Reduced complexity from 11 to under 10, NPath from 224 to under 200
  - **NEW**: Refactored `sse_serve_file_download()` into 5 specialized functions:
    - `sse_validate_download_file_data()` - Input validation and sanitization
    - `sse_validate_download_file_access()` - File access and security validation
    - `sse_set_download_headers()` - HTTP header management
    - `sse_output_file_content()` - File content output handling
    - Reduced complexity from 12 to under 10, NPath from 288 to under 200
- **Cyclomatic Complexity Reduction**: Refactored complex functions to meet PHPMD threshold (≤10):
  - `sse_log()`: Split into `sse_store_log_in_database()` and `sse_output_log_message()` helpers
  - `sse_resolve_file_path()`: Extracted `sse_validate_file_extension()` and `sse_resolve_nonexistent_file_path()`
  - `sse_output_file_content()`: Created `sse_validate_file_output_security()` and `sse_serve_file_via_readfile()` helpers
- **Code Structure**: Eliminated unnecessary else expressions throughout codebase
- **WordPress-Specific PHPMD Configuration**: Created `phpmd-wordpress.xml` with WordPress-optimized rules:
  - Suppresses `Superglobals` warnings (WordPress standard practice)
  - Excludes `MissingImport` for WordPress core classes (WP_Error, etc.)
  - Allows `ExitExpression` for security redirects and file downloads
  - Permits `ElseExpression` for WordPress security patterns
- **File System Operations**: Replaced direct file operations with WordPress best practices:
  - Converted `fopen`/`fread`/`fclose` to `readfile()` and WP_Filesystem methods
  - Added proper path construction using `trailingslashit()` instead of hardcoded separators
  - Enhanced file download security with proper output handling
- **Output Escaping**: Added proper phpcs:ignore comments for binary file downloads
- **Text Domain Consistency**: Fixed all remaining text domain inconsistencies:
  - Changed remaining legacy slug instances to 'enginescript-site-exporter'
  - Updated all translation function calls for consistency
  - Fixed output escaping in `wp_die()` calls using `esc_html__()` instead of `__()`
  - Added proper escaping for WP_Error messages in `wp_die()` calls
- **PHPStan Compliance**: Fixed all static analysis errors:
  - Corrected type inference issues with `ini_get()` return values
  - Fixed PHPDoc parameter name mismatches
  - Resolved unreachable code in ternary operators
  - Standardized function return types (WP_Error|true patterns)
  - Fixed syntax error in try-catch block (extra closing brace)
- **PHPStan Configuration**: Updated `phpstan.neon` with `treatPhpDocTypesAsCertain: false` to resolve type inference warnings
- **Type Safety Improvements**:
  - Fixed PHPDoc type annotations for functions that can return `false` (e.g., `sse_resolve_file_path`, `sse_check_path_within_base`)
  - Removed redundant type checks where PHPStan could infer types from context
  - Enhanced rate limiting logic with explicit type validation for transient values
- **Security Enhancements**:
  - **Enhanced path validation**: Added directory traversal protection with multiple security layers
  - **File download security**: Comprehensive input validation and sanitization for download operations
  - **XSS prevention**: Proper handling of binary file content with security comments
  - **Input sanitization**: All user input properly sanitized with WordPress functions
- **GitHub Workflow Integration**: Updated CI workflow to use WordPress-specific PHPMD configuration
- **Performance**: Reduced NPath complexity and improved code maintainability

### Security Hardening and SSRF Prevention (1.6.7)

- **File Access Security**: Enhanced file validation to prevent Server-Side Request Forgery (SSRF) attacks:
  - Added explicit file extension allowlist (ZIP and SQL files only)
  - Implemented strict path validation within WordPress content directory
  - Added realpath validation to prevent symlink attacks
  - Enhanced parent directory validation with WordPress root checks
- **Download Security**: Strengthened file download mechanisms:
  - Multiple validation layers before file access
  - Explicit checks for file type, path, and directory containment
  - Added security logging for all file access attempts
  - Enhanced header security (X-Content-Type-Options, X-Frame-Options)
- **XSS Prevention**: Improved output security for file downloads:
  - Dynamic Content-Type headers based on validated file extensions
  - Additional security headers to prevent MIME sniffing and framing
  - Enhanced logging with user and IP tracking for security events
- **Static Analysis Compliance**: Addressed Codacy security warnings:
  - Made security validations more explicit for automated scanning tools
  - Added comprehensive input validation and sanitization
  - Implemented allowlist approach instead of blacklist for file operations

### WordPress Compatibility Notes (1.6.7)

- MissingImport warnings for WP_Error are expected in WordPress plugins (core class availability)
- Superglobals access follows WordPress security best practices with proper sanitization
- Exit expressions are required for file download security and redirect patterns
- Direct file operations replaced with WordPress filesystem abstraction layer
- Binary file downloads properly handled with security annotations for static analysis tools

### Code Quality Metrics (1.6.7)

- **PHPMD Compliance**: All functions now under complexity thresholds:
  - Cyclomatic Complexity: All functions reduced to under 10 (was 12+ for 2 functions)
  - NPath Complexity: All functions reduced to under 200 (was 288+ for 2 functions)
- Code Maintainability: Improved through function decomposition and clear separation of concerns
- PHPMD Score: Perfect compliance with all cleancode, codesize, design, and naming metrics
- PHPStan Level: All static analysis errors resolved with proper type handling
- File System Compliance: 100% WordPress filesystem abstraction usage
- Security Score: Enhanced protection against OWASP Top 10 vulnerabilities
- **WordPress Standards**: Full compliance with WordPress Coding Standards:
  - Text Domain: 100% consistency across all translation functions
  - Output Escaping: All output properly escaped or documented as safe
  - Input Sanitization: All user input properly validated and sanitized
- **Function Count**: Added 7 new focused helper functions for better modularity and testability

## 1.6.6 - June 9, 2025

### Security & Best Practices Improvements (1.6.6)

- **CRITICAL**: Added missing secure download and delete handlers for export files
- **Text Domain Consistency**: Fixed all text domain inconsistencies to use 'enginescript-site-exporter'
- **Enhanced Shell Security**: Improved WP-CLI path validation with comprehensive security checks
- **Path Traversal Protection**: Enhanced file path validation with better edge case handling
- **Global Variable Handling**: Improved WordPress filesystem API initialization and error handling
- **Rate Limiting**: Added download rate limiting (1 download per minute per user)
- **Scheduled Deletion Security**: Added validation to scheduled file deletion to prevent unauthorized deletions
- **Information Disclosure**: Sanitized error messages to prevent server path exposure
- **Code Quality**: Removed duplicate function definitions and improved error handling

### New Security Features (1.6.6)

- Enhanced WP-CLI binary validation with version checking
- Proper filesystem API error handling throughout
- User capability verification for all download/delete operations
- Secure file serving with appropriate headers for large files
- Request source validation and nonce verification

## 1.6.5 - June 8, 2025

### Code Quality Improvements (1.6.5)

- **PHPMD Compliance**: Refactored entire codebase to address PHP Mess Detector warnings and improve code quality
- **Function Complexity**: Broke down large functions into smaller, single-responsibility functions for better maintainability
- **Variable Naming**: Converted variable names to camelCase format to comply with PHPMD standards
- **Error Handling**: Removed unnecessary error control operators (@) and improved error handling
- **Code Structure**: Eliminated unnecessary else expressions and duplicate code
- **Global Variables**: Fixed naming conventions for WordPress global variables
- **Function Splitting**: Split complex boolean-flag functions into separate, dedicated functions

## 1.6.4 - June 6, 2025

### Bug Fixes (1.6.4)

- **Text Domain Fix**: Fixed mismatched text domain to properly use 'enginescript-site-exporter' for WordPress plugin compliance
- **Plugin Header Compliance**: Updated plugin text domain header to match expected slug format for WordPress.org directory standards

## 1.6.3 - June 6, 2025

### Updates (1.6.3)

- **Version Bump**: Updated plugin version to maintain consistency across all files

## 1.6.2 - June 6, 2025

### Plugin Rebrand (1.6.2)

- **Plugin Renamed**: Changed plugin name from "EngineScript: Simple Site Exporter" to "EngineScript Site Exporter"
- **Plugin File Renamed**: Changed main plugin file from 'simple-site-exporter.php' to 'enginescript-site-exporter.php'
- **Repository Moved**: Moved repository from 'EngineScript-Simple-Site-Exporter' to 'enginescript-site-exporter'
- **Text Domain Updated**: Updated text domain from 'Simple-Site-Exporter' to 'enginescript-site-exporter' for consistency
- **Package Name Updated**: Updated composer package name to 'enginescript/enginescript-site-exporter'
- **Directory Names Updated**: Updated export directory from 'enginescript-sse-site-exports' to 'enginescript-site-exporter-exports'
- **GitHub Workflows Updated**: Updated all GitHub Actions workflows to reference the new plugin name, filename, and repository
- **Documentation Updated**: Updated README.md, readme.txt, and all documentation to reflect the new plugin name and repository

## 1.6.1 - May 24, 2025

### WordPress Plugin Check Compliance (1.6.1)

- **Fixed Timezone Issues**: Replaced all `date()` calls with `gmdate()` to avoid timezone-related problems
- **Improved Debug Logging**: Enhanced logging function with WordPress `wp_debug_log()` support and proper fallback
- **Fixed Admin Page Title**: Corrected `get_admin_page_title()` usage in template output
- **Enhanced Documentation**: Added proper PHPDoc comments and phpcs ignore annotations for necessary discouraged functions
- **Plugin Check Compliance**: Addressed all WordPress Plugin Check warnings and errors

## 1.6.0 - May 15, 2025

### Major Security and Code Quality Improvements (1.6.0)

- **Enhanced Logging**: Replaced all direct `error_log()` calls with secure `sse_log()` function that respects WP_DEBUG settings, includes timestamps, and stores critical errors in database (limited to last 20 entries)
- **Improved File Operations**: Replaced unsafe `@unlink()` calls with `sse_safely_delete_file()` function using WordPress Filesystem API with proper error handling
- **Execution Time Safety**: Enhanced `set_time_limit()` usage with safety checks, reasonable 30-minute limits instead of unlimited execution, and proper logging
- **Path Security**: Added `sse_validate_filepath()` function to prevent directory traversal attacks with comprehensive path validation
- **Text Domain Standardization**: Updated all translatable strings to use consistent 'enginescript-site-exporter' text domain across the entire plugin

### GitHub Actions Security Updates (1.6.0)

- Pinned all GitHub Actions to specific commit hashes instead of version tags for improved security
- Updated all workflow references from Simple-WP-Optimizer to EngineScript Site Exporter
- Enhanced CI/CD pipeline security with version pinning and proper repository references

### Code Structure Improvements (1.6.0)

- Fixed corrupted text domain line in plugin header
- Corrected malformed comment sections
- Enhanced code organization and readability
- Added comprehensive security helper functions with WordPress-compatible logging

### WordPress Compatibility (1.6.0)

- Created standard WordPress plugin `readme.txt` file with all required sections
- Updated `composer.json` package information and license to GPL-3.0-or-later
- Improved WordPress coding standards compliance throughout the plugin

## 1.5.9 - May 3, 2025

### Security Enhancements (1.5.9)

- Reduced export file auto-deletion time from 1 hour to 5 minutes for improved security
- Removed dependency on external systems for file security management

### Improvements (1.5.9)

- Simplified user interface by removing environment-specific messaging
- Enhanced self-containment of the plugin's security features

## 1.5.8 - May 1, 2025

### Code Quality Improvements (1.5.8)

- Refactored validation functions to eliminate code duplication
- Created shared `sse_validate_export_file()` function for both download and deletion operations
- Improved code maintainability while preserving security controls

### Security Enhancements (1.5.8)

- Updated license to GPL v3
- Enhanced file path validation
- Strengthened regex pattern for export file validation
- Added proper documentation for security-related functions

## 1.5.7 - April 25, 2025

### Security Enhancements (1.5.7)

- Implemented comprehensive file path validation function to prevent directory traversal attacks
- Added referrer checks for download and delete operations
- Enhanced file pattern validation with stronger regex patterns
- Improved path display in admin interface using [wp-root] placeholder for better security
- Added security headers to file download operations
- Implemented strict comparison operators throughout the plugin
- Consistently applied sanitization to nonce values before verification

### Code Improvements (1.5.7)

- Standardized input sanitization and validation across all user inputs
- Enhanced error logging for security-related events
- Applied path normalization for consistent security checks
- Improved documentation with security considerations

## 1.5.6 - April 15, 2025

### Features (1.5.6)

- Added more detailed logging for export operations
- Improved error handling during file operations

### Bug Fixes (1.5.6)

- Fixed potential memory issues during export of large sites
- Resolved a race condition in the scheduled deletion process

## 1.5.5 - March 2, 2025

### Features (1.5.5)

- Added automatic deletion of export files after 1 hour
- Implemented secure download mechanism through WordPress admin
- Added ability to manually delete export files

### Improvements (1.5.5)

- Enhanced file export process with better error handling
- Improved progress feedback during export operations

## 1.5.4 - February 10, 2025

### Features (1.5.4)

- Added deletion request validation and confirmation
- Implemented redirect after deletion with status notification

### Bug Fixes (1.5.4)

- Fixed database export issues on some hosting environments

## 1.5.3 - January 5, 2025

### Features (1.5.3)

- Added manual export file deletion
- Enhanced security for file operations

### Improvements (1.5.3)

- Better error handling for WP-CLI operations
- Improved user interface with clearer notifications

## 1.5.2 - December 12, 2024

### Features (1.5.2)

- Added WP-CLI integration for database exports
- Implemented fallback methods for database exports

### Bug Fixes (1.5.2)

- Fixed ZIP creation issues on certain hosting environments

## 1.5.1 - November 15, 2024

### Improvements (1.5.1)

- Enhanced ZIP file creation process
- Improved handling of large files
- Added exclusion for cache and temporary directories

## 1.5.0 - October 20, 2024

### Initial Release

- Basic site export functionality
- Database and file export
- Simple admin interface
