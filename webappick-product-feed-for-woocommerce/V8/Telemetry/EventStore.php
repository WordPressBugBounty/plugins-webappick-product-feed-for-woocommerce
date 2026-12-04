<?php
/**
 * EventStore — The {prefix}ctxfeed_events table: create, add counts, read,
 * reset and drop.
 *
 * Every public method swallows its own errors: tracking must never show an
 * error to a merchant or stop an admin request. A database that refuses the
 * table (no CREATE privilege, read-only replica) simply means nothing is
 * counted.
 *
 * @package    CTXFeed
 * @subpackage V8/Telemetry
 * @since      8.0.42
 */

namespace CTXFeed\V8\Telemetry;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Event count storage.
 *
 * @since 8.0.42
 */
class EventStore {

	/**
	 * Table name without the WordPress prefix.
	 *
	 * @since 8.0.42
	 * @var string
	 */
	const TABLE = 'ctxfeed_events';

	/**
	 * Schema version. Bump to run dbDelta again on the next admin request.
	 *
	 * @since 8.0.42
	 * @var string
	 */
	const SCHEMA_VERSION = '1.1.0';

	/**
	 * Option holding the installed schema version (not autoloaded).
	 *
	 * @since 8.0.42
	 * @var string
	 */
	const SCHEMA_OPTION = 'ctxfeed_events_schema_version';

	/**
	 * Transient set after a failed table creation, so a database that refuses
	 * CREATE TABLE is retried once a day instead of on every admin request.
	 *
	 * @since 8.0.42
	 * @var string
	 */
	const RETRY_TRANSIENT = 'ctxfeed_events_schema_retry';

	/**
	 * Upper bound on distinct rows. Once reached, existing rows still count up
	 * but no new event_id/page combination is added, so the table can never
	 * be grown without limit.
	 *
	 * @since 8.0.42
	 * @var int
	 */
	const MAX_ROWS = 2000;

	/**
	 * Option recording the last clean-up after a successful weekly send:
	 * array( 'at' => timestamp, 'rows' => rows sent, 'count' => counts cleared ).
	 * Not autoloaded; read only by the developer panel.
	 *
	 * @since 8.0.46
	 * @var string
	 */
	const CLEARED_OPTION = 'ctxfeed_events_last_cleared';

