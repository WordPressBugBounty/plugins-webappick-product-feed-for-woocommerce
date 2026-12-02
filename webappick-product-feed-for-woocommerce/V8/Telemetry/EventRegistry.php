<?php
/**
 * EventRegistry — The valid event types, page slugs and event_id format for
 * admin action tracking.
 *
 * Shared by the REST endpoint (validation), the weekly reporter and the
 * developer panel, so the browser and the server always agree on what may be
 * stored.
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
 * Event registry.
 *
 * @since 8.0.42
 */
class EventRegistry {

	/**
	 * The four event types.
	 *
	 * - page_view: an admin screen was opened.
	 * - click:     a button or link was clicked.
	 * - change:    a toggle, checkbox, radio or select changed value.
	 * - input:     a text field was edited (counted once per page load).
	 *
	 * @since 8.0.42
	 * @var string[]
	 */
	const TYPES = array( 'page_view', 'click', 'change', 'input' );

	/**
	 * Page slugs an event may belong to: the React admin routes plus the few
	 * WordPress screens where CTX Feed renders its own controls.
	 *
	 * @since 8.0.42
	 * @var string[]
	 */
	const PAGES = array(
		// React admin routes (App.jsx).
		'feeds',
		'new-feed',
		'dashboard',
		'ai-assistant',
		'attributes-mapping',
		'dynamic-attributes',
		'category-mapping',
		'wp-options',
		'settings',
		'status',
		'docs',
		'license',
		'premium',
		'version',
		'plugins',
		'setup',
		// WordPress screens with CTX Feed controls (deactivation modal, dashboard widget).
		'wp-plugins',
		'wp-dashboard',
	);

	/**
	 * Allowed event_id format: lowercase letters, digits and underscores.
	 *
	 * @since 8.0.42
	 * @var string
	 */
	const ID_PATTERN = '/^[a-z0-9_]{2,100}$/';

	/**
	 * Longest event_label kept (characters).
	 *
	 * @since 8.0.46
	 * @var int
	 */
	const LABEL_MAX = 100;

	/**
	 * The one list of every event id: V8/Telemetry/event-ids.json.
	 *
	 * @since 8.0.49
	 * @var string
	 */
	const LIST_FILE = 'event-ids.json';

	/**
	 * Area names an event_id may start with (its first part).
	 *
	 * @since 8.0.49
	 * @var string[]
	 */
	const AREAS = array( 'app', 'feeds', 'new_feed', 'dashboard', 'ai_assistant', 'attributes_mapping', 'dynamic_attributes', 'category_mapping', 'wp_options', 'settings', 'status', 'docs', 'license', 'premium', 'version', 'plugins', 'setup', 'wp_plugins', 'wp_dashboard' );

	/**
	 * Shape of an event_id: {area}__{section}__{control}[__{action}]. Two
	 * underscores separate the parts, one joins the words of a part.
	 *
	 * @since 8.0.49
	 * @var string
	 */
	const SHAPE_PATTERN = '/^[a-z0-9]+(?:_[a-z0-9]+)*(?:__[a-z0-9]+(?:_[a-z0-9]+)*){2,3}$/';

	/**
	 * The list, read once per request: event_id => array( type, label ).
	 *
	 * @since 8.0.49
	 * @var array|null
	 */
	private static $ids = null;

	/**
	 * Every listed event id with its type and fixed label.
	 *
	 * Read from the list file once. A missing or unreadable file gives an
	 * empty list, so nothing is counted — never an error.
	 *
	 * @since 8.0.49
	 *
	 * @return array event_id => array( type, label ).
	 */
	public static function ids(): array {
		if ( null !== self::$ids ) {
			return self::$ids;
		}
		self::$ids = array();
		$file      = __DIR__ . '/' . self::LIST_FILE;
		if ( ! is_readable( $file ) ) {
			return self::$ids;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- Local read only: the id list shipped inside this plugin (__DIR__), never a remote URL.
		$data = json_decode( (string) file_get_contents( $file ), true );
		if ( is_array( $data ) && isset( $data['ids'] ) && is_array( $data['ids'] ) ) {
			foreach ( $data['ids'] as $event_id => $entry ) {
				if ( is_string( $event_id ) && is_array( $entry ) && isset( $entry[0], $entry[1] ) && self::is_type( $entry[0] ) && is_string( $entry[1] ) ) {
					self::$ids[ $event_id ] = array( $entry[0], $entry[1] );
				}
			}
		}

		return self::$ids;
	}

	/**
	 * Whether an event_id is in the list. Only listed ids are counted.
	 *
	 * @since 8.0.49
	 *
	 * @param mixed $event_id Candidate event_id.
	 * @return bool
	 */
	public static function is_listed( $event_id ): bool {
		return is_string( $event_id ) && isset( self::ids()[ $event_id ] );
	}

	/**
	 * The fixed label of a listed event_id ('' when it is not listed).
	 *
	 * @since 8.0.49
	 *
	 * @param mixed $event_id Event id.
	 * @return string
	 */
	public static function label_for( $event_id ): string {
		return self::is_listed( $event_id ) ? self::sanitize_label( self::ids()[ $event_id ][1] ) : '';
	}

	/**
	 * Whether a type is one of the four event types.
	 *
	 * @since 8.0.42
	 *
	 * @param mixed $type Candidate type.
	 * @return bool
	 */
	public static function is_type( $type ): bool {
		return is_string( $type ) && in_array( $type, self::TYPES, true );
	}

	/**
	 * Whether a page slug is known.
	 *
	 * @since 8.0.42
	 *
	 * @param mixed $page Candidate page slug.
	 * @return bool
	 */
	public static function is_page( $page ): bool {
		return is_string( $page ) && in_array( $page, self::PAGES, true );
	}

	/**
	 * Whether an event_id has the allowed format.
	 *
	 * @since 8.0.42
	 *
	 * @param mixed $event_id Candidate event_id.
	 * @return bool
	 */
	public static function is_event_id( $event_id ): bool {
		return is_string( $event_id ) && 1 === preg_match( self::ID_PATTERN, $event_id );
	}

	/**
	 * Clean an event_label: plain text on one line, no tags, at most
	 * LABEL_MAX characters. Labels come from the id list (label_for), never
	 * from the browser. Anything that is not a string, or has no letter
	 * left, becomes ''.
	 *
	 * @since 8.0.46
	 *
	 * @param mixed $label Candidate label.
	 * @return string
	 */
	public static function sanitize_label( $label ): string {
		if ( ! is_string( $label ) || '' === $label ) {
			return '';
		}
		$label = sanitize_text_field( wp_check_invalid_utf8( substr( $label, 0, self::LABEL_MAX * 4 ) ) );
		// Explicit encoding: mb_substr() without one follows mb_internal_encoding(), which a host or another plugin may have changed.
		$label = function_exists( 'mb_substr' ) ? mb_substr( $label, 0, self::LABEL_MAX, 'UTF-8' ) : substr( $label, 0, self::LABEL_MAX );
		$label = trim( $label );

		return 1 === preg_match( '/\p{L}/u', $label ) ? $label : '';
	}
}
