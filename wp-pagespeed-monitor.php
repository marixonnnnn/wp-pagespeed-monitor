<?php
/**
 * Plugin Name: PageSpeed Monitor
 * Description: Daily PageSpeed Insights checks for your own pages, with history, email summaries and drop alerts.
 * Version: 1.0.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: Marixon Ong
 * License: GPL-2.0-or-later
 * Text Domain: wp-pagespeed-monitor
 *
 * @package WPPSM
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-wppsm-logic.php';
require_once __DIR__ . '/includes/class-wppsm-store.php';
require_once __DIR__ . '/includes/class-wppsm-runner.php';
require_once __DIR__ . '/includes/class-wppsm-admin.php';

function wppsm_runner() {
	global $wpdb;
	return new WPPSM_Runner( new WPPSM_Store( $wpdb ) );
}

function wppsm_schedule() {
	if ( ! wp_next_scheduled( WPPSM_Runner::DAILY_HOOK ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', WPPSM_Runner::DAILY_HOOK );
	}
}

function wppsm_activate() {
	global $wpdb;
	( new WPPSM_Store( $wpdb ) )->install();
	wppsm_schedule();
}

function wppsm_deactivate() {
	wp_clear_scheduled_hook( WPPSM_Runner::DAILY_HOOK );
	wp_clear_scheduled_hook( WPPSM_Runner::TICK_HOOK );
}

register_activation_hook( __FILE__, 'wppsm_activate' );
register_deactivation_hook( __FILE__, 'wppsm_deactivate' );

add_action(
	WPPSM_Runner::DAILY_HOOK,
	function () {
		wppsm_runner()->start();
	}
);
add_action(
	WPPSM_Runner::TICK_HOOK,
	function () {
		wppsm_runner()->tick();
	}
);

if ( is_admin() ) {
	global $wpdb;
	( new WPPSM_Admin( new WPPSM_Store( $wpdb ) ) )->hooks();
}
