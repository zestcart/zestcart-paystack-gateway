<?php
/**
 * Paystack gateway.
 *
 * @package ZestCartPaystack
 */

declare( strict_types = 1 );

use ZestCart\Payments\Gateway;
use ZestCart\Support\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Paystack (hosted payment page).
 *
 * Flow: initialise a transaction → shopper pays on Paystack (card, bank transfer, USSD,
 * mobile money) → back to the store, where the transaction is verified with Paystack →
 * webhook confirms too (covers a shopper who closes the tab).
 *
 * Two things about Paystack that are easy to get wrong, both handled here:
 *
 * - Amounts are in the currency's smallest unit. Paystack's NGN/USD/GHS/ZAR/KES are all
 *   2-decimal currencies, so the store's minor units are sent as they are — no conversion.
 * - Paystack is migrating its webhook signature. Events may carry the new
 *   `Paystack-Signature` header (HMAC-SHA512 over "timestamp.body" with a `whsec_` secret)
 *   or the legacy `x-paystack-signature` (HMAC-SHA512 over the body with the API secret).
 *   Both are accepted, and a webhook that matches neither is refused.
 *
 * Subscriptions: a card is only reusable when Paystack says so (`authorization.reusable`),
 * and a stored authorization is bound to the email used to create it — so that original
 * email is saved alongside it and sent again on every renewal.
 */
final class ZestCart_Paystack_Gateway extends Gateway {

	private const API              = 'https://api.paystack.co/';
	private const REFERENCE_META   = 'paystack_reference';
	private const AUTH_META        = 'paystack_authorization';
	private const EMAIL_META       = 'paystack_email';
	private const SIGNATURE_LEEWAY = 300;

	/**
	 * Stored on every order paid this way. Keep it stable forever.
	 */
	public function id(): string {
		return 'paystack';
	}

	/**
	 * Name shown at checkout until the store owner renames it.
	 */
	protected function default_title(): string {
		return __( 'Paystack', 'paystack-gateway' );
	}

	/**
	 * Line under the option at checkout.
	 */
	public function description(): string {
		return __( 'Pay by card, bank transfer, USSD or mobile money on Paystack’s secure page.', 'paystack-gateway' );
	}

	/**
	 * Settings ZestCart renders in Settings → Payments.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function fields(): array {
		return array(
			'secret_key'     => array(
				'type'     => 'password',
				'label'    => __( 'Secret key', 'paystack-gateway' ),
				'required' => true,
				'help'     => __( 'Paystack dashboard → Settings → API Keys & Webhooks. Starts with sk_test_ or sk_live_. Test and live use the same API address, so the key alone decides which one you are on.', 'paystack-gateway' ),
			),
			'webhook_secret' => array(
				'type'  => 'password',
				'label' => __( 'Webhook signing secret', 'paystack-gateway' ),
				'help'  => __( 'Starts with whsec_. This is not your API secret key. Without it, older-style webhooks are still verified with the API secret key; with it, both styles are checked correctly.', 'paystack-gateway' ),
			),
			'channels'       => array(
				'type'    => 'text',
				'label'   => __( 'Payment channels', 'paystack-gateway' ),
				'help'    => __( 'Comma-separated channels to offer, e.g. card,bank_transfer,ussd,mobile_money. Leave blank to let Paystack show everything enabled on your account.', 'paystack-gateway' ),
				'default' => '',
			),
		);
	}

	/**
	 * What this gateway can do beyond taking payment.
	 *
	 * @return array<int, string>
	 */
	public function supports(): array {
		return array( 'refunds', 'webhooks', 'subscriptions' );
	}

	/**
	 * Paystack charges only in these currencies (each account in its own country's, plus USD
	 * where enabled). Listing them hides Paystack at checkout in any other store currency,
	 * instead of failing at Paystack after the order is placed.
	 *
	 * @return array<int, string>
	 */
	public function currencies(): ?array {
		return array( 'NGN', 'GHS', 'ZAR', 'KES', 'USD' );
	}

