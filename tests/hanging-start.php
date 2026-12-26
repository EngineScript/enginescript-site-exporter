<?php
/**
 * A background process that hangs before it takes over the export, for BackgroundExportTest.
 *
 * The start timeout is a constant that the plugin defines when it is loaded. This script defines
 * a short one first, in a PHP process of its own.
 *
 * Usage: php hanging-start.php <empty temporary directory> <report file>
 *
 * @package EngineScript_Site_Exporter
 */

define( 'ESSE_EXPORT_START_TIMEOUT_SECONDS', 1 );
require __DIR__ . '/bootstrap.php';

$sse_work   = rtrim( (string) ( $argv[1] ?? '' ), '/' );
$sse_report = (string) ( $argv[2] ?? '' );
if ( '' === $sse_work || '' === $sse_report || ! is_dir( $sse_work ) ) {
	fwrite( STDERR, "Usage: php hanging-start.php <empty temporary directory> <report file>\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Test script.
	exit( 2 );
}

sse_test_reset();
$GLOBALS['wp_filesystem'] = new WP_Filesystem_Direct();
$sse_owner                = '6f1c3a0e-8b2d-4c5e-9f1a-2b3c4d5e6f70';
$sse_process_group_id     = 0;
esse_create_export_job( $sse_owner, 0 );

$sse_started = esse_start_export_worker( array( '/bin/sh', '-c', 'sleep 30 & sleep 30' ), $sse_owner, $sse_work, $sse_process_group_id );
$sse_result  = array(
	'error'                 => is_wp_error( $sse_started ) ? $sse_started->get_error_code() : '',
	'running_after_timeout' => esse_is_wp_cli_process_group_running( $sse_process_group_id ),
);

esse_stop_export_worker( $sse_process_group_id );

// A container without an init process keeps ended processes in the table, so their state counts.
$sse_states                       = (string) shell_exec( 'ps -A -o pgid= -o stat=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec -- Fixed command of a test.
$sse_result['running_after_stop'] = 1 === preg_match( '/^\s*' . $sse_process_group_id . '\s+[^Z\s]/m', $sse_states );
file_put_contents( $sse_report, (string) json_encode( $sse_result ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test report.
