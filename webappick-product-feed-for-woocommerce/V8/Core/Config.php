<?php
/**
 * Config — Immutable feed configuration value object.
 *
 * Wraps the feedrules array into a typed, read-only object with
 * dot-notation access. Backward compatible with V5 feedrules format.
 *
 * @package    CTXFeed
 * @subpackage V8/Core
 * @since      8.0.0
 * @implements CORE-FRD-4.1, CORE-FRD-4.2, CORE-FRD-4.3, CORE-FRD-4.4, CORE-FRD-4.5
 */

namespace CTXFeed\V8\Core;

use CTXFeed\V8\Utility\Sanitizer;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Immutable feed configuration value object.
 *
 * No setter methods — constructor is the only way to set data.
 *
 * @since 8.0.0
 */
class Config {

	/**
	 * Raw feedrules data.
	 *
	 * @since 8.0.0
	 * @var array
	 */
	private array $rules;

	/**
	 * Where the rules were loaded from: `option_name` (e.g. `wf_feed_my-feed`)
	 * and the feed file `url`. Set by from_feed_name(); empty otherwise.
	 *
	 * @since 8.0.52
	 * @var array{option_name?:string, url?:string}
	 */
	private array $source = array();

	/**
	 * Constructor.
	 *
	 * @since 8.0.0
	 * @since 8.0.52 Accepts the `$source` the rules were loaded from (CBT-916).
	 *
	 * @param array $rules  Feedrules data array.
	 * @param array $source Optional. `option_name` and `url` of the stored feed.
	 */
	public function __construct( array $rules, array $source = array() ) {

		$this->rules  = $rules;
		$this->source = $source;

		// BUG-0061: precompute which mapping rows to keep. A row whose merchant
		// (mattributes) AND source (attributes) are both empty produces broken
		// output — an empty XML element (<></>), or a phantom CSV column that
		// shifts every following column. Dropping such rows once here keeps the
		// parallel getters (and therefore the per-product row builder AND the
		// delimited-header builder, which both index them positionally) in sync
		// across every format.
		$this->kept_row_keys = $this->compute_kept_row_keys();
	}

	/**
	 * Original indices of the mapping rows to keep, flipped for O(1) lookup, or
	 * null when no row is dropped (the common case — filtering is skipped).
	 *
	 * @var array<int,int>|null
	 */
	private $kept_row_keys = null;

	/**
	 * Compute the mapping-row indices to keep (drop wholly-empty rows).
	 *
	 * A row is dropped when BOTH its merchant attribute and its source attribute
	 * are empty — UNLESS it is a static row (type `pattern`/`text`) carrying a
	 * non-empty default, which legitimately has no source attribute.
	 *
	 * @since 8.0.0
	 *
	 * @return array<int,int>|null Flipped kept-index map, or null if nothing dropped.
	 */
	private function compute_kept_row_keys(): ?array {
		$mattributes = (array) ( $this->rules['mattributes'] ?? array() );
		if ( empty( $mattributes ) ) {
			return null;
		}

		$kept    = array();
		$dropped = false;

		foreach ( $mattributes as $index => $mattr ) {
			$mattr_empty = '' === trim( (string) $mattr );

			// BUG-0083 (widens the BUG-0061 both-sides-empty rule): a row with
			// NO channel attribute can never render a valid element — XMLTemplate
			// emits a no-tag-name `<></>`, whatever the source side holds (live
			// repro shipped `<>title</>` into a customer-shaped feed). Save-time
			// validation now blocks creating such rows; this drop protects the
			// renderer from configs saved before 8.0.19. Rows WITH a channel
			// attribute but an empty resolved value are untouched — empty
			// elements render intentionally (owner rule).
			if ( $mattr_empty ) {
				$dropped = true;
				continue;
			}

			$kept[] = $index;
		}

		return $dropped ? array_flip( $kept ) : null;
	}

