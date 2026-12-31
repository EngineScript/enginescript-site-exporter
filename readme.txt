=== EngineScript Site Exporter ===
Contributors: enginescript
Tags: backup, export, migration, site export, database export
Requires at least: 7.0
Tested up to: 7.2
Stable tag: 2.2.2
Requires PHP: 8.3
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Export your entire WordPress site as a secure downloadable EngineScript-compatible ZIP archive.

== Description ==

EngineScript Site Exporter lets authorized WordPress administrators export the database and eligible files under the WordPress installation directory for migration or backup. File exclusions and resource limits apply; verify the archive before relying on it as a backup.

Key features:
* One-Click Export: Start a site export from the WordPress admin page
* EngineScript Archive Format: Creates the combined ZIP format accepted by EngineScript's current vhost-import.sh
* Database Export: Includes a gzip-compressed database dump in your export
* Automatic Cleanup: Schedules export deletion for 2 hours after creation
* Secure Downloads: All exports use WordPress security tokens for protected access
* Background Export: Runs apart from the web request, so request time limits do not stop a long export
* WP-CLI Integration: Requires WP-CLI, which runs the export and dumps the database
* Export Management: Download or manually delete export files as needed
* EngineScript Import Compatibility: Produces the archive layout used by EngineScript's import tools

This plugin does not detect or require an EngineScript server. It can run on standard WordPress installations, while the generated archive format is designed for the EngineScript LEMP server import workflow:

* Compatible Exports: Exports use the ZIP container expected by EngineScript's site import tools
* Streamlined Migrations: Export from a WordPress site that meets the requirements below for import into an EngineScript-powered server
* Format Optimization: The bundle layout matches EngineScript's manifest.txt plus compressed database/files archive format

The export format matches EngineScript's canonical combined site archive:

`manifest.txt`
`database/<site>_db_<timestamp>.sql.gz`
`files/<site>_files_<timestamp>.tar.gz`

The downloaded ZIP is named `<site>_enginescript_site_export_<timestamp>.zip`.

== Installation ==

1. Upload the plugin files to the `/wp-content/plugins/enginescript-site-exporter` directory, or install the plugin through the WordPress plugins screen directly.
2. Activate the plugin through the 'Plugins' screen in WordPress.
3. On a single-site installation, navigate to Tools → Site Exporter. On multisite, use Settings → Site Exporter in Network Admin.
4. Click the "Export Site" button to create a site archive. The export runs in the background, and the page shows when it has ended.

Exports require 64-bit PHP 8.3 or higher with ZipArchive and gzip (zlib) support, plus direct local filesystem access through the WordPress Filesystem API and a private writable temporary directory outside every web-served directory (the WordPress directory, the content and uploads directories, and the document root).

Exports also require a POSIX host with PHP's POSIX functions, trusted `setsid` and `sh` executables in `/usr/bin` or `/bin`, and WP-CLI at a trusted configured path. These prerequisites let the exporter stop the complete WP-CLI/database-client process group on failure, on timeout, or when the export process is killed; unsupported hosts fail closed before process launch.

== Frequently Asked Questions ==

= Who can create an export, and what does it contain? =

On a single site, any user with the `manage_options` capability, which by default means every administrator. On a multisite network, only a super admin or a user with `manage_network_options`. There is no separate export capability and no second confirmation.

An export contains the whole site: every eligible file under the WordPress directory, including `wp-config.php` when it is stored there, and the complete database, including user password hashes and every secret stored in the options. Treat an export like the server itself, and give that capability only to people you would trust with it.

= How large of a site can I export? =

Default limits are 250,000 source entries, 50 GiB of source data, 100 GiB of generated files, 30 minutes of processing time, and a 1 GiB free-disk reserve. Entries that the files archive leaves out do not count as source entries, but the time and free-disk limits also apply while it passes over them. Server administrators can tune the export filters. The per-file size selector does not disable these overall limits.

= Do I have to keep the page open during an export? =

