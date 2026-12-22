<?php
/**
 * Export workflow: request handling, resource limits, directory setup, database export.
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
 * Gets a monotonic timestamp for request-local duration measurements.
 *
 * @since 2.1.1
 * @return float Monotonic seconds.
 */
function esse_get_monotonic_time(): float {
	return hrtime( true ) / 1000000000;
}

/**
 * Gets the per-file size limits offered on the export form.
 *
 * The form markup and the request validation both read this list, so a
 * submitted value is accepted only when the form could have sent it.
 *
 * @since 2.1.1
 * @return array<int,string> Labels keyed by the limit in bytes; zero means no limit.
 */
function esse_get_export_file_size_options(): array {
	return [
		0          => __( 'No per-file limit', 'enginescript-site-exporter' ),
		104857600  => __( '100 MiB', 'enginescript-site-exporter' ),
		524288000  => __( '500 MiB', 'enginescript-site-exporter' ),
		1073741824 => __( '1 GiB', 'enginescript-site-exporter' ),
	];
}

/**
 * Initializes aggregate resource accounting for one export request.
 *
 * The per-file size limit travels with the request from here on, so another
 * submission by the same user cannot change or remove it.
 *
 * @since 2.1.1
 * @param int $selected_max_file_size Per-file size limit selected on the form, in bytes; zero means no limit.
 */
function esse_initialize_export_resource_budget( int $selected_max_file_size = 0 ): void {
	$selected_max_file_size = max( 0, $selected_max_file_size );

	/**
	 * Filters the maximum allowed file size for inclusion in the export.
	 *
	 * @since 1.8.5
	 *
	 * @param int $max_file_size Maximum file size in bytes. Default is user's selection or 0 (no limit).
	 */
	$filtered_max_file_size = esse_normalize_nonnegative_integer( apply_filters( ESSE_FILTER_MAX_FILE_SIZE, $selected_max_file_size ) );

	esse_set_export_resource_budget(
		[
			'started_at'      => esse_get_monotonic_time(),
			'entries'         => 0,
			'source_bytes'    => 0,
			'generated_paths' => [],
			'max_file_size'   => false === $filtered_max_file_size ? $selected_max_file_size : $filtered_max_file_size,
			'skipped'         => esse_get_empty_skipped_export_entry_counts(),
		]
	);
}

/**
 * Gets the zeroed counters for entries the files archive leaves out.
 *
 * @since 2.1.1
 * @return array{unreadable:int,links:int,special:int,backslash:int,large:int,changed:int} Counters keyed by reason.
 */
function esse_get_empty_skipped_export_entry_counts(): array {
	return [
		'unreadable' => 0,
		'links'      => 0,
		'special'    => 0,
		'backslash'  => 0,
		'large'      => 0,
		'changed'    => 0,
	];
}

/**
 * Narrows the stored skipped-entry counters to their canonical shape.
 *
 * @since 2.1.1
 * @param mixed $skipped Untrusted request-local value.
 * @return array{unreadable:int,links:int,special:int,backslash:int,large:int,changed:int}|null Canonical counters, or null.
 */
function esse_normalize_skipped_export_entry_counts( mixed $skipped ): ?array {
	if ( ! is_array( $skipped ) ) {
		return null;
	}

	$counts = esse_get_empty_skipped_export_entry_counts();
	foreach ( array_keys( $counts ) as $reason ) {
		$count = esse_normalize_nonnegative_integer( $skipped[ $reason ] ?? null );
		if ( false === $count ) {
			return null;
		}

		$counts[ $reason ] = $count;
	}

	return $counts;
}

/**
 * Counts one entry that the files archive leaves out or stores incomplete.
 *
 * @since 2.1.1
 * @param string $reason Counter to raise.
 * @psalm-param 'unreadable'|'links'|'special'|'backslash'|'large'|'changed' $reason
 */
function esse_count_skipped_export_entry( string $reason ): void {
	$budget = esse_get_export_resource_budget();
	if ( null === $budget ) {
		return;
	}

	++$budget['skipped'][ $reason ];
	esse_set_export_resource_budget( $budget );
}

/**
 * Gets the counters for entries the files archive left out so far.
 *
 * @since 2.1.1
 * @return array{unreadable:int,links:int,special:int,backslash:int,large:int,changed:int} Counters keyed by reason.
 */
function esse_get_skipped_export_entry_counts(): array {
	$budget = esse_get_export_resource_budget();

	return null === $budget ? esse_get_empty_skipped_export_entry_counts() : $budget['skipped'];
}

/**
 * Gets the per-file size limit that applies to the current export request.
 *
 * @since 2.1.1
 * @return int Limit in bytes; zero means no limit.
 */
function esse_get_export_max_file_size(): int {
	$budget = esse_get_export_resource_budget();

	return null === $budget ? 0 : $budget['max_file_size'];
}

/**
 * Clears request-local aggregate resource accounting.
 *
 * @since 2.1.1
 */
function esse_clear_export_resource_budget(): void {
	unset( $GLOBALS['esse_export_resource_budget'] );
}

/**
 * Narrows request-local export resource accounting to its canonical shape.
 *
 * @since 2.1.1
 * @param mixed $budget Untrusted request-local global value.
 * @return array{started_at:float,entries:int,source_bytes:int,generated_paths:array<string,true>,max_file_size:int,skipped:array{unreadable:int,links:int,special:int,backslash:int,large:int,changed:int}}|null Canonical budget, or null.
 */
