<?php
/**
 * Hive Merchant API v2 hosts and paths.
 *
 * @package Wareferry\Hive
 */

namespace Wareferry\Hive\Fulfiller\Api;

defined( 'ABSPATH' ) || exit;

/**
 * Every literal from Hive's Merchant API v2 (2.0.0) that the client depends on
 * (docs/HIVE-API-SPEC.md). Pinned by EndpointsTest, so a rename shows up as a failing test.
 */
final class Endpoints {

	public const BASE_PRODUCTION = 'https://app.hive.app/merchant_api/v2';
	public const BASE_STAGING    = 'https://staging.app.hive.app/merchant_api/v2';

	public const PATH_SALES_CHANNELS = '/sales_channels';
	public const PATH_WAREHOUSES     = '/warehouses';
	public const PATH_ORDERS         = '/orders';
	public const PATH_ORDER_BY_REF   = '/orders/by_merchant_order_id';
	public const PATH_ORDER_CANCEL   = '/orders/%d/cancel';
	public const PATH_SHIPMENTS      = '/shipments';
	public const PATH_SKUS           = '/skus';
	public const PATH_SKU_BY_CODE    = '/skus/by_sku_code';

	/**
	 * Largest page size of every list endpoint (`limit`, 1 to 100).
	 */
	public const MAX_PAGE_SIZE = 100;
}
