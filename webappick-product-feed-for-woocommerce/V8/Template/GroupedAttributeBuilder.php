<?php
/**
 * GroupedAttributeBuilder — Restructures flat product data into nested groups.
 *
 * Google Shopping and other XML feeds require certain attributes to be
 * rendered as nested XML structures (e.g., g:tax, g:shipping, g:installment).
 * This class transforms flat product data arrays into nested arrays that
 * XMLTemplate::render_elements() can render recursively.
 *
 * Ported from V5's GoogleStructure::get_xml_structure() grouping logic,
 * but as a generic, channel-configurable builder.
 *
 * Group types:
 * - Nested: sub-elements wrapped under a parent tag (tax, shipping, installment).
 * - Repeating: multiple elements with the same tag name (product_highlight, images).
 *
 * @package    CTXFeed
 * @subpackage V8/Template
 * @since      8.0.0
 * @implements TMPL-FRD-4.5
 */

namespace CTXFeed\V8\Template;

use CTXFeed\V8\Product\ProductRepository;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Restructures flat product attributes into nested XML groups.
 *
 * @since 8.0.0
 */
class GroupedAttributeBuilder {

	/**
	 * Nested group definitions per provider.
	 *
	 * Structure:
	 *   provider => [
	 *       wrapper_name => [
	 *           internal_attr => sub_element_name,
	 *           ...
	 *       ],
	 *   ]
	 *
	 * The wrapper_name becomes the parent XML element.
	 * Each internal_attr is matched against flat product data keys.
	 * The sub_element_name becomes the child XML element within the group.
	 *
	 * @since 8.0.0
	 * @var array
	 */
	private $nested_groups = array();

	/**
	 * Repeating attribute definitions per provider.
	 *
	 * Structure:
	 *   provider => [
	 *       element_name => [ internal_attr_1, internal_attr_2, ... ],
	 *   ]
	 *
	 * Each internal_attr resolves to an individual <element_name>value</element_name>
	 * entry. Multiple entries create repeating XML elements.
	 *
	 * @since 8.0.0
	 * @var array
	 */
	private $repeating_groups = array();

	/**
	 * Aggregate group definitions per provider.
	 *
	 * Structure:
	 *   provider => [
	 *       internal_attr => [
	 *           'wrapper' => wrapper_name,
	 *           'subs'    => [ entry_key => sub_element_name, ... ],
	 *       ],
	 *   ]
	 *
	 * An aggregate attribute (`shipping`, `tax`) resolves to a LIST of
	 * entry arrays sourced from live WooCommerce data. build() expands
	 * each entry into one nested wrapper block. V5 parity:
	 * GoogleShipping::get_xml() rendered these blocks as raw strings.
	 *
	 * @since 8.0.0
	 * @var array
	 */
	private $aggregate_groups = array();

	/**
	 * Delimited JOINED-LIST columns per provider.
	 *
	 * Structure: provider => [ column_name => [ member_attr, ... ] ]
	 *
	 * All member values collapse into ONE delimited column, comma-joined
	 * — e.g. Meta's `additional_image_link` column carries up to 20 URLs
	 * "separated by comma". Repeated same-named columns (the Google CSV
	 * convention) lose all but one value at Meta ingestion.
	 *
	 * @since 8.0.0
	 * @var array
	 */
	private $delimited_joined_groups = array();

	/**
	 * Nested groups rendered as JSON in DELIMITED formats, per provider.
	 *
	 * Meta's `unit_price` CSV column expects a JSON object
	 * ({"value":"3.60","currency":"USD","unit":"100 ml"}), not the
	 * colon-positional encoding used by Google-style groups.
	 *
	 * @since 8.0.0
	 * @var array<string,string[]> provider => group names
	 */
	private $delimited_json_groups = array();

	/**
	 * Nested groups whose blocks need certain sub-elements, per provider.
	 *
	 * Structure: provider => [ wrapper => [ required sub_element_name, ... ] ]
	 *
	 * For these groups an instance missing a required sub-element is left
	 * out (XML block and delimited instance), and empty optional
	 * sub-elements are left out of the XML block. Google's carrier_shipping
	 * needs country + origin_postal_code; a half-empty block is rejected
	 * (CBT-843). Every other group keeps the empty-tag policy.
	 *
	 * @since 8.0.50
	 * @var array<string,array<string,string[]>>
	 */
	private $strict_groups = array();

	/**
	 * Nested groups written as INDEXED columns in delimited formats.
	 *
	 * Structure: provider => [ wrapper => [ list sub_element_name, ... ] ]
	 *
	 * Meta's CSV gives each part of each instance its own column,
	 * `product_disclosures[0].content`, `product_disclosures[1].content`, …
	 * instead of one joined cell, so these groups are never collapsed. The
	 * listed subs hold several values: a JSON array cell in CSV
	 * (`["US-CA","US-NY"]`), one repeated child element per value in XML
	 * (CBT-841).
	 *
	 * @since 8.0.55
	 * @var array<string,array<string,string[]>>
	 */
	private $indexed_groups = array();

	/**
	 * Delimited groups written with a NAMED header, per provider.
	 *
	 * Structure: provider => [ group_name, ... ]
	 *
	 * The header lists only the sub-attributes the feed maps, in definition
	 * order (`carrier_shipping(country:origin_postal_code:carrier_price)`),
	 * and each value has exactly one position per listed part, empty parts
	 * kept as empty positions (Merchant Center Help 15449142, CBT-843).
	 * Other groups keep their fixed header from the name map.
	 *
	 * @since 8.0.50
	 * @var array<string,string[]>
	 */
	private $delimited_named_groups = array();

	/**
	 * Providers whose delimited group parts follow Google's quoting rule.
	 *
	 * A part holding ":", "," or a double quote is wrapped in double quotes
	 * (inner quotes doubled), and the group cell itself is written without
	 * outer quotes in TSV (Merchant Center Help 14998273, CBT-905). Other
	 * channels keep their output.
	 *
	 * @since 8.0.50
	 * @var string[]
	 */
	const QUOTED_PART_PROVIDERS = array( 'google', 'google_shopping_action', 'google_local', 'google_local_inventory', 'perplexity' );

	/**
	 * Aggregate attributes that share the column of the nested group of
	 * the same name (CBT-908).
	 *
	 * `related_product` ← "Related Products (from Upsells and Cross-sells)"
	 * is a list of entries. In XML each entry is one <g:related_product>
	 * block and an empty list writes nothing; in TSV/CSV/TXT the entries
	 * join the manual `related_*` rows' column, after the manual instances.
	 *
	 * @since 8.0.50
	 * @var string[]
	 */
	const LIST_GROUPS = array( 'related_product' );

	/**
	 * Shipping sub-attributes V5 nests INSIDE every g:shipping block.
	 *
	 * Mirrors V5 GoogleShipping::$shipping_attrs. For google XML these
	 * merchant attributes never render top-level — GoogleStructure
	 * strips them from mattributes and GoogleShipping::get_xml() emits
	 * them inside each shipping instance instead (Google recognises
	 * them only as shipping sub-attributes).
	 *
	 * @since 8.0.0
	 * @var array<string,string> internal_attr => sub_element_name
	 */
	private const SHIPPING_NESTED_EXTRAS = array(
		'location_id'         => 'g:location_id',
		'location_group_name' => 'g:location_group_name',
		'min_handling_time'   => 'g:min_handling_time',
		'max_handling_time'   => 'g:max_handling_time',
		'min_transit_time'    => 'g:min_transit_time',
		'max_transit_time'    => 'g:max_transit_time',
	);

