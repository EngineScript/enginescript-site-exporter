<?php
/**
 * Download and deletion: secure file serving, rate limiting, export deletion.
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
 * Handles secure download requests for export files.
 *
 * @since 2.0.0
 */
function esse_handle_secure_download(): void {
	// The values are only unslashed and cleaned here. The anchored name patterns and the resolved-path check below are the control.
	$filename        = isset( $_GET['file'] ) && is_string( $_GET['file'] ) ? sanitize_text_field( wp_unslash( $_GET['file'] ) ) : '';
	$export_dir_name = isset( $_GET['export_dir'] ) && is_string( $_GET['export_dir'] ) ? sanitize_text_field( wp_unslash( $_GET['export_dir'] ) ) : '';
	if ( '' === $filename || '' === $export_dir_name ) {
		esse_wp_die( __( 'Invalid download request.', 'enginescript-site-exporter' ), 400 );
	}

	$nonce_action = 'sse_secure_download_' . $filename . '_' . $export_dir_name;

	check_admin_referer( $nonce_action );

	// Verify user capabilities.
	if ( ! esse_current_user_can_export_site() ) {
		esse_wp_die( __( 'You do not have permission to download export files.', 'enginescript-site-exporter' ), 403 );
	}

	$validation = esse_validate_export_file_for_download( $filename, $export_dir_name );

	if ( is_wp_error( $validation ) ) {
		esse_record_activity( 'Export download refused: ' . $validation->get_error_message() );
		esse_wp_die( $validation->get_error_message(), 404 );
	}

	esse_serve_file_download( $validation, esse_get_permitted_download_range( $validation ) );
}

/**
 * Gets the part of the archive to send, or ends the request when it cannot be sent now.
 *
 * @since 2.1.4
 * @param array{filename:string,filepath:string,filesize:int,device:int,inode:int} $file_data Validated file information.
 * @return array{start:int,length:int,is_partial:bool,is_continuation:bool} Part of the file to send.
 */
function esse_get_permitted_download_range( array $file_data ): array {
	$range = esse_get_requested_download_range( $file_data );
	if ( is_wp_error( $range ) ) {
		$is_unsatisfiable = 'download_range_invalid' === $range->get_error_code();
		if ( $is_unsatisfiable ) {
			header( 'Content-Range: bytes */' . $file_data['filesize'] );
		}
		esse_wp_die( $range->get_error_message(), $is_unsatisfiable ? 416 : 412 );
	}

	// The limit is consumed later, once the file has been opened. The rest of a download that was cut off is not a new download.
	if ( ! $range['is_continuation'] && ! esse_check_download_rate_limit() ) {
		esse_wp_die( __( 'You can download one export per minute. Please wait before trying again.', 'enginescript-site-exporter' ), 429 );
	}

	return $range;
}

/**
 * Reads one header of the download request.
 *
 * @since 2.1.4
 * @param string $name Header name as a key of $_SERVER.
 * @psalm-param 'REQUEST_METHOD'|'HTTP_RANGE'|'HTTP_IF_RANGE'|'HTTP_IF_MATCH' $name
 * @return string Cleaned value, or an empty string when the header is absent.
 */
