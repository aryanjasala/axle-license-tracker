<?php
/**
 * Tests for removing kept packages of plugins that are gone.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker\Tests\Unit;

use AryanX\Axle\LicenseTracker\Keeper;
use AryanX\Axle\LicenseTracker\Licenses;
use Brain\Monkey\Functions;

/**
 * A deleted plugin does not keep its zip, or its share of the budget.
 */
final class KeeperCleanupTest extends LicenseTestCase {

	private const GONE = 'plugin:gone/gone.php';
	private const HERE = 'plugin:here/here.php';

	/**
	 * A Keeper over real records, with discard() watched.
	 *
	 * @return \Mockery\MockInterface
	 */
	private function keeper() {
		$licenses = new Licenses();
		$licenses->set_meta( self::GONE, Keeper::KEPT, array( 'version' => '1', 'path' => 'a/b.zip' ) );
		$licenses->set_meta( self::HERE, Keeper::KEPT, array( 'version' => '1', 'path' => 'c/d.zip' ) );
		$keeper = \Mockery::mock( Keeper::class )->makePartial();
		$ref    = new \ReflectionProperty( Keeper::class, 'licenses' );
		$ref->setAccessible( true );
		$ref->setValue( $keeper, $licenses );

		return $keeper;
	}

	public function test_deleting_a_plugin_discards_its_package(): void {
		$keeper = $this->keeper();
		$keeper->shouldReceive( 'discard' )->once()->with( self::GONE );
		$keeper->deleted( 'gone/gone.php', true );
	}

	public function test_a_failed_delete_keeps_the_package(): void {
		$keeper = $this->keeper();
		$keeper->shouldNotReceive( 'discard' );
		$keeper->deleted( 'gone/gone.php', false );
	}

	public function test_a_plugin_without_a_record_is_ignored(): void {
		$keeper = $this->keeper();
		$keeper->shouldNotReceive( 'discard' );
		$keeper->deleted( 'never/seen.php', true );
	}

	public function test_the_daily_run_prunes_plugins_that_are_not_installed(): void {
		Functions\when( 'wp_doing_cron' )->justReturn( true );
		$keeper = $this->keeper();
		$keeper->shouldReceive( 'enabled' )->andReturn( false );
		$keeper->shouldReceive( 'discard' )->once()->with( self::GONE );
		$keeper->detected( array( self::HERE => array( 'id' => self::HERE ) ) );
	}

	public function test_an_empty_scan_prunes_nothing(): void {
		Functions\when( 'wp_doing_cron' )->justReturn( true );
		$keeper = $this->keeper();
		$keeper->shouldNotReceive( 'discard' );
		$keeper->detected( array() );
	}
}
