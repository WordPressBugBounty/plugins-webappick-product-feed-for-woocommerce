<?php
/**
 * ProductRepository — Central product data access layer.
 *
 * Uses CacheWarmer for bulk loading, then resolves attributes per product.
 * Fires both V8 (ctxfeed_product_attribute_{attr}) and legacy
 * (woo_feed_filter_product_{attr}) hooks for backward compatibility.
 * V5 compat handled entirely via dual-filter chain (AD-PROD-005).
 *
 * @package    CTXFeed
 * @subpackage V8/Product
 * @since      8.0.0
 * @implements PROD-FRD-2.1, PROD-FRD-2.2, PROD-FRD-2.3, PROD-FRD-2.4
 */

namespace CTXFeed\V8\Product;

use CTXFeed\V8\Core\Config;
use CTXFeed\V8\Transform\OutputTypeTransform;
use CTXFeed\V8\Transform\PrefixSuffix;
use CTXFeed\V8\Utility\NumberFormat;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Product repository.
 *
 * @since 8.0.0
 */
class ProductRepository {

	/**
	 * True while a static Text ('pattern') row is being resolved (CBT-731).
	 *
	 * @var bool
	 */
	private static $resolving_static_value = false;

	/**
	 * Config the compiled execution plan below was built from (reference
	 * held so the object id cannot be recycled while the plan is alive).
	 *
	 * @since 8.0.12
	 * @var Config|null
	 */
	private $plan_config = null;

	/**
	 * Compiled per-feed execution plan:
	 * - rows:            mapping structs for every merchant attribute
	 * - parent_codes:    index => parent-aware output_type codes present
	 * - parent_commands: index => parent command code ('' when none / gate closed)
	 *
	 * All of it is feed-constant; rebuilding it per product per attribute
	 * was pure allocation churn in the hot loop.
	 *
	 * @since 8.0.12
	 * @var array|null
	 */
	private $plan = null;

	/**
	 * Cumulative per-attribute resolve time (seconds), keyed merchant attr.
	 *
	 * Two microtime() calls per attribute per product; read + reset by the
	 * generator once per batch for the [PERF] trace's top-attributes list.
	 *
	 * @since 8.0.12
	 * @var array<string,float>
	 */
	private $attr_seconds = array();

	/**
	 * Cache warmer instance.
	 *
	 * @since 8.0.0
	 * @var CacheWarmer
	 */
	private $warmer;

	/**
	 * Attribute resolver instance.
	 *
	 * @since 8.0.0
	 * @var AttributeResolver
	 */
	private $resolver;

	/**
	 * Related-products builder (CBT-908).
	 *
	 * @since 8.0.50
	 * @var RelatedProducts|null
	 */
	private $related;

	/**
	 * Prefix/suffix step used to finish a related item's `id` (CBT-908).
	 *
	 * @since 8.0.50
	 * @var PrefixSuffix|null
	 */
	private $id_decorator = null;

	/**
	 * Constructor.
	 *
	 * @since 8.0.0
	 * @implements PROD-FRD-2.4
	 *
	 * @param CacheWarmer          $warmer   Cache warmer for bulk priming.
	 * @param AttributeResolver    $resolver Attribute resolver for value resolution.
	 * @param RelatedProducts|null $related  Related-products builder (CBT-908).
	 */
	public function __construct( CacheWarmer $warmer, AttributeResolver $resolver, ?RelatedProducts $related = null ) {
		$this->warmer   = $warmer;
		$this->resolver = $resolver;
		$this->related  = $related;
	}

	/**
	 * Warm the related products of a batch (CBT-908).
	 *
	 * O(1) when no row maps the related-products source.
	 *
	 * @since 8.0.50
	 *
	 * @param int[]  $ids    Batch product ids.
	 * @param Config $config Feed configuration.
	 *
	 * @return void
	 */
	public function warm_related( array $ids, Config $config ): void {
		if ( $this->related && RelatedProducts::is_mapped( $config ) ) {
			$this->related->warm_batch( $ids, $config );
		}
	}

	/**
	 * A product's related_product entries (CBT-908).
	 *
	 * Each identifier is the related item's `id` value in this feed: the
	 * feed's own `id` row, resolved for that item, with its prefix/suffix.
	 *
	 * @since 8.0.50
	 *
	 * @param \WC_Product $product Product.
	 * @param Config      $config  Feed configuration.
	 *
	 * @return array
	 */
	private function resolve_related( \WC_Product $product, Config $config ): array {
		$repo = $this;
		return $this->related->for_product(
			$product,
			$config,
			static function ( \WC_Product $item ) use ( $repo, $config ): string {
				return $repo->feed_id_of( $item, $config );
			}
		);
	}

	/**
	 * A product's `id` value as this feed writes it (CBT-908).
	 *
	 * @since 8.0.50
	 *
	 * @param \WC_Product $item   Product.
	 * @param Config      $config Feed configuration.
	 *
	 * @return string '' when the feed has no `id` row.
	 */
	public function feed_id_of( \WC_Product $item, Config $config ): string {
		$row = $this->resolve_attributes_for( $item, $config, array( 'id' ) );
		if ( ! isset( $row['id'] ) || ! is_scalar( $row['id'] ) ) {
			return '';
		}
		if ( null === $this->id_decorator ) {
			$this->id_decorator = new PrefixSuffix();
		}
		$row = $this->id_decorator->transform( array( 'id' => (string) $row['id'] ), $config );

		return (string) $row['id'];
	}

