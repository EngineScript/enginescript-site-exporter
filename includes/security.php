<?php
/**
 * Security: path validation, file validation, and traversal checks.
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
 * Validates a file path for directory traversal attempts.
 *
 * @since 2.0.0
 * @param string $normalized_file_path The normalized file path to check.
 * @return bool True if the path is safe, false if it contains traversal patterns.
 */
function esse_check_path_traversal( string $normalized_file_path ): bool {
	$has_parent_traversal  = str_contains( $normalized_file_path, '..' );
	$has_current_directory = str_contains( $normalized_file_path, '/./' );
	$has_windows_separator = str_contains( $normalized_file_path, '\\' );
	// Block obvious directory traversal attempts.
	return ! ( $has_parent_traversal || $has_current_directory || $has_windows_separator );
}

/**
 * Normalizes a resolved filesystem path.
 *
 * @since 2.0.0
 * @param string $path Path to resolve.
 * @return string|false Normalized real path on success, false on failure.
 */
function esse_normalize_realpath( string $path ): string|false {
	$real_path = realpath( $path );
	if ( false === $real_path ) {
		return false;
	}

	return wp_normalize_path( $real_path );
}

/**
 * Checks whether a path resolves within a directory.
 *
 * @since 2.0.0
 * @param string $path      Path to check.
 * @param string $directory Directory that must contain the path.
 * @return bool True if path resolves inside directory, false otherwise.
 */
function esse_is_path_within_directory( string $path, string $directory ): bool {
	$real_directory = esse_normalize_realpath( $directory );
	if ( false === $real_directory ) {
		return false;
	}

	return esse_check_path_within_base( esse_normalize_realpath( $path ), $real_directory );
}

/**
 * Validates file extension against allowed list.
 *
 * @since 2.0.0
 * @param string $file_path The file path to check.
 * @return bool True if extension is allowed, false otherwise.
 */
function esse_validate_file_extension( string $file_path ): bool {
	$file_extension = strtolower( pathinfo( $file_path, PATHINFO_EXTENSION ) );

	if ( ! in_array( $file_extension, ESSE_ALLOWED_EXTENSIONS, true ) ) {
		esse_log( 'Rejected file access - invalid extension: ' . $file_extension, 'security' );
		return false;
	}

	return true;
}

/**
 * Checks whether one resolved path lies inside another, by path text alone.
 *
 * This is the one containment comparison: both separators are read alike,
 * and a trailing slash keeps a sibling whose name starts alike outside.
 *
 * @since 2.0.0
 * @param string|false $real_file_path The real file path or false if resolution failed.
 * @param string       $real_base_dir  The real base directory path.
 * @return bool True if the file is within the base directory, false otherwise.
 */
function esse_check_path_within_base( string|false $real_file_path, string $real_base_dir ): bool {
	if ( false === $real_file_path ) {
		return false;
	}

	return str_starts_with( trailingslashit( wp_normalize_path( $real_file_path ) ), trailingslashit( wp_normalize_path( $real_base_dir ) ) );
}

/**
 * Validates that an existing file with an allowed extension is within the allowed directory.
 *
 * A file that does not exist does not resolve. Every caller checks that the
 * file exists first, so nothing is ever validated before it is created.
 *
 * @since 1.0.0
 * @param string $file_path The file path to validate.
 * @param string $base_dir  The base directory that the file should be within.
 * @return bool True if the file path is safe, false otherwise.
 */
function esse_validate_filepath( string $file_path, string $base_dir ): bool {
	$normalized_file_path = wp_normalize_path( $file_path );

	if ( ! esse_check_path_traversal( $normalized_file_path ) || ! esse_validate_file_extension( $normalized_file_path ) ) {
		return false;
	}

	// Base directory must be resolvable for security.
	$real_base_dir = esse_normalize_realpath( $base_dir );
	if ( false === $real_base_dir ) {
		esse_log( 'Could not resolve base directory: ' . wp_normalize_path( $base_dir ), 'security' );
		return false;
	}

	$real_file_path = esse_normalize_realpath( $normalized_file_path );
	if ( false === $real_file_path ) {
		return false;
	}

	if ( ! esse_check_path_within_base( $real_file_path, $real_base_dir ) ) {
		esse_log( 'Path validation failed - path outside base directory. File: ' . $real_file_path . ', Base: ' . $real_base_dir, 'warning' );
		return false;
	}

	return true;
}

