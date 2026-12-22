<?php
/**
 * Tests that start a child process the way the database export starts WP-CLI.
 *
 * A shell command stands in for WP-CLI. Windows cannot start one safely, so there each test checks
 * that the plugin refuses to.
 *
 * @package EngineScript_Site_Exporter
 */

/**
 * Covers esse_open_wp_cli_process(), esse_run_wp_cli_process(), and the supervisor they start.
 */
final class ProcessRunTest extends SseTestCase {

	private const OWNER = '6f1c3a0e-8b2d-4c5e-9f1a-2b3c4d5e6f70';

	/**
	 * Path the stand-in's database file would have.
	 *
	 * @var string
	 */
	private string $output_path;

	/**
	 * Prepare an export directory, a live lease, and the resource budget.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->output_path        = $this->make_temporary_directory() . '/dump.sql';
		$GLOBALS['wp_filesystem'] = new WP_Filesystem_Direct();
		$GLOBALS['wpdb']          = new wpdb();
		$now                      = time();
		$lease                    = [
			'owner'           => self::OWNER,
			'started_at'      => $now,
			'heartbeat_at'    => $now,
			'expires_at'      => $now + 3600,
			'export_dir_name' => esse_generate_private_export_directory_name(),
		];
		$GLOBALS['wpdb']->exec( 'INSERT INTO wp_options (option_name, option_value) VALUES (?, ?)', [ 'sse_export_lease', serialize( $lease ) ] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Test fixture.
		esse_set_current_export_lease( $lease );
		esse_initialize_export_resource_budget( 0 );
	}

	/**
	 * Clear the lease.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		esse_clear_current_export_lease();
		parent::tearDown();
	}

	/**
	 * Run a shell script in place of WP-CLI.
	 *
	 * @param string $script    Script.
	 * @param string ...$values Positional parameters of the script.
	 * @return array{exit_code:int,output:string,timed_out:bool}|WP_Error Process result.
	 */
	private function run_script( string $script, string ...$values ): array|WP_Error {
		$shell    = (string) realpath( '/bin/sh' );
		$identity = '' === $shell ? [ 'dev' => 0, 'ino' => 0 ] : esse_get_executable_identity( $shell );

		return esse_run_wp_cli_process( [ $shell, '-c', $script, 'stand-in', ...$values ], $identity, $this->output_path );
	}

	/**
	 * Whether this system can start a supervised process; if not, check that it is refused.
	 *
	 * @return bool
	 */
	private function can_start_processes(): bool {
		if ( '/' === DIRECTORY_SEPARATOR ) {
			return true;
		}

		$this->assertSame( 'proc_open_disabled', $this->run_script( ':' )->get_error_code() );
		return false;
	}

	public function test_result_and_arguments_pass_through_the_supervisor(): void {
		if ( ! $this->can_start_processes() ) {
			return;
		}

		// A supervisor that leaves a process behind fails here, and does not run into the default limit.
		add_filter( 'sse_wp_cli_timeout', static fn (): int => 10 );

		// "cat" ends at once only when the command's own input is empty.
		$result = $this->run_script( 'cat; printf %s "$1"; printf %s "$2" >&2; exit 3', 'a "b"; $(id) *', '|error' );

		$this->assertSame(
			[
				'exit_code' => 3,
				'output'    => 'a "b"; $(id) *|error',
				'timed_out' => false,
			],
			$result
		);
	}

	public function test_timeout_stops_every_process_of_the_group(): void {
		if ( ! $this->can_start_processes() ) {
			return;
		}

		add_filter( 'sse_wp_cli_timeout', static fn (): int => 1 );
		add_filter( 'sse_wp_cli_termination_grace_milliseconds', static fn (): int => 200 );
		$result = $this->run_script( 'trap "" TERM; sleep 30 & echo $$; sleep 30; :' );

		$this->assertTrue( $result['timed_out'] );
		$this->assertGreaterThan( 0, (int) $result['output'] );
		$this->assertFalse( posix_kill( (int) $result['output'], 0 ) );
	}

	public function test_child_group_is_killed_when_the_stop_pipe_closes(): void {
		if ( ! $this->can_start_processes() ) {
			return;
		}

		// The system closes the pipe like this when the PHP worker is killed.
		$opened = esse_open_wp_cli_process( [ '/bin/sh', '-c', 'trap "" TERM; sleep 30 & sleep 30; :' ], '/private' );
		usleep( 200000 );
		$before = esse_get_wp_cli_process_status( $opened['process'], $opened['process_group_id'] );
		fclose( $opened['stop_pipe'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Process pipe.

		$deadline = microtime( true ) + 5;
		do {
			usleep( 10000 );
			$after = esse_get_wp_cli_process_status( $opened['process'], $opened['process_group_id'] );
		} while ( $after['running'] && microtime( true ) < $deadline );

		if ( $after['running'] ) {
			posix_kill( -$opened['process_group_id'], 9 );
		}
		esse_close_wp_cli_process_pipes( $opened['pipes'] );
		proc_close( $opened['process'] );

		$this->assertTrue( $before['running'] );
		$this->assertFalse( $after['running'] );
	}
}
