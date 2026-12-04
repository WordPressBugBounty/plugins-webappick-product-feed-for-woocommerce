<?php
/**
 * FeedEndpoint — REST API for feed CRUD, generation, and status.
 *
 * Reads feeds from the V5 wp_options storage (wf_feed_*) so that
 * the V8 Manage Feed UI can display and manage existing feeds.
 *
 * @package    CTXFeed
 * @subpackage V8/API
 * @since      8.0.0
 * @implements API-FRD-2.1, API-FRD-2.2
 */

namespace CTXFeed\V8\API;

use CTXFeed\V8\Common\DropdownRegistry;
use CTXFeed\V8\Channel\TemplateInfo;
use CTXFeed\V8\Core\Container;
use CTXFeed\V8\Feed\Custom2CodeApproval;
use CTXFeed\V8\Feed\FeedLookup;
use CTXFeed\V8\Feed\FeedValidator;
use CTXFeed\V8\Feed\FeedScheduler;
use CTXFeed\V8\Status\UpdateWaitNotice;
use CTXFeed\V8\Utility\Ascii;
use CTXFeed\V8\Utility\Sanitizer;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Feed REST endpoint.
 *
 * @since 8.0.0
 */
class FeedEndpoint extends RestController {

	/**
	 * Longest feed slug. Per-feed transients add up to 44 characters
	 * (`_transient_timeout_ctxfeed_product_snapshot_`) and WordPress caps
	 * transient names at 172 — a longer slug silently lost its progress and
	 * snapshot state (CBT-720). 100 leaves room for a `-N` uniqueness suffix.
	 *
	 * @since 8.0.32
	 * @var int
	 */
	const MAX_SLUG_LENGTH = 100;

	/**
	 * Feedrules keys that hold one value per attribute-mapping row
	 * (parallel arrays zipped by row key).
	 *
	 * @since 8.0.46
	 * @var string[]
	 */
	const MAPPING_ROW_KEYS = array( 'mattributes', 'prefix', 'type', 'attributes', 'default', 'suffix', 'output_type', 'limit' );

	/**
	 * Cut a slug base so it plus a `-N` suffix stays within MAX_SLUG_LENGTH.
	 *
	 * @since 8.0.32
	 *
	 * @param string $slug Slug base.
	 * @return string
	 */
	public static function cap_slug( string $slug ): string {
		$max = self::MAX_SLUG_LENGTH - 6;
		if ( strlen( $slug ) <= $max ) {
			return $slug;
		}

		return rtrim( substr( $slug, 0, $max ), '-_.' );
	}

	/**
	 * The option slug for a feed NAME — one recipe for create, named
	 * duplicate and import (CBT-812).
	 *
	 * `sanitize_title()` alone keeps the `%HH` octets of a non-Latin name
	 * (`Фид Google` → `%d1%84%d0%b8%d0%b4-google`), while the feed FILE name
	 * goes through `sanitize_file_name()`, which drops `%`. Duplicate and
	 * import used the bare sanitize_title() form, so a duplicate of
	 * `Фид Google` got the slug `%d1%84…-google` but wrote the original's
	 * file `d184d0b8d0b4-google.xml` — two feeds, one file. Every path now
	 * derives the slug the way create always did.
	 *
	 * @since 8.0.39
	 *
	 * @param string $name Feed display name.
	 * @return string Slug base (uniqueness is the caller's loop).
	 */
	public static function slug_from_name( string $name ): string {
		return self::cap_slug( sanitize_file_name( sanitize_title( $name, '', 'save' ) ) );
	}

	/**
	 * Whether a feed slug is taken: its `wf_feed_` option exists OR a feed
	 * file already sits at its path (CBT-812, V5 `generate_unique_feed_file_name`
	 * parity — V5 also ran `wp_unique_filename()` over the feed directory).
	 *
	 * The file check keeps a new feed from writing over a file another feed
	 * owns: a feed made by an older duplicate/import carries a `%HH` slug
	 * whose file name is the sanitized form a new slug may now produce. Such
	 * a feed reserves its file name even before it has a file (never
	 * generated, or the file removed) — {@see percent_slug_owns_file_name()}.
	 *
	 * Save time only (create, duplicate, import) — never during generation.
	 *
	 * @since 8.0.39
	 *
	 * @param string $slug      Candidate slug.
	 * @param string $extension Feed type (file extension).
	 * @param string $provider  Channel provider (the nested directory).
	 * @return bool
	 */
	public static function feed_slug_taken( string $slug, string $extension, string $provider ): bool {
		if ( false !== get_option( 'wf_feed_' . $slug ) ) {
			return true;
		}

		if ( '' === $slug ) {
			return false;
		}

		if ( '' !== $extension ) {
			$fs = new \CTXFeed\V8\Utility\Filesystem();
			if ( file_exists( $fs->get_feed_path( $slug, $extension, $provider ) ) ) {
				return true;
			}
		}

		return self::percent_slug_owns_file_name( $slug );
	}

	/**
	 * Whether a feed with a legacy `%HH` slug already owns the FILE name this
	 * slug would write (CBT-812).
	 *
	 * A feed made by an older named duplicate or import kept the bare
	 * sanitize_title() slug (`%d1%84%d0%b8%d0%b4-google`); its file name
	 * drops the `%` (`d184d0b8d0b4-google.xml`) — the name a new feed called
	 * `Фид Google` now gets. Before that feed has generated, neither its
	 * option nor a file shows the clash. Only `wf_feed_` names containing a
	 * `%` are read (one indexed LIKE on option_name; almost always zero
	 * rows), and the comparison is conservative: any provider or format
	 * counts, so at worst a new feed takes a `-N` suffix it did not need.
	 *
	 * @since 8.0.39
	 *
	 * @param string $slug Candidate slug.
	 * @return bool
	 */
	private static function percent_slug_owns_file_name( string $slug ): bool {
		global $wpdb;

		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! isset( $wpdb->options ) || ! method_exists( $wpdb, 'get_col' ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Feed configs live in wp_options under wf_feed_ (shared with V5, no migration); save-time uniqueness check only, never cached so a just-saved feed counts.
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( 'wf_feed_' ) . '%' . $wpdb->esc_like( '%' ) . '%'
			)
		);

		if ( empty( $names ) || ! is_array( $names ) ) {
			return false;
		}

