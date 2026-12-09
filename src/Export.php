<?php
/**
 * CSV and JSON exports.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker;

defined( 'ABSPATH' ) || exit;

/**
 * The tracked components as CSV or JSON. No keys: only fingerprints.
 */
class Export {

	/**
	 * The report.
	 *
	 * @var Report
	 */
	private Report $report;

	/**
	 * Sets up exports.
	 *
	 * @param Report $report The report.
	 */
	public function __construct( Report $report ) {
		$this->report = $report;
	}

	/**
	 * How the JSON export is encoded.
	 */
	public const JSON_FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES;

	/**
	 * The export as a string.
	 *
	 * @param string $format csv or json.
	 * @return string
	 */
	public function render( string $format ): string {
		if ( 'json' === $format ) {
			return (string) wp_json_encode( $this->data(), self::JSON_FLAGS );
		}

		return self::csv( (array) $this->data()['components'] );
	}

	/**
	 * The full report the exports are made from: emails, URLs and notes included.
	 *
	 * @return array
	 */
	public function data(): array {
		return $this->report->build( false, true );
	}

	/**
	 * Report components as CSV.
	 *
	 * @param array[] $components Report entries.
	 * @return string
	 */
	public static function csv( array $components ): string {
		$columns = array_merge( array_diff( Report::FIELDS, array( 'sources', 'risk_signals' ) ), Report::PRIVATE_FIELDS );
		$lines   = array( self::line( $columns ) );
		foreach ( $components as $component ) {
			$cells = array();
			foreach ( $columns as $column ) {
				$value = $component[ $column ] ?? '';
				if ( 'cost' === $column && is_numeric( $value ) ) {
					$value = Details::from_minor( (int) $value, (string) ( $component['currency'] ?? '' ) );
				}
				$cells[] = is_bool( $value ) ? ( $value ? 'yes' : 'no' ) : ( is_scalar( $value ) ? (string) $value : '' );
			}
			$lines[] = self::line( $cells );
		}

		return implode( "\r\n", $lines ) . "\r\n";
	}

	/**
	 * One CSV line. Cells that a spreadsheet would run as a formula get a quote in front.
	 *
	 * @param string[] $cells Cells.
	 * @return string
	 */
	public static function line( array $cells ): string {
		return implode(
			',',
			array_map(
				static function ( string $cell ): string {
					if ( '' !== $cell && in_array( $cell[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) && ! is_numeric( $cell ) ) {
						$cell = "'" . $cell;
					}
					return '"' . str_replace( '"', '""', $cell ) . '"';
				},
				$cells
			)
		);
	}

	/**
	 * File name for a download.
	 *
	 * @param string $format csv or json.
	 * @return string
	 */
	public static function filename( string $format ): string {
		return 'licenses-' . sanitize_title( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) . '-' . gmdate( 'Y-m-d' ) . '.' . ( 'json' === $format ? 'json' : 'csv' );
	}
}
