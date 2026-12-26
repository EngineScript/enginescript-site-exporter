<?php
/**
 * Helper utilities: logging, stored records, export paths, redirects, and filesystem initialization.
 *
 * @package EngineScript_Site_Exporter
 */

// Prevent direct execution of this component.
/**
 * Psalm 7.5 reads this guard as already decided by the main plugin file's own check;
 * it still stops a direct request to this file.
 *
 * @psalm-suppress RedundantCondition, ParadoxicalCondition
 */
if ( ! defined( 'ABSPATH' ) ) {
	return;
}

/**
 * Narrows a value returned by an untyped WordPress boundary to an array.
 *
 * @since 2.1.1
 * @param mixed $value Value to normalize.
 * @return array<array-key, mixed> The supplied array, or an empty array.
 */
function esse_normalize_array_value( mixed $value ): array {
	return is_array( $value ) ? $value : [];
}

/**
 * Narrows a value returned by an untyped WordPress boundary to a string.
 *
 * @since 2.1.1
 * @param mixed  $value    Value to normalize.
 * @param string $fallback Value returned when the supplied value is not a string.
 * @return string The supplied string or fallback.
 */
function esse_normalize_string_value( mixed $value, string $fallback = '' ): string {
	return is_string( $value ) ? $value : $fallback;
}

/**
 * Narrows a numeric boundary value to a non-negative integer.
 *
 * @since 2.1.1
 * @param mixed $value Value to normalize.
 * @return int|false Non-negative integer, or false for an invalid value.
 */
function esse_normalize_nonnegative_integer( mixed $value ): int|false {
	if ( ! is_numeric( $value ) ) {
		return false;
	}

	$integer = (int) $value;
	return $integer >= 0 ? $integer : false;
}

/**
 * Narrows a filesystem metadata value to its supported scalar types.
 *
 * @since 2.1.1
 * @param mixed $value Value returned by the WordPress Filesystem API.
 * @return int|string|false Supported metadata value, or false.
 */
function esse_normalize_filesystem_scalar( mixed $value ): int|string|false {
	return is_int( $value ) || is_string( $value ) ? $value : false;
}

/**
 * Reads a network option from the database. On a single site this is the site's own option.
 *
 * The web server and WP-CLI are separate processes, and an object cache need not be shared
 * between them, so the cached copy is dropped first.
 *
 * @since 2.1.4
 * @param string $name Option name.
 * @return mixed Untrusted stored value, or null when the option does not exist.
 */
function esse_read_current_network_option( string $name ): mixed {
	$network_id = get_current_network_id();
	if ( is_multisite() ) {
		wp_cache_delete( $network_id . ':' . $name, 'site-options' );
	} else {
		wp_cache_delete( $name, 'options' );
	}

	return get_network_option( $network_id, $name, null );
}

/**
 * Stores important log messages in the database for review.
 *
 * A record holds the time, the level, the message, and the acting user. No
 * client address is stored. A network has one list, because an export covers
 * the whole network and any of its sites can receive a request.
 *
 * @since 1.0.0
 * @param string $message The log message.
 * @param string $level   The log level.
 */
function esse_store_log_in_database( string $message, string $level ): void {
	$logs   = esse_get_retained_stored_logs( esse_read_current_network_option( 'sse_error_logs' ), time() - ( 7 * DAY_IN_SECONDS ) );
	$record = [
		'time'    => time(),
		'level'   => sanitize_key( $level ),
		'message' => esse_sanitize_stored_log_message( $message ),
		'user_id' => get_current_user_id(),
	];

	// A fault that repeats on every request must not cause a database write each time.
	$previous = end( $logs );
	if (
		'activity' !== $record['level']
		&& is_array( $previous )
		&& $previous['level'] === $record['level']
		&& $previous['message'] === $record['message']
		&& $previous['user_id'] === $record['user_id']
		&& $record['time'] - $previous['time'] < HOUR_IN_SECONDS
	) {
		return;
	}

	$logs[] = $record;

	// Keep only the most recent 20 logs.
	if ( count( $logs ) > 20 ) {
		$logs = array_slice( $logs, -20 );
	}

	update_network_option( get_current_network_id(), 'sse_error_logs', $logs );
}

/**
 * Records an export, a download, or a deletion for later review.
 *
 * Activity is stored whatever the debug settings, and is also sent to the
 * debug log when that is enabled.
 *
 * @since 2.1.1
 * @param string $message What happened, and to which archive.
 */