No. The export runs in the background, in a WP-CLI process of its own, so the time limits that the web server and PHP set for a request do not stop it. The page shows the current step and reloads when the export has ended. You can close the page and come back later. If the process is stopped, for example by a server restart, the page says so, the unfinished files are removed, and you can start a new export.

= Where are the export files stored? =

Exports are stored in WordPress' temporary directory, in a directory whose name is specific to the installation:
`<temp-dir>/enginescript-site-exporter-exports-<16 characters>/`

Each export is written inside a random private child directory with private filesystem permissions. The plugin refuses to export if the temporary directory resolves inside a web-served directory: the WordPress directory, the content or uploads directory, or the document root. In that case, define `WP_TEMP_DIR` in `wp-config.php` as a private writable path outside the web root. The plugin does not fall back to the uploads directory.

= When are export files deleted? =

The plugin schedules deletion for 2 hours after creation, which leaves time to notice that a long export has finished and to download it, but limits how long sensitive data remains on the server. Actual deletion depends on WordPress cron running successfully, so it may occur later. Download the archive promptly and delete it manually when finished. If `DISABLE_WP_CRON` is enabled, configure an external cron runner. Deactivating the plugin deletes every export at once, because an inactive plugin can no longer delete them.

= Can I create multiple exports? =

Yes, sequentially. Only one export can run at a time within a single-site installation or the current multisite network. Each export uses a separate random private directory. The one-at-a-time rule relies on a database lock and on reading the current state of the database, so it is not supported on installations that send reads to database replicas.

= Can visitors use the site during an export? =

Yes. The database dump does not lock the tables. InnoDB tables, the default type, are read from one consistent snapshot. Changes made during the dump to tables of another type, such as MyISAM, can be partly included. The files are archived after the database, so a file that is added or changed during the export can be newer than the database dump.

= Does this include my themes and plugins? =

The export includes eligible themes, plugins, uploads, and other files under the WordPress installation directory, plus the database dump. It skips symbolic links, unreadable entries, special files such as sockets and named pipes, version-control directories (`.git`, `.svn`, `.hg`), selected cache and temporary paths, certain hidden files, and files excluded by the chosen per-file size limit. Files outside that directory, such as a parent-directory `wp-config.php`, are not included. On multisite, the export covers the network database and shared installation, not just one blog.

= What information is logged? =

The plugin stores up to 20 records in the database, for a single site or for a whole multisite network: each export, download, and deletion, and any error or security event. A record holds the time, the type, the message, and the user ID. No IP address is stored. Stored messages redact local absolute paths and are limited to 1,000 bytes. These records are kept whether or not debug logging is on, and the exporter page shows them. Their text is in English. When both `WP_DEBUG` and `WP_DEBUG_LOG` are enabled, the plugin also writes diagnostic messages to the WordPress debug log.

Database records older than seven days are removed when housekeeping, recovery, or a later log write runs; cron delays can extend that period. The WordPress debug log is separate: messages there can include local paths, though never the random name of a private export directory, and its retention and access controls are managed by the host. While the database is dumped, other local users of the server can see the path of the dump, which includes the private directory name, in the process list; they still cannot read the directory or its files. Review and redact logs before sharing them.

= What does the EngineScript importer need from an export? =

EngineScript's `vhost-import.sh` finds the site through a `wp-config.php` inside the files archive. An export from a site that keeps `wp-config.php` above the WordPress directory is still a complete backup, but the importer stops on it, and the exporter page warns about it. `manifest.txt` also records `home_url`, `site_url`, `table_prefix`, and `wp_config_in_archive`. `home_url` and `site_url` are the addresses stored in the `home` and `siteurl` options (`WP_HOME` and `WP_SITEURL` when `wp-config.php` defines them), and the importer reads the site address and table prefix from the manifest, so neither constant is needed.

