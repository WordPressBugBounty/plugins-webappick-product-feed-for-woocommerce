<?php
/**
 * NoticeProvider — aggregates the admin notices shown in the React app.
 *
 * The React admin renders its own notice slider (and a full list on the
 * System status page) instead of the wp-admin notice area, which is
 * suppressed on our screen. This provider is the single server-side source
 * of that list: it collects notices from free "sources" plus everything
 * hooked onto the `ctxfeed_notices` registry filter (Pro contributes the
 * License-Expired notice there), normalizes the shape, drops the notices the
 * current user has dismissed, and sorts them for the slider.
 *
 * Notice shape:
 *   [
 *     'id'          => 'ctxfeed_debug_disabled', // stable, unique — dismissal key
 *     'severity'    => 'error'|'warning'|'info'|'upgrade'|'success',
 *     'title'       => 'Debug logging is off',
 *     'message'     => 'Turn on error & debug logging …',
 *     'action'      => [ 'label' => 'Open settings', 'url' => '/settings', 'target' => '' ], // optional
 *                      // or [ 'label', 'rest' => 'feeds/12/split-file', 'confirm' => '…' ] — a POST
 *                      // the app sends after the user confirms (CBT-835)
 *     'dismissible' => true,   // false = pinned (e.g. License expired)
 *     'priority'    => 40,     // lower shows first; default 50
 *   ]
 *
 * @package    CTXFeed
 * @subpackage V8/Status
 * @since      8.0.0
 */

namespace CTXFeed\V8\Status;

use CTXFeed\V8\Admin\Notices;
use CTXFeed\V8\Admin\ProPlugin;
use CTXFeed\V8\Core\FeatureGate;
use CTXFeed\V8\Feed\FeedLookup;
use CTXFeed\V8\Feed\SharedFeedFile;
use CTXFeed\V8\Product\ProductTypeSupport;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Collects, normalizes, and filters the admin notices for the React app.
 *
 * @since 8.0.0
 */
class NoticeProvider {

	/**
	 * Allowed severity values.
	 *
	 * @since 8.0.0
	 * @var string[]
	 */
	const SEVERITIES = array( 'error', 'warning', 'info', 'upgrade', 'success' );

	/**
	 * Default priority when a notice omits one.
	 *
	 * @since 8.0.0
	 * @var int
	 */
	const DEFAULT_PRIORITY = 50;

	/**
	 * The Pro plugin basename — used to detect installed-but-inactive Pro so
	 * the free plugin can prompt to activate it (Pro's own code can't run then).
	 *
	 * @since 8.0.0
	 * @var string
	 */
	const PRO_BASENAME = 'webappick-product-feed-for-woocommerce-pro/webappick-product-feed-for-woocommerce-pro.php';

	/**
	 * Build the notice list for the current user.
	 *
	 * @since 8.0.0
	 *
	 * @return array List of normalized notice arrays, sorted by priority.
	 */
	public function collect(): array {
		$notices = array();

		$notices = array_merge( $notices, $this->old_pro_notice() );
		$notices = array_merge( $notices, $this->update_wait_notice() );
		$notices = array_merge( $notices, $this->outdated_pro_notice() );
		$notices = array_merge( $notices, $this->debug_logging_notice() );
		$notices = array_merge( $notices, $this->scheduler_stalled_notice() );
		$notices = array_merge( $notices, $this->pro_inactive_notice() );
		$notices = array_merge( $notices, $this->pro_integration_notices() );
		$notices = array_merge( $notices, $this->unsupported_product_types_notice() );
		$notices = array_merge( $notices, $this->shared_feed_file_notices() );
		$notices = array_merge( $notices, $this->custom2_code_review_notice() );

		/**
		 * Registry filter for admin notices shown in the React app.
		 *
		 * Pro contributes the License-Expired notice here (only Pro can read
		 * the license); extensions can add their own. Each entry follows the
		 * notice shape documented on this class.
		 *
		 * @since 8.0.0
		 *
		 * @param array $notices List of notice arrays.
		 */
		$notices = apply_filters( 'ctxfeed_notices', $notices );

		$notices = $this->normalize( $notices );
		$notices = $this->drop_dismissed( $notices );

		usort(
			$notices,
			static function ( $a, $b ) {
				return array( $a['priority'], $a['id'] ) <=> array( $b['priority'], $b['id'] );
			}
		);

		return $notices;
	}

