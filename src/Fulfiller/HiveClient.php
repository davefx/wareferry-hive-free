<?php
/**
 * Hive API client.
 *
 * @package Wareferry\Hive
 */

namespace Wareferry\Hive\Fulfiller;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use Wareferry\Hive\Core\Fulfilment\ApiException;
use Wareferry\Hive\Core\Fulfilment\CancelsOrdersInterface;
use Wareferry\Hive\Core\Fulfilment\Dto\ApiError;
use Wareferry\Hive\Core\Fulfilment\Dto\OrderStatus;
use Wareferry\Hive\Core\Fulfilment\Dto\OutboundOrderRequest;
use Wareferry\Hive\Core\Fulfilment\Dto\ProductRegistration;
use Wareferry\Hive\Core\Fulfilment\Dto\ShippedBatch;
use Wareferry\Hive\Core\Fulfilment\Dto\StockBatch;
use Wareferry\Hive\Core\Fulfilment\Dto\TrackingEvent;
use Wareferry\Hive\Core\Fulfilment\Dto\Warehouse;
use Wareferry\Hive\Core\Fulfilment\FulfilmentClientInterface;
use Wareferry\Hive\Core\Fulfilment\ListsWarehousesInterface;
use Wareferry\Hive\Core\Fulfilment\RegistersProductsInterface;
use Wareferry\Hive\Core\Fulfilment\ReportsBatchStockInterface;
use Wareferry\Hive\Core\Fulfilment\ReportsShippedBatchesInterface;
use Wareferry\Hive\Core\Fulfilment\TrackingStatusMap;
use Wareferry\Hive\Fulfiller\Api\Endpoints;
use Wareferry\Hive\Fulfiller\Api\HiveTransport;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text; every place that shows one escapes it there.

/**
 * Maps the core's DTOs to Hive's Merchant API v2 (docs/HIVE-API-SPEC.md).
 *
 * Orders are created in the merchant's "Hive API" sales channel and found again by our
 * reference with GET /orders/by_merchant_order_id, because `merchant_order_id` is unique only
 * within a sales channel. Hive has no shipping-service list and no cost quote, so this client
 * does not implement ListsServicesInterface or EstimatesCostInterface.
 */
final class HiveClient implements FulfilmentClientInterface, CancelsOrdersInterface, ListsWarehousesInterface, ReportsBatchStockInterface, ReportsShippedBatchesInterface, RegistersProductsInterface {

	/**
	 * Warehouse code meaning "every Hive warehouse": Hive picks the warehouse that ships an
	 * order (an order has no warehouse field), and stock is read as the network total.
	 */
	public const ANY_WAREHOUSE = 'any';

	/**
	 * Delivery service code meaning "no carrier preference": `carrier_preference` is not sent.
	 */
	public const ANY_CARRIER = 'any';

	/**
	 * Longest reference sent. Hive documents no maximum for `merchant_order_id` (minLength 1),
	 * so this is the core's own limit.
	 */
	public const MAX_REFERENCE_LENGTH = 50;

	/**
	 * `financial_status` values Hive accepts (OrderFinancialStatus).
	 */
	private const FINANCIAL_STATUSES = array( 'failed', 'paid', 'pending', 'refunded' );

	/**
	 * Most pages read in one listing, as a guard against a loop.
	 */
	private const MAX_PAGES = 100;

	/**
	 * SKU codes per `sku_code[in]` filter, to keep URLs short.
	 */
	private const SKU_CHUNK = 50;

	/**
	 * Order `fulfillment_status` => acceptance state.
	 */
	private const ORDER_STATES = array(
		'waiting_for_picking' => OrderStatus::STATE_ACCEPTED,
		'processing'          => OrderStatus::STATE_ACCEPTED,
		'partially_shipped'   => OrderStatus::STATE_ACCEPTED,
		'shipped'             => OrderStatus::STATE_ACCEPTED,
		'on_hold'             => OrderStatus::STATE_EXCEPTION,
		'payment_pending'     => OrderStatus::STATE_EXCEPTION,
		'cancelled'           => OrderStatus::STATE_FAILED,
		'ignored'             => OrderStatus::STATE_FAILED,
	);

	/**
	 * Why an order is not moving, by `fulfillment_status`.
	 */
	private const REASONS = array(
		'on_hold'         => 'Hive has put the order on hold.',
		'payment_pending' => 'Hive is waiting for payment confirmation of this order.',
		'cancelled'       => 'The order is cancelled at Hive.',
		'ignored'         => 'Hive will not fulfil this order (status "ignored").',
	);

