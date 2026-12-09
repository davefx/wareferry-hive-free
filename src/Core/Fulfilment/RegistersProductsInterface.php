<?php
/**
 * Optional capability: register a product at the fulfiller.
 *
 * @package Wareferry\Hive
 */

namespace Wareferry\Hive\Core\Fulfilment;

use Wareferry\Hive\Core\Fulfilment\Dto\ProductRegistration;

defined( 'ABSPATH' ) || exit;

/**
 * Implemented by clients whose fulfiller accepts new products through its API, so the merchant
 * does not have to type them again in the fulfiller's console.
 */
interface RegistersProductsInterface {

	/**
	 * Registers (or updates) a product.
	 *
	 * @param ProductRegistration $product The product.
	 * @return string The fulfiller's own id for the product, or ''.
	 * @throws ApiException When the fulfiller rejects it.
	 */
	public function register_product( ProductRegistration $product ): string;
}
