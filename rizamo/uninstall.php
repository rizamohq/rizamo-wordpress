<?php
/**
 * Removes everything the plugin stored when it is deleted from the Plugins screen.
 *
 * Posts already sent stay in Rizamo and on the networks: delete those in Rizamo.
 *
 * @package Rizamo
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'rizamo_settings' );
delete_option( 'rizamo_site_token' );
delete_option( 'rizamo_drafts_marked' );
delete_transient( 'rizamo_profiles' );
delete_transient( 'rizamo_billing' );

delete_post_meta_by_key( '_rizamo' );
delete_post_meta_by_key( '_rizamo_shares' );
delete_post_meta_by_key( '_rizamo_auto_shared' );
delete_post_meta_by_key( '_rizamo_draft' );
delete_metadata( 'user', 0, 'rizamo_drafts_hidden', '', true );

// Transients and locks named after a brand, a person or a share.
global $wpdb;
$rizamo_like = array(
	$wpdb->esc_like( '_transient_rizamo_' ) . '%',
	$wpdb->esc_like( '_transient_timeout_rizamo_' ) . '%',
	$wpdb->esc_like( 'rizamo_lock_' ) . '%',
);
foreach ( $rizamo_like as $rizamo_pattern ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Removing the plugin's own options on uninstall.
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $rizamo_pattern ) );
}

wp_unschedule_hook( 'rizamo_run_share' );
wp_unschedule_hook( 'rizamo_refresh_share' );
wp_unschedule_hook( 'rizamo_check_drafts' );
wp_unschedule_hook( 'rizamo_mark_drafts' );
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( '', array(), 'rizamo' );
}
