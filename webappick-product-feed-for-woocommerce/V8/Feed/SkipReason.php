<?php
/**
 * SkipReason — the feed-log reason for a product skipped on an error.
 *
 * A product is skipped when resolving it throws. When the throw came from
 * code outside CTX Feed (a theme's or another plugin's callback on one of
 * our hooks), the reason says so and gives the file and line, so the site
 * owner knows where to look. An unknown method called on the feed config
 * also gets a pointer to `$config->get()` (CBT-916, HelpScout #71280: the
 * log said only "Call to undefined method …" for a month).
 *
 * @package    CTXFeed
 * @subpackage V8/Feed
 * @since      8.0.52
 */

namespace CTXFeed\V8\Feed;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds the reason text for a skipped product.
 *
 * @since 8.0.52
 */
final class SkipReason {

	/**
	 * The reason text for an error that skipped a product.
	 *
	 * @since 8.0.52
	 *
	 * @param \Throwable $e         The error.
	 * @param array|null $own_roots Folders that are CTX Feed's own; null = the
	 *                              installed free and Pro plugin folders.
	 * @param string     $site_root Path shown files are made relative to;
	 *                              '' = ABSPATH.
	 *
	 * @return string
	 */
	public static function describe( \Throwable $e, ?array $own_roots = null, string $site_root = '' ): string {
		$reason = $e->getMessage();
		$file   = self::normalise( (string) $e->getFile() );

		if ( '' === $file || self::is_own_file( $file, null === $own_roots ? self::own_roots() : $own_roots ) ) {
			return $reason;
		}

		if ( '' === $site_root && defined( 'ABSPATH' ) ) {
			$site_root = (string) ABSPATH;
		}
		$root  = '' !== $site_root ? rtrim( self::normalise( $site_root ), '/' ) . '/' : '';
		$shown = ( '' !== $root && 0 === strpos( $file, $root ) ) ? substr( $file, strlen( $root ) ) : $file;

		$reason .= ' — thrown by code outside CTX Feed (a theme or another plugin): ' . $shown . ':' . (int) $e->getLine();

		if ( false !== strpos( $e->getMessage(), 'Call to undefined method CTXFeed\V8\Core\Config::' ) ) {
			$reason .= ". Since CTX Feed 8 the \$config passed to woo_feed_* filters is CTXFeed\\V8\\Core\\Config: read a feed setting with \$config->get( 'setting_key' ).";
		}

		return $reason;
	}

	/**
	 * The installed CTX Feed plugin folders.
	 *
	 * @return array<int,string>
	 */
	private static function own_roots(): array {
		$roots = array( dirname( __DIR__, 2 ) );
		if ( defined( 'WOO_FEED_PRO_FILE' ) ) {
			$roots[] = dirname( (string) WOO_FEED_PRO_FILE );
		}

		return $roots;
	}

	/**
	 * Whether a file sits in one of CTX Feed's folders.
	 *
	 * @param string $file  Normalised file path.
	 * @param array  $roots Folders.
	 *
	 * @return bool
	 */
	private static function is_own_file( string $file, array $roots ): bool {
		foreach ( $roots as $root ) {
			foreach ( array_unique( array( (string) $root, (string) realpath( (string) $root ) ) ) as $candidate ) {
				if ( '' === $candidate ) {
					continue;
				}
				$candidate = rtrim( self::normalise( $candidate ), '/' ) . '/';
				if ( 0 === strpos( $file, $candidate ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Forward slashes, as wp_normalize_path() writes them.
	 *
	 * @param string $path Path.
	 *
	 * @return string
	 */
	private static function normalise( string $path ): string {
		return str_replace( '\\', '/', $path );
	}
}
