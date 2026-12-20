<?php

namespace OveLoyalty\WooCommerce;

defined( 'ABSPATH' ) || exit;

add_action( 'woocommerce_thankyou', __NAMESPACE__ . '\\render_purchase_reward', 9 );
add_filter( 'render_block_woocommerce/order-confirmation-totals-wrapper', static function ( $content ) {
	if ( '' === trim( $content ) || ! is_order_received_page() ) {
		return $content;
	}

	ob_start();
	render_purchase_reward( absint( get_query_var( 'order-received' ) ) );

	return ob_get_clean() . $content;
} );
add_action( 'wp_ajax_ove_wc_purchase_result', __NAMESPACE__ . '\\ajax_purchase_result' );
add_action( 'wp_ajax_nopriv_ove_wc_purchase_result', __NAMESPACE__ . '\\ajax_purchase_result' );
add_action( 'wp_enqueue_scripts', static function () {
	if ( is_order_received_page() ) {
		wp_enqueue_style( 'ove-wc-thank-you', plugins_url( 'assets/thank-you.css', OVE_WC_PLUGIN_FILE ), array(), '0.5.3' );
	}
} );


function buyer_can_view( \WC_Order $order ) {
	return 0 === (int) $order->get_customer_id() || (int) $order->get_customer_id() === get_current_user_id();
}

function purchase_view_state( \WC_Order $order ) {
	$state = purchase_state( $order );
	$store = connection();

	return $order->is_paid() && ! empty( $state['connection_id'] ) && $state['connection_id'] === ( $store['id'] ?? null )
		? $state : array();
}

function render_purchase_reward( $order_id ) {
	static $rendered = false;
	if ( $rendered ) {
		return;
	}

	$order = wc_get_order( $order_id );
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The WooCommerce order key authorizes this read-only page.
	$key = isset( $_GET['key'] ) && is_string( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
	if ( ! ( $order instanceof \WC_Order ) || ! buyer_can_view( $order )
		|| '' === $key || ! hash_equals( $order->get_order_key(), $key ) ) {
		return;
	}

	$state = purchase_view_state( $order );
	if ( ! $state ) {
		return;
	}

	$rendered = true;
	$display = purchase_display( $state );
	$poll = 'pending' === $state['status'] || ( 'recorded' === $state['status'] && '' === $display['wallet_url'] );
	if ( $poll ) {
		wp_enqueue_script( 'ove-wc-thank-you', plugins_url( 'assets/thank-you.js', OVE_WC_PLUGIN_FILE ), array(), '0.2.0', true );
	}
	?>
	<section class="ove-wc-reward" aria-labelledby="ove-wc-reward-title"
		<?php if ( $poll ) : ?>
			data-ove-endpoint="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>"
			data-ove-order="<?php echo esc_attr( (string) $order_id ); ?>"
			data-ove-proof="<?php echo esc_attr( wp_create_nonce( purchase_nonce_action( $order ) ) ); ?>"
		<?php endif; ?>>
		<div class="ove-wc-reward__body">
			<span class="ove-wc-reward__icon" aria-hidden="true"></span>
			<div>
				<h2 id="ove-wc-reward-title"><?php esc_html_e( 'OVE Loyalty Program', 'ove-loyalty-for-woocommerce' ); ?></h2>
				<p class="ove-wc-reward__message" data-ove-message role="status"><?php echo esc_html( $display['message'] ); ?></p>
				<p class="ove-wc-reward__benefits"><?php esc_html_e( 'Enjoy discounts and rewards', 'ove-loyalty-for-woocommerce' ); ?></p>
			</div>
		</div>
		<a class="ove-wc-reward__button" data-ove-wallet <?php if ( '' === $display['wallet_url'] ) : ?>hidden style="display:none"<?php else : ?>href="<?php echo esc_url( $display['wallet_url'] ); ?>"<?php endif; ?>>
			<?php esc_html_e( 'Keep your loyalty card', 'ove-loyalty-for-woocommerce' ); ?>
		</a>
	</section>
	<?php
}

function ajax_purchase_result() {
	if ( 'post' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' ) ) {
		wp_send_json_error( null, 405 );
	}

	$order_id = isset( $_POST['order_id'] ) && is_string( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
	$order = $order_id ? wc_get_order( $order_id ) : null;
	$proof = isset( $_POST['proof'] ) && is_string( $_POST['proof'] ) ? sanitize_text_field( wp_unslash( $_POST['proof'] ) ) : '';
	if ( ! ( $order instanceof \WC_Order ) || ! buyer_can_view( $order )
		|| ! wp_verify_nonce( $proof, purchase_nonce_action( $order ) ) ) {
		wp_send_json_error( null, 403 );
	}

	$state = purchase_view_state( $order );
	if ( ! $state ) {
		wp_send_json_error( null, 404 );
	}

	$display = purchase_display( $state );
	if ( 'recorded' === $state['status'] && '' === $display['wallet_url'] ) {
		$store = connection();
		$replacement = purchase_result( request_ove( 'GET', '/purchases/by-order/' . $order_id, $store['token'] ), (string) $order_id );
		if ( null !== $replacement ) {
			$state['wallet_url'] = $replacement['wallet_url'];
			save_purchase_state( $order, $state );
			$display = purchase_display( $state );
		}
	}

	wp_send_json_success( $display );
}

function purchase_nonce_action( \WC_Order $order ) {
	// WooCommerce's order-received template authorizes the viewer before we issue this proof.
	return 'ove_wc_purchase:' . $order->get_id() . ':' . $order->get_order_key();
}

function purchase_display( array $state ) {
	$message = __( 'We are recording the loyalty reward for this order.', 'ove-loyalty-for-woocommerce' );
	$url = '';

	if ( 'failed' === $state['status'] ) {
		$message = __( 'The loyalty reward could not be displayed for this order.', 'ove-loyalty-for-woocommerce' );
	} elseif ( 'recorded' === $state['status'] ) {
		$amount = (int) $state['amount'];
		if ( 'stamps' === $state['type'] ) {
			/* translators: %s: number of loyalty stamps earned from the order. */
			$message = _n( 'You earned %s stamp from this order.', 'You earned %s stamps from this order.', $amount, 'ove-loyalty-for-woocommerce' );
		} else {
			/* translators: %s: number of loyalty points earned from the order. */
			$message = _n( 'You earned %s point from this order.', 'You earned %s points from this order.', $amount, 'ove-loyalty-for-woocommerce' );
		}
		$message = sprintf( $message, number_format_i18n( $amount ) );
		$claim = $state['wallet_url'];
		parse_str( (string) wp_parse_url( $claim, PHP_URL_QUERY ), $params );
		if ( 0 === strpos( $claim, ove_api_base() . '/wallet/claim/' ) && (int) ( $params['expires'] ?? 0 ) > time() + 15 ) {
			$url = $claim;
		}
	}

	return array( 'status' => $state['status'], 'message' => $message, 'wallet_url' => $url );
}