	/**
	 * Normalize raw notices: fill defaults, coerce severity, dedupe by id.
	 *
	 * @since 8.0.0
	 *
	 * @param array $notices Raw notice arrays.
	 * @return array Normalized notices (values, keyed-dedupe applied).
	 */
	private function normalize( array $notices ): array {
		$out = array();

		foreach ( $notices as $notice ) {
			if ( empty( $notice['id'] ) ) {
				continue;
			}

			// `severity` is canonical; `type` is the legacy alias.
			$severity = '';
			if ( ! empty( $notice['severity'] ) ) {
				$severity = (string) $notice['severity'];
			} elseif ( ! empty( $notice['type'] ) ) {
				$severity = (string) $notice['type'];
			}
			if ( ! in_array( $severity, self::SEVERITIES, true ) ) {
				$severity = 'info';
			}

			$id = (string) $notice['id'];

			// Last writer wins on duplicate ids.
			$out[ $id ] = array(
				'id'          => $id,
				'severity'    => $severity,
				'type'        => $severity, // Back-compat alias.
				'title'       => isset( $notice['title'] ) ? (string) $notice['title'] : '',
				'message'     => isset( $notice['message'] ) ? (string) $notice['message'] : '',
				'action'      => $this->normalize_action( isset( $notice['action'] ) ? $notice['action'] : null ),
				'dismissible' => array_key_exists( 'dismissible', $notice ) ? (bool) $notice['dismissible'] : true,
				'priority'    => isset( $notice['priority'] ) ? (int) $notice['priority'] : self::DEFAULT_PRIORITY,
			);
		}

		return array_values( $out );
	}

	/**
	 * Normalize a notice action, or return null when incomplete.
	 *
	 * @since 8.0.0
	 *
	 * @param mixed $action Raw action value.
	 * @return array|null { label, url, target } or null.
	 */
	private function normalize_action( $action ): ?array {
		if ( ! is_array( $action ) || empty( $action['label'] ) ) {
			return null;
		}

		// A confirmed POST to one of our REST routes (CBT-835): a relative
		// path inside the ctxfeed/v8 namespace only.
		if ( ! empty( $action['rest'] ) && is_string( $action['rest'] ) && preg_match( '#^[A-Za-z0-9_/-]+$#', $action['rest'] ) ) {
			return array(
				'label'   => (string) $action['label'],
				'rest'    => ltrim( $action['rest'], '/' ),
				'confirm' => isset( $action['confirm'] ) ? (string) $action['confirm'] : '',
			);
		}

		if ( empty( $action['url'] ) ) {
			return null;
		}

		return array(
			'label'  => (string) $action['label'],
			'url'    => (string) $action['url'],
			'target' => isset( $action['target'] ) ? (string) $action['target'] : '',
		);
	}

	/**
	 * Remove notices the current user has dismissed.
	 *
	 * Non-dismissible notices (e.g. License expired) are never removed, even
	 * if their id somehow appears in the dismissed list.
	 *
	 * @since 8.0.0
	 *
	 * @param array $notices Normalized notices.
	 * @return array Notices minus this user's dismissed, dismissible ones.
	 */
	private function drop_dismissed( array $notices ): array {
		$dismissed = ( new Notices() )->get_dismissed_notice_ids();
		if ( empty( $dismissed ) ) {
			return $notices;
		}

		return array_values(
			array_filter(
				$notices,
				static function ( $notice ) use ( $dismissed ) {
					if ( empty( $notice['dismissible'] ) ) {
						return true;
					}
					return ! in_array( $notice['id'], $dismissed, true );
				}
			)
		);
	}