	/**
	 * Transport.
	 *
	 * @var HiveTransport
	 */
	private HiveTransport $transport;

	/**
	 * Tracking status map.
	 *
	 * @var TrackingStatusMap
	 */
	private TrackingStatusMap $tracking_map;

	/**
	 * Sales channel in use, once known.
	 *
	 * @var int
	 */
	private int $channel = 0;

	/**
	 * Whether the recipient's email is sent (optional for Hive).
	 *
	 * @var bool
	 */
	private bool $send_email;

	/**
	 * Whether the recipient's phone is sent (optional for Hive).
	 *
	 * @var bool
	 */
	private bool $send_phone;

	/**
	 * Constructor.
	 *
	 * @param HiveTransport          $transport    Transport.
	 * @param bool                   $send_email   Whether to send the recipient's email.
	 * @param bool                   $send_phone   Whether to send the recipient's phone.
	 * @param TrackingStatusMap|null $tracking_map Tracking map; defaults to Hive's delivery statuses.
	 */
	public function __construct( HiveTransport $transport, bool $send_email = false, bool $send_phone = false, ?TrackingStatusMap $tracking_map = null ) {
		$this->transport    = $transport;
		$this->send_email   = $send_email;
		$this->send_phone   = $send_phone;
		$this->tracking_map = $tracking_map ?? TrackingCodes::map();
	}

	/**
	 * Checks the API key and finds the sales channel orders go to.
	 *
	 * @throws ApiException When the key or the sales channel fail.
	 */
	public function test_connection(): void {
		$this->channel = 0;
		$this->sales_channel();
	}

	/**
	 * The sales channel orders are created in: the configured one (checked against the list),
	 * else the merchant's only sales channel. With several and none configured, the merchant
	 * has to choose, because the API does not say which one is the "Hive API" channel.
	 *
	 * @throws ApiException When the channel is unknown, or ambiguous.
	 */
	public function sales_channel(): int {
		if ( $this->channel > 0 ) {
			return $this->channel;
		}

		$configured = $this->transport->credentials()->get_sales_channel_id();
		$channels   = array();

		foreach ( $this->list_all( Endpoints::PATH_SALES_CHANNELS, array( 'limit' => Endpoints::MAX_PAGE_SIZE ) ) as $channel ) {
			if ( isset( $channel['id'] ) && is_numeric( $channel['id'] ) ) {
				$channels[ (int) $channel['id'] ] = $channel;
			}
		}

		if ( $configured > 0 ) {
			if ( ! isset( $channels[ $configured ] ) ) {
				throw new ApiException( new ApiError( ApiError::CODE_CONFIGURATION, sprintf( 'Hive has no sales channel %d for this API key. %s', $configured, self::describe_channels( $channels ) ) ) );
			}

			$this->channel = $configured;

			return $configured;
		}

		if ( 1 !== count( $channels ) ) {
			throw new ApiException( new ApiError( ApiError::CODE_CONFIGURATION, sprintf( 'Enter the ID of your "Hive API" sales channel in the settings. %s', self::describe_channels( $channels ) ) ) );
		}

		$this->channel = (int) array_key_first( $channels );

		return $this->channel;
	}

	/**
	 * The channels, for an error message.
	 *
	 * @param array<int, array<mixed>> $channels Channels by id.
	 */
	private static function describe_channels( array $channels ): string {
		if ( array() === $channels ) {
			return 'Hive lists no sales channel for this key: set up the Hive API sales channel in the Hive app first.';
		}

		$list = array();

		foreach ( $channels as $id => $channel ) {
			$details = array_filter( array( self::text( $channel, 'name' ), self::text( $channel, 'type' ) ) );
			$list[]  = $id . ( array() !== $details ? ' (' . implode( ', ', $details ) . ')' : '' );
		}

		return sprintf( 'Sales channels: %s.', implode( '; ', $list ) );
	}

