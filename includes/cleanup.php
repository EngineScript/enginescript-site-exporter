<?php
/**
 * File cleanup: scheduled deletion, bulk cleanup, temporary file removal, and what deactivation and uninstall remove.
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
 * Cleans up temporary files.
 *
 * @since 1.0.0
 * @param string[] $files Array of file paths to delete.
 */
function esse_cleanup_files( array $files ): void {
	foreach ( $files as $file ) {
		if ( esse_safely_delete_file( $file ) ) {
			esse_log( 'Cleaned up temporary file: ' . $file, 'info' );
		}
	}
}

/**
 * Drops this process's copy of the scheduled events, so that the next change starts from the stored ones.
 *
 * WordPress keeps all events in one option, which a process reads once, when it starts. An export
 * can run for many minutes. Without a fresh read, its own events would be written together with
 * the old copy, and events that other requests added meanwhile, such as a post to publish, would
 * be lost.
 *
 * @since 2.2.0
 */
function esse_refresh_scheduled_events(): void {
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( 'cron', 'options' );
}

/**
 * Schedules cleanup of export files.
 *
 * @since 1.0.0
 * @param string $zip_filepath The ZIP file path to schedule for deletion.
 */
function esse_schedule_export_cleanup( string $zip_filepath ): void {
	esse_refresh_scheduled_events();

	// Check if already scheduled.
	if ( false !== wp_next_scheduled( 'sse_delete_export_file', [ $zip_filepath ] ) ) {
		return;
	}

	$scheduled_time = time() + ESSE_EXPORT_RETENTION_SECONDS;
	$result         = wp_schedule_single_event( $scheduled_time, 'sse_delete_export_file', [ $zip_filepath ], true );

	if ( is_wp_error( $result ) ) {
		esse_log( 'Failed to schedule export file deletion (' . $result->get_error_code() . '): ' . $result->get_error_message(), 'error' );
		$cron_disabled = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		if ( $cron_disabled ) {
			esse_log( 'DISABLE_WP_CRON is enabled; scheduled cleanup requires an external cron runner.', 'warning' );
		}
	} else {
		esse_log( 'Export file deletion scheduled for ' . gmdate( 'Y-m-d H:i:s', $scheduled_time ) . ' GMT: ' . $zip_filepath, 'info' );
	}
}

/**
 * Removes the scheduled deletion of an export file that no longer exists.
 *
 * @since 2.1.1
 * @param string $zip_filepath The ZIP file path the deletion was scheduled for.
 */
function esse_unschedule_export_cleanup( string $zip_filepath ): void {
	wp_clear_scheduled_hook( 'sse_delete_export_file', [ $zip_filepath ] );
}

/**
 * Schedules a bulk cleanup of all export files in the private export directory.
 * This runs as a safety net to catch any files that individual cleanup missed.
 *
 * @since 2.0.0
 */
function esse_schedule_bulk_cleanup(): void {
	if ( false !== wp_next_scheduled( 'sse_bulk_cleanup_exports' ) ) {
		return;
	}

	$scheduled_time = time() + ESSE_EXPORT_RETENTION_SECONDS + ( 5 * MINUTE_IN_SECONDS );
	$result         = wp_schedule_single_event( $scheduled_time, 'sse_bulk_cleanup_exports', [], true );

	if ( is_wp_error( $result ) ) {
		esse_log( 'Failed to schedule bulk export cleanup (' . $result->get_error_code() . '): ' . $result->get_error_message(), 'error' );
	}
}

/**
 * Schedules owner-bound recovery before an export begins risky work.
 *
 * @since 2.1.1
 * @param array $lease Canonical owned lease.
 * @psalm-param array{owner:string,expires_at:int,...} $lease
 * @return true|WP_Error True when recovery is scheduled or already present.
 */
function esse_schedule_export_recovery( array $lease ): true|WP_Error {
	$args = [ $lease['owner'] ];
	if ( false !== wp_next_scheduled( 'sse_recover_expired_export', $args ) ) {
		return true;
	}

	$result = wp_schedule_single_event( $lease['expires_at'] + 1, 'sse_recover_expired_export', $args, true );
	if ( is_wp_error( $result ) ) {
		esse_log( 'Failed to schedule interrupted-export recovery (' . $result->get_error_code() . '): ' . $result->get_error_message(), 'error' );
		return new WP_Error( 'export_recovery_schedule_failed', __( 'The recovery of an interrupted export could not be scheduled, so the export was not started.', 'enginescript-site-exporter' ) );
	}

	return true;
}

