<?php
/**
 * RelatedProducts — Google related_product values from Upsells and Cross-sells.
 *
 * A row `related_product` ← "Related Products (from Upsells and Cross-sells)"
 * resolves to a LIST of entries, one per related item:
 *
 *   [ relationship_type => often_bought_with | substitute,
 *     identifier_type   => id,
 *     identifier        => the related item's id value in THIS feed ]
 *
 * GroupedAttributeBuilder writes one <g:related_product> block per entry
 * in XML and one comma-joined column in TSV/CSV/TXT.
 *
 * Google rules (Merchant Center Help 17085213):
 *   - identifier_type `id` is "a product ID in your data source", so the
 *     identifier must be an item this feed actually exports. A related
 *     product that is not (draft, hidden, filtered out by the query) is
 *     left out; a variable product points to the parent when the feed
 *     keeps parent rows, otherwise to the variation the feed exports
 *     (the first in-stock one when it exports several).
 *   - "Repeated field: Yes (up to 30)".
 *   - The identifier may hold only letters, digits, `_` and `-`.
 *
 * Cross-sells map to `often_bought_with` ("often purchased together"),
 * upsells to `substitute` (the closest of Google's six types).
 *
 * @package    CTXFeed
 * @subpackage V8/Product
 * @since      8.0.50
 */

namespace CTXFeed\V8\Product;

use CTXFeed\V8\Core\Config;
use CTXFeed\V8\Filter\VisibilityFilter;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds the related_product list for one product.
 *
 * @since 8.0.50
 */
class RelatedProducts {

	/**
	 * Source attribute key of the feed row.
	 *
	 * @since 8.0.50
	 * @var string
	 */
	const SOURCE = 'related_products_auto';

	/**
	 * Google's limit on related_product values per item.
	 *
	 * @since 8.0.50
	 * @var int
	 */
	const MAX_ITEMS = 30;

	/**
	 * Relationship type for WooCommerce cross-sells.
	 *
	 * @since 8.0.50
	 * @var string
	 */
	const CROSS_SELL_TYPE = 'often_bought_with';

	/**
	 * Relationship type for WooCommerce upsells.
	 *
	 * @since 8.0.50
	 * @var string
	 */
	const UPSELL_TYPE = 'substitute';

	/**
	 * Feed modes that keep the variable parent row in the feed.
	 *
	 * @since 8.0.50
	 * @var string[]
	 */
	const PARENT_ROW_MODES = array( 'n', 'both' );

	/**
	 * Cache warmer for the related ids of a batch.
	 *
	 * @since 8.0.50
	 * @var CacheWarmer
	 */
	private $warmer;

	/**
	 * The feed's own hidden / out-of-stock visibility rule.
	 *
	 * @since 8.0.50
	 * @var VisibilityFilter|null
	 */
	private $visibility;

	/**
	 * Memo key: the config and run the memos below belong to.
	 *
	 * @since 8.0.50
	 * @var string
	 */
	private $memo_key = '';

	/**
	 * Related product id => feed item id it points to (0 = left out).
	 *
	 * @since 8.0.50
	 * @var array<int,int>
	 */
	private $targets = array();

	/**
	 * Feed item id => its identifier ('' = unusable).
	 *
	 * @since 8.0.50
	 * @var array<int,string>
	 */
	private $identifiers = array();

	/**
	 * Whether a config maps the source: spl_object_id => [ config, bool ].
	 *
	 * @since 8.0.50
	 * @var array<int,array{0:Config,1:bool}>
	 */
	private static $mapped = array();

	/**
	 * Constructor.
	 *
	 * @since 8.0.50
	 *
	 * @param CacheWarmer           $warmer     Cache warmer.
	 * @param VisibilityFilter|null $visibility The feed's visibility rule.
	 */
	public function __construct( CacheWarmer $warmer, ?VisibilityFilter $visibility = null ) {
		$this->warmer     = $warmer;
		$this->visibility = $visibility ? $visibility : new VisibilityFilter();
	}

	/**
	 * Whether a feed maps a row to the related-products source.
	 *
	 * O(rows) once per config object, then O(1).
	 *
	 * @since 8.0.50
	 *
	 * @param Config $config Feed configuration.
	 *
	 * @return bool
	 */
	public static function is_mapped( Config $config ): bool {
		$id = spl_object_id( $config );
		if ( isset( self::$mapped[ $id ] ) && self::$mapped[ $id ][0] === $config ) {
			return self::$mapped[ $id ][1];
		}

		$types  = $config->get_type();
		$mapped = false;
		foreach ( $config->get_attributes() as $index => $source ) {
			if ( self::SOURCE === $source && 'attribute' === ( $types[ $index ] ?? 'attribute' ) ) {
				$mapped = true;
				break;
			}
		}

		if ( count( self::$mapped ) > 50 ) {
			self::$mapped = array();
		}
		self::$mapped[ $id ] = array( $config, $mapped );

		return $mapped;
	}