	/**
	 * Get product data for a batch of IDs.
	 *
	 * Cache-primes all IDs first (3 queries), then resolves each product's
	 * attributes via the resolver chain with dual-filter hooks.
	 *
	 * @since 8.0.0
	 * @implements PROD-FRD-2.1
	 *
	 * @param int[]  $ids       Product IDs.
	 * @param array  $structure Channel attribute structure/mappings.
	 * @param Config $config    Feed configuration.
	 *
	 * @return ProductDTO[] Array of resolved product DTOs.
	 *
	 * @throws \Throwable What a resolver threw, after the after hook fired (CBT-810).
	 */
	public function get_products( array $ids, array $structure, Config $config ): array {
		// 1. Prime all caches for this batch (3 queries instead of 30,000).
		$this->warmer->warm( $ids );

		$products = array();

		foreach ( $ids as $id ) {
			$wc_product = wc_get_product( $id );

			// Skip invalid/deleted products.
			if ( ! $wc_product ) {
				continue;
			}

			// Validate product (status, visibility, etc.).
			if ( ! $this->is_valid_product( $wc_product, $config ) ) {
				continue;
			}

			// @hook ctxfeed_before_resolve_product
			do_action( 'ctxfeed_before_resolve_product', $id, $config );

			$dto = new ProductDTO( $id, $wc_product->get_type() );

			try {
				foreach ( $structure as $channel_attr => $mapping ) {
					$value = $this->resolve_with_filters( $wc_product, $mapping, $config );
					$dto->set( $channel_attr, $value );
				}
			} catch ( \Throwable $e ) {
				// The paired after hook fires on the throw path too (CBT-810).
				self::after_resolve_on_throw( $id, $dto, $config );
				throw $e;
			}

			// @hook ctxfeed_after_resolve_product
			do_action( 'ctxfeed_after_resolve_product', $id, $dto, $config );

			$products[] = $dto;
		}

		return $products;
	}

	/**
	 * Resolve an attribute value and apply both V8 and legacy filters.
	 *
	 * Applies the V8 filter first, then checks for legacy V5 filter.
	 * V5 filter receives config as array for backward compatibility.
	 *
	 * @since 8.0.0
	 * @implements PROD-FRD-2.2
	 *
	 * @param \WC_Product $product WooCommerce product.
	 * @param array       $mapping Attribute mapping configuration.
	 * @param Config      $config  Feed configuration.
	 *
	 * @return mixed Final resolved and filtered value.
	 */
	/**
	 * V5 price-attribute hook signature map — now a price-family DETECTION set.
	 *
	 * Only the KEYS of this map are consulted (in resolve_with_filters()), to
	 * recognise the price-family source attributes and SKIP re-firing their
	 * bridge hook (see step 3 there): PriceResolver::apply_price_bridge_filter()
	 * is the single
	 * site that fires the price bridge filters — once, on the raw value, with
	 * V5's exact hook identity and its five-arg signature `($price, $product,
	 * $config, $with_tax, $price_type)`. Firing them again here would double a
	 * multiplicative currency switcher.
	 *
	 * The per-key {with_tax, price_type[, hook]} values are retained purely as
	 * documentation of the V5 signature PriceResolver reproduces (discount
	 * plugins branch on `$price_type`; currency plugins ignore it). The `hook`
	 * key records where a source name diverges from its V5 hook (e.g. source
	 * 'current_price' → the `price` hook, since V5's current_price() fired
	 * woo_feed_filter_product_PRICE — there was never a `_current_price` hook).
	 *
	 * Non-price attributes still fire their legacy hook in step 3 with the
	 * standard 4-arg shape plus `$parent_product` — V5 fired those with 3 args,
	 * but extending to 4 is harmless because compat callbacks declared with
	 * `add_filter(..., 10, 3)` just don't receive arg #4. PROD-FRD-10.7.
	 *
	 * @since 8.0.0
	 * @var array<string, array{with_tax: bool, price_type: string}>
	 */
	private const V5_PRICE_HOOK_SIGNATURE = array(
		'price'                  => array(
			'with_tax'   => false,
			'price_type' => 'price',
		),
		'regular_price'          => array(
			'with_tax'   => false,
			'price_type' => 'regular_price',
		),
		'sale_price'             => array(
			'with_tax'   => false,
			'price_type' => 'sale_price',
		),
		'price_with_tax'         => array(
			'with_tax'   => true,
			'price_type' => 'price',
		),
		'regular_price_with_tax' => array(
			'with_tax'   => true,
			'price_type' => 'regular_price',
		),
		'sale_price_with_tax'    => array(
			'with_tax'   => true,
			'price_type' => 'sale_price',
		),
		// V5 exposed the "active/current" price via ProductInfos::current_price(),
		// which fired the woo_feed_filter_product_PRICE bridge — there was never
		// a `_current_price` hook. The default Google/Facebook/Pinterest/… templates
		// map the sale_price column's SOURCE to 'current_price', so the currency-
		// switcher and discount compat shims (which listen on `_price`) only see it
		// if we fire the V5 `price` hook identity here. The `hook` key routes the
		// source key to that legacy hook name; without it, source 'current_price'
		// would fire an unhooked `_current_price` filter and never get converted.
		'current_price'          => array(
			'hook'       => 'price',
			'with_tax'   => false,
			'price_type' => 'price',
		),
		'current_price_with_tax' => array(
			'hook'       => 'price_with_tax',
			'with_tax'   => true,
			'price_type' => 'price',
		),
	);

	/**
	 * Resolve one attribute value and run it through the V8 and Legacy Bridge filters.
	 *
	 * Fires `ctxfeed_product_attribute_{attr}` first, then the V5-compatible
	 * `woo_feed_filter_product_{attr}` hook so the existing ctx-compatibility/
	 * classes keep working unmodified, then applies the parent-aware output
	 * type codes and output commands that need product context.
	 *
	 * @since 8.0.0
	 *
	 * @param \WC_Product $product Product (or variation) being exported.
	 * @param array       $mapping Single feed-rule mapping row (attr, wc_attr, type, …).
	 * @param Config      $config  Feed configuration for the running feed.
	 *
	 * @return mixed Filtered attribute value.
	 */
	private function resolve_with_filters( \WC_Product $product, array $mapping, Config $config ) {
		// A static Text row ('pattern') is a merchant-typed constant: the
		// translation shims (TranslatePress) must leave it as typed even though
		// the V5 hook families below still fire for it (CBT-731). Restored on
		// the way out so nested resolution keeps the outer row's state.
		$was_static                   = self::$resolving_static_value;
		self::$resolving_static_value = isset( $mapping['type'] ) && 'pattern' === $mapping['type'];
		try {
			return $this->resolve_filtered_value( $product, $mapping, $config );
		} finally {
			self::$resolving_static_value = $was_static;
		}
	}