/**
 * Validates export file for download operations.
 *
 * @since 2.0.0
 * @param string $filename        The filename to validate.
 * @param string $export_dir_name Private export directory basename.
 * @return array{filepath:string,filename:string,filesize:int,device:int,inode:int}|WP_Error Result array with file data or WP_Error on failure.
 */
function esse_validate_export_file_for_download( string $filename, string $export_dir_name ): array|WP_Error {
	$basic_validation = esse_validate_export_file_path( $filename, $export_dir_name );
	if ( is_wp_error( $basic_validation ) ) {
		return $basic_validation;
	}

	$filesystem = esse_get_filesystem();
	if ( is_wp_error( $filesystem ) ) {
		return $filesystem;
	}

	$file_path = $basic_validation['filepath'];

	// Check if file is readable.
	if ( ! $filesystem->is_readable( $file_path ) ) {
		return new WP_Error( 'file_not_readable', __( 'The export file is not readable.', 'enginescript-site-exporter' ) );
	}

	$identity = esse_get_export_file_native_identity( $file_path );
	if ( is_wp_error( $identity ) ) {
		return $identity;
	}

	return [
		'filepath' => $basic_validation['filepath'],
		'filename' => $basic_validation['filename'],
		'filesize' => $identity['filesize'],
		'device'   => $identity['device'],
		'inode'    => $identity['inode'],
	];
}

/**
 * Narrows native stat metadata to a regular-file identity.
 *
 * @since 2.1.1
 * @param array<array-key,mixed>|false $metadata Native stat or fstat result.
 * @return array{filesize:int,device:int,inode:int}|null Regular-file identity or null.
 */
function esse_normalize_native_file_identity( array|false $metadata ): ?array {
	if (
		false === $metadata
		|| ! isset( $metadata['mode'], $metadata['size'], $metadata['dev'], $metadata['ino'] )
		|| ! is_int( $metadata['mode'] )
		|| ! is_int( $metadata['size'] )
		|| ! is_int( $metadata['dev'] )
		|| ! is_int( $metadata['ino'] )
		|| 0100000 !== ( $metadata['mode'] & 0170000 )
		|| $metadata['size'] <= 0
	) {
		return null;
	}

	return [
		'filesize' => $metadata['size'],
		'device'   => $metadata['dev'],
		'inode'    => $metadata['ino'],
	];
}

/**
 * Gets the native identity of one non-link export file.
 *
 * @since 2.1.1
 * @param string $file_path Export file path.
 * @return array{filesize:int,device:int,inode:int}|WP_Error Native identity or error.
 * @SuppressWarnings("PHPMD.ErrorControlOperator")
 */
