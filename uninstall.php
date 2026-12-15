<?php
/**
 * Remove plugin data on uninstall. Product prices are left as they are.
 *
 * @package AJSB
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

foreach ( array( 'ajsb_settings', 'ajsb_access_token', 'ajsb_run', 'ajsb_run_log', 'ajsb_last_report', 'ajsb_last_report_log', 'ajsb_last_sync_times' ) as $ajsb_option ) {
	delete_option( $ajsb_option );
}
delete_transient( 'ajsb_sync_lock' );

delete_post_meta_by_key( '_ajsb_shopify_product_id' );
delete_post_meta_by_key( '_ajsb_shopify_variant_id' );