	/**
	 * Filter a parallel mapping array down to the kept rows and re-index it.
	 *
	 * A no-op when no row was dropped, so unfiltered feeds pay nothing.
	 *
	 * @since 8.0.0
	 *
	 * @param array $values One of the parallel mapping arrays.
	 *
	 * @return array Filtered, re-indexed values.
	 */
	private function filter_mapping_row( array $values ): array {
		if ( null === $this->kept_row_keys ) {
			return $values;
		}

		return array_values( array_intersect_key( $values, $this->kept_row_keys ) );
	}

	/**
	 * Create Config from a stored feed option.
	 *
	 * Loads from `wf_feed_{$name}` (primary) or `wf_config{$name}` (legacy V5 key).
	 * Extracts the `feedrules` key if present; otherwise treats the root array as feedrules.
	 *
	 * @since 8.0.0
	 * @implements CORE-FRD-4.1
	 *
	 * @param string $name Feed name identifier.
	 *
	 * @return Config|null Config instance or null if data not found/invalid.
	 */
	public static function from_feed_name( string $name ): ?self {

		// Primary key. Object-injection-safe unserialize — a poisoned
		// serialized-object payload in the option must never
		// instantiate (CTX-908 parity).
		$option_name = 'wf_feed_' . $name;
		$data        = \CTXFeed\V8\Utility\Sanitizer::safe_unserialize( get_option( $option_name ) );

		// Legacy fallback.
		if ( empty( $data ) ) {
			$option_name = 'wf_config' . $name;
			$data        = \CTXFeed\V8\Utility\Sanitizer::safe_unserialize( get_option( $option_name ) );
		}

		if ( empty( $data ) ) {
			return null;
		}

		// V5 stores as ['feedrules' => [...], 'url' => '...', 'status' => 1].
		// Extract feedrules if nested, otherwise use root array.
		$rules = isset( $data['feedrules'] ) ? $data['feedrules'] : $data;

		if ( empty( $rules ) || ! is_array( $rules ) ) {
			return null;
		}

		return new self(
			$rules,
			array(
				'option_name' => $option_name,
				'url'         => ( is_array( $data ) && isset( $data['url'] ) && is_string( $data['url'] ) ) ? $data['url'] : '',
			)
		);
	}

	// -------------------------------------------------------------------------
	// Typed Getters (CORE-FRD-4.2)
	// -------------------------------------------------------------------------

	/**
	 * A copy of this Config with other rules and the same source.
	 *
	 * The way to derive a Config (e.g. AutoAttributes adding rows) without
	 * losing the feed's slug and file URL.
	 *
	 * @since 8.0.52
	 *
	 * @param array $rules Feedrules for the copy.
	 *
	 * @return Config
	 */
	public function with_rules( array $rules ): Config {
		return new self( $rules, $this->source );
	}

	/**
	 * Get the feed's slug: the stored `feed_option_name`, else the option
	 * name the rules were loaded from without its `wf_feed_` / `wf_config`
	 * prefix (V5 FeedHelper::get_feed_option_name() parity).
	 *
	 * @since 8.0.52
	 *
	 * @return string Slug, or '' when unknown.
	 */
	public function get_feed_slug(): string {
		$stored = $this->rules['feed_option_name'] ?? '';
		if ( is_string( $stored ) && '' !== $stored ) {
			return $stored;
		}

		return str_replace( array( 'wf_feed_', 'wf_config' ), '', (string) ( $this->source['option_name'] ?? '' ) );
	}

	/**
	 * Get the feed file URL stored with the feed.
	 *
	 * @since 8.0.52
	 *
	 * @return string URL, or '' when unknown (not loaded by from_feed_name()).
	 */
	public function get_feed_url(): string {
		return (string) ( $this->source['url'] ?? '' );
	}

	/**
	 * Get the channel provider identifier.
	 *
	 * @since 8.0.0
	 * @implements CORE-FRD-4.2
	 *
	 * @return string Provider identifier (e.g., 'google', 'facebook').
	 */
	public function get_provider(): string {

		return (string) ( $this->rules['provider'] ?? '' );
	}