	/**
	 * Warm the related products of a batch in one go.
	 *
	 * @since 8.0.50
	 *
	 * @param int[]  $ids    Batch product ids (already warmed).
	 * @param Config $config Feed configuration.
	 *
	 * @return void
	 */
	public function warm_batch( array $ids, Config $config ): void {
		if ( ! self::is_mapped( $config ) || ! function_exists( 'wc_get_product' ) ) {
			return;
		}

		$related = array();
		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );
			if ( ! $product ) {
				continue;
			}
			foreach ( $this->related_ids( $product ) as $pair ) {
				$related[ $pair[1] ] = true;
			}
		}

		if ( ! empty( $related ) ) {
			$this->warmer->warm( array_keys( $related ) );
		}
	}

	/**
	 * The related_product entries of a product.
	 *
	 * @since 8.0.50
	 *
	 * @param \WC_Product $product       Product (a variation uses its parent's lists).
	 * @param Config      $config        Feed configuration.
	 * @param callable    $identifier_of Returns a product's `id` value in this feed: fn( \WC_Product ): string.
	 *
	 * @return array<int,array{relationship_type:string,identifier_type:string,identifier:string}>
	 */
	public function for_product( \WC_Product $product, Config $config, callable $identifier_of ): array {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return array();
		}
		$this->reset_memo_for( $config );

		$feed_set = ProductQuery::run_id_set( $config );
		$self     = array(
			(int) $product->get_id()        => true,
			(int) $product->get_parent_id() => true,
		);

		$entries = array();
		$seen    = array();
		foreach ( $this->related_ids( $product ) as $pair ) {
			list( $type, $related_id ) = $pair;

			$target = $this->target_id( $related_id, $config, $feed_set );
			if ( 0 === $target || isset( $self[ $target ] ) ) {
				continue;
			}

			$identifier = $this->identifier( $target, $identifier_of );
			if ( '' === $identifier || isset( $seen[ $type . ':' . $identifier ] ) ) {
				continue;
			}
			$seen[ $type . ':' . $identifier ] = true;

			$entries[] = array(
				'relationship_type' => $type,
				'identifier_type'   => 'id',
				'identifier'        => $identifier,
			);

			if ( count( $entries ) >= self::MAX_ITEMS ) {
				break;
			}
		}

		/**
		 * Filter a product's related_product entries.
		 *
		 * @since 8.0.50
		 *
		 * @param array       $entries Entries (relationship_type, identifier_type, identifier).
		 * @param \WC_Product $product WooCommerce product.
		 * @param Config      $config  Feed configuration.
		 */
		return (array) apply_filters( 'ctxfeed_related_products', $entries, $product, $config );
	}

	/**
	 * Cross-sells then upsells of a product, as [ type, id ] pairs.
	 *
	 * @since 8.0.50
	 *
	 * @param \WC_Product $product Product; a variation reads its parent.
	 *
	 * @return array<int,array{0:string,1:int}>
	 */
	private function related_ids( \WC_Product $product ): array {
		$source = $product;
		if ( $product->is_type( 'variation' ) ) {
			$parent = wc_get_product( $product->get_parent_id() );
			if ( ! $parent ) {
				return array();
			}
			$source = $parent;
		}

		$pairs = array();
		if ( method_exists( $source, 'get_cross_sell_ids' ) ) {
			foreach ( (array) $source->get_cross_sell_ids() as $id ) {
				$pairs[] = array( self::CROSS_SELL_TYPE, (int) $id );
			}
		}
		if ( method_exists( $source, 'get_upsell_ids' ) ) {
			foreach ( (array) $source->get_upsell_ids() as $id ) {
				$pairs[] = array( self::UPSELL_TYPE, (int) $id );
			}
		}

		return $pairs;
	}

	/**
	 * The feed item a related product points to.
	 *
	 * @since 8.0.50
	 *
	 * @param int                 $related_id Related product id.
	 * @param Config              $config     Feed configuration.
	 * @param array<int,int>|null $feed_set   This run's product ids, or null outside a run.
	 *
	 * @return int Feed item id, or 0 to leave it out.
	 */
	private function target_id( int $related_id, Config $config, ?array $feed_set ): int {
		if ( isset( $this->targets[ $related_id ] ) ) {
			return $this->targets[ $related_id ];
		}

		$target                       = $this->find_target( $related_id, $config, $feed_set );
		$this->targets[ $related_id ] = $target;

		return $target;
	}

	/**
	 * Find the feed item for a related product (uncached).
	 *
	 * @since 8.0.50
	 *
	 * @param int                 $related_id Related product id.
	 * @param Config              $config     Feed configuration.
	 * @param array<int,int>|null $feed_set   This run's product ids, or null outside a run.
	 *
	 * @return int
	 */
	private function find_target( int $related_id, Config $config, ?array $feed_set ): int {
		$related = $related_id > 0 ? wc_get_product( $related_id ) : null;
		if ( ! $related || ! $this->is_visible( $related, $config ) ) {
			return 0;
		}

		if ( null !== $feed_set ) {
			if ( isset( $feed_set[ $related_id ] ) ) {
				return $related_id;
			}
			if ( ! $related->is_type( 'variable' ) ) {
				return 0;
			}
			// The feed exports variations of it: prefer the first in stock.
			$in_feed = array();
			foreach ( (array) $related->get_children() as $child_id ) {
				if ( isset( $feed_set[ (int) $child_id ] ) ) {
					$in_feed[] = (int) $child_id;
				}
			}
			return $this->first_in_stock( $in_feed, $config );
		}

		// Outside a run (preview): status and the variation setting decide.
		$statuses = (array) $config->get( 'post_status', array( 'publish' ) );
		if ( empty( $statuses ) ) {
			$statuses = array( 'publish' );
		}
		$status = $related->is_type( 'variation' ) ? get_post_status( $related->get_parent_id() ) : $related->get_status();
		if ( ! in_array( $status, $statuses, true ) ) {
			return 0;
		}
		if ( ! $related->is_type( 'variable' ) ) {
			return $related_id;
		}

		$mode = (string) $config->get( 'is_variations', 'y' );
		if ( in_array( $mode, self::PARENT_ROW_MODES, true ) ) {
			return $related_id;
		}

		return $this->first_in_stock( array_map( 'intval', (array) $related->get_visible_children() ), $config );
	}

	/**
	 * First in-stock, visible variation of a list; else the first visible one.
	 *
	 * @since 8.0.50
	 *
	 * @param int[]  $ids    Variation ids, in feed order.
	 * @param Config $config Feed configuration.
	 *
	 * @return int 0 when none qualifies.
	 */
	private function first_in_stock( array $ids, Config $config ): int {
		$first = 0;
		foreach ( $ids as $id ) {
			$variation = wc_get_product( $id );
			if ( ! $variation || ! $this->is_visible( $variation, $config ) ) {
				continue;
			}
			if ( $variation->is_in_stock() ) {
				return (int) $id;
			}
			if ( 0 === $first ) {
				$first = (int) $id;
			}
		}

		return $first;
	}

	/**
	 * Whether the feed's visibility rule keeps a product.
	 *
	 * @since 8.0.50
	 *
	 * @param \WC_Product $product Product.
	 * @param Config      $config  Feed configuration.
	 *
	 * @return bool
	 */
	private function is_visible( \WC_Product $product, Config $config ): bool {
		return $this->visibility->passes( $product, $config );
	}

	/**
	 * A feed item's identifier, or '' when Google would reject it.
	 *
	 * @since 8.0.50
	 *
	 * @param int      $item_id       Feed item id.
	 * @param callable $identifier_of Id resolver.
	 *
	 * @return string
	 */
	private function identifier( int $item_id, callable $identifier_of ): string {
		if ( isset( $this->identifiers[ $item_id ] ) ) {
			return $this->identifiers[ $item_id ];
		}

		$item       = wc_get_product( $item_id );
		$identifier = $item ? trim( (string) $identifier_of( $item ) ) : '';

		// Google allows only letters, digits, underscores and dashes (Help 17085213).
		if ( '' !== $identifier && ! preg_match( '/^[A-Za-z0-9_-]+$/', $identifier ) ) {
			$identifier = '';
		}

		$this->identifiers[ $item_id ] = $identifier;

		return $identifier;
	}

	/**
	 * Drop the memos when the config or the run changes.
	 *
	 * @since 8.0.50
	 *
	 * @param Config $config Feed configuration.
	 *
	 * @return void
	 */
	private function reset_memo_for( Config $config ): void {
		$key = spl_object_id( $config ) . '|' . ProductQuery::run_version();
		if ( $key !== $this->memo_key ) {
			$this->memo_key    = $key;
			$this->targets     = array();
			$this->identifiers = array();
		}
	}
}
