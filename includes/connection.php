<?php

namespace OveLoyalty\WooCommerce;

defined( 'ABSPATH' ) || exit;

const CONNECTION_OPTION   = 'ove_wc_connection';
const INSTALLATION_OPTION = 'ove_wc_installation_id';

function connection() {
	$value = get_option( CONNECTION_OPTION, array() );
	return is_array( $value ) ? $value : array();
}

function connect_store( $key ) {
	if ( ! preg_match( '/\Aove_[a-f0-9]{64}\z/', $key ) ) {
		return 'invalid_key';
	}

	$encrypted_key = encrypt_connection_key( $key );
	if ( '' === $encrypted_key ) {
		return 'storage_error';
	}

	$installation = get_option( INSTALLATION_OPTION );
	if ( ! is_string( $installation ) || ! wp_is_uuid( $installation, 4 ) ) {
		$installation = wp_generate_uuid4();
		if ( ! update_option( INSTALLATION_OPTION, $installation, false ) ) {
			return 'storage_error';
		}
	}

	$site_url = home_url();
	$site_name = trim( wp_strip_all_tags( get_bloginfo( 'name' ) ) );
	$response = request_ove( 'POST', '/connections', $key, array(
		'platform'        => 'woocommerce',
		'installation_id' => $installation,
		'store_name'      => wp_html_excerpt( $site_name ?: wp_parse_url( $site_url, PHP_URL_HOST ), 255, '' ),
		'store_url'       => $site_url,
	) );

	if ( is_string( $response ) ) {
		return $response;
	}

	$result = $response['data'];
	if ( 401 === $response['status'] && 'invalid_integration_key' === ( $result['code'] ?? null ) ) {
		return 'invalid_key';
	}

	$token = $result['store_access_token'] ?? null;
	$id    = $result['connection_id'] ?? null;
	$name  = $result['merchant_name'] ?? null;
	if ( 200 !== $response['status'] || 'connected' !== ( $result['status'] ?? null )
		|| ! is_string( $id ) || ! wp_is_uuid( $id )
		|| ! is_string( $token ) || ! preg_match( '/\Aove_store_[a-f0-9]{64}\z/', $token )
		|| ! is_string( $name ) ) {
		return 'remote_error';
	}

	$state = array(
		'id'         => $id,
		'token'      => $token,
		'name'       => sanitize_text_field( $name ),
		'encrypted_key' => $encrypted_key,
	);

	return update_option( CONNECTION_OPTION, $state, false ) || connection() === $state
		? 'connected'
		: 'storage_error';
}

function encrypt_connection_key( $key ) {
	if ( ! function_exists( 'openssl_encrypt' ) || ! in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true ) ) {
		return '';
	}

	$iv = random_bytes( 12 );
	$ciphertext = openssl_encrypt(
		$key,
		'aes-256-gcm',
		hash_hmac( 'sha256', 'ove-wc-connection-key', wp_salt( 'auth' ), true ),
		OPENSSL_RAW_DATA,
		$iv,
		$tag
	);

	return false === $ciphertext ? '' : base64_encode( $iv . $tag . $ciphertext );
}

function saved_connection_key( $state ) {
	$encrypted = $state['encrypted_key'] ?? null;
	if ( ! is_string( $encrypted ) || ! function_exists( 'openssl_decrypt' ) ) {
		return '';
	}

	$payload = base64_decode( $encrypted, true );
	// The stored envelope contains a 12-byte IV, a 16-byte tag and a 68-byte key.
	if ( false === $payload || 96 !== strlen( $payload ) ) {
		return '';
	}

	$key = openssl_decrypt(
		substr( $payload, 28 ),
		'aes-256-gcm',
		hash_hmac( 'sha256', 'ove-wc-connection-key', wp_salt( 'auth' ), true ),
		OPENSSL_RAW_DATA,
		substr( $payload, 0, 12 ),
		substr( $payload, 12, 16 )
	);

	return is_string( $key ) && preg_match( '/\Aove_[a-f0-9]{64}\z/', $key ) ? $key : '';
}