EngineScript only hosts sites at the root of their domain, such as `https://example.com`. A site with a path in its Site Address or WordPress Address, such as a site in `/blog` or WordPress in its own `/wp` folder, cannot be exported: the exporter page shows an error in place of the export form. A site at `www.example.com` can be exported, and EngineScript's importer offers to move it to `example.com` or to keep `www`.

= Can I use this plugin with non-EngineScript servers? =

Absolutely. The plugin does not require an EngineScript server; it creates an archive format designed for EngineScript's importer.

= Will this work on shared hosting environments? =

It can, provided the host meets the PHP, POSIX process-supervision, WP-CLI, and private temporary-directory requirements above. Hosts that disable the required process functions or do not provide a trusted `setsid` executable are not supported. Large sites may also encounter host-specific memory or storage limits.

== License ==

This plugin is licensed under the GPL v3 or later.

This program is free software: you can redistribute it and/or modify
it under the terms of the GNU General Public License as published by
the Free Software Foundation, either version 3 of the License, or
(at your option) any later version.

This program is distributed in the hope that it will be useful,
but WITHOUT ANY WARRANTY; without even the implied warranty of
MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
GNU General Public License for more details.

You should have received a copy of the GNU General Public License
along with this program.  If not, see <https://www.gnu.org/licenses/>.

== Changelog ==

Released entries describe their historical versions, including earlier tool results and security claims. They are not guarantees about the current build; see the current installation instructions and FAQs for supported behavior.

= Unreleased =
* **Feature**: The plugin finds the export files that version 2.1.0 left in the temporary directory, warns administrators on the exporter page and the Plugins screen, and deletes them after seven days, or at once with a button

= 2.2.2 =
* **Change**: The question before an export is deleted names the file
* **Change**: A spinner shows that the page is following a running export
* **Change**: The security notice stands below the list of exports, above the "Export Site" button, no longer in one red paragraph at the bottom of the page
* **Fix**: When your login expires while an export runs, the page says that it can no longer follow it and asks you to reload it; before, it kept saying that an export is running
* **Fix**: The lists of exports and of recent activity fit a phone's screen; before, the page was wider than the screen and the buttons were outside it

= 2.2.1 =
* **Accessibility**: Voice control software can use the "Download Export File" and "Delete Export File" buttons by the text they show; before, their hidden names did not contain it