	/**
	 * Pinned DANGER notice when a previous-generation Pro (< 8.0.0) is active
	 * beside this V8 Free: the old Pro boots its own V5 engine, so two
	 * engines run at once and the site may break until Pro is updated
	 * (support #68928).
	 *
	 * @since 8.0.10
	 * @return array Zero or one notice.
	 */
	private function old_pro_notice(): array {
		if ( ! LegacyPro::is_active() ) {
			return array();
		}

		$action = LegacyPro::action();

		return array(
			array(
				'id'          => 'ctxfeed_old_pro_installed',
				'severity'    => 'error',
				'priority'    => 1,
				'title'       => __( 'CTX Feed Pro must be updated now', 'woo-feed' ),
				'message'     => LegacyPro::message( LegacyPro::DOWNLOAD_URL !== $action['url'] ),
				'action'      => $action,
				'dismissible' => false,
			),
		);
	}

	/**
	 * Feed runs waiting for CTX Feed Pro (or CTX Feed's own compatibility
	 * layer) to load, or one stopped after the wait cap in the last 24 h
	 * (CBT-807). Pro's own paused / boot-failure notices are hidden on CTX
	 * Feed screens, so this is where a held feed is explained.
	 *
	 * @since 8.0.38
	 * @return array Zero or one notice.
	 */
	private function update_wait_notice(): array {
		try {
			return class_exists( UpdateWaitNotice::class ) ? UpdateWaitNotice::notices() : array();
		} catch ( \Throwable $e ) {
			return array();
		}
	}

	/**
	 * Pinned ERROR notice when an active V8 Pro predates the engine migration
	 * (CBT-649): its gates are closed by ProHandshake, so every Pro feature is
	 * inactive until CTX Feed Pro is updated.
	 *
	 * @since 8.0.27
	 * @return array Zero or one notice.
	 */
	private function outdated_pro_notice(): array {
		if ( ! ProHandshake::pro_outdated() ) {
			return array();
		}

		return array(
			array(
				'id'          => 'ctxfeed_pro_outdated',
				'severity'    => 'error',
				'priority'    => 1,
				'title'       => __( 'CTX Feed Pro needs an update', 'woo-feed' ),
				'message'     => sprintf(
					/* translators: 1: installed Pro version, 2: required Pro version. */
					__( 'CTX Feed Pro %1$s is older than this version of CTX Feed. Pro features — advanced filters, dynamic attributes, attribute mapping, output commands, Custom Template 2 — stay inactive until CTX Feed Pro is updated to %2$s or newer.', 'woo-feed' ),
					ProHandshake::pro_version(),
					ProHandshake::REQUIRED_PRO_VERSION
				),
				'action'      => array(
					'label' => __( 'Update CTX Feed Pro', 'woo-feed' ),
					'url'   => LegacyPro::DOWNLOAD_URL,
				),
				'dismissible' => false,
			),
		);
	}

	/**
	 * Notice listing feeds whose code was approved by the upgrade scan.
	 *
	 * @since 8.0.42
	 *
	 * @return array
	 */
	private function custom2_code_review_notice(): array {
		$approval = '\\CTXFeed\\V8\\Feed\\Custom2CodeApproval';
		if ( ! class_exists( $approval ) || ! $approval::can_author() ) {
			return array();
		}

		$review = $approval::review();
		if ( $review['count'] < 1 ) {
			return array();
		}

		return array(
			array(
				'id'          => 'ctxfeed_custom2_code_review',
				'severity'    => 'warning',
				'priority'    => 30,
				'title'       => __( 'Please review your Custom Template 2 code', 'woo-feed' ),
				'message'     => sprintf(
					/* translators: 1: number of feeds, 2: feed names. */
					_n(
						'Only administrators can now add code blocks {( … )} to a Custom Template 2. %1$d feed already had code, so it keeps working: %2$s. Check that you recognise the code, because a Shop Manager could add it before this change.',
						'Only administrators can now add code blocks {( … )} to a Custom Template 2. %1$d feeds already had code, so they keep working: %2$s. Check that you recognise the code, because a Shop Manager could add it before this change.',
						$review['count'],
						'woo-feed'
					),
					$review['count'],
					implode( ', ', $review['feeds'] )
				),
				'action'      => array(
					'label' => __( 'Open feeds', 'woo-feed' ),
					'url'   => '/feeds',
				),
				'dismissible' => true,
			),
		);
	}

