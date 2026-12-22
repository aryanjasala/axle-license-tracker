<?php
/**
 * Tests for "Let it lapse" and its Undo.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker\Tests\Unit;

use AryanX\Axle\LicenseTracker\Licenses;
use AryanX\Axle\LicenseTracker\Tracker;
use AryanX\Axle\LicenseTracker\Usage;
use Brain\Monkey\Actions;
use Mockery;

/**
 * A license ignored on purpose is not touched by lapse or its Undo.
 */
final class LapseTest extends LicenseTestCase {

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
	 * @param bool $ignored Whether it is ignored.
	 * @return array
	 */
	private function row( bool $ignored = false ): array {
		return array(
			'id'      => self::ID,
			'name'    => 'WP Rocket',
			'ignored' => $ignored,
		);
	}

	public function test_an_ignored_license_is_not_let_lapse(): void {
		$tracker = Mockery::mock( Tracker::class );
		$tracker->shouldNotReceive( 'ignore' );
		Actions\expectDone( 'axle_license_tracker_let_lapse' )->never();

		$this->assertFalse( ( new Usage( $tracker, $this->licenses ) )->lapse( $this->row( true ), 4 ) );
	}

	public function test_undo_only_follows_a_lapse(): void {
		$tracker = Mockery::mock( Tracker::class );
		$tracker->shouldReceive( 'ignore' )->once()->with( self::ID, true, Mockery::type( 'string' ), 4 );
		$usage = new Usage( $tracker, $this->licenses );

		// Ignored by hand: Undo changes nothing.
		$this->assertFalse( $usage->unlapse( $this->row( true ), 4 ) );

		$this->assertTrue( $usage->lapse( $this->row(), 4 ) );
		$tracker->shouldReceive( 'ignore' )->once()->with( self::ID, false, '', 4 );
		$this->assertTrue( $usage->unlapse( $this->row( true ), 4 ) );
	}

	public function test_any_change_to_the_ignore_state_ends_the_mark(): void {
		$tracker = Mockery::mock( Tracker::class );
		$tracker->shouldReceive( 'ignore' )->once();
		$usage = new Usage( $tracker, $this->licenses );
		$usage->lapse( $this->row(), 4 );

		$usage->forget_lapse( self::ID );

		$tracker->shouldNotReceive( 'ignore' );
		$this->assertFalse( $usage->unlapse( $this->row( true ), 4 ) );
	}
}
