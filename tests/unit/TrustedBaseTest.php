<?php
/**
 * Tests that an export base directory of another user, or a link, is not used.
 *
 * In a shared temporary directory another local user can create the base directory while the
 * real one is absent. As root the tests give the base to another user. Other accounts cannot do
 * that, so for them the base becomes a symbolic link to a directory with the same content. An
 * account that can do neither, as on Windows, only checks that its own base is accepted.
 *
 * @package EngineScript_Site_Exporter
 */

/**
 * Covers esse_is_trusted_export_base() and every reader and deletion that depends on it.
 */
final class TrustedBaseTest extends SseTestCase {

	private const OWNER = '6f1c3a0e-8b2d-4c5e-9f1a-2b3c4d5e6f70';

	private const ARCHIVE = 'example.com_enginescript_site_export_20260101_120000.zip';

	private const OTHER_USER = 65534;

	/**
	 * Export base directory of this test.
	 *
	 * @var string
	 */
	private string $base;

	/**
	 * Private export directory in the base.
	 *
	 * @var string
	 */
	private string $directory;

	/**
	 * Create an export base that holds one old archive.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['sse_test']['temp_dir'] = $this->make_temporary_directory() . '/';
		$GLOBALS['wp_filesystem']        = new WP_Filesystem_Direct();
		$GLOBALS['wpdb']                 = new wpdb();
		$this->base                      = esse_get_export_directory_path();
		$this->directory                 = $this->base . '/' . esse_generate_private_export_directory_name();
		mkdir( $this->directory, 0700, true );
		file_put_contents( $this->archive(), 'data' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		touch( $this->archive(), time() - DAY_IN_SECONDS );
		touch( $this->directory, time() - DAY_IN_SECONDS );
	}

	/**
	 * Path of the test archive.
	 *
	 * @return string Path.
	 */
	private function archive(): string {
		return $this->directory . '/' . self::ARCHIVE;
	}

	/**
	 * Whether the tests run as root, which can give a directory to another user.
	 *
	 * @return bool
	 */
	private function is_root(): bool {
		return 'Windows' !== PHP_OS_FAMILY && 0 === posix_geteuid();
	}

	/**
	 * Turn the base into one that another local user could have made.
	 *
	 * @return bool False when this account can make neither kind.
	 */
	private function replace_base(): bool {
		if ( $this->is_root() ) {
			return chown( $this->base, self::OTHER_USER );
		}

		if ( 'Windows' === PHP_OS_FAMILY ) {
			$this->assertTrue( esse_is_trusted_export_base( $this->base ) );

			return false;
		}

		$target = $this->make_temporary_directory() . '/planted';

		return rename( $this->base, $target ) && symlink( $target, $this->base );
	}

	public function test_only_an_own_real_directory_is_trusted(): void {
		$this->assertTrue( esse_is_trusted_export_base( $this->base ) );
		$this->assertSame( $this->base, esse_get_export_cleanup_directory() );
		$this->assertFalse( esse_is_trusted_export_base( $this->base . '/missing' ) );
		$this->assertFalse( esse_is_trusted_export_base( $this->archive() ), 'A file is not a base directory.' );

		if ( $this->replace_base() ) {
			$this->assertFalse( esse_is_trusted_export_base( $this->base ) );
			$this->assertArrayNotHasKey( 'sse_error_logs', $GLOBALS['sse_test']['options'] );
			$this->assertSame( '', esse_get_export_cleanup_directory() );
			$this->assertStringContainsString( 'Skipped an export base directory', $GLOBALS['sse_test']['options']['sse_error_logs'][0]['message'] );
		}
	}

	public function test_a_base_that_others_can_write_to_is_not_trusted(): void {
		$name = basename( $this->directory );
		chmod( $this->base, 0755 );
		WP_Filesystem_Direct::$modes[ $this->base ] = 0755;
		$this->assertTrue( esse_is_trusted_export_base( $this->base ), 'Exports in a base that others can only read are still deleted.' );

		chmod( $this->base, 0770 );
		WP_Filesystem_Direct::$modes[ $this->base ] = 0770;

		$this->assertFalse( esse_is_trusted_export_base( $this->base ) );
		$this->assertSame( 'export_dir_unsafe', esse_validate_export_file_path( self::ARCHIVE, $name )->get_error_code() );
		$this->assertSame( array(), esse_get_listable_export_archives() );

		// The next export makes the base private again.
		$this->assertTrue( esse_prepare_export_base_directory( $this->base ) );
		$this->assertTrue( esse_is_trusted_export_base( $this->base ) );
	}