	/**
	 * Sends an order (POST /orders).
	 *
	 * Only what shipping needs is sent: the recipient's name and address, the email and phone
	 * only when the merchant turned them on (Hive does not require them), each line's SKU code,
	 * quantity and unit price (Hive recommends prices for customs and return labels), the
	 * currency and when the order was placed. The order type is left to the sales channel.
	 *
	 * `financial_status` is sent as `paid`. Hive does not document what it assumes when the
	 * field is missing, and an order its sales channel reports as pending waits in
	 * `payment_pending`, which this plugin has no call to release. The store sends an order once
	 * it is ready to ship (the automatic send is meant for "Processing", i.e. paid), so the order
	 * is paid from the warehouse's point of view. A `financial_status` in the request's extra
	 * fields (set through the outbound request filter) takes precedence when Hive accepts it.
	 *
	 * Hive answers 409 when the sales channel already has the reference. The order is then looked
	 * up: if it exists, an earlier attempt created it and this one counts as done.
	 *
	 * @param OutboundOrderRequest $request The order.
	 * @throws ApiException When Hive rejects it.
	 */
	public function create_outbound_order( OutboundOrderRequest $request ): void {
		$channel = $this->sales_channel();

		try {
			$this->transport->call( 'POST', Endpoints::PATH_ORDERS, array(), self::order_body( $request, $channel, $this->send_email, $this->send_phone ) );
		} catch ( ApiException $e ) {
			if ( 409 === $e->get_error()->get_http_status() && null !== $this->find_order( $request->get_reference() ) ) {
				return;
			}

			throw $e;
		}
	}

	/**
	 * Request body for an order (OrderCreate).
	 *
	 * @param OutboundOrderRequest $request    The order.
	 * @param int                  $channel    Sales channel id.
	 * @param bool                 $send_email Whether to include the email.
	 * @param bool                 $send_phone Whether to include the phone.
	 * @return array<string, mixed>
	 */
	public static function order_body( OutboundOrderRequest $request, int $channel, bool $send_email = false, bool $send_phone = false ): array {
		$recipient = $request->get_recipient();
		$currency  = strtoupper( $request->get_currency() );
		$priced    = 1 === preg_match( '/^[A-Z]{3}$/', $currency );
		$items     = array();
		$number    = 0;

		foreach ( $request->get_lines() as $line ) {
			$item = array(
				'merchant_item_id' => (string) ++$number,
				'sku_code'         => $line->get_sku(),
				'quantity'         => $line->get_quantity(),
			);

			if ( $priced && null !== $line->get_unit_price() ) {
				$item['price_per_unit_in_cents'] = max( 0, (int) round( $line->get_unit_price() * 100 ) );
			}

			$items[] = $item;
		}

		$name = '' !== $recipient->get_name() ? $recipient->get_name() : $recipient->get_company();

		$body = array(
			'merchant_order_id'   => $request->get_reference(),
			'sales_channel_id'    => $channel,
			'external_created_at' => $request->get_ordered_at()->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' ),
			'shipping_address'    => self::filled(
				array(
					'full_name'              => $name,
					'company'                => $recipient->get_company(),
					'line1'                  => $recipient->get_address_1(),
					'line2'                  => $recipient->get_address_2(),
					'city'                   => $recipient->get_city(),
					'postal_code'            => $recipient->get_postcode(),
					'province_or_state_code' => $recipient->get_state(),
					'country_code'           => strtoupper( $recipient->get_country() ),
					'email'                  => $send_email ? $recipient->get_email() : '',
					'phone'                  => $send_phone ? $recipient->get_phone() : '',
				)
			),
			'items'               => $items,
		);

		$financial                = $request->get_extra()['financial_status'] ?? '';
		$body['financial_status'] = is_string( $financial ) && in_array( $financial, self::FINANCIAL_STATUSES, true ) ? $financial : 'paid';

		if ( $priced ) {
			$body['currency'] = $currency;
		}

		$carrier = trim( $request->get_service_code() );

		if ( '' !== $carrier && self::ANY_CARRIER !== strtolower( $carrier ) ) {
			$body['carrier_preference'] = $carrier;
		}

		return $body;
	}

	/**
	 * Acceptance state of the order, from its fulfillment status and, once something shipped,
	 * its shipments' tracking numbers.
	 *
	 * @param string $reference Merchant order reference.
	 * @throws ApiException When the order is unknown or the call fails.
	 */
	public function get_order_status( string $reference ): OrderStatus {
		$order   = $this->require_order( $reference );
		$status  = self::text( $order, 'fulfillment_status' );
		$state   = self::ORDER_STATES[ $status ] ?? OrderStatus::STATE_UNKNOWN;
		$reasons = isset( self::REASONS[ $status ] ) ? array( self::REASONS[ $status ] ) : array();

		if ( ! empty( $order['has_blocking_issues'] ) && OrderStatus::STATE_FAILED !== $state ) {
			$state     = OrderStatus::STATE_EXCEPTION;
			$reasons[] = 'Hive reports an unresolved issue that blocks fulfilment. See the order in the Hive app.';
		}

		$tracking = array();
		$shipped  = array();

		if ( in_array( $status, array( 'partially_shipped', 'shipped' ), true ) ) {
			foreach ( $this->shipments( $order ) as $shipment ) {
				if ( 'cancelled' === self::text( $shipment, 'status' ) ) {
					continue;
				}

				$shipped[] = self::text( $shipment, 'id' );

				if ( '' !== self::text( $shipment, 'tracking_number' ) ) {
					$tracking[] = self::text( $shipment, 'tracking_number' );
				}
			}
		}

		return new OrderStatus( $reference, $state, self::text( $order, 'id' ), $shipped, $tracking, implode( ' ', $reasons ) );
	}

