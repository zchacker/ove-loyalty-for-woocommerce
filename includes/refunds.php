<?php

namespace OveLoyalty\WooCommerce;

defined( 'ABSPATH' ) || exit;

const REFUND_JOB = 'ove_wc_sync_refunds';
const REFUND_EVENT_META = '_ove_wc_refund_event';
const REFUND_STATE_META = '_ove_wc_refund_state';

add_action( 'woocommerce_order_partially_refunded', static function ( $order_id, $refund_id ) {
	queue_refund( $order_id, $refund_id, false );
}, 10, 2 );
add_action( 'woocommerce_order_fully_refunded', static function ( $order_id, $refund_id ) {
	queue_refund( $order_id, $refund_id, true );
}, 10, 2 );
add_action( REFUND_JOB, __NAMESPACE__ . '\\sync_refunds', 10, 3 );

function queue_refund( $order_id, $refund_id, $full ) {
	if ( ! function_exists( 'as_enqueue_async_action' ) ) {
		return;
	}

	$order = wc_get_order( $order_id );
	$refund = wc_get_order( $refund_id );
	if ( ! ( $order instanceof \WC_Order ) || ! ( $refund instanceof \WC_Order_Refund )
		|| (int) $order_id !== $refund->get_parent_id() ) {
		return;
	}

	$purchase = purchase_state( $order );
	$connection_id = $purchase['connection_id'] ?? '';
	if ( ! in_array( $purchase['status'] ?? '', array( 'pending', 'recorded' ), true )
		|| ! $connection_id || $connection_id !== ( connection()['id'] ?? '' ) ) {
		return;
	}

	if ( ! $refund->get_meta( REFUND_EVENT_META, true ) ) {
		$refund->update_meta_data( REFUND_EVENT_META, array( 'full' => $full, 'connection_id' => $connection_id ) );
		$refund->save_meta_data();
	}

	// Each notification schedules a job. Jobs serialize by order and skip recorded refunds.
	as_enqueue_async_action( REFUND_JOB, array( (int) $order_id, $connection_id, 0 ), PURCHASE_GROUP );
}

