<?php
/**
 * FeedGenerator — Orchestrates the product-to-file pipeline.
 *
 * Coordinates CacheWarmer, ProductRepository, FilterManager, TransformPipeline,
 * TemplateEngine, StreamWriter, BatchCalculator, AttributeNameMapper, and
 * GroupedAttributeBuilder into a 10-step batch processing pipeline. All 13
 * dependencies injected via constructor (AD-FEED-001).
 *
 * Steps 1 and 9 capture timing and memory baselines for BatchCalculator
 * adaptive sizing. Step 9 calls record_batch() and calculate_next() so
 * the scheduler can chain the next batch with an optimized size.
 *
 * @package    CTXFeed
 * @subpackage V8/Feed
 * @since      8.0.0
 * @implements FEED-FRD-2.1, FEED-FRD-2.2, FEED-FRD-2.3, FEED-FRD-2.4, FEED-FRD-2.5, FEED-FRD-11.2, FEED-FRD-11.3
 */

namespace CTXFeed\V8\Feed;

use CTXFeed\V8\Core\Config;
use CTXFeed\V8\Core\Logger;
use CTXFeed\V8\Product\CacheWarmer;
use CTXFeed\V8\Product\ProductRepository;
use CTXFeed\V8\Product\ProductQuery;
use CTXFeed\V8\Template\TemplateEngine;
use CTXFeed\V8\Template\StreamWriter;
use CTXFeed\V8\Transform\TransformPipeline;
use CTXFeed\V8\Filter\FilterManager;
use CTXFeed\V8\Channel\AttributeNameMapper;
use CTXFeed\V8\Channel\AutoAttributes;
use CTXFeed\V8\Template\GroupedAttributeBuilder;
use CTXFeed\V8\Product\SkroutzVariationsBuilder;
use CTXFeed\V8\Utility\FeedLogger;
use CTXFeed\V8\Utility\FeedRuntime;
use CTXFeed\V8\Utility\Filesystem;
use CTXFeed\V8\Utility\Memory;
use CTXFeed\V8\Utility\Regex;
use CTXFeed\V8\Utility\WooContext;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Feed generation orchestrator.
 *
 * @since 8.0.0
 */
class FeedGenerator {

	/**
	 * Share of the batch time budget a batch may spend scanning products
	 * before it hands the remaining ids to the next batch.
	 *
	 * @since 8.0.10
	 * @var float
	 */
	const TIME_BOX_SHARE = 0.6;

	/**
	 * Share of the PHP memory limit a batch may reach before it hands the
	 * remaining ids to the next batch.
	 *
	 * A batch that runs out of memory takes the whole run down with it: the
	 * fatal kills the worker mid-write, and the queue retries the same
	 * offset. Stopping at 85% turns that fatal into a shorter batch — the
	 * work already written is kept and the rest continues in a fresh
	 * request with a fresh memory pool (CBT-629).
	 *
	 * @since 8.0.26
	 * @var float
	 */
	const MEMORY_BOX_SHARE = 0.85;

	/**
	 * Seconds between progress heartbeats inside a batch.
	 *
	 * @since 8.0.10
	 * @var int
	 */
	const HEARTBEAT_SECONDS = 3;


	/**
	 * Suffix for the temp working file a run streams into before it is
	 * atomically promoted onto the live feed in finalize().
	 *
	 * @since 8.0.0
	 * @var string
	 */
	private const WORKING_SUFFIX = '.tmp';

	/**
	 * Feed manager instance.
	 *
	 * @since 8.0.0
	 * @var FeedManager
	 */
	private $manager;

	/**
	 * Logger instance.
	 *
	 * @since 8.0.0
	 * @var Logger|null
	 */
	private $logger;

	/**
	 * Cache warmer instance.
	 *
	 * @since 8.0.0
	 * @var CacheWarmer|null
	 */
	private $cache_warmer;

	/**
	 * Product repository instance.
	 *
	 * @since 8.0.0
	 * @var ProductRepository|null
	 */
	private $product_repo;

	/**
	 * Product query instance.
	 *
	 * @since 8.0.0
	 * @var ProductQuery|null
	 */
	private $product_query;

	/**
	 * Template engine instance.
	 *
	 * @since 8.0.0
	 * @var TemplateEngine|null
	 */
	private $template_engine;

	/**
	 * Stream writer instance.
	 *
	 * @since 8.0.0
	 * @var StreamWriter|null
	 */
	private $stream_writer;

	/**
	 * Transform pipeline instance.
	 *
	 * @since 8.0.0
	 * @var TransformPipeline|null
	 */
	private $transform;

	/**
	 * Filter manager instance.
	 *
	 * @since 8.0.0
	 * @var FilterManager|null
	 */
	private $filter_manager;

	/**
	 * Batch calculator instance.
	 *
	 * @since 8.0.0
	 * @var BatchCalculator|null
	 */
	private $batch_calculator;

	/**
	 * Attribute name mapper instance.
	 *
	 * @since 8.0.0
	 * @var AttributeNameMapper|null
	 */
	private $attribute_mapper;

	/**
	 * Grouped attribute builder instance.
	 *
	 * @since 8.0.0
	 * @var GroupedAttributeBuilder|null
	 */
	private $grouped_builder;

	/**
	 * Review resolver for Google Product Review feeds.
	 *
	 * @since 8.0.0
	 * @var \CTXFeed\V8\Product\ReviewResolver|null
	 */
	private $review_resolver;

	/**
	 * Feed filesystem helper — single source of truth for feed paths/URLs.
	 *
	 * @since 8.0.0
	 * @var Filesystem|null
	 */
	private $filesystem;

	/**
	 * Per-feed buffered logger (setter-injected).
	 *
	 * @since 8.0.0
	 * @var FeedLogger|null
	 */
	private $feed_logger;

	/**
	 * Skroutz per-variation nested-block builder (optional).
	 *
	 * @var SkroutzVariationsBuilder|null
	 */
	private $variations_builder = null;

	/**
	 * Whether the current finalize() got as far as writing the footer — from
	 * then on the working file changed for good, so an error after it can no
	 * longer be waited out and retried (CBT-807).
	 *
	 * @since 8.0.38
	 * @var bool
	 */
	private $wrote_footer = false;

	/**
	 * Whether the last finalize() call reached the footer write (CBT-807).
	 * FeedScheduler holds a finalize that failed because a plugin's files
	 * were being replaced only when this is false.
	 *
	 * @since 8.0.38
	 *
	 * @return bool
	 */
	public function wrote_footer(): bool {
		return $this->wrote_footer;
	}

	/**
	 * Set the Skroutz variations builder.
	 *
	 * Injected via a setter (not the constructor) so the 14-arg DI signature
	 * and its call sites stay untouched. Only the Skroutz channel uses it;
	 * the builder self-gates, so leaving it null simply disables the feature.
	 *
	 * @since 8.0.0
	 *
	 * @param SkroutzVariationsBuilder $builder Variations builder.
	 *
	 * @return void
	 */
	public function set_variations_builder( SkroutzVariationsBuilder $builder ): void {
		$this->variations_builder = $builder;
	}

	/**
	 * Set the per-feed logger instance.
	 *
	 * @since 8.0.0
	 *
	 * @param FeedLogger $feed_logger Per-feed logger.
	 *
	 * @return void
	 */
	public function set_feed_logger( FeedLogger $feed_logger ): void {
		$this->feed_logger = $feed_logger;
	}

	/**
	 * Constructor — receives dependencies via DI.
	 *
	 * Dependencies SHALL NOT be instantiated internally (AD-FEED-001).
	 *
	 * Note: third-party plugin compatibility is NOT a dependency here. The
	 * `ctx-compatibility/` submodule registers V5-shaped hook listeners
	 * during plugin boot, and FeedGenerator fires those V5 hooks
	 * (`woo_feed_filter_product_*`, `before/after_woo_feed_generate_batch_data`,
	 * etc.) during generation — there's no in-process manager object the
	 * generator needs to talk to.
	 *
	 * @since 8.0.0
	 * @implements FEED-FRD-2.1
	 *
	 * @param FeedManager                  $manager          Feed manager for config/progress.
	 * @param Logger|null                  $logger           Logger for performance tracking.
	 * @param CacheWarmer|null             $cache_warmer     Cache warmer for meta priming.
	 * @param ProductRepository|null       $product_repo     Product data resolver.
	 * @param ProductQuery|null            $product_query    Product ID query service.
	 * @param TemplateEngine|null          $template_engine  Template format router.
	 * @param StreamWriter|null            $stream_writer    File I/O writer.
	 * @param TransformPipeline|null       $transform        Data transform pipeline.
	 * @param FilterManager|null           $filter_manager   Product filter manager.
	 * @param BatchCalculator|null         $batch_calculator Adaptive batch size calculator.
	 * @param AttributeNameMapper|null     $attribute_mapper Merchant attribute name mapper.
	 * @param GroupedAttributeBuilder|null $grouped_builder Nested XML structure builder.
	 * @param ReviewResolver|null          $review_resolver  Google review resolver.
	 * @param Filesystem|null              $filesystem       Feed path/URL helper.
	 */
	public function __construct(
		FeedManager $manager,
		$logger = null,
		$cache_warmer = null,
		$product_repo = null,
		$product_query = null,
		$template_engine = null,
		$stream_writer = null,
		$transform = null,
		$filter_manager = null,
		$batch_calculator = null,
		$attribute_mapper = null,
		$grouped_builder = null,
		$review_resolver = null,
		$filesystem = null
	) {
		$this->manager          = $manager;
		$this->logger           = $logger;
		$this->cache_warmer     = $cache_warmer;
		$this->product_repo     = $product_repo;
		$this->product_query    = $product_query;
		$this->template_engine  = $template_engine;
		$this->stream_writer    = $stream_writer;
		$this->transform        = $transform;
		$this->filter_manager   = $filter_manager;
		$this->batch_calculator = $batch_calculator;
		$this->attribute_mapper = $attribute_mapper;
		$this->grouped_builder  = $grouped_builder;
		$this->review_resolver  = $review_resolver;
		$this->filesystem       = $filesystem;
	}

	/**
	 * Process a single batch of products.
	 *
	 * 10-step pipeline per AD-FEED-004:
	 *  1. Capture timing and memory baseline.
	 *  2. Fire ctxfeed_before_generate_batch hook.
	 *  3. Fire before_woo_feed_generate_batch_data V5 bridge hook.
	 *  4. Load config, query product IDs, warm cache.
	 *  5. Loop: get product → filter → resolve → transform → render → write.
	 *  6. Fire after_woo_feed_generate_batch_data V5 bridge hook.
	 *  7. Fire ctxfeed_after_generate_batch hook.
	 *  8. Update progress transient with enriched batch data.
	 *  9. Record batch performance in BatchCalculator and compute next batch size.
	 * 10. Log performance.
	 *
	 * @since 8.0.0
	 * @implements FEED-FRD-2.2, FEED-FRD-2.3, FEED-FRD-8.1, FEED-FRD-9.1, FEED-FRD-11.2, FEED-FRD-11.3
	 * @hook ctxfeed_before_generate_batch Action before batch.
	 * @hook ctxfeed_after_generate_batch Action after batch.
	 * @hook before_woo_feed_generate_batch_data V5 legacy bridge.
	 * @hook after_woo_feed_generate_batch_data V5 legacy bridge.
	 *
	 * @param string $feed_name  Feed slug identifier.
	 * @param int    $offset     Product offset for this batch.
	 * @param int    $batch_size Number of products per batch.
	 * @param array  $context    Additional context data.
	 *
	 * @return array Batch result with 'count' and 'next_batch_size' keys.
	 */
	public function process_batch( string $feed_name, int $offset, int $batch_size, array $context = array() ): array {
		// Every run resolves as a logged-out visitor — the price Google sees
		// on the landing page — whoever started it (CBT-739). Scheduled runs
		// already have no user; manual and browser-driven runs now match.
		// Inside the guest switch, FeedRuntime pins the PHP number/case
		// locale, precision, charset and timezone another plugin may have
		// changed, and restores them after the batch (CBT-810).
		return \CTXFeed\V8\Utility\GuestContext::run(
			function () use ( $feed_name, $offset, $batch_size, $context ): array {
				return FeedRuntime::run(
					function () use ( $feed_name, $offset, $batch_size, $context ): array {
						return $this->run_batch( $feed_name, $offset, $batch_size, $context );
					}
				);
			}
		);
	}

