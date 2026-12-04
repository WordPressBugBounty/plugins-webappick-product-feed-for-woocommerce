<?php
/**
 * TXTTemplate — Renders products as delimited text (tab by default).
 *
 * V5 parity (BUG-0078): a TXT feed honours the delimiter and enclosure the
 * merchant configured — `delimiter` 'tab' | ',' | ';' | '|' | … and
 * `enclosure` 'double' | 'single'. When an enclosure is set every field is
 * wrapped and an enclosure character inside a value is doubled (RFC 4180),
 * so a title like 22 mm (7/8") never breaks a strict TSV parser. Without an
 * enclosure the output stays raw (no wrapping, no doubling). Missing keys
 * keep the historical V8 output: tab-delimited, unenclosed.
 *
 * Used for channels that require plain text format with tab separators.
 * Array values are joined with comma before tab-delimiting.
 * Fires `ctxfeed_txt_row` filter for row extensibility.
 * Supports provider-specific end-of-record markers (e.g., Trovaprezzi's
 * `<endrecord>`) via `ctxfeed_txt_eol_marker` filter.
 *
 * @package    CTXFeed
 * @subpackage V8/Template
 * @since      8.0.0
 * @implements TMPL-FRD-7.1, TMPL-FRD-7.2, TMPL-FRD-7.3
 */

namespace CTXFeed\V8\Template;

use CTXFeed\V8\Core\Config;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tab-delimited text template.
 *
 * @since 8.0.0
 */
class TXTTemplate implements TemplateInterface {

	/**
	 * Render the TXT header.
	 *
	 * Returns attribute names separated by tabs.
	 *
	 * @since 8.0.0
	 * @implements TMPL-FRD-7.1
	 *
	 * @param Config $config Feed configuration.
	 *
	 * @return string Tab-separated header row.
	 */
	public function render_header( Config $config ): string {
		$attributes = $config->get( 'attributes', array() );

		return $this->render_columns( array_keys( $attributes ), $config );
	}

	/**
	 * Render header column names exactly like a data row: the CONFIGURED
	 * delimiter and enclosure (CBT-696 — the generator's header used the
	 * hardcoded tab of get_delimiter(), so a ";" feed got a tab header over
	 * ";" rows). Raw join, never fputcsv quoting (TMPL-FRD-4.5).
	 *
	 * @since 8.0.32
	 *
	 * @param string[] $columns Column names.
	 * @param Config   $config  Feed configuration.
	 * @return string Header line (no line terminator).
	 */
	public function render_columns( array $columns, Config $config ): string {
		$enclosure = $this->effective_enclosure( $config );

		return implode(
			$this->effective_delimiter( $config ),
			array_map(
				function ( $name ) use ( $enclosure ) {
					return $this->enclose( (string) $name, $enclosure );
				},
				$columns
			)
		);
	}

	/**
	 * Legacy tab delimiter. Not used for the TXT header since CBT-696 —
	 * FeedGenerator::build_csv_header() renders it via render_columns() so
	 * it follows the configured delimiter like the rows.
	 *
	 * @since 8.0.0
	 *
	 * @return string Tab character.
	 */
	public function get_delimiter() {
		return "\t";
	}

	/**
	 * Render a single product as a tab-delimited row.
	 *
	 * Array values are joined with comma. All values are cast to string.
	 * Applies the `ctxfeed_txt_row` filter for extensibility.
	 *
	 * @since 8.0.0
	 * @implements TMPL-FRD-7.2
	 * @hook ctxfeed_txt_row Filter to modify TXT row.
	 *
	 * @param array            $product_data Resolved product data key-value pairs.
	 * @param Config           $config       Feed configuration.
	 * @param \WC_Product|null $product      Product object (unused by TXT; part of the shared template signature).
	 *
	 * @return string Tab-separated row.
	 */
	public function render_row( array $product_data, Config $config, ?\WC_Product $product = null ): string { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- Shared template signature; XML uses $product.
		/**
		 * Filter the character that replaces a raw TAB / carriage-return /
		 * line-feed found INSIDE a field value.
		 *
		 * TXT is tab-delimited and newline-terminated, so an unescaped tab in
		 * a title/description injects a spurious column and an unescaped
		 * newline splits the record into two physical rows — the exact
		 * corruption CSV/TSV avoid via fputcsv() quoting. A single space is
		 * the safe, merchant-friendly default (most TXT specs require it).
		 * Resolved ONCE per row (not per field) to keep generation cheap.
		 *
		 * @since 8.0.0
		 *
		 * @param string $replacement Replacement string. Default ' '.
		 * @param Config $config      Feed configuration.
		 */
		$replacement = (string) apply_filters( 'ctxfeed_txt_field_replacement', ' ', $config );

		$row               = array_values( $product_data );
		$values_for_filter = $product_data;
		foreach ( $values_for_filter as $key => $value ) {
			if ( $value instanceof DelimitedGroupValue ) {
				$values_for_filter[ $key ] = (string) $value;
			}
		}
		$values = array_map(
			function ( $v ) use ( $replacement ) {
				$value = is_array( $v ) ? implode( ',', $v ) : (string) $v;

				// Strip the structural control chars so a tab/newline inside a
				// value can never be mistaken for the column/row separators.
				// "\r\n" is listed first so a CRLF collapses to ONE replacement.
				return str_replace( array( "\t", "\r\n", "\r", "\n" ), $replacement, $value );
			},
			$row
		);

		$delimiter = $this->effective_delimiter( $config );
		$enclosure = $this->effective_enclosure( $config );
		if ( '' !== $enclosure ) {
			foreach ( $values as $i => $value ) {
				// A Google group cell never gets outer quotes; its parts are
				// already quoted (Merchant Center Help 14998273, CBT-905).
				$is_group     = $row[ $i ] instanceof DelimitedGroupValue && false === strpos( $value, $delimiter );
				$values[ $i ] = $is_group ? $value : $this->enclose( $value, $enclosure );
			}
		}

		$txt = implode( $delimiter, $values );

		/**
		 * Filter a single TXT product row.
		 *
		 * @since 8.0.0
		 *
		 * @param string $txt          Tab-delimited row string.
		 * @param array  $product_data Product data key-value pairs.
		 * @param Config $config       Feed configuration.
		 */
		$txt = apply_filters( 'ctxfeed_txt_row', $txt, $values_for_filter, $config );

		// Append end-of-record marker for providers that need it (e.g., Trovaprezzi).
		$eol_marker = $this->get_eol_marker( $config );
		if ( ! empty( $eol_marker ) ) {
			$txt .= PHP_EOL . $eol_marker;
		}

		return $txt;
	}

