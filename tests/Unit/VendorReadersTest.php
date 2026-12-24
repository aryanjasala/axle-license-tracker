<?php
/**
 * Tests for the Yoast SEO, WPForms, WP Rocket and Brainstorm Force readers.
 *
 * The fixtures copy the shapes in each vendor's public source:
 * Yoast SEO 29.2 (inc/class-addon-manager.php), WPForms Lite 2.0.6
 * (includes/functions/access.php, src/Frontend/Themes/Schema.php),
 * WP Rocket 3.24.5 (inc/Engine/License/API/), bsf-core 1.29.11 and the
 * license class in Spectra 2.20.10. No paid copy was used.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker\Tests\Unit;

use AryanX\Axle\LicenseTracker\Adapters\BrainstormForce;
use AryanX\Axle\LicenseTracker\Bundles;
use AryanX\Axle\LicenseTracker\Classifier;
use AryanX\Axle\LicenseTracker\Details;
use AryanX\Axle\LicenseTracker\Adapters\WpForms;
use AryanX\Axle\LicenseTracker\Adapters\WpRocket;
use AryanX\Axle\LicenseTracker\Adapters\Yoast;
use AryanX\Axle\LicenseTracker\Fingerprint;
use AryanX\Axle\LicenseTracker\Forecast;
use AryanX\Axle\LicenseTracker\Inventory;
use AryanX\Axle\LicenseTracker\Licenses;
use AryanX\Axle\LicenseTracker\Readings;
use AryanX\Axle\LicenseTracker\Registry;
use AryanX\Axle\LicenseTracker\Scanner;
use AryanX\Axle\LicenseTracker\Settings;
use AryanX\Axle\LicenseTracker\Store;
use AryanX\Axle\LicenseTracker\Tracker;
use AryanX\Axle\LicenseTracker\Updates;
use AryanX\Axle\LicenseTracker\Vendors;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mockery;

/**
 * Covers the four readers, the last good reading and counting a plan once.
 */
final class VendorReadersTest extends LicenseTestCase {

	private const ROCKET_KEY = 'a1b2c3d4';
	private const FORMS_KEY  = 'wpforms-0123456789abcdef';
	private const BSF_KEY    = '0123456789abcdef0123456789abcdef';

	/**
	 * A Yoast subscription as map_subscription() stores it.
	 *
	 * @param string $slug   Product slug.
	 * @param mixed  $expiry Expiry as stored.
	 * @param string $url    Renewal URL.
	 * @return object
	 */
	private static function subscription( string $slug, $expiry, string $url = 'https://my.yoast.com/renew/1' ) {
		return (object) array(
			'renewal_url' => $url,
			'expiry_date' => $expiry,
			'product'     => (object) array(
				'version' => '29.3',
				'name'    => 'Yoast SEO Premium',
				'slug'    => $slug,
			),
		);
	}

	private function yoast_information( array $subscriptions ): void {
		$this->transients['wpseo_site_information'] = (object) array(
			'url'           => 'https://example.com',
			'subscriptions' => $subscriptions,
		);
	}

	public function test_yoast_reads_state_expiry_version_and_link_by_plugin_file(): void {
		$component = $this->plugin( 'wordpress-seo-premium/wp-seo-premium.php' );
		$adapter   = new Yoast();
		$this->assertTrue( $adapter->detect( $component, array() ) );
		$this->assertFalse( $adapter->detect( $this->plugin( 'wordpress-seo/wp-seo.php' ), array() ) );

		$this->yoast_information( array( self::subscription( 'yoast-seo-wordpress-premium', '2099-03-04T00:00:00.000Z' ) ) );
		$state = $adapter->read( $component );
		$this->assertSame( array( 'valid', '2099-03-04', '29.3' ), array( $state->state, $state->expires, $state->latest ) );
		$this->assertStringStartsWith( 'yoast:', $state->subscription );
		$this->assertSame( 'https://my.yoast.com/renew/1', $adapter->license_url( $component ) );

		$this->yoast_information( array( self::subscription( 'yoast-seo-wordpress-premium', '2020-03-04T00:00:00.000Z', 'https://evil.test/' ) ) );
		$this->assertSame( 'expired', $adapter->read( $component )->state );
		$this->assertSame( 'https://example.com/wp-admin/admin.php?page=wpseo_licenses', $adapter->license_url( $component ) );

		$this->yoast_information( array( self::subscription( 'yoast-seo-news', '2099-03-04T00:00:00.000Z' ) ) );
		$this->assertSame( 'missing', $adapter->read( $component )->state );
	}

