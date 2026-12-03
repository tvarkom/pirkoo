<?php
/**
 * Removes the plugin's data from this store: its settings, key, lock, profiler leftovers, content
 * slots and the table of daily shop totals. Records on
 * Pirkoo's side follow the retention periods in Pirkoo's Privacy Policy.
 *
 * @package Pirkoo
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'pirkoo' );
delete_option( 'pirkoo_white_label' );
// The content slots, but not the images Pirkoo added to the media library: the site may still show them.
delete_option( 'pirkoo_slots' );
delete_post_meta_by_key( '_pirkoo_slot' );
delete_option( 'pirkoo_scan_lock' );
delete_transient( 'pirkoo_relay_running' );
wp_clear_scheduled_hook( 'pirkoo_relay_collect' );
delete_transient( 'pirkoo_verify_token' );
delete_option( 'pirkoo_funnel_since' );
// A backup job in progress: its steps stop (the backups themselves are in Pirkoo's storage).
delete_option( 'pirkoo_backup_job' );
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'pirkoo_backup_step' );
	as_unschedule_all_actions( 'pirkoo_restore_step' );
}
// A restore in progress: its job and temporary tables go.
delete_option( 'pirkoo_restore_job' );
delete_transient( 'pirkoo_profile_token' );
delete_transient( 'pirkoo_profile_result' );
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- removes the plugin's own counter table on uninstall.
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'pirkoo_funnel' ) );
// A file backup's working table, if one was left half-way.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- drops the plugin's own working table on uninstall.
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', 'pirkoo_backup_prev' ) );
// A restore's temporary tables (a full restore's too: pirkoo_rs_, pirkoo_ro_), if one was left half-way.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- lists the plugin's own temporary tables.
$pirkoo_tables = array_merge(
	(array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( 'pirkoo_restore_' ) . '%' ) ),
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- lists the plugin's own temporary tables.
	(array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( 'pirkoo_rs_' ) . '%' ) ),
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- lists the plugin's own temporary tables.
	(array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( 'pirkoo_ro_' ) . '%' ) )
);
foreach ( $pirkoo_tables as $pirkoo_table ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- drops the plugin's own temporary tables on uninstall.
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', (string) $pirkoo_table ) );
}
