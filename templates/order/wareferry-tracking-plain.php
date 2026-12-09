<?php
/**
 * Tracking numbers of an order's shipment (plain-text emails).
 *
 * Override in yourtheme/wareferry-for-hive/order/wareferry-tracking-plain.php.
 *
 * @package Wareferry\Hive
 *
 * @var WC_Order                                                        $order
 * @var array<int, array{number: string, carrier: string, url: string}> $tracking
 * @var string                                                          $fulfiller_name
 */

defined( 'ABSPATH' ) || exit;

echo "\n" . esc_html( wc_strtoupper( __( 'Shipment tracking', 'wareferry-for-hive' ) ) ) . "\n\n";

foreach ( $tracking as $wfhive_item ) {
	echo esc_html( $wfhive_item['number'] );
	if ( '' !== $wfhive_item['carrier'] ) {
		echo ' (' . esc_html( $wfhive_item['carrier'] ) . ')';
	}
	if ( '' !== $wfhive_item['url'] ) {
		echo ': ' . esc_url( $wfhive_item['url'] );
	}
	echo "\n";
}

echo "\n";
