<?php
/**
 * Uninstall handler for Sparko Warehouse.
 *
 * Preserves inventory records unless the site administrator explicitly enabled
 * full data removal in plugin settings (`delete_data_on_uninstall`).
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$settings = get_option( 'sparko_wh_settings', array() );
if ( empty( $settings['delete_data_on_uninstall'] ) ) {
	return;
}

global $wpdb;

$tables = array(
	$wpdb->prefix . 'sparko_audit_log',
	$wpdb->prefix . 'sparko_ledger',
	$wpdb->prefix . 'sparko_documents',
	$wpdb->prefix . 'sparko_items',
	$wpdb->prefix . 'sparko_warehouses',
	$wpdb->prefix . 'sparko_contacts',
);

foreach ( $tables as $table ) {
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
}

delete_option( 'sparko_wh_settings' );
delete_option( 'sparko_wh_db_version' );
