<?php
/**
 * Tests for downloading and deleting an export: the request checks, the rate limit, path and
 * identity validation, opening and streaming the exact file, and deletion.
 *
 * esse_serve_file_download() clears every output buffer, PHPUnit's too, and ends the PHP process,
 * so a whole download runs in its own process (tests/download-request.php).
 *
 * @package EngineScript_Site_Exporter
 */

/**
 * Covers includes/download.php up to the exit that ends a download.
 */
final class DownloadTest extends SseTestCase {

	private const ARCHIVE = 'example.com_enginescript_site_export_20260101_120000.zip';

	/**
	 * Export base directory.
	 *
	 * @var string
	 */
	private string $base;

	/**
	 * Private export directory name holding the archive.
	 *
	 * @var string
	 */
	private string $directory_name;

	/**
	 * Create an export base with one private directory and one archive.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['sse_test']['temp_dir'] = $this->make_temporary_directory() . '/';
		$GLOBALS['wp_filesystem']        = new WP_Filesystem_Direct();
		$this->base                      = esse_get_export_directory_path();
		$this->directory_name            = esse_generate_private_export_directory_name();
		mkdir( $this->base . '/' . $this->directory_name, 0700, true );
		file_put_contents( $this->archive_path(), str_repeat( 'z', 64 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		$_GET = array();
	}

	/**
	 * Clear the request.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		$_GET = array();
		unset( $_SERVER['REQUEST_METHOD'], $_SERVER['HTTP_RANGE'], $_SERVER['HTTP_IF_RANGE'], $_SERVER['HTTP_IF_MATCH'] );
		parent::tearDown();
	}

	/**
	 * Path of the test archive.
	 *
	 * @return string Path.
	 */
	private function archive_path(): string {
		return $this->base . '/' . $this->directory_name . '/' . self::ARCHIVE;
	}