function disconnect_store() {
	$state = connection();
	if ( empty( $state['token'] ) ) {
		return 'disconnected';
	}

	$response = request_ove( 'DELETE', '/connection', $state['token'] );
	if ( is_string( $response ) ) {
		return $response;
	}

	$result = $response['data'];
	if ( 401 === $response['status'] && 'invalid_store_token' === ( $result['code'] ?? null ) ) {
		return 'invalid_token';
	}
	if ( 200 !== $response['status'] || 'revoked' !== ( $result['status'] ?? null )
		|| $state['id'] !== ( $result['connection_id'] ?? null ) ) {
		return 'remote_error';
	}

	return delete_option( CONNECTION_OPTION ) || empty( connection() )
		? 'disconnected'
		: 'storage_error';
}

function ove_api_base() {
	if ( defined( 'OVE_WC_API_URL' ) ) {
		return untrailingslashit( OVE_WC_API_URL );
	}

	$host = wp_parse_url( home_url(), PHP_URL_HOST );
	if ( 'local' === wp_get_environment_type() || preg_match( '/\.test$/i', (string) $host ) ) {
		return 'http://loyalqr.test';
	}

	return 'https://app.ovemenu.com';
}

function redirect_to_wallet( $url, $status ) {
	$allow_ove = static function ( $hosts ) {
		$hosts[] = wp_parse_url( ove_api_base(), PHP_URL_HOST );

		return $hosts;
	};
	add_filter( 'allowed_redirect_hosts', $allow_ove );
	try {
		wp_safe_redirect( $url, $status, 'OVE Loyalty' );
	} finally {
		remove_filter( 'allowed_redirect_hosts', $allow_ove );
	}
}

function request_ove( $method, $path, $token, $payload = null ) {
	$base = ove_api_base();
	if ( 'http://loyalqr.test' !== $base && ( 'https' !== wp_parse_url( $base, PHP_URL_SCHEME ) || ! wp_parse_url( $base, PHP_URL_HOST ) ) ) {
		return 'invalid_api_url';
	}

	$args = array(
		'method'              => $method,
		'timeout'             => 12,
		'redirection'         => 0,
		'limit_response_size' => 8192,
		'headers'             => array(
			'Accept'        => 'application/json',
			'Authorization' => 'Bearer ' . $token,
		),
	);
	if ( null !== $payload ) {
		$args['headers']['Content-Type'] = 'application/json';
		$args['body'] = wp_json_encode( $payload );
		if ( false === $args['body'] ) {
			return 'remote_error';
		}
	}

	$response = wp_remote_request( $base . '/api/v1/integrations' . $path, $args );
	if ( is_wp_error( $response ) ) {
		return 'unreachable';
	}

	$status = (int) wp_remote_retrieve_response_code( $response );
	if ( 429 === $status ) {
		return 'rate_limited';
	}

	$data = json_decode( wp_remote_retrieve_body( $response ), true );

	return array( 'status' => $status, 'data' => is_array( $data ) ? $data : array() );
}

function update_connection( $operation, $key ) {
	return with_store_lock( 'settings', static function () use ( $operation, $key ) {
		return 'disconnect' === $operation ? disconnect_store() : connect_store( $key );
	} ) ?? 'busy';
}

/** Serialize each order's sync and administrative token changes independently. */
function with_store_lock( $scope, callable $action ) {
	global $wpdb;
	$lock = 'ove_wc_' . substr( hash( 'sha256', DB_NAME . ':' . $wpdb->options . ':' . $scope ), 0, 48 );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- An advisory lock belongs to the current database connection.
	if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
		return null;
	}

	try {
		return $action();
	} finally {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Release the advisory lock on the same connection.
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
	}
}