	/**
	 * Full table name.
	 *
	 * @since 8.0.42
	 *
	 * @return string
	 */
	public function table(): string {
		global $wpdb;

		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * Whether the table is installed at the current schema version.
	 *
	 * @since 8.0.42
	 *
	 * @return bool
	 */
	public function is_ready(): bool {
		return self::SCHEMA_VERSION === get_option( self::SCHEMA_OPTION, '' );
	}

	/**
	 * Create or upgrade the table when the stored schema version is behind.
	 *
	 * Runs on admin requests only. A failure sets a one-day retry transient
	 * and is otherwise silent.
	 *
	 * @since 8.0.42
	 *
	 * @return bool True when the table is ready afterwards.
	 */
	public function maybe_install(): bool {
		try {
			if ( $this->is_ready() ) {
				return true;
			}
			if ( get_transient( self::RETRY_TRANSIENT ) ) {
				return false;
			}

			global $wpdb;

			$table   = $this->table();
			$charset = $wpdb->get_charset_collate();

			// dbDelta wants two spaces after PRIMARY KEY and one key per line.
			$sql = "CREATE TABLE {$table} (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				event_id VARCHAR(100) NOT NULL,
				event_label VARCHAR(100) NOT NULL DEFAULT '',
				event_type VARCHAR(20) NOT NULL,
				page_slug VARCHAR(50) NOT NULL,
				`count` BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY uniq_event (event_id,event_type,page_slug)
			) {$charset};";

			if ( ! function_exists( 'dbDelta' ) ) {
				if ( ! is_readable( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
					return false;
				}
				require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			}

			$suppress = $wpdb->suppress_errors( true );
			$this->add_label_column();
			dbDelta( $sql );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Confirms the table exists right after dbDelta; a cached answer would defeat the check.
			$exists = $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
			$wpdb->suppress_errors( $suppress );

			if ( ! $exists ) {
				set_transient( self::RETRY_TRANSIENT, 1, DAY_IN_SECONDS );
				return false;
			}

			update_option( self::SCHEMA_OPTION, self::SCHEMA_VERSION, false );
			return true;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Upgrade from 1.0.0: add event_label right after event_id. dbDelta would
	 * append it as the last column, so it is added here first with AFTER;
	 * dbDelta then finds the table already matching. Existing rows get '' and
	 * pick up a label with their next count.
	 *
	 * @since 8.0.46
	 *
	 * @return void
	 */
	private function add_label_column(): void {
		global $wpdb;

		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema check during install/upgrade only.
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			return; // New install: CREATE TABLE already has the column in place.
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name from $wpdb->prefix and a class constant; schema check during upgrade only.
		if ( $wpdb->get_var( "SHOW COLUMNS FROM `{$table}` LIKE 'event_label'" ) ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- One-time upgrade of the plugin's own table; the name comes from $wpdb->prefix and a class constant.
		$wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN event_label VARCHAR(100) NOT NULL DEFAULT '' AFTER event_id" );
	}

	/**
	 * Add counts. Each item is array( event_id, event_type, page_slug, n,
	 * event_label ), already validated by the caller.
	 *
	 * One multi-row INSERT … ON DUPLICATE KEY UPDATE: atomic per row, so two
	 * requests at once never lose a count. A non-empty label replaces the
	 * stored one (the latest name wins); an empty one keeps it.
	 *
	 * @since 8.0.42
	 *
	 * @param array $items Validated items.
	 * @return bool True when the counts were written.
	 */
	public function add( array $items ): bool {
		if ( empty( $items ) || ! $this->is_ready() ) {
			return false;
		}

		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		try {
			$table = $this->table();

			// Past the row cap only rows that already exist may count up.
			if ( $this->row_count() >= self::MAX_ROWS ) {
				$items = $this->only_existing( $items );
				if ( empty( $items ) ) {
					return true;
				}
			}

			$placeholders = array();
			$values       = array();
			foreach ( $items as $item ) {
				$placeholders[] = '(%s, %s, %s, %s, %d)';
				$values[]       = $item[0];
				$values[]       = isset( $item[4] ) ? (string) $item[4] : '';
				$values[]       = $item[1];
				$values[]       = $item[2];
				$values[]       = (int) $item[3];
			}

			// VALUES() is deprecated in MySQL 8.0.20+ but still works there,
			// and it is the only form MariaDB accepts.
			$sql = "INSERT INTO `{$table}` (event_id, event_label, event_type, page_slug, `count`) VALUES "
				. implode( ', ', $placeholders )
				. ' ON DUPLICATE KEY UPDATE `count` = `count` + VALUES(`count`),'
				. " event_label = IF( VALUES(event_label) = '', event_label, VALUES(event_label) )";

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The table name comes from $wpdb->prefix and a class constant; every value is bound through prepare(). An upsert has no cache to use.
			$result = $wpdb->query( $wpdb->prepare( $sql, $values ) );

			return false !== $result;
		} catch ( \Throwable $e ) {
			return false;
		} finally {
			$wpdb->suppress_errors( $suppress );
		}
	}

	/**
	 * All rows, highest count first.
	 *
	 * @since 8.0.42
	 *
	 * @param int $limit Maximum rows.
	 * @return array[] Rows with id, event_id, event_label, event_type, page_slug, count.
	 */
	public function all( int $limit = self::MAX_ROWS ): array {
		if ( ! $this->is_ready() ) {
			return array();
		}

		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		try {
			$table = $this->table();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name from $wpdb->prefix and a class constant; the limit is bound. Read once a week by the reporter or on demand by the developer panel.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, event_id, event_label, event_type, page_slug, `count` FROM `{$table}` ORDER BY `count` DESC, id ASC LIMIT %d", max( 1, $limit ) ), ARRAY_A );

			if ( ! is_array( $rows ) ) {
				return array();
			}

			return array_map(
				static function ( $row ) {
					return array(
						'id'          => (int) $row['id'],
						'event_id'    => (string) $row['event_id'],
						'event_label' => (string) $row['event_label'],
						'event_type'  => (string) $row['event_type'],
						'page_slug'   => (string) $row['page_slug'],
						'count'       => (int) $row['count'],
					);
				},
				$rows
			);
		} catch ( \Throwable $e ) {
			return array();
		} finally {
			$wpdb->suppress_errors( $suppress );
		}
	}

	/**
	 * Take the counts that were just sent off the table, so the next report
	 * carries only new usage: each row loses the count it had when the report
	 * was built (never below 0), and rows left at 0 are deleted. Counts added
	 * while the report was in flight stay. Rows are matched by id (numbers
	 * only), one UPDATE per 500 rows.
	 *
	 * @since 8.0.46
	 *
	 * @param array[] $sent Rows from all() at the time the report was built.
	 * @return bool True when the table was updated.
	 */
	public function subtract( array $sent ): bool {
		if ( empty( $sent ) || ! $this->is_ready() ) {
			return false;
		}

		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		try {
			$table = $this->table();
			$ok    = true;
			foreach ( array_chunk( $sent, 500 ) as $chunk ) {
				$cases  = array();
				$values = array();
				$ids    = array();
				foreach ( $chunk as $row ) {
					$id = isset( $row['id'] ) ? (int) $row['id'] : 0;
					$n  = isset( $row['count'] ) ? (int) $row['count'] : 0;
					if ( $id < 1 || $n < 1 ) {
						continue;
					}
					$cases[]  = 'WHEN %d THEN %d';
					$values[] = $id;
					$values[] = $n;
					$ids[]    = $id;
				}
				if ( empty( $ids ) ) {
					continue;
				}
				$sql = "UPDATE `{$table}` SET `count` = `count` - LEAST( `count`, CASE id " . implode( ' ', $cases ) . ' END ) WHERE id IN ( ' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' )';
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name from $wpdb->prefix and a class constant; every value is bound through prepare(). Runs once a week, after a send.
				$ok = ( false !== $wpdb->query( $wpdb->prepare( $sql, array_merge( $values, $ids ) ) ) ) && $ok;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name from $wpdb->prefix and a class constant; no user input.
			$ok = ( false !== $wpdb->query( "DELETE FROM `{$table}` WHERE `count` = 0" ) ) && $ok;

			return $ok;
		} catch ( \Throwable $e ) {
			return false;
		} finally {
			$wpdb->suppress_errors( $suppress );
		}
	}

	/**
	 * Delete every row (developer panel "Reset counts").
	 *
	 * @since 8.0.42
	 *
	 * @return bool
	 */
	public function reset(): bool {
		if ( ! $this->is_ready() ) {
			return false;
		}

		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		try {
			$table = $this->table();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name from $wpdb->prefix and a class constant; no user input.
			return false !== $wpdb->query( "DELETE FROM `{$table}`" );
		} catch ( \Throwable $e ) {
			return false;
		} finally {
			$wpdb->suppress_errors( $suppress );
		}
	}

	/**
	 * Drop the table and its options for the current site (uninstall).
	 *
	 * @since 8.0.42
	 *
	 * @return void
	 */
	public function uninstall(): void {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		try {
			$table = $this->table();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Uninstall removes the plugin's own table; the name comes from $wpdb->prefix and a class constant.
			$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
			delete_option( self::SCHEMA_OPTION );
			delete_option( self::CLEARED_OPTION );
			delete_transient( self::RETRY_TRANSIENT );
		} catch ( \Throwable $e ) {
			// Uninstall must finish even if the table is already gone.
			unset( $e );
		} finally {
			$wpdb->suppress_errors( $suppress );
		}
	}

	/**
	 * Number of rows in the table.
	 *
	 * @since 8.0.42
	 *
	 * @return int
	 */
	private function row_count(): int {
		global $wpdb;

		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name from $wpdb->prefix and a class constant. The table holds at most MAX_ROWS rows, so the count is cheap.
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
	}

	/**
	 * Keep only the items whose row already exists.
	 *
	 * @since 8.0.42
	 *
	 * @param array $items Validated items.
	 * @return array
	 */
	private function only_existing( array $items ): array {
		global $wpdb;

		$table = $this->table();
		$keep  = array();
		foreach ( $items as $item ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name from $wpdb->prefix and a class constant; values are bound. Only runs once the row cap is reached.
			$found = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM `{$table}` WHERE event_id = %s AND event_type = %s AND page_slug = %s", $item[0], $item[1], $item[2] ) );
			if ( $found ) {
				$keep[] = $item;
			}
		}

		return $keep;
	}
}