function esse_normalize_export_resource_budget( mixed $budget ): ?array {
	if (
		! is_array( $budget )
		|| ! isset( $budget['started_at'], $budget['entries'], $budget['source_bytes'], $budget['generated_paths'], $budget['max_file_size'], $budget['skipped'] )
		|| ! is_array( $budget['generated_paths'] )
		|| ( ! is_int( $budget['started_at'] ) && ! is_float( $budget['started_at'] ) )
	) {
		return null;
	}

	$started_at   = (float) $budget['started_at'];
	$entries      = esse_normalize_nonnegative_integer( $budget['entries'] );
	$source_bytes = esse_normalize_nonnegative_integer( $budget['source_bytes'] );
	if ( ! is_finite( $started_at ) || $started_at < 0 || false === $entries || false === $source_bytes ) {
		return null;
	}

	$max_file_size = esse_normalize_nonnegative_integer( $budget['max_file_size'] );
	$skipped       = esse_normalize_skipped_export_entry_counts( $budget['skipped'] );
	if ( false === $max_file_size || null === $skipped ) {
		return null;
	}

	return [
		'started_at'      => $started_at,
		'entries'         => $entries,
		'source_bytes'    => $source_bytes,
		'generated_paths' => esse_normalize_generated_export_paths( $budget['generated_paths'] ),
		'max_file_size'   => $max_file_size,
		'skipped'         => $skipped,
	];
}

/**
 * Narrows the tracked generated paths to their canonical shape.
 *
 * @since 2.1.1
 * @param array<array-key,mixed> $paths Untrusted request-local value.
 * @return array<string,true> Tracked paths.
 */
function esse_normalize_generated_export_paths( array $paths ): array {
	$generated_paths = [];
	foreach ( array_keys( $paths ) as $path ) {
		if ( is_string( $path ) && true === $paths[ $path ] ) {
			$generated_paths[ $path ] = true;
		}
	}

	return $generated_paths;
}

/**
 * Gets canonical request-local export resource accounting.
 *
 * @since 2.1.1
 * @return array{started_at:float,entries:int,source_bytes:int,generated_paths:array<string,true>,max_file_size:int,skipped:array{unreadable:int,links:int,special:int,backslash:int,large:int,changed:int}}|null Canonical budget, or null.
 */
function esse_get_export_resource_budget(): ?array {
	return esse_normalize_export_resource_budget( $GLOBALS['esse_export_resource_budget'] ?? null );
}

/**
 * Stores canonical request-local export resource accounting.
 *
 * @since 2.1.1
 * @param array $budget Canonical export resource budget.
 * @psalm-param array{started_at:float,entries:int,source_bytes:int,generated_paths:array<string,true>,max_file_size:int,skipped:array{unreadable:int,links:int,special:int,backslash:int,large:int,changed:int}} $budget
 */
function esse_set_export_resource_budget( array $budget ): void {
	$GLOBALS['esse_export_resource_budget'] = $budget;
}

/**
 * Gets a positive integer export limit after applying a filter.
 *
 * @since 2.1.1
 * @param non-empty-string $filter_name   Filter name.
 * @param int              $default_value Default limit.
 * @return int Positive configured limit.
 */
function esse_get_export_resource_limit( string $filter_name, int $default_value ): int {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Callers pass one of the plugin's published filter names, which keep the sse_ prefix for existing sites.
	$value = esse_normalize_nonnegative_integer( apply_filters( $filter_name, $default_value ) );
	return false !== $value && $value > 0 ? $value : $default_value;
}

/**
 * Aligns PHP's request timer with the bounded overall export policy.
 *
 * The limit is never made unlimited or raised above the plugin's conservative
 * 30-minute default. Hosts that prohibit runtime changes retain their lower
 * limit and the owner-bound recovery event handles an interrupted request.
 *
 * @since 2.1.1
 */
