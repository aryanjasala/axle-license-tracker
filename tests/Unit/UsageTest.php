<?php
/**
 * Tests for "still worth renewing".
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker\Tests\Unit;

use AryanX\Axle\LicenseTracker\Licenses;
use AryanX\Axle\LicenseTracker\Tracker;
use AryanX\Axle\LicenseTracker\Usage;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Mockery;

/**
 * Covers Usage.
 */
final class UsageTest extends LicenseTestCase {

	private const ID = 'plugin:wp-rocket/wp-rocket.php';

	/**
	 * Records.
	 *
	 * @var Licenses
	 */
	private $licenses;

	protected function setUp(): void {
		parent::setUp();
		$this->licenses = new Licenses();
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
				'file'    => 'wp-rocket/wp-rocket.php',
				'name'    => 'WP Rocket',
				'version' => '3.15',
				'active'  => true,
				'tracked' => true,
				'ignored' => false,
			),
			$extra
		);
	}

	public function test_verdict_follows_activity_and_content(): void {
		$base = array(
			'active'     => true,
			'since'      => 0,
			'exact'      => false,
			'shortcodes' => 0,
			'blocks'     => 0,
		);

		$this->assertSame( 'inactive', Usage::verdict( array_merge( $base, array( 'active' => false, 'posts' => 5 ) ) )['verdict'] );
		$this->assertSame( 'in-use', Usage::verdict( array_merge( $base, array( 'posts' => 5 ) ) )['verdict'] );
		$this->assertSame( 'quiet', Usage::verdict( array_merge( $base, array( 'posts' => 0 ) ) )['verdict'] );
		$this->assertSame( 'unseen', Usage::verdict( array_merge( $base, array( 'posts' => null ) ) )['verdict'] );
	}

	public function test_sentences_say_what_is_known(): void {
		$facts = Usage::verdict(
			array(
				'active'     => false,
				'since'      => strtotime( '2026-03-01 00:00:00 UTC' ),
				'exact'      => true,
				'posts'      => null,
				'shortcodes' => 0,
				'blocks'     => 0,
			)
		);
		$this->assertStringContainsString( 'switched off since', Usage::sentence( $facts, 'WP Rocket' ) );

		$facts['exact'] = false;
		$this->assertStringContainsString( 'first seen so', Usage::sentence( $facts, 'WP Rocket' ) );

		$in_use = Usage::verdict( array( 'active' => true, 'since' => 0, 'exact' => false, 'posts' => 12, 'shortcodes' => 1, 'blocks' => 0 ) );
		$this->assertStringContainsString( '12 posts', Usage::sentence( $in_use, 'Forms' ) );

		$unseen = Usage::verdict( array( 'active' => true, 'since' => 0, 'exact' => false, 'posts' => null, 'shortcodes' => 0, 'blocks' => 0 ) );
		$this->assertStringContainsString( 'cannot be seen', Usage::sentence( $unseen, 'WP Rocket' ) );
	}

	public function test_needles_cover_shortcodes_and_blocks_and_obey_the_limit(): void {
		$needles = Usage::needles(
			array(
				'shortcodes' => array( 'gallery', 'gallery', 'form' ),
				'blocks'     => array( 'acme/hero' ),
			)
		);

		$this->assertSame( array( '[gallery', '[form', '<!-- wp:acme/hero' ), $needles );

		Functions\when( 'apply_filters' )->alias(
			static function ( $hook, $value ) {
				return 'axle_license_tracker_usage_terms' === $hook ? 1 : $value;
			}
		);
		$this->assertCount( 1, Usage::needles( array( 'shortcodes' => array( 'a', 'b' ), 'blocks' => array() ) ) );
	}

	public function test_activity_is_recorded_only_when_it_changes_and_a_first_sighting_is_not_exact(): void {
		$usage = new Usage( Mockery::mock( Tracker::class ), $this->licenses );

		$usage->detected( array( self::ID => $this->row() ) );
		$first = Usage::activity( $this->licenses->meta( self::ID, Usage::ACTIVITY, array() ) );
		$this->assertTrue( $first['active'] );
		$this->assertFalse( $first['exact'] );

		$usage->detected( array( self::ID => $this->row() ) );
		$this->assertSame( $first, Usage::activity( $this->licenses->meta( self::ID, Usage::ACTIVITY, array() ) ) );

		$usage->deactivated( 'wp-rocket/wp-rocket.php' );
		$off = Usage::activity( $this->licenses->meta( self::ID, Usage::ACTIVITY, array() ) );
		$this->assertFalse( $off['active'] );
		$this->assertTrue( $off['exact'] );
	}

	public function test_a_plugin_without_a_record_is_not_created_by_a_hook(): void {
		$usage = new Usage( Mockery::mock( Tracker::class ), $this->licenses );
		$usage->activated( 'other/other.php' );

		$this->assertSame( 0, $this->licenses->find( 'plugin:other/other.php' ) );
	}

	public function test_summary_counts_content_from_the_kept_map_when_the_plugin_is_off(): void {
		$this->licenses->set_meta(
			self::ID,
			Usage::MAP,
			array(
				'version'    => '3.15',
				'shortcodes' => array(),
				'blocks'     => array(),
			)
		);
		$usage = new Usage( Mockery::mock( Tracker::class ), $this->licenses );

		$facts = $usage->summary( $this->row( array( 'active' => false ) ) );

		$this->assertSame( 'inactive', $facts['verdict'] );
		$this->assertNull( $facts['posts'] );
	}

	public function test_letting_a_license_lapse_ignores_it_with_a_note_and_fires_an_action(): void {
		$tracker = Mockery::mock( Tracker::class );
		$tracker->shouldReceive( 'ignore' )->once()->with( self::ID, true, Mockery::on( static function ( $note ) {
			return false !== strpos( $note, 'Let it lapse' );
		} ), 4 );
		Actions\expectDone( 'axle_license_tracker_let_lapse' )->once();

		( new Usage( $tracker, $this->licenses ) )->lapse( $this->row(), 4 );
	}

	public function test_renewal_lines_add_the_usage_line_and_the_lapse_hint(): void {
		$usage = new Usage( Mockery::mock( Tracker::class ), $this->licenses );
		$lines = $usage->renewal_lines( array( 'Renews on 1 May.' ), $this->row( array( 'active' => false ) ) );

		$this->assertCount( 3, $lines );
		$this->assertStringContainsString( 'Still worth renewing?', $lines[1] );
		$this->assertStringContainsString( 'Let it lapse', $lines[2] );
	}
}
