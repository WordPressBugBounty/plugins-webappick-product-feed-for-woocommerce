<?php
/**
 * PopularityRank — Google's popularity_rank (0–100) from WooCommerce sales.
 *
 * Google (Merchant Center Help 17085297): "a number from 0 to 100.0", at most
 * one decimal, "a percentage ranking against your total inventory", higher
 * means more popular, based on how well the product sells.
 *
 * Score of a product with S lifetime sales (WooCommerce `total_sales`):
 *
 *   100 × ( products with fewer sales than S + ½ × products with S sales )
 *       / all published products
 *
 * so 500 / 120 / 0 / 0 sales give 87.5 / 62.5 / 25 / 25. WooCommerce records
 * sales on the parent of a variation, so a variation is ranked by its parent.
 * No value when fewer than two products exist or nothing has sold yet.
 *
 * Cost: the table (sales value → product count) is built once from a count
 * query and pages of sellers read by ID (never by OFFSET), kept in memory and
 * in a transient for an hour so the many Action Scheduler batches of a run
 * reuse it. A build cut short (time limit) resumes from its saved progress.
 * It is built only when a feed maps the source. Each product is a binary
 * search.
 *
 * @package    CTXFeed
 * @subpackage V8/Product
 * @since      8.0.50
 */

namespace CTXFeed\V8\Product;

use CTXFeed\V8\Utility\NumberFormat;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds and reads the store-wide popularity table (CBT-907).
 */
class PopularityRank {

	/** Transient holding [ 'total' => int, 'hist' => [ sales => count ] ]. */
	const TRANSIENT = 'ctxfeed_popularity_rank_v1';

	/** Transient lifetime in seconds. */
	const TTL = HOUR_IN_SECONDS;

	/** Transient holding the progress of a build: [ 'total', 'hist', 'after' ]. */
	const BUILD = 'ctxfeed_popularity_rank_build_v1';

	/** Lifetime of the build progress in seconds. */
	const BUILD_TTL = 10 * MINUTE_IN_SECONDS;

	/** Progress is saved every this many pages. */
	const SAVE_EVERY = 10;

	/** Sellers read per page while building the table. */
	const CHUNK = 500;

	/**
	 * In-process tables by blog id; a missing entry = not built yet, null = no ranking possible.
	 *
	 * @var array<int,array|null>
	 */
	private static $table = array();

	/**
	 * The score for a product, '' when the store cannot be ranked.
	 *
	 * @param \WC_Product $product Product or variation.
	 * @return string Machine number such as "87.5".
	 */
	public static function for_product( $product ): string {
		$source = $product;
		if ( $product->is_type( 'variation' ) && $product->get_parent_id() ) {
			$parent = ProductMemo::get( (int) $product->get_parent_id() );
			$source = $parent ? $parent : $product;
		}

		$score = self::score( self::table(), $source->get_total_sales() );

		/**
		 * Filter the popularity_rank score of a product.
		 *
		 * @since 8.0.50
		 *
		 * @param string      $score   0–100 with at most one decimal, or ''.
		 * @param \WC_Product $product The product being written.
		 */
		return (string) apply_filters( 'ctxfeed_popularity_rank', $score, $product );
	}

	/**
	 * Build the lookup table from a histogram of sellers.
	 *
	 * @param array<int|string,int> $histogram Sales value (> 0) → number of products.
	 * @param int                   $total     All published products, sellers included.
	 * @return array|null [ values (asc), below (products under each value), counts, total ], null when nothing can be ranked.
	 */
	public static function build_table( array $histogram, int $total ): ?array {
		$hist    = array();
		$sellers = 0;
		foreach ( $histogram as $value => $count ) {
			$value = (float) $value;
			$count = (int) $count;
			if ( $value > 0 && $count > 0 ) {
				$key          = (string) $value;
				$hist[ $key ] = ( $hist[ $key ] ?? 0 ) + $count;
				$sellers     += $count;
			}
		}
		$total = max( $total, $sellers );
		if ( 0 === $sellers || $total < 2 ) {
			return null;
		}

		uksort(
			$hist,
			static function ( $a, $b ) {
				return (float) $a <=> (float) $b;
			}
		);

		$values = array( 0.0 );
		$counts = array( $total - $sellers );
		$below  = array( 0 );
		foreach ( $hist as $value => $count ) {
			$below[]  = end( $below ) + end( $counts );
			$values[] = (float) $value;
			$counts[] = $count;
		}

		return array(
			'values' => $values,
			'below'  => $below,
			'counts' => $counts,
			'total'  => $total,
		);
	}

	/**
	 * The score of a sales count against a table.
	 *
	 * @param array|null $table From build_table().
	 * @param int|float  $sales The product's sales.
	 * @return string 0–100, one decimal at most, '' without a table.
	 */
	public static function score( ?array $table, $sales ): string {
		if ( null === $table ) {
			return '';
		}
		$sales  = (float) $sales;
		$values = $table['values'];

		// Binary search: the first index whose value is >= $sales.
		$low  = 0;
		$high = count( $values );
		while ( $low < $high ) {
			$mid = intdiv( $low + $high, 2 );
			if ( $values[ $mid ] < $sales ) {
				$low = $mid + 1;
			} else {
				$high = $mid;
			}
		}

		if ( $low < count( $values ) ) {
			$less  = $table['below'][ $low ];
			$equal = $values[ $low ] === $sales ? $table['counts'][ $low ] : 0;
		} else {
			$less  = $table['total'];
			$equal = 0;
		}

		$score = 100 * ( $less + 0.5 * $equal ) / $table['total'];
		$score = min( 100.0, max( 0.0, round( $score, 1 ) ) );

		return NumberFormat::to_machine( $score );
	}