	/**
	 * Whether the row being resolved right now is a static Text value.
	 *
	 * Read by translation compat shims so a merchant-typed constant (e.g. a
	 * fixed brand) is never translated (CBT-731).
	 *
	 * @since 8.0.33
	 * @return bool
	 */
	public static function is_resolving_static_value(): bool {
		return self::$resolving_static_value;
	}

	/**
	 * Resolve one row and run the hook families (see resolve_with_filters()).
	 *
	 * @param \WC_Product $product Product being exported.
	 * @param array       $mapping Single feed-rule mapping row.
	 * @param Config      $config  Feed configuration.
	 * @return mixed
	 */
	private function resolve_filtered_value( \WC_Product $product, array $mapping, Config $config ) {
		// 1. Resolve raw value via resolver chain. The related-products
		// source is a list built here, where the feed's `id` row can be
		// resolved for each related item (CBT-908).
		$wc_attr = isset( $mapping['wc_attr'] ) ? $mapping['wc_attr'] : '';
		if ( RelatedProducts::SOURCE === $wc_attr && $this->related && 'attribute' === ( $mapping['type'] ?? 'attribute' ) ) {
			$value = $this->resolve_related( $product, $config );
		} else {
			$value = $this->resolver->resolve( $product, $mapping, $config );
		}

		// 2. Apply V8 filter (new adapters).
		// @hook ctxfeed_product_attribute_{attr}
		$value = apply_filters( "ctxfeed_product_attribute_{$wc_attr}", $value, $product, $config );

		// 3. Fire the legacy V5 bridge filter (existing ctx-compatibility/ classes).
		// @hook woo_feed_filter_product_{attr}
		//
		// PRICE-FAMILY ATTRIBUTES ARE DELIBERATELY SKIPPED HERE. Their bridge
		// hooks (woo_feed_filter_product_price / _regular_price / _sale_price and
		// the _with_tax twins) are fired ONCE by PriceResolver, on the RAW value
		// BEFORE formatting and before the empty-guard — that is V5's timing (a
		// discount rule can fill an empty slot; a currency switcher converts the
		// bare number, not a formatted "24.00 USD" string) — and PriceResolver
		// reproduces V5's exact hook identity (ProductInfos::price()→_regular_price,
		// current_price()→_price, sale_price()→_sale_price). Firing the same hook
		// a SECOND time here would double-apply a MULTIPLICATIVE currency-switcher
		// shim (WOOCS/CURCY/Aelia/…): 24 → 48 → 96. Discount shims happened to
		// survive only because they recompute from the product and ignore the
		// incoming $value, but currency shims do not. So only NON-price
		// attributes fire their legacy bridge hook in this step.
		$is_price_family = isset( self::V5_PRICE_HOOK_SIGNATURE[ $wc_attr ] );

		if ( ! $is_price_family ) {
			$legacy_filter = "woo_feed_filter_product_{$wc_attr}";

			if ( has_filter( $legacy_filter ) ) {
				// Non-price attributes: 4-arg signature with parent_product
				// for V5 compat classes (e.g. DIVI_GRID_PLUGIN) that look
				// up parent meta on variations.
				$parent_product = null;
				if ( $product->is_type( 'variation' ) ) {
					$parent_id      = $product->get_parent_id();
					$parent_product = $parent_id ? ProductMemo::get( (int) $parent_id ) : null;
				}

				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- $legacy_filter is built above as "woo_feed_filter_product_{$wc_attr}", so it always carries the registered woo_feed prefix; the sniff cannot resolve the variable.
				$value = apply_filters( $legacy_filter, $value, $product, $config, $parent_product );
			}

			// Empty SEO title / description → the product's own (CBT-757,
			// V5 parity). After the bridge so the SEO plugin's value wins.
			$value = $this->resolver->apply_seo_fallback( $value, $product, $wc_attr, $config );
		}

		// 3.5. V5's SECOND legacy hook family — the `woo_feed_get_*` filters
		// (V5 AttributeValueByType::apply_filters_to_attribute_value(), fired
		// for EVERY mapping row). Customer snippets in the wild target these
		// (e.g. `woo_feed_get_short_description_attribute`, #68973), and
		// V5's own per-channel overrides used the provider variants.
		//
		// ORDERING NOTE (deviation vs V5, deliberate): V5 fired the family at
		// the END of process_output() — after output_types, commands and
		// prefix/suffix. In V8 those stages run downstream in the
		// TransformPipeline without product context, so the family fires
		// HERE on the resolved (pre-transform) value — the same hoisting
		// documented for the parent command trio in apply_parent_command().
		// A filter that REPLACES the value (the dominant real-world use)
		// sees no difference; prefix/suffix now apply ON TOP of a replaced
		// value instead of being silently dropped with it.
		$value = $this->apply_legacy_get_filters(
			$value,
			$product,
			$config,
			$wc_attr,
			isset( $mapping['merchant_attr'] ) ? (string) $mapping['merchant_attr'] : ''
		);

		// 4. V5 parent-aware output_type codes (18/19/20/23/24).
		// These need product context + a way to re-resolve attributes,
		// so they live here rather than in OutputTypeTransform (which
		// runs later in the pipeline without product context). The
		// non-parent codes (1-17, 21-22) are still applied by
		// OutputTypeTransform downstream. PROD-FRD-10.8.
		$value = $this->apply_parent_output_type( $value, $product, $mapping, $config );

		// 5. Parent-aware output COMMANDS (only_parent / parent /
		// parent_if_empty from the Config-tab command box). Same
		// product-context constraint as step 4; the string commands in the
		// chain run downstream in CommandTransform. XFRM-FRD-9.5.
		$value = $this->apply_parent_command( $value, $product, $mapping, $config );

		// 6. A float the resolver or a third-party filter left in the value
		// (scalar or array leaf) becomes machine text here, once, before the
		// transforms concatenate it and the XML / CSV / TXT / JSON sinks
		// print it — never "2,5" (PHP 7 LC_NUMERIC) or "2.4999999999999996"
		// (another plugin's precision). Floats only: ints, null and bools
		// keep their type (CBT-809 B8, amendment 5). A string — nearly every
		// value — costs two type checks.
		if ( is_float( $value ) || is_array( $value ) ) {
			$value = NumberFormat::floats_to_machine( $value );
		}

		return $value;
	}

