<?php
/**
 * EventsEndpoint — POST /ctxfeed/v8/events: receives the admin tracker's
 * buffered counts and adds them to the events table.
 *
 * The browser sends with navigator.sendBeacon (multipart form, nonce in the
 * body) or fetch keepalive (JSON). Either way the reply is always an empty
 * 204: the tracker never shows a result, and a bad or rate-limited batch is
 * dropped silently.
 *
 * @package    CTXFeed
 * @subpackage V8/Telemetry
 * @since      8.0.42
 */

namespace CTXFeed\V8\Telemetry;

use CTXFeed\V8\API\RestController;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin events REST endpoint.
 *
 * @since 8.0.42
 */
class EventsEndpoint extends RestController {

	/**
	 * Most items accepted in one request.
	 *
	 * @since 8.0.42
	 * @var int
	 */
	const MAX_ITEMS = 200;

	/**
	 * Highest count one item may add (30 s of clicking is far below this).
	 *
	 * @since 8.0.42
	 * @var int
	 */
	const MAX_INCREMENT = 500;

	/**
	 * Requests allowed per user per minute.
	 *
	 * @since 8.0.42
	 * @var int
	 */
	const RATE_LIMIT = 20;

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
	 * Register the route.
	 *
	 * @since 8.0.42
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/events',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'record' ),
					'permission_callback' => array( $this, 'permission_check' ),
				),
			)
		);
	}

	/**
	 * Validate the batch and add it to the table.
	 *
	 * @since 8.0.42
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response Always 204 with no body.
	 */
	public function record( \WP_REST_Request $request ): \WP_REST_Response {
		try {
			if ( $this->within_rate_limit() ) {
				$items = self::sanitize_items( $request->get_param( 'events' ) );
				if ( ! empty( $items ) ) {
					$this->store->add( $items );
				}
			}
		} catch ( \Throwable $e ) {
			// Tracking never reports an error to the browser.
			unset( $e );
		}

		return new \WP_REST_Response( null, 204 );
	}

	/**
	 * Turn the raw "events" parameter into validated, merged items.
	 *
	 * Accepts a JSON string (beacon form field) or an array (JSON body). Each
	 * entry is array( event_id, event_type, page_slug, n ). A fifth value (a
	 * label, sent by scripts cached from before 8.0.49) is accepted and
	 * ignored: the label always comes from the id list. Entries with an id
	 * that is not in the list, and other invalid entries, are dropped;
	 * duplicates are merged so one row gets one upsert value.
	 *
	 * @since 8.0.42
	 *
	 * @param mixed $raw Raw parameter.
	 * @return array[] Items as array( event_id, event_type, page_slug, n, event_label ).
	 */
	public static function sanitize_items( $raw ): array {
		if ( is_string( $raw ) ) {
			if ( strlen( $raw ) > 65536 ) {
				return array();
			}
			$raw = json_decode( $raw, true );
		}
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$merged = array();
		foreach ( array_slice( $raw, 0, self::MAX_ITEMS ) as $entry ) {
			if ( ! is_array( $entry ) || ! in_array( count( $entry ), array( 4, 5 ), true ) ) {
				continue;
			}
			$entry                              = array_values( $entry );
			list( $event_id, $type, $page, $n ) = $entry;

			// Only ids in the list are counted, and the label is the list's:
			// a fifth value sent by the browser is ignored.
			if ( ! EventRegistry::is_event_id( $event_id ) || ! EventRegistry::is_listed( $event_id ) || ! EventRegistry::is_type( $type ) || ! EventRegistry::is_page( $page ) ) {
				continue;
			}
			$label = EventRegistry::label_for( $event_id );
			if ( ! is_int( $n ) && ! ( is_string( $n ) && ctype_digit( $n ) ) ) {
				continue;
			}
			$n = (int) $n;
			if ( $n < 1 ) {
				continue;
			}

			$key = $event_id . '|' . $type . '|' . $page;
			if ( ! isset( $merged[ $key ] ) ) {
				$merged[ $key ] = array( $event_id, $type, $page, 0, '' );
			}
			$merged[ $key ][3] = min( self::MAX_INCREMENT, $merged[ $key ][3] + $n );
			if ( '' !== $label ) {
				$merged[ $key ][4] = $label;
			}
		}

		return array_values( $merged );
	}

	/**
	 * Per-user request limit in fixed one-minute windows.
	 *
	 * The window starts with the first request and ends a minute later; each
	 * later request keeps that end time, so steady use never extends the
	 * window and locks the user out.
	 *
	 * @since 8.0.42
	 *
	 * @return bool True when this request may be recorded.
	 */
	private function within_rate_limit(): bool {
		$key    = 'ctxfeed_events_rl_' . get_current_user_id();
		$now    = time();
		$stored = get_transient( $key );

		$start = ( is_array( $stored ) && isset( $stored['start'] ) ) ? (int) $stored['start'] : 0;
		$used  = ( is_array( $stored ) && isset( $stored['n'] ) ) ? (int) $stored['n'] : 0;

		if ( $start <= 0 || $now - $start >= MINUTE_IN_SECONDS ) {
			$start = $now;
			$used  = 0;
		}
		if ( $used >= self::RATE_LIMIT ) {
			return false;
		}

		set_transient(
			$key,
			array(
				'start' => $start,
				'n'     => $used + 1,
			),
			max( 1, MINUTE_IN_SECONDS - ( $now - $start ) )
		);

		return true;
	}
}