	/**
	 * Return the stored activity and error log, serialized, for a substring search.
	 *
	 * @return string Log.
	 */
	private function stored_log(): string {
		return serialize( $GLOBALS['sse_test']['options'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Searching the stored log.
	}

	public function test_download_request_needs_both_names(): void {
		$_GET = array( 'file' => self::ARCHIVE );

		$this->assertSame( 400, $this->expect_die( 'esse_handle_secure_download' )->status );
	}

	public function test_download_request_needs_a_valid_nonce_and_the_capability(): void {
		$_GET = array(
			'file'       => self::ARCHIVE,
			'export_dir' => $this->directory_name,
		);

		$GLOBALS['sse_test']['valid_nonce'] = false;
		$this->assertSame( 403, $this->expect_die( 'esse_handle_secure_download' )->status );

		$GLOBALS['sse_test']['valid_nonce']  = true;
		$GLOBALS['sse_test']['capabilities'] = array();
		$refusal                             = $this->expect_die( 'esse_handle_secure_download' );
		$this->assertSame( 403, $refusal->status );
		$this->assertSame( 'You do not have permission to download export files.', $refusal->getMessage() );
	}

	public function test_download_of_an_unknown_file_is_refused_and_recorded(): void {
		$_GET = array(
			'file'       => 'example.com_enginescript_site_export_20250101_120000.zip',
			'export_dir' => $this->directory_name,
		);

		$this->assertSame( 404, $this->expect_die( 'esse_handle_secure_download' )->status );
		$this->assertStringContainsString( 'Export download refused:', $this->stored_log() );
	}

	public function test_download_within_a_minute_of_the_last_one_is_refused(): void {
		$_GET = array(
			'file'       => self::ARCHIVE,
			'export_dir' => $this->directory_name,
		);
		esse_start_download_rate_limit();

		$this->assertFalse( esse_check_download_rate_limit() );
		$this->assertSame( 429, $this->expect_die( 'esse_handle_secure_download' )->status );
	}

	public function test_rate_limit_allows_a_download_after_a_minute(): void {
		$this->assertTrue( esse_check_download_rate_limit() );

		set_transient( 'sse_download_rate_limit_7', time() - 61, 60 );
		$this->assertTrue( esse_check_download_rate_limit() );
	}

	public function test_validated_archive_opens_with_its_identity_checked(): void {
		$file = esse_validate_export_file_for_download( self::ARCHIVE, $this->directory_name );

		$opened = esse_open_validated_export_download( $file );

		$this->assertIsResource( $opened['handle'] );
		$this->assertSame( self::ARCHIVE, $opened['filename'] );
		$this->assertSame( 64, $opened['filesize'] );
		fclose( $opened['handle'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Test cleanup.
	}

	public function test_an_archive_that_changed_after_validation_is_not_opened(): void {
		$file = esse_validate_export_file_for_download( self::ARCHIVE, $this->directory_name );

		$this->assertSame( 'download_identity_changed', esse_open_validated_export_download( array_merge( $file, array( 'filesize' => 1 ) ) )->get_error_code() );

		// nosemgrep: php.lang.security.unlink-use.unlink-use -- a path the test created, or the test double's own argument
		unlink( $this->archive_path() );
		$this->assertSame( 'invalid_download_path', esse_open_validated_export_download( $file )->get_error_code() );
	}

	public function test_output_security_refuses_other_types_and_paths_outside_the_base(): void {
		$this->assertSame( 'invalid_download_type', esse_validate_file_output_security( $this->base . '/script.php' )->get_error_code() );

		$outside = $this->make_temporary_directory() . '/' . self::ARCHIVE;
		file_put_contents( $outside, 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		$this->assertSame( 'invalid_download_path', esse_validate_file_output_security( $outside )->get_error_code() );

		$this->assertSame( wp_normalize_path( (string) realpath( $this->archive_path() ) ), esse_validate_file_output_security( $this->archive_path() ) );
	}

	public function test_identity_comparison_needs_device_inode_and_size_to_match(): void {
		$identity = array(
			'filesize' => 10,
			'device'   => 1,
			'inode'    => 2,
		);

		$this->assertTrue( esse_download_file_identity_matches( $identity, $identity ) );
		$this->assertFalse( esse_download_file_identity_matches( $identity, array_merge( $identity, array( 'inode' => 3 ) ) ) );
	}

	public function test_download_headers_describe_the_file_and_the_part(): void {
		$range   = array(
			'start'      => 0,
			'length'     => 10,
			'is_partial' => false,
		);
		$headers = esse_get_download_headers( 'a"b.zip', 10, $range, '"tag"' );

		$this->assertContains( 'Content-Type: application/zip', $headers );
		$this->assertContains( 'Content-Disposition: attachment; filename="ab.zip"; filename*=UTF-8\'\'a%22b.zip', $headers );
		$this->assertContains( 'Content-Length: 10', $headers );
		$this->assertContains( 'Accept-Ranges: bytes', $headers );
		$this->assertContains( 'ETag: "tag"', $headers );
		$this->assertStringNotContainsString( 'Content-Range', implode( "\n", $headers ) );

		$range = array(
			'start'      => 4,
			'length'     => 6,
			'is_partial' => true,
		);
		$part  = esse_get_download_headers( 'notes.txt', 10, $range, '"tag"' );
		$this->assertContains( 'Content-Type: application/octet-stream', $part );
		$this->assertContains( 'Content-Length: 6', $part );
		$this->assertContains( 'Content-Range: bytes 4-9/10', $part );
	}

	/**
	 * Set the headers of a download request; {tag} stands for the archive's entity tag.
	 *
	 * @param array<string, string> $headers Keys of $_SERVER and their values.
	 * @return array<string, mixed>|WP_Error What esse_get_requested_download_range() makes of them.
	 */
	private function request_range( array $headers ): array|WP_Error {
		$file = esse_validate_export_file_for_download( self::ARCHIVE, $this->directory_name );
		unset( $_SERVER['HTTP_RANGE'], $_SERVER['HTTP_IF_RANGE'], $_SERVER['HTTP_IF_MATCH'] );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		foreach ( $headers as $name => $value ) {
			$_SERVER[ $name ] = addslashes( str_replace( '{tag}', esse_get_download_entity_tag( $file ), $value ) );
		}

		return esse_get_requested_download_range( $file );
	}

	/**
	 * Requests with a range: start, length, whether a part is sent, whether it continues a download.
	 *
	 * @return array<string, array{array<string, string>, array{int, int, bool, bool}}> Cases.
	 */
	public static function range_requests(): array {
		$whole = array( 0, 64, false, false );

		return array(
			'no range'                          => array( array(), $whole ),
			'Chromium continues a download'     => array( array( 'HTTP_RANGE' => 'bytes=60-', 'HTTP_IF_RANGE' => '{tag}' ), array( 60, 4, true, true ) ),
			'Firefox continues a download'      => array( array( 'HTTP_RANGE' => 'bytes=60-', 'HTTP_IF_MATCH' => '{tag}' ), array( 60, 4, true, true ) ),
			'one of several tags'               => array( array( 'HTTP_RANGE' => 'bytes=1-', 'HTTP_IF_MATCH' => '"a", {tag}' ), array( 1, 63, true, true ) ),
			'a range without a tag is new'      => array( array( 'HTTP_RANGE' => 'bytes=1-' ), array( 1, 63, true, false ) ),
			'any tag is not a known tag'        => array( array( 'HTTP_RANGE' => 'bytes=1-', 'HTTP_IF_MATCH' => '*' ), array( 1, 63, true, false ) ),
			'from the first byte is new'        => array( array( 'HTTP_RANGE' => 'bytes=0-', 'HTTP_IF_RANGE' => '{tag}' ), array( 0, 64, true, false ) ),
			'a middle part'                     => array( array( 'HTTP_RANGE' => 'bytes=10-19' ), array( 10, 10, true, false ) ),
			'an end after the file'             => array( array( 'HTTP_RANGE' => 'bytes=10-999' ), array( 10, 54, true, false ) ),
			'the tag of another file'           => array( array( 'HTTP_RANGE' => 'bytes=60-', 'HTTP_IF_RANGE' => '"other"' ), $whole ),
			'a weak tag'                        => array( array( 'HTTP_RANGE' => 'bytes=60-', 'HTTP_IF_RANGE' => 'W/{tag}' ), $whole ),
			'an end before the start'           => array( array( 'HTTP_RANGE' => 'bytes=9-3' ), $whole ),
			'several ranges'                    => array( array( 'HTTP_RANGE' => 'bytes=0-1,5-6' ), $whole ),
			'the last bytes'                    => array( array( 'HTTP_RANGE' => 'bytes=-5' ), $whole ),
			'another unit'                      => array( array( 'HTTP_RANGE' => 'items=1-' ), $whole ),
			'a number that would overflow'      => array( array( 'HTTP_RANGE' => 'bytes=99999999999999999999-' ), $whole ),
			'a method other than GET'           => array( array( 'HTTP_RANGE' => 'bytes=60-', 'REQUEST_METHOD' => 'HEAD' ), $whole ),
		);
	}

	/**
	 * Only one range with a start is used, and only the entity tag makes it a continuation.
	 *
	 * @param array<string, string>         $headers  Request headers.
	 * @param array{int, int, bool, bool}   $expected Start, length, partial, continuation.
	 * @return void
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'range_requests' )]
	public function test_requested_range( array $headers, array $expected ): void {
		$this->assertSame( $expected, array_values( $this->request_range( $headers ) ) );
	}

	public function test_conditions_that_cannot_be_met_are_refused(): void {
		$file = esse_validate_export_file_for_download( self::ARCHIVE, $this->directory_name );

		$this->request_range( array( 'HTTP_RANGE' => 'bytes=64-' ) );
		$this->assertSame( 416, $this->expect_die( static fn () => esse_get_permitted_download_range( $file ) )->status );

		$this->request_range( array( 'HTTP_RANGE' => 'bytes=1-', 'HTTP_IF_MATCH' => '"other"' ) );
		$this->assertSame( 412, $this->expect_die( static fn () => esse_get_permitted_download_range( $file ) )->status );
	}

	public function test_only_a_continuation_is_allowed_within_a_minute(): void {
		$file = esse_validate_export_file_for_download( self::ARCHIVE, $this->directory_name );
		esse_start_download_rate_limit();

		$this->request_range( array( 'HTTP_RANGE' => 'bytes=60-' ) );
		$this->assertSame( 429, $this->expect_die( static fn () => esse_get_permitted_download_range( $file ) )->status );

		$this->request_range( array( 'HTTP_RANGE' => 'bytes=60-', 'HTTP_IF_RANGE' => '{tag}' ) );
		$this->assertSame( 60, esse_get_permitted_download_range( $file )['start'] );
	}

	public function test_entity_tag_differs_between_archives_and_shows_no_path(): void {
		$file = esse_validate_export_file_for_download( self::ARCHIVE, $this->directory_name );
		$tag  = esse_get_download_entity_tag( $file );

		$this->assertMatchesRegularExpression( '/^"[a-f0-9]+"\z/', $tag );
		foreach ( array( 'filesize' => 65, 'inode' => -1, 'device' => -1, 'filepath' => 'other' ) as $field => $value ) {
			$this->assertNotSame( $tag, esse_get_download_entity_tag( array_merge( $file, array( $field => $value ) ) ), $field );
		}
	}

	public function test_an_opened_download_is_streamed_whole_and_its_handle_closed(): void {
		$opened = esse_open_validated_export_download( esse_validate_export_file_for_download( self::ARCHIVE, $this->directory_name ) );

		$streamed = $this->capture(
			static function () use ( $opened ): void {
				esse_output_file_content( $opened['handle'], $opened['filename'], 0, $opened['filesize'] );
			}
		);

		$this->assertSame( str_repeat( 'z', 64 ), $streamed );
		$this->assertFalse( is_resource( $opened['handle'] ), 'The handle is closed.' );
		$this->assertStringNotContainsString( 'ended before the expected byte count', $this->stored_log() );
	}

	/**
	 * Run one download request in its own process.
	 *
	 * @param string ...$arguments Further arguments of tests/download-request.php.
	 * @return array{string, array<string, mixed>} The response body and the report.
	 */
	private function download_in_own_process( string ...$arguments ): array {
		$work   = $this->make_temporary_directory();
		$report = $work . '/report.json';
		$pipes  = array();

		// The command is this PHP and a script of the suite; nothing in it comes from outside the test.
		// nosemgrep: php.lang.security.exec-use.exec-use, php_exec_rule-exec-use
		$process = proc_open( array( PHP_BINARY, dirname( __DIR__ ) . '/download-request.php', $work, $report, ...$arguments ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		$this->assertIsResource( $process );
		$output = (string) stream_get_contents( $pipes[1] );
		$errors = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Process pipe.
		fclose( $pipes[2] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Process pipe.
		$status = proc_close( $process );

		$this->assertSame( 0, $status, $errors );

		return array( $output, json_decode( (string) file_get_contents( $report ), true ) );
	}

	public function test_a_continued_download_sends_the_rest_and_is_not_recorded_again(): void {
		list( $output, $result ) = $this->download_in_own_process( 'continue' );

		$this->assertSame( 'tail', $output );
		$this->assertSame( 206, $result['status'] );
		$this->assertFalse( $result['rate_limited'] );
		$this->assertStringNotContainsString( 'Export downloaded', $result['log'] );
	}

	public function test_a_download_request_clears_other_output_records_the_download_and_ends(): void {
		list( $output, $result ) = $this->download_in_own_process();

		$this->assertSame( str_repeat( 'z', 60 ) . 'tail', $output, 'Only the file reaches the response; buffered output from before is dropped.' );
		$this->assertNotSame( 206, $result['status'] );
		$this->assertSame( 0, $result['buffers'], 'No output buffer is left.' );
		$this->assertTrue( $result['rate_limited'], 'The rate limit started.' );
		$this->assertStringContainsString( 'Export downloaded: ' . self::ARCHIVE, $result['log'] );
		$this->assertStringNotContainsString( 'ended before the expected byte count', $result['log'] );
	}

	public function test_a_download_that_stops_early_is_logged_as_an_error(): void {
		$handle = fopen( $this->archive_path(), 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Test fixture.

		$streamed = $this->capture(
			static function () use ( $handle ): void {
				esse_output_file_content( $handle, self::ARCHIVE, 0, 65 );
			}
		);

		$this->assertSame( 64, strlen( $streamed ) );
		$this->assertStringContainsString( 'Secure file download stream ended before the expected byte count: ' . self::ARCHIVE, $this->stored_log() );
	}

	public function test_a_download_that_cannot_be_opened_is_refused_without_starting_the_rate_limit(): void {
		$file = esse_validate_export_file_for_download( self::ARCHIVE, $this->directory_name );

		$refusal = $this->expect_die(
			static function () use ( $file ): void {
				esse_serve_file_download( array_merge( $file, array( 'filesize' => 1 ) ), esse_get_requested_download_range( $file ) );
			}
		);

		$this->assertSame( 403, $refusal->status );
		$this->assertStringContainsString( 'Export download refused:', $this->stored_log() );
		$this->assertTrue( esse_check_download_rate_limit() );
	}

	public function test_deletion_removes_the_archive_and_redirects_with_a_success_notice(): void {
		$_POST = array(
			'file'       => self::ARCHIVE,
			'export_dir' => $this->directory_name,
		);

		$redirect = $this->expect_die( 'esse_handle_export_deletion' );

		$this->assertSame( 302, $redirect->status );
		$this->assertFileDoesNotExist( $this->archive_path() );
		$this->assertStringContainsString( 'Export file successfully deleted.', $this->stored_log() . serialize( $GLOBALS['sse_test']['transients'] ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Searching the stored notice.
		$this->assertStringContainsString( 'Export deleted: ' . self::ARCHIVE, $this->stored_log() );
	}

	public function test_deletion_failure_redirects_with_an_error_notice(): void {
		$_POST = array(
			'file'       => self::ARCHIVE,
			'export_dir' => $this->directory_name,
		);
		$GLOBALS['sse_test']['fail_delete'] = true;

		$redirect = $this->expect_die( 'esse_handle_export_deletion' );

		$this->assertSame( 302, $redirect->status );
		$this->assertFileExists( $this->archive_path() );
		$this->assertStringContainsString( 'Could not delete the export file.', serialize( $GLOBALS['sse_test']['transients'] ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Searching the stored notice.
	}

	public function test_deletion_request_checks_names_capability_and_file(): void {
		$_POST = array( 'file' => self::ARCHIVE );
		$this->assertSame( 400, $this->expect_die( 'esse_handle_export_deletion' )->status );

		$_POST                               = array(
			'file'       => self::ARCHIVE,
			'export_dir' => $this->directory_name,
		);
		$GLOBALS['sse_test']['capabilities'] = array();
		$this->assertSame( 403, $this->expect_die( 'esse_handle_export_deletion' )->status );

		$GLOBALS['sse_test']['capabilities'] = array( 'manage_options' );
		$_POST['file']                       = 'bad.php';
		$this->assertSame( 404, $this->expect_die( 'esse_handle_export_deletion' )->status );
		$this->assertStringContainsString( 'Export deletion refused:', $this->stored_log() );
	}
}
