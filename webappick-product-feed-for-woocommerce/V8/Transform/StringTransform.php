<?php
/**
 * StringTransform — Applies string operations to attribute values.
 *
 * Supports uppercase, lowercase, trim, ucfirst, strip_tags, character limit,
 * and shortcode removal. Operations are configurable per-attribute via the
 * `output_type` config array. The Search & Replace rule engine (Filters tab
 * "String replace", Pro) plugs into the loop through the
 * `ctxfeed_string_replace_value` filter (CBT-651).
 *
 * @package    CTXFeed
 * @subpackage V8/Transform
 * @since      8.0.0
 * @implements XFRM-FRD-4.1, XFRM-FRD-4.2, XFRM-FRD-4.3, XFRM-FRD-4.4, XFRM-FRD-4.5
 */

namespace CTXFeed\V8\Transform;

use CTXFeed\V8\Core\Config;
use CTXFeed\V8\Product\ProductRepository;
use CTXFeed\V8\Utility\Ascii;
use CTXFeed\V8\Utility\Html;
use CTXFeed\V8\Utility\Mb;
use CTXFeed\V8\Utility\Regex;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * String transform.
 *
 * @since 8.0.0
 */
class StringTransform implements TransformInterface {

	/**
	 * Config {@see $memo_source} was built from (held by reference so its
	 * identity cannot be recycled while the memo lives — CBT-854).
	 *
	 * @since 8.0.40
	 * @var Config|null
	 */
	private $memo_config = null;

	/**
	 * Row key => source attribute for {@see $memo_config}.
	 *
	 * @since 8.0.40
	 * @var array<string,string>
	 */
	private $memo_source = array();