= 2.2.0 =
* **Feature**: The export runs in the background, in a WP-CLI process of its own, so the web server's and PHP's request time limits no longer stop the export of a large site. The page shows the current step and reloads when the export has ended; it can be closed in the meantime
* **Change**: A finished export is deleted 2 hours after its creation, no longer after 5 minutes, so that there is time to notice and download it
* **Fix**: An export whose process was killed is noticed at the next page view: the page says so, the files are removed, and a new export can start at once
* **Fix**: Scheduled deletion works when a system cron job runs WordPress cron and command-line PHP uses another temporary directory than the website; before, the export stayed on the server
* **Fix**: The end of an export no longer removes tasks that WordPress scheduled while the export ran, such as a post to publish; this affected sites without a persistent object cache
* **Fix**: On multisite, the Recent Activity list holds the exports, downloads, and deletions of the whole network; before, those made through the address of a site other than the main one did not appear. The network's list starts empty
* **Fix**: The database dump no longer locks the tables, so visitors can place orders, comment, and log in while a large site is exported. InnoDB tables are read from one consistent snapshot; changes made during the dump to tables of another type, such as MyISAM, can be partly included
* **Security**: The files archive leaves out files and directories whose names contain a backslash, and the success notice counts them; on Linux such a name, like `a\..\..\etc\passwd`, could put a readable file from outside the WordPress directory into the archive, because the backslash was turned into a path separator after the containment check
* **Security**: An existing export directory that another user owns is refused before its permissions are changed, so a local user cannot keep access to the export directory when PHP runs as root
* **Security**: The archive list, downloads, deletions, cleanup, recovery, deactivation, and uninstall also refuse an export directory that is a symbolic link or that another user owns; in a shared temporary directory, a local user could recreate the directory to have a planted archive offered as an export, or lead cleanup to delete files outside it. WordPress cron and WP-CLI must run as the website's own user, not root, to delete its exports
* **Security**: The archive list, downloads, and deletions also refuse an export directory that other users can write to, and an archive that belongs to another user, so a local user cannot have a planted archive offered as an export
* **Security**: The owner check reads the owner of the path itself, not of a symbolic link's target
* **Security**: The name of the database lock that guards the start of an export depends on the site's secret salts and database name, so another account on the same database server cannot work it out and block exports
* **Security**: The files archive checks each file again after opening it, so a directory that another user of the server replaces with a symbolic link during the export cannot bring in a file from outside the WordPress directory; a file that keeps changing is left out and counted, and a named pipe no longer stops the export
* **Security**: WP-CLI gets only the `PATH` directories that other local users cannot write to, so another user of the server cannot plant a `php` or database client program that then runs as the web server's user; PHP and the database client must be in a directory that passes this check
* **Security**: WP-CLI and every directory above it must be owned by root or by the user PHP runs as; a read-only file of another user no longer passes, because its owner can make it writable again and change it. The directories that hold a symbolic link to WP-CLI are checked too
* **Security**: When the server kills the PHP process during the database dump, WP-CLI and the database client stop at once; before, they continued without the time, size, and free-space limits until the dump was complete
* **Security**: The time limit, lock, and free disk space are also checked while the files archive passes over entries that it leaves out, so a very large number of links or cache files can no longer keep an export running past its time limit
* **Documentation**: The README no longer says that another local user cannot predict the export directory's name, and recommends a private `WP_TEMP_DIR` on a server with other local users
* **Architecture**: The WP-CLI identity check no longer tests for device and inode fields that a successful `stat()` always returns; a failed `stat()` is still refused, and behavior is unchanged

= 2.1.3 =
* **Fix**: `manifest.txt` records the site's stored addresses (the `home` and `siteurl` options) as `home_url` and `site_url`, in place of `home_url()` and `site_url()`, which take the scheme of the admin page and pass through plugin filters; the warning that neither `WP_HOME` nor `WP_SITEURL` is defined was removed, because EngineScript's importer reads the address from the manifest
* **Fix**: A site whose Site Address or WordPress Address has a path (a site in `/blog`, or WordPress in its own `/wp` folder) is no longer exported, because EngineScript only hosts sites at the root of their domain; the exporter page shows an error in place of the export form
* **Compatibility**: "Tested up to" is declared only in `readme.txt`, not in the plugin header, as Plugin Check 2.2 requires
* **Compatibility**: Raise the minimum WordPress version to 7.0, the version Jetpack requires, and the minimum PHP version to 8.3 (PHP 8.2 reaches end of life on December 31, 2026)
* **Architecture**: The plugin's PHP functions, constants and global variables now start with `esse_` or `ESSE_` in place of `sse_` or `SSE_`, and `ES_SITE_EXPORTER_VERSION` is now `ESSE_VERSION`; the `sse_` filters, the `SSE_WP_CLI_PATH` constant, the stored option, the scheduled events, and the admin actions keep their names
* **Architecture**: Cleanup no longer looks in the fixed-name export directory used before 2.1.1; if `enginescript-site-exporter-exports` still exists in the temporary directory after an update from 2.1.0 or earlier, delete it by hand
* **Architecture**: Downloads, deletions, and the archive list check each file name once, and every containment check uses one path comparison; what is accepted or refused is unchanged, and the checks against a file replaced during a download stay
* **Architecture**: The HTTPS and importer warnings use WordPress's `wp_admin_notice()`, with unchanged markup; PHP 8 forms (`match`, `str_ends_with()`, arrow functions) replace older code
* **Architecture**: Static analysis runs on Psalm 7; six redundant `(string)` casts of request values are removed. Behavior is unchanged
* **Architecture**: The admin stylesheet follows WordPress's CSS coding standards; it looks the same

