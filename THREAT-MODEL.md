# Threat model: EngineScript Site Exporter
<!-- threat-model-format: 1 -->

## System

A WordPress plugin (WordPress 7.0+, PHP 8.3+, POSIX host) that exports the whole site, meaning every eligible file under `ABSPATH` plus a WP-CLI database dump, as one ZIP: `manifest.txt`, `database/*.sql.gz`, `files/*.tar.gz`. The site owner installs it from a GitHub release ZIP. It runs inside each WordPress request: admin-post handlers, one admin-ajax handler, WP-Cron handlers, and an admin page under Tools (single site) or Network Admin > Settings (multisite, network activation only). The export itself runs in a separate WP-CLI process that the export request starts (`wp esse-run-export <lease owner>`), as the same OS user.
The archive is made for EngineScript's `vhost-import.sh`, which runs on another server and is not in this repository. The release ZIP holds `enginescript-site-exporter.php`, `includes/`, `css/`, `js/`, `languages/`, `readme.txt`, and `LICENSE` (`.github/workflows/release.yml`). Not shipped: `tests/`, `stubs/`, `.github/`, `vendor/`, `node_modules/`, and the tool configuration files.
Deployment facts:

- `wp-admin/admin-post.php` is reachable from the internet. (assumed)
- Anyone can trigger `wp-cron.php`, which is the WordPress default. (assumed)
- The host may be shared with other local OS users (README "Private Export Storage").
- The export feature is on whenever the plugin is active. It has no feature flags.

## Principals

- P1 Unauthenticated visitor: any HTTP client. Controls: requests to `admin-post.php` with any `action`, query, and body; direct requests to plugin files and to guessed export URLs; triggering WP-Cron. Trusted for: nothing.
- P2 Logged-in user without the export capability: a subscriber to editor; on multisite, a site administrator who has neither super admin nor `manage_network_options`. Controls: the same requests as P1 with a session cookie; files they can place under `ABSPATH` (uploads: names and content); profile display names. Trusted for: nothing in this plugin.
- P3 Other local OS user on the same server: the same host, possibly not the web server's UID. Controls: entries in the shared temporary directory (pre-created files, directories, symlinks); executables and directories on `PATH`-like locations they can write; what they can see in the process list. Trusted for: nothing.
- P4 Export administrator: `manage_options` on a single site; super admin or `manage_network_options` on multisite (`esse_current_user_can_export_site`). Controls: the export form (`sse_max_file_size`), download (`file`, `export_dir`, `_wpnonce` in GET) and delete (the same names in POST), and the `home` and `siteurl` options. Trusted for: creating, downloading, and deleting any export, so for reading the whole database and every file under `ABSPATH`. Not trusted for: reading, deleting, or running anything outside the export directory through this plugin's parameters.
- P5 Site operator / server administrator: Controls: `wp-config.php` constants (`SSE_WP_CLI_PATH`, `WP_TEMP_DIR`, `WP_DEBUG_LOG`), filters (`sse_wp_cli_path`, `sse_max_file_size_for_export`, resource-limit filters such as `sse_wp_cli_timeout`), PHP and process configuration, the WP-CLI installation. Trusted for: everything.
- P6 External contributor on GitHub: Controls: pull requests from forks, issue and PR text, branch names. Trusted for: nothing.
- P7 Maintainer: Controls: pushes to `main`, workflow files, releases. Trusted for: everything in the repository.

## Assets

- A1 Finished export archive: a full database dump (password hashes, secrets stored in options) and `wp-config.php` (database credentials, salts). Disclosure gives full control of the site.
- A2 Intermediate files in the private export directory: the uncompressed `.sql` dump, `files/*.tar.gz`, `manifest.txt`.
- A3 The server filesystem outside the export directory: an attacker gains arbitrary file read, or the owner loses files to deletion.
- A4 Code execution as the web server user through the WP-CLI child process.
- A5 Host resources: disk, CPU, PHP workers, and a runaway WP-CLI or database client process.
- A6 Integrity of the archive for the downstream importer: manifest keys, tar entry names and sizes.
- A7 Activity records (`sse_error_logs` option, one list for a whole network) and the debug log: they must not reveal private export directory names.
- A8 The repository, the `GITHUB_TOKEN` write scopes, and the integrity of the release ZIP.