	/**
	 * Delimiter for this TXT feed.
	 *
	 * Reads the RAW rule (not Config::get_delimiter(), whose ',' default is
	 * the CSV default): a TXT feed with no stored delimiter stays tab-delimited.
	 *
	 * @since 8.0.10
	 *
	 * @param Config $config Feed configuration.
	 * @return string One-character delimiter.
	 */
	private function effective_delimiter( Config $config ): string {
		$raw = strtolower( trim( (string) $config->get( 'delimiter', '' ) ) );
		switch ( $raw ) {
			case '':
			case 'tab':
			case "\t":
				return "\t";
			case 'comma':
				return ',';
			case 'semicolon':
				return ';';
			case 'pipe':
				return '|';
			case 'space':
				return ' ';
			default:
				return 1 === strlen( $raw ) ? $raw : "\t";
		}
	}

	/**
	 * Enclosure for this TXT feed ('' = none, the historical V8 output).
	 *
	 * Reads the RAW rule (not Config::get_enclosure(), whose 'double' default
	 * is the CSV default): only an explicitly configured enclosure wraps.
	 *
	 * @since 8.0.10
	 *
	 * @param Config $config Feed configuration.
	 * @return string Enclosure character or ''.
	 */
	private function effective_enclosure( Config $config ): string {
		$raw = strtolower( trim( (string) $config->get( 'enclosure', '' ) ) );
		switch ( $raw ) {
			case 'double':
			case '"':
				return '"';
			case 'single':
			case "'":
				return "'";
			default:
				return '';
		}
	}

	/**
	 * Wrap a value in the enclosure, doubling any enclosure char inside it.
	 *
	 * @since 8.0.10
	 *
	 * @param string $value     Field value.
	 * @param string $enclosure Enclosure character or '' for none.
	 * @return string
	 */
	private function enclose( string $value, string $enclosure ): string {
		if ( '' === $enclosure ) {
			return $value;
		}

		return $enclosure . str_replace( $enclosure, $enclosure . $enclosure, $value ) . $enclosure;
	}

	/**
	 * Get end-of-record marker from feed configuration.
	 *
	 * Reads `eolMarker` from Config (set by channel TemplateDefaults).
	 * Returns empty string when no marker is configured.
	 *
	 * @since 8.0.0
	 *
	 * @param Config $config Feed configuration.
	 *
	 * @return string End-of-record marker, or empty string if none.
	 */
	private function get_eol_marker( Config $config ): string {
		$marker = $config->get_eol_marker();

		/**
		 * Filter the end-of-record marker for TXT feeds.
		 *
		 * @since 8.0.0
		 *
		 * @param string $marker EOL marker string (empty = no marker).
		 * @param Config $config Feed configuration.
		 */
		return apply_filters( 'ctxfeed_txt_eol_marker', $marker, $config );
	}

	/**
	 * Render the TXT footer.
	 *
	 * TXT has no footer — returns empty string.
	 *
	 * @since 8.0.0
	 * @implements TMPL-FRD-7.3
	 *
	 * @param Config $config Feed configuration.
	 *
	 * @return string Empty string.
	 */
	public function render_footer( Config $config ): string { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- Shared template signature; other formats read $config.
		return '';
	}
}