	/**
	 * Start counting this batch's PCRE failures (Regex::begin_batch_tally()).
	 * Never throws: a missing helper only means no feed-log line.
	 *
	 * @since 8.0.39
	 *
	 * @return void
	 */
	private static function begin_regex_tally(): void {
		try {
			if ( is_callable( array( Regex::class, 'begin_batch_tally' ) ) ) {
				Regex::begin_batch_tally();
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Stop counting and return this batch's PCRE failure lines
	 * (Regex::end_batch_tally()). Runs inside the batch's finally, so it
	 * never throws.
	 *
	 * @since 8.0.39
	 *
	 * @return string[]
	 */
	private static function end_regex_tally(): array {
		try {
			if ( is_callable( array( Regex::class, 'end_batch_tally' ) ) ) {
				return Regex::end_batch_tally();
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}

		return array();
	}

	/**
	 * Log a batch-end hook listener that threw (CBT-810).
	 *
	 * System trace plus the feed's own log — never the WooCommerce `ctxfeed`
	 * source, which carries PHP errors only (owner rule).
	 *
	 * @since 8.0.39
	 *
	 * @param string     $hook      Hook name.
	 * @param string     $feed_name Feed slug.
	 * @param \Throwable $error     What the listener threw.
	 * @return void
	 */
	private function log_batch_end_hook_failure( string $hook, string $feed_name, \Throwable $error ): void {
		try {
			$message = sprintf( 'A %s listener failed: %s', $hook, $error->getMessage() );
			if ( $this->logger ) {
				$this->logger->info( '[BATCH] ' . $feed_name . ': ' . $message );
			}
			if ( $this->feed_logger ) {
				$this->feed_logger->warning( $feed_name, $message );
			}
		} catch ( \Throwable $log_error ) {
			// Logging runs inside the batch's finally: it must never replace
			// the batch's own exception.
			unset( $log_error );
		}
	}

	/**
	 * Process one batch (body of process_batch(), already in guest context).
	 *
	 * @since 8.0.36
	 *
	 * @param string $feed_name  Feed slug identifier.
	 * @param int    $offset     Product offset for this batch.
	 * @param int    $batch_size Number of products per batch.
	 * @param array  $context    Additional context data.
	 *
	 * @return array Batch result with 'count' and 'next_batch_size' keys.
	 *
	 * @throws FilesInFlux When a product failed because a plugin's files are being replaced right now (CBT-807).
	 */
	private function run_batch( string $feed_name, int $offset, int $batch_size, array $context = array() ): array {
		// WooCommerce skips its cart helpers on cron/REST requests, which is
		// every way a feed generates, yet core calls them from the tax
		// location lookup that price and shipping resolution both reach.
		// Without this, a store whose tax setup hits that path loses EVERY
		// product in the batch to "Call to undefined function
		// wc_get_chosen_shipping_method_ids()" (CBT-631).
		WooContext::ensure_cart_functions();

		// Bind BatchCalculator to this feed for per-feed history persistence.
		if ( $this->batch_calculator ) {
			$this->batch_calculator->set_feed_name( $feed_name );
		}

		// Fresh product memo per batch — parent objects are reused heavily
		// WITHIN a batch but must never go stale ACROSS batches.
		\CTXFeed\V8\Product\ProductMemo::clear();

		// Fresh shipping time budget per batch (CBT-820). Before 8.0.39 the
		// budget lasted the whole request, so every later batch a runner
		// processed in the same request shipped 0.00 shipping. Only the
		// budget resets — the shipping price memo is kept on purpose (a
		// per-batch flush would recompute every rate). Not loaded yet means
		// nothing was spent (mid-update rule: no autoload from here).
		if ( class_exists( '\CTXFeed\V8\Product\ShippingResolver', false ) && is_callable( array( '\CTXFeed\V8\Product\ShippingResolver', 'reset_budget' ) ) ) {
			\CTXFeed\V8\Product\ShippingResolver::reset_budget();
		}

		// Inter-batch gap: wall-clock the scheduler chain spent idle between
		// the previous batch's end and this one's start. CPU traces cannot
		// see it, yet on cron-weak hosts it can dominate end-to-end time —
		// this number is what decides batch-chaining work.
		$gap_ms = null;
		if ( $this->manager && $offset > 0 ) {
			$prev_progress = $this->manager->get_progress( $feed_name );
			$ended_at      = (float) ( $prev_progress['batch_ended_at'] ?? 0 );
			if ( $ended_at > 0 && microtime( true ) - $ended_at < 3600 ) {
				$gap_ms = round( ( microtime( true ) - $ended_at ) * 1000, 1 );
			}
		}

		// Step 1: Capture timing and memory baseline. @implements FEED-FRD-11.2.
		$start_time   = microtime( true );
		$start_memory = memory_get_usage();

		// Step 2: V8 before hook. @implements FEED-FRD-8.1.
		do_action( 'ctxfeed_before_generate_batch', $feed_name, $offset, $batch_size );

		// Step 3: Load config FIRST so the V5 compat hooks below can pass
		// the Config object (their expected arg shape). The V5 compat shims
		// in `ctx-compatibility/` call `$config->get_feed_currency()`,
		// `$config->get_feed_language()`, etc. on this argument — passing
		// anything else fatals.
		$config = $this->manager->get_config( $feed_name );
		if ( ! $config ) {
			if ( $this->logger ) {
				$this->logger->error( "Feed config not found: {$feed_name}" );
			}
			return array(
				'count'           => 0,
				'next_batch_size' => $batch_size,
			);
		}

		// V5 parity: Google/Facebook/Bing auto-append `identifier_exists`
		// to the mapping when the user hasn't mapped it (GoogleStructure /
		// FacebookStructure / BingStructure). Applied here — before the
		// header write and the product loop — so XML rows and delimited
		// headers/rows all see the same augmented mapping. CHAN-FRD-4.1.
		$config = AutoAttributes::apply( $config );

		// Everything from the batch-start hooks to the end of the product loop
		// runs inside try/finally so the batch-END hooks fire on every exit
		// path. The compat shims restore language and currency there (WPML,
		// Polylang, WOOCS, CURCY, …): when a batch threw, those restores were
		// skipped and the next feed generated in the same process inherited
		// the previous feed's language or currency (CBT-810, plan §1.3). The
		// exception itself still propagates, so the scheduler's hold and
		// smaller-batch retry behave exactly as before.
		//
		// PCRE failures inside this batch (a value kept because a regex hit
		// pcre.backtrack_limit, …) are counted from here and written to the
		// feed's own log below (CBT-822, plan amendment 40).
		self::begin_regex_tally();
		try {
			// Step 4: V5 batch-start hooks — fire AFTER config is loaded so the
			// compat shims (WPML/SitePress/PolylangCompatibility/WOOCSCompatibility/etc.)
			// receive the Config object their callbacks expect. V5 fires both
			// hooks at the same boundary; we mirror that.
			// @implements FEED-FRD-9.1.
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exact V5 legacy hook name; Legacy Bridge compatibility requires it unchanged.
			do_action( 'before_woo_feed_generate_batch_data', $config );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exact V5 legacy hook name; Legacy Bridge compatibility requires it unchanged.
			do_action( 'before_woo_feed_get_product_information', $config );

			// Bind the query to this feed so get_paginated_ids() reads from
			// the snapshot transient seeded at schedule_generation() time.
			// Skipping this binding falls back to running the full
			// WC_Product_Query on every batch, which is the 400×-redundant
			// behaviour we're avoiding for 200K-product catalogs.
			$this->product_query->set_feed_name( $feed_name );

			$ids = $this->product_query->get_paginated_ids( $config, $offset, $batch_size );

			/**
			 * Re-assert the per-run product context before the product loop.
			 *
			 * The ID resolution above is not always a transient read: when the
			 * snapshot is gone — an object cache dropped it between the
			 * scheduler request and this batch, a cache purge, or the snapshot
			 * TTL — ProductQuery runs the live WC_Product_Query here and fires
			 * `ctxfeed_product_query_args` / `ctxfeed_product_ids`. Anything
			 * hooked there (our own compat shims, or any third-party plugin)
			 * can leave the request in a different language or currency than
			 * the feed's, and every row after it then resolves its links,
			 * category paths and taxonomy text in the wrong context —
			 * silently, because the run still "succeeds". A
			 * non-default-language feed whose filters match translated values
			 * came out EMPTY (HelpScout #69241, CBT-628).
			 *
			 * This is a DEDICATED action, not a second fire of the V5
			 * `before_woo_feed_get_product_information` hook: that hook's
			 * once-per-batch sequence is a documented V5 compatibility
			 * contract and third-party listeners rely on it. Compat shims
			 * hook this one to restate what they set at batch start; every
			 * shipped listener is an idempotent switch that returns early
			 * when the context is already the feed's.
			 *
			 * @since 8.0.26
			 *
			 * @param Config $config    Feed configuration.
			 * @param string $feed_name Feed slug.
			 */
			if ( apply_filters( 'ctxfeed_reassert_batch_context_enabled', true, $config, $feed_name ) ) {
				do_action( 'ctxfeed_reassert_batch_context', $config, $feed_name );
			}

			// Products actually SCANNED this batch (the scheduled work). Drives
			// adaptive batch sizing below — recording the post-filter WRITTEN count
			// instead made the size ratchet to BATCH_FLOOR on feeds that filter out
			// many products (a 12K feed collapsed 250 -> 25). @implements FEED-FRD-11.2.
			$scanned = max( count( $ids ), 1 );

			// Batch position for the log lines and the progress record. The
			// number is SEQUENTIAL (batches already done + 1), never derived from
			// offset ÷ batch size: the adaptive size grows mid-run, and dividing
			// by the new size restarted the numbering ("Batch 1/3 … Batch 1/2").
			// The total is a projection from the current size, so it shrinks
			// when the size climbs — that change is logged explicitly.
			$progress_before = $this->manager->get_progress( $feed_name );
			$log_total       = isset( $context['total'] ) ? (int) $context['total'] : 0;
			$log_batch_no    = (int) ( $progress_before['batches_done'] ?? 0 ) + 1;
			$remaining_after = max( 0, $log_total - ( $offset + $batch_size ) );
			$log_batches     = ( $batch_size > 0 ) ? $log_batch_no + (int) ceil( $remaining_after / $batch_size ) : $log_batch_no;

			if ( $this->feed_logger ) {
				$planned = (int) ( $progress_before['batches_total'] ?? 0 );
				if ( $log_batch_no > 1 && $planned > 0 && $planned !== $log_batches ) {
					$this->feed_logger->info(
						$feed_name,
						sprintf( 'Batch size adjusted to %s — now %s', FeedLogger::products( $batch_size ), FeedLogger::batches( $log_batches ) )
					);
				}
				$this->feed_logger->info( $feed_name, sprintf( 'Batch %d/%d — processing…', $log_batch_no, $log_batches ) );
				// Flush immediately: FeedLogger buffers until batch end, so a
				// batch hard-killed mid-run (web-server timeout, OOM) would
				// otherwise vanish from the log without even a start line —
				// which is exactly what made the shipping-batch deaths
				// undiagnosable from the feed log.
				$this->feed_logger->flush( $feed_name );
			}

			$this->cache_warmer->warm( $ids );
			if ( $this->product_repo ) {
				$this->product_repo->warm_related( $ids, $config ); // CBT-908.
			}

			// Pre-compute format and provider (used by init, loop, and grouping).
			$format       = $config->get( 'feedType', 'xml' );
			$format_lower = strtolower( $format );
			$provider     = $config->get_provider();
			$is_xml       = ( 'xml' === $format_lower );

			// A run's first batch starts a fresh promotion set (CBT-716).
			if ( 0 === $offset ) {
				unset( $this->promotions_seen[ $feed_name ] );
				delete_transient( $this->promotions_key( $feed_name ) );
			}

			// NOTE: the canonical per-channel XML item/items wrapper (Google →
			// <item>, googlereview → <review>, …) is resolved inside XMLTemplate
			// from the provider (see Channel\FeedWrapper), so header, rows AND
			// footer stay consistent — the footer renders in finalize() from a
			// separately-built Config, so forcing the wrapper here would only fix
			// the header/rows and leave a mismatched closing tag. TMPL-FRD-4.2.

			// First batch initialization. @implements FEED-FRD-2.3.
			if ( 0 === $offset ) {
				// Stream into a .tmp working file — never the live feed. finalize()
				// atomically swaps it into place, so a mid-run crash leaves the
				// previous good feed untouched (CTX 1.1.4 / Comp 3.5).
				$file_path = $this->get_working_file_path( $feed_name, $format, $provider );

				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Writing the feed file IS the product; StreamWriter needs a real handle for chunked output and WP_Filesystem offers no streaming API.
				$this->stream_writer->open( $file_path, $format );

				// UTF-8 BOM (opt-in) for delimited text feeds — Excel and some
				// receivers only read them as UTF-8 with a leading BOM. Must land
				// before the header, so it's written here on the first batch only.
				if ( in_array( $format_lower, array( 'csv', 'tsv', 'txt' ), true )
					&& 'yes' === $config->get( 'csv_bom', 'no' ) ) {
					$this->stream_writer->write_bom();
				}

				// Pass config so the Custom Template 2 (XML) routing can fire
				// for custom2-merchant providers. PROD-FRD-10.6.
				$template = $this->template_engine->get_template( $format, $config );

				// For CSV/TSV/TXT: write mapped merchant attribute headers.
				if ( in_array( $format_lower, array( 'csv', 'tsv', 'txt' ), true ) && $this->attribute_mapper ) {
					$mattributes = $config->get_merchant_attributes();

					// Structured-only attributes (e.g. Facebook `video`, a nested
					// <video><url> element) have no flat-column form — drop them from
					// the header so it aligns with the rows, which omit them too.
					$mattributes = $this->strip_structured_only_headers( $mattributes );

					// Delimited formats put each nested group (tax, shipping,
					// product_detail, installment, subscription_cost) in ONE
					// column — collapse the per-member entries so the header
					// aligns with build_delimited()'d row data. TMPL-FRD-4.5.
					if ( $this->grouped_builder ) {
						$mattributes = $this->grouped_builder->collapse_delimited_headers( $mattributes, $provider );
					}

					$headers = $this->attribute_mapper->get_mapped_headers( $mattributes, $provider, $format );
					$this->stream_writer->write_header( $this->build_csv_header( $headers, $template, $config ) );
				} else {
					$this->stream_writer->write_header( $template->render_header( $config ) );
				}
			} elseif ( $this->stream_writer ) {
				// Batches after the first run in a FRESH PHP process (each
				// Action Scheduler job is its own request), where the handle
				// opened at offset 0 does not exist. Reopen the partial file
				// in APPEND mode — without this every row from batch 2+
				// wrote to a null handle and was silently dropped, truncating
				// any catalog larger than one batch. Same-process loops
				// (tests, WP-CLI) skip the reopen: the handle is still live.
				$file_path = $this->get_working_file_path( $feed_name, $format, $provider );
				if ( ! $this->stream_writer->is_open() || $this->stream_writer->get_file_path() !== $file_path ) {
					$this->stream_writer->open_append( $file_path, $format );
				}
			}

			// Retry idempotency: the smaller-batch retry (8.0.7) re-runs the SAME
			// offset, but the rows the failed attempt already streamed stay in the
			// working file — so a retried batch shipped partially duplicated. Record
			// the working-file length before this offset writes anything and, when
			// the same offset comes round again, roll the file back to it first.
			// Google Promotions also roll back the promotion ids the batch saw
			// (CBT-807): otherwise the redo drops them all as duplicates.
			$this->arm_batch_marker( $feed_name, $offset, 'google_promotions' === $provider );

			// Step 5: V5 product-loop hooks — fired before the actual iteration
			// begins so compat shims like the Pro `MultiCurrency` orchestrator
			// can swap currency context for the entire batch. V5 signature:
			// ($productIds, $feedRules, $config). PROD-FRD-10.7.
			$feed_rules_array = method_exists( $config, 'to_array' ) ? $config->to_array() : array();
			do_action( 'woo_feed_before_product_loop', $ids, $feed_rules_array, $config );

			// Product loop — filter → resolve → transform → render → write.
			//
			// Wrapped in try/finally so the paired `woo_feed_after_product_loop`
			// teardown ALWAYS fires — even if a row throws — keeping before/after
			// hook listeners balanced (e.g. FeedTaxLocation, MultiCurrency) so
			// their state never leaks past the batch. Any exception still
			// propagates out of the finally.
			$count       = 0;
			$error_count = 0;

			// Time box. A batch must finish well inside Action Scheduler's period
			// (300 s by default) — an action still running past it is stamped
			// failed and RE-QUEUED, so a second copy of the same batch starts while
			// the first is still writing (customer site, 2026-09-03: 2,831 products
			// took 78 s, 3,572 took over 300 s — cost per product is not linear at
			// scale). Rather than trust a projection, stop scanning when the box is
			// used up and hand the remaining ids to the next batch; the scheduler
			// advances by the number actually processed.
			$time_box_seconds = $this->batch_time_box_seconds();
			$deadline         = $start_time + $time_box_seconds;
			$processed_ids    = 0;
			$time_boxed       = false;
			$last_heartbeat   = $start_time;

			// Memory box. Same contract as the time box, for the other resource
			// a batch can exhaust: stop scanning once the request is close to
			// PHP's memory limit and let the next batch continue from there with
			// a fresh pool, instead of fatalling mid-write (CBT-629).
			$memory_box_bytes = $this->batch_memory_box_bytes();
			$memory_boxed     = false;

			// Shipping box. Same contract again: once shipping pricing has used
			// the batch's shipping time budget, stop before the next product and
			// let the next batch (fresh budget) price the rest — never write a
			// product with unpriced 0.00 shipping (owner decision, CBT-820).
			$shipping_boxed = false;

			// Per-stage timing (seconds) + the slowest single product. Costs two
			// microtime() calls per stage per product and answers "where do the
			// milliseconds go?" from a customer log instead of a guess.
			$stage_s = array(
				'load'      => 0.0,
				'filter'    => 0.0,
				'resolve'   => 0.0,
				'transform' => 0.0,
				'render'    => 0.0,
				'write'     => 0.0,
			);
			$slowest = array(
				'id' => 0,
				'ms' => 0.0,
			);

			// Per-stage query counts ($wpdb->num_queries deltas — maintained by
			// WP without SAVEQUERIES). A resolve stage issuing more than a
			// handful of queries per product is the signal for a cache-priming
			// gap; free to collect.
			global $wpdb;
			$track_q = is_object( $wpdb ) && isset( $wpdb->num_queries );
			$stage_q = array_fill_keys( array_keys( $stage_s ), 0 );
			$q_start = $track_q ? (int) $wpdb->num_queries : 0;

			// Exclusion accounting. Products dropped by a filter or that fail to
			// load are NOT errors, so they never appeared in "written / skipped"
			// — a feed could report "3 in batch, 0 written, 0 skipped" with no
			// trace of WHY (support #68913: every product silently excluded).
			// Tally by filter name via FilterManager's ctxfeed_filter_excluded
			// action so the batch log names the responsible filter.
			$excluded_by = array();
			$unloadable  = 0;
			$tally       = static function ( $filter_name ) use ( &$excluded_by ) {
				$key                 = (string) $filter_name;
				$excluded_by[ $key ] = ( $excluded_by[ $key ] ?? 0 ) + 1;
			};
			add_action( 'ctxfeed_filter_excluded', $tally, 10, 1 );

			try {
				foreach ( $ids as $product_id ) {
					$now_ts = microtime( true );
					if ( $processed_ids > 0 && $now_ts >= $deadline ) {
						$time_boxed = true;
						break;
					}
					if ( $processed_ids > 0 && $memory_box_bytes > 0 && Memory::usage() >= $memory_box_bytes ) {
						// Reuses the time-box path: the offset advances by what
						// was scanned and the rest goes to the next batch.
						$time_boxed   = true;
						$memory_boxed = true;
						break;
					}
					if ( $processed_ids > 0 && self::shipping_budget_exhausted() ) {
						// Reuses the time-box path, like the memory box.
						$time_boxed     = true;
						$shipping_boxed = true;
						break;
					}
					++$processed_ids;

					// Heartbeat: touch the progress record every few seconds so the
					// admin sees the count climbing inside a long batch and the
					// stall detector never mistakes a working batch for a dead one.
					if ( ( $now_ts - $last_heartbeat ) >= self::HEARTBEAT_SECONDS ) {
						$last_heartbeat = $now_ts;
						$this->manager->heartbeat( $feed_name, $offset + $processed_ids - 1 );
					}

					// Per-product error isolation. A throw anywhere in ONE
					// product's work — loading it, deciding whether it belongs in
					// the feed, resolving, transforming, rendering, writing — must
					// NOT abort the batch; that would drop every remaining product
					// in it. Log the product id + reason, count it, and move on, so
					// a single malformed product can't break the whole feed
					// (the resilience the V5 engine relied on, made explicit here).
					//
					// The load and filter stages are INSIDE the guard (CBT-632):
					// `should_include()` runs our own filters and the public
					// `ctxfeed_product_should_include` hook, so it executes other
					// plugins' code. A throw there used to escape the loop and kill
					// the batch, which the scheduler then retried at a halved size
					// until it gave up — the whole feed lost to one listener.
					try {
						$p0               = microtime( true );
						$q0               = $track_q ? (int) $wpdb->num_queries : 0;
						$product          = wc_get_product( $product_id );
						$p1               = microtime( true );
						$q1               = $track_q ? (int) $wpdb->num_queries : 0;
						$stage_s['load'] += $p1 - $p0;
						$stage_q['load'] += $q1 - $q0;
						if ( ! $product ) {
							++$unloadable;
							continue;
						}

						// One-slot register: transforms that re-load "their own"
						// product by ID get this object back from ProductMemo.
						\CTXFeed\V8\Product\ProductMemo::remember_current( $product );

						$included           = $this->filter_manager->should_include( $product, $config );
						$p2                 = microtime( true );
						$q2                 = $track_q ? (int) $wpdb->num_queries : 0;
						$stage_s['filter'] += $p2 - $p1;
						$stage_q['filter'] += $q2 - $q1;
						if ( ! $included ) {
							continue;
						}

						// Google Product Review feeds export the product's REVIEWS,
						// not a product row — one <review> entry per approved comment
						// with content and a star rating (V5 GooglereviewStructure).
						// Review entries carry final tag names and bypass the product
						// transform/mapping pipeline.
						if ( 'googlereview' === $provider && $is_xml && $this->review_resolver ) {
							foreach ( $this->review_resolver->resolve( $product, $config ) as $review_entry ) {
								$this->stream_writer->write_row(
									$this->template_engine->render_row( $review_entry, $config, $product )
								);
							}
							// $count tracks PRODUCTS for pagination, not rows written.
							++$count;
							continue;
						}

						$product_data        = $this->product_repo->resolve_single( $product, $config );
						$p3                  = microtime( true );
						$q3                  = $track_q ? (int) $wpdb->num_queries : 0;
						$stage_s['resolve'] += $p3 - $p2;
						$stage_q['resolve'] += $q3 - $q2;
						$transformed         = $this->transform->apply( $product_data, $config );

						// Skroutz native nested <variations>: build per-child variation
						// blocks from a variable parent's children. Config-gated inside
						// the builder (provider=skroutz + variation_* mapped) — a no-op
						// for every other feed. XML-only (Skroutz has no CSV map).
						if ( $this->variations_builder && $is_xml ) {
							$transformed = $this->variations_builder->build( $transformed, $product, $config );
						}

						// For XML: restructure grouped attributes into nested arrays before name mapping.
						// GroupedAttributeBuilder works with internal names and outputs nested groups
						// with merchant-specific sub-element names. @implements TMPL-FRD-4.5.
						if ( $this->grouped_builder && $is_xml ) {
							$transformed = $this->grouped_builder->build( $transformed, $provider, $config->get_feed_country() );
						} elseif ( $this->grouped_builder && in_array( $format_lower, array( 'csv', 'tsv', 'txt' ), true ) ) {
							// Delimited formats: collapse each nested group into one
							// colon-joined column value ("US:CA:8.25:y"), repeated
							// instances comma-joined — Google delimited spec + V5
							// GoogleStructure::get_csv_structure() parity.
							$transformed = $this->grouped_builder->build_delimited( $transformed, $provider, $config->get_feed_country(), true );
						}

						// Structured-only attributes (e.g. Facebook `video`) have no
						// flat-column form — strip them from delimited rows so the data
						// stays aligned with the header, which omits them too. XML and
						// JSON/API keep them.
						if ( in_array( $format_lower, array( 'csv', 'tsv', 'txt' ), true ) ) {
							$transformed = $this->strip_structured_only_row( $transformed );
						}

						// Map remaining flat attribute names to merchant-specific format (e.g., id → g:id for Google XML).
						if ( $this->attribute_mapper ) {
							$transformed = $this->attribute_mapper->map_product_data( $transformed, $provider, $format );
						}

						// Forward the live product so Custom Template 2 (XML) can walk
						// sub-loops (variations/images/categories) defined in the
						// user-supplied template. Other templates ignore this arg.
						// PROD-FRD-10.6.
						$p4                    = microtime( true );
						$q4                    = $track_q ? (int) $wpdb->num_queries : 0;
						$stage_s['transform'] += $p4 - $p3;
						$stage_q['transform'] += $q4 - $q3;
						// Google Promotions: one row per promotion, not per product
						// (CBT-716). A static promotion mapped on every product
						// collapses to a single row; per-product promotion ids stay.
						if ( 'google_promotions' === $provider && ! $this->is_new_promotion( $feed_name, $transformed ) ) {
							$excluded_by['duplicate promotion_id'] = ( $excluded_by['duplicate promotion_id'] ?? 0 ) + 1;
							continue;
						}

						$row                = $this->template_engine->render_row( $transformed, $config, $product );
						$p5                 = microtime( true );
						$q5                 = $track_q ? (int) $wpdb->num_queries : 0;
						$stage_s['render'] += $p5 - $p4;
						$stage_q['render'] += $q5 - $q4;

						// JSON: rows stream with a trailing comma (a streaming writer
						// cannot know which row is last); finalize() trims the final
						// comma before the closing bracket so the document parses.
						if ( 'json' === $format_lower ) {
							$row .= ',';
						}

						$this->stream_writer->write_row( $row );
						$stage_s['write'] += microtime( true ) - $p5;
						$stage_q['write'] += ( $track_q ? (int) $wpdb->num_queries : 0 ) - $q5;
						++$count;

						$product_ms = ( microtime( true ) - $p0 ) * 1000;
						if ( $product_ms > $slowest['ms'] ) {
							$slowest = array(
								'id' => (int) $product_id,
								'ms' => $product_ms,
							);
						}
					} catch ( \Throwable $e ) {
						// A class or file of CTX Feed Pro (or CTX Feed) missing
						// because the plugin is being replaced right now: skipping
						// would publish the feed without this product — stop the
						// batch so the scheduler waits and redoes it (CBT-807).
						// Error path only; a permanently missing class returns ''
						// and the product is skipped as before.
						$in_flux = is_callable( array( \CTXFeed\V8\Bootstrap::class, 'in_flux_reason' ) ) ? \CTXFeed\V8\Bootstrap::in_flux_reason( $e ) : '';
						if ( '' !== $in_flux ) {
							throw new FilesInFlux( $in_flux, $e );
						}

						// Isolate this one product: record it and keep the batch going.
						++$error_count;
						if ( $this->feed_logger ) {
							$this->feed_logger->error(
								$feed_name,
								// SkipReason names a theme's / plugin's file:line (CBT-916);
								// mid-update it may be missing, so fall back to the message.
								sprintf( 'Product #%d skipped — %s', (int) $product_id, class_exists( SkipReason::class ) ? SkipReason::describe( $e ) : $e->getMessage() )
							);
						}
						continue;
					}
				}
			} finally {
				remove_action( 'ctxfeed_filter_excluded', $tally, 10 );

				// Step 6: V5 product-loop after hook — fires on EVERY exit path
				// (success or thrown row) so paired before/after listeners always
				// tear down. PROD-FRD-10.7.
				do_action( 'woo_feed_after_product_loop', $ids, $feed_rules_array, $config );
			}
		} finally {
			// Step 7: V5 batch-end hooks — fired with the Config object on
			// EVERY exit path. Each in its own try/catch: a failing listener is
			// logged and never stops the other hook or replaces the batch's
			// own exception. @implements FEED-FRD-9.1.
			try {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exact V5 legacy hook name; Legacy Bridge compatibility requires it unchanged.
				do_action( 'after_woo_feed_get_product_information', $config );
			} catch ( \Throwable $hook_error ) {
				$this->log_batch_end_hook_failure( 'after_woo_feed_get_product_information', $feed_name, $hook_error );
			}
			try {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exact V5 legacy hook name; Legacy Bridge compatibility requires it unchanged.
				do_action( 'after_woo_feed_generate_batch_data', $config );
			} catch ( \Throwable $hook_error ) {
				$this->log_batch_end_hook_failure( 'after_woo_feed_generate_batch_data', $feed_name, $hook_error );
			}

			// Stop counting on every exit path, so nothing outside a batch
			// (previews, REST) is ever counted against it.
			$regex_failures = self::end_regex_tally();
		}

		// Step 8: V8 after hook. @implements FEED-FRD-8.1.
		do_action( 'ctxfeed_after_generate_batch', $feed_name, $offset, $count );

		// Log batch result — including WHY products were left out.
		$excluded_total = array_sum( $excluded_by );
		if ( $this->feed_logger ) {
			$detail = '';
			if ( $excluded_total > 0 ) {
				arsort( $excluded_by );
				$parts = array();
				foreach ( $excluded_by as $filter_name => $n ) {
					$parts[] = $filter_name . ': ' . $n;
				}
				$detail = ' (' . implode( ', ', $parts ) . ')';
			}

			// Same lines the live console shows, in the same order: the
			// cumulative count, then a skipped line (WARNING) and a
			// left-out-by-filters line (INFO, with the filter names) only
			// when there is something to say. Timing lives in the system
			// trace ([PERF] line), not here.
			$cumulative = min( $offset + $batch_size, $log_total > 0 ? $log_total : $offset + $batch_size );
			$this->feed_logger->info(
				$feed_name,
				sprintf( 'Batch %d/%d — %s processed', $log_batch_no, $log_batches, FeedLogger::products( $cumulative ) )
			);
			if ( $error_count > 0 ) {
				$this->feed_logger->warning(
					$feed_name,
					sprintf( 'Batch %d/%d — %s skipped (errors)', $log_batch_no, $log_batches, FeedLogger::products( $error_count ) )
				);
			}
			if ( $excluded_total > 0 ) {
				$this->feed_logger->info(
					$feed_name,
					sprintf( 'Batch %d/%d — %s left out by your filters%s', $log_batch_no, $log_batches, FeedLogger::products( $excluded_total ), $detail )
				);
			}
			if ( $unloadable > 0 ) {
				$this->feed_logger->warning(
					$feed_name,
					sprintf( 'Batch %d/%d — %s could not be loaded', $log_batch_no, $log_batches, FeedLogger::products( $unloadable ) )
				);
			}
			// A regex that gave up on long values: what was kept instead, per
			// site + pattern (CBT-822). Info, never the WooCommerce log.
			foreach ( $regex_failures as $regex_failure ) {
				$this->feed_logger->info(
					$feed_name,
					sprintf( 'Batch %d/%d — %s', $log_batch_no, $log_batches, $regex_failure )
				);
			}

			// A batch that scanned products but wrote NONE is almost always a
			// filter setting, not a plugin fault — say so, and name the filter.
			if ( 0 === $count && $excluded_total > 0 && $excluded_total >= count( $ids ) ) {
				$top = (string) array_key_first( $excluded_by );
				$this->feed_logger->warning(
					$feed_name,
					sprintf( 'Every product in this batch was excluded — mostly by the "%s" filter. Review the feed\'s Filters / Advanced filters settings (and WooCommerce catalog visibility) if this is unexpected.', $top )
				);
			}
		}

		// Step 8: Update enriched progress. @implements FEED-FRD-2.2.
		$batch_time = microtime( true ) - $start_time;
		$total      = isset( $context['total'] ) ? (int) $context['total'] : 0;
		// The step this batch really covered: every id when it ran to the end,
		// only the ids scanned when the time box cut it short.
		$step      = $time_boxed ? $processed_ids : $batch_size;
		$processed = min( $offset + $step, $total );
		if ( $time_boxed ) {
			$scanned = max( $processed_ids, 1 );
			if ( $this->feed_logger ) {
				if ( $memory_boxed ) {
					$message = sprintf(
						/* translators: 1: products processed in this batch, 2: seconds the batch ran. */
						__( 'Batch paused after %1$s in %2$ds to stay inside the site\'s PHP memory limit — continuing with the rest in the next batch', 'woo-feed' ),
						FeedLogger::products( $processed_ids ),
						(int) round( $batch_time )
					);
				} elseif ( $shipping_boxed ) {
					$message = sprintf(
						/* translators: 1: products processed in this batch, 2: seconds the batch ran. */
						__( 'Batch paused after %1$s in %2$ds to stay inside the shipping price time budget — continuing with the rest in the next batch', 'woo-feed' ),
						FeedLogger::products( $processed_ids ),
						(int) round( $batch_time )
					);
				} else {
					$message = sprintf(
						/* translators: 1: products processed in this batch, 2: seconds the batch ran. */
						__( 'Batch paused after %1$s in %2$ds to stay inside the scheduler time limit — continuing with the rest in the next batch', 'woo-feed' ),
						FeedLogger::products( $processed_ids ),
						(int) round( $batch_time )
					);
				}

				$this->feed_logger->info( $feed_name, $message );
			}
		}

		// Batch number / projected total — the sequential values computed at
		// batch start (see above), so progress, log and console agree.
		$batch_number  = $log_batch_no;
		$batches_total = $log_batches;

		// Compute rolling average batch time for ETA estimation.
		$progress          = $this->manager->get_progress( $feed_name );
		$prev_avg          = (float) $progress['avg_batch_time'];
		$avg_batch_time    = ( $prev_avg > 0 )
			? ( $prev_avg + $batch_time ) / 2.0
			: $batch_time;
		$remaining_batches = max( 0, $batches_total - $batch_number );
		$eta_seconds       = (int) round( $remaining_batches * $avg_batch_time );

		$this->manager->update_progress(
			$feed_name,
			array(
				'current'             => $processed,
				'total'               => $total,
				'status'              => 'generating',
				'batch_size'          => $batch_size,
				'batches_done'        => $batch_number,
				'batches_total'       => $batches_total,
				'eta_seconds'         => $eta_seconds,
				'avg_batch_time'      => round( $avg_batch_time, 4 ),
				// Live-log-console feed: per-batch outcome + cumulative
				// skips, so the Manage Feeds console can render real
				// "N products -> tmp file" / "N skipped" lines without
				// polling the log file. Read-only additions to the same
				// progress write that already happens each batch.
				'last_batch_written'  => $count,
				'last_batch_skipped'  => $error_count,
				'last_batch_excluded' => $excluded_total,
				'skipped_total'       => (int) ( $progress['skipped_total'] ?? 0 ) + $error_count,
				// Cumulative products actually WRITTEN to the file. The
				// completed record keeps it (current is forced to total at
				// finalize), so the UI can warn when a run ends with 0
				// products — the silently-empty-filter class (#69014).
				'written_total'       => (int) ( $progress['written_total'] ?? 0 ) + $count,
				// A short write (disk full / quota / I/O error) damages the
				// working file; it is sticky for the run so finalize never
				// publishes it (CBT-710).
				// The first batch starts the run clean, so an earlier failed
				// run can never block later ones.
				'write_failed'        => ( $offset > 0 && ! empty( $progress['write_failed'] ) ) || $this->stream_writer->has_write_error(),
				// End-of-batch stamp: the NEXT batch reports the scheduler
				// gap (its start minus this) as gap_ms in the [PERF] trace.
				'batch_ended_at'      => microtime( true ),
			) 
		);

		// Step 9: Record batch performance and compute adaptive next size. @implements FEED-FRD-11.2, FEED-FRD-11.3.
		$memory_delta    = memory_get_usage() - $start_memory;
		$next_batch_size = $batch_size;

		if ( $this->batch_calculator ) {
			// Record SCANNED products (the batch size actually attempted), not the
			// post-filter written $count — otherwise the adaptive size anchors to
			// the survivor count and spirals to BATCH_FLOOR on heavily-filtered feeds.
			$this->batch_calculator->record_batch( $scanned, $batch_time, $memory_delta );
			$next_batch_size = $this->batch_calculator->calculate_next();

			// Unattended (auto-update) runs keep a lower ceiling than manual
			// ones — see BatchCalculator::SCHEDULED_BATCH_CEILING.
			if ( 'scheduled' === (string) ( $progress['trigger'] ?? '' ) ) {
				$next_batch_size = min( $next_batch_size, BatchCalculator::SCHEDULED_BATCH_CEILING );
			}
		}

		// A single product costing over a second is pathological (a resolver
		// stuck on it, a huge description, an external call) — name it in the
		// feed log so support can go straight to the product.
		$slow_threshold_ms = (float) apply_filters( 'ctxfeed_slow_product_ms', 1000.0 );
		if ( $this->feed_logger && $slowest['ms'] >= $slow_threshold_ms ) {
			$this->feed_logger->info(
				$feed_name,
				sprintf( 'Product #%d alone took %ds to resolve — worth investigating', $slowest['id'], (int) round( $slowest['ms'] / 1000 ) )
			);
		}

		// Step 10: Performance trace (debug-mode system log). @implements FEED-FRD-2.5.
		$duration_ms = $batch_time * 1000;
		if ( $this->logger ) {
			$this->logger->debug(
				"[PERF] Batch at offset {$offset}",
				array(
					'duration_ms'     => round( $duration_ms, 2 ),
					'products'        => $count,
					'feed_name'       => $feed_name,
					'offset'          => $offset,
					'batch_size'      => $batch_size,
					'next_batch_size' => $next_batch_size,
					'batch_time_sec'  => round( $batch_time, 4 ),
					'memory_delta_kb' => round( $memory_delta / 1024, 1 ),
					'stage_ms'        => array_map( static fn( $sec ) => round( $sec * 1000, 1 ), $stage_s ),
					'stage_queries'   => $stage_q,
					'queries'         => $track_q ? (int) $wpdb->num_queries - $q_start : 0,
					'top_attrs_ms'    => $this->product_repo ? $this->product_repo->drain_attr_timings() : array(),
					'gap_ms'          => $gap_ms,
					'slowest_product' => $slowest['id'],
					'slowest_ms'      => round( $slowest['ms'], 1 ),
				) 
			);
		}

		// Flush per-feed log buffer to disk (single I/O per batch).
		if ( $this->feed_logger ) {
			$this->feed_logger->flush( $feed_name );
		}

		return array(
			'count'           => $count,
			'next_batch_size' => $next_batch_size,
			'errors'          => $error_count,
			// Ids this batch consumed — the scheduler advances the offset by
			// this, not by the nominal batch size (differs when time-boxed).
			'step'            => $step,
			'time_boxed'      => $time_boxed,
			// True when the pause was the memory box rather than the clock.
			'memory_boxed'    => $memory_boxed,
			// True when the pause was the shipping time budget (CBT-820).
			'shipping_boxed'  => $shipping_boxed,
			// Where the batch's time went (ms per pipeline stage) and the
			// single most expensive product — the same data the [PERF] trace
			// logs, exposed for callers and tests.
			'stage_ms'        => array_map( static fn( $sec ) => round( $sec * 1000, 1 ), $stage_s ),
			'stage_queries'   => $stage_q,
			'gap_ms'          => $gap_ms,
			'slowest_product' => $slowest['id'],
			'slowest_ms'      => round( $slowest['ms'], 1 ),
		);
	}

	/**
	 * Whether this batch's shipping time budget is used up (CBT-820).
	 *
	 * False while ShippingResolver is not loaded: nothing has been spent.
	 * Checked with autoload off and is_callable(), per the mid-update rule.
	 *
	 * @since 8.0.39
	 *
	 * @return bool
	 */
	private static function shipping_budget_exhausted(): bool {
		return class_exists( '\CTXFeed\V8\Product\ShippingResolver', false )
			&& is_callable( array( '\CTXFeed\V8\Product\ShippingResolver', 'budget_exhausted' ) )
			&& \CTXFeed\V8\Product\ShippingResolver::budget_exhausted();
	}

	/**
	 * Seconds one batch may spend scanning products before it hands the rest
	 * to the next batch: 60% of the batch time budget (the shorter of PHP's
	 * limit and Action Scheduler's period), so the batch, its progress write
	 * and the next-batch scheduling all fit inside the period.
	 *
	 * @since 8.0.10
	 *
	 * @return float Seconds.
	 */
	private function batch_time_box_seconds(): float {
		$budget = $this->batch_calculator ? (float) $this->batch_calculator->time_budget_seconds() : 300.0;
		$box    = $budget * self::TIME_BOX_SHARE;

		/**
		 * Filter the per-batch time box (seconds of product scanning before a
		 * batch hands over to the next one).
		 *
		 * @since 8.0.10
		 *
		 * @param float $box    Seconds.
		 * @param float $budget The underlying time budget (seconds).
		 */
		return max( 0.0, (float) apply_filters( 'ctxfeed_batch_time_box_seconds', $box, $budget ) );
	}

	/**
	 * Memory usage at which a batch stops scanning and hands the rest to the
	 * next batch: 85% of PHP's memory limit.
	 *
	 * Returns 0 when there is no limit to stay inside, which disables the
	 * check.
	 *
	 * @since 8.0.26
	 *
	 * @return float Bytes, or 0 to disable.
	 */
	private function batch_memory_box_bytes(): float {
		$limit = Memory::limit_bytes();
		$box   = $limit > 0 ? $limit * self::MEMORY_BOX_SHARE : 0.0;

		/**
		 * Filter the per-batch memory box (bytes of process memory before a
		 * batch hands over to the next one). Return 0 to disable it.
		 *
		 * @since 8.0.26
		 *
		 * @param float $box   Bytes.
		 * @param float $limit The PHP memory limit in bytes (0 = unlimited).
		 */
		return max( 0.0, (float) apply_filters( 'ctxfeed_batch_memory_box_bytes', $box, $limit ) );
	}

	/**
	 * Finalize feed generation.
	 *
	 * Writes footer, closes file, runs health analysis, updates progress,
	 * triggers export if configured, and fires finalization hook.
	 *
	 * @since 8.0.0
	 * @implements FEED-FRD-2.4
	 * @hook ctxfeed_feed_finalized Action after feed finalization.
	 *
	 * @param string $feed_name Feed slug identifier.
	 *
	 * @return void
	 */
	public function finalize( string $feed_name ): void {
		// Same pinned PHP state as the batches: the footer, promotion, upload
		// and ctx_feed_after_save_feed_file listeners run here (CBT-810).
		FeedRuntime::run(
			function () use ( $feed_name ): void {
				$this->run_finalize( $feed_name );
			}
		);
	}

	/**
	 * Body of finalize(), already inside FeedRuntime.
	 *
	 * @since 8.0.39
	 *
	 * @param string $feed_name Feed slug identifier.
	 *
	 * @return void
	 */
	private function run_finalize( string $feed_name ): void {
		$this->wrote_footer = false;

		$config = $this->manager->get_config( $feed_name );
		if ( ! $config ) {
			return;
		}

		$format   = $config->get( 'feedType', 'xml' );
		$provider = $config->get_provider();

		// Duplicate-finalize belt (the scheduler guards this too): the run's
		// working file is RENAMED away by promotion, so its absence means the
		// run was already finalized (or never wrote a batch — offset 0 always
		// creates it). Proceeding would recreate an empty working file via
		// open_append below, write only the footer newline, and promote a
		// 1-byte file over the feed the first finalize just published, since
		// progress still reports the full product total (#68345). The
		// same-process path (tests, WP-CLI) keeps its open handle and is
		// exempt — the file exists while the handle is open anyway.
		$working_path = $this->get_working_file_path( $feed_name, $format, $provider );
		$same_process = $this->stream_writer->is_open() && $this->stream_writer->get_file_path() === $working_path;
		if ( ! $same_process && ! file_exists( $working_path ) ) {
			if ( $this->feed_logger ) {
				$this->feed_logger->info( $feed_name, 'Finalize skipped — the feed file was already published by an earlier finalize.' );
				$this->feed_logger->flush( $feed_name );
			}
			return;
		}

		if ( $this->feed_logger ) {
			$this->feed_logger->info( $feed_name, 'Writing the final feed file…' );
			$this->feed_logger->flush( $feed_name );
		}

		// Write footer and close. @implements FEED-FRD-2.4.
		// Pass config so the Custom Template 2 (XML) routing can fire for
		// custom2-merchant providers. PROD-FRD-10.6.
		$template = $this->template_engine->get_template( $format, $config );

		// finalize() runs in its own Action Scheduler request — the batch
		// handles don't exist here. Reopen the completed file in APPEND
		// mode so the footer lands at the end (and get_file_path() below
		// resolves for promote/export). The path must match the batch write
		// path exactly (same provider-nested location) or the footer lands
		// in a different file.
		if ( ! $same_process ) {
			$this->stream_writer->open_append( $working_path, $format );
		}

		// JSON: drop the last row's trailing comma before the closing
		// bracket — rows stream with trailing commas (see process_batch).
		if ( 'json' === strtolower( (string) $format ) ) {
			$this->stream_writer->trim_trailing( ',' . PHP_EOL );
		}

		// Render first (Custom Template 2 is a Pro engine and can throw while
		// Pro is being replaced), then mark the point of no return: from the
		// footer write on, the working file is no longer a clean body.
		$footer             = $template->render_footer( $config );
		$this->wrote_footer = true;
		$this->stream_writer->write_footer( $footer );
		$this->stream_writer->close();
		$footer_write_failed = $this->stream_writer->has_write_error();
		$this->clear_batch_marker( $feed_name );

		// Atomic delivery: the whole run streamed into $working_path, so the
		// live feed was never touched. Swap it into place now — unless the run
		// produced 0 products and a previously-good feed exists, in which case
		// keep the last good feed rather than publish a suddenly-empty one
		// (CTX 1.1.4 / Comp 3.5). $file_path is the LIVE path from here on.
		$file_path     = $this->get_feed_file_path( $feed_name, $format, $provider );
		$progress      = $this->manager->get_progress( $feed_name );
		$product_total = isset( $progress['total'] ) ? (int) $progress['total'] : 0;
		$written_total = isset( $progress['written_total'] ) ? (int) $progress['written_total'] : 0;
		$skipped_total = isset( $progress['skipped_total'] ) ? (int) $progress['skipped_total'] : 0;

		// A run where every product threw is NOT an empty catalog — it is a
		// broken run, and publishing its header-only file would replace a
		// good feed with nothing (CBT-631: one store lost its feed to a
		// 95-byte file after all 91 products failed on the same error).
		// Products dropped by FILTERS count as excluded, not skipped, so
		// this never catches a feed that is legitimately empty.
		$run_failed = $product_total > 0 && $written_total < 1 && $skipped_total > 0;

		// A file whose rows could not all be written (disk full, quota, I/O
		// error) is truncated: publishing it replaced the good live feed with
		// a broken one while reporting "N products exported" (CBT-710).
		$write_failed = ! empty( $progress['write_failed'] ) || $footer_write_failed;

		// Set when a 0-product run kept the previous feed file: that file is
		// the OLD feed, so this run must not stamp "Last updated" (CBT-724).
		$kept_previous = false;

		if ( $write_failed ) {
			$kept = file_exists( $file_path ) && (int) filesize( $file_path ) > 0;
			if ( file_exists( $working_path ) ) {
				wp_delete_file( $working_path );
			}
			if ( $this->logger ) {
				$this->logger->error( "The feed file could not be written completely; it was not published: {$feed_name}", array( 'kept' => $kept ? $file_path : 'none' ) );
			}
			if ( $this->feed_logger ) {
				$this->feed_logger->error(
					$feed_name,
					$kept
						? 'The feed file could not be written completely (the server disk or storage quota may be full) — the previous feed file was kept. Free up space and generate again.'
						: 'The feed file could not be written completely (the server disk or storage quota may be full) and there is no previous feed to fall back on. Free up space and generate again.'
				);
				$this->feed_logger->flush( $feed_name );
			}
			$run_failed = true;
		} elseif ( $run_failed ) {
			$kept = file_exists( $file_path ) && (int) filesize( $file_path ) > 0;

			if ( file_exists( $working_path ) ) {
				wp_delete_file( $working_path );
			}

			if ( $this->logger ) {
				$this->logger->error(
					"Every product failed; the feed was not published: {$feed_name}",
					array(
						'products' => $product_total,
						'skipped'  => $skipped_total,
						'kept'     => $kept ? $file_path : 'none',
					)
				);
			}

			if ( $this->feed_logger ) {
				$this->feed_logger->error(
					$feed_name,
					$kept
						? sprintf( 'Every product failed — nothing was written, so the previous feed file was kept. Fix the errors above and generate again. (%s attempted)', FeedLogger::products( $product_total ) )
						: sprintf( 'Every product failed — nothing was written and there is no previous feed to fall back on. Fix the errors above and generate again. (%s attempted)', FeedLogger::products( $product_total ) )
				);
				$this->feed_logger->flush( $feed_name );
			}
		} elseif ( 'kept' === ( $promotion = $this->promote_working_file( $working_path, $file_path, $product_total, $feed_name ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.Found, Squiz.PHP.DisallowMultipleAssignments.FoundInControlStructure -- One call decides the branch; its result picks kept vs rename_failed below.
			$kept_previous = true;
			if ( $this->feed_logger ) {
				$this->feed_logger->warning( $feed_name, 'This run found 0 products, so the previous feed file was kept and "Last updated" was not changed. Check the feed\'s filters and that products are published, then generate again.' );
				$this->feed_logger->flush( $feed_name );
			}
		} elseif ( 'rename_failed' === $promotion ) {
			// The finished file could not replace the live one: the live
			// feed is the PREVIOUS run's, so this run must not be stamped
			// as freshly updated (CBT-710). The orphaned working file goes too.
			if ( file_exists( $working_path ) ) {
				wp_delete_file( $working_path );
			}
			if ( $this->logger ) {
				$this->logger->error( "The finished feed could not replace the live file (rename failed): {$feed_name}", array( 'feed' => $file_path ) );
			}
			if ( $this->feed_logger ) {
				$this->feed_logger->error( $feed_name, 'The new feed file could not replace the live one (file permissions or storage) — the previous feed file is still served. Check the uploads folder permissions and generate again.' );
				$this->feed_logger->flush( $feed_name );
			}
			$run_failed = true;
		}

		// Self-heal the #68989 directory fork: while sanitize_file_name was
		// mangling the feed-type folder, generations landed in
		// `{provider}/unnamed-file.{ext}/` instead of `{provider}/{ext}/`.
		// Now that the file promotes to the correct path again, delete the
		// stale forked copy so nothing keeps serving (or confusing anyone
		// with) an outdated duplicate of this feed.
		$this->cleanup_forked_feed_copy( $file_path, $format );

		// Promote feed: update wf_feed_ with URL and timestamp. A failed run
		// published nothing, so it must not stamp the feed as freshly
		// updated — the file on disk is the PREVIOUS run's.
		if ( ! empty( $file_path ) && ! $run_failed && ! $kept_previous ) {
			$this->manager->promote_feed( $feed_name, $file_path );
		}

		// V5-compat "after the feed file is saved" hook (V5 parity:
		// FeedHelper::save_feed_file fired this once the live feed was written).
		// Fires UNCONDITIONALLY — even a 0-product run toggled per-run global
		// state during its batches that a compat shim must now restore. The
		// WPML/WCML multi-currency shim uses this to restore the store's
		// WooCommerce currency mode it forced to `by_language` while resolving,
		// so the site isn't left permanently switched. Wrapped so a listener
		// cannot crash finalization.
		try {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- V5-parity hook name: the Pro WPML/WCML compat shim listens on this EXACT legacy name (`ctx_feed_after_save_feed_file`, as fired by V5 FeedHelper). Renaming it to a `ctxfeed_` prefix would silently break that compat listener.
			do_action( 'ctx_feed_after_save_feed_file', $feed_name, $config );
		} catch ( \Throwable $e ) {
			if ( $this->logger ) {
				$this->logger->error( "after_save_feed_file hook error (non-fatal): {$feed_name}", array( 'error' => $e->getMessage() ) );
			}
		}

		// Health analysis. @implements FEED-FRD-2.4.
		$health_score = 0;
		try {
			$health        = new FeedHealth();
			$health_result = $health->analyze( $feed_name, $config );
			$health_score  = $health_result['score'];
		} catch ( \Throwable $e ) {
			if ( $this->logger ) {
				$this->logger->error( "Health analysis failed (non-fatal): {$feed_name}", array( 'error' => $e->getMessage() ) );
			}
		}

		// Export (FTP / SFTP upload) if configured. @implements FEED-FRD-5.1.
		// Runs BEFORE the run is marked completed (CBT-737): the status stays
		// 'finalizing' while the file uploads, the progress record carries the
		// bytes sent so the admin console shows the upload, and the run is
		// still "in progress" — a second run cannot start mid-upload.
		try {
			$exporter = new FeedRemoteTransport();
			if ( $this->feed_logger ) {
				$exporter->set_feed_logger( $this->feed_logger );
			}
			$exporter->set_progress_callback(
				function ( $state, $sent, $total, $protocol ) use ( $feed_name ) {
					$this->manager->update_progress(
						$feed_name,
						array(
							'upload_status'   => (string) $state,
							'upload_sent'     => (int) $sent,
							'upload_total'    => (int) $total,
							'upload_protocol' => (string) $protocol,
						)
					);
					// A long upload must not outlive the site-wide lock.
					if ( $this->batch_calculator ) {
						$this->batch_calculator->acquire_lock( $feed_name );
					}
				}
			);
			// Use the LIVE feed path (the working file was renamed on promote).
			$exporter->export( $feed_name, $file_path, $config );
		} catch ( \Throwable $e ) {
			// Export failure must not prevent feed completion.
			if ( $this->logger ) {
				$this->logger->error( "Feed export failed (non-fatal): {$feed_name}", array( 'error' => $e->getMessage() ) );
			}
		}

		// Update progress. A run that wrote nothing because every product
		// failed reports `failed`, not `completed` — the admin must see that
		// the live file is stale. @implements FEED-FRD-10.1.
		$progress = $this->manager->get_progress( $feed_name );
		$this->manager->update_progress(
			$feed_name,
			array(
				'current'       => $progress['total'],
				'total'         => $progress['total'],
				'status'        => $run_failed ? 'failed' : 'completed',
				'kept_previous' => $kept_previous,
			) 
		);


		// Clean up BatchCalculator state: persist this run's measured
		// per-product time for the next run's first-batch seed, then clear
		// history and release lock.
		if ( $this->batch_calculator ) {
			$this->batch_calculator->set_feed_name( $feed_name );
			$this->batch_calculator->persist_time_per();
			$this->batch_calculator->clear_history( $feed_name );
			$this->batch_calculator->release_lock( $feed_name );
		}

		// Drop the product-ID snapshot so the next generation cycle picks
		// up newly-added or removed products from a fresh query.
		if ( $this->product_query ) {
			$this->product_query->clear_snapshot( $feed_name );
		}

		// Finalization hook — wrapped so third-party/dashboard listeners
		// cannot crash the generation pipeline. @implements FEED-FRD-8.1.
		try {
			do_action( 'ctxfeed_feed_finalized', $feed_name, $health_score );
		} catch ( \Throwable $e ) {
			if ( $this->logger ) {
				$this->logger->error( "Finalization hook error (non-fatal): {$feed_name}", array( 'error' => $e->getMessage() ) );
			}
		}

		if ( $this->logger ) {
			$this->logger->info(
				"Feed finalized: {$feed_name}",
				array(
					'health_score' => $health_score,
				) 
			);
		}

		// Write completion footer to per-feed log.
		if ( $this->feed_logger ) {
			// $file_path is the promoted (final) feed file; the writer still
			// points at the renamed-away working file, which no longer exists.
			$file_size = ( ! empty( $file_path ) && file_exists( $file_path ) ) ? size_format( filesize( $file_path ) ) : 'N/A';

			// Report what the feed CONTAINS, not what the run scanned: a run
			// that skipped every product used to sign off with "Completed —
			// 91 products exported" above a 95-byte file (CBT-631).
			$this->feed_logger->complete(
				$feed_name,
				array(
					'total_products' => $written_total,
					'health_score'   => $health_score . '%',
					'file_size'      => $file_size,
				) 
			);
		}
	}

	/**
	 * Merchant attributes that only exist in structured formats (XML, JSON/API)
	 * and have no flat CSV/TSV/TXT column form — e.g. Facebook `video`, which
	 * renders as a nested <video><url> element. Filterable so channels and
	 * extensions can register their own structured-only attributes.
	 *
	 * @since 8.0.4
	 *
	 * @return string[] Base merchant-attribute names (without any ##N suffix).
	 */
	private function structured_only_attributes(): array {
		/**
		 * Filter the attributes that render only in structured formats and are
		 * dropped from flat CSV/TSV/TXT feeds.
		 *
		 * @since 8.0.4
		 *
		 * @param string[] $attrs Base merchant-attribute names.
		 */
		return (array) apply_filters( 'ctxfeed_structured_only_attributes', array( 'video' ) );
	}

	/**
	 * Drop structured-only attribute NAMES from a flat header list.
	 *
	 * @since 8.0.4
	 *
	 * @param string[] $mattributes Merchant attribute names.
	 * @return string[] Re-indexed list without the structured-only names.
	 */
	private function strip_structured_only_headers( array $mattributes ): array {
		$only = $this->structured_only_attributes();
		if ( empty( $only ) ) {
			return $mattributes;
		}
		return array_values(
			array_filter(
				$mattributes,
				static function ( $name ) use ( $only ) {
					return ! in_array( ProductRepository::strip_dup_suffix( (string) $name ), $only, true );
				}
			)
		);
	}

	/**
	 * Drop structured-only attribute KEYS (including ##N repeats) from a flat
	 * row's product data, so delimited rows align with the header (which omits
	 * them too).
	 *
	 * @since 8.0.4
	 *
	 * @param array $data Product data keyed by attribute name.
	 * @return array Product data without the structured-only keys.
	 */
	private function strip_structured_only_row( array $data ): array {
		$only = $this->structured_only_attributes();
		if ( empty( $only ) ) {
			return $data;
		}
		foreach ( array_keys( $data ) as $key ) {
			if ( in_array( ProductRepository::strip_dup_suffix( (string) $key ), $only, true ) ) {
				unset( $data[ $key ] );
			}
		}
		return $data;
	}

	/**
	 * Build a CSV/TSV/TXT header row from mapped header names.
	 *
	 * CSV/TSV delegate to CSVTemplate::render_columns() so the header uses the
	 * CONFIGURED enclosure and the rows' QUOTE_ALL quoting (never a hardcoded
	 * "); TXT is raw tab-joined; other templates fall back to minimal fputcsv.
	 *
	 * @since 8.0.0
	 *
	 * @param array             $headers  Mapped header names.
	 * @param TemplateInterface $template CSV/TXT template instance.
	 * @param Config            $config   Feed configuration (delimiter/enclosure).
	 *
	 * @return string Delimited header row.
	 */
	private function build_csv_header( array $headers, $template, Config $config ): string {
		$delimiter = ',';

		// Use template's delimiter if available (CSVTemplate exposes get_delimiter).
		if ( method_exists( $template, 'get_delimiter' ) ) {
			$delimiter = $template->get_delimiter();
		}

		// TXT rows are RAW-joined with the CONFIGURED delimiter/enclosure
		// (TXTTemplate::render_row never fputcsv-quotes), so the header is
		// rendered by the same template code — never get_delimiter()'s
		// hardcoded tab (CBT-696). V5 parity: TXT is plain text, not CSV.
		// TMPL-FRD-4.5.
		if ( $template instanceof \CTXFeed\V8\Template\TXTTemplate ) {
			return $template->render_columns( $headers, $config );
		}

		// CSV/TSV: render the header through the template's OWN formatter, so it
		// uses the CONFIGURED enclosure and the rows' QUOTE_ALL quoting — never a
		// hardcoded ". Otherwise a single-quote (or any custom) enclosure feed
		// emitted a double-quoted header its data rows never carried, and CSV
		// consumers (Google Merchant, Excel, Numbers) misparsed the mismatch.
		if ( $template instanceof \CTXFeed\V8\Template\CSVTemplate ) {
			return $template->render_columns( $headers, $config );
		}

		// Fallback (unknown template): minimal fputcsv with the default enclosure.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Intentional use of php://temp for CSV formatting.
		$stream = fopen( 'php://temp', 'r+' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fputcsv, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fputcsv -- Formats a CSV header line into an in-memory php://temp stream (no filesystem write); needed for proper CSV escaping.
		fputcsv( $stream, $headers, $delimiter, '"', '\\' ); // Explicit escape (PHP 8.4 deprecation, CBT-719).
		rewind( $stream );
		// CR/LF only — a bare rtrim() would eat the trailing tab of an empty
		// last header column in a tab-delimited feed (see CSVTemplate).
		$line = rtrim( stream_get_contents( $stream ), "\r\n" );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing php://temp stream.
		fclose( $stream );

		return $line;
	}

	/**
	 * Get the feed file path based on feed name and format.
	 *
	 * @since 8.0.0
	 *
	 * @param string $feed_name Feed slug identifier.
	 * @param string $format    Feed format (xml, csv, json, etc.).
	 * @param string $provider  Channel provider slug — nests the file under
	 *                          `woo-feed/{provider}/{format}/` (V5 layout) so
	 *                          the public feed URL is unchanged after a V5→V8
	 *                          upgrade. Empty keeps the flat layout.
	 *
	 * @return string Full file path.
	 */
	private function get_feed_file_path( string $feed_name, string $format, string $provider = '' ): string {
		// Single source of truth for the feed output path. Delegating to the
		// Filesystem utility (always injected in production) keeps generation,
		// duplication, and URL building in agreement and honors the
		// `ctxfeed_feed_dir` filter. The inline fallback (canonical
		// {uploads}/woo-feed/) only applies if the class is constructed without
		// the dependency — defensive; production always injects it.
		if ( $this->filesystem instanceof Filesystem ) {
			return $this->filesystem->get_feed_path( $feed_name, $format, $provider );
		}

		$upload_dir = wp_upload_dir();
		$feed_dir   = trailingslashit( $upload_dir['basedir'] ) . 'woo-feed/';
		if ( '' !== $provider ) {
			// Filesystem::sanitize_dir_segment, NOT sanitize_file_name —
			// recent WP rewrites 'tsv'/'csv'/'txt' to 'unnamed-file.{ext}'
			// and forks the feed directory (#68989). Must stay in lockstep
			// with Filesystem::feed_sub_path().
			$feed_dir .= trailingslashit( Filesystem::sanitize_dir_segment( $provider ) )
				. trailingslashit( Filesystem::sanitize_dir_segment( $format ) );
		}

		if ( ! is_dir( $feed_dir ) ) {
			wp_mkdir_p( $feed_dir );
		}

		return $feed_dir . sanitize_file_name( $feed_name ) . '.' . $format;
	}

	/**
	 * Delete this feed's stale copy from the `unnamed-file.{ext}/` directory
	 * fork (#68989), including its leftover working file, and prune the
	 * forked directory once it is empty. No-op when no fork exists.
	 *
	 * @since 8.0.14
	 *
	 * @param string $file_path Correct (promoted) feed file path.
	 * @param string $format    Feed format / extension.
	 * @return void
	 */
	private function cleanup_forked_feed_copy( string $file_path, string $format ): void {
		$ext     = strtolower( (string) $format );
		$correct = '/' . $ext . '/';
		$forked  = '/unnamed-file.' . $ext . '/';

		if ( false === strpos( $file_path, $correct ) ) {
			return;
		}

		// Replace only the LAST occurrence — the type directory next to the
		// file name — so a provider or feed name containing "/{ext}/" can
		// never be rewritten.
		$pos         = strrpos( $file_path, $correct );
		$forked_path = substr_replace( $file_path, $forked, $pos, strlen( $correct ) );

		foreach ( array( $forked_path, $forked_path . self::WORKING_SUFFIX ) as $stale ) {
			if ( file_exists( $stale ) && function_exists( 'wp_delete_file' ) ) {
				wp_delete_file( $stale );
			}
		}

		$forked_dir = dirname( $forked_path );
		if ( is_dir( $forked_dir ) ) {
			$remaining = glob( trailingslashit( $forked_dir ) . '*' );
			if ( is_array( $remaining ) && 0 === count( $remaining ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPressVIPMinimum.Functions.RestrictedFunctions.directory_rmdir -- Removing our own now-empty forked feed directory; WP_Filesystem offers no benefit for a local rmdir.
				rmdir( $forked_dir );
			}
		}
	}

	/**
	 * Promotion keys already written in this run, per feed (CBT-716).
	 *
	 * @var array<string,array<string,bool>>
	 */
	private $promotions_seen = array();

	/**
	 * Whether a Google Promotions row is the first with its promotion_id in
	 * this run — Google wants ONE row per promotion, while the engine walks
	 * products. Rows without an id are keyed by their full content. The set
	 * survives across batches in a transient, reset by the run's first batch.
	 *
	 * @since 8.0.32
	 *
	 * @param string $feed_name Feed slug.
	 * @param array  $row       Mapped row data.
	 * @return bool
	 */
	private function is_new_promotion( string $feed_name, array $row ): bool {
		$key = $this->promotions_key( $feed_name );
		$this->promotions_seen_now( $feed_name );

		$id = '';
		foreach ( array( 'promotion_id', 'g:promotion_id' ) as $name ) {
			if ( isset( $row[ $name ] ) && is_scalar( $row[ $name ] ) && '' !== trim( (string) $row[ $name ] ) ) {
				$id = 'id:' . trim( (string) $row[ $name ] );
				break;
			}
		}
		if ( '' === $id ) {
			$id = 'row:' . md5( (string) wp_json_encode( $row ) );
		}

		if ( isset( $this->promotions_seen[ $feed_name ][ $id ] ) ) {
			return false;
		}
		$this->promotions_seen[ $feed_name ][ $id ] = true;
		set_transient( $key, $this->promotions_seen[ $feed_name ], DAY_IN_SECONDS );

		return true;
	}

	/**
	 * Transient key of a run's promotion seen-set.
	 *
	 * @since 8.0.38
	 *
	 * @param string $feed_name Feed slug.
	 * @return string
	 */
	private function promotions_key( string $feed_name ): string {
		return 'ctxfeed_promotions_seen_' . $feed_name;
	}

	/**
	 * The promotion ids this run has written so far (loaded once per
	 * process from the transient).
	 *
	 * @since 8.0.38
	 *
	 * @param string $feed_name Feed slug.
	 * @return array<string,bool>
	 */
	private function promotions_seen_now( string $feed_name ): array {
		if ( ! isset( $this->promotions_seen[ $feed_name ] ) ) {
			$stored                              = function_exists( 'get_transient' ) ? get_transient( $this->promotions_key( $feed_name ) ) : false;
			$this->promotions_seen[ $feed_name ] = is_array( $stored ) ? $stored : array();
		}

		return $this->promotions_seen[ $feed_name ];
	}

	/**
	 * Working (temp) path the feed streams into before atomic promotion.
	 *
	 * The whole run writes to "{feed}.{ext}.tmp"; finalize() renames it onto
	 * the live feed only when the run succeeds and produced content. This is
	 * what keeps a mid-run crash — or a transient zero-product query — from
	 * truncating the previous good feed (the top forum failure theme).
	 *
	 * @since 8.0.0
	 *
	 * @param string $feed_name Feed slug.
	 * @param string $format    Feed format.
	 * @param string $provider  Channel provider.
	 * @return string Absolute working-file path.
	 */
	private function get_working_file_path( string $feed_name, string $format, string $provider = '' ): string {
		return $this->get_feed_file_path( $feed_name, $format, $provider ) . self::WORKING_SUFFIX;
	}

	/**
	 * Whether the feed's working (.tmp) file exists on disk.
	 *
	 * Promotion renames the working file onto the live feed, so a missing
	 * working file identifies an already-finalized run. The scheduler uses
	 * this to drop duplicate FINALIZE actions before they touch progress —
	 * see the #68345 note on finalize().
	 *
	 * @since 8.0.13
	 *
	 * @param string $feed_name Feed slug.
	 * @return bool
	 */
	public function has_working_file( string $feed_name ): bool {
		// Fail OPEN: when the check itself cannot run (no manager/config —
		// partial wiring in tests or a torn-down container), let finalize
		// proceed and apply its own guards rather than silently dropping a
		// legitimate finalization.
		if ( ! $this->manager ) {
			return true;
		}
		$config = $this->manager->get_config( $feed_name );
		if ( ! $config ) {
			return true;
		}

		return file_exists(
			$this->get_working_file_path(
				$feed_name,
				$config->get( 'feedType', 'xml' ),
				$config->get_provider()
			)
		);
	}

	/**
	 * Discard a cancelled run's on-disk leftovers: the working (.tmp) file
	 * and the in-flight batch marker. The LIVE feed file is never touched.
	 *
	 * Part of {@see FeedScheduler::cancel_feed_runs()} — without this, a
	 * later run would append after the cancelled run's partial rows (the
	 * marker/truncate machinery only guards same-run retries).
	 *
	 * @since 8.0.13
	 *
	 * @param string $feed_name Feed slug.
	 * @return void
	 */
	public function discard_working_file( string $feed_name ): void {
		$this->clear_batch_marker( $feed_name );

		if ( ! $this->manager ) {
			return;
		}
		$config = $this->manager->get_config( $feed_name );
		if ( ! $config ) {
			return;
		}

		$working_path = $this->get_working_file_path(
			$feed_name,
			$config->get( 'feedType', 'xml' ),
			$config->get_provider()
		);

		if ( file_exists( $working_path ) && function_exists( 'wp_delete_file' ) ) {
			wp_delete_file( $working_path );
		}
	}

	/**
	 * Marker transient key for a feed's in-flight batch.
	 *
	 * @param string $feed_name Feed slug.
	 * @return string
	 */
	private function batch_marker_key( string $feed_name ): string {
		return 'ctxfeed_batch_marker_' . $feed_name;
	}

	/**
	 * Record where this offset starts in the working file, or roll back to it
	 * when the same offset is being retried.
	 *
	 * A retry is recognised purely by "the marker already names this offset":
	 * offsets only ever increase within a run, and offset 0 always writes a
	 * fresh marker (its file was just truncated by open()), so a stale marker
	 * from an earlier run can never survive past the first batch.
	 *
	 * @since 8.0.10
	 *
	 * @param string $feed_name  Feed slug.
	 * @param int    $offset     Batch offset about to be written.
	 * @param bool   $promotions Google Promotions feed: the marker also carries the promotion ids seen before this batch, restored on a redo. @since 8.0.38.
	 * @return void
	 */
	private function arm_batch_marker( string $feed_name, int $offset, bool $promotions = false ): void {
		if ( ! $this->stream_writer || ! function_exists( 'get_transient' ) || ! function_exists( 'set_transient' ) ) {
			return;
		}

		$key    = $this->batch_marker_key( $feed_name );
		$marker = get_transient( $key );

		if ( $offset > 0
			&& is_array( $marker )
			&& isset( $marker['offset'], $marker['bytes'] )
			&& (int) $marker['offset'] === $offset ) {
			$bytes = (int) $marker['bytes'];
			if ( $this->stream_writer->truncate_to( $bytes ) && $this->feed_logger ) {
				$this->feed_logger->info(
					$feed_name,
					sprintf( 'Retry at offset %d: rolled the working file back to %d bytes so the retried rows are not duplicated.', $offset, $bytes )
				);
			}
			// The rows are gone again — so are the promotion ids they added.
			if ( $promotions && isset( $marker['promotions'] ) && is_array( $marker['promotions'] ) ) {
				$this->promotions_seen[ $feed_name ] = $marker['promotions'];
				set_transient( $this->promotions_key( $feed_name ), $marker['promotions'], defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400 );
			}
			return;
		}

		$value = array(
			'offset' => $offset,
			'bytes'  => $this->stream_writer->current_size(),
		);
		if ( $promotions ) {
			$value['promotions'] = $this->promotions_seen_now( $feed_name );
		}
		set_transient( $key, $value, defined( 'HOUR_IN_SECONDS' ) ? HOUR_IN_SECONDS : 3600 );
	}

	/**
	 * Keep a run's batch marker alive while the run waits for the plugin
	 * stack (CBT-807): the same value, a fresh 1-hour TTL. Without it a
	 * batch redone after a long wait finds no marker and appends its rows a
	 * second time. The scheduler also keeps the returned marker in the
	 * run's (non-expiring) wait clock, for a redo more than an hour later.
	 *
	 * @since 8.0.38
	 *
	 * @param string $feed_name Feed slug.
	 * @return array|null The marker kept, null when there is none.
	 */
	public function keep_batch_marker( string $feed_name ): ?array {
		if ( ! function_exists( 'get_transient' ) || ! function_exists( 'set_transient' ) ) {
			return null;
		}
		$key    = $this->batch_marker_key( $feed_name );
		$marker = get_transient( $key );
		if ( ! is_array( $marker ) ) {
			return null;
		}
		set_transient( $key, $marker, defined( 'HOUR_IN_SECONDS' ) ? HOUR_IN_SECONDS : 3600 );

		return $marker;
	}

	/**
	 * Put a batch marker kept by a wait back when its transient expired
	 * (a redo more than an hour after the last hold), so the redo rolls the
	 * working file back instead of appending the batch twice (CBT-807).
	 * A marker that still exists is never replaced.
	 *
	 * @since 8.0.38
	 *
	 * @param string $feed_name Feed slug.
	 * @param array  $marker    Marker as keep_batch_marker() returned it.
	 * @return bool True when the marker was put back.
	 */
	public function restore_batch_marker( string $feed_name, array $marker ): bool {
		if ( ! isset( $marker['offset'], $marker['bytes'] ) || ! function_exists( 'get_transient' ) || ! function_exists( 'set_transient' ) ) {
			return false;
		}
		$key = $this->batch_marker_key( $feed_name );
		if ( is_array( get_transient( $key ) ) ) {
			return false;
		}

		return (bool) set_transient( $key, $marker, defined( 'HOUR_IN_SECONDS' ) ? HOUR_IN_SECONDS : 3600 );
	}

	/**
	 * Drop the in-flight batch marker once the run has been finalized.
	 *
	 * @since 8.0.10
	 *
	 * @param string $feed_name Feed slug.
	 * @return void
	 */
	private function clear_batch_marker( string $feed_name ): void {
		if ( function_exists( 'delete_transient' ) ) {
			delete_transient( $this->batch_marker_key( $feed_name ) );
		}
	}

	/**
	 * Atomically move the finished working file onto the live feed path.
	 *
	 * Refuses to replace a previously-good, non-empty feed with a
	 * zero-product result — the merchant keeps their last good feed rather
	 * than a suddenly-empty one (CTX 1.1.4 / Comp 3.5). rename() on the same
	 * directory is atomic on POSIX filesystems, so a reader of the public
	 * feed URL never sees a half-written file.
	 *
	 * @since 8.0.0
	 *
	 * @param string $working_path  Finished temp file.
	 * @param string $final_path    Live feed path.
	 * @param int    $product_total Products the run was scheduled for.
	 * @param string $feed_name     Feed slug (for logging).
	 * @return string 'promoted' | 'kept' (0 products, previous good feed kept) | 'missing' | 'rename_failed' (CBT-710).
	 */
	private function promote_working_file( string $working_path, string $final_path, int $product_total, string $feed_name ): string {
		if ( ! file_exists( $working_path ) ) {
			return 'missing';
		}

		// "Previous good feed" means THIS feed generated before. A file left
		// at the same path by a deleted feed of the same name is not one: a
		// never-generated feed publishes its (empty) file and gets its URL
		// and stamp (CBT-724).
		$feed        = \CTXFeed\V8\Utility\Sanitizer::safe_unserialize( get_option( 'wf_feed_' . $feed_name ) );
		$generated   = is_array( $feed ) && ! empty( $feed['last_updated'] );
		$previous_ok = $generated && file_exists( $final_path ) && (int) filesize( $final_path ) > 0;

		if ( 0 === $product_total && $previous_ok ) {
			// Zero products + a good previous feed = almost always a transient
			// empty query. Keep the last good feed; discard the empty temp.
			wp_delete_file( $working_path );
			if ( $this->logger ) {
				$this->logger->warning(
					"Feed produced 0 products; kept the previous good feed: {$feed_name}",
					array( 'feed' => $final_path )
				);
			}
			return 'kept';
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_rename -- Atomic same-directory swap of our own feed file; readers of the public feed URL never see a half-written file, and WP_Filesystem offers no atomic move.
		return rename( $working_path, $final_path ) ? 'promoted' : 'rename_failed';
	}
}