## Wanted

- W1 (assumed) A principal below P4 (P1, P2, a multisite site administrator) starts an export, or lists, downloads, or deletes one. This covers missing nonce or capability checks and CSRF against P4. Where: S1, S5, S7. Why: an export is the whole site.
- W2 (assumed) An archive or intermediate dump becomes readable by anyone but P4: a web-served location, group- or world-readable modes, a predictable directory name, or a P3 symlink or pre-creation race in the temp directory. Where: S2, S3, S4. Why: A1 and A2.
- W3 (assumed) The download, delete, or cleanup paths read or delete a file outside the export directory, through traversal, a symlink, or a swap between check and use. Where: S5, S6. Why: A3.
- W4 (assumed) Code execution through the WP-CLI launch: an untrusted executable is accepted, argument or option injection, WP-CLI configuration or packages are loaded from a writable location, or environment injection. Where: S3. Why: A4.
- W5 (assumed) Site files or options under P2 or P4 control produce an archive that misleads the importer: a manifest line injection, malformed tar headers or names, a shifted entry, or content from outside `ABSPATH` through links. Where: S4. Why: A6.
- W6 (assumed) Stored or reflected XSS on the exporter page, through activity records, notices, or the archive list. Where: S7. Why: P4 holds the export capability.
- W7 (assumed) A fork PR runs code with write tokens or secrets, or a release is published from an unchecked commit. Where: S8. Why: A8.
- W8 (assumed) The export resource limits are bypassed (entries, bytes, time, free-disk reserve), or the WP-CLI process group survives a timeout. Where: S1, S3, S4. Why: A5.

## Not wanted

- N1 Any user with the export capability can export the whole site, including `wp-config.php` and password hashes. There is no separate capability and no second confirmation.
  Reason: intended design (P4 is trusted for this). Source: README.md FAQ "Who can create an export, and what does it contain?".
- N2 Other local users can see the dump path, including the private directory name, in the process list while WP-CLI runs.
  Reason: accepted risk; the directory and its files stay unreadable to them. Source: README.md "Security Features".
- N3 An export stays on disk longer than 2 hours because WP-Cron did not run.
  Reason: accepted and documented; manual deletion and deactivation cleanup exist. Source: README.md FAQ "When are export files deleted?".
- N4 Local paths in the WordPress debug log when `WP_DEBUG` and `WP_DEBUG_LOG` are on.
  Reason: the log is host-managed and private directory names are still redacted. Source: README.md FAQ "What information is logged?".
- N5 The one-export-at-a-time lock does not hold on installations that send reads to database replicas.
  Reason: unsupported configuration. Source: README.md FAQ "Can I create multiple exports?".
- N6 Defects in `tests/` and `stubs/`, unless they run in CI with write permissions (S8).
  Reason: they do not ship. Source: `.gitattributes` export-ignore, the allowlist in `.github/workflows/release.yml`.

## Validation

- V1 A finding names the principal (P1 to P7), the request or filesystem state that principal controls, and the path from the hook registered in `enginescript-site-exporter.php` `esse_init_plugin` (or the cron hook) to the sink.
- V2 A finding that relies on a local user (P3) states the needed host setup (a shared temp directory, the same UID or not, the `WP_TEMP_DIR` value) and which check it passes, by function name. (assumed)
- V3 A resource-exhaustion finding counts when it bypasses a check in `esse_check_export_resource_budget` or `esse_check_generated_export_capacity`, or when a principal below P4 can cause it. (assumed)
- V4 Check against the tests: `composer test` (PHPUnit, `tests/unit/`, with the `tests/WpdbDouble.php` and `tests/download-request.php` doubles), `composer psalm:taint`, `npm test` (`tests/js/`), or `composer check-all` for everything. Security behaviour is covered in `tests/unit/DownloadTest.php`, `PathRuleTest.php`, `ProcessHelperTest.php`, `PluginWiringTest.php`, `RequestAndLimitTest.php`, `BackgroundExportTest.php`, `LeaseTest.php`, and `CleanupTest.php`.

