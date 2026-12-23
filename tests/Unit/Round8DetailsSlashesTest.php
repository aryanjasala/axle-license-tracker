<?php
/**
 * Tests that a backslash typed into a license's details is kept.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker\Tests\Unit;

use AryanX\Axle\LicenseTracker\Licenses;

final class Round8DetailsSlashesTest extends LicenseTestCase {

	public function test_a_backslash_in_a_saved_value_is_kept(): void {
		$licenses = new Licenses();
		$note     = 'Invoice in D:\\Finance\\2026';

		$licenses->set_meta( 'plugin:pro/pro.php', '_axle_license_notes', $note );

		$this->assertSame( $note, $licenses->meta( 'plugin:pro/pro.php', '_axle_license_notes' ) );
	}
}
