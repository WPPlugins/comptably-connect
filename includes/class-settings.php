<?php
defined( 'ABSPATH' ) || exit;

/** Settings page (Settings > Comptably) and option access. */
class CMPT_Settings {
	const OPTION = 'cmpt_settings';

	public static function defaults() {
		return array(
			'base_url'       => 'https://app.comptably.ma/api/v1',
			'api_key'        => '',
			'cache_ttl'      => 300,
			'currency'       => 'MAD',
			'price_display'  => 'ttc', // ttc | ht | none.
			'show_stock'     => 0,
			'form_document'  => 'quote', // quote | invoice. Always created as a draft.
			'wc_enabled'     => 0,
			'wc_status'      => 'processing',
			'wc_document'    => 'invoice',
		);
	}

	public static function get( $key = null ) {
		$all = wp_parse_args( get_option( self::OPTION, array() ), self::defaults() );
		return null === $key ? $all : ( $all[ $key ] ?? null );
	}

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_post_cmpt_test', array( __CLASS__, 'handle_test' ) );
		add_action( 'admin_post_cmpt_clear_cache', array( __CLASS__, 'handle_clear_cache' ) );
	}

	public static function menu() {
		add_options_page( 'Comptably', 'Comptably', 'manage_options', 'comptably-connect', array( __CLASS__, 'render' ) );
	}

	public static function register() {
		register_setting( 'cmpt', self::OPTION, array( 'sanitize_callback' => array( __CLASS__, 'sanitize' ) ) );
	}

	public static function sanitize( $in ) {
		$old = self::get();
		$d   = self::defaults();
		$out = array();

		$url = esc_url_raw( trim( (string) ( $in['base_url'] ?? '' ) ) );
		$out['base_url'] = $url ? untrailingslashit( $url ) : $d['base_url'];

		$key = trim( (string) ( $in['api_key'] ?? '' ) );
		// Empty field keeps the stored key (the key is never printed back).
		$out['api_key'] = '' === $key ? $old['api_key'] : preg_replace( '/[^A-Za-z0-9_\-]/', '', $key );

		$out['cache_ttl']     = max( 0, min( 86400, (int) ( $in['cache_ttl'] ?? $d['cache_ttl'] ) ) );
		$out['currency']      = strtoupper( substr( sanitize_text_field( $in['currency'] ?? $d['currency'] ), 0, 8 ) );
		$out['price_display'] = in_array( $in['price_display'] ?? '', array( 'ttc', 'ht', 'none' ), true ) ? $in['price_display'] : 'ttc';
		$out['show_stock']    = empty( $in['show_stock'] ) ? 0 : 1;
		$out['form_document'] = in_array( $in['form_document'] ?? '', array( 'quote', 'invoice', 'choice' ), true ) ? $in['form_document'] : 'quote';
		$out['wc_enabled']    = empty( $in['wc_enabled'] ) ? 0 : 1;
		$out['wc_status']     = in_array( $in['wc_status'] ?? '', array( 'processing', 'completed', 'on-hold' ), true ) ? $in['wc_status'] : 'processing';
		$out['wc_document']   = in_array( $in['wc_document'] ?? '', array( 'quote', 'invoice' ), true ) ? $in['wc_document'] : 'invoice';

		CMPT_Client::clear_cache();
		return $out;
	}

	public static function handle_test() {
		check_admin_referer( 'cmpt_test' );
		current_user_can( 'manage_options' ) || wp_die( esc_html__( 'You are not allowed to do this.', 'comptably-connect' ), '', array( 'response' => 403 ) );
		$res = CMPT_Client::get( '/' );
		if ( is_wp_error( $res ) ) {
			$msg = array( 'err', $res->get_error_message() );
		} else {
			/* translators: 1: company name, 2: company id, 3: access level */
			$msg = array( 'ok', sprintf( __( 'Connected to %1$s (company #%2$s), access: %3$s.', 'comptably-connect' ), ! empty( $res['company_name'] ) ? $res['company_name'] : '?', (int) ( $res['company_id'] ?? 0 ), $res['access'] ?? '?' ) );
			if ( ( $res['access'] ?? '' ) !== 'write' ) {
				$msg[1] .= ' ' . __( 'This key is read-only: products can be listed but orders cannot be created.', 'comptably-connect' );
			}
		}
		set_transient( 'cmpt_notice_' . get_current_user_id(), $msg, 60 );
		wp_safe_redirect( admin_url( 'options-general.php?page=comptably-connect' ) );
		exit;
	}

	public static function handle_clear_cache() {
		check_admin_referer( 'cmpt_clear_cache' );
		current_user_can( 'manage_options' ) || wp_die( esc_html__( 'You are not allowed to do this.', 'comptably-connect' ), '', array( 'response' => 403 ) );
		CMPT_Client::clear_cache();
		if ( isset( $_GET['back'] ) && 'dashboard' === sanitize_key( wp_unslash( $_GET['back'] ) ) ) { // Nonce checked above.
			wp_safe_redirect( admin_url( 'index.php' ) );
			exit;
		}
		set_transient( 'cmpt_notice_' . get_current_user_id(), array( 'ok', __( 'Cache cleared.', 'comptably-connect' ) ), 60 );
		wp_safe_redirect( admin_url( 'options-general.php?page=comptably-connect' ) );
		exit;
	}

	/** Welcome text + 4 steps with done marks. $compact: dashboard version. */
	public static function guide( $compact = false ) {
		$has_key = CMPT_Client::is_configured();
		$shop    = (int) get_option( CMPT_Shop::PAGE_OPTION );
		$has_shop = $shop && get_post( $shop ) && 'trash' !== get_post_status( $shop );
		$steps   = array(
			array( $has_key, __( 'Create an API key in Comptably', 'comptably-connect' ), __( 'Sign in with your company account (not an Office account, on a Team or Business plan), open Settings > API, click "New key" and choose "Read and write". Copy the key: it is shown once.', 'comptably-connect' ) ),
			array( $has_key, __( 'Paste it here and test', 'comptably-connect' ), __( 'Settings > Comptably: paste the key and click "Test connection". You should see your company name.', 'comptably-connect' ) ),
			array( $has_shop, __( 'Create your shop page', 'comptably-connect' ), __( 'One click creates a page with your products, product details, cart and checkout.', 'comptably-connect' ) ),
			array( false, __( 'Receive orders in Comptably', 'comptably-connect' ), __( 'Each order is saved as a draft quote or invoice, with the customer created or matched by email. Review and validate it in Comptably.', 'comptably-connect' ) ),
		);
		if ( $compact ) {
			echo '<div class="cmpt-guide">';
		} else {
			echo '<div class="cmpt-guide" style="background:#fff;border:1px solid #dcdcde;border-left:4px solid #2271b1;padding:16px 20px;margin:16px 0;max-width:820px">';
			echo '<h2 style="margin-top:0">' . esc_html__( 'Welcome to Comptably Connect', 'comptably-connect' ) . '</h2>';
			echo '<p>' . esc_html__( 'Your products live in Comptably. This plugin shows them on your website and sends the orders back into your accounting. Nothing is copied twice: prices and tax always come from Comptably.', 'comptably-connect' ) . '</p>';
		}
		echo '<ol style="margin:0;padding:0;list-style:none">';
		foreach ( $steps as $i => $st ) {
			$done = $st[0];
			echo '<li style="display:flex;gap:10px;margin:0 0 ' . ( $compact ? '6px' : '12px' ) . '"><span style="flex:none;width:24px;height:24px;border-radius:50%;text-align:center;line-height:24px;font-weight:600;color:#fff;background:' . ( $done ? '#00a32a' : '#2271b1' ) . '">' . ( $done ? '&#10003;' : (int) ( $i + 1 ) ) . '</span><span><strong>' . esc_html( $st[1] ) . '</strong>';
			if ( ! $compact ) {
				echo '<br><span style="color:#50575e">' . esc_html( $st[2] ) . '</span>';
			}
			echo '</span></li>';
		}
		echo '</ol>';
		if ( ! $compact ) {
			echo '<p style="color:#50575e;margin-bottom:0">' . esc_html__( 'Good to know: the key only works for your own company. You can revoke it at any time in Comptably. Orders are always drafts, so nothing is issued until you validate it.', 'comptably-connect' ) . '</p>';
		}
		echo '</div>';
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s      = self::get();
		$name   = self::OPTION;
		$notice = get_transient( 'cmpt_notice_' . get_current_user_id() );
		if ( $notice ) {
			delete_transient( 'cmpt_notice_' . get_current_user_id() );
			printf( '<div class="notice notice-%s"><p>%s</p></div>', 'ok' === $notice[0] ? 'success' : 'error', esc_html( $notice[1] ) );
		}
		if ( ! CMPT_Client::ssl_verify() ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'SSL verification is disabled (local site). Never keep this on a live site.', 'comptably-connect' ) . '</p></div>';
		}
		?>
		<div class="wrap">
			<h1>Comptably Connect</h1>
			<?php
			$show_welcome = isset( $_GET['welcome'] ) || ! CMPT_Client::is_configured(); // phpcs:ignore WordPress.Security.NonceVerification
			if ( $show_welcome ) {
				self::guide();
			} else {
				echo '<details style="max-width:820px;margin:12px 0"><summary style="cursor:pointer;font-weight:600">' . esc_html__( 'How it works', 'comptably-connect' ) . '</summary>';
				self::guide();
				echo '</details>';
			}
			?>
			<form method="post" action="options.php">
				<?php settings_fields( 'cmpt' ); ?>
				<h2><?php esc_html_e( 'Connection', 'comptably-connect' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr><th><label for="cmpt_key"><?php esc_html_e( 'API key', 'comptably-connect' ); ?></label></th>
						<td><input id="cmpt_key" type="password" class="regular-text" autocomplete="new-password" name="<?php echo esc_attr( $name ); ?>[api_key]" value="" placeholder="<?php echo $s['api_key'] ? esc_attr( 'cmp_••••' . substr( $s['api_key'], -4 ) ) : 'cmp_...'; ?>">
						<p class="description"><?php esc_html_e( 'Create it in Comptably: Settings > API. Use a "write" key to take orders, "read" to only list products. Leave empty to keep the saved key.', 'comptably-connect' ); ?></p></td></tr>
					<tr><th><label for="cmpt_url"><?php esc_html_e( 'API URL', 'comptably-connect' ); ?></label></th>
						<td><input id="cmpt_url" type="url" class="regular-text" name="<?php echo esc_attr( $name ); ?>[base_url]" value="<?php echo esc_attr( $s['base_url'] ); ?>"></td></tr>
				</table>
				<h2><?php esc_html_e( 'Products', 'comptably-connect' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr><th><label for="cmpt_ttl"><?php esc_html_e( 'Cache (seconds)', 'comptably-connect' ); ?></label></th>
						<td><input id="cmpt_ttl" type="number" min="0" max="86400" name="<?php echo esc_attr( $name ); ?>[cache_ttl]" value="<?php echo esc_attr( $s['cache_ttl'] ); ?>"><p class="description"><?php esc_html_e( '0 disables the cache. Product lists are cached so visitors do not hit the API.', 'comptably-connect' ); ?></p></td></tr>
					<tr><th><label for="cmpt_cur"><?php esc_html_e( 'Currency label', 'comptably-connect' ); ?></label></th>
						<td><input id="cmpt_cur" type="text" size="6" name="<?php echo esc_attr( $name ); ?>[currency]" value="<?php echo esc_attr( $s['currency'] ); ?>"></td></tr>
					<tr><th><?php esc_html_e( 'Prices', 'comptably-connect' ); ?></th>
						<td><select name="<?php echo esc_attr( $name ); ?>[price_display]">
							<option value="ttc" <?php selected( $s['price_display'], 'ttc' ); ?>><?php esc_html_e( 'Incl. tax (TTC)', 'comptably-connect' ); ?></option>
							<option value="ht" <?php selected( $s['price_display'], 'ht' ); ?>><?php esc_html_e( 'Excl. tax (HT)', 'comptably-connect' ); ?></option>
							<option value="none" <?php selected( $s['price_display'], 'none' ); ?>><?php esc_html_e( 'Hidden', 'comptably-connect' ); ?></option></select>
						<label style="margin-left:1em"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[show_stock]" value="1" <?php checked( $s['show_stock'] ); ?>> <?php esc_html_e( 'Show stock', 'comptably-connect' ); ?></label></td></tr>
				</table>
				<h2><?php esc_html_e( 'Order form', 'comptably-connect' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr><th><?php esc_html_e( 'Creates a', 'comptably-connect' ); ?></th>
						<td><select name="<?php echo esc_attr( $name ); ?>[form_document]">
							<option value="quote" <?php selected( $s['form_document'], 'quote' ); ?>><?php esc_html_e( 'Quote (draft)', 'comptably-connect' ); ?></option>
							<option value="invoice" <?php selected( $s['form_document'], 'invoice' ); ?>><?php esc_html_e( 'Invoice (draft)', 'comptably-connect' ); ?></option>
							<option value="choice" <?php selected( $s['form_document'], 'choice' ); ?>><?php esc_html_e( 'Let the customer choose (shop only)', 'comptably-connect' ); ?></option></select>
						<p class="description"><?php esc_html_e( 'Always a draft: you validate it in Comptably. Prices come from Comptably, never from the browser.', 'comptably-connect' ); ?></p></td></tr>
				</table>
				<h2>WooCommerce</h2>
				<?php if ( ! class_exists( 'WooCommerce' ) ) : ?>
					<p><em><?php esc_html_e( 'WooCommerce is not active. These options apply once it is.', 'comptably-connect' ); ?></em></p>
				<?php endif; ?>
				<table class="form-table" role="presentation">
					<tr><th><?php esc_html_e( 'Push orders', 'comptably-connect' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[wc_enabled]" value="1" <?php checked( $s['wc_enabled'] ); ?>> <?php esc_html_e( 'Send WooCommerce orders to Comptably', 'comptably-connect' ); ?></label><br><br>
						<select name="<?php echo esc_attr( $name ); ?>[wc_status]">
							<?php foreach ( array( 'processing', 'completed', 'on-hold' ) as $st ) : ?>
								<option value="<?php echo esc_attr( $st ); ?>" <?php selected( $s['wc_status'], $st ); ?>><?php echo esc_html( sprintf( /* translators: order status */ __( 'When order becomes: %s', 'comptably-connect' ), $st ) ); ?></option>
							<?php endforeach; ?></select>
						<select name="<?php echo esc_attr( $name ); ?>[wc_document]">
							<option value="invoice" <?php selected( $s['wc_document'], 'invoice' ); ?>><?php esc_html_e( 'Create invoice (draft)', 'comptably-connect' ); ?></option>
							<option value="quote" <?php selected( $s['wc_document'], 'quote' ); ?>><?php esc_html_e( 'Create quote (draft)', 'comptably-connect' ); ?></option></select>
						<p class="description"><?php esc_html_e( 'Lines are matched to Comptably products by SKU; unmatched lines are sent as free text. A failed push adds an order note and can be retried from the order actions.', 'comptably-connect' ); ?></p></td></tr>
				</table>
				<?php submit_button(); ?>
			</form>
			<hr>
			<p>
				<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=cmpt_test' ), 'cmpt_test' ) ); ?>"><?php esc_html_e( 'Test connection', 'comptably-connect' ); ?></a>
				<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=cmpt_clear_cache' ), 'cmpt_clear_cache' ) ); ?>"><?php esc_html_e( 'Clear cache', 'comptably-connect' ); ?></a>
			</p>
			<h2><?php esc_html_e( 'Ready-made shop', 'comptably-connect' ); ?></h2>
			<?php $shop = (int) get_option( CMPT_Shop::PAGE_OPTION ); $shop_ok = $shop && get_post( $shop ) && 'trash' !== get_post_status( $shop ); ?>
			<p><?php esc_html_e( 'One page with the product list, product details, cart and checkout. Orders are saved in Comptably as a draft quote or invoice.', 'comptably-connect' ); ?></p>
			<p>
				<?php if ( $shop_ok ) : ?>
					<a class="button button-primary" href="<?php echo esc_url( get_permalink( $shop ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'View shop page', 'comptably-connect' ); ?></a>
					<a class="button" href="<?php echo esc_url( get_edit_post_link( $shop ) ); ?>"><?php esc_html_e( 'Edit page', 'comptably-connect' ); ?></a>
				<?php else : ?>
					<a class="button button-primary" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=cmpt_create_shop' ), 'cmpt_create_shop' ) ); ?>"><?php esc_html_e( 'Create the shop page', 'comptably-connect' ); ?></a>
				<?php endif; ?>
			</p>
			<h2><?php esc_html_e( 'Shortcodes', 'comptably-connect' ); ?></h2>
			<p><code>[comptably_shop per_page="12" columns="3" document="quote|invoice|choice"]</code> &mdash; <?php esc_html_e( 'full shop', 'comptably-connect' ); ?></p>
			<p><code>[comptably_products per_page="12" columns="3" category_id="" search="yes"]</code> &mdash; <?php esc_html_e( 'product grid', 'comptably-connect' ); ?></p>
			<p><code>[comptably_order per_page="50" category_id=""]</code> &mdash; <?php esc_html_e( 'order form', 'comptably-connect' ); ?></p>
		</div>
		<?php
	}
}