	/**
	 * Whether the saved key is a test key (shown as a badge in the admin).
	 */
	public function test_mode(): bool {
		return 0 === strpos( (string) $this->option( 'secret_key' ), 'sk_test_' );
	}

	/**
	 * Key format checks.
	 *
	 * @param array<string, mixed> $values Settings.
	 * @return array<string, string>
	 */
	public function validate_settings( array $values ): array {
		$errors = array();
		$key    = trim( (string) ( $values['secret_key'] ?? '' ) );
		if ( '' !== $key && ! preg_match( '/^sk_(test|live)_[A-Za-z0-9]{20,}$/', $key ) ) {
			$errors['secret_key'] = __( 'This doesn’t look like a Paystack secret key. It starts with sk_test_ or sk_live_.', 'paystack-gateway' );
		}
		$hook = trim( (string) ( $values['webhook_secret'] ?? '' ) );
		if ( '' !== $hook && 0 !== strpos( $hook, 'whsec_' ) ) {
			$errors['webhook_secret'] = __( 'Paystack webhook signing secrets start with whsec_.', 'paystack-gateway' );
		}
		return $errors;
	}

	/**
	 * Initialises a transaction and sends the shopper to Paystack.
	 *
	 * @param array<string, mixed> $order Order.
	 * @return array<string, string>
	 */
	public function process( array $order ): array {
		$reference = $this->reference_for( $order );

		$body = array(
			'amount'       => (int) $order['total'],
			'email'        => (string) $order['email'],
			'currency'     => strtoupper( (string) $order['currency'] ),
			'reference'    => $reference,
			'callback_url' => $this->return_url( $order ),
			// Paystack expects metadata as a JSON *string*, not an object.
			'metadata'     => wp_json_encode(
				array(
					'order_id'     => (int) $order['id'],
					'order_number' => (string) $order['number'],
					'order_key'    => (string) $order['order_key'],
				)
			),
		);

		$channels = $this->channel_list();
		if ( $channels ) {
			$body['channels'] = $channels;
		}

		$response = $this->api( 'POST', 'transaction/initialize', $body );
		if ( ! Http::ok( $response ) ) {
			return array(
				'status'  => 'failed',
				/* translators: %s: Paystack error. */
				'note'    => sprintf( __( 'Paystack couldn’t start the payment: %s', 'paystack-gateway' ), $this->error_text( $response ) ),
				'message' => __( 'We couldn’t start the Paystack payment. You haven’t been charged. Please try again.', 'paystack-gateway' ),
			);
		}

		$data = (array) ( $response['body']['data'] ?? array() );
		$url  = (string) ( $data['authorization_url'] ?? '' );
		if ( '' === $url ) {
			return array(
				'status'  => 'failed',
				'note'    => __( 'Paystack returned no payment page.', 'paystack-gateway' ),
				'message' => __( 'We couldn’t open the Paystack payment page. You haven’t been charged.', 'paystack-gateway' ),
			);
		}

		zestcart()->orders->update_meta( (int) $order['id'], self::REFERENCE_META, (string) ( $data['reference'] ?? $reference ) );

		return array(
			'status'    => 'pending',
			/* translators: %s: Paystack reference. */
			'note'      => sprintf( __( 'Sent to Paystack (reference %s).', 'paystack-gateway' ), $reference ),
			'reference' => $reference,
			'redirect'  => $url,
		);
	}

	/**
	 * Shopper is back: verify the transaction with Paystack.
	 *
	 * The reference arrives as `?reference=…&trxref=…` on the callback URL. The query string
	 * is only used to pick which transaction to ask about — Paystack's answer decides.
	 *
	 * @param array<string, mixed> $order Order.
	 * @param array<string, mixed> $query Query.
	 */
	public function handle_return( array $order, array $query ): void {
		$reference = (string) ( $query['reference'] ?? $query['trxref'] ?? '' );
		$stored    = (string) zestcart()->orders->meta( (int) $order['id'], self::REFERENCE_META );

		// Never verify a reference that isn't the one we created for this order.
		if ( '' === $reference || '' === $stored || ! hash_equals( $stored, $reference ) ) {
			return;
		}
		$this->verify( (int) $order['id'], $reference );
	}

