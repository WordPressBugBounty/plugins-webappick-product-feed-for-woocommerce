<?php
/**
 * TemplateEngine — Routes format string to correct template implementation.
 *
 * Accepts a format-keyed map of TemplateInterface instances via DI
 * constructor injection (no internal `new` calls). Delegates rendering
 * to the correct template based on feed config format.
 *
 * @package    CTXFeed
 * @subpackage V8/Template
 * @since      8.0.0
 * @implements TMPL-FRD-3.1, TMPL-FRD-3.2, TMPL-FRD-3.3
 */

namespace CTXFeed\V8\Template;

use CTXFeed\V8\Feed\PermanentBatchFailure;

use CTXFeed\V8\Core\Config;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template engine with DI-injected format map.
 *
 * @since 8.0.0
 */
class TemplateEngine {

	/**
	 * Merchant providers that opt into the user-supplied
	 * `feed_config_custom2` template (V5 grouping; verbatim).
	 *
	 * @since 8.0.0
	 * @var string[]
	 */
	private const CUSTOM2_PROVIDERS = array( 'custom2', 'admarkt', 'yandex_xml', 'glami' );

	/**
	 * The Custom XML node-tree template (CBT-579): XML only, Pro renderer.
	 */
	public const CUSTOM_XML_PROVIDER = 'custom_xml';

	/**
	 * Format-keyed map of template instances.
	 *
	 * @since 8.0.0
	 * @var TemplateInterface[]
	 */
	private $templates;

	/**
	 * Optional Custom Template 2 (XML) renderer. When set AND the feed's
	 * provider is one of CUSTOM2_PROVIDERS AND feedType is xml, the engine
	 * routes to this template instead of the default xml entry. Optional
	 * so older tests / wiring still construct cleanly. PROD-FRD-10.6.
	 *
	 * @since 8.0.0
	 * @var TemplateInterface|null
	 */
	private $custom2_template;

	/**
	 * Optional Custom XML renderer (Pro, CBT-579), used for every
	 * `custom_xml` feed.
	 *
	 * @since 8.1.0
	 * @var TemplateInterface|null
	 */
	private $custom_xml_template;

	/**
	 * Construct TemplateEngine with DI-injected format map.
	 *
	 * Templates SHALL NOT be instantiated internally.
	 * The format map is built by TemplateServiceProvider::boot().
	 *
	 * @since 8.0.0
	 * @implements TMPL-FRD-3.1
	 *
	 * @param array                  $templates        Format-keyed map of TemplateInterface instances.
	 * @param TemplateInterface|null $custom2_template    Optional Custom Template 2 (XML) renderer.
	 * @param TemplateInterface|null $custom_xml_template Optional Custom XML renderer (CBT-579).
	 */
	public function __construct( array $templates, ?TemplateInterface $custom2_template = null, ?TemplateInterface $custom_xml_template = null ) {
		$this->templates           = $templates;
		$this->custom2_template    = $custom2_template;
		$this->custom_xml_template = $custom_xml_template;
	}

