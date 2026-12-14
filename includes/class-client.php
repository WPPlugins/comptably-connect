<?php
defined( 'ABSPATH' ) || exit;

/** Thin HTTP client for the Comptably public API v1. Returns decoded arrays or WP_Error. */
class CMPT_Client {

	public static function is_configured() {
		return '' !== CMPT_Settings::get( 'api_key' );
	}

	private static function url( $path, $query = array() ) {
		$base = untrailingslashit( CMPT_Settings::get( 'base_url' ) );
		$url  = $base . '/' . ltrim( $path, '/' );
		return $query ? add_query_arg( array_map( 'rawurlencode', array_map( 'strval', $query ) ), $url ) : $url;
	}

	/**
	 * TLS verification. Always on, except on a local dev site (WP_ENVIRONMENT_TYPE=local) or when
	 * wp-config.php defines CMPT_SSL_VERIFY as false. Filter: cmpt_sslverify.
	 */
	public static function ssl_verify() {
		$verify = true;
		if ( defined( 'CMPT_SSL_VERIFY' ) ) {
			$verify = (bool) CMPT_SSL_VERIFY;
		} elseif ( 'local' === wp_get_environment_type() ) {
			$verify = false;
		}
		return (bool) apply_filters( 'cmpt_sslverify', $verify );
	}

	public static function request( $method, $path, $query = array(), $body = null, $idempotency_key = null ) {
		if ( ! self::is_configured() ) {
			return new WP_Error( 'cmpt_not_configured', __( 'Comptably API key is not set.', 'comptably-connect' ) );
		}
		$base = CMPT_Settings::get( 'base_url' );
		if ( 0 !== strpos( $base, 'https://' ) && ! in_array( wp_parse_url( $base, PHP_URL_HOST ), array( 'localhost', '127.0.0.1' ), true ) ) {
			return new WP_Error( 'cmpt_insecure', __( 'The API URL must use https.', 'comptably-connect' ) );
		}

		$headers = array(
			'Authorization' => 'Bearer ' . CMPT_Settings::get( 'api_key' ),
			'Accept'        => 'application/json',
			'User-Agent'    => 'ComptablyConnect/' . CMPT_VERSION . '; WordPress/' . get_bloginfo( 'version' ),
		);
		$args    = array( 'method' => $method, 'headers' => $headers, 'timeout' => 15, 'redirection' => 0, 'sslverify' => self::ssl_verify() );
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}
		if ( $idempotency_key ) {
			$args['headers']['Idempotency-Key'] = $idempotency_key;
		}

		$res = wp_remote_request( self::url( $path, $query ), $args );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'cmpt_http', $res->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );

		if ( $code >= 200 && $code < 300 && is_array( $data ) ) {
			return $data;
		}
		$msg = is_array( $data ) && ! empty( $data['message'] ) ? $data['message'] : 'HTTP ' . $code;
		if ( 404 === $code && ! is_array( $data ) ) {
			$msg = __( 'API not found (404). Is the public API enabled for your account?', 'comptably-connect' );
		} elseif ( 401 === $code ) {
			$msg = __( 'Invalid, revoked or expired API key.', 'comptably-connect' );
		} elseif ( 403 === $code && empty( $data['message'] ) ) {
			$msg = __( 'Access refused: the key lacks the needed permission or write access.', 'comptably-connect' );
		}
		return new WP_Error( 'cmpt_api_' . $code, $msg, array( 'status' => $code, 'errors' => $data['errors'] ?? array() ) );
	}

	public static function get( $path, $query = array() ) {
		return self::request( 'GET', $path, $query );
	}

	public static function post( $path, $body, $idempotency_key = null ) {
		return self::request( 'POST', $path, array(), $body, $idempotency_key );
	}

	/** GET with a transient cache. Errors are never cached. */
	public static function cached_get( $path, $query = array() ) {
		$ttl = (int) CMPT_Settings::get( 'cache_ttl' );
		if ( $ttl <= 0 ) {
			return self::get( $path, $query );
		}
		$key = 'cmpt_' . md5( CMPT_Settings::get( 'base_url' ) . CMPT_Settings::get( 'api_key' ) . $path . wp_json_encode( $query ) );
		$hit = get_transient( $key );
		if ( false !== $hit ) {
			return $hit;
		}
		$res = self::get( $path, $query );
		if ( ! is_wp_error( $res ) ) {
			set_transient( $key, $res, $ttl );
		}
		return $res;
	}

	public static function clear_cache() {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_cmpt\_%' OR option_name LIKE '\_transient\_timeout\_cmpt\_%'" ); // phpcs:ignore WordPress.DB
	}

	/** Find a customer by exact e-mail, else create it. Returns id or WP_Error. */
	public static function find_or_create_customer( array $c ) {
		$email = strtolower( trim( $c['email'] ?? '' ) );
		if ( $email ) {
			$found = self::get( '/customers', array( 'search' => $email, 'per_page' => 20 ) );
			if ( is_wp_error( $found ) ) {
				return $found;
			}
			foreach ( $found['data'] ?? array() as $row ) {
				if ( strtolower( (string) ( $row['email'] ?? '' ) ) === $email ) {
					return (int) $row['id'];
				}
			}
		}
		$body = array_filter(
			array(
				'name'    => $c['name'] ?? '',
				'email'   => $email,
				'phone'   => $c['phone'] ?? '',
				'address' => $c['address'] ?? '',
				'city'    => $c['city'] ?? '',
			),
			'strlen'
		);
		$res = self::post( '/customers', $body, 'wp-c-' . wp_generate_password( 20, false ) );
		return is_wp_error( $res ) ? $res : (int) ( $res['data']['id'] ?? 0 );
	}

	/** Create a draft quote or invoice. $type: quote|invoice. Returns the document array or WP_Error. */
	public static function create_document( $type, $customer_id, array $lines, $idempotency_key, $shipping = 0 ) {
		$body = array(
			'customer_id' => (int) $customer_id,
			'date'        => wp_date( 'Y-m-d' ),
			'status'      => 'draft',
			'lines'       => $lines,
		);
		if ( $shipping > 0 ) {
			$body['shipping'] = round( (float) $shipping, 2 );
		}
		$res = self::post( 'quote' === $type ? '/quotes' : '/invoices', $body, $idempotency_key );
		return is_wp_error( $res ) ? $res : ( $res['data'] ?? array() );
	}

	/** Map an arbitrary percent to the rates the API accepts. */
	public static function nearest_tax( $pct ) {
		$best = 0;
		foreach ( array( 0, 7, 10, 14, 20 ) as $r ) {
			if ( abs( $r - $pct ) < abs( $best - $pct ) ) {
				$best = $r;
			}
		}
		return $best;
	}
}
