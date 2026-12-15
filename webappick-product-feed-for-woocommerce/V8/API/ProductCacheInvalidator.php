<?php
/**
 * ProductCacheInvalidator — drops the product-derived admin caches OFF the
 * product-save / checkout hot path.
 *
 * Two admin-only caches are derived from the catalog: the Filters-tab counts
 * (`ctxfeed_v8_filter_counts`) and the Make-Feed mapping-attribute dropdown
 * (ProductEndpoint::MAPPING_ATTR_CACHE_PREFIX). They must drop when a product
 * changes, but the change events fire inside requests a merchant or shopper
 * is waiting on: Quick Edit, product save, stock reduction at checkout. A
 * transient delete is cheap on its own, yet every wp_options delete also
 * fires `deleted_option` for every other plugin listening (page-cache and CDN
 * purgers among them), and stock hooks fire once per line item — which is
 * how "CTX Feed makes product save slow" reports arise (support #68946).
 *
 * So the product hooks no longer touch wp_options at all. They enqueue ONE
 * async Action Scheduler job (deduplicated: one pending flush covers every
 * save until it runs, and at most one scheduler query per request) that does
 * the deletes on the next queue run. When Action Scheduler is not ready the
 * flush falls back to the old inline delete, so nothing is ever left stale.
 *
 * Admin-only edits that must be visible immediately in the Make-Feed picker
 * (Attribute Mapping / Dynamic Attribute / Category Mapping option writes,
 * global attribute taxonomies, ACF field groups) keep flushing inline — they
 * happen in the admin, rarely, and never inside a shopper's request.
 *
 * @package    CTXFeed
 * @subpackage V8/API
 * @since      8.0.10
 */

namespace CTXFeed\V8\API;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Deferred invalidation of the product-derived admin caches.
 *
 * @since 8.0.10
 */
final class ProductCacheInvalidator {

	/**
	 * Async Action Scheduler hook that performs the flush.
	 */
	const ACTION = 'ctxfeed_flush_product_caches';

	/**
	 * Action Scheduler group.
	 */
	const GROUP = 'ctxfeed';

	/**
	 * Filters-tab product counts transient.
	 */
	const FILTER_COUNTS_TRANSIENT = 'ctxfeed_v8_filter_counts';

	/**
	 * Product change hooks that schedule a deferred flush.
	 *
	 * @var string[]
	 */
	const PRODUCT_HOOKS = array(
		'save_post_product',
		'woocommerce_update_product',
		'woocommerce_new_product',
		'woocommerce_product_set_stock_status',
		'woocommerce_variation_set_stock_status',
	);

	/**
	 * Post-meta hooks that schedule a deferred flush when the post is a
	 * product or variation (CBT-625). The Make Feed picker's "Custom Fields
	 * & Post Metas" group is built from the DISTINCT meta keys in use, so a
	 * bridge plugin adding `my_new_field` via update_post_meta() — with no
	 * product save at all — must still refresh it. Same debounce as the
	 * product hooks: one scheduler query per request at most.
	 *
	 * @since 8.0.25
	 * @var string[]
	 */
	const META_HOOKS = array(
		'added_post_meta',
		'deleted_post_meta',
	);

	/**
	 * Meta keys whose writes never change the picker (CBT-919, HelpScout
	 * #71212): core's editor heartbeat and old-slug bookkeeping, and the page
	 * builder's own data. A trailing `*` marks a prefix.
	 *
	 * `updated_post_meta` is not hooked at all: a changed value never adds or
	 * removes a key, and the Filters-tab counts expire on their own 5-minute
	 * TTL (a normal product save still flushes through PRODUCT_HOOKS).
	 *
	 * @since 8.0.53
	 * @var string[]
	 */
	const IGNORED_META_KEYS = array(
		'_edit_lock',
		'_edit_last',
		'_wp_old_*',
		'_wp_trash_meta_*',
		'_elementor_*',
	);

	/**
	 * Whether this request already queued (or found) a pending flush.
	 *
	 * @var bool
	 */
	private static $queued_this_request = false;

	/**
	 * Ignored meta keys for this request (filtered once), or null.
	 *
	 * @var string[]|null
	 */
	private static $ignored_meta_keys = null;

	/**
	 * Register the product hooks and the async flush handler.
	 *
	 * @since 8.0.10
	 * @return void
	 */
	public static function register(): void {
		add_action( self::ACTION, array( __CLASS__, 'flush_now' ) );

		foreach ( self::PRODUCT_HOOKS as $hook ) {
			add_action( $hook, array( __CLASS__, 'on_product_change' ), 10, 1 );
		}

		// Any post type fires these — gate to products inside the handler.
		add_action( 'deleted_post', array( __CLASS__, 'on_post_removed' ), 10, 1 );
		add_action( 'trashed_post', array( __CLASS__, 'on_post_removed' ), 10, 1 );

		// Meta written straight to a product (bridge plugins, importers,
		// custom code) — the picker's post-meta group must learn the new key.
		foreach ( self::META_HOOKS as $hook ) {
			add_action( $hook, array( __CLASS__, 'on_post_meta_change' ), 10, 3 );
		}

		// "Clear Cache" on an object-cache install: the SQL bulk delete in
		// Utility\Cache::flush_plugin() cannot see object-cached transients,
		// so drop the keys this class owns through the transient API.
		add_action( 'ctxfeed_flush_transients', array( __CLASS__, 'flush_now' ) );
	}

