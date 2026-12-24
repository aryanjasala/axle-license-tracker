<?php
/**
 * WP Rocket adapter.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker\Adapters;

defined( 'ABSPATH' ) || exit;

/**
 * WP Rocket keeps its server's answer for one day in the transient
 * `wp_rocket_customer_data` (`licence_expiration` as Unix time,
 * `has_auto_renew`, `licence->is_revoked`) and sets
 * `wp_rocket_licence_rejected` while the server refuses the license. The key
 * is `consumer_key` in `wp_rocket_settings`, else the WP_ROCKET_KEY constant.
 * Read from inc/Engine/License/API/ of WP Rocket 3.24.5.
 */
final class WpRocket extends Stored {

	/**
	 * The adapter's unique id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'wp-rocket';
	}

	/**
	 * The vendor name people see.
	 *
	 * @return string
	 */
	public function label(): string {
		return 'WP Rocket';
	}

	/**
	 * The WP Rocket plugin.
	 *
	 * @param array $component Component.
	 * @param array $signals   Detection signals.
	 * @return bool
	 */
	public function detect( array $component, array $signals ): bool {
		return self::is_plugin( $component, array( 'wp-rocket/wp-rocket.php' ) );
	}

	/**
	 * Reads the stored customer data.
	 *
	 * @param array $component Component.
	 * @return LicenseState
	 */
	public function read( array $component ): LicenseState {
		$settings = get_option( 'wp_rocket_settings', array() );
		$key      = self::prop( is_array( $settings ) ? $settings : array(), 'consumer_key', '' );
		$key      = is_string( $key ) ? trim( $key ) : '';
		if ( '' === $key && defined( 'WP_ROCKET_KEY' ) && is_string( constant( 'WP_ROCKET_KEY' ) ) ) {
			$key = trim( (string) constant( 'WP_ROCKET_KEY' ) );
		}

		$data     = get_transient( 'wp_rocket_customer_data' );
		$rejected = (bool) get_transient( 'wp_rocket_licence_rejected' );
		$fields   = array( 'key' => $key );

		if ( false !== $data ) {
			$stored = self::prop( $data, 'licence_expiration' );
			$day    = self::timestamp_day( $stored );
			if ( '' === $day && ! $rejected ) {
				return self::unreadable( $fields );
			}
			$auto                 = self::prop( $data, 'has_auto_renew' );
			$fields['expires']    = $day;
			$fields['auto_renew'] = null === $auto || ! is_scalar( $auto ) ? '' : (bool) $auto;
			$fields['state']      = '' !== $day && (int) $stored < time() ? 'expired' : 'valid';
			if ( (bool) self::prop( self::prop( $data, 'licence' ), 'is_revoked', false ) ) {
				$rejected = true;
			}
		}

		if ( $rejected ) {
			if ( 'valid' === ( $fields['state'] ?? '' ) ) {
				$fields['note'] = __( 'The vendor\'s own check disagrees with the stored expiry date.', 'axle-license-tracker' );
			} else {
				$fields['note'] = __( 'WP Rocket\'s server rejected this license.', 'axle-license-tracker' );
			}
			$fields['state'] = 'invalid';
		} elseif ( false === $data ) {
			if ( '' === $key ) {
				$fields['state'] = 'missing';
				$fields['note']  = __( 'No license key is stored.', 'axle-license-tracker' );
			} else {
				$fields['recall'] = true;
				$fields['note']   = __( 'WP Rocket has not checked this license lately.', 'axle-license-tracker' );
			}
		}

		return new LicenseState( $fields );
	}

	/**
	 * WP Rocket's settings, which show the license.
	 *
	 * @param array $component Component.
	 * @return string
	 */
	public function license_url( array $component ): string {
		return admin_url( 'options-general.php?page=wprocket' );
	}
}
