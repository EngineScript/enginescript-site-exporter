<?php
/**
 * Leftovers of version 2.1.0: finding, announcing, and removing its export files.
 *
 * Version 2.1.0 wrote its exports directly into a directory with a fixed name in the temporary
 * directory. Later versions use another directory and never look there. An archive that was not
 * deleted before the update, or the parts of an export that the server cut short, therefore stay
 * on the server, and each holds the database of the site.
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
 * Gets the directory that version 2.1.0 wrote its exports to.
 *
 * Every installation with the same temporary directory shared this directory. Version 2.1.0
 * created it with the mode of the temporary directory, so others can often write to it, and the
 * check for the current export directory would refuse it. A real directory that belongs to this
 * process is enough here, because only files with the exact names of this site are touched.
 *
 * @since 2.3.0
 * @return string Directory path, or an empty string when there is none to look at.
 */
function esse_get_legacy_export_directory(): string {
	// One network has one owner of this work: its main site.
	if ( is_multisite() && ! is_main_site() ) {
		return '';
	}

	$temp_dir = esse_get_export_temp_directory();
	if ( '' === $temp_dir ) {
		return '';
	}

	$directory = trailingslashit( $temp_dir ) . ESSE_EXPORT_DIR_NAME;
	clearstatcache( true, $directory );

	return ! is_link( $directory ) && is_dir( $directory ) && esse_is_owned_by_current_process( $directory ) ? $directory : '';
}

/**
 * Gets the site identifier that version 2.1.0 put at the start of its file names.
 *
 * It is built the way that version did it. For some hosts, such as shop.site.com, the result
 * differs from the identifier of the current version.
 *
 * @since 2.3.0
 * @return string Site identifier.
 */