/**
 * Ensures recurring stale-artifact and stored-log housekeeping is scheduled.
 *
 * One network needs one event, on its main site. Any other site drops an
 * event that an earlier version scheduled there.
 *
 * @since 2.1.1
 */
function esse_schedule_export_housekeeping(): void {
	$next_run = wp_next_scheduled( 'sse_export_housekeeping' );

	if ( is_multisite() && ! is_main_site() ) {
		if ( false !== $next_run ) {
			wp_clear_scheduled_hook( 'sse_export_housekeeping' );
		}
		return;
	}

	if ( false !== $next_run ) {
		return;
	}

	$result = wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'sse_export_housekeeping', [], true );
	if ( is_wp_error( $result ) ) {
		esse_log( 'Failed to schedule export housekeeping (' . $result->get_error_code() . '): ' . $result->get_error_message(), 'error' );
	}
}

/**
 * Gets the names of the scheduled hooks the plugin uses.
 *
 * @since 2.1.1
 * @return string[] Hook names.
 */
function esse_get_scheduled_hook_names(): array {
	return [ 'sse_export_housekeeping', 'sse_bulk_cleanup_exports', 'sse_delete_export_file', 'sse_recover_expired_export', 'sse_remove_legacy_exports' ];
}

/**
 * Gets the export base directory that the archive list and cleanup have to look at.
 *
 * A base that is a symbolic link, belongs to another user, or can be written to
 * by others is never used: in a shared temporary directory, anyone could have
 * put it or its content there. The refusal is logged, because exports then stay
 * on disk, for example when WP-Cron runs as another user than the website.
 *
 * @since 2.1.3
 * @return string Export base directory path, or an empty string when there is none to look at.
 */
function esse_get_export_cleanup_directory(): string {
	$directory = esse_get_export_directory_path();
	if ( is_wp_error( $directory ) ) {
		return '';
	}

	if ( ! esse_is_trusted_export_base( $directory ) ) {
		if ( is_link( $directory ) || is_dir( $directory ) ) {
			esse_log( 'Skipped an export base directory that is a symbolic link, belongs to another user, or can be written to by others.', 'security' );
		}

		return '';
	}

	return $directory;
}

/**
 * Removes an export base directory that holds nothing but its two protection files.
 *
 * @since 2.1.1
 * @param string $export_dir Export base directory path.
 * @return bool True when the directory was removed.
 */
function esse_remove_export_base_directory( string $export_dir ): bool {
	return esse_is_trusted_export_base( $export_dir ) && esse_remove_directory_with_protection_files_only( $export_dir );
}

/**
 * Removes a directory that holds nothing but the two protection files, or nothing at all.
 *
 * The caller has checked that the directory is a real one and belongs to this process.
 *
 * @since 2.3.0
 * @param string $export_dir Directory path.
 * @return bool True when the directory was removed.
 */
function esse_remove_directory_with_protection_files_only( string $export_dir ): bool {
	$filesystem = esse_get_filesystem();
	if ( is_wp_error( $filesystem ) ) {
		return false;
	}

	$entries = $filesystem->dirlist( $export_dir, true, false );
	if ( ! is_array( $entries ) ) {
		return false;
	}

	$protection_files = [];
	foreach ( $entries as $entry ) {
		if ( 'f' !== $entry['type'] || ! in_array( $entry['name'], [ 'index.php', '.htaccess' ], true ) ) {
			return false;
		}

		$protection_files[] = trailingslashit( $export_dir ) . $entry['name'];
	}

	foreach ( $protection_files as $protection_file ) {
		wp_delete_file_from_directory( $protection_file, $export_dir );
	}

	return $filesystem->rmdir( $export_dir );
}

/**
 * Deletes every private export directory in this installation's export base.
 *
 * Used when the plugin is deactivated or deleted.
 *
 * @since 2.1.1
 * @param string $export_dir Export base directory of this installation.
 * @return int Number of directories removed.
 */