= 2.1.2 =
* **Architecture**: Request values and three WordPress return values are narrowed to their expected type before they are used; behavior is unchanged

= 2.1.1 =
* **Architecture**: Use WordPress directory-list entry fields directly instead of redundant type checks and array-key casts, retaining failed-read handling and cleanup safety checks
* **Compatibility**: Update Tested up to to WordPress 7.1 based on the recorded compatibility matrix; document call-specific Plugin Check exceptions for supervised process creation, process-pipe cleanup, and the bounded request timer without weakening runtime safeguards
* **Security**: Refresh executable metadata before identity checks, verify root-owned executables by native numeric UID, retain PHP 8.2 child exit status across group-liveness polls, cap each diagnostic read at 32 KiB, reject non-removable download output buffers without emitting cleanup warnings, and stop the owned WP-CLI/database-client POSIX process group on failure or timeout
* **Security**: On multisite, exporter page access, export creation, secure download, and manual delete now require a super admin or `manage_network_options`; single-site installs continue to require `manage_options`
* **Security**: Exports are staged in random private child directories with symlink/pre-existing directory rejection and enforced `0700` directory permissions
* **Security**: Export artifacts now use private umask handling plus WordPress Filesystem-backed `0600` chmod verification for database dumps, compressed payloads, file archives, manifests, final ZIPs, and protection files
* **Security**: WP-CLI discovery now prefers `/usr/local/bin/wp` and `/usr/bin/wp`; alternate executables must be explicitly configured and pass ownership/writable-mode checks
* **Security**: Generated download and delete actions include the private export directory identifier in request data and nonce actions
* **Security**: WP-CLI database exports now use shell-free argument execution with executable identity checks, live output monitoring, remaining-budget-derived timeouts, and bounded graceful/forced termination
* **Security**: Download, deletion, and cleanup routes now require generated private directories; downloads stream an identity-checked open handle only after all output buffers are cleared
* **Security**: Replaced the transient export lock with a renewable owner-bound current-site or current-network lease plus byte-exact release and scheduled stale recovery
* **Security**: Added filterable aggregate entry, source-byte, generated-byte, elapsed-time, and free-disk limits with live SQL, gzip, TAR, and ZIP accounting
* **Privacy**: Stored security/error logs now validate record shape, redact local paths, expire after seven days through recurring housekeeping, and remain capped at 20 entries
* **Cleanup**: Bulk cleanup excludes the active lease directory, immediate failure cleanup removes newly created staging directories, and owner-bound recovery removes interrupted private staging directories through containment-checked deletion
* **Cleanup**: Deleting an export from the exporter page now also removes its scheduled deletion event, so the event no longer runs five minutes later for a file that is already gone
* **Architecture**: Replaced direct file metadata checks, generated artifact verification, export cleanup directory scans, and filename basename extraction with WordPress Filesystem API methods and native WordPress helpers where available
* **Architecture**: Export operations now require WordPress' direct local filesystem transport and cleanup cron scheduling records native `WP_Error` diagnostics
* **Architecture**: Filesystem and database callers now use typed WordPress boundary accessors, including the native `%i` database-table identifier placeholder, instead of rereading mixed globals
* **Architecture**: The exporter remains beneath Tools on single-site installations and appears only beneath Settings in Network Admin on multisite; redirects and page-scoped assets use the matching canonical WordPress admin contract
* **Performance**: The files archive is now written in one pass straight into a gzip stream instead of through PharData; each file is read once, no uncompressed copy is staged, and the PHP Phar extension is no longer required
* **Security**: A file whose path is longer than 100 bytes, which any user who can upload media could create, no longer stops the export
* **Security**: The check of a private export directory name no longer accepts a name that ends in a line break
* **Security**: The lease lock is now taken on single sites too; an invalid or duplicate lease row is removed at the next export attempt, never a valid unexpired one; a backward clock step can no longer block exports; the lease is decoded with classes disallowed, and scheduled handlers check their stored argument
* **Security**: The download and delete handlers no longer rewrite the requested file name before validating it
* **Privacy**: Exports, downloads, and deletions are now recorded with time and user whether or not debug logging is on; the client IP address is no longer stored
* **Architecture**: An unopenable directory is skipped instead of stopping the export; `.git`, `.svn`, and `.hg` contents are left out; a file named `0` is kept; only regular files are archived; free space is measured on the archive's volume; skipped entries are counted
* **Architecture**: The per-file size limit travels with the export request, and only the sizes offered on the form are accepted before the `sse_max_file_size_for_export` filter
* **Architecture**: Archive names use the site's host unchanged (`www.example.com`, not `www.example_.com`); `manifest.txt` gains `home_url`, `site_url`, `table_prefix`, and `wp_config_in_archive` lines after the unchanged existing ones
* **Compatibility**: The exporter page warns when `wp-config.php` is outside the WordPress directory or neither `WP_HOME` nor `WP_SITEURL` is defined, which the EngineScript importer requires; a missing `disk_free_space()` is reported before the export starts
* **Architecture**: A WP-CLI executable that fails a safety check is reported with that reason; removed dead and legacy code with no behavior change
* **Bug Fix**: An export of a site with a small database could fail about one time in twenty with "WP-CLI could not create the database export" although the dump had been written; the generated-file check now reads fresh file metadata
* **Feature**: The exporter page lists every finished archive with size, creation time, and download and delete controls for as long as it exists, and shows recent exports, downloads, deletions, errors, and security events
* **Feature**: Submitting the export form disables the button, shows a status line, and does not send a second submission
* **Compatibility**: The plugin header declares `Network: true`, so a multisite network offers network activation only
* **Architecture**: The download rate limit starts when the file has been opened; a request for an archive that no longer exists gets a plain "expired or was deleted" message
* **Security**: The exporter page warns when it is not served over HTTPS
* **Security**: Deactivating the plugin deletes every export archive, clears all scheduled events, and removes the export lease; deleting the plugin also removes its stored records and its export directory
* **Security**: The export directory name is now specific to the installation and cannot be predicted by another local user; archives left in the earlier directory are still cleaned up on schedule
* **Security**: An export is refused when the temporary directory resolves inside the WordPress directory, the content directory, the uploads directory, or the document root
* **Security**: Removing an export directory no longer follows a symbolic link placed inside it
* **Security**: WP-CLI starts in the filesystem root with packages skipped and no project or home configuration, and receives the server process's environment, never request values
* **Privacy**: Debug-log lines and stored records no longer contain private export directory names, and a file name with a line break cannot forge a log line
* **Architecture**: On a network, the daily housekeeping event is scheduled on the main site only
* **Accessibility**: Presentational settings table, a described size control, an announced new-tab link, per-archive control labels, and an announced running-export status
* **Architecture**: PHP's request timer now aligns with the filterable export-time policy, capped at 30 minutes, instead of allowing a default 30-second limit to abort valid archive work
* **Architecture**: The release ZIP no longer contains `README.md`, `CHANGELOG.md`, or any other Markdown file; `readme.txt` carries the description and the changelog; the package check applies the file rules of the WordPress.org plugin directory
* **Architecture**: PHPStan now runs at level `max` and Psalm at error level 2; analyzer exclusions that had no effect were removed; added a yamllint configuration and a `.distignore` that the package check enforces
* **Architecture**: Moved the export lease functions and the WP-CLI process functions, unchanged, into `includes/lease.php` and `includes/process.php`; removed inline analyzer suppressions that no longer silenced any rule
* **PHP**: Added native PHP 8.2 union types and modern syntax, and moved 64-bit/archive prerequisite checks before directory, WP-CLI, resource-limit, or database work
* **Accessibility**: Updated warning text for WCAG AA normal-text contrast and forced-colors support while preserving keyboard focus and responsive action wrapping
* **Tooling**: Removed broad Psalm suppressions in favor of narrow source-boundary annotations; strict Psalm level 1 and PHPStan max now report no errors without new suppressions or weaker policy
* **Tooling**: Added VIP Coding Standards as a Composer-managed dev dependency so PHPCS can run the VIP ruleset reproducibly
* **Tooling**: Added a Composer-managed semantic versioning library for future version-related tests
* **Documentation**: Updated WP-CLI, multisite authorization, canonical admin navigation, and private export storage guidance
* **Text and Localization**: Clarified scheduled cleanup, file exclusions, size limits, runtime requirements, and debug-log privacy; corrected user messages and developer comments; regenerated the translation catalog
* **Text and Localization**: Error messages are now complete sentences with one wording for failures, and user messages no longer use internal terms; the exporter page and the documentation state that an export contains the whole site and who can create one; documented what the EngineScript importer requires, the installation-specific export directory, and the known limits; regenerated the translation catalog

