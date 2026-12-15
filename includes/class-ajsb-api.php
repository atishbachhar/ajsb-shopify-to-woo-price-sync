<?php
/**
 * Minimal Shopify Admin GraphQL client with retry and rate-limit handling.
 *
 * @package AJSB
 */

defined( 'ABSPATH' ) || exit;

class AJSB_API {

	const MAX_ATTEMPTS = 5;
	const MAX_WAIT     = 10; // Seconds to wait at most before one retry.

	private $shop;
	private $token;

	public function __construct( $shop = null, $token = null ) {
		$this->shop  = null === $shop ? AJSB_Settings::get_shop() : $shop;
		$this->token = null === $token ? AJSB_Settings::get_token() : $token;
	}

	public function is_configured() {
		return '' !== $this->shop && '' !== $this->token;
	}

	/**
	 * Shop name, domain and currency. Doubles as the connection test.
	 *
	 * @return array|WP_Error
	 */
	public function get_shop_info() {
		$data = $this->request( 'query { shop { name myshopifyDomain currencyCode } }' );

		if ( is_wp_error( $data ) ) {
			return $data;
		}

		return array(
			'name'     => sanitize_text_field( $data['shop']['name'] ?? '' ),
			'domain'   => sanitize_text_field( $data['shop']['myshopifyDomain'] ?? '' ),
			'currency' => sanitize_text_field( $data['shop']['currencyCode'] ?? '' ),
		);
	}

	/**
	 * Product and variant totals for the progress bar. Failures are not fatal:
	 * the sync still runs, the progress bar just cannot show a percentage.
	 *
	 * @return array { products: int|null, variants: int|null }
	 */
	public function get_counts() {
		$counts = array(
			'products' => null,
			'variants' => null,
		);

		$data = $this->request( 'query { productsCount(limit: null) { count } productVariantsCount(limit: null) { count } }' );

		if ( ! is_wp_error( $data ) ) {
			if ( isset( $data['productsCount']['count'] ) ) {
				$counts['products'] = absint( $data['productsCount']['count'] );
			}
			if ( isset( $data['productVariantsCount']['count'] ) ) {
				$counts['variants'] = absint( $data['productVariantsCount']['count'] );
			}
		}

		return $counts;
	}

	/**
	 * One page of product variants with their parent product. Only the data
	 * the sync needs is requested: prices, stock and/or the description.
	 *
	 * @param int         $first  Page size (max 250).
	 * @param string|null $after  Cursor from the previous page.
	 * @param array       $fields Any of 'price', 'stock', 'description'.
	 * @return array|WP_Error { nodes: array, has_next: bool, cursor: string|null }
	 */
	public function get_variant_page( $first, $after = null, array $fields = array( 'price' ) ) {
		$variant_fields = '';
		$product_fields = '';

		if ( in_array( 'price', $fields, true ) ) {
			$variant_fields .= ' price compareAtPrice';
		}
		if ( in_array( 'stock', $fields, true ) ) {
			$variant_fields .= ' inventoryQuantity inventoryPolicy inventoryItem { tracked }';
		}
		if ( in_array( 'description', $fields, true ) ) {
			$product_fields .= ' descriptionHtml';
		}

		$query = 'query ( $first: Int!, $after: String ) {
			productVariants( first: $first, after: $after, sortKey: ID ) {
				pageInfo { hasNextPage endCursor }
				nodes {
					legacyResourceId
					title
					sku
					position
					selectedOptions { name value }
					' . $variant_fields . '
					product {
						legacyResourceId
						title
						handle
						variantsCount { count }
						' . $product_fields . '
					}
				}
			}
		}';

		$data = $this->request(
			$query,
			array(
				'first' => (int) $first,
				'after' => $after,
			)
		);

		if ( is_wp_error( $data ) ) {
			return $data;
		}

		if ( ! isset( $data['productVariants']['nodes'] ) || ! is_array( $data['productVariants']['nodes'] ) ) {
			return new WP_Error( 'ajsb_bad_response', __( 'Shopify returned an unexpected response for the product variant list.', 'ajsb-shopify-to-woo-price-sync' ) );
		}

