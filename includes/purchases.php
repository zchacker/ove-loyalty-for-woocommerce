<?php

namespace OveLoyalty\WooCommerce;

defined( 'ABSPATH' ) || exit;

const PURCHASE_META = '_ove_wc_purchase';
const PURCHASE_JOB  = 'ove_wc_sync_purchase';
const PURCHASE_GROUP = 'ove-loyalty';
const PHONE_COUNTRY_OPTION = 'ove_wc_phone_country';
const PHONE_COUNTRY_CODES = array(
	'SA' => '+966', 'AE' => '+971', 'KW' => '+965', 'QA' => '+974', 'BH' => '+973',
	'OM' => '+968', 'JO' => '+962', 'EG' => '+20', 'GB' => '+44', 'US' => '+1',
);
const MINOR_UNITS = array( 'SAR' => 100, 'AED' => 100, 'QAR' => 100, 'KWD' => 1000, 'BHD' => 1000, 'OMR' => 1000 );

add_action( 'woocommerce_payment_complete', __NAMESPACE__ . '\\queue_paid_purchase' );
add_action( 'woocommerce_order_status_changed', __NAMESPACE__ . '\\queue_status_purchase', 10, 4 );
add_action( PURCHASE_JOB, __NAMESPACE__ . '\\sync_purchase', 10, 3 );

function queue_status_purchase( $order_id, $from, $to, $order ) {
	if ( ! in_array( $to, wc_get_is_paid_statuses(), true )
		|| ( 'cod' === $order->get_payment_method() && 'completed' !== $to ) ) {
		return;
	}

	queue_paid_purchase( $order_id );
}

function queue_paid_purchase( $order_id ) {
	$store = connection();
	if ( empty( $store['id'] ) || empty( $store['token'] ) || ! function_exists( 'as_enqueue_async_action' ) ) {
		return;
	}

	$order = wc_get_order( $order_id );
	if ( ! ( $order instanceof \WC_Order ) || ! $order->is_paid() || ! $order->get_date_paid() ) {
		return;
	}

	with_store_lock( 'order:' . $order_id, static function () use ( $order_id, $store ) {
		$order = wc_get_order( $order_id );
		if ( purchase_state( $order ) ) {
			return;
		}

		save_purchase_state( $order, array( 'status' => 'pending', 'connection_id' => $store['id'] ) );
		as_enqueue_async_action( PURCHASE_JOB, array( (int) $order_id, $store['id'], 0 ), PURCHASE_GROUP, true );
	} );
}

function purchase_state( \WC_Order $order ) {
	$state = $order->get_meta( PURCHASE_META, true );

	return is_array( $state ) ? $state : array();
}

function save_purchase_state( \WC_Order $order, array $state ) {
	$order->update_meta_data( PURCHASE_META, $state );
	$order->save_meta_data();
}

function sync_purchase( $order_id, $connection_id, $attempt ) {
	$handled = with_store_lock( 'order:' . $order_id, static function () use ( $order_id, $connection_id, $attempt ) {
		$order = wc_get_order( $order_id );
		if ( ! ( $order instanceof \WC_Order ) ) {
			return true;
		}

		$state = purchase_state( $order );
		if ( 'pending' !== ( $state['status'] ?? '' ) || $connection_id !== ( $state['connection_id'] ?? '' ) ) {
			return true;
		}

		$store = connection();
		if ( $connection_id !== ( $store['id'] ?? '' ) || empty( $store['token'] ) || ( ! $order->is_paid() && ! ( $order->has_status( 'refunded' ) && $order->get_date_paid() && $order->get_refunds() ) ) ) {
			fail_purchase( $order, $state, 'order_or_connection_unavailable' );
			return true;
		}

		$payload = $state['payload'] ?? purchase_payload( $order );
		if ( null === $payload ) {
			fail_purchase( $order, $state, 'invalid_order_data' );
			return true;
		}

		if ( ! isset( $state['payload'] ) ) {
			// Preserve the original request if OVE commits but the response is lost.
			$state['payload'] = $payload;
			save_purchase_state( $order, $state );
		}

		$response = request_ove( 'POST', '/purchases', $store['token'], $payload );
		$result = purchase_result( $response, (string) $order_id );
		if ( null !== $result ) {
			if ( $order->is_paid() && is_email( $order->get_billing_email() ) ) {
				as_enqueue_async_action( WALLET_EMAIL_JOB, array( (int) $order_id, $connection_id, 0 ), PURCHASE_GROUP, true );
			}
			save_purchase_state( $order, array(
				'status' => 'recorded',
				'connection_id' => $connection_id,
				'eligible_amount_minor' => $payload['eligible_amount_minor'],
				'currency' => $payload['currency'],
			) + $result );
			return true;
		}

		$status = is_array( $response ) ? $response['status'] : 0;
		if ( $attempt < 3 && ( in_array( $response, array( 'unreachable', 'rate_limited' ), true ) || $status >= 500 || 200 === $status ) ) {
			return false;
		}

		fail_purchase( $order, $state, $status ? (string) $status : 'connection_error' );
		return true;
	} );

	if ( true !== $handled ) {
		$delay = array( 20, 60, 180, 180 );
		as_schedule_single_action( time() + $delay[ min( $attempt, 3 ) ], PURCHASE_JOB,
			array( (int) $order_id, $connection_id, $handled === null ? $attempt : $attempt + 1 ), PURCHASE_GROUP, $handled !== null );
	}
}

