<?php
/**
 * MemoryHealth — did feed generation run out of memory, or is it close to it?
 *
 * The System status page runs in the admin's own request, while feeds usually
 * build in background processes with a different PHP memory limit (a server
 * cron at 256 MB beside a web limit of 5 GB, #70698). So the page cannot judge
 * memory from its own limit: the runs leave a small record here and the page
 * reads it (CBT-880).
 *
 * Two kinds of record, in one non-autoloaded option:
 *  - runs: per feed and trigger, the memory its last product selection reached.
 *    Selection is the step nothing bounds — batches already pause themselves at
 *    FeedGenerator::MEMORY_BOX_SHARE of the limit, so a batch near that share
 *    is normal and is not judged here.
 *  - failures: per feed, the last time PHP stopped a run on its memory limit.
 *
 * @package    CTXFeed
 * @subpackage V8/Status
 * @since      8.0.48
 */

namespace CTXFeed\V8\Status;

use CTXFeed\V8\Utility\Memory;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Feed-generation memory record and verdict.
 *
 * @since 8.0.48
 */
class MemoryHealth {

	/**
	 * Option holding the records (never autoloaded).
	 *
	 * @since 8.0.48
	 * @var string
	 */
	const OPTION = 'ctxfeed_generation_memory';

	/**
	 * Share of the limit at which a selection counts as "close to the limit".
	 *
	 * @since 8.0.48
	 * @var float
	 */
	const NEAR_LIMIT_SHARE = 0.8;

	/**
	 * Recommended limit (bytes) for scheduled runs: 256 MB.
	 *
	 * @since 8.0.48
	 * @var int
	 */
	const RECOMMENDED_BYTES = 268435456;

	/**
	 * How long a memory failure stays on the status page (seconds): 7 days.
	 *
	 * @since 8.0.48
	 * @var int
	 */
	const FAILURE_WINDOW = 604800;

	/**
	 * How long a run's measurement stays meaningful (seconds): 31 days.
	 *
	 * @since 8.0.48
	 * @var int
	 */
	const RUN_WINDOW = 2678400;

	/**
	 * Most feeds kept per record kind (newest win).
	 *
	 * @since 8.0.48
	 * @var int
	 */
	const MAX_FEEDS = 100;

	/**
	 * Remember the memory a run's product selection reached. One option read
	 * and one write per run. Never throws.
	 *
	 * @since 8.0.48
	 *
	 * @param string $feed_name Feed slug.
	 * @param string $trigger   'manual' or 'scheduled'.
	 * @param float  $peak      Bytes the selection reached.
	 * @return void
	 */
	public static function record_run( string $feed_name, string $trigger, float $peak ): void {
		if ( '' === $feed_name || ! function_exists( 'get_option' ) || ! function_exists( 'update_option' ) ) {
			return;
		}

		try {
			$records = self::records();
			$kind    = 'scheduled' === $trigger ? 'scheduled' : 'manual';
			$runs    = isset( $records['runs'][ $feed_name ] ) && is_array( $records['runs'][ $feed_name ] ) ? $records['runs'][ $feed_name ] : array();

			$runs[ $kind ] = array(
				'time'    => time(),
				'limit'   => Memory::limit_bytes(),
				'peak'    => max( 0.0, $peak ),
				'context' => self::context(),
			);

			// Re-inserted last, so the cap below drops the feeds idle longest.
			unset( $records['runs'][ $feed_name ] );
			$records['runs'][ $feed_name ] = $runs;

			self::save( $records );
		} catch ( \Throwable $e ) {
			return; // A diagnostic record must never cost the run.
		}
	}

