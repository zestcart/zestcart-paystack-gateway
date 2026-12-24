<?php
/**
 * Plugin Name:       ZestCart Paystack
 * Description:       Take payments with Paystack (cards, bank transfer, USSD, mobile money) in ZestCart.
 * Version:           1.0.3
 * Requires PHP:      8.1
 * Requires Plugins:  zestcart
 * Author:            ZestCart
 * License:           GPL-2.0-or-later
 * Text Domain:       paystack-gateway
 *
 * Code is in src/: ZestCart loads it (see zestcart.json) only when the store can run it.
 *
 * @package ZestCartPaystack
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/zestcart-table.php';