function esse_get_legacy_export_site_identifier(): string {
	$site_host = esse_normalize_string_value( wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
	if ( '' === $site_host ) {
		$site_host = get_bloginfo( 'name' );
	}

	$site_identifier = sanitize_file_name( strtolower( $site_host ) );

	return '' === $site_identifier ? 'wordpress-site' : $site_identifier;
}

/**
 * Gets the paths that one entry of the old directory can stand for.
 *
 * A finished archive and the database dump of an unfinished export lie in the directory itself.
 * The parts of an unfinished archive lie at fixed places in a staging directory, whose name holds
 * only the time; there the names of the files tell which site they belong to.
 *
 * @since 2.3.0
 * @param string $directory  Old export directory.
 * @param string $entry_name Name of the entry.
 * @return string[] Paths of files with the names of this site; they need not exist.
 */
function esse_get_legacy_export_candidates( string $directory, string $entry_name ): array {
	$site_identifier = esse_get_legacy_export_site_identifier();
	$file_pattern    = '/^' . preg_quote( $site_identifier, '/' ) . '_(?:' . preg_quote( ESSE_EXPORT_ARCHIVE_MARKER, '/' ) . '_\d{8}_\d{6}\.zip|db_\d{8}_\d{6}\.sql)\z/';
	$entry_path      = trailingslashit( $directory ) . $entry_name;

	if ( 1 === preg_match( $file_pattern, $entry_name ) ) {
		return [ $entry_path ];
	}

	if ( 1 !== preg_match( '/^staging-(?P<timestamp>\d{8}_\d{6})\z/', $entry_name, $matches ) ) {
		return [];
	}

	$timestamp = $matches['timestamp'];

	return [
		"{$entry_path}/bundle/database/{$site_identifier}_db_{$timestamp}.sql.gz",
		"{$entry_path}/bundle/files/{$site_identifier}_files_{$timestamp}.tar",
		"{$entry_path}/bundle/files/{$site_identifier}_files_{$timestamp}.tar.gz",
	];
}

/**
 * Checks that a path is a file of this process, inside the old directory, that nothing uses any more.
 *
 * A symbolic link is refused, and so is a file that is reached through one that leads elsewhere.
 * A file changed within the last hour can belong to an export that still runs, here or in another
 * installation with the same host name that has version 2.1.0. That version deleted its archives
 * after five minutes, so an older one was left behind.
 *
 * @since 2.3.0
 * @param string               $file_path  Path to check.
 * @param string               $directory  Old export directory.
 * @param WP_Filesystem_Direct $filesystem Direct filesystem instance.
 * @return bool True when the file may be reported and deleted.
 */
function esse_is_legacy_export_file( string $file_path, string $directory, WP_Filesystem_Direct $filesystem ): bool {
	clearstatcache( true, $file_path );

	if (
		is_link( $file_path )
		|| ! $filesystem->is_file( $file_path )
		|| ! esse_is_owned_by_current_process( $file_path )
		|| ! esse_is_path_within_directory( $file_path, $directory )
	) {
		return false;
	}

	$modified = esse_normalize_nonnegative_integer( $filesystem->mtime( $file_path ) );

	return false !== $modified && $modified < time() - HOUR_IN_SECONDS;
}

/**
 * Finds the files that version 2.1.0 left behind for this site.
 *
 * @since 2.3.0
 * @return string[] File paths; empty when there are none.
 */
function esse_get_legacy_export_files(): array {
	$directory  = esse_get_legacy_export_directory();
	$filesystem = esse_get_filesystem();
	if ( '' === $directory || is_wp_error( $filesystem ) ) {
		return [];
	}

	$entries = $filesystem->dirlist( $directory, true, false );
	if ( ! is_array( $entries ) ) {
		return [];
	}

	$files = [];
	foreach ( $entries as $entry ) {
		foreach ( esse_get_legacy_export_candidates( $directory, $entry['name'] ) as $file_path ) {
			if ( esse_is_legacy_export_file( $file_path, $directory, $filesystem ) ) {
				$files[] = $file_path;
			}
		}
	}

	return $files;
}

/**
 * Deletes the files that version 2.1.0 left behind for this site.
 *
 * The files are looked up again here, so every name and place is checked at the time of deletion.
 *
 * @since 2.3.0
 * @return array{removed:int,failed:int} Number of files deleted, and of files that could not be deleted.
 */
function esse_remove_legacy_exports(): array {
	$result    = [
		'removed' => 0,
		'failed'  => 0,
	];
	$directory = esse_get_legacy_export_directory();
	$files     = esse_get_legacy_export_files();

	foreach ( $files as $file_path ) {
		if ( wp_delete_file_from_directory( $file_path, $directory ) ) {
			++$result['removed'];
			esse_remove_emptied_legacy_staging_directory( $file_path, $directory );
		} else {
			++$result['failed'];
		}
	}

	if ( $result['removed'] > 0 ) {
		esse_record_activity( sprintf( 'Files left behind by version 2.1.0 deleted: %d', $result['removed'] ) );
		esse_remove_directory_with_protection_files_only( $directory );
	}

	if ( $result['failed'] > 0 ) {
		esse_log( sprintf( 'Files left behind by version 2.1.0 that could not be deleted: %d', $result['failed'] ), 'error' );
	}

	return $result;
}

/**
 * Removes the staging directory that a deleted file was in, once nothing else is in it.
 *
 * Only empty directories are removed. Two sites that exported in the same second shared one
 * staging directory; the files of the other site then keep it.
 *
 * @since 2.3.0
 * @param string $file_path Deleted file.
 * @param string $directory Old export directory.
 */
function esse_remove_emptied_legacy_staging_directory( string $file_path, string $directory ): void {
	$filesystem = esse_get_filesystem();
	if ( is_wp_error( $filesystem ) || wp_normalize_path( dirname( $file_path ) ) === wp_normalize_path( $directory ) ) {
		return;
	}

	$bundle = dirname( $file_path, 2 );
	$filesystem->rmdir( $bundle . '/database' );
	$filesystem->rmdir( $bundle . '/files' );
	if ( $filesystem->exists( $bundle . '/database' ) || $filesystem->exists( $bundle . '/files' ) ) {
		return;
	}

	// The manifest names the site and its versions. It is of no use without the files it describes.
	wp_delete_file_from_directory( $bundle . '/manifest.txt', $directory );
	$filesystem->rmdir( $bundle );
	$filesystem->rmdir( dirname( $bundle ) );
}

/**
 * Schedules the removal of the leftovers for seven days from now, unless it is scheduled already.
 *
 * The daily housekeeping calls this too, so the files are also removed on a site whose
 * administrators never see the notice. When a removal leaves files, the next call schedules another.
 *
 * @since 2.3.0
 * @return int Unix timestamp of the removal, or 0 when it could not be scheduled.
 */
function esse_schedule_legacy_export_removal(): int {
	$scheduled = wp_next_scheduled( 'sse_remove_legacy_exports' );
	if ( false !== $scheduled ) {
		return $scheduled;
	}

	$timestamp = time() + ESSE_LEGACY_EXPORT_NOTICE_SECONDS;
	$result    = wp_schedule_single_event( $timestamp, 'sse_remove_legacy_exports', [], true );
	if ( is_wp_error( $result ) ) {
		esse_log( 'Failed to schedule the removal of files left behind by version 2.1.0 (' . $result->get_error_code() . '): ' . $result->get_error_message(), 'error' );
		return 0;
	}

	return $timestamp;
}

/**
 * Schedules the removal when there are leftovers.
 *
 * @since 2.3.0
 */
function esse_schedule_found_legacy_export_removal(): void {
	if ( [] !== esse_get_legacy_export_files() ) {
		esse_schedule_legacy_export_removal();
	}
}

/**
 * Removes the leftovers when their time has come, and keeps the result for the next administrator.
 *
 * @since 2.3.0
 */
function esse_remove_legacy_exports_handler(): void {
	$result = esse_remove_legacy_exports();
	if ( $result['removed'] > 0 ) {
		set_transient( 'sse_removed_legacy_exports', $result['removed'], 30 * DAY_IN_SECONDS );
	}
}

/**
 * Prepares the notices about leftovers for the Plugins screen.
 *
 * WordPress has no notice hook for one screen, so the notices are only added when that screen loads.
 *
 * @since 2.3.0
 */
function esse_add_legacy_export_notices_to_plugins_screen(): void {
	add_action( 'all_admin_notices', 'esse_render_legacy_export_notices' );
}

/**
 * Renders the warning about leftovers, or once, that they were removed.
 *
 * Only users who may export the site see it: the notice names a place on the server.
 *
 * @since 2.3.0
 */
function esse_render_legacy_export_notices(): void {
	if ( ! esse_current_user_can_export_site() || ( is_multisite() && ! is_main_site() ) ) {
		return;
	}

	$removed = esse_normalize_nonnegative_integer( get_transient( 'sse_removed_legacy_exports' ) );
	if ( false !== $removed && $removed > 0 ) {
		delete_transient( 'sse_removed_legacy_exports' );
		wp_admin_notice(
			esc_html( esse_get_legacy_exports_removed_message( $removed ) ),
			[
				'type'        => 'success',
				'dismissible' => true,
			]
		);
	}

	$files = esse_get_legacy_export_files();
	if ( [] !== $files ) {
		esse_render_legacy_export_warning( count( $files ), esse_schedule_legacy_export_removal() );
	}
}

/**
 * Gets the message that says how many leftovers were deleted.
 *
 * @since 2.3.0
 * @param int $removed Number of deleted files.
 * @return string Message.
 */
function esse_get_legacy_exports_removed_message( int $removed ): string {
	return sprintf(
		/* translators: %s: number of files */
		_n( 'EngineScript Site Exporter deleted %s export file that version 2.1.0 had left on the server.', 'EngineScript Site Exporter deleted %s export files that version 2.1.0 had left on the server.', $removed, 'enginescript-site-exporter' ),
		number_format_i18n( $removed )
	);
}

/**
 * Renders the warning about leftovers, with a button that removes them at once.
 *
 * @since 2.3.0
 * @param int $count     Number of files.
 * @param int $timestamp Unix timestamp of the scheduled removal, or 0 when it could not be scheduled.
 */
function esse_render_legacy_export_warning( int $count, int $timestamp ): void {
	$date_format = esse_normalize_string_value( get_option( 'date_format' ), 'Y-m-d' );
	$found       = sprintf(
		/* translators: 1: number of files, 2: directory path */
		_n( 'Version 2.1.0 of EngineScript Site Exporter left %1$s export file of this site in %2$s.', 'Version 2.1.0 of EngineScript Site Exporter left %1$s export files of this site in %2$s.', $count, 'enginescript-site-exporter' ),
		number_format_i18n( $count ),
		wp_normalize_path( esse_get_legacy_export_directory() )
	);
	// WordPress cron runs an event soon after its time. An event that is hours late means that cron does not work here.
	$removal = $timestamp < time() - HOUR_IN_SECONDS
		? __( 'Automatic deletion does not work on this site: the scheduled task could not be created, or it did not run. Use the button below.', 'enginescript-site-exporter' )
		: sprintf(
			/* translators: %s: date */
			__( 'Automatic deletion is planned for %s. If you still need such a file, copy it from the server before then.', 'enginescript-site-exporter' ),
			esse_normalize_string_value( wp_date( $date_format, $timestamp ) )
		);
	?>
	<div class="notice notice-warning">
		<p><?php echo esc_html( $found ); ?> <?php esc_html_e( 'Such a file can contain the database, with password hashes, and wp-config.php.', 'enginescript-site-exporter' ); ?></p>
		<p><?php echo esc_html( $removal ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'sse_remove_legacy_exports', 'sse_legacy_nonce' ); ?>
			<input type="hidden" name="action" value="sse_remove_legacy_exports">
			<p><button type="submit" class="button"><?php esc_html_e( 'Delete the 2.1.0 export files now', 'enginescript-site-exporter' ); ?></button></p>
		</form>
	</div>
	<?php
}

/**
 * Handles the button that removes the leftovers at once.
 *
 * @since 2.3.0
 */
function esse_handle_legacy_export_removal(): void {
	check_admin_referer( 'sse_remove_legacy_exports', 'sse_legacy_nonce' );

	if ( ! esse_current_user_can_export_site() ) {
		esse_wp_die( __( 'You do not have permission to delete export files.', 'enginescript-site-exporter' ), 403 );
	}

	$result = esse_remove_legacy_exports();
	if ( $result['failed'] > 0 ) {
		$notice = [
			'type'    => 'error',
			'message' => sprintf(
				/* translators: %s: number of files */
				_n( 'Could not delete %s export file of version 2.1.0. Check the permissions of the directory.', 'Could not delete %s export files of version 2.1.0. Check the permissions of the directory.', $result['failed'], 'enginescript-site-exporter' ),
				number_format_i18n( $result['failed'] )
			),
		];
	} else {
		wp_clear_scheduled_hook( 'sse_remove_legacy_exports' );
		$notice = [
			'type'    => 'success',
			'message' => 0 === $result['removed']
				? __( 'The export files of version 2.1.0 were already gone.', 'enginescript-site-exporter' )
				: esse_get_legacy_exports_removed_message( $result['removed'] ),
		];
	}

	esse_set_exporter_notice( $notice );
	esse_redirect_to_exporter_page();
}