	/**
	 * Remember that PHP stopped a feed's run on the memory limit. Called while
	 * the process is dying. Never throws.
	 *
	 * @since 8.0.48
	 *
	 * @param string $feed_name Feed slug.
	 * @param string $step      'selection', 'batch' or 'finalize'.
	 * @param array  $error     error_get_last() of the fatal.
	 * @param bool   $retried   Whether a smaller batch was queued to continue.
	 * @return void
	 */
	public static function record_failure( string $feed_name, string $step, array $error, bool $retried ): void {
		$message = isset( $error['message'] ) ? (string) $error['message'] : '';

		if ( '' === $feed_name || ! self::is_memory_error( $message ) || ! function_exists( 'get_option' ) || ! function_exists( 'update_option' ) ) {
			return;
		}

		try {
			$records = self::records();
			$known   = isset( $records['failures'][ $feed_name ] ) && is_array( $records['failures'][ $feed_name ] ) ? $records['failures'][ $feed_name ] : null;

			// A batch that carried on must not hide a run that really stopped.
			if ( $retried && null !== $known && empty( $known['retried'] ) && self::is_recent( $known, self::FAILURE_WINDOW ) ) {
				return;
			}

			unset( $records['failures'][ $feed_name ] );
			$records['failures'][ $feed_name ] = array(
				'time'    => time(),
				'limit'   => self::limit_from_error( $message ),
				'step'    => $step,
				'where'   => self::where( $error ),
				'context' => self::context(),
				'retried' => $retried,
			);

			self::save( $records );
		} catch ( \Throwable $e ) {
			return; // No headroom left in a dying process — nothing more to do.
		}
	}

	/**
	 * Whether a PHP error message is the memory limit (or the OS refusing more
	 * memory).
	 *
	 * @since 8.0.48
	 *
	 * @param string $message PHP error message.
	 * @return bool
	 */
	public static function is_memory_error( string $message ): bool {
		return false !== strpos( $message, 'Allowed memory size of' ) || 0 === strpos( $message, 'Out of memory' );
	}

	/**
	 * The System status verdict.
	 *
	 * Error   — a run stopped on the memory limit in the last 7 days.
	 * Warning — a batch did but carried on smaller, a run's selection reached
	 *           80% of its limit, or a scheduled run had less than 256 MB.
	 * Success — otherwise (including "no run recorded yet").
	 *
	 * @since 8.0.48
	 *
	 * @return array{status:string,message:string}
	 */
	public static function report(): array {
		$records  = self::records();
		$failures = array();

		foreach ( $records['failures'] as $feed_name => $failure ) {
			if ( is_array( $failure ) && self::is_recent( $failure, self::FAILURE_WINDOW ) && self::feed_exists( (string) $feed_name ) ) {
				$failures[ (string) $feed_name ] = $failure;
			}
		}

		$stopped = array_filter(
			$failures,
			static function ( $failure ) {
				return empty( $failure['retried'] );
			}
		);

		if ( array() !== $stopped ) {
			return self::verdict( 'error', self::failure_text( $stopped ) );
		}
		if ( array() !== $failures ) {
			return self::verdict( 'warning', self::failure_text( $failures ) );
		}

		return self::run_verdict( $records['runs'] );
	}

	/**
	 * Verdict from the recorded runs alone.
	 *
	 * @since 8.0.48
	 *
	 * @param array $all Feed => trigger => run record.
	 * @return array{status:string,message:string}
	 */
	private static function run_verdict( array $all ): array {
		$worst       = null; // The run closest to its limit.
		$worst_share = -1.0;
		$lowest      = null; // The scheduled run with the lowest limit.

		foreach ( $all as $feed_name => $runs ) {
			if ( ! is_array( $runs ) || ! self::feed_exists( (string) $feed_name ) ) {
				continue;
			}
			foreach ( $runs as $kind => $run ) {
				if ( ! is_array( $run ) || ! self::is_recent( $run, self::RUN_WINDOW ) ) {
					continue;
				}
				$run['feed'] = (string) $feed_name;
				$limit       = self::number( $run, 'limit' );
				// An unlimited process (0) cannot run out of its limit.
				$share = $limit > 0 ? self::number( $run, 'peak' ) / $limit : 0.0;

				if ( $share > $worst_share ) {
					$worst       = $run;
					$worst_share = $share;
				}
				if ( 'scheduled' === $kind && $limit > 0 && ( null === $lowest || $limit < self::number( $lowest, 'limit' ) ) ) {
					$lowest = $run;
				}
			}
		}

		if ( null === $worst ) {
			return self::verdict( 'success', __( 'No feed run recorded yet', 'woo-feed' ) );
		}

		$used = sprintf(
			/* translators: 1: feed name, 2: memory used, e.g. "240 MB", 3: memory limit, e.g. "256 MB" or "no limit", 4: kind of process, e.g. "server cron". */
			__( '%1$s: %2$s of %3$s (%4$s)', 'woo-feed' ),
			$worst['feed'],
			self::megabytes( self::number( $worst, 'peak' ) ),
			self::limit_text( self::number( $worst, 'limit' ) ),
			self::context_text( $worst )
		);

		if ( $worst_share >= self::NEAR_LIMIT_SHARE ) {
			return self::verdict( 'warning', $used );
		}

		if ( null !== $lowest && self::number( $lowest, 'limit' ) < self::RECOMMENDED_BYTES ) {
			return self::verdict(
				'warning',
				sprintf(
					/* translators: 1: memory limit, e.g. "128 MB", 2: kind of process, e.g. "server cron", 3: recommended limit, e.g. "256 MB". */
					__( 'Scheduled runs have %1$s (%2$s) — %3$s recommended', 'woo-feed' ),
					self::megabytes( self::number( $lowest, 'limit' ) ),
					self::context_text( $lowest ),
					self::megabytes( (float) self::RECOMMENDED_BYTES )
				)
			);
		}

		return self::verdict(
			'success',
			sprintf(
				/* translators: %s: the run closest to its limit, e.g. "my-feed: 96 MB of 256 MB (server cron)". */
				__( 'OK — %s', 'woo-feed' ),
				$used
			)
		);
	}