function esse_get_export_file_native_identity( string $file_path ): array|WP_Error {
	clearstatcache( true, $file_path );
	if ( is_link( $file_path ) ) {
		return new WP_Error( 'file_identity_error', __( 'Could not verify the identity of the export file.', 'enginescript-site-exporter' ) );
	}

	$link_identity = esse_normalize_native_file_identity( @lstat( $file_path ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- An expected path-replacement race must fail without emitting output before download headers.
	$file_identity = esse_normalize_native_file_identity( @stat( $file_path ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- An expected path-replacement race must fail without emitting output before download headers.
	if ( null === $link_identity || null === $file_identity || $link_identity !== $file_identity ) {
		return new WP_Error( 'file_identity_error', __( 'Could not verify the identity of the export file.', 'enginescript-site-exporter' ) );
	}

	return $file_identity;
}

/**
 * Validates filename format and basic security checks.
 *
 * @since 2.0.0
 * @param string $filename The filename to validate.
 * @return true|WP_Error True on success, WP_Error on failure.
 */
function esse_validate_filename_format( string $filename ): true|WP_Error {
	if ( empty( $filename ) ) {
		return new WP_Error( 'invalid_request', __( 'No file specified.', 'enginescript-site-exporter' ) );
	}

	// Prevent path traversal attacks.
	if ( str_contains( $filename, '/' ) || str_contains( $filename, '\\' ) ) {
		return new WP_Error( 'invalid_filename', __( 'Invalid filename.', 'enginescript-site-exporter' ) );
	}

	// Validate the canonical EngineScript combined site archive filename.
	if ( ! esse_is_engine_script_archive_filename( $filename ) ) {
		return new WP_Error( 'invalid_format', __( 'Invalid export file format.', 'enginescript-site-exporter' ) );
	}

	return true;
}

/**
 * Validates a private export directory name.
 *
 * @since 2.1.1
 * @param string $export_dir_name Private export directory basename.
 * @return true|WP_Error True on success, WP_Error on failure.
 */
function esse_validate_export_directory_name_format( string $export_dir_name ): true|WP_Error {
	// The anchored pattern admits no empty name and no separator.
	if ( ! esse_is_export_private_directory_name( $export_dir_name ) ) {
		return new WP_Error( 'invalid_export_directory', __( 'Invalid export directory.', 'enginescript-site-exporter' ) );
	}

	return true;
}

/**
 * Validates export file path and directory security.
 *
 * @since 2.0.0
 * @param string $filename        The filename to validate.
 * @param string $export_dir_name Private export directory basename.
 * @return array{filepath: string, filename: string}|WP_Error Result array with file data or WP_Error on failure.
 */
function esse_validate_export_file_path( string $filename, string $export_dir_name ): array|WP_Error {
	$format_validation = esse_validate_filename_format( $filename );
	if ( is_wp_error( $format_validation ) ) {
		return $format_validation;
	}

	// Get the full path to the file.
	$export_dir = esse_get_export_directory_path();
	if ( is_wp_error( $export_dir ) ) {
		return $export_dir;
	}

	$dir_validation = esse_validate_export_directory_name_format( $export_dir_name );
	if ( is_wp_error( $dir_validation ) ) {
		return $dir_validation;
	}

	$filesystem = esse_get_filesystem();
	if ( is_wp_error( $filesystem ) ) {
		return $filesystem;
	}

	$private_dir = trailingslashit( $export_dir ) . $export_dir_name;
	$file_path   = trailingslashit( $private_dir ) . $filename;

	// Both names matched their anchored patterns, so this path names one file in one private
	// directory. When that file is gone, the export has expired; that is not a suspicious request.
	clearstatcache( true, $file_path );
	if ( ! $filesystem->exists( $file_path ) ) {
		return new WP_Error( 'export_expired', __( 'This export has expired or was deleted. Create a new export.', 'enginescript-site-exporter' ) );
	}

	// A base that is a link or belongs to another user could hold a planted archive. The directory and
	// the archive are checked too: a base that was open to others is made private by the next export.
	if ( ! esse_is_trusted_export_base( $export_dir ) || ! esse_is_owned_by_current_process( $private_dir ) || ! esse_is_owned_by_current_process( $file_path ) ) {
		return new WP_Error( 'export_dir_unsafe', __( 'The export directory exists but is not a safe private directory.', 'enginescript-site-exporter' ) );
	}

	// Validate the file path is within our export directory.
	if ( ! esse_validate_filepath( $file_path, $export_dir ) ) {
		return new WP_Error( 'invalid_path', __( 'Invalid file path.', 'enginescript-site-exporter' ) );
	}

	return [
		'filepath' => $file_path,
		'filename' => wp_basename( $file_path ),
	];
}