## Surfaces

### S1 Export request

- paths: `includes/export.php`, `includes/background.php`, `includes/lease.php`
- reached by: P1, P2, P4
- input: POST `action=sse_export_site`, `sse_export_nonce`, `sse_max_file_size`; the job record (`sse_export_job` option) that the request leaves for the background process; on P4's behalf, the `home` and `siteurl` options.
- invariants:
  - I1 Before any export work, `check_admin_referer( 'sse_export_action', 'sse_export_nonce' )` runs, then `esse_current_user_can_export_site()`. Enforced: `includes/export.php` `esse_validate_export_request`.
  - I2 `sse_max_file_size` is used only when it equals a key of `esse_get_export_file_size_options()`; any other value means no per-file limit, and the overall limits still apply. Enforced: `includes/export.php` `esse_validate_export_request`.
  - I3 One export runs at a time per site or network. The lease is created under `GET_LOCK`, with a lock name derived from the salts and the database name, every stage renews it, and the export stops when it is lost. Enforced: `includes/lease.php` `esse_acquire_export_lease`, `esse_acquire_export_lease_repository_lock`, `esse_get_export_lease_lock_name`, `esse_renew_current_export_lease`.
  - I4 On failure, the private directory of the export is deleted, the lease is released, and the umask is restored in a `finally` block, in the request while it still owns the lease and in the background process after that. Enforced: `includes/background.php` `esse_start_background_export`, `esse_complete_background_export`.
  - I5 Entry count, source bytes, generated bytes, elapsed time, and free disk space are checked during the export. Entries that the files archive leaves out do not count toward the entry limit, so that whoever can create them cannot block exports, but elapsed time, the lease, and free disk space are checked at every hundredth entry that the walk meets. Enforced: `includes/archive.php` `esse_write_export_source_to_tar`; `includes/export.php` `esse_check_export_resource_budget`, `esse_check_generated_export_capacity`, `esse_record_export_source_entry`.
  - I6 Stored lease rows are unserialized with `allowed_classes => false`. Enforced: `includes/lease.php` `esse_decode_export_lease_row`.
  - I42 The background process runs only an export that a request prepared: the owner argument must match the lease and a job in the state `starting`, and the private directory must pass the name, link, and owner checks. It takes the lease from the request, so one of the two owns the export at any time. Enforced: `includes/background.php` `esse_run_background_export`, `esse_get_prepared_export_paths`; `includes/lease.php` `esse_claim_export_lease`.
  - I43 The background process holds a lock on `worker.lock` in the private directory for as long as it lives. It takes the lock before it changes the job from `starting` to `running`. An export counts as interrupted only when its job has left `starting` and that lock is free, or when no process took it over within twice the start timeout; its lease is then removed by compare-and-delete and its directory is deleted. Enforced: `includes/background.php` `esse_lock_export_worker_file`, `esse_is_export_interrupted`, `esse_recover_interrupted_export`.
- sinks: lease option rows and the DB lock, filesystem writes, the WP-CLI launch (S3), the archive build (S4).

### S2 Private export storage

