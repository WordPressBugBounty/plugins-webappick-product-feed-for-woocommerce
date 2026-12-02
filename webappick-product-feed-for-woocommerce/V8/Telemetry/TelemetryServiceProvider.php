<?php
/**
 * TelemetryServiceProvider — Admin action tracking.
 *
 * Counts how the CTX Feed admin is used (page views, clicks, toggle/select
 * changes, text-field edits) into {prefix}ctxfeed_events, and adds the totals
 * to the existing weekly Insights report when the merchant opted in.
 *
 * Nothing here is visible to the merchant, and nothing here may break a
 * request: every hook body is wrapped, and a failure only means that nothing
 * is counted. The developer panel (Dev/DevPanel.php) is not shipped in
 * release builds and only loads with CTXFEED_DEV_PANEL and WP_DEBUG.
 *
 * Off switches: define( 'CTXFEED_DISABLE_EVENT_TRACKING', true ) or
 * add_filter( 'ctxfeed_event_tracking_enabled', '__return_false' ).
 *
 * @package    CTXFeed
 * @subpackage V8/Telemetry
 * @since      8.0.42
 */

namespace CTXFeed\V8\Telemetry;

use CTXFeed\V8\Core\Container;
use CTXFeed\V8\Core\ServiceProvider;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Telemetry module service provider.
 *
 * @since 8.0.42
 */
class TelemetryServiceProvider extends ServiceProvider {

	/**
	 * Script handle of the small tracker used on WordPress screens outside
	 * the React app.
	 *
	 * @since 8.0.42
	 * @var string
	 */
	const LITE_HANDLE = 'ctxfeed-event-tracker-lite';

	/**
	 * WordPress screens (hook suffix → page slug) where CTX Feed renders its
	 * own controls outside the React app.
	 *
	 * @since 8.0.42
	 * @var array<string,string>
	 */
	const LITE_SCREENS = array(
		'plugins.php' => 'wp-plugins',
		'index.php'   => 'wp-dashboard',
	);

	/**
	 * Storage.
	 *
	 * @since 8.0.42
	 * @var EventStore|null
	 */
	private $store;

	/**
	 * Register services.
	 *
	 * @since 8.0.42
	 *
	 * @param Container $container DI container.
	 *
	 * @return void
	 */
	public function register( Container $container ): void {
		$container->register(
			'telemetry.event_store',
			function () {
				return new EventStore();
			}
		);
	}

