<?php
/**
 * Background export: the job record, the process that runs the export, and its state for the page.
 *
 * A web request is stopped by the server's request limits, and an export can take longer. The
 * request therefore only takes the export lease, creates the private directory, and starts WP-CLI
 * in a session of its own. That process runs the plugin's command, which does the export.
 *
 * The process holds a lock on a file in the private directory for as long as it lives. The system
 * releases the lock when the process ends for any reason, so an interrupted export is noticed.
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
 * Gets the option name of the export job record.
 *
 * @since 2.1.4
 * @return string Option name.
 */
function esse_get_export_job_option_name(): string {
	return 'sse_export_job';
}

/**
 * Gets the names that the background process uses in the private export directory.
 *
 * @since 2.1.4
 * @return array{lock:string,log:string} File names.
 */
function esse_get_export_worker_file_names(): array {
	return [
		'lock' => 'worker.lock',
		'log'  => 'worker.log',
	];
}

/**
 * Narrows a stored job record to its canonical shape.
 *
 * @since 2.1.4
 * @param mixed $job Untrusted stored value.
 * @return array{owner:string,state:string,step:string,user_id:int,max_file_size:int,updated_at:int,message:string,filename:string,skipped:array{unreadable:int,links:int,special:int,backslash:int,large:int,changed:int}}|null Canonical record, or null.
 */
function esse_normalize_export_job( mixed $job ): ?array {
	if (
		! is_array( $job )
		|| ! isset( $job['owner'], $job['state'], $job['step'], $job['message'], $job['filename'] )
		|| ! is_string( $job['owner'] )
		|| ! wp_is_uuid( $job['owner'], 4 )
		|| ! in_array( $job['state'], [ 'starting', 'running', 'finished', 'failed' ], true )
		|| ! is_string( $job['step'] )
		|| ! is_string( $job['message'] )
		|| ! is_string( $job['filename'] )
	) {
		return null;
	}

	$user_id       = esse_normalize_nonnegative_integer( $job['user_id'] ?? null );
	$max_file_size = esse_normalize_nonnegative_integer( $job['max_file_size'] ?? null );
	$updated_at    = esse_normalize_nonnegative_integer( $job['updated_at'] ?? null );
	$skipped       = esse_normalize_skipped_export_entry_counts( $job['skipped'] ?? null );
	if ( false === $user_id || false === $max_file_size ) {
		return null;
	}
	if ( false === $updated_at || null === $skipped ) {
		return null;
	}

	return [
		'owner'         => $job['owner'],
		'state'         => $job['state'],
		'step'          => $job['step'],
		'user_id'       => $user_id,
		'max_file_size' => $max_file_size,
		'updated_at'    => $updated_at,
		'message'       => $job['message'],
		'filename'      => $job['filename'],
		'skipped'       => $skipped,
	];
}

/**
 * Reads the job record from the database.
 *
 * @since 2.1.4
 * @return array{owner:string,state:string,step:string,user_id:int,max_file_size:int,updated_at:int,message:string,filename:string,skipped:array{unreadable:int,links:int,special:int,backslash:int,large:int,changed:int}}|null Canonical record, or null.
 */
function esse_get_export_job(): ?array {
	return esse_normalize_export_job( esse_read_current_network_option( esse_get_export_job_option_name() ) );
}

/**
 * Stores the record of an export that is about to start, in place of the previous one.
 *
 * @since 2.1.4
 * @param string $owner         Owner of the export lease.
 * @param int    $max_file_size Per-file size limit selected on the form, in bytes; zero means no limit.
 */
function esse_create_export_job( string $owner, int $max_file_size ): void {
	update_network_option(
		get_current_network_id(),
		esse_get_export_job_option_name(),
		[
			'owner'         => $owner,
			'state'         => 'starting',
			'step'          => '',
			'user_id'       => get_current_user_id(),
			'max_file_size' => $max_file_size,
			'updated_at'    => time(),
			'message'       => '',
			'filename'      => '',
			'skipped'       => esse_get_empty_skipped_export_entry_counts(),
		]
	);
}