	/**
	 * Free source: warn when error/debug logging is disabled.
	 *
	 * Per-feed generation logs are always written (8.0.11+); this setting
	 * only gates the extra system diagnostics log, so the copy says that.
	 *
	 * @since 8.0.0
	 *
	 * @return array Zero or one notice.
	 */
	private function debug_logging_notice(): array {
		$settings = get_option( 'woo_feed_settings', array() );
		$enabled  = is_array( $settings )
			&& isset( $settings['enable_error_debugging'] )
			&& 'on' === $settings['enable_error_debugging'];

		if ( $enabled ) {
			return array();
		}

		return array(
			array(
				'id'          => 'ctxfeed_debug_disabled',
				'severity'    => 'warning',
				'priority'    => 40,
				'title'       => __( 'Debug logging is off', 'woo-feed' ),
				'message'     => __( 'Per-feed generation logs are always kept. Turn on error & debug logging to also capture system diagnostics on the System status page.', 'woo-feed' ),
				'action'      => array(
					'label' => __( 'Open settings', 'woo-feed' ),
					// Lands on the Debug logging switch (Settings.jsx FOCUS_TARGETS).
					'url'   => '/settings?focus=debug_logging',
				),
				'dismissible' => true,
			),
		);
	}

	/**
	 * Free source: warn when the background scheduler isn't processing feed jobs.
	 *
	 * WordPress runs feed generation through Action Scheduler, which is driven by
	 * WP-Cron. When WP-Cron is disabled (DISABLE_WP_CRON) and no real server cron
	 * hits wp-cron.php — or the loopback is blocked by a firewall/CDN — the queued
	 * batches never run and feeds stall.
	 *
	 * Trigger is a GENUINE stall (CTX Feed actions overdue by 5+ minutes), not the
	 * mere presence of DISABLE_WP_CRON — the recommended VPS/dedicated setup pairs
	 * DISABLE_WP_CRON with a real system cron, which drains the queue and leaves no
	 * backlog. Warning on that would cry wolf (see StatusEndpoint / statusChecks
	 * wpCronVerdict, which keeps the status page's check at INFO for the same
	 * reason). Feeds generated from the admin still complete — the browser-driven
	 * runner (POST /feeds/{id}/run) drives them while the tab is open — so this is
	 * a heads-up about scheduled/automatic updates, hence dismissible.
	 *
	 * @since 8.0.2
	 *
	 * @return array Zero or one notice.
	 */
	private function scheduler_stalled_notice(): array {
		if ( ! $this->scheduler_stalled() ) {
			return array();
		}

		$cron_disabled = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;

		$message = $cron_disabled
			? __( 'WordPress background tasks (WP-Cron) are disabled and queued feed jobs are not being processed. Feeds you generate from the Manage Feeds screen still finish while that tab is open, but scheduled and automatic feed updates need a real server cron.', 'woo-feed' )
			: __( 'Queued feed jobs are not being processed — the background scheduler does not appear to be running. Feeds you generate from the Manage Feeds screen still finish while that tab is open, but scheduled and automatic feed updates need a working server cron.', 'woo-feed' );

		return array(
			array(
				'id'          => 'ctxfeed_scheduler_stalled',
				'severity'    => 'warning',
				'priority'    => 25,
				'title'       => __( 'Background scheduler is disabled', 'woo-feed' ),
				'message'     => $message,
				'action'      => array(
					'label'  => __( 'Cron setup guide', 'woo-feed' ),
					'url'    => 'https://webappick.com/docs/ctx-feed/basic/how-to-setup-cron-for-auto-feed-update/',
					'target' => '_blank',
				),
				'dismissible' => true,
			),
		);
	}