	/**
	 * Shipping extras Google ALSO accepts as standalone product attributes.
	 *
	 * Handling time exists both as a `shipping` sub-attribute and as the
	 * top-level `min_handling_time` / `max_handling_time` attributes (Google
	 * Merchant Center help 7388496: the sub-attributes win when both are
	 * sent). Transit time and location ids exist ONLY as sub-attributes, so
	 * they are never emitted on their own. When no shipping block receives
	 * the extras, these rows render top-level instead of being dropped
	 * (CBT-636, HelpScout #69238).
	 *
	 * @since 8.0.29
	 * @var string[]
	 */
	private const SHIPPING_STANDALONE_EXTRAS = array( 'min_handling_time', 'max_handling_time' );

	/**
	 * Constructor — initializes group definitions for all supported channels.
	 *
	 * @since 8.0.0
	 */
	public function __construct() {
		$this->init_google_groups();
		$this->init_facebook_groups();
		$this->init_pinterest_groups();
		$this->init_bing_groups();
		$this->init_skroutz_groups();

		/**
		 * Filter to register additional channel group definitions.
		 *
		 * Pro and third-party extensions can add grouped attribute
		 * definitions for custom channels.
		 *
		 * @since 8.0.0
		 *
		 * @param array $nested_groups    Nested group definitions.
		 * @param array $repeating_groups Repeating group definitions.
		 */
		$this->nested_groups    = apply_filters( 'ctxfeed_grouped_attribute_nested', $this->nested_groups );
		$this->repeating_groups = apply_filters( 'ctxfeed_grouped_attribute_repeating', $this->repeating_groups );
	}

	/**
	 * Build nested structure from flat product data.
	 *
	 * Extracts grouped attributes from flat data, builds nested arrays
	 * for the provider, and leaves non-grouped attributes untouched.
	 *
	 * This method operates on INTERNAL attribute names (pre-mapping).
	 * Group wrappers and sub-elements use merchant-specific mapped names.
	 * Non-grouped attributes retain their internal names for subsequent
	 * mapping by AttributeNameMapper.
	 *
	 * @since 8.0.0
	 *
	 * @param array  $product_data    Flat product data (internal attribute names).
	 * @param string $provider        Channel provider slug (e.g., 'google').
	 * @param string $default_country Feed country (ISO 3166-1), for a legacy
	 *                                `free_shipping_threshold` value without one (CBT-842).
	 *
	 * @return array Product data with grouped attributes as nested arrays.
	 */
	public function build( array $product_data, string $provider, string $default_country = '' ): array {
		$product_data = $this->split_free_shipping_threshold( $product_data, $provider, $default_country );

		$nested     = isset( $this->nested_groups[ $provider ] ) ? $this->nested_groups[ $provider ] : array();
		$repeating  = isset( $this->repeating_groups[ $provider ] ) ? $this->repeating_groups[ $provider ] : array();
		$aggregates = isset( $this->aggregate_groups[ $provider ] ) ? $this->aggregate_groups[ $provider ] : array();

		if ( empty( $nested ) && empty( $repeating ) && empty( $aggregates ) ) {
			return $product_data;
		}

		// V5 parity: the handling/transit/location shipping sub-attrs are
		// stripped from the top level and nested into every aggregate
		// shipping block instead (GoogleStructure removes them from
		// mattributes; GoogleShipping::get_xml() re-emits them inside
		// each <g:shipping>). Without a shipping block, transit/location
		// don't render (V5 parity — Google has no standalone form) while
		// handling time renders top-level (CBT-636, see below).
		// Only for g:-namespaced channels — bing's raw unprefixed blocks
		// can't host the g:-named extras, so those render flat (V5
		// BingStructure parity).
		$shipping_extras    = array();
		$standalone_extras  = array();
		$shipping_block_set = false;
		if ( isset( $aggregates['shipping'] ) && 0 === strpos( $aggregates['shipping']['wrapper'], 'g:' ) ) {
			foreach ( $product_data as $attr => $value ) {
				$base = ProductRepository::strip_dup_suffix( (string) $attr );
				if ( isset( self::SHIPPING_NESTED_EXTRAS[ $base ] ) ) {
					if ( '' !== $value && null !== $value ) {
						$shipping_extras[ self::SHIPPING_NESTED_EXTRAS[ $base ] ] = $value;
						if ( in_array( $base, self::SHIPPING_STANDALONE_EXTRAS, true ) ) {
							$standalone_extras[ $base ] = $value;
						}
					}
					unset( $product_data[ $attr ] );
				}
			}
		}

		// Build reverse lookup: internal_attr → [ wrapper_name, sub_element_name ].
		$attr_to_group = array();
		foreach ( $nested as $wrapper => $members ) {
			foreach ( $members as $internal_attr => $sub_element ) {
				$attr_to_group[ $internal_attr ] = array(
					'type'    => 'nested',
					'wrapper' => $wrapper,
					'sub'     => $sub_element,
				);
			}
		}

		// Build reverse lookup for repeating: internal_attr → element_name.
		$attr_to_repeating = array();
		foreach ( $repeating as $element_name => $internal_attrs ) {
			foreach ( $internal_attrs as $internal_attr ) {
				$attr_to_repeating[ $internal_attr ] = $element_name;
			}
		}

		$result        = array();
		$group_buckets = array(); // wrapper => [ sub => value, ... ] in-flight bucket.

		// Pre-compute full member count for each group. Used to detect
		// when a bucket has collected every possible sub-element and can
		// be flushed eagerly.
		$group_full_sizes = array();
		foreach ( $nested as $wrapper => $members ) {
			$group_full_sizes[ $wrapper ] = count( $members );
		}

		// Count how many members of each group are actually present in
		// product data. Only counts distinct sub-elements (not repeat
		// instances), so a single partial group still knows when it's
		// "complete" enough to flush. Suffixed keys (##N) are stripped
		// before lookup so second/third instances are also counted.
		$present_counts = array();
		foreach ( $nested as $wrapper => $members ) {
			$seen_subs = array();
			foreach ( $product_data as $attr => $_v ) {
				$base = ProductRepository::strip_dup_suffix( (string) $attr );
				if ( isset( $members[ $base ] ) ) {
					$seen_subs[ $members[ $base ] ] = true;
				}
			}
			$present_counts[ $wrapper ] = count( $seen_subs );
		}

		$strict    = isset( $this->strict_groups[ $provider ] ) ? $this->strict_groups[ $provider ] : array();
		$list_subs = isset( $this->indexed_groups[ $provider ] ) ? $this->indexed_groups[ $provider ] : array();

		$flush_bucket = static function ( $wrapper ) use ( &$group_buckets, &$result, $strict, $list_subs ) {
			if ( empty( $group_buckets[ $wrapper ] ) ) {
				return;
			}

			$block                     = $group_buckets[ $wrapper ];
			$group_buckets[ $wrapper ] = array();

			// Strict groups (CBT-843): drop empty parts, and the whole block
			// when a required part is missing.
			if ( isset( $strict[ $wrapper ] ) ) {
				$block = array_filter( $block, array( self::class, 'has_value' ) );
				foreach ( $strict[ $wrapper ] as $required ) {
					if ( ! isset( $block[ $required ] ) ) {
						return;
					}
				}
			}

			// List parts (Meta disclosure jurisdictions): one child element
			// per value (CBT-841). Numeric entries render without a wrapper.
			foreach ( $list_subs[ $wrapper ] ?? array() as $sub ) {
				if ( ! array_key_exists( $sub, $block ) ) {
					continue;
				}
				$parts = self::list_parts( $block[ $sub ] );
				unset( $block[ $sub ] );
				foreach ( $parts as $part ) {
					$block[] = array( $sub => $part );
				}
			}

			$result[] = array( $wrapper => $block );
		};

		foreach ( $product_data as $attr => $value ) {
			// Strip the ##N duplicate-position suffix so lookups keyed
			// by the base merchant attribute name still work for the
			// second, third, … occurrences of the same triplet.
			$base_attr = ProductRepository::strip_dup_suffix( (string) $attr );

			// Check if attribute belongs to a nested group.
			if ( isset( $attr_to_group[ $base_attr ] ) ) {
				$info    = $attr_to_group[ $base_attr ];
				$wrapper = $info['wrapper'];
				$sub     = $info['sub'];

				// If this sub-element slot is already filled, that means
				// we've reached a fresh instance of the group (e.g., a
				// second `section_name`). Flush the in-flight bucket
				// first so both instances are preserved.
				if ( isset( $group_buckets[ $wrapper ][ $sub ] ) ) {
					$flush_bucket( $wrapper );
				}

				if ( ! isset( $group_buckets[ $wrapper ] ) ) {
					$group_buckets[ $wrapper ] = array();
				}

				$group_buckets[ $wrapper ][ $sub ] = $value;

				// When every distinct sub-element that's actually mapped
				// for this group has been collected, flush the group at
				// this position in the output stream. Preserves ordering
				// relative to surrounding non-grouped attributes.
				if ( count( $group_buckets[ $wrapper ] ) >= $present_counts[ $wrapper ] ) {
					$flush_bucket( $wrapper );
				}

				continue;
			}

			// Check if attribute belongs to a repeating group.
			if ( isset( $attr_to_repeating[ $base_attr ] ) ) {
				$element_name = $attr_to_repeating[ $base_attr ];

				// Skip empty values for repeating elements.
				if ( '' !== $value && null !== $value ) {
					$result[] = array( $element_name => $value );
				}

				continue;
			}

			// Aggregate attribute (`shipping`, `tax`) — the resolver
			// returned a LIST of entry arrays built from live WC data.
			// Expand each entry into one nested wrapper block, exactly
			// like a flushed member group. V5: GoogleShipping::get_xml().
			if ( isset( $aggregates[ $base_attr ] ) && is_array( $value ) ) {
				$wrapper = $aggregates[ $base_attr ]['wrapper'];
				$subs    = $aggregates[ $base_attr ]['subs'];

				if ( empty( $value ) && in_array( $base_attr, self::LIST_GROUPS, true ) ) {
					// No related products: no tag at all (CBT-908).
					continue;
				}

				if ( empty( $value ) ) {
					// No zones/rates survived filtering — keep the tag
					// present-but-empty (customers read a missing tag as
					// a bug; V5's placeholder rendered empty here too).
					$result[ $attr ] = '';
					continue;
				}

				foreach ( $value as $entry ) {
					if ( ! is_array( $entry ) ) {
						continue;
					}

					$block = array();
					foreach ( $subs as $entry_key => $sub_element ) {
						// V5 omits empty region/service sub-tags inside
						// shipping blocks — keep that behaviour.
						if ( isset( $entry[ $entry_key ] ) && '' !== (string) $entry[ $entry_key ] ) {
							$block[ $sub_element ] = $entry[ $entry_key ];
						}
					}

					// Handling/transit/location extras nest into EVERY
					// shipping block (V5 GoogleShipping.php:116). The
					// extras carry g:-prefixed names — only valid inside
					// g:-namespaced wrappers (google/facebook/pinterest),
					// never bing's raw unprefixed blocks.
					if ( 'shipping' === $base_attr && ! empty( $shipping_extras ) && 0 === strpos( $wrapper, 'g:' ) ) {
						$block              = array_merge( $block, $shipping_extras );
						$shipping_block_set = true;
					}

					if ( ! empty( $block ) ) {
						$result[] = array( $wrapper => $block );
					}
				}

				continue;
			}

			// Non-grouped attribute — pass through with the ORIGINAL key
			// (including any ##N suffix). AttributeNameMapper strips the
			// suffix defensively when it maps to merchant-specific names.
			$result[ $attr ] = $value;
		}

		// Flush any partially collected groups (incomplete sets still
		// get rendered as a wrapper containing whichever subs were set).
		foreach ( array_keys( $group_buckets ) as $wrapper ) {
			$flush_bucket( $wrapper );
		}

		// No shipping block took the extras (Shipping not mapped, mapped to
		// a plain value, or no zone survived): handling time is still a valid
		// standalone Google attribute — keep it instead of dropping it.
		// Transit time / location ids have no standalone form and stay out.
		if ( ! $shipping_block_set ) {
			foreach ( $standalone_extras as $attr => $value ) {
				$result[ $attr ] = $value;
			}
		}

		return $result;
	}