	public function test_an_archive_of_another_user_in_an_own_base_is_not_offered(): void {
		if ( ! $this->is_root() ) {
			// Only root can give a file away.
			$this->assertCount( 1, esse_get_listable_export_archives() );

			return;
		}

		foreach ( array( $this->archive(), $this->directory ) as $planted ) {
			chown( $planted, self::OTHER_USER );
			$this->assertSame( array(), esse_get_listable_export_archives() );
			$this->assertSame( 'export_dir_unsafe', esse_validate_export_file_path( self::ARCHIVE, basename( $this->directory ) )->get_error_code() );
			chown( $planted, 0 );
		}
		$this->assertCount( 1, esse_get_listable_export_archives() );
	}

	public function test_a_missing_base_is_skipped_without_a_record(): void {
		$GLOBALS['sse_test']['temp_dir'] = $this->make_temporary_directory() . '/';

		$this->assertSame( '', esse_get_export_cleanup_directory() );
		$this->assertArrayNotHasKey( 'sse_error_logs', $GLOBALS['sse_test']['options'] );
	}

	public function test_the_owner_of_a_link_is_read_and_not_that_of_its_target(): void {
		if ( 'Windows' === PHP_OS_FAMILY ) {
			$this->assertTrue( esse_is_owned_by_current_process( $this->base ) );

			return;
		}

		// The file system root belongs to root; as root, a directory given away stands in for it.
		$target = '/';
		if ( $this->is_root() ) {
			$target = $this->make_temporary_directory();
			chown( $target, self::OTHER_USER );
		}

		$link = $this->make_temporary_directory() . '/link';
		symlink( $target, $link );

		$this->assertFalse( esse_is_owned_by_current_process( $target ) );
		$this->assertTrue( esse_is_owned_by_current_process( $link ), 'This process created the link.' );
		$this->assertFalse( esse_is_trusted_export_base( $link ) );
	}

	public function test_archives_in_a_replaced_base_are_not_listed(): void {
		$this->assertSame( array( self::ARCHIVE ), array_column( esse_get_listable_export_archives(), 'filename' ) );

		if ( $this->replace_base() ) {
			$this->assertSame( array(), esse_get_listable_export_archives() );
		}
	}

	public function test_an_archive_in_a_replaced_base_is_neither_served_nor_deleted(): void {
		$name = basename( $this->directory );
		$this->assertSame( self::ARCHIVE, esse_validate_export_file_path( self::ARCHIVE, $name )['filename'] );

		if ( ! $this->replace_base() ) {
			return;
		}

		$this->assertSame( 'export_dir_unsafe', esse_validate_export_file_path( self::ARCHIVE, $name )->get_error_code() );
		$this->assertSame( 'export_dir_unsafe', esse_validate_export_file_for_download( self::ARCHIVE, $name )->get_error_code() );
		$this->assertFalse( esse_safely_delete_file( $this->archive() ) );
		esse_delete_export_file_handler( $this->archive() );
		$this->assertFileExists( $this->archive() );
	}

	public function test_cleanup_leaves_a_replaced_base_alone(): void {
		if ( ! $this->replace_base() ) {
			return;
		}

		$this->assertSame( 0, esse_cleanup_stale_export_directories() );
		esse_bulk_cleanup_exports_handler();
		$this->assertFalse( esse_delete_directory_tree( $this->directory ) );
		$this->assertFalse( esse_delete_directory_tree( $this->directory, $this->base ) );
		$this->assertTrue( esse_delete_directory_tree( $this->directory . '-missing' ), 'Something absent counts as deleted.' );
		$this->assertFileExists( $this->archive() );
	}

	public function test_recovery_of_an_interrupted_export_leaves_a_replaced_base_alone(): void {
		if ( ! $this->replace_base() ) {
			return;
		}

		$this->assertFalse( esse_cleanup_expired_lease_directory( array( 'export_dir_name' => basename( $this->directory ) ) ) );
		$this->assertFileExists( $this->archive() );
	}

	public function test_deactivation_and_uninstall_leave_a_replaced_base_alone(): void {
		if ( ! $this->replace_base() ) {
			return;
		}

		esse_uninstall_plugin();
		$this->assertFileExists( $this->archive() );

		// With only the protection files left, an own base would be removed.
		unlink( $this->archive() ); // nosemgrep: php.lang.security.unlink-use.unlink-use -- a path the test created
		rmdir( $this->directory );
		file_put_contents( $this->base . '/index.php', '<?php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		$this->assertFalse( esse_remove_export_base_directory( $this->base ) );
		esse_uninstall_plugin();
		$this->assertFileExists( $this->base . '/index.php' );
	}
}