	/**
	 * Whether CTX Feed's Action Scheduler queue is genuinely stalled.
	 *
	 * True when at least one CTX Feed action is PENDING and overdue by 5+ minutes
	 * — the definitive "the scheduler isn't draining our queue" signal, true
	 * regardless of the cause (WP-Cron disabled with no system cron, or a blocked
	 * loopback). Cheap: an indexed existence check (per_page 1). Never fatals — any
	 * Action Scheduler/DB hiccup resolves to "not stalled".
	 *
	 * @since 8.0.2
	 *
	 * @return bool
	 */
	private function scheduler_stalled(): bool {
		return SchedulerHealth::is_stalled();
	}

	/**
	 * Free source: one upsell per active plugin whose CTX integration is Pro-only.
	 *
	 * Skipped entirely when Pro is active — the integration then runs and there
	 * is nothing to upsell.
	 *
	 * @since 8.0.0
	 *
	 * @return array Zero or more notices.
	 */
	private function pro_integration_notices(): array {
		// Skip when Pro is present at all. Active + licensed runs the
		// integrations; installed-but-inactive (or unlicensed) is covered by the
		// "activate" notices instead of a misleading "upgrade to Pro" upsell for
		// a store that already owns Pro.
		if ( FeatureGate::is_pro() || $this->pro_installed() ) {
			return array();
		}

		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$out = array();

		foreach ( $this->pro_gated_plugins() as $path => $label ) {
			if ( ! is_plugin_active( $path ) ) {
				continue;
			}

			$slug  = sanitize_key( dirname( $path ) );
			$out[] = array(
				'id'          => 'ctxfeed_pro_integration_' . $slug,
				'severity'    => 'upgrade',
				'priority'    => 30,
				/* translators: %s: third-party plugin name. */
				'title'       => sprintf( __( '%s integration is a Pro feature', 'woo-feed' ), $label ),
				/* translators: %s: third-party plugin name. */
				'message'     => sprintf( __( '%s is active, but CTX Feed’s integration for it is only available in Pro.', 'woo-feed' ), $label ),
				'action'      => array(
					'label' => __( 'Upgrade to Pro', 'woo-feed' ),
					'url'   => '/premium',
				),
				'dismissible' => true,
			);
		}

		return $out;
	}

	/**
	 * Free stores with products of a type the free query never exports
	 * (bundle, composite, subscription, auction, custom …) get ONE upgrade
	 * notice naming the count and the types, with a "Get the Pro" action —
	 * otherwise those products vanish from every feed silently (CBT-600).
	 *
	 * Suppressed only while Pro is ACTIVE (it adds the types to the query).
	 * An installed-but-inactive Pro still skips these products, so the
	 * notice shows next to the "activate Pro" one (owner, 2026-09-16).
	 *
	 * @since 8.0.23
	 *
	 * @return array Zero or one notice.
	 */
	private function unsupported_product_types_notice(): array {
		if ( FeatureGate::is_pro() ) {
			return array();
		}

		$counts = ProductTypeSupport::unsupported_counts();
		if ( empty( $counts ) ) {
			return array();
		}

		$total = array_sum( $counts );
		$types = array();
		foreach ( $counts as $slug => $count ) {
			/* translators: 1: product type label, 2: product count. */
			$types[] = sprintf( __( '%1$s (%2$d)', 'woo-feed' ), ProductTypeSupport::label( (string) $slug ), (int) $count );
		}

		return array(
			array(
				'id'          => 'ctxfeed_unsupported_product_types',
				'severity'    => 'upgrade',
				'priority'    => 25,
				'title'       => __( 'Some products will not be added to feed', 'woo-feed' ),
				'message'     => sprintf(
					/* translators: 1: number of products, 2: comma-separated product types with counts. */
					_n(
						'Some products will not be added to feed because those are not supported by the free version of the plugin: %1$d product — %2$s.',
						'Some products will not be added to feed because those are not supported by the free version of the plugin: %1$d products — %2$s.',
						$total,
						'woo-feed'
					),
					$total,
					implode( ', ', $types )
				),
				'action'      => array(
					'label' => __( 'Get the Pro', 'woo-feed' ),
					'url'   => '/premium',
				),
				'dismissible' => true,
			),
		);
	}