	/**
	 * Fire V5's `woo_feed_get_*` legacy filter family on a resolved value.
	 *
	 * Four hooks in V5's exact order and 5-arg signature
	 * `($value, $product, $config, $product_attribute, $merchant_attribute)`:
	 *
	 *   1. `woo_feed_get_attribute`                        — generic, every row.
	 *   2. `woo_feed_get_{$wc_attr}_attribute`             — per source attribute.
	 *   3. `woo_feed_get_{$provider}_attribute`            — per channel.
	 *   4. `woo_feed_get_{$provider}_{$merchant}_attribute` — channel + column;
	 *      the merchant name is cleaned of spaces and the `g:` prefix before
	 *      building the hook name AND as the passed arg (V5 parity —
	 *      AttributeValueByType.php:459-481; V5's "template" IS the provider,
	 *      Config::get_feed_template() just returned it).
	 *
	 * Every hook is has_filter-guarded, so the typical site (nothing
	 * registered) pays four array lookups per row and no apply_filters call.
	 *
	 * @since 8.0.17
	 *
	 * @param mixed       $value         Resolved attribute value.
	 * @param \WC_Product $product       Product being exported.
	 * @param Config      $config        Feed configuration.
	 * @param string      $wc_attr       Source (product) attribute name.
	 * @param string      $merchant_attr Merchant attribute (column) name.
	 *
	 * @return mixed Filtered value.
	 */
	private function apply_legacy_get_filters( $value, \WC_Product $product, Config $config, string $wc_attr, string $merchant_attr ) {
		$provider       = $config->get_provider();
		$merchant_clean = str_replace( array( ' ', 'g:' ), '', $merchant_attr );

		// Hooks 1-3 pass the ORIGINAL merchant name; hook 4 passes the
		// cleaned one — V5 reassigned the variable right before hook 4.
		$hooks = array(
			array( 'woo_feed_get_attribute', $merchant_attr ),
			array( "woo_feed_get_{$wc_attr}_attribute", $merchant_attr ),
			array( "woo_feed_get_{$provider}_attribute", $merchant_attr ),
			array( "woo_feed_get_{$provider}_{$merchant_clean}_attribute", $merchant_clean ),
		);

		foreach ( $hooks as $entry ) {
			list( $hook, $merchant_arg ) = $entry;

			if ( has_filter( $hook ) ) {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Hook names are built above from the fixed woo_feed_get_ prefix plus attribute/provider slugs; the sniff cannot resolve the variable.
				$value = apply_filters( $hook, $value, $product, $config, $wc_attr, $merchant_arg );
			}
		}

		return $value;
	}

	/**
	 * Apply V5 output_type codes that require parent-product re-resolution.
	 *
	 * Codes handled:
	 *   18 (only_parent)        — re-resolve against parent, always.
	 *   19 (parent)             — re-resolve against parent; fall back to
	 *                             current value if parent is empty.
	 *   20 (parent_if_empty)    — if current value is empty, re-resolve
	 *                             against parent. (V8's VariationResolver
	 *                             already does this automatically when the
	 *                             initial resolve returns empty; we still
	 *                             honor an explicit code 20 selection for
	 *                             cases where the resolver returned a
	 *                             non-empty-but-effectively-empty value.)
	 *   23 (parent_lang)        — re-resolve against the WPML/Polylang
	 *                             original-language post, always.
	 *   24 (parent_lang_if_empty) — same but only when current is empty.
	 *
	 * For codes 23/24, we call `apply_filters('woo_feed_original_post_id')`
	 * which V5's `SitePressCompatibility` (now loaded under V8 via the
	 * ctx-compatibility submodule) hooks for WPML. Polylang sites that
	 * don't hook this filter fall through to no-op. PROD-FRD-10.8.
	 *
	 * @since 8.0.0
	 *
	 * @param mixed       $value   Current resolved value.
	 * @param \WC_Product $product Source product.
	 * @param array       $mapping Mapping with `index` parallel-array position.
	 * @param Config      $config  Feed configuration.
	 *
	 * @return mixed Possibly-rewritten value.
	 */
	private function apply_parent_output_type( $value, \WC_Product $product, array $mapping, Config $config ) {
		if ( ! isset( $mapping['index'] ) ) {
			return $value;
		}

		// A row can carry SEVERAL output_type codes (V5 multiselect). Only
		// the parent-aware codes are handled here — codes 1-17, 21-22 belong
		// to OutputTypeTransform downstream. The codes present per row are
		// precompiled in the execution plan; the typical row has none and
		// costs one isset(). Codes apply in V5's fixed order, threading the
		// value (V5 runs these as sequential in_array() checks inside
		// FormatOutput::get_output()).
		$plan  = $this->plan_for( $config );
		$index = (int) $mapping['index'];

		if ( ! isset( $plan['parent_codes'][ $index ] ) ) {
			return $value;
		}

		foreach ( $plan['parent_codes'][ $index ] as $code ) {
			$value = $this->apply_one_parent_code( $value, $product, $mapping, $config, $code );
		}

		return $value;
	}