function esse_get_download_request_header( string $name ): string {
	return sanitize_text_field( esse_normalize_string_value( wp_unslash( $_SERVER[ $name ] ?? '' ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_text_field() cleans the value; the function inside it only narrows the type.
}

/**
 * Gets the entity tag of an export archive.
 *
 * A browser sends the tag back when it continues a download that was cut off, so the rest is only
 * added to the same file. The tag is a keyed hash and shows nothing about the server.
 *
 * @since 2.1.4
 * @param array{filename:string,filepath:string,filesize:int,device:int,inode:int} $file_data Validated file information.
 * @return string Quoted strong entity tag.
 */
function esse_get_download_entity_tag( array $file_data ): string {
	$identity = [ 'sse-download', $file_data['filepath'], $file_data['filesize'], $file_data['device'], $file_data['inode'] ];

	return '"' . wp_hash( implode( '|', $identity ) ) . '"';
}

/**
 * Works out which part of the archive a request asks for.
 *
 * One range with a start is supported, which is what browsers send to continue a download. Any
 * other form gets the whole file, as RFC 9110 allows.
 *
 * A request counts as a continuation only when it names the entity tag, which its sender can only
 * know from an earlier download of this archive.
 *
 * @since 2.1.4
 * @param array{filename:string,filepath:string,filesize:int,device:int,inode:int} $file_data Validated file information.
 * @return array{start:int,length:int,is_partial:bool,is_continuation:bool}|WP_Error Part to send, or an error when the condition or the range cannot be met.
 */
function esse_get_requested_download_range( array $file_data ): array|WP_Error {
	$entity_tag = esse_get_download_entity_tag( $file_data );
	$if_match   = esse_get_download_request_header( 'HTTP_IF_MATCH' );
	$if_range   = esse_get_download_request_header( 'HTTP_IF_RANGE' );
	$is_match   = in_array( $entity_tag, array_map( trim( ... ), explode( ',', $if_match ) ), true );
	if ( '' !== $if_match && '*' !== $if_match && ! $is_match ) {
		return new WP_Error( 'download_identity_changed', __( 'The export file changed before the download and was not served.', 'enginescript-site-exporter' ) );
	}

	$whole_file = [
		'start'           => 0,
		'length'          => $file_data['filesize'],
		'is_partial'      => false,
		'is_continuation' => false,
	];
	$is_usable  = 'GET' === esse_get_download_request_header( 'REQUEST_METHOD' ) && ( '' === $if_range || $if_range === $entity_tag );
	if ( ! $is_usable || 1 !== preg_match( '/^bytes=(\d{1,18})-(\d{0,18})\z/', esse_get_download_request_header( 'HTTP_RANGE' ), $matches ) ) {
		return $whole_file;
	}

	$start = (int) $matches[1];
	$end   = '' === $matches[2] ? $file_data['filesize'] - 1 : (int) $matches[2];
	if ( '' !== $matches[2] && $end < $start ) {
		return $whole_file;
	}
	if ( $start >= $file_data['filesize'] ) {
		return new WP_Error( 'download_range_invalid', __( 'The requested part of the export file does not exist.', 'enginescript-site-exporter' ) );
	}

	return [
		'start'           => $start,
		'length'          => min( $end, $file_data['filesize'] - 1 ) - $start + 1,
		'is_partial'      => true,
		'is_continuation' => $start > 0 && ( $is_match || $if_range === $entity_tag ),
	];
}

/**
 * Handles manual deletion of export files.
 *
 * @since 2.0.0
 */
function esse_handle_export_deletion(): void {
	// The values are only unslashed and cleaned here. The anchored name patterns and the resolved-path check below are the control.
	$filename        = isset( $_POST['file'] ) && is_string( $_POST['file'] ) ? sanitize_text_field( wp_unslash( $_POST['file'] ) ) : '';
	$export_dir_name = isset( $_POST['export_dir'] ) && is_string( $_POST['export_dir'] ) ? sanitize_text_field( wp_unslash( $_POST['export_dir'] ) ) : '';
	if ( '' === $filename || '' === $export_dir_name ) {
		esse_wp_die( __( 'Invalid deletion request.', 'enginescript-site-exporter' ), 400 );
	}

	$nonce_action = 'sse_delete_export_' . $filename . '_' . $export_dir_name;

	check_admin_referer( $nonce_action );

	// Verify user capabilities.
	if ( ! esse_current_user_can_export_site() ) {
		esse_wp_die( __( 'You do not have permission to delete export files.', 'enginescript-site-exporter' ), 403 );
	}

	$validation = esse_validate_export_file_path( $filename, $export_dir_name );

	if ( is_wp_error( $validation ) ) {
		esse_record_activity( 'Export deletion refused: ' . $validation->get_error_message() );
		esse_wp_die( $validation->get_error_message(), 404 );
	}

	if ( esse_safely_delete_file( $validation['filepath'] ) ) {
		esse_unschedule_export_cleanup( $validation['filepath'] );
		esse_record_activity( 'Export deleted: ' . $validation['filename'] );
		esse_set_exporter_notice(
			[
				'type'    => 'success',
				'message' => __( 'Export file successfully deleted.', 'enginescript-site-exporter' ),
			]
		);
		esse_redirect_to_exporter_page();
	}

	esse_log( 'Failed manual deletion of export file: ' . $validation['filepath'], 'error' );
	esse_set_exporter_notice(
		[
			'type'    => 'error',
			'message' => __( 'Could not delete the export file.', 'enginescript-site-exporter' ),
		]
	);
	esse_redirect_to_exporter_page();
}

/**
 * Checks the download rate limit without consuming it.
 *
 * @since 2.0.0
 * @return bool True if request is within rate limits, false otherwise.
 */
function esse_check_download_rate_limit(): bool {
	$last_download = esse_normalize_nonnegative_integer( get_transient( 'sse_download_rate_limit_' . get_current_user_id() ) );

	// Allow one download per minute per user.
	return false === $last_download || ( time() - $last_download ) >= 60;
}

/**
 * Starts the download rate-limit window for the current user.
 *
 * Called once the file has been opened, so a request that fails before that
 * does not block a retry.
 *
 * @since 2.1.1
 */
function esse_start_download_rate_limit(): void {
	set_transient( 'sse_download_rate_limit_' . get_current_user_id(), time(), 60 );
}

/**
 * Gets the headers of a download response.
 *
 * @since 2.1.4
 * @param string $filename   The filename for download.
 * @param int    $filesize   Size of the whole file in bytes.
 * @param array  $range      Part of the file that is sent.
 * @param string $entity_tag Entity tag of the file.
 * @psalm-param array{start:int,length:int,is_partial:bool,...} $range
 * @return list<string> Header lines.
 */
function esse_get_download_headers( string $filename, int $filesize, array $range, string $entity_tag ): array {
	// Security: Set safe Content-Type based on file extension to prevent XSS.
	$file_extension = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
	$content_type   = match ( $file_extension ) {
		'zip' => 'application/zip',
		// Security: Default to octet-stream for unknown types to prevent execution.
		default => 'application/octet-stream',
	};

	// Security: Set headers to prevent XSS and ensure proper download behavior.
	$headers = [
		'Content-Type: ' . $content_type,
		'Content-Disposition: attachment; filename="' . str_replace( '"', '', $filename ) . '"; filename*=UTF-8\'\'' . rawurlencode( $filename ),
		'Content-Length: ' . $range['length'],
		// A browser continues a download that was cut off only when it has both of these.
		'Accept-Ranges: bytes',
		'ETag: ' . $entity_tag,
		'Cache-Control: no-cache, no-store, must-revalidate',
		'Pragma: no-cache',
		'Expires: 0',
		'X-Content-Type-Options: nosniff', // Security: Prevent MIME sniffing.
		'X-Frame-Options: DENY', // Security: Prevent framing.
	];
	if ( $range['is_partial'] ) {
		$headers[] = 'Content-Range: bytes ' . $range['start'] . '-' . ( $range['start'] + $range['length'] - 1 ) . '/' . $filesize;
	}

	return $headers;
}

/**
 * Validates file output security before serving download.
 *
 * Security: Returns the realpath()-resolved filepath after containment checks.
 *
 * @since 2.0.0
 * @param string $filepath The file path to validate.
 * @return string|WP_Error The realpath()-resolved file path or error.
 */
function esse_validate_file_output_security( string $filepath ): string|WP_Error {
	// Validate the local file type and containment before opening the download.
	if ( ! esse_validate_file_extension( $filepath ) ) {
		esse_log( 'Security: Blocked attempt to serve file with invalid extension: ' . pathinfo( $filepath, PATHINFO_EXTENSION ), 'security' );
		return new WP_Error( 'invalid_download_type', __( 'Access denied: invalid file type.', 'enginescript-site-exporter' ) );
	}

	// Security: Ensure file is within our controlled directory before serving.
	$export_dir = esse_get_export_directory_path();
	if ( is_wp_error( $export_dir ) ) {
		return $export_dir;
	}

	$real_file_path = esse_normalize_realpath( $filepath );
	// This is the containment check. Both names passed their anchored patterns, and realpath() resolved the path.
	/* nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename */
	if ( is_link( $filepath ) || false === $real_file_path || ! esse_is_path_within_directory( $real_file_path, $export_dir ) ) {
		esse_log( 'Security: File not within controlled export directory: ' . $filepath, 'security' );
		return new WP_Error( 'invalid_download_path', __( 'Access denied.', 'enginescript-site-exporter' ) );
	}

	return $real_file_path;
}

/**
 * Compares two exact native download identities.
 *
 * @since 2.1.1
 * @param array{filesize:int,device:int,inode:int} $expected Expected identity.
 * @param array{filesize:int,device:int,inode:int} $actual   Actual identity.
 * @return bool True when device, inode, and size match.
 */
function esse_download_file_identity_matches( array $expected, array $actual ): bool {
	return $expected['device'] === $actual['device']
		&& $expected['inode'] === $actual['inode']
		&& $expected['filesize'] === $actual['filesize'];
}

/**
 * Opens and revalidates the exact export object that will be streamed.
 *
 * @since 2.1.1
 * @param array{filename:string,filepath:string,filesize:int,device:int,inode:int} $file_data Validated file data.
 * @return array{handle:resource,filename:string,filesize:int}|WP_Error Opened download or error.
 * @SuppressWarnings("PHPMD.ErrorControlOperator")
 */
function esse_open_validated_export_download( array $file_data ): array|WP_Error {
	$resolved_path = esse_validate_file_output_security( $file_data['filepath'] );
	if ( is_wp_error( $resolved_path ) ) {
		return $resolved_path;
	}

	$handle = @fopen( $resolved_path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.PHP.NoSilencedErrors.Discouraged -- An expected replacement race must fail without emitting output before headers.
	if ( false === $handle ) {
		return new WP_Error( 'download_open_failed', __( 'Could not serve the file download.', 'enginescript-site-exporter' ) );
	}

	$handle_identity = esse_normalize_native_file_identity( fstat( $handle ) );
	$current_path    = esse_validate_file_output_security( $file_data['filepath'] );
	if ( is_wp_error( $current_path ) || $current_path !== $resolved_path ) {
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing the exact local download handle.
		return new WP_Error( 'download_identity_changed', __( 'The export file changed before the download and was not served.', 'enginescript-site-exporter' ) );
	}

	$current_identity  = esse_get_export_file_native_identity( $current_path );
	$expected_identity = [
		'filesize' => $file_data['filesize'],
		'device'   => $file_data['device'],
		'inode'    => $file_data['inode'],
	];
	if (
		null === $handle_identity
		|| is_wp_error( $current_identity )
		|| ! esse_download_file_identity_matches( $expected_identity, $handle_identity )
		|| ! esse_download_file_identity_matches( $expected_identity, $current_identity )
	) {
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing the exact local download handle.
		return new WP_Error( 'download_identity_changed', __( 'The export file changed before the download and was not served.', 'enginescript-site-exporter' ) );
	}

	return [
		'handle'   => $handle,
		'filename' => $file_data['filename'],
		'filesize' => $handle_identity['filesize'],
	];
}

/**
 * Clears every removable output buffer before any attachment header is sent.
 *
 * @since 2.1.1
 * @return true|WP_Error True when output is ready for direct streaming.
 */
function esse_prepare_download_output(): true|WP_Error {
	while ( ob_get_level() > 0 ) {
		$status = ob_get_status();
		if ( ! isset( $status['flags'] ) || ! is_int( $status['flags'] ) || 0 === ( $status['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
			return new WP_Error( 'download_buffer_failed', __( 'Could not serve the file download.', 'enginescript-site-exporter' ) );
		}

		$previous_level = ob_get_level();
		if ( ! ob_end_clean() || ob_get_level() >= $previous_level ) {
			return new WP_Error( 'download_buffer_failed', __( 'Could not serve the file download.', 'enginescript-site-exporter' ) );
		}
	}

	if ( headers_sent() ) {
		return new WP_Error( 'download_headers_sent', __( 'Could not serve the file download.', 'enginescript-site-exporter' ) );
	}

	return true;
}

/**
 * Streams the requested part of the opened file, and logs whether all of it was sent.
 *
 * @since 2.0.0
 * @param resource $handle   Validated open file handle.
 * @param string   $filename Filename for logging.
 * @param int      $start    First byte to send.
 * @param int      $length   Number of bytes to send.
 * @SuppressWarnings("PHPMD.ErrorControlOperator")
 */
function esse_output_file_content( $handle, string $filename, int $start, int $length ): void {
	$output         = fopen( 'php://output', 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- The response, not a file.
	$streamed_bytes = false === $output ? false : @stream_copy_to_stream( $handle, $output, $length, $start ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Stream failure must not inject warning text into an attachment response.
	fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing the exact local download handle.

	if ( $streamed_bytes !== $length ) {
		esse_log( 'Secure file download stream ended before the expected byte count: ' . $filename, 'error' );
	} else {
		esse_log( 'Secure file download served from an identity-checked handle: ' . $filename, 'info' );
	}
}

/**
 * Opens a download, starts its rate limit, records it, and sends its headers.
 *
 * The continuation of a download is part of that download: it is not limited or recorded again.
 *
 * @since 2.1.4
 * @param array{filename:string,filepath:string,filesize:int,device:int,inode:int} $file_data Validated file information.
 * @param array{start:int,length:int,is_partial:bool,is_continuation:bool}         $range     Part of the file to send.
 * @return array{handle:resource,filename:string,filesize:int} Opened download.
 */
function esse_start_file_download( array $file_data, array $range ): array {
	$opened_file = esse_open_validated_export_download( $file_data );
	if ( is_wp_error( $opened_file ) ) {
		esse_record_activity( 'Export download refused: ' . $opened_file->get_error_message() );
		esse_wp_die( $opened_file->get_error_message(), 403 );
	}

	$output_ready = esse_prepare_download_output();
	if ( is_wp_error( $output_ready ) ) {
		fclose( $opened_file['handle'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close before a pre-header failure response.
		esse_wp_die( $output_ready->get_error_message() );
	}

	// Record and start the rate limit before any output: nothing can be stored once the file is streaming.
	if ( ! $range['is_continuation'] ) {
		esse_start_download_rate_limit();
		esse_record_activity( 'Export downloaded: ' . $opened_file['filename'] );
	}

	if ( $range['is_partial'] ) {
		status_header( 206 );
	}
	foreach ( esse_get_download_headers( $opened_file['filename'], $opened_file['filesize'], $range, esse_get_download_entity_tag( $file_data ) ) as $header ) {
		header( $header );
	}

	return $opened_file;
}

/**
 * Serves a file download with exact opened-object validation, and ends the request.
 *
 * @since 2.0.0
 * @param array{filename:string,filepath:string,filesize:int,device:int,inode:int} $file_data Validated file information.
 * @param array{start:int,length:int,is_partial:bool,is_continuation:bool}         $range     Part of the file to send.
 * @SuppressWarnings("PHPMD.ExitExpression") The request ends when the file has been sent.
 */
function esse_serve_file_download( array $file_data, array $range ): never {
	$opened_file = esse_start_file_download( $file_data, $range );
	esse_output_file_content( $opened_file['handle'], $opened_file['filename'], $range['start'], $range['length'] );

	exit;
}