	/**
	 * One warning per pair of feeds that write the SAME feed file (CBT-835):
	 * a named duplicate or import of a non-Latin feed made before 8.0.39.
	 * Each generation overwrites the other's output. The action gives the
	 * copy its own file after the user confirms. Scanned once per plugin
	 * version (and again after a delete or split), never per request.
	 *
	 * @since 8.0.40
	 *
	 * @return array Zero or more notices.
	 */
	private function shared_feed_file_notices(): array {
		if ( ! class_exists( SharedFeedFile::class ) ) {
			return array();
		}
		$version = defined( 'WOO_FEED_FREE_VERSION' ) ? (string) WOO_FEED_FREE_VERSION : '';

		// A failing lookup must never cost the user the other notices.
		try {
			$pairs = SharedFeedFile::pairs( $version );
		} catch ( \Throwable $e ) {
			return array();
		}

		$notices = array();
		foreach ( $pairs as $pair ) {
			$copy = FeedLookup::row( $pair['copy'] );
			if ( null === $copy ) {
				continue;
			}
			$copy_name     = $this->feed_display_name( $copy['option_value'], $pair['copy'] );
			$original_row  = FeedLookup::row( $pair['original'] );
			$original_name = null === $original_row ? $pair['original'] : $this->feed_display_name( $original_row['option_value'], $pair['original'] );

			$notices[] = array(
				'id'          => 'ctxfeed_shared_feed_file_' . md5( $pair['copy'] ),
				'severity'    => 'warning',
				'priority'    => 15,
				'title'       => __( 'Two feeds write the same feed file', 'woo-feed' ),
				'message'     => $copy_name === $original_name
					? sprintf(
						/* translators: %s: feed name (both feeds carry it). */
						__( 'Two feeds named "%s" were saved before version 8.0.39 and write one feed file: each update overwrites the other\'s products, and deleting either feed used to delete the file. Give the copy its own file — it gets a new feed URL, so update that URL in the channel that reads the copy. The other feed keeps its file and URL.', 'woo-feed' ),
						$copy_name
					)
					: sprintf(
						/* translators: 1: copy feed name, 2: original feed name. */
						__( '"%1$s" and "%2$s" were saved before version 8.0.39 and write one feed file: each update overwrites the other\'s products, and deleting either feed used to delete the file. Give "%1$s" its own file — it gets a new feed URL, so update that URL in the channel that reads it. "%2$s" keeps its file and URL.', 'woo-feed' ),
						$copy_name,
						$original_name
					),
				'action'      => array(
					'label'   => __( 'Give it its own file', 'woo-feed' ),
					'rest'    => 'feeds/' . FeedLookup::ref( (string) $copy['option_name'], $copy['option_id'] ) . '/split-file',
					'confirm' => sprintf(
						/* translators: %s: feed name. */
						__( 'Move "%s" to its own feed file? Its feed URL changes and the feed is generated again.', 'woo-feed' ),
						$copy_name
					),
				),
				'dismissible' => true,
			);
		}

		return $notices;
	}

	/**
	 * A feed's display name (feedrules filename) from its stored value.
	 *
	 * @since 8.0.40
	 *
	 * @param string $option_value Stored wf_feed_ value.
	 * @param string $fallback     Slug.
	 * @return string
	 */
	private function feed_display_name( string $option_value, string $fallback ): string {
		$feed = \CTXFeed\V8\Utility\Sanitizer::safe_unserialize( \CTXFeed\V8\Utility\Sanitizer::safe_unserialize( $option_value ) );
		$name = is_array( $feed ) && isset( $feed['feedrules']['filename'] ) ? trim( (string) $feed['feedrules']['filename'] ) : '';

		return '' !== $name ? $name : rawurldecode( $fallback );
	}