function esse_record_activity( string $message ): void {
	esse_store_log_in_database( $message, 'activity' );
	esse_log( $message, 'info' );
}

/**
 * Normalizes stored records and removes expired ones.
 *
 * Records written by earlier versions carry a client address; it is dropped
 * here, so it disappears the next time the records are written.
 *
 * @since 2.1.1
 * @param mixed $stored_logs Untrusted option value.
 * @param int   $cutoff      Oldest retained Unix timestamp.
 * @return array<int,array{time:int,level:string,message:string,user_id:int}> Retained records.
 */
function esse_get_retained_stored_logs( mixed $stored_logs, int $cutoff ): array {
	$logs     = esse_normalize_array_value( $stored_logs );
	$retained = [];

	foreach ( $logs as $log ) {
		if (
			! is_array( $log )
			|| ! isset( $log['time'], $log['level'], $log['message'], $log['user_id'] )
			|| ! is_numeric( $log['time'] )
			|| (int) $log['time'] < $cutoff
			|| ! is_string( $log['level'] )
			|| ! is_string( $log['message'] )
			|| ! is_numeric( $log['user_id'] )
		) {
			continue;
		}

		$retained[] = [
			'time'    => (int) $log['time'],
			'level'   => sanitize_key( $log['level'] ),
			'message' => esse_sanitize_stored_log_message( $log['message'] ),
			'user_id' => (int) $log['user_id'],
		];
	}

	return array_slice( $retained, -20 );
}

/**
 * Prunes expired stored error/security logs without requiring a later append.
 *
 * @since 2.1.1
 * @return int Number of records removed or normalized away.
 */
function esse_prune_expired_stored_logs(): int {
	$stored_logs = esse_normalize_array_value( esse_read_current_network_option( 'sse_error_logs' ) );
	$original    = $stored_logs;
	$retained    = esse_get_retained_stored_logs( $stored_logs, time() - ( 7 * DAY_IN_SECONDS ) );
	$removed     = max( 0, count( $original ) - count( $retained ) );

	// No database write takes place when the normalized value is unchanged.
	update_network_option( get_current_network_id(), 'sse_error_logs', $retained );

	// Earlier versions kept a list for each site of a network, which nothing reads or prunes any more.
	if ( is_multisite() ) {
		delete_option( 'sse_error_logs' );
	}

	return $removed;
}

/**
 * Removes local absolute paths and bounds a database-stored log message.
 *
 * @since 2.1.1
 * @param string $message Log message.
 * @return string Sanitized, bounded message.
 */
function esse_sanitize_stored_log_message( string $message ): string {
	$known_paths = [ ABSPATH, get_temp_dir(), esse_get_export_temp_directory() ];
	foreach ( $known_paths as $known_path ) {
		if ( '' !== $known_path ) {
			$message = str_replace( [ $known_path, wp_normalize_path( $known_path ) ], '[path]/', $message );
		}
	}

	$without_paths = preg_replace( '#(?<![A-Za-z0-9])(?:[A-Za-z]:[\\\\/]|/)(?:[^\s|]+[\\\\/])*[^\s|]+#', '[path]', $message );
	if ( is_string( $without_paths ) ) {
		$message = $without_paths;
	}

	return substr( sanitize_text_field( $message ), 0, 1000 );
}

/**
 * Outputs a message to the WordPress debug log.
 *
 * @since 1.0.0
 * @param string $formatted_message The formatted log message.
 */
function esse_output_log_message( string $formatted_message ): void {
	error_log( $formatted_message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- WordPress has no universally available arbitrary debug-log wrapper; esse_log() already checks WP_DEBUG_LOG.
}

/**
 * Makes a message safe to write to a log.
 *
 * Control characters are replaced, so a file name with a line break cannot
 * start a forged log line. The random part of a private export directory name
 * is removed: that name is what keeps an archive from being guessed, and a log
 * is read by more people than the directory is.
 *
 * @since 2.1.1
 * @param string $message Log message.
 * @return string Message on one line, without private directory names.
 */
function esse_prepare_log_message( string $message ): string {
	$message = esse_normalize_string_value( preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $message ) );

	return esse_normalize_string_value(
		preg_replace( '/' . preg_quote( ESSE_EXPORT_PRIVATE_DIR_PREFIX, '/' ) . '\d{8}_\d{6}-[a-f0-9]{32}/', ESSE_EXPORT_PRIVATE_DIR_PREFIX . '[private]', $message ),
		$message
	);
}