= 2.1.0 =
* **Security**: Added `.htaccess` file to export directory with `Deny from all` rules to prevent direct HTTP access to export files
* **Security**: Removed usage of `_get_cron_array()` private WordPress API from cron failure diagnostics
* **Security**: Replaced `glob()` with `scandir()` in bulk cleanup handler for cross-platform compatibility
* **Security**: File download functions now use `realpath()`-resolved paths for all filesystem operations to prevent SSRF
* **Security**: Replaced inline `onclick` JS with external script file for Content Security Policy compliance
* **Security**: Moved generated export ZIPs to WordPress' private temporary directory and fail safely if that directory resolves inside the WordPress web root
* **Security**: Switched export, download, and delete handlers to authenticated `admin-post.php` actions with native nonce checks
* **Security**: Hardened scheduled cleanup, symlink handling, WP-CLI lookup, download path containment, manual deletion method, and export file extension validation
* **EngineScript Compatibility**: Updated exports to the canonical combined site archive format with `manifest.txt`, `database/<site>_db_<timestamp>.sql.gz`, and `files/<site>_files_<timestamp>.tar.gz`
* **Bug Fix**: Corrected README.md cleanup timer from "1 hour" to "5 minutes"
* **Bug Fix**: Removed unused `$export_dir_name` variable in admin page
* **Bug Fix**: Removed unnecessary phpcs suppression comment on properly escaped output
* **Bug Fix**: Updated GEMINI.md WP-CLI section to reflect required dependency status
* **Bug Fix**: Corrected WP-CLI description from "when available" to "requires" in README.md and readme.txt
* **Bug Fix**: Renamed the generated WordPress compatibility test file/class pair so PHPUnit can discover it reliably
* **Bug Fix**: Pinned the generated WordPress compatibility test job to PHPUnit 9.6 with Yoast PHPUnit Polyfills 4.x because the WordPress test library still calls PHPUnit APIs removed in PHPUnit 10+
* **CI Coverage**: Added PHP syntax linting, PHPUnit dependency verification, hook registration checks, constant checks, security helper tests, and a PHP 8.2/latest WordPress lowest-dependency matrix run
* **Architecture**: Extracted duplicated WP_Filesystem initialization into `sse_init_filesystem()` helper
* **Architecture**: Inlined 3 pass-through wrapper functions for simpler call graph
* **Architecture**: Removed 2 redundant intermediate download validation passes
* **Architecture**: Consolidated 7-deep path resolution chain into single `sse_resolve_file_path()` function
* **Architecture**: Removed no-op `sse_prepare_execution_environment()` function
* **Architecture**: Removed `sse_test_cron_scheduling()` debug function from export flow
* **Architecture**: Reduced cron scheduling logging from 5+ entries to 2 per operation
* **Architecture**: Extracted 7 inline styles into `css/admin.css` with semantic CSS classes
* **Architecture**: Extracted inline JS confirmation dialog into `js/admin.js`
* **Architecture**: Added `sse_enqueue_admin_assets()` for proper CSS/JS enqueueing on plugin page only
* **Architecture**: Rewrote copilot-instructions.md for clarity, removed irrelevant references
* **Architecture**: Split monolithic plugin file (~1,400 lines) into 112-line bootstrap + 7 include files under `includes/`
* **Architecture**: Added `SSE_PLUGIN_FILE` constant for correct `plugin_dir_url()` resolution in include files
* **Architecture**: Added `SSE_FILTER_MAX_FILE_SIZE` constant replacing hardcoded filter name string
* **Architecture**: Added `sanitize_text_field()` to WP-CLI error output for defense-in-depth
* **Architecture**: Added explicit `return null;` to `sse_process_file_for_tar()` matching documented return type
* **Architecture**: Changed `sse_add_wordpress_files_to_tar()` to catch `RuntimeException` specifically
* **Architecture**: Replaced `scandir()` with `DirectoryIterator` in bulk cleanup handler
* **Architecture**: Increased PHPStan analysis level from 5 to 6 with `includes/` scan path
* **PHP 8.2 Baseline**: Raised the minimum supported PHP version to 8.2 across plugin metadata, Composer, PHPCS, documentation, and GitHub guidance
* **CI Compatibility**: Updated the PHP compatibility matrix to test PHP 8.2, 8.3, 8.4, and 8.5
* **PHPUnit Tooling**: Updated test tooling constraints for the PHP 8.2+ baseline
* **QA Tooling**: Kept PHPCS on the stable WPCS/PHPCompatibility-compatible 3.13 line, added PHPMD as a Composer-managed dev dependency, and aligned workflow-installed coding standards with current stable package constraints
* **PHP Syntax**: Added type declarations (parameter and return types) to all functions
* **PHP Syntax**: Standardized all `array()` to short `[]` syntax
* **PHP Syntax**: Applied `??=` null coalescing assignment and `?:` Elvis operator
* **PHPStan**: Added PHPStan `array{}` shape annotations to all functions with untyped array params/returns
* **Code Quality**: Removed trailing whitespace across 5 include files
* **Code Quality**: Converted `admin.js` file header to plain block comment (avoids TSDoc linter false positives)
* **Code Quality**: Extracted `sse_cleanup_expired_export_file()` from bulk cleanup handler to reduce cyclomatic/NPath complexity
* **Code Quality**: Added `array{filepath, filename}` shape annotation to `sse_validate_export_file_path()` return type
* **Code Quality**: Removed obsolete PHPStan ignore patterns for WordPress globals now covered by stubs

