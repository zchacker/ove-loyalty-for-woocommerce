<?php

namespace OveLoyalty\WooCommerce;

defined( 'ABSPATH' ) || exit;

const SETTINGS_SLUG = 'ove-loyalty';

add_action( 'admin_menu', __NAMESPACE__ . '\\register_settings_page', 99 );
add_action( 'admin_init', __NAMESPACE__ . '\\redirect_previous_settings_tab' );
add_action( 'admin_post_ove_wc_update_connection', __NAMESPACE__ . '\\handle_connection_form' );

add_filter( 'plugin_action_links_' . plugin_basename( OVE_WC_PLUGIN_FILE ), static function ( $links ) {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return $links;
	}

	$settings_link = sprintf(
		'<a href="%s">%s</a>',
		esc_url( admin_url( 'admin.php?page=' . SETTINGS_SLUG ) ),
		esc_html__( 'Settings', 'ove-loyalty-for-woocommerce' )
	);

	return array( 'settings' => $settings_link ) + $links;
} );

function register_settings_page() {
	global $submenu;

	$position = null;
	foreach ( array_values( $submenu['woocommerce'] ?? array() ) as $index => $item ) {
		if ( 'wc-settings' === $item[2] ) {
			$position = $index;
			break;
		}
	}

	$title = __( 'OVE Loyalty Program', 'ove-loyalty-for-woocommerce' );
	add_submenu_page(
		'woocommerce',
		$title,
		$title,
		'manage_woocommerce',
		SETTINGS_SLUG,
		__NAMESPACE__ . '\\render_settings',
		$position
	);
}

function redirect_previous_settings_tab() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- These parameters only select a read-only settings page.
	$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- These parameters only select a read-only settings page.
	$tab = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
	if ( current_user_can( 'manage_woocommerce' ) && 'wc-settings' === $page && 'ove' === $tab ) {
		wp_safe_redirect( admin_url( 'admin.php?page=' . SETTINGS_SLUG ) );
		exit;
	}
}

function render_settings() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( esc_html__( 'You do not have permission to manage the OVE connection.', 'ove-loyalty-for-woocommerce' ), '', array( 'response' => 403 ) );
	}

	$state     = connection();
	$connected = ! empty( $state['token'] );
	$key       = saved_connection_key( $state );
	$phone_country = get_option( PHONE_COUNTRY_OPTION, '' );
	$countries     = WC()->countries->get_countries();
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'OVE Loyalty Program', 'ove-loyalty-for-woocommerce' ); ?></h1>
		<?php show_notice(); ?>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="ove_wc_update_connection">
			<?php wp_nonce_field( 'ove_wc_update_connection' ); ?>

			<p id="ove-integration-key-help"><?php esc_html_e( 'Copy the connection key from OVE settings, paste it here, and select Save. Saving sends this store’s details to OVE to verify the connection.', 'ove-loyalty-for-woocommerce' ); ?></p>
			<?php if ( $connected ) : ?>
				<p>
					<strong><?php esc_html_e( 'Connected to OVE', 'ove-loyalty-for-woocommerce' ); ?></strong>
					<?php if ( ! empty( $state['name'] ) ) : ?>
						<bdi><?php echo esc_html( $state['name'] ); ?></bdi>
					<?php endif; ?>
				</p>
				<?php if ( '' === $key ) : ?>
					<p><?php esc_html_e( 'This store is connected. Paste the key again and save to display it here.', 'ove-loyalty-for-woocommerce' ); ?></p>
				<?php endif; ?>
			<?php endif; ?>

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="ove-integration-key"><?php esc_html_e( 'Connection key', 'ove-loyalty-for-woocommerce' ); ?></label></th>
					<td>
						<input id="ove-integration-key" name="ove_key" type="text" dir="ltr"
							class="large-text code" maxlength="68" autocomplete="off" spellcheck="false"
							aria-describedby="ove-integration-key-help" placeholder="ove_…" value="<?php echo esc_attr( $key ); ?>">
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="ove-phone-country"><?php esc_html_e( 'Default country calling code', 'ove-loyalty-for-woocommerce' ); ?></label></th>
					<td>
						<select id="ove-phone-country" name="ove_phone_country" aria-describedby="ove-phone-country-help">
							<option value="" <?php selected( $phone_country, '' ); ?>><?php esc_html_e( 'Use the WooCommerce store country', 'ove-loyalty-for-woocommerce' ); ?></option>
							<?php foreach ( PHONE_COUNTRY_CODES as $country => $code ) : ?>
								<option value="<?php echo esc_attr( $country ); ?>" <?php selected( $phone_country, $country ); ?>>
									<?php echo esc_html( ( $countries[ $country ] ?? $country ) . ' (' . $code . ')' ); ?>
								</option>
							<?php endforeach; ?>
						</select>
						<p id="ove-phone-country-help" class="description"><?php esc_html_e( 'Used for local phone numbers when the order has no billing country.', 'ove-loyalty-for-woocommerce' ); ?></p>
					</td>
				</tr>
			</table>
			<p class="submit">
				<button class="button button-primary" type="submit" name="ove_operation" value="connect">
					<?php esc_html_e( 'Save', 'ove-loyalty-for-woocommerce' ); ?>
				</button>
				<button class="button" type="submit" name="ove_operation" value="phone_country">
					<?php esc_html_e( 'Save calling code', 'ove-loyalty-for-woocommerce' ); ?>
				</button>
				<?php if ( $connected ) : ?>
					<button class="button" type="submit" name="ove_operation" value="disconnect">
						<?php esc_html_e( 'Disconnect store', 'ove-loyalty-for-woocommerce' ); ?>
					</button>
				<?php endif; ?>
			</p>
		</form>
	</div>
	<?php
}