/**
 * Logs plugin messages.
 *
 * Errors and security events are always kept as bounded database records.
 * Every message also goes to the debug log when WordPress debug logging is
 * enabled.
 *
 * @since 1.0.0
 * @param string $message The message to log.
 * @param string $level   The log level (error, warning, info, or security).
 */
function esse_log( string $message, string $level = 'info' ): void {
	$message = esse_prepare_log_message( $message );

	if ( 'error' === $level || 'security' === $level ) {
		esse_store_log_in_database( $message, $level );
	}

	// Check if WP_DEBUG is enabled.
	if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
		return;
	}

	// Format the message with a timestamp (using GMT to avoid timezone issues).
	$formatted_message = sprintf(
		'[%s] [%s] %s: %s',
		gmdate( 'Y-m-d H:i:s' ),
		'EngineScript Site Exporter',
		strtoupper( $level ),
		$message
	);

	// Only log if debug logging is enabled.
	if ( ! defined( 'WP_DEBUG_LOG' ) || ! WP_DEBUG_LOG ) {
		return;
	}

	esse_output_log_message( $formatted_message );
}

/**
 * Safely gets the PHP execution time limit.
 *
 * @since 1.0.0
 * @return int Current PHP execution time limit in seconds.
 */
function esse_get_execution_time_limit(): int {
	// Get the current execution time limit. PHP always defines max_execution_time, so ini_get()
	// returns a string for it, never false.
	$max_exec_time = ini_get( 'max_execution_time' );

	if ( '' === $max_exec_time ) {
		// Empty string returned.
		return 30;
	}

	if ( ! is_numeric( $max_exec_time ) ) {
		// Non-numeric value returned.
		return 30;
	}

	return (int) $max_exec_time;
}

/**
 * Builds the canonical combined EngineScript archive filename.
 *
 * @since 2.0.0
 * @param string $site_identifier Sanitized site identifier.
 * @param string $timestamp       Export timestamp in Ymd_His format.
 * @return string Combined ZIP filename.
 */
function esse_get_engine_script_archive_filename( string $site_identifier, string $timestamp ): string {
	return $site_identifier . '_' . ESSE_EXPORT_ARCHIVE_MARKER . '_' . $timestamp . '.zip';
}

/**
 * Gets the validation regex for combined EngineScript archive filenames.
 *
 * @since 2.0.0
 * @return non-empty-string Regex pattern with site_identifier and timestamp capture groups.
 */
function esse_get_engine_script_archive_filename_pattern(): string {
	// The pattern ends in \z, not $: a dollar sign also matches before a final line break.
	return '/^(?P<site_identifier>[a-zA-Z0-9._-]+)_' . preg_quote( ESSE_EXPORT_ARCHIVE_MARKER, '/' ) . '_(?P<timestamp>\d{8}_\d{6})\.zip\z/';
}

/**
 * Checks whether a filename matches the canonical combined archive format.
 *
 * @since 2.0.0
 * @param string $filename Filename to validate.
 * @return bool True when the filename matches the generated archive format.
 */
function esse_is_engine_script_archive_filename( string $filename ): bool {
	if ( ! preg_match( esse_get_engine_script_archive_filename_pattern(), $filename, $matches ) ) {
		return false;
	}

	$site_identifier = $matches['site_identifier'] ?? '';
	$timestamp       = $matches['timestamp'] ?? '';

	if ( '' === $site_identifier || '' === $timestamp ) {
		return false;
	}

	return esse_get_engine_script_archive_filename( $site_identifier, $timestamp ) === $filename;
}

/**
 * Gets the option name of the recorded temporary directory.
 *
 * @since 2.1.4
 * @return string Option name.
 */
function esse_get_export_temp_directory_option_name(): string {
	return 'sse_export_temp_dir';
}

/**
 * Gets the temporary directory that holds the export directory.
 *
 * PHP on the command line can be configured with another temporary directory than the website. A
 * background export, and WordPress cron run by a system cron job, therefore use the directory that
 * the website recorded. Only the parent directory is recorded; the checks of the export directory
 * itself apply as always.
 *
 * @since 2.1.4
 * @return string Directory path, or an empty string when none is known.
 */
