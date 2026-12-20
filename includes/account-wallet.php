<?php

namespace OveLoyalty\WooCommerce;

defined( 'ABSPATH' ) || exit;

add_action( 'woocommerce_account_dashboard', __NAMESPACE__ . '\\render_account_wallet' );
add_action( 'template_redirect', __NAMESPACE__ . '\\open_account_wallet' );
add_action( 'wp_enqueue_scripts', static function () {
	if ( is_account_page() && is_user_logged_in() ) {
		wp_enqueue_style( 'ove-wc-account-wallet', plugins_url( 'assets/account-wallet.css', OVE_WC_PLUGIN_FILE ), array(), '0.4.1' );
	}
} );

function account_wallet_purchase( $customer_id, $connection_id ) {
	$query = array(
		'customer_id' => $customer_id,
		'status'      => wc_get_is_paid_statuses(),
		'limit'       => 25,
		'paged'       => 1,
		'orderby'     => 'date',
		'order'       => 'DESC',
	);

	do {
		$orders = wc_get_orders( $query );
		foreach ( $orders as $order ) {
			$state = purchase_state( $order );
			if ( (int) $order->get_customer_id() === $customer_id && $order->is_paid()
				&& 'recorded' === ( $state['status'] ?? '' ) && $connection_id === ( $state['connection_id'] ?? '' ) ) {
				return $order;
			}
		}
		$query['paged']++;
	} while ( count( $orders ) === $query['limit'] );

	return null;
}

function render_account_wallet() {
	$customer_id = get_current_user_id();
	$store = connection();
	if ( ! $customer_id || empty( $store['id'] ) || empty( $store['token'] )
		|| ! account_wallet_purchase( $customer_id, $store['id'] ) ) {
		return;
	}
	?>
	<section class="ove-wc-wallet-card" aria-labelledby="ove-wc-wallet-heading">
		<div class="ove-wc-wallet-card__body">
			<span class="ove-wc-wallet-card__icon" aria-hidden="true"></span>
			<div>
				<h2 id="ove-wc-wallet-heading"><?php esc_html_e( 'Your loyalty card', 'ove-loyalty-for-woocommerce' ); ?></h2>
				<p><?php esc_html_e( 'Save your card to Apple Wallet or Google Wallet.', 'ove-loyalty-for-woocommerce' ); ?></p>
			</div>
		</div>
		<form method="post" action="<?php echo esc_url( wc_get_page_permalink( 'myaccount' ) ); ?>">
			<?php wp_nonce_field( 'ove_wc_open_wallet', 'ove_wc_wallet_nonce', false ); ?>
			<button type="submit" class="ove-wc-wallet-card__button"><?php esc_html_e( 'Add loyalty card', 'ove-loyalty-for-woocommerce' ); ?></button>
		</form>
	</section>
	<?php
}

function open_account_wallet() {
	if ( 'post' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' ) || ! is_account_page() || ! isset( $_POST['ove_wc_wallet_nonce'] ) ) {
		return;
	}

	$customer_id = get_current_user_id();
	if ( ! $customer_id || ! is_string( $_POST['ove_wc_wallet_nonce'] )
		|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['ove_wc_wallet_nonce'] ) ), 'ove_wc_open_wallet' ) ) {
		wp_die( '', '', array( 'response' => 403 ) );
	}

	$store = connection();
	if ( ! empty( $store['id'] ) && ! empty( $store['token'] ) ) {
		$order = account_wallet_purchase( $customer_id, $store['id'] );
		if ( $order ) {
			$order_id = (string) $order->get_id();
			$result = purchase_result( request_ove( 'GET', '/purchases/by-order/' . $order_id, $store['token'] ), $order_id );
			if ( null !== $result ) {
				redirect_to_wallet( $result['wallet_url'], 303 );
				exit;
			}
		}
	}

	wc_add_notice( __( 'The loyalty card could not be opened. Please try again.', 'ove-loyalty-for-woocommerce' ), 'error' );
	wp_safe_redirect( wc_get_page_permalink( 'myaccount' ), 303 );
	exit;
}