	public function test_yoast_odd_shapes_say_could_not_read_and_never_give_a_date(): void {
		$component = $this->plugin( 'wordpress-seo-premium/wp-seo-premium.php' );
		$slug      = 'yoast-seo-wordpress-premium';
		$values    = array(
			'a string',
			(object) array( 'subscriptions' => 'none' ),
			(object) array( 'subscriptions' => array( 'x' ) ),
			(object) array( 'subscriptions' => array( self::subscription( $slug, 'next year' ) ) ),
			(object) array( 'subscriptions' => array( self::subscription( $slug, 1893456000 ) ) ),
			(object) array( 'subscriptions' => array( self::subscription( $slug, '' ) ) ),
			(object) array( 'subscriptions' => array( self::subscription( $slug, '2099-02-30T00:00:00Z' ) ) ),
			(object) array( 'subscriptions' => array( self::subscription( $slug, array() ) ) ),
		);
		foreach ( $values as $value ) {
			$this->transients['wpseo_site_information'] = $value;
			$state                                      = ( new Yoast() )->read( $component );
			$this->assertSame( array( true, 'unknown', '' ), array( $state->unreadable, $state->state, $state->expires ) );
			$this->assertStringContainsString( 'Could not read', $state->note );
		}
	}

	public function test_yoast_without_an_answer_is_not_checked_lately_and_never_expired(): void {
		$component = $this->plugin( 'wordpress-seo-premium/wp-seo-premium.php' );
		foreach ( array( false, (object) array( 'subscriptions' => array() ) ) as $value ) {
			$this->transients['wpseo_site_information'] = $value;
			$state                                      = ( new Yoast() )->read( $component );
			$this->assertSame( array( 'unknown', true ), array( $state->state, $state->recall ) );
		}
	}

	public function test_wpforms_reads_flags_plan_and_only_a_fingerprint_of_the_key(): void {
		$component = $this->plugin( 'wpforms/wpforms.php' );
		$adapter   = new WpForms();
		$this->assertTrue( $adapter->detect( $component, array() ) );
		$this->assertFalse( $adapter->detect( $this->plugin( 'wpforms-lite/wpforms.php' ), array() ) );
		$this->assertSame( 'missing', $adapter->read( $component )->state );

		$license                          = array(
			'key'         => self::FORMS_KEY,
			'type'        => 'pro',
			'is_expired'  => false,
			'is_disabled' => false,
			'is_invalid'  => false,
		);
		$this->options['wpforms_license'] = $license;
		$state                            = $adapter->read( $component );
		$this->assertSame( array( 'valid', '', 'pro', Fingerprint::of( self::FORMS_KEY ) ), array( $state->state, $state->expires, $state->plan, $state->fingerprint ) );
		$this->assertStringNotContainsString( self::FORMS_KEY, (string) json_encode( $state->to_array() ) );

		foreach ( array(
			'is_expired'       => 'expired',
			'is_disabled'      => 'invalid',
			'is_invalid'       => 'invalid',
			'is_limit_reached' => 'invalid',
			'is_flagged'       => 'invalid',
		) as $flag => $expected ) {
			$this->options['wpforms_license'] = array_merge( $license, array( $flag => true ) );
			$this->assertSame( $expected, $adapter->read( $component )->state, $flag );
		}

		$this->options['wpforms_license'] = array( 'key' => self::FORMS_KEY );
		$this->assertSame( 'unknown', $adapter->read( $component )->state );

		foreach ( array( 'serialized?', array( 'key' => array( 'x' ) ), array_merge( $license, array( 'is_expired' => array( 1 ) ) ) ) as $odd ) {
			$this->options['wpforms_license'] = $odd;
			$this->assertTrue( $adapter->read( $component )->unreadable );
		}
	}

