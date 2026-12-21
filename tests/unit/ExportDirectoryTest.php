<?php
/**
 * Tests for the private export base directory and its owner check.
 *
 * @package EngineScript_Site_Exporter
 */

/**
 * Covers esse_prepare_export_base_directory() and esse_is_owned_by_current_process().
 */
final class ExportDirectoryTest extends SseTestCase {

	/**
	 * Use the real filesystem.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['wp_filesystem'] = new WP_Filesystem_Direct();
	}

	/**
	 * A new base directory is created, owned by this process, and private.
	 *
	 * @return void
	 */
	public function test_a_new_base_directory_is_created_and_accepted(): void {
		$base = $this->make_temporary_directory() . '/base';

		$this->assertTrue( esse_prepare_export_base_directory( $base ) );
		$this->assertDirectoryExists( $base );
		$this->assertTrue( esse_is_owned_by_current_process( $base ) );
		$this->assertTrue( esse_has_private_mode( $base ) );
	}

	/**
	 * A path that does not exist has no owner to compare, so it is not owned.
	 *
	 * @return void
	 */
	public function test_a_missing_path_is_not_owned(): void {
		$missing = $this->make_temporary_directory() . '/missing';

		if ( ! function_exists( 'posix_geteuid' ) ) {
			$this->assertTrue( esse_is_owned_by_current_process( $missing ), 'Without posix the owner cannot be compared, so the check passes.' );

			return;
		}

		$this->assertFalse( esse_is_owned_by_current_process( $missing ) );
	}

	/**
	 * A base directory that another user owns is refused, and its mode is left as it was.
	 *
	 * The file system root stands in for a directory that another local user created in the
	 * shared temporary directory: it is owned by root. As root, or without posix, no directory
	 * of another user is at hand, and the root directory must not be changed, so only the
	 * owner check is run there.
	 *
	 * @return void
	 */
	public function test_a_base_directory_of_another_user_is_refused_before_its_mode_changes(): void {
		if ( ! function_exists( 'posix_geteuid' ) || 0 === posix_geteuid() ) {
			$this->assertTrue( esse_is_owned_by_current_process( $this->make_temporary_directory() ) );

			return;
		}

		$this->assertNotSame( posix_geteuid(), fileowner( '/' ) );
		$mode_before = fileperms( '/' );

		$result = esse_prepare_export_base_directory( '/' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'export_dir_foreign_owner', $result->get_error_code() );
		clearstatcache( true, '/' );
		$this->assertSame( $mode_before, fileperms( '/' ) );
	}
}
