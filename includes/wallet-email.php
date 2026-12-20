<?php

namespace OveLoyalty\WooCommerce;

defined( 'ABSPATH' ) || exit;

const WALLET_EMAIL_JOB = 'ove_wc_send_wallet_email';
const WALLET_EMAIL_META = '_ove_wc_wallet_email';
// WooCommerce uses this registry key in settings URLs, where namespace separators are stripped.
const WALLET_EMAIL_KEY = 'ovewoocommercewallet_email';

add_filter( 'woocommerce_email_classes', static function ( $emails ) {
	require_once __DIR__ . '/class-wallet-email.php';
	$emails[ WALLET_EMAIL_KEY ] = new Wallet_Email();

	return $emails;
} );
add_action( WALLET_EMAIL_JOB, __NAMESPACE__ . '\\send_wallet_email', 10, 3 );
add_action( 'template_redirect', __NAMESPACE__ . '\\open_emailed_wallet' );

function send_wallet_email( $order_id, $connection_id, $attempt ) {
	$handled = with_store_lock( 'order:' . $order_id, static function () use ( $order_id, $connection_id ) {
		$order = wc_get_order( $order_id );
		if ( ! ( $order instanceof \WC_Order ) || ! $order->is_paid()
			|| $order->get_meta( WALLET_EMAIL_META, true ) ) {
			return true;
		}

		$purchase = purchase_state( $order );
		$store = connection();
		if ( 'recorded' !== ( $purchase['status'] ?? '' ) || $connection_id !== ( $purchase['connection_id'] ?? '' )
			|| $connection_id !== ( $store['id'] ?? '' ) || empty( $store['token'] ) ) {
			return true;
		}

		$email = WC()->mailer()->get_emails()[ WALLET_EMAIL_KEY ] ?? null;
		if ( ! $email || ! $email->is_enabled() || ! is_email( $order->get_billing_email() ) ) {
			return true;
		}

		// Reserve before handing off to mail. An interrupted handoff could already have delivered.
		$order->update_meta_data( WALLET_EMAIL_META, 'sending' );
		$order->save_meta_data();
		if ( $email->send_for_order( $order, $purchase ) ) {
			$order->update_meta_data( WALLET_EMAIL_META, 'sent' );
			$order->save_meta_data();
			return true;
		}

		$order->delete_meta_data( WALLET_EMAIL_META );
		$order->save_meta_data();
		return false;
	} );

	if ( null === $handled || ( false === $handled && $attempt < 3 ) ) {
		$delays = array( 30, 120, 300, 300 );
		as_schedule_single_action( time() + $delays[ $attempt ], WALLET_EMAIL_JOB,
			array( (int) $order_id, $connection_id, null === $handled ? $attempt : $attempt + 1 ), PURCHASE_GROUP, null !== $handled );
	}
}

function wallet_email_link( \WC_Order $order, $connection_id ) {
	return add_query_arg( array(
		'ove_wallet_order' => $order->get_id(),
		'ove_wallet_ticket' => wallet_email_ticket( $order, $connection_id ),
	), home_url( '/' ) );
}

function wallet_email_ticket( \WC_Order $order, $connection_id ) {
	$payload = wp_json_encode( array( $order->get_id(), $order->get_order_key(), $order->get_billing_email(), $connection_id ) );

	return hash_hmac( 'sha256', 'ove-wallet-email:' . $payload, wp_salt( 'auth' ) );
}

function open_emailed_wallet() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The signed email ticket authorizes this read-only redirect for guests.
	if ( ! isset( $_GET['ove_wallet_order'] ) ) {
		return;
	}

	nocache_headers();
	header( 'Referrer-Policy: no-referrer' );
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The signed email ticket authorizes this read-only redirect for guests.
	$order_id = is_string( $_GET['ove_wallet_order'] ) ? absint( $_GET['ove_wallet_order'] ) : 0;
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The signed email ticket authorizes this read-only redirect for guests.
	$ticket = isset( $_GET['ove_wallet_ticket'] ) && is_string( $_GET['ove_wallet_ticket'] ) ? sanitize_text_field( wp_unslash( $_GET['ove_wallet_ticket'] ) ) : '';
	$order = $order_id ? wc_get_order( $order_id ) : null;
	$store = connection();
	if ( ! ( $order instanceof \WC_Order ) || ! $order->is_paid()
		|| empty( $store['id'] ) || empty( $store['token'] )
		|| ! hash_equals( wallet_email_ticket( $order, $store['id'] ), $ticket ) ) {
		wp_die( esc_html__( 'This loyalty card link is no longer available.', 'ove-loyalty-for-woocommerce' ), '', array( 'response' => 404 ) );
	}

	$purchase = purchase_state( $order );
	if ( 'recorded' !== ( $purchase['status'] ?? '' ) || $store['id'] !== ( $purchase['connection_id'] ?? '' ) ) {
		wp_die( esc_html__( 'This loyalty card link is no longer available.', 'ove-loyalty-for-woocommerce' ), '', array( 'response' => 404 ) );
	}

	$result = purchase_result( request_ove( 'GET', '/purchases/by-order/' . $order_id, $store['token'] ), (string) $order_id );
	if ( null === $result ) {
		wp_die( esc_html__( 'The loyalty card could not be opened. Please try again.', 'ove-loyalty-for-woocommerce' ), '', array( 'response' => 503 ) );
	}

	redirect_to_wallet( $result['wallet_url'], 302 );
	exit;
}