	/**
	 * Tracking of every shipment of the order, oldest first. Hive keeps no event history: a
	 * shipment has its shipping time, its current delivery status and, once delivered, the
	 * delivery time. So each shipment gives one "shipped" event and one event for its current
	 * delivery status.
	 *
	 * @param string $reference Merchant order reference.
	 * @return TrackingEvent[]
	 * @throws ApiException When the order is unknown or the call fails.
	 */
	public function get_tracking( string $reference ): array {
		$events = array();

		foreach ( $this->shipments( $this->require_order( $reference ) ) as $shipment ) {
			$number  = self::text( $shipment, 'tracking_number' );
			$carrier = self::text( $shipment, 'shipment_provider' );
			$shipped = self::date( self::text( $shipment, 'shipped_at' ) );

			if ( null === $shipped || 'cancelled' === self::text( $shipment, 'status' ) ) {
				continue;
			}

			$description = trim( 'Shipped from the Hive warehouse' . ( '' !== $carrier ? ' with ' . $carrier : '' ) . '.' );
			$events[]    = new TrackingEvent( $shipped, $this->tracking_map->status_for( TrackingCodes::SHIPPED ), $description, '', TrackingCodes::SHIPPED, $number );

			$delivery = self::text( $shipment, 'delivery_status' );

			if ( '' === $delivery ) {
				continue;
			}

			$status = $this->tracking_map->status_for( $delivery );
			$when   = TrackingEvent::STATUS_DELIVERED === $status ? self::date( self::text( $shipment, 'delivered_at' ) ) : null;
			$when   = $when ?? self::date( self::text( $shipment, 'updated_at' ) );

			if ( null === $when || $when < $shipped ) {
				$when = $shipped;
			}

			$events[] = new TrackingEvent( $when, $status, ucfirst( str_replace( '_', ' ', $delivery ) ), '', $delivery, $number );
		}

		usort(
			$events,
			static function ( TrackingEvent $a, TrackingEvent $b ): int {
				return $a->get_occurred_at() <=> $b->get_occurred_at();
			}
		);

		return $events;
	}

	/**
	 * Cancels the order at Hive (PUT /orders/{id}/cancel). Hive refuses with 422 when the order
	 * can no longer be cancelled; an answer that is not `cancelled` is a refusal too.
	 *
	 * @param string $reference Merchant order reference.
	 * @throws ApiException When the order is unknown or can no longer be cancelled.
	 */
	public function cancel_outbound_order( string $reference ): void {
		$order = $this->require_order( $reference );

		if ( 'cancelled' === self::text( $order, 'fulfillment_status' ) ) {
			return;
		}

		try {
			$answer = $this->transport->call( 'PUT', sprintf( Endpoints::PATH_ORDER_CANCEL, (int) ( $order['id'] ?? 0 ) ) );
		} catch ( ApiException $e ) {
			if ( in_array( $e->get_error()->get_http_status(), array( 409, 422 ), true ) ) {
				throw new ApiException( new ApiError( ApiError::CODE_NOT_CANCELLABLE, $e->get_error()->get_message(), $e->get_error()->get_http_status() ), $e );
			}

			throw $e;
		}

		$status = self::text( $answer, 'fulfillment_status' );

		if ( '' !== $status && 'cancelled' !== $status ) {
			throw new ApiException( new ApiError( ApiError::CODE_NOT_CANCELLABLE, sprintf( 'Hive did not cancel the order; its status is "%s".', $status ) ) );
		}
	}