	/**
	 * Check if a provider has any grouped attribute definitions.
	 *
	 * @since 8.0.0
	 *
	 * @param string $provider Channel provider slug.
	 *
	 * @return bool True if provider has grouped attributes.
	 */
	public function has_groups( string $provider ): bool {
		return ! empty( $this->nested_groups[ $provider ] ) || ! empty( $this->repeating_groups[ $provider ] );
	}

	/**
	 * Collapse grouped members in a merchant-attribute list for
	 * DELIMITED formats (CSV/TSV/TXT) headers.
	 *
	 * Google's delimited spec puts each nested group in ONE column
	 * (e.g. `tax(country:region:rate:tax_ship)`), so the
	 * per-member entries (tax_country, tax_region, ...) collapse into a
	 * single group-name entry at the position of the FIRST member.
	 * Repeated instances (product_detail triplets mapped twice) still
	 * collapse to one column — instances are comma-joined in the value.
	 *
	 * Repeating groups (images_N, product_highlight_N) are untouched:
	 * they map to legitimately repeated columns. V5 ref:
	 * GoogleStructure::get_csv_structure().
	 *
	 * @since 8.0.0
	 *
	 * @param string[] $mattributes Merchant attribute list (feed config order).
	 * @param string   $provider    Channel provider slug.
	 *
	 * @return string[] Collapsed attribute list.
	 */
	public function collapse_delimited_headers( array $mattributes, string $provider ): array {
		$mattributes = $this->index_delimited_headers( $mattributes, $provider );

		$member_to_group  = $this->delimited_member_lookup( $provider );
		$member_to_joined = $this->joined_member_lookup( $provider );

		if ( empty( $member_to_group ) && empty( $member_to_joined ) ) {
			return $mattributes;
		}

		$named   = $this->named_group_parts( $mattributes, $provider );
		$headers = array();
		foreach ( $named as $group => $members ) {
			$headers[ $group ] = $group . '(' . implode( ':', array_values( $members ) ) . ')';
		}

		$collapsed = array();
		$emitted   = array();

		foreach ( $mattributes as $attribute ) {
			$base = ProductRepository::strip_dup_suffix( (string) $attribute );

			$group = $member_to_group[ $base ] ?? $member_to_joined[ $base ] ?? $this->list_group_of( $base, $provider );

			if ( null === $group ) {
				$collapsed[] = $attribute;
				continue;
			}

			if ( ! isset( $emitted[ $group ] ) ) {
				$emitted[ $group ] = true;
				$collapsed[]       = $headers[ $group ] ?? $group;
			}
		}

		return $collapsed;
	}

	/**
	 * Name indexed-group member columns `{wrapper}[N].{sub}` (CBT-841).
	 *
	 * A member that repeats a part already seen starts the next instance,
	 * the same pairing the XML builder uses, so the columns line up with
	 * the positional row values.
	 *
	 * @since 8.0.55
	 *
	 * @param array  $mattributes Mapped merchant attribute names.
	 * @param string $provider    Channel provider slug.
	 * @return array
	 */
	private function index_delimited_headers( array $mattributes, string $provider ): array {
		if ( empty( $this->indexed_groups[ $provider ] ) ) {
			return $mattributes;
		}

		$member_of = array();
		foreach ( array_keys( $this->indexed_groups[ $provider ] ) as $wrapper ) {
			foreach ( $this->nested_groups[ $provider ][ $wrapper ] ?? array() as $member => $sub ) {
				$member_of[ $member ] = array( $wrapper, $sub );
			}
		}

		$index = array();
		$seen  = array();
		foreach ( $mattributes as $i => $attribute ) {
			$base = ProductRepository::strip_dup_suffix( (string) $attribute );
			if ( ! isset( $member_of[ $base ] ) ) {
				continue;
			}

			list( $wrapper, $sub ) = $member_of[ $base ];
			if ( ! isset( $index[ $wrapper ] ) ) {
				$index[ $wrapper ] = 0;
				$seen[ $wrapper ]  = array();
			} elseif ( isset( $seen[ $wrapper ][ $sub ] ) ) {
				++$index[ $wrapper ];
				$seen[ $wrapper ] = array();
			}
			$seen[ $wrapper ][ $sub ] = true;

			$mattributes[ $i ] = $wrapper . '[' . $index[ $wrapper ] . '].' . $sub;
		}

		return $mattributes;
	}

