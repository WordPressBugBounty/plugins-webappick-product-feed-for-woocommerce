<?php
/**
 * EventReporter — Adds the event totals to the existing weekly Insights
 * report (WebAppick AppServices SDK).
 *
 * Insights only builds its payload when the merchant opted in to tracking,
 * never on localhost and never during AJAX, so this adds no new outbound
 * request and sends nothing without consent.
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
 * Weekly report contribution.
 *
 * Each report carries only what is new: once WebAppick has received a report
 * (HTTP 2xx), exactly the counts it carried are taken off the table, so the
 * next report never repeats them. To know the result, the track request that
 * carries ctx_events waits for its reply (at most SEND_TIMEOUT seconds). A
 * failed or unanswered send clears nothing, and the next report carries the
 * same counts plus the new ones.
 *
 * @since 8.0.42
 */
class EventReporter {

	/**
	 * Longest wait for the weekly send's reply, in seconds (the SDK default is 45).
	 *
	 * @since 8.0.46
	 * @var int
	 */
	const SEND_TIMEOUT = 15;

	/**
	 * Rows put in this request's report (from EventStore::all()), or null
	 * when this request's report carries no ctx_events.
	 *
	 * @since 8.0.46
	 * @var array[]|null
	 */
	private $sent = null;

	/**
	 * Whether the track request carrying ctx_events is in flight.
	 *
	 * @since 8.0.46
	 * @var bool
	 */
	private $waiting = false;

	/**
	 * Storage.
	 *
	 * @since 8.0.42
	 * @var EventStore
	 */
	private $store;

	/**
	 * Constructor.
	 *
	 * @since 8.0.42
	 *
	 * @param EventStore $store Storage.
	 */
	public function __construct( EventStore $store ) {
		$this->store = $store;
	}

	/**
	 * The SDK hook prefix: the plugin folder name, exactly as the AppServices
	 * Client derives it, so a renamed folder still matches.
	 *
	 * @since 8.0.42
	 *
	 * @return string
	 */
	public static function sdk_slug(): string {
		if ( ! defined( 'WOO_FEED_FREE_FILE' ) ) {
			return 'webappick-product-feed-for-woocommerce';
		}

		// The same rule as the SDK (AppServices\Client::set_basename_and_slug):
		// the first part of the plugin basename. Using the whole folder path
		// instead would miss the SDK's hooks whenever the plugin is loaded
		// from outside the plugins folder (a symlinked or test install).
		$parts = explode( '/', plugin_basename( WOO_FEED_FREE_FILE ) );
		$slug  = (string) $parts[0];

		return '' === $slug ? 'webappick-product-feed-for-woocommerce' : $slug;
	}

	/**
	 * Hook into the Insights payload and its "what we collect" list.
	 *
	 * @since 8.0.42
	 *
	 * @return void
	 */
	public function register(): void {
		$slug = self::sdk_slug();

		add_filter( $slug . '_tracker_data', array( $this, 'add_to_report' ), 20 );
		add_filter( $slug . '_what_tracked', array( $this, 'describe' ), 20 );
		add_action( $slug . '_before_request_track', array( $this, 'before_send' ), 10, 0 );
		add_action( $slug . '_after_request_track', array( $this, 'after_send' ), 10, 1 );
	}

	/**
	 * Before the weekly track request: when it carries ctx_events, make it
	 * wait for the reply (so success is known), with a shorter timeout.
	 *
	 * @since 8.0.46
	 *
	 * @return void
	 */
	public function before_send(): void {
		if ( empty( $this->sent ) ) {
			return;
		}
		$this->waiting = true;
		add_filter( self::sdk_slug() . '_request_blocking_mode', '__return_true', 99 );
		// phpcs:ignore WordPressVIPMinimum.Hooks.RestrictedHooks.http_request_args -- limit_timeout() only ever LOWERS the timeout (45s to SEND_TIMEOUT), only for the one weekly usage report that carries counts, and that report is sent from WP-Cron: no page load waits for it.
		add_filter( 'http_request_args', array( $this, 'limit_timeout' ), 99 );
	}

	/**
	 * Cap the timeout of the request in flight (only while waiting).
	 *
	 * @since 8.0.46
	 *
	 * @param mixed $args HTTP request arguments.
	 * @return mixed
	 */
	public function limit_timeout( $args ) {
		if ( $this->waiting && is_array( $args ) ) {
			$args['timeout'] = min( (int) ( $args['timeout'] ?? self::SEND_TIMEOUT ), self::SEND_TIMEOUT );
		}

		return $args;
	}

	/**
	 * After the weekly track request: on HTTP 2xx, take the counts that were
	 * sent off the table. Anything else (WP_Error, timeout, 4xx/5xx) keeps them.
	 *
	 * @since 8.0.46
	 *
	 * @param mixed $response wp_remote_post() result.
	 * @return void
	 */
	public function after_send( $response ): void {
		$sent          = $this->sent;
		$this->sent    = null;
		$this->waiting = false;
		remove_filter( self::sdk_slug() . '_request_blocking_mode', '__return_true', 99 );
		remove_filter( 'http_request_args', array( $this, 'limit_timeout' ), 99 );

		try {
			if ( empty( $sent ) || is_wp_error( $response ) ) {
				return;
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code < 200 || $code > 299 ) {
				return;
			}
			if ( $this->store->subtract( $sent ) ) {
				update_option(
					EventStore::CLEARED_OPTION,
					array(
						'at'    => time(),
						'rows'  => count( $sent ),
						'count' => array_sum( array_map( 'intval', array_column( $sent, 'count' ) ) ),
					),
					false
				);
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Add "ctx_events" to the weekly payload.
	 *
	 * @since 8.0.42
	 *
	 * @param mixed $data Insights payload.
	 * @return mixed
	 */
	public function add_to_report( $data ) {
		try {
			if ( ! is_array( $data ) || ! TelemetryServiceProvider::enabled() ) {
				return $data;
			}

			$rows    = $this->store->all();
			$payload = $this->payload( $rows );
			if ( null !== $payload ) {
				$data['ctx_events'] = wp_json_encode( $payload );
				$this->sent         = $rows; // Taken off the table once the send succeeds.
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}

		return $data;
	}

	/**
	 * The "ctx_events" payload, or null when nothing has been counted.
	 *
	 * Counts are what was used since the last successful send (sent counts
	 * are cleared once WebAppick has received them), so the receiving side
	 * adds the weeks up. After a failed send the next report carries the same
	 * counts plus the new ones.
	 *
	 * "events" holds one entry per table row:
	 * [ event_id, event_label, event_type, page_slug, count ], the table's
	 * column order.
	 *
	 * @since 8.0.42
	 *
	 * @param array[]|null $rows Rows from EventStore::all() (read when null).
	 * @return array|null
	 */
	public function payload( ?array $rows = null ): ?array {
		$rows = null === $rows ? $this->store->all() : $rows;
		if ( empty( $rows ) ) {
			return null;
		}

		return array(
			'events' => array_map(
				static function ( $row ) {
					return array( $row['event_id'], $row['event_label'], $row['event_type'], $row['page_slug'], $row['count'] );
				},
				$rows
			),
		);
	}

	/**
	 * Add one line to the opt-in "what we collect" list.
	 *
	 * @since 8.0.42
	 *
	 * @param mixed $lines Existing lines.
	 * @return array
	 */
	public function describe( $lines ) {
		$lines   = is_array( $lines ) ? $lines : array();
		$lines[] = esc_html__( 'Counts of which CTX Feed admin buttons, fields and pages are used (numbers only, never anything you type or choose).', 'woo-feed' );

		return $lines;
	}
}