	/**
	 * Warehouses available to the merchant (GET /warehouses), after "every warehouse". Orders
	 * carry no warehouse, so the choice only scopes stock.
	 *
	 * @return Warehouse[]
	 * @throws ApiException When the call fails.
	 */
	public function list_warehouses(): array {
		$warehouses = array( new Warehouse( self::ANY_WAREHOUSE, __( 'All Hive warehouses (Hive chooses the one that ships)', 'wareferry-for-hive' ), '' ) );

		foreach ( $this->list_all( Endpoints::PATH_WAREHOUSES, array( 'limit' => Endpoints::MAX_PAGE_SIZE ) ) as $warehouse ) {
			if ( ! isset( $warehouse['id'] ) || ! is_numeric( $warehouse['id'] ) ) {
				continue;
			}

			$name    = self::text( $warehouse, 'name' );
			$city    = self::text( $warehouse, 'city' );
			$country = strtoupper( self::text( $warehouse, 'country' ) );
			$country = 1 === preg_match( '/^[A-Z]{2}$/', $country ) ? $country : '';

			if ( '' !== $city && false === stripos( $name, $city ) ) {
				$name .= ' (' . $city . ')';
			}

			$warehouses[] = new Warehouse( (string) (int) $warehouse['id'], $name, $country );
		}

		return $warehouses;
	}

	/**
	 * Stock per inventory batch (GET /skus, `inventory_batches`), or one batch without a number
	 * for SKUs without batch tracking.
	 *
	 * Hive reports `available` and `reserved` per SKU (and per warehouse), but per batch only the
	 * units stocked, blocked and on picks. So a batch's available units are its stocked units
	 * minus blocked and picked ones (none when the batch is blocked), and any excess over the
	 * SKU's available units is taken as reserved from the batches Hive would pick first (its
	 * `batch_priority`: earliest expiry, or earliest production).
	 *
	 * @param string   $warehouse_code Warehouse id, or ANY_WAREHOUSE for the whole network.
	 * @param string[] $skus           SKUs to report; empty for all.
	 * @return StockBatch[]
	 * @throws ApiException When a call fails.
	 */
	public function list_stock_batches( string $warehouse_code, array $skus = array() ): array {
		$warehouse = ctype_digit( $warehouse_code ) ? (int) $warehouse_code : 0;
		$batches   = array();

		foreach ( $this->skus( $skus ) as $sku ) {
			foreach ( self::sku_batches( $sku, $warehouse_code, $warehouse ) as $batch ) {
				$batches[] = $batch;
			}
		}

		return $batches;
	}

	/**
	 * SKU rows from Hive: every SKU, or the ones asked for.
	 *
	 * @param string[] $codes SKU codes; empty for all.
	 * @return array<int, array<mixed>>
	 * @throws ApiException When a call fails.
	 */
	private function skus( array $codes ): array {
		if ( array() === $codes ) {
			return $this->list_all( Endpoints::PATH_SKUS, array( 'limit' => Endpoints::MAX_PAGE_SIZE ), true );
		}

		$wanted = array();
		$single = array();

		foreach ( array_unique( array_filter( array_map( 'strval', $codes ) ) ) as $code ) {
			// A comma would split the code in the comma-separated filter.
			if ( false === strpos( $code, ',' ) ) {
				$wanted[] = $code;
			} else {
				$single[] = $code;
			}
		}

		$rows = array();

		foreach ( array_chunk( $wanted, self::SKU_CHUNK ) as $chunk ) {
			foreach ( $this->list_all(
				Endpoints::PATH_SKUS,
				array(
					'sku_code[in]' => $chunk,
					'limit'        => Endpoints::MAX_PAGE_SIZE,
				),
				true
			) as $row ) {
				if ( in_array( self::text( $row, 'sku_code' ), $chunk, true ) ) {
					$rows[] = $row;
				}
			}
		}

		foreach ( $single as $code ) {
			$row = $this->find_sku( $code );

			if ( null !== $row ) {
				$rows[] = $row;
			}
		}

		return $rows;
	}

