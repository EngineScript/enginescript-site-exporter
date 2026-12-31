<?php
/**
 * Plugin Name: EngineScript Site Exporter
 * Description: Exports the site files and the database as an EngineScript-compatible site archive.
 * Version: 2.2.2
 * Author: EngineScript
 * Requires at least: 7.0
 * Requires PHP: 8.3
 * Network: true
 * License: GPL-3.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain: enginescript-site-exporter
 * Domain Path: /languages
 *
 * @package EngineScript_Site_Exporter
 */

// Prevent direct access. Note: Using return here instead of exit.
if ( ! defined( 'ABSPATH' ) ) {
	return; // Prevent direct access.
}

// Define plugin version.
if ( ! defined( 'ESSE_VERSION' ) ) {
	define( 'ESSE_VERSION', '2.2.2' );
}

// Define allowed file extensions for export operations.
if ( ! defined( 'ESSE_ALLOWED_EXTENSIONS' ) ) {
	define( 'ESSE_ALLOWED_EXTENSIONS', [ 'zip' ] );
}

// Define export directory name used across the plugin.
if ( ! defined( 'ESSE_EXPORT_DIR_NAME' ) ) {
	define( 'ESSE_EXPORT_DIR_NAME', 'enginescript-site-exporter-exports' );
}

// Define private export directory naming and filesystem modes.
if ( ! defined( 'ESSE_EXPORT_PRIVATE_DIR_PREFIX' ) ) {
	define( 'ESSE_EXPORT_PRIVATE_DIR_PREFIX', 'export-' );
}

if ( ! defined( 'ESSE_PRIVATE_DIR_MODE' ) ) {
	define( 'ESSE_PRIVATE_DIR_MODE', 0700 );
}

if ( ! defined( 'ESSE_PRIVATE_FILE_MODE' ) ) {
	define( 'ESSE_PRIVATE_FILE_MODE', 0600 );
}

// Define the filter name for maximum file size override.
if ( ! defined( 'ESSE_FILTER_MAX_FILE_SIZE' ) ) {
	define( 'ESSE_FILTER_MAX_FILE_SIZE', 'sse_max_file_size_for_export' );
}

// Define the EngineScript archive filename marker used for generated export ZIP files.
if ( ! defined( 'ESSE_EXPORT_ARCHIVE_MARKER' ) ) {
	define( 'ESSE_EXPORT_ARCHIVE_MARKER', 'enginescript_site_export' );
}

// Define conservative aggregate export resource limits.
if ( ! defined( 'ESSE_DEFAULT_MAX_EXPORT_ENTRIES' ) ) {
	define( 'ESSE_DEFAULT_MAX_EXPORT_ENTRIES', 250000 );
}

if ( ! defined( 'ESSE_DEFAULT_MAX_EXPORT_SOURCE_BYTES' ) ) {
	define( 'ESSE_DEFAULT_MAX_EXPORT_SOURCE_BYTES', 53687091200 );
}

if ( ! defined( 'ESSE_DEFAULT_MAX_EXPORT_GENERATED_BYTES' ) ) {
	define( 'ESSE_DEFAULT_MAX_EXPORT_GENERATED_BYTES', 107374182400 );
}

if ( ! defined( 'ESSE_DEFAULT_MIN_FREE_DISK_BYTES' ) ) {
	define( 'ESSE_DEFAULT_MIN_FREE_DISK_BYTES', 1073741824 );
}

if ( ! defined( 'ESSE_DEFAULT_MAX_EXPORT_SECONDS' ) ) {
	define( 'ESSE_DEFAULT_MAX_EXPORT_SECONDS', 1800 );
}

if ( ! defined( 'ESSE_DEFAULT_EXPORT_RECOVERY_GRACE_SECONDS' ) ) {
	define( 'ESSE_DEFAULT_EXPORT_RECOVERY_GRACE_SECONDS', 300 );
}

// Define how long a finished export is kept, and how long the background process may take to start.
if ( ! defined( 'ESSE_EXPORT_RETENTION_SECONDS' ) ) {
	define( 'ESSE_EXPORT_RETENTION_SECONDS', 7200 );
}

if ( ! defined( 'ESSE_EXPORT_START_TIMEOUT_SECONDS' ) ) {
	define( 'ESSE_EXPORT_START_TIMEOUT_SECONDS', 30 );
}

// Define how long administrators are warned before the files that version 2.1.0 left behind are deleted.
if ( ! defined( 'ESSE_LEGACY_EXPORT_NOTICE_SECONDS' ) ) {
	define( 'ESSE_LEGACY_EXPORT_NOTICE_SECONDS', 604800 );
}

if ( ! defined( 'ESSE_DEFAULT_PROCESS_TERMINATION_GRACE_MILLISECONDS' ) ) {
	define( 'ESSE_DEFAULT_PROCESS_TERMINATION_GRACE_MILLISECONDS', 2000 );
}

if ( ! defined( 'ESSE_DEFAULT_PROCESS_FORCE_GRACE_MILLISECONDS' ) ) {
	define( 'ESSE_DEFAULT_PROCESS_FORCE_GRACE_MILLISECONDS', 2000 );
}

// Define plugin file constant for use in included files.
if ( ! defined( 'ESSE_PLUGIN_FILE' ) ) {
	define( 'ESSE_PLUGIN_FILE', __FILE__ );
}