	/**
	 * Get the feed output type.
	 *
	 * @since 8.0.0
	 * @implements CORE-FRD-4.2
	 *
	 * @return string Feed type (xml, csv, tsv, json, txt).
	 */
	public function get_feed_type(): string {

		return (string) ( $this->rules['feedType'] ?? 'xml' );
	}

	/**
	 * Get the feed country code.
	 *
	 * @since 8.0.0
	 * @implements CORE-FRD-4.2
	 *
	 * @return string Country code.
	 */
	public function get_feed_country(): string {

		return (string) ( $this->rules['feed_country'] ?? '' );
	}

	/**
	 * Get the feed language.
	 *
	 * @since 8.0.0
	 * @implements CORE-FRD-4.2
	 *
	 * @return string Language identifier.
	 */
	public function get_feed_language(): string {

		return (string) ( $this->rules['feedLanguage'] ?? '' );
	}

	/**
	 * Get the feed currency.
	 *
	 * @since 8.0.0
	 * @implements CORE-FRD-4.2
	 *
	 * @return string Currency code (e.g., 'USD', 'EUR').
	 */
	public function get_feed_currency(): string {

		return (string) ( $this->rules['feedCurrency'] ?? '' );
	}

	/**
	 * Whether out-of-stock products are kept visible in the feed.
	 *
	 * V5-compatibility accessor. The Legacy Bridge compat shims (currency
	 * switchers etc. in the Pro `compatibility/` layer) call
	 * `$config->get_outofstock_visibility()` — mirror V5's method exactly
	 * (Utility\Config::get_outofstock_visibility): the raw `outofstock_visibility`
	 * feedrule, defaulting to false. Same key V8's VisibilityFilter reads.
	 *
	 * @since 8.0.0
	 *
	 * @return mixed The stored `outofstock_visibility` value, or false.
	 */
	public function get_outofstock_visibility() {

		return $this->rules['outofstock_visibility'] ?? false;
	}

	/**
	 * The full feedrules array (V5-compatibility accessor).
	 *
	 * V5 exposed the raw config array via `Config::get_config()`; some Pro
	 * compat shims (e.g. WC_Composite_Products, WPCleverWooco) still call it.
	 * Alias of {@see self::to_array()} so those shims keep working unmodified.
	 *
	 * @since 8.0.0
	 *
	 * @return array The feedrules array.
	 */
	public function get_config(): array {

		return $this->rules;
	}

	/**
	 * Get the filename for the generated feed.
	 *
	 * @since 8.0.0
	 * @implements CORE-FRD-4.2
	 *
	 * @return string Feed filename.
	 */
	public function get_filename(): string {

		return (string) ( $this->rules['filename'] ?? '' );
	}

	/**
	 * Get merchant attribute names.
	 *
	 * @since 8.0.0
	 * @implements CORE-FRD-4.2
	 *
	 * @return array Merchant attribute identifiers.
	 */
	public function get_merchant_attributes(): array {

		return $this->filter_mapping_row( (array) ( $this->rules['mattributes'] ?? array() ) );
	}

	/**
	 * Get product attribute mappings.
	 *
	 * @since 8.0.0
	 * @implements CORE-FRD-4.2
	 *
	 * @return array Attribute mappings.
	 */
	public function get_attributes(): array {

		return $this->filter_mapping_row( (array) ( $this->rules['attributes'] ?? array() ) );
	}

	/**
	 * Get prefix values for attributes.
	 *
	 * @since 8.0.0
	 * @implements CORE-FRD-4.2
	 *
	 * @return array Prefix values.
	 */
	public function get_prefix(): array {

		return $this->filter_mapping_row( (array) ( $this->rules['prefix'] ?? array() ) );
	}

	/**
	 * Get suffix values for attributes.
	 *
	 * @since 8.0.0
	 * @implements CORE-FRD-4.2
	 *
	 * @return array Suffix values.
	 */
	public function get_suffix(): array {

		return $this->filter_mapping_row( (array) ( $this->rules['suffix'] ?? array() ) );
	}