	/**
	 * Indexed-group list subs as member attr → true, for one provider.
	 *
	 * @since 8.0.55
	 *
	 * @param string $provider Channel provider slug.
	 * @return array<string,array{0:string,1:string}> member attr → [ wrapper, sub ].
	 */
	private function indexed_list_members( string $provider ): array {
		$list = array();
		foreach ( $this->indexed_groups[ $provider ] ?? array() as $wrapper => $subs ) {
			foreach ( $this->nested_groups[ $provider ][ $wrapper ] ?? array() as $member => $sub ) {
				if ( in_array( $sub, $subs, true ) ) {
					$list[ $member ] = array( $wrapper, $sub );
				}
			}
		}
		return $list;
	}

	/**
	 * Split a list value: a JSON array, a PHP list or comma-separated text.
	 *
	 * @since 8.0.55
	 *
	 * @param mixed $value Raw value.
	 * @return string[] Non-empty trimmed parts.
	 */
	private static function list_parts( $value ): array {
		if ( is_string( $value ) ) {
			$decoded = json_decode( trim( $value ), true );
			$value   = is_array( $decoded ) ? $decoded : explode( ',', $value );
		}

		$parts = array();
		foreach ( (array) $value as $part ) {
			if ( is_scalar( $part ) && '' !== trim( (string) $part ) ) {
				$parts[] = trim( (string) $part );
			}
		}
		return $parts;
	}

	/**
	 * Member attr → joined-list column name for a provider.
	 *
	 * @since 8.0.0
	 *
	 * @param string $provider Channel provider slug.
	 * @return array<string,string>
	 */
	private function joined_member_lookup( string $provider ): array {
		if ( empty( $this->delimited_joined_groups[ $provider ] ) ) {
			return array();
		}

		$lookup = array();
		foreach ( $this->delimited_joined_groups[ $provider ] as $column => $members ) {
			foreach ( $members as $member ) {
				$lookup[ $member ] = $column;
			}
		}

		return $lookup;
	}

	/**
	 * Collapse grouped members in product data for DELIMITED formats.
	 *
	 * Each nested-group instance becomes a colon-joined string of its
	 * member values in the group's DEFINITION order, with missing
	 * members padded as empty positions (Google's delimited sub-attribute
	 * format is positional). Trailing empty positions are trimmed —
	 * everything before them is already unambiguous. Multiple instances
	 * are comma-joined into the single group column:
	 *
	 *   tax_country=US, tax_region=CA, tax_rate=8.25, tax_ship=y
	 *     → tax = "US:CA:8.25:y"
	 *   shipping_country=US, shipping_price=6.95 USD (partial group)
	 *     → shipping = "US:::6.95 USD"   (region/service padded)
	 *   two product_detail triplets
	 *     → product_detail = "General:Material:Cotton,Fit:Style:Slim"
	 *
	 * NOTE: the positional padding intentionally diverges from V5
	 * (which imploded insertion order without padding) — product
	 * decision (2026-07): partial groups must stay colon-aligned so
	 * Google reads each value in its spec-defined position.
	 *
	 * Column order stays aligned with collapse_delimited_headers()
	 * because the group value lands at the FIRST member's position.
	 *
	 * @since 8.0.0
	 *
	 * @param array  $product_data    Flat product data (internal names, ##N suffixed dups).
	 * @param string $provider        Channel provider slug.
	 * @param string $default_country Feed country (ISO 3166-1), for a legacy
	 *                                `free_shipping_threshold` value without one (CBT-842).
	 * @param bool   $mark_cells      Wrap a Google-style provider's non-empty group cells
	 *                                in DelimitedGroupValue, so CSVTemplate/TXTTemplate
	 *                                write them without outer quotes (CBT-905).
	 *
	 * @return array Product data with grouped attrs collapsed to single keys.
	 */
	public function build_delimited( array $product_data, string $provider, string $default_country = '', bool $mark_cells = false ): array {
		$product_data = $this->split_free_shipping_threshold( $product_data, $provider, $default_country );

		$member_to_group  = $this->delimited_member_lookup( $provider );
		$member_to_joined = $this->joined_member_lookup( $provider );

		// Indexed-group list parts (Meta disclosure jurisdictions): a JSON
		// array cell, empty when there are none (CBT-841).
		foreach ( $this->indexed_list_members( $provider ) as $member => $_where ) {
			foreach ( $product_data as $attr => $value ) {
				if ( ProductRepository::strip_dup_suffix( (string) $attr ) === $member ) {
					$parts                 = self::list_parts( $value );
					$product_data[ $attr ] = empty( $parts ) ? '' : (string) wp_json_encode( $parts );
				}
			}
		}

		if ( empty( $member_to_group ) && empty( $member_to_joined ) ) {
			return $product_data;
		}

		$group_members = $this->delimited_group_members( $provider );
		$json_groups   = isset( $this->delimited_json_groups[ $provider ] )
			? $this->delimited_json_groups[ $provider ]
			: array();

		$named       = $this->named_group_parts( array_keys( $product_data ), $provider );
		$required    = $this->required_group_members( $provider );
		$quote_parts = self::quotes_parts( $provider );

		$result         = array();
		$buckets        = array(); // group => [ member_base => value ] in-flight instance.
		$instances      = array(); // group => [ 'a:b:c', ... ] flushed instances.
		$joined_values  = array(); // joined column => [ url, url, ... ].
		$list_instances = array(); // group => [ 'a:b:c', ... ] from a list value (CBT-908).

		$flush = function ( $group ) use ( &$buckets, &$instances, $group_members, $json_groups, $provider, $named, $required, $quote_parts ) {
			if ( empty( $buckets[ $group ] ) ) {
				return;
			}

			// Strict groups (CBT-843): an instance missing a required part
			// is left out.
			foreach ( $required[ $group ] ?? array() as $member ) {
				if ( ! isset( $buckets[ $group ][ $member ] ) || ! self::has_value( $buckets[ $group ][ $member ] ) ) {
					$buckets[ $group ] = array();
					return;
				}
			}

			// Named-header groups (CBT-843): one position per mapped part,
			// in the header's order; empty parts stay empty positions.
			if ( isset( $named[ $group ] ) ) {
				$ordered = array();
				foreach ( array_keys( $named[ $group ] ) as $member ) {
					$ordered[] = isset( $buckets[ $group ][ $member ] ) ? $buckets[ $group ][ $member ] : '';
				}
				if ( $quote_parts ) {
					$ordered = self::quote_parts( $ordered );
				}
				$instances[ $group ][] = implode( ':', $ordered );
				$buckets[ $group ]     = array();
				return;
			}

			// JSON-format groups (Meta unit_price): render the instance
			// as an object keyed by the sub-element names.
			if ( in_array( $group, $json_groups, true ) ) {
				$object = array();
				foreach ( $this->nested_groups[ $provider ] as $wrapper => $members ) {
					if ( preg_replace( '/^g:/', '', (string) $wrapper ) !== $group ) {
						continue;
					}
					foreach ( $members as $member => $sub_name ) {
						if ( isset( $buckets[ $group ][ $member ] ) && '' !== $buckets[ $group ][ $member ] ) {
							$object[ $sub_name ] = $buckets[ $group ][ $member ];
						}
					}
				}

				$instances[ $group ][] = (string) wp_json_encode( $object );
				$buckets[ $group ]     = array();
				return;
			}

			// Render in DEFINITION order with empty padding for missing
			// members, then trim trailing empty positions.
			$ordered = array();
			foreach ( $group_members[ $group ] as $member ) {
				$ordered[] = isset( $buckets[ $group ][ $member ] ) ? $buckets[ $group ][ $member ] : '';
			}
			while ( ! empty( $ordered ) && '' === end( $ordered ) ) {
				array_pop( $ordered );
			}
			if ( $quote_parts ) {
				$ordered = self::quote_parts( $ordered );
			}

			$instances[ $group ][] = implode( ':', $ordered );
			$buckets[ $group ]     = array();
		};

		foreach ( $product_data as $attr => $value ) {
			$base = ProductRepository::strip_dup_suffix( (string) $attr );

			// Joined-list column member (Meta additional_image_link):
			// every value lands in ONE comma-joined column.
			if ( isset( $member_to_joined[ $base ] ) ) {
				$column = $member_to_joined[ $base ];

				foreach ( (array) $value as $item ) {
					if ( '' !== (string) $item ) {
						$joined_values[ $column ][] = (string) $item;
					}
				}

				// Reserve the column at the first member's position.
				if ( ! array_key_exists( $column, $result ) ) {
					$result[ $column ] = '';
				}
				continue;
			}

			// A list value for a nested group (related_product ← Upsells /
			// Cross-sells): one instance per entry, in the group's column,
			// after the manual instances (CBT-908).
			$list_group = is_array( $value ) ? $this->list_group_of( $base, $provider ) : null;
			if ( null !== $list_group ) {
				foreach ( $value as $entry ) {
					$instance = $this->list_entry_instance( $entry, $base, $provider, $quote_parts );
					if ( '' !== $instance ) {
						$list_instances[ $list_group ][] = $instance;
					}
				}
				if ( ! array_key_exists( $list_group, $result ) ) {
					$result[ $list_group ] = '';
				}
				continue;
			}

			if ( ! isset( $member_to_group[ $base ] ) ) {
				$result[ $attr ] = $value;
				continue;
			}

			$group = $member_to_group[ $base ];

			// Repeated member = a fresh instance of the group.
			if ( isset( $buckets[ $group ][ $base ] ) ) {
				$flush( $group );
			}

			$buckets[ $group ][ $base ] = (string) $value;

			// Reserve the column at the first member's position.
			if ( ! array_key_exists( $group, $result ) ) {
				$result[ $group ] = '';
			}
		}

		foreach ( array_keys( $buckets ) as $group ) {
			$flush( $group );
		}

		foreach ( $list_instances as $group => $rows ) {
			$instances[ $group ] = array_merge( $instances[ $group ] ?? array(), $rows );
		}

		foreach ( $instances as $group => $rows ) {
			$result[ $group ] = implode( ',', $rows );
		}

		foreach ( $joined_values as $column => $values ) {
			$result[ $column ] = implode( ',', $values );
		}

		// Google wants only the parts quoted, never the whole cell (Merchant
		// Center Help 14998273, CBT-905): mark the group cells this row has,
		// nested and aggregate (`shipping`/`tax` from the resolvers).
		if ( $mark_cells && $quote_parts ) {
			$cells = array_keys( $instances );
			foreach ( array_keys( $this->aggregate_groups[ $provider ] ?? array() ) as $aggregate ) {
				$cells[] = $aggregate;
			}
			foreach ( $cells as $group ) {
				if ( isset( $result[ $group ] ) && is_string( $result[ $group ] ) && '' !== $result[ $group ] && ! in_array( $group, $json_groups, true ) ) {
					$result[ $group ] = new DelimitedGroupValue( $result[ $group ] );
				}
			}
		}

		return $result;
	}