	/**
	 * Apply ONE parent-aware output_type code (18/19/20/23/24) to a value.
	 *
	 * Extracted from apply_parent_output_type() so several codes selected on
	 * the same row can be threaded in sequence. Each branch re-resolves the
	 * attribute against an alternate product (parent, or parent-language) and
	 * returns the value unchanged when the code doesn't apply (plain product,
	 * no parent, no translation).
	 *
	 * @since 8.0.0
	 *
	 * @param mixed       $value   Current resolved value.
	 * @param \WC_Product $product Source product.
	 * @param array       $mapping Mapping with `index` parallel-array position.
	 * @param Config      $config  Feed configuration.
	 * @param string      $code    Parent output_type code ('18'..'24').
	 *
	 * @return mixed Possibly-rewritten value.
	 */
	private function apply_one_parent_code( $value, \WC_Product $product, array $mapping, Config $config, string $code ) {
		// Codes 18-20: variation → parent product re-resolution.
		if ( in_array( $code, array( '18', '19', '20' ), true ) ) {
			if ( ! $product->is_type( 'variation' ) ) {
				// Codes only apply to variations. Plain products → no-op.
				return $value;
			}

			$parent_id = $product->get_parent_id();
			if ( ! $parent_id ) {
				return $value;
			}

			$parent_product = ProductMemo::get( (int) $parent_id );
			if ( ! $parent_product instanceof \WC_Product ) {
				return $value;
			}

			return $this->resolve_against_parent( $value, $parent_product, $mapping, $config, $code );
		}

		// Codes 23-24: WPML/Polylang parent-language re-resolution.
		if ( in_array( $code, array( '23', '24' ), true ) ) {
			$product_id = $product->get_id();
			$source_id  = $this->resolve_parent_language_post_id( $product_id );

			// Same ID returned → not a translation, or no translation
			// plugin detected/active. No-op.
			if ( (int) $source_id === (int) $product_id ) {
				return $value;
			}

			$source_product = ProductMemo::get( (int) $source_id );
			if ( ! $source_product instanceof \WC_Product ) {
				return $value;
			}

			return $this->resolve_against_parent( $value, $source_product, $mapping, $config, $code );
		}

		return $value;
	}

	/**
	 * Apply V5 output COMMANDS that require parent-product re-resolution
	 * (`only_parent`, `parent`, `parent_if_empty` — and their friendly
	 * aliases — from the Config-tab command box, feedrules `limit[index]`).
	 *
	 * ORDERING NOTE (deviation vs V5, deliberate): V5 ran commands AFTER
	 * output_types, all inside `process_output()`. In V8, output_types and
	 * string commands run downstream in the TransformPipeline
	 * (OutputTypeTransform → CommandTransform), which has no WC_Product
	 * context — so the parent trio alone is applied HERE, before
	 * output_types, exactly like the parent-aware output_type codes
	 * (18/19/20) in apply_parent_output_type() above. Since the parent trio
	 * replaces the value with a fresh parent resolution (it does not
	 * transform the accumulated value), hoisting it ahead of the string
	 * stages preserves V5's observable output: later commands/output_types
	 * still apply on top of the parent value. The rest of the chain keeps
	 * exact V5 order (output_types → commands → prefix/suffix) via
	 * CommandTransform's pipeline position. XFRM-FRD-9.5.
	 *
	 * The command→code mapping (only_parent=18, parent=19,
	 * parent_if_empty=20) lets this reuse resolve_against_parent() — the
	 * same machinery as the output_type codes — instead of porting V5
	 * FormatOutput's re-resolution.
	 *
	 * @since 8.0.0
	 * @implements XFRM-FRD-9.5
	 *
	 * @param mixed       $value   Current resolved value.
	 * @param \WC_Product $product Source product.
	 * @param array       $mapping Mapping with `index` parallel-array position.
	 * @param Config      $config  Feed configuration.
	 *
	 * @return mixed Possibly-rewritten value.
	 */
	private function apply_parent_command( $value, \WC_Product $product, array $mapping, Config $config ) {
		if ( ! isset( $mapping['index'] ) ) {
			return $value;
		}

		// Commands are a Pro feature; the FeatureGate check and command
		// parsing are precompiled into the execution plan (a closed gate
		// compiles to no commands at all). XFRM-FRD-9.4.
		$plan = $this->plan_for( $config );
		if ( ! isset( $plan['parent_commands'][ (int) $mapping['index'] ] ) ) {
			return $value;
		}

		$code = $plan['parent_commands'][ (int) $mapping['index'] ];

		// Parent commands only apply to variations (V5 parity).
		if ( ! $product->is_type( 'variation' ) ) {
			return $value;
		}

		$parent_id = $product->get_parent_id();
		if ( ! $parent_id ) {
			return $value;
		}

		$parent_product = ProductMemo::get( (int) $parent_id );
		if ( ! $parent_product instanceof \WC_Product ) {
			return $value;
		}

		return $this->resolve_against_parent( $value, $parent_product, $mapping, $config, $code );
	}

	/**
	 * Resolve the source-language post ID for translation codes 23/24.
	 *
	 * Two-step lookup:
	 *
	 *   1. WPML — `apply_filters('woo_feed_original_post_id', $id)`.
	 *      `SitePressCompatibility` (free + Pro via the
	 *      `ctx-compatibility/` submodule) hooks this. Returns the
	 *      filter result directly when WPML translates the post.
	 *
	 *   2. Polylang — the Pro PolylangParentLanguage engine, through the
	 *      `ctxfeed_parent_language_post_id` seam (CBT-652). V5's
	 *      `CommonHelper::woo_feed_pll_get_original_post_id()` used
	 *      `pll_get_post_translations($id)[pll_default_language()]`; the
	 *      engine mirrors that behind `polylang_translation` (V5 kept
	 *      Polylang in the Pro-only compat manifest).
	 *
	 * Returning the original `$product_id` means "no translation found"
	 * — the caller treats that as a no-op.
	 *
	 * @since 8.0.0
	 *
	 * @param int $product_id Current product (translated post) ID.
	 * @return int Source-language post ID, or $product_id when no
	 *             translation was detected.
	 */
	private function resolve_parent_language_post_id( int $product_id ): int {
		// Step 1 — WPML via existing V5 filter.
		$wpml_id = (int) apply_filters( 'woo_feed_original_post_id', $product_id );
		if ( $wpml_id !== $product_id && $wpml_id > 0 ) {
			return $wpml_id;
		}

		/**
		 * Filter the source-language post id for the parent-language
		 * output types (23/24) when WPML did not translate the post.
		 *
		 * The Pro PolylangParentLanguage engine answers here (CBT-652):
		 * V5's `pll_get_post_translations( $id )[ pll_default_language() ]`,
		 * gated on `polylang_translation` and Polylang detection. Returning
		 * the product id means "no translation" (a no-op for the caller).
		 *
		 * @since 8.0.27
		 *
		 * @param int $source_id  Source-language post id (defaults to the product id).
		 * @param int $product_id Current product (translated post) id.
		 */
		$source_id = (int) apply_filters( 'ctxfeed_parent_language_post_id', $product_id, $product_id );

		return $source_id > 0 ? $source_id : $product_id;
	}

