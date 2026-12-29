<?php
/**
 * PrisjaktTransform — availability spelling for Prisjakt and PriceSpy.
 *
 * Prisjakt's product data format extends Google's: availability is
 * `in_stock`, `out_of_stock`, `preorder`, `backorder` or `download`, while
 * the engine resolves "in stock" / "out of stock". Only a column named
 * `availability` is touched, so a feed saved from the older template
 * (`Lagerstatus` / `stock status`) keeps its values (CBT-925).
 *
 * @package    CTXFeed
 * @subpackage V8/Transform
 * @since      8.0.57
 */

namespace CTXFeed\V8\Transform;

use CTXFeed\V8\Core\Config;
use CTXFeed\V8\Utility\Ascii;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Prisjakt / PriceSpy transform.
 *
 * @since 8.0.57
 */
class PrisjaktTransform implements TransformInterface {

	/**
	 * Write availability the way Prisjakt documents it.
	 *
	 * No-ops for other providers. Unknown wording is left as typed.
	 *
	 * @since 8.0.57
	 *
	 * @param array  $product_data Resolved product attributes.
	 * @param Config $config       Feed configuration.
	 *
	 * @return array Transformed product data.
	 */
	public function transform( array $product_data, Config $config ): array {
		if ( ! in_array( $config->get( 'provider', '' ), array( 'prisjakt', 'pricespy' ), true ) ) {
			return $product_data;
		}

		if ( empty( $product_data['availability'] ) || ! is_string( $product_data['availability'] ) ) {
			return $product_data;
		}

		$map = array(
			'instock'      => 'in_stock',
			'in_stock'     => 'in_stock',
			'outofstock'   => 'out_of_stock',
			'out_of_stock' => 'out_of_stock',
			'onbackorder'  => 'backorder',
			'on_backorder' => 'backorder',
			'backorder'    => 'backorder',
			'preorder'     => 'preorder',
			'pre_order'    => 'preorder',
			'download'     => 'download',
		);
		$key = str_replace( array( ' ', '-' ), '_', Ascii::lower( trim( $product_data['availability'] ) ) );

		if ( isset( $map[ $key ] ) ) {
			$product_data['availability'] = $map[ $key ];
		}

		return $product_data;
	}
}
