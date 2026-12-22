<?php
/**
 * One download request in its own PHP process, for DownloadTest.
 *
 * esse_serve_file_download() clears every output buffer and ends the process, which a test in
 * PHPUnit's own process cannot allow. The download goes to standard output; what the request
 * recorded is written as JSON to the report file at shutdown, after the exit.
 *
 * Usage: php download-request.php <empty temporary directory> <report file> [continue]
 *
 * With "continue", the request asks for the rest of an earlier download from byte 60.
 *
 * @package EngineScript_Site_Exporter
 */

require __DIR__ . '/bootstrap.php';

$sse_work   = rtrim( (string) ( $argv[1] ?? '' ), '/\\' );
$sse_report = (string) ( $argv[2] ?? '' );
if ( '' === $sse_work || '' === $sse_report || ! is_dir( $sse_work ) ) {
	fwrite( STDERR, "Usage: php download-request.php <empty temporary directory> <report file> [continue]\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Test script.
	exit( 2 );
}

sse_test_reset();
$GLOBALS['sse_test']['temp_dir'] = $sse_work . '/';
$GLOBALS['wp_filesystem']        = new WP_Filesystem_Direct();
$sse_name                        = 'example.com_enginescript_site_export_20260101_120000.zip';
$sse_directory                   = esse_generate_private_export_directory_name();
mkdir( esse_get_export_directory_path() . '/' . $sse_directory, 0700, true );
file_put_contents( esse_get_export_directory_path() . '/' . $sse_directory . '/' . $sse_name, str_repeat( 'z', 60 ) . 'tail' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.

register_shutdown_function(
	static function () use ( $sse_report ): void {
		$result = array(
			'buffers'      => ob_get_level(),
			'status'       => http_response_code(),
			'rate_limited' => ! esse_check_download_rate_limit(),
			'log'          => serialize( $GLOBALS['sse_test']['options'] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Searching the stored log.
		);
		file_put_contents( $sse_report, (string) json_encode( $result ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test report.
	}
);

// Output another plugin buffered before the download starts.
ob_start();
echo 'output from another plugin';
$sse_file                  = esse_validate_export_file_for_download( $sse_name, $sse_directory );
$_SERVER['REQUEST_METHOD'] = 'GET';
if ( 'continue' === ( $argv[3] ?? '' ) ) {
	$_SERVER['HTTP_RANGE']    = 'bytes=60-';
	$_SERVER['HTTP_IF_RANGE'] = esse_get_download_entity_tag( $sse_file );
}
esse_serve_file_download( $sse_file, esse_get_permitted_download_range( $sse_file ) );