		return array(
			'nodes'    => $data['productVariants']['nodes'],
			'has_next' => ! empty( $data['productVariants']['pageInfo']['hasNextPage'] ),
			'cursor'   => $data['productVariants']['pageInfo']['endCursor'] ?? null,
		);
	}

	/**
	 * Run a GraphQL query. Retries on network errors, HTTP 429/5xx and
	 * THROTTLED responses, and pauses when the cost bucket is running low.
	 *
	 * @return array|WP_Error The "data" member of the response.
	 */
	public function request( $query, array $variables = array() ) {
		if ( ! $this->is_configured() ) {
			return new WP_Error( 'ajsb_not_configured', __( 'Enter your Shopify store URL and access token first.', 'ajsb-shopify-to-woo-price-sync' ) );
		}

		$url  = 'https://' . $this->shop . '/admin/api/' . rawurlencode( AJSB_API_VERSION ) . '/graphql.json';
		$body = array( 'query' => $query );

		if ( $variables ) {
			$body['variables'] = $variables;
		}

		for ( $attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++ ) {
			$last_try = self::MAX_ATTEMPTS === $attempt;

			$response = wp_safe_remote_post(
				$url,
				array(
					'timeout'             => 30,
					'redirection'         => 0,
					'limit_response_size' => 8 * MB_IN_BYTES,
					'headers'             => array(
						'Content-Type'           => 'application/json',
						'Accept'                 => 'application/json',
						'X-Shopify-Access-Token' => $this->token,
					),
					'body'                => wp_json_encode( $body ),
				)
			);

			if ( is_wp_error( $response ) ) {
				if ( ! $last_try ) {
					$this->wait( 2 * $attempt );
					continue;
				}
				/* translators: %s: error message */
				return new WP_Error( 'ajsb_http', sprintf( __( 'Could not connect to Shopify: %s', 'ajsb-shopify-to-woo-price-sync' ), $response->get_error_message() ) );
			}

			$status = (int) wp_remote_retrieve_response_code( $response );

			if ( 429 === $status || $status >= 500 ) {
				if ( ! $last_try ) {
					$retry_after = (float) wp_remote_retrieve_header( $response, 'retry-after' );
					$this->wait( $retry_after > 0 ? $retry_after : pow( 2, $attempt ) );
					continue;
				}
				/* translators: %d: HTTP status code */
				return new WP_Error( 'ajsb_http_status', sprintf( __( 'Shopify kept returning HTTP %d. Try again in a few minutes.', 'ajsb-shopify-to-woo-price-sync' ), $status ) );
			}

			if ( 401 === $status || 403 === $status ) {
				return new WP_Error(
					'ajsb_unauthorized',
					/* translators: %d: HTTP status code */
					sprintf( __( 'Shopify rejected the access token (HTTP %d). Check the token, the store URL, and that the app has the read_products scope.', 'ajsb-shopify-to-woo-price-sync' ), $status )
				);
			}

			if ( 404 === $status ) {
				return new WP_Error( 'ajsb_not_found', __( 'Shopify returned HTTP 404. Check the store URL (it must be the your-store.myshopify.com address).', 'ajsb-shopify-to-woo-price-sync' ) );
			}

			if ( 200 !== $status ) {
				/* translators: %d: HTTP status code */
				return new WP_Error( 'ajsb_http_status', sprintf( __( 'Shopify returned HTTP %d.', 'ajsb-shopify-to-woo-price-sync' ), $status ) );
			}

			$json = json_decode( wp_remote_retrieve_body( $response ), true );

			if ( ! is_array( $json ) ) {
				return new WP_Error( 'ajsb_bad_json', __( 'Shopify returned a response that is not valid JSON.', 'ajsb-shopify-to-woo-price-sync' ) );
			}

			$throttle = $json['extensions']['cost']['throttleStatus'] ?? null;

			if ( ! empty( $json['errors'] ) ) {
				if ( $this->is_throttled( $json['errors'] ) && ! $last_try ) {
					$this->wait( $this->seconds_to_refill( $throttle, $json['extensions']['cost']['requestedQueryCost'] ?? 100 ) );
					continue;
				}
				return new WP_Error( 'ajsb_graphql', $this->error_message( $json['errors'] ) );
			}

			// Pause before the next call when the bucket cannot cover another request like this one.
			if ( is_array( $throttle ) ) {
				$cost = (float) ( $json['extensions']['cost']['requestedQueryCost'] ?? 0 );
				if ( $cost > 0 && (float) ( $throttle['currentlyAvailable'] ?? 0 ) < $cost ) {
					$this->wait( $this->seconds_to_refill( $throttle, $cost ) );
				}
			}

			return isset( $json['data'] ) && is_array( $json['data'] ) ? $json['data'] : array();
		}

		return new WP_Error( 'ajsb_retries', __( 'Shopify did not respond after several attempts.', 'ajsb-shopify-to-woo-price-sync' ) );
	}

	private function is_throttled( $errors ) {
		foreach ( (array) $errors as $error ) {
			if ( is_array( $error ) && 'THROTTLED' === ( $error['extensions']['code'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	private function seconds_to_refill( $throttle, $cost ) {
		if ( ! is_array( $throttle ) || empty( $throttle['restoreRate'] ) ) {
			return 2;
		}
		$missing = (float) $cost - (float) ( $throttle['currentlyAvailable'] ?? 0 );
		return max( 1, $missing / (float) $throttle['restoreRate'] + 0.5 );
	}

	private function error_message( $errors ) {
		$messages = array();
		foreach ( (array) $errors as $error ) {
			if ( is_array( $error ) && ! empty( $error['message'] ) ) {
				$messages[] = sanitize_text_field( $error['message'] );
			} elseif ( is_string( $error ) ) {
				$messages[] = sanitize_text_field( $error );
			}
		}
		/* translators: %s: error messages from Shopify */
		return sprintf( __( 'Shopify API error: %s', 'ajsb-shopify-to-woo-price-sync' ), $messages ? implode( '; ', $messages ) : __( 'unknown error', 'ajsb-shopify-to-woo-price-sync' ) );
	}

	private function wait( $seconds ) {
		$seconds = min( max( (float) $seconds, 0.5 ), self::MAX_WAIT );
		usleep( (int) ( $seconds * 1000000 ) );
	}
}