	/**
	 * The nested group a list attribute shares its column with (CBT-908).
	 *
	 * @since 8.0.50
	 *
	 * @param string $base     Attribute name without its ##N suffix.
	 * @param string $provider Channel provider slug.
	 *
	 * @return string|null Group (column) name, or null.
	 */
	private function list_group_of( string $base, string $provider ): ?string {
		if ( ! in_array( $base, self::LIST_GROUPS, true ) || ! isset( $this->aggregate_groups[ $provider ][ $base ] ) ) {
			return null;
		}

		return $base;
	}

	/**
	 * One list entry as a colon-joined group instance (CBT-908).
	 *
	 * Parts follow the aggregate's sub order; trailing empty parts are
	 * trimmed like a manual instance.
	 *
	 * @since 8.0.50
	 *
	 * @param mixed  $entry       Entry array.
	 * @param string $base        List attribute name.
	 * @param string $provider    Channel provider slug.
	 * @param bool   $quote_parts Whether to quote parts (Google rule).
	 *
	 * @return string '' when the entry holds nothing.
	 */
	private function list_entry_instance( $entry, string $base, string $provider, bool $quote_parts ): string {
		if ( ! is_array( $entry ) ) {
			return '';
		}

		$ordered = array();
		foreach ( array_keys( $this->aggregate_groups[ $provider ][ $base ]['subs'] ) as $key ) {
			$ordered[] = isset( $entry[ $key ] ) && is_scalar( $entry[ $key ] ) ? (string) $entry[ $key ] : '';
		}
		while ( ! empty( $ordered ) && '' === end( $ordered ) ) {
			array_pop( $ordered );
		}
		if ( empty( $ordered ) ) {
			return '';
		}
		if ( $quote_parts ) {
			$ordered = self::quote_parts( $ordered );
		}

		return implode( ':', $ordered );
	}

	/**
	 * Whether a provider's delimited group parts follow Google's quoting rule.
	 *
	 * @since 8.0.50
	 *
	 * @param string $provider Channel provider slug.
	 *
	 * @return bool
	 */
	public static function quotes_parts( string $provider ): bool {
		return in_array( $provider, self::QUOTED_PART_PROVIDERS, true );
	}

	/**
	 * Quote each part of a colon-joined group instance when the provider asks for it.
	 *
	 * Used by the resolvers that build an aggregate group string themselves
	 * (zone `shipping`, `tax`), so a WooCommerce method title such as
	 * "Express: 2-day, tracked" stays one part (CBT-905).
	 *
	 * @since 8.0.50
	 *
	 * @param string[] $parts    Ordered parts of one instance.
	 * @param string   $provider Channel provider slug.
	 *
	 * @return string Colon-joined instance.
	 */
	public static function join_parts( array $parts, string $provider ): string {
		$parts = array_map( 'strval', $parts );
		if ( self::quotes_parts( $provider ) ) {
			$parts = self::quote_parts( $parts );
		}

		return implode( ':', $parts );
	}

	/**
	 * Quote every part of one instance that needs it (per-row hot path).
	 *
	 * @since 8.0.50
	 *
	 * @param array $parts Ordered parts.
	 *
	 * @return array
	 */
	private static function quote_parts( array $parts ): array {
		foreach ( $parts as $i => $part ) {
			$part = (string) $part;
			if ( '' !== $part && false !== strpbrk( $part, ":,\"\t\r\n" ) ) {
				$parts[ $i ] = '"' . str_replace( '"', '""', $part ) . '"';
			}
		}

		return $parts;
	}

	/**
	 * Quote one group part for a text feed when it needs it.
	 *
	 * Google reads ":" between parts and "," between instances, so a part
	 * holding either (or a double quote, tab or line break) is wrapped in
	 * double quotes with inner quotes doubled — never backslash-escaped
	 * (Merchant Center Help 14998273, CBT-905). An empty part stays empty.
	 *
	 * @since 8.0.50
	 *
	 * @param string $value Part value.
	 *
	 * @return string
	 */
	public static function quote_sub_value( string $value ): string {
		if ( '' === $value || false === strpbrk( $value, ":,\"\t\r\n" ) ) {
			return $value;
		}

		return '"' . str_replace( '"', '""', $value ) . '"';
	}

