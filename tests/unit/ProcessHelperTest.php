<?php
/**
 * Tests for the portable parts of the WP-CLI runner: finding and validating the executable path,
 * the child environment, and the output that reaches the log.
 *
 * ProcessRunTest covers starting, supervising, and stopping the process.
 *
 * @package EngineScript_Site_Exporter
 */

/**
 * Covers the helpers in includes/process.php that do not start a process.
 */
final class ProcessHelperTest extends SseTestCase {

	private const OTHER_USER = 65534;

	/**
	 * Use the real-filesystem double.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['wp_filesystem'] = new WP_Filesystem_Direct();
	}

	public function test_configured_path_comes_from_the_filter_trimmed(): void {
		$this->assertSame( '', esse_get_configured_wp_cli_path() );

		add_filter( 'sse_wp_cli_path', static fn (): string => '  /opt/wp-cli/wp  ' );
		$this->assertSame( '/opt/wp-cli/wp', esse_get_configured_wp_cli_path() );
	}

	public function test_database_export_command_does_not_lock_the_tables(): void {
		$expected = [
			'/usr/local/bin/wp',
			'db',
			'export',
			'/private/dump.sql',
			'--path=' . ABSPATH,
			'--skip-packages',
			'--single-transaction',
			'--quick',
			'--loose-set-gtid-purged=OFF',
		];
		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			$expected[] = '--allow-root';
		}

		$this->assertSame( $expected, esse_get_database_export_command( '/usr/local/bin/wp', '/private/dump.sql' ) );
	}

	public function test_executable_path_must_be_absolute_and_present(): void {
		$this->assertSame( 'wp_cli_invalid_path', esse_validate_wp_cli_executable_path( '' )->get_error_code() );
		$this->assertSame( 'wp_cli_invalid_path', esse_validate_wp_cli_executable_path( 'bin/wp' )->get_error_code() );
		$this->assertSame( 'wp_cli_not_executable', esse_validate_wp_cli_executable_path( '/no/such/wp-cli-' . bin2hex( random_bytes( 4 ) ) )->get_error_code() );
	}

	public function test_only_root_and_the_php_user_may_own_an_executable(): void {
		$this->assertTrue( esse_is_trusted_executable_owner( 0 ) );
		$this->assertFalse( esse_is_trusted_executable_owner( self::OTHER_USER ) );

		if ( function_exists( 'posix_geteuid' ) ) {
			$this->assertTrue( esse_is_trusted_executable_owner( posix_geteuid() ) );
		}
	}

	public function test_read_only_executable_or_directory_of_another_user_is_refused(): void {
		$file = $this->make_temporary_directory() . '/wp';
		file_put_contents( $file, '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		chmod( $file, 0555 );
		$this->assertTrue( esse_wp_cli_has_safe_owner( $file ), 'Read-only and owned by the user PHP runs as.' );

		// Only root can give a file to another user.
		if ( 'Windows' === PHP_OS_FAMILY || 0 !== posix_geteuid() ) {
			chmod( $file, 0644 ); // Windows cannot delete a read-only file.
			return;
		}

		chown( $file, self::OTHER_USER );
		$this->assertFalse( esse_wp_cli_has_safe_owner( $file ) );

		// Outside the temporary directory, which is refused for being open to every user.
		$directory = '/run/sse-unit-' . bin2hex( random_bytes( 7 ) );
		mkdir( $directory, 0555 );
		$as_root = esse_wp_cli_has_safe_parent_directories( $directory . '/wp' );
		chown( $directory, self::OTHER_USER );
		clearstatcache();
		$as_other = esse_wp_cli_has_safe_parent_directories( $directory . '/wp' );
		rmdir( $directory );

		$this->assertTrue( $as_root );
		$this->assertFalse( $as_other );
	}

	public function test_link_in_a_directory_others_can_write_to_is_refused(): void {
		// Windows has no trusted system executable to link to.
		if ( '/' !== DIRECTORY_SEPARATOR ) {
			$this->assertSame( 'wp_cli_not_executable', esse_validate_wp_cli_executable_path( '/usr/bin/env' )->get_error_code() );
			return;
		}

		$link = $this->make_temporary_directory() . '/wp';
		symlink( '/usr/bin/env', $link );

		$this->assertSame( realpath( '/usr/bin/env' ), esse_validate_wp_cli_executable_path( '/usr/bin/env' ) );
		$this->assertSame( 'wp_cli_unsafe_parent', esse_validate_wp_cli_executable_path( $link )->get_error_code() );
	}

	public function test_configured_path_is_validated_when_no_trusted_location_holds_wp_cli(): void {
		if ( is_file( '/usr/local/bin/wp' ) || is_file( '/usr/bin/wp' ) ) {
			// A trusted location holds WP-CLI on this machine: it is used, or refused with a reason.
			$result = esse_get_safe_wp_cli_path();
			$this->assertTrue( is_string( $result ) || in_array( $result->get_error_code(), array( 'wp_cli_unsafe_mode', 'wp_cli_unsafe_owner', 'wp_cli_unsafe_parent' ), true ) );

			return;
		}

		$this->assertSame( 'wp_cli_not_found', esse_get_safe_wp_cli_path()->get_error_code() );

		add_filter( 'sse_wp_cli_path', static fn (): string => 'relative/wp' );
		$this->assertSame( 'wp_cli_invalid_path', esse_get_safe_wp_cli_path()->get_error_code() );
	}

	public function test_child_environment_keeps_the_parent_variables_and_isolates_wp_cli_config(): void {
		putenv( 'SSE_TEST_ENVIRONMENT_VALUE=kept' );

		$environment = esse_get_wp_cli_process_environment( '/private/export' );

		putenv( 'SSE_TEST_ENVIRONMENT_VALUE' );
		$this->assertSame( 'kept', $environment['SSE_TEST_ENVIRONMENT_VALUE'] );
		$this->assertSame( '/private/export/wp-cli-no-config.yml', $environment['WP_CLI_CONFIG_PATH'] );
	}

	public function test_command_search_path_falls_back_to_system_directories_that_pass_the_checks(): void {
		// Windows has none of these directories. An empty path means that nothing is started.
		$expected = [];
		foreach ( '/' === DIRECTORY_SEPARATOR ? [ '/usr/bin', '/bin', '/usr/local/bin' ] : [] as $directory ) {
			$resolved = (string) realpath( $directory );
			if ( '' !== $resolved && esse_wp_cli_has_safe_parent_directories( $resolved . '/command' ) ) {
				$expected[] = $resolved;
			}
		}
		$fallback = implode( PATH_SEPARATOR, array_unique( $expected ) );
		$missing  = '/sse-missing-directory/bin';

		$this->assertSame( '/' === DIRECTORY_SEPARATOR, in_array( realpath( '/usr/bin' ), $expected, true ) );
		$this->assertSame( $fallback, esse_get_trusted_command_search_path( '' ) );
		$this->assertSame( $fallback, esse_get_trusted_command_search_path( implode( PATH_SEPARATOR, [ '.', 'usr/bin', $missing ] ) ) );
	}

	public function test_a_system_directory_others_can_write_to_is_not_a_fallback(): void {
		// The mode is set in the stand-in for the filesystem; the directory itself is not changed.
		WP_Filesystem_Direct::$modes = [
			'/usr/local/bin' => 0775,
			'/usr/bin'       => 0755,
		];
		$this->assertStringNotContainsString( '/usr/local/bin', esse_get_trusted_command_search_path( '' ) );

		WP_Filesystem_Direct::$modes['/usr'] = 0777;
		$this->assertStringNotContainsString( '/usr', esse_get_trusted_command_search_path( '' ) );
	}

	public function test_child_search_path_leaves_out_directories_others_can_write_to(): void {
		// Windows has no POSIX ownership, so no directory passes there.
		if ( '/' !== DIRECTORY_SEPARATOR ) {
			$this->assertSame( esse_get_trusted_command_search_path( '' ), esse_get_wp_cli_process_environment( '/private/export' )['PATH'] );
			return;
		}

		// The shared temporary directory above it is open to every user. The link leads to a trusted directory.
		$writable = $this->make_temporary_directory();
		$link     = $writable . '/link';
		symlink( '/usr/bin', $link );

		$previous = getenv( 'PATH' );
		putenv( 'PATH=' . implode( ':', [ $writable, '', 'bin', $link, '/usr/sbin', '/usr/bin' ] ) );
		$environment = esse_get_wp_cli_process_environment( '/private/export' );
		putenv( false === $previous ? 'PATH' : 'PATH=' . $previous );

		$expected = array_unique( [ realpath( '/usr/bin' ), realpath( '/usr/sbin' ) ] );
		$this->assertSame( implode( ':', $expected ), $environment['PATH'] );
	}

	public function test_output_reaching_the_log_has_paths_removed_and_at_most_five_lines(): void {
		$output = "Error: could not open /var/www/html/wp-config.php\n  second   line\nC:\\sites\\x.sql failed\n4\n5\n6";

		$this->assertSame(
			'Error: could not open [path] | second line | [path] failed | 4 | 5',
			esse_sanitize_wp_cli_output( $output )
		);
	}

	public function test_absolute_paths_start_with_a_slash(): void {
		$this->assertTrue( esse_is_absolute_path( '/usr/bin/wp' ) );
		$this->assertFalse( esse_is_absolute_path( 'usr/bin/wp' ) );
	}
}
