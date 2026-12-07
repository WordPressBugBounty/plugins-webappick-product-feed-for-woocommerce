<?php
/**
 * Compatibility class for Yoast SEO plugin.
 *
 * @package CTXFeed\Compat\Shims
 * @link    https://wordpress.org/plugins/wordpress-seo/
 */

namespace CTXFeed\Compat\Shims;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use CTXFeed\Compat\Support\CommonHelper;

/**
 * Class WPSEO_FrontendCompatibility
 *
 * Handles Yoast SEO product attributes.
 *
 * @package CTXFeed\Compat\Shims
 */
class WPSEO_FrontendCompatibility {

	/**
	 * WPSEO_FrontendCompatibility Constructor.
	 */
	public function __construct() {
		// SEO plugin attributes for dropdown.
		add_filter( 'woo_feed_seo_plugin_attributes', array( $this, 'get_seo_attributes' ), 10, 1 );

		// Primary category hook.
		add_filter( 'woo_feed_filter_product_yoast_primary_category', array( $this, 'primary_category' ), 10, 3 );

		// SEO title hook.
		add_filter( 'woo_feed_filter_product_yoast_wpseo_title', array( $this, 'wpseo_title' ), 10, 3 );

		// SEO meta description hook.
		add_filter( 'woo_feed_filter_product_yoast_wpseo_metadesc', array( $this, 'wpseo_metadesc' ), 10, 3 );

		// Canonical URL hook.
		add_filter( 'woo_feed_filter_product_yoast_canonical_url', array( $this, 'canonical_url' ), 10, 3 );

		// The six Yoast WooCommerce SEO identifiers (GTIN8/12/13/14, ISBN,
		// MPN) are resolved by SeoCompatibilityProvider (CBT-614). The
		// getters that used to hook `yoast_*_attribute_value` here depended
		// on a V5-only helper and never ran in V8; the filters still fire
		// from the provider for third-party listeners.
	}

	/**
	 * Get Yoast SEO attributes for dropdown.
	 *
	 * @param array $attributes Current SEO attributes.
	 *
	 * @return array
	 */
	public function get_seo_attributes( $attributes ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter, VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- Hook callback signature: the arity registered with add_filter()/add_action() must be preserved even though this adapter does not read every argument.
		$seoAttributes = array(
			'optionGroup' => esc_html__( 'Yoast SEO', 'woo-feed' ),
			'options'     => array(
				'yoast_wpseo_title'      => esc_html__( 'Title [Yoast SEO]', 'woo-feed' ),
				'yoast_wpseo_metadesc'   => esc_html__( 'Description [Yoast SEO]', 'woo-feed' ),
				'yoast_canonical_url'    => esc_html__( 'Canonical URL [Yoast SEO]', 'woo-feed' ),
				'yoast_primary_category' => esc_html__( 'Primary Category [Yoast SEO]', 'woo-feed' ),
			),
		);

		// Add WooCommerce SEO identifier attributes if available.
		if ( class_exists( 'Yoast_WooCommerce_SEO' ) ) {
			$seoAttributes['options'] += array(
				'yoast_gtin8'  => esc_html__( 'GTIN8 [Yoast SEO]', 'woo-feed' ),
				'yoast_gtin12' => esc_html__( 'GTIN12 / UPC [Yoast SEO]', 'woo-feed' ),
				'yoast_gtin13' => esc_html__( 'GTIN13 / EAN [Yoast SEO]', 'woo-feed' ),
				'yoast_gtin14' => esc_html__( 'GTIN14 / ITF-14 [Yoast SEO]', 'woo-feed' ),
				'yoast_isbn'   => esc_html__( 'ISBN [Yoast SEO]', 'woo-feed' ),
				'yoast_mpn'    => esc_html__( 'MPN [Yoast SEO]', 'woo-feed' ),
			);
		}

		return $seoAttributes;
	}

	/**
	 * Whether Yoast SEO is loaded.
	 *
	 * Detects by what every Yoast release still ships: Yoast SEO 28.7 deleted
	 * `WPSEO_Frontend`, which these getters used to check, so the feed shipped
	 * the WooCommerce title/description instead of the Yoast values (CBT-911).
	 * Same test as SeoCompatibilityProvider::detect_plugin().
	 *
	 * @return bool
	 */
	private static function yoast_loaded(): bool {
		return defined( 'WPSEO_VERSION' ) || class_exists( 'WPSEO_Meta' );
	}