	/**
	 * Get attribute type definitions.
	 *
	 * @since 8.0.0
	 * @implements CORE-FRD-4.2
	 *
	 * @return array Type definitions.
	 */
	public function get_type(): array {

		return $this->filter_mapping_row( (array) ( $this->rules['type'] ?? array() ) );
	}

	/**
	 * Get default values for attributes.
	 *
	 * @since 8.0.0
	 * @implements CORE-FRD-4.2
	 *
	 * @return array Default values.
	 */
	public function get_default(): array {
		// Feeds saved on 8.0.16–8.0.23 stored `>` / `&` as HTML entities
		// (CBT-607). Restore the typed characters for EVERY consumer of the
		// column (repository fallbacks, review resolver, reporter) so those
		// feeds heal at generation with no option rewrite.
		return array_map(
			array( Sanitizer::class, 'restore_text' ),
			$this->filter_mapping_row( (array) ( $this->rules['default'] ?? array() ) )
		);
	}

	/**
	 * Get output type definitions for attributes.
	 *
	 * @since 8.0.0
	 * @implements CORE-FRD-4.2
	 *
	 * @return array Output type definitions.
	 */
	public function get_output_type(): array {

		return $this->filter_mapping_row( (array) ( $this->rules['output_type'] ?? array() ) );
	}

	/**
	 * Get limit values for attributes.
	 *
	 * @since 8.0.0
	 * @implements CORE-FRD-4.2
	 *
	 * @return array Limit values.
	 */
	public function get_limit(): array {

		return $this->filter_mapping_row( (array) ( $this->rules['limit'] ?? array() ) );
	}

	/**
	 * Get the output-command string for a single attribute index.
	 *
	 * The feedrules `limit` array is positional (parallel to `mattributes`)
	 * and stores the per-attribute command chain, e.g.
	 * '[strip_tags], [substr 0 80]'. Used by ProductRepository (parent trio)
	 * and CommandTransform (string commands). The stored payload is read
	 * as-is — no renames, no format changes. XFRM-FRD-9.1.
	 *
	 * @since 8.0.0
	 * @implements CORE-FRD-4.2, XFRM-FRD-9.1
	 *
	 * @param int $index Parallel-array position of the attribute.
	 *
	 * @return string Raw command string ('' when unset or non-scalar).
	 */
	public function get_attribute_command( int $index ): string {
		$limits = $this->get_limit();

		if ( ! isset( $limits[ $index ] ) || ! is_scalar( $limits[ $index ] ) ) {
			return '';
		}

		return (string) $limits[ $index ];
	}

	/**
	 * Get product filter rules.
	 *
	 * @since 8.0.0
	 * @implements CORE-FRD-4.2
	 *
	 * @return array Filter rules.
	 */
	public function get_filter_rules(): array {

		return (array) ( $this->rules['filter_rules'] ?? array() );
	}

	/**
	 * Get campaign/UTM parameters.
	 *
	 * @since 8.0.0
	 * @implements CORE-FRD-4.2
	 *
	 * @return array Campaign parameters.
	 */
	public function get_campaign_parameters(): array {

		return (array) ( $this->rules['campaign_parameters'] ?? array() );
	}

	/**
	 * Get the batch size for feed generation.
	 *
	 * @since 8.0.0
	 * @implements CORE-FRD-4.2
	 *
	 * @return int Batch size (default 200).
	 */
	public function get_batch_size(): int {

		return (int) ( $this->rules['batch_size'] ?? 200 );
	}

	/**
	 * Check whether product variations should be included.
	 *
	 * V5 stores this as 'y'/'n' strings. Maps 'y' to true, 'n' to false.
	 *
	 * @since 8.0.0
	 * @implements CORE-FRD-4.2
	 *
	 * @return bool True if variations should be included (default true).
	 */
	public function is_variations(): bool {

		$value = $this->rules['is_variations'] ?? 'y';

		return 'n' !== $value;
	}

	/**
	 * Get the XML item wrapper element name.
	 *
	 * @since 8.0.0
	 * @implements CORE-FRD-4.2
	 *
	 * @return string Item wrapper (default 'product').
	 */
	public function get_item_wrapper(): string {

		return (string) ( $this->rules['itemWrapper'] ?? 'product' );
	}

