<?php
/**
 * Admin page, settings form, AJAX endpoints, CSV export and dashboard widget.
 *
 * @package AJSB
 */

defined( 'ABSPATH' ) || exit;

class AJSB_Admin {

	const SLUG       = 'ajsb-price-sync';

	/** Screen hook suffix of the sync page (set when the menu is registered). */
	private static $hook = '';
	const CAPABILITY = 'manage_woocommerce';
	const NONCE      = 'ajsb_ajax';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_ajsb_save_settings', array( __CLASS__, 'save_settings' ) );
		add_action( 'admin_post_ajsb_export_log', array( __CLASS__, 'export_log' ) );
		add_action( 'wp_ajax_ajsb_test_connection', array( __CLASS__, 'ajax_test' ) );
		add_action( 'wp_ajax_ajsb_sync_start', array( __CLASS__, 'ajax_start' ) );
		add_action( 'wp_ajax_ajsb_sync_step', array( __CLASS__, 'ajax_step' ) );
		add_action( 'wp_ajax_ajsb_sync_cancel', array( __CLASS__, 'ajax_cancel' ) );
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'dashboard_widget' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( AJSB_FILE ), array( __CLASS__, 'action_links' ) );
	}

	public static function page_url( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'edit.php?post_type=product' ) );
	}

	public static function menu() {
		self::$hook = (string) add_submenu_page(
			'edit.php?post_type=product',
			__( 'Shopify Sync', 'ajsb-shopify-to-woo-price-sync' ),
			__( 'Shopify Sync', 'ajsb-shopify-to-woo-price-sync' ),
			self::CAPABILITY,
			self::SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Open sync', 'ajsb-shopify-to-woo-price-sync' ) . '</a>' );
		return $links;
	}

	public static function assets( $hook ) {
		if ( '' === self::$hook || self::$hook !== $hook ) {
			return;
		}

		wp_enqueue_style( 'ajsb-admin', AJSB_URL . 'assets/admin.css', array(), AJSB_VERSION );
		wp_enqueue_script( 'ajsb-admin', AJSB_URL . 'assets/admin.js', array(), AJSB_VERSION, true );

		wp_localize_script(
			'ajsb-admin',
			'ajsbData',
			array(
				'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
				'nonce'      => wp_create_nonce( self::NONCE ),
				'wcCurrency' => get_woocommerce_currency(),
				'report'     => AJSB_Sync::prepare_report( AJSB_Sync::get_last_report(), AJSB_Sync::get_last_log() ),
				'i18n'       => array(
					'confirm'       => array(
						'price'       => __( 'Fetch the latest prices from Shopify and update matching WooCommerce products now?', 'ajsb-shopify-to-woo-price-sync' ),
						'stock'       => __( 'Fetch the latest stock from Shopify and update matching WooCommerce products now?', 'ajsb-shopify-to-woo-price-sync' ),
						'description' => __( 'Replace the descriptions of matching WooCommerce products with the Shopify descriptions now?', 'ajsb-shopify-to-woo-price-sync' ),
						'all'         => __( 'Update prices, stock and descriptions of matching WooCommerce products from Shopify now?', 'ajsb-shopify-to-woo-price-sync' ),
					),
					'confirmDry'    => __( 'Run a dry run? Shopify data is compared but nothing is saved.', 'ajsb-shopify-to-woo-price-sync' ),
					'never'         => __( 'Never', 'ajsb-shopify-to-woo-price-sync' ),
					'forceRun'      => __( 'Start a new sync anyway? The other sync will stop.', 'ajsb-shopify-to-woo-price-sync' ),
					'connecting'    => __( 'Connecting to Shopify…', 'ajsb-shopify-to-woo-price-sync' ),
					/* translators: 1: variants processed, 2: total variants */
					'processed'     => __( 'Processed %1$s of %2$s Shopify variants', 'ajsb-shopify-to-woo-price-sync' ),
					/* translators: %s: number of variants processed */
					'processedNoTotal' => __( 'Processed %s Shopify variants', 'ajsb-shopify-to-woo-price-sync' ),
					'cancelling'    => __( 'Cancelling…', 'ajsb-shopify-to-woo-price-sync' ),
					'leave'         => __( 'A sync is running. Leaving this page will pause it.', 'ajsb-shopify-to-woo-price-sync' ),
					/* translators: %s: error message */
					'netError'      => __( 'Could not reach the server: %s', 'ajsb-shopify-to-woo-price-sync' ),
					'testing'       => __( 'Testing…', 'ajsb-shopify-to-woo-price-sync' ),
					/* translators: 1: Shopify currency code, 2: WooCommerce currency code */
					'currencyWarn'  => __( 'Shopify uses %1$s but WooCommerce uses %2$s. Prices are copied as numbers without currency conversion.', 'ajsb-shopify-to-woo-price-sync' ),
					'noReport'      => __( 'No sync has been run yet.', 'ajsb-shopify-to-woo-price-sync' ),
					/* translators: %s: number of further log rows */
					'showMore'      => __( 'Show %s more', 'ajsb-shopify-to-woo-price-sync' ),
					'noEntries'     => __( 'No log entries for this filter.', 'ajsb-shopify-to-woo-price-sync' ),
					'truncated'     => __( 'Only the first 2,000 "not matched" and "unchanged" rows are kept in the log; every update and error is listed, and the summary counts are complete.', 'ajsb-shopify-to-woo-price-sync' ),
					/* translators: 1: date and time of the sync, 2: user name */
					'byOn'          => __( '%1$s by %2$s', 'ajsb-shopify-to-woo-price-sync' ),
					'dryRunBadge'   => __( 'Dry run', 'ajsb-shopify-to-woo-price-sync' ),
					'status'        => array(
						'completed' => __( 'Completed', 'ajsb-shopify-to-woo-price-sync' ),
						'failed'    => __( 'Failed', 'ajsb-shopify-to-woo-price-sync' ),
						'cancelled' => __( 'Cancelled', 'ajsb-shopify-to-woo-price-sync' ),
						'running'   => __( 'Running', 'ajsb-shopify-to-woo-price-sync' ),
					),
					'stats'         => array(
						'shopify_products' => __( 'Shopify products fetched', 'ajsb-shopify-to-woo-price-sync' ),
						'variants'         => __( 'Shopify variants fetched', 'ajsb-shopify-to-woo-price-sync' ),
						'updated_products'    => __( 'WooCommerce products updated', 'ajsb-shopify-to-woo-price-sync' ),
						'price_updated'       => __( 'Prices updated (incl. variations)', 'ajsb-shopify-to-woo-price-sync' ),
						'stock_updated'       => __( 'Stock updated (incl. variations)', 'ajsb-shopify-to-woo-price-sync' ),
						'description_updated' => __( 'Descriptions updated', 'ajsb-shopify-to-woo-price-sync' ),
						'unchanged'           => __( 'Already up to date', 'ajsb-shopify-to-woo-price-sync' ),
						'unmatched'           => __( 'Not matched', 'ajsb-shopify-to-woo-price-sync' ),
						'skipped'             => __( 'Skipped', 'ajsb-shopify-to-woo-price-sync' ),
						'errors'              => __( 'Errors', 'ajsb-shopify-to-woo-price-sync' ),
					),
					'filters'       => array(
						'all'       => __( 'All', 'ajsb-shopify-to-woo-price-sync' ),
						'updated'   => __( 'Updated', 'ajsb-shopify-to-woo-price-sync' ),
						'unmatched' => __( 'Not matched', 'ajsb-shopify-to-woo-price-sync' ),
						'error'     => __( 'Errors', 'ajsb-shopify-to-woo-price-sync' ),
						'skipped'   => __( 'Skipped', 'ajsb-shopify-to-woo-price-sync' ),
						'unchanged' => __( 'Unchanged', 'ajsb-shopify-to-woo-price-sync' ),
					),
					'cols'          => array(
						'status'  => __( 'Result', 'ajsb-shopify-to-woo-price-sync' ),
						'shopify' => __( 'Shopify product / variant', 'ajsb-shopify-to-woo-price-sync' ),
						'sku'     => __( 'SKU', 'ajsb-shopify-to-woo-price-sync' ),
						'wc'      => __( 'WooCommerce item', 'ajsb-shopify-to-woo-price-sync' ),
						'method'  => __( 'Matched by', 'ajsb-shopify-to-woo-price-sync' ),
						'changes' => __( 'Changes', 'ajsb-shopify-to-woo-price-sync' ),
						'message' => __( 'Details', 'ajsb-shopify-to-woo-price-sync' ),
					),
				),
			)
		);
	}

	/* ------------------------------------------------------------------
	 * Page.
	 * ------------------------------------------------------------------ */

	public static function render_page() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'ajsb-shopify-to-woo-price-sync' ) );
		}

		$settings       = AJSB_Settings::all();
		$shop_constant  = AJSB_Settings::shop_constant();
		$token_constant = '' !== AJSB_Settings::token_constant();
		$has_token      = $token_constant || AJSB_Settings::has_saved_token();
		$token_readable = '' !== AJSB_Settings::get_token();
		$configured     = AJSB_Settings::is_configured();
		$report         = AJSB_Sync::get_last_report();
		$notice         = isset( $_GET['ajsb_notice'] ) ? sanitize_key( wp_unslash( $_GET['ajsb_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		?>
		<div class="wrap ajsb-wrap">
			<h1><?php esc_html_e( 'Shopify Sync', 'ajsb-shopify-to-woo-price-sync' ); ?></h1>
			<p class="ajsb-lead"><?php esc_html_e( 'Copy the latest prices, stock and descriptions from Shopify to your existing WooCommerce products. A sync runs only when you click a button: nothing is scheduled, no products are created, and only the data you choose changes.', 'ajsb-shopify-to-woo-price-sync' ); ?></p>

			<?php if ( 'saved' === $notice ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'ajsb-shopify-to-woo-price-sync' ); ?></p></div>
			<?php elseif ( 'invalid_store' === $notice ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'Settings saved, but the store URL is not a valid your-store.myshopify.com address.', 'ajsb-shopify-to-woo-price-sync' ); ?></p></div>
			<?php endif; ?>

			<?php if ( $has_token && ! $token_readable ) : ?>
				<div class="notice notice-warning"><p><?php esc_html_e( 'The saved access token can no longer be read (the site security keys changed). Enter the token again.', 'ajsb-shopify-to-woo-price-sync' ); ?></p></div>
			<?php endif; ?>

			<div class="ajsb-grid">
				<div class="ajsb-main">
					<section class="ajsb-card" id="ajsb-sync-card">
						<h2><?php esc_html_e( 'Sync from Shopify', 'ajsb-shopify-to-woo-price-sync' ); ?></h2>

						<div class="ajsb-sync-buttons">
							<?php foreach ( self::sync_types() as $mode => $type ) : ?>
								<div class="ajsb-sync-type<?php echo 'all' === $mode ? ' is-all' : ''; ?>">
									<button type="button" class="button <?php echo 'all' === $mode ? 'button-primary' : 'button-secondary'; ?> ajsb-sync-btn" data-mode="<?php echo esc_attr( $mode ); ?>" <?php disabled( ! $configured ); ?>>
										<span class="dashicons <?php echo esc_attr( $type['icon'] ); ?>" aria-hidden="true"></span>
										<?php echo esc_html( $type['button'] ); ?>
									</button>
									<span class="ajsb-sync-desc"><?php echo esc_html( $type['desc'] ); ?></span>
									<span class="ajsb-sync-last">
										<?php esc_html_e( 'Last run:', 'ajsb-shopify-to-woo-price-sync' ); ?>
										<strong data-last="<?php echo esc_attr( $mode ); ?>"><?php echo esc_html( self::last_run_text( $mode ) ); ?></strong>
									</span>
								</div>
							<?php endforeach; ?>
						</div>

						<div class="ajsb-actions">
							<label class="ajsb-dry">
								<input type="checkbox" id="ajsb-dry-run" />
								<?php esc_html_e( 'Dry run (preview changes without saving)', 'ajsb-shopify-to-woo-price-sync' ); ?>
							</label>
							<button type="button" class="button" id="ajsb-cancel" hidden><?php esc_html_e( 'Cancel sync', 'ajsb-shopify-to-woo-price-sync' ); ?></button>
						</div>

						<?php if ( ! $configured ) : ?>
							<p class="ajsb-hint"><?php esc_html_e( 'Enter your Shopify store URL and access token under Connection settings to enable the sync.', 'ajsb-shopify-to-woo-price-sync' ); ?></p>
						<?php endif; ?>

						<div id="ajsb-progress" class="ajsb-progress" hidden>
							<div class="ajsb-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0">
								<span></span>
							</div>
							<p class="ajsb-progress-text" aria-live="polite"></p>
						</div>

						<div id="ajsb-alert" class="ajsb-alert" role="alert" hidden></div>
					</section>

					<section class="ajsb-card" id="ajsb-report-card">
						<div class="ajsb-report-head">
							<h2><?php esc_html_e( 'Synchronization report', 'ajsb-shopify-to-woo-price-sync' ); ?></h2>
							<a class="button" id="ajsb-export" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=ajsb_export_log' ), 'ajsb_export_log' ) ); ?>" <?php echo $report ? '' : 'hidden'; ?>>
								<?php esc_html_e( 'Download log (CSV)', 'ajsb-shopify-to-woo-price-sync' ); ?>
							</a>
						</div>
						<div id="ajsb-report"></div>
					</section>
				</div>

				<aside class="ajsb-side">
					<section class="ajsb-card">
						<h2><?php esc_html_e( 'Connection settings', 'ajsb-shopify-to-woo-price-sync' ); ?></h2>

						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="ajsb_save_settings" />
							<?php wp_nonce_field( 'ajsb_save_settings' ); ?>

							<p>
								<label for="ajsb-store-url"><strong><?php esc_html_e( 'Shopify store URL', 'ajsb-shopify-to-woo-price-sync' ); ?></strong></label>
								<?php if ( '' !== $shop_constant ) : ?>
									<input type="text" id="ajsb-store-url" class="widefat" value="<?php echo esc_attr( AJSB_Settings::get_shop() ); ?>" disabled />
									<span class="description"><?php esc_html_e( 'Set in wp-config.php.', 'ajsb-shopify-to-woo-price-sync' ); ?></span>
								<?php else : ?>
									<input type="text" id="ajsb-store-url" name="store_url" class="widefat" value="<?php echo esc_attr( $settings['store_url'] ); ?>" placeholder="your-store.myshopify.com" autocomplete="off" />
									<span class="description"><?php esc_html_e( 'Use the .myshopify.com address, not a custom domain.', 'ajsb-shopify-to-woo-price-sync' ); ?></span>
								<?php endif; ?>
							</p>

							<p>
								<label for="ajsb-token"><strong><?php esc_html_e( 'Admin API access token', 'ajsb-shopify-to-woo-price-sync' ); ?></strong></label>
								<?php if ( $token_constant ) : ?>
									<input type="password" id="ajsb-token" class="widefat" value="" placeholder="<?php esc_attr_e( 'Set in wp-config.php (SHOPIFY_ACCESS_TOKEN)', 'ajsb-shopify-to-woo-price-sync' ); ?>" disabled />
								<?php else : ?>
									<input type="password" id="ajsb-token" name="access_token" class="widefat" value="" autocomplete="new-password"
										placeholder="<?php echo $has_token ? esc_attr__( 'Saved – leave empty to keep', 'ajsb-shopify-to-woo-price-sync' ) : 'shpat_…'; ?>" />
									<?php if ( $has_token ) : ?>
										<label class="ajsb-inline"><input type="checkbox" name="clear_token" value="1" /> <?php esc_html_e( 'Remove saved token', 'ajsb-shopify-to-woo-price-sync' ); ?></label>
									<?php endif; ?>
									<span class="description"><?php esc_html_e( 'From a Shopify custom app with the read_products and read_inventory scopes. Stored encrypted and never shown again.', 'ajsb-shopify-to-woo-price-sync' ); ?></span>
								<?php endif; ?>
							</p>

							<fieldset class="ajsb-fieldset">
								<legend><strong><?php esc_html_e( 'Product matching', 'ajsb-shopify-to-woo-price-sync' ); ?></strong></legend>
								<p class="description"><?php esc_html_e( 'Shopify product and variant IDs entered on the product edit screen are always used first.', 'ajsb-shopify-to-woo-price-sync' ); ?></p>
								<label><input type="checkbox" name="match_sku" value="1" <?php checked( ! empty( $settings['match_sku'] ) ); ?> /> <?php esc_html_e( 'Match by SKU', 'ajsb-shopify-to-woo-price-sync' ); ?></label><br />
								<label><input type="checkbox" name="match_url" value="1" <?php checked( ! empty( $settings['match_url'] ) ); ?> /> <?php esc_html_e( 'Match by Shopify product URL (Product URL field of external products)', 'ajsb-shopify-to-woo-price-sync' ); ?></label>
							</fieldset>

							<p class="ajsb-form-actions">
								<?php submit_button( __( 'Save settings', 'ajsb-shopify-to-woo-price-sync' ), 'secondary', 'submit', false ); ?>
								<button type="button" class="button-link" id="ajsb-test" <?php disabled( ! $configured ); ?>><?php esc_html_e( 'Test connection', 'ajsb-shopify-to-woo-price-sync' ); ?></button>
							</p>
							<p id="ajsb-test-result" class="ajsb-test-result" aria-live="polite"></p>
						</form>
					</section>
				</aside>
			</div>
		</div>
		<?php
	}

	/**
	 * The four sync buttons.
	 */
	public static function sync_types() {
		return array(
			'price'       => array(
				'button' => __( 'Sync Prices', 'ajsb-shopify-to-woo-price-sync' ),
				'desc'   => __( 'Regular and sale prices', 'ajsb-shopify-to-woo-price-sync' ),
				'icon'   => 'dashicons-tag',
			),
			'stock'       => array(
				'button' => __( 'Sync Stock', 'ajsb-shopify-to-woo-price-sync' ),
				'desc'   => __( 'Stock quantity and backorders', 'ajsb-shopify-to-woo-price-sync' ),
				'icon'   => 'dashicons-archive',
			),
			'description' => array(
				'button' => __( 'Sync Descriptions', 'ajsb-shopify-to-woo-price-sync' ),
				'desc'   => __( 'Product description', 'ajsb-shopify-to-woo-price-sync' ),
				'icon'   => 'dashicons-text-page',
			),
			'all'         => array(
				'button' => __( 'Sync All', 'ajsb-shopify-to-woo-price-sync' ),
				'desc'   => __( 'Prices, stock and descriptions in one pass', 'ajsb-shopify-to-woo-price-sync' ),
				'icon'   => 'dashicons-update',
			),
		);
	}

	/**
	 * "11 Dec 2026 10:15 (completed)" for the last run of one sync type.
	 */
	public static function last_run_text( $mode ) {
		$times = AJSB_Sync::get_last_times();

		// Reports from version 1.0 were always price syncs.
		if ( ! $times && 'price' === $mode ) {
			$report = AJSB_Sync::get_last_report();
			if ( $report && empty( $report['mode'] ) ) {
				$times['price'] = array(
					'time'    => $report['finished'],
					'status'  => $report['status'],
					'dry_run' => ! empty( $report['dry_run'] ),
				);
			}
		}

		if ( empty( $times[ $mode ]['time'] ) ) {
			return __( 'Never', 'ajsb-shopify-to-woo-price-sync' );
		}

		$last   = $times[ $mode ];
		$status = 'completed' === $last['status'] ? '' : $last['status'];
		if ( ! empty( $last['dry_run'] ) ) {
			$status = trim( $status . ' ' . __( 'dry run', 'ajsb-shopify-to-woo-price-sync' ) );
		}

		return AJSB_Sync::format_time( $last['time'] ) . ( '' !== $status ? ' (' . $status . ')' : '' );
	}

	public static function save_settings() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to change these settings.', 'ajsb-shopify-to-woo-price-sync' ), 403 );
		}
		check_admin_referer( 'ajsb_save_settings' );

		$values = array(
			'match_sku' => empty( $_POST['match_sku'] ) ? 0 : 1,
			'match_url' => empty( $_POST['match_url'] ) ? 0 : 1,
		);
		$notice = 'saved';

		if ( isset( $_POST['store_url'] ) ) {
			$raw  = sanitize_text_field( wp_unslash( $_POST['store_url'] ) );
			$shop = AJSB_Settings::normalize_shop( $raw );

			$values['store_url'] = '' !== $shop ? $shop : $raw;
			if ( '' !== $raw && '' === $shop ) {
				$notice = 'invalid_store';
			}
		}

		AJSB_Settings::update( $values );

		if ( ! empty( $_POST['clear_token'] ) ) {
			AJSB_Settings::clear_token();
		} elseif ( isset( $_POST['access_token'] ) ) {
			// Tokens are opaque; only strip whitespace and anything that is not printable ASCII.
			$token = preg_replace( '/[^\x21-\x7E]/', '', (string) wp_unslash( $_POST['access_token'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			if ( '' !== $token ) {
				AJSB_Settings::save_token( $token );
			}
		}

		wp_safe_redirect( self::page_url( array( 'ajsb_notice' => $notice ) ) );
		exit;
	}

	/* ------------------------------------------------------------------
	 * AJAX.
	 * ------------------------------------------------------------------ */

	private static function verify_ajax() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to run the price sync.', 'ajsb-shopify-to-woo-price-sync' ) ), 403 );
		}
		if ( ! check_ajax_referer( self::NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Your session has expired. Reload the page and try again.', 'ajsb-shopify-to-woo-price-sync' ) ), 403 );
		}
	}

	private static function send_error( WP_Error $error ) {
		$data = $error->get_error_data();

		wp_send_json_error(
			array_merge(
				is_array( $data ) ? $data : array(),
				array(
					'code'    => $error->get_error_code(),
					'message' => $error->get_error_message(),
				)
			)
		);
	}

	public static function ajax_test() {
		self::verify_ajax();

		$info = ( new AJSB_API() )->get_shop_info();

		if ( is_wp_error( $info ) ) {
			self::send_error( $info );
		}

		wp_send_json_success( $info );
	}

	public static function ajax_start() {
		self::verify_ajax();

		$dry_run = ! empty( $_POST['dry_run'] ) && 'false' !== $_POST['dry_run']; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in verify_ajax().
		$force   = ! empty( $_POST['force'] ) && 'false' !== $_POST['force']; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$mode    = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'price'; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		$result = AJSB_Sync::start( $mode, $dry_run, $force );

		if ( is_wp_error( $result ) ) {
			self::send_error( $result );
		}

		wp_send_json_success( $result );
	}

	public static function ajax_step() {
		self::verify_ajax();

		$run_id = isset( $_POST['run_id'] ) ? sanitize_text_field( wp_unslash( $_POST['run_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$result = AJSB_Sync::step( $run_id );

		if ( is_wp_error( $result ) ) {
			self::send_error( $result );
		}

		wp_send_json_success( $result );
	}

	public static function ajax_cancel() {
		self::verify_ajax();

		wp_send_json_success( array( 'report' => AJSB_Sync::cancel() ) );
	}

	/* ------------------------------------------------------------------
	 * CSV export of the last log.
	 * ------------------------------------------------------------------ */

	public static function export_log() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to download this log.', 'ajsb-shopify-to-woo-price-sync' ), 403 );
		}
		check_admin_referer( 'ajsb_export_log' );

		$report = AJSB_Sync::get_last_report();
		$log    = AJSB_Sync::get_last_log();
		$stamp  = $report ? gmdate( 'Y-m-d-His', (int) $report['finished'] ) : gmdate( 'Y-m-d-His' );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		$mode = $report ? sanitize_key( $report['mode'] ?? 'price' ) : 'sync';
		header( 'Content-Disposition: attachment; filename="shopify-' . $mode . '-sync-' . $stamp . '.csv"' );

		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- UTF-8 BOM for Excel.

		fputcsv( $out, array( 'Result', 'Shopify product', 'Shopify variant', 'SKU', 'Shopify variant ID', 'WooCommerce ID', 'WooCommerce item', 'Matched by', 'Changes', 'Details' ), ',', '"', '\\' );

		foreach ( $log as $e ) {
			$e = AJSB_Sync::upgrade_entry( $e );
			fputcsv(
				$out,
				array_map(
					array( __CLASS__, 'csv_safe' ),
					array( $e['status'], $e['product'], $e['variant'], $e['sku'], $e['shopify_id'], $e['wc_id'] ? $e['wc_id'] : '', $e['wc_name'], $e['method'], implode( ' | ', (array) $e['changes'] ), $e['message'] )
				),
				',',
				'"',
				'\\'
			);
		}

		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	/**
	 * Stop spreadsheet apps from treating product names as formulas.
	 */
	public static function csv_safe( $value ) {
		$value = (string) $value;
		return preg_match( '/^[=+\-@\t\r]/', $value ) && ! is_numeric( $value ) ? "'" . $value : $value;
	}

	/* ------------------------------------------------------------------
	 * Dashboard widget.
	 * ------------------------------------------------------------------ */

	public static function dashboard_widget() {
		if ( current_user_can( self::CAPABILITY ) ) {
			wp_add_dashboard_widget( 'ajsb_dashboard', __( 'Shopify Sync', 'ajsb-shopify-to-woo-price-sync' ), array( __CLASS__, 'render_widget' ) );
		}
	}

	public static function render_widget() {
		$report = AJSB_Sync::get_last_report();

		echo '<ul class="ajsb-widget-times">';
		foreach ( self::sync_types() as $mode => $type ) {
			printf( '<li>%s: <strong>%s</strong></li>', esc_html( $type['button'] ), esc_html( self::last_run_text( $mode ) ) );
		}
		echo '</ul>';

		if ( $report ) {
			$stats = wp_parse_args( $report['stats'], array( 'updated_products' => 0, 'unmatched' => 0, 'errors' => 0 ) );
			printf(
				'<p>%s <strong>%s</strong> (%s)</p><p>%s</p>',
				esc_html__( 'Last sync:', 'ajsb-shopify-to-woo-price-sync' ),
				esc_html( AJSB_Sync::mode_label( $report['mode'] ?? 'price' ) ),
				esc_html( ucfirst( $report['status'] ) . ( $report['dry_run'] ? ', ' . __( 'dry run', 'ajsb-shopify-to-woo-price-sync' ) : '' ) ),
				esc_html(
					sprintf(
						/* translators: 1: products updated, 2: not matched, 3: errors */
						__( '%1$d products updated · %2$d not matched · %3$d errors', 'ajsb-shopify-to-woo-price-sync' ),
						$stats['updated_products'],
						$stats['unmatched'],
						$stats['errors']
					)
				)
			);
		} else {
			echo '<p>' . esc_html__( 'Nothing has been synced from Shopify yet.', 'ajsb-shopify-to-woo-price-sync' ) . '</p>';
		}

		echo '<p><a class="button button-primary" href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Open Shopify Sync', 'ajsb-shopify-to-woo-price-sync' ) . '</a></p>';
	}
}