/**
 * WordPress and PHP runtime dependencies.
 *
 * WordPress supplies WP_Error; PHP supplies the other classes below when the
 * required extensions are enabled. Archive requirements are checked before
 * export work begins. These global classes do not need namespace imports.
 *
 * Runtime classes used:
 *
 * @see WP_Error - WordPress error handling class
 * @see WP_CLI - WP-CLI's command registry, when WP-CLI runs WordPress
 * @see ZipArchive - PHP ZipArchive class
 * @see RecursiveIteratorIterator - PHP SPL iterator
 * @see RecursiveDirectoryIterator - PHP SPL directory iterator
 * @see RecursiveCallbackFilterIterator - PHP SPL filter iterator
 * @see SplFileInfo - PHP SPL file information class
 * @see RuntimeException - PHP runtime exception class
 * @see Exception - PHP base exception class
 */

// Load plugin components.
require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/admin-page.php';
require_once __DIR__ . '/includes/lease.php';
require_once __DIR__ . '/includes/process.php';
require_once __DIR__ . '/includes/export.php';
require_once __DIR__ . '/includes/background.php';
require_once __DIR__ . '/includes/tar.php';
require_once __DIR__ . '/includes/archive.php';
require_once __DIR__ . '/includes/cleanup.php';
require_once __DIR__ . '/includes/legacy-exports.php';
require_once __DIR__ . '/includes/download.php';

/**
 * Initialize the EngineScript Site Exporter plugin.
 *
 * This function is hooked to 'plugins_loaded' to ensure that all other plugins
 * and WordPress core functions are available before initializing this plugin.
 * This prevents load order issues and conflicts with other plugins.
 *
 * @since 1.8.5
 * @SuppressWarnings("PHPMD.StaticAccess") WP-CLI offers only static methods.
 */
function esse_init_plugin(): void {
	// Hook single-site and multisite Network Admin menu creation.
	add_action( 'admin_menu', 'esse_admin_menu' );
	add_action( 'network_admin_menu', 'esse_network_admin_menu' );

	// Hook admin assets.
	add_action( 'admin_enqueue_scripts', 'esse_enqueue_admin_assets' );

	// Hook export handler.
	add_action( 'admin_post_sse_export_site', 'esse_handle_export' );
	add_action( 'wp_ajax_sse_export_status', 'esse_handle_export_status' );

	// The command that runs an export apart from the web request.
	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		WP_CLI::add_command(
			'esse-run-export',
			'esse_run_export_command',
			[ 'shortdesc' => 'Runs an export that the Site Exporter page prepared. The page starts this command itself.' ]
		);
	}

	// Hook scheduled deletion handler.
	add_action( 'sse_delete_export_file', 'esse_delete_export_file_handler' );

	// Hook bulk cleanup handler.
	add_action( 'sse_bulk_cleanup_exports', 'esse_bulk_cleanup_exports_handler' );

	// Hook independent stale-export recovery and recurring housekeeping.
	add_action( 'sse_recover_expired_export', 'esse_recover_expired_export_handler' );
	add_action( 'sse_export_housekeeping', 'esse_export_housekeeping_handler' );
	esse_schedule_export_housekeeping();

	// Hook secure download handler.
	add_action( 'admin_post_sse_secure_download', 'esse_handle_secure_download' );

	// Hook export deletion handler.
	add_action( 'admin_post_sse_delete_export', 'esse_handle_export_deletion' );

	// Hook the warning about files that version 2.1.0 left behind, and their removal.
	add_action( 'load-plugins.php', 'esse_add_legacy_export_notices_to_plugins_screen' );
	add_action( 'admin_post_sse_remove_legacy_exports', 'esse_handle_legacy_export_removal' );
	add_action( 'sse_remove_legacy_exports', 'esse_remove_legacy_exports_handler' );
}

/**
 * Removes exports, scheduled events, and the lease when the plugin is deactivated.
 *
 * An inactive plugin cannot delete an archive, so nothing may be left for it
 * to delete.
 *
 * @since 2.1.1
 * @param bool $_network_wide Whether the plugin is being deactivated network-wide.
 * @SuppressWarnings("PHPMD.BooleanArgumentFlag") WordPress passes this flag to a deactivation callback.
 */
function esse_deactivate_plugin( bool $_network_wide = false ): void {
	if ( $_network_wide ) {
		esse_log( 'The exporter is being deactivated in the current network context.', 'info' );
	}

	esse_remove_plugin_runtime_state();
}

/**
 * Registers the uninstall callback when the plugin is activated.
 *
 * @since 2.1.1
 * @param bool $_network_wide Whether the plugin is being activated network-wide.
 * @SuppressWarnings("PHPMD.BooleanArgumentFlag") WordPress passes this flag to an activation callback.
 */
function esse_activate_plugin( bool $_network_wide = false ): void {
	unset( $_network_wide );
	esse_register_uninstall_callback();
}

// Initialize the plugin when all plugins are loaded.
add_action( 'plugins_loaded', 'esse_init_plugin' );
register_activation_hook( ESSE_PLUGIN_FILE, 'esse_activate_plugin' );
register_deactivation_hook( ESSE_PLUGIN_FILE, 'esse_deactivate_plugin' );