	/**
	 * Mapped parts of each named-header group, in definition order.
	 *
	 * @since 8.0.50
	 *
	 * @param string[] $attributes Mapped attribute names (##N suffixes allowed).
	 * @param string   $provider   Channel provider slug.
	 *
	 * @return array<string,array<string,string>> group => [ member_attr => part name ].
	 */
	private function named_group_parts( array $attributes, string $provider ): array {
		if ( empty( $this->delimited_named_groups[ $provider ] ) || empty( $this->nested_groups[ $provider ] ) ) {
			return array();
		}

		$mapped = array();
		foreach ( $attributes as $attribute ) {
			$mapped[ ProductRepository::strip_dup_suffix( (string) $attribute ) ] = true;
		}

		$parts = array();
		foreach ( $this->nested_groups[ $provider ] as $wrapper => $members ) {
			$group = preg_replace( '/^g:/', '', (string) $wrapper );
			if ( ! in_array( $group, $this->delimited_named_groups[ $provider ], true ) ) {
				continue;
			}
			foreach ( $members as $member => $sub_element ) {
				if ( isset( $mapped[ $member ] ) ) {
					$parts[ $group ][ $member ] = preg_replace( '/^g:/', '', (string) $sub_element );
				}
			}
		}

		return $parts;
	}

	/**
	 * Required member attributes of each strict group, keyed by group name.
	 *
	 * @since 8.0.50
	 *
	 * @param string $provider Channel provider slug.
	 *
	 * @return array<string,string[]> group => [ member_attr, ... ].
	 */
	private function required_group_members( string $provider ): array {
		if ( empty( $this->strict_groups[ $provider ] ) ) {
			return array();
		}

		$required = array();
		foreach ( $this->strict_groups[ $provider ] as $wrapper => $subs ) {
			$members = isset( $this->nested_groups[ $provider ][ $wrapper ] ) ? $this->nested_groups[ $provider ][ $wrapper ] : array();
			$group   = preg_replace( '/^g:/', '', (string) $wrapper );
			foreach ( $members as $member => $sub_element ) {
				if ( in_array( $sub_element, $subs, true ) ) {
					$required[ $group ][] = $member;
				}
			}
		}

		return $required;
	}

	/**
	 * Whether a group part carries a value (not null, not blank).
	 *
	 * @since 8.0.50
	 *
	 * @param mixed $value Part value.
	 *
	 * @return bool
	 */
	private static function has_value( $value ): bool {
		if ( is_array( $value ) ) {
			return ! empty( $value );
		}

		return null !== $value && '' !== trim( (string) $value );
	}

	/**
	 * Build the member → group-name lookup for delimited collapsing.
	 *
	 * Group names derive from the nested wrapper with the `g:` XML
	 * prefix stripped (g:tax → tax, g:product_detail → product_detail),
	 * matching the keys the CSV name map / V5 CSV structure use.
	 *
	 * @since 8.0.0
	 *
	 * @param string $provider Channel provider slug.
	 *
	 * @return array<string,string> internal member attr → group name.
	 */
	private function delimited_member_lookup( string $provider ): array {
		if ( empty( $this->nested_groups[ $provider ] ) ) {
			return array();
		}

		$lookup = array();
		foreach ( $this->nested_groups[ $provider ] as $wrapper => $members ) {
			if ( isset( $this->indexed_groups[ $provider ][ $wrapper ] ) ) {
				continue;
			}
			$group = preg_replace( '/^g:/', '', (string) $wrapper );
			foreach ( array_keys( $members ) as $member ) {
				$lookup[ $member ] = $group;
			}
		}

		return $lookup;
	}

	/**
	 * Ordered member lists per group for delimited positional rendering.
	 *
	 * @since 8.0.0
	 *
	 * @param string $provider Channel provider slug.
	 *
	 * @return array<string,string[]> group name → member attrs in definition order.
	 */
	private function delimited_group_members( string $provider ): array {
		if ( empty( $this->nested_groups[ $provider ] ) ) {
			return array();
		}

		$groups = array();
		foreach ( $this->nested_groups[ $provider ] as $wrapper => $members ) {
			if ( isset( $this->indexed_groups[ $provider ][ $wrapper ] ) ) {
				continue;
			}
			$group            = preg_replace( '/^g:/', '', (string) $wrapper );
			$groups[ $group ] = array_keys( $members );
		}

		return $groups;
	}

	/**
	 * Split a legacy single `free_shipping_threshold` value into the
	 * country + price_threshold members Google requires (CBT-842).
	 *
	 * The value is `CC:amount CUR`, several comma-separated
	 * (`US:100 USD,CA:150 CAD` — a comma inside an amount such as
	 * `1,000 USD` is not a separator); a value without a country gets the
	 * feed country. The member pair(s) take the legacy key's position, so the
	 * delimited column and the XML block stay where the row was mapped; an
	 * empty value becomes an empty pair. A no-op for providers without the
	 * group and when no legacy key is present (one isset per product).
	 *
	 * @since 8.0.40
	 *
	 * @param array  $product_data    Flat product data.
	 * @param string $provider        Channel provider slug.
	 * @param string $default_country Feed country.
	 *
	 * @return array
	 */
	private function split_free_shipping_threshold( array $product_data, string $provider, string $default_country ): array {
		if ( ! isset( $this->nested_groups[ $provider ]['g:free_shipping_threshold'] ) || ! array_key_exists( 'free_shipping_threshold', $product_data ) ) {
			return $product_data;
		}

		$value = $product_data['free_shipping_threshold'];
		$pairs = array();
		if ( is_scalar( $value ) ) {
			$entries = preg_split( '/,(?=\s*[A-Za-z]{2}\s*:)/', (string) $value );
			foreach ( false === $entries ? array() : $entries as $entry ) {
				$entry = trim( $entry );
				if ( '' === $entry ) {
					continue;
				}
				if ( preg_match( '/^([A-Za-z]{2})\s*:\s*(.*)$/s', $entry, $m ) ) {
					$country = strtoupper( $m[1] );
					$price   = trim( $m[2] );
				} else {
					$country = strtoupper( trim( $default_country ) );
					$price   = $entry;
				}
				if ( '' === $price ) {
					continue;
				}
				$pairs[] = array( $country, $price );
			}
		}

		// Number the pairs after member rows mapped as well, so neither
		// overwrites the other (keys follow ProductRepository's ##N scheme).
		$mapped = array(
			'free_shipping_threshold_country' => 0,
			'free_shipping_threshold_price'   => 0,
		);
		foreach ( array_keys( $product_data ) as $key ) {
			$base = ProductRepository::strip_dup_suffix( (string) $key );
			if ( isset( $mapped[ $base ] ) ) {
				++$mapped[ $base ];
			}
		}
		$taken = max( $mapped );

		$result = array();
		foreach ( $product_data as $key => $item ) {
			if ( 'free_shipping_threshold' !== $key ) {
				$result[ $key ] = $item;
				continue;
			}
			// An empty value keeps its (empty) block: CTX Feed renders empty
			// tags on purpose, as for every other mapped attribute.
			foreach ( empty( $pairs ) ? array( array( '', '' ) ) : $pairs as $i => $pair ) {
				$n      = $taken + $i;
				$suffix = 0 === $n ? '' : '##' . ( $n + 1 );

				$result[ 'free_shipping_threshold_country' . $suffix ] = $pair[0];
				$result[ 'free_shipping_threshold_price' . $suffix ]   = $pair[1];
			}
		}

		return $result;
	}

