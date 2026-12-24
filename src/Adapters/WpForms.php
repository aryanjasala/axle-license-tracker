<?php
/**
 * WPForms adapter.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker\Adapters;

defined( 'ABSPATH' ) || exit;

/**
 * WPForms stores `wpforms_license` per site: `key`, `type` and the error flags
 * `is_expired`, `is_disabled`, `is_invalid`, `is_limit_reached` and
 * `is_flagged`. The WPFORMS_LICENSE_KEY constant wins over the stored key, and
 * then the option holds no key. Read from includes/functions/access.php,
 * src/Frontend/Themes/Schema.php and AdminEvents.php of WPForms Lite 2.0.6.
 * It stores no expiry date.
 */
final class WpForms extends Stored {

	/**
	 * The adapter's unique id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'wpforms';
	}

	/**
	 * The vendor name people see.
	 *
	 * @return string
	 */
	public function label(): string {
		return 'WPForms';
	}

	/**
	 * The paid WPForms plugin. Lite lives in the wpforms-lite folder.
	 *
	 * @param array $component Component.
	 * @param array $signals   Detection signals.
	 * @return bool
	 */
	public function detect( array $component, array $signals ): bool {
		return self::is_plugin( $component, array( 'wpforms/wpforms.php' ) );
	}

	/**
	 * Reads the stored license.
	 *
	 * @param array $component Component.
	 * @return LicenseState
	 */
	public function read( array $component ): LicenseState {
		$license  = get_option( 'wpforms_license', array() );
		$constant = defined( 'WPFORMS_LICENSE_KEY' ) && is_string( constant( 'WPFORMS_LICENSE_KEY' ) ) ? trim( (string) constant( 'WPFORMS_LICENSE_KEY' ) ) : '';
		if ( false === $license || null === $license || '' === $license ) {
			$license = array();
		}
		if ( ! is_array( $license ) ) {
			return self::unreadable( array( 'key' => $constant ) );
		}

		$stored = $license['key'] ?? '';
		$type   = $license['type'] ?? '';
		if ( ! is_scalar( $stored ) || ! is_scalar( $type ) ) {
			return self::unreadable( array( 'key' => $constant ) );
		}
		$key = '' !== $constant ? $constant : trim( (string) $stored );
		if ( '' === $key ) {
			return new LicenseState(
				array(
					'state' => 'missing',
					'note'  => __( 'No license key is stored.', 'axle-license-tracker' ),
				)
			);
		}

		$fields = array(
			'key'  => $key,
			'plan' => (string) $type,
		);
		foreach ( array( 'is_expired', 'is_disabled', 'is_invalid', 'is_limit_reached', 'is_flagged' ) as $flag ) {
			if ( ! empty( $license[ $flag ] ) && ! is_scalar( $license[ $flag ] ) ) {
				return self::unreadable( $fields );
			}
		}

		if ( ! empty( $license['is_expired'] ) ) {
			$fields['state'] = 'expired';
		} elseif ( ! empty( $license['is_disabled'] ) || ! empty( $license['is_invalid'] ) || ! empty( $license['is_limit_reached'] ) || ! empty( $license['is_flagged'] ) ) {
			$fields['state'] = 'invalid';
		} elseif ( '' === (string) $type ) {
			$fields['state'] = 'unknown';
			$fields['note']  = __( 'A key is stored, but WPForms has not recorded a check yet.', 'axle-license-tracker' );
		} else {
			$fields['state'] = 'valid';
			$fields['note']  = __( 'WPForms stores no renewal date. Add it once by hand.', 'axle-license-tracker' );
		}

		return new LicenseState( $fields );
	}

	/**
	 * WPForms settings, where the key is entered.
	 *
	 * @param array $component Component.
	 * @return string
	 */
	public function license_url( array $component ): string {
		return admin_url( 'admin.php?page=wpforms-settings' );
	}
}
