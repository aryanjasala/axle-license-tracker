<?php
/**
 * Shared answers for readers of values that can change shape.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker\Adapters;

defined( 'ABSPATH' ) || exit;

/**
 * What the Yoast SEO, WPForms, WP Rocket and Brainstorm Force readers share.
 * A stored value is untrusted: a shape they do not know is "could not read",
 * never a guessed date.
 */
abstract class Stored extends Base {

	/**
	 * The stored value has a shape this reader does not know.
	 *
	 * @param array $fields Fields that could still be read, such as `key`.
	 * @return LicenseState
	 */
	protected static function unreadable( array $fields = array() ): LicenseState {
		return new LicenseState(
			array_merge(
				$fields,
				array(
					'state'      => 'unknown',
					'unreadable' => true,
					'note'       => __( 'Could not read: this version stores its license in a new way.', 'axle-license-tracker' ),
				)
			)
		);
	}

	/**
	 * A Unix time as Y-m-d, only when it is a plausible license date.
	 *
	 * @param mixed $value Stored value: an integer or a string of digits.
	 * @return string Y-m-d, or '' for anything else, such as milliseconds or text.
	 */
	protected static function timestamp_day( $value ): string {
		if ( is_string( $value ) && ctype_digit( $value ) ) {
			$value = (int) $value;
		}

		// 2005 to 2100.
		return is_int( $value ) && $value >= 1104537600 && $value < 4102444800 ? gmdate( 'Y-m-d', $value ) : '';
	}

	/**
	 * The day of an ISO 8601 date or date and time, only when it is a real one.
	 *
	 * @param mixed $value Stored value.
	 * @return string Y-m-d, or ''.
	 */
	protected static function iso_day( $value ): string {
		if ( ! is_string( $value ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})(?:$|[T ]\d{2}:\d{2})/', $value, $match ) ) {
			return '';
		}

		$year = (int) $match[1];

		return $year >= 2005 && $year < 2100 && checkdate( (int) $match[2], (int) $match[3], $year ) ? substr( $value, 0, 10 ) : '';
	}

	/**
	 * A version number, or ''.
	 *
	 * @param mixed $value Stored value.
	 * @return string
	 */
	protected static function version( $value ): string {
		return is_string( $value ) && preg_match( '/^\d+(\.\d+){0,4}(-[A-Za-z0-9.]+)?$/', $value ) ? $value : '';
	}
}
