<?php
/**
 * Fired when the plugin is uninstalled.
 *
 * @since      1.0.0
 *
 * @package    WooFeed
 */

// If uninstall not called from WordPress, then exit.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

wp_clear_scheduled_hook( 'woo_feed_cleanup_logs' );
wp_clear_scheduled_hook( 'woo_feed_update' );

// V8 runs everything through Action Scheduler (group "ctxfeed"): recurring
// feed updates, batch chains, cache invalidation. Left behind they fail as
// "no callbacks registered" forever (CBT-720). Action Scheduler ships with
// WooCommerce and may not be loaded — guard every call.
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( '', array(), 'ctxfeed' );
}

// Admin action counts (V8/Telemetry): drop the table and its options on
// every site. The plugin's classes are not loaded during uninstall, so this
// runs plain SQL; a site where the table never existed is a no-op.
$ctxfeed_drop_event_counts = static function () {
	global $wpdb;

	$suppress = $wpdb->suppress_errors( true );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Uninstall removes the plugin's own table; the name comes from $wpdb->prefix.
	$wpdb->query( "DROP TABLE IF EXISTS `{$wpdb->prefix}ctxfeed_events`" );
	$wpdb->suppress_errors( $suppress );
	delete_option( 'ctxfeed_events_schema_version' );
	delete_option( 'ctxfeed_events_last_cleared' );
	delete_transient( 'ctxfeed_events_schema_retry' );
	// Dashboard table check bookkeeping (HelpScout #71481). The metrics and
	// alerts tables and their schema version are kept, as before.
	delete_option( 'ctxfeed_dashboard_tables_checked' );
	delete_transient( 'ctxfeed_dashboard_schema_retry' );

	// V5 auto-update batch state (CBT-917): autoloaded, never read by V8.
	// Same delete as V8\Migration\LegacyCronCachePurge, inline because the
	// plugin's classes are not loaded here.
	$like = $wpdb->esc_like( '__woo_feed_auto_update_cache_' ) . '%';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall removes the plugin's own leftover options by prefix; the object cache is cleared below.
	$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) );
	if ( ! empty( $names ) ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Same rows as above, deleted in one query.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) );
		foreach ( $names as $name ) {
			wp_cache_delete( $name, 'options' );
		}
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}
};

if ( is_multisite() && function_exists( 'get_sites' ) ) {
	$ctxfeed_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $ctxfeed_site_ids as $ctxfeed_site_id ) {
		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.switch_to_blog_switch_to_blog -- Only the database context is needed: each site's own table and options are dropped with plain SQL and option calls.
		switch_to_blog( (int) $ctxfeed_site_id );
		$ctxfeed_drop_event_counts();
		restore_current_blog();
	}
} else {
	$ctxfeed_drop_event_counts();
}
// End of file uninstall.php.