function esse_get_export_temp_directory(): string {
	if ( 'cli' === PHP_SAPI && ! defined( 'WP_TEMP_DIR' ) ) {
		$recorded = esse_normalize_string_value( get_network_option( get_current_network_id(), esse_get_export_temp_directory_option_name(), '' ) );
		if ( '' !== $recorded && is_dir( $recorded ) ) {
			return $recorded;
		}
	}

	return get_temp_dir();
}

/**
 * Records the temporary directory of the website for command line processes.
 *
 * @since 2.1.4
 */
function esse_record_export_temp_directory(): void {
	update_network_option( get_current_network_id(), esse_get_export_temp_directory_option_name(), esse_get_export_temp_directory() );
}

/**
 * Gets the private export directory path.
 *
 * Exports contain a full database dump and site files, so they should not live
 * in the public uploads tree. WordPress supplies the temporary directory;
 * export setup rejects it if it resolves inside a web-served directory. Hosts
 * can set WP_TEMP_DIR to a private writable location.
 *
 * The directory name ends in a value derived from this installation's secret
 * salts and its path. Two installations never share it, and a clone of the site
 * in another directory gets its own even though it keeps the same salts. The name
 * never changes, so another local user who saw it in a shared temporary directory
 * can create it again once it is gone. Check a directory at this path with
 * esse_is_trusted_export_base() before reading it or deleting anything in it.
 *
 * @since 2.0.0
 * @return string|WP_Error Export directory path on success, WP_Error on failure.
 */
function esse_get_export_directory_path(): string|WP_Error {
	$temp_dir = esse_get_export_temp_directory();
	if ( '' === $temp_dir ) {
		return new WP_Error( 'temp_dir_unavailable', __( 'Could not determine a private temporary directory for exports.', 'enginescript-site-exporter' ) );
	}

	return trailingslashit( $temp_dir ) . ESSE_EXPORT_DIR_NAME . '-' . substr( esse_normalize_string_value( wp_hash( 'sse-export-base|' . ABSPATH ) ), 0, 16 );
}

/**
 * Gets the capability used to show the exporter menu.
 *
 * @since 2.1.1
 * @return string WordPress capability.
 */
function esse_get_exporter_menu_capability(): string {
	return is_multisite() ? 'manage_network_options' : 'manage_options';
}

/**
 * Checks whether the current user may perform full-site export actions.
 *
 * On multisite, the export contains the full database and files under ABSPATH,
 * so site admins are not sufficient.
 *
 * @since 2.1.1
 * @return bool True when the current user may export, download, or delete exports.
 */
function esse_current_user_can_export_site(): bool {
	if ( is_multisite() ) {
		return is_super_admin() || current_user_can( 'manage_network_options' );
	}

	return current_user_can( 'manage_options' );
}

/**
 * Gets the validation regex for private per-export directory names.
 *
 * @since 2.1.1
 * @return non-empty-string Regex pattern for generated private directory names.
 */
function esse_get_export_private_directory_name_pattern(): string {
	// The pattern ends in \z, not $: a dollar sign also matches before a final line break.
	return '/^' . preg_quote( ESSE_EXPORT_PRIVATE_DIR_PREFIX, '/' ) . '\d{8}_\d{6}-[a-f0-9]{32}\z/';
}

/**
 * Checks whether a directory name matches the generated private export format.
 *
 * @since 2.1.1
 * @param string $directory_name Directory basename to validate.
 * @return bool True when the directory name matches the generated format.
 */
function esse_is_export_private_directory_name( string $directory_name ): bool {
	return 1 === preg_match( esse_get_export_private_directory_name_pattern(), $directory_name );
}

/**
 * Generates a private per-export directory name.
 *
 * @since 2.1.1
 * @return string Private export directory basename.
 */
function esse_generate_private_export_directory_name(): string {
	try {
		$random_suffix = bin2hex( random_bytes( 16 ) );
	} catch ( Exception ) {
		$random_suffix = '';
		for ( $index = 0; $index < 32; ++$index ) {
			$random_suffix .= dechex( wp_rand( 0, 15 ) );
		}
	}

	return ESSE_EXPORT_PRIVATE_DIR_PREFIX . gmdate( 'Ymd_His' ) . '-' . $random_suffix;
}

/**
 * Checks whether a filesystem path has no group or public permission bits.
 *
 * @since 2.1.1
 * @param string $path Path to inspect.
 * @return bool True when group/other permissions are not set.
 */