	/**
	 * Stock batches of one SKU in the warehouse (or the network).
	 *
	 * @param array<mixed> $sku            SKU row.
	 * @param string       $warehouse_code Warehouse code as configured.
	 * @param int          $warehouse      Warehouse id, or 0 for the network.
	 * @return StockBatch[]
	 * @throws ApiException When the SKU comes without the inventory the warehouse needs.
	 */
	private static function sku_batches( array $sku, string $warehouse_code, int $warehouse ): array {
		$code = self::text( $sku, 'sku_code' );

		if ( '' === $code || 'deleted' === self::text( $sku, 'status' ) ) {
			return array();
		}

		// Both are documented on every Sku. Read as zero, a missing one would empty the store's
		// stock; a warehouse absent from the per-warehouse list does hold none of the SKU.
		$field = $warehouse > 0 ? 'inventory_per_warehouse' : 'inventory';

		if ( ! is_array( $sku[ $field ] ?? null ) ) {
			throw new ApiException( new ApiError( ApiError::CODE_UNKNOWN, sprintf( 'Hive answered SKU %s without its %s.', $code, $field ) ) );
		}

		$inventory = $sku['inventory'] ?? array();

		if ( $warehouse > 0 ) {
			$inventory = array();
			foreach ( self::rows( $sku['inventory_per_warehouse'] ) as $row ) {
				if ( (int) ( $row['warehouse_id'] ?? 0 ) === $warehouse ) {
					$inventory = $row;
				}
			}
		}

		$available = max( 0, (int) ( $inventory['available'] ?? 0 ) );
		$stocked   = max( 0, (int) ( $inventory['stocked'] ?? 0 ) );
		$reserved  = max( 0, (int) ( $inventory['reserved'] ?? 0 ) );
		$lots      = array();

		foreach ( self::rows( $sku['inventory_batches'] ?? null ) as $batch ) {
			if ( 'archived' === self::text( $batch, 'status' ) ) {
				continue;
			}

			$units = array(
				'stocked'  => 0,
				'blocked'  => 0,
				'outbound' => 0,
			);

			foreach ( self::rows( $batch['stocked_quantities'] ?? null ) as $row ) {
				if ( $warehouse > 0 && (int) ( $row['warehouse_id'] ?? 0 ) !== $warehouse ) {
					continue;
				}

				foreach ( array_keys( $units ) as $key ) {
					$units[ $key ] += max( 0, (int) ( $row[ $key ] ?? 0 ) );
				}
			}

			if ( $units['stocked'] <= 0 ) {
				continue;
			}

			$lots[] = array(
				'batch'      => $batch,
				'stocked'    => $units['stocked'],
				'pickable'   => ! empty( $batch['blocked'] ) ? 0 : max( 0, $units['stocked'] - $units['blocked'] - $units['outbound'] ),
				'expiry'     => self::date( self::text( $batch, 'expiry_date' ) ),
				'production' => self::date( self::text( $batch, 'production_date' ) ),
			);
		}

		if ( array() === $lots ) {
			if ( $stocked <= 0 && $available <= 0 ) {
				return array();
			}

			return array( new StockBatch( $code, $warehouse_code, '', StockBatch::QUALITY_GOOD, StockBatch::SHELF_LIFE_UNKNOWN, null, null, '', $available, $stocked, $reserved ) );
		}

		$settings      = is_array( $sku['effective_inventory_batch_settings'] ?? null ) ? $sku['effective_inventory_batch_settings'] : array();
		$by_production = 'first_produced_first_out' === self::text( $settings, 'batch_priority' );

		usort(
			$lots,
			static function ( array $a, array $b ) use ( $by_production ): int {
				$key = $by_production ? 'production' : 'expiry';

				if ( null === $a[ $key ] || null === $b[ $key ] ) {
					return ( null === $a[ $key ] ? 1 : 0 ) <=> ( null === $b[ $key ] ? 1 : 0 );
				}

				return $a[ $key ] <=> $b[ $key ];
			}
		);

		$excess = max( 0, array_sum( array_column( $lots, 'pickable' ) ) - $available );
		$out    = array();

		foreach ( $lots as $lot ) {
			$held    = min( $excess, $lot['pickable'] );
			$excess -= $held;
			$batch   = $lot['batch'];
			$reason  = self::text( $batch, 'block_reason' );
			$shelf   = 'expiry_date_reached' === $reason ? StockBatch::SHELF_LIFE_EXPIRED : ( 'expiry_window' === $reason ? StockBatch::SHELF_LIFE_DEADLINE : StockBatch::SHELF_LIFE_UNKNOWN );

			$out[] = new StockBatch(
				$code,
				$warehouse_code,
				self::text( $batch, 'name' ),
				StockBatch::QUALITY_GOOD,
				$shelf,
				$lot['expiry'],
				$lot['production'],
				self::text( $batch, 'lot_number' ),
				$lot['pickable'] - $held,
				$lot['stocked'],
				$held
			);
		}

		return $out;
	}