	/**
	 * A WPFORMS_LICENSE_KEY constant wins, and the option then holds no key.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_wpforms_constant_wins_over_the_option(): void {
		define( 'WPFORMS_LICENSE_KEY', 'from-wp-config-99999999' );
		$this->options['wpforms_license'] = array( 'type' => 'elite' );

		$state = ( new WpForms() )->read( $this->plugin( 'wpforms/wpforms.php' ) );

		$this->assertSame( array( 'valid', Fingerprint::of( 'from-wp-config-99999999' ) ), array( $state->state, $state->fingerprint ) );
	}

	public function test_wp_rocket_reads_expiry_auto_renew_and_the_rejection(): void {
		$component = $this->plugin( 'wp-rocket/wp-rocket.php' );
		$adapter   = new WpRocket();
		$this->assertTrue( $adapter->detect( $component, array() ) );
		$this->assertSame( 'missing', $adapter->read( $component )->state );

		$this->options['wp_rocket_settings'] = array(
			'consumer_key'   => self::ROCKET_KEY,
			'consumer_email' => 'owner@example.com',
		);
		$lately                              = $adapter->read( $component );
		$this->assertSame( array( 'unknown', true ), array( $lately->state, $lately->recall ) );

		$future                                        = gmmktime( 12, 0, 0, 5, 6, 2099 );
		$data                                          = (object) array(
			'licence_account'    => 1,
			'licence_expiration' => $future,
			'has_auto_renew'     => true,
		);
		$this->transients['wp_rocket_customer_data']   = $data;
		$state                                         = $adapter->read( $component );
		$this->assertSame( array( 'valid', '2099-05-06', 'yes' ), array( $state->state, $state->expires, $state->auto_renew ) );
		$this->assertSame( Fingerprint::of( self::ROCKET_KEY ), $state->fingerprint );
		$this->assertStringNotContainsString( 'owner@example.com', (string) json_encode( $state->to_array() ) );

		$this->transients['wp_rocket_licence_rejected'] = 1;
		$state                                          = $adapter->read( $component );
		$this->assertSame( 'invalid', $state->state );
		$this->assertStringContainsString( 'disagrees', $state->note );
		unset( $this->transients['wp_rocket_licence_rejected'] );

		$data->licence_expiration = gmmktime( 0, 0, 0, 1, 1, 2020 );
		$this->assertSame( 'expired', $adapter->read( $component )->state );

		foreach ( array( null, 'soon', $future * 1000, 0, array( 1 ) ) as $odd ) {
			$data->licence_expiration = $odd;
			$state                    = $adapter->read( $component );
			$this->assertSame( array( true, '', 'unknown' ), array( $state->unreadable, $state->expires, $state->state ) );
		}
		$this->transients['wp_rocket_customer_data'] = 'html error page';
		$this->assertTrue( $adapter->read( $component )->unreadable );
	}

	/**
	 * The brainstrom_products option as init_bsf_core() and a license activation write it.
	 *
	 * @param array $entry Fields to change on the Astra Pro entry.
	 * @return array
	 */
	private static function products( array $entry = array() ): array {
		return array(
			'plugins' => array(
				'astra-addon'     => array_merge(
					array(
						'template'     => 'astra-addon/astra-addon.php',
						'type'         => 'plugin',
						'id'           => 'astra-addon',
						'status'       => 'registered',
						'purchase_key' => self::BSF_KEY,
					),
					$entry
				),
				'astra-pro-sites' => array(),
				'free-thing'      => array(
					'template'        => 'free-thing/free-thing.php',
					'is_product_free' => 'true',
				),
			),
			'themes'  => array(),
		);
	}