	/**
	 * One line about the newest of the given failures.
	 *
	 * @since 8.0.48
	 *
	 * @param array $failures Feed => failure record (not empty).
	 * @return string
	 */
	private static function failure_text( array $failures ): string {
		uasort(
			$failures,
			static function ( $a, $b ) {
				return (int) $b['time'] <=> (int) $a['time'];
			}
		);
		$feed_name = (string) key( $failures );
		$failure   = current( $failures );
		$time      = (int) $failure['time'];
		$date      = function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d H:i', $time ) : gmdate( 'Y-m-d H:i', $time );

		$format = empty( $failure['retried'] )
			/* translators: 1: feed name, 2: date and time, 3: memory limit, e.g. "256 MB", 4: kind of process, e.g. "server cron". */
			? __( '%1$s ran out of memory on %2$s (limit %3$s, %4$s)', 'woo-feed' )
			/* translators: 1: feed name, 2: date and time, 3: memory limit, e.g. "256 MB", 4: kind of process, e.g. "server cron". */
			: __( '%1$s ran out of memory on %2$s (limit %3$s, %4$s) and continued with a smaller batch', 'woo-feed' );

		$text = sprintf(
			$format,
			$feed_name,
			$date,
			self::limit_text( self::number( $failure, 'limit' ) ),
			self::context_text( $failure )
		);

		if ( ! empty( $failure['where'] ) && is_string( $failure['where'] ) ) {
			$text .= sprintf( ' [%s]', $failure['where'] );
		}

		$more = count( $failures ) - 1;
		if ( $more > 0 ) {
			$text .= ' ' . sprintf(
				/* translators: %d: number of further feeds. */
				_n( '— and %d more feed in the last 7 days', '— and %d more feeds in the last 7 days', $more, 'woo-feed' ),
				$more
			);
		}

		return $text;
	}

	/**
	 * The stored records, always in shape.
	 *
	 * @since 8.0.48
	 *
	 * @return array{runs:array,failures:array}
	 */
	private static function records(): array {
		$stored = function_exists( 'get_option' ) ? get_option( self::OPTION, array() ) : array();
		$stored = is_array( $stored ) ? $stored : array();

		return array(
			'runs'     => isset( $stored['runs'] ) && is_array( $stored['runs'] ) ? $stored['runs'] : array(),
			'failures' => isset( $stored['failures'] ) && is_array( $stored['failures'] ) ? $stored['failures'] : array(),
		);
	}

	/**
	 * Store the records, newest MAX_FEEDS feeds of each kind.
	 *
	 * @since 8.0.48
	 *
	 * @param array $records Records.
	 * @return void
	 */
	private static function save( array $records ): void {
		update_option(
			self::OPTION,
			array(
				'runs'     => array_slice( $records['runs'], -self::MAX_FEEDS, null, true ),
				'failures' => array_slice( $records['failures'], -self::MAX_FEEDS, null, true ),
			),
			false
		);
	}

