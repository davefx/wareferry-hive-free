<?php
/**
 * Hive delivery statuses.
 *
 * @package Wareferry\Hive
 */

namespace Wareferry\Hive\Fulfiller;

use Wareferry\Hive\Core\Fulfilment\Dto\TrackingEvent;
use Wareferry\Hive\Core\Fulfilment\TrackingStatusMap;

defined( 'ABSPATH' ) || exit;

/**
 * Hive's `ShipmentDeliveryStatus` enum (docs/HIVE-API-SPEC.md, section 6.5) mapped to the core's
 * tracking statuses, plus `shipped`, the shipment status the client turns into the first event.
 * A value Hive adds later stays `unknown` and can be mapped with the tracking status filter.
 */
final class TrackingCodes {

	/**
	 * The shipment status used for the "left the warehouse" event.
	 */
	public const SHIPPED = 'shipped';

	/**
	 * Hive code => status.
	 */
	private const KNOWN = array(
		self::SHIPPED              => TrackingEvent::STATUS_PICKED_UP,
		'information_transmitted'  => TrackingEvent::STATUS_CREATED,
		'in_transit'               => TrackingEvent::STATUS_IN_TRANSIT,
		'out_for_delivery'         => TrackingEvent::STATUS_OUT_FOR_DELIVERY,
		'awaiting_customer_pickup' => TrackingEvent::STATUS_OUT_FOR_DELIVERY,
		'delivered'                => TrackingEvent::STATUS_DELIVERED,
		'action_required'          => TrackingEvent::STATUS_EXCEPTION,
		'failed_to_deliver'        => TrackingEvent::STATUS_EXCEPTION,
		'disposed_of'              => TrackingEvent::STATUS_EXCEPTION,
		'return_initiated'         => TrackingEvent::STATUS_RETURNED,
		'returned_to_sender'       => TrackingEvent::STATUS_RETURNED,
		'delivered_to_sender'      => TrackingEvent::STATUS_RETURNED,
		'other'                    => TrackingEvent::STATUS_UNKNOWN,
	);

	/**
	 * The map.
	 */
	public static function map(): TrackingStatusMap {
		return new TrackingStatusMap( self::KNOWN );
	}
}
