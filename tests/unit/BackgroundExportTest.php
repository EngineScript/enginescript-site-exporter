<?php
/**
 * Tests for the background export: the job record, starting the process, running the export in it,
 * and noticing one that was interrupted.
 *
 * The web request and the process it starts are two processes on a real site. Here one test process
 * plays each part in turn, and a shell command stands in for WP-CLI.
 *
 * @package EngineScript_Site_Exporter
 */

/**
 * Covers includes/background.php and the hand-over of the lease.
 */
final class BackgroundExportTest extends SseTestCase {

	private const OWNER = '6f1c3a0e-8b2d-4c5e-9f1a-2b3c4d5e6f70';

	private const ARCHIVE = 'example.com_enginescript_site_export_20260101_120000.zip';

	/**
	 * Export base directory of this test.
	 *
	 * @var string
	 */
	private string $base;

	/**
	 * Private directory of the prepared export.
	 *
	 * @var string
	 */
	private string $directory;

	/**
	 * Create the export base.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['sse_test']['temp_dir'] = $this->make_temporary_directory() . '/';
		$GLOBALS['wp_filesystem']        = new WP_Filesystem_Direct();
		$GLOBALS['wpdb']                 = new wpdb();
		$this->base                      = esse_get_export_directory_path();
		mkdir( $this->base, 0700 );
	}

	/**
	 * Clear the request state.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		esse_clear_current_export_lease();
		parent::tearDown();
	}

	/**
	 * Store what the export request leaves for the background process.
	 *
	 * @param int $age Seconds since the lease was last renewed.
	 * @return array<string, mixed> The lease.
	 */
	private function prepare_export( int $age = 0 ): array {
		$name            = esse_generate_private_export_directory_name();
		$this->directory = $this->base . '/' . $name;
		mkdir( $this->directory, 0700 );
		$lease = array(
			'owner'           => self::OWNER,
			'started_at'      => time() - $age,
			'heartbeat_at'    => time() - $age,
			'expires_at'      => time() + 1000,
			'export_dir_name' => $name,
		);
		$GLOBALS['wpdb']->exec( 'INSERT INTO wp_options (option_name, option_value) VALUES (?, ?)', array( 'sse_export_lease', serialize( $lease ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Test fixture.
		esse_create_export_job( self::OWNER, 104857600 );

		return $lease;
	}

	public function test_job_record_is_stored_and_changed_by_its_owner_only(): void {
		esse_create_export_job( self::OWNER, 500 );
		esse_update_export_job( '00000000-0000-4000-8000-000000000000', array( 'state' => 'failed' ) );
		esse_update_export_job( self::OWNER, array( 'step' => 'files' ) );

		$job = esse_get_export_job();
		$this->assertSame( array( 'starting', 'files', 500, 7 ), array( $job['state'], $job['step'], $job['max_file_size'], $job['user_id'] ) );
		$this->assertContains( 'options:sse_export_job', $GLOBALS['sse_test']['cache_deletes'], 'The web server and WP-CLI need not share a cache.' );
	}

	public function test_malformed_job_records_are_ignored(): void {
		esse_create_export_job( self::OWNER, 0 );
		$job = get_option( 'sse_export_job' );

		$changes = array(
			'owner'         => 'x',
			'state'         => 'unknown',
			'step'          => array(),
			'message'       => 1,
			'filename'      => null,
			'user_id'       => -1,
			'max_file_size' => 'many',
			'updated_at'    => null,
			'skipped'       => array(),
		);
		foreach ( $changes as $field => $value ) {
			$this->assertNull( esse_normalize_export_job( array_merge( $job, array( $field => $value ) ) ), $field );
		}
		$this->assertNull( esse_normalize_export_job( 'text' ) );
		$this->assertSame( $job, esse_normalize_export_job( $job ) );
	}

	public function test_claiming_the_lease_takes_it_from_the_request(): void {
		$lease   = $this->prepare_export();
		$claimed = esse_claim_export_lease( $lease );

		$this->assertGreaterThan( $lease['heartbeat_at'], $claimed['heartbeat_at'] );
		$this->assertFalse( esse_release_export_lease( $lease ), 'The request can no longer release it.' );
		$this->assertSame( $claimed, esse_get_stored_export_lease() );
		$this->assertInstanceOf( WP_Error::class, esse_claim_export_lease( $lease ), 'It can be claimed once.' );
	}

	public function test_an_export_counts_as_running_while_its_process_holds_the_lock(): void {
		$lease = $this->prepare_export( 900 );
		$lock  = esse_lock_export_worker_file( $this->directory );
		esse_update_export_job(
			self::OWNER,
			array(
				'state' => 'running',
				'step'  => 'database',
			)
		);

		$this->assertFalse( esse_is_export_interrupted( $lease ) );
		$this->assertSame( 'database', esse_get_running_export()['step'] );
		$this->assertNull( esse_lock_export_worker_file( $this->directory ), 'A second process cannot run the same export.' );

		fclose( $lock );
		$this->assertTrue( esse_is_export_interrupted( $lease ) );
	}

	public function test_the_page_says_what_an_export_contains_while_one_runs(): void {
		$this->prepare_export();

		$html = $this->capture( 'esse_exporter_page_html' );

		$this->assertStringContainsString( 'data-sse-status-url', $html );
		$this->assertStringNotContainsString( 'sse-export-form', $html );
		$this->assertSame( 1, substr_count( $html, 'Security Notice:' ), 'Exports made earlier can still be downloaded.' );
	}

	public function test_an_interrupted_export_is_cleaned_up_and_reported(): void {
		$this->prepare_export();
		fclose( esse_lock_export_worker_file( $this->directory ) );
		esse_update_export_job( self::OWNER, array( 'state' => 'running' ) );
		file_put_contents( $this->directory . '/worker.log', "Notice\nPHP Fatal error: Allowed memory size exhausted in /var/www/x.php\n" );

		$this->assertNull( esse_get_running_export() );
		$this->assertDirectoryDoesNotExist( $this->directory );
		$this->assertNull( esse_get_stored_export_lease() );
		$this->assertSame( 'failed', esse_get_export_job()['state'] );
		$this->assertStringContainsString( 'Allowed memory size exhausted', serialize( get_option( 'sse_error_logs' ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Searching the stored log.

		$html = $this->capture( 'esse_render_export_result_notice' );
		$this->assertStringContainsString( 'The export was interrupted', $html );
		$this->assertSame( '', $this->capture( 'esse_render_export_result_notice' ), 'The result is shown once.' );
	}

	public function test_an_export_without_a_process_gets_time_to_start(): void {
		$this->prepare_export( ESSE_EXPORT_START_TIMEOUT_SECONDS );
		$this->assertNotNull( esse_get_running_export() );

		$GLOBALS['wpdb']->exec( 'DELETE FROM wp_options' );
		$this->prepare_export( 2 * ESSE_EXPORT_START_TIMEOUT_SECONDS + 1 );
		$this->assertNull( esse_get_running_export() );
	}

	public function test_a_lock_file_that_is_not_locked_yet_does_not_cancel_the_start(): void {
		// The process has just created the file, and the page asks for the state before it is locked.
		$this->prepare_export();
		file_put_contents( $this->directory . '/worker.lock', '' );

		$this->assertNotNull( esse_get_running_export() );
		$this->assertNotNull( esse_get_stored_export_lease() );
		$this->assertDirectoryExists( $this->directory );
	}

	public function test_the_result_is_shown_to_the_user_who_started_the_export(): void {
		esse_create_export_job( self::OWNER, 0 );
		$this->assertSame( '', $this->capture( 'esse_render_export_result_notice' ), 'There is no result yet.' );

		esse_update_export_job(
			self::OWNER,
			array(
				'state'    => 'finished',
				'filename' => self::ARCHIVE,
			)
		);
		$GLOBALS['sse_test']['user_id'] = 8;
		$this->assertSame( '', $this->capture( 'esse_render_export_result_notice' ) );
		$GLOBALS['sse_test']['user_id'] = 7;
		$this->assertStringContainsString( self::ARCHIVE, $this->capture( 'esse_render_export_result_notice' ) );
	}

	public function test_status_requests_need_the_nonce_and_the_capability(): void {
		$this->assertSame( '{"success":true,"data":{"running":false,"message":""}}', $this->expect_die( 'esse_handle_export_status' )->getMessage() );

		$GLOBALS['sse_test']['valid_nonce'] = false;
		$this->assertSame( 403, $this->expect_die( 'esse_handle_export_status' )->status );

		$GLOBALS['sse_test']['valid_nonce']  = true;
		$GLOBALS['sse_test']['capabilities'] = array();
		$this->assertSame( 403, $this->expect_die( 'esse_handle_export_status' )->status );
	}

	public function test_only_a_prepared_export_is_run(): void {
		$this->assertSame( 'export_job_missing', esse_run_background_export( self::OWNER )->get_error_code() );

		$this->prepare_export();
		$this->assertSame( 'export_job_missing', esse_run_background_export( '00000000-0000-4000-8000-000000000000' )->get_error_code() );

		$lock = esse_lock_export_worker_file( $this->directory );
		$this->assertSame( 'export_worker_locked', esse_run_background_export( self::OWNER )->get_error_code() );
		fclose( $lock );

		esse_update_export_job( self::OWNER, array( 'state' => 'running' ) );
		$this->assertSame( 'export_job_missing', esse_run_background_export( self::OWNER )->get_error_code(), 'A running export is not run again.' );
	}

	public function test_a_missing_private_directory_is_reported_to_the_request(): void {
		$this->prepare_export();
		rmdir( $this->directory );

		$this->assertSame( 'export_directory_missing', esse_run_background_export( self::OWNER )->get_error_code() );
		$this->assertSame( 'starting', esse_get_export_job()['state'] );
	}

	public function test_a_failed_export_leaves_only_its_result(): void {
		$this->prepare_export();
		$GLOBALS['sse_test']['user_id'] = 0;
		add_filter( 'sse_wp_cli_path', static fn (): string => 'not/absolute' );
		add_filter( 'sse_max_export_seconds', static fn (): int => 60 );

		$this->assertTrue( esse_run_background_export( self::OWNER ) );

		$job = esse_get_export_job();
		$this->assertSame( 'failed', $job['state'] );
		$this->assertNotSame( '', $job['message'] );
		$this->assertSame( array( 7, 7 ), array( get_current_user_id(), $GLOBALS['sse_test']['locale_user'] ), 'The export runs for the user who started it.' );
		if ( '/' === DIRECTORY_SEPARATOR ) {
			// Windows cannot delete the lock file while it is open; the plugin does not run there.
			$this->assertDirectoryDoesNotExist( $this->directory );
		}
		$this->assertNull( esse_get_stored_export_lease() );
		$this->assertNull( esse_get_current_export_lease() );
		$this->assertNull( esse_get_export_resource_budget() );
	}

	public function test_an_export_that_cannot_start_releases_the_lease(): void {
		// Fails with and without WP-CLI on this computer: the export base is not a directory.
		rmdir( $this->base );
		file_put_contents( $this->base, '' );

		$this->assertInstanceOf( WP_Error::class, esse_start_background_export( 0 ) );
		$this->assertNull( esse_get_stored_export_lease() );
		$this->assertSame( 'failed', esse_get_export_job()['state'] );
		$this->assertSame( '', $this->capture( 'esse_render_export_result_notice' ), 'The request reports this error itself.' );
	}

	public function test_command_names_the_export_and_the_site(): void {
		$command = esse_get_export_worker_command( '/usr/bin/wp', self::OWNER );

		$this->assertSame( array( '/usr/bin/wp', 'esse-run-export', self::OWNER, '--path=' . ABSPATH ), array_slice( $command, 0, 4 ) );
		$this->assertContains( '--url=' . home_url( '/' ), $command );
		$this->assertContains( '--skip-packages', $command );
	}

	public function test_output_of_a_command_that_ends_is_reported_without_paths(): void {
		$this->prepare_export();
		$result = esse_start_export_worker( array( '/bin/sh', '-c', 'echo hint; echo "Error: broken in /secret/file.php" >&2; echo hint' ), self::OWNER, $this->directory );

		if ( '/' !== DIRECTORY_SEPARATOR ) {
			$this->assertSame( 'export_worker_unavailable', $result->get_error_code() );
			return;
		}

		$this->assertSame( 'The background export could not be started. WP-CLI reported: Error: broken in [path]', $result->get_error_message() );
	}

	public function test_a_process_that_hangs_at_its_start_is_stopped(): void {
		if ( '/' !== DIRECTORY_SEPARATOR ) {
			// Windows has no process groups, and no process is started there.
			$this->assertInstanceOf( WP_Error::class, esse_get_export_worker_launcher() );
			return;
		}

		$work   = $this->make_temporary_directory();
		$report = $work . '/report.json';
		$pipes  = array();

		// The command is this PHP and a script of the suite; nothing in it comes from outside the test.
		// nosemgrep: php.lang.security.exec-use.exec-use, php_exec_rule-exec-use
		$process = proc_open( array( PHP_BINARY, dirname( __DIR__ ) . '/hanging-start.php', $work, $report ), array( 2 => array( 'pipe', 'w' ) ), $pipes );
		$this->assertIsResource( $process );
		$errors = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[2] );
		$this->assertSame( 0, proc_close( $process ), $errors );

		$result = json_decode( (string) file_get_contents( $report ), true );
		$this->assertSame( 'export_worker_failed', $result['error'] );
		$this->assertTrue( $result['running_after_timeout'], 'The stand-in and its child were still running.' );
		$this->assertFalse( $result['running_after_stop'] );
	}

	public function test_a_process_that_has_ended_is_not_signaled(): void {
		$process_group_id = 0;
		$this->prepare_export();
		esse_start_export_worker( array( '/bin/sh', '-c', 'exit 1' ), self::OWNER, $this->directory, $process_group_id );

		$this->assertSame( 0, $process_group_id );
		esse_stop_export_worker( $process_group_id );
	}

	public function test_the_process_runs_in_its_own_session_without_open_files_of_the_request(): void {
		if ( '/' !== DIRECTORY_SEPARATOR ) {
			$this->assertInstanceOf( WP_Error::class, esse_get_export_worker_launcher() );
			return;
		}

		$this->prepare_export();
		$inherited = fopen( $this->directory . '/inherited', 'w' );
		$script    = 'ps -o sid= -p $$ > "$1/sid"; ls -l /proc/$$/fd > "$1/fds"';
		esse_start_export_worker( array( '/bin/sh', '-c', $script, 'stand-in', $this->directory ), self::OWNER, $this->directory );
		fclose( $inherited );

		$session = (int) file_get_contents( $this->directory . '/sid' );
		$this->assertGreaterThan( 0, $session );
		$this->assertNotSame( posix_getsid( 0 ), $session );
		$this->assertStringNotContainsString( '/inherited', (string) file_get_contents( $this->directory . '/fds' ) );
	}
}