	public function test_brainstorm_matches_by_plugin_file_and_reads_the_status(): void {
		$component = $this->plugin( 'astra-addon/astra-addon.php' );
		$adapter   = new BrainstormForce();
		$this->assertFalse( $adapter->detect( $this->plugin( 'spectra-pro/spectra-pro.php' ), array() ) );

		$this->options['brainstrom_products'] = self::products();
		$this->assertTrue( $adapter->detect( $component, array() ) );
		$this->assertFalse( $adapter->detect( $this->plugin( 'free-thing/free-thing.php' ), array() ) );
		$state = $adapter->read( $component );
		$this->assertSame( array( 'valid', '', Fingerprint::of( self::BSF_KEY ) ), array( $state->state, $state->expires, $state->fingerprint ) );
		$this->assertStringNotContainsString( self::BSF_KEY, (string) json_encode( $state->to_array() ) );

		$this->options['brainstrom_products'] = self::products( array( 'status' => 'not-registered' ) );
		$this->assertSame( 'invalid', $adapter->read( $component )->state );
		$this->options['brainstrom_products'] = self::products( array( 'purchase_key' => '' ) );
		$this->assertSame( 'missing', $adapter->read( $component )->state );

		foreach ( array( 'text', array( 'other' => 1 ), self::products( array( 'status' => 'active' ) ), self::products( array( 'purchase_key' => array() ) ) ) as $odd ) {
			$this->options['brainstrom_products'] = $odd;
			$this->assertTrue( $adapter->read( $component )->unreadable );
		}
	}

	public function test_brainstorm_on_a_network_falls_back_to_the_main_site(): void {
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'is_main_site' )->justReturn( false );
		Functions\when( 'get_main_site_id' )->justReturn( 1 );
		Functions\when( 'get_blog_option' )->justReturn( self::products() );
		$this->options['brainstrom_products'] = self::products( array( 'purchase_key' => '', 'status' => '' ) );