	/**
	 * The plugin-path → display-name map of Pro-only integrations.
	 *
	 * Seeded from the Pro CompatibilityFactory map so the free plugin can name
	 * the plugin without Pro loaded. Filterable so Pro/extensions can extend it.
	 *
	 * @since 8.0.0
	 *
	 * @return array<string,string> Plugin file path => human label.
	 */
	private function pro_gated_plugins(): array {
		$plugins = array(
			'woocommerce-currency-switcher/index.php'   => 'WOOCS Currency Switcher',
			'currency-switcher-woocommerce/currency-switcher-woocommerce.php' => 'Currency Switcher for WooCommerce',
			'woocommerce-aelia-currencyswitcher/woocommerce-aelia-currencyswitcher.php' => 'Aelia Currency Switcher',
			'woo-multi-currency/woo-multi-currency.php' => 'Woo Multi Currency',
			'sitepress-multilingual-cms/sitepress.php'  => 'WPML',
			'polylang/polylang.php'                     => 'Polylang',
			'translatepress-multilingual/index.php'     => 'TranslatePress',
			'woocommerce-subscriptions/woocommerce-subscriptions.php' => 'WooCommerce Subscriptions',
			'woocommerce-composite-products/woocommerce-composite-products.php' => 'WooCommerce Composite Products',
			'woocommerce-product-bundles/woocommerce-product-bundles.php' => 'WooCommerce Product Bundles',
			'woocommerce-germanized/woocommerce-germanized.php' => 'WooCommerce Germanized',
		);

		/**
		 * Filter the Pro-only integration plugin map.
		 *
		 * @since 8.0.0
		 *
		 * @param array<string,string> $plugins Plugin file path => human label.
		 */
		return apply_filters( 'ctxfeed_pro_gated_plugins', $plugins );
	}

	/**
	 * Free source: prompt to ACTIVATE the Pro plugin when it is installed but
	 * inactive. Pro's own code can't run to say this, so the free plugin does.
	 *
	 * @since 8.0.0
	 *
	 * @return array Zero or one notice.
	 */
	private function pro_inactive_notice(): array {
		if ( ! $this->pro_installed() || $this->pro_active() ) {
			return array();
		}

		// A raw (not HTML-escaped) URL: the notice slider puts it into the
		// href as-is, and wp_nonce_url()'s "&amp;" made the link fail with
		// "The link you followed has expired" (CBT-686). '' when the user
		// may not activate plugins — the notice then has no button.
		$activate_url = ProPlugin::activate_url( self::PRO_BASENAME );

		$notice = array(
			'id'          => 'ctxfeed_pro_inactive',
			'severity'    => 'warning',
			'priority'    => 20,
			'title'       => __( 'Activate CTX Feed Pro', 'woo-feed' ),
			'message'     => __( 'CTX Feed Pro is installed but not active. Activate it to unlock Pro features and channel integrations.', 'woo-feed' ),
			'dismissible' => false,
		);
		if ( '' !== $activate_url ) {
			$notice['action'] = array(
				'label'  => __( 'Activate CTX Feed Pro', 'woo-feed' ),
				'url'    => $activate_url,
				'target' => '_self',
			);
		}

		return array( $notice );
	}

	/**
	 * Whether the Pro plugin file is installed (active or not).
	 *
	 * @since 8.0.0
	 * @return bool
	 */
	private function pro_installed(): bool {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return array_key_exists( self::PRO_BASENAME, get_plugins() );
	}

	/**
	 * Whether the Pro plugin is active.
	 *
	 * @since 8.0.0
	 * @return bool
	 */
	private function pro_active(): bool {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return is_plugin_active( self::PRO_BASENAME );
	}
}