	/**
	 * Apply string operations to product attributes.
	 *
	 * Runs the Filters-tab string replace (`ctxfeed_string_replace_value`) and
	 * the global `remove_shortcodes` flag. The name-keyed `output_type`,
	 * `strip_tags_{attr}` and `limit_{attr}` blocks below never run on a saved
	 * feed (UNREACHABLE, CBT-840; kept on purpose).
	 *
	 * @since 8.0.0
	 * @implements XFRM-FRD-4.1
	 *
	 * @param array  $product_data Resolved product attributes.
	 * @param Config $config       Feed configuration.
	 *
	 * @return array Product data with string operations applied.
	 */
	public function transform( array $product_data, Config $config ): array {
		$output_types = $config->get( 'output_type', array() );

		// Build a merchant-attribute → source-product-attribute lookup so the
		// str_replace `subject` can be matched against the ORIGINAL product
		// attribute (the thing user picks in the UI: "title", "wf_attr_pa_color",
		// "wp_attr_mapping_author", "wf_dattribute_foo", etc.). This mirrors V5's
		// AttributeValueByType::process_output(), which passes $this->attribute
		// (the product attribute) into ProductHelper::str_replace(), not the
		// merchant key. Without this, rules on dynamic attributes / attribute
		// mappings silently failed to match because $product_data is keyed by
		// merchant attribute names like "g:title".
		// Keyed per ROW like the resolved values (`name`, `name##2`, …), so a
		// repeated merchant attribute matches rules against its own source
		// (CBT-847).
		// Built once per feed Config (no setters), not per product (CBT-854).
		if ( $config !== $this->memo_config ) {
			$this->memo_config = $config;
			$this->memo_source = array();
			$src_attributes    = (array) $config->get_attributes();
			foreach ( ProductRepository::row_keys( (array) $config->get_merchant_attributes() ) as $i => $row_key ) {
				if ( '' === $row_key ) {
					continue;
				}
				$this->memo_source[ $row_key ] = isset( $src_attributes[ $i ] )
					? (string) $src_attributes[ $i ]
					: '';
			}
		}
		$merchant_to_source = $this->memo_source;

		foreach ( $product_data as $attr => &$value ) {
			// Skip non-string values. @implements XFRM-FRD-4.5.
			if ( ! is_string( $value ) ) {
				continue;
			}

			// Strip the ##N duplicate-position suffix so config lookups
			// keyed by the base merchant attribute still fire for the
			// second, third, … occurrences of the same triplet.
			// PROD-FRD-10.11.
			$lookup_attr = ProductRepository::strip_dup_suffix( (string) $attr );

			$type = isset( $output_types[ $lookup_attr ] ) ? $output_types[ $lookup_attr ] : '';

			// UNREACHABLE (CBT-840): saved feeds keep `output_type` per ROW with
			// numeric V5 codes (FeedEndpoint save, TemplateDefaults), applied by
			// OutputTypeTransform. Nothing writes a name-keyed `output_type` with
			// these words, so no case below matches on a saved feed. Kept on
			// purpose (owner, 2026-12-01); add new formats to OutputTypeTransform.
			// Apply output_type operation. @implements XFRM-FRD-4.1.
			switch ( $type ) {
				case 'uppercase':
					$value = Mb::upper( $value );
					break;

				case 'lowercase':
					$value = Mb::lower( $value );
					break;

				case 'trim':
					$value = trim( $value );
					break;

				case 'ucfirst':
					$value = Ascii::ucfirst( Mb::lower( $value ) );
					break;

				case 'strip_tags':
					$value = Html::strip_all_tags( $value ); // CBT-822 E1.
					break;
			}

			// UNREACHABLE (CBT-840): nothing writes a `strip_tags_{attr}` key, so this
			// never fires on a saved feed (a row strips HTML with the
			// `[remove-html]` output command). Kept on purpose (owner, 2026-12-01).
			// Strip HTML tags via per-attribute config override. @implements XFRM-FRD-4.2.
			if ( 'strip_tags' !== $type && $config->get( 'strip_tags_' . $lookup_attr ) ) {
				$value = Html::strip_all_tags( $value ); // CBT-822 E1.
			}

			// Search & Replace rules (Filters tab "String replace") are a Pro
			// feature: the engine moved to the Pro plugin in CBT-651
			// (Pro\Engine\Transform\StringReplaceRules) and runs here, in
			// V5's slot — after the case/strip ops, before shortcode removal
			// and the character limit. Free never reads the saved rules.
			$source_attr = isset( $merchant_to_source[ $attr ] ) ? $merchant_to_source[ $attr ] : ( isset( $merchant_to_source[ $lookup_attr ] ) ? $merchant_to_source[ $lookup_attr ] : '' );

			/**
			 * Filter an attribute value at the string-replace step.
			 *
			 * The Pro engine applies the feed's `str_replace` rules here;
			 * with nothing hooked the value passes through unchanged.
			 *
			 * @since 8.0.27
			 *
			 * @param string $value         Value after the case / strip-tags operations.
			 * @param string $merchant_attr Merchant attribute key (dup suffix stripped, e.g. 'g:title').
			 * @param string $source_attr   Source product attribute the row maps ('' for pattern rows).
			 * @param Config $config        Feed configuration.
			 */
			$value = (string) apply_filters( 'ctxfeed_string_replace_value', $value, $lookup_attr, $source_attr, $config );

			// Remove shortcodes (global setting). @implements XFRM-FRD-4.4.
			//
			// V5 parity: WP core `strip_shortcodes()` only removes
			// registered tags. Unregistered patterns (leftover from
			// deactivated plugins, e.g. `[old_plugin_widget]`) survive,
			// which is the bug a customer reported on "Remove ShortCodes".
			// V5's `CommonHelper::remove_shortcodes()` ran an additional
			// catch-all regex to strip ANY `[…]` pattern. Mirror the full
			// sequence so the global flag actually clears all bracket
			// content like V5 customers expect.
			// A merchant-authored JSON value (importer_address object) or
			// Meta's single-quoted internal_label list (['summer','trending'])
			// is bracket-wrapped like a shortcode — the V5 catch-all's
			// ` -=` range even matches the commas and quotes inside,
			// deleting the whole value. Valid JSON (directly, or after
			// swapping Meta's single quotes for double quotes) is never a
			// WP shortcode, so it bypasses the cleanup.
			// Fast path: a value with no '[' can contain neither a
			// shortcode nor a bracket pattern, so the whole cleanup —
			// including the JSON sniff's json_decode — is a no-op for it.
			if (
				$config->get( 'remove_shortcodes', true )
				&& '' !== $value
				&& false !== strpos( $value, '[' )
			) {
				$is_json = in_array( substr( ltrim( $value ), 0, 1 ), array( '[', '{' ), true )
					&& ( null !== json_decode( $value, true )
						|| null !== json_decode( str_replace( "'", '"', $value ), true ) );

				if ( ! $is_json ) {
					if ( function_exists( 'do_shortcode' ) ) {
						$value = (string) do_shortcode( $value );
					}
					$value = strip_shortcodes( $value );
					// V5's catch-all, possessive (CBT-822 E4): the same
					// matches, without the backtracking that returned null.
					$value = Regex::replace( Regex::SHORTCODE_CATCH_ALL, '', $value, 'Remove shortcodes setting' );
				}
			}

			// UNREACHABLE (CBT-840): nothing writes a `limit_{attr}` key, so this
			// never fires on a saved feed. The row `limit` column holds output
			// commands (e.g. `[truncate 10]`), applied by Pro CommandTransform via
			// Config::get_limit(). Kept on purpose (owner, 2026-12-01).
			// Character limit (applied last). @implements XFRM-FRD-4.3.
			// V5 parity: truncate on a word boundary (never split a word) and
			// strip the trailing whitespace — see word_limit().
			$limit = (int) $config->get( 'limit_' . $lookup_attr, 0 );

			if ( $limit > 0 ) {
				$value = self::word_limit( $value, $limit );
			}
		}

		return $product_data;
	}

	/**
	 * Truncate a string to a character limit on a WORD boundary (V5 parity).
	 *
	 * Mirrors V5's `woo_feed_filter_product_title` / `_description` backup
	 * loop (includes/helper.php): when the value is longer than the limit,
	 * back up from the limit to the previous space so a word is never cut in
	 * half, then drop the trailing whitespace. A single word longer than the
	 * limit has no earlier space to back up to, so it hard-cuts at the limit.
	 *
	 * @since 8.0.0
	 *
	 * @param string $value Value to truncate.
	 * @param int    $limit Maximum length in characters (<= 0 = no limit).
	 * @return string Truncated value.
	 */
	public static function word_limit( string $value, int $limit ): string {
		if ( $limit <= 0 || Mb::strlen( $value ) <= $limit ) {
			return $value;
		}

		$cut  = Mb::substr( $value, 0, $limit );
		$last = Mb::strrpos( $cut, ' ' );
		if ( false !== $last && $last > 0 ) {
			$cut = Mb::substr( $cut, 0, $last );
		}

		return rtrim( $cut );
	}
}
