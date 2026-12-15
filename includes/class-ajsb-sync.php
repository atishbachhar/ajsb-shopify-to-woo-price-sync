<?php
/**
 * Manual synchronization of prices, stock and descriptions from Shopify,
 * run in small steps driven by the admin page.
 *
 * Each AJAX step fetches one page of Shopify variants and updates the
 * matching WooCommerce products, so large catalogues never hit PHP time
 * limits and the admin sees real progress. Nothing here is scheduled:
 * a sync only advances while an administrator's browser requests steps.
 *
 * @package AJSB
 */

defined( 'ABSPATH' ) || exit;

class AJSB_Sync {

	const RUN_OPTION        = 'ajsb_run';
	const RUN_LOG_OPTION    = 'ajsb_run_log';
	const REPORT_OPTION     = 'ajsb_last_report';
	const REPORT_LOG_OPTION = 'ajsb_last_report_log';
	const TIMES_OPTION      = 'ajsb_last_sync_times';
	const LOCK              = 'ajsb_sync_lock';
	const LOCK_TTL          = 10 * MINUTE_IN_SECONDS;
	const PAGE_SIZE         = 100;
	const PAGE_SIZE_DESC    = 50;   // Descriptions make responses larger.
	const MAX_LOG           = 20000; // Updates, errors and skips.
	const MAX_LOG_NOISE     = 2000;  // "Not matched" and "unchanged" rows.

	const META_PRODUCT_ID = '_ajsb_shopify_product_id';
	const META_VARIANT_ID = '_ajsb_shopify_variant_id';

	/** Sync type => fields it updates. */
	const MODES = array(
		'price'       => array( 'price' ),
		'stock'       => array( 'stock' ),
		'description' => array( 'description' ),
		'all'         => array( 'price', 'stock', 'description' ),
	);

	/** @var array */
	private $run;

	/** @var array */
	private $log;

	/** @var array Log entries added during this request. */
	private $new_entries = array();

	/** @var array Variation lookup tables per variable product ID. */
	private $variation_index = array();

	/** @var array */
	private $maps = array();

	private function __construct( array $run, array $log ) {
		$this->run = $run;
		$this->log = $log;
	}

	/* ------------------------------------------------------------------
	 * Public entry points (called from AJAX handlers).
	 * ------------------------------------------------------------------ */

	public static function mode_label( $mode ) {
		$labels = array(
			'price'       => __( 'Price sync', 'ajsb-shopify-to-woo-price-sync' ),
			'stock'       => __( 'Stock sync', 'ajsb-shopify-to-woo-price-sync' ),
			'description' => __( 'Description sync', 'ajsb-shopify-to-woo-price-sync' ),
			'all'         => __( 'Full sync (price, stock, description)', 'ajsb-shopify-to-woo-price-sync' ),
		);
		return $labels[ $mode ] ?? $mode;
	}

	/**
	 * Begin a new run.
	 *
	 * @param string $mode    price|stock|description|all.
	 * @param bool   $dry_run Compare only, save nothing.
	 * @param bool   $force   Replace a run that is still marked active.
	 * @return array|WP_Error Public run state.
	 */
	public static function start( $mode, $dry_run, $force = false ) {
		if ( ! isset( self::MODES[ $mode ] ) ) {
			return new WP_Error( 'ajsb_bad_mode', __( 'Unknown sync type.', 'ajsb-shopify-to-woo-price-sync' ) );
		}

		$lock = get_transient( self::LOCK );

		if ( $lock && ! $force ) {
			return new WP_Error(
				'ajsb_locked',
				__( 'Another sync is already running, possibly in another browser tab.', 'ajsb-shopify-to-woo-price-sync' )
			);
		}

		$api = new AJSB_API();

		if ( ! $api->is_configured() ) {
			return new WP_Error( 'ajsb_not_configured', __( 'Enter your Shopify store URL and access token in the settings first.', 'ajsb-shopify-to-woo-price-sync' ) );
		}

		$shop = $api->get_shop_info();

		if ( is_wp_error( $shop ) ) {
			return $shop;
		}

		$counts = $api->get_counts();

		$run = array(
			'id'             => wp_generate_uuid4(),
			'mode'           => $mode,
			'fields'         => self::MODES[ $mode ],
			'user'           => get_current_user_id(),
			'started'        => time(),
			'dry_run'        => (bool) $dry_run,
			'cursor'         => null,
			'shop'           => $shop,
			'total_products' => $counts['products'],
			'total_variants' => $counts['variants'],
			'stats'          => self::empty_stats(),
			'seen_products'  => array(), // Shopify product IDs fetched.
			'desc_products'  => array(), // Shopify product IDs whose description was handled.
			'desc_done'      => array(), // WooCommerce product ID => Shopify product ID that set its description.
			'touched'        => array(), // WooCommerce ID => Shopify variant ID that set its price/stock.
			'updated_ids'    => array(), // Unique WooCommerce products (parents) changed.
			'noise_logged'   => 0,
			'log_truncated'  => false,
		);

		update_option( self::RUN_OPTION, $run, false );
		update_option( self::RUN_LOG_OPTION, array(), false );
		set_transient( self::LOCK, $run['id'], self::LOCK_TTL );

		return self::public_state( $run, array(), false );
	}

