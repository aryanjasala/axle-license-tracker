<?php
/**
 * Tests for how a product's shortcodes and blocks are matched in content.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker\Tests\Unit;

use AryanX\Axle\LicenseTracker\Licenses;
use AryanX\Axle\LicenseTracker\Tracker;
use AryanX\Axle\LicenseTracker\Usage;
use Brain\Monkey\Functions;
use Mockery;

/**
 * A short tag does not match a longer one.
 */
final class UsagePatternsTest extends LicenseTestCase {

	public function test_a_shortcode_needs_a_delimiter_after_its_name(): void {
		$this->assertSame( array( '[form ', '[form]', '[form/' ), Usage::patterns( array( '[form' ) ) );
	}

	public function test_a_block_needs_a_space_after_its_name(): void {
		$this->assertSame( array( '<!-- wp:acme/hero ' ), Usage::patterns( array( '<!-- wp:acme/hero' ) ) );
	}

	public function test_the_patterns_do_not_match_longer_names(): void {
		$content = '[formidable id=1] and <!-- wp:acme/hero-extra /-->';
		foreach ( Usage::patterns( array( '[form', '<!-- wp:acme/hero' ) ) as $pattern ) {
			$this->assertFalse( strpos( $content, $pattern ), $pattern );
		}

		$content = 'a [form id="2"] b [form] c [form/] d <!-- wp:acme/hero {"a":1} /--> e <!-- wp:acme/hero -->';
		foreach ( Usage::patterns( array( '[form', '<!-- wp:acme/hero' ) ) as $pattern ) {
			$this->assertNotFalse( strpos( $content, $pattern ), $pattern );
		}
	}

	public function test_the_content_is_not_counted_in_a_web_request(): void {
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		$usage = Mockery::mock( Usage::class, array( Mockery::mock( Tracker::class ), new Licenses() ) )->makePartial()->shouldAllowMockingProtectedMethods();
		$usage->shouldNotReceive( 'warm' );

		$usage->count_in_background( array( 'plugin:a/a.php' => array( 'tracked' => true, 'kind' => 'plugin', 'active' => true ) ) );
	}

	public function test_cron_counts_active_tracked_plugins_only(): void {
		Functions\when( 'wp_doing_cron' )->justReturn( true );
		$usage = Mockery::mock( Usage::class, array( Mockery::mock( Tracker::class ), new Licenses() ) )->makePartial()->shouldAllowMockingProtectedMethods();
		$usage->shouldReceive( 'warm' )->once();

		$usage->count_in_background(
			array(
				'plugin:a/a.php' => array( 'tracked' => true, 'kind' => 'plugin', 'active' => true ),
				'plugin:b/b.php' => array( 'tracked' => true, 'kind' => 'plugin', 'active' => false ),
				'theme:c' => array( 'tracked' => true, 'kind' => 'theme', 'active' => true ),
				'plugin:d/d.php' => array( 'tracked' => false, 'kind' => 'plugin', 'active' => true ),
			)
		);
	}
}