	/**
	 * Verdict array.
	 *
	 * @since 8.0.48
	 *
	 * @param string $status  'success', 'warning' or 'error'.
	 * @param string $message Row value.
	 * @return array{status:string,message:string}
	 */
	private static function verdict( string $status, string $message ): array {
		return array(
			'status'  => $status,
			'message' => $message,
		);
	}

	/**
	 * Whether a record is younger than a window.
	 *
	 * @since 8.0.48
	 *
	 * @param array $record Record with a 'time'.
	 * @param int   $window Seconds.
	 * @return bool
	 */
	private static function is_recent( array $record, int $window ): bool {
		return isset( $record['time'] ) && is_numeric( $record['time'] ) && ( time() - (int) $record['time'] ) < $window;
	}

	/**
	 * Whether the feed still exists (a deleted or renamed feed's records are
	 * not shown).
	 *
	 * @since 8.0.48
	 *
	 * @param string $feed_name Feed slug.
	 * @return bool
	 */
	private static function feed_exists( string $feed_name ): bool {
		return '' !== $feed_name && false !== get_option( 'wf_feed_' . $feed_name, false );
	}

	/**
	 * A numeric field of a record, 0 when missing.
	 *
	 * @since 8.0.48
	 *
	 * @param array  $record Record.
	 * @param string $key    Field.
	 * @return float
	 */
	private static function number( array $record, string $key ): float {
		return isset( $record[ $key ] ) && is_numeric( $record[ $key ] ) ? (float) $record[ $key ] : 0.0;
	}

	/**
	 * The limit PHP names in a memory fatal, else this process's limit.
	 *
	 * @since 8.0.48
	 *
	 * @param string $message PHP error message.
	 * @return float
	 */
	private static function limit_from_error( string $message ): float {
		if ( preg_match( '/Allowed memory size of (\d+) bytes/', $message, $match ) ) {
			return (float) $match[1];
		}

		return Memory::limit_bytes();
	}

	/**
	 * "file.php:123" of a PHP error, '' when unknown.
	 *
	 * @since 8.0.48
	 *
	 * @param array $error error_get_last() array.
	 * @return string
	 */
	private static function where( array $error ): string {
		if ( empty( $error['file'] ) || ! is_string( $error['file'] ) ) {
			return '';
		}

		$parts = explode( '/', str_replace( '\\', '/', $error['file'] ) );

		return end( $parts ) . ( empty( $error['line'] ) ? '' : ':' . (int) $error['line'] );
	}

	/**
	 * What kind of process this is.
	 *
	 * @since 8.0.48
	 *
	 * @return string 'cli', 'cron' or 'web'.
	 */
	private static function context(): string {
		if ( 'cli' === PHP_SAPI || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return 'cli';
		}

		return defined( 'DOING_CRON' ) && DOING_CRON ? 'cron' : 'web';
	}

	/**
	 * Readable kind of process of a record.
	 *
	 * @since 8.0.48
	 *
	 * @param array $record Record.
	 * @return string
	 */
	private static function context_text( array $record ): string {
		switch ( $record['context'] ?? '' ) {
			case 'cli':
				return __( 'server cron', 'woo-feed' );
			case 'cron':
				return __( 'WP-Cron', 'woo-feed' );
			default:
				return __( 'web request', 'woo-feed' );
		}
	}

	/**
	 * Readable limit.
	 *
	 * @since 8.0.48
	 *
	 * @param float $bytes Bytes, 0 for unlimited.
	 * @return string
	 */
	private static function limit_text( float $bytes ): string {
		return $bytes > 0 ? self::megabytes( $bytes ) : __( 'no limit', 'woo-feed' );
	}

	/**
	 * Bytes as whole megabytes.
	 *
	 * @since 8.0.48
	 *
	 * @param float $bytes Bytes.
	 * @return string
	 */
	private static function megabytes( float $bytes ): string {
		return (string) (int) round( $bytes / 1048576 ) . ' MB';
	}
}
