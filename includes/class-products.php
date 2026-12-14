<?php
defined( 'ABSPATH' ) || exit;

/** [comptably_products] shortcode: grid of products read from Comptably. */
class CMPT_Products {

	public static function init() {
		add_shortcode( 'comptably_products', array( __CLASS__, 'shortcode' ) );
		add_action( 'init', array( __CLASS__, 'assets' ) ); // Early: block themes render shortcodes before wp_enqueue_scripts.
	}

	public static function assets() {
		wp_register_style( 'comptably-connect', CMPT_URL . 'assets/comptably.css', array(), CMPT_VERSION );
		wp_register_script( 'comptably-connect', CMPT_URL . 'assets/comptably.js', array(), CMPT_VERSION, true );
	}

	public static function format_price( $amount ) {
		return esc_html( number_format_i18n( (float) $amount, 2 ) . ' ' . CMPT_Settings::get( 'currency' ) );
	}

	/** Price to show for a product according to settings, or '' when hidden. */
	public static function price_of( array $p ) {
		switch ( CMPT_Settings::get( 'price_display' ) ) {
			case 'none':
				return null;
			case 'ht':
				return (float) ( $p['price_ht'] ?? 0 );
			default:
				return (float) ( $p['price'] ?? $p['price_ht'] ?? 0 );
		}
	}

	public static function fetch( $args ) {
		$query = array_filter(
			array(
				'page'        => max( 1, (int) ( $args['page'] ?? 1 ) ),
				'per_page'    => max( 1, min( 100, (int) ( $args['per_page'] ?? 12 ) ) ),
				'search'      => $args['search'] ?? '',
				'category_id' => $args['category_id'] ?? '',
				'sort_by'     => 'name',
				'sort_dir'    => 'asc',
			),
			function ( $v ) {
				return '' !== $v && null !== $v;
			}
		);
		$res = CMPT_Client::cached_get( '/products', $query );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$rows = array_values( array_filter( $res['data'] ?? array(), array( __CLASS__, 'is_visible' ) ) );
		return array( 'data' => $rows, 'meta' => $res['meta'] ?? array() );
	}

	/** False for products the shop hides (inactive, archived, disabled). Used by the list, the detail view and the order handler. */
	public static function is_visible( $p ) {
		$hidden = apply_filters( 'cmpt_hidden_product_statuses', array( 'inactive', 'archived', 'disabled' ) );
		return ! in_array( strtolower( (string) ( is_array( $p ) ? ( $p['status'] ?? '' ) : '' ) ), $hidden, true );
	}

	public static function shortcode( $atts ) {
		$a = shortcode_atts(
			array( 'per_page' => 12, 'columns' => 3, 'category_id' => '', 'search' => 'no' ),
			$atts,
			'comptably_products'
		);
		wp_enqueue_style( 'comptably-connect' );

		$q    = isset( $_GET['cmpt_q'] ) ? sanitize_text_field( wp_unslash( $_GET['cmpt_q'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$page = isset( $_GET['cmpt_page'] ) ? max( 1, (int) $_GET['cmpt_page'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification
		$res  = self::fetch( array( 'page' => $page, 'per_page' => $a['per_page'], 'search' => $q, 'category_id' => (int) $a['category_id'] ?: '' ) );

		ob_start();
		echo '<div class="cmpt-products cmpt-cols-' . (int) max( 1, min( 6, (int) $a['columns'] ) ) . '">';
		if ( 'yes' === $a['search'] ) {
			printf(
				'<form class="cmpt-search" method="get"><input type="search" name="cmpt_q" value="%s" placeholder="%s"><button type="submit">%s</button></form>',
				esc_attr( $q ),
				esc_attr__( 'Search a product', 'comptably-connect' ),
				esc_html__( 'Search', 'comptably-connect' )
			);
		}
		if ( is_wp_error( $res ) ) {
			// Visitors get a neutral message; admins see the cause.
			echo '<p class="cmpt-msg">' . esc_html( current_user_can( 'manage_options' ) ? sprintf( /* translators: %s: error message returned by the Comptably API. */ __( 'Comptably: %s', 'comptably-connect' ), $res->get_error_message() ) : __( 'Products are temporarily unavailable.', 'comptably-connect' ) ) . '</p></div>';
			return ob_get_clean();
		}
		if ( ! $res['data'] ) {
			echo '<p class="cmpt-msg">' . esc_html__( 'No product found.', 'comptably-connect' ) . '</p></div>';
			return ob_get_clean();
		}
		echo '<ul class="cmpt-grid">';
		foreach ( $res['data'] as $p ) {
			self::card( $p );
		}
		echo '</ul>';
		self::pagination( $res['meta'], $page );
		echo '</div>';
		return ob_get_clean();
	}

	private static function card( array $p ) {
		$price = self::price_of( $p );
		echo '<li class="cmpt-card"><div class="cmpt-thumb" aria-hidden="true">' . esc_html( mb_strtoupper( mb_substr( (string) $p['name'], 0, 1 ) ) ) . '</div>';
		echo '<h3 class="cmpt-name">' . esc_html( $p['name'] ) . '</h3>';
		if ( ! empty( $p['sku'] ) ) {
			echo '<span class="cmpt-sku">' . esc_html( $p['sku'] ) . '</span>';
		}
		if ( ! empty( $p['description'] ) ) {
			echo '<p class="cmpt-desc">' . esc_html( wp_trim_words( $p['description'], 20 ) ) . '</p>';
		}
		if ( null !== $price ) {
			echo '<span class="cmpt-price">' . self::format_price( $price ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in format_price.
		}
		if ( CMPT_Settings::get( 'show_stock' ) && isset( $p['quantity_available'] ) ) {
			$in = (float) $p['quantity_available'] > 0;
			echo '<span class="cmpt-stock ' . ( $in ? 'in' : 'out' ) . '">' . esc_html( $in ? __( 'In stock', 'comptably-connect' ) : __( 'Out of stock', 'comptably-connect' ) ) . '</span>';
		}
		echo '</li>';
	}

	private static function pagination( array $meta, $page ) {
		$last = (int) ( $meta['last_page'] ?? 1 );
		if ( $last <= 1 ) {
			return;
		}
		echo '<nav class="cmpt-pages">';
		if ( $page > 1 ) {
			echo '<a href="' . esc_url( add_query_arg( 'cmpt_page', $page - 1 ) ) . '">&larr; ' . esc_html__( 'Previous', 'comptably-connect' ) . '</a>';
		}
		echo '<span>' . esc_html( $page . ' / ' . $last ) . '</span>';
		if ( $page < $last ) {
			echo '<a href="' . esc_url( add_query_arg( 'cmpt_page', $page + 1 ) ) . '">' . esc_html__( 'Next', 'comptably-connect' ) . ' &rarr;</a>';
		}
		echo '</nav>';
	}
}