	/**
	 * Re-resolve the current attribute against an alternate product
	 * (parent or parent-language) according to the V5 code semantics.
	 *
	 * @since 8.0.0
	 *
	 * @param mixed       $value           Current value.
	 * @param \WC_Product $alternate       Alternate product to resolve against.
	 * @param array       $mapping         Original mapping.
	 * @param Config      $config          Feed configuration.
	 * @param string      $code            Code '18', '19', '20', '23', or '24'.
	 *
	 * @return mixed
	 */
	private function resolve_against_parent( $value, \WC_Product $alternate, array $mapping, Config $config, string $code ) {
		// For "if_empty" codes (20, 24) skip re-resolution when the
		// current value is already populated.
		if ( ( '20' === $code || '24' === $code ) && '' !== $value && null !== $value && array() !== $value ) {
			return $value;
		}

		// Build a mapping without the `index` key so AttributeResolver
		// doesn't re-enter this method via its filter chain.
		$alt_mapping = $mapping;
		unset( $alt_mapping['index'] );

		$alternate_value = $this->resolver->resolve( $alternate, $alt_mapping, $config );

		// Code 18 / 23: always use parent value, even if empty.
		if ( '18' === $code || '23' === $code ) {
			return $alternate_value;
		}

		// Code 19: parent first, fall back to current if parent is empty.
		if ( '19' === $code ) {
			return ( '' === $alternate_value || null === $alternate_value ) ? $value : $alternate_value;
		}

		// Codes 20 / 24: current was empty (checked above), so use the
		// alternate value.
		return $alternate_value;
	}

	/**
	 * Drain the per-attribute timing accumulator (ms, descending).
	 *
	 * @since 8.0.12
	 *
	 * @param int $top How many attributes to return.
	 *
	 * @return array<string,float> merchant_attr => cumulative ms.
	 */
	public function drain_attr_timings( int $top = 8 ): array {
		$timings            = $this->attr_seconds;
		$this->attr_seconds = array();

		arsort( $timings );
		$timings = array_slice( $timings, 0, $top, true );

		return array_map(
			static function ( $sec ) {
				return round( $sec * 1000, 1 );
			},
			$timings
		);
	}

	/**
	 * Build (or reuse) the compiled execution plan for a Config.
	 *
	 * @since 8.0.12
	 *
	 * @param Config $config Feed configuration.
	 *
	 * @return array{rows:array,parent_codes:array,parent_commands:array}
	 */
	private function plan_for( Config $config ): array {
		if ( $config === $this->plan_config && null !== $this->plan ) {
			return $this->plan;
		}

		$merchant_attrs = $config->get_merchant_attributes();
		$wc_attrs       = $config->get_attributes();
		$types          = $config->get_type();
		$defaults       = $config->get_default();
		$output_types   = (array) $config->get( 'output_type', array() );

		$rows            = array();
		$parent_codes    = array();
		$parent_commands = array();

		foreach ( $merchant_attrs as $index => $channel_attr ) {
			$rows[ $index ] = array(
				'wc_attr'       => isset( $wc_attrs[ $index ] ) ? $wc_attrs[ $index ] : '',
				'type'          => isset( $types[ $index ] ) ? $types[ $index ] : 'attribute',
				'default'       => isset( $defaults[ $index ] ) ? $defaults[ $index ] : '',
				// V5 hooks (e.g. woo_feed_after_dynamic_attribute_value)
				// expect the channel field name (e.g. "g:price") as a
				// positional arg. Thread it through the mapping so V8
				// resolvers can fire the same V5 signature. PROD-FRD-10.5.
				'merchant_attr' => (string) $channel_attr,
				// Parallel-array position; kept for V5 parity with code
				// paths that key off the row position. PROD-FRD-10.8.
				'index'         => (int) $index,
			);

			// Parent-aware output_type codes (18/19/20/23/24) present on
			// this row — precomputed so the per-product path skips the
			// normalize/flip entirely for the (typical) rows without them.
			if ( isset( $output_types[ $index ] ) ) {
				$selected = array_flip( OutputTypeTransform::normalize_codes( $output_types[ $index ] ) );
				$present  = array();
				foreach ( array( '18', '19', '20', '23', '24' ) as $code ) {
					if ( isset( $selected[ $code ] ) ) {
						$present[] = $code;
					}
				}
				if ( ! empty( $present ) ) {
					$parent_codes[ $index ] = $present;
				}
			}

			// Parent command code for this row ('' when none). The command
			// chain is a Pro feature: the Pro OutputCommands engine parses it
			// through ctxfeed_parent_command_code (CBT-653); free compiles
			// no parent commands at all.
			$commands = $config->get_attribute_command( (int) $index );
			if ( '' !== $commands ) {
				/**
				 * Filter the parent-trio output_type code a command chain maps to.
				 *
				 * @since 8.0.27
				 *
				 * @param string       $code     '18' (only_parent), '19' (parent), '20' (parent_if_empty) or ''.
				 * @param string|array $commands Raw command chain of the row.
				 * @param int          $index    Row index.
				 * @param Config       $config   Feed configuration.
				 */
				$code = (string) apply_filters( 'ctxfeed_parent_command_code', '', $commands, (int) $index, $config );
				if ( in_array( $code, array( '18', '19', '20' ), true ) ) {
					$parent_commands[ $index ] = $code;
				}
			}
		}

		$this->plan_config = $config;
		$this->plan        = array(
			'rows'            => $rows,
			'parent_codes'    => $parent_codes,
			'parent_commands' => $parent_commands,
		);

		return $this->plan;
	}