/**
 * Changes the job record of one export. The record of another export is left alone.
 *
 * @since 2.1.4
 * @param string $owner   Owner of the export lease.
 * @param array  $changes Fields to change.
 * @psalm-param array{state?:string,step?:string,message?:string,filename?:string,skipped?:array{unreadable:int,links:int,special:int,backslash:int,large:int,changed:int}} $changes
 */
function esse_update_export_job( string $owner, array $changes ): void {
	$job = esse_get_export_job();
	if ( null === $job || $job['owner'] !== $owner ) {
		return;
	}

	update_network_option( get_current_network_id(), esse_get_export_job_option_name(), array_merge( $job, $changes, [ 'updated_at' => time() ] ) );
}

/**
 * Records which part of the work the current export has reached.
 *
 * @since 2.1.4
 * @param string $step Step key.
 * @psalm-param 'database'|'files'|'bundle' $step
 */
function esse_report_export_step( string $step ): void {
	$lease = esse_get_current_export_lease();
	if ( null !== $lease ) {
		esse_update_export_job( $lease['owner'], [ 'step' => $step ] );
	}
}

/**
 * Records that an export failed, for the page and in the log.
 *
 * @since 2.1.4
 * @param string $owner   Owner of the export lease.
 * @param string $message Translated error message.
 */
function esse_fail_export_job( string $owner, string $message ): void {
	esse_update_export_job(
		$owner,
		[
			'state'   => 'failed',
			'message' => $message,
		]
	);
	esse_log( 'Export error: ' . $message, 'error' );
}

/**
 * Opens and locks the lock file of a background export.
 *
 * The page tests the lock with a shared lock for a moment, so an attempt that finds it taken is
 * repeated.
 *
 * @since 2.1.4
 * @param string $export_dir Private export directory.
 * @return resource|null Locked handle, or null when another process holds the lock.
 * @SuppressWarnings("PHPMD.ErrorControlOperator")
 */