function esse_delete_all_export_directories( string $export_dir ): int {
	$filesystem = esse_get_filesystem();
	if ( is_wp_error( $filesystem ) || ! esse_is_trusted_export_base( $export_dir ) ) {
		return 0;
	}

	$entries = $filesystem->dirlist( $export_dir, true, false );
	if ( ! is_array( $entries ) ) {
		return 0;
	}

	$removed = 0;
	foreach ( $entries as $entry ) {
		if ( esse_is_export_private_directory_name( $entry['name'] ) && esse_delete_directory_tree( trailingslashit( $export_dir ) . $entry['name'], $export_dir ) ) {
			++$removed;
		}
	}

	return $removed;
}

/**
 * Removes what the plugin leaves behind while it runs: events, exports, the lease, and the job record.
 *
 * Once the plugin is inactive nothing can delete an archive any more, so this
 * runs on deactivation. An export that is still running loses its lease, stops
 * at its next lease check, and cleans up after itself.
 *
 * @since 2.1.1
 */
function esse_remove_plugin_runtime_state(): void {
	foreach ( esse_get_scheduled_hook_names() as $hook ) {
		wp_unschedule_hook( $hook );
	}

	if ( is_multisite() ) {
		delete_network_option( get_current_network_id(), esse_get_export_lease_option_name() );
		delete_network_option( get_current_network_id(), esse_get_export_job_option_name() );
	} else {
		delete_option( esse_get_export_lease_option_name() );
		delete_option( esse_get_export_job_option_name() );
	}

	$export_dir = esse_get_export_directory_path();
	if ( ! is_wp_error( $export_dir ) ) {
		esse_delete_all_export_directories( $export_dir );
	}
}

/**
 * Registers the function that WordPress calls when the plugin is deleted.
 *
 * On a network the registration belongs to the main site, which is the site
 * that Network Admin works in.
 *
 * @since 2.1.1
 */
function esse_register_uninstall_callback(): void {
	if ( is_multisite() && ! is_main_site() ) {
		return;
	}

	register_uninstall_hook( ESSE_PLUGIN_FILE, 'esse_uninstall_plugin' );
}

/**
 * Removes everything the plugin created, when the plugin is deleted.
 *
 * @since 2.1.1
 */
function esse_uninstall_plugin(): void {
	esse_remove_plugin_runtime_state();
	esse_remove_legacy_exports();
	delete_transient( 'sse_removed_legacy_exports' );
	delete_option( 'sse_error_logs' );

	$export_dir = esse_get_export_directory_path();
	if ( ! is_wp_error( $export_dir ) ) {
		esse_remove_export_base_directory( $export_dir );
	}

	// Deactivation keeps this record: a command line process needs it to find the directory removed above.
	if ( is_multisite() ) {
		delete_network_option( get_current_network_id(), esse_get_export_temp_directory_option_name() );
		delete_network_option( get_current_network_id(), 'sse_error_logs' );
	} else {
		delete_option( esse_get_export_temp_directory_option_name() );
	}

	if ( ! is_multisite() ) {
		return;
	}

	// Earlier versions could leave records and an event on any site of a network. Visit a bounded number.
	for ( $offset = 0; $offset < 1000; $offset += 100 ) {
		$site_ids = esse_normalize_array_value(
			get_sites(
				[
					'fields' => 'ids',
					'number' => 100,
					'offset' => $offset,
				]
			)
		);

		// Only numeric IDs, as integers.
		foreach ( array_map( intval( ... ), array_filter( $site_ids, is_numeric( ... ) ) ) as $site_id ) {
			// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.switch_to_blog_switch_to_blog -- Only the site's options and cron entries are removed; no code of that site has to load.
			switch_to_blog( $site_id );
			delete_option( 'sse_error_logs' );
			foreach ( esse_get_scheduled_hook_names() as $hook ) {
				wp_unschedule_hook( $hook );
			}
			restore_current_blog();
		}

		if ( count( $site_ids ) < 100 ) {
			break;
		}
	}
}

/**
 * Runs recurring stale-artifact and stored-log housekeeping.
 *
 * @since 2.1.1
 */
function esse_export_housekeeping_handler(): void {
	esse_prune_expired_stored_logs();
	esse_cleanup_stale_export_directories();
	esse_schedule_found_legacy_export_removal();
}

/**
 * Removes the exact canonical directory recorded by an expired owned lease.
 *
 * @since 2.1.1
 * @param array $lease Expired canonical lease.
 * @psalm-param array{export_dir_name:string,...} $lease
 * @return bool True when absent or safely removed.
 */
