<?php
/**
 * The parts of WP-CLI that the plugin calls, for static analysis.
 *
 * @package EngineScript_Site_Exporter
 */

/**
 * WP-CLI's command registry.
 */
class WP_CLI {

	/**
	 * Registers a command.
	 *
	 * @param string                $name     Command name.
	 * @param callable              $callable Implementation.
	 * @param array<string, mixed>  $args     Registration arguments.
	 * @return bool
	 */
	public static function add_command( string $name, callable $callable, array $args = [] ): bool {}

	/**
	 * Prints an error and ends the command with exit code 1.
	 *
	 * @param string $message Message.
	 * @return never
	 */
	public static function error( string $message ): never {}
}