	/**
	 * Batches each line was shipped from (shipments' `items[].batches`).
	 *
	 * @param string $reference      Merchant order reference.
	 * @param string $warehouse_code Unused: Hive reports per shipment.
	 * @return ShippedBatch[]
	 * @throws ApiException When the order is unknown or the call fails.
	 */
	public function shipped_batches( string $reference, string $warehouse_code ): array {
		$batches = array();

		foreach ( $this->shipments( $this->require_order( $reference ) ) as $shipment ) {
			if ( 'cancelled' === self::text( $shipment, 'status' ) ) {
				continue;
			}

			foreach ( self::rows( $shipment['items'] ?? null ) as $item ) {
				$sku = self::text( is_array( $item['sku'] ?? null ) ? $item['sku'] : array(), 'sku_code' );

				foreach ( self::rows( $item['batches'] ?? null ) as $batch ) {
					$batches[] = new ShippedBatch( $sku, self::text( $batch, 'name' ), self::date( self::text( $batch, 'expiry_date' ) ), '', (int) ( $batch['quantity'] ?? 0 ) );
				}
			}
		}

		return $batches;
	}

	/**
	 * Registers the product (POST /skus) unless Hive already has its SKU code, and returns Hive's
	 * SKU id. Hive takes the weight in kilograms, one barcode, the origin country, the HS code
	 * and an image URL; it has no dimension fields. A shelf life turns on batch tracking.
	 *
	 * @param ProductRegistration $product The product.
	 * @throws ApiException When Hive rejects it.
	 */
	public function register_product( ProductRegistration $product ): string {
		$data     = $product->to_array();
		$existing = $this->find_sku( $data['sku'] );

		if ( null !== $existing ) {
			return self::text( $existing, 'id' );
		}

		$body = self::filled(
			array(
				'sku_code'               => $data['sku'],
				'name'                   => $data['name'],
				'barcode'                => $data['barcodes'][0] ?? '',
				'weight_in_kg'           => $data['weight_kg'] > 0 ? round( $data['weight_kg'], 3 ) : null,
				'country_code_of_origin' => 1 === preg_match( '/^[A-Z]{2}$/', $data['origin_country'] ) ? $data['origin_country'] : '',
				'hs_code'                => (string) preg_replace( '/[^0-9]/', '', $data['hs_code'] ),
				'image_url'              => $data['images'][0] ?? '',
			)
		);

		if ( $data['shelf_life_days'] > 0 ) {
			$body['batch_tracking_enabled'] = true;
		}

		try {
			$created = $this->transport->call( 'POST', Endpoints::PATH_SKUS, array(), $body );
		} catch ( ApiException $e ) {
			$again = 409 === $e->get_error()->get_http_status() ? $this->find_sku( $data['sku'] ) : null;

			if ( null !== $again ) {
				return self::text( $again, 'id' );
			}

			throw $e;
		}

		return self::text( $created, 'id' );
	}

	/**
	 * One SKU by its code (GET /skus/by_sku_code), or null when Hive has none.
	 *
	 * @param string $code SKU code.
	 * @return array<mixed>|null
	 * @throws ApiException When the call fails.
	 */
	private function find_sku( string $code ): ?array {
		try {
			$row = $this->transport->call( 'GET', Endpoints::PATH_SKU_BY_CODE, array( 'sku_code' => $code ) );
		} catch ( ApiException $e ) {
			if ( ApiError::CODE_NOT_FOUND === $e->get_error()->get_code() ) {
				return null;
			}

			throw $e;
		}

		// Never "not found" on a 200: the SKU would be left out and its stock read as zero.
		if ( self::text( $row, 'sku_code' ) !== $code ) {
			throw new ApiException( new ApiError( ApiError::CODE_UNKNOWN, 'Hive answered the SKU lookup with a different or missing SKU code.' ) );
		}

		return $row;
	}

	/**
	 * Our order at Hive (GET /orders/by_merchant_order_id in our sales channel), or null.
	 *
	 * @param string $reference Merchant order reference.
	 * @return array<mixed>|null
	 * @throws ApiException When the call fails, or Hive answers for another reference.
	 */
	private function find_order( string $reference ): ?array {
		try {
			$order = $this->transport->call(
				'GET',
				Endpoints::PATH_ORDER_BY_REF,
				array(
					'sales_channel_id'  => $this->sales_channel(),
					'merchant_order_id' => $reference,
				)
			);
		} catch ( ApiException $e ) {
			if ( ApiError::CODE_NOT_FOUND === $e->get_error()->get_code() ) {
				return null;
			}

			throw $e;
		}

		// Never "not found" on a 200: the core would take the order as never received and a resend
		// could duplicate it. An answer for another reference is an error to look at instead.
		if ( self::text( $order, 'merchant_order_id' ) !== $reference ) {
			throw new ApiException( new ApiError( ApiError::CODE_UNKNOWN, 'Hive answered the order lookup with a different or missing order reference.' ) );
		}

		return $order;
	}