	/**
	 * Get the XML items (root) wrapper element name.
	 *
	 * @since 8.0.0
	 * @implements CORE-FRD-4.2
	 *
	 * @return string Items wrapper (default 'products').
	 */
	public function get_items_wrapper(): string {

		return (string) ( $this->rules['itemsWrapper'] ?? 'products' );
	}

	/**
	 * Get the CSV/TSV delimiter character.
	 *
	 * @since 8.0.0
	 * @implements CORE-FRD-4.2
	 *
	 * @return string Delimiter character (default ',').
	 */
	public function get_delimiter(): string {

		return (string) ( $this->rules['delimiter'] ?? ',' );
	}

	/**
	 * Get the CSV enclosure type.
	 *
	 * @since 8.0.0
	 * @implements CORE-FRD-4.2
	 *
	 * @return string Enclosure type (default 'double').
	 */
	public function get_enclosure(): string {

		return (string) ( $this->rules['enclosure'] ?? 'double' );
	}

	/**
	 * Get the end-of-record marker for CSV/TXT feeds.
	 *
	 * Some channels (e.g., Trovaprezzi) require a special marker appended
	 * after each data row. The channel's TemplateDefaults sets this value.
	 * Empty string means no marker.
	 *
	 * @since 8.0.0
	 * @implements CORE-FRD-4.2
	 *
	 * @return string EOL marker (default '').
	 */
	public function get_eol_marker(): string {

		return (string) ( $this->rules['eolMarker'] ?? '' );
	}

	// -------------------------------------------------------------------------
	// Generic Access (CORE-FRD-4.3, CORE-FRD-4.4)
	// -------------------------------------------------------------------------

	/**
	 * Get a value using dot notation for nested access.
	 *
	 * Examples:
	 *   $config->get( 'provider' )                       → top-level key
	 *   $config->get( 'campaign_parameters.utm_source' ) → nested key
	 *   $config->get( 'attributes.0.value' )             → array index
	 *
	 * @since 8.0.0
	 * @implements CORE-FRD-4.3
	 *
	 * @param string $key           Dot-notated key path.
	 * @param mixed  $default_value Default value if key not found.
	 *
	 * @return mixed The value at the key path, or $default_value.
	 */
	public function get( string $key, $default_value = null ) {

		$segments = explode( '.', $key );
		$data     = $this->rules;

		foreach ( $segments as $segment ) {
			if ( is_array( $data ) && array_key_exists( $segment, $data ) ) {
				$data = $data[ $segment ];
			} else {
				return $default_value;
			}
		}

		return $data;
	}

	/**
	 * Export the full feedrules array.
	 *
	 * Provides backward compatibility with V5 code and Legacy Bridge
	 * that expects raw arrays.
	 *
	 * @since 8.0.0
	 * @implements CORE-FRD-4.4
	 *
	 * @return array The full feedrules array.
	 */
	public function to_array(): array {

		return $this->rules;
	}

	// -------------------------------------------------------------------------
	// V5 Config API (CBT-916)
	//
	// Since 8.0.16 the legacy hooks (`woo_feed_get_*`, `woo_feed_filter_product_*`,
	// `woo_feed_before/after_product_loop`, ...) pass this object where 6.x/7.x
	// passed CTXFeed\V5\Utility\Config. Theme and snippet code calls the V5
	// methods (`get_feed_template()`) or reads V5 magic properties
	// (`$config->provider`); without these each call was a fatal "Call to
	// undefined method" and the product was skipped from the feed.
	//
	// Every V5 public method returns V5's value (its `false` fallbacks too);
	// property reads map to the feedrule of that name. Each legacy name logs
	// ONE deprecation per request through `_deprecated_function()`, naming the
	// V8 replacement. Explicit methods, not __call: snippets guard with
	// method_exists(). Kept in this file (not a trait) so a request during a
	// plugin update can never load Config without them.
	// -------------------------------------------------------------------------


	/**
	 * Legacy names already reported this request (method or `$property`).
	 *
	 * @var array<string,bool>
	 */
	private static $legacy_notices = array();

