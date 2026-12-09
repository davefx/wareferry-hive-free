<?php
/**
 * Hive credentials.
 *
 * @package Wareferry\Hive
 */

namespace Wareferry\Hive\Fulfiller\Auth;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text; every place that shows one escapes it there.

/**
 * The merchant's own Hive API key, the environment it belongs to and, optionally, the sales
 * channel orders are created in. Production keys come from the Hive app; staging keys only from
 * the merchant's Hive account manager.
 */
final class Credentials {

	public const ENV_STAGING    = 'staging';
	public const ENV_PRODUCTION = 'production';

	/**
	 * Environment.
	 *
	 * @var string
	 */
	private string $environment;

	/**
	 * API key.
	 *
	 * @var string
	 */
	private string $api_key;

	/**
	 * Sales channel id, or 0 to find it.
	 *
	 * @var int
	 */
	private int $sales_channel_id;

	/**
	 * Constructor.
	 *
	 * @param string $environment      One of the ENV_* constants.
	 * @param string $api_key          API key.
	 * @param int    $sales_channel_id Sales channel id, or 0.
	 * @throws InvalidArgumentException On an unknown environment.
	 */
	public function __construct( string $environment, string $api_key, int $sales_channel_id = 0 ) {
		if ( ! in_array( $environment, array( self::ENV_STAGING, self::ENV_PRODUCTION ), true ) ) {
			throw new InvalidArgumentException( 'Unknown Hive environment.' );
		}

		$this->environment      = $environment;
		$this->api_key          = trim( $api_key );
		$this->sales_channel_id = max( 0, $sales_channel_id );
	}

	/**
	 * Environment.
	 */
	public function get_environment(): string {
		return $this->environment;
	}

	/**
	 * API key.
	 */
	public function get_api_key(): string {
		return $this->api_key;
	}

	/**
	 * Sales channel id, or 0.
	 */
	public function get_sales_channel_id(): int {
		return $this->sales_channel_id;
	}

	/**
	 * Whether a key is set.
	 */
	public function is_complete(): bool {
		return '' !== $this->api_key;
	}
}
