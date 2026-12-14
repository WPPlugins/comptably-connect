<?php
defined( 'ABSPATH' ) || exit;

/** [comptably_order] shortcode + AJAX handler: visitor picks products, a draft quote/invoice is created in Comptably. */
class CMPT_Orders {
	const MAX_LINES = 50;
	const MAX_QTY   = 10000;

	/** Order attempts allowed per IP in each throttle window. */
	const MAX_ATTEMPTS = 10;
	const WINDOW       = 600; // 10 minutes.

	public static function init() {
		add_shortcode( 'comptably_order', array( __CLASS__, 'shortcode' ) );
		add_action( 'wp_ajax_nopriv_cmpt_submit_order', array( __CLASS__, 'ajax' ) );
		add_action( 'wp_ajax_cmpt_submit_order', array( __CLASS__, 'ajax' ) );
	}

	/** Styles, script and its strings (shared by the order form and the shop). */
	public static function enqueue() {
		wp_enqueue_style( 'comptably-connect' );
		wp_enqueue_script( 'comptably-connect' );
		wp_localize_script(
			'comptably-connect',
			'CMPT',
			array(
				'ajax'     => admin_url( 'admin-ajax.php' ),
				'currency' => CMPT_Settings::get( 'currency' ),
				'showPrice' => 'none' !== CMPT_Settings::get( 'price_display' ),
				'maxQty'   => self::MAX_QTY,
				'sending'  => __( 'Sending...', 'comptably-connect' ),
				'added'    => __( 'Added to cart', 'comptably-connect' ),
				'remove'   => __( 'Remove', 'comptably-connect' ),
				'network'  => __( 'Network error.', 'comptably-connect' ),
			)
		);
	}

	public static function mode_sig( $mode ) {
		return wp_hash( 'cmpt_mode|' . $mode );
	}