		$file_name = sanitize_file_name( $slug );
		foreach ( $names as $name ) {
			$other = substr( (string) $name, strlen( 'wf_feed_' ) );
			if ( $other !== $slug && sanitize_file_name( $other ) === $file_name ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Register feed routes.
	 *
	 * @since 8.0.0
	 * @implements API-FRD-2.1, API-FRD-2.2
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/feeds',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_feeds' ),
					'permission_callback' => array( $this, 'permission_check' ),
					'args'                => array(),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_feed' ),
					'permission_callback' => array( $this, 'permission_check' ),
					// Top-level body sections declared; the DEEP form shape is
					// validated by the handler chain (FeedValidator + the
					// CBT-583/584/585 named 400s) — that chain IS the server
					// truth, so it is not duplicated here (CBT-588).
					'args'                => $this->feed_body_args( true ),
				),
				'schema' => array( $this, 'get_feed_response_schema' ),
			)
		);

		// Import feed from .wpf file.
		register_rest_route(
			$this->namespace,
			'/feeds/import',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'import_feed' ),
				'permission_callback' => array( $this, 'permission_check' ),
			) 
		);

		// Bulk actions (delete, duplicate, auto_update_on/off).
		register_rest_route(
			$this->namespace,
			'/feeds/bulk',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'bulk_action' ),
					'permission_callback' => array( $this, 'permission_check' ),
					// The enum closes a silent hole: the action switch has no
					// default case, so an unknown action did NOTHING per feed
					// and still answered success (CBT-588).
					'args'                => array(
						'action' => array(
							'required'          => true,
							'type'              => 'string',
							'enum'              => array( 'delete', 'duplicate', 'auto_update_on', 'auto_update_off' ),
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'ids'    => array(
							'required'          => true,
							'type'              => 'array',
							'validate_callback' => 'rest_validate_request_arg',
							'description'       => __( 'Feed ids/slugs the action applies to.', 'woo-feed' ),
						),
						'names'  => array(
							// { feedId: name } — keyed by slug since CBT-805, which
							// is a JSON object (a numeric-keyed one passed as "array").
							'type'        => 'object',
							'description' => __( 'Optional display names keyed by feed id/slug (duplicate uses them for the copies).', 'woo-feed' ),
						),
					),
				),
			)
		);

		// Feed templates / channel list — registered BEFORE {id} route
		// to avoid WordPress matching "templates" as a feed ID.
		register_rest_route(
			$this->namespace,
			'/feeds/templates',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_templates' ),
				'permission_callback' => array( $this, 'permission_check' ),
			) 
		);

		// Template info (supported file types, docs, video) for a given template.
		register_rest_route(
			$this->namespace,
			'/feeds/template-info',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_template_info' ),
				'permission_callback' => array( $this, 'permission_check' ),
				'args'                => array(
					'template' => array(
						'required'          => true,
						'type'              => 'string',
						'validate_callback' => array( $this, 'validate_non_blank_string' ),
						'sanitize_callback' => 'sanitize_text_field',
						'description'       => __( 'Template/merchant key (e.g., google, facebook).', 'woo-feed' ),
					),
				),
			) 
		);

		register_rest_route(
			$this->namespace,
			'/feeds/(?P<id>[a-zA-Z0-9_-]+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_feed' ),
					'permission_callback' => array( $this, 'permission_check' ),
					'args'                => array(),
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_feed' ),
					'permission_callback' => array( $this, 'permission_check' ),
					// makeFeedForm optional: the light mode toggles auto_update
					// without a form body (CBT-588).
					'args'                => $this->feed_body_args( false ),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_feed' ),
					'permission_callback' => array( $this, 'permission_check' ),
					'args'                => array(),
				),
				'schema' => array( $this, 'get_feed_response_schema' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/feeds/(?P<id>[a-zA-Z0-9_-]+)/generate',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'generate_feed' ),
				'permission_callback' => array( $this, 'permission_check' ),
			) 
		);

		// Per-product feed debugger — walks one product through the feed's
		// real pipeline stage by stage (query, filters, resolve, transform,
		// mapping) and reports each verdict. Backs ctxfeed/debug-feed-product.
		register_rest_route(
			$this->namespace,
			'/feeds/(?P<id>[a-zA-Z0-9_-]+)/debug-product',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'debug_feed_product' ),
				'permission_callback' => array( $this, 'permission_check' ),
				'args'                => array(
					'product_id' => array(
						'required'          => true,
						'type'              => 'integer',
						'minimum'           => 1,
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/feeds/(?P<id>[a-zA-Z0-9_-]+)/duplicate',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'duplicate_feed' ),
				'permission_callback' => array( $this, 'permission_check' ),
			) 
		);

		// Give a feed that shares its file with another feed its own slug and
		// file (CBT-835) — the admin notice's confirmed action.
		register_rest_route(
			$this->namespace,
			'/feeds/(?P<id>[a-zA-Z0-9_-]+)/split-file',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'split_shared_file' ),
				'permission_callback' => array( $this, 'permission_check' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/feeds/(?P<id>[a-zA-Z0-9_-]+)/export',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'export_feed_config' ),
				'permission_callback' => array( $this, 'permission_check' ),
			) 
		);

		register_rest_route(
			$this->namespace,
			'/feeds/(?P<id>[a-zA-Z0-9_-]+)/log',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'download_feed_log' ),
				'permission_callback' => array( $this, 'permission_check' ),
			) 
		);

		register_rest_route(
			$this->namespace,
			'/feeds/(?P<id>[a-zA-Z0-9_-]+)/report',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_feed_report' ),
				'permission_callback' => array( $this, 'permission_check' ),
			) 
		);

		register_rest_route(
			$this->namespace,
			'/feeds/(?P<id>[a-zA-Z0-9_-]+)/report/download',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'download_feed_report' ),
				'permission_callback' => array( $this, 'permission_check' ),
			) 
		);

		register_rest_route(
			$this->namespace,
			'/feeds/(?P<id>[a-zA-Z0-9_-]+)/status',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_feed_status' ),
					'permission_callback' => array( $this, 'permission_check' ),
					'args'                => array(),
				),
				'schema' => array( $this, 'get_feed_status_response_schema' ),
			)
		);

		// Browser-driven batch runner — drives a generating feed's pending
		// Action Scheduler batches when WP-Cron/AS isn't running (disabled cron
		// or a firewall/CDN blocking the loopback). @since 8.0.2.
		register_rest_route(
			$this->namespace,
			'/feeds/(?P<id>[a-zA-Z0-9_-]+)/run',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'run_feed_batches' ),
				'permission_callback' => array( $this, 'permission_check' ),
			)
		);
	}

	/**
	 * Declared top-level body sections for feed create/update (CBT-588).
	 *
	 * Sections beyond makeFeedForm stay type-loose on purpose: the handler
	 * chain normalizes several legacy shapes per section (V5 parity), and
	 * the deep validation with named 400s lives there — declaring hard types
	 * here would reject shapes the engine deliberately accepts.
	 *
	 * @since 8.0.22
	 *
	 * @param bool $form_required Whether makeFeedForm is required (create).
	 * @return array
	 */
	private function feed_body_args( bool $form_required ): array {
		$args = array(
			'makeFeedForm'       => array(
				'type'        => 'object',
				'description' => __( 'The feed form. template, fileName and fileType are required inside; the server names anything missing or invalid.', 'woo-feed' ),
			),
			'feedRules'          => array(
				'description' => __( 'Attribute rows (mattribute, type, attribute/pattern, prefix, suffix, output_type, limit).', 'woo-feed' ),
			),
			'filterOptions'      => array( 'description' => __( 'Stock/visibility/empty-value filter toggles.', 'woo-feed' ) ),
			'postStatus'         => array( 'description' => __( 'Included post statuses.', 'woo-feed' ) ),
			'categories'         => array( 'description' => __( 'Category include/exclude list.', 'woo-feed' ) ),
			'productIds'         => array( 'description' => __( 'Product include/exclude list.', 'woo-feed' ) ),
			'filterMode'         => array( 'description' => __( 'include/exclude mode per list filter.', 'woo-feed' ) ),
			'numberFormat'       => array( 'description' => __( 'decimals, decimal_separator, thousand_separator.', 'woo-feed' ) ),
			'campaignParameters' => array( 'description' => __( 'UTM parameters.', 'woo-feed' ) ),
			'stringReplace'      => array(
				'description' => __( 'String Replace rows: {subject, search, replace, mode} with mode one of "", "literal", "regex" — unknown keys or an invalid mode 400 with the row named.', 'woo-feed' ),
			),
			'shippingCountry'    => array( 'description' => __( "'feed', 'all', or a country code.", 'woo-feed' ) ),
			'taxCountry'         => array( 'description' => __( "'feed' or a country code.", 'woo-feed' ) ),
			'compositePrice'     => array( 'description' => __( "Composite product price (Pro): 'parent_product_price' (base price) or 'all_product_price' (base + components). Other values clear the setting.", 'woo-feed' ) ),
			'ftp'                => array( 'description' => __( 'FTP/SFTP upload settings.', 'woo-feed' ) ),
			'advancedFilter'     => array( 'description' => __( 'Advanced filter rows and _filter_groups.', 'woo-feed' ) ),
			'autoGenerate'       => array(
				'description' => __( 'Boolean-ish; false saves without scheduling generation. Default true — an invalid feed then saves with "generation skipped" warnings and records status invalid with reasons.', 'woo-feed' ),
			),
		);

		if ( $form_required ) {
			$args['makeFeedForm']['required']          = true;
			$args['makeFeedForm']['validate_callback'] = 'rest_validate_request_arg';
		} else {
			$args['auto_update'] = array(
				'description' => __( 'Light mode: toggle auto update without sending the form.', 'woo-feed' ),
			);
		}

		return $args;
	}

	/**
	 * Response schema for the feed CRUD routes (CBT-588).
	 *
	 * @since 8.0.22
	 *
	 * @return array
	 */
	public function get_feed_response_schema(): array {
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'ctxfeed-feeds',
			'type'       => 'object',
			'properties' => array(
				'success' => array( 'type' => 'boolean' ),
				'data'    => array(
					'type'        => 'object',
					'description' => __( 'Create/update responses carry warnings[] (user-facing strings, e.g. "Saved, but automatic generation was skipped …") alongside the saved feed.', 'woo-feed' ),
					'properties'  => array(
						'warnings' => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
					),
				),
			),
		);
	}

	/**
	 * Response schema for GET /feeds/{id}/status (CBT-588).
	 *
	 * @since 8.0.22
	 *
	 * @return array
	 */
	public function get_feed_status_response_schema(): array {
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'ctxfeed-feed-status',
			'type'       => 'object',
			'properties' => array(
				'success' => array( 'type' => 'boolean' ),
				'data'    => array(
					'type'       => 'object',
					'properties' => array(
						'status'   => array(
							'type'        => 'string',
							'description' => __( "Includes 'invalid' — the feed cannot generate; invalid_reasons says why (CBT-583).", 'woo-feed' ),
						),
						'progress' => array(
							'type'       => 'object',
							'properties' => array(
								'invalid_reasons' => array(
									'type'  => 'array',
									'items' => array( 'type' => 'string' ),
								),
							),
						),
					),
				),
			),
		);
	}

	// =====================================================================
	// Feed CRUD.
	// =====================================================================

	/**
	 * List all feeds.
	 *
	 * Reads from wp_options where option_name LIKE 'wf_feed_%'.
	 * Returns a normalized array the React UI expects.
	 *
	 * @since 8.0.0
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response
	 */
	public function get_feeds( \WP_REST_Request $request ): \WP_REST_Response {
		global $wpdb;

		$channel_filter = $request->get_param( 'channel' );

		// Opportunistic self-heal (CBT-569, hourly-throttled): re-register
		// any enabled feed whose recurring action silently disappeared, so
		// simply OPENING Manage Feeds repairs a stalled schedule — and the
		// next_run values below then reflect live Action Scheduler truth.
		$scheduler = null;
		$container = \CTXFeed\V8\Core\Container::get_instance();
		if ( $container->has( 'feed.scheduler' ) ) {
			$scheduler = $container->resolve( 'feed.scheduler' );
			$scheduler->heal_recurring_schedules();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Feed configs live in wp_options under the wf_feed_ prefix (shared with V5 — no migration). get_option() cannot enumerate by prefix and these rows are deliberately non-autoloaded, so a direct prepared query is the only way to list them. Admin REST route only; never on the feed-generation path.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_id, option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id DESC",
				$wpdb->esc_like( 'wf_feed_' ) . '%'
			),
			ARRAY_A
		);

		$feeds    = array();
		$channels = array();

		foreach ( $rows as $row ) {
			$config = maybe_unserialize( maybe_unserialize( $row['option_value'] ) );

			if ( ! is_array( $config ) || ! isset( $config['feedrules'] ) ) {
				continue;
			}

			$rules       = $config['feedrules'];
			$provider    = isset( $rules['provider'] ) ? $rules['provider'] : '';
			$option_name = $row['option_name'];
			$feed_name   = str_replace( 'wf_feed_', '', $option_name );

			// Collect unique channels for the filter dropdown (before filtering).
			if ( ! empty( $provider ) && ! isset( $channels[ $provider ] ) ) {
				$channels[ $provider ] = Ascii::ucwords( str_replace( '_', ' ', $provider ) );
			}

			// Apply channel filter if provided.
			if ( $channel_filter && strtolower( $provider ) !== strtolower( $channel_filter ) ) {
				continue;
			}

			// Next auto-run instant from Action Scheduler itself — null for
			// auto-off feeds, and (post-heal above) null for an enabled feed
			// only when re-registration genuinely failed, which the UI
			// surfaces instead of showing the configured interval as if it
			// were live (CBT-569).
			$next_run = null;
			if ( $scheduler && $this->is_auto_update_on( $config ) ) {
				$next_ts  = $scheduler->next_scheduled_run( $feed_name );
				$next_run = ( null === $next_ts ) ? null : gmdate( 'c', $next_ts );
			}

			$feeds[] = array(
				// The slug, not the option_id: ids are not unique on a
				// wp_options table that lost AUTO_INCREMENT (CBT-805).
				'id'               => FeedLookup::ref( $option_name, $row['option_id'] ),
				'option_id'        => (int) $row['option_id'],
				'option_name'      => $option_name,
				'feed_name'        => isset( $rules['filename'] ) ? $rules['filename'] : $feed_name,
				'slug'             => $feed_name,
				'channel'          => Ascii::ucwords( str_replace( '_', ' ', $provider ) ),
				'provider'         => $provider,
				'logo'             => TemplateInfo::logo_url( $provider ),
				'file_type'        => isset( $rules['feedType'] ) ? strtoupper( $rules['feedType'] ) : 'XML',
				'feed_url'         => isset( $config['url'] ) ? $config['url'] : '',
				'auto_update'      => $this->is_auto_update_on( $config ),
				'interval'         => $this->display_interval( $config ),
				// Language-independent schedule (seconds; 0 = not scheduled)
				// for the Manage Feeds status filter — the label is translated
				// and Pro's minute intervals read "Every N Minutes" (CBT-726).
				'interval_seconds' => $this->interval_seconds( $config ),
				'last_update'      => $this->to_iso8601_utc( isset( $config['last_updated'] ) ? (string) $config['last_updated'] : '' ),
				// A run started elsewhere (cron, another tab, another admin):
				// the list picks it up and shows the live console for it.
				'generating'       => $this->is_generating( $feed_name ),
				'next_run'         => $next_run,
			);
		}

		return new \WP_REST_Response(
			array(
				'success'  => true,
				'data'     => $feeds,
				'channels' => $channels,
			),
			200 
		);
	}

	/**
	 * Normalise a stored site-local 'Y-m-d H:i:s' timestamp into an
	 * unambiguous UTC ISO-8601 instant (e.g. '2026-08-21T06:00:00+00:00').
	 *
	 * The feed's `last_updated` is written with current_time() (WP site-local
	 * wall clock, NO timezone marker) and the shared wf_feed_* option is left
	 * that way for V5 parity. But a bare local string handed to the browser is
	 * parsed by `new Date()` as the VIEWER's local time, so the Manage Feeds
	 * "Last Generated" relative label was wrong by the (browser − site) offset
	 * — e.g. "6 Hours Ago" the instant a feed finished, for a UTC site viewed
	 * from UTC+6 (BUG-0057). Emitting an explicit-offset ISO instant makes
	 * `new Date()` / `Date.parse()` resolve the same moment on every client,
	 * regardless of the viewer's timezone.
	 *
	 * @since 8.0.0
	 *
	 * @param string $local Stored site-local datetime, or '' when never generated.
	 * @return string ISO-8601 UTC string with offset, or '' when empty/unparseable.
	 */
	private function to_iso8601_utc( string $local ): string {
		if ( '' === $local || false === strtotime( $local ) ) {
			return '';
		}

		// get_gmt_from_date() reads $local in the site timezone and returns the
		// GMT equivalent; the 'c' format yields ISO-8601 with a +00:00 offset.
		return get_gmt_from_date( $local, 'c' );
	}

	/**
	 * Whether a feed's generation run is still moving (see
	 * FeedScheduler::is_run_in_progress()).
	 *
	 * @since 8.0.10
	 *
	 * @param string $feed_name Feed slug.
	 * @return bool
	 */
	private function is_generating( string $feed_name ): bool {
		if ( ! class_exists( '\\CTXFeed\\V8\\Feed\\FeedScheduler' ) ) {
			return false;
		}
		$manager = new \CTXFeed\V8\Feed\FeedManager();

		return \CTXFeed\V8\Feed\FeedScheduler::is_run_in_progress( $manager->get_progress( $feed_name ) );
	}

	/**
	 * Re-key the attribute-mapping parallel arrays to 0..n-1, keeping row order.
	 *
	 * Feeds saved by 7.x (a row deleted in its editor) can store row keys
	 * with a gap, e.g. `0–10, 12–19`. The engine walks rows by key and is
	 * unaffected, but PHP JSON-encodes a gapped array as an OBJECT, so a
	 * client reading `mattributes` as an array saw no rows and the editor
	 * showed "No attributes yet" (CBT-874). Every column is re-keyed by the
	 * SAME `mattributes` key list so each row's prefix, suffix, output type
	 * and command stay with it; values stored for keys with no
	 * `mattributes` row are dropped (they never render). Response-only:
	 * the stored option is not rewritten here — the next save writes dense
	 * arrays anyway (build_feedrules_from_form).
	 *
	 * @since 8.0.46
	 *
	 * @param array $rules Feedrules.
	 * @return array Feedrules with dense mapping arrays.
	 */
	public static function dense_mapping_rows( array $rules ): array {
		if ( ! isset( $rules['mattributes'] ) || ! is_array( $rules['mattributes'] ) || empty( $rules['mattributes'] ) ) {
			return $rules;
		}

		$keys = array_keys( $rules['mattributes'] );
		if ( range( 0, count( $keys ) - 1 ) === $keys ) {
			return $rules;
		}

		foreach ( self::MAPPING_ROW_KEYS as $column ) {
			if ( ! isset( $rules[ $column ] ) || ! is_array( $rules[ $column ] ) ) {
				continue;
			}

			$dense = array();
			foreach ( $keys as $key ) {
				if ( array_key_exists( $key, $rules[ $column ] ) ) {
					$dense[] = $rules[ $column ][ $key ];
				} elseif ( 'type' === $column ) {
					$dense[] = 'attribute';
				} elseif ( 'output_type' === $column ) {
					$dense[] = array( '1' );
				} else {
					$dense[] = '';
				}
			}
			$rules[ $column ] = $dense;
		}

		return $rules;
	}

	/**
	 * Get a single feed by option_id or slug.
	 *
	 * @since 8.0.0
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response
	 */
	public function get_feed( \WP_REST_Request $request ): \WP_REST_Response {
		$id = $request->get_param( 'id' );

		$config = $this->find_feed( $id );

		if ( ! $config ) {
			return $this->error( __( 'Feed not found.', 'woo-feed' ), 404 );
		}

		// Feeds saved on 8.0.16–8.0.23 carry entity-encoded Text values
		// (CBT-607); hand the editor the characters the customer typed so
		// the field reads correctly and the next save stores it clean.
		if ( isset( $config['feedrules']['default'] ) && is_array( $config['feedrules']['default'] ) ) {
			$config['feedrules']['default'] = array_map( array( Sanitizer::class, 'restore_text' ), $config['feedrules']['default'] );
		}

		// A 7.x feed can keep a gap in its row keys (CBT-874); hand every
		// REST reader (editor, MCP agents) one dense list per column.
		if ( isset( $config['feedrules'] ) && is_array( $config['feedrules'] ) ) {
			$config['feedrules'] = self::dense_mapping_rows( $config['feedrules'] );
		}

		return $this->success( $config );
	}

	/**
	 * Create a new feed.
	 *
	 * Accepts the Make Feed form data from the React UI, converts
	 * row-based feedRules to parallel arrays, and persists to
	 * wp_options in the V5-compatible format (wf_config{slug} + wf_feed_{slug}).
	 *
	 * Request body:
	 *   - makeFeedForm  {object} Country, template, fileName, fileType, etc.
	 *   - feedRules     {array}  Row objects with mattribute, attribute, etc.
	 *   - filter        {object} Optional filter settings.
	 *
	 * @since 8.0.0
	 * @implements API-FRD-2.1
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response
	 */
	public function create_feed( \WP_REST_Request $request ): \WP_REST_Response {
		$form                = $request->get_param( 'makeFeedForm' );
		$rules               = $request->get_param( 'feedRules' );
		$filter_options      = $request->get_param( 'filterOptions' );
		$post_status         = $request->get_param( 'postStatus' );
		$categories          = $request->get_param( 'categories' );
		$product_ids         = $request->get_param( 'productIds' );
		$filter_mode         = $request->get_param( 'filterMode' );
		$number_format       = $request->get_param( 'numberFormat' );
		$campaign_parameters = $request->get_param( 'campaignParameters' );
		$string_replace      = $request->get_param( 'stringReplace' );
		$shipping_country    = $request->get_param( 'shippingCountry' );
		$tax_country         = $request->get_param( 'taxCountry' );
		$composite_price     = $request->get_param( 'compositePrice' );
		$ftp                 = $request->get_param( 'ftp' );
		$advanced_filter     = $request->get_param( 'advancedFilter' );

		if ( empty( $form ) || ! is_array( $form ) ) {
			return $this->error( __( 'Missing feed form data.', 'woo-feed' ), 400 );
		}

		if ( empty( $form['template'] ) || empty( $form['fileName'] ) || empty( $form['fileType'] ) ) {
			return $this->error( __( 'Template, file name, and file type are required.', 'woo-feed' ), 400 );
		}

		if ( ! FeedValidator::is_valid_format( (string) $form['fileType'] ) ) {
			return $this->error( self::file_type_message(), 400 );
		}

		$ctx_code_error = self::custom2_code_error( $form );
		if ( '' !== $ctx_code_error ) {
			return $this->error( $ctx_code_error, 403 );
		}

		$ctx_custom_xml = self::custom_xml_save( $form );
		if ( 0 !== $ctx_custom_xml['status'] ) {
			return $this->error( $ctx_custom_xml['message'], $ctx_custom_xml['status'] );
		}

		// Country sets the market whose tax rate and shipping zones the feed
		// uses. Tax-inclusive price attributes (price_with_tax, …) resolve to
		// ZERO tax when it is empty (FeedTaxLocation cannot override the tax
		// location), so an omitted country silently mis-prices the feed.
		if ( empty( $form['country'] ) ) {
			return $this->error( __( 'Feed country is required. It sets the market whose tax rate and shipping zones the feed uses — tax-inclusive prices resolve to zero tax without it.', 'woo-feed' ), 400 );
		}

		// Every mapping row must be complete before it can persist —
		// half-empty rows rendered invalid XML (BUG-0083).
		if ( is_array( $rules ) ) {
			$ctx_rows_error = $this->incomplete_rows_message( $rules );
			if ( '' !== $ctx_rows_error ) {
				return $this->error( $ctx_rows_error, 400 );
			}
		}

		// String Replace rows must use the recognized shape (CBT-585 /
		// BUG-0087): a wrong-but-plausible key set used to be silently
		// dropped at save, leaving the merchant believing the rule was live.
		if ( is_array( $string_replace ) ) {
			$ctx_sr_error = $this->string_replace_shape_error( $string_replace );
			if ( '' !== $ctx_sr_error ) {
				return $this->error( $ctx_sr_error, 400 );
			}
		}

		$ctx_interval_error = $this->minute_interval_gate_error( $form );
		if ( '' !== $ctx_interval_error ) {
			return $this->error( $ctx_interval_error, 403 );
		}

		// Convert React row-based rules to parallel-array format.
		$feedrules = $this->build_feedrules_from_form(
			$form,
			$rules ? $rules : array(),
			is_array( $filter_options ) ? $filter_options : array(),
			is_array( $post_status ) ? $post_status : array(),
			is_array( $categories ) ? $categories : array(),
			is_array( $product_ids ) ? $product_ids : array(),
			is_array( $filter_mode ) ? $filter_mode : array(),
			is_array( $number_format ) ? $number_format : array(),
			is_array( $campaign_parameters ) ? $campaign_parameters : array(),
			is_array( $string_replace ) ? $string_replace : array(),
			is_string( $shipping_country ) ? $shipping_country : '',
			is_string( $tax_country ) ? $tax_country : '',
			is_array( $ftp ) ? $ftp : array(),
			array(), // No existing feedrules on create.
			is_array( $advanced_filter ) ? $advanced_filter : array(),
			is_string( $composite_price ) ? $composite_price : ''
		);

		if ( null !== $ctx_custom_xml['structure'] ) {
			$feedrules['custom_xml_structure'] = $ctx_custom_xml['structure'];
			// The tree is the whole mapping — rows the editor carried over
			// from the template defaults are never stored (CBT-579).
			foreach ( self::MAPPING_ROW_KEYS as $ctx_mapping_key ) {
				$feedrules[ $ctx_mapping_key ] = array();
			}
		}

		// Generate unique slug from file name.
		$slug = self::slug_from_name( (string) $form['fileName'] );

		// Ensure a unique option name AND file (CBT-812).
		$base_slug = $slug;
		$counter   = 1;
		while ( self::feed_slug_taken( $slug, (string) $feedrules['feedType'], (string) $feedrules['provider'] ) ) {
			$slug = $base_slug . '-' . $counter;
			++$counter;
		}

		$feed_data = array(
			'feedrules'    => $feedrules,
			'url'          => '',
			'last_updated' => '',
			'status'       => 0,
		);

		Custom2CodeApproval::approve_template( (string) ( $feedrules['feed_config_custom2'] ?? '' ) );

		update_option( 'wf_config' . $slug, $feedrules, false );
		update_option( 'wf_feed_' . $slug, $feed_data, false );

		// status=0 on create, so this is a no-op today; calling it anyway
		// keeps the contract uniform — every code path that writes
		// `wf_feed_*` reconciles the recurring entry.
		$this->sync_feed_schedule( 'wf_feed_' . $slug, $feed_data );

		// Build the feed now (one-time), like V5 did on save — unless the
		// caller opts out. The React admin's "Save & generate" sends
		// autoGenerate=false and drives generation itself from the feed list
		// (with a progress bar), so the save must not ALSO start a background
		// run — a double run double-schedules and clobbers a large feed's batches.
		$generation_warnings = array();
		if ( $this->request_wants_auto_generate( $request ) ) {
			$generation_warnings = $this->generation_skip_warnings(
				$this->maybe_auto_generate( $slug, 'create' )
			);
		}

		$feed = $this->find_feed( $slug );

		return new \WP_REST_Response(
			array(
				'success'  => true,
				'data'     => $feed,
				'warnings' => array_merge( $this->save_warnings(), $generation_warnings ),
			),
			201
		);
	}

	/**
	 * Update an existing feed.
	 *
	 * Supports two update modes:
	 * 1. Simple toggle: { auto_update: true/false } for feed list toggle.
	 * 2. Full update: { makeFeedForm, feedRules } for Make Feed save.
	 *
	 * @since 8.0.0
	 * @implements API-FRD-2.1
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response
	 */
	public function update_feed( \WP_REST_Request $request ): \WP_REST_Response {
		$id = $request->get_param( 'id' );

		$feed_data = $this->find_feed_raw( $id );

		if ( ! $feed_data ) {
			return $this->error( __( 'Feed not found.', 'woo-feed' ), 404 );
		}

		$option_name = $feed_data['option_name'];
		$config      = \CTXFeed\V8\Utility\Sanitizer::safe_unserialize( \CTXFeed\V8\Utility\Sanitizer::safe_unserialize( $feed_data['option_value'] ) );

		if ( ! is_array( $config ) ) {
			return $this->error( __( 'Invalid feed data.', 'woo-feed' ), 500 );
		}

		// --- Mode 1: Simple auto_update toggle ---
		$auto_update = $request->get_param( 'auto_update' );
		if ( null !== $auto_update && null === $request->get_param( 'makeFeedForm' ) ) {
			$config['status'] = $auto_update ? 1 : 0;
			update_option( $option_name, $config, false );

			// Reconcile the Action Scheduler recurring entry with the new
			// status. Without this, the toggle was previously a UI-only
			// flag — wp_options changed but no recurring action was ever
			// registered (or cancelled). Toggling OFF also purges the feed's
			// queued/in-flight runs (see sync_feed_schedule).
			$this->sync_feed_schedule( $option_name, $config, ! $auto_update );

			return $this->success(
				array(
					'id'          => FeedLookup::ref( $option_name, $feed_data['option_id'] ),
					'auto_update' => 1 === (int) $config['status'],
				) 
			);
		}

		// --- Mode 2: Full feed config update from Make Feed UI ---
		$form                = $request->get_param( 'makeFeedForm' );
		$rules               = $request->get_param( 'feedRules' );
		$filter_options      = $request->get_param( 'filterOptions' );
		$post_status         = $request->get_param( 'postStatus' );
		$categories          = $request->get_param( 'categories' );
		$product_ids         = $request->get_param( 'productIds' );
		$filter_mode         = $request->get_param( 'filterMode' );
		$number_format       = $request->get_param( 'numberFormat' );
		$campaign_parameters = $request->get_param( 'campaignParameters' );
		$string_replace      = $request->get_param( 'stringReplace' );
		$shipping_country    = $request->get_param( 'shippingCountry' );
		$tax_country         = $request->get_param( 'taxCountry' );
		$composite_price     = $request->get_param( 'compositePrice' );
		$ftp                 = $request->get_param( 'ftp' );
		$advanced_filter     = $request->get_param( 'advancedFilter' );

		if ( empty( $form ) || ! is_array( $form ) ) {
			return $this->error( __( 'Missing feed form data.', 'woo-feed' ), 400 );
		}

		// A feed already saved as XLS keeps its type; nothing new can pick it.
		if ( isset( $form['fileType'] ) && ! FeedValidator::is_valid_format( (string) $form['fileType'] ) && ! self::keeps_legacy_file_type( (string) $form['fileType'], (string) ( $config['feedrules']['feedType'] ?? '' ) ) ) {
			return $this->error( self::file_type_message(), 400 );
		}

		$ctx_code_error = self::custom2_code_error( $form );
		if ( '' !== $ctx_code_error ) {
			return $this->error( $ctx_code_error, 403 );
		}

		$ctx_custom_xml = self::custom_xml_save( $form, isset( $config['feedrules'] ) && is_array( $config['feedrules'] ) ? $config['feedrules'] : array() );
		if ( 0 !== $ctx_custom_xml['status'] ) {
			return $this->error( $ctx_custom_xml['message'], $ctx_custom_xml['status'] );
		}

		// Country is required on a full save for the same tax/shipping-market
		// reason as create (see create_feed). Editing a legacy country-less
		// feed must set it before the config can be re-saved.
		if ( empty( $form['country'] ) ) {
			return $this->error( __( 'Feed country is required. It sets the market whose tax rate and shipping zones the feed uses — tax-inclusive prices resolve to zero tax without it.', 'woo-feed' ), 400 );
		}

		// Same per-row completeness rule as create (BUG-0083) — the MCP
		// update-feed ability lands here too.
		if ( is_array( $rules ) ) {
			$ctx_rows_error = $this->incomplete_rows_message( $rules );
			if ( '' !== $ctx_rows_error ) {
				return $this->error( $ctx_rows_error, 400 );
			}
		}

		// String Replace rows must use the recognized shape (CBT-585 /
		// BUG-0087): a wrong-but-plausible key set used to be silently
		// dropped at save, leaving the merchant believing the rule was live.
		if ( is_array( $string_replace ) ) {
			$ctx_sr_error = $this->string_replace_shape_error( $string_replace );
			if ( '' !== $ctx_sr_error ) {
				return $this->error( $ctx_sr_error, 400 );
			}
		}

		$ctx_interval_error = $this->minute_interval_gate_error( is_array( $form ) ? $form : array() );
		if ( '' !== $ctx_interval_error ) {
			return $this->error( $ctx_interval_error, 403 );
		}

		$feed_slug = str_replace( 'wf_feed_', '', $option_name );

		// Existing feedrules are needed so an empty password from the UI
		// preserves the previously-saved encrypted password (users editing
		// a feed don't have to re-enter the password every save).
		$existing_feedrules = isset( $config['feedrules'] ) && is_array( $config['feedrules'] )
			? $config['feedrules']
			: array();

		$feedrules = $this->build_feedrules_from_form(
			$form,
			$rules ? $rules : array(),
			is_array( $filter_options ) ? $filter_options : array(),
			is_array( $post_status ) ? $post_status : array(),
			is_array( $categories ) ? $categories : array(),
			is_array( $product_ids ) ? $product_ids : array(),
			is_array( $filter_mode ) ? $filter_mode : array(),
			is_array( $number_format ) ? $number_format : array(),
			is_array( $campaign_parameters ) ? $campaign_parameters : array(),
			is_array( $string_replace ) ? $string_replace : array(),
			is_string( $shipping_country ) ? $shipping_country : '',
			is_string( $tax_country ) ? $tax_country : '',
			is_array( $ftp ) ? $ftp : array(),
			$existing_feedrules,
			is_array( $advanced_filter ) ? $advanced_filter : array(),
			is_string( $composite_price ) ? $composite_price : ''
		);

		if ( null !== $ctx_custom_xml['structure'] ) {
			$feedrules['custom_xml_structure'] = $ctx_custom_xml['structure'];
			// The tree is the whole mapping — rows the editor carried over
			// from the template defaults are never stored (CBT-579).
			foreach ( self::MAPPING_ROW_KEYS as $ctx_mapping_key ) {
				$feedrules[ $ctx_mapping_key ] = array();
			}
		}

		// Direct update — V8 handles its own persistence.
		Custom2CodeApproval::approve_template( (string) ( $feedrules['feed_config_custom2'] ?? '' ) );

		$config['feedrules']    = $feedrules;
		$config['last_updated'] = current_time( 'mysql' );

		update_option( 'wf_config' . $feed_slug, $feedrules, false );
		update_option( $option_name, $config, false );

		// If the user changed `update_interval` (or anything that affects
		// recurring) the Action Scheduler entry needs to pick up the new
		// interval. Re-syncing is cheap (idempotent) so we always do it.
		$this->sync_feed_schedule( $option_name, $config );

		// Rebuild the feed now that its configuration changed (V5 parity) —
		// unless the caller opts out (autoGenerate=false; see create_feed).
		$generation_warnings = array();
		if ( $this->request_wants_auto_generate( $request ) ) {
			$generation_warnings = $this->generation_skip_warnings(
				$this->maybe_auto_generate( $feed_slug, 'update' )
			);
		}

		$feed = $this->find_feed( $id );

		return new \WP_REST_Response(
			array(
				'success'  => true,
				'data'     => $feed,
				'warnings' => array_merge( $this->save_warnings(), $generation_warnings ),
			),
			200
		);
	}

	/**
	 * Delete a feed.
	 *
	 * Deletes both wp_options entries (wf_feed_{slug} and wf_config{slug})
	 * and removes the generated feed file from disk.
	 *
	 * @since 8.0.0
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response
	 */
	public function delete_feed( \WP_REST_Request $request ): \WP_REST_Response {
		$id = $request->get_param( 'id' );

		$feed_data = $this->find_feed_raw( $id );
		if ( ! $feed_data ) {
			return $this->error( __( 'Feed not found.', 'woo-feed' ), 404 );
		}

		$option_name = $feed_data['option_name'];
		$feed_slug   = str_replace( 'wf_feed_', '', $option_name );

		// Delete generated feed file if it exists.
		$config = \CTXFeed\V8\Utility\Sanitizer::safe_unserialize( \CTXFeed\V8\Utility\Sanitizer::safe_unserialize( $feed_data['option_value'] ) );
		// The path comes from the feed's own rules, not its stored URL: after a
		// domain or http→https change the URL no longer maps to uploads and
		// the file was left behind (CBT-720). The URL mapping stays as a
		// fallback for files written by older layouts.
		if ( is_array( $config ) ) {
			$paths = array();
			$rules = isset( $config['feedrules'] ) && is_array( $config['feedrules'] ) ? $config['feedrules'] : array();
			$ext   = isset( $rules['feedType'] ) ? (string) $rules['feedType'] : '';
			if ( '' !== $ext ) {
				// The generator names the file after the feed slug.
				$paths[] = ( new \CTXFeed\V8\Utility\Filesystem() )->get_feed_path( $feed_slug, $ext, (string) ( $rules['provider'] ?? '' ) );
			}
			if ( ! empty( $config['url'] ) ) {
				$upload_dir = wp_upload_dir();
				$paths[]    = str_replace( $upload_dir['baseurl'], $upload_dir['basedir'], (string) $config['url'] );
			}
			// Another feed still writes this file (a `%HH` pair made before
			// 8.0.39): it is that feed's file too — keep it (CBT-835).
			if ( empty( \CTXFeed\V8\Feed\SharedFeedFile::other_owners( $feed_slug, $rules ) ) ) {
				foreach ( array_unique( $paths ) as $file_path ) {
					foreach ( array( $file_path, $file_path . '.tmp' ) as $file ) {
						if ( '' !== $file && is_file( $file ) ) {
							wp_delete_file( $file );
						}
					}
				}
			}
		}
		\CTXFeed\V8\Feed\SharedFeedFile::forget();

		// Cancel any pending generation/recurring before destroying the
		// option — otherwise Action Scheduler will fire `handle_recurring`
		// for a feed that no longer exists, hit Guard 3 (config not
		// found), and log a stream of errors every interval.
		$this->sync_feed_schedule( $option_name, array( 'status' => 0 ) );

		// Stop whatever of the feed still runs or waits — while its config
		// still names the working file to discard (CBT-807) — then delete
		// both option keys.
		$this->stop_deleted_feed( $feed_slug );
		delete_option( $option_name );
		delete_option( 'wf_config' . $feed_slug );

		// The feed's log goes with it.
		( new \CTXFeed\V8\Utility\FeedLogger() )->delete( $feed_slug );

		return $this->success( array( 'deleted' => true ) );
	}

	/**
	 * Give a feed that shares its feed FILE with another feed its own slug
	 * and file (CBT-835, the admin notice's confirmed action).
	 *
	 * A named duplicate or import made before 8.0.39 kept a `%HH` slug whose
	 * file is another feed's: both generations write one file. The feed is
	 * moved to a fresh slug from its display name (`slug_from_name()`, made
	 * unique against options AND files, so `-2` when the shared name is
	 * taken); its config, auto-update choice and schedule move with it, its
	 * stored URL is cleared (it pointed at the shared file) and a
	 * generation is scheduled. The other feed keeps the file and its URL.
	 *
	 * @since 8.0.40
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response
	 */
	public function split_shared_file( \WP_REST_Request $request ): \WP_REST_Response {
		$feed_data = $this->find_feed_raw( $request->get_param( 'id' ) );
		if ( ! $feed_data ) {
			return $this->error( __( 'Feed not found.', 'woo-feed' ), 404 );
		}

		$old_slug = substr( (string) $feed_data['option_name'], strlen( 'wf_feed_' ) );
		$feed     = \CTXFeed\V8\Utility\Sanitizer::safe_unserialize( \CTXFeed\V8\Utility\Sanitizer::safe_unserialize( $feed_data['option_value'] ) );
		$rules    = is_array( $feed ) && isset( $feed['feedrules'] ) && is_array( $feed['feedrules'] ) ? $feed['feedrules'] : null;
		if ( null === $rules ) {
			return $this->error( __( 'This feed has no configuration.', 'woo-feed' ), 400 );
		}

		$shares_with = \CTXFeed\V8\Feed\SharedFeedFile::other_owners( $old_slug, $rules );
		if ( empty( $shares_with ) ) {
			\CTXFeed\V8\Feed\SharedFeedFile::forget();
			return $this->error( __( 'This feed already has its own feed file.', 'woo-feed' ), 409 );
		}

		$base = self::slug_from_name( (string) ( $rules['filename'] ?? '' ) );
		if ( '' === $base ) {
			$base = self::cap_slug( sanitize_file_name( $old_slug ) );
		}
		$taken    = self::slug_taken_predicate( $rules );
		$new_slug = $base;
		$counter  = 1;
		while ( $taken( $new_slug ) ) {
			++$counter;
			$new_slug = $base . '-' . $counter;
		}

		// The stored URL is the shared file's; last_updated stays, so the
		// first generation under the new slug keeps the user's auto-update
		// choice (promote_feed() activates only never-generated feeds).
		$feed['url'] = '';
		update_option( 'wf_feed_' . $new_slug, $feed, false );
		$config_copy = get_option( 'wf_config' . $old_slug );
		if ( false !== $config_copy ) {
			update_option( 'wf_config' . $new_slug, $config_copy, false );
		}

		$this->sync_feed_schedule( 'wf_feed_' . $old_slug, array( 'status' => 0 ) );
		$this->stop_deleted_feed( $old_slug );
		delete_option( 'wf_feed_' . $old_slug );
		delete_option( 'wf_config' . $old_slug );
		( new \CTXFeed\V8\Utility\FeedLogger() )->delete( $old_slug );

		$this->sync_feed_schedule( 'wf_feed_' . $new_slug, $feed );
		\CTXFeed\V8\Feed\SharedFeedFile::forget();
		$warnings = $this->maybe_auto_generate( $new_slug, 'split' );

		return $this->success(
			array(
				'old_slug'    => $old_slug,
				'slug'        => $new_slug,
				'shares_with' => array_values( $shares_with ),
				'warnings'    => $warnings,
			)
		);
	}

	/**
	 * Trigger feed generation via V8 FeedScheduler.
	 *
	 * Resolves FeedScheduler from DI Container, creates Config from
	 * feed name, and calls schedule_generation(). Returns 409 with
	 * user-friendly message if another feed holds the generation lock.
	 *
	 * @since 8.0.0
	 * @implements API-FRD-2.2, FEED-FRD-3.6
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response
	 */
	public function generate_feed( \WP_REST_Request $request ): \WP_REST_Response {
		$id = $request->get_param( 'id' );

		$feed_data = $this->find_feed_raw( $id );
		if ( ! $feed_data ) {
			return $this->error( __( 'Feed not found.', 'woo-feed' ), 404 );
		}

		$option_name = $feed_data['option_name'];
		$feed_name   = str_replace( 'wf_feed_', '', $option_name );

		return $this->generate_feed_v8( $feed_name );
	}

	/**
	 * V8 feed generation via FeedScheduler.
	 *
	 * Resolves FeedScheduler from the DI Container, creates a Config
	 * object from the feed name, and schedules generation. Handles
	 * lock contention by returning a 409 error with the lock holder name.
	 *
	 * @since 8.0.0
	 * @implements FEED-FRD-3.1, FEED-FRD-3.6
	 *
	 * @param string $feed_name Feed slug identifier.
	 * @return \WP_REST_Response
	 */
	private function generate_feed_v8( string $feed_name ): \WP_REST_Response {
		$container = \CTXFeed\V8\Core\Container::get_instance();

		// Create Config from stored feed data.
		$config = \CTXFeed\V8\Core\Config::from_feed_name( $feed_name );
		if ( ! $config ) {
			return $this->error(
				sprintf( 'Feed configuration not found for: %s', $feed_name ),
				404
			);
		}

		// CTX Feed Pro (or CTX Feed's compatibility layer) is being updated or
		// could not start: refuse with 409 `ctxfeed_plugin_updating` (owner
		// decision 2026-10-16) — BEFORE the validator, whose verdict without
		// Pro's engines loaded would wrongly mark the feed invalid (CBT-807).
		// schedule_generation() refuses too, for every other caller.
		$updating = $this->plugin_updating_error();
		if ( null !== $updating ) {
			return $this->wp_error_response( $updating );
		}

		// Pre-flight validation (FEED-FRD-4.1). FeedValidator was implemented and
		// DI-registered but never actually called, so a fundamentally invalid
		// config (no channel selected, an unsupported file format, or zero
		// attribute mappings — and, when a channel declares them, missing
		// required attributes) would generate an empty/broken feed with no
		// warning. Run it here and surface the reasons (422) instead. This does
		// not disturb working feeds: any config that generates today already
		// has a provider, a valid format and at least one mapping.
		if ( $container->has( 'feed.validator' ) ) {
			/** @var \CTXFeed\V8\Feed\FeedValidator $validator */ // phpcs:ignore Generic.Commenting.DocComment.MissingShort -- Inline @var type annotation for IDE/static analysis, not a documentation block.
			$validator  = $container->resolve( 'feed.validator' );
			$validation = $validator->validate( $config );
			if ( empty( $validation['valid'] ) ) {
				// CBT-583: correct the status surface too — without this, a
				// stale 'completed' from a run before the config broke kept
				// being reported by get-feed-status after this 422.
				$this->mark_feed_invalid( $feed_name, array_map( 'strval', (array) $validation['errors'] ) );
				return new \WP_REST_Response(
					array(
						'success' => false,
						'code'    => 'ctxfeed_feed_invalid',
						'message' => __( 'This feed cannot be generated yet — please fix its configuration.', 'woo-feed' ),
						'data'    => array(
							'status' => 422,
							'errors' => $validation['errors'],
						),
					),
					422
				);
			}
		}

		// Resolve FeedScheduler from container.
		if ( ! $container->has( 'feed.scheduler' ) ) {
			return $this->error( __( 'Feed scheduler not available.', 'woo-feed' ), 500 );
		}

		/** @var \CTXFeed\V8\Feed\FeedScheduler $scheduler */ // phpcs:ignore Generic.Commenting.DocComment.MissingShort -- Inline @var type annotation for IDE/static analysis, not a documentation block.
		$scheduler = $container->resolve( 'feed.scheduler' );

		try {
			// Schedule (or run synchronously for small feeds).
			$result = $scheduler->schedule_generation( $feed_name, $config );
		} catch ( \Throwable $e ) {
			// Catch ANY error in the generation pipeline — fatal, type, etc.
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Not debug code: this is the only record of a swallowed \Throwable. The REST response carries the message to the admin UI, but the file/line context needed to support a merchant is lost unless it reaches the PHP error log.
			error_log( '[CTXFeed V8] generate_feed_v8 error: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine() );

			return $this->error(
				sprintf( 'Generation error: %s', $e->getMessage() ),
				500
			);
		}

		if ( is_wp_error( $result ) ) {
			return $this->wp_error_response( $result );
		}

		// Check if generation already completed (synchronous fast-path).
		$manager  = $container->has( 'feed.manager' ) ? $container->resolve( 'feed.manager' ) : new \CTXFeed\V8\Feed\FeedManager();
		$progress = $manager->get_progress( $feed_name );

		return $this->success(
			array(
				'status'    => $progress['status'] ?? 'scheduled',
				'feed_name' => $feed_name,
				'percent'   => $progress['percent'] ?? 0,
			) 
		);
	}

	/**
	 * A scheduler refusal as the REST response: success false, the error's
	 * code, message and data, and its HTTP status (409 by default).
	 *
	 * @since 8.0.38
	 *
	 * @param \WP_Error $error Refusal from FeedScheduler.
	 * @return \WP_REST_Response
	 */
	private function wp_error_response( \WP_Error $error ): \WP_REST_Response {
		$error_data = $error->get_error_data();
		$status     = is_array( $error_data ) && isset( $error_data['status'] ) ? (int) $error_data['status'] : 409;

		return new \WP_REST_Response(
			array(
				'success' => false,
				'code'    => $error->get_error_code(),
				'message' => $error->get_error_message(),
				'data'    => $error_data,
			),
			$status
		);
	}

	/**
	 * The 409 `ctxfeed_plugin_updating` refusal while a feed run would have
	 * to wait for CTX Feed Pro (or CTX Feed's compatibility layer) to load,
	 * or null when generation may start (CBT-807). Never throws.
	 *
	 * @since 8.0.38
	 *
	 * @return \WP_Error|null
	 */
	private function plugin_updating_error(): ?\WP_Error {
		try {
			$reason = FeedScheduler::wait_reason();

			return '' === $reason ? null : FeedScheduler::waiting_error( $reason );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Import a feed from a .wpf config file.
	 *
	 * Accepts a multipart/form-data upload with:
	 * - wpf_file: The .wpf binary file (required).
	 * - feed_name: Custom feed name (optional).
	 *
	 * Decompresses, unpacks, verifies MD5 hash, saves config to wp_options,
	 * and returns the new feed data so the frontend can trigger regeneration.
	 *
	 * V5-compatible: accepts files exported by both V5 and V8.
	 *
	 * @since 8.0.0
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response
	 */
	public function import_feed( \WP_REST_Request $request ): \WP_REST_Response {
		$files = $request->get_file_params();
		$file  = isset( $files['wpf_file'] ) ? $files['wpf_file'] : null;

		if ( ! $file || empty( $file['tmp_name'] ) ) {
			return $this->error( __( 'No file uploaded.', 'woo-feed' ), 400 );
		}

		// Validate extension.
		$ext = pathinfo( $file['name'], PATHINFO_EXTENSION );
		if ( 'wpf' !== strtolower( $ext ) ) {
			return $this->error( __( 'Invalid file type. Only .wpf files are accepted.', 'woo-feed' ), 400 );
		}

		// Read and decompress.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- Local read only: $file['tmp_name'] is the PHP upload tmp path, already validated as a .wpf above. It holds raw gzdeflate bytes that must be read verbatim, so no remote fetch is possible and WP_Filesystem would add nothing.
		$data = file_get_contents( $file['tmp_name'] );
		if ( empty( $data ) ) {
			return $this->error( __( 'Empty file uploaded.', 'woo-feed' ), 400 );
		}

		// Suppress the warning gzinflate emits on malformed input — a bad
		// upload is expected user error and is handled via the false return.
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Generic.PHP.NoSilencedErrors.Forbidden -- A malformed .wpf upload is expected user error, not a fault: gzinflate() reports it through both an E_WARNING and a false return, and the false return is checked on the next line to produce a friendly 400.
		$inflated = @gzinflate( $data );
		if ( false === $inflated ) {
			return $this->error( __( 'Unable to decompress file. Is it a valid .wpf export?', 'woo-feed' ), 400 );
		}

		// Unpack metadata (V5 binary format: pack('VA*VA*')).
		$meta_length = unpack( 'V', $inflated );
		if ( false === $meta_length ) {
			return $this->error( __( 'Unable to read file metadata.', 'woo-feed' ), 400 );
		}

		$meta_json = substr( $inflated, 4, $meta_length[1] );
		if ( 0 !== strpos( $meta_json, '{' ) ) {
			return $this->error( __( 'Invalid metadata in file.', 'woo-feed' ), 400 );
		}
		$meta = json_decode( $meta_json, true );

		// Unpack feed data (skip 4 bytes meta length + meta string + 4 bytes feed length).
		$feed_raw           = substr( $inflated, $meta_length[1] + 8 );
		$feed_json_unpacked = unpack( 'A*', $feed_raw );
		$feed_json          = $feed_json_unpacked[1];

		if ( 0 !== strpos( $feed_json, '{' ) ) {
			return $this->error( __( 'Invalid feed data in file.', 'woo-feed' ), 400 );
		}

		// Verify MD5 hash integrity.
		if ( isset( $meta['hash'] ) && md5( $feed_json ) !== $meta['hash'] ) {
			return $this->error( __( 'File integrity check failed. The file may be corrupted.', 'woo-feed' ), 400 );
		}

		$feed_rules = json_decode( $feed_json, true );
		if ( ! is_array( $feed_rules ) ) {
			return $this->error( __( 'Invalid or corrupted feed configuration.', 'woo-feed' ), 400 );
		}

		$ctx_import_type = strtolower( (string) ( $feed_rules['feedType'] ?? 'xml' ) );
		if ( ! FeedValidator::is_valid_format( $ctx_import_type ) && ! self::keeps_legacy_file_type( $ctx_import_type, $ctx_import_type ) ) {
			return $this->error( self::file_type_message(), 400 );
		}

		// Custom Template 2 `{(…)}` blocks run PHP when the feed generates.
		// A file from elsewhere may only bring them in through an
		// administrator; for anyone else they are removed (CBT-718, CBT-863).
		$eval_removed = 0;
		if ( Custom2CodeApproval::can_author() ) {
			$ctx_import_body = $feed_rules['feed_config_custom2'] ?? '';
			Custom2CodeApproval::approve_template( is_string( $ctx_import_body ) ? $ctx_import_body : '' );
		} else {
			$eval_removed = self::strip_ct2_eval( $feed_rules );
		}

		// An older ChatGPT feed file imports in OpenAI's own format (CBT-712).
		if ( 'chatgpt' === ( $feed_rules['provider'] ?? '' ) && class_exists( '\\CTXFeed\\V8\\Migration\\ChatGptFeedMigrator' ) ) {
			$feed_rules = \CTXFeed\V8\Migration\ChatGptFeedMigrator::migrate_rules(
				$feed_rules,
				\CTXFeed\V8\Channel\TemplateDefaults::get_currency(),
				\CTXFeed\V8\Channel\TemplateDefaults::default_brand()
			)['rules'];
		}

		// Determine feed name.
		$custom_name = sanitize_text_field( $request->get_param( 'feed_name' ) );
		$custom_name = trim( $custom_name );

		if ( ! empty( $custom_name ) ) {
			$opt_name               = $custom_name;
			$feed_rules['filename'] = $custom_name;
		} else {
			$opt_name               = isset( $feed_rules['filename'] ) ? $feed_rules['filename'] : 'imported-feed';
			$feed_rules['filename'] = sprintf(
				'%s: %s',
				__( 'Imported', 'woo-feed' ),
				Ascii::ucwords( str_replace( array( '-', '_' ), ' ', $opt_name ) )
			);
		}

		// Generate a unique slug — the create recipe, unique by option AND
		// file (CBT-812). The V5 helper generate_unique_feed_file_name() this
		// used to call first no longer exists.
		$feed_type = isset( $feed_rules['feedType'] ) ? (string) $feed_rules['feedType'] : 'xml';
		$provider  = isset( $feed_rules['provider'] ) ? (string) $feed_rules['provider'] : 'custom';

		$base     = self::slug_from_name( is_scalar( $opt_name ) ? (string) $opt_name : '' );
		$new_slug = $base;
		$counter  = 1;
		while ( '' !== $base && self::feed_slug_taken( $new_slug, $feed_type, $provider ) ) {
			$new_slug = $base . '-' . $counter;
			++$counter;
		}

		if ( empty( $new_slug ) ) {
			return $this->error( __( 'Could not generate a valid feed name.', 'woo-feed' ), 500 );
		}

		// An older .wpf may still carry an FTP/SFTP password: a V5 plaintext
		// one is encrypted at rest here; another site's ciphertext (which
		// this site cannot read) is dropped so the user re-enters it instead
		// of uploads silently logging in with nothing (CBT-708).
		if ( is_array( $feed_rules ) && ! empty( $feed_rules['ftppassword'] ) ) {
			$ctx_crypto = new \CTXFeed\V8\Utility\Encryptor();
			$ctx_plain  = $ctx_crypto->reveal_password( (string) $feed_rules['ftppassword'] );

			$feed_rules['ftppassword'] = ( null === $ctx_plain || '' === $ctx_plain ) ? '' : $ctx_crypto->encrypt( $ctx_plain );
		}

		// Save config to wp_options.
		$config = array(
			'feedrules'    => $feed_rules,
			'url'          => '',
			'status'       => 1,
			'last_updated' => '',
		);

		update_option( 'wf_feed_' . $new_slug, $config, false );
		update_option( 'wf_config' . $new_slug, $feed_rules, false );

		// Retrieve the new feed's full data.
		$new_feed = $this->find_feed( $new_slug );

		$data = array(
			'feed' => $new_feed,
		);
		if ( $eval_removed > 0 ) {
			$data['eval_removed'] = $eval_removed;
			$data['notice']       = __( 'Code blocks {( … )} were removed from the imported Custom Template 2. Only an administrator can import feeds that run code.', 'woo-feed' );
		}

		return $this->success( $data );
	}

	/**
	 * Remove Custom Template 2 code blocks — `{(return …)}`, `{(php …)}` and
	 * any other `{( … )}` — that the Pro engine evaluates with eval(), unless
	 * an administrator already approved them.
	 *
	 * @since 8.0.32
	 * @since 8.0.42 Also removes forms hidden from a single pass (CBT-863).
	 *
	 * @param array $feed_rules Feed rules (modified in place).
	 * @return int Blocks removed.
	 */
	public static function strip_ct2_eval( array &$feed_rules ): int {
		$template = $feed_rules['feed_config_custom2'] ?? '';
		if ( ! is_string( $template ) ) {
			return 0;
		}

		$count = Custom2CodeApproval::strip_unapproved( $template );
		if ( $count > 0 ) {
			$feed_rules['feed_config_custom2'] = $template;
		}

		return $count;
	}

	/**
	 * Why this user may not save the form's Custom Template 2 body.
	 *
	 * @since 8.0.42
	 *
	 * @param array $form Make Feed form.
	 * @return string Error message; '' when the save may go ahead.
	 */
	private static function custom2_code_error( array $form ): string {
		$template = $form['feedConfigCustom2'] ?? '';
		if ( ! is_string( $template ) || '' === $template || Custom2CodeApproval::can_author() ) {
			return '';
		}

		if ( ! Custom2CodeApproval::has_unapproved( wp_unslash( $template ) ) ) {
			return '';
		}

		return is_multisite()
			? __( 'Only a network administrator can add or change code blocks {( … )} in a Custom Template 2. Remove the new code, or ask a network administrator to save this feed.', 'woo-feed' )
			: __( 'Only an administrator can add or change code blocks {( … )} in a Custom Template 2. Remove the new code, or ask an administrator to save this feed.', 'woo-feed' );
	}

	/**
	 * Custom XML save rules (CBT-579): Pro-only (403 while the `custom_xml`
	 * gate is closed — the MCP abilities save through here too), XML only,
	 * and the node tree must pass Pro's validation. Returns the normalised
	 * tree to store; `structure` is null for every other template.
	 *
	 * @since 8.1.0
	 *
	 * @param array $form     Make Feed form.
	 * @param array $existing Saved feedrules (update) — a form without a
	 *                        tree keeps the saved one.
	 * @return array{status:int,message:string,structure:array|null}
	 */
	private static function custom_xml_save( array $form, array $existing = array() ): array {
		$ok = array(
			'status'    => 0,
			'message'   => '',
			'structure' => null,
		);
		if ( \CTXFeed\V8\Template\TemplateEngine::CUSTOM_XML_PROVIDER !== (string) ( $form['template'] ?? '' ) ) {
			return $ok;
		}

		if ( ! \CTXFeed\V8\Core\FeatureGate::has( 'custom_xml' ) ) {
			return array(
				'status'    => 403,
				'message'   => __( 'Custom XML is a CTX Feed Pro feature. Activate your CTX Feed Pro license to save it.', 'woo-feed' ),
				'structure' => null,
			);
		}

		if ( 'xml' !== strtolower( (string) ( $form['fileType'] ?? 'xml' ) ) ) {
			return array(
				'status'    => 400,
				'message'   => __( 'Custom XML feeds are XML only.', 'woo-feed' ),
				'structure' => null,
			);
		}

		$raw = array_key_exists( 'customXmlStructure', $form ) ? $form['customXmlStructure'] : ( $existing['custom_xml_structure'] ?? null );
		if ( is_string( $raw ) ) {
			$raw = wp_unslash( $raw );
		}
		if ( empty( $raw ) ) {
			return array(
				'status'    => 400,
				'message'   => __( 'The Custom XML structure is missing.', 'woo-feed' ),
				'structure' => null,
			);
		}

		/**
		 * Normalise and validate a submitted Custom XML tree (CTX Feed Pro).
		 *
		 * @since 8.1.0
		 *
		 * @param array $result { structure: array, errors: string[] }.
		 * @param mixed $raw    Submitted tree: array or JSON text.
		 */
		$prepared  = apply_filters(
			'ctxfeed_custom_xml_prepare',
			array(
				'structure' => array(),
				'errors'    => array( __( 'Custom XML requires the CTX Feed Pro plugin to be active.', 'woo-feed' ) ),
			),
			$raw
		);
		$errors    = is_array( $prepared ) && isset( $prepared['errors'] ) && is_array( $prepared['errors'] ) ? array_values( array_filter( array_map( 'strval', $prepared['errors'] ) ) ) : array( __( 'The Custom XML structure could not be checked.', 'woo-feed' ) );
		$structure = is_array( $prepared ) && isset( $prepared['structure'] ) && is_array( $prepared['structure'] ) ? $prepared['structure'] : array();
		if ( $errors || ! $structure ) {
			return array(
				'status'    => 400,
				/* translators: %s: the reasons the structure is not valid. */
				'message'   => sprintf( __( 'The Custom XML structure is not valid: %s', 'woo-feed' ), implode( ' ', array_slice( $errors, 0, 5 ) ) ),
				'structure' => null,
			);
		}

		$ok['structure'] = $structure;

		return $ok;
	}

	/**
	 * Whether a feed may keep a spreadsheet type it was already saved with.
	 * TemplateEngine still renders these as CSV; new feeds cannot choose them.
	 *
	 * @since 8.0.42
	 *
	 * @param string $type  Requested type.
	 * @param string $saved The feed's saved type.
	 * @return bool
	 */
	private static function keeps_legacy_file_type( string $type, string $saved ): bool {
		$type = strtolower( $type );

		return in_array( $type, array( 'xls', 'xlsx' ), true ) && strtolower( $saved ) === $type;
	}

	/**
	 * Error for an unsupported feed file type.
	 *
	 * @since 8.0.42
	 *
	 * @return string
	 */
	private static function file_type_message(): string {
		return __( 'Unsupported file type. Choose XML, CSV, TSV, TXT or JSON.', 'woo-feed' );
	}

	/**
	 * Duplicate a feed.
	 *
	 * Clones the feed config with a unique slug, copies the generated
	 * feed file, and returns the new feed data (including its option_id
	 * so the frontend can trigger regeneration on it).
	 *
	 * Mirrors V5 woo_feed_duplicate_feed() logic natively.
	 *
	 * @since 8.0.0
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response
	 */
	public function duplicate_feed( \WP_REST_Request $request ): \WP_REST_Response {
		$id = $request->get_param( 'id' );

		$feed_data = $this->find_feed_raw( $id );
		if ( ! $feed_data ) {
			return $this->error( __( 'Feed not found.', 'woo-feed' ), 404 );
		}

		$config = \CTXFeed\V8\Utility\Sanitizer::safe_unserialize( \CTXFeed\V8\Utility\Sanitizer::safe_unserialize( $feed_data['option_value'] ) );
		if ( ! is_array( $config ) || ! isset( $config['feedrules'] ) ) {
			return $this->error( __( 'Invalid feed configuration.', 'woo-feed' ), 400 );
		}

		$orig_option = $feed_data['option_name'];
		$orig_slug   = str_replace( 'wf_feed_', '', $orig_option );
		$rules       = $config['feedrules'];

		// Resolve the new slug (option key) + display name (feedrules
		// `filename`). When the Duplicate dialog supplies a Feed Name we use
		// it verbatim as the display name and derive the slug from it;
		// otherwise fall back to the V5 "orig-copy(-N)" scheme.
		$custom_name = sanitize_text_field( (string) $request->get_param( 'feed_name' ) );
		$identity    = self::build_duplicate_identity(
			$custom_name,
			$orig_slug,
			(string) ( $rules['filename'] ?? '' ),
			self::slug_taken_predicate( $rules )
		);
		$new_slug    = $identity['slug'];

		// Build the new config.
		$new_config                          = $config;
		$new_config['feedrules']['filename'] = $identity['filename'];
		$new_config['url']                   = '';
		$new_config['last_updated']          = '';

		// Save both option keys.
		update_option( 'wf_feed_' . $new_slug, $new_config, false );
		update_option( 'wf_config' . $new_slug, $new_config['feedrules'], false );

		// Copy the generated feed file if it exists, and point the stored URL
		// at the copy.
		$copied_url  = self::copy_feed_file( $rules, $orig_slug, $new_slug );
		$file_copied = '' !== $copied_url;
		if ( $file_copied ) {
			$new_config['url'] = $copied_url;
			update_option( 'wf_feed_' . $new_slug, $new_config, false );
		}

		// Build the duplicated feed now (V5 parity), independent of the copied
		// file above.
		$this->maybe_auto_generate( $new_slug, 'duplicate' );

		// Retrieve the new feed's full data (includes option_id).
		$new_feed = $this->find_feed( $new_slug );

		return $this->success(
			array(
				'feed'        => $new_feed,
				'file_copied' => $file_copied,
			)
		);
	}

	/**
	 * Decide the option slug + display name for a duplicated feed.
	 *
	 * A feed's display name in the list is its feedrules `filename`, and the
	 * option key is `wf_feed_{slug}`. When the Duplicate dialog supplies a
	 * name we honour it exactly (display name) and derive a unique slug from
	 * it via sanitize_title(). Without a name we preserve V5's behaviour: the
	 * slug becomes `orig-copy` (then `-2`, `-3`, …) and the display name
	 * `{orig filename}-copy(-N)`.
	 *
	 * Pure aside from sanitize_title() — uniqueness is delegated to the
	 * $slug_exists predicate so the decision is unit-testable without WP.
	 *
	 * @since 8.0.0
	 *
	 * @param string   $custom_name   Name from the dialog (may be '').
	 * @param string   $orig_slug     Source slug (option key minus wf_feed_).
	 * @param string   $orig_filename Source feedrules['filename'] (display name).
	 * @param callable $slug_exists   fn(string $slug):bool — true when taken.
	 *
	 * @return array{slug:string, filename:string}
	 */
	public static function build_duplicate_identity( string $custom_name, string $orig_slug, string $orig_filename, callable $slug_exists ): array {
		$custom_name = trim( $custom_name );

		if ( '' !== $custom_name ) {
			// Named duplicate — the display name is the entered name; the slug
			// is a URL-safe form of it, made unique with a numeric suffix.
			$base = self::slug_from_name( $custom_name );
			if ( '' === $base ) {
				$base = self::cap_slug( $orig_slug . '-copy' );
			}
			$slug    = $base;
			$counter = 1;
			while ( $slug_exists( $slug ) ) {
				++$counter;
				$slug = $base . '-' . $counter;
			}
			return array(
				'slug'     => $slug,
				'filename' => $custom_name,
			);
		}

		// Default (no name) — V5 parity: orig-copy, orig-copy-2, … with a
		// matching "-copy(-N)" display name.
		$copy_base = self::cap_slug( $orig_slug . '-copy' );
		$slug      = $copy_base;
		$counter   = 1;
		while ( $slug_exists( $slug ) ) {
			++$counter;
			$slug = $copy_base . '-' . $counter;
		}
		$base_name = '' !== $orig_filename ? $orig_filename : $orig_slug;
		$filename  = $base_name . '-copy' . ( $counter > 1 ? '-' . $counter : '' );

		return array(
			'slug'     => $slug,
			'filename' => $filename,
		);
	}

	/**
	 * The "is this slug taken" predicate for a feed copy with these rules:
	 * option OR file (CBT-812). See {@see feed_slug_taken()}.
	 *
	 * @since 8.0.39
	 *
	 * @param array $rules Source feedrules (provider + feedType).
	 * @return callable fn(string $slug): bool
	 */
	private static function slug_taken_predicate( array $rules ): callable {
		$ext      = (string) ( $rules['feedType'] ?? '' );
		$provider = (string) ( $rules['provider'] ?? '' );

		return static function ( $slug ) use ( $ext, $provider ) {
			return self::feed_slug_taken( (string) $slug, $ext, $provider );
		};
	}

	/**
	 * Copy a feed's generated file to a duplicate's path, so the copy serves
	 * immediately (single and bulk duplicate).
	 *
	 * Source and target come from `Utility\Filesystem` in the V5 nested
	 * layout `{uploads}/woo-feed/{provider}/{feedType}/{slug}.{ext}`, so a
	 * public URL is unchanged after a V5→V8 upgrade. When both resolve to
	 * the same file — two slugs whose sanitized file names are equal, e.g. a
	 * `%HH` slug made before 8.0.39 — nothing is copied and the copy keeps
	 * no URL (CBT-812): it must never claim, or overwrite, the original's
	 * file.
	 *
	 * @since 8.0.39
	 *
	 * @param array  $rules     Source feedrules.
	 * @param string $orig_slug Source slug.
	 * @param string $new_slug  Duplicate slug.
	 * @return string The copy's public URL, or '' when nothing was copied.
	 */
	private static function copy_feed_file( array $rules, string $orig_slug, string $new_slug ): string {
		if ( empty( $rules['feedType'] ) ) {
			return '';
		}

		$ext       = (string) $rules['feedType'];
		$provider  = (string) ( $rules['provider'] ?? '' );
		$fs        = new \CTXFeed\V8\Utility\Filesystem();
		$orig_file = $fs->get_feed_path( $orig_slug, $ext, $provider );
		$new_file  = $fs->get_feed_path( $new_slug, $ext, $provider );

		if ( ! file_exists( $orig_file ) || $orig_file === $new_file ) {
			return '';
		}

		$orig_real = realpath( $orig_file );
		if ( file_exists( $new_file ) && false !== $orig_real && realpath( $new_file ) === $orig_real ) {
			return '';
		}

		// Ensure target directory exists.
		$dir = dirname( $new_file );
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}

		return copy( $orig_file, $new_file ) ? $fs->get_feed_url( $new_slug, $ext, $provider ) : '';
	}

	/**
	 * Export feed configuration as a .wpf binary file.
	 *
	 * Produces a V5-compatible .wpf file containing the feed rules
	 * packed with metadata (version, filename, MD5 hash), compressed
	 * with gzdeflate. This format is importable by both V5 and V8.
	 *
	 * Sends raw binary response with download headers — bypasses
	 * the normal JSON REST response.
	 *
	 * @since 8.0.0
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response|void Downloads file or returns error.
	 */
	public function export_feed_config( \WP_REST_Request $request ) {
		$id = $request->get_param( 'id' );

		$feed_data = $this->find_feed_raw( $id );
		if ( ! $feed_data ) {
			return $this->error( __( 'Feed not found.', 'woo-feed' ), 404 );
		}

		$config = \CTXFeed\V8\Utility\Sanitizer::safe_unserialize( \CTXFeed\V8\Utility\Sanitizer::safe_unserialize( $feed_data['option_value'] ) );
		if ( ! is_array( $config ) || ! isset( $config['feedrules'] ) ) {
			return $this->error( __( 'Invalid feed configuration.', 'woo-feed' ), 400 );
		}

		$option_name = $feed_data['option_name'];
		$feed_slug   = str_replace( 'wf_feed_', '', $option_name );

		// Build .wpf binary — V5-compatible format.
		$file_name  = sprintf( '%s-%s.wpf', $feed_slug, time() );
		$compressed = $this->build_wpf_binary( $config['feedrules'], $file_name );

		// Send raw binary download — bypass REST JSON encoding.
		header( 'Pragma: public' );
		header( 'Expires: 0' );
		header( 'Cache-Control: must-revalidate, post-check=0, pre-check=0' );
		header( 'Cache-Control: private', false );
		header( 'Content-Type: application/force-download; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $file_name . '";' );
		header( 'Content-Transfer-Encoding: binary' );
		header( 'Content-Length: ' . strlen( $compressed ) );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary file download, not HTML: $compressed is the gzdeflate()d .wpf export body streamed under Content-Type: application/force-download. Escaping would corrupt the exported file byte-for-byte.
		echo $compressed;
		exit;
	}

	/**
	 * Build the V5-compatible .wpf binary for a feed's rules.
	 *
	 * Packs metadata (version, file name, MD5 of the feed JSON) followed by
	 * the feed rules into `pack('VA*VA*')` layout, then compresses with
	 * gzdeflate. This is the exact inverse of import_feed()'s decode path.
	 *
	 * Extracted from export_feed_config() (which ends in exit(), so it
	 * can't be exercised in-process) so the binary format is independently
	 * testable and the import/export round-trip can be verified.
	 *
	 * @since 8.0.0
	 *
	 * @param array  $feedrules Feed rules to serialize.
	 * @param string $file_name File name recorded in the metadata block.
	 * @return string Raw gzdeflate-compressed .wpf bytes.
	 */
	protected function build_wpf_binary( array $feedrules, string $file_name ): string {
		// A .wpf is a file people email and attach to tickets: never ship
		// the FTP/SFTP password (encrypted, or V5 plaintext) in it (CBT-708).
		// The importing site re-enters it; host/user/path stay.
		if ( isset( $feedrules['ftppassword'] ) ) {
			$feedrules['ftppassword'] = '';
		}
		$feed_json = wp_json_encode( $feedrules );
		$meta_json = wp_json_encode(
			array(
				'version'   => defined( 'WOO_FEED_FREE_VERSION' ) ? WOO_FEED_FREE_VERSION : '8.0.4',
				'file_name' => $file_name,
				'hash'      => md5( $feed_json ),
			) 
		);

		$bin = pack( 'VA*VA*', strlen( $meta_json ), $meta_json, strlen( $feed_json ), $feed_json );

		return gzdeflate( $bin, 9 );
	}

	/**
	 * Download the feed generation log file.
	 *
	 * Locates the log file via V5 CTX_WC_Log_Handler and sends it
	 * as a browser download. Falls back to scanning the log directory
	 * if the handler class is not available.
	 *
	 * @since 8.0.0
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response|void Downloads file or returns error.
	 */
	public function download_feed_log( \WP_REST_Request $request ) {
		$id = $request->get_param( 'id' );

		$feed_data = $this->find_feed_raw( $id );
		if ( ! $feed_data ) {
			return $this->error( __( 'Feed not found.', 'woo-feed' ), 404 );
		}

		$feed_slug = str_replace( 'wf_feed_', '', $feed_data['option_name'] );

		$log_dir = \CTXFeed\V8\Utility\LogDirGuard::dir();

		// 1. Try V8 per-feed log: {slug}.log (written by FeedLogger).
		$log_file_path = $log_dir . sanitize_file_name( $feed_slug ) . '.log';

		// 2. Fallback: glob scan for {slug}-*.log (legacy dated log format).
		// sanitize_file_name like the primary path above: the slug comes from
		// an existing wf_feed_ option so it should already be clean, but a
		// path-building input never goes into a filesystem pattern unsanitised
		// (defence in depth — the V5-era log download fell to exactly this
		// class of traversal).
		if ( empty( $log_file_path ) || ! file_exists( $log_file_path ) ) {
			if ( is_dir( $log_dir ) ) {
				$pattern = $log_dir . sanitize_file_name( $feed_slug ) . '-*.log';
				$files   = glob( $pattern );
				if ( ! empty( $files ) ) {
					usort(
						$files,
						function ( $a, $b ) {
							return filemtime( $b ) - filemtime( $a );
						} 
					);
					$log_file_path = $files[0];
				}
			}
		}

		if ( empty( $log_file_path ) || ! file_exists( $log_file_path ) ) {
			return $this->error( __( 'No log file found for this feed.', 'woo-feed' ), 404 );
		}

		$file_name = sprintf( '%s-%s-%s.log', sanitize_title( $feed_slug ), gmdate( 'Y-m-d' ), time() );

		// Send raw file download.
		header( 'Pragma: public' );
		header( 'Expires: 0' );
		header( 'Cache-Control: must-revalidate, post-check=0, pre-check=0' );
		header( 'Cache-Control: private', false );
		header( 'Content-Type: application/octet-stream; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $file_name . '";' );
		header( 'Content-Transfer-Encoding: binary' );
		header( 'Content-Length: ' . filesize( $log_file_path ) );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile, WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- Streams the plugin's own log file straight to the browser as an octet-stream download; reading it into a PHP string first (WP_Filesystem) would double the memory for no benefit.
		readfile( $log_file_path );
		exit;
	}

	/**
	 * Generate and return a feed report (JSON for modal).
	 *
	 * Creates a FeedReporter, generates the report (which also saves
	 * the .txt file), and returns structured JSON for the frontend modal.
	 *
	 * @since 8.0.0
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response
	 */
	public function get_feed_report( \WP_REST_Request $request ): \WP_REST_Response {
		$id = $request->get_param( 'id' );

		$feed = $this->find_feed( $id );
		if ( ! $feed ) {
			return $this->error( __( 'Feed not found.', 'woo-feed' ), 404 );
		}

		try {
			$reporter = new \CTXFeed\V8\Feed\FeedReporter();
			$report   = $reporter->generate( $feed['slug'], $feed );

			return $this->success( $report );
		} catch ( \Throwable $e ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Not debug code: this is the only record of a swallowed \Throwable. The REST response carries the message to the admin UI, but the file/line context needed to support a merchant is lost unless it reaches the PHP error log.
			error_log( '[CTXFeed V8] Report generation error: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine() );

			return $this->error(
				sprintf( 'Report generation failed: %s', $e->getMessage() ),
				500
			);
		}
	}

	/**
	 * Download the feed report .txt file.
	 *
	 * If the report file doesn't exist yet, generates it first.
	 *
	 * @since 8.0.0
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response|void Downloads file or returns error.
	 */
	public function download_feed_report( \WP_REST_Request $request ) {
		$id = $request->get_param( 'id' );

		$feed = $this->find_feed( $id );
		if ( ! $feed ) {
			return $this->error( __( 'Feed not found.', 'woo-feed' ), 404 );
		}

		$reporter  = new \CTXFeed\V8\Feed\FeedReporter();
		$file_path = $reporter->get_report_path( $feed['slug'] );

		// Generate report if file doesn't exist.
		if ( ! file_exists( $file_path ) ) {
			$reporter->generate( $feed['slug'], $feed );
		}

		if ( ! file_exists( $file_path ) ) {
			return $this->error( __( 'Unable to generate report file.', 'woo-feed' ), 500 );
		}

		$file_name = sanitize_title( $feed['slug'] ) . '-report-' . gmdate( 'Y-m-d' ) . '.txt';

		header( 'Pragma: public' );
		header( 'Expires: 0' );
		header( 'Cache-Control: must-revalidate, post-check=0, pre-check=0' );
		header( 'Cache-Control: private', false );
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $file_name . '";' );
		header( 'Content-Length: ' . filesize( $file_path ) );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile, WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- Streams the generated feed file straight to the browser as a download; reading it into a PHP string first (WP_Filesystem) would double the memory for a file that can be hundreds of megabytes.
		readfile( $file_path );
		exit;
	}

	/**
	 * Get feed generation status.
	 *
	 * V8 engine returns enriched progress with batch sizing, ETA,
	 * and timing data. V5 falls back to the simple transient check.
	 *
	 * @since 8.0.0
	 * @implements API-FRD-2.2
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response
	 */
	public function get_feed_status( \WP_REST_Request $request ): \WP_REST_Response {
		$id = $request->get_param( 'id' );

		// --- V8 Engine Path ---
		if ( defined( 'CTXFEED_V8_ACTIVE' ) && CTXFEED_V8_ACTIVE ) {
			return $this->get_feed_status_v8( $id );
		}

		// --- V5 Fallback ---
		$progress = get_transient( 'wf_feed_generating_' . $id );

		return $this->success(
			array(
				'status'  => $progress ? 'generating' : 'idle',
				'percent' => $progress ? (int) $progress : 100,
			) 
		);
	}

	/**
	 * V8 enriched feed generation status.
	 *
	 * Resolves FeedManager from the DI Container and returns full
	 * progress data including adaptive batch size, ETA, and timing.
	 *
	 * @since 8.0.0
	 * @implements API-FRD-2.2, FEED-FRD-2.2
	 *
	 * @param string $id Feed identifier (option_id or feed_name slug).
	 * @return \WP_REST_Response
	 */
	private function get_feed_status_v8( string $id ): \WP_REST_Response {
		// Resolve the feed_name from the ID (same lookup as generate_feed).
		$feed_data = $this->find_feed_raw( $id );
		if ( ! $feed_data ) {
			return $this->error( __( 'Feed not found.', 'woo-feed' ), 404 );
		}

		$option_name = $feed_data['option_name'];
		$feed_name   = str_replace( 'wf_feed_', '', $option_name );

		$container = \CTXFeed\V8\Core\Container::get_instance();

		if ( ! $container->has( 'feed.manager' ) ) {
			return $this->error( __( 'Feed manager not available.', 'woo-feed' ), 500 );
		}

		/** @var \CTXFeed\V8\Feed\FeedManager $manager */ // phpcs:ignore Generic.Commenting.DocComment.MissingShort -- Inline @var type annotation for IDE/static analysis, not a documentation block.
		$manager  = $container->resolve( 'feed.manager' );
		$progress = $manager->get_progress( $feed_name );

		// How long the admin may see NO movement before the run is presumed
		// dead: 1.5 × the batch time budget plus scheduling slack. Batches
		// heartbeat every few seconds, so a live run never gets near it.
		$budget = 300;
		if ( $container->has( 'feed.batch_calculator' ) ) {
			$calculator = $container->resolve( 'feed.batch_calculator' );
			if ( is_object( $calculator ) && method_exists( $calculator, 'time_budget_seconds' ) ) {
				$budget = (int) $calculator->time_budget_seconds();
			}
		}
		$progress['stale_after'] = (int) ceil( $budget * 1.5 ) + 30;

		return $this->success( $progress );
	}

	/**
	 * POST /feeds/{id}/run — browser-driven batch runner.
	 *
	 * Drives the feed's pending Action Scheduler batches synchronously (up to a
	 * wall-clock budget) and returns the updated progress. Lets generation
	 * complete on sites where WP-Cron / Action Scheduler isn't running (cron
	 * disabled, or a firewall/CDN blocking the loopback). A no-op unless the
	 * feed is actually generating, so it is safe to call repeatedly from the
	 * status poll loop.
	 *
	 * @since 8.0.2
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function run_feed_batches( \WP_REST_Request $request ): \WP_REST_Response {
		$id        = $request->get_param( 'id' );
		$feed_data = $this->find_feed_raw( $id );
		if ( ! $feed_data ) {
			return $this->error( __( 'Feed not found.', 'woo-feed' ), 404 );
		}

		$feed_name = str_replace( 'wf_feed_', '', $feed_data['option_name'] );
		$container = \CTXFeed\V8\Core\Container::get_instance();

		if ( ! $container->has( 'feed.manager' ) || ! $container->has( 'feed.scheduler' ) ) {
			return $this->error( __( 'Feed services not available.', 'woo-feed' ), 500 );
		}

		/** @var \CTXFeed\V8\Feed\FeedManager $manager */ // phpcs:ignore Generic.Commenting.DocComment.MissingShort -- Inline @var type annotation for IDE/static analysis, not a documentation block.
		$manager  = $container->resolve( 'feed.manager' );
		$progress = $manager->get_progress( $feed_name );
		$status   = isset( $progress['status'] ) ? (string) $progress['status'] : '';

		// Only drive an in-flight generation; a no-op otherwise (idempotent).
		if ( ! in_array( $status, array( 'pending', 'scheduled', 'generating', 'finalizing' ), true ) ) {
			return $this->success( $progress );
		}

		/** @var \CTXFeed\V8\Feed\FeedScheduler $scheduler */ // phpcs:ignore Generic.Commenting.DocComment.MissingShort -- Inline @var type annotation for IDE/static analysis, not a documentation block.
		$scheduler       = $container->resolve( 'feed.scheduler' );
		$ran             = $scheduler->run_pending_batches( $feed_name );
		$progress        = $manager->get_progress( $feed_name );
		$progress['ran'] = $ran;

		return $this->success( $progress );
	}

	/**
	 * Bulk actions on multiple feeds.
	 *
	 * Supports: delete, duplicate, auto_update_on, auto_update_off.
	 *
	 * @since 8.0.0
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response
	 */
	public function bulk_action( \WP_REST_Request $request ): \WP_REST_Response {
		$action = sanitize_text_field( $request->get_param( 'action' ) );
		$ids    = $request->get_param( 'ids' );

		if ( empty( $action ) || empty( $ids ) || ! is_array( $ids ) ) {
			return $this->error( __( 'Invalid bulk action request.', 'woo-feed' ), 400 );
		}

		// Optional per-feed names for the bulk duplicate ({ feedId: name }).
		$names = $request->get_param( 'names' );
		$names = is_array( $names ) ? $names : array();

		$results    = array();
		$duplicated = array();

		foreach ( $ids as $id ) {
			// A slug or an option_id (CBT-805: the list hands out slugs;
			// absint() turned every slug into 0).
			$id = is_scalar( $id ) ? sanitize_text_field( (string) $id ) : '';
			if ( '' === $id ) {
				continue;
			}

			switch ( $action ) {
				case 'delete':
					$feed_data = $this->find_feed_raw( $id );
					if ( $feed_data ) {
						$config    = \CTXFeed\V8\Utility\Sanitizer::safe_unserialize( \CTXFeed\V8\Utility\Sanitizer::safe_unserialize( $feed_data['option_value'] ) );
						$feed_slug = str_replace( 'wf_feed_', '', $feed_data['option_name'] );

						// Delete generated feed file if it exists — unless
						// another feed still writes it (CBT-835).
						$bulk_rules = is_array( $config ) && isset( $config['feedrules'] ) && is_array( $config['feedrules'] ) ? $config['feedrules'] : array();
						\CTXFeed\V8\Feed\SharedFeedFile::forget();
						if ( is_array( $config ) && ! empty( $config['url'] ) && empty( \CTXFeed\V8\Feed\SharedFeedFile::other_owners( $feed_slug, $bulk_rules ) ) ) {
							$upload_dir = wp_upload_dir();
							$file_path  = str_replace( $upload_dir['baseurl'], $upload_dir['basedir'], $config['url'] );
							if ( file_exists( $file_path ) ) {
								wp_delete_file( $file_path );
							}
						}

						// Cancel recurring before destroying the option so
						// Action Scheduler doesn't keep firing for a
						// missing config.
						$this->sync_feed_schedule( $feed_data['option_name'], array( 'status' => 0 ) );

						// Its run, held copies and wait go too (CBT-807).
						$this->stop_deleted_feed( $feed_slug );
						delete_option( $feed_data['option_name'] );
						delete_option( 'wf_config' . $feed_slug );
						( new \CTXFeed\V8\Utility\FeedLogger() )->delete( $feed_slug );
						$results[] = true;
					}
					break;

				case 'duplicate':
					$feed_data = $this->find_feed_raw( $id );
					if ( $feed_data ) {
						$config = \CTXFeed\V8\Utility\Sanitizer::safe_unserialize( \CTXFeed\V8\Utility\Sanitizer::safe_unserialize( $feed_data['option_value'] ) );
						if ( is_array( $config ) && isset( $config['feedrules'] ) ) {
							$orig_slug = str_replace( 'wf_feed_', '', $feed_data['option_name'] );
							$rules     = $config['feedrules'];

							// Use the name the user typed for this feed in the
							// bulk dialog; empty falls back to orig-copy(-N).
							$custom_name = isset( $names[ $id ] ) ? sanitize_text_field( (string) $names[ $id ] ) : '';

							$identity = self::build_duplicate_identity(
								$custom_name,
								$orig_slug,
								(string) ( $rules['filename'] ?? '' ),
								self::slug_taken_predicate( $rules )
							);
							$new_slug = $identity['slug'];

							$new_config                          = $config;
							$new_config['feedrules']['filename'] = $identity['filename'];
							$new_config['url']                   = '';
							$new_config['last_updated']          = '';

							update_option( 'wf_config' . $new_slug, $new_config['feedrules'], false );
							update_option( 'wf_feed_' . $new_slug, $new_config, false );

							// Copy the existing generated file so the copy's URL
							// serves immediately (nested V5 layout).
							$copied_url = self::copy_feed_file( $rules, $orig_slug, $new_slug );
							if ( '' !== $copied_url ) {
								$new_config['url'] = $copied_url;
								update_option( 'wf_feed_' . $new_slug, $new_config, false );
							}

							// Bulk duplicate does NOT auto-regenerate each copy:
							// the original's generated file is copied above so the
							// copy serves immediately, and regenerating many feeds
							// at once would queue a long, lock-contended run. The
							// user regenerates a copy on demand from the list.

							$duplicated[] = $new_slug;
							$results[]    = true;
						}
					}
					break;

				case 'auto_update_on':
				case 'auto_update_off':
					$feed_data = $this->find_feed_raw( $id );
					if ( $feed_data ) {
						$config = \CTXFeed\V8\Utility\Sanitizer::safe_unserialize( \CTXFeed\V8\Utility\Sanitizer::safe_unserialize( $feed_data['option_value'] ) );
						if ( is_array( $config ) ) {
							$config['status'] = ( 'auto_update_on' === $action ) ? 1 : 0;
							$results[]        = update_option( $feed_data['option_name'], $config, false );

							// Reconcile recurring action — on registers, off
							// cancels AND purges the feed's queued runs.
							$this->sync_feed_schedule( $feed_data['option_name'], $config, 'auto_update_off' === $action );
						}
					}
					break;
			}
		}

		return $this->success(
			array(
				'action'     => $action,
				'processed'  => count( $results ),
				'duplicated' => $duplicated,
			)
		);
	}

	/**
	 * Whether this request should auto-start a one-time generation on save.
	 *
	 * Defaults to true (V5 parity + API / MCP clients rely on it). The React
	 * admin's "Save & generate" sends autoGenerate=false: it navigates to the
	 * feed list and triggers the regenerate there (with a progress bar), so
	 * the save itself must not also start a background run — a second run
	 * double-schedules and, for large async feeds, clobbers the batches.
	 *
	 * @since 8.0.0
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return bool
	 */
	private function request_wants_auto_generate( \WP_REST_Request $request ): bool {
		$auto = $request->get_param( 'autoGenerate' );
		if ( null === $auto ) {
			return true;
		}
		return false !== filter_var( $auto, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
	}

	/**
	 * Auto-start a one-time generation after a feed is created, saved, or
	 * duplicated — V5 parity, where saving a feed built it immediately. This is
	 * separate from the recurring auto-update schedule (which stays off until
	 * toggled). Filterable so it can be disabled site-wide.
	 *
	 * @since 8.0.0
	 *
	 * @param string $feed_name Feed slug.
	 * @param string $context   'create' | 'update' | 'duplicate'.
	 * @return string[] Validation reasons that blocked generation (CBT-583);
	 *                  empty when generation was scheduled or disabled.
	 */
	private function maybe_auto_generate( string $feed_name, string $context ): array {
		/**
		 * Filter whether saving a feed auto-starts a one-time generation.
		 *
		 * @since 8.0.0
		 *
		 * @param bool   $enabled   Default true (V5 parity).
		 * @param string $feed_name Feed slug.
		 * @param string $context   create|update|duplicate.
		 */
		if ( apply_filters( 'ctxfeed_feed_auto_generate_on_save', true, $feed_name, $context ) ) {
			return $this->schedule_generation_for( $feed_name );
		}

		return array();
	}

	/**
	 * Schedule feed generation for a slug, swallowing errors.
	 *
	 * Best-effort variant of generate_feed_v8()'s scheduling used inside
	 * bulk loops — one feed's scheduling failure must not abort the rest.
	 *
	 * CBT-583 (BUG-0084/BUG-0089): this path used to skip FeedValidator
	 * entirely, so an API-created feed with zero mappings (or the CT2
	 * family's unsettable-via-API markup) auto-generated into a garbage
	 * file that reported status "completed". It now runs the SAME
	 * validator gate generate_feed_v8() runs: an invalid config schedules
	 * nothing, its status is recorded as 'invalid' with the reasons (so
	 * ctxfeed-get-feed-status reflects reality), and the reasons are
	 * returned for the create/update response's warnings array.
	 *
	 * CBT-807: while CTX Feed Pro (or CTX Feed's compatibility layer) is
	 * being updated or could not start, generation is skipped and the
	 * "plugin updating" message is returned the same way — the feed is NOT
	 * marked invalid.
	 *
	 * @since 8.0.0
	 *
	 * @param string $feed_name Feed slug identifier.
	 * @return string[] Reasons that BLOCKED generation — validation errors,
	 *                  or the plugin-updating message (empty when generation
	 *                  was scheduled, auto-generate is unavailable, or a
	 *                  non-validation failure occurred).
	 */
	private function schedule_generation_for( string $feed_name ): array {
		try {
			$container = \CTXFeed\V8\Core\Container::get_instance();
			if ( ! $container->has( 'feed.scheduler' ) ) {
				return array();
			}

			$config = \CTXFeed\V8\Core\Config::from_feed_name( $feed_name );
			if ( ! $config ) {
				return array();
			}

			// CTX Feed Pro (or CTX Feed's compatibility layer) is not ready:
			// the save stands, generation is skipped with the reason as the
			// response warning — never marked invalid, never queued (CBT-807).
			$updating = $this->plugin_updating_error();
			if ( null !== $updating ) {
				return array( $updating->get_error_message() );
			}

			if ( $container->has( 'feed.validator' ) ) {
				$validation = $container->resolve( 'feed.validator' )->validate( $config );
				if ( empty( $validation['valid'] ) ) {
					$reasons = array_map( 'strval', (array) ( $validation['errors'] ?? array() ) );
					$this->mark_feed_invalid( $feed_name, $reasons );
					return $reasons;
				}
			}

			$result = $container->resolve( 'feed.scheduler' )->schedule_generation( $feed_name, $config );
			if ( is_wp_error( $result ) && 'ctxfeed_plugin_updating' === $result->get_error_code() ) {
				return array( $result->get_error_message() );
			}
		} catch ( \Throwable $e ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Only record of a swallowed scheduling failure inside the bulk loop; the feed still exists and can be regenerated manually.
			error_log( '[CTXFeed V8] bulk duplicate generation scheduling failed for ' . $feed_name . ': ' . $e->getMessage() );
		}

		return array();
	}

	/**
	 * Record that a feed's configuration failed validation (CBT-583).
	 *
	 * Overwrites any prior progress (including a stale 'completed' from a
	 * run before the config was known to be broken) with status 'invalid'
	 * and the human-readable reasons, so every status surface tells the
	 * truth until the config is fixed and a new run starts.
	 *
	 * @since 8.0.21
	 *
	 * @param string   $feed_name Feed slug identifier.
	 * @param string[] $reasons   Validator error strings.
	 * @return void
	 */
	private function mark_feed_invalid( string $feed_name, array $reasons ): void {
		try {
			$container = \CTXFeed\V8\Core\Container::get_instance();
			if ( ! $container->has( 'feed.manager' ) ) {
				return;
			}
			$container->resolve( 'feed.manager' )->update_progress(
				$feed_name,
				array(
					'current'         => 0,
					'total'           => 0,
					'status'          => 'invalid',
					'invalid_reasons' => $reasons,
				)
			);
		} catch ( \Throwable $e ) {
			// Status bookkeeping must never break the save itself.
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Only record of the swallowed bookkeeping failure.
			error_log( '[CTXFeed V8] could not record invalid feed status for ' . $feed_name . ': ' . $e->getMessage() );
		}
	}

	/**
	 * Compose the response warning for a validation-blocked auto-generation.
	 *
	 * @since 8.0.21
	 *
	 * @param string[] $reasons Validator error strings (may be empty).
	 * @return string[] Zero-or-one composed warning strings.
	 */
	private function generation_skip_warnings( array $reasons ): array {
		if ( empty( $reasons ) ) {
			return array();
		}

		return array(
			sprintf(
				/* translators: %s: semicolon-separated validation problems. */
				__( 'Saved, but automatic generation was skipped — this feed cannot generate yet: %s', 'woo-feed' ),
				implode( '; ', $reasons )
			),
		);
	}

	// =====================================================================
	// Template / channel list endpoints.
	// =====================================================================

	/**
	 * Get all available merchant templates (grouped).
	 *
	 * @since 8.0.0
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response
	 */
	public function get_templates( \WP_REST_Request $request ): \WP_REST_Response { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- $request is required by the REST callback signature.
		$channels = DropdownRegistry::get_channels();

		$data = array();
		foreach ( $channels as $group ) {
			$group_name = $group['optionGroup'] ?? '';
			$options    = $group['options'] ?? array();
			foreach ( $options as $key => $label ) {
				$data[ $key ] = array(
					'label'        => $label,
					'group'        => $group_name,
					// Whether the category-mapping editor can SEARCH a channel
					// taxonomy for this template; false = free-text mapping
					// (CBT-596, V5 parity).
					'has_taxonomy' => CategoryMappingEndpoint::has_taxonomy( (string) $key ),
				);
			}
		}

		return $this->success( $data );
	}

	/**
	 * Get template info (supported file types, docs, video) for a merchant.
	 *
	 * @since 8.0.0
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response
	 */
	public function get_template_info( \WP_REST_Request $request ): \WP_REST_Response {
		$template = $request->get_param( 'template' );

		$info = TemplateInfo::get( $template );

		// Attach the resolved channel-logo URL (empty string when the channel
		// has no bundled logo) so the Make Feed header / Channel-info rail can
		// show the brand mark without building URLs client-side.
		$info['logo'] = TemplateInfo::logo_url( (string) $template );

		return $this->success(
			array(
				'template' => $template,
				'info'     => $info,
			)
		);
	}

	// =====================================================================
	// Helper methods.
	// =====================================================================

	/**
	 * Build V5-compatible feedrules array from React form data.
	 *
	 * The Make Feed UI stores rules as row objects:
	 *   [ { mattribute, prefix, type, attribute, default, suffix, output_type, limit } ]
	 *
	 * V5 expects parallel arrays:
	 *   { mattributes: [...], prefix: [...], type: [...], attributes: [...], ... }
	 *
	 * @since 8.0.0
	 *
	 * @param array  $form                The makeFeedForm object.
	 * @param array  $rules               The feedRules row array.
	 * @param array  $filter_options      Simple filter toggles keyed by V5 filter key ('yes'/'no').
	 * @param array  $post_status         Product post statuses to include, as slugs.
	 * @param array  $categories          Product category slugs to include or exclude.
	 * @param array  $product_ids         Product IDs to include or exclude.
	 * @param array  $filter_mode         'include'/'exclude' mode keyed by post_status, categories, product_ids.
	 * @param array  $number_format       Price formatting: decimals, decimal_separator, thousand_separator.
	 * @param array  $campaign_parameters UTM parameters for the Campaign URL Builder.
	 * @param array  $string_replace      Search/replace rows applied to attribute output.
	 * @param string $shipping_country    Shipping country scope: 'feed', 'all', or '' for the store default.
	 * @param string $tax_country         Tax country scope: 'feed', 'all', or '' for the store default.
	 * @param array  $ftp                 Remote transport settings (enabled, protocol, mode, host, port, username, password, path).
	 * @param array  $existing_feedrules  Previously saved feedrules; used to keep the stored FTP password when the form sends a masked value. Empty on create.
	 * @param array  $advanced_filter     Advanced filter groups from the query builder.
	 * @param string $composite_price     Composite product price mode (V5 key): 'parent_product_price' | 'all_product_price' | ''.
	 * @return array V5-compatible feedrules.
	 */
	private function build_feedrules_from_form(
		array $form,
		array $rules,
		array $filter_options = array(),
		array $post_status = array(),
		array $categories = array(),
		array $product_ids = array(),
		array $filter_mode = array(),
		array $number_format = array(),
		array $campaign_parameters = array(),
		array $string_replace = array(),
		string $shipping_country = '',
		string $tax_country = '',
		array $ftp = array(),
		array $existing_feedrules = array(),
		array $advanced_filter = array(),
		string $composite_price = ''
	): array {
		// Build parallel arrays from row objects.
		$mattributes = array();
		$prefixes    = array();
		$types       = array();
		$attributes  = array();
		$defaults    = array();
		$suffixes    = array();
		$output_type = array();
		$limits      = array();

		foreach ( $rules as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$mattributes[] = isset( $row['mattribute'] ) ? sanitize_text_field( $row['mattribute'] ) : '';
			// prefix / suffix use the whitespace-preserving sanitizer so
			// customer-typed decorators like "Brand: " (trailing space) or
			// " USD" (leading space) survive the save round-trip.
			// sanitize_text_field would trim them, producing a dashed-on
			// value with no visual separator. PROD-FRD-10.12.
			$prefixes[] = Sanitizer::preserve_whitespace( $row['prefix'] ?? '' );
			$types[]    = isset( $row['type'] ) ? sanitize_text_field( $row['type'] ) : 'attribute';
			// Attribute codes keep their %HH octets (CBT-812): a non-Latin
			// local attribute is stored as `wf_attr_%d1%80…`, and
			// sanitize_text_field() deleted the octets, so the column came
			// back empty after the next save.
			$attributes[] = isset( $row['attribute'] ) ? Sanitizer::attribute_code( $row['attribute'] ) : '';
			// Free Text / default values may contain HTML (#68913):
			// sanitize_text_field stripped every tag on save, so markup a
			// customer typed never reached generation. rich_text keeps the
			// wp_kses_post-safe tag set and strips XSS vectors; templates
			// escape/CDATA the value again at render.
			// text_value (CBT-607): kses alone stored `>` / `&` as entities.
			$defaults[] = isset( $row['default'] ) ? Sanitizer::text_value( $row['default'] ) : '';
			$suffixes[] = Sanitizer::preserve_whitespace( $row['suffix'] ?? '' );
			// V5-parity multiselect: each row stores an ARRAY of output-type
			// codes (['2','12']). Accept the array, a comma-joined string, or
			// a bare code and whitelist to the known 1–24 set. NOT
			// sanitize_text_field — that would flatten the array. PROD-FRD-10.11.
			$output_type[] = self::sanitize_output_type( $row['output_type'] ?? array( '1' ) );
			$limits[]      = isset( $row['limit'] ) ? sanitize_text_field( $row['limit'] ) : '';
		}

		// V5 parity: `feedCurrency` is never stored empty. When no
		// multi-currency plugin is active the V5 feed editor submitted the
		// store's WooCommerce currency through a hidden input
		// (V5/src/.../FeedContentSettings.js:983-984); mirror that fallback
		// so compat shims comparing `$config->get_feed_currency()` against
		// the active currency never see ''.
		$feed_currency = sanitize_text_field( $form['currency'] ?? '' );
		if ( '' === $feed_currency && function_exists( 'get_woocommerce_currency' ) ) {
			$feed_currency = get_woocommerce_currency();
		}

		$feedrules = array(
			'provider'          => sanitize_text_field( $form['template'] ?? '' ),
			'filename'          => sanitize_text_field( $form['fileName'] ?? '' ),
			'feedType'          => sanitize_text_field( $form['fileType'] ?? 'xml' ),
			// CSV/TSV/TXT column separator + field enclosure (V5 keys, decoded
			// by Config::get_delimiter()/get_enclosure() + CSVTemplate). NOT
			// run through sanitize_text_field — it would strip the tab / space
			// delimiter and the "None" (space) enclosure to empty; a value
			// whitelist keeps them exact and matches V5's stored payload.
			'delimiter'         => self::sanitize_csv_delimiter( $form['delimiter'] ?? ',' ),
			'enclosure'         => self::sanitize_csv_enclosure( $form['enclosure'] ?? 'double' ),
			// Opt-in UTF-8 BOM for delimited feeds (Excel). 'yes'/'no'.
			'csv_bom'           => ( 'yes' === ( $form['csvBom'] ?? '' ) ) ? 'yes' : 'no',
			'feed_country'      => sanitize_text_field( $form['country'] ?? '' ),
			'feedCurrency'      => $feed_currency,
			// Feed language (V5 key: `feedLanguage`) — consumed by the
			// WPML/Polylang/TranslatePress compat shims at batch start via
			// `$config->get_feed_language()`. Empty when no multilingual
			// plugin is active (the UI renders no Language select then).
			'feedLanguage'      => sanitize_text_field( $form['feedLanguage'] ?? '' ),
			// Vendor feed (V5 key: `vendors`, CBT-753) — the Feed settings
			// "Vendors" selector (multi-vendor plugins only). A list of vendor
			// user ids; ProductQuery limits the feed to their products.
			// Was dropped on save, so vendor feeds exported every vendor.
			'vendors'           => self::sanitize_vendor_ids( $form['vendors'] ?? array() ),
			// CBT-584 (BUG-0085): persist the UI's default when the API omits
			// or blanks the field. The UI form REQUIRES a choice, so '' can
			// only come from an API/MCP caller — it used to persist verbatim,
			// generating correctly (ProductQuery normalizes blank to 'y') but
			// rendering the edit screen's required dropdown as unset. An
			// explicit choice, including 'n', persists untouched.
			'is_variations'     => ( '' === sanitize_text_field( $form['includeVariations'] ?? '' ) )
				? 'y'
				: sanitize_text_field( $form['includeVariations'] ),
			// Variation strategy keys (V5: `variable_price` /
			// `variable_quantity`) — which variation's price/quantity a
			// VARIABLE (parent) row reports when `is_variations` is 'n' or
			// 'both'. V5's editor always persisted both keys, defaulting to
			// 'first' (V5/Feed/FeedRules.php:54-55, V5/src/data/makeFeed.js),
			// so an absent/empty form value stores 'first' — never ''.
			'variable_price'    => $this->sanitize_variation_strategy( $form['variablePrice'] ?? '' ),
			'variable_quantity' => $this->sanitize_variation_strategy( $form['variableQuantity'] ?? '' ),
			// Image size (CBT-872) — the Feed settings "Image size" select.
			// ImageResolver sizes every image attribute by it. Not
			// whitelisted: sizes are whatever the site registers, and an
			// unknown one falls back to the original in WordPress itself.
			'image_size'        => sanitize_text_field( $form['imageSize'] ?? '' ) ?: 'full', // phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- "the sanitized value, or the default when it sanitizes to empty", as the wrapper keys below.
			// Feed sort (V5 "Sort feed by") — consumed by ProductQuery::resolve_sort(),
			// which whitelists the value, so an unknown one is a harmless no-op.
			'feed_sort'         => sanitize_text_field( $form['feedSort'] ?? '' ),
			'feed_sort_order'   => sanitize_text_field( $form['feedSortOrder'] ?? '' ),
			// Custom Template 1 XML skeleton (V5 keys, Config.php:976-980):
			// <itemsWrapper> wraps the file, <itemWrapper> wraps each
			// product, extraHeader lines are appended after the XML
			// declaration (XMLTemplate consumes all three). V5 never stored
			// the wrappers empty — defaults 'products' / 'product'.
			// phpcs:disable Universal.Operators.DisallowShortTernary.Found -- The short ternary is deliberate: spelling it out would call sanitize_text_field() twice on the same value, re-running the `sanitize_text_field` filter chain. The intent — "the sanitized value, or the V5 default when it sanitizes to empty" — is exactly what ?: expresses.
			'itemsWrapper'      => sanitize_text_field( $form['itemsWrapper'] ?? '' ) ?: 'products',
			'itemWrapper'       => sanitize_text_field( $form['itemWrapper'] ?? '' ) ?: 'product',
			// phpcs:enable Universal.Operators.DisallowShortTernary.Found
			// Raw like feed_config_custom2 below — header lines are XML
			// markup (namespaces, processing instructions); a text-field
			// sanitize would strip them.
			'extraHeader'       => wp_unslash( (string) ( $form['extraHeader'] ?? '' ) ),
			'cron'              => sanitize_text_field( $form['intervalTime'] ?? '' ),
			// Minute intervals (Pro): the m5/m15/m30/m45 picker codes persist
			// as SECONDS in update_interval — resolve_interval()'s highest-
			// precedence source — mapped by the Pro Scheduling engine through
			// ctxfeed_update_interval_seconds (CBT-653). Hour codes (and free)
			// write '' so a feed switched back to hours is not stuck on the
			// stale minute value.
			'update_interval'   => self::minute_interval_seconds( (string) ( $form['intervalTime'] ?? '' ), $form ),
			'mattributes'       => $mattributes,
			'prefix'            => $prefixes,
			'type'              => $types,
			'attributes'        => $attributes,
			'default'           => $defaults,
			'suffix'            => $suffixes,
			'output_type'       => $output_type,
			'limit'             => $limits,
		);

		// Custom Template 2 (XML) user-authored template body. The React
		// editor only renders this textarea for the custom2-merchant family
		// (custom2/admarkt/yandex_xml/glami) so non-Custom2 feeds will pass
		// an empty string. Persist it verbatim — V5 stripped backslashes
		// at *render* time (see FeedRules.php:130) so we don't sanitize
		// the body here beyond `wp_unslash` to undo the WP-injected slashes.
		// PROD-FRD-10.6.
		if ( isset( $form['feedConfigCustom2'] ) ) {
			$feedrules['feed_config_custom2'] = wp_unslash( (string) $form['feedConfigCustom2'] );
		}

		// Merge Yes/No radio filter options (V5-compatible keys).
		//
		// Values stored as PHP booleans to match V5 storage format exactly —
		// V5 uses isset($cfg[$key]) && $cfg[$key] truthy checks, so storing
		// 'no' as a string would incorrectly evaluate as truthy (non-empty
		// string). Booleans avoid this bug and stay compatible with V5's
		// frontend too.
		$allowed_filter_keys = array(
			'is_backorder',
			'is_outOfStock',
			'product_visibility',
			'outofstock_visibility',
			'is_emptyDescription',
			'is_emptyImage',
			'is_emptyPrice',
		);

		foreach ( $allowed_filter_keys as $key ) {
			$raw               = isset( $filter_options[ $key ] ) ? $filter_options[ $key ] : 'no';
			$feedrules[ $key ] = $this->normalise_yes_no_to_bool( $raw );
		}

		// Product Status / Categories / Product IDs + per-field include-exclude mode.
		// V5 keys: post_status (array of slugs), categories (array of slugs),
		// product_ids (array of ints), filter_mode (object keyed by field).
		$feedrules['post_status'] = array_values(
			array_filter(
				array_map( 'sanitize_text_field', (array) $post_status ),
				static function ( $s ) {
					return '' !== $s;
				}
			) 
		);

		$feedrules['categories'] = array_values(
			array_filter(
				array_map( 'sanitize_title', (array) $categories ),
				static function ( $s ) {
					return '' !== $s;
				}
			) 
		);

		$feedrules['product_ids'] = array_values(
			array_filter(
				array_map( 'absint', (array) $product_ids ),
				static function ( $id ) {
					return $id > 0;
				}
			) 
		);

		$mode_fields = array( 'post_status', 'categories', 'product_ids' );
		$safe_mode   = array();
		foreach ( $mode_fields as $field ) {
			$raw_mode            = isset( $filter_mode[ $field ] ) ? sanitize_text_field( $filter_mode[ $field ] ) : 'include';
			$safe_mode[ $field ] = in_array( $raw_mode, array( 'include', 'exclude' ), true ) ? $raw_mode : 'include';
		}
		$feedrules['filter_mode'] = $safe_mode;

		// Number Format (V5 keys: decimals, decimal_separator, thousand_separator).
		// Stored as strings to preserve V5 behaviour and allow empty values
		// which mean "use WooCommerce defaults".
		$feedrules['decimals']           = isset( $number_format['decimals'] )
			? sanitize_text_field( $number_format['decimals'] )
			: '';
		$feedrules['decimal_separator']  = isset( $number_format['decimal_separator'] )
			? sanitize_text_field( $number_format['decimal_separator'] )
			: '';
		$feedrules['thousand_separator'] = isset( $number_format['thousand_separator'] )
			? self::sanitize_thousand_separator( $number_format['thousand_separator'] )
			: '';

		// Campaign URL Builder (V5 key: campaign_parameters).
		$utm_keys   = array( 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content' );
		$utm_params = array();
		foreach ( $utm_keys as $utm_key ) {
			$utm_params[ $utm_key ] = isset( $campaign_parameters[ $utm_key ] )
				? sanitize_text_field( $campaign_parameters[ $utm_key ] )
				: '';
		}
		$feedrules['campaign_parameters'] = $utm_params;

		// String Replace (V5 key: str_replace).
		// Array of { subject, search, replace } rows. Drop fully-empty rows
		// (where subject is blank) since they produce no-op at generation.
		$safe_str_replace = array();
		foreach ( $string_replace as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			// The subject is an attribute code — keep its %HH octets (CBT-812).
			$subject = isset( $row['subject'] ) ? Sanitizer::attribute_code( $row['subject'] ) : '';
			if ( '' === $subject ) {
				continue;
			}
			// CBT-585: per-rule matching mode — 'literal' | 'regex', or ''
			// for the V5-legacy slash-detect behavior existing configs rely
			// on. Validated upstream by string_replace_shape_error().
			$mode = isset( $row['mode'] ) ? sanitize_text_field( $row['mode'] ) : '';

			$safe_str_replace[] = array(
				'subject' => $subject,
				'mode'    => in_array( $mode, array( 'literal', 'regex' ), true ) ? $mode : '',
				// search/replace must PRESERVE whitespace and Unicode:
				// customers commonly want to match/replace patterns like
				// ", " (comma+space) or "\n" — sanitize_textarea_field
				// trims leading/trailing whitespace and collapses runs of
				// tabs/spaces, which silently ate the space in ", " and
				// broke the observed feed. Custom sanitizer strips only
				// HTML tags + null bytes, keeping every other byte intact
				// (including emoji, leading/trailing whitespace, tabs,
				// and multi-space runs). PROD-FRD-10.9.
				'search'  => self::sanitize_str_replace_pattern( $row['search'] ?? '' ),
				'replace' => self::sanitize_str_replace_pattern( $row['replace'] ?? '' ),
			);
		}
		$feedrules['str_replace'] = $safe_str_replace;

		// Advanced (Pro) filter — nested groups in / V5-compat flat out.
		//
		// UI sends a 2-level tree:
		// advancedFilter = {
		// groups: [{
		// base_operator: 'AND'|'OR',           // joins this group with the previous
		// base_filters: [{
		// attribute, condition, compare,
		// operator: 'AND'|'OR',              // joins this sub with previous within group
		// }, ...],
		// }, ...],
		// filterType: 1 | 2,                     // global default joiner (1=OR, 2=AND)
		// }
		//
		// We flatten to V5's parallel arrays (fattribute / condition /
		// filterCompare / concatType + filterType) so 70K+ Pro feeds and
		// the V8/Filter/AdvanceFilter engine both keep working unchanged.
		// Group structure is persisted alongside in `_filter_groups`
		// (V8-only metadata, ignored by the filter engine) so the user's
		// visual grouping survives save / reload.
		//
		// Flattening rule (V5 evaluates left-to-right flat):
		// - First sub of group 0: V5 ignores its concatType; we still
		// write the sub's own operator for consistency.
		// - Subsequent subs within a group: concatType = sub.operator
		// - First sub of a non-first group: concatType = group.base_operator
		// - Subsequent subs of that group: concatType = sub.operator.
		$advance_groups = isset( $advanced_filter['groups'] ) && is_array( $advanced_filter['groups'] )
			? $advanced_filter['groups']
			: array();
		$valid_ops      = array( '==', '!=', '>=', '<=', '>', '<', 'contains', 'nContains', 'between' );
		$valid_concat   = array( 'AND', 'OR' );

		$f_attrs      = array();
		$f_conditions = array();
		$f_compares   = array();
		$f_concats    = array();
		$group_meta   = array();

		foreach ( $advance_groups as $group_idx => $group ) {
			if ( ! is_array( $group ) ) {
				continue;
			}
			$group_op = isset( $group['base_operator'] ) ? strtoupper( (string) $group['base_operator'] ) : 'AND';
			if ( ! in_array( $group_op, $valid_concat, true ) ) {
				$group_op = 'AND';
			}
			$subs = isset( $group['base_filters'] ) && is_array( $group['base_filters'] )
				? $group['base_filters']
				: array();

			$accepted_in_group = 0;
			foreach ( $subs as $sub ) {
				if ( ! is_array( $sub ) ) {
					continue;
				}
				// Attribute code: %HH octets kept (CBT-812).
				$attribute = isset( $sub['attribute'] ) ? Sanitizer::attribute_code( $sub['attribute'] ) : '';
				if ( '' === $attribute ) {
					continue; // Drop empty rows — they'd reject every product.
				}
				$op = isset( $sub['condition'] ) ? (string) $sub['condition'] : '';
				if ( ! in_array( $op, $valid_ops, true ) ) {
					continue; // Unknown operator — skip rather than store junk.
				}
				// The compare value is literal text the filter matches
				// against (`100%Baumwolle`, `Size%20XL`, `<8 hours`):
				// byte-preserving like other literals (CBT-586), trimmed as
				// before (CBT-812).
				$compare = isset( $sub['compare'] ) ? trim( Sanitizer::preserve_whitespace( $sub['compare'] ) ) : '';
				// A blank compare is incomplete for every operator except
				// == / != ("is empty" / "is not empty", real rules): dropped,
				// as the editor says ("incomplete and ignored"). Blank contains
				// depended on the PHP version (CBT-821 J2); a blank between
				// rejected EVERY product and a blank < every product with a
				// value (CBT-839). Pro skips such rows that are already
				// stored; they are never rewritten in bulk.
				if ( '' === $compare && ! in_array( $op, array( '==', '!=' ), true ) ) {
					continue;
				}
				$sub_concat = isset( $sub['operator'] ) ? strtoupper( (string) $sub['operator'] ) : 'AND';
				if ( ! in_array( $sub_concat, $valid_concat, true ) ) {
					$sub_concat = 'AND';
				}

				// First accepted sub of a non-first group inherits the
				// group's base_operator. All other rows use the sub's own
				// operator.
				$concat_for_v5 = ( 0 === $accepted_in_group && $group_idx > 0 )
					? $group_op
					: $sub_concat;

				$f_attrs[]      = $attribute;
				$f_conditions[] = $op;
				$f_compares[]   = $compare;
				$f_concats[]    = $concat_for_v5;
				++$accepted_in_group;
			}

			if ( $accepted_in_group > 0 ) {
				$group_meta[] = array(
					'size'          => $accepted_in_group,
					'base_operator' => $group_op,
				);
			}
		}

		$feedrules['fattribute']    = $f_attrs;
		$feedrules['condition']     = $f_conditions;
		$feedrules['filterCompare'] = $f_compares;
		$feedrules['concatType']    = $f_concats;
		// V8-only metadata: lets the UI rebuild the user's visual grouping
		// on the next edit. V5 / V8 AdvanceFilter ignore this key.
		$feedrules['_filter_groups'] = $group_meta;
		// V5 filterType (int): 1 = OR default, 2 = AND default. Anything
		// else falls back to 2 to match V5's installer default.
		$f_type                  = isset( $advanced_filter['filterType'] ) ? (int) $advanced_filter['filterType'] : 2;
		$feedrules['filterType'] = ( 1 === $f_type ) ? 1 : 2;

		// Shipping / Tax country scope (V5 keys). Only 'feed' or 'all' are
		// accepted values; anything else is ignored (empty falls back to
		// the global allow_all_shipping setting at generation time).
		$feedrules['shipping_country'] = in_array( $shipping_country, array( 'feed', 'all' ), true )
			? $shipping_country
			: '';
		$feedrules['tax_country']      = in_array( $tax_country, array( 'feed', 'all' ), true )
			? $tax_country
			: '';

		// Composite product price (V5 key, Pro; CBT-654). The Pro composite
		// shims act only on 'all_product_price'; anything else is base price.
		$feedrules['composite_price'] = self::sanitize_composite_price( $composite_price );

		// FTP / SFTP upload settings (V5 feedrules keys).
		// Passwords are encrypted at rest via V8 Encryptor. Empty password
		// from the UI means "keep the existing one" — important so users
		// editing a feed don't have to re-enter their password every save.
		$feedrules['ftpenabled'] = ! empty( $ftp['enabled'] ) ? 1 : 0;
		$feedrules['ftporsftp']  = ( isset( $ftp['protocol'] ) && 'sftp' === $ftp['protocol'] ) ? 'sftp' : 'ftp';
		$feedrules['ftpmode']    = ( isset( $ftp['mode'] ) && 'active' === $ftp['mode'] ) ? 'active' : 'passive';
		$feedrules['ftphost']    = isset( $ftp['host'] ) ? sanitize_text_field( $ftp['host'] ) : '';
		$feedrules['ftpport']    = isset( $ftp['port'] ) ? sanitize_text_field( (string) $ftp['port'] ) : '';
		$feedrules['ftpuser']    = isset( $ftp['username'] ) ? sanitize_text_field( $ftp['username'] ) : '';
		$feedrules['ftppath']    = isset( $ftp['path'] ) ? sanitize_text_field( $ftp['path'] ) : '';

		// Saving SFTP settings accepts the server's current host key — the
		// way a merchant confirms a legitimately reinstalled server after an
		// upload stopped on a key change (CBT-711). A network attacker can't
		// save feeds, so trust-on-first-use still protects the password.
		if ( 'sftp' === $feedrules['ftporsftp'] && '' !== $feedrules['ftphost'] && class_exists( '\\CTXFeed\\V8\\Utility\\FTP\\SftpHostKeys' ) ) {
			\CTXFeed\V8\Utility\FTP\SftpHostKeys::forget( (string) preg_replace( '#^[a-z][a-z0-9+.\-]*://#i', '', $feedrules['ftphost'] ), (int) $feedrules['ftpport'] );
		}

		$incoming_password = isset( $ftp['password'] ) ? (string) $ftp['password'] : '';
		if ( '' !== $incoming_password ) {
			$encryptor                = new \CTXFeed\V8\Utility\Encryptor();
			$feedrules['ftppassword'] = $encryptor->encrypt( $incoming_password );
		} elseif ( isset( $existing_feedrules['ftppassword'] ) ) {
			$feedrules['ftppassword'] = $existing_feedrules['ftppassword'];
		} else {
			$feedrules['ftppassword'] = '';
		}

		return $feedrules;
	}

	/**
	 * Normalise a Yes/No-ish value to a strict boolean.
	 *
	 * Accepts booleans, 1/0, 'yes'/'no', 'on'/'off', 'y'/'n', 'enable'/'disable'.
	 * Anything else (including empty/null) → false.
	 *
	 * @since 8.0.0
	 *
	 * @param mixed $value Raw input.
	 * @return bool
	 */
	/**
	 * Sanitize a String-Replace search/replace pattern while PRESERVING
	 * every observable byte the user typed.
	 *
	 * Unlike `sanitize_text_field()` / `sanitize_textarea_field()`, this:
	 *   • Does NOT trim leading/trailing whitespace.
	 *   • Does NOT collapse runs of tabs or spaces.
	 *   • Does NOT strip valid UTF-8 code points above 0x7F (emoji,
	 *     accented characters, invisible-but-meaningful marks).
	 *
	 * It only removes what's actually unsafe:
	 *   • HTML/JS tags (XSS surface if we ever echo the pattern back).
	 *   • Null bytes (defence in depth).
	 *   • Objects/arrays (accident guard — pattern MUST be a string).
	 *
	 * Rationale: this field feeds a `preg_replace('/…/mi', …, $value)`
	 * call, so bytes in equals bytes out is a hard requirement.
	 * Customers commonly want to match ", " (comma+space), "\n", or
	 * emoji separators — any whitespace/Unicode-destructive sanitizer
	 * silently breaks their filters. PROD-FRD-10.9.
	 *
	 * @since 8.0.0
	 *
	 * @param mixed $value Raw form input.
	 * @return string Byte-preserving sanitized string.
	 */
	private static function sanitize_str_replace_pattern( $value ): string {
		return Sanitizer::preserve_whitespace( $value );
	}

	/**
	 * Sanitize the typed thousand separator (CBT-812).
	 *
	 * A separator made only of whitespace — the plain space of
	 * `1 299,00` — is kept exactly. sanitize_text_field() trimmed a lone
	 * space to '' ("no separator"), so the Filters tab showed `1 249.00` in
	 * its example while the feed printed `1249.00`. Every other value keeps
	 * the sanitize_text_field() result it always had.
	 *
	 * @since 8.0.39
	 *
	 * @param mixed $value Raw submitted separator.
	 * @return string
	 */
	private static function sanitize_thousand_separator( $value ): string {
		if ( is_object( $value ) || is_array( $value ) ) {
			return '';
		}

		$value = (string) $value;
		if ( '' !== $value && '' === trim( $value ) ) {
			return Sanitizer::preserve_whitespace( $value );
		}

		return sanitize_text_field( $value );
	}

	/**
	 * Sanitize the Feed settings "Vendors" value to a list of user ids.
	 *
	 * Accepts an array of ids or a comma-separated string (V5 shape);
	 * non-positive values are dropped. Stored as strings, matching V5
	 * feedrules (the My Account feed list compares loosely).
	 *
	 * @since 8.0.36
	 *
	 * @param mixed $value Raw form value.
	 * @return string[]
	 */
	private static function sanitize_vendor_ids( $value ): array {
		if ( is_string( $value ) ) {
			$value = explode( ',', $value );
		}
		if ( ! is_array( $value ) ) {
			return array();
		}

		$ids = array();
		foreach ( $value as $vendor ) {
			if ( ! is_scalar( $vendor ) ) {
				continue;
			}
			$id = (int) trim( (string) $vendor );
			if ( $id > 0 ) {
				$ids[ $id ] = (string) $id;
			}
		}

		return array_values( $ids );
	}

	/**
	 * Sanitize a variation-strategy value (`variable_price` /
	 * `variable_quantity` feedrules), defaulting to V5's form default.
	 *
	 * V5 stored whatever the strategy <select> submitted and its editor
	 * seeded both keys with 'first' for every feed — the keys are never
	 * persisted empty. The option VALUES are not whitelisted here because
	 * the lists are filterable (`ctxfeed_dropdown_variable_price` /
	 * `ctxfeed_dropdown_variable_quantity`) — a hard whitelist would break
	 * filter-added strategies. Unknown values are harmless at generation
	 * time: both consumers fall through to their V5 default branch
	 * (price → 'min' family default, quantity → sum).
	 *
	 * @since 8.0.0
	 *
	 * @param mixed $value Raw form value.
	 * @return string Sanitized strategy, 'first' when empty.
	 */
	private function sanitize_variation_strategy( $value ): string {
		$strategy = sanitize_text_field( (string) $value );

		return '' !== $strategy ? $strategy : 'first';
	}

	/**
	 * Whitelist-validate the CSV/TSV/TXT delimiter.
	 *
	 * The value must survive intact — sanitize_text_field() would strip the
	 * TAB and Space delimiters to empty — so only V5's known delimiter
	 * characters are accepted (woo_feed_get_csv_delimiters()); anything else
	 * falls back to a comma.
	 *
	 * @since 8.0.0
	 *
	 * @param mixed $value Submitted delimiter value.
	 * @return string One of the allowed delimiter characters.
	 */
	private static function sanitize_csv_delimiter( $value ): string {
		$allowed = array( ',', ':', ' ', '|', ';', "\t" );

		return in_array( (string) $value, $allowed, true ) ? (string) $value : ',';
	}

	/**
	 * Whitelist-validate the CSV enclosure type.
	 *
	 * V5 stores the enclosure as a type name ('double'/'single') or a space
	 * for "None" (woo_feed_get_csv_enclosure()); CSVTemplate::resolve_enclosure()
	 * decodes it to the actual character. Anything else falls back to double
	 * quotes.
	 *
	 * @since 8.0.0
	 *
	 * @param mixed $value Submitted enclosure value.
	 * @return string One of the allowed enclosure types.
	 */
	private static function sanitize_csv_enclosure( $value ): string {
		$allowed = array( 'double', 'single', ' ' );

		return in_array( (string) $value, $allowed, true ) ? (string) $value : 'double';
	}

	/**
	 * Whitelist-validate a per-row `output_type` value into an array of codes.
	 *
	 * V5's output type was a MULTISELECT per attribute row
	 * (`output_type[row][]`), stored — and read by
	 * `FormatOutput::get_output()` (which requires `is_array()`) — as an ARRAY
	 * of numeric code strings. V8's field was single-select for a while, so a
	 * submitted value can arrive as that V5 array (['2','12']), a comma-joined
	 * string ('1, 2, 11', as some channel TemplateDefaults carry), or a bare
	 * string ('2'). All three are normalised to a clean, de-duplicated array
	 * of codes drawn from the known 1–24 set (DropdownRegistry::get_output_types()).
	 *
	 * Writing the ARRAY shape keeps the shared V5↔V8 feedrules payload
	 * compatible (a bare string would make V5's `is_array()` guard skip
	 * formatting entirely) and lets the generator apply several codes to one
	 * column. `sanitize_text_field()` is deliberately NOT used — it would
	 * mangle the array; the value whitelist is the sanitiser. An empty result
	 * stores Default ('1'), never '' (V5 parity — no row is left value-less).
	 *
	 * @since 8.0.0
	 *
	 * @param mixed $value Submitted per-row output_type (array|string).
	 * @return string[] Array of allowed code strings; ['1'] when none valid.
	 */
	private static function sanitize_output_type( $value ): array {
		$allowed = array_map( 'strval', range( 1, 24 ) );
		$parts   = is_array( $value ) ? $value : explode( ',', (string) $value );

		$codes = array();
		foreach ( $parts as $part ) {
			$code = trim( (string) $part );
			if ( in_array( $code, $allowed, true ) && ! in_array( $code, $codes, true ) ) {
				$codes[] = $code;
			}
		}

		return empty( $codes ) ? array( '1' ) : $codes;
	}

	/**
	 * Coerce a checkbox-style form value to a strict boolean.
	 *
	 * The React form and the stored V5 feedrules disagree on representation:
	 * a toggle can arrive as a real bool, as 1/0, or as one of the legacy
	 * strings ('yes', 'on', 'true', …). Anything not recognised is false.
	 *
	 * @since 8.0.0
	 *
	 * @param mixed $value Raw form or feedrules value.
	 * @return bool True when the value represents an enabled toggle.
	 */
	private function normalise_yes_no_to_bool( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_int( $value ) ) {
			return 1 === $value;
		}
		if ( ! is_string( $value ) ) {
			return false;
		}
		$v = strtolower( trim( $value ) );
		return in_array( $v, array( 'yes', 'y', 'on', 'enable', '1', 'true' ), true );
	}

	/**
	 * Collect non-blocking environment warnings surfaced back to the Make
	 * Feed UI at save time.
	 *
	 * Today this is a single warning when the feed output directory
	 * (`wp-content/uploads/woo-feed/`) is not writable, so the user learns
	 * the moment they save that generation will produce no file — instead of
	 * discovering it only when the feed silently never updates. The save
	 * itself still succeeds (the config is stored); only the eventual file
	 * write would fail, and that is worth flagging early.
	 *
	 * @since 8.1.0
	 *
	 * @return array<int,string> Human-readable warnings (empty when healthy).
	 */
	private function save_warnings(): array {
		$warnings = array();

		$filesystem = new \CTXFeed\V8\Utility\Filesystem();
		if ( ! $filesystem->is_feed_dir_writable() ) {
			$warnings[] = __(
				'The feed output folder (wp-content/uploads/woo-feed/) is not writable, so generated feed files cannot be saved. Fix the folder permissions before generating.',
				'woo-feed'
			);
		}

		return $warnings;
	}

	/**
	 * Minute-level picker codes (Pro). Free knows the codes only to reject
	 * them when the `short_update_intervals` gate is closed; the seconds
	 * come from the Pro engine (CBT-653).
	 *
	 * @since 8.0.27
	 * @var string[]
	 */
	private const MINUTE_INTERVAL_CODES = array( 'm5', 'm15', 'm30', 'm45' );

	/**
	 * Allowed minute-interval picker codes → seconds (Pro).
	 *
	 * Whitelisted so a hand-crafted request can't schedule arbitrary
	 * sub-minute churn; anything not in the map (including all hour codes)
	 * returns '' — which resolve_interval() ignores.
	 *
	 * @since 8.0.19
	 *
	 * @param string $code intervalTime form code ('m15', '24', …).
	 * @param array  $form makeFeedForm from the request (passed to the seam).
	 * @return int|string Seconds for a known minute code (Pro engine), '' otherwise.
	 */
	private static function minute_interval_seconds( string $code, array $form = array() ) {
		if ( ! in_array( $code, self::MINUTE_INTERVAL_CODES, true ) ) {
			return '';
		}

		/**
		 * Filter the per-feed update interval, in seconds, for a picker code.
		 *
		 * The minute codes are a Pro feature: the Pro Scheduling engine
		 * maps m5/m15/m30/m45 here (CBT-653). Free returns '' so the
		 * scheduler falls back to the hourly `cron` code.
		 *
		 * @since 8.0.27
		 *
		 * @param int|string $seconds '' (no per-feed override) or seconds.
		 * @param string     $code    intervalTime form code ('m15', '24', …).
		 * @param array      $form    makeFeedForm from the request.
		 */
		$seconds = apply_filters( 'ctxfeed_update_interval_seconds', '', $code, $form );

		return is_numeric( $seconds ) && (int) $seconds > 0 ? (int) $seconds : '';
	}

	/**
	 * Whitelist the composite product price mode (V5 `composite_price`).
	 *
	 * @since 8.0.27
	 *
	 * @param mixed $value Raw request value.
	 * @return string 'parent_product_price', 'all_product_price' or ''.
	 */
	private static function sanitize_composite_price( $value ): string {
		$value = is_string( $value ) ? trim( $value ) : '';

		return in_array( $value, array( 'parent_product_price', 'all_product_price' ), true ) ? $value : '';
	}

	/**
	 * Reject minute-interval codes when the Pro gate is closed.
	 *
	 * @since 8.0.19
	 *
	 * @param array $form makeFeedForm from the request.
	 * @return string '' when allowed, else the error message.
	 */
	private function minute_interval_gate_error( array $form ): string {
		$code = (string) ( $form['intervalTime'] ?? '' );
		if ( ! in_array( $code, self::MINUTE_INTERVAL_CODES, true ) ) {
			return '';
		}
		if ( \CTXFeed\V8\Core\FeatureGate::has( 'short_update_intervals' ) ) {
			return '';
		}

		return __( 'Minute-level update intervals are a Pro feature. Choose an hourly interval, or upgrade to CTX Feed Pro.', 'woo-feed' );
	}

	/**
	 * Validate String Replace rows against the recognized shape (CBT-585).
	 *
	 * Accepted keys per row: subject, search, replace, mode. A row carrying
	 * ANY other key (find/replaceWith/attribute — the shapes an API caller
	 * plausibly guesses) used to be dropped or half-read silently; it now
	 * blocks the save with the accepted keys spelled out. mode, when
	 * present, must be '', 'literal' or 'regex'.
	 *
	 * @since 8.0.21
	 *
	 * @param array $rows stringReplace request rows.
	 * @return string Error message, '' when every row is well-shaped.
	 */
	private function string_replace_shape_error( array $rows ): string {
		$accepted = array( 'subject', 'search', 'replace', 'mode' );

		foreach ( array_values( $rows ) as $i => $row ) {
			if ( ! is_array( $row ) ) {
				continue; // Non-array rows are dropped by the sanitizer as before.
			}

			$unknown = array_diff( array_keys( $row ), $accepted );
			if ( ! empty( $unknown ) ) {
				return sprintf(
					/* translators: 1: row number, 2: unrecognized key list, 3: accepted key list. */
					__( 'String Replace row %1$d uses unrecognized field(s): %2$s. Each rule accepts only: %3$s.', 'woo-feed' ),
					$i + 1,
					implode( ', ', array_map( 'strval', $unknown ) ),
					implode( ', ', $accepted )
				);
			}

			$mode = isset( $row['mode'] ) ? (string) $row['mode'] : '';
			if ( ! in_array( $mode, array( '', 'literal', 'regex' ), true ) ) {
				return sprintf(
					/* translators: 1: row number, 2: the invalid mode value. */
					__( 'String Replace row %1$d has an invalid mode "%2$s" — use "literal", "regex", or omit it for the legacy behavior.', 'woo-feed' ),
					$i + 1,
					$mode
				);
			}
		}

		return '';
	}

	/**
	 * Per-row completeness check for the mapping table (BUG-0083 / #make-feed
	 * required fields, owner decision 2026-09-10).
	 *
	 * Every row must name a channel attribute (`mattribute`) AND carry a
	 * value source: the mapped product attribute for `type=attribute` rows,
	 * or a non-empty literal for `type=pattern` (Text) rows. Half-empty rows
	 * previously saved silently and rendered invalid no-tag-name XML
	 * elements. Runs on BOTH save paths (create + full update), which the
	 * MCP create-feed/update-feed abilities also go through.
	 *
	 * @since 8.0.19
	 *
	 * @param array $rules feedRules row array from the request.
	 * @return string '' when complete, else a message naming the rows.
	 */
	private function incomplete_rows_message( array $rules ): string {
		$problems = array();
		$position = 0;

		foreach ( $rules as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			++$position;

			$row_problems = array();
			if ( '' === trim( (string) ( $row['mattribute'] ?? '' ) ) ) {
				$row_problems[] = __( 'channel attribute', 'woo-feed' );
			}

			$type = (string) ( $row['type'] ?? 'attribute' );
			if ( 'attribute' === $type ) {
				if ( '' === trim( (string) ( $row['attribute'] ?? '' ) ) ) {
					$row_problems[] = __( 'value attribute', 'woo-feed' );
				}
			} elseif ( '' === trim( (string) ( $row['default'] ?? '' ) ) ) {
				$row_problems[] = __( 'text value', 'woo-feed' );
			}

			if ( ! empty( $row_problems ) ) {
				$problems[] = sprintf(
					/* translators: 1: row number, 2: missing field list. */
					__( 'row %1$d is missing: %2$s', 'woo-feed' ),
					$position,
					implode( ', ', $row_problems )
				);
			}
		}

		if ( empty( $problems ) ) {
			return '';
		}

		return sprintf(
			/* translators: %s: per-row problem list. */
			__( 'Mapping incomplete — %s. Every row needs a channel attribute and a value (or remove the row).', 'woo-feed' ),
			implode( '; ', $problems )
		);
	}

	/**
	 * Debug one product against one feed — stage-by-stage pipeline verdicts.
	 *
	 * The support answer to "why is product X wrong / missing in feed Y":
	 * runs the REAL generation machinery for a single product and reports
	 * (1) whether the feed's product query selects the id, (2) whether the
	 * filter stage keeps it and WHICH filter dropped it, and (3) the
	 * resolved, transformed and merchant-mapped row — even for excluded
	 * products, so wrong values and exclusions are diagnosable in one call.
	 * Read-only: nothing is written, scheduled, or cached. Exposed as the
	 * ctxfeed/debug-feed-product MCP read ability.
	 *
	 * The query stage runs the feed's full id query — acceptable for a
	 * support/debug action, never on the generation path.
	 *
	 * @since 8.0.19
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response
	 */
	public function debug_feed_product( \WP_REST_Request $request ): \WP_REST_Response {
		// Same guest context and pinned PHP state as a feed run, so the
		// debugger shows the values the feed really carries (CBT-739,
		// CBT-810).
		return \CTXFeed\V8\Utility\GuestContext::run(
			function () use ( $request ): \WP_REST_Response {
				return \CTXFeed\V8\Utility\FeedRuntime::run(
					function () use ( $request ): \WP_REST_Response {
						return $this->debug_feed_product_row( $request );
					}
				);
			}
		);
	}

	/**
	 * Body of debug_feed_product(), already in guest context.
	 *
	 * @since 8.0.36
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response
	 */
	private function debug_feed_product_row( \WP_REST_Request $request ): \WP_REST_Response {
		$feed = $this->find_feed( $request->get_param( 'id' ) );
		if ( ! $feed ) {
			return $this->error( __( 'Feed not found.', 'woo-feed' ), 404 );
		}

		$product_id = (int) $request->get_param( 'product_id' );
		$product    = wc_get_product( $product_id );
		if ( ! $product instanceof \WC_Product ) {
			return $this->error( __( 'Product not found.', 'woo-feed' ), 404 );
		}

		$container = Container::get_instance();

		// phpcs:ignore Generic.Commenting.DocComment.MissingShort -- Single-line @var type hint for static analysis.
		/** @var \CTXFeed\V8\Feed\FeedManager $manager */
		$manager = $container->resolve( 'feed.manager' );
		$config  = $manager->get_config( $feed['slug'] );
		if ( ! $config ) {
			return $this->error( __( 'Feed configuration could not be loaded.', 'woo-feed' ), 500 );
		}

		// Same mapping augmentation generation applies (identifier_exists etc.)
		// so the debugged row matches what the real feed would ship.
		$config = \CTXFeed\V8\Channel\AutoAttributes::apply( $config );

		$snapshot = array(
			'id'                 => $product->get_id(),
			'type'               => $product->get_type(),
			'status'             => $product->get_status(),
			'catalog_visibility' => $product->get_catalog_visibility(),
			'stock_status'       => $product->get_stock_status(),
			'price'              => (string) $product->get_price(),
			'sku'                => (string) $product->get_sku(),
			'parent_id'          => $product->get_parent_id(),
		);

		// The real generator fires the V5 batch/loop lifecycle hooks around
		// its work, and the compat shims key on them: currency switchers
		// (CURCY, VillaTheme, WCML) swap the active currency on
		// before_woo_feed_generate_batch_data, language shims filter the
		// product ids, and every one of them restores state on the after
		// hooks. Without the same hooks this debugger resolved prices in the
		// store currency while the file was converted (CBT-612 / BUG-0104).
		// Batch hooks before the query (as in FeedGenerator), loop hooks
		// before resolution, every after hook in a finally so a throw still
		// restores the site.
		$feed_rules_array = method_exists( $config, 'to_array' ) ? $config->to_array() : array();
		$loop_started     = false;
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exact V5 legacy hook name; Legacy Bridge compatibility requires it unchanged.
		do_action( 'before_woo_feed_generate_batch_data', $config );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exact V5 legacy hook name; Legacy Bridge compatibility requires it unchanged.
		do_action( 'before_woo_feed_get_product_information', $config );
		try {
			// Stage 1 — product query selection (post_status/type/include-exclude
			// lists and query-level push-downs).
			$query_ids         = $container->resolve( 'product.query' )->get_ids( $config );
			$selected_by_query = in_array( $product_id, array_map( 'intval', $query_ids ), true );

			// Stage 2 — filter verdict, capturing WHICH filter excluded via the
			// same action the batch loop tallies. Run even for unselected
			// products: both verdicts together explain the exclusion.
			\CTXFeed\V8\Product\ProductMemo::clear();
			\CTXFeed\V8\Product\ProductMemo::remember_current( $product );

			$excluded_by     = array();
			$ctx_debug_tally = static function ( $filter_name ) use ( &$excluded_by ) {
				$excluded_by[] = (string) $filter_name;
			};
			add_action( 'ctxfeed_filter_excluded', $ctx_debug_tally, 10, 1 );
			try {
				$passed_filters = (bool) $container->resolve( 'filter.manager' )->should_include( $product, $config );
			} finally {
				remove_action( 'ctxfeed_filter_excluded', $ctx_debug_tally, 10 );
			}

			// Stage 3 — resolve → transform → merchant mapping. Always attempted
			// (an excluded product's wrong values are still worth seeing); a throw
			// here is itself the diagnosis for per-product skip errors.
			$resolved = null;
			$output   = null;
			$error    = null;
			do_action( 'woo_feed_before_product_loop', array( $product_id ), $feed_rules_array, $config );
			$loop_started = true;
			try {
				$resolved    = $container->resolve( 'product.repository' )->resolve_single( $product, $config );
				$transformed = $container->resolve( 'transform.pipeline' )->apply( $resolved, $config );
				$provider    = $config->get_provider();
				$format      = strtolower( (string) $config->get( 'feedType', 'xml' ) );
				$output      = $container->resolve( 'channel.attribute_mapper' )->map_product_data( $transformed, $provider, $format );
			} catch ( \Throwable $e ) {
				$error = array(
					'type'    => get_class( $e ),
					'message' => $e->getMessage(),
				);
			}
		} finally {
			if ( $loop_started ) {
				do_action( 'woo_feed_after_product_loop', array( $product_id ), $feed_rules_array, $config );
			}
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exact V5 legacy hook name; Legacy Bridge compatibility requires it unchanged.
			do_action( 'after_woo_feed_get_product_information', $config );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exact V5 legacy hook name; Legacy Bridge compatibility requires it unchanged.
			do_action( 'after_woo_feed_generate_batch_data', $config );
		}

		return $this->success(
			array(
				'feed'              => array(
					'slug'      => $feed['slug'],
					'provider'  => $feed['provider'],
					'file_type' => $feed['file_type'],
				),
				'product'           => $snapshot,
				'selected_by_query' => $selected_by_query,
				'passed_filters'    => $passed_filters,
				'excluded_by'       => array_values( array_unique( $excluded_by ) ),
				'would_be_in_feed'  => $selected_by_query && $passed_filters && null === $error,
				'resolved'          => $resolved,
				'output'            => $output,
				'error'             => $error,
				/**
				 * Extra per-feed diagnoses from extensions (warn-only strings).
				 * Pro appends attribute-mapping cycle warnings here (CBT-588).
				 *
				 * @since 8.0.22
				 *
				 * @param array                  $warnings Warnings so far.
				 * @param \CTXFeed\V8\Core\Config $config   The feed's config.
				 * @param \WC_Product            $product  The product being debugged.
				 */
				'warnings'          => array_values( array_unique( array_map( 'strval', (array) apply_filters( 'ctxfeed_debug_product_warnings', array(), $config, $product ) ) ) ),
			)
		);
	}

	/**
	 * Find a feed by option_id (numeric) or option_name/slug.
	 *
	 * @since 8.0.0
	 *
	 * @param string|int $id Feed option_id or slug.
	 * @return array|null Normalized feed data or null.
	 */
	private function find_feed( $id ): ?array {
		$raw = $this->find_feed_raw( $id );

		if ( ! $raw ) {
			return null;
		}

		$config = \CTXFeed\V8\Utility\Sanitizer::safe_unserialize( \CTXFeed\V8\Utility\Sanitizer::safe_unserialize( $raw['option_value'] ) );
		if ( ! is_array( $config ) || ! isset( $config['feedrules'] ) ) {
			return null;
		}

		$rules     = $config['feedrules'];
		$feed_name = str_replace( 'wf_feed_', '', $raw['option_name'] );
		$provider  = isset( $rules['provider'] ) ? $rules['provider'] : '';

		// The FTP/SFTP password never leaves the server (CBT-708): this array
		// is what GET/create/update/import/duplicate return over REST and
		// what the AI `get-feed` ability hands to the client's model
		// provider. The edit form gets only "a password is saved"; an empty
		// password on save keeps the stored one, and the connection test
		// reads the stored one server-side.
		$rules['ftppassword_set'] = ! empty( $rules['ftppassword'] );
		$rules['ftppassword']     = '';
		if ( isset( $config['feedrules']['ftppassword'] ) ) {
			$config['feedrules']['ftppassword'] = '';
		}

		return array(
			'id'               => FeedLookup::ref( (string) $raw['option_name'], $raw['option_id'] ),
			'option_id'        => (int) $raw['option_id'],
			'option_name'      => $raw['option_name'],
			'feed_name'        => isset( $rules['filename'] ) ? $rules['filename'] : $feed_name,
			'slug'             => $feed_name,
			'channel'          => Ascii::ucwords( str_replace( '_', ' ', $provider ) ),
			'provider'         => $provider,
			'logo'             => TemplateInfo::logo_url( $provider ),
			'file_type'        => isset( $rules['feedType'] ) ? strtoupper( $rules['feedType'] ) : 'XML',
			'feed_url'         => isset( $config['url'] ) ? $config['url'] : '',
			'auto_update'      => $this->is_auto_update_on( $config ),
			'interval'         => $this->display_interval( $config ),
			'interval_seconds' => $this->interval_seconds( $config ),
			'last_update'      => $this->to_iso8601_utc( isset( $config['last_updated'] ) ? (string) $config['last_updated'] : '' ),
			'feedrules'        => $rules,
			'config'           => $config,
		);
	}

	/**
	 * Find raw feed row from wp_options by option_id or slug.
	 *
	 * @since 8.0.0
	 *
	 * @param string|int $id Feed option_id or slug.
	 * @return array|null Raw database row or null.
	 */
	private function find_feed_raw( $id ): ?array {
		// By option NAME first; a numeric option_id only when it is unique
		// and not 0 (a broken wp_options table gives every row id 0 —
		// CBT-805), and only a wf_feed_ row ever (CBT-695).
		return FeedLookup::row( $id );
	}

	/**
	 * Stop everything of a feed that was just deleted (CBT-807): its queued
	 * or held batch / finalize copies, its batch cursor (a copy already
	 * running can no longer hand on), the run state and lock, its wait
	 * clock and its "update was stopped" record. Without it a run waiting
	 * at offset 0 kept holding for the whole wait cap, kept the site-wide
	 * lock, and then reported a stop for a feed that no longer exists.
	 * Never throws.
	 *
	 * @since 8.0.38
	 *
	 * @param string $feed_slug Feed slug.
	 * @return void
	 */
	private function stop_deleted_feed( string $feed_slug ): void {
		try {
			$container = Container::get_instance();
			if ( $container->has( 'feed.scheduler' ) ) {
				$scheduler = $container->resolve( 'feed.scheduler' );
				if ( is_object( $scheduler ) && method_exists( $scheduler, 'cancel_feed_runs' ) ) {
					$scheduler->cancel_feed_runs( $feed_slug );
				}
			}
		} catch ( \Throwable $e ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Not debug code: deleting a feed must never fail on its run clean-up, so the exception is swallowed; without this line it would be silent.
			error_log( '[CTXFeed V8] stopping a deleted feed\'s run failed: ' . $e->getMessage() );
		}

		try {
			FeedScheduler::forget_wait( $feed_slug );
			if ( class_exists( UpdateWaitNotice::class ) ) {
				UpdateWaitNotice::clear( $feed_slug );
			}
		} catch ( \Throwable $e ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Same as above.
			error_log( '[CTXFeed V8] clearing a deleted feed\'s wait failed: ' . $e->getMessage() );
		}
	}

	/**
	 * Reconcile a feed's recurring schedule after a CRUD mutation.
	 *
	 * Wraps {@see FeedScheduler::sync_recurring_schedule()} with the
	 * defensive checks the endpoint needs:
	 *   - V5 mode is a no-op (V5 has its own cron handlers).
	 *   - If the scheduler service isn't bound (extreme edge — Bootstrap
	 *     hasn't run), bail silently rather than 500ing the endpoint.
	 *   - Accepts the option_name (with `wf_feed_` prefix) for convenience
	 *     since most callsites already have it on hand.
	 *
	 * Call this from every endpoint path that writes or deletes a
	 * `wf_feed_*` option. Safe to call multiple times — it's idempotent.
	 *
	 * For deletions, pass `array( 'status' => 0 )` so the helper cancels
	 * any registered recurring action.
	 *
	 * @since 8.0.0
	 *
	 * @param string $option_name `wf_feed_<slug>` option name.
	 * @param array  $feed_data   Stored feed array (status, feedrules, ...).
	 * @param bool   $purge_runs  Also cancel the feed's queued/in-flight runs —
	 *                            pass true ONLY on an explicit auto-update
	 *                            toggle-OFF (the user's stop gesture, #68345),
	 *                            never on ordinary saves.
	 *
	 * @return void
	 */
	private function sync_feed_schedule( string $option_name, array $feed_data, bool $purge_runs = false ): void {
		if ( ! defined( 'CTXFEED_V8_ACTIVE' ) || ! CTXFEED_V8_ACTIVE ) {
			return; // V5 owns its own cron — don't touch.
		}

		$container = Container::get_instance();
		if ( ! $container->has( 'feed.scheduler' ) ) {
			return; // V8 not booted — happens during installer/upgrade race.
		}

		$feed_name = 0 === strpos( $option_name, 'wf_feed_' )
			? substr( $option_name, 8 )
			: $option_name;

		try {
			/** @var FeedScheduler $scheduler */ // phpcs:ignore Generic.Commenting.DocComment.MissingShort -- Inline @var type annotation for IDE/static analysis, not a documentation block.
			$scheduler = $container->resolve( 'feed.scheduler' );
			$scheduler->sync_recurring_schedule( $feed_name, $feed_data );

			// Toggle-OFF is the user's "make it stop" gesture (#68345):
			// besides cancelling the recurring schedule, kill everything
			// already queued or in flight for this feed — batches, finalize,
			// the lock-busy re-queue singles — and clear the run state so
			// editing unblocks. Only the explicit toggle transitions pass
			// $purge_runs; ordinary saves never cancel a running generation.
			if ( $purge_runs && method_exists( $scheduler, 'cancel_feed_runs' ) ) {
				$scheduler->cancel_feed_runs( $feed_name );
			}
		} catch ( \Throwable $e ) {
			// Schedule sync must never break a feed save. Log and move on.
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Not debug code: schedule sync must never break a feed save, so the exception is swallowed. Without this line the failure would be completely silent.
			error_log( '[CTXFeed V8] sync_feed_schedule failed: ' . $e->getMessage() );
		}
	}

	/**
	 * Format a cron interval value to a human-readable string.
	 *
	 * @since 8.0.0
	 *
	 * @param string $interval Interval value in hours or a named schedule.
	 * @return string Human-readable interval.
	 */
	private function format_interval( string $interval ): string {
		$map = array(
			'1'   => 'Every 1 Hour',
			'6'   => 'Every 6 Hours',
			'12'  => 'Every 12 Hours',
			'24'  => 'Every 24 Hours',
			'168' => 'Every Week',
		);

		if ( isset( $map[ $interval ] ) ) {
			return $map[ $interval ];
		}

		/* translators: %d: number of hours */
		return is_numeric( $interval ) ? sprintf( __( 'Every %d Hours', 'woo-feed' ), (int) $interval ) : $interval;
	}

	/**
	 * Auto-update flag as the scheduler reads it: `status === 1`.
	 *
	 * A missing status means the feed is NOT scheduled, so it must not be
	 * displayed as on.
	 *
	 * @since 8.0.10
	 *
	 * @param array $config Unserialised `wf_feed_{slug}` option.
	 * @return bool
	 */
	private function is_auto_update_on( array $config ): bool {
		return isset( $config['status'] ) && 1 === (int) $config['status'];
	}

	/**
	 * The feed's schedule in seconds, 0 when it does not auto-update — a
	 * language-independent value for the Manage Feeds status filter
	 * (CBT-726; the label is translated and Pro intervals are minutes).
	 *
	 * @since 8.0.33
	 *
	 * @param array $config Unserialised `wf_feed_{slug}` option.
	 * @return int
	 */
	private function interval_seconds( array $config ): int {
		if ( ! $this->is_auto_update_on( $config ) ) {
			return 0;
		}

		return max( 0, (int) \CTXFeed\V8\Feed\FeedScheduler::effective_interval_seconds( $config ) );
	}

	/**
	 * Schedule column value: the interval the feed WILL run at, or '—' when
	 * auto-update is off (rendered as "Manual").
	 *
	 * Uses the scheduler's own resolution (per-feed interval, else 24h), so
	 * a feed without a per-feed value shows "24h" instead of "Manual".
	 *
	 * @since 8.0.10
	 *
	 * @param array $config Unserialised `wf_feed_{slug}` option.
	 * @return string
	 */
	private function display_interval( array $config ): string {
		if ( ! $this->is_auto_update_on( $config ) ) {
			return '—';
		}

		$seconds = \CTXFeed\V8\Feed\FeedScheduler::effective_interval_seconds( $config );
		if ( $seconds < ( defined( 'HOUR_IN_SECONDS' ) ? HOUR_IN_SECONDS : 3600 ) ) {
			/* translators: %d: number of minutes */
			return sprintf( __( 'Every %d Minutes', 'woo-feed' ), (int) round( $seconds / 60 ) );
		}

		return $this->format_interval( (string) \CTXFeed\V8\Feed\FeedScheduler::effective_interval_hours( $config ) );
	}
}