	/**
	 * Process the next page of the run.
	 *
	 * @return array|WP_Error Public run state; includes "report" when finished.
	 */
	public static function step( $run_id ) {
		$run = get_option( self::RUN_OPTION );

		if ( ! is_array( $run ) || empty( $run['id'] ) || ! hash_equals( $run['id'], (string) $run_id ) ) {
			return new WP_Error( 'ajsb_no_run', __( 'This sync is no longer active. It may have been cancelled or replaced by a newer sync.', 'ajsb-shopify-to-woo-price-sync' ) );
		}

		if ( get_transient( self::LOCK ) !== $run['id'] ) {
			return new WP_Error( 'ajsb_no_run', __( 'This sync timed out or was replaced. Start a new sync.', 'ajsb-shopify-to-woo-price-sync' ) );
		}

		if ( function_exists( 'wc_set_time_limit' ) ) {
			wc_set_time_limit( 180 );
		}

		$log       = get_option( self::RUN_LOG_OPTION, array() );
		$sync      = new self( $run, is_array( $log ) ? $log : array() );
		$api       = new AJSB_API();
		$page_size = in_array( 'description', $run['fields'], true ) ? self::PAGE_SIZE_DESC : self::PAGE_SIZE;
		$page      = $api->get_variant_page( $page_size, $run['cursor'], $run['fields'] );

		if ( is_wp_error( $page ) ) {
			$sync->add_log( 'error', array(), $page->get_error_message() );
			$sync->run['stats']['errors']++;
			$report = $sync->finish( 'failed', $page->get_error_message() );

			return new WP_Error( 'ajsb_step_failed', $page->get_error_message(), array( 'report' => $report ) );
		}

		$sync->process_page( $page['nodes'] );
		$sync->run['cursor'] = $page['cursor'];

		if ( ! $page['has_next'] || empty( $page['cursor'] ) ) {
			$report = $sync->finish( 'completed' );
			$state  = self::public_state( $sync->run, $sync->new_entries, true );

			$state['report'] = $report;
			return $state;
		}

		update_option( self::RUN_OPTION, $sync->run, false );
		update_option( self::RUN_LOG_OPTION, $sync->log, false );
		set_transient( self::LOCK, $sync->run['id'], self::LOCK_TTL );

		return self::public_state( $sync->run, $sync->new_entries, false );
	}

	/**
	 * Stop the active run and keep a report of what was done so far.
	 *
	 * @return array|null Report, or null when nothing was running.
	 */
	public static function cancel() {
		$run = get_option( self::RUN_OPTION );

		if ( ! is_array( $run ) || empty( $run['id'] ) ) {
			delete_transient( self::LOCK );
			return null;
		}

		$log  = get_option( self::RUN_LOG_OPTION, array() );
		$sync = new self( $run, is_array( $log ) ? $log : array() );

		return $sync->finish( 'cancelled', __( 'The sync was cancelled by an administrator. Changes saved before cancelling were kept.', 'ajsb-shopify-to-woo-price-sync' ) );
	}

	public static function get_last_report() {
		$report = get_option( self::REPORT_OPTION );
		return is_array( $report ) ? $report : null;
	}

	public static function get_last_log() {
		$log = get_option( self::REPORT_LOG_OPTION, array() );
		return is_array( $log ) ? $log : array();
	}

	/**
	 * Last run per sync type: mode => { time, status, dry_run }.
	 */
	public static function get_last_times() {
		$times = get_option( self::TIMES_OPTION, array() );
		return is_array( $times ) ? $times : array();
	}

	/**
	 * Shopify price + compare-at price mapped to WooCommerce prices.
	 *
	 * A compare-at price above the price means the item is on sale: the
	 * compare-at price becomes the regular price and the price the sale price.
	 * Otherwise the price is the regular price and any sale price is removed.
	 *
	 * @return array|null { regular: string, sale: string }, or null when the price is invalid.
	 */
	public static function map_prices( $price, $compare_at ) {
		if ( ! is_numeric( $price ) || (float) $price < 0 ) {
			return null;
		}

		if ( is_numeric( $compare_at ) && (float) $compare_at > (float) $price ) {
			return array(
				'regular' => wc_format_decimal( $compare_at ),
				'sale'    => wc_format_decimal( $price ),
			);
		}

		return array(
			'regular' => wc_format_decimal( $price ),
			'sale'    => '',
		);
	}

	/**
	 * Shopify inventory mapped to WooCommerce stock settings.
	 *
	 * Tracked in Shopify  → manage stock, quantity = Shopify available quantity
	 *                       (all locations), backorders allowed when Shopify
	 *                       keeps selling when out of stock.
	 * Not tracked         → stock not managed, marked in stock.
	 *
	 * @return array { manage: bool, qty: int|null, backorders: string|null, status: string|null }
	 */
	public static function map_stock( $tracked, $quantity, $policy ) {
		if ( false === $tracked ) {
			return array(
				'manage'     => false,
				'qty'        => null,
				'backorders' => null,
				'status'     => 'instock',
			);
		}

		return array(
			'manage'     => true,
			'qty'        => (int) $quantity,
			'backorders' => 'CONTINUE' === $policy ? 'yes' : 'no',
			'status'     => null, // WooCommerce derives it from the quantity.
		);
	}

	/* ------------------------------------------------------------------
	 * Processing.
	 * ------------------------------------------------------------------ */

	private function has( $field ) {
		return in_array( $field, $this->run['fields'], true );
	}

