<?php
/**
 * Tests for the files that version 2.1.0 left behind: which are found, the warning, and the removal.
 *
 * Each test works in a real temporary directory, which stands in for WordPress' temp directory. The
 * directory of version 2.1.0 gets the layout that version wrote.
 *
 * @package EngineScript_Site_Exporter
 */

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Covers the functions in includes/legacy-exports.php.
 */
final class LegacyExportsTest extends SseTestCase {

	private const ARCHIVE = 'example.com_enginescript_site_export_20260601_120000.zip';

	private const DUMP = 'example.com_db_20260601_120500.sql';

	private const STAGING = 'staging-20260601_121000';

	private const STAGED_DATABASE = self::STAGING . '/bundle/database/example.com_db_20260601_121000.sql.gz';

	private const STAGED_TAR = self::STAGING . '/bundle/files/example.com_files_20260601_121000.tar';

	private const STAGED_TAR_GZ = self::STAGING . '/bundle/files/example.com_files_20260601_121000.tar.gz';

	/**
	 * Directory of version 2.1.0.
	 *
	 * @var string
	 */
	private string $directory;

	/**
	 * Point WordPress' temp directory at a fresh directory and create the old export directory in it.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['sse_test']['temp_dir'] = $this->make_temporary_directory() . '/';
		$GLOBALS['wp_filesystem']        = new WP_Filesystem_Direct();
		$GLOBALS['wpdb']                 = new wpdb();
		$this->directory                 = $GLOBALS['sse_test']['temp_dir'] . 'enginescript-site-exporter-exports';
		mkdir( $this->directory );
		$this->leave( 'index.php' );
		$this->leave( '.htaccess' );
	}

	/**
	 * Create a file in the old directory, with the directories above it.
	 *
	 * @param string $name File name, or path below the old directory.
	 * @param int    $age  Seconds since its last change.
	 * @return string Path of the file.
	 */
	private function leave( string $name, int $age = 90000 ): string {
		$path = $this->directory . '/' . $name;
		if ( ! is_dir( dirname( $path ) ) ) {
			mkdir( dirname( $path ), 0700, true );
		}

		file_put_contents( $path, 'data' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		touch( $path, time() - $age );

		return $path;
	}

	/**
	 * Return the names of the files that are found, sorted.
	 *
	 * @return string[] Paths below the old directory.
	 */
	private function found(): array {
		$names = array_map( fn( string $path ): string => substr( $path, strlen( $this->directory ) + 1 ), esse_get_legacy_export_files() );
		sort( $names );

		return $names;
	}

	/**
	 * Return the stored records.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function records(): array {
		return $GLOBALS['sse_test']['options']['sse_error_logs'] ?? array();
	}

	public function test_every_kind_of_file_that_the_old_version_wrote_is_found(): void {
		$this->assertSame( array(), $this->found(), 'The protection files are not exports.' );

		foreach ( array( self::ARCHIVE, self::DUMP, self::STAGED_DATABASE, self::STAGED_TAR, self::STAGED_TAR_GZ ) as $name ) {
			$this->leave( $name );
		}

		$this->assertSame( array( self::DUMP, self::ARCHIVE, self::STAGED_DATABASE, self::STAGED_TAR, self::STAGED_TAR_GZ ), $this->found() );
	}

	/**
	 * Files of other sites, and files the old version never wrote, are not this site's to delete.
	 *
	 * @return array<string, array{0:string}>
	 */
	public static function foreign_names(): array {
		return array(
			'archive of another site'            => array( 'example.org_enginescript_site_export_20260601_120000.zip' ),
			'archive of a subdomain'             => array( 'shop.example.com_enginescript_site_export_20260601_120000.zip' ),
			'host that only looks alike'         => array( 'exampleXcom_enginescript_site_export_20260601_120000.zip' ),
			'longer host'                        => array( 'example.com.au_enginescript_site_export_20260601_120000.zip' ),
			'dump of another site'               => array( 'example.org_db_20260601_120500.sql' ),
			'no time'                            => array( 'example.com_enginescript_site_export_.zip' ),
			'other extension'                    => array( 'example.com_enginescript_site_export_20260601_120000.zip.txt' ),
			'dump with an archive extension'     => array( 'example.com_db_20260601_120500.zip' ),
			'notes'                              => array( 'notes.txt' ),
			'staged dump of another site'        => array( self::STAGING . '/bundle/database/example.org_db_20260601_121000.sql.gz' ),
			'staged dump with another time'      => array( self::STAGING . '/bundle/database/example.com_db_20260601_121001.sql.gz' ),
			'other name for a staging directory' => array( 'staging-20260601_121000-old/bundle/database/example.com_db_20260601_121000.sql.gz' ),
			'prefixed staging directory'         => array( 'old-staging-20260601_121000/bundle/database/example.com_db_20260601_121000.sql.gz' ),
			'archive in a private directory'     => array( 'export-20260601_120000-0123456789abcdef0123456789abcdef/' . self::ARCHIVE ),
		);
	}

	/**
	 * Such a file is left alone while a file of this site next to it goes.
	 *
	 * @param string $name File name.
	 */
	#[DataProvider( 'foreign_names' )]
	public function test_other_files_are_neither_found_nor_deleted( string $name ): void {
		$path = $this->leave( $name );
		$own  = $this->leave( self::ARCHIVE );

		$this->assertSame( array( self::ARCHIVE ), $this->found() );
		$this->assertSame(
			array(
				'removed' => 1,
				'failed'  => 0,
			),
			esse_remove_legacy_exports()
		);

		$this->assertFileDoesNotExist( $own );
		$this->assertFileExists( $path );
		$this->assertFileExists( $this->directory . '/index.php', 'The directory is still in use, so it keeps its protection.' );
		$this->assertFileExists( $this->directory . '/.htaccess' );
	}

	public function test_a_file_of_the_last_hour_can_belong_to_a_running_export(): void {
		$recent = $this->leave( self::ARCHIVE, HOUR_IN_SECONDS - 30 );
		$this->assertSame( array(), $this->found() );
		esse_remove_legacy_exports();
		$this->assertFileExists( $recent );

		touch( $recent, time() - HOUR_IN_SECONDS - 30 );
		$this->assertSame( array( self::ARCHIVE ), $this->found() );
	}

	public function test_the_file_names_use_the_host_as_the_old_version_wrote_it(): void {
		$GLOBALS['sse_test']['home'] = 'https://Shop.Site.com';
		$this->assertSame( 'shop.site_.com', esse_get_legacy_export_site_identifier(), 'WordPress takes "site" for a file extension.' );
		$this->leave( 'shop.site_.com_db_20260601_120500.sql' );
		$this->leave( 'shop.site.com_db_20260601_120500.sql' );
		$this->assertSame( array( 'shop.site_.com_db_20260601_120500.sql' ), $this->found() );

		$GLOBALS['sse_test']['home'] = '';
		$this->assertSame( 'example-site', esse_get_legacy_export_site_identifier(), 'Without a host, the name of the site was used.' );

		$GLOBALS['sse_test']['site_name'] = '***';
		$this->assertSame( 'wordpress-site', esse_get_legacy_export_site_identifier() );
	}

	public function test_a_directory_with_an_archive_name_is_not_a_file(): void {
		mkdir( $this->directory . '/' . self::ARCHIVE );
		touch( $this->directory . '/' . self::ARCHIVE, time() - 90000 );

		$this->assertSame( array(), $this->found() );
	}

	public function test_links_are_never_followed(): void {
		// Not every Windows account can create a symbolic link.
		if ( 'Windows' === PHP_OS_FAMILY ) {
			$this->expectNotToPerformAssertions();
			return;
		}

		$elsewhere = $this->make_temporary_directory();
		$target    = $elsewhere . '/target.zip';
		file_put_contents( $target, 'data' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		touch( $target, time() - 90000 );
		symlink( $target, $this->directory . '/' . self::ARCHIVE );

		mkdir( $elsewhere . '/bundle/database', 0700, true );
		$staged = $elsewhere . '/bundle/database/' . basename( self::STAGED_DATABASE );
		file_put_contents( $staged, 'data' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		touch( $staged, time() - 90000 );
		symlink( $elsewhere, $this->directory . '/' . self::STAGING );

		$this->assertSame( array(), $this->found() );
		esse_remove_legacy_exports();
		$this->assertFileExists( $target );
		$this->assertFileExists( $staged );

		rename( $this->directory, $this->directory . '-real' );
		$own = $this->directory . '-real/' . self::DUMP;
		file_put_contents( $own, 'data' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		touch( $own, time() - 90000 );
		symlink( $this->directory . '-real', $this->directory );
		$this->assertSame( '', esse_get_legacy_export_directory(), 'The old directory itself must not be a link.' );
		$this->assertSame( array(), $this->found() );
	}

	public function test_a_directory_that_others_can_write_to_is_still_looked_at(): void {
		$this->leave( self::ARCHIVE );
		chmod( $this->directory, 0777 );
		$this->assertSame( array( self::ARCHIVE ), $this->found(), 'Version 2.1.0 took over the mode of the temporary directory.' );

		esse_remove_legacy_exports();
		$this->assertDirectoryDoesNotExist( $this->directory );
	}

	public function test_nothing_is_found_without_the_directory_or_away_from_the_main_site(): void {
		$this->leave( self::ARCHIVE );
		$GLOBALS['sse_test']['multisite'] = true;
		$this->assertSame( array( self::ARCHIVE ), $this->found() );

		$GLOBALS['sse_test']['main_site'] = false;
		$this->assertSame( array(), $this->found() );

		$GLOBALS['sse_test']['multisite'] = false;
		$this->assertSame( array( self::ARCHIVE ), $this->found() );

		$temp_dir                        = $GLOBALS['sse_test']['temp_dir'];
		$GLOBALS['sse_test']['temp_dir'] = '';
		$this->assertSame( '', esse_get_legacy_export_directory() );

		$GLOBALS['sse_test']['temp_dir'] = $temp_dir . 'missing/';
		$this->assertSame( '', esse_get_legacy_export_directory() );
		$this->assertSame( array(), esse_get_legacy_export_files() );
		$this->assertSame(
			array(
				'removed' => 0,
				'failed'  => 0,
			),
			esse_remove_legacy_exports()
		);
		$this->assertSame( array(), $this->records() );
	}

	public function test_removal_takes_the_files_their_staging_directory_and_the_emptied_directory(): void {
		foreach ( array( self::ARCHIVE, self::DUMP, self::STAGED_DATABASE, self::STAGED_TAR, self::STAGED_TAR_GZ, self::STAGING . '/bundle/manifest.txt' ) as $name ) {
			$this->leave( $name );
		}

		$this->assertSame(
			array(
				'removed' => 5,
				'failed'  => 0,
			),
			esse_remove_legacy_exports()
		);

		$this->assertDirectoryDoesNotExist( $this->directory );
		$this->assertDirectoryExists( dirname( $this->directory ) );
		$this->assertCount( 1, $this->records() );
		$this->assertSame( 'activity', $this->records()[0]['level'] );
		$this->assertSame( 'Files left behind by version 2.1.0 deleted: 5', $this->records()[0]['message'] );
	}

	public function test_the_folders_beside_the_old_directory_are_never_touched(): void {
		$beside = array( 'database', 'files' );
		foreach ( $beside as $name ) {
			mkdir( $GLOBALS['sse_test']['temp_dir'] . $name );
		}

		$this->leave( self::ARCHIVE );
		$this->leave( self::DUMP );
		$this->assertSame( 2, esse_remove_legacy_exports()['removed'] );

		foreach ( $beside as $name ) {
			$this->assertDirectoryExists( $GLOBALS['sse_test']['temp_dir'] . $name, 'These files lay in no staging directory, so there is none to remove.' );
		}
	}

	public function test_a_staging_directory_with_the_files_of_another_site_stays(): void {
		$this->leave( self::STAGED_DATABASE );
		$other    = $this->leave( self::STAGING . '/bundle/files/example.org_files_20260601_121000.tar.gz' );
		$manifest = $this->leave( self::STAGING . '/bundle/manifest.txt' );

		$this->assertSame( 1, esse_remove_legacy_exports()['removed'] );

		$this->assertFileExists( $other );
		$this->assertFileExists( $manifest );
		$this->assertDirectoryDoesNotExist( $this->directory . '/' . self::STAGING . '/bundle/database' );

		// The other way around: the dump of the other site keeps the directory.
		$this->leave( self::STAGED_TAR_GZ );
		$dump = $this->leave( self::STAGING . '/bundle/database/example.org_db_20260601_121000.sql.gz' );
		unlink( $other ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- nosemgrep: php.lang.security.unlink-use.unlink-use -- Test fixture.
		$this->assertSame( 1, esse_remove_legacy_exports()['removed'] );
		$this->assertFileExists( $dump );
		$this->assertFileExists( $manifest );
	}

	public function test_a_file_that_cannot_be_deleted_is_counted_and_logged(): void {
		$file                                = $this->leave( self::ARCHIVE );
		$GLOBALS['sse_test']['fail_delete'] = true;

		$this->assertSame(
			array(
				'removed' => 0,
				'failed'  => 1,
			),
			esse_remove_legacy_exports()
		);
		$this->assertFileExists( $file );
		$this->assertCount( 1, $this->records() );
		$this->assertSame( 'error', $this->records()[0]['level'] );
		$this->assertStringContainsString( 'could not be deleted: 1', $this->records()[0]['message'] );
	}

	public function test_housekeeping_schedules_the_removal_only_when_there_is_something_to_remove(): void {
		esse_export_housekeeping_handler();
		$this->assertFalse( wp_next_scheduled( 'sse_remove_legacy_exports' ) );

		$this->leave( self::ARCHIVE );
		esse_export_housekeeping_handler();
		$scheduled = wp_next_scheduled( 'sse_remove_legacy_exports' );
		$this->assertEqualsWithDelta( time() + 7 * DAY_IN_SECONDS, $scheduled, 5, 'Administrators get seven days.' );
		$this->assertFileExists( $this->directory . '/' . self::ARCHIVE );

		$GLOBALS['sse_test']['single_events'][ 'sse_remove_legacy_exports|' . serialize( array() ) ]['time'] = 5000; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Event key, as WordPress builds it.
		$this->assertSame( 5000, esse_schedule_legacy_export_removal(), 'The announced date never moves.' );
		$this->assertSame( 5000, wp_next_scheduled( 'sse_remove_legacy_exports' ) );
	}

	public function test_a_failure_to_schedule_is_logged(): void {
		$GLOBALS['sse_test']['schedule_error'] = true;
		$this->assertSame( 0, esse_schedule_legacy_export_removal() );
		$this->assertStringContainsString( 'Failed to schedule the removal of files left behind by version 2.1.0 (could_not_set): The cron event list could not be saved.', $this->records()[0]['message'] );
	}

	public function test_the_scheduled_removal_is_reported_once(): void {
		esse_remove_legacy_exports_handler();
		$this->assertFalse( get_transient( 'sse_removed_legacy_exports' ) );
		$this->assertSame( '', $this->capture( 'esse_render_legacy_export_notices' ), 'Nothing was removed, so there is nothing to say.' );

		$this->leave( self::ARCHIVE );
		$this->leave( self::DUMP );
		esse_remove_legacy_exports_handler();
		$this->assertDirectoryDoesNotExist( $this->directory );
		$this->assertSame( 30 * DAY_IN_SECONDS, $GLOBALS['sse_test']['transient_seconds']['sse_removed_legacy_exports'], 'The result waits a month for an administrator.' );

		$GLOBALS['sse_test']['capabilities'] = array( 'edit_posts' );
		$this->assertSame( '', $this->capture( 'esse_render_legacy_export_notices' ), 'An editor neither sees the notice nor uses it up.' );

		$GLOBALS['sse_test']['capabilities'] = array( 'manage_options' );
		$notice                              = $this->capture( 'esse_render_legacy_export_notices' );
		$this->assertStringContainsString( 'notice-success is-dismissible', $notice );
		$this->assertStringContainsString( 'deleted 2 export files that version 2.1.0 had left on the server.', $notice );
		$this->assertSame( '', $this->capture( 'esse_render_legacy_export_notices' ) );
	}

	public function test_the_warning_names_the_files_the_place_and_the_date(): void {
		$this->leave( self::ARCHIVE );
		$GLOBALS['sse_test']['options']['date_format'] = 'Y-m-d';

		$notice = $this->capture( 'esse_render_legacy_export_notices' );

		$this->assertStringContainsString( 'notice-warning', $notice );
		$this->assertStringContainsString( 'left 1 export file of this site in ' . wp_normalize_path( $this->directory ) . '.', $notice );
		$this->assertStringContainsString( 'planned for ' . gmdate( 'Y-m-d', time() + 7 * DAY_IN_SECONDS ) . '.', $notice );
		$this->assertStringContainsString( 'name="action" value="sse_remove_legacy_exports"', $notice );
		$this->assertStringContainsString( 'value="' . esc_attr( wp_create_nonce( 'sse_remove_legacy_exports' ) ) . '"', $notice );
		$this->assertFileExists( $this->directory . '/' . self::ARCHIVE, 'Showing the warning deletes nothing.' );
		$this->assertIsInt( wp_next_scheduled( 'sse_remove_legacy_exports' ) );

		$this->leave( self::DUMP );
		$this->assertStringContainsString( 'left 2 export files', $this->capture( 'esse_render_legacy_export_notices' ) );
	}

	public function test_the_warning_admits_that_automatic_deletion_does_not_work(): void {
		$this->leave( self::ARCHIVE );
		$event = 'sse_remove_legacy_exports|' . serialize( array() ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Event key, as WordPress builds it.
		$GLOBALS['sse_test']['single_events'][ $event ]['time'] = time() - HOUR_IN_SECONDS + 30;
		$this->assertStringContainsString( 'Automatic deletion is planned for', $this->capture( 'esse_render_legacy_export_notices' ), 'Cron can be a little late.' );

		$GLOBALS['sse_test']['single_events'][ $event ]['time'] = time() - HOUR_IN_SECONDS - 30;
		$late = $this->capture( 'esse_render_legacy_export_notices' );
		$this->assertStringContainsString( 'Automatic deletion does not work on this site', $late );
		$this->assertStringNotContainsString( 'planned for', $late );
		$this->assertStringContainsString( '<button type="submit"', $late );

		$GLOBALS['sse_test']['single_events']  = array();
		$GLOBALS['sse_test']['schedule_error'] = true;
		$this->assertStringContainsString( 'Automatic deletion does not work on this site', $this->capture( 'esse_render_legacy_export_notices' ) );
	}

	public function test_the_notices_are_for_those_who_may_export(): void {
		$this->leave( self::ARCHIVE );
		$GLOBALS['sse_test']['capabilities'] = array( 'edit_posts' );
		$this->assertSame( '', $this->capture( 'esse_render_legacy_export_notices' ) );
		$this->assertFalse( wp_next_scheduled( 'sse_remove_legacy_exports' ) );

		$GLOBALS['sse_test']['multisite']   = true;
		$GLOBALS['sse_test']['super_admin'] = true;
		$GLOBALS['sse_test']['main_site']   = false;
		$GLOBALS['sse_test']['transients']['sse_removed_legacy_exports'] = 3;
		$this->assertSame( '', $this->capture( 'esse_render_legacy_export_notices' ), 'A network has one place for them: its main site.' );

		$GLOBALS['sse_test']['main_site'] = true;
		$this->assertStringContainsString( 'notice-warning', $this->capture( 'esse_render_legacy_export_notices' ) );
	}

	public function test_the_plugins_screen_gets_the_notices_when_it_loads(): void {
		$this->assertFalse( sse_test_hook_priority( 'all_admin_notices', 'esse_render_legacy_export_notices' ) );
		esse_add_legacy_export_notices_to_plugins_screen();
		$this->assertSame( 10, sse_test_hook_priority( 'all_admin_notices', 'esse_render_legacy_export_notices' ) );
	}

	public function test_the_exporter_page_shows_the_warning(): void {
		$this->leave( self::ARCHIVE );
		$this->assertStringContainsString( 'left 1 export file of this site', $this->capture( 'esse_exporter_page_html' ) );
	}

	public function test_the_button_needs_a_valid_nonce_and_the_right_to_export(): void {
		$file                                = $this->leave( self::ARCHIVE );
		$GLOBALS['sse_test']['valid_nonce'] = false;
		$this->assertSame( 403, $this->expect_die( 'esse_handle_legacy_export_removal' )->status );
		$this->assertSame( 'sse_remove_legacy_exports', $GLOBALS['sse_test']['nonce_action'] );

		$GLOBALS['sse_test']['valid_nonce']  = true;
		$GLOBALS['sse_test']['capabilities'] = array( 'edit_posts' );
		$refusal                             = $this->expect_die( 'esse_handle_legacy_export_removal' );
		$this->assertSame( 403, $refusal->status );
		$this->assertStringContainsString( 'permission', $refusal->getMessage() );
		$this->assertFileExists( $file );
	}

	public function test_the_button_deletes_at_once_and_cancels_the_scheduled_removal(): void {
		$this->leave( self::ARCHIVE );
		esse_schedule_legacy_export_removal();

		$redirect = $this->expect_die( 'esse_handle_legacy_export_removal' );

		$this->assertSame( 302, $redirect->status );
		$this->assertStringContainsString( 'tools.php?page=enginescript-site-exporter', $redirect->getMessage() );
		$this->assertDirectoryDoesNotExist( $this->directory );
		$this->assertFalse( wp_next_scheduled( 'sse_remove_legacy_exports' ) );
		$this->assertStringContainsString( 'deleted 1 export file that version 2.1.0 had left on the server.', $this->capture( 'esse_render_exporter_notices' ) );

		$this->expect_die( 'esse_handle_legacy_export_removal' );
		$notice = $this->capture( 'esse_render_exporter_notices' );
		$this->assertStringContainsString( 'notice-success', $notice );
		$this->assertStringContainsString( 'were already gone', $notice );
	}

	public function test_the_button_says_so_when_a_file_cannot_be_deleted(): void {
		$this->leave( self::ARCHIVE );
		$GLOBALS['sse_test']['fail_delete'] = true;
		esse_schedule_legacy_export_removal();

		$this->assertSame( 302, $this->expect_die( 'esse_handle_legacy_export_removal' )->status );

		$notice = $this->capture( 'esse_render_exporter_notices' );
		$this->assertStringContainsString( 'notice-error', $notice );
		$this->assertStringContainsString( 'Could not delete 1 export file of version 2.1.0.', $notice );
		$this->assertIsInt( wp_next_scheduled( 'sse_remove_legacy_exports' ), 'The scheduled removal stays and tries again.' );
	}

	public function test_deleting_the_plugin_removes_the_files_and_deactivating_it_only_the_event(): void {
		$file = $this->leave( self::ARCHIVE );
		esse_schedule_legacy_export_removal();
		set_transient( 'sse_removed_legacy_exports', 3 );

		esse_deactivate_plugin();
		$this->assertFalse( wp_next_scheduled( 'sse_remove_legacy_exports' ) );
		$this->assertFileExists( $file );

		esse_uninstall_plugin();
		$this->assertDirectoryDoesNotExist( $this->directory );
		$this->assertFalse( get_transient( 'sse_removed_legacy_exports' ) );
		$this->assertArrayNotHasKey( 'sse_error_logs', $GLOBALS['sse_test']['options'], 'The record of the removal goes too.' );
	}
}