	/**
	 * Wire hooks. Never throws: a failure here must not stop the rest of
	 * CTX Feed from booting.
	 *
	 * @since 8.0.42
	 *
	 * @param Container $container DI container.
	 *
	 * @return void
	 */
	public function boot( Container $container ): void {
		try {
			if ( defined( 'CTXFEED_DISABLE_EVENT_TRACKING' ) && CTXFEED_DISABLE_EVENT_TRACKING ) {
				return;
			}

			$this->store = $container->resolve( 'telemetry.event_store' );
			if ( ! $this->store instanceof EventStore ) {
				return;
			}

			$endpoint = new EventsEndpoint( $this->store );
			$reporter = new EventReporter( $this->store );

			add_action( 'admin_init', array( $this, 'install' ) );
			add_action(
				'rest_api_init',
				function () use ( $endpoint ) {
					$this->quietly(
						function () use ( $endpoint ) {
							if ( self::enabled() ) {
								$endpoint->register_routes();
							}
						}
					);
				}
			);
			add_filter( 'ctxfeed_admin_localize_data', array( $this, 'localize' ), 20 );
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_lite' ) );

			// Opting out removes what was counted (see forget_on_opt_out()).
			$consent = EventReporter::sdk_slug() . '_allow_tracking';
			add_action( 'update_option_' . $consent, array( $this, 'forget_on_opt_out' ), 10, 2 );
			add_action( 'delete_option_' . $consent, array( $this, 'forget' ), 10, 0 );

			// The reporter re-checks enabled() when the weekly report is built,
			// so a filter added later (theme, mu-plugin) still applies.
			$reporter->register();

			$this->maybe_boot_dev_panel();
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Whether the merchant has allowed usage tracking (the SDK's opt-in:
	 * the setup wizard, the admin notice or Settings → "Share anonymous
	 * diagnostics"). Nothing is counted, and no table is created, before that.
	 *
	 * @since 8.0.49
	 *
	 * @return bool
	 */
	public static function allowed(): bool {
		return 'yes' === get_option( EventReporter::sdk_slug() . '_allow_tracking', 'no' );
	}

	/**
	 * Whether tracking is on: not switched off, and allowed by the merchant.
	 *
	 * @since 8.0.42
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		if ( defined( 'CTXFEED_DISABLE_EVENT_TRACKING' ) && CTXFEED_DISABLE_EVENT_TRACKING ) {
			return false;
		}
		if ( ! self::allowed() ) {
			return false;
		}

		/**
		 * Filter whether CTX Feed counts admin actions.
		 *
		 * @since 8.0.42
		 *
		 * @param bool $enabled True to count.
		 */
		return (bool) apply_filters( 'ctxfeed_event_tracking_enabled', true );
	}

	/**
	 * When the merchant turns usage tracking off, delete what was counted:
	 * counts are kept only for a site that allows them.
	 *
	 * @since 8.0.49
	 *
	 * @param mixed $old_value Previous option value.
	 * @param mixed $value     New option value.
	 * @return void
	 */
	public function forget_on_opt_out( $old_value, $value ): void {
		if ( 'yes' !== $value ) {
			$this->forget();
		}
	}

	/**
	 * Delete every stored count. Never throws.
	 *
	 * @since 8.0.49
	 *
	 * @return void
	 */
	public function forget(): void {
		$this->quietly(
			function () {
				if ( $this->store instanceof EventStore && $this->store->is_ready() ) {
					$this->store->reset();
				}
			}
		);
	}

	/**
	 * Create the table on admin requests, once tracking is on.
	 *
	 * @since 8.0.42
	 *
	 * @return void
	 */
	public function install(): void {
		$this->quietly(
			function () {
				if ( self::enabled() ) {
					$this->store->maybe_install();
				}
			}
		);
	}

	/**
	 * Tell the React tracker whether and where to send.
	 *
	 * @since 8.0.42
	 *
	 * @param mixed $data Localized data.
	 * @return mixed
	 */
	public function localize( $data ) {
		try {
			if ( is_array( $data ) ) {
				$data['event_tracking'] = $this->client_config();
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}

		return $data;
	}

	/**
	 * Enqueue the small tracker on the WordPress screens where CTX Feed
	 * renders its own controls.
	 *
	 * @since 8.0.42
	 *
	 * @param mixed $hook_suffix Current admin page.
	 * @return void
	 */
	public function enqueue_lite( $hook_suffix ): void {
		$this->quietly(
			function () use ( $hook_suffix ) {
				if ( ! is_string( $hook_suffix ) || ! isset( self::LITE_SCREENS[ $hook_suffix ] ) ) {
					return;
				}
				// phpcs:ignore WordPress.WP.Capabilities.Unknown -- manage_woocommerce is registered by WooCommerce core.
				if ( ! current_user_can( 'manage_woocommerce' ) ) {
					return;
				}

				$config = $this->client_config();
				if ( empty( $config['enabled'] ) ) {
					return;
				}

				$file = dirname( __DIR__ ) . '/Admin/js/ctx-tracker-lite.js';
				if ( ! is_readable( $file ) ) {
					return;
				}

				wp_enqueue_script(
					self::LITE_HANDLE,
					plugins_url( 'V8/Admin/js/ctx-tracker-lite.js', WOO_FEED_FREE_FILE ),
					array(),
					(string) filemtime( $file ),
					true
				);

				$config['page'] = self::LITE_SCREENS[ $hook_suffix ];
				wp_localize_script( self::LITE_HANDLE, 'ctxfeedEventTracking', $config );
			}
		);
	}

	/**
	 * Browser configuration: enabled only once the table exists, so an
	 * install that could not create it never sends a request.
	 *
	 * @since 8.0.42
	 *
	 * @return array
	 */
	private function client_config(): array {
		$ready = self::enabled() && $this->store instanceof EventStore && $this->store->is_ready();

		return array(
			'enabled'  => $ready,
			'endpoint' => $ready ? rest_url( 'ctxfeed/v8/events' ) : '',
			'nonce'    => $ready ? wp_create_nonce( 'wp_rest' ) : '',
		);
	}

	/**
	 * Load the developer panel when this is a development copy (the panel
	 * files are left out of release builds) and the developer turned it on.
	 *
	 * @since 8.0.42
	 *
	 * @return void
	 */
	private function maybe_boot_dev_panel(): void {
		if ( ! defined( 'CTXFEED_DEV_PANEL' ) || ! CTXFEED_DEV_PANEL ) {
			return;
		}
		if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
			return;
		}
		if ( ! is_readable( __DIR__ . '/Dev/DevPanel.php' ) ) {
			return;
		}
		if ( class_exists( __NAMESPACE__ . '\\Dev\\DevPanel' ) ) {
			( new Dev\DevPanel( $this->store, new EventReporter( $this->store ) ) )->register();
		}
	}

	/**
	 * Run a hook body and swallow any error.
	 *
	 * @since 8.0.42
	 *
	 * @param callable $callback Hook body.
	 * @return void
	 */
	private function quietly( callable $callback ): void {
		try {
			$callback();
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}
}