	private function process_page( array $nodes ) {
		$variants = array();

		foreach ( $nodes as $node ) {
			if ( ! is_array( $node ) || empty( $node['legacyResourceId'] ) ) {
				continue;
			}
			$product = is_array( $node['product'] ?? null ) ? $node['product'] : array();

			$variants[] = array(
				'id'             => (string) $node['legacyResourceId'],
				'title'          => sanitize_text_field( (string) ( $node['title'] ?? '' ) ),
				'sku'            => trim( sanitize_text_field( (string) ( $node['sku'] ?? '' ) ) ),
				'price'          => $node['price'] ?? null,
				'compare_at'     => $node['compareAtPrice'] ?? null,
				'qty'            => isset( $node['inventoryQuantity'] ) ? (int) $node['inventoryQuantity'] : null,
				'policy'         => (string) ( $node['inventoryPolicy'] ?? '' ),
				'tracked'        => isset( $node['inventoryItem']['tracked'] ) ? (bool) $node['inventoryItem']['tracked'] : null,
				'position'       => (int) ( $node['position'] ?? 0 ),
				'options'        => is_array( $node['selectedOptions'] ?? null ) ? $node['selectedOptions'] : array(),
				'product_id'     => (string) ( $product['legacyResourceId'] ?? '' ),
				'product_title'  => sanitize_text_field( (string) ( $product['title'] ?? '' ) ),
				'handle'         => sanitize_title( (string) ( $product['handle'] ?? '' ) ),
				'variants_count' => isset( $product['variantsCount']['count'] ) ? (int) $product['variantsCount']['count'] : null,
				'description'    => isset( $product['descriptionHtml'] ) ? (string) $product['descriptionHtml'] : null,
			);
		}

		foreach ( $variants as $variant ) {
			if ( '' !== $variant['product_id'] ) {
				$this->run['seen_products'][ $variant['product_id'] ] = 1;
			}
		}
		$this->run['stats']['variants']        += count( $variants );
		$this->run['stats']['shopify_products'] = count( $this->run['seen_products'] );

		$this->build_maps( $variants );

		foreach ( $variants as $variant ) {
			$this->sync_variant( $variant );
		}
	}

	/**
	 * Look up every identifier on the page with a handful of queries.
	 */
	private function build_maps( array $variants ) {
		$ids     = array_unique( array_filter( wp_list_pluck( $variants, 'id' ) ) );
		$pids    = array_unique( array_filter( wp_list_pluck( $variants, 'product_id' ) ) );
		$skus    = array_unique( array_filter( wp_list_pluck( $variants, 'sku' ) ) );
		$handles = array_unique( array_filter( wp_list_pluck( $variants, 'handle' ) ) );

		$this->maps = array(
			'variant' => $this->lookup_meta( self::META_VARIANT_ID, $ids, array( 'product', 'product_variation' ) ),
			'product' => $this->lookup_meta( self::META_PRODUCT_ID, $pids, array( 'product' ) ),
			'sku'     => AJSB_Settings::get( 'match_sku' ) ? $this->lookup_skus( $skus ) : array(),
			'handle'  => AJSB_Settings::get( 'match_url' ) ? $this->lookup_handles( $handles ) : array(),
		);
	}