	/** quote|invoice. A signed form mode wins (shop shortcode); otherwise the setting. */
	private static function resolve_document() {
		$mode = sanitize_key( wp_unslash( $_POST['mode'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification -- checked in ajax().
		$sig  = preg_replace( '/[^a-f0-9]/', '', strtolower( sanitize_text_field( wp_unslash( $_POST['mode_sig'] ?? '' ) ) ) ); // phpcs:ignore WordPress.Security.NonceVerification -- checked in ajax().
		if ( in_array( $mode, array( 'quote', 'invoice', 'choice' ), true ) && hash_equals( self::mode_sig( $mode ), $sig ) ) {
			if ( 'choice' === $mode ) {
				return 'invoice' === sanitize_key( wp_unslash( $_POST['document'] ?? '' ) ) ? 'invoice' : 'quote'; // phpcs:ignore WordPress.Security.NonceVerification
			}
			return $mode;
		}
		return 'invoice' === CMPT_Settings::get( 'form_document' ) ? 'invoice' : 'quote';
	}

	public static function shortcode( $atts ) {
		$a = shortcode_atts( array( 'per_page' => 50, 'category_id' => '' ), $atts, 'comptably_order' );
		self::enqueue();

		$res = CMPT_Products::fetch( array( 'per_page' => min( 100, (int) $a['per_page'] ), 'category_id' => (int) $a['category_id'] ?: '' ) );
		if ( is_wp_error( $res ) ) {
			return '<p class="cmpt-msg">' . esc_html( current_user_can( 'manage_options' ) ? sprintf( /* translators: %s: error message returned by the Comptably API. */ __( 'Comptably: %s', 'comptably-connect' ), $res->get_error_message() ) : __( 'Ordering is temporarily unavailable.', 'comptably-connect' ) ) . '</p>';
		}
		$show_price = 'none' !== CMPT_Settings::get( 'price_display' );

		ob_start();
		?>
		<form class="cmpt-order" method="post" novalidate>
			<input type="hidden" name="action" value="cmpt_submit_order">
			<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'cmpt_order' ) ); ?>">
			<input type="hidden" name="key" value="">
			<input type="text" name="website" value="" tabindex="-1" autocomplete="off" class="cmpt-hp" aria-hidden="true">
			<?php if ( $a['category_id'] ) : ?><input type="hidden" name="category_id" value="<?php echo esc_attr( (int) $a['category_id'] ); ?>"><?php endif; ?>
			<table class="cmpt-table">
				<thead><tr><th><?php esc_html_e( 'Product', 'comptably-connect' ); ?></th><?php if ( $show_price ) : ?><th><?php esc_html_e( 'Price', 'comptably-connect' ); ?></th><?php endif; ?><th><?php esc_html_e( 'Qty', 'comptably-connect' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( $res['data'] as $p ) : $price = CMPT_Products::price_of( $p ); ?>
					<tr>
						<td><?php echo esc_html( $p['name'] ); ?><?php if ( ! empty( $p['sku'] ) ) : ?> <small><?php echo esc_html( $p['sku'] ); ?></small><?php endif; ?></td>
						<?php if ( $show_price ) : ?><td><?php echo CMPT_Products::format_price( $price ); // phpcs:ignore WordPress.Security.EscapeOutput ?></td><?php endif; ?>
						<td><input type="number" min="0" max="<?php echo (int) self::MAX_QTY; ?>" step="1" value="0" name="qty[<?php echo (int) $p['id']; ?>]" data-price="<?php echo esc_attr( (float) $price ); ?>" aria-label="<?php echo esc_attr( $p['name'] ); ?>"></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php if ( $show_price ) : ?><p class="cmpt-total"><?php esc_html_e( 'Estimated total:', 'comptably-connect' ); ?> <strong data-cmpt-total>0.00</strong></p><?php endif; ?>
			<div class="cmpt-fields">
				<label><?php esc_html_e( 'Name', 'comptably-connect' ); ?> *<input type="text" name="name" required maxlength="190"></label>
				<label><?php esc_html_e( 'Email', 'comptably-connect' ); ?> *<input type="email" name="email" required maxlength="190"></label>
				<label><?php esc_html_e( 'Phone', 'comptably-connect' ); ?><input type="tel" name="phone" maxlength="40"></label>
				<label><?php esc_html_e( 'Address', 'comptably-connect' ); ?><input type="text" name="address" maxlength="255"></label>
				<label><?php esc_html_e( 'City', 'comptably-connect' ); ?><input type="text" name="city" maxlength="100"></label>
			</div>
			<label class="cmpt-consent"><input type="checkbox" name="consent" value="1" required> <?php esc_html_e( 'I agree that my details are used to process this order.', 'comptably-connect' ); ?></label>
			<button type="submit" class="cmpt-btn"><?php esc_html_e( 'Send my order', 'comptably-connect' ); ?></button>
			<p class="cmpt-result" role="status" aria-live="polite"></p>
		</form>
		<?php
		return ob_get_clean();
	}

	/**
	 * Counts one attempt for this IP in the current 10 minute window and returns the new total.
	 * The increment is atomic (cache incr or a single SQL statement), so parallel requests
	 * cannot read the same value and slip past the limit.
	 */
	private static function throttle_hit( $ip ) {
		global $wpdb;
		$bucket = (int) floor( time() / self::WINDOW );
		$name   = md5( $ip ) . '_' . $bucket;

		if ( wp_using_ext_object_cache() ) {
			wp_cache_add( $name, 0, 'cmpt_rl', self::WINDOW );
			$n = wp_cache_incr( $name, 1, 'cmpt_rl' );
			if ( false !== $n ) {
				return (int) $n;
			}
		}

		$option = '_cmpt_rl_' . $name;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic counter, a cached read would defeat it.
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'no') ON DUPLICATE KEY UPDATE option_value = option_value + 1", $option ) );
		$n = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option ) );
		if ( 1 === $n ) { // First hit of a window: drop the counters of past windows.
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name NOT LIKE %s", $wpdb->esc_like( '_cmpt_rl_' ) . '%', '%' . $wpdb->esc_like( '_' . $bucket ) ) );
		}
		// phpcs:enable
		return $n;
	}

	private static function fail( $msg, $code = 400 ) {
		wp_send_json_error( array( 'message' => $msg ), $code );
	}

	public static function ajax() {
		if ( ! check_ajax_referer( 'cmpt_order', '_wpnonce', false ) ) {
			self::fail( __( 'Session expired, please reload the page.', 'comptably-connect' ), 403 );
		}
		if ( ! empty( $_POST['website'] ) ) { // Honeypot: pretend success.
			wp_send_json_success( array( 'message' => __( 'Thank you, your order was sent.', 'comptably-connect' ) ) );
		}

		// Throttle: MAX_ATTEMPTS / 10 min / IP. Every attempt counts, valid or not, and it is counted
		// before any call to the Comptably API, so failing requests cannot be used to flood it.
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		if ( self::throttle_hit( $ip ) > self::MAX_ATTEMPTS ) {
			self::fail( __( 'Too many orders, try again later.', 'comptably-connect' ), 429 );
		}

		$name  = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) );
		$email = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) );
		if ( '' === $name || ! is_email( $email ) || empty( $_POST['consent'] ) ) {
			self::fail( __( 'Please fill in your name, a valid email and accept the consent.', 'comptably-connect' ), 422 );
		}

		$qty = isset( $_POST['qty'] ) && is_array( $_POST['qty'] ) ? wp_unslash( $_POST['qty'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$sel = array();
		foreach ( $qty as $id => $q ) {
			$id = (int) $id;
			$q  = (int) $q;
			if ( $id > 0 && $q > 0 ) {
				$sel[ $id ] = min( $q, self::MAX_QTY );
			}
		}
		if ( ! $sel || count( $sel ) > self::MAX_LINES ) {
			self::fail( __( 'Choose at least one product.', 'comptably-connect' ), 422 );
		}

		// Prices and tax come from Comptably, never from the browser.
		$lines = array();
		foreach ( $sel as $id => $q ) {
			$p = CMPT_Client::get( '/products/' . $id );
			if ( is_wp_error( $p ) || empty( $p['data'] ) || ! CMPT_Products::is_visible( $p['data'] ) ) {
				self::fail( __( 'A product is no longer available. Please reload the page.', 'comptably-connect' ), 422 );
			}
			$p       = $p['data'];
			$lines[] = array(
				'product_id' => $id,
				'quantity'   => $q,
				'unit_price' => (float) ( $p['price_ht'] ?? 0 ),
				'tax_rate'   => CMPT_Client::nearest_tax( (float) ( $p['tax'] ?? 20 ) ),
			);
		}

		$customer = CMPT_Client::find_or_create_customer(
			array(
				'name'    => $name,
				'email'   => $email,
				'phone'   => sanitize_text_field( wp_unslash( $_POST['phone'] ?? '' ) ),
				'address' => sanitize_text_field( wp_unslash( $_POST['address'] ?? '' ) ),
				'city'    => sanitize_text_field( wp_unslash( $_POST['city'] ?? '' ) ),
			)
		);
		if ( is_wp_error( $customer ) || ! $customer ) {
			self::log( 'customer', $customer );
			self::fail( __( 'Your order could not be sent. Please try again later.', 'comptably-connect' ), 502 );
		}

		$key = preg_replace( '/[^A-Za-z0-9_\-]/', '', sanitize_text_field( wp_unslash( $_POST['key'] ?? '' ) ) ); // Nonce checked above.
		$key = strlen( $key ) >= 8 && strlen( $key ) <= 90 ? 'wp-' . $key : 'wp-' . wp_generate_uuid4();
		$doc = CMPT_Client::create_document( self::resolve_document(), $customer, $lines, $key );
		if ( is_wp_error( $doc ) ) {
			self::log( 'document', $doc );
			self::fail( __( 'Your order could not be sent. Please try again later.', 'comptably-connect' ), 502 );
		}

		do_action( 'cmpt_order_created', $doc, $customer );
		wp_send_json_success( array( 'message' => __( 'Thank you, your order was sent. We will contact you shortly.', 'comptably-connect' ) ) );
	}

	private static function log( $step, $err ) {
		if ( is_wp_error( $err ) && defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( 'Comptably Connect [' . $step . ']: ' . $err->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
	}
}