function esse_lock_export_worker_file( string $export_dir ) {
	// "e" keeps the handle, and with it the lock, out of the child processes.
	$handle = @fopen( trailingslashit( $export_dir ) . esse_get_export_worker_file_names()['lock'], 'ce' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.PHP.NoSilencedErrors.Discouraged -- WP_Filesystem cannot lock a file.
	if ( false === $handle ) {
		return null;
	}

	for ( $attempt = 0; $attempt < 20; ++$attempt ) {
		if ( flock( $handle, LOCK_EX | LOCK_NB ) ) { // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_flock -- The file is below the WordPress temporary directory.
			return $handle;
		}
		usleep( 50000 );
	}

	fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the lock handle that was not acquired.
	return null;
}

/**
 * Checks whether the process of an export is gone.
 *
 * The process locks the file before it records that it has taken over the export. Until then the
 * file can be missing, or exist for a moment without its lock, so the lease must be older than any
 * start can take.
 *
 * @since 2.1.4
 * @param array $lease Stored export lease.
 * @psalm-param array{owner:string,heartbeat_at:int,expires_at:int,export_dir_name:string,...} $lease
 * @return bool True only when the export can no longer be running.
 * @SuppressWarnings("PHPMD.ErrorControlOperator")
 */
function esse_is_export_interrupted( array $lease ): bool {
	$export_dir = esse_get_export_directory_path();
	if ( is_wp_error( $export_dir ) || ! esse_is_trusted_export_base( $export_dir ) ) {
		return $lease['expires_at'] <= time();
	}

	// Read before the lock is tested: a process that has taken over holds its lock.
	$job         = esse_get_export_job();
	$is_starting = null !== $job && $job['owner'] === $lease['owner'] && 'starting' === $job['state'];
	$lock_path   = trailingslashit( $export_dir ) . $lease['export_dir_name'] . '/' . esse_get_export_worker_file_names()['lock'];
	if ( $is_starting || '' === $lease['export_dir_name'] || ! is_file( $lock_path ) ) {
		return time() - $lease['heartbeat_at'] > 2 * ESSE_EXPORT_START_TIMEOUT_SECONDS;
	}

	$handle = @fopen( $lock_path, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.PHP.NoSilencedErrors.Discouraged -- WP_Filesystem cannot test a lock, and the file can disappear when the export ends.
	if ( false === $handle ) {
		return $lease['expires_at'] <= time();
	}

	$is_free = flock( $handle, LOCK_SH | LOCK_NB ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_flock -- The file is below the WordPress temporary directory.
	fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the lock test at once.

	return $is_free;
}

/**
 * Reads what the background process printed, cleaned for the log and the page.
 *
 * WP-CLI and PHP print hints around an error, so the lines that name an error are preferred.
 *
 * @since 2.1.4
 * @param string $export_dir Private export directory.
 * @return string Error lines, or else the last lines of the output, or an empty string.
 */
function esse_get_export_worker_output( string $export_dir ): string {
	$log_path = trailingslashit( $export_dir ) . esse_get_export_worker_file_names()['log'];
	if ( is_link( $log_path ) || ! is_file( $log_path ) ) {
		return '';
	}

	$size   = filesize( $log_path );
	$output = file_get_contents( $log_path, false, null, max( 0, (int) $size - 8192 ), 8192 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents,WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- A bounded read of the end of a local file.
	$lines  = preg_split( '/\R+/', trim( esse_normalize_string_value( $output ) ) );
	$lines  = false === $lines ? [] : $lines;
	$errors = array_filter( $lines, static fn ( string $line ): bool => 1 === preg_match( '/\berror:/i', $line ) );

	return esse_sanitize_wp_cli_output( implode( "\n", [] === $errors ? array_slice( $lines, -5 ) : array_slice( $errors, 0, 2 ) ) );
}

/**
 * Cleans up after an export whose process ended without finishing it.
 *
 * Deleting the exact stored lease decides the race with an export that ends normally at this
 * moment: it removes its own lease, and then nothing is done here.
 *
 * @since 2.1.4
 */
function esse_recover_interrupted_export(): void {
	$lease = esse_get_stored_export_lease();
	if ( null === $lease || is_wp_error( $lease ) || ! esse_is_export_interrupted( $lease ) || ! esse_compare_and_delete_export_lease( $lease ) ) {
		return;
	}

	$export_dir = esse_get_export_directory_path();
	if ( '' !== $lease['export_dir_name'] && ! is_wp_error( $export_dir ) && esse_is_trusted_export_base( $export_dir ) ) {
		$output = esse_get_export_worker_output( trailingslashit( $export_dir ) . $lease['export_dir_name'] );
		if ( '' !== $output ) {
			esse_log( 'Last output of the interrupted export: ' . $output, 'error' );
		}
	}

	esse_cleanup_expired_lease_directory( $lease );
	esse_fail_export_job( $lease['owner'], esse_get_interrupted_export_message() );
}

/**
 * Gets the message for an export whose process ended without finishing it.
 *
 * @since 2.1.4
 * @return string Translated message.
 */
function esse_get_interrupted_export_message(): string {
	return __( 'The export was interrupted before it was finished, for example by a server restart or because the server ran out of memory. Its files were removed. You can start a new export.', 'enginescript-site-exporter' );
}

/**
 * Gets the export that is running now.
 *
 * @since 2.1.4
 * @return array{started_at:int,step:string}|null Start time and step, or null when no export runs.
 */
function esse_get_running_export(): ?array {
	esse_recover_interrupted_export();

	$lease = esse_get_stored_export_lease();
	if ( null === $lease || is_wp_error( $lease ) || $lease['expires_at'] <= time() ) {
		return null;
	}

	$job = esse_get_export_job();
	return [
		'started_at' => $lease['started_at'],
		'step'       => null !== $job && $job['owner'] === $lease['owner'] ? $job['step'] : '',
	];
}

/**
 * Describes the running export for the page.
 *
 * The text changes only with the step, because a screen reader announces every change.
 *
 * @since 2.1.4
 * @param array{started_at:int,step:string} $export Running export.
 * @return string Translated sentence.
 */
function esse_get_running_export_message( array $export ): string {
	$steps = [
		'database' => __( 'exporting the database', 'enginescript-site-exporter' ),
		'files'    => __( 'archiving the files', 'enginescript-site-exporter' ),
		'bundle'   => __( 'creating the ZIP file', 'enginescript-site-exporter' ),
	];

	return sprintf(
		/* translators: 1: current step, for example "archiving the files", 2: time of day, for example "3:15 pm" */
		__( 'An export is running: %1$s. It started at %2$s.', 'enginescript-site-exporter' ),
		$steps[ $export['step'] ] ?? __( 'starting', 'enginescript-site-exporter' ),
		esse_normalize_string_value( wp_date( esse_normalize_string_value( get_option( 'time_format' ), 'H:i' ), $export['started_at'] ) )
	);
}

/**
 * Answers the page's question whether an export is still running.
 *
 * @since 2.1.4
 */
function esse_handle_export_status(): void {
	if ( false === check_ajax_referer( 'sse_export_status', false, false ) || ! esse_current_user_can_export_site() ) {
		wp_send_json_error( null, 403 );
	}

	$export = esse_get_running_export();
	wp_send_json_success(
		[
			'running' => null !== $export,
			'message' => null === $export ? '' : esse_get_running_export_message( $export ),
		]
	);
}

/**
 * Builds the WP-CLI command that runs an export.
 *
 * The URL is passed because wp-config.php files often read the host name of the request.
 *
 * @since 2.1.4
 * @param string $wp_cli_path Validated path of the WP-CLI executable.
 * @param string $owner       Owner of the export lease.
 * @return non-empty-list<string> Command and arguments.
 */
function esse_get_export_worker_command( string $wp_cli_path, string $owner ): array {
	$command = [ $wp_cli_path, 'esse-run-export', $owner, '--path=' . ABSPATH, '--url=' . esse_normalize_string_value( home_url( '/' ) ), '--skip-packages', '--no-color' ];

	return [ ...$command, ...esse_get_wp_cli_root_arguments() ];
}

/**
 * Gets a trusted command prefix that starts a program apart from this request.
 *
 * `setsid` gives the program a session of its own and the shell returns at once, so neither the
 * end of the request nor a killed PHP worker reaches it. File descriptor 3 stays open: it tells the
 * starting request whether the program is alive. The other descriptors of the PHP worker, such as
 * its database connection, are closed. The command is passed as separate arguments, which the
 * shell does not interpret.
 *
 * @since 2.1.4
 * @return array<int,string>|WP_Error Command prefix.
 * @phpstan-return non-empty-list<string>|WP_Error
 * @psalm-return non-empty-list<string>|WP_Error
 */
function esse_get_export_worker_launcher(): array|WP_Error {
	$launcher = esse_get_trusted_system_command( 'setsid' );
	$shell    = esse_get_trusted_system_command( 'sh' );
	if ( [] === $launcher || [] === $shell ) {
		return new WP_Error( 'export_worker_unavailable', __( 'Secure process execution is disabled on this server.', 'enginescript-site-exporter' ) );
	}

	return [ ...$launcher, ...$shell, '-c', '"$@" </dev/null 4>&- 5>&- 6>&- 7>&- 8>&- 9>&- &', 'esse-worker' ];
}

/**
 * Waits until the background process has taken over the export.
 *
 * @since 2.1.4
 * @param string   $owner      Owner of the export lease.
 * @param resource $alive_pipe Pipe that closes when the process ends.
 * @return bool True when the process took over.
 */
function esse_wait_for_export_worker( string $owner, $alive_pipe ): bool {
	stream_set_blocking( $alive_pipe, false );
	$deadline = esse_get_monotonic_time() + (float) ESSE_EXPORT_START_TIMEOUT_SECONDS;

	do {
		fread( $alive_pipe, 1 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Detects the end of the pipe; nothing is written to it.
		$has_ended = feof( $alive_pipe );

		// Read after the pipe: a small export can already be finished when its process ends.
		$job = esse_get_export_job();
		if ( null !== $job && $job['owner'] === $owner && 'starting' !== $job['state'] ) {
			return true;
		}

		if ( $has_ended ) {
			return false;
		}

		usleep( 100000 );
	} while ( esse_get_monotonic_time() < $deadline );

	return false;
}

/**
 * Stops a background process that did not take over the export in time.
 *
 * Call this only after the lease was released. The process can then no longer take over the
 * export, so a running export is never stopped here.
 *
 * @since 2.1.4
 * @param int $process_group_id Process group of the process, or zero when it has ended.
 */
function esse_stop_export_worker( int $process_group_id ): void {
	if ( $process_group_id <= 1 || ! posix_kill( -$process_group_id, 9 ) ) {
		return;
	}

	// Its files are deleted next, so give the system a moment to end it.
	for ( $attempt = 0; $attempt < 20; ++$attempt ) {
		if ( ! esse_is_wp_cli_process_group_running( $process_group_id ) ) {
			return;
		}
		usleep( 50000 );
	}
}

/**
 * Starts a command apart from this request and waits until it has taken over the export.
 *
 * @since 2.1.4
 * @param array  $command          Command and arguments.
 * @param string $owner            Owner of the export lease.
 * @param string $export_dir       Private export directory.
 * @param int    $process_group_id Set to the process group when the process still runs but did not take over in time.
 * @phpstan-param non-empty-list<string> $command
 * @psalm-param non-empty-list<string> $command
 * @return true|WP_Error True when the export runs in the background.
 */
function esse_start_export_worker( array $command, string $owner, string $export_dir, int &$process_group_id = 0 ): true|WP_Error {
	$launcher = esse_get_export_worker_launcher();
	if ( is_wp_error( $launcher ) ) {
		return $launcher;
	}

	$log_path = trailingslashit( $export_dir ) . esse_get_export_worker_file_names()['log'];
	$pipes    = [];

	// Not a command injection: an argument list of verified executables and fixed arguments, which no shell interprets.
	/* nosemgrep: php.lang.security.exec-use.exec-use, php_exec_rule-exec-use */
	$process = proc_open( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open,Generic.PHP.ForbiddenFunctions.Found -- Verified executables and fixed arguments, not interpreted by a shell; the export's own limits bound the process.
		[ ...$launcher, ...$command ],
		[
			0 => [ 'file', '/dev/null', 'r' ],
			1 => [ 'file', $log_path, 'a' ],
			2 => [ 'file', $log_path, 'a' ],
			3 => [ 'pipe', 'w' ],
		],
		$pipes,
		'/',
		esse_get_wp_cli_process_environment( $export_dir )
	);
	if ( ! is_resource( $process ) || ! isset( $pipes[3] ) ) {
		return new WP_Error( 'export_worker_failed', __( 'The background export could not be started.', 'enginescript-site-exporter' ) );
	}

	// setsid keeps the process ID, which becomes the ID of the new session and its process group.
	$session_id  = proc_get_status( $process )['pid'];
	$has_started = esse_wait_for_export_worker( $owner, $pipes[3] );
	if ( ! $has_started && ! feof( $pipes[3] ) ) {
		$process_group_id = $session_id;
	}
	esse_close_wp_cli_process_pipes( $pipes );
	proc_close( $process );
	if ( $has_started ) {
		return true;
	}

	$output = esse_get_export_worker_output( $export_dir );
	return new WP_Error(
		'export_worker_failed',
		'' === $output
			? __( 'The background export could not be started.', 'enginescript-site-exporter' )
			/* translators: %s: output of WP-CLI */
			: sprintf( __( 'The background export could not be started. WP-CLI reported: %s', 'enginescript-site-exporter' ), $output )
	);
}

/**
 * Checks the requirements, creates the private directory, and starts the background process.
 *
 * @since 2.1.4
 * @param array      $lease            Owned export lease, updated with the private directory.
 * @param array|null $export_paths     Export paths, set once the directory exists.
 * @param int        $process_group_id Set to the process group when the process still runs but did not take over in time.
 * @psalm-param array{owner:string,started_at:int,heartbeat_at:int,expires_at:int,export_dir_name:string} $lease
 * @psalm-param array{export_dir:string,export_dir_name:string}|null $export_paths
 * @return true|WP_Error True when the export runs in the background.
 */
function esse_prepare_and_start_export_worker( array &$lease, ?array &$export_paths, int &$process_group_id ): true|WP_Error {
	$wp_cli_path = esse_get_safe_wp_cli_path();
	if ( is_wp_error( $wp_cli_path ) ) {
		return $wp_cli_path;
	}

	$identity = esse_get_executable_identity( $wp_cli_path );
	if ( is_wp_error( $identity ) ) {
		return $identity;
	}

	$directory_result = esse_prepare_export_workflow_directory( $lease );
	if ( is_wp_error( $directory_result ) ) {
		return $directory_result;
	}
	$export_paths = $directory_result;
	esse_record_export_temp_directory();

	$command    = esse_get_export_worker_command( $wp_cli_path, $lease['owner'] );
	$can_launch = esse_verify_wp_cli_launch( $command, $identity );
	if ( is_wp_error( $can_launch ) ) {
		return $can_launch;
	}

	return esse_start_export_worker( $command, $lease['owner'], $export_paths['export_dir'], $process_group_id );
}

/**
 * Starts an export in the background.
 *
 * When this returns true, the background process owns the lease and the private directory. On
 * failure both are removed again.
 *
 * @since 2.1.4
 * @param int $max_file_size Per-file size limit selected on the form, in bytes; zero means no limit.
 * @return true|WP_Error True when the export runs in the background.
 */
function esse_start_background_export( int $max_file_size ): true|WP_Error {
	esse_recover_interrupted_export();
	$lease = esse_acquire_export_lease();
	if ( is_wp_error( $lease ) ) {
		return $lease;
	}

	esse_set_current_export_lease( $lease );
	$recovery_schedule = esse_schedule_export_recovery( $lease );
	if ( is_wp_error( $recovery_schedule ) ) {
		esse_release_export_lease( $lease );
		esse_clear_current_export_lease();
		return $recovery_schedule;
	}

	esse_initialize_export_resource_budget( $max_file_size );
	esse_cleanup_stale_export_directories();
	esse_create_export_job( $lease['owner'], $max_file_size );

	$previous_umask   = umask( 0077 );
	$export_paths     = null;
	$process_group_id = 0;
	$started          = null;
	try {
		$started = esse_prepare_and_start_export_worker( $lease, $export_paths, $process_group_id );
	} finally {
		// The lease can only be released while no process has taken it over; one that did is left to work.
		if ( true !== $started && esse_release_export_lease( esse_get_current_export_lease() ?? $lease ) ) {
			esse_stop_export_worker( $process_group_id );
			if ( is_array( $export_paths ) ) {
				esse_delete_directory_tree( $export_paths['export_dir'] );
			}
			esse_update_export_job( $lease['owner'], [ 'state' => 'failed' ] );
		} else {
			$started = true;
		}

		umask( $previous_umask );
		esse_clear_current_export_lease();
		esse_clear_export_resource_budget();
	}

	return $started;
}

/**
 * Runs a prepared export. This is the WP-CLI command that the export request starts.
 *
 * @since 2.1.4
 * @param array<array-key,mixed> $args Positional arguments: the owner of the export lease.
 * @SuppressWarnings("PHPMD.StaticAccess") WP-CLI offers only static methods.
 */
function esse_run_export_command( array $args ): void {
	$result = esse_run_background_export( esse_normalize_string_value( $args[0] ?? '' ) );
	if ( is_wp_error( $result ) ) {
		WP_CLI::error( $result->get_error_message() );
	}
}

/**
 * Gets the private directory that the export request created.
 *
 * @since 2.1.4
 * @param string $export_dir_name Directory name in the export lease.
 * @return array{export_dir:string,export_dir_name:string}|WP_Error Export paths or error.
 */
function esse_get_prepared_export_paths( string $export_dir_name ): array|WP_Error {
	$base = esse_get_export_directory_path();
	if ( is_wp_error( $base ) ) {
		return $base;
	}

	$export_dir = trailingslashit( $base ) . $export_dir_name;
	if ( ! esse_is_export_private_directory_name( $export_dir_name ) || ! esse_is_trusted_export_base( $base ) || is_link( $export_dir ) || ! is_dir( $export_dir ) || ! esse_is_owned_by_current_process( $export_dir ) ) {
		return new WP_Error( 'export_directory_missing', __( 'The background process did not find the private export directory.', 'enginescript-site-exporter' ) );
	}

	return [
		'export_dir'      => $export_dir,
		'export_dir_name' => $export_dir_name,
	];
}

/**
 * Takes over a prepared export and runs it to its end.
 *
 * An error is returned only while the starting request still owns the export and cleans up. Later
 * failures are recorded in the job.
 *
 * @since 2.1.4
 * @param string $owner Owner of the export lease.
 * @return true|WP_Error True when the export was taken over, whatever its result.
 */
function esse_run_background_export( string $owner ): true|WP_Error {
	$lease = esse_get_stored_export_lease();
	$job   = esse_get_export_job();
	if ( null === $lease || is_wp_error( $lease ) || null === $job || $lease['owner'] !== $owner || $job['owner'] !== $owner || 'starting' !== $job['state'] ) {
		return new WP_Error( 'export_job_missing', __( 'No prepared export was found. Start an export on the Site Exporter page.', 'enginescript-site-exporter' ) );
	}

	$export_paths = esse_get_prepared_export_paths( $lease['export_dir_name'] );
	if ( is_wp_error( $export_paths ) ) {
		return $export_paths;
	}

	$lock = esse_lock_export_worker_file( $export_paths['export_dir'] );
	if ( null === $lock ) {
		return new WP_Error( 'export_worker_locked', __( 'Another process is already running this export.', 'enginescript-site-exporter' ) );
	}

	$lease = esse_claim_export_lease( $lease );
	if ( is_wp_error( $lease ) ) {
		fclose( $lock ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the lock of an export that was not taken over.
		return $lease;
	}

	esse_set_current_export_lease( $lease );
	esse_update_export_job( $owner, [ 'state' => 'running' ] );

	// Records name the user who started the export, and messages are in that user's language.
	wp_set_current_user( $job['user_id'] );
	switch_to_user_locale( $job['user_id'] );
	esse_complete_background_export( $owner, $export_paths, $job['max_file_size'], $lock );

	return true;
}

/**
 * Builds the archive, records the result, and releases everything the export holds.
 *
 * @since 2.1.4
 * @param string                                          $owner         Owner of the export lease.
 * @param array{export_dir:string,export_dir_name:string} $export_paths  Private export paths.
 * @param int                                             $max_file_size Per-file size limit in bytes; zero means no limit.
 * @param resource                                        $lock          Locked handle of the lock file.
 */
function esse_complete_background_export( string $owner, array $export_paths, int $max_file_size, $lock ): void {
	esse_raise_export_execution_time_limit();
	esse_initialize_export_resource_budget( $max_file_size );
	$previous_umask = umask( 0077 );
	$is_finished    = false;

	try {
		$zip_result = esse_build_export_workflow_archive( $export_paths );
		if ( is_wp_error( $zip_result ) ) {
			esse_fail_export_job( $owner, $zip_result->get_error_message() );
		} else {
			esse_record_finished_export( $zip_result );
			esse_update_export_job(
				$owner,
				[
					'state'    => 'finished',
					'filename' => $zip_result['filename'],
					'skipped'  => esse_get_skipped_export_entry_counts(),
				]
			);
			$is_finished = true;
		}
	} catch ( Throwable $error ) {
		esse_log( 'The background export stopped with an error: ' . $error->getMessage(), 'error' );
		esse_fail_export_job( $owner, esse_get_interrupted_export_message() );
	} finally {
		if ( ! $is_finished ) {
			esse_delete_directory_tree( $export_paths['export_dir'] );
		}

		// The result is stored first and the lock is held longest, so the page never takes a finished export for an interrupted one.
		$lease = esse_get_current_export_lease();
		if ( null !== $lease && ! esse_release_export_lease( $lease ) ) {
			esse_log( 'The owned export lease was not present during final release.', 'warning' );
		}
		foreach ( esse_get_export_worker_file_names() as $file_name ) {
			$file_path = trailingslashit( $export_paths['export_dir'] ) . $file_name;
			if ( is_file( $file_path ) ) {
				wp_delete_file_from_directory( $file_path, $export_paths['export_dir'] );
			}
		}
		fclose( $lock ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the lock of the finished process.

		umask( $previous_umask );
		esse_clear_current_export_lease();
		esse_clear_export_resource_budget();
	}
}
