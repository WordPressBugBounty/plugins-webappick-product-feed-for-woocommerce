<?php
/**
 * LegacyCronCachePurge — one-time upgrade sweep removing the V5 auto-update
 * cache options (CBT-917, HelpScout #71293).
 *
 * V5's CronHelper kept its batch state in `__woo_feed_auto_update_cache_*`
 * options (cron lists, per-feed batch data with product ids). It saved them
 * with update_option()'s default autoload, so every request loaded them —
 * 777 KiB, 44 % of all autoloaded data, on one 28k-product store. V8 never
 * reads or writes the prefix and nothing removed them.
 *
 * Deleted with one prepared DELETE per chunk instead of delete_option() per
 * name: on a persistent object cache every delete_option() of an autoloaded
 * option rewrites the whole `alloptions` entry. The object cache is then
 * cleared for each deleted name and for `alloptions` / `notoptions`, so
 * Redis/Memcached stop serving the old values.
 *
 * uninstall.php repeats the same delete inline (the plugin's classes are not
 * loaded there).
 *
 * @package CTXFeed\V8\Migration
 * @since   8.0.53
 */

namespace CTXFeed\V8\Migration;

defined( 'ABSPATH' ) || exit;

use CTXFeed\V8\Core\Logger;

/**
 * Class LegacyCronCachePurge
 *
 * @since 8.0.53
 */
class LegacyCronCachePurge {

	/**
	 * Option-name prefix V5's CronHelper::set_cache() used.
	 *
	 * @var string
	 */
	const PREFIX = '__woo_feed_auto_update_cache_';

	/**
	 * Flag option marking the sweep as done (bump the suffix to force a re-run).
	 *
	 * @var string
	 */
	const FLAG_OPTION = 'ctxfeed_legacy_cron_cache_purged_v1';

	/**
	 * Option names deleted per query.
	 *
	 * @var int
	 */
	const CHUNK = 500;

	/**
	 * Run the sweep once. Idempotent; guarded by {@see FLAG_OPTION}.
	 *
	 * @since 8.0.53
	 *
	 * @return int Number of options deleted.
	 */
	public function run(): int {
		if ( get_option( self::FLAG_OPTION ) ) {
			return 0;
		}

		$deleted = self::purge();
		update_option( self::FLAG_OPTION, time(), false );

		if ( $deleted > 0 ) {
			Logger::info( sprintf( 'CBT-917: removed %d leftover V5 auto-update cache option(s).', $deleted ) );
		}

		return $deleted;
	}

	/**
	 * Delete every option with {@see PREFIX} and clear it from the object cache.
	 *
	 * @since 8.0.53
	 *
	 * @return int Number of options deleted.
	 */
	public static function purge(): int {
		global $wpdb;

		$like    = $wpdb->esc_like( self::PREFIX ) . '%';
		$deleted = 0;

		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Enumerates our own leftover option rows by prefix; no WP API lists options by prefix.
			$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT %d", $like, self::CHUNK ) );
			if ( empty( $names ) ) {
				break;
			}

			$found        = count( $names );
			$placeholders = implode( ', ', array_fill( 0, $found, '%s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One delete for the chunk (see class doc); the IN list is placeholders only, values go through prepare(); the object cache is cleared below.
			$rows = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name IN ({$placeholders})", $names ) );

			foreach ( $names as $name ) {
				wp_cache_delete( $name, 'options' );
			}
			$deleted += $rows;

			// A chunk that deleted nothing would repeat forever.
		} while ( $rows > 0 && self::CHUNK === $found );

		if ( $deleted > 0 ) {
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}

		return $deleted;
	}
}
