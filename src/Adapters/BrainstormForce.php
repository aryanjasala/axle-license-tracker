<?php
/**
 * Brainstorm Force adapter: Astra Pro, Spectra Pro and their other paid products.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker\Adapters;

defined( 'ABSPATH' ) || exit;

/**
 * Brainstorm Force products share the option `brainstrom_products` (their
 * spelling): `plugins` and `themes`, keyed by product id, each with `template`
 * (the plugin file or theme folder), `status` (`registered` or
 * `not-registered`), `purchase_key` and `is_product_free`. Read from bsf-core
 * 1.29.11 and the license class in Spectra 2.20.10. It stores no expiry date.
 */
final class BrainstormForce extends Stored {

	public const OPTION = 'brainstrom_products';

	/**
	 * The adapter's unique id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'brainstorm';
	}

	/**
	 * The vendor name people see.
	 *
	 * @return string
	 */
	public function label(): string {
		return 'Brainstorm Force';
	}

	/**
	 * A paid product in the option, or Astra Pro, which is always paid.
	 *
	 * @param array $component Component.
	 * @param array $signals   Detection signals.
	 * @return bool
	 */
	public function detect( array $component, array $signals ): bool {
		if ( self::is_plugin( $component, array( 'astra-addon/astra-addon.php' ) ) ) {
			return true;
		}

		$entry = self::entry( self::option_value(), $component );

		return is_array( $entry ) && ! in_array( $entry['is_product_free'] ?? false, array( true, 'true', 1, '1' ), true );
	}

	/**
	 * Reads this product's entry.
	 *
	 * @param array $component Component.
	 * @return LicenseState
	 */
	public function read( array $component ): LicenseState {
		$option = self::option_value();
		$entry  = self::entry( $option, $component );

		// On a network the license screen is in network admin, which saves to the main site.
		if ( is_multisite() && ! is_main_site() && ( ! is_array( $entry ) || empty( $entry['purchase_key'] ) ) ) {
			$main = self::entry( get_blog_option( get_main_site_id(), self::OPTION, array() ), $component );
			if ( is_array( $main ) && ! empty( $main['purchase_key'] ) ) {
				$entry = $main;
			}
		}

		if ( ! is_array( $entry ) ) {
			if ( false !== $option && '' !== $option && ( ! is_array( $option ) || ( $option && ! isset( $option['plugins'] ) && ! isset( $option['themes'] ) ) ) ) {
				return self::unreadable();
			}

			return new LicenseState(
				array(
					'state' => 'missing',
					'note'  => __( 'No license key is stored.', 'axle-license-tracker' ),
				)
			);
		}

		$key    = $entry['purchase_key'] ?? '';
		$status = $entry['status'] ?? '';
		if ( ! is_string( $key ) || ! is_string( $status ) || ! in_array( $status, array( '', 'registered', 'not-registered' ), true ) ) {
			return self::unreadable();
		}

		if ( '' === trim( $key ) ) {
			return new LicenseState(
				array(
					'state' => 'missing',
					'note'  => __( 'No license key is stored.', 'axle-license-tracker' ),
				)
			);
		}

		return new LicenseState(
			array(
				'state' => 'registered' === $status ? 'valid' : 'invalid',
				'key'   => $key,
				'note'  => 'registered' === $status
					? __( 'Brainstorm Force stores no renewal date. Add it once by hand.', 'axle-license-tracker' )
					: __( 'A key is stored, but Brainstorm Force does not have it as registered.', 'axle-license-tracker' ),
			)
		);
	}

	/**
	 * Where Brainstorm Force licenses are managed.
	 *
	 * @param array $component Component.
	 * @return string
	 */
	public function license_url( array $component ): string {
		return 'https://store.brainstormforce.com/licenses/';
	}

	/**
	 * The stored option.
	 *
	 * @return mixed
	 */
	private static function option_value() {
		return get_option( self::OPTION, false );
	}

	/**
	 * The entry of a component, matched by plugin file or theme folder.
	 *
	 * @param mixed $option    Stored option.
	 * @param array $component Component.
	 * @return array|null
	 */
	private static function entry( $option, array $component ): ?array {
		$group = self::prop( is_array( $option ) ? $option : array(), 'theme' === $component['kind'] ? 'themes' : 'plugins' );
		foreach ( is_array( $group ) ? $group : array() as $entry ) {
			if ( is_array( $entry ) && isset( $entry['template'] ) && $entry['template'] === $component['file'] ) {
				return $entry;
			}
		}

		return null;
	}
}
