<?php
/**
 * Hive fulfiller adapter.
 *
 * @package Wareferry\Hive
 */

namespace Wareferry\Hive\Fulfiller;

use Wareferry\Hive\Core\Fulfilment\FulfilmentClientInterface;
use Wareferry\Hive\Core\Fulfiller\FulfillerInterface;
use Wareferry\Hive\Core\Http\LoggingHttpClient;
use Wareferry\Hive\Core\Http\WpHttpClient;
use Wareferry\Hive\Core\Support\Logger;
use Wareferry\Hive\Fulfiller\Api\HiveTransport;
use Wareferry\Hive\Fulfiller\Auth\Credentials;

defined( 'ABSPATH' ) || exit;

/**
 * Plugs Hive into the shared core.
 */
final class HiveFulfiller implements FulfillerInterface {

	/**
	 * Fulfiller id.
	 */
	public function id(): string {
		return 'hive';
	}

	/**
	 * Fulfiller brand name.
	 */
	public function name(): string {
		return 'Hive';
	}

	/**
	 * Plugin name.
	 */
	public function plugin_name(): string {
		return 'Wareferry for Hive';
	}

	/**
	 * Hive documents no maximum for merchant_order_id, so the core's own limit applies.
	 */
	public function reference_max_length(): int {
		return HiveClient::MAX_REFERENCE_LENGTH;
	}

	/**
	 * Environment, API key, sales channel and the contact opt-ins.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function settings_fields(): array {
		return array(
			'hive_title'       => array(
				'title'       => __( 'Hive account', 'wareferry-for-hive' ),
				'type'        => 'title',
				'description' => __( 'In the Hive app, go to Settings → Sales channels, click Set up on the Hive API card and generate a key under API keys. Hive lets admins of merchants on Hive Pro+ generate keys; if the card shows Request instead of Set up, Hive has to enable it for you. Staging keys come only from your Hive account manager.', 'wareferry-for-hive' ),
			),
			'environment'      => array(
				'title'   => __( 'Environment', 'wareferry-for-hive' ),
				'type'    => 'select',
				'default' => Credentials::ENV_PRODUCTION,
				'options' => array(
					Credentials::ENV_PRODUCTION => __( 'Production', 'wareferry-for-hive' ),
					Credentials::ENV_STAGING    => __( 'Staging (testing, key from your account manager)', 'wareferry-for-hive' ),
				),
			),
			'api_key'          => array(
				'title'       => __( 'API key', 'wareferry-for-hive' ),
				'type'        => 'password',
				'description' => __( 'Deactivate it in Hive if you stop using the plugin. It gives access to every sales channel of your Hive account.', 'wareferry-for-hive' ),
			),
			'sales_channel_id' => array(
				'title'       => __( 'Hive API sales channel ID', 'wareferry-for-hive' ),
				'type'        => 'text',
				'description' => __( 'Orders are created in this sales channel. Leave it empty if your Hive account has only one; otherwise the connection test lists your sales channels with their IDs.', 'wareferry-for-hive' ),
			),
			'send_email'       => array(
				'title'       => __( 'Customer email', 'wareferry-for-hive' ),
				'type'        => 'checkbox',
				'label'       => __( 'Send it to Hive with each order', 'wareferry-for-hive' ),
				'default'     => 'no',
				'description' => __( 'Hive does not require it to ship an order. Leave it off unless you have agreed with Hive that it needs it.', 'wareferry-for-hive' ),
			),
			'send_phone'       => array(
				'title'       => __( 'Customer phone', 'wareferry-for-hive' ),
				'type'        => 'checkbox',
				'label'       => __( 'Send it to Hive with each order', 'wareferry-for-hive' ),
				'default'     => 'no',
				'description' => __( 'Hive does not need it to ship. Some carriers ask for a phone number, for example for international parcels or parcel points.', 'wareferry-for-hive' ),
			),
			'carrier_help'     => array(
				'title'       => __( 'Warehouse and carrier', 'wareferry-for-hive' ),
				'type'        => 'title',
				'description' => __( 'Hive chooses the warehouse that ships each order; the warehouse setting below only scopes the stock the plugin reads. Hive has no list of delivery services: as the delivery service, enter "any" to let Hive choose the carrier, or the name of your preferred carrier as Hive knows it (for example DHL or PostNL).', 'wareferry-for-hive' ),
			),
		);
	}

	/**
	 * Secret keys.
	 *
	 * @return string[]
	 */
	public function secret_fields(): array {
		return array( 'api_key' );
	}

	/**
	 * Builds the real client from the stored settings.
	 *
	 * @param array<string, string> $settings Stored settings and secrets.
	 * @param Logger                $logger   Logger for API traffic.
	 */
	public function create_client( array $settings, Logger $logger ): FulfilmentClientInterface {
		$environment = Credentials::ENV_STAGING === ( $settings['environment'] ?? '' ) ? Credentials::ENV_STAGING : Credentials::ENV_PRODUCTION;
		$channel     = (int) preg_replace( '/\D/', '', (string) ( $settings['sales_channel_id'] ?? '' ) );
		$http        = new LoggingHttpClient( new WpHttpClient( 'wareferry-for-hive/' . WFHIVE_VERSION ), $logger );

		return new HiveClient(
			new HiveTransport( new Credentials( $environment, $settings['api_key'] ?? '', $channel ), $http ),
			'yes' === ( $settings['send_email'] ?? 'no' ),
			'yes' === ( $settings['send_phone'] ?? 'no' )
		);
	}

	/**
	 * Words that identify Hive's own connector in a REST key description.
	 *
	 * @return string[]
	 */
	public function pull_connector_hints(): array {
		return array( 'hive' );
	}

	/**
	 * Where order data goes, for the privacy policy text.
	 */
	public function privacy_destination(): string {
		return __( 'the API servers of Hive Technologies GmbH (app.hive.app)', 'wareferry-for-hive' );
	}
}