	/**
	 * Forget which legacy names were reported (tests).
	 *
	 * @since 8.0.52
	 *
	 * @return void
	 */
	public static function reset_legacy_notices(): void {
		self::$legacy_notices = array();
	}

	/**
	 * Report a legacy name once per request.
	 *
	 * @param string $name        Method name, or `$property`.
	 * @param string $replacement What to call instead: a Config method
	 *                            (prefixed with the class here) or, when it
	 *                            contains `::`, a full callable name.
	 *
	 * @return void
	 */
	private static function legacy_notice( string $name, string $replacement ): void {
		if ( isset( self::$legacy_notices[ $name ] ) ) {
			return;
		}
		self::$legacy_notices[ $name ] = true;

		if ( function_exists( '_deprecated_function' ) ) {
			$replacement = false !== strpos( $replacement, '::' ) ? $replacement : self::class . '::' . $replacement;
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed developer-facing names built from our own constants and the PHP property name being read; WordPress escapes them when it renders the notice, and escaping here would write &#039; into debug.log.
			_deprecated_function( self::class . '::' . $name, '8.0.16', $replacement );
		}
	}

	/**
	 * A feedrule when non-empty, else false (the V5 getter shape).
	 *
	 * @param string $key Feedrule key.
	 *
	 * @return mixed
	 */
	private function legacy_rule_or_false( string $key ) {
		$value = $this->get( $key );

		return empty( $value ) ? false : $value;
	}

	/**
	 * A feedrule as V5's `remove_*()` flags read it: set and truthy.
	 *
	 * @param string $key Feedrule key.
	 *
	 * @return bool
	 */
	private function legacy_flag( string $key ): bool {
		return (bool) $this->get( $key );
	}

	/**
	 * V5: the channel template. Use get_provider().
	 *
	 * @since 8.0.52
	 * @deprecated 8.0.16 Use get_provider().
	 *
	 * @return string|false
	 */
	public function get_feed_template() {
		self::legacy_notice( __FUNCTION__, 'get_provider()' );
		$provider = $this->get( 'provider' );

		return null === $provider ? false : $provider;
	}

	/**
	 * V5: the file type (xml, csv, …). Use get_feed_type().
	 *
	 * @since 8.0.52
	 * @deprecated 8.0.16 Use get_feed_type().
	 *
	 * @return string|false
	 */
	public function get_feed_file_type() {
		self::legacy_notice( __FUNCTION__, 'get_feed_type()' );

		return $this->legacy_rule_or_false( 'feedType' );
	}

	/**
	 * V5: the feed's name. Use get_filename().
	 *
	 * @since 8.0.52
	 * @deprecated 8.0.16 Use get_filename().
	 *
	 * @return string|false
	 */
	public function get_feed_name() {
		self::legacy_notice( __FUNCTION__, 'get_filename()' );

		return $this->legacy_rule_or_false( 'filename' );
	}

	/**
	 * V5: the stored feed id.
	 *
	 * @since 8.0.52
	 * @deprecated 8.0.16 Use get( 'feed_id' ).
	 *
	 * @return mixed|false
	 */
	public function get_feed_id() {
		self::legacy_notice( __FUNCTION__, "get( 'feed_id' )" );

		return $this->legacy_rule_or_false( 'feed_id' );
	}

	/**
	 * V5: the feed rules. V5 could also return its whole option array when
	 * it had no rules; every rule is here, so this returns the rules.
	 *
	 * @since 8.0.52
	 * @deprecated 8.0.16 Use to_array().
	 *
	 * @return array
	 */
	public function get_feed_rules() {
		self::legacy_notice( __FUNCTION__, 'to_array()' );

		return $this->to_array();
	}

	/**
	 * V5: the feed's option slug, or with `$full` its option name.
	 *
	 * @since 8.0.52
	 * @deprecated 8.0.16 Use get_feed_slug().
	 *
	 * @param bool $full Whether to prefix `wf_feed_`.
	 *
	 * @return string
	 */
	public function get_feed_option_name( $full = false ) {
		self::legacy_notice( __FUNCTION__, 'get_feed_slug()' );

		$slug = $this->get_feed_slug();

		return ( $full && '' !== $slug ) ? 'wf_feed_' . $slug : $slug;
	}

