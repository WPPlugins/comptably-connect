<?php
defined( 'ABSPATH' ) || exit;

/**
 * [comptably_shop]: ready-made storefront on one page. Product list -> product detail -> cart -> checkout,
 * saved in Comptably as a draft quote or invoice. The cart lives in the browser (localStorage), so the page
 * stays cacheable; the server re-reads every price from Comptably when the order is sent.
 *
 * Attributes: per_page=12 columns=3 category_id="" document="quote|invoice|choice" (default: setting).
 */
class CMPT_Shop {

	const PAGE_OPTION = 'cmpt_shop_page';

	public static function init() {
		add_shortcode( 'comptably_shop', array( __CLASS__, 'shortcode' ) );
		add_action( 'admin_post_cmpt_create_shop', array( __CLASS__, 'create_page' ) );
	}

	/** One click: create the shop page (or reuse it). */
	public static function create_page() {
		check_admin_referer( 'cmpt_create_shop' );
		current_user_can( 'manage_options' ) || wp_die( esc_html__( 'You are not allowed to do this.', 'comptably-connect' ), '', array( 'response' => 403 ) );
		$id = (int) get_option( self::PAGE_OPTION );
		if ( ! $id || 'trash' === get_post_status( $id ) || ! get_post( $id ) ) {
			$id = wp_insert_post(
				array(
					'post_type'    => 'page',
					'post_status'  => 'publish',
					'post_title'   => __( 'Shop', 'comptably-connect' ),
					'post_content' => '[comptably_shop]',
				)
			);
			if ( ! is_wp_error( $id ) ) {
				update_option( self::PAGE_OPTION, (int) $id, false );
			}
		}
		set_transient( 'cmpt_notice_' . get_current_user_id(), array( is_wp_error( $id ) ? 'err' : 'ok', is_wp_error( $id ) ? $id->get_error_message() : __( 'Shop page ready.', 'comptably-connect' ) ), 60 );
		wp_safe_redirect( admin_url( 'options-general.php?page=comptably-connect' ) );
		exit;
	}