	/**
	 * Our order at Hive.
	 *
	 * @param string $reference Merchant order reference.
	 * @return array<mixed>
	 * @throws ApiException When it is unknown or the call fails.
	 */
	private function require_order( string $reference ): array {
		$order = $this->find_order( $reference );

		if ( null === $order ) {
			throw new ApiException( new ApiError( ApiError::CODE_NOT_FOUND, 'Hive has no order with this reference in this sales channel.' ) );
		}

		return $order;
	}

	/**
	 * Shipments of an order (GET /shipments?order_id[in]=…).
	 *
	 * @param array<mixed> $order Order.
	 * @return array<int, array<mixed>>
	 * @throws ApiException When a call fails.
	 */
	private function shipments( array $order ): array {
		$id = (int) ( $order['id'] ?? 0 );

		if ( $id <= 0 ) {
			return array();
		}

		$shipments = array();

		foreach ( $this->list_all(
			Endpoints::PATH_SHIPMENTS,
			array(
				'order_id[in]' => array( $id ),
				'limit'        => Endpoints::MAX_PAGE_SIZE,
			)
		) as $shipment ) {
			if ( (int) ( $shipment['order_id'] ?? 0 ) === $id ) {
				$shipments[] = $shipment;
			}
		}

		return $shipments;
	}

	/**
	 * Every item of a paged listing ({data, pagination: {next_page_url}}). An answer without
	 * that shape is an error, never an empty page.
	 *
	 * @param string                              $path     Path.
	 * @param array<string, scalar|array<scalar>> $query    Query.
	 * @param bool                                $complete Whether a listing longer than the
	 *                                                      page bound is an error instead of
	 *                                                      being cut there.
	 * @return array<int, array<mixed>>
	 * @throws ApiException When a call fails or an answer is not a listing.
	 */
	private function list_all( string $path, array $query, bool $complete = false ): array {
		$items  = array();
		$answer = $this->transport->call( 'GET', $path, $query );

		for ( $page = 0; $page < self::MAX_PAGES; $page++ ) {
			$data       = $answer['data'] ?? null;
			$pagination = $answer['pagination'] ?? null;

			if ( ! is_array( $data ) || ! is_array( $pagination ) || count( self::rows( $data ) ) !== count( $data ) ) {
				throw new ApiException( new ApiError( ApiError::CODE_UNKNOWN, 'Hive answered a listing without its data and pagination.' ) );
			}

			foreach ( self::rows( $data ) as $item ) {
				$items[] = $item;
			}

			$next = self::text( $pagination, 'next_page_url' );

			if ( '' === $next ) {
				break;
			}

			if ( self::MAX_PAGES - 1 === $page ) {
				if ( $complete ) {
					throw new ApiException( new ApiError( ApiError::CODE_UNKNOWN, sprintf( 'Hive listed more than %d pages.', self::MAX_PAGES ) ) );
				}

				break;
			}

			$answer = $this->transport->follow( $next );
		}

		return $items;
	}

	/**
	 * Rows that are arrays.
	 *
	 * @param mixed $value List.
	 * @return array<int, array<mixed>>
	 */
	private static function rows( $value ): array {
		return is_array( $value ) ? array_values( array_filter( $value, 'is_array' ) ) : array();
	}

	/**
	 * A scalar field as text.
	 *
	 * @param array<mixed> $row Row.
	 * @param string       $key Key.
	 */
	private static function text( array $row, string $key ): string {
		return isset( $row[ $key ] ) && is_scalar( $row[ $key ] ) && ! is_bool( $row[ $key ] ) ? trim( (string) $row[ $key ] ) : '';
	}

	/**
	 * A date, or null.
	 *
	 * @param string $value ISO 8601 date or date-time.
	 */
	private static function date( string $value ): ?DateTimeImmutable {
		if ( '' === $value ) {
			return null;
		}

		try {
			return new DateTimeImmutable( $value );
		} catch ( Exception $e ) {
			return null;
		}
	}

	/**
	 * The fields that are not empty.
	 *
	 * @param array<string, mixed> $fields Fields.
	 * @return array<string, mixed>
	 */
	private static function filled( array $fields ): array {
		return array_filter(
			$fields,
			static function ( $value ): bool {
				return '' !== $value && array() !== $value && null !== $value;
			}
		);
	}
}