function esse_cleanup_expired_lease_directory( array $lease ): bool {
	if ( '' === $lease['export_dir_name'] || ! esse_is_export_private_directory_name( $lease['export_dir_name'] ) ) {
		return true;
	}

	$export_dir = esse_get_export_directory_path();
	$filesystem = esse_get_filesystem();
	if ( is_wp_error( $export_dir ) || is_wp_error( $filesystem ) ) {
		return false;
	}

	$directory = trailingslashit( $export_dir ) . $lease['export_dir_name'];
	if ( ! $filesystem->exists( $directory ) ) {
		return true;
	}

	if ( ! esse_is_trusted_export_base( $export_dir ) || ! $filesystem->is_dir( $directory ) || is_link( $directory ) || ! esse_is_path_within_directory( $directory, $export_dir ) ) {
		esse_log( 'Skipped unsafe expired export directory.', 'security' );
		return false;
	}

	return esse_delete_directory_tree( $directory );
}

/**
 * Recovers one expired owner without touching a replacement lease.
 *
 * @since 2.1.1
 * @param mixed $expected_owner UUID bound to the scheduled event. The value comes from the stored cron array, so its type is checked here.
 */
function esse_recover_expired_export_handler( mixed $expected_owner ): void {
	esse_prune_expired_stored_logs();
	if ( ! is_string( $expected_owner ) || ! wp_is_uuid( $expected_owner, 4 ) ) {
		esse_log( 'Skipped export recovery with an invalid owner identifier.', 'security' );
		return;
	}

	$lease = esse_get_stored_export_lease();
	if ( is_wp_error( $lease ) ) {
		esse_log( 'Could not verify export state during scheduled recovery.', 'error' );
		return;
	}

	if ( null === $lease ) {
		esse_cleanup_stale_export_directories();
		return;
	}

	if ( $lease['owner'] !== $expected_owner ) {
		esse_cleanup_stale_export_directories();
		return;
	}

	if ( $lease['expires_at'] > time() ) {
		$schedule_result = esse_schedule_export_recovery( $lease );
		if ( is_wp_error( $schedule_result ) ) {
			esse_log( 'Could not reschedule recovery for a renewed export lease.', 'error' );
		}
		return;
	}

	if ( ! esse_compare_and_delete_export_lease( $lease ) ) {
		esse_log( 'Expired export lease changed before scheduled recovery.', 'warning' );
		return;
	}

	if ( ! esse_cleanup_expired_lease_directory( $lease ) ) {
		esse_log( 'Failed to remove an expired export directory during scheduled recovery.', 'error' );
	}
	esse_fail_export_job( $lease['owner'], esse_get_interrupted_export_message() );

	esse_cleanup_stale_export_directories();
}

/**
 * Removes abandoned generated export directories.
 *
 * A directory is kept for the lease lifetime, and for as long as a finished archive in it is kept.
 *
 * Only canonical, non-symlinked child directories are eligible. An unexpired
 * lease's recorded directory is always excluded.
 *
 * @since 2.1.1
 * @return int Number of stale directories removed.
 */
function esse_cleanup_stale_export_directories(): int {
	$filesystem = esse_get_filesystem();
	if ( is_wp_error( $filesystem ) ) {
		return 0;
	}

	$active_directory = esse_get_active_export_lease_directory();
	if ( is_wp_error( $active_directory ) ) {
		esse_log( 'Could not verify active export state during stale cleanup.', 'error' );
		return 0;
	}

	$export_dir = esse_get_export_cleanup_directory();
	if ( '' === $export_dir ) {
		return 0;
	}

	$removed = esse_remove_stale_export_directories_in( $export_dir, $active_directory, time() - max( esse_get_export_lease_lifetime(), ESSE_EXPORT_RETENTION_SECONDS + HOUR_IN_SECONDS ), $filesystem );
	if ( $removed > 0 ) {
		esse_log( "Removed {$removed} abandoned export directories.", 'info' );
	}

	return $removed;
}

/**
 * Removes the stale private export directories of one export base.
 *
 * @since 2.1.1
 * @param string               $export_dir       Export base directory.
 * @param string               $active_directory Protected active directory basename.
 * @param int                  $cutoff           Oldest allowed modification time.
 * @param WP_Filesystem_Direct $filesystem       Direct filesystem instance.
 * @return int Number of stale directories removed.
 */