	/**
	 * V5: the feed file's name, or with `$infos` its pathinfo() parts.
	 *
	 * @since 8.0.52
	 * @deprecated 8.0.16 Use get_feed_url().
	 *
	 * @param bool $infos Whether to return the pathinfo() array.
	 *
	 * @return string|array|false
	 */
	public function get_feed_file_name( $infos = false ) {
		self::legacy_notice( __FUNCTION__, 'get_feed_url()' );

		$url = $this->get_feed_url();
		if ( '' === $url ) {
			return false;
		}

		$file_info = pathinfo( $url );

		return $infos ? $file_info : $file_info['basename'];
	}

	/**
	 * V5: the extra XML header.
	 *
	 * @since 8.0.52
	 * @deprecated 8.0.16 Use get( 'extraHeader' ).
	 *
	 * @return string|false
	 */
	public function get_feed_extra_header() {
		self::legacy_notice( __FUNCTION__, "get( 'extraHeader' )" );

		return $this->legacy_rule_or_false( 'extraHeader' );
	}

	/**
	 * V5: the XML item wrapper. Use get_item_wrapper().
	 *
	 * @since 8.0.52
	 * @deprecated 8.0.16 Use get_item_wrapper().
	 *
	 * @return string|false
	 */
	public function get_feed_item_wrapper() {
		self::legacy_notice( __FUNCTION__, 'get_item_wrapper()' );

		return $this->legacy_rule_or_false( 'itemWrapper' );
	}

	/**
	 * V5: the XML items wrapper. Use get_items_wrapper().
	 *
	 * @since 8.0.52
	 * @deprecated 8.0.16 Use get_items_wrapper().
	 *
	 * @return string|false
	 */
	public function get_feed_items_wrapper() {
		self::legacy_notice( __FUNCTION__, 'get_items_wrapper()' );

		return $this->legacy_rule_or_false( 'itemsWrapper' );
	}

	/**
	 * V5: the feed's number format.
	 *
	 * @since 8.0.52
	 * @deprecated 8.0.16 Use CTXFeed\V8\Utility\NumberFormat::resolve( $config ).
	 *
	 * @return array{decimals:int, decimal_separator:string, thousand_separator:string}
	 */
	public function get_number_format() {
		self::legacy_notice( __FUNCTION__, 'CTXFeed\V8\Utility\NumberFormat::resolve( $config )' );

		if ( is_callable( array( '\CTXFeed\V8\Utility\NumberFormat', 'resolve' ) ) ) {
			return \CTXFeed\V8\Utility\NumberFormat::resolve( $this );
		}

		return array(
			'decimals'           => 2,
			'decimal_separator'  => '.',
			'thousand_separator' => '',
		);
	}

	/**
	 * V5: the shipping country setting.
	 *
	 * @since 8.0.52
	 * @deprecated 8.0.16 Use get( 'shipping_country' ).
	 *
	 * @return string|false
	 */
	public function get_shipping_country() {
		self::legacy_notice( __FUNCTION__, "get( 'shipping_country' )" );

		return $this->legacy_rule_or_false( 'shipping_country' );
	}

	/**
	 * V5: the tax country setting.
	 *
	 * @since 8.0.52
	 * @deprecated 8.0.16 Use get( 'tax_country' ).
	 *
	 * @return string|false
	 */
	public function get_tax_country() {
		self::legacy_notice( __FUNCTION__, "get( 'tax_country' )" );

		return $this->legacy_rule_or_false( 'tax_country' );
	}

	/**
	 * V5: the string-replace rules.
	 *
	 * @since 8.0.52
	 * @deprecated 8.0.16 Use get( 'str_replace' ).
	 *
	 * @return array|false
	 */
	public function get_string_replace() {
		self::legacy_notice( __FUNCTION__, "get( 'str_replace' )" );

		return $this->legacy_rule_or_false( 'str_replace' );
	}