	public static function shortcode( $atts ) {
		$a = shortcode_atts(
			array( 'per_page' => 12, 'columns' => 3, 'category_id' => '', 'document' => '' ),
			$atts,
			'comptably_shop'
		);
		$mode = in_array( $a['document'], array( 'quote', 'invoice', 'choice' ), true ) ? $a['document'] : CMPT_Settings::get( 'form_document' );
		CMPT_Orders::enqueue();

		$base = remove_query_arg( array( 'cmpt_product', 'cmpt_cart', 'cmpt_page' ) );
		ob_start();
		echo '<div class="cmpt-shop">';
		echo '<div class="cmpt-bar"><a href="' . esc_url( remove_query_arg( array( 'cmpt_product', 'cmpt_cart' ) ) ) . '">' . esc_html__( 'All products', 'comptably-connect' ) . '</a>';
		echo '<a class="cmpt-cartlink" href="' . esc_url( add_query_arg( 'cmpt_cart', '1', $base ) ) . '">' . esc_html__( 'Cart', 'comptably-connect' ) . ' (<span data-cmpt-count>0</span>)</a></div>';

		if ( isset( $_GET['cmpt_cart'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			self::cart_view( $mode );
		} elseif ( ! empty( $_GET['cmpt_product'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			self::detail_view( (int) $_GET['cmpt_product'], $base ); // phpcs:ignore WordPress.Security.NonceVerification
		} else {
			self::list_view( $a, $base );
		}
		echo '</div>';
		return ob_get_clean();
	}

	private static function error_box( $err, $fallback ) {
		echo '<p class="cmpt-msg">' . esc_html( current_user_can( 'manage_options' ) ? sprintf( /* translators: %s: error message returned by the Comptably API. */ __( 'Comptably: %s', 'comptably-connect' ), $err->get_error_message() ) : $fallback ) . '</p>';
	}

	/** data-* used by the add-to-cart JS. */
	private static function add_attrs( array $p ) {
		$price = CMPT_Products::price_of( $p );
		return sprintf(
			'data-id="%d" data-name="%s" data-sku="%s" data-price="%s"',
			(int) $p['id'],
			esc_attr( $p['name'] ),
			esc_attr( $p['sku'] ?? '' ),
			esc_attr( null === $price ? '' : (float) $price )
		);
	}

	private static function list_view( array $a, $base ) {
		$q    = isset( $_GET['cmpt_q'] ) ? sanitize_text_field( wp_unslash( $_GET['cmpt_q'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$page = isset( $_GET['cmpt_page'] ) ? max( 1, (int) $_GET['cmpt_page'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification
		$res  = CMPT_Products::fetch( array( 'page' => $page, 'per_page' => $a['per_page'], 'search' => $q, 'category_id' => (int) $a['category_id'] ?: '' ) );

		printf(
			'<form class="cmpt-search" method="get"><input type="search" name="cmpt_q" value="%s" placeholder="%s"><button type="submit">%s</button></form>',
			esc_attr( $q ),
			esc_attr__( 'Search a product', 'comptably-connect' ),
			esc_html__( 'Search', 'comptably-connect' )
		);
		if ( is_wp_error( $res ) ) {
			self::error_box( $res, __( 'Products are temporarily unavailable.', 'comptably-connect' ) );
			return;
		}
		if ( ! $res['data'] ) {
			echo '<p class="cmpt-msg">' . esc_html__( 'No product found.', 'comptably-connect' ) . '</p>';
			return;
		}
		echo '<ul class="cmpt-grid cmpt-cols-' . (int) max( 1, min( 6, (int) $a['columns'] ) ) . '">';
		foreach ( $res['data'] as $p ) {
			$price = CMPT_Products::price_of( $p );
			$url   = add_query_arg( 'cmpt_product', (int) $p['id'], $base );
			echo '<li class="cmpt-card"><a class="cmpt-thumb" href="' . esc_url( $url ) . '" aria-hidden="true" tabindex="-1">' . esc_html( mb_strtoupper( mb_substr( (string) $p['name'], 0, 1 ) ) ) . '</a>';
			echo '<h3 class="cmpt-name"><a href="' . esc_url( $url ) . '">' . esc_html( $p['name'] ) . '</a></h3>';
			if ( ! empty( $p['sku'] ) ) {
				echo '<span class="cmpt-sku">' . esc_html( $p['sku'] ) . '</span>';
			}
			if ( null !== $price ) {
				echo '<span class="cmpt-price">' . CMPT_Products::format_price( $price ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput
			}
			echo '<div class="cmpt-actions"><a class="cmpt-link" href="' . esc_url( $url ) . '">' . esc_html__( 'Details', 'comptably-connect' ) . '</a>';
			echo '<button type="button" class="cmpt-btn cmpt-add" ' . self::add_attrs( $p ) . '>' . esc_html__( 'Add to cart', 'comptably-connect' ) . '</button></div></li>'; // phpcs:ignore WordPress.Security.EscapeOutput -- attrs escaped.
		}
		echo '</ul>';
		$last = (int) ( $res['meta']['last_page'] ?? 1 );
		if ( $last > 1 ) {
			echo '<nav class="cmpt-pages">';
			if ( $page > 1 ) {
				echo '<a href="' . esc_url( add_query_arg( 'cmpt_page', $page - 1, $base ) ) . '">&larr; ' . esc_html__( 'Previous', 'comptably-connect' ) . '</a>';
			}
			echo '<span>' . esc_html( $page . ' / ' . $last ) . '</span>';
			if ( $page < $last ) {
				echo '<a href="' . esc_url( add_query_arg( 'cmpt_page', $page + 1, $base ) ) . '">' . esc_html__( 'Next', 'comptably-connect' ) . ' &rarr;</a>';
			}
			echo '</nav>';
		}
	}

	private static function detail_view( $id, $base ) {
		$res = CMPT_Client::cached_get( '/products/' . $id );
		if ( is_wp_error( $res ) || empty( $res['data'] ) || ! CMPT_Products::is_visible( $res['data'] ) ) {
			echo '<p class="cmpt-msg">' . esc_html__( 'Product not found.', 'comptably-connect' ) . '</p>';
			return;
		}
		$p     = $res['data'];
		$price = CMPT_Products::price_of( $p );

		$rows = array(
			__( 'Reference', 'comptably-connect' )   => $p['sku'] ?? '',
			__( 'Category', 'comptably-connect' )    => trim( ( $p['category_name'] ?? '' ) . ( ! empty( $p['sub_category_name'] ) ? ' / ' . $p['sub_category_name'] : '' ) ),
			__( 'Type', 'comptably-connect' )        => $p['type_product'] ?? '',
			__( 'Unit', 'comptably-connect' )        => $p['unit'] ?? '',
			__( 'Barcode', 'comptably-connect' )     => $p['barcode'] ?? '',
			__( 'Tax rate', 'comptably-connect' )    => isset( $p['tax'] ) ? (float) $p['tax'] . ' %' : '',
		);
		if ( 'none' !== CMPT_Settings::get( 'price_display' ) ) {
			$rows[ __( 'Price excl. tax', 'comptably-connect' ) ] = CMPT_Products::format_price( (float) ( $p['price_ht'] ?? 0 ) );
			$rows[ __( 'Price incl. tax', 'comptably-connect' ) ] = CMPT_Products::format_price( (float) ( $p['price'] ?? 0 ) );
		}
		if ( CMPT_Settings::get( 'show_stock' ) && isset( $p['quantity_available'] ) ) {
			$rows[ __( 'Availability', 'comptably-connect' ) ] = (float) $p['quantity_available'] > 0 ? __( 'In stock', 'comptably-connect' ) : __( 'Out of stock', 'comptably-connect' );
		}

		echo '<article class="cmpt-detail"><div class="cmpt-thumb cmpt-thumb-lg" aria-hidden="true">' . esc_html( mb_strtoupper( mb_substr( (string) $p['name'], 0, 1 ) ) ) . '</div><div>';
		echo '<h2 class="cmpt-name">' . esc_html( $p['name'] ) . '</h2>';
		if ( null !== $price ) {
			echo '<p class="cmpt-price cmpt-price-lg">' . CMPT_Products::format_price( $price ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		if ( ! empty( $p['description'] ) ) {
			echo '<p class="cmpt-desc">' . nl2br( esc_html( $p['description'] ) ) . '</p>';
		}
		echo '<table class="cmpt-specs"><tbody>';
		foreach ( $rows as $label => $val ) {
			if ( '' !== (string) $val ) {
				echo '<tr><th>' . esc_html( $label ) . '</th><td>' . wp_kses_post( $val ) . '</td></tr>'; // Prices come pre-escaped.
			}
		}
		echo '</tbody></table>';
		echo '<div class="cmpt-actions"><input type="number" min="1" max="' . (int) CMPT_Orders::MAX_QTY . '" value="1" class="cmpt-qty" aria-label="' . esc_attr__( 'Quantity', 'comptably-connect' ) . '">';
		echo '<button type="button" class="cmpt-btn cmpt-add" ' . self::add_attrs( $p ) . '>' . esc_html__( 'Add to cart', 'comptably-connect' ) . '</button></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- attrs escaped.
		echo '</div></article>';
	}

	private static function cart_view( $mode ) {
		$show_price = 'none' !== CMPT_Settings::get( 'price_display' );
		?>
		<div class="cmpt-cart" data-cmpt-cart>
			<p class="cmpt-msg" data-cmpt-empty><?php esc_html_e( 'Your cart is empty.', 'comptably-connect' ); ?></p>
			<div data-cmpt-full hidden>
				<table class="cmpt-table">
					<thead><tr><th><?php esc_html_e( 'Product', 'comptably-connect' ); ?></th><?php if ( $show_price ) : ?><th><?php esc_html_e( 'Price', 'comptably-connect' ); ?></th><?php endif; ?><th><?php esc_html_e( 'Qty', 'comptably-connect' ); ?></th><th></th></tr></thead>
					<tbody data-cmpt-body></tbody>
				</table>
				<?php if ( $show_price ) : ?><p class="cmpt-total"><?php esc_html_e( 'Estimated total:', 'comptably-connect' ); ?> <strong data-cmpt-total>0.00</strong></p><?php endif; ?>
				<form class="cmpt-order cmpt-checkout" method="post" novalidate data-cart>
					<input type="hidden" name="action" value="cmpt_submit_order">
					<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'cmpt_order' ) ); ?>">
					<input type="hidden" name="key" value="">
					<input type="hidden" name="mode" value="<?php echo esc_attr( $mode ); ?>">
					<input type="hidden" name="mode_sig" value="<?php echo esc_attr( CMPT_Orders::mode_sig( $mode ) ); ?>">
					<input type="text" name="website" value="" tabindex="-1" autocomplete="off" class="cmpt-hp" aria-hidden="true">
					<?php if ( 'choice' === $mode ) : ?>
						<fieldset class="cmpt-choice"><legend><?php esc_html_e( 'I want a', 'comptably-connect' ); ?></legend>
							<label><input type="radio" name="document" value="quote" checked> <?php esc_html_e( 'Quote', 'comptably-connect' ); ?></label>
							<label><input type="radio" name="document" value="invoice"> <?php esc_html_e( 'Invoice', 'comptably-connect' ); ?></label>
						</fieldset>
					<?php endif; ?>
					<div class="cmpt-fields">
						<label><?php esc_html_e( 'Name', 'comptably-connect' ); ?> *<input type="text" name="name" required maxlength="190"></label>
						<label><?php esc_html_e( 'Email', 'comptably-connect' ); ?> *<input type="email" name="email" required maxlength="190"></label>
						<label><?php esc_html_e( 'Phone', 'comptably-connect' ); ?><input type="tel" name="phone" maxlength="40"></label>
						<label><?php esc_html_e( 'Address', 'comptably-connect' ); ?><input type="text" name="address" maxlength="255"></label>
						<label><?php esc_html_e( 'City', 'comptably-connect' ); ?><input type="text" name="city" maxlength="100"></label>
					</div>
					<label class="cmpt-consent"><input type="checkbox" name="consent" value="1" required> <?php esc_html_e( 'I agree that my details are used to process this order.', 'comptably-connect' ); ?></label>
					<button type="submit" class="cmpt-btn"><?php echo esc_html( 'invoice' === $mode ? __( 'Place order', 'comptably-connect' ) : ( 'quote' === $mode ? __( 'Request my quote', 'comptably-connect' ) : __( 'Send', 'comptably-connect' ) ) ); ?></button>
					<p class="cmpt-result" role="status" aria-live="polite"></p>
				</form>
			</div>
		</div>
		<?php
	}
}