		$this->assertSame( 'valid', ( new BrainstormForce() )->read( $this->plugin( 'astra-addon/astra-addon.php' ) )->state );
	}

	public function test_the_last_good_reading_stands_in_and_a_passed_date_is_not_expired(): void {
		$component = $this->plugin( 'wordpress-seo-premium/wp-seo-premium.php' );
		$licenses  = new Licenses();
		$readings  = new Readings( $licenses );

		$this->yoast_information( array( self::subscription( 'yoast-seo-wordpress-premium', '2099-03-04T00:00:00Z' ) ) );
		$readings->read( new Yoast(), $component );
		$readings->remember( $component['id'] );

		unset( $this->transients['wpseo_site_information'] );
		$license = $readings->read( new Yoast(), $component );
		$this->assertSame( array( 'valid', '2099-03-04', true ), array( $license['state'], $license['expires'], $license['stale'] ) );
		$this->assertGreaterThan( 0, $license['checked'] );

		$licenses->set_meta(
			$component['id'],
			Readings::META,
			array(
				'adapter' => 'yoast',
				'state'   => 'valid',
				'expires' => '2020-01-01',
				'at'      => 1700000000,
			)
		);
		$license = $readings->read( new Yoast(), $component );
		$this->assertSame( array( 'unknown', '2020-01-01' ), array( $license['state'], $license['expires'] ) );

		// A shape it cannot read never falls back to an old date.
		$this->transients['wpseo_site_information'] = 'new way';
		Actions\expectDone( 'axle_license_tracker_reading_unreadable' )->once()->with( 'yoast', $component );
		$this->assertSame( '', $readings->read( new Yoast(), $component )['expires'] );
		$readings->read( new Yoast(), $component );
	}

	public function test_the_reading_filter_cannot_put_a_key_in_the_fingerprint(): void {
		Filters\expectApplied( 'axle_license_tracker_reading' )->once()->andReturnUsing(
			static function ( array $license ): array {
				$license['fingerprint'] = 'sk_the_whole_key_123456';
				$license['state']       = 'bogus';
				return $license;
			}
		);
		$this->options['wpforms_license'] = array(
			'key'  => self::FORMS_KEY,
			'type' => 'pro',
		);

		$license = ( new Readings( new Licenses() ) )->read( new WpForms(), $this->plugin( 'wpforms/wpforms.php' ) );

		$this->assertSame( array( 'unknown', '' ), array( $license['state'], $license['fingerprint'] ) );
	}

	public function test_one_plan_over_several_plugins_is_counted_once(): void {
		$row  = array(
			'id'           => 'plugin:a',
			'name'         => 'Premium',
			'tracked'      => true,
			'ignored'      => false,
			'type'         => 'premium',
			'state'        => 'valid',
			'risk'         => 'ok',
			'subscription' => 'yoast:abc',
			'cost'         => 9900,
			'currency'     => 'USD',
			'cycle'        => 'yearly',
			'cost_shared'  => false,
			'shared_with'  => '',
			'vendor'       => 'Yoast SEO',
			'renewal'      => '2099-03-04',
			'auto_renew'   => '',
		);
		$rows = Tracker::share_costs(
			array(
				'plugin:a' => $row,
				'plugin:b' => array_merge( $row, array( 'id' => 'plugin:b', 'name' => 'News', 'cost' => null, 'currency' => '' ) ),
				'plugin:c' => array_merge( $row, array( 'id' => 'plugin:c', 'name' => 'Video' ) ),
				'plugin:d' => array_merge( $row, array( 'id' => 'plugin:d', 'name' => 'Own price', 'cost' => 100 ) ),
			)
		);

		$this->assertSame( array( false, true, true, false ), array_values( array_column( $rows, 'cost_shared' ) ) );
		$this->assertSame( 'Premium', $rows['plugin:b']['shared_with'] );
		$this->assertSame( array( 'USD' => 10000 ), Tracker::totals( $rows )['costs'] );

		$forecast = Forecast::build( $rows, '2099-01-01' );
		$this->assertSame( array( 'USD' => 10000 ), $forecast['totals'] );
		$this->assertSame( array(), $forecast['unknown_cost'] );
	}

	public function test_a_row_says_where_it_was_read_and_who_typed_the_date(): void {
		Functions\when( 'wp_get_theme' )->justReturn( null );
		$component                        = $this->plugin( 'wpforms/wpforms.php' );
		$this->options['wpforms_license'] = array(
			'key'  => self::FORMS_KEY,
			'type' => 'pro',
		);
		$licenses                         = new Licenses();
		$store                            = new Store();
		$inventory                        = Mockery::mock( Inventory::class );
		$inventory->shouldReceive( 'all' )->andReturn( array( $component['id'] => $component ) );
		$inventory->shouldReceive( 'flush' );
		$bundles = Mockery::mock( Bundles::class );
		$bundles->shouldReceive( 'plugins' )->andReturn( array() );
		$bundles->shouldReceive( 'theme_name' )->andReturn( '' );
		$updates  = new Updates( $store );
		$scanner  = new Scanner( $store, $inventory );
		$registry = new Registry();
		$vendors  = new Vendors();
		$tracker  = new Tracker( $inventory, $store, $updates, $scanner, new Classifier( $updates, $scanner, $vendors, $registry ), $registry, $vendors, $licenses, $bundles, new Settings() );

		$row = $tracker->sync()[ $component['id'] ];
		$this->assertSame( array( 'premium', 'WPForms', 'valid', 'pro', 'Read from WPForms', '' ), array( $row['type'], $row['vendor'], $row['state'], $row['plan'], $row['read_from'], $row['typed_by'] ) );
		$this->assertSame( 'detected', $row['sources']['plan'] );
		$this->assertStringNotContainsString( self::FORMS_KEY, (string) json_encode( array( $tracker->rows(), $this->meta ) ) );

		( new Details( $licenses ) )->save( $row, array( 'renewal' => '2099-01-01' ), 1 );
		$tracker->flush();
		$row = $tracker->row( $component['id'] );
		$this->assertSame( array( 'Mia', 'Read from WPForms' ), array( $row['typed_by'], $row['read_from'] ) );

		// The vendor's flag wins over the later date a person typed, and the row says so.
		$this->options['wpforms_license']['is_expired'] = true;
		$tracker->flush();
		$row = $tracker->row( $component['id'] );
		$this->assertSame( 'expired', $row['state'] );
		$this->assertStringContainsString( 'disagrees', $row['state_note'] );
	}
}