	/**
	 * Resolve a single product's attributes into a key-value array.
	 *
	 * Builds the attribute mapping structure from Config parallel arrays
	 * (mattributes, attributes, type, default) and resolves each one
	 * through the resolver chain with dual-filter hooks.
	 *
	 * Used by FeedGenerator's streaming pipeline where products are
	 * processed one at a time for memory efficiency.
	 *
	 * @since 8.0.0
	 * @implements PROD-FRD-2.1
	 *
	 * @param \WC_Product $product WooCommerce product object.
	 * @param Config      $config  Feed configuration.
	 *
	 * @return array Associative array of channel_attr => resolved_value.
	 *
	 * @throws \Throwable What a resolver threw, after the after hook fired (CBT-810).
	 */
	public function resolve_single( \WC_Product $product, Config $config ): array {
		$plan = $this->plan_for( $config );

		// @hook ctxfeed_before_resolve_product
		do_action( 'ctxfeed_before_resolve_product', $product->get_id(), $config );

		$data = array();
		// A listener paired on before/after (the CURCY shim restores its
		// shipping currency in the after hook) must see the after hook even
		// when this product throws and the batch skips it (CBT-810).
		try {
			// Track occurrences of each merchant attribute name so duplicates
			// (typically product_detail's section_name/attribute_name/attribute_value
			// triplet, which customers legitimately map multiple times) don't
			// collide in the flat $data array. Second occurrence becomes
			// `section_name##2`, third `section_name##3`, etc. The suffix is
			// stripped downstream by GroupedAttributeBuilder (which uses the
			// suffixes to detect repeat groups) and by AttributeNameMapper
			// (which strips them defensively before writing tag names).
			// PROD-FRD-10.11.
			$seen = array();

			foreach ( $plan['rows'] as $mapping ) {
				$t0    = microtime( true );
				$value = $this->resolve_with_filters( $product, $mapping, $config );

				$attr = $mapping['merchant_attr'];

				$this->attr_seconds[ $attr ] = ( $this->attr_seconds[ $attr ] ?? 0.0 ) + ( microtime( true ) - $t0 );

				$key          = self::dedup_merchant_key( $attr, $seen );
				$data[ $key ] = $value;
			}

			// identifier_exists must reflect the feed's ACTUAL identifier output,
			// not raw product meta: a feed that maps mpn/brand/gtin (even to the
			// SKU or a static value) must report "yes". Recompute the auto-added /
			// attribute-resolved column from the fully resolved row; an explicit
			// static override the merchant set is left untouched. @implements G-05.
			if ( array_key_exists( 'identifier_exists', $data ) ) {
				foreach ( $plan['rows'] as $row ) {
					if ( 'identifier_exists' !== $row['merchant_attr'] ) {
						continue;
					}
					if ( 'attribute' === $row['type'] && 'identifier_exists' === $row['wc_attr'] ) {
						$data['identifier_exists'] = $this->resolver->identifier_exists_from_row( $product, $data );
					}
					break;
				}
			}
		} catch ( \Throwable $e ) {
			self::after_resolve_on_throw( $product->get_id(), $data, $config );
			throw $e;
		}

		// @hook ctxfeed_after_resolve_product
		do_action( 'ctxfeed_after_resolve_product', $product->get_id(), $data, $config );

		return $data;
	}

	/**
	 * Fire `ctxfeed_after_resolve_product` for a product whose resolution
	 * threw, so paired before/after listeners always tear down (CBT-810).
	 *
	 * A listener that throws here is ignored: the product's own error is
	 * the one the batch reports and isolates.
	 *
	 * @since 8.0.39
	 *
	 * @param mixed  $product_id Product ID (as the caller passed it).
	 * @param mixed  $resolved   Values resolved before the throw (array or ProductDTO).
	 * @param Config $config     Feed configuration.
	 * @return void
	 */
	private static function after_resolve_on_throw( $product_id, $resolved, Config $config ): void {
		try {
			// @hook ctxfeed_after_resolve_product
			do_action( 'ctxfeed_after_resolve_product', $product_id, $resolved, $config );
		} catch ( \Throwable $after_error ) {
			unset( $after_error );
		}
	}

	/**
	 * Resolve ONLY the given merchant attributes for a product.
	 *
	 * A lean sibling of {@see resolve_single()} that skips every config row
	 * whose merchant name is not in $only_merchant_keys — so a caller can
	 * resolve a handful of fields (e.g. the Skroutz per-variation sub-fields)
	 * against a child variation without paying to resolve the full parent
	 * attribute set for every child. Reuses the same resolver chain + V5
	 * filter hooks + output_type handling as resolve_single (via the shared
	 * resolve_with_filters), so values are identical to a full resolve.
	 *
	 * @since 8.0.0
	 *
	 * @param \WC_Product $product              Product (typically a child variation).
	 * @param Config      $config               Feed configuration.
	 * @param string[]    $only_merchant_keys   Merchant attribute names to resolve.
	 * @param bool        $no_variation_fallback When true, a variation resolves ONLY
	 *                                           its own value — no fall back to the
	 *                                           parent (each child is authoritative,
	 *                                           e.g. a variation with stock 0 stays 0
	 *                                           instead of inheriting the parent's).
	 *
	 * @return array Associative array of merchant_attr => resolved_value
	 *               (only the requested keys that are actually mapped).
	 */
	public function resolve_attributes_for( \WC_Product $product, Config $config, array $only_merchant_keys, bool $no_variation_fallback = false ): array {
		if ( empty( $only_merchant_keys ) ) {
			return array();
		}

		$merchant_attrs = $config->get_merchant_attributes();
		$wc_attrs       = $config->get_attributes();
		$types          = $config->get_type();
		$defaults       = $config->get_default();
		$wanted         = array_flip( $only_merchant_keys );

		$data = array();
		foreach ( $merchant_attrs as $index => $channel_attr ) {
			if ( ! isset( $wanted[ $channel_attr ] ) ) {
				continue;
			}

			$mapping = array(
				'wc_attr'               => isset( $wc_attrs[ $index ] ) ? $wc_attrs[ $index ] : '',
				'type'                  => isset( $types[ $index ] ) ? $types[ $index ] : 'attribute',
				'default'               => isset( $defaults[ $index ] ) ? $defaults[ $index ] : '',
				'merchant_attr'         => (string) $channel_attr,
				'index'                 => (int) $index,
				'no_variation_fallback' => $no_variation_fallback,
			);

			$data[ (string) $channel_attr ] = $this->resolve_with_filters( $product, $mapping, $config );
		}

		return $data;
	}