function esse_has_private_mode( string $path ): bool {
	$permissions = esse_get_filesystem_mode( $path );
	if ( false === $permissions ) {
		return false;
	}

	return 0 === ( $permissions & 0077 );
}

/**
 * Gets a path mode through the WordPress Filesystem API.
 *
 * @since 2.1.1
 * @param string $path Path to inspect.
 * @return int|false Octal permissions as an integer, or false on failure.
 */
function esse_get_filesystem_mode( string $path ): int|false {
	$filesystem = esse_get_filesystem();
	if ( is_wp_error( $filesystem ) ) {
		return false;
	}

	$chmod = esse_normalize_filesystem_scalar( $filesystem->getchmod( $path ) );
	if ( false === $chmod ) {
		return false;
	}

	if ( ! preg_match( '/([0-7]{3,4})$/', (string) $chmod, $matches ) ) {
		return false;
	}

	return (int) octdec( $matches[1] );
}

/**
 * Checks whether a file exists and has content using the WordPress Filesystem API.
 *
 * The export reads a generated file's size while the file is still being
 * written, and PHP caches that reading. The cache is cleared here so that the
 * check sees the finished file, not a size from before it was written.
 *
 * @since 2.1.1
 * @param string $file_path File path to inspect.
 * @return bool True when the file exists and is non-empty.
 */
function esse_filesystem_file_has_content( string $file_path ): bool {
	clearstatcache( true, $file_path );
	$filesystem = esse_get_filesystem();
	if ( is_wp_error( $filesystem ) ) {
		return false;
	}

	if ( ! $filesystem->exists( $file_path ) || ! $filesystem->is_file( $file_path ) ) {
		return false;
	}

	$file_size = esse_normalize_nonnegative_integer( $filesystem->size( $file_path ) );
	return false !== $file_size && $file_size > 0;
}

/**
 * Applies and verifies a private filesystem mode.
 *
 * @since 2.1.1
 * @param string $path Path to chmod.
 * @param int    $mode Mode to apply.
 * @return bool True when chmod succeeds and no group/public bits remain.
 */
function esse_chmod_private_path( string $path, int $mode ): bool {
	$filesystem = esse_get_filesystem();
	if ( is_wp_error( $filesystem ) ) {
		return false;
	}

	if ( ! $filesystem->chmod( $path, $mode ) ) {
		return false;
	}

	clearstatcache( true, $path );

	return esse_has_private_mode( $path );
}

/**
 * Checks that the PHP process's effective user owns a path.
 *
 * A private mode alone does not make a directory private: when PHP runs as root, chmod also
 * succeeds on a directory that another local user created, and that user keeps control of it.
 * Without the posix extension the owner cannot be compared, so the check fails. An export needs
 * the same extension.
 *
 * @since 2.1.4
 * @param string $path Path to check, without following a final symbolic link.
 * @return bool True when the path is owned by the effective user.
 * @SuppressWarnings("PHPMD.ErrorControlOperator")
 */