	/**
	 * POST /wp-json/zestcart/v1/webhooks/paystack
	 *
	 * Accepts Paystack's new `Paystack-Signature` (`t=…,v1=whk_id:sig`, HMAC-SHA512 over
	 * "t.body" with the whsec_ secret, 5-minute tolerance) and the legacy
	 * `x-paystack-signature` (HMAC-SHA512 over the body with the API secret key).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_webhook( WP_REST_Request $request ) {
		$body = (string) $request->get_body();
		if ( ! $this->signature_ok( $request, $body ) ) {
			return new WP_Error( 'paystack_bad_signature', 'Invalid signature.', array( 'status' => 401 ) );
		}

		$event = json_decode( $body, true );
		if ( ! is_array( $event ) ) {
			return new WP_REST_Response( array( 'ignored' => true ) );
		}

		$name = (string) ( $event['event'] ?? '' );
		$data = (array) ( $event['data'] ?? array() );

		// Paystack sends webhooks only for successful charges; acknowledge the rest.
		if ( 'charge.success' !== $name ) {
			return new WP_REST_Response( array( 'ignored' => true ) );
		}

		$reference = (string) ( $data['reference'] ?? '' );
		if ( '' === $reference ) {
			return new WP_REST_Response( array( 'ignored' => true ) );
		}

		$order = $this->find_order_by_reference( $reference, $data );
		if ( ! $order ) {
			return new WP_REST_Response( array( 'ignored' => true ) );
		}

		// Re-verify with the API: a webhook body is a hint, not proof.
		$this->verify( (int) $order['id'], $reference );
		return new WP_REST_Response( array( 'received' => true ) );
	}

	/**
	 * Refund through Paystack.
	 *
	 * @param array<string, mixed> $order  Order.
	 * @param int                  $amount Minor units.
	 * @param string               $reason Reason.
	 * @return true|WP_Error
	 */
	public function process_refund( array $order, int $amount, string $reason ) {
		$reference = (string) ( ! empty( $order['payment_reference'] ) ? $order['payment_reference'] : zestcart()->orders->meta( (int) $order['id'], self::REFERENCE_META ) );
		if ( '' === $reference ) {
			return new WP_Error( 'paystack_no_payment', __( 'This order has no Paystack payment to refund.', 'paystack-gateway' ), array( 'status' => 409 ) );
		}

		$response = $this->api(
			'POST',
			'refund',
			array(
				'transaction'   => $reference,
				'amount'        => $amount,
				'merchant_note' => mb_substr( $reason, 0, 100 ),
			)
		);
		if ( ! Http::ok( $response ) ) {
			/* translators: %s: Paystack error. */
			return new WP_Error( 'paystack_refund_failed', sprintf( __( 'Paystack refused the refund: %s', 'paystack-gateway' ), $this->error_text( $response ) ), array( 'status' => 502 ) );
		}
		return true;
	}

	/**
	 * Subscriptions: Paystack can charge a reusable authorization off-session.
	 *
	 * @param int    $total    Order total (minor units).
	 * @param string $currency ISO code.
	 */
	public function can_save_payment_method( int $total, string $currency ): bool {
		return $this->is_configured();
	}