	/**
	 * Drop the in-process table only (as a new PHP process would).
	 */
	public static function forget_memo(): void {
		self::$table = array();
	}

	/**
	 * Drop the in-process table and the stored one.
	 */
	public static function reset(): void {
		self::$table = array();
		delete_transient( self::TRANSIENT );
		delete_transient( self::BUILD );
	}

	/**
	 * The table, from memory, the transient, or built now.
	 *
	 * @return array|null
	 */
	private static function table(): ?array {
		$blog = (int) get_current_blog_id();
		if ( array_key_exists( $blog, self::$table ) ) {
			return self::$table[ $blog ];
		}

		$stored = get_transient( self::TRANSIENT );
		if ( ! is_array( $stored ) || ! isset( $stored['total'], $stored['hist'] ) || ! is_array( $stored['hist'] ) ) {
			$stored = self::collect();
			set_transient( self::TRANSIENT, $stored, self::TTL );
		}

		self::$table[ $blog ] = self::build_table( $stored['hist'], (int) $stored['total'] );
		return self::$table[ $blog ];
	}

	/**
	 * Count published products and the sales of those that sold.
	 *
	 * Sellers are read in pages of increasing ID (keyset, so a page costs the
	 * same at the end of a big catalogue as at its start). Progress is saved
	 * every few pages: a batch stopped by a time limit leaves it behind, and
	 * the next attempt continues instead of starting over.
	 *
	 * @return array{total:int,hist:array<string,int>}
	 */
	private static function collect(): array {
		$state = get_transient( self::BUILD );
		if ( ! is_array( $state ) || ! isset( $state['total'], $state['hist'], $state['after'] ) || ! is_array( $state['hist'] ) ) {
			$count = new \WP_Query(
				array(
					'post_type'              => 'product',
					'post_status'            => 'publish',
					'fields'                 => 'ids',
					'posts_per_page'         => 1,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				)
			);
			$state = array(
				'total' => (int) $count->found_posts,
				'hist'  => array(),
				'after' => 0,
			);
		}

		/**
		 * Filter how many sellers are read per page while building the popularity table.
		 *
		 * @since 8.0.50
		 *
		 * @param int $chunk Sellers per page (default 500).
		 */
		$chunk = max( 1, (int) apply_filters( 'ctxfeed_popularity_rank_chunk', self::CHUNK ) );
		$where = static function ( $sql, $query ) {
			if ( $query instanceof \WP_Query && $query->get( 'ctxfeed_popularity_after' ) ) {
				global $wpdb;
				$sql .= $wpdb->prepare( " AND {$wpdb->posts}.ID > %d", (int) $query->get( 'ctxfeed_popularity_after' ) );
			}
			return $sql;
		};
		add_filter( 'posts_where', $where, 10, 2 );

		for ( $page = 1; ; $page++ ) {
			$sellers = new \WP_Query(
				array(
					'post_type'                => 'product',
					'post_status'              => 'publish',
					'fields'                   => 'ids',
					'posts_per_page'           => $chunk,
					'orderby'                  => 'ID',
					'order'                    => 'ASC',
					'no_found_rows'            => true,
					'update_post_meta_cache'   => false,
					'update_post_term_cache'   => false,
					'ctxfeed_popularity_after' => (int) $state['after'],
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Once per hour per store, only when a feed maps popularity_rank.
					'meta_query'               => array(
						array(
							'key'     => 'total_sales',
							'value'   => 0,
							'compare' => '>',
							'type'    => 'NUMERIC',
						),
					),
				)
			);
			$ids     = array_map( 'intval', $sellers->posts );
			if ( empty( $ids ) || max( $ids ) <= $state['after'] ) {
				break; // Done, or another plugin dropped the ID clause: never loop on one page.
			}

			// Read this page's meta and drop what this code loaded, so a big
			// catalogue does not stay in the object cache.
			$loaded = array();
			foreach ( $ids as $id ) {
				if ( false === wp_cache_get( $id, 'post_meta' ) ) {
					$loaded[] = $id;
				}
			}
			update_meta_cache( 'post', $ids );
			foreach ( $ids as $id ) {
				$sales = (float) get_post_meta( $id, 'total_sales', true );
				if ( $sales > 0 ) {
					$key                   = (string) $sales;
					$state['hist'][ $key ] = ( $state['hist'][ $key ] ?? 0 ) + 1;
				}
			}
			foreach ( $loaded as $id ) {
				wp_cache_delete( $id, 'post_meta' );
			}

			$state['after'] = max( $ids );
			if ( count( $ids ) < $chunk ) {
				break;
			}
			if ( 0 === $page % self::SAVE_EVERY ) {
				set_transient( self::BUILD, $state, self::BUILD_TTL );
			}
		}

		remove_filter( 'posts_where', $where, 10 );
		delete_transient( self::BUILD );

		return array(
			'total' => (int) $state['total'],
			'hist'  => $state['hist'],
		);
	}
}
