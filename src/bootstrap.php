<?php
/**
 * Registers the gateway. ZestCart draws its settings (Settings → Payments), routes its
 * webhook (/wp-json/zestcart/v1/webhooks/paystack) and calls it at checkout and at each
 * subscription renewal.
 *
 * @package ZestCartPaystack
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-paystack-gateway.php';

add_filter(
	'zestcart_payment_gateways',
	static function ( array $gateways ): array {
		$gateways[] = new ZestCart_Paystack_Gateway();
		return $gateways;
	}
);

// Translations: PHP strings, and the admin screen's JavaScript (languages/).
load_textdomain( 'paystack-gateway', dirname( __DIR__ ) . '/languages/paystack-gateway-' . determine_locale() . '.mo' );