function esse_is_owned_by_current_process( string $path ): bool {
	if ( ! function_exists( 'posix_geteuid' ) ) {
		return false;
	}

	clearstatcache( true, $path );
	// lstat() and not fileowner(), which follows a link and would report the owner of its target.
	$metadata = @lstat( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Native numeric UID is required because WP_Filesystem_Direct::owner() reports root UID 0 as failure; a missing path fails closed.

	return false !== $metadata && posix_geteuid() === $metadata['uid'];
}

/**
 * Checks that an export base directory can be read from and deleted in.
 *
 * In a shared temporary directory another local user can create the base while the real one is
 * absent. An archive in it could then be offered as an export of this site, and its owner could
 * replace a directory with a link while it is being deleted. Nobody else can replace or change a
 * private directory that this process owns. The mode counts too: that user could move a directory
 * there which this process owns and others can write to. One that others can only read is accepted,
 * so that its exports are still deleted.
 *
 * @since 2.1.4
 * @param string $directory Export base directory path.
 * @return bool True when it is a real directory, not a link, that only the effective user, its owner, can write to.
 */
function esse_is_trusted_export_base( string $directory ): bool {
	clearstatcache( true, $directory );

	if ( is_link( $directory ) || ! is_dir( $directory ) || ! esse_is_owned_by_current_process( $directory ) ) {
		return false;
	}

	$mode = esse_get_filesystem_mode( $directory );

	return false !== $mode && 0 === ( $mode & 0022 );
}

/**
 * Applies and verifies private directory permissions.
 *
 * @since 2.1.1
 * @param string $directory Directory path.
 * @return bool True when the directory is private.
 */
function esse_chmod_private_directory( string $directory ): bool {
	return esse_chmod_private_path( $directory, ESSE_PRIVATE_DIR_MODE );
}

/**
 * Applies and verifies private file permissions.
 *
 * @since 2.1.1
 * @param string $file_path File path.
 * @return bool True when the file is private.
 */
function esse_chmod_private_file( string $file_path ): bool {
	return esse_chmod_private_path( $file_path, ESSE_PRIVATE_FILE_MODE );
}

/**
 * Gets the canonical exporter page URL for this installation mode.
 *
 * Single-site installs use the Tools page. Multisite installs use the one
 * network-level page registered beneath Network Settings.
 *
 * @since 2.1.1
 * @return string Canonical exporter admin URL.
 */
function esse_get_exporter_admin_page_url(): string {
	$admin_url = is_multisite() ? network_admin_url( 'settings.php' ) : admin_url( 'tools.php' );

	return add_query_arg( [ 'page' => 'enginescript-site-exporter' ], $admin_url );
}

/**
 * Redirects back to the exporter admin page.
 *
 * @since 2.0.0
 * @SuppressWarnings("PHPMD.ExitExpression") A redirect must end the request.
 */
function esse_redirect_to_exporter_page(): never {
	wp_safe_redirect( esse_get_exporter_admin_page_url() );
	exit;
}

/**
 * Stops execution with an escaped WordPress error response.
 *
 * @since 2.0.0
 * @param string $message  Error message.
 * @param int    $response HTTP response code.
 *
 * @psalm-suppress InvalidReturnType WordPress exits from wp_die() at runtime.
 */
function esse_wp_die( string $message, int $response = 500 ): never {
	wp_die(
		esc_html( $message ),
		'',
		[
			'response' => absint( $response ),
		]
	);
}

/**
 * Gets WordPress' mutable global filesystem transport when it is direct.
 *
 * @since 2.1.1
 * @return WP_Filesystem_Direct|null Current verified direct transport, or null.
 */
function esse_get_direct_global_filesystem(): ?WP_Filesystem_Direct {
	if ( isset( $GLOBALS['wp_filesystem'] ) && $GLOBALS['wp_filesystem'] instanceof WP_Filesystem_Direct ) {
		return $GLOBALS['wp_filesystem'];
	}

	return null;
}

/**
 * Gets WordPress' database object from its mutable global boundary.
 *
 * @since 2.1.1
 * @return wpdb|null Current database object, or null when unavailable.
 */
function esse_get_wordpress_database(): ?wpdb {
	if ( isset( $GLOBALS['wpdb'] ) && $GLOBALS['wpdb'] instanceof wpdb ) {
		return $GLOBALS['wpdb'];
	}

	return null;
}

/**
 * Gets a verified direct WordPress filesystem instance.
 *
 * Export operations require local path semantics for archive streaming,
 * executable validation, and atomic cleanup. Credential-backed transports do
 * not provide those guarantees, so fail closed unless WordPress selects the
 * direct transport.
 *
 * @since 2.1.1
 * @return WP_Filesystem_Direct|WP_Error Direct filesystem instance on success.
 */
function esse_get_filesystem(): WP_Filesystem_Direct|WP_Error {
	$filesystem = esse_get_direct_global_filesystem();
	if ( null !== $filesystem ) {
		return $filesystem;
	}

	/**
	 * WordPress core is available at runtime.
	 *
	 * @psalm-suppress MissingFile
	 */
	require_once ABSPATH . 'wp-admin/includes/file.php';
	if ( ! WP_Filesystem() ) {
		esse_log( 'Failed to initialize the WordPress Filesystem API.', 'error' );
		return new WP_Error( 'filesystem_init_failed', __( 'Could not initialize the WordPress Filesystem API.', 'enginescript-site-exporter' ) );
	}

	$filesystem = esse_get_direct_global_filesystem();
	if ( null === $filesystem ) {
		esse_log( 'Export operations require the direct WordPress filesystem transport.', 'error' );
		return new WP_Error( 'filesystem_method_unsupported', __( 'This server does not provide the direct filesystem access required for secure exports.', 'enginescript-site-exporter' ) );
	}

	return $filesystem;
}
