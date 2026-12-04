<?php
/**
 * DelimitedGroupValue — a group column's value in a delimited (CSV/TSV) row.
 *
 * Google: "Don't wrap an entire group attribute with double quotes, only the
 * individual sub-attribute values" (Merchant Center Help 14998273). The
 * builder quotes the parts that need it; this marker tells CSVTemplate the
 * cell itself is a group, so TSV writes it without outer quotes (CBT-905).
 *
 * @package    CTXFeed
 * @subpackage V8/Template
 * @since      8.0.50
 */

namespace CTXFeed\V8\Template;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Group cell value, already joined and part-quoted.
 *
 * @since 8.0.50
 */
final class DelimitedGroupValue {

	/**
	 * Joined group value, e.g. `General:Range:"10:20 inches",General:Material:Titanium`.
	 *
	 * @var string
	 */
	private $value;

	/**
	 * Wrap a joined group value.
	 *
	 * @since 8.0.50
	 *
	 * @param string $value Joined group value.
	 */
	public function __construct( string $value ) {
		$this->value = $value;
	}

	/**
	 * The joined group value.
	 *
	 * @since 8.0.50
	 *
	 * @return string
	 */
	public function __toString(): string {
		return $this->value;
	}
}