	/**
	 * Apply the selected fields for one Shopify variant and write one log row.
	 *
	 * Price and stock belong to the matched product or variation; the
	 * description belongs to the parent product and is set once per product.
	 */
	private function sync_variant( array $variant ) {
		$item_fields = array_values( array_intersect( $this->run['fields'], array( 'price', 'stock' ) ) );
		$do_desc     = $this->has( 'description' );

		// A description-only sync works per Shopify product: later variants add nothing.
		if ( ! $item_fields && isset( $this->run['desc_products'][ $variant['product_id'] ] ) ) {
			return;
		}

		$match   = $this->match( $variant );
		$edits   = array(); // WooCommerce ID => product object to save.
		$changes = array();
		$notes   = array();
		$item    = null;
		$attempted = 0; // Fields compared for this variant.
		$skips     = 0; // Fields that could not be synced (e.g. stock on an external product).

		// --- Price and stock on the product or variation. ---
		if ( $item_fields ) {
			if ( empty( $match['id'] ) ) {
				$notes[] = $match['reason'];
			} elseif ( isset( $this->run['touched'][ $match['id'] ] ) ) {
				/* translators: %s: Shopify variant ID */
				$notes[] = sprintf( __( 'This WooCommerce item was already updated in this run from Shopify variant %s.', 'ajsb-shopify-to-woo-price-sync' ), $this->run['touched'][ $match['id'] ] );
				$item    = wc_get_product( $match['id'] );
			} else {
				$item = wc_get_product( $match['id'] );

				if ( ! $item || $item->is_type( array( 'variable', 'grouped' ) ) ) {
					$this->run['stats']['errors']++;
					$this->add_log( 'error', $variant, __( 'The matched WooCommerce item cannot hold a price or stock (it is missing, variable or grouped).', 'ajsb-shopify-to-woo-price-sync' ) );
					return;
				}

				$this->run['touched'][ $item->get_id() ] = $variant['id'];

				if ( $this->has( 'price' ) ) {
					++$attempted;
					$skips += (int) $this->apply_price( $item, $variant, $changes, $notes, $edits );
				}
				if ( $this->has( 'stock' ) ) {
					++$attempted;
					$skips += (int) $this->apply_stock( $item, $variant, $changes, $notes, $edits );
				}
			}
		}

		// --- Description on the parent product. ---
		$desc_product = null;
		if ( $do_desc ) {
			$this->run['desc_products'][ $variant['product_id'] ] = 1;

			if ( ! empty( $match['parent'] ) && ! isset( $this->run['desc_done'][ $match['parent'] ] ) ) {
				$desc_product = isset( $edits[ $match['parent'] ] ) ? $edits[ $match['parent'] ] : wc_get_product( $match['parent'] );

				if ( $desc_product ) {
					$this->run['desc_done'][ $match['parent'] ] = $variant['product_id'];
					++$attempted;
					$skips += (int) $this->apply_description( $desc_product, $variant, $changes, $notes, $edits );
				}
			} elseif ( ! $item_fields && empty( $match['parent'] ) ) {
				$notes[] = $match['reason'];
			}
		}

		$log_product = $item ? $item : $desc_product;
		$matched     = $item_fields ? ! empty( $match['id'] ) : ! empty( $match['parent'] );
		$ctx         = array(
			'product' => $log_product,
			'method'  => $match['method'],
			'changes' => $changes,
		);

		if ( ! $matched && ! $changes ) {
			$this->run['stats']['unmatched']++;
			$this->add_log( 'unmatched', $variant, implode( ' ', array_unique( $notes ) ), $ctx );
			return;
		}

		if ( ! $changes ) {
			$by_other = isset( $this->run['touched'][ $match['id'] ?? 0 ] ) && $this->run['touched'][ $match['id'] ] !== $variant['id'];

			if ( $by_other || ( $attempted && $skips === $attempted ) ) {
				$this->run['stats']['skipped']++;
				$this->add_log( 'skipped', $variant, implode( ' ', array_unique( $notes ) ), $ctx );
			} else {
				$this->run['stats']['unchanged']++;
				$this->add_log( 'unchanged', $variant, $notes ? implode( ' ', array_unique( $notes ) ) : __( 'Already up to date.', 'ajsb-shopify-to-woo-price-sync' ), $ctx );
			}
			return;
		}

		if ( $this->run['dry_run'] ) {
			$this->count_changes( $changes, $edits );
			$notes[] = __( 'Would be updated (dry run, nothing saved).', 'ajsb-shopify-to-woo-price-sync' );
			$this->add_log( 'updated', $variant, implode( ' ', array_unique( $notes ) ), $ctx );
			return;
		}

		try {
			// CRUD setters change only the selected fields; everything else is left as it is.
			foreach ( $edits as $product ) {
				$product->save();
			}
			$this->count_changes( $changes, $edits );
			$this->add_log( 'updated', $variant, $notes ? implode( ' ', array_unique( $notes ) ) : __( 'Updated.', 'ajsb-shopify-to-woo-price-sync' ), $ctx );
		} catch ( Exception $e ) {
			$this->run['stats']['errors']++;
			/* translators: %s: error message */
			$this->add_log( 'error', $variant, sprintf( __( 'WooCommerce could not save the product: %s', 'ajsb-shopify-to-woo-price-sync' ), $e->getMessage() ), $ctx );
		}
	}

	private function apply_price( WC_Product $product, array $variant, array &$changes, array &$notes, array &$edits ) {
		$prices = self::map_prices( $variant['price'], $variant['compare_at'] );

		if ( null === $prices ) {
			$notes[] = __( 'Shopify returned no valid price; price not changed.', 'ajsb-shopify-to-woo-price-sync' );
			return true;
		}

		$old = array(
			'regular' => (string) $product->get_regular_price( 'edit' ),
			'sale'    => (string) $product->get_sale_price( 'edit' ),
		);

		if ( self::same_price( $old['regular'], $prices['regular'] ) && self::same_price( $old['sale'], $prices['sale'] ) ) {
			return false;
		}

		$product->set_regular_price( $prices['regular'] );
		$product->set_sale_price( $prices['sale'] );
		$edits[ $product->get_id() ] = $product;

		/* translators: 1: old price, 2: new price */
		$changes['price'] = sprintf( __( 'Price: %1$s → %2$s', 'ajsb-shopify-to-woo-price-sync' ), self::format_prices( $old ), self::format_prices( $prices ) );
		return false;
	}

	private function apply_stock( WC_Product $product, array $variant, array &$changes, array &$notes, array &$edits ) {
		if ( $product->is_type( 'external' ) ) {
			$notes[] = __( 'External/affiliate products have no stock in WooCommerce; stock not changed.', 'ajsb-shopify-to-woo-price-sync' );
			return true;
		}
		if ( null === $variant['qty'] && null === $variant['tracked'] ) {
			$notes[] = __( 'Shopify returned no inventory data; stock not changed.', 'ajsb-shopify-to-woo-price-sync' );
			return true;
		}

		$new = self::map_stock( $variant['tracked'], $variant['qty'], $variant['policy'] );
		$old = array(
			'manage'     => (bool) $product->get_manage_stock( 'edit' ),
			'qty'        => null === $product->get_stock_quantity( 'edit' ) ? null : (int) $product->get_stock_quantity( 'edit' ),
			'backorders' => $product->get_backorders( 'edit' ),
			'status'     => $product->get_stock_status( 'edit' ),
		);

		// A variation set to "manage stock at parent level" reports manage_stock as "parent".
		if ( 'parent' === $product->get_manage_stock( 'edit' ) ) {
			$old['manage'] = false;
		}

		if ( $new['manage'] ) {
			$same = $old['manage'] && $old['qty'] === $new['qty'] && $old['backorders'] === $new['backorders'];
		} else {
			$same = ! $old['manage'] && $old['status'] === $new['status'];
		}

		if ( $same ) {
			return false;
		}

		$product->set_manage_stock( $new['manage'] );
		if ( $new['manage'] ) {
			$product->set_stock_quantity( $new['qty'] );
			$product->set_backorders( $new['backorders'] );
		} else {
			$product->set_stock_status( $new['status'] );
		}
		$edits[ $product->get_id() ] = $product;

		/* translators: 1: old stock, 2: new stock */
		$changes['stock'] = sprintf( __( 'Stock: %1$s → %2$s', 'ajsb-shopify-to-woo-price-sync' ), self::format_stock( $old ), self::format_stock( $new ) );
		return false;
	}