	/**
	 * A post meta row was added, updated or deleted — only products matter.
	 *
	 * @since 8.0.25
	 * @param int|int[] $meta_id   Meta row id(s) — unused, hook signature.
	 * @param int       $object_id Post ID the meta belongs to.
	 * @param string    $meta_key  Meta key (CBT-919; empty when a caller passes only two args).
	 * @return void
	 */
	public static function on_post_meta_change( $meta_id, $object_id, $meta_key = '' ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- hook signature.
		// Cheapest exit first: a request already holding a queued flush
		// needs no post-type lookup at all.
		if ( self::$queued_this_request ) {
			return;
		}
		if ( is_string( $meta_key ) && '' !== $meta_key && self::is_ignored_meta_key( $meta_key ) ) {
			return;
		}
		$type = get_post_type( (int) $object_id );
		if ( 'product' !== $type && 'product_variation' !== $type ) {
			return;
		}

		self::on_product_change();
	}

	/**
	 * Whether a meta key is housekeeping that never changes the picker.
	 *
	 * @since 8.0.53
	 *
	 * @param string $meta_key Meta key.
	 * @return bool
	 */
	private static function is_ignored_meta_key( string $meta_key ): bool {
		if ( null === self::$ignored_meta_keys ) {
			/**
			 * Filter the product meta keys whose add/delete does NOT refresh
			 * CTX Feed's admin caches. A trailing `*` marks a prefix.
			 *
			 * @since 8.0.53
			 *
			 * @param string[] $keys Keys and prefixes.
			 */
			$keys                    = apply_filters( 'ctxfeed_cache_invalidation_ignored_meta_keys', self::IGNORED_META_KEYS );
			self::$ignored_meta_keys = is_array( $keys ) ? array_values( array_filter( $keys, 'is_string' ) ) : self::IGNORED_META_KEYS;
		}

		foreach ( self::$ignored_meta_keys as $ignored ) {
			if ( '*' === substr( $ignored, -1 ) ) {
				$prefix = substr( $ignored, 0, -1 );
				if ( '' !== $prefix && 0 === strpos( $meta_key, $prefix ) ) {
					return true;
				}
			} elseif ( $ignored === $meta_key ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A product was created, saved, or changed stock status.
	 *
	 * @since 8.0.10
	 *
	 * Takes no parameters on purpose: the five hooks pass different first
	 * arguments (post ID, product object, …) and none of them is needed.
	 *
	 * @return void
	 */
	public static function on_product_change(): void {
		// A bulk import fires these on every one of thousands of products;
		// the recompute on the next admin read (or the TTL) picks up the
		// final state, so don't even queue.
		if ( defined( 'WP_IMPORTING' ) && WP_IMPORTING ) {
			return;
		}

		self::schedule_flush();
	}

	/**
	 * A post was deleted or trashed — only products matter.
	 *
	 * @since 8.0.10
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public static function on_post_removed( $post_id ): void {
		$type = get_post_type( $post_id );
		if ( 'product' !== $type && 'product_variation' !== $type ) {
			return;
		}

		self::on_product_change();
	}

	/**
	 * Queue one async flush, or flush inline when the scheduler is unavailable.
	 *
	 * @since 8.0.10
	 *
	 * @return bool True when the flush was deferred, false when done inline.
	 */
	public static function schedule_flush(): bool {
		if ( ! self::scheduler_ready() ) {
			self::flush_now();
			return false;
		}

		// One scheduler round-trip per request at most.
		if ( self::$queued_this_request ) {
			return true;
		}
		self::$queued_this_request = true;

		// A pending flush already covers this change.
		if ( as_has_scheduled_action( self::ACTION, array(), self::GROUP ) ) {
			return true;
		}

		as_enqueue_async_action( self::ACTION, array(), self::GROUP );

		return true;
	}

	/**
	 * Drop both product-derived caches immediately.
	 *
	 * @since 8.0.10
	 * @return void
	 */
	public static function flush_now(): void {
		delete_transient( self::FILTER_COUNTS_TRANSIENT );
		ProductEndpoint::flush_mapping_attributes_cache();
	}

	/**
	 * Action Scheduler present AND its data store initialised.
	 *
	 * `action_scheduler_init` fires once the store is ready; calling as_*()
	 * before that logs a notice and triggers the just-in-time textdomain
	 * warning. Filterable so a host that cannot run the queue can force the
	 * inline path.
	 *
	 * @since 8.0.10
	 * @return bool
	 */
	private static function scheduler_ready(): bool {
		$ready = function_exists( 'as_enqueue_async_action' )
			&& function_exists( 'as_has_scheduled_action' )
			&& did_action( 'action_scheduler_init' ) > 0;

		/**
		 * Filter whether product-cache flushes are deferred to Action Scheduler.
		 *
		 * @since 8.0.10
		 *
		 * @param bool $ready True to defer, false to flush inline on the hook.
		 */
		return (bool) apply_filters( 'ctxfeed_defer_product_cache_flush', $ready );
	}

	/**
	 * Reset the per-request memo (tests / long-running CLI loops).
	 *
	 * @since 8.0.10
	 * @return void
	 */
	public static function reset_request_state(): void {
		self::$queued_this_request = false;
		self::$ignored_meta_keys   = null;
	}
}