	/**
	 * Get the template for a specific format.
	 *
	 * When the format is `xml`, the optional Custom2 renderer is wired,
	 * AND the feed's provider is one of {custom2, admarkt, yandex_xml,
	 * glami}, this returns the Custom2 renderer instead of the default
	 * xml entry. This way existing callers (FeedGenerator) get the right
	 * template just by checking format — no provider-aware code needed
	 * at the call site. PROD-FRD-10.6.
	 *
	 * @since 8.0.0
	 * @implements TMPL-FRD-3.2
	 *
	 * @param string      $format Feed format string (xml/csv/tsv/json/txt).
	 * @param Config|null $config Optional feed config. Required for the
	 *                            Custom2 routing decision; when null, the
	 *                            default xml template is returned.
	 *
	 * @return TemplateInterface Template instance for the requested format.
	 *
	 * @throws UnsupportedTemplateFormat If the format is not supported (an \InvalidArgumentException; permanent, CBT-659).
	 * @throws PermanentBatchFailure     If a custom2-family feed is requested and no Pro renderer is bound (a \RuntimeException; CBT-644, permanent CBT-659).
	 */
	public function get_template( $format, ?Config $config = null ) {
		$format = strtolower( $format );

		// V5→V8 upgrade safety: XLS/XLSX were selectable historically but the
		// V8 engine has no spreadsheet writer. Rather than fatally throwing on
		// an existing feed still stored with feedType='xls'/'xlsx' (which also
		// left a 0-byte file and — before the lock fix — froze the whole site),
		// fall back to CSV, the closest tabular format. New feeds can no longer
		// select these (removed from DropdownRegistry::get_file_types()).
		if ( 'xls' === $format || 'xlsx' === $format ) {
			$format = 'csv';
		}

		// Custom XML (CBT-579): the node tree is the whole document — only the
		// Pro renderer can write it, and only as XML. Either missing is
		// permanent for the feed as configured (CBT-659).
		if ( null !== $config && self::CUSTOM_XML_PROVIDER === self::provider_of( $config ) ) {
			if ( 'xml' !== $format ) {
				throw new PermanentBatchFailure( 'CTXFeed: Custom XML feeds are XML only.' );
			}
			if ( null === $this->custom_xml_template ) {
				throw new PermanentBatchFailure( 'CTXFeed: Custom XML requires the CTX Feed Pro plugin to be active.' );
			}
			return $this->custom_xml_template;
		}

		if ( 'xml' === $format && null !== $config ) {
			$provider = '';
			if ( method_exists( $config, 'get_provider' ) ) {
				$provider = (string) $config->get_provider();
			}
			if ( '' === $provider ) {
				$provider = (string) $config->get( 'provider', '' );
			}
			if ( in_array( $provider, self::CUSTOM2_PROVIDERS, true ) ) {
				if ( null !== $this->custom2_template ) {
					return $this->custom2_template;
				}
				// The renderer is a Pro engine (CBT-644). Refuse loudly rather
				// than render the generic XML template for a custom2 feed.
				// Permanent for the feed as configured — the batch retry must
				// not halve its way through five attempts (CBT-659).
				throw new PermanentBatchFailure(
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Message is consumed by the feed logger/WP_Error chain, never rendered as HTML.
					sprintf( 'CTXFeed: Custom Template 2 (%s) requires the CTX Feed Pro plugin to be active.', $provider )
				);
			}
		}

		if ( ! isset( $this->templates[ $format ] ) ) {
			// A format nobody registered is a configuration error, not a
			// batch-size problem (CBT-659). \InvalidArgumentException is kept
			// as the parent for callers that catch it.
			throw new UnsupportedTemplateFormat(
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Message is consumed by the feed logger/WP_Error chain, never rendered as HTML.
				sprintf( 'CTXFeed: Unsupported template format: %s', $format )
			);
		}

		return $this->templates[ $format ];
	}

	/**
	 * The feed's provider slug.
	 *
	 * @param Config $config Feed configuration.
	 * @return string
	 */
	private static function provider_of( Config $config ): string {
		$provider = method_exists( $config, 'get_provider' ) ? (string) $config->get_provider() : '';

		return '' !== $provider ? $provider : (string) $config->get( 'provider', '' );
	}

	/**
	 * Render a single product row using the config-driven format.
	 *
	 * Reads the format from config, gets the correct template (with
	 * Custom2 routing), and delegates rendering. Optional product
	 * argument is forwarded so the Custom2 renderer can walk
	 * sub-loops (variations/images/categories) — other templates
	 * ignore it.
	 *
	 * @since 8.0.0
	 * @implements TMPL-FRD-3.3
	 *
	 * @param array            $product_data Resolved product data key-value pairs.
	 * @param Config           $config       Feed configuration.
	 * @param \WC_Product|null $product      Optional live product instance.
	 *
	 * @return string Rendered row content.
	 */
	public function render_row( array $product_data, Config $config, ?\WC_Product $product = null ) {
		$template = $this->get_template( $config->get( 'feedType', 'xml' ), $config );

		return $template->render_row( $product_data, $config, $product );
	}
}
