<?php
/**
 * Optional capability: fulfilment cost estimate before sending an order.
 *
 * @package Wareferry\Hive
 */

namespace Wareferry\Hive\Core\Fulfilment;

use Wareferry\Hive\Core\Fulfilment\Dto\CostEstimate;
use Wareferry\Hive\Core\Fulfilment\Dto\OutboundOrderRequest;

defined( 'ABSPATH' ) || exit;

/**
 * Implemented by clients whose fulfiller quotes what an outbound order would cost.
 */
interface EstimatesCostInterface {

	/**
	 * What sending this order would cost, as the fulfiller quotes it now.
	 *
	 * @param OutboundOrderRequest $request The order, as it would be sent.
	 * @throws ApiException When the call fails.
	 */
	public function estimate_cost( OutboundOrderRequest $request ): CostEstimate;
}
