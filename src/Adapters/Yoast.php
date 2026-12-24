<?php
/**
 * Yoast SEO add-on adapter.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker\Adapters;

defined( 'ABSPATH' ) || exit;

/**
 * Yoast SEO keeps MyYoast's answer for one day in the transient
 * `wpseo_site_information`: an object with `subscriptions`, each with
 * `renewal_url`, `expiry_date` and `product` (`slug`, `version`). Read from
 * inc/class-addon-manager.php of Yoast SEO 29.2.
 *
 * A list with no subscription at all is also what Yoast stores when it cannot
 * reach MyYoast, so it does not say that a license is missing.
 */
final class Yoast extends Stored {

	public const TRANSIENT = 'wpseo_site_information';

	/**
	 * Add-on main file => subscription slug, as in WPSEO_Addon_Manager.
	 */
	private const ADDONS = array(
		'wp-seo-premium.php'    => 'yoast-seo-wordpress-premium',
		'wpseo-news.php'        => 'yoast-seo-news',
		'video-seo.php'         => 'yoast-seo-video',
		'wpseo-woocommerce.php' => 'yoast-seo-woocommerce',
		'local-seo.php'         => 'yoast-seo-local',
	);

	/**
	 * The adapter's unique id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'yoast';
	}

	/**
	 * The vendor name people see.
	 *
	 * @return string
	 */
	public function label(): string {
		return 'Yoast SEO';
	}

	/**
	 * The paid Yoast add-ons, by their main file. The free plugin is not one.
	 *
	 * @param array $component Component.
	 * @param array $signals   Detection signals.
	 * @return bool
	 */
	public function detect( array $component, array $signals ): bool {
		return 'plugin' === $component['kind'] && isset( self::ADDONS[ basename( (string) $component['file'] ) ] );
	}

	/**
	 * Reads the subscription of this add-on.
	 *
	 * @param array $component Component.
	 * @return LicenseState
	 */
	public function read( array $component ): LicenseState {
		$info = get_transient( self::TRANSIENT );
		if ( false === $info ) {
			return new LicenseState(
				array(
					'recall' => true,
					'note'   => __( 'Yoast SEO has not checked this license lately.', 'axle-license-tracker' ),
				)
			);
		}

		$list = self::prop( $info, 'subscriptions' );
		if ( ! is_array( $list ) ) {
			return self::unreadable();
		}
		if ( ! $list ) {
			return new LicenseState(
				array(
					'recall' => true,
					'note'   => __( 'Yoast SEO\'s last check listed no subscription. It also lists none when it cannot reach MyYoast.', 'axle-license-tracker' ),
				)
			);
		}

		$slug  = self::ADDONS[ basename( (string) $component['file'] ) ] ?? '';
		$known = false;
		foreach ( $list as $subscription ) {
			$product = self::prop( $subscription, 'product' );
			$found   = self::prop( $product, 'slug' );
			if ( ! is_string( $found ) ) {
				continue;
			}
			$known = true;
			if ( $found !== $slug ) {
				continue;
			}

			$stored = self::prop( $subscription, 'expiry_date' );
			$day    = self::iso_day( $stored );
			$time   = '' !== $day ? strtotime( (string) $stored ) : false;
			if ( false === $time ) {
				return self::unreadable();
			}
			$url = self::prop( $subscription, 'renewal_url' );

			return new LicenseState(
				array(
					'state'        => $time < time() ? 'expired' : 'valid',
					'expires'      => $day,
					'latest'       => self::version( self::prop( $product, 'version' ) ),
					'subscription' => is_string( $url ) && '' !== $url ? 'yoast:' . substr( md5( $url . '|' . $stored ), 0, 12 ) : '',
				)
			);
		}

		if ( ! $known ) {
			return self::unreadable();
		}

		return new LicenseState(
			array(
				'state' => 'missing',
				'note'  => __( 'Yoast SEO lists no subscription for this plugin on this site.', 'axle-license-tracker' ),
			)
		);
	}

	/**
	 * The subscription's renewal page, when it is on a Yoast address, else
	 * Yoast's own license screen.
	 *
	 * @param array $component Component.
	 * @return string
	 */
	public function license_url( array $component ): string {
		$slug = self::ADDONS[ basename( (string) $component['file'] ) ] ?? '';
		$list = self::prop( get_transient( self::TRANSIENT ), 'subscriptions' );
		foreach ( is_array( $list ) ? $list : array() as $subscription ) {
			$url = self::prop( $subscription, 'renewal_url' );
			if ( self::prop( self::prop( $subscription, 'product' ), 'slug' ) === $slug && is_string( $url ) && preg_match( '#^https://([a-z0-9\-]+\.)*(yoast\.com|yoa\.st)/#i', $url ) ) {
				return $url;
			}
		}

		return admin_url( 'admin.php?page=wpseo_licenses' );
	}
}