function sync_refunds( $order_id, $connection_id, $attempt ) {
	$handled = with_store_lock( 'order:' . $order_id, static function () use ( $order_id, $connection_id, $attempt ) {
		$order = wc_get_order( $order_id );
		$store = connection();
		if ( ! ( $order instanceof \WC_Order ) || $connection_id !== ( $store['id'] ?? '' ) || empty( $store['token'] ) ) {
			return true;
		}

		$purchase = purchase_state( $order );
		if ( $connection_id !== ( $purchase['connection_id'] ?? '' ) ) {
			return true;
		}

		$remaining = $purchase['eligible_amount_minor'] ?? purchase_eligible_amount( $order );
		$refunds = $order->get_refunds();
		usort( $refunds, static function ( $a, $b ) {
			return $a->get_id() <=> $b->get_id();
		} );

		foreach ( $refunds as $refund ) {
			$event = $refund->get_meta( REFUND_EVENT_META, true );
			$state = $refund->get_meta( REFUND_STATE_META, true );
			if ( $connection_id !== ( $event['connection_id'] ?? '' ) ) {
				continue;
			}
			if ( 'recorded' === ( $state['status'] ?? '' ) ) {
				$remaining = $state['remaining'];
				continue;
			}
			if ( 'failed' === ( $state['status'] ?? '' ) ) {
				continue;
			}
			if ( 'pending' === $purchase['status'] && $attempt < 6 ) {
				return false;
			}
			if ( 'recorded' !== $purchase['status'] ) {
				fail_refund( $order, $refund, 'purchase_not_recorded' );
				continue;
			}

			$date = $refund->get_date_created();
			$currency = $purchase['currency'] ?? $order->get_currency();
			$amount = refund_eligible_amount( $order, $refund, $currency, $event['full'], $remaining );
			$payload = $state['payload'] ?? null;
			if ( null === $payload ) {
				if ( null === $amount || ! $date ) {
					fail_refund( $order, $refund, 'eligible_amount_unavailable' );
					continue;
				}
				$payload = array(
					'order_id'                       => (string) $order_id,
					'refund_id'                      => (string) $refund->get_id(),
					'refunded_at'                    => gmdate( 'Y-m-d\TH:i:s\Z', $date->getTimestamp() ),
					'currency'                       => $currency,
					'refunded_eligible_amount_minor'  => $amount,
					'is_full_refund'                 => $event['full'],
				);
				save_refund_state( $refund, array( 'payload' => $payload ) );
			}

			$response = request_ove( 'POST', '/refunds', $store['token'], $payload );
			$status = $response['status'] ?? 0;
			$data = $response['data'] ?? array();
			if ( 200 === $status && 'recorded' === ( $data['status'] ?? '' )
				&& $payload['refund_id'] === ( $data['refund_id'] ?? '' )
				&& isset( $data['remaining_eligible_amount_minor'] ) && is_int( $data['remaining_eligible_amount_minor'] )
				&& $data['remaining_eligible_amount_minor'] >= 0 ) {
				$remaining = $data['remaining_eligible_amount_minor'];
				save_refund_state( $refund, array( 'status' => 'recorded', 'remaining' => $remaining ) );
				continue;
			}

			$retryable = in_array( $response, array( 'unreachable', 'rate_limited' ), true )
				|| $status >= 500 || 200 === $status || 'purchase_not_found' === ( $data['code'] ?? '' );
			if ( $retryable && $attempt < 6 ) {
				return false;
			}

			fail_refund( $order, $refund, $status ? (string) $status : 'connection_error' );
		}

		return true;
	} );

	if ( true !== $handled ) {
		$delays = array( 20, 60, 180, 180, 180, 180, 180 );
		as_schedule_single_action( time() + $delays[ $attempt ], REFUND_JOB,
			array( (int) $order_id, $connection_id, null === $handled ? $attempt : $attempt + 1 ), PURCHASE_GROUP, null !== $handled );
	}
}

function refund_eligible_amount( \WC_Order $order, \WC_Order_Refund $refund, $currency, $full, $remaining ) {
	$units = MINOR_UNITS[ $currency ] ?? null;
	if ( null === $units || null === $remaining ) {
		return null;
	}
	if ( $full ) {
		return $remaining;
	}

	$items = $refund->get_items( array( 'line_item', 'shipping', 'fee' ) );
	$product_total = 0;
	$allocated = 0;
	foreach ( $items as $item ) {
		$allocated -= (float) $item->get_total() + (float) $item->get_total_tax();
		if ( $item->is_type( 'line_item' ) ) {
			$product_total -= (float) $item->get_total();
		}
	}

	$cash_amount = (int) round( (float) $refund->get_amount() * $units );
	if ( (int) round( $allocated * $units ) !== $cash_amount ) {
		// An amount without line allocation is safe only on a products-only order.
		if ( $order->get_items( array( 'shipping', 'fee' ) ) || (float) $order->get_total_tax() !== 0.0
			|| (int) round( (float) $order->get_total() * $units ) !== purchase_eligible_amount( $order ) ) {
			return null;
		}
		$product_total = $cash_amount / $units;
	}

	$amount = (int) round( $product_total * $units );
	return $amount >= 0 && $amount <= $remaining && 0 === $amount % intdiv( $units, 100 ) ? $amount : null;
}

function save_refund_state( \WC_Order_Refund $refund, array $state ) {
	$refund->update_meta_data( REFUND_STATE_META, $state );
	$refund->save_meta_data();
}

function fail_refund( \WC_Order $order, \WC_Order_Refund $refund, $reason ) {
	save_refund_state( $refund, array( 'status' => 'failed' ) );
	/* translators: 1: WooCommerce refund ID, 2: a failure code. */
	$order->add_order_note( sprintf( __( 'OVE could not sync loyalty refund #%1$s (%2$s).', 'ove-loyalty-for-woocommerce' ), $refund->get_id(), $reason ) );
}
