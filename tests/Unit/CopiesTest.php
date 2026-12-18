<?php
/**
 * Tests for spotting a copy of the site.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker\Tests\Unit;

use AryanX\Axle\LicenseTracker\Copies;
use AryanX\Axle\LicenseTracker\Licenses;
use AryanX\Axle\LicenseTracker\Tracker;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mockery;

/**
 * Covers Copies.
 */
final class CopiesTest extends LicenseTestCase {

	private const ID = 'plugin:elementor-pro/elementor-pro.php';

	/**
	 * A row with the fields Copies reads.
	 *
	 * @param array $extra Fields to change.
	 * @return array
	 */
	private function row( array $extra = array() ): array {
		return array_merge(
			array(
				'id'          => self::ID,
				'name'        => 'Elementor Pro',
				'vendor'      => 'Elementor',
				'tracked'     => true,
				'fingerprint' => 'aaaaaaaaaaaa-1234',
			),
			$extra
		);
	}

	public function test_host_drops_www_scheme_and_trailing_slash(): void {
		$this->assertSame( 'example.com', Copies::host( 'https://www.Example.com/' ) );
		$this->assertSame( 'example.com/blog', Copies::host( 'http://example.com/blog/' ) );
		$this->assertSame( '', Copies::host( 'not a url' ) );
	}

	public function test_same_address_is_not_a_copy(): void {
		$home = array(
			'fp'   => 'aaaaaaaaaaaa-1234',
			'host' => 'example.com',
		);

		$this->assertNull( Copies::detect( $this->row(), $home, 'example.com', 'production' ) );
	}

	public function test_a_key_seen_on_another_address_is_a_copy_with_the_vendor_fix(): void {
		$home = array(
			'fp'   => 'aaaaaaaaaaaa-1234',
			'host' => 'example.com',
		);
		$copy = Copies::detect( $this->row(), $home, 'staging.example.com', 'production' );

		$this->assertSame( 'moved', $copy['kind'] );
		$this->assertSame( 'example.com', $copy['origin'] );
		$this->assertStringContainsString( 'Elementor', implode( ' ', $copy['steps'] ) );
	}

	public function test_a_new_key_on_a_new_address_is_not_a_copy(): void {
		$home = array(
			'fp'   => 'bbbbbbbbbbbb-9999',
			'host' => 'example.com',
		);

		$this->assertNull( Copies::detect( $this->row(), $home, 'staging.example.com', 'production' ) );
	}

	public function test_a_staging_site_with_no_record_is_flagged_by_its_environment(): void {
		$copy = Copies::detect( $this->row(), array(), 'staging.example.com', 'staging' );

		$this->assertSame( 'environment', $copy['kind'] );
		$this->assertSame( '', $copy['origin'] );
	}

	public function test_no_key_means_no_copy(): void {
		$this->assertNull( Copies::detect( $this->row( array( 'fingerprint' => '' ) ), array(), 'staging.example.com', 'staging' ) );
	}

	public function test_each_vendor_has_its_own_steps(): void {
		$rocket  = Copies::steps( $this->row( array( 'vendor' => 'WP Rocket', 'name' => 'WP Rocket' ) ) );
		$acf     = Copies::steps( $this->row( array( 'vendor' => 'Advanced Custom Fields', 'name' => 'ACF PRO' ) ) );
		$unknown = Copies::steps( $this->row( array( 'vendor' => 'Acme', 'name' => 'Acme Pro' ) ) );

		$this->assertStringContainsString( 'WP_ROCKET_KEY', implode( ' ', $rocket ) );
		$this->assertStringContainsString( 'ACF_PRO_LICENSE', implode( ' ', $acf ) );
		$this->assertStringContainsString( 'vendor', implode( ' ', $unknown ) );
	}

	public function test_steps_can_be_changed_with_a_filter(): void {
		Filters\expectApplied( 'axle_license_tracker_copy_steps' )->once()->andReturn( array( 'Call the vendor.' ) );

		$this->assertSame( array( 'Call the vendor.' ), Copies::steps( $this->row() ) );
	}

	public function test_environment_is_one_of_four_values(): void {
		Functions\when( 'wp_get_environment_type' )->justReturn( 'staging' );
		$this->assertSame( 'staging', Copies::environment() );

		Filters\expectApplied( 'axle_license_tracker_environment' )->once()->andReturn( 'nonsense' );
		$this->assertSame( 'production', Copies::environment() );
	}

	public function test_detected_records_where_a_key_was_first_seen_and_keeps_it(): void {
		$licenses = new Licenses();
		$copies   = new Copies( Mockery::mock( Tracker::class ), $licenses );

		$copies->detected( array( self::ID => $this->row() ) );
		$home = Copies::stored( $licenses, self::ID );
		$this->assertSame( 'example.com', $home['host'] );
		$this->assertSame( 'example.com', $this->options[ Copies::OPTION ] );

		// The same key on another address keeps its first address.
		Functions\when( 'home_url' )->justReturn( 'https://staging.example.com/' );
		$copies->detected( array( self::ID => $this->row() ) );
		$this->assertSame( 'example.com', Copies::stored( $licenses, self::ID )['host'] );

		// A new key starts again on the address where it was first seen.
		$copies->detected( array( self::ID => $this->row( array( 'fingerprint' => 'cccccccccccc-0000' ) ) ) );
		$this->assertSame( 'staging.example.com', Copies::stored( $licenses, self::ID )['host'] );
	}

	public function test_accepting_the_address_moves_every_record_and_fires_an_action(): void {
		$licenses = new Licenses();
		$tracker  = Mockery::mock( Tracker::class );
		$tracker->shouldReceive( 'flush' )->once();
		$copies = new Copies( $tracker, $licenses );
		$copies->detected( array( self::ID => $this->row() ) );

		Functions\when( 'home_url' )->justReturn( 'https://new.example.org/' );
		\Brain\Monkey\Actions\expectDone( 'axle_license_tracker_home_accepted' )->once()->with( 'new.example.org', 1, 7 );

		$this->assertSame( 1, $copies->accept( 7 ) );
		$this->assertSame( 'new.example.org', Copies::stored( $licenses, self::ID )['host'] );
	}

	public function test_watch_fires_an_action_when_the_address_changes(): void {
		$copies = new Copies( Mockery::mock( Tracker::class ), new Licenses() );
		$this->options[ Copies::OPTION ] = 'old.example.com';
		\Brain\Monkey\Actions\expectDone( 'axle_license_tracker_copy_detected' )->once()->with( 'example.com', 'old.example.com' );

		$copies->watch();
	}
}