= Earlier versions =
The changes in version 2.0.0 and earlier are in the [full changelog](https://github.com/EngineScript/enginescript-site-exporter/blob/main/CHANGELOG.md).

== Upgrade Notice ==

= 1.6.8 =
Major security hardening and code simplification update: Removed all fallback mechanisms, enhanced SSRF protection, comprehensive security audit following OWASP and WordPress best practices. Highly recommended security update for all users.

= 1.6.7 =
Critical compliance and security update: PHPMD/PHPStan Level 8 compliance, WordPress Plugin Check fixes, comprehensive input sanitization and output escaping. Required update for WordPress.org compatibility.

= 1.6.1 =
WordPress Plugin Check compliance update: Fixed timezone issues, improved debug logging, and addressed all plugin check warnings. Recommended update for WordPress.org submission.

= 1.6.0 =
Major security and code quality update: Enhanced logging system, improved file operations with WordPress Filesystem API, execution time safety improvements, comprehensive path validation, standardized text domains, and GitHub Actions security updates. Recommended upgrade for all users.

= 1.5.9 =
This update improves security by reducing export file auto-deletion time from 1 hour to 5 minutes and enhances overall plugin security with simplified, self-contained security features.

= 1.5.8 =
This update includes improved code quality, better validation functions, and enhanced security with file path validation and stronger regex patterns. Includes update to GPL v3 license.

= 1.5.7 =
Important security update: Includes comprehensive file path validation, referrer checks for download operations, enhanced validation patterns, and improved security headers.
