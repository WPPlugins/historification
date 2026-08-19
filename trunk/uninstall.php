<?php
/**
 * Uninstall cleanup. Runs only when the user deletes the plugin.
 *
 * We remove our options and scheduled events. Generated articles (the CPT
 * posts) are intentionally LEFT in place — they are the customer's content and
 * deleting them on uninstall would be destructive.
 *
 * @package Historification
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// The API key + backend address are deliberately KEPT: they are this site's
// account linkage, and customers on the keyless flow never see their key — so
// deleting it here would orphan their account on a simple delete/reinstall
// (the same reason Akismet and co. keep their key on uninstall). The backend
// can also silently re-issue the key via the reconnect challenge, but keeping
// the linkage makes a plain reinstall seamless.
delete_option( 'historification_profile' );
delete_option( 'historification_schedule' );

// Clear any scheduled sweep (wp-cron fallback) and Action Scheduler actions.
$historification_timestamp = wp_next_scheduled( 'historification_daily_sweep' );
if ( $historification_timestamp ) {
	wp_unschedule_event( $historification_timestamp, 'historification_daily_sweep' );
}
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'historification_daily_sweep' );
}