- paths: `includes/export.php`, `includes/helpers.php`
- reached by: P3, P4, P5
- input: the temporary directory (`get_temp_dir()`, `WP_TEMP_DIR`); entries that P3 may pre-create there.
- invariants:
  - I7 The base directory is `<temp>/enginescript-site-exporter-exports-<16 chars of wp_hash('sse-export-base|'.ABSPATH)>`. The name is constant, so P3 can learn it from a shared temporary directory and create the directory while it is absent. Enforced: `includes/helpers.php` `esse_get_export_directory_path`.
  - I8 Setup refuses when the base directory or its parent resolves inside `ABSPATH`, `WP_CONTENT_DIR`, the uploads base directory, or `DOCUMENT_ROOT`. Enforced: `includes/export.php` `esse_setup_export_directories`, `esse_is_path_web_served`.
  - I9 The base directory is refused if it is a symlink, not a directory, or owned by another user than the PHP process's effective user; the owner is that of the path itself (`lstat`) and is checked before the chmod. It is then set to 0700. Without `posix_geteuid()` no path counts as owned. Listing, download, deletion, cleanup, recovery, deactivation, and uninstall refuse such a base too, and one that group or others can write to. Listing, download, and deletion also require the private directory and the archive to be owned by the effective user. Enforced: `includes/export.php` `esse_prepare_export_base_directory`; `includes/helpers.php` `esse_is_owned_by_current_process`, `esse_is_trusted_export_base`; `includes/security.php` `esse_validate_export_file_path`.
  - I10 Each export directory is named `export-<Ymd_His>-<32 hex from random_bytes(16)>`. A candidate that already exists or is a symlink is refused. After `mkdir`, the code checks that it is a directory, is not a link, is contained in the base, and is owned by the effective user, then sets it to 0700. Enforced: `includes/helpers.php` `esse_generate_private_export_directory_name`; `includes/export.php` `esse_create_private_export_directory`.
  - I11 The umask is 0077 while the export is prepared and while it runs. Each generated file is set to 0600: the files archive before content is written, the dump and the manifest after. Enforced: `includes/background.php` `esse_start_background_export`, `esse_complete_background_export`; `includes/helpers.php` `esse_chmod_private_file`.
  - I44 A command-line process (WP-Cron from a system cron job, the background export) uses the temporary directory that the website recorded in the `sse_export_temp_dir` option when it started an export, unless `WP_TEMP_DIR` is defined. The checks of I8, I9, and I31 apply to it as to any other. Enforced: `includes/helpers.php` `esse_get_export_temp_directory`, `esse_record_export_temp_directory`.
- sinks: `mkdir`, `put_contents`, `chmod`.

### S3 Background export and database dump through WP-CLI

- paths: `includes/process.php`, `includes/background.php`, `includes/export.php`
- reached by: P3, P4, P5
- input: `SSE_WP_CLI_PATH`, the `sse_wp_cli_path` filter, executables and parent directories on disk, the process environment, WP-CLI output.
- invariants:
  - I12 Only these WP-CLI locations are accepted: `/usr/local/bin/wp`, then `/usr/bin/wp`, then the configured path. Each must be absolute and is resolved with `realpath`. It must be an executable regular file that is not group- or world-writable, and it must be owned by root, or by the effective user of PHP and not owner-writable. Every parent directory, of the path as given and of the resolved path, must also pass these checks. Enforced: `includes/process.php` `esse_validate_wp_cli_executable_path`, `esse_wp_cli_has_safe_mode`, `esse_wp_cli_has_safe_owner`, `esse_is_trusted_executable_owner`, `esse_wp_cli_has_safe_parent_directories`.
  - I13 WP-CLI's device and inode are recorded at validation and compared again just before each launch. Enforced: `includes/process.php` `esse_get_executable_identity`, `esse_verify_wp_cli_launch`.
  - I14 `proc_open` gets an argv array with cwd `/`, prefixed by a `setsid` launcher and a shell that passed the same checks. The shell runs one fixed script that holds no variable text, and gets the WP-CLI command as positional parameters. The arguments are fixed: `db export <path> --path=ABSPATH --skip-packages --single-transaction --quick --loose-set-gtid-purged=OFF`, plus `--allow-root` only when the effective UID is 0. Enforced: `includes/export.php` `esse_get_database_export_command`; `includes/process.php` `esse_open_wp_cli_process`, `esse_get_wp_cli_process_group_launcher`.
  - I15 The child's environment is read from the PHP process (`getenv( $name, true )`), never from request headers. `PATH` keeps only the directories that, once resolved, pass the parent directory checks of I12, or falls back to those of `/usr/bin`, `/bin`, and `/usr/local/bin` that pass them. Nothing is started when none does. `WP_CLI_CONFIG_PATH` points at a file inside the private directory that is never created. Enforced: `includes/process.php` `esse_get_wp_cli_process_environment`, `esse_get_trusted_command_search_path`, `esse_verify_wp_cli_launch`.
  - I16 On a timeout or a budget breach, the owned process group gets SIGTERM, then SIGKILL. `proc_close` runs only after the group is shown to be stopped. When the PHP process itself ends, the pipe that only it holds open closes, and a watcher in the group kills the group with SIGKILL. Enforced: `includes/process.php` `esse_monitor_wp_cli_process`, `esse_terminate_wp_cli_process`, `esse_get_wp_cli_process_group_launcher`.
  - I17 Output is capped at 32 KiB, and the log gets at most 5 lines with paths redacted. Enforced: `includes/process.php` `esse_drain_process_output`, `esse_sanitize_wp_cli_output`.
  - I45 The background export is started the same way: an argv array with cwd `/`, the same environment (I15), a trusted `setsid` and `sh`, and one fixed script that gets the command as positional parameters. The arguments are fixed: `esse-run-export <lease owner UUID> --path=ABSPATH --url=<home URL> --skip-packages --no-color`, plus `--allow-root` only when the effective UID is 0. Its output goes to `worker.log` in the private directory; at most 8 KiB of it is read, and it is shown and logged with paths redacted. When the process does not take over within the start timeout, the request releases the lease and then kills the process group. Enforced: `includes/background.php` `esse_get_export_worker_command`, `esse_get_export_worker_launcher`, `esse_start_export_worker`, `esse_stop_export_worker`, `esse_get_export_worker_output`.
