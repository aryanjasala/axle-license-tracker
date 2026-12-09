<?php
/**
 * Tests for plugins bundled with a theme through TGM Plugin Activation.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker\Tests\Unit;

use AryanX\Axle\LicenseTracker\Bundles;
use AryanX\Axle\LicenseTracker\Store;
use Brain\Monkey\Functions;

/**
 * Covers Bundles.
 */
final class BundlesTest extends LicenseTestCase {

	/**
	 * Active theme version.
	 *
	 * @var string
	 */
	private $theme_version = '2.0';

	/**
	 * Times tgmpa_register has run in this request.
	 *
	 * @var int
	 */
	private $registered = 0;

	protected function setUp(): void {
		parent::setUp();
		$this->theme_version = '2.0';
		$this->registered    = 0;
		Functions\when( 'get_stylesheet' )->justReturn( 'big-theme' );
		Functions\when( 'wp_get_theme' )->alias(
			function () {
				$version = $this->theme_version;

				return new class( $version ) {
					/**
					 * Version.
					 *
					 * @var string
					 */
					private $version;

					public function __construct( string $version ) {
						$this->version = $version;
					}

					public function get( string $header ): string {
						return 'Version' === $header ? $this->version : 'Big Theme';
					}
				};
			}
		);
		Functions\when( 'did_action' )->alias(
			function ( $hook ) {
				return 'tgmpa_register' === $hook ? $this->registered : 0;
			}
		);
	}

	protected function tearDown(): void {
		unset( $GLOBALS['tgmpa'] );
		parent::tearDown();
	}

	/**
	 * Sets what TGMPA holds in this request.
	 *
	 * @param array $plugins TGMPA's plugin list.
	 */
	private function tgmpa( array $plugins ): void {
		$GLOBALS['tgmpa'] = (object) array( 'plugins' => $plugins );
	}

	public function test_the_list_read_in_wp_admin_is_kept_for_cron_rest_and_cli(): void {
		$store = new Store();

		// A wp-admin page: the theme registered its plugins.
		$this->registered = 1;
		$this->tgmpa(
			array(
				'slider' => array(
					'slug'   => 'slider',
					'name'   => 'Slider',
					'source' => '/themes/big-theme/plugins/slider.zip',
				),
				'forms'  => array(
					'slug'   => 'forms',
					'name'   => 'Forms',
					'source' => 'repo',
				),
			)
		);
		$this->assertSame( array( 'slider' => 'Slider' ), ( new Bundles( $store ) )->plugins() );

		// Cron, REST, WP-CLI or AJAX: TGMPA is loaded but its list is empty.
		$this->registered = 0;
		$this->tgmpa( array() );
		$store->reload();
		$this->assertSame( array( 'slider' => 'Slider' ), ( new Bundles( $store ) )->plugins() );

		// A theme update may change the list: the kept one no longer counts.
		$this->theme_version = '2.1';
		$this->assertSame( array(), ( new Bundles( $store ) )->plugins() );
	}

	public function test_an_admin_load_where_the_theme_bundles_nothing_any_more_clears_the_list(): void {
		$store            = new Store();
		$this->registered = 1;
		$this->tgmpa(
			array(
				'slider' => array(
					'slug'        => 'slider',
					'name'        => 'Slider',
					'source_type' => 'bundled',
				),
			)
		);
		( new Bundles( $store ) )->plugins();

		$this->tgmpa( array() );
		$this->assertSame( array(), ( new Bundles( $store ) )->plugins() );
		$this->registered = 0;
		$this->assertSame( array(), ( new Bundles( $store ) )->plugins() );
	}
}