function handle_connection_form() {
	if ( 'post' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' ) || ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( esc_html__( 'You do not have permission to manage the OVE connection.', 'ove-loyalty-for-woocommerce' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'ove_wc_update_connection' );

	$operation = isset( $_POST['ove_operation'] ) && is_string( $_POST['ove_operation'] )
		? sanitize_text_field( wp_unslash( $_POST['ove_operation'] ) )
		: 'connect';
	$key = isset( $_POST['ove_key'] ) && is_string( $_POST['ove_key'] )
		? sanitize_text_field( wp_unslash( $_POST['ove_key'] ) )
		: '';
	if ( 'phone_country' === $operation ) {
		$country = isset( $_POST['ove_phone_country'] ) && is_string( $_POST['ove_phone_country'] )
			? sanitize_text_field( wp_unslash( $_POST['ove_phone_country'] ) )
			: null;
		$notice = save_phone_country( $country );
	} else {
		$notice = in_array( $operation, array( 'connect', 'disconnect' ), true )
			? update_connection( $operation, $key )
			: 'remote_error';
	}

	set_transient( notice_key(), $notice, 60 );
	wp_safe_redirect( admin_url( 'admin.php?page=' . SETTINGS_SLUG ), 303 );
	exit;
}

function save_phone_country( $country ) {
	if ( ! is_string( $country ) || ( '' !== $country && ! isset( PHONE_COUNTRY_CODES[ $country ] ) ) ) {
		return 'invalid_phone_country';
	}

	// Saving the calling code is local and does not rotate the store credential.
	return update_option( PHONE_COUNTRY_OPTION, $country, false ) || $country === get_option( PHONE_COUNTRY_OPTION, '' )
		? 'phone_country_saved'
		: 'storage_error';
}

function notice_key() {
	return 'ove_wc_notice_' . get_current_user_id();
}

function show_notice() {
	$code = get_transient( notice_key() );
	if ( ! is_string( $code ) ) {
		return;
	}
	delete_transient( notice_key() );

	$messages = array(
		'phone_country_saved'   => __( 'The default calling code was saved.', 'ove-loyalty-for-woocommerce' ),
		'invalid_phone_country' => __( 'Select a supported calling code.', 'ove-loyalty-for-woocommerce' ),
		'connected'       => __( 'Your store is now connected to OVE.', 'ove-loyalty-for-woocommerce' ),
		'disconnected'    => __( 'Your store has been disconnected from OVE.', 'ove-loyalty-for-woocommerce' ),
		'invalid_key'     => __( 'The connection key is invalid. Check the key and try again.', 'ove-loyalty-for-woocommerce' ),
		'invalid_token'   => __( 'OVE rejected the store credential. Reconnect the store to use OVE again.', 'ove-loyalty-for-woocommerce' ),
		'unreachable'     => __( 'WordPress could not reach OVE. Check the server connection and try again.', 'ove-loyalty-for-woocommerce' ),
		'rate_limited'    => __( 'Too many attempts. Wait a minute and try again.', 'ove-loyalty-for-woocommerce' ),
		'busy'            => __( 'A connection change is already in progress. Try again shortly.', 'ove-loyalty-for-woocommerce' ),
		'storage_error'   => __( 'WordPress could not save the connection state. Try again.', 'ove-loyalty-for-woocommerce' ),
		'invalid_api_url' => __( 'The OVE URL is invalid. Use an HTTPS URL or the local development URL.', 'ove-loyalty-for-woocommerce' ),
		'remote_error'    => __( 'OVE could not complete the operation. Try again.', 'ove-loyalty-for-woocommerce' ),
	);
	$class = in_array( $code, array( 'connected', 'disconnected', 'phone_country_saved' ), true ) ? 'notice-success' : 'notice-error';
	printf(
		'<div class="notice %s" role="status"><p>%s</p></div>',
		esc_attr( $class ),
		esc_html( $messages[ $code ] ?? $messages['remote_error'] )
	);
}