	private function apply_description( WC_Product $product, array $variant, array &$changes, array &$notes, array &$edits ) {
		if ( null === $variant['description'] ) {
			$notes[] = __( 'Shopify returned no description; description not changed.', 'ajsb-shopify-to-woo-price-sync' );
			return true;
		}

		$new = wp_kses_post( $variant['description'] );
		$old = (string) $product->get_description( 'edit' );

		if ( self::normalize_html( $old ) === self::normalize_html( $new ) ) {
			return false;
		}

		$product->set_description( $new );
		$edits[ $product->get_id() ] = $product;

		$changes['description'] = sprintf(
			/* translators: 1: old length, 2: new length */
			__( 'Description: %1$s → %2$s characters', 'ajsb-shopify-to-woo-price-sync' ),
			number_format_i18n( mb_strlen( wp_strip_all_tags( $old ) ) ),
			number_format_i18n( mb_strlen( wp_strip_all_tags( $new ) ) )
		);
		return false;
	}

	private function count_changes( array $changes, array $edits ) {
		foreach ( array_keys( $changes ) as $field ) {
			$this->run['stats'][ $field . '_updated' ]++;
		}
		$this->run['stats']['updated']++;

		foreach ( $edits as $product ) {
			$id = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
			$this->run['updated_ids'][ $id ] = 1;
		}
		$this->run['stats']['updated_products'] = count( $this->run['updated_ids'] );
	}

	/**
	 * Find the WooCommerce product or variation for a Shopify variant.
	 *
	 * Order: saved Shopify variant ID → SKU → parent product (saved Shopify
	 * product ID, SKU of a variable parent, or Shopify product URL) and then
	 * the variation whose attributes equal the Shopify options.
	 *
	 * @return array {
	 *     id: int|null      Product or variation that takes price and stock.
	 *     parent: int|null  Product that takes the description.
	 *     method: string, reason: string
	 * }
	 */
	private function match( array $variant ) {
		if ( isset( $this->maps['variant'][ $variant['id'] ] ) ) {
			return $this->matched( $this->maps['variant'][ $variant['id'] ], __( 'Shopify variant ID', 'ajsb-shopify-to-woo-price-sync' ) );
		}

		$parent_id     = 0;
		$parent_method = '';
		$sku_key       = strtolower( $variant['sku'] );

		if ( '' !== $sku_key && isset( $this->maps['sku'][ $sku_key ] ) ) {
			$found = wc_get_product( $this->maps['sku'][ $sku_key ] );

			if ( $found && ! $found->is_type( 'variable' ) ) {
				return $this->matched( $found->get_id(), __( 'SKU', 'ajsb-shopify-to-woo-price-sync' ) );
			}
			if ( $found ) {
				$parent_id     = $found->get_id();
				$parent_method = __( 'SKU (parent)', 'ajsb-shopify-to-woo-price-sync' );
			}
		}

		if ( ! $parent_id && isset( $this->maps['product'][ $variant['product_id'] ] ) ) {
			$parent_id     = $this->maps['product'][ $variant['product_id'] ];
			$parent_method = __( 'Shopify product ID', 'ajsb-shopify-to-woo-price-sync' );
		}

		if ( ! $parent_id && '' !== $variant['handle'] && isset( $this->maps['handle'][ $variant['handle'] ] ) ) {
			$parent_id     = $this->maps['handle'][ $variant['handle'] ];
			$parent_method = __( 'Shopify product URL', 'ajsb-shopify-to-woo-price-sync' );
		}

		if ( ! $parent_id ) {
			return $this->not_matched( 0, '', __( 'No WooCommerce product has this Shopify variant ID, SKU, Shopify product ID or Shopify product URL.', 'ajsb-shopify-to-woo-price-sync' ) );
		}

		$parent = wc_get_product( $parent_id );

		if ( ! $parent ) {
			return $this->not_matched( 0, '', __( 'The matched WooCommerce product could not be loaded.', 'ajsb-shopify-to-woo-price-sync' ) );
		}

		if ( $parent->is_type( 'variable' ) ) {
			$variation_id = $this->find_variation( $parent, $variant['options'] );

			if ( $variation_id ) {
				/* translators: %s: how the parent product was matched */
				return $this->matched( $variation_id, sprintf( __( '%s + variation options', 'ajsb-shopify-to-woo-price-sync' ), $parent_method ), $parent->get_id() );
			}

			return $this->not_matched(
				$parent->get_id(),
				$parent_method,
				/* translators: 1: WooCommerce product name, 2: Shopify option values */
				sprintf( __( 'Found "%1$s", but none of its variations has exactly the options %2$s.', 'ajsb-shopify-to-woo-price-sync' ), $parent->get_name(), $this->describe_options( $variant['options'] ) )
			);
		}

		// A product without variations takes the price and stock of the Shopify product's only (or first) variant.
		if ( 1 === $variant['variants_count'] || 1 === $variant['position'] ) {
			return $this->matched( $parent->get_id(), $parent_method );
		}

		return $this->not_matched(
			$parent->get_id(),
			$parent_method,
			/* translators: %s: WooCommerce product name */
			sprintf( __( '"%s" has no variations in WooCommerce, so only the first Shopify variant sets its price and stock.', 'ajsb-shopify-to-woo-price-sync' ), $parent->get_name() )
		);
	}

