<?php
/**
 * Option names.
 *
 * @package Wareferry\Hive
 */

namespace Wareferry\Hive\Core\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Single place for every option the plugin stores, so uninstall can find them all.
 */
final class Options {

	/**
	 * Installed plugin version, used for upgrade routines.
	 */
	public const VERSION = 'wfhive_version';

	/**
	 * General settings (autoloaded: needed on admin order screens).
	 */
	public const SETTINGS = 'wfhive_settings';

	/**
	 * API secrets. Stored separately and never autoloaded.
	 */
	public const SECRETS = 'wfhive_secrets';

	/**
	 * Orders of the simulated warehouse (development only, never autoloaded).
	 */
	public const MOCK_ORDERS = 'wfhive_mock_orders';

	/**
	 * Every option name the plugin owns.
	 *
	 * @return string[]
	 */
	public static function all(): array {
		return array( self::VERSION, self::SETTINGS, self::SECRETS, self::MOCK_ORDERS );
	}
}