	/**
	 * Initialize Google Shopping grouped attribute definitions.
	 *
	 * Ported from V5 GoogleStructure::get_grouped_attributes().
	 *
	 * @since 8.0.0
	 *
	 * @return void
	 */
	private function init_google_groups(): void {
		// Aggregate groups: a single merchant attribute (e.g. `shipping`)
		// that resolves to a LIST of entry arrays built from live
		// WooCommerce data (ShippingResolver zones / TaxResolver rates).
		// Each entry expands into one nested wrapper block in XML —
		// V5 parity: GoogleShipping::get_xml() / Tax::get_xml().
		$this->aggregate_groups['google'] = array(
			'shipping' => array(
				'wrapper' => 'g:shipping',
				'subs'    => array(
					'country' => 'g:country',
					'region'  => 'g:region',
					'service' => 'g:service',
					'price'   => 'g:price',
				),
			),
			'tax'      => array(
				'wrapper' => 'g:tax',
				'subs'    => array(
					'country'  => 'g:country',
					'region'   => 'g:region',
					'rate'     => 'g:rate',
					'tax_ship' => 'g:tax_ship',
				),
			),
		);

		// Nested groups: wrapper → [ internal_attr → sub_element_name ].
		$this->nested_groups['google'] = array(
			'g:tax'                     => array(
				'tax_country' => 'g:country',
				'tax_region'  => 'g:region',
				'tax_rate'    => 'g:rate',
				'tax_ship'    => 'g:tax_ship',
			),
			'g:shipping'                => array(
				'shipping_country' => 'g:country',
				'shipping_region'  => 'g:region',
				'shipping_service' => 'g:service',
				'shipping_price'   => 'g:price',
			),
			'g:installment'             => array(
				'installment_months' => 'g:months',
				'installment_amount' => 'g:amount',
			),
			'g:subscription_cost'       => array(
				'subscription_period'        => 'g:period',
				'subscription_period_length' => 'g:period_length',
				'subscription_amount'        => 'g:amount',
			),
			'g:product_detail'          => array(
				'section_name'    => 'g:section_name',
				'attribute_name'  => 'g:attribute_name',
				'attribute_value' => 'g:attribute_value',
			),
			// EU energy-label / EPREL certification. Google requires this as
			// a nested block: <g:certification> holds authority, name and
			// code sub-attributes. Delimited feeds collapse it to a single
			// positional `certification` column ("EC:EPREL:123456").
			'g:certification'           => array(
				'certification_authority' => 'g:certification_authority',
				'certification_name'      => 'g:certification_name',
				'certification_code'      => 'g:certification_code',
			),
			// Loyalty program member pricing/benefits (2024+).
			'g:loyalty_program'         => array(
				'loyalty_program_label'          => 'g:program_label',
				'loyalty_tier_label'             => 'g:tier_label',
				'loyalty_program_price'          => 'g:price',
				'loyalty_cashback'               => 'g:cashback_for_future_use',
				'loyalty_program_points'         => 'g:loyalty_points',
				'loyalty_member_price_date'      => 'g:member_price_effective_date',
				'loyalty_program_shipping_label' => 'g:shipping_label',
			),
			// Free-shipping threshold (Merchant Center Help 14768922): BOTH
			// sub-attributes required, repeatable up to 25 times (one per
			// country) by mapping the member pair again. Delimited feeds:
			// `free_shipping_threshold(country:price_threshold)` = `US:100 USD`.
			// A legacy single `free_shipping_threshold` row ("US:100 USD") is
			// split into these members by split_free_shipping_threshold() (CBT-842).
			'g:free_shipping_threshold' => array(
				'free_shipping_threshold_country' => 'g:country',
				'free_shipping_threshold_price'   => 'g:price_threshold',
			),
			// Carrier-calculated shipping (Merchant Center Help 15449142,
			// CBT-843): repeatable, one block per mapped member set. Country
			// and origin_postal_code are required — see strict_groups. The
			// price part is `flat_price` (Google's examples; `price` in the
			// spec text). Delimited: named header with only the mapped parts.
			'g:carrier_shipping'        => array(
				'carrier_shipping_country'               => 'g:country',
				'carrier_shipping_region'                => 'g:region',
				'carrier_shipping_postal_code'           => 'g:postal_code',
				'carrier_shipping_origin_postal_code'    => 'g:origin_postal_code',
				'carrier_shipping_flat_price'            => 'g:flat_price',
				'carrier_shipping_carrier_price'         => 'g:carrier_price',
				'carrier_shipping_flat_adjustment'       => 'g:carrier_price_flat_adjustment',
				'carrier_shipping_percentage_adjustment' => 'g:carrier_price_percentage_adjustment',
				'carrier_shipping_min_handling_time'     => 'g:min_handling_time',
				'carrier_shipping_max_handling_time'     => 'g:max_handling_time',
				'carrier_shipping_min_transit_time'      => 'g:fixed_min_transit_time',
				'carrier_shipping_max_transit_time'      => 'g:fixed_max_transit_time',
				'carrier_shipping_carrier_transit_time'  => 'g:carrier_transit_time',
				'carrier_shipping_loyalty_program_label' => 'g:loyalty_program_label',
				'carrier_shipping_loyalty_tier_label'    => 'g:loyalty_tier_label',
			),
			// Product Q&A (up to 30 pairs; repeat the member group).
			'g:question_and_answer'     => array(
				'qa_question' => 'g:question',
				'qa_answer'   => 'g:answer',
			),
			// Related products (accessory/variant relationships).
			'g:related_product'         => array(
				'related_relationship_type' => 'g:relationship_type',
				'related_identifier_type'   => 'g:identifier_type',
				'related_identifier'        => 'g:identifier',
			),
			// Variant-identifying dimension name/value pairs.
			'g:variant_option'          => array(
				'variant_option_name'  => 'g:name',
				'variant_option_value' => 'g:value',
			),
		);

		// Repeating groups: element_name → [ internal_attr_1, internal_attr_2, ... ].
		$this->nested_groups['google_shopping_action'] = $this->nested_groups['google'];
		$this->nested_groups['google_local']           = $this->nested_groups['google'];
		$this->nested_groups['google_local_inventory'] = $this->nested_groups['google'];

		// carrier_shipping: required parts + named delimited header (CBT-843).
		foreach ( array( 'google', 'google_shopping_action', 'google_local', 'google_local_inventory' ) as $google_provider ) {
			$this->strict_groups[ $google_provider ]          = array( 'g:carrier_shipping' => array( 'g:country', 'g:origin_postal_code' ) );
			$this->delimited_named_groups[ $google_provider ] = array( 'carrier_shipping' );
		}

		$this->aggregate_groups['google_shopping_action'] = $this->aggregate_groups['google'];
		$this->aggregate_groups['google_local']           = $this->aggregate_groups['google'];
		$this->aggregate_groups['google_local_inventory'] = $this->aggregate_groups['google'];

		// Facebook catalogs consume the Google RSS format — aggregate
		// shipping/tax expand into the same g:-prefixed nested blocks
		// (V5 embeds GoogleShipping's XML string for facebook too).
		$this->aggregate_groups['facebook'] = $this->aggregate_groups['google'];

		// related_product ← Upsells / Cross-sells: a list of entries, one
		// <g:related_product> block each (CBT-908). Added after the Facebook
		// copy: Meta's catalog spec has no related_product. Pinterest and
		// Perplexity copy Google's nested groups (which hold the manual
		// related_* rows), so they get the list too.
		$related_product = array(
			'wrapper' => 'g:related_product',
			'subs'    => array(
				'relationship_type' => 'g:relationship_type',
				'identifier_type'   => 'g:identifier_type',
				'identifier'        => 'g:identifier',
			),
		);
		foreach ( array( 'google', 'google_shopping_action', 'google_local', 'google_local_inventory' ) as $google_provider ) {
			$this->aggregate_groups[ $google_provider ]['related_product'] = $related_product;
		}

		// Repeating elements (multiple elements with same tag name).
		$this->repeating_groups['google'] = array(
			'g:product_highlight'     => array(
				'product_highlight_1',
				'product_highlight_2',
				'product_highlight_3',
				'product_highlight_4',
				'product_highlight_5',
				'product_highlight_6',
				'product_highlight_7',
				'product_highlight_8',
				'product_highlight_9',
				'product_highlight_10',
			),
			'g:additional_image_link' => array(
				'images_1',
				'images_2',
				'images_3',
				'images_4',
				'images_5',
				'images_6',
				'images_7',
				'images_8',
				'images_9',
				'images_10',
			),
			// Repeatable video links (CBT-572): Google accepts up to 10
			// video_link values. Video Link 1–10 work like Additional Image
			// 1–10 — one element per non-empty numbered row; the base key keeps
			// rendering a single element.
			'g:video_link'            => array(
				'video_link_1',
				'video_link_2',
				'video_link_3',
				'video_link_4',
				'video_link_5',
				'video_link_6',
				'video_link_7',
				'video_link_8',
				'video_link_9',
				'video_link_10',
			),
			// Repeatable destination controls (CBT-666, owner 2026-09-25):
			// one element per non-empty numbered row, e.g. Shopping_ads and
			// Display_ads. The base key keeps rendering a single element.
			'g:excluded_destination'  => array(
				'excluded_destination_1',
				'excluded_destination_2',
				'excluded_destination_3',
				'excluded_destination_4',
				'excluded_destination_5',
				'excluded_destination_6',
				'excluded_destination_7',
				'excluded_destination_8',
			),
			'g:included_destination'  => array(
				'included_destination_1',
				'included_destination_2',
				'included_destination_3',
				'included_destination_4',
				'included_destination_5',
				'included_destination_6',
				'included_destination_7',
				'included_destination_8',
			),
		);

		$this->repeating_groups['google_shopping_action'] = $this->repeating_groups['google'];
		$this->repeating_groups['google_local']           = $this->repeating_groups['google'];
		$this->repeating_groups['google_local_inventory'] = $this->repeating_groups['google'];
	}

