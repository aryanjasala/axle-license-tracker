<?php
/**
 * Tests for products whose use the content cannot show.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker\Tests\Unit;

use AryanX\Axle\LicenseTracker\Licenses;
use AryanX\Axle\LicenseTracker\Tracker;
use AryanX\Axle\LicenseTracker\Usage;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mockery;

/**
 * ACF PRO and its kind are not "unused" because no post holds a shortcode.
 */
final class UsageDataDrivenTest extends LicenseTestCase {

	private const ID = 'plugin:advanced-custom-fields-pro/acf.php';

	/**
	 * Records.
	 *
	 * @var Licenses
	 */
	private $licenses;

	protected function setUp(): void {
		parent::setUp();
		$this->licenses = new Licenses();
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', '/nonexistent/plugins' );
		}
		Functions\when( 'wp_normalize_path' )->returnArg();
		Functions\when( 'trailingslashit' )->alias(
			static function ( $value ) {
				return rtrim( (string) $value, '/' ) . '/';
			}
		);
	}

	/**
	 * A row.
	 *
	 * @param array $extra Fields to change.
	 * @return array
	 */
	private function row( array $extra = array() ): array {
		return array_merge(
			array(
				'id'      => self::ID,
				'kind'    => 'plugin',
				'file'    => 'advanced-custom-fields-pro/acf.php',
				'name'    => 'ACF PRO',
				'version' => '6.3',
				'active'  => true,
				'tracked' => true,
				'ignored' => false,
			),
			$extra
		);
	}

	public function test_the_folder_list_has_a_filter(): void {
		$this->assertTrue( Usage::data_driven( 'advanced-custom-fields-pro/acf.php' ) );
		$this->assertFalse( Usage::data_driven( 'wp-rocket/wp-rocket.php' ) );

		Filters\expectApplied( 'axle_license_tracker_usage_data_driven' )->andReturn( array( 'wp-rocket' ) );
		$this->assertTrue( Usage::data_driven( 'wp-rocket/wp-rocket.php' ) );
	}

	public function test_no_post_with_a_shortcode_is_not_quiet_for_a_data_driven_plugin(): void {
		$base = array(
			'active'     => true,
			'since'      => 0,
			'exact'      => false,
			'posts'      => 0,
			'shortcodes' => 1,
			'blocks'     => 0,
		);

		$this->assertSame( 'quiet', Usage::verdict( $base )['verdict'] );
		$facts = Usage::verdict( array_merge( $base, array( 'data' => true ) ) );
		$this->assertSame( 'unseen', $facts['verdict'] );
		$this->assertStringContainsString( 'cannot be fully seen', Usage::sentence( $facts, 'ACF PRO' ) );
		$this->assertStringNotContainsString( 'no post uses', Usage::sentence( $facts, 'ACF PRO' ) );

		// A post that does hold one still counts as use.
		$this->assertSame( 'in-use', Usage::verdict( array_merge( $base, array( 'data' => true, 'posts' => 3 ) ) )['verdict'] );
	}

	public function test_the_reminder_does_not_offer_to_let_it_lapse(): void {
		$usage = new Usage( Mockery::mock( Tracker::class ), $this->licenses );
		$this->licenses->set_meta( self::ID, Usage::MAP, array( 'version' => '6.3', 'shortcodes' => array(), 'blocks' => array() ) );

		$lines = $usage->renewal_lines( array(), $this->row( array( 'active' => false ) ) );
		$this->assertCount( 2, $lines, 'An inactive plugin keeps the lapse hint.' );

		$lines = $usage->renewal_lines( array(), $this->row() );
		$this->assertCount( 1, $lines );
		$this->assertStringNotContainsString( 'no post uses', $lines[0] );
	}

	public function test_a_front_end_only_shortcode_stays_in_the_saved_map_for_the_same_version(): void {
		$usage = new Usage( Mockery::mock( Tracker::class ), $this->licenses );
		$this->licenses->set_meta(
			self::ID,
			Usage::MAP,
			array(
				'version'    => '6.3',
				'shortcodes' => array( 'acf' ),
				'blocks'     => array(),
			)
		);

		// In wp-admin the shortcode is not registered, so owned() sees nothing.
		$map = $usage->map( $this->row() );
		$this->assertSame( array( 'acf' ), $map['shortcodes'] );
		$this->assertSame( array( 'acf' ), $this->licenses->meta( self::ID, Usage::MAP )['shortcodes'] );

		// A new version starts from what the code registers now.
		$map = $usage->map( $this->row( array( 'version' => '6.4' ) ) );
		$this->assertSame( array(), $map['shortcodes'] );
	}
}