- sinks: `proc_open`, `posix_kill`, the dump file.

### S4 Files archive and manifest build

- paths: `includes/archive.php`, `includes/tar.php`
- reached by: P2, P3, P4
- input: the names, types, sizes, and content of every entry under `ABSPATH`; the `home` and `siteurl` options; the table prefix.
- invariants:
  - I18 The walk skips entries whose path below `ABSPATH` contains a backslash, symlinks, and unreadable entries, and does not enter them. Each kept entry's real path must lie inside the real path of `ABSPATH`, and that same path is the one opened. After the open, with PHP's path cache cleared, the path must still resolve to itself and its `lstat` must match the device and inode of the handle; these are separate calls, so a link swapped in and out between them is not excluded. A file that is listed as non-regular is never opened, the open does not block on a named pipe, and type and size are taken from `fstat` of the open handle. Enforced: `includes/archive.php` `esse_should_walk_export_source_entry`, `esse_write_tar_entry`, `esse_open_export_source_file`, `esse_is_opened_export_source_unchanged`, `esse_write_open_file_to_tar`.
  - I19 Each tar entry holds exactly the size in its header: a file that shrinks is padded with zero bytes and one that grows is cut. Enforced: `includes/archive.php` `esse_stream_file_to_tar`.
  - I20 Tar headers use uid and gid 0 and mode `& 0777`. A name over 100 bytes is preceded by a GNU LongLink record. Enforced: `includes/tar.php` `esse_tar_build_header`, `esse_tar_build_entry_header`.
  - I21 Control characters are removed from each informational manifest value, so one value cannot add a manifest line. Enforced: `includes/archive.php` `esse_get_engine_script_manifest_site_lines`.
- sinks: `fopen` of site files, `gzwrite`, `ZipArchive`, the manifest write.

### S5 Download and deletion of exports