	/**
	 * Separator inserted between an attribute name and its per-position
	 * suffix when the same merchant attribute name appears multiple times
	 * in the feed config (e.g. two `section_name` entries for two
	 * product_detail groups).
	 *
	 * `##` is safe because Google's spec forbids `#` in attribute names,
	 * so this separator can never collide with a real attribute the user
	 * might legitimately map.
	 *
	 * @since 8.0.0
	 * @var string
	 */
	const DUP_KEY_SEPARATOR = '##';

	/**
	 * Rows the last {@see row_keys()} result was built from (CBT-854).
	 *
	 * @since 8.0.40
	 * @var array|null
	 */
	private static $row_keys_input = null;

	/**
	 * The last {@see row_keys()} result.
	 *
	 * @since 8.0.40
	 * @var array
	 */
	private static $row_keys_output = array();

	/**
	 * How many times {@see row_keys()} actually built keys (tests).
	 *
	 * @since 8.0.40
	 * @var int
	 */
	private static $row_keys_builds = 0;

	/**
	 * Return the flat-array key to use for `$merchant_attr` given a
	 * seen-so-far occurrence counter. First occurrence uses the raw
	 * name; subsequent occurrences get `##2`, `##3`, … PROD-FRD-10.11.
	 *
	 * @since 8.0.0
	 *
	 * @param string $merchant_attr Merchant attribute name (e.g. 'section_name').
	 * @param array  &$seen         Byref counter map — mutated on each call.
	 *
	 * @return string Suffixed key.
	 */
	private static function dedup_merchant_key( string $merchant_attr, array &$seen ): string {
		if ( '' === $merchant_attr ) {
			return $merchant_attr;
		}
		if ( ! isset( $seen[ $merchant_attr ] ) ) {
			$seen[ $merchant_attr ] = 1;
			return $merchant_attr;
		}
		++$seen[ $merchant_attr ];
		return $merchant_attr . self::DUP_KEY_SEPARATOR . $seen[ $merchant_attr ];
	}

	/**
	 * The product-data key of every mapping row, by row position.
	 *
	 * Exactly the keys {@see dedup_merchant_key()} gives the resolved values
	 * (`name`, `name##2`, `name##3`, …), so per-row settings applied after
	 * resolution (prefix/suffix, output type, commands, search-and-replace
	 * source) can be looked up per ROW. Looking them up by the base name made
	 * every repeat of a merchant attribute share one row's setting (CBT-847).
	 *
	 * @since 8.0.40
	 *
	 * @param array $merchant_attrs Positional `mattributes`.
	 * @return array<int|string,string> Row position => product-data key ('' for an unnamed row).
	 */
	public static function row_keys( array $merchant_attrs ): array {
		// Called per PRODUCT by several transforms with the same feed's rows:
		// reuse the last result while the rows are identical (one C-level
		// array compare instead of a function call per row — CBT-854).
		if ( null !== self::$row_keys_input && $merchant_attrs === self::$row_keys_input ) {
			return self::$row_keys_output;
		}

		$seen = array();
		$keys = array();
		foreach ( $merchant_attrs as $index => $merchant_attr ) {
			$keys[ $index ] = self::dedup_merchant_key( (string) $merchant_attr, $seen );
		}

		self::$row_keys_input  = $merchant_attrs;
		self::$row_keys_output = $keys;
		++self::$row_keys_builds;

		return $keys;
	}

	/**
	 * Strip the `##N` duplicate-position suffix from a merchant
	 * attribute key. Used by downstream consumers (GroupedAttributeBuilder,
	 * AttributeNameMapper, transforms) so lookups keyed by the base name
	 * still work for the suffixed variants. PROD-FRD-10.11.
	 *
	 * @since 8.0.0
	 *
	 * @param string $key Possibly-suffixed key.
	 * @return string Base name.
	 */
	public static function strip_dup_suffix( string $key ): string {
		$pos = strpos( $key, self::DUP_KEY_SEPARATOR );
		return false === $pos ? $key : substr( $key, 0, $pos );
	}

	/**
	 * Validate product against feed rules.
	 *
	 * Checks post status and applies the validation filter.
	 *
	 * @since 8.0.0
	 * @implements PROD-FRD-2.3
	 *
	 * @param \WC_Product $product WooCommerce product.
	 * @param Config      $config  Feed configuration.
	 *
	 * @return bool Whether the product is valid for feed inclusion.
	 */
	private function is_valid_product( \WC_Product $product, Config $config ): bool {
		// Variations may have non-publish parent; allow them through.
		if ( 'publish' !== get_post_status( $product->get_id() ) && ! $product->is_type( 'variation' ) ) {
			return false;
		}

		// @hook ctxfeed_is_valid_product
		return (bool) apply_filters( 'ctxfeed_is_valid_product', true, $product, $config );
	}
}
