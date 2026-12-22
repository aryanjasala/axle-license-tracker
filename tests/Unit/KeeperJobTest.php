<?php
/**
 * Tests for the queued download of kept packages.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker\Tests\Unit;

use AryanX\Axle\LicenseTracker\Keeper;
use AryanX\Axle\LicenseTracker\Licenses;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

/**
 * The daily job queues a package; it never downloads one itself.
 */
final class KeeperJobTest extends LicenseTestCase {

	/**
	 * A Keeper with its reads stubbed.
	 *
	 * @param array $tried What the last try left, per id.
	 * @return \Mockery\MockInterface
	 */
	private function keeper( array $tried = array() ) {
		$keeper = \Mockery::mock( Keeper::class )->makePartial();
		$keeper->shouldReceive( 'enabled' )->andReturn( true );
		$keeper->shouldReceive( 'why_not' )->andReturn( '' );
		$keeper->shouldReceive( 'tried' )->andReturnUsing(
			static function ( $id ) use ( $tried ) {
				return $tried[ $id ] ?? null;
			}
		);
		$keeper->shouldNotReceive( 'keep' );
		$ref = new \ReflectionProperty( Keeper::class, 'licenses' );
		$ref->setAccessible( true );
		$ref->setValue( $keeper, new Licenses() );

		return $keeper;
	}

	public function test_detected_queues_one_event_per_package_and_downloads_nothing(): void {
		Functions\when( 'wp_doing_cron' )->justReturn( true );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\expect( 'wp_schedule_single_event' )->twice();

		$this->keeper()->detected(
			array(
				'plugin:a/a.php' => array( 'id' => 'plugin:a/a.php' ),
				'plugin:b/b.php' => array( 'id' => 'plugin:b/b.php' ),
			)
		);
		$this->addToAssertionCount( 1 );
	}

	public function test_detected_queues_at_most_three(): void {
		Functions\when( 'wp_doing_cron' )->justReturn( true );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\expect( 'wp_schedule_single_event' )->times( 3 );

		$rows = array();
		foreach ( array( 'a', 'b', 'c', 'd', 'e' ) as $slug ) {
			$rows[ "plugin:$slug/$slug.php" ] = array( 'id' => "plugin:$slug/$slug.php" );
		}
		$this->keeper()->detected( $rows );
		$this->addToAssertionCount( 1 );
	}

	public function test_detected_skips_a_package_that_is_queued_or_backing_off(): void {
		Functions\when( 'wp_doing_cron' )->justReturn( true );
		Functions\when( 'wp_next_scheduled' )->alias(
			static function ( $hook, $args ) {
				return 'plugin:a/a.php' === $args[0] ? time() + 60 : false;
			}
		);
		Functions\expect( 'wp_schedule_single_event' )->never();

		$this->keeper(
			array(
				'plugin:b/b.php' => array(
					'at'     => time() - HOUR_IN_SECONDS,
					'reason' => 'download',
					'fails'  => 1,
				),
			)
		)->detected(
			array(
				'plugin:a/a.php' => array( 'id' => 'plugin:a/a.php' ),
				'plugin:b/b.php' => array( 'id' => 'plugin:b/b.php' ),
			)
		);
		$this->addToAssertionCount( 1 );
	}

	public function test_detected_does_nothing_in_a_web_request(): void {
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		Functions\expect( 'wp_schedule_single_event' )->never();
		$this->keeper()->detected( array( 'plugin:a/a.php' => array( 'id' => 'plugin:a/a.php' ) ) );
		$this->addToAssertionCount( 1 );
	}

	public function test_the_wait_grows_from_one_day_to_a_week(): void {
		$now = 1000000;
		$this->assertSame( 0, Keeper::wait_seconds( null, $now ) );
		$this->assertSame( DAY_IN_SECONDS, Keeper::wait_seconds( array( 'at' => $now, 'reason' => 'download', 'fails' => 1 ), $now ) );
		$this->assertSame( 3 * DAY_IN_SECONDS, Keeper::wait_seconds( array( 'at' => $now, 'reason' => 'download', 'fails' => 2 ), $now ) );
		$this->assertSame( 7 * DAY_IN_SECONDS, Keeper::wait_seconds( array( 'at' => $now, 'reason' => 'download', 'fails' => 3 ), $now ) );
		$this->assertSame( 7 * DAY_IN_SECONDS, Keeper::wait_seconds( array( 'at' => $now, 'reason' => 'download', 'fails' => 40 ), $now ) );
		$this->assertSame( 0, Keeper::wait_seconds( array( 'at' => $now - 2 * DAY_IN_SECONDS, 'reason' => 'download', 'fails' => 1 ), $now ) );
	}

	public function test_the_wait_has_a_filter_with_a_fallback(): void {
		Filters\expectApplied( 'axle_license_tracker_keep_backoff_days' )->andReturn( array() );
		$this->assertSame( DAY_IN_SECONDS, Keeper::wait_seconds( array( 'at' => 0, 'reason' => 'download', 'fails' => 1 ), 0 ) );
	}
}
