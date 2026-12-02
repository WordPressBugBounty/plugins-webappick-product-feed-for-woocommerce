<?php
/**
 * TemplateServiceProvider — Registers template module services.
 *
 * Sixth ServiceProvider in the Bootstrap registration order.
 * Binds 7 services: StreamWriter, 4 format templates, GroupedAttributeBuilder,
 * and the TemplateEngine orchestrator. During boot(), resolves templates,
 * builds format-keyed map, applies filter hook, and injects into TemplateEngine.
 *
 * @package    CTXFeed
 * @subpackage V8/Template
 * @since      8.0.0
 * @implements TMPL-FRD-8.1, TMPL-FRD-8.2
 */

namespace CTXFeed\V8\Template;

use CTXFeed\V8\Core\Container;
use CTXFeed\V8\Core\ServiceProvider;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template module service provider.
 *
 * @since 8.0.0
 */
class TemplateServiceProvider extends ServiceProvider {

	/**
	 * Register template services into the container.
	 *
	 * Services registered:
	 * - template.stream_writer: Low-level file I/O for feed output.
	 * - template.xml:           XML format template.
	 * - template.csv:           CSV format template (comma delimiter).
	 * - template.json:          JSON format template.
	 * - template.txt:           TXT format template (tab-delimited).
	 * - template.grouped_builder: GroupedAttributeBuilder for nested XML structures.
	 * - template.engine:        TemplateEngine orchestrator (populated during boot).
	 *
	 * Note: TSV is not a separate service. It is created inline during boot()
	 * as `new CSVTemplate( "\t" )` per AD-TMPL-005.
	 *
	 * @since 8.0.0
	 * @implements TMPL-FRD-8.1
	 *
	 * @param Container $container DI container.
	 *
	 * @return void
	 */
	public function register( Container $container ): void {
		$container->register(
			'template.stream_writer',
			function () {
				return new StreamWriter();
			} 
		);

		$container->register(
			'template.xml',
			function () {
				return new XMLTemplate();
			} 
		);

		$container->register(
			'template.csv',
			function () {
				return new CSVTemplate();
			} 
		);

		$container->register(
			'template.json',
			function () {
				return new JSONTemplate();
			} 
		);

		$container->register(
			'template.txt',
			function () {
				return new TXTTemplate();
			} 
		);

		$container->register(
			'template.grouped_builder',
			function () {
				return new GroupedAttributeBuilder();
			} 
		);

		// Custom Template 2 (XML) — the parser + renderer live in the Pro
		// plugin (Engine\Template\Custom2Template, CBT-644) and are bound as
		// 'template.custom2_structure' / 'template.custom2' through the
		// ctxfeed_container_bindings filter; boot() below picks the renderer
		// up when it is bound. PROD-FRD-10.6.

		// Engine is registered as placeholder; populated in boot().
		$container->register(
			'template.engine',
			function () {
				return new TemplateEngine( array() );
			} 
		);
	}

	/**
	 * Boot template services.
	 *
	 * Resolves all 4 registered templates, creates TSV inline, builds
	 * the format-keyed map, applies the `ctxfeed_template_engines` filter,
	 * and re-registers the TemplateEngine with the final map.
	 *
	 * Format map:
	 * - 'xml'  → XMLTemplate
	 * - 'csv'  → CSVTemplate (comma)
	 * - 'tsv'  → CSVTemplate (tab) — created inline per AD-TMPL-005
	 * - 'json' → JSONTemplate
	 * - 'txt'  → TXTTemplate
	 *
	 * @since 8.0.0
	 * @implements TMPL-FRD-8.2
	 * @hook ctxfeed_template_engines Filter to modify the template map.
	 *
	 * @param Container $container DI container.
	 *
	 * @return void
	 */
	public function boot( Container $container ): void {
		// Build format-keyed template map. @implements TMPL-FRD-8.2.
		$templates = array(
			'xml'  => $container->resolve( 'template.xml' ),
			'csv'  => $container->resolve( 'template.csv' ),
			'tsv'  => new CSVTemplate( "\t" ),
			'json' => $container->resolve( 'template.json' ),
			'txt'  => $container->resolve( 'template.txt' ),
		);

		/**
		 * Filter the template engine format map.
		 *
		 * Allows third-party code to add, remove, or replace format templates.
		 * All items MUST implement TemplateInterface.
		 *
		 * @since 8.0.0
		 *
		 * @param TemplateInterface[] $templates Format-keyed map of template instances.
		 */
		$templates = apply_filters( 'ctxfeed_template_engines', $templates );

		// Resolve the Custom2 renderer when the Pro plugin bound it
		// (ctxfeed_container_bindings, CBT-644). Free without Pro has no
		// renderer: TemplateEngine then refuses a custom2-family feed with a
		// clear "requires CTX Feed Pro" error instead of a wrong XML file.
		$custom2 = null;
		try {
			$custom2 = $container->resolve( 'template.custom2' );
		} catch ( \Throwable $e ) {
			$custom2 = null;
			// Pro bound the renderer but it could not be built (its class file
			// is being replaced, or failed to load): a Custom Template 2 feed
			// would fail for good. Mark the stack incomplete so feed runs wait
			// for Pro instead (CBT-807) — only for a licensed Pro: an
			// unlicensed one adds nothing to feeds and never holds them.
			if ( $container->has( 'template.custom2' ) && self::pro_licensed() && is_callable( array( '\\CTXFeed\\V8\\Bootstrap', 'mark_incomplete' ) ) ) {
				\CTXFeed\V8\Bootstrap::mark_incomplete( 'pro' );
			}
		}

		// The Custom XML renderer (Pro, CBT-579), same rules as Custom2.
		$custom_xml = null;
		try {
			$custom_xml = $container->has( 'template.custom_xml' ) ? $container->resolve( 'template.custom_xml' ) : null;
		} catch ( \Throwable $e ) {
			$custom_xml = null;
			if ( self::pro_licensed() && is_callable( array( '\\CTXFeed\\V8\\Bootstrap', 'mark_incomplete' ) ) ) {
				\CTXFeed\V8\Bootstrap::mark_incomplete( 'pro' );
			}
		}
		$custom_xml = $custom_xml instanceof TemplateInterface ? $custom_xml : null;

		// Re-register engine with final template map and optional Custom2 /
		// Custom XML routers. PROD-FRD-10.6.
		$container->register(
			'template.engine',
			function () use ( $templates, $custom2, $custom_xml ) {
				return new TemplateEngine( $templates, $custom2, $custom_xml );
			}
		);
	}

	/**
	 * Whether CTX Feed Pro is licensed (Status\ProState::licensed(): Pro's
	 * License class, or its stored licence record). If that cannot be read:
	 * true — never publish on a guess (CBT-807).
	 *
	 * @since 8.0.38
	 *
	 * @return bool
	 */
	private static function pro_licensed(): bool {
		try {
			$state = '\\CTXFeed\\V8\\Status\\ProState';

			return ! class_exists( $state ) || ! is_callable( array( $state, 'licensed' ) ) || (bool) call_user_func( array( $state, 'licensed' ) );
		} catch ( \Throwable $e ) {
			return true;
		}
	}
}