function esse_remove_stale_export_directories_in( string $export_dir, string $active_directory, int $cutoff, WP_Filesystem_Direct $filesystem ): int {
	if ( ! $filesystem->is_dir( $export_dir ) ) {
		return 0;
	}

	$entries = $filesystem->dirlist( $export_dir, true, false );
	if ( ! is_array( $entries ) ) {
		return 0;
	}

	$removed = 0;
	foreach ( $entries as $entry ) {
		$directory_name = $entry['name'];
		$directory_path = trailingslashit( $export_dir ) . $directory_name;
		if ( ! esse_is_stale_export_directory_entry( $entry, $directory_name, $directory_path, $active_directory, $cutoff, $filesystem ) ) {
			continue;
		}

		if ( esse_delete_directory_tree( $directory_path, $export_dir ) ) {
			++$removed;
		}
	}

	return $removed;
}

/**
 * Gets the generated directory protected by an unexpired export lease.
 *
 * @since 2.1.1
 * @return string|WP_Error Active directory basename, empty string, or storage error.
 */
function esse_get_active_export_lease_directory(): string|WP_Error {
	$lease = esse_get_stored_export_lease();
	if ( is_wp_error( $lease ) ) {
		return $lease;
	}

	if ( null === $lease || $lease['expires_at'] <= time() ) {
		return '';
	}

	return $lease['export_dir_name'];
}

/**
 * Checks whether an export directory entry is eligible for stale recovery.
 *
 * @since 2.1.1
 * @param array<array-key,mixed> $entry           Directory entry metadata.
 * @param string                 $directory_name    Directory basename.
 * @param string                 $directory_path    Full directory path.
 * @param string                 $active_directory Protected active directory basename.
 * @param int                    $cutoff            Oldest allowed modification time.
 * @param WP_Filesystem_Direct   $filesystem        Direct filesystem instance.
 * @return bool True when the directory is stale and safe to remove.
 */
function esse_is_stale_export_directory_entry( array $entry, string $directory_name, string $directory_path, string $active_directory, int $cutoff, WP_Filesystem_Direct $filesystem ): bool {
	$type = isset( $entry['type'] ) && is_string( $entry['type'] ) ? $entry['type'] : '';
	if ( 'd' !== $type || $directory_name === $active_directory || ! esse_is_export_private_directory_name( $directory_name ) || is_link( $directory_path ) ) {
		return false;
	}

	$modified_time = $filesystem->mtime( $directory_path );
	return false !== $modified_time && $modified_time < $cutoff;
}

/**
 * Handles bulk cleanup of all export files that are past their retention time.
 * This is a safety net to catch any files missed by individual cleanup.
 *
 * @since 2.0.0
 */
function esse_bulk_cleanup_exports_handler(): void {
	esse_log( 'Bulk export cleanup handler triggered.', 'info' );
	esse_cleanup_stale_export_directories();

	$filesystem = esse_get_filesystem();
	if ( is_wp_error( $filesystem ) ) {
		esse_log( 'Could not initialize filesystem for cleanup: ' . $filesystem->get_error_message(), 'error' );
		return;
	}

	$cleaned_count = 0;
	$cutoff_time   = time() - ESSE_EXPORT_RETENTION_SECONDS;
	$export_dir    = esse_get_export_cleanup_directory();
	if ( '' !== $export_dir && $filesystem->is_dir( $export_dir ) ) {
		foreach ( esse_get_export_files_for_bulk_cleanup( $export_dir ) as $file_path ) {
			if ( esse_cleanup_expired_export_file( $file_path, $cutoff_time ) ) {
				++$cleaned_count;
			}
		}
	}

	esse_log( "Bulk cleanup completed. Deleted {$cleaned_count} export files.", 'info' );
}

/**
 * Gets export ZIP files eligible for bulk cleanup lookup.
 *
 * @since 2.1.1
 * @param string $export_dir Export base directory.
 * @return string[] Export ZIP file paths.
 */
