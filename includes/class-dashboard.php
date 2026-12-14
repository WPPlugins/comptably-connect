<?php
defined( 'ABSPATH' ) || exit;

/** WordPress dashboard card: connection status, counts and the latest documents saved in Comptably. */
class CMPT_Dashboard {

	public static function init() {
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'css' ) );
	}

	public static function register() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_add_dashboard_widget( 'cmpt_dashboard', 'Comptably', array( __CLASS__, 'render' ) );
	}

	public static function css( $hook ) {
		if ( 'index.php' === $hook && current_user_can( 'manage_options' ) ) {
			wp_enqueue_style( 'cmpt-admin', CMPT_URL . 'assets/admin.css', array(), CMPT_VERSION );
		}
	}

	/** Web address of the Comptably app, derived from the API URL. */
	private static function app_url() {
		$u = wp_parse_url( CMPT_Settings::get( 'base_url' ) );
		return $u && ! empty( $u['host'] ) ? ( $u['scheme'] ?? 'https' ) . '://' . $u['host'] . ( ! empty( $u['port'] ) ? ':' . $u['port'] : '' ) : '';
	}

	public static function render() {
		$settings = admin_url( 'options-general.php?page=comptably-connect' );
		if ( ! CMPT_Client::is_configured() ) {
			echo '<p><strong>' . esc_html__( 'Welcome to Comptably Connect', 'comptably-connect' ) . '</strong><br>' . esc_html__( 'Show your Comptably products on your site and send orders straight into your accounting.', 'comptably-connect' ) . '</p>';
			CMPT_Settings::guide( true );
			echo '<p><a class="button button-primary" href="' . esc_url( $settings ) . '">' . esc_html__( 'Get started', 'comptably-connect' ) . '</a></p>';
			return;
		}

		// Not cached: one cheap call, and the connection status must never be stale.
		$me = CMPT_Client::get( '/' );
		if ( is_wp_error( $me ) ) {
			echo '<p style="color:#b32d2e"><strong>' . esc_html__( 'Not connected.', 'comptably-connect' ) . '</strong> ' . esc_html( $me->get_error_message() ) . '</p>';
			echo '<p><a class="button" href="' . esc_url( $settings ) . '">' . esc_html__( 'Settings', 'comptably-connect' ) . '</a></p>';
			return;
		}

		$name  = ! empty( $me['company_name'] ) ? $me['company_name'] : 'Comptably';
		$write = 'write' === ( $me['access'] ?? '' );
		echo '<p><strong>' . esc_html( $name ) . '</strong> &middot; <span style="color:#00a32a">&#9679;</span> ' . esc_html__( 'Connected', 'comptably-connect' );
		echo ' <span class="cmpt-st">(' . esc_html( $write ? __( 'read and write', 'comptably-connect' ) : __( 'read only', 'comptably-connect' ) ) . ')</span></p>';
		if ( ! $write ) {
			echo '<p class="cmpt-st">' . esc_html__( 'This key is read-only: orders cannot be saved. Create a write key in Comptably (Settings > API).', 'comptably-connect' ) . '</p>';
		}

		// Each call is independent: a missing module permission only hides its part.
		$products = CMPT_Client::cached_get( '/products', array( 'per_page' => 1 ) );
		$quotes   = CMPT_Client::cached_get( '/quotes', array( 'per_page' => 5 ) );
		$invoices = CMPT_Client::cached_get( '/invoices', array( 'per_page' => 5 ) );

		$stats = array();
		foreach ( array( __( 'Products', 'comptably-connect' ) => $products, __( 'Quotes', 'comptably-connect' ) => $quotes, __( 'Invoices', 'comptably-connect' ) => $invoices ) as $label => $res ) {
			if ( ! is_wp_error( $res ) ) {
				$stats[ $label ] = (int) ( $res['meta']['total'] ?? count( $res['data'] ?? array() ) );
			}
		}
		if ( $stats ) {
			echo '<div class="cmpt-dash-stats">';
			foreach ( $stats as $label => $n ) {
				echo '<div><strong>' . esc_html( number_format_i18n( $n ) ) . '</strong>' . esc_html( $label ) . '</div>';
			}
			echo '</div>';
		}

		// Month to date. One page of up to 100 documents: past that the figure is marked "+".
		$month = array();
		foreach ( array( 'quote' => '/quotes', 'invoice' => '/invoices' ) as $type => $path ) {
			$res = CMPT_Client::cached_get( $path, array( 'date_from' => wp_date( 'Y-m-01' ), 'per_page' => 100 ) );
			if ( is_wp_error( $res ) ) {
				continue;
			}
			$sum = 0;
			foreach ( $res['data'] ?? array() as $d ) {
				if ( ! in_array( strtolower( (string) ( $d['status'] ?? '' ) ), array( 'cancelled', 'rejected' ), true ) ) {
					$sum += (float) ( $d['total_ttc'] ?? 0 );
				}
			}
			$month[ $type ] = array( $sum, (int) ( $res['meta']['last_page'] ?? 1 ) > 1 );
		}
		if ( $month ) {
			echo '<p style="margin:0 0 12px"><strong>' . esc_html__( 'This month', 'comptably-connect' ) . '</strong> ' . esc_html__( '(incl. tax, excluding cancelled)', 'comptably-connect' ) . '<br>';
			$parts = array();
			foreach ( $month as $type => $v ) {
				$total = CMPT_Products::format_price( $v[0] ) . ( $v[1] ? '+' : '' ); // Already escaped.
				if ( 'quote' === $type ) {
					/* translators: %s: total amount of the quotes this month, with currency. */
					$parts[] = sprintf( esc_html__( 'Quotes: %s', 'comptably-connect' ), $total ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside.
				} else {
					/* translators: %s: total amount of the invoices this month, with currency. */
					$parts[] = sprintf( esc_html__( 'Invoices: %s', 'comptably-connect' ), $total ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside.
				}
			}
			echo implode( ' &middot; ', $parts ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}

		$rows = array();
		foreach ( array( 'quote' => $quotes, 'invoice' => $invoices ) as $type => $res ) {
			if ( is_wp_error( $res ) ) {
				continue;
			}
			foreach ( $res['data'] ?? array() as $d ) {
				$d['_type'] = $type;
				$rows[]     = $d;
			}
		}
		usort(
			$rows,
			function ( $a, $b ) {
				return strcmp( (string) ( $b['created_at'] ?? $b['date'] ?? '' ), (string) ( $a['created_at'] ?? $a['date'] ?? '' ) );
			}
		);
		$rows = array_slice( $rows, 0, 5 );

		echo '<h3 style="margin:8px 0 4px">' . esc_html__( 'Latest documents', 'comptably-connect' ) . '</h3>';
		if ( ! $rows ) {
			echo '<p class="cmpt-st">' . esc_html__( 'No document yet.', 'comptably-connect' ) . '</p>';
		} else {
			echo '<table><tbody>';
			foreach ( $rows as $d ) {
				printf(
					'<tr><td><strong>%s</strong><br><span class="cmpt-st">%s</span></td><td>%s</td><td style="text-align:right">%s<br><span class="cmpt-st">%s &middot; %s</span></td></tr>',
					esc_html( $d['ref'] ?? '#' . ( $d['id'] ?? '' ) ),
					esc_html( 'quote' === $d['_type'] ? __( 'Quote', 'comptably-connect' ) : __( 'Invoice', 'comptably-connect' ) ),
					esc_html( $d['customer_name'] ?? '' ),
					CMPT_Products::format_price( (float) ( $d['total_ttc'] ?? 0 ) ), // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside.
					esc_html( $d['status'] ?? '' ),
					esc_html( $d['date'] ?? '' )
				);
			}
			echo '</tbody></table>';
		}

		$shop = (int) get_option( CMPT_Shop::PAGE_OPTION );
		echo '<div class="cmpt-dash-actions">';
		if ( $shop && get_post( $shop ) && 'trash' !== get_post_status( $shop ) ) {
			echo '<a class="button button-primary" href="' . esc_url( get_permalink( $shop ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'View shop', 'comptably-connect' ) . '</a>';
		} else {
			echo '<a class="button button-primary" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=cmpt_create_shop' ), 'cmpt_create_shop' ) ) . '">' . esc_html__( 'Create the shop page', 'comptably-connect' ) . '</a>';
		}
		if ( self::app_url() ) {
			echo '<a class="button" href="' . esc_url( self::app_url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open Comptably', 'comptably-connect' ) . '</a>';
		}
		echo '<a class="button" href="' . esc_url( $settings ) . '">' . esc_html__( 'Settings', 'comptably-connect' ) . '</a>';
		echo '<a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=cmpt_clear_cache&back=dashboard' ), 'cmpt_clear_cache' ) ) . '">' . esc_html__( 'Refresh', 'comptably-connect' ) . '</a>';
		echo '</div>';
	}
}