	private function matched( $id, $method, $parent = 0 ) {
		$id = (int) $id;

		if ( ! $parent ) {
			$parent = (int) wp_get_post_parent_id( $id );
		}

		return array(
			'id'     => $id,
			'parent' => $parent ? (int) $parent : $id,
			'method' => $method,
			'reason' => '',
		);
	}

	private function not_matched( $parent, $method, $reason ) {
		return array(
			'id'     => null,
			'parent' => $parent ? (int) $parent : null,
			'method' => $method,
			'reason' => $reason,
		);
	}

	/**
	 * The variation whose attributes all agree with the Shopify options.
	 * Exact attribute values win over "Any ..." variations; ties are ambiguous.
	 */
	private function find_variation( WC_Product $parent, array $options ) {
		$wanted = array();

		foreach ( $options as $option ) {
			$name  = self::norm( $option['name'] ?? '' );
			$value = self::norm( $option['value'] ?? '' );

			// Single-variant Shopify products carry a placeholder "Title: Default Title" option.
			if ( '' === $name || ( 'title' === $name && 'default-title' === $value ) ) {
				continue;
			}
			$wanted[ $name ] = $value;
		}

		if ( ! $wanted ) {
			return 0;
		}

		$best_id    = 0;
		$best_score = -1;
		$tied       = false;

		foreach ( $this->variation_index( $parent ) as $variation_id => $attributes ) {
			$score   = 0;
			$covered = array();
			$ok      = true;

			foreach ( $attributes as $attribute ) {
				$name = null;
				foreach ( $attribute['names'] as $candidate ) {
					if ( isset( $wanted[ $candidate ] ) ) {
						$name = $candidate;
						break;
					}
				}

				if ( null === $name ) {
					// An attribute Shopify does not have only matches when the variation accepts any value.
					if ( $attribute['values'] ) {
						$ok = false;
						break;
					}
					continue;
				}

				$covered[ $name ] = true;

				if ( ! $attribute['values'] ) {
					continue; // "Any" value.
				}
				if ( ! in_array( $wanted[ $name ], $attribute['values'], true ) ) {
					$ok = false;
					break;
				}
				$score++;
			}

			// Every Shopify option must be represented, or several variants would share one variation.
			if ( ! $ok || count( $covered ) !== count( $wanted ) ) {
				continue;
			}

			if ( $score > $best_score ) {
				$best_id    = $variation_id;
				$best_score = $score;
				$tied       = false;
			} elseif ( $score === $best_score ) {
				$tied = true;
			}
		}

		return $tied ? 0 : $best_id;
	}

	/**
	 * For each variation: its attributes as lists of accepted names and values,
	 * normalized so "Color: Light Blue" equals pa_color = light-blue.
	 */
	private function variation_index( WC_Product $parent ) {
		$parent_id = $parent->get_id();

		if ( isset( $this->variation_index[ $parent_id ] ) ) {
			return $this->variation_index[ $parent_id ];
		}

		$index = array();

		foreach ( $parent->get_children() as $child_id ) {
			$variation = wc_get_product( $child_id );

			if ( ! $variation ) {
				continue;
			}

			$attributes = array();

			foreach ( $variation->get_attributes() as $key => $value ) {
				$names = array_unique(
					array_filter(
						array(
							self::norm( preg_replace( '/^pa_/', '', $key ) ),
							self::norm( wc_attribute_label( $key, $parent ) ),
						)
					)
				);

				$values = array();
				if ( '' !== (string) $value ) {
					$values[] = self::norm( $value );

					if ( taxonomy_exists( $key ) ) {
						$term = get_term_by( 'slug', $value, $key );
						if ( $term && ! is_wp_error( $term ) ) {
							$values[] = self::norm( $term->name );
						}
					}
				}

				$attributes[] = array(
					'names'  => array_values( $names ),
					'values' => array_values( array_unique( $values ) ),
				);
			}

			$index[ $child_id ] = $attributes;
		}

		$this->variation_index[ $parent_id ] = $index;

		return $index;
	}

	/* ------------------------------------------------------------------
	 * Lookups.
	 * ------------------------------------------------------------------ */

