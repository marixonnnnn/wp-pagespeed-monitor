<?php
/**
 * Removes everything the plugin stored.
 *
 * @package WPPSM
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}wppsm_results" );
foreach ( array( 'wppsm_settings', 'wppsm_queue', 'wppsm_lock' ) as $wppsm_option ) {
	delete_option( $wppsm_option );
}
wp_clear_scheduled_hook( 'wppsm_daily' );
wp_clear_scheduled_hook( 'wppsm_tick' );