	/**
	 * V5: whether backorder products are removed.
	 *
	 * @since 8.0.52
	 * @deprecated 8.0.16 Use get( 'is_backorder' ).
	 *
	 * @return bool
	 */
	public function remove_backorder_product() {
		self::legacy_notice( __FUNCTION__, "get( 'is_backorder' )" );

		return $this->legacy_flag( 'is_backorder' );
	}

	/**
	 * V5: whether products with an empty description are removed.
	 *
	 * @since 8.0.52
	 * @deprecated 8.0.16 Use get( 'is_emptyDescription' ).
	 *
	 * @return bool
	 */
	public function remove_empty_description() {
		self::legacy_notice( __FUNCTION__, "get( 'is_emptyDescription' )" );

		return $this->legacy_flag( 'is_emptyDescription' );
	}

	/**
	 * V5: whether products with no image are removed.
	 *
	 * @since 8.0.52
	 * @deprecated 8.0.16 Use get( 'is_emptyImage' ).
	 *
	 * @return bool
	 */
	public function remove_empty_image() {
		self::legacy_notice( __FUNCTION__, "get( 'is_emptyImage' )" );

		return $this->legacy_flag( 'is_emptyImage' );
	}

	/**
	 * V5: whether products with no price are removed.
	 *
	 * @since 8.0.52
	 * @deprecated 8.0.16 Use get( 'is_emptyPrice' ).
	 *
	 * @return bool
	 */
	public function remove_empty_price() {
		self::legacy_notice( __FUNCTION__, "get( 'is_emptyPrice' )" );

		return $this->legacy_flag( 'is_emptyPrice' );
	}

	/**
	 * V5: whether products with an empty title are removed.
	 *
	 * @since 8.0.52
	 * @deprecated 8.0.16 Use get( 'is_emptyTitle' ).
	 *
	 * @return bool
	 */
	public function remove_empty_title() {
		self::legacy_notice( __FUNCTION__, "get( 'is_emptyTitle' )" );

		return $this->legacy_flag( 'is_emptyTitle' );
	}

	/**
	 * V5: whether out-of-stock products are removed.
	 *
	 * @since 8.0.52
	 * @deprecated 8.0.16 Use get( 'is_outOfStock' ).
	 *
	 * @return bool
	 */
	public function remove_outofstock_product() {
		self::legacy_notice( __FUNCTION__, "get( 'is_outOfStock' )" );

		return $this->legacy_flag( 'is_outOfStock' );
	}

	/**
	 * V5: the hidden-products setting, returned raw as V5 did.
	 *
	 * @since 8.0.52
	 * @deprecated 8.0.16 Use get( 'product_visibility' ).
	 *
	 * @return mixed|false
	 */
	public function remove_hidden_products() {
		self::legacy_notice( __FUNCTION__, "get( 'product_visibility' )" );

		$value = $this->get( 'product_visibility' );

		return null === $value ? false : $value;
	}

	/**
	 * V5 magic read: `$config->provider` is the `provider` feedrule.
	 *
	 * Runs only for names that are not accessible properties, so private
	 * state (`rules`) is never exposed: it reads the feedrule of that name.
	 *
	 * @since 8.0.52
	 * @deprecated 8.0.16 Use get( 'name' ).
	 *
	 * @param string $name Feedrule key.
	 *
	 * @return mixed|null Null when the feedrule does not exist.
	 */
	public function __get( $name ) {
		$name = (string) $name;
		self::legacy_notice( '$' . $name, "get( '" . $name . "' )" );

		$rules = $this->to_array();

		return array_key_exists( $name, $rules ) ? $rules[ $name ] : null;
	}

	/**
	 * V5 magic isset: `isset( $config->provider )`.
	 *
	 * @since 8.0.52
	 *
	 * @param string $name Feedrule key.
	 *
	 * @return bool
	 */
	public function __isset( $name ) {
		$rules = $this->to_array();

		return isset( $rules[ (string) $name ] );
	}
}
