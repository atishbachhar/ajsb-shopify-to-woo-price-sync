<?php
/**
 * Settings storage: store URL, access token and matching options.
 *
 * Credentials defined as constants in wp-config.php (SHOPIFY_ACCESS_TOKEN and
 * SHOPIFY_STORE_URL or SHOPIFY_SHOP) take precedence over saved settings.
 *
 * @package AJSB
 */

defined( 'ABSPATH' ) || exit;

class AJSB_Settings {

	const OPTION       = 'ajsb_settings';
	const TOKEN_OPTION = 'ajsb_access_token';

	/**
	 * Saved settings merged with defaults.
	 */
	public static function all() {
		$saved = get_option( self::OPTION, array() );

		return wp_parse_args(
			is_array( $saved ) ? $saved : array(),
			array(
				'store_url' => '',
				'match_sku' => 1,
				'match_url' => 1,
			)
		);
	}

	public static function get( $key ) {
		$all = self::all();
		return $all[ $key ] ?? null;
	}

	public static function update( array $values ) {
		update_option( self::OPTION, array_merge( self::all(), $values ), false );
	}

	/**
	 * Store domain from a wp-config.php constant, or '' when none is defined.
	 */
	public static function shop_constant() {
		foreach ( array( 'SHOPIFY_STORE_URL', 'SHOPIFY_SHOP' ) as $name ) {
			if ( defined( $name ) && is_string( constant( $name ) ) && '' !== trim( constant( $name ) ) ) {
				return trim( constant( $name ) );
			}
		}
		return '';
	}

	/**
	 * Access token from a wp-config.php constant or environment variable.
	 */
	public static function token_constant() {
		if ( defined( 'SHOPIFY_ACCESS_TOKEN' ) && is_string( SHOPIFY_ACCESS_TOKEN ) ) {
			return trim( SHOPIFY_ACCESS_TOKEN );
		}
		$env = getenv( 'SHOPIFY_ACCESS_TOKEN' );
		return is_string( $env ) ? trim( $env ) : '';
	}

	/**
	 * Turn "https://name.myshopify.com/admin", "name.myshopify.com" or "name"
	 * into "name.myshopify.com". Returns '' when the value is not a valid
	 * myshopify.com domain (the Admin API is only served there).
	 */
	public static function normalize_shop( $raw ) {
		$shop = strtolower( trim( (string) $raw ) );
		$shop = preg_replace( '#^https?://#', '', $shop );
		$shop = preg_replace( '#[/?\#].*$#', '', $shop );

		if ( '' !== $shop && false === strpos( $shop, '.' ) ) {
			$shop .= '.myshopify.com';
		}

		return preg_match( '/^[a-z0-9][a-z0-9-]*\.myshopify\.com$/', $shop ) ? $shop : '';
	}

	public static function get_shop() {
		$constant = self::shop_constant();
		return self::normalize_shop( '' !== $constant ? $constant : self::get( 'store_url' ) );
	}

	public static function get_token() {
		$constant = self::token_constant();
		if ( '' !== $constant ) {
			return $constant;
		}
		return self::decrypt( (string) get_option( self::TOKEN_OPTION, '' ) );
	}

	public static function has_saved_token() {
		return '' !== (string) get_option( self::TOKEN_OPTION, '' );
	}

	public static function save_token( $token ) {
		update_option( self::TOKEN_OPTION, self::encrypt( $token ), false );
	}

	public static function clear_token() {
		delete_option( self::TOKEN_OPTION );
	}

	public static function is_configured() {
		return '' !== self::get_shop() && '' !== self::get_token();
	}

	/*
	 * The token is encrypted at rest with a key derived from the site's
	 * wp-config.php salts, so a database dump alone does not reveal it.
	 */

	private static function key() {
		return hash( 'sha256', wp_salt( 'auth' ) . '|ajsb', true );
	}

	private static function encrypt( $plain ) {
		if ( '' === $plain ) {
			return '';
		}
		if ( ! function_exists( 'openssl_encrypt' ) ) {
			return 'plain:' . base64_encode( $plain ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}
		$iv     = random_bytes( 16 );
		$cipher = openssl_encrypt( $plain, 'aes-256-cbc', self::key(), OPENSSL_RAW_DATA, $iv );
		$mac    = hash_hmac( 'sha256', $iv . $cipher, self::key(), true );

		return 'v1:' . base64_encode( $iv . $mac . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	private static function decrypt( $stored ) {
		if ( '' === $stored ) {
			return '';
		}
		if ( 0 === strpos( $stored, 'plain:' ) ) {
			return (string) base64_decode( substr( $stored, 6 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		}
		if ( 0 !== strpos( $stored, 'v1:' ) || ! function_exists( 'openssl_decrypt' ) ) {
			return '';
		}
		$raw = base64_decode( substr( $stored, 3 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw || strlen( $raw ) < 49 ) {
			return '';
		}
		$iv     = substr( $raw, 0, 16 );
		$mac    = substr( $raw, 16, 32 );
		$cipher = substr( $raw, 48 );

		// A mismatch means the salts changed; the token must be entered again.
		if ( ! hash_equals( hash_hmac( 'sha256', $iv . $cipher, self::key(), true ), $mac ) ) {
			return '';
		}
		$plain = openssl_decrypt( $cipher, 'aes-256-cbc', self::key(), OPENSSL_RAW_DATA, $iv );

		return false === $plain ? '' : $plain;
	}
}