	/**
	 * Get Yoast primary category.
	 *
	 * @param string      $primary_category Current value.
	 * @param \WC_Product $product          Product object.
	 * @param mixed       $config           Config object.
	 *
	 * @return string
	 */
	public function primary_category( $primary_category, $product, $config ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter, VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- Hook callback signature: the arity registered with add_filter()/add_action() must be preserved even though this adapter does not read every argument.
		if ( ! empty( $primary_category ) ) {
			return $primary_category;
		}

		if ( ! self::yoast_loaded() || ! function_exists( 'yoast_get_primary_term_id' ) ) {
			return $primary_category;
		}

		$product_id      = CommonHelper::parent_product_id( $product );
		$primary_term_id = yoast_get_primary_term_id( 'product_cat', $product_id );
		$term            = get_term( $primary_term_id );

		if ( ! is_wp_error( $term ) && ! empty( $term ) ) {
			return $term->name;
		}

		return $primary_category;
	}

	/**
	 * Get Yoast SEO title.
	 *
	 * @param string      $title   Current title value.
	 * @param \WC_Product $product Product object.
	 * @param mixed       $config  Config object.
	 *
	 * @return string
	 */
	public function wpseo_title( $title, $product, $config ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter, VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- Hook callback signature: the arity registered with add_filter()/add_action() must be preserved even though this adapter does not read every argument.
		if ( ! self::yoast_loaded() ) {
			return $title;
		}

		$product_id = $product->get_id();

		if ( $product->is_type( 'variation' ) ) {
			$product_id = $product->get_parent_id();
		}

		$yoast_title = get_post_meta( $product_id, '_yoast_wpseo_title', true );

		if ( ! empty( $yoast_title ) && class_exists( 'WPSEO_Replace_Vars' ) ) {
			$replace_vars = new \WPSEO_Replace_Vars();
			$yoast_title  = $replace_vars->replace( $yoast_title, get_post( $product_id ) );
		}

		return ! empty( $yoast_title ) ? $yoast_title : $title;
	}

	/**
	 * Get Yoast SEO meta description.
	 *
	 * @param string      $description Current description value.
	 * @param \WC_Product $product     Product object.
	 * @param mixed       $config      Config object.
	 *
	 * @return string
	 */
	public function wpseo_metadesc( $description, $product, $config ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter, VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- Hook callback signature: the arity registered with add_filter()/add_action() must be preserved even though this adapter does not read every argument.
		if ( ! self::yoast_loaded() ) {
			return $description;
		}

		$product_id = $product->get_id();

		if ( $product->is_type( 'variation' ) ) {
			$product_id = $product->get_parent_id();
		}

		$meta_description = get_post_meta( $product_id, '_yoast_wpseo_metadesc', true );

		if ( ! empty( $meta_description ) && class_exists( 'WPSEO_Replace_Vars' ) ) {
			$replace_vars     = new \WPSEO_Replace_Vars();
			$meta_description = $replace_vars->replace( $meta_description, get_post( $product_id ) );
		}

		return ! empty( $meta_description ) ? $meta_description : $description;
	}

	/**
	 * Get Yoast canonical URL.
	 *
	 * @param string      $canonical_url Current canonical URL.
	 * @param \WC_Product $product       Product object.
	 * @param mixed       $config        Config object.
	 *
	 * @return string
	 */
	public function canonical_url( $canonical_url, $product, $config ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter, VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- Hook callback signature: the arity registered with add_filter()/add_action() must be preserved even though this adapter does not read every argument.
		if ( ! empty( $canonical_url ) ) {
			return $canonical_url;
		}

		if ( ! self::yoast_loaded() ) {
			return $canonical_url;
		}

		$product_id = $product->get_id();

		if ( $product->is_type( 'variation' ) ) {
			$product_id = $product->get_parent_id();
		}

		return get_post_meta( $product_id, '_yoast_wpseo_canonical', true );
	}
}
