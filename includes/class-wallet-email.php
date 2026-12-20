<?php

namespace OveLoyalty\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Wallet_Email extends \WC_Email {
	private $purchase = array();

	public function __construct() {
		$this->id = 'ove_wallet_card';
		$this->customer_email = true;
		$this->title = __( 'OVE loyalty card', 'ove-loyalty-for-woocommerce' );
		$this->description = __( 'Sent after a paid order earns loyalty with OVE.', 'ove-loyalty-for-woocommerce' );
		$this->placeholders = array( '{order_number}' => '' );
		parent::__construct();
	}

	public function get_default_subject() {
		return __( 'Your loyalty card for order #{order_number}', 'ove-loyalty-for-woocommerce' );
	}

	public function get_default_heading() {
		return __( 'Your loyalty card is ready', 'ove-loyalty-for-woocommerce' );
	}

	public function send_for_order( \WC_Order $order, array $purchase ) {
		$this->setup_locale();
		$this->object = $order;
		$this->purchase = $purchase;
		$this->recipient = $order->get_billing_email();
		$this->placeholders['{order_number}'] = $order->get_order_number();

		try {
			return $this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
		} finally {
			$this->restore_locale();
			$this->object = null;
			$this->purchase = array();
			$this->recipient = '';
			$this->placeholders['{order_number}'] = '';
		}
	}

	public function get_content_html() {
		$card = $this->card();
		ob_start();
		do_action( 'woocommerce_email_header', $this->get_heading(), $this );
		?>
		<p><?php echo esc_html( $card['reward'] ); ?></p>
		<p><?php esc_html_e( 'Save your card to Apple Wallet or Google Wallet.', 'ove-loyalty-for-woocommerce' ); ?></p>
		<p><a href="<?php echo esc_url( $card['url'] ); ?>" style="display:inline-block;padding:12px 22px;border-radius:8px;background:#4827a6;color:#ffffff;font-weight:bold;text-decoration:none;"><?php esc_html_e( 'Add loyalty card', 'ove-loyalty-for-woocommerce' ); ?></a></p>
		<?php if ( $this->get_additional_content() ) : ?>
			<?php echo wp_kses_post( wpautop( wptexturize( $this->get_additional_content() ) ) ); ?>
		<?php endif; ?>
		<?php
		do_action( 'woocommerce_email_footer', $this );

		return ob_get_clean();
	}

	public function get_content_plain() {
		$card = $this->card();

		return implode( "\n\n", array_filter( array(
			$this->get_heading(),
			$card['reward'],
			__( 'Save your card to Apple Wallet or Google Wallet.', 'ove-loyalty-for-woocommerce' ),
			__( 'Add loyalty card', 'ove-loyalty-for-woocommerce' ) . ' ' . $card['url'],
			wp_strip_all_tags( $this->get_additional_content() ),
		) ) );
	}

	private function card() {
		if ( apply_filters( 'woocommerce_is_email_preview', false ) ) {
			$purchase = array( 'status' => 'recorded', 'type' => 'points', 'amount' => 25, 'wallet_url' => '' );
			return array( 'reward' => purchase_display( $purchase )['message'], 'url' => '#' );
		}

		return array(
			'reward' => purchase_display( $this->purchase )['message'],
			'url' => wallet_email_link( $this->object, $this->purchase['connection_id'] ),
		);
	}
}
