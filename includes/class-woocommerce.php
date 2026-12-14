<?php
defined( 'ABSPATH' ) || exit;

/** Pushes WooCommerce orders to Comptably as draft invoices/quotes. HPOS compatible (uses the order object API). */
class CMPT_WooCommerce {

	public static function init() {
		add_action( 'before_woocommerce_init', function () {
			if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
				\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', CMPT_FILE, true );
			}
		} );
		add_action( 'woocommerce_init', array( __CLASS__, 'hooks' ) );
	}

	public static function hooks() {
		if ( ! CMPT_Settings::get( 'wc_enabled' ) ) {
			return;
		}
		add_action( 'woocommerce_order_status_' . CMPT_Settings::get( 'wc_status' ), array( __CLASS__, 'push' ), 20 );
		add_filter( 'woocommerce_order_actions', function ( $actions ) {
			$actions['cmpt_push'] = __( 'Send to Comptably', 'comptably-connect' );
			return $actions;
		} );
		add_action( 'woocommerce_order_action_cmpt_push', array( __CLASS__, 'push' ) );
	}

	public static function push( $order ) {
		$order = is_a( $order, 'WC_Order' ) ? $order : wc_get_order( $order );
		if ( ! $order || $order->get_meta( '_cmpt_doc_id' ) ) {
			return; // Already sent.
		}
		$res = self::send( $order );
		if ( is_wp_error( $res ) ) {
			$order->update_meta_data( '_cmpt_error', $res->get_error_message() );
			$order->add_order_note(
				sprintf(
					/* translators: %s: error message returned by the Comptably API. */
					__( 'Comptably: %s', 'comptably-connect' ),
					$res->get_error_message()
				)
			);
		} else {
			$order->update_meta_data( '_cmpt_doc_id', (int) $res['id'] );
			$order->update_meta_data( '_cmpt_doc_ref', (string) ( $res['ref'] ?? '' ) );
			$order->delete_meta_data( '_cmpt_error' );
			$ref = (string) ( $res['ref'] ?? '#' . $res['id'] );
			if ( 'quote' === CMPT_Settings::get( 'wc_document' ) ) {
				/* translators: %s: quote reference in Comptably. */
				$order->add_order_note( sprintf( __( 'Comptably quote: %s', 'comptably-connect' ), $ref ) );
			} else {
				/* translators: %s: invoice reference in Comptably. */
				$order->add_order_note( sprintf( __( 'Comptably invoice: %s', 'comptably-connect' ), $ref ) );
			}
		}
		$order->save();
	}

	private static function send( WC_Order $order ) {
		$company = $order->get_billing_company();
		$name    = trim( $company ?: $order->get_formatted_billing_full_name() );
		$email   = $order->get_billing_email();
		if ( '' === $name ) {
			$name = $email;
		}
		$customer = CMPT_Client::find_or_create_customer(
			array(
				'name'    => $name,
				'email'   => $email,
				'phone'   => $order->get_billing_phone(),
				'address' => trim( $order->get_billing_address_1() . ' ' . $order->get_billing_address_2() ),
				'city'    => $order->get_billing_city(),
			)
		);
		if ( is_wp_error( $customer ) ) {
			return $customer;
		}

		$lines = array();
		foreach ( $order->get_items() as $item ) {
			$qty = (float) $item->get_quantity();
			if ( $qty <= 0 ) {
				continue;
			}
			$total = (float) $item->get_total();       // After discounts, excl. tax.
			$tax   = (float) $item->get_total_tax();
			$line  = array(
				'product_name' => $item->get_name(),
				'quantity'     => $qty,
				'unit_price'   => round( $total / $qty, 4 ),
				'tax_rate'     => CMPT_Client::nearest_tax( $total > 0 ? $tax / $total * 100 : 0 ),
			);
			$product = $item->get_product();
			$id      = $product && $product->get_sku() ? self::match_product( $product ) : 0;
			if ( $id ) {
				$line['product_id'] = $id;
			}
			$lines[] = $line;
		}
		if ( ! $lines ) {
			return new WP_Error( 'cmpt_empty', __( 'Order has no lines.', 'comptably-connect' ) );
		}

		$key = 'wc-' . substr( md5( home_url() ), 0, 8 ) . '-' . $order->get_id();
		return CMPT_Client::create_document( CMPT_Settings::get( 'wc_document' ), $customer, $lines, $key, (float) $order->get_shipping_total() );
	}

	/** Comptably product id by exact SKU, remembered on the WC product. 0 when none. */
	private static function match_product( WC_Product $product ) {
		$cached = (int) $product->get_meta( '_cmpt_product_id' );
		if ( $cached ) {
			return $cached;
		}
		$sku = $product->get_sku();
		$res = CMPT_Client::get( '/products', array( 'search' => $sku, 'per_page' => 20 ) );
		if ( is_wp_error( $res ) ) {
			return 0;
		}
		foreach ( $res['data'] ?? array() as $row ) {
			if ( 0 === strcasecmp( (string) ( $row['sku'] ?? '' ), $sku ) ) {
				$product->update_meta_data( '_cmpt_product_id', (int) $row['id'] );
				$product->save_meta_data();
				return (int) $row['id'];
			}
		}
		return 0;
	}
}
