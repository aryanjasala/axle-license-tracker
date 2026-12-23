<?php
/**
 * Turning the plugin back on after installing its kept version.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker\Tests\Unit;

use AryanX\Axle\LicenseTracker\Keeper;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;

/**
 * After a failed copy the folder is only back at shutdown.
 */
final class Round8ReactivateTest extends LicenseTestCase {

	/** @var string[] */
	private array $activated = array();

	protected function setUp(): void {
		parent::setUp();
		$this->activated = array();

		Functions\when( 'wp_clean_plugins_cache' )->justReturn();
		Functions\when( 'is_plugin_active' )->justReturn( false );
		Functions\when( 'activate_plugin' )->alias(
			function ( $file ) {
				$this->activated[] = $file;
			}
		);
	}

	public function test_a_failed_install_activates_only_after_cores_restore(): void {
		$later = null;
		Actions\expectAdded( 'shutdown' )->once()->whenHappen(
			function ( $callback, $priority ) use ( &$later ) {
				$later = $callback;
				$this->assertGreaterThan( 10, $priority );
			}
		);

		Keeper::reactivate( 'forms/forms.php', false, true );

		$this->assertSame( array(), $this->activated );
		$later();
		$this->assertSame( array( 'forms/forms.php' ), $this->activated );
	}

	public function test_a_finished_install_activates_at_once(): void {
		Actions\expectAdded( 'shutdown' )->never();

		Keeper::reactivate( 'forms/forms.php', false, false );

		$this->assertSame( array( 'forms/forms.php' ), $this->activated );
	}
}