	/**
	 * Charges the saved authorization for a renewal order.
	 *
	 * Paystack requires the *original* email the authorization was created with, so it is
	 * saved on the order and sent again here.
	 *
	 * @param array<string, mixed> $order   Renewal order.
	 * @param array<string, mixed> $token   { authorization, email }.
	 * @param int                  $attempt Attempt number.
	 * @return array{status: string, reference?: string, message?: string}
	 */
	public function charge_renewal( array $order, array $token, int $attempt ): array {
		$authorization = (string) ( $token['authorization'] ?? '' );
		$email         = (string) ( $token['email'] ?? '' );
		if ( '' === $authorization || '' === $email ) {
			return array(
				'status'  => 'failed',
				'message' => __( 'There is no saved Paystack authorization for this subscription.', 'paystack-gateway' ),
			);
		}

		$reference = 'zc-renew-' . $order['id'] . '-' . $attempt;
		$response  = $this->api(
			'POST',
			'transaction/charge_authorization',
			array(
				'authorization_code' => $authorization,
				'email'              => $email,
				'amount'             => (int) $order['total'],
				'currency'           => strtoupper( (string) $order['currency'] ),
				'reference'          => $reference,
				'metadata'           => wp_json_encode( array( 'order_id' => (int) $order['id'] ) ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'status'  => 'failed',
				'message' => __( 'We couldn’t reach Paystack.', 'paystack-gateway' ),
			);
		}

		$data = (array) ( $response['body']['data'] ?? array() );
		if ( Http::ok( $response ) ) {
			$status = (string) ( $data['status'] ?? '' );
			zestcart()->orders->update_meta( (int) $order['id'], self::REFERENCE_META, $reference );
			zestcart()->orders->update_meta( (int) $order['id'], '_renewal_charge', $reference );

			if ( 'success' === $status ) {
				return array(
					'status'    => 'paid',
					'reference' => $reference,
				);
			}
			// OTP/senate-required and other unresolved states come back as `pending`; the
			// webhook settles them, and until then the order stays unpaid.
			if ( in_array( $status, array( 'ongoing', 'pending', 'processing', 'queued', 'send_otp', 'send_pin', 'pay_offline' ), true ) ) {
				return array(
					'status'    => 'pending',
					'reference' => $reference,
				);
			}
		}

		return array(
			'status'  => 'failed',
			'message' => (string) ( $data['gateway_response'] ?? $data['message'] ?? __( 'Paystack declined the stored card.', 'paystack-gateway' ) ),
		);
	}

	/**
	 * Verifies a transaction with Paystack and settles the order.
	 *
	 * `data.status === "success"` is the source of truth — not HTTP 200 — and the amount is
	 * compared against the order so a tampered or mismatched reference can't mark it paid.
	 *
	 * @param int    $order_id  Order ID.
	 * @param string $reference Paystack reference.
	 */
	private function verify( int $order_id, string $reference ): void {
		$response = $this->api( 'GET', 'transaction/verify/' . rawurlencode( $reference ) );
		if ( ! Http::ok( $response ) ) {
			return;
		}
		$data = (array) ( $response['body']['data'] ?? array() );
		if ( 'success' !== (string) ( $data['status'] ?? '' ) ) {
			return;
		}

		$order = zestcart()->orders->find( $order_id );
		if ( ! $order ) {
			return;
		}

		// The paid amount must cover the order, or nothing is settled.
		$paid = (int) ( $data['amount'] ?? 0 );
		if ( $paid < (int) $order['total'] ) {
			zestcart()->orders->add_note(
				$order_id,
				sprintf(
					/* translators: 1: amount paid, 2: order total. */
					__( 'Paystack confirms a payment of %1$d but the order is %2$d; not marked paid.', 'paystack-gateway' ),
					$paid,
					(int) $order['total']
				)
			);
			return;
		}
		if ( strtoupper( (string) ( $data['currency'] ?? '' ) ) !== strtoupper( (string) $order['currency'] ) ) {
			zestcart()->orders->add_note( $order_id, __( 'Paystack confirms a payment in another currency; not marked paid.', 'paystack-gateway' ) );
			return;
		}

		$already = '' !== (string) zestcart()->orders->meta( $order_id, '_paystack_settled' );
		zestcart()->orders->payment_complete( $order_id, $reference );
		if ( $already ) {
			return; // The return page and the webhook can both get here.
		}
		zestcart()->orders->update_meta( $order_id, '_paystack_settled', '1' );
		$this->save_authorization( $order_id, $data );
	}

	/**
	 * Saves the reusable authorization a paid transaction produced, for renewals.
	 *
	 * @param int                  $order_id Order ID.
	 * @param array<string, mixed> $data     Paystack transaction data.
	 */
	private function save_authorization( int $order_id, array $data ): void {
		if ( ! $this->for_subscription( $order_id ) ) {
			return;
		}
		$authorization = (array) ( $data['authorization'] ?? array() );
		$code          = (string) ( $authorization['authorization_code'] ?? '' );

		// Paystack only allows a later charge when it marks the card reusable.
		if ( empty( $authorization['reusable'] ) || '' === $code ) {
			zestcart()->orders->add_note( $order_id, __( 'Paystack didn’t mark this payment reusable; renewals will be paid by link.', 'paystack-gateway' ) );
			return;
		}

		// A stored authorization is bound to the email that created it.
		$email = (string) ( $data['customer']['email'] ?? $data['email'] ?? '' );
		if ( '' === $email ) {
			zestcart()->orders->add_note( $order_id, __( 'Paystack returned no customer email for this payment; renewals will be paid by link.', 'paystack-gateway' ) );
			return;
		}

		$label = trim( (string) ( $authorization['card_type'] ?? '' ) );
		if ( '' !== (string) ( $authorization['last4'] ?? '' ) ) {
			$label = trim( ( '' !== (string) $label ? $label : __( 'Card', 'paystack-gateway' ) ) . ' •••• ' . (string) $authorization['last4'] );
		} elseif ( '' !== (string) ( $authorization['bank'] ?? '' ) ) {
			$label = (string) $authorization['bank'];
		} else {
			$label = __( 'Saved Paystack authorization', 'paystack-gateway' );
		}

		zestcart()->subscriptions->save_payment_token(
			$order_id,
			$this->id(),
			array(
				'authorization' => $code,
				'email'         => $email,
			),
			$label
		);
		zestcart()->orders->update_meta( $order_id, self::AUTH_META, $code );
		zestcart()->orders->update_meta( $order_id, self::EMAIL_META, $email );
	}

	/**
	 * Whether an order starts or renews a subscription (so its card should be saved).
	 *
	 * @param int $order_id Order ID.
	 */
	private function for_subscription( int $order_id ): bool {
		return '' !== (string) zestcart()->orders->meta( $order_id, \ZestCart\Subscriptions\Subscriptions::PARENT_META )
			|| '' !== (string) zestcart()->orders->meta( $order_id, \ZestCart\Subscriptions\Subscriptions::RENEWAL_META );
	}

	/**
	 * Verifies a webhook against either signature style Paystack may send.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param string          $body    Raw body.
	 */
	private function signature_ok( WP_REST_Request $request, string $body ): bool {
		// New style: Paystack-Signature: t=…,v1=whk_id:hex.
		$header = (string) $request->get_header( 'paystack_signature' );
		$secret = (string) $this->option( 'webhook_secret' );
		if ( '' !== $header && '' !== $secret ) {
			$timestamp  = 0;
			$signatures = array();
			foreach ( explode( ',', $header ) as $part ) {
				$pair = explode( '=', trim( $part ), 2 );
				if ( 2 !== count( $pair ) ) {
					continue;
				}
				if ( 't' === $pair[0] ) {
					$timestamp = (int) $pair[1];
				} elseif ( 'v1' === $pair[0] ) {
					// Each v1 is "<key id>:<signature>"; the key id is not part of the HMAC key.
					$value        = explode( ':', $pair[1], 2 );
					$signatures[] = end( $value );
				}
			}
			if ( $timestamp && $signatures && abs( time() - $timestamp ) <= self::SIGNATURE_LEEWAY ) {
				$expected = hash_hmac( 'sha512', $timestamp . '.' . $body, $secret );
				foreach ( $signatures as $signature ) {
					if ( hash_equals( $expected, strtolower( $signature ) ) ) {
						return true;
					}
				}
			}
			return false; // The header was present, so the new scheme is in force: don't fall back.
		}

		// Legacy style: HMAC-SHA512 of the raw body with the API secret key.
		$legacy  = (string) $request->get_header( 'x_paystack_signature' );
		$api_key = (string) $this->option( 'secret_key' );
		if ( '' === $legacy || '' === $api_key ) {
			return false;
		}
		return hash_equals( hash_hmac( 'sha512', $body, $api_key ), strtolower( $legacy ) );
	}

	/**
	 * Finds the store order a webhook belongs to.
	 *
	 * The metadata is read first (Paystack echoes it back), with the stored reference as a
	 * fallback for an event that arrives before the meta write.
	 *
	 * @param string               $reference Paystack reference.
	 * @param array<string, mixed> $data      Transaction data.
	 * @return array<string, mixed>|null
	 */
	private function find_order_by_reference( string $reference, array $data ): ?array {
		$meta     = (array) ( $data['metadata'] ?? array() );
		$order_id = (int) ( $meta['order_id'] ?? 0 );

		if ( ! $order_id ) {
			$order_id = $this->order_id_by_meta( self::REFERENCE_META, $reference );
		}
		if ( ! $order_id ) {
			return null;
		}

		$order = zestcart()->orders->find( $order_id );
		if ( ! $order || 'paystack' !== $order['payment_method'] ) {
			return null;
		}

		// Only a reference we created for this order is accepted.
		$stored = (string) zestcart()->orders->meta( $order_id, self::REFERENCE_META );
		return ( '' === $stored || $stored === $reference ) ? $order : null;
	}

	/**
	 * Looks an order up by a meta value.
	 *
	 * @param string $key   Meta key.
	 * @param string $value Meta value.
	 */
	private function order_id_by_meta( string $key, string $value ): int {
		global $wpdb;
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT object_id FROM " . zestcart_table( 'order_meta' ) . " WHERE meta_key = %s AND meta_value = %s LIMIT 1",
				$key,
				$value
			)
		);
	}

	/**
	 * The reference for an order: stable, so a retried checkout reuses it.
	 *
	 * @param array<string, mixed> $order Order.
	 */
	private function reference_for( array $order ): string {
		$existing = (string) zestcart()->orders->meta( (int) $order['id'], self::REFERENCE_META );
		if ( '' !== $existing ) {
			return $existing;
		}
		// Paystack allows letters, digits, -, . and =.
		return 'zc-' . $order['id'] . '-' . substr( md5( (string) $order['order_key'] . '|' . $order['total'] ), 0, 12 );
	}

	/**
	 * Channels to offer, from the comma-separated setting.
	 *
	 * @return array<int, string>
	 */
	private function channel_list(): array {
		$raw = (string) $this->option( 'channels' );
		if ( '' === trim( $raw ) ) {
			return array();
		}
		$list = array();
		foreach ( explode( ',', $raw ) as $channel ) {
			$channel = strtolower( trim( $channel ) );
			if ( '' !== $channel && preg_match( '/^[a-z_]+$/', $channel ) ) {
				$list[] = $channel;
			}
		}
		return array_values( array_unique( $list ) );
	}

	/**
	 * Calls the Paystack API.
	 *
	 * @param string               $method Method.
	 * @param string               $path   Path under the API root.
	 * @param array<string, mixed> $body   JSON body.
	 * @return array{status: int, body: array<mixed>}|WP_Error
	 */
	private function api( string $method, string $path, array $body = array() ) {
		$args = array( 'bearer' => (string) $this->option( 'secret_key' ) );
		if ( $body ) {
			$args['json'] = $body;
		}
		return Http::request( $method, self::API . $path, $args );
	}

	/**
	 * Human-readable error from a Paystack response, never including the key.
	 *
	 * @param array{status: int, body: array<mixed>}|WP_Error $response Response.
	 */
	private function error_text( $response ): string {
		if ( is_wp_error( $response ) ) {
			return $response->get_error_message();
		}
		$body = (array) $response['body'];
		if ( ! empty( $body['message'] ) ) {
			return (string) $body['message'];
		}
		return 'HTTP ' . $response['status'];
	}
}