	/**
	 * Initialize Facebook/Meta grouped attribute definitions.
	 *
	 * Facebook XML feeds may use similar grouping for certain attributes.
	 *
	 * @since 8.0.0
	 *
	 * @return void
	 */
	private function init_facebook_groups(): void {
		// @implements F-03 — Facebook unit_price nested group.
		// @implements F-04 — Facebook additional_variant_attribute nested group.
		$this->nested_groups['facebook'] = array(
			'unit_price'                   => array(
				'unit_price_value'    => 'value',
				'unit_price_currency' => 'currency',
				'unit_price_unit'     => 'unit',
			),
			'additional_variant_attribute' => array(
				'additional_variant_label' => 'label',
				'additional_variant_value' => 'value',
			),
			// Facebook video: each mapped `video` row renders as its own
			// repeated <video><url>…</url></video> block. The single `video`
			// member becomes the <url> child inside a <video> wrapper; the ##N
			// duplicate-mapping mechanism turns several `video` rows into
			// several <video> elements. Structured formats only — stripped from
			// flat CSV/TSV/TXT rows + headers in FeedGenerator.
			'video'                        => array(
				'video' => 'url',
			),
			// Meta direct checkout (CBT-841): one <product_disclosures> block
			// per disclosure; map the parts again for the next one (##N).
			'product_disclosures'          => array(
				'product_disclosure_content'       => 'content',
				'product_disclosure_title'         => 'title',
				'product_disclosure_jurisdictions' => 'jurisdictions',
			),
		);

		// A disclosure without its content is rejected by Meta: leave it out.
		$this->strict_groups['facebook'] = array( 'product_disclosures' => array( 'content' ) );

		// CSV: product_disclosures[N].content / .title / .jurisdictions columns.
		$this->indexed_groups['facebook'] = array( 'product_disclosures' => array( 'jurisdictions' ) );

		// Meta CSV spec: ONE additional_image_link column, up to 20 URLs
		// comma-joined. images_N therefore collapse into a single
		// delimited column for facebook (unlike Google's repeated
		// same-named columns).
		$this->delimited_joined_groups['facebook'] = array(
			'additional_image_link' => array(
				'images',
				'images_1',
				'images_2',
				'images_3',
				'images_4',
				'images_5',
				'images_6',
				'images_7',
				'images_8',
				'images_9',
				'images_10',
			),
		);

		// Meta CSV spec: unit_price is a JSON object, not colon-positional.
		$this->delimited_json_groups['facebook'] = array( 'unit_price' );

		// Facebook uses similar repeating elements for additional images.
		// The element name IS g:-prefixed — Facebook catalogs consume the
		// Google RSS format (V5 facebook XML map: images_N →
		// g:additional_image_link).
		$this->repeating_groups['facebook'] = array(
			'g:additional_image_link' => array(
				'images_1',
				'images_2',
				'images_3',
				'images_4',
				'images_5',
				'images_6',
				'images_7',
				'images_8',
				'images_9',
				'images_10',
			),
		);
	}

	/**
	 * Initialize Skroutz grouped attribute definitions.
	 *
	 * Skroutz XML allows MULTIPLE <additional_imageurl> tags. The base
	 * additional_imageurl plus additional_imageurl_1..10 each render as a
	 * separate repeated <additional_imageurl> element (spec: multiple
	 * additional images allowed).
	 *
	 * @since 8.0.0
	 *
	 * @return void
	 */
	private function init_skroutz_groups(): void {
		$this->repeating_groups['skroutz'] = array(
			'additional_imageurl' => array(
				'additional_imageurl',
				'additional_imageurl_1',
				'additional_imageurl_2',
				'additional_imageurl_3',
				'additional_imageurl_4',
				'additional_imageurl_5',
				'additional_imageurl_6',
				'additional_imageurl_7',
				'additional_imageurl_8',
				'additional_imageurl_9',
				'additional_imageurl_10',
			),
		);
	}

	/**
	 * Initialize Pinterest grouped attribute definitions.
	 *
	 * @since 8.0.0
	 *
	 * @return void
	 */
	/**
	 * Initialize Bing / Microsoft Merchant Center definitions.
	 *
	 * Bing feeds are FLAT (V5 BingStructure renders XML and CSV
	 * identically, no nested member groups) and their XML uses the
	 * generic wrapper with RAW tag names — no xmlns:g declaration, so
	 * aggregate blocks must use UNPREFIXED sub-elements. Only the
	 * aggregate shipping/tax expansion is registered; its default
	 * template even maps aggregate `shipping` out of the box.
	 *
	 * @since 8.0.0
	 *
	 * @return void
	 */
	private function init_bing_groups(): void {
		$this->aggregate_groups['bing'] = array(
			'shipping' => array(
				'wrapper' => 'shipping',
				'subs'    => array(
					'country' => 'country',
					'region'  => 'region',
					'service' => 'service',
					'price'   => 'price',
				),
			),
			'tax'      => array(
				'wrapper' => 'tax',
				'subs'    => array(
					'country'  => 'country',
					'region'   => 'region',
					'rate'     => 'rate',
					'tax_ship' => 'tax_ship',
				),
			),
		);
	}

	/**
	 * Register Pinterest / Perplexity grouped-attribute definitions.
	 *
	 * @since 8.0.0
	 *
	 * @return void
	 */
	private function init_pinterest_groups(): void {
		// Pinterest CATALOG feeds use Google-compatible grouped
		// attributes and aggregate shipping/tax expansion. The
		// pinterest_rss feed type deliberately gets NOTHING here — V5
		// routes it through CustomStructure (flat rendering, no groups).
		$this->nested_groups['pinterest']    = $this->nested_groups['google'];
		$this->repeating_groups['pinterest'] = $this->repeating_groups['google'];
		$this->aggregate_groups['pinterest'] = $this->aggregate_groups['google'];

		// Perplexity = Google Shopping spec verbatim.
		$this->nested_groups['perplexity']    = $this->nested_groups['google'];
		$this->repeating_groups['perplexity'] = $this->repeating_groups['google'];
		$this->aggregate_groups['perplexity'] = $this->aggregate_groups['google'];
	}
}