- paths: `includes/download.php`, `includes/security.php`
- reached by: P1, P2, P4
- input: GET `file`, `export_dir`, `_wpnonce` (download); POST `file`, `export_dir`, `_wpnonce` (delete).
- invariants:
  - I22 Before any filesystem access, `check_admin_referer` runs with the action `sse_secure_download_` or `sse_delete_export_` followed by `<file>_<export_dir>`, then `esse_current_user_can_export_site()`. Enforced: `includes/download.php` `esse_handle_secure_download`, `esse_handle_export_deletion`.
  - I23 `file` must match `^[a-zA-Z0-9._-]+_enginescript_site_export_\d{8}_\d{6}\.zip\z` and rebuild to the same string. `export_dir` must match `^export-\d{8}_\d{6}-[a-f0-9]{32}\z`. Neither may contain `/` or `\`. Enforced: `includes/security.php` `esse_validate_filename_format`, `esse_validate_export_directory_name_format`; `includes/helpers.php` `esse_is_engine_script_archive_filename`.
  - I24 The resolved path must have the `zip` extension and lie inside the real export base directory. Enforced: `includes/security.php` `esse_validate_filepath`, `esse_check_path_within_base`.
  - I25 A download refuses symlinks. `lstat` and `stat` must agree on a non-empty regular file. After `fopen`, the handle's `fstat` and a second path check must match the device, inode, and size that were validated. Enforced: `includes/security.php` `esse_get_export_file_native_identity`; `includes/download.php` `esse_open_validated_export_download`.
  - I26 Before streaming, output buffers are emptied and `headers_sent()` is checked. The response is `application/zip`, an attachment (quotes removed, RFC 5987 name), `nosniff`, and `no-store`. Enforced: `includes/download.php` `esse_prepare_download_output`, `esse_set_download_headers`.
  - I27 Each user may download one export per minute; the limit starts only once the file is open. Enforced: `includes/download.php` `esse_check_download_rate_limit`, `esse_start_file_download`.
  - I28 Deletion goes through `wp_delete_file_from_directory( $filepath, $export_dir )`. Enforced: `includes/cleanup.php` `esse_safely_delete_file`.
- sinks: `fopen`/`fpassthru`, `wp_delete_file_from_directory`.

### S6 Scheduled cleanup, recovery, deactivation, uninstall

- paths: `includes/cleanup.php`, `includes/lease.php`, `includes/legacy-exports.php`
- reached by: P1 (WP-Cron trigger), P3, P5
- input: cron arguments from the stored cron option (file path, owner UUID), the entries of the export base directory and of the fixed-name directory of version 2.1.0, the lease rows.
- invariants:
  - I29 Scheduled deletion requires a string argument, a filename that passes `esse_validate_filename_format`, a parent directory name that matches the private pattern, and `esse_validate_export_file_path`. Enforced: `includes/cleanup.php` `esse_delete_export_file_handler`.
  - I30 Recovery requires a UUIDv4 owner and a compare-and-delete of that exact lease. Enforced: `includes/cleanup.php` `esse_recover_expired_export_handler`; `includes/lease.php` `esse_compare_and_delete_export_lease`.
  - I31 A tree is deleted only when the base directory passes `esse_is_trusted_export_base` and its path passes `esse_check_path_traversal`, has the base directory as a string prefix, and is contained after `realpath`. A symlink is unlinked, never followed, and children are removed before their parents. Enforced: `includes/archive.php` `esse_delete_directory_tree`, `esse_delete_directory_contents`.
  - I32 Stale cleanup removes only directory entries that match the private name pattern, are not links, are not the directory of the active lease, and are older than both the lease lifetime and the time that finished exports are kept, plus one hour. Enforced: `includes/cleanup.php` `esse_is_stale_export_directory_entry`.
  - I33 Deactivation unschedules every plugin hook, deletes the lease and the job record, and deletes every export directory. Enforced: `includes/cleanup.php` `esse_remove_plugin_runtime_state`.
  - I47 The fixed-name directory of version 2.1.0 can be writable by P3, so it is only looked at when it is a real directory owned by the effective user. A file there is deleted only when its name is one of the exact patterns of version 2.1.0 with this site's identifier, it is a regular file owned by the effective user, it is contained after `realpath`, and it is older than one hour. No tree is deleted there: only those files, one `manifest.txt`, the two protection files, and directories that are empty. The manual removal is a POST with the nonce action `sse_remove_legacy_exports` and `esse_current_user_can_export_site()`. Enforced: `includes/legacy-exports.php` `esse_get_legacy_export_directory`, `esse_get_legacy_export_candidates`, `esse_is_legacy_export_file`, `esse_handle_legacy_export_removal`.
- sinks: `rmdir`, `wp_delete_file`, `wp_delete_file_from_directory`, option deletes.

### S7 Exporter admin page and assets

- paths: `includes/admin-page.php`, `includes/background.php`, `includes/helpers.php`, `js/admin.js`, `css/admin.css`
- reached by: P2 (stored data), P4
- input: per-user notice transients, the `sse_export_job` record, `_ajax_nonce` of the `sse_export_status` action, the `sse_error_logs` records (messages, user IDs leading to display names), the listing of the export base directory, the date and time format options.
- invariants:
  - I34 The page callback checks `esse_current_user_can_export_site()`. The menu needs `manage_options` (single site) or `manage_network_options` (Network Admin). Enforced: `includes/admin-page.php` `esse_exporter_page_html`; `includes/helpers.php` `esse_get_exporter_menu_capability`.
  - I35 Every dynamic value is printed through `esc_html`, `esc_attr`, or `esc_url`. Listed archives are validated again with `esse_validate_export_file_path` before their links and nonces are built. Enforced: `includes/admin-page.php` `esse_render_activity_records`, `esse_render_export_archive_actions`, `esse_get_listable_export_archives`.
  - I36 Log messages have control characters replaced and the random part of private directory names removed. A stored record also has absolute paths replaced and is cut to 1,000 bytes after `sanitize_text_field`. Enforced: `includes/helpers.php` `esse_prepare_log_message`, `esse_sanitize_stored_log_message`.
  - I37 Assets load only on the exporter page's hook suffix. `admin.js` writes only `textContent`, calls `confirm`, requests the status address, and reloads the page, using values from `data-` attributes. Enforced: `includes/admin-page.php` `esse_enqueue_admin_assets`; `js/admin.js`.
  - I46 `wp_ajax_sse_export_status` checks the `sse_export_status` nonce and `esse_current_user_can_export_site()` before it reads anything. It answers only whether an export runs, its step, and its start time. The result of an export is shown only to the user who started it. Enforced: `includes/background.php` `esse_handle_export_status`; `includes/admin-page.php` `esse_render_export_result_notice`.
- sinks: HTML output, `wp_admin_notice`, the JSON status answer.

### S8 CI, dependencies, and release

- paths: `.github/workflows/*.yml`, `.github/scripts/*.py`, `.github/dependabot.yml`, `composer.json`, `composer.lock`, `package.json`, `package-lock.json`, `.distignore`, `.gitattributes`
- reached by: P6, P7
- input: fork PR code and metadata (branch names, titles), issue text, dependency updates.
- invariants:
  - I38 No workflow uses `pull_request_target`, so a run for a fork's pull request gets a read-only token and no secrets. Enforced: `.github/workflows/*.yml`.
  - I39 Every `uses:` is pinned to a 40-character commit SHA. Checkouts set `persist-credentials: false`, except in `branch-cleanup.yml`, which runs only for merged PRs whose head repository is this one and passes the branch name through an environment variable. Enforced: `.github/workflows/*.yml`.
  - I40 The top-level permissions are read-only or scoped per job. `contents: write` appears only in `release.yml`, `branch-cleanup.yml`, and `wp-tested-up-to.yml`, none of which runs for fork PR code. Enforced: `.github/workflows/*.yml`.
  - I41 A release runs only on `main` or `master`. It requires a successful `wp-compatibility-test.yml` push run for the same SHA with every named job, and it builds the ZIP from an allowlist checked by `check-plugin-package.py`. Enforced: `.github/workflows/release.yml`; `.github/scripts/check-plugin-package.py`.
- sinks: `GITHUB_TOKEN` writes, the release asset.

## Global invariants

- G1 Every PHP file in the plugin returns at once when `ABSPATH` is not defined. Enforced: the top of `enginescript-site-exporter.php` and of each `includes/*.php`.
- G2 Only authenticated `admin_post_*` actions, the authenticated `wp_ajax_sse_export_status` action, cron hooks, and the `esse-run-export` WP-CLI command are registered: no `admin_post_nopriv_*`, `wp_ajax_nopriv_*`, or REST routes. Enforced: `enginescript-site-exporter.php` `esse_init_plugin` (tested by `PluginWiringTest::test_no_route_is_open_to_logged_out_visitors`).
- G3 Every create, status, list, download, and delete action uses the same check, `esse_current_user_can_export_site()`. Enforced: `includes/helpers.php` `esse_current_user_can_export_site`.
- G4 Each path that is served or deleted is under `esse_get_export_directory_path()` after resolution, and its names match the anchored patterns. Enforced: `includes/security.php` `esse_validate_export_file_path`.
- G5 Export directories are 0700 and files 0600, never under a web-served directory. Enforced: `includes/export.php` `esse_setup_export_directories`; `includes/helpers.php` `esse_chmod_private_path`.