function esse_raise_export_execution_time_limit(): void {
	if ( ! function_exists( 'set_time_limit' ) ) {
		return;
	}

	$current_limit = esse_get_execution_time_limit();
	$target_limit  = min( ESSE_DEFAULT_MAX_EXPORT_SECONDS, esse_get_export_resource_limit( 'sse_max_export_seconds', ESSE_DEFAULT_MAX_EXPORT_SECONDS ) );
	if ( 0 === $current_limit || $current_limit >= $target_limit ) {
		return;
	}

	set_time_limit( $target_limit ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Finite request timer capped by export policy; monotonic budgets and owner-bound recovery remain enforced.
}

/**
 * Gets the remaining monotonic overall work budget.
 *
 * @since 2.1.1
 * @return float|WP_Error Positive remaining seconds, or a limit error.
 */
function esse_get_remaining_export_seconds(): float|WP_Error {
	$budget = esse_get_export_resource_budget();
	if ( null === $budget ) {
		return new WP_Error( 'export_budget_uninitialized', __( 'The resource accounting of the export was not initialized.', 'enginescript-site-exporter' ) );
	}

	$max_seconds = esse_get_export_resource_limit( 'sse_max_export_seconds', ESSE_DEFAULT_MAX_EXPORT_SECONDS );
	$remaining   = (float) $max_seconds - ( esse_get_monotonic_time() - $budget['started_at'] );
	if ( $remaining <= 0 ) {
		return new WP_Error( 'export_time_limit', __( 'The export exceeded its configured processing time limit.', 'enginescript-site-exporter' ) );
	}

	return $remaining;
}

/**
 * Totals the current sizes of every tracked generated path.
 *
 * @since 2.1.1
 * @param array $budget Canonical resource budget.
 * @psalm-param array{generated_paths:array<string,true>,...} $budget
 * @return int|WP_Error Generated bytes or a size-limit error on overflow.
 * @SuppressWarnings("PHPMD.ErrorControlOperator")
 */
function esse_get_generated_export_bytes( array $budget ): int|WP_Error {
	$generated_bytes = 0;
	foreach ( array_keys( $budget['generated_paths'] ) as $generated_path ) {
		clearstatcache( true, $generated_path );
		$file_size = @filesize( $generated_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Tracked outputs may not exist yet or may be removed between live checks.
		if ( false === $file_size ) {
			continue;
		}

		if ( $file_size > PHP_INT_MAX - $generated_bytes ) {
			return new WP_Error( 'export_generated_size_limit', __( 'The generated export exceeds the configured aggregate size limit.', 'enginescript-site-exporter' ) );
		}

		$generated_bytes += $file_size;
	}

	return $generated_bytes;
}

/**
 * Checks elapsed time, lease liveness, and reserved free disk space.
 *
 * @since 2.1.1
 * @param string $path             Filesystem path whose volume should be checked.
 * @param int    $additional_bytes Additional output bytes that must fit safely.
 * @return true|WP_Error True within limits, otherwise an error.
 */
function esse_check_export_resource_budget( string $path, int $additional_bytes = 0 ): true|WP_Error {
	$lease_check = esse_renew_current_export_lease();
	if ( is_wp_error( $lease_check ) ) {
		return $lease_check;
	}

	$remaining = esse_get_remaining_export_seconds();
	if ( is_wp_error( $remaining ) ) {
		return $remaining;
	}

	// Deactivating the plugin removes the working directory of an export that is still running.
	clearstatcache( true, $path );
	if ( ! is_dir( $path ) ) {
		return new WP_Error( 'export_directory_missing', __( 'The export stopped because its working directory was removed.', 'enginescript-site-exporter' ) );
	}

	$free_bytes = disk_free_space( $path );
	$minimum    = esse_get_export_resource_limit( 'sse_min_export_free_disk_bytes', ESSE_DEFAULT_MIN_FREE_DISK_BYTES );
	if ( false === $free_bytes || $free_bytes < (float) $minimum || (float) max( 0, $additional_bytes ) > $free_bytes - (float) $minimum ) {
		return new WP_Error( 'export_disk_limit', __( 'The export stopped because the filesystem does not have enough free space.', 'enginescript-site-exporter' ) );
	}

	return true;
}

/**
 * Checks current and projected generated bytes before a blocking write.
 *
 * @since 2.1.1
 * @param int    $additional_bytes Projected additional output bytes.
 * @param string $volume_path      Path used for the free-space check.
 * @return true|WP_Error True when projected output fits.
 */
function esse_check_generated_export_capacity( int $additional_bytes, string $volume_path ): true|WP_Error {
	$budget = esse_get_export_resource_budget();
	if ( null === $budget ) {
		return new WP_Error( 'export_budget_uninitialized', __( 'The resource accounting of the export was not initialized.', 'enginescript-site-exporter' ) );
	}

	$generated_bytes = esse_get_generated_export_bytes( $budget );
	if ( is_wp_error( $generated_bytes ) ) {
		return $generated_bytes;
	}

	$additional_bytes = max( 0, $additional_bytes );
	$maximum_bytes    = esse_get_export_resource_limit( 'sse_max_export_generated_bytes', ESSE_DEFAULT_MAX_EXPORT_GENERATED_BYTES );
	if ( $generated_bytes > $maximum_bytes || $additional_bytes > $maximum_bytes - $generated_bytes ) {
		return new WP_Error( 'export_generated_size_limit', __( 'The generated export exceeds the configured aggregate size limit.', 'enginescript-site-exporter' ) );
	}

	return esse_check_export_resource_budget( $volume_path, $additional_bytes );
}

/**
 * Records one source archive entry against aggregate limits.
 *
 * @since 2.1.1
 * @param int    $source_bytes Source file size, or zero for a directory.
 * @param string $volume_path  Path used for the free-space check.
 * @return true|WP_Error True within limits, otherwise an error.
 */
function esse_record_export_source_entry( int $source_bytes, string $volume_path ): true|WP_Error {
	$budget = esse_get_export_resource_budget();
	if ( null === $budget ) {
		return new WP_Error( 'export_budget_uninitialized', __( 'The resource accounting of the export was not initialized.', 'enginescript-site-exporter' ) );
	}

	$source_bytes = max( 0, $source_bytes );
	$max_entries  = esse_get_export_resource_limit( 'sse_max_export_entries', ESSE_DEFAULT_MAX_EXPORT_ENTRIES );
	if ( $budget['entries'] >= $max_entries ) {
		return new WP_Error( 'export_entry_limit', __( 'The export contains more files and directories than the configured limit allows.', 'enginescript-site-exporter' ) );
	}

	$max_source_bytes = esse_get_export_resource_limit( 'sse_max_export_source_bytes', ESSE_DEFAULT_MAX_EXPORT_SOURCE_BYTES );
	if ( $budget['source_bytes'] > $max_source_bytes || $source_bytes > $max_source_bytes - $budget['source_bytes'] ) {
		return new WP_Error( 'export_source_size_limit', __( 'The export source exceeds the configured aggregate size limit.', 'enginescript-site-exporter' ) );
	}

	$budget['entries']      += 1;
	$budget['source_bytes'] += $source_bytes;
	esse_set_export_resource_budget( $budget );

	return esse_check_export_resource_budget( $volume_path );
}

/**
 * Records a generated file against the aggregate generated-byte limit.
 *
 * @since 2.1.1
 * @param string $file_path Generated file path.
 * @return true|WP_Error True within limits, otherwise an error.
 */
function esse_record_generated_export_file( string $file_path ): true|WP_Error {
	$budget = esse_get_export_resource_budget();
	if ( null === $budget ) {
		return new WP_Error( 'export_budget_uninitialized', __( 'The resource accounting of the export was not initialized.', 'enginescript-site-exporter' ) );
	}

	$budget['generated_paths'][ $file_path ] = true;
	esse_set_export_resource_budget( $budget );

	return esse_check_generated_export_capacity( 0, dirname( $file_path ) );
}

/**
 * Handles the site export process when the form is submitted.
 *
 * @since 1.0.0
 */
function esse_handle_export(): void {
	$selected_max_file_size = esse_validate_export_request();
	if ( false === $selected_max_file_size ) {
		esse_redirect_to_exporter_page();
	}

	$layout_error = esse_get_site_layout_error();
	if ( null !== $layout_error ) {
		esse_show_error_notice( $layout_error );
		esse_redirect_to_exporter_page();
	}

	$lease = esse_acquire_export_lease();
	if ( is_wp_error( $lease ) ) {
		esse_show_error_notice( $lease->get_error_message() );
		esse_redirect_to_exporter_page();
	}

	esse_set_current_export_lease( $lease );
	$recovery_schedule = esse_schedule_export_recovery( $lease );
	if ( is_wp_error( $recovery_schedule ) ) {
		esse_release_export_lease( $lease );
		esse_clear_current_export_lease();
		esse_show_error_notice( $recovery_schedule->get_error_message() );
		esse_redirect_to_exporter_page();
	}

	esse_initialize_export_resource_budget( $selected_max_file_size );
	esse_cleanup_stale_export_directories();

	$previous_umask = umask( 0077 );
	$export_paths   = null;
	$export_success = false;

	try {
		$zip_result = esse_execute_export_workflow( $lease, $export_paths );
		if ( is_wp_error( $zip_result ) ) {
			esse_show_error_notice( $zip_result->get_error_message() );
		} else {
			esse_show_success_notice( $zip_result );
			$export_success = true;
		}
	} finally {
		if ( is_array( $export_paths ) && ! $export_success ) {
			esse_delete_directory_tree( $export_paths['export_dir'] );
		}

		umask( $previous_umask );
		// Always release the owned lease and clear request-local state.
		$current_lease = esse_get_current_export_lease();
		if ( null !== $current_lease && ! esse_release_export_lease( $current_lease ) ) {
			esse_log( 'The owned export lease was not present during final release.', 'warning' );
		}
		esse_clear_current_export_lease();
		esse_clear_export_resource_budget();
	}

	esse_redirect_to_exporter_page();
}

/**
 * Executes the export pipeline after request authorization and lease acquisition.
 *
 * @since 2.1.1
 * @param array      $lease        Owned export lease, updated with the private directory.
 * @param array|null $export_paths Export paths populated after directory setup.
 * @psalm-param array{owner:string,started_at:int,heartbeat_at:int,expires_at:int,export_dir_name:string} $lease
 * @psalm-param array{export_dir:string,export_dir_name:string}|null $export_paths
 * @return array{filename:string,filepath:string}|WP_Error Final archive data on success.
 */
function esse_execute_export_workflow( array &$lease, ?array &$export_paths ): array|WP_Error {
	$directory_result = esse_prepare_export_workflow_directory( $lease );
	if ( is_wp_error( $directory_result ) ) {
		return $directory_result;
	}

	$export_paths = $directory_result;
	return esse_build_export_workflow_archive( $export_paths );
}

/**
 * Verifies prerequisites and creates the lease-bound private export directory.
 *
 * @since 2.1.1
 * @param array $lease Owned export lease, updated with the private directory.
 * @psalm-param array{owner:string,started_at:int,heartbeat_at:int,expires_at:int,export_dir_name:string} $lease
 * @return array{export_dir:string,export_dir_name:string}|WP_Error Export paths or error.
 */
function esse_prepare_export_workflow_directory( array &$lease ): array|WP_Error {
	$requirements_result = esse_validate_archive_requirements();
	if ( is_wp_error( $requirements_result ) ) {
		return $requirements_result;
	}
	esse_raise_export_execution_time_limit();

	$lease_check = esse_renew_current_export_lease( true );
	if ( is_wp_error( $lease_check ) ) {
		return $lease_check;
	}
	$current_lease = esse_get_current_export_lease();
	if ( null === $current_lease ) {
		return new WP_Error( 'export_lease_lost', __( 'The export lost its lock, so it was stopped.', 'enginescript-site-exporter' ) );
	}
	$lease = $current_lease;

	$max_exec_time = esse_get_execution_time_limit();
	if ( $max_exec_time > 0 && $max_exec_time < ESSE_DEFAULT_MAX_EXPORT_SECONDS ) {
		esse_log( "Current execution time limit ({$max_exec_time}s) may be insufficient for large exports. Consider increasing server limits.", 'warning' );
	}

	$directory_result = esse_setup_export_directories();
	if ( is_wp_error( $directory_result ) ) {
		return $directory_result;
	}

	$lease_update = esse_update_export_lease_directory( $lease, $directory_result['export_dir_name'] );
	if ( is_wp_error( $lease_update ) ) {
		esse_delete_directory_tree( $directory_result['export_dir'] );
		return $lease_update;
	}
	$lease = $lease_update;

	$lease_check = esse_renew_current_export_lease( true );
	if ( is_wp_error( $lease_check ) ) {
		esse_delete_directory_tree( $directory_result['export_dir'] );
		return $lease_check;
	}

	$budget_check = esse_check_export_resource_budget( $directory_result['export_dir'] );
	if ( is_wp_error( $budget_check ) ) {
		esse_delete_directory_tree( $directory_result['export_dir'] );
		return $budget_check;
	}

	return $directory_result;
}

/**
 * Builds and schedules cleanup for the final export archive.
 *
 * @since 2.1.1
 * @param array $export_paths Private export paths.
 * @psalm-param array{export_dir:string,export_dir_name:string} $export_paths
 * @return array{filename:string,filepath:string}|WP_Error Final archive data or error.
 */
function esse_build_export_workflow_archive( array $export_paths ): array|WP_Error {

	$site_identifier = esse_get_export_site_identifier();
	$timestamp       = esse_get_export_timestamp();
	$database_file   = esse_export_database( $export_paths['export_dir'], $site_identifier, $timestamp );
	if ( is_wp_error( $database_file ) ) {
		return $database_file;
	}

	$database_check = esse_validate_exported_database_file( $database_file );
	if ( is_wp_error( $database_check ) ) {
		return $database_check;
	}

	$zip_result = esse_create_site_archive( $export_paths, $database_file, $site_identifier, $timestamp );
	esse_cleanup_files( [ $database_file['filepath'] ] );
	if ( is_wp_error( $zip_result ) ) {
		return $zip_result;
	}

	$lease_check = esse_renew_current_export_lease( true );
	if ( is_wp_error( $lease_check ) ) {
		esse_cleanup_files( [ $zip_result['filepath'] ] );
		return $lease_check;
	}

	esse_schedule_export_cleanup( $zip_result['filepath'] );
	esse_schedule_bulk_cleanup();

	return $zip_result;
}

/**
 * Records the completed database dump between forced lease checks.
 *
 * @since 2.1.1
 * @param array{filename:string,filepath:string} $database_file Database dump data.
 * @return true|WP_Error True when the dump remains within the live budget.
 */
function esse_validate_exported_database_file( array $database_file ): true|WP_Error {
	$lease_check = esse_renew_current_export_lease( true );
	if ( is_wp_error( $lease_check ) ) {
		esse_cleanup_files( [ $database_file['filepath'] ] );
		return $lease_check;
	}

	$budget_check = esse_record_generated_export_file( $database_file['filepath'] );
	if ( is_wp_error( $budget_check ) ) {
		esse_cleanup_files( [ $database_file['filepath'] ] );
		return $budget_check;
	}

	$lease_check = esse_renew_current_export_lease( true );
	if ( is_wp_error( $lease_check ) ) {
		esse_cleanup_files( [ $database_file['filepath'] ] );
		return $lease_check;
	}

	return true;
}

/**
 * Validates the export request for security and permissions.
 *
 * @since 1.0.0
 * @return int|false Selected per-file size limit in bytes when the request is valid, false otherwise.
 */
function esse_validate_export_request(): int|false {
	$post_action = isset( $_POST['action'] ) && is_string( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : '';
	if ( 'sse_export_site' !== $post_action ) {
		return false;
	}

	check_admin_referer( 'sse_export_action', 'sse_export_nonce' );

	if ( ! esse_current_user_can_export_site() ) {
		esse_wp_die( __( 'You do not have permission to perform this action.', 'enginescript-site-exporter' ), 403 );
	}

	// Accept only a size that the form offers; anything else means no limit.
	$requested_size = isset( $_POST['sse_max_file_size'] ) && is_string( $_POST['sse_max_file_size'] ) ? sanitize_text_field( wp_unslash( $_POST['sse_max_file_size'] ) ) : '';
	foreach ( array_keys( esse_get_export_file_size_options() ) as $offered_size ) {
		if ( (string) $offered_size === $requested_size ) {
			return $offered_size;
		}
	}

	return 0;
}

/**
 * Gets the reason this site cannot be exported, when it is not at the root of its domain.
 *
 * EngineScript serves each site, and WordPress, at the root of its domain. A site
 * in a subfolder (example.com/blog), or with WordPress in its own folder
 * (WordPress Address example.com/wp), cannot be imported, so it is not exported.
 * The stored options are read, as for the manifest.
 *
 * @since 2.1.3
 * @return string|null Error message, or null when the site can be exported.
 */
function esse_get_site_layout_error(): ?string {
	$home    = esse_normalize_string_value( get_option( 'home' ) );
	$siteurl = esse_normalize_string_value( get_option( 'siteurl' ) );

	foreach ( [ $home, $siteurl ] as $address ) {
		$path = wp_parse_url( $address, PHP_URL_PATH );
		if ( is_string( $path ) && '' !== trim( $path, '/' ) ) {
			return sprintf(
				// translators: 1: Site Address (URL) setting, 2: WordPress Address (URL) setting.
				__( 'This site cannot be exported. EngineScript only hosts sites at the root of their domain, such as https://example.com. It does not support sites in a subfolder (such as /blog), or WordPress in its own folder (such as /wp). Site Address: %1$s. WordPress Address: %2$s.', 'enginescript-site-exporter' ),
				$home,
				$siteurl
			);
		}
	}

	return null;
}

/**
 * Gets warnings about conditions that EngineScript's importer does not accept.
 *
 * The importer finds the site through a wp-config.php inside the files archive.
 * It reads the site address from manifest.txt, so WP_HOME and WP_SITEURL are not
 * needed. An export from a site that does not meet this is still a complete
 * backup, so these are warnings and never stop the export.
 *
 * @since 2.1.1
 * @return string[] Warning messages; empty when the archive can be imported.
 */
function esse_get_import_requirement_warnings(): array {
	$warnings   = [];
	$filesystem = esse_get_filesystem();
	if ( ! is_wp_error( $filesystem ) && ! $filesystem->exists( ABSPATH . 'wp-config.php' ) ) {
		$warnings[] = __( 'This site keeps wp-config.php outside the WordPress directory, so the file is not part of the export. The EngineScript importer needs wp-config.php in the export.', 'enginescript-site-exporter' );
	}

	return $warnings;
}

/**
 * Checks whether a path lies inside a directory that the web server may serve.
 *
 * The WordPress directory is not the only such place: the content directory
 * and the uploads directory can live outside it, and the document root can be
 * above it. Paths are compared after symbolic links are resolved.
 *
 * @since 2.1.1
 * @param string $path Path to check.
 * @return bool True when the path resolves inside a web-served directory.
 */
function esse_is_path_web_served( string $path ): bool {
	$upload_dir = esse_normalize_array_value( wp_get_upload_dir() );
	$server     = esse_normalize_array_value( $_SERVER );
	$roots      = [
		ABSPATH,
		defined( 'WP_CONTENT_DIR' ) ? esse_normalize_string_value( constant( 'WP_CONTENT_DIR' ) ) : '',
		esse_normalize_string_value( $upload_dir['basedir'] ?? '' ),
		sanitize_text_field( esse_normalize_string_value( $server['DOCUMENT_ROOT'] ?? '' ) ),
	];

	foreach ( $roots as $root ) {
		// An empty value, or the filesystem root, says nothing about what is served.
		if ( '' === untrailingslashit( wp_normalize_path( $root ) ) ) {
			continue;
		}

		if ( esse_is_path_within_directory( $path, $root ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Sets up export directories and returns path information.
 *
 * @since 1.0.0
 * @return array{export_dir: string, export_dir_name: string}|WP_Error Array of paths on success, WP_Error on failure.
 */
function esse_setup_export_directories(): array|WP_Error {
	$export_base_dir = esse_get_export_directory_path();
	if ( is_wp_error( $export_base_dir ) ) {
		return $export_base_dir;
	}

	if ( esse_is_path_web_served( dirname( $export_base_dir ) ) ) {
		esse_log( 'Private export base directory parent resolved inside a web-served directory: ' . $export_base_dir, 'security' );
		return new WP_Error( 'export_dir_public', __( 'The temporary directory is inside a web-served directory, so an export cannot be stored there safely. Define WP_TEMP_DIR in wp-config.php as a private, writable directory outside the web root, then try again.', 'enginescript-site-exporter' ) );
	}

	$base_dir_result = esse_prepare_export_base_directory( $export_base_dir );
	if ( is_wp_error( $base_dir_result ) ) {
		return $base_dir_result;
	}

	if ( esse_is_path_web_served( $export_base_dir ) ) {
		esse_log( 'Private export base directory resolved inside a web-served directory: ' . $export_base_dir, 'security' );
		return new WP_Error( 'export_dir_public', __( 'The export directory is inside a web-served directory. Define WP_TEMP_DIR in wp-config.php as a private, writable directory outside the web root, then try again.', 'enginescript-site-exporter' ) );
	}

	$export_dir = esse_create_private_export_directory( $export_base_dir );
	if ( is_wp_error( $export_dir ) ) {
		return $export_dir;
	}

	$filesystem = esse_get_filesystem();
	if ( is_wp_error( $filesystem ) ) {
		esse_delete_directory_tree( $export_dir );
		return $filesystem;
	}

	if ( ! $filesystem->is_writable( $export_dir ) ) {
		esse_log( 'Export directory is not writable: ' . $export_dir, 'error' );
		esse_delete_directory_tree( $export_dir );
		return new WP_Error( 'export_dir_not_writable', __( 'The export directory is not writable. Please adjust filesystem permissions.', 'enginescript-site-exporter' ) );
	}

	esse_create_index_file( $export_base_dir );

	return [
		'export_dir'      => $export_dir,
		'export_dir_name' => wp_basename( $export_dir ),
	];
}

/**
 * Creates or verifies the private export base directory.
 *
 * @since 2.1.1
 * @param string $export_base_dir Export base directory path.
 * @return true|WP_Error True on success, WP_Error on failure.
 */
function esse_prepare_export_base_directory( string $export_base_dir ): true|WP_Error {
	$filesystem = esse_get_filesystem();
	if ( is_wp_error( $filesystem ) ) {
		return $filesystem;
	}

	if ( is_link( $export_base_dir ) ) {
		esse_log( 'Rejected symlinked export base directory: ' . $export_base_dir, 'security' );
		return new WP_Error( 'export_dir_symlink', __( 'The export directory is a symbolic link and cannot be used safely.', 'enginescript-site-exporter' ) );
	}

	if ( ! $filesystem->exists( $export_base_dir ) ) {
		if ( ! $filesystem->mkdir( $export_base_dir, ESSE_PRIVATE_DIR_MODE ) ) {
			esse_log( 'Failed to create export base directory at path: ' . $export_base_dir, 'error' );
			return new WP_Error( 'export_dir_creation_failed', __( 'Could not create the export directory. Please verify filesystem permissions.', 'enginescript-site-exporter' ) );
		}
	}

	clearstatcache( true, $export_base_dir );

	if ( ! $filesystem->is_dir( $export_base_dir ) || is_link( $export_base_dir ) ) {
		esse_log( 'Rejected unsafe export base directory: ' . $export_base_dir, 'security' );
		return new WP_Error( 'export_dir_unsafe', __( 'The export directory exists but is not a safe private directory.', 'enginescript-site-exporter' ) );
	}

	// Checked before the chmod, so a directory that another user created is never changed.
	if ( ! esse_is_owned_by_current_process( $export_base_dir ) ) {
		esse_log( 'Rejected export base directory owned by another user: ' . $export_base_dir, 'security' );
		return new WP_Error( 'export_dir_foreign_owner', __( 'The export directory belongs to another user, so it cannot be used safely. Remove it, or define WP_TEMP_DIR in wp-config.php as a private, writable directory, then try again.', 'enginescript-site-exporter' ) );
	}

	if ( ! esse_chmod_private_directory( $export_base_dir ) ) {
		esse_log( 'Failed to enforce private permissions on export base directory: ' . $export_base_dir, 'security' );
		return new WP_Error( 'export_dir_permissions_failed', __( 'Could not secure the export directory permissions.', 'enginescript-site-exporter' ) );
	}

	return true;
}

/**
 * Creates a random private directory for a single export.
 *
 * @since 2.1.1
 * @param string $export_base_dir Private export base directory.
 * @return string|WP_Error Private per-export directory path on success, WP_Error on failure.
 */
function esse_create_private_export_directory( string $export_base_dir ): string|WP_Error {
	$filesystem = esse_get_filesystem();
	if ( is_wp_error( $filesystem ) ) {
		return $filesystem;
	}

	for ( $attempt = 0; $attempt < 10; ++$attempt ) {
		$export_dir_name = esse_generate_private_export_directory_name();
		$export_dir      = trailingslashit( $export_base_dir ) . $export_dir_name;

		if ( $filesystem->exists( $export_dir ) || is_link( $export_dir ) ) {
			esse_log( 'Rejected pre-existing private export directory candidate: ' . $export_dir, 'security' );
			continue;
		}

		if ( ! $filesystem->mkdir( $export_dir, ESSE_PRIVATE_DIR_MODE ) ) {
			continue;
		}

		clearstatcache( true, $export_dir );

		if ( ! $filesystem->is_dir( $export_dir ) || is_link( $export_dir ) || ! esse_is_path_within_directory( $export_dir, $export_base_dir ) || ! esse_is_owned_by_current_process( $export_dir ) ) {
			esse_log( 'Rejected unsafe private export directory after creation: ' . $export_dir, 'security' );
			if ( $filesystem->is_dir( $export_dir ) && ! is_link( $export_dir ) ) {
				$filesystem->delete( $export_dir, false, 'd' );
			}
			return new WP_Error( 'private_export_dir_unsafe', __( 'Could not create a safe private export directory.', 'enginescript-site-exporter' ) );
		}

		if ( ! esse_chmod_private_directory( $export_dir ) ) {
			esse_log( 'Failed to enforce private permissions on export directory: ' . $export_dir, 'security' );
			$filesystem->delete( $export_dir, false, 'd' );
			return new WP_Error( 'private_export_dir_permissions_failed', __( 'Could not secure the private export directory permissions.', 'enginescript-site-exporter' ) );
		}

		return $export_dir;
	}

	return new WP_Error( 'private_export_dir_creation_failed', __( 'Could not create a private export directory. Please verify filesystem permissions.', 'enginescript-site-exporter' ) );
}

/**
 * Creates protection files in the export directory to prevent directory listing
 * and deny direct HTTP access to export files.
 *
 * Creates:
 * - index.php: Prevents directory listing.
 * - .htaccess: Denies direct HTTP access to all files (Apache).
 *
 * @since 2.0.0
 * @param string $export_dir The export directory path.
 */
function esse_create_index_file( string $export_dir ): void {
	$filesystem = esse_get_filesystem();
	if ( is_wp_error( $filesystem ) ) {
		return;
	}

	if ( ! $filesystem->is_writable( $export_dir ) ) {
		esse_log( 'Failed to write protection files or directory not writable: ' . $export_dir, 'error' );
		return;
	}

	// Create index.php to prevent directory listing.
	$index_file_path = trailingslashit( $export_dir ) . 'index.php';
	if ( ! $filesystem->exists( $index_file_path ) ) {
		$filesystem->put_contents(
			$index_file_path,
			'<?php // Silence is golden.',
			ESSE_PRIVATE_FILE_MODE
		);
	}
	if ( $filesystem->exists( $index_file_path ) ) {
		esse_chmod_private_file( $index_file_path );
	}

	// Create .htaccess to deny direct HTTP access (Apache).
	$htaccess_path = trailingslashit( $export_dir ) . '.htaccess';
	if ( ! $filesystem->exists( $htaccess_path ) ) {
		$htaccess_content  = "# Deny direct access to export files.\n";
		$htaccess_content .= "# For Nginx, add a location block to deny access to this directory.\n";
		$htaccess_content .= "<IfModule mod_authz_core.c>\n";
		$htaccess_content .= "\tRequire all denied\n";
		$htaccess_content .= "</IfModule>\n";
		$htaccess_content .= "<IfModule !mod_authz_core.c>\n";
		$htaccess_content .= "\tOrder deny,allow\n";
		$htaccess_content .= "\tDeny from all\n";
		$htaccess_content .= "</IfModule>\n";

		$filesystem->put_contents(
			$htaccess_path,
			$htaccess_content,
			ESSE_PRIVATE_FILE_MODE
		);
	}
	if ( $filesystem->exists( $htaccess_path ) ) {
		esse_chmod_private_file( $htaccess_path );
	}
}

/**
 * Builds the WP-CLI command that dumps the database.
 *
 * WP-CLI hands the options it does not know to mysqldump or mariadb-dump:
 * - --single-transaction reads the InnoDB tables from one snapshot. Without it, the dump locks every
 *   table, and the site cannot save anything until the dump is complete.
 * - --quick reads the rows one by one, so that a large table does not have to fit in memory.
 * - --set-gtid-purged=OFF: on a MySQL server that uses GTIDs, --single-transaction otherwise needs the
 *   RELOAD privilege, which a WordPress database user rarely has. mariadb-dump does not know the
 *   option; the "loose-" prefix makes that a warning and not an error.
 *
 * @since 2.1.4
 * @param string $wp_cli_path Validated path of the WP-CLI executable.
 * @param string $db_filepath Path of the dump to create.
 * @return non-empty-list<string> Command and arguments.
 */
function esse_get_database_export_command( string $wp_cli_path, string $db_filepath ): array {
	// Packages are code that WP-CLI would load from the home directory; a database dump needs none.
	$command = [
		$wp_cli_path,
		'db',
		'export',
		$db_filepath,
		'--path=' . ABSPATH,
		'--skip-packages',
		'--single-transaction',
		'--quick',
		'--loose-set-gtid-purged=OFF',
	];

	// Only append --allow-root if we are actually running as root (hardening).
	if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
		$command[] = '--allow-root';
	}

	return $command;
}

/**
 * Exports the database and returns file information.
 *
 * @since 1.0.0
 * @param string $export_dir      The directory to save the database dump.
 * @param string $site_identifier Sanitized site identifier.
 * @param string $timestamp       Export timestamp.
 * @return array{filename: string, filepath: string}|WP_Error Array with file info on success, WP_Error on failure.
 */
function esse_export_database( string $export_dir, string $site_identifier, string $timestamp ): array|WP_Error {
	$db_filename = "{$site_identifier}_db_{$timestamp}.sql";
	$db_filepath = trailingslashit( $export_dir ) . $db_filename;

	// Enhanced WP-CLI path validation.
	$wp_cli_path = esse_get_safe_wp_cli_path();
	if ( is_wp_error( $wp_cli_path ) ) {
		return $wp_cli_path;
	}

	$identity = esse_get_executable_identity( $wp_cli_path );
	if ( is_wp_error( $identity ) ) {
		return $identity;
	}

	$process_result = esse_run_wp_cli_process( esse_get_database_export_command( $wp_cli_path, $db_filepath ), $identity, $db_filepath );
	if ( is_wp_error( $process_result ) ) {
		esse_cleanup_files( [ $db_filepath ] );
		return $process_result;
	}

	if ( $process_result['timed_out'] || 0 !== $process_result['exit_code'] || ! esse_filesystem_file_has_content( $db_filepath ) ) {
		esse_cleanup_files( [ $db_filepath ] );
		$safe_output = esse_sanitize_wp_cli_output( $process_result['output'] );
		esse_log( '' !== $safe_output ? 'WP-CLI database export failed: ' . $safe_output : 'WP-CLI database export failed without diagnostic output.', 'error' );
		return new WP_Error( 'db_export_failed', __( 'WP-CLI could not create the database export.', 'enginescript-site-exporter' ) );
	}

	if ( ! esse_chmod_private_file( $db_filepath ) ) {
		esse_cleanup_files( [ $db_filepath ] );
		return new WP_Error( 'db_export_permissions_failed', __( 'Could not secure the permissions of the database export file.', 'enginescript-site-exporter' ) );
	}

	esse_log( 'Database export successful.', 'info' );
	return [
		'filename' => $db_filename,
		'filepath' => $db_filepath,
	];
}