function esse_get_export_files_for_bulk_cleanup( string $export_dir ): array {
	$filesystem = esse_get_filesystem();
	if ( is_wp_error( $filesystem ) ) {
		esse_log( 'Failed to initialize filesystem for export cleanup: ' . $filesystem->get_error_message(), 'error' );
		return [];
	}

	$active_directory = esse_get_active_export_lease_directory();
	if ( is_wp_error( $active_directory ) ) {
		esse_log( 'Could not verify active export state during bulk cleanup.', 'error' );
		return [];
	}

	$dir_entries = $filesystem->dirlist( $export_dir, true, false );
	if ( ! is_array( $dir_entries ) ) {
		esse_log( 'Failed to read export directory for cleanup.', 'error' );
		return [];
	}

	$files = [];
	foreach ( $dir_entries as $entry ) {
		$files = array_merge( $files, esse_get_export_files_from_directory_entry( $entry, $export_dir, $active_directory ) );
	}

	return $files;
}

/**
 * Gets export ZIP paths represented by one export base directory entry.
 *
 * @since 2.1.1
 * @param array<array-key,mixed> $entry            Directory entry data from WP_Filesystem::dirlist().
 * @param string                 $export_dir       Export base directory.
 * @param string                 $active_directory Protected active directory basename.
 * @return string[] Export ZIP file paths.
 */
function esse_get_export_files_from_directory_entry( array $entry, string $export_dir, string $active_directory ): array {
	$filename = isset( $entry['name'] ) && is_string( $entry['name'] ) ? $entry['name'] : '';
	$type     = isset( $entry['type'] ) && is_string( $entry['type'] ) ? $entry['type'] : '';

	// Only a real directory with a generated private name is entered; a link, a file, and a dot entry are not.
	if ( 'd' !== $type || $filename === $active_directory || ! esse_is_export_private_directory_name( $filename ) ) {
		return [];
	}

	$entry_path = trailingslashit( $export_dir ) . $filename;
	return esse_get_export_files_from_private_directory( $entry_path );
}

/**
 * Gets export ZIP paths from a private per-export directory.
 *
 * @since 2.1.1
 * @param string $directory Private export directory.
 * @return string[] Export ZIP file paths.
 */
function esse_get_export_files_from_private_directory( string $directory ): array {
	$filesystem = esse_get_filesystem();
	if ( is_wp_error( $filesystem ) ) {
		esse_log( 'Failed to initialize filesystem for private export cleanup: ' . $filesystem->get_error_message(), 'error' );
		return [];
	}

	$private_entries = $filesystem->dirlist( $directory, true, false );
	if ( ! is_array( $private_entries ) ) {
		esse_log( 'Failed to read private export directory for cleanup.', 'error' );
		return [];
	}

	$files = [];
	foreach ( $private_entries as $entry ) {
		$filename = $entry['name'];
		$type     = $entry['type'];
		if ( esse_is_export_zip_entry( $filename, $type ) ) {
			$files[] = trailingslashit( $directory ) . $filename;
		}
	}

	return $files;
}

/**
 * Checks whether a directory entry is an export ZIP file.
 *
 * @since 2.1.1
 * @param string $filename Directory entry filename.
 * @param string $type     Directory entry type.
 * @return bool True when the entry is a ZIP file.
 */
function esse_is_export_zip_entry( string $filename, string $type ): bool {
	return 'f' === $type && str_ends_with( $filename, '.zip' );
}

/**
 * Attempts to clean up a single expired export file.
 *
 * @since 2.0.0
 * @param string $file_path   The file path to check and potentially delete.
 * @param int    $cutoff_time Unix timestamp; files modified before this are eligible.
 * @return bool True if the file was deleted, false otherwise.
 */
function esse_cleanup_expired_export_file( string $file_path, int $cutoff_time ): bool {
	$filesystem = esse_get_filesystem();
	if ( is_wp_error( $filesystem ) ) {
		return false;
	}

	$file_time = esse_normalize_nonnegative_integer( $filesystem->mtime( $file_path ) );

	if ( false === $file_time || $file_time >= $cutoff_time ) {
		return false;
	}

	$filename        = wp_basename( $file_path );
	$export_dir_name = wp_basename( dirname( $file_path ) );
	if ( ! esse_is_export_private_directory_name( $export_dir_name ) ) {
		return false;
	}

	$validation = esse_validate_export_file_path( $filename, $export_dir_name );

	if ( is_wp_error( $validation ) ) {
		esse_log( 'Bulk cleanup skipped invalid file: ' . $file_path . ' - ' . $validation->get_error_message(), 'warning' );
		return false;
	}

	if ( esse_safely_delete_file( $validation['filepath'] ) ) {
		esse_log( 'Bulk cleanup deleted export file: ' . $validation['filepath'], 'info' );
		return true;
	}

	esse_log( 'Bulk cleanup failed to delete: ' . $file_path, 'error' );
	return false;
}

