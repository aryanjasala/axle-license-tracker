<?php
/**
 * Tests for the address that stands for this site.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker\Tests\Unit;

use AryanX\Axle\LicenseTracker\Copies;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

/**
 * The address does not follow the language of the request.
 */
final class CopiesAddressTest extends LicenseTestCase {

	public function test_the_address_is_the_stored_home_not_home_url(): void {
		$this->options['home'] = 'https://example.com/';
		Functions\when( 'home_url' )->justReturn( 'https://fr.example.fr/' );

		$this->assertSame( 'example.com', Copies::host() );
	}

	public function test_the_address_has_a_filter(): void {
		Filters\expectApplied( 'axle_license_tracker_site_address' )->once()->andReturn( 'https://www.Mapped.test/blog/' );

		$this->assertSame( 'mapped.test/blog', Copies::host() );
	}
}