	/**
	 * Meta value => post ID for posts of the given types (lowest ID wins).
	 */
	private function lookup_meta( $meta_key, array $values, array $post_types ) {
		global $wpdb;

		$values = array_values( array_map( 'strval', $values ) );
		if ( ! $values ) {
			return array();
		}

		$value_ph = implode( ',', array_fill( 0, count( $values ), '%s' ) );
		$type_ph  = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- IN () placeholders are built from %s above.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.post_id, pm.meta_value FROM {$wpdb->postmeta} pm
				INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				WHERE pm.meta_key = %s AND pm.meta_value IN ($value_ph)
				AND p.post_type IN ($type_ph) AND p.post_status <> 'trash'
				ORDER BY pm.post_id ASC",
				array_merge( array( $meta_key ), $values, $post_types )
			)
		);
		// phpcs:enable

		$map = array();
		foreach ( (array) $rows as $row ) {
			if ( ! isset( $map[ $row->meta_value ] ) ) {
				$map[ $row->meta_value ] = (int) $row->post_id;
			}
		}
		return $map;
	}

	/**
	 * Lower-cased SKU => product or variation ID.
	 */
	private function lookup_skus( array $skus ) {
		global $wpdb;

		$skus = array_values( $skus );
		if ( ! $skus ) {
			return array();
		}

		$ph = implode( ',', array_fill( 0, count( $skus ), '%s' ) );

		// The _sku meta is authoritative; the lookup table can lag behind.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- IN () placeholders are built from %s above.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.post_id, pm.meta_value FROM {$wpdb->postmeta} pm
				INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				WHERE pm.meta_key = '_sku' AND pm.meta_value IN ($ph)
				AND p.post_type IN ('product', 'product_variation') AND p.post_status <> 'trash'
				ORDER BY pm.post_id ASC",
				$skus
			)
		);
		// phpcs:enable

		$map = array();
		foreach ( (array) $rows as $row ) {
			$key = strtolower( $row->meta_value );
			if ( ! isset( $map[ $key ] ) ) {
				$map[ $key ] = (int) $row->post_id;
			}
		}
		return $map;
	}

	/**
	 * Shopify handle => product whose Product URL points at /products/<handle>
	 * (external products created by the Shopify URL importer, for example).
	 */
	private function lookup_handles( array $handles ) {
		global $wpdb;

		$handles = array_values( $handles );
		if ( ! $handles ) {
			return array();
		}

		$likes = array();
		foreach ( $handles as $handle ) {
			$likes[] = '%' . $wpdb->esc_like( '/products/' . $handle ) . '%';
		}
		$where = implode( ' OR ', array_fill( 0, count( $likes ), 'pm.meta_value LIKE %s' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- IN () placeholders are built from %s above.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.post_id, pm.meta_value FROM {$wpdb->postmeta} pm
				INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				WHERE pm.meta_key = '_product_url' AND ( $where )
				AND p.post_type = 'product' AND p.post_status <> 'trash'
				ORDER BY pm.post_id ASC",
				$likes
			)
		);
		// phpcs:enable

		$wanted = array_flip( $handles );
		$map    = array();

		foreach ( (array) $rows as $row ) {
			$path = (string) wp_parse_url( $row->meta_value, PHP_URL_PATH );

			// Require the exact handle, so "/products/mug" does not match "/products/mug-large".
			if ( preg_match( '#/products/([^/]+)/?$#', $path, $m ) ) {
				$handle = sanitize_title( rawurldecode( $m[1] ) );
				if ( isset( $wanted[ $handle ] ) && ! isset( $map[ $handle ] ) ) {
					$map[ $handle ] = (int) $row->post_id;
				}
			}
		}
		return $map;
	}

	/* ------------------------------------------------------------------
	 * Run state, log and report.
	 * ------------------------------------------------------------------ */

	private static function empty_stats() {
		return array(
			'shopify_products'    => 0,
			'variants'            => 0,
			'updated'             => 0,
			'updated_products'    => 0,
			'price_updated'       => 0,
			'stock_updated'       => 0,
			'description_updated' => 0,
			'unchanged'           => 0,
			'unmatched'           => 0,
			'skipped'             => 0,
			'errors'              => 0,
		);
	}

	/**
	 * @param string $status  updated|unchanged|unmatched|skipped|error.
	 * @param array  $variant Normalized Shopify variant (may be empty).
	 * @param string $message Explanation.
	 * @param array  $ctx     Optional product, method and changes.
	 */
	private function add_log( $status, array $variant, $message, array $ctx = array() ) {
		$product = $ctx['product'] ?? null;
		$entry   = array(
			'status'     => $status,
			'product'    => $variant['product_title'] ?? '',
			'variant'    => ( isset( $variant['title'] ) && 'Default Title' !== $variant['title'] ) ? $variant['title'] : '',
			'sku'        => $variant['sku'] ?? '',
			'shopify_id' => $variant['id'] ?? '',
			'wc_id'      => $product ? $product->get_id() : 0,
			'wc_name'    => $product ? wp_strip_all_tags( $product->get_name() ) : '',
			'wc_edit'    => $product ? admin_url( 'post.php?post=' . ( $product->get_parent_id() ? $product->get_parent_id() : $product->get_id() ) . '&action=edit' ) : '',
			'method'     => $ctx['method'] ?? '',
			'changes'    => array_values( $ctx['changes'] ?? array() ),
			'message'    => $message,
		);

		$this->new_entries[] = $entry;

		// "Not matched" and "unchanged" rows can number in the thousands; cap them
		// separately so they never crowd out updates and errors.
		$is_noise = in_array( $status, array( 'unmatched', 'unchanged' ), true );

		if ( $is_noise && $this->run['noise_logged'] >= self::MAX_LOG_NOISE ) {
			$this->run['log_truncated'] = true;
			return;
		}
		if ( count( $this->log ) >= self::MAX_LOG + self::MAX_LOG_NOISE ) {
			$this->run['log_truncated'] = true;
			return;
		}

		if ( $is_noise ) {
			$this->run['noise_logged']++;
		}
		$this->log[] = $entry;
	}

	private function finish( $status, $message = '' ) {
		$stats = $this->run['stats'];
		$mode  = $this->run['mode'] ?? 'price';

		if ( 'completed' === $status && '' === $message ) {
			$message = $this->run['dry_run']
				? __( 'Dry run finished. Nothing was changed.', 'ajsb-shopify-to-woo-price-sync' )
				/* translators: %s: sync type, e.g. "Price sync" */
				: sprintf( __( '%s finished.', 'ajsb-shopify-to-woo-price-sync' ), self::mode_label( $mode ) );
		}

		$report = array(
			'status'         => $status,
			'message'        => $message,
			'mode'           => $mode,
			'fields'         => $this->run['fields'] ?? array( 'price' ),
			'dry_run'        => $this->run['dry_run'],
			'started'        => $this->run['started'],
			'finished'       => time(),
			'user'           => $this->run['user'],
			'shop'           => $this->run['shop'],
			'total_products' => $this->run['total_products'],
			'total_variants' => $this->run['total_variants'],
			'stats'          => $stats,
			'log_truncated'  => $this->run['log_truncated'],
		);

		$times          = self::get_last_times();
		$times[ $mode ] = array(
			'time'    => $report['finished'],
			'status'  => $status,
			'dry_run' => $report['dry_run'],
		);

		update_option( self::TIMES_OPTION, $times, false );
		update_option( self::REPORT_OPTION, $report, false );
		update_option( self::REPORT_LOG_OPTION, $this->log, false );
		delete_option( self::RUN_OPTION );
		delete_option( self::RUN_LOG_OPTION );
		delete_transient( self::LOCK );

		return self::prepare_report( $report, $this->log );
	}

	/**
	 * Report as sent to the browser. Fills in fields missing from reports
	 * saved by version 1.0 (price only).
	 */
	public static function prepare_report( $report, $log ) {
		if ( ! is_array( $report ) ) {
			return null;
		}

		$report = wp_parse_args(
			$report,
			array(
				'mode'   => 'price',
				'fields' => array( 'price' ),
			)
		);
		$report['stats'] = wp_parse_args( (array) ( $report['stats'] ?? array() ), self::empty_stats() );

		$user                 = get_userdata( (int) ( $report['user'] ?? 0 ) );
		$report['mode_label'] = self::mode_label( $report['mode'] );
		$report['user_name']  = $user ? $user->display_name : '';
		$report['started_h']  = self::format_time( $report['started'] ?? 0 );
		$report['finished_h'] = self::format_time( $report['finished'] ?? 0 );
		$report['log']        = array_map( array( __CLASS__, 'upgrade_entry' ), array_values( (array) $log ) );

		return $report;
	}

	/**
	 * Log rows from version 1.0 had "old"/"new" prices instead of "changes".
	 */
	public static function upgrade_entry( $entry ) {
		if ( ! isset( $entry['changes'] ) ) {
			$entry['changes'] = ( ! empty( $entry['old'] ) || ! empty( $entry['new'] ) )
				? array( 'Price: ' . ( $entry['old'] ?? '' ) . ' → ' . ( $entry['new'] ?? '' ) )
				: array();
		}
		return $entry;
	}

	private static function public_state( array $run, array $new_entries, $done ) {
		return array(
			'run_id'         => $run['id'],
			'done'           => (bool) $done,
			'mode'           => $run['mode'],
			'mode_label'     => self::mode_label( $run['mode'] ),
			'fields'         => $run['fields'],
			'dry_run'        => $run['dry_run'],
			'stats'          => $run['stats'],
			'total_products' => $run['total_products'],
			'total_variants' => $run['total_variants'],
			'shop'           => $run['shop'],
			'entries'        => $new_entries,
		);
	}

	public static function format_time( $timestamp ) {
		return $timestamp ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $timestamp ) : '';
	}

	private static function format_prices( array $prices ) {
		$regular = '' === (string) $prices['regular'] ? '—' : $prices['regular'];

		if ( '' === (string) $prices['sale'] ) {
			return $regular;
		}
		/* translators: 1: regular price, 2: sale price */
		return sprintf( __( '%1$s (sale %2$s)', 'ajsb-shopify-to-woo-price-sync' ), $regular, $prices['sale'] );
	}

	private static function format_stock( array $stock ) {
		if ( ! $stock['manage'] ) {
			$statuses = wc_get_product_stock_status_options();
			/* translators: %s: stock status, e.g. "In stock" */
			return sprintf( __( 'not tracked, %s', 'ajsb-shopify-to-woo-price-sync' ), $statuses[ $stock['status'] ] ?? (string) $stock['status'] );
		}

		$text = null === $stock['qty'] ? '—' : number_format_i18n( $stock['qty'] );

		if ( 'no' !== $stock['backorders'] && null !== $stock['backorders'] ) {
			$text .= ' ' . __( '(backorders allowed)', 'ajsb-shopify-to-woo-price-sync' );
		}
		return $text;
	}

	private static function same_price( $a, $b ) {
		$a = (string) $a;
		$b = (string) $b;

		if ( '' === $a || '' === $b ) {
			return $a === $b;
		}
		return abs( (float) $a - (float) $b ) < 0.00001;
	}

	private static function normalize_html( $html ) {
		return trim( preg_replace( '/\s+/', ' ', str_replace( "\r", '', (string) $html ) ) );
	}

	private static function describe_options( array $options ) {
		$parts = array();
		foreach ( $options as $option ) {
			if ( isset( $option['name'], $option['value'] ) ) {
				$parts[] = sanitize_text_field( $option['name'] ) . ': ' . sanitize_text_field( $option['value'] );
			}
		}
		return $parts ? implode( ', ', $parts ) : '—';
	}

	private static function norm( $value ) {
		return sanitize_title( (string) $value );
	}
}