/**
 * Handles scheduled deletion of export files.
 *
 * @since 1.0.0
 * @param mixed $file File path to delete. The value comes from the stored cron array, so its type is checked here.
 */
function esse_delete_export_file_handler( mixed $file ): void {
	if ( ! is_string( $file ) ) {
		esse_log( 'Skipped scheduled deletion with an invalid file argument.', 'security' );
		return;
	}

	esse_log( 'Scheduled deletion handler triggered for file: ' . $file, 'info' );

	// Validate that this is actually an export file before deletion.
	$filename = wp_basename( $file );

	$format_validation = esse_validate_filename_format( $filename );
	if ( is_wp_error( $format_validation ) ) {
		esse_log( 'Scheduled deletion blocked - invalid file: ' . $file . ' - ' . $format_validation->get_error_message(), 'warning' );
		return;
	}

	$filesystem = esse_get_filesystem();
	if ( is_wp_error( $filesystem ) ) {
		esse_log( 'Scheduled deletion blocked - filesystem unavailable: ' . $filesystem->get_error_message(), 'error' );
		return;
	}

	if ( ! $filesystem->exists( $file ) ) {
		esse_log( 'Scheduled deletion skipped - file already removed: ' . $filename, 'info' );
		return;
	}

	$export_dir_name = wp_basename( dirname( $file ) );
	if ( ! esse_is_export_private_directory_name( $export_dir_name ) ) {
		esse_log( 'Scheduled deletion blocked - file is not inside a generated private export directory: ' . $file, 'warning' );
		return;
	}

	$validation = esse_validate_export_file_path( $filename, $export_dir_name );
	if ( is_wp_error( $validation ) ) {
		esse_log( 'Scheduled deletion blocked - invalid file: ' . $file . ' - ' . $validation->get_error_message(), 'warning' );
		return;
	}

	$validated_file = $validation['filepath'];
	if ( $filesystem->exists( $validated_file ) ) {
		if ( esse_safely_delete_file( $validated_file ) ) {
			esse_log( 'Scheduled deletion successful: ' . $validated_file, 'info' );
			return;
		}
		esse_log( 'Scheduled deletion failed: ' . $validated_file, 'error' );
	} else {
		// Graceful handling: file already gone (likely manually deleted) - not an error.
		esse_log( 'Scheduled deletion skipped - file already removed: ' . $validated_file, 'info' );
	}
}

/**
 * Safely deletes a file using WordPress' directory containment helper.
 *
 * @since 1.0.0
 * @param string $filepath Path to the file to delete.
 * @return bool Whether the file was deleted successfully.
 */
function esse_safely_delete_file( string $filepath ): bool {
	$export_dir = esse_get_export_directory_path();
	if ( is_wp_error( $export_dir ) || ! esse_is_trusted_export_base( $export_dir ) ) {
		return false;
	}

	$deleted = wp_delete_file_from_directory( $filepath, $export_dir );
	if ( $deleted ) {
		esse_delete_empty_private_export_directory( dirname( $filepath ), $export_dir );
	}

	return $deleted;
}

/**
 * Deletes an empty generated private export directory.
 *
 * @since 2.1.1
 * @param string $directory  Candidate private export directory path.
 * @param string $export_dir Export base directory path.
 */
function esse_delete_empty_private_export_directory( string $directory, string $export_dir ): void {
	$filesystem = esse_get_filesystem();
	if ( is_wp_error( $filesystem ) ) {
		return;
	}

	if ( ! esse_is_export_private_directory_name( wp_basename( $directory ) ) ) {
		return;
	}

	if ( ! $filesystem->is_dir( $directory ) || is_link( $directory ) || ! esse_is_path_within_directory( $directory, $export_dir ) ) {
		return;
	}

	$dir_entries = $filesystem->dirlist( $directory, true, false );
	if ( ! is_array( $dir_entries ) || [] !== $dir_entries ) {
		return;
	}

	$filesystem->delete( $directory, false, 'd' );
}