function fail_purchase( \WC_Order $order, array $state, $reason ) {
	save_purchase_state( $order, array( 'status' => 'failed', 'connection_id' => $state['connection_id'] ) );
	/* translators: %s: a failure code. */
	$order->add_order_note( sprintf( __( 'OVE could not record loyalty for this order (%s).', 'ove-loyalty-for-woocommerce' ), $reason ) );
}

function purchase_payload( \WC_Order $order ) {
	$paid = $order->get_date_paid();
	$currency = $order->get_currency();
	$phone = purchase_phone( $order->get_billing_phone(), $order->get_billing_country() );
	$name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
	if ( ! $paid || ! isset( MINOR_UNITS[ $currency ] ) || '' === $phone || '' === $name ) {
		return null;
	}

	$amount = purchase_eligible_amount( $order );
	if ( null === $amount ) {
		return null;
	}

	return array(
		'order_id'              => (string) $order->get_id(),
		'paid_at'               => gmdate( 'Y-m-d\TH:i:s\Z', $paid->getTimestamp() ),
		'currency'              => $currency,
		'eligible_amount_minor' => $amount,
		'customer'              => array(
			'name'  => $name,
			'phone' => $phone,
			'email' => $order->get_billing_email() ?: null,
		),
	);
}

function purchase_eligible_amount( \WC_Order $order ) {
	$currency = $order->get_currency();
	if ( ! isset( MINOR_UNITS[ $currency ] ) ) {
		return null;
	}

	$total = 0;
	foreach ( $order->get_items( 'line_item' ) as $item ) {
		// Line totals are net of discounts and exclude shipping, tax and fees.
		$total += (float) $item->get_total();
	}
	$amount = (int) round( $total * MINOR_UNITS[ $currency ] );
	if ( $amount < 0 || $amount > 99999999999 || $amount % intdiv( MINOR_UNITS[ $currency ], 100 ) !== 0 ) {
		return null;
	}

	return $amount;
}

function purchase_phone( $phone, $country ) {
	$digits = preg_split( '//u', '٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹', -1, PREG_SPLIT_NO_EMPTY );
	$phone = strtr( trim( $phone ), array_combine( $digits, array_merge( range( 0, 9 ), range( 0, 9 ) ) ) );
	$phone = preg_replace( '/[\s().-]+/u', '', $phone );
	if ( null === $phone || '' === $phone ) {
		return '';
	}
	if ( 0 === strpos( $phone, '00' ) ) {
		$phone = '+' . substr( $phone, 2 );
	} elseif ( '+' !== $phone[0] ) {
		if ( '' === $country ) {
			$country = get_option( PHONE_COUNTRY_OPTION, '' ) ?: WC()->countries->get_base_country();
		}
		$code = PHONE_COUNTRY_CODES[ $country ] ?? WC()->countries->get_country_calling_code( $country );
		if ( ! is_string( $code ) || '' === $code ) {
			return '';
		}
		$phone = $code . ltrim( $phone, '0' );
	}

	return preg_match( '/\A\+[1-9][0-9]{7,14}\z/', $phone ) ? $phone : '';
}

function purchase_result( $response, $order_id ) {
	if ( ! is_array( $response ) || 200 !== $response['status'] ) {
		return null;
	}

	$data = $response['data'];
	$type = $data['earned']['type'] ?? null;
	$amount = $data['earned']['amount'] ?? null;
	$url = $data['wallet_claim_url'] ?? null;
	if ( 'recorded' !== ( $data['status'] ?? null ) || $order_id !== ( $data['order_id'] ?? null )
		|| ! in_array( $type, array( 'points', 'stamps' ), true ) || ! is_int( $amount ) || $amount < 0
		|| ! is_string( $url ) || 0 !== strpos( $url, ove_api_base() . '/wallet/claim/' ) ) {
		return null;
	}

	return array( 'type' => $type, 'amount' => $amount, 'wallet_url' => $url );
}
