<?php
/**
 * Wrong guesses against a record do not stop the owner's link.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker\Tests\Unit;

use AryanX\Axle\LicenseTracker\Ask;

/**
 * Covers Ask::check().
 */
final class Round8AnswerLinkTest extends TestCase {

	/**
	 * The right link keeps working whatever was tried before it.
	 */
	public function test_the_right_link_works_after_any_number_of_wrong_ones(): void {
		$random = 'abcdefghijklmnopqrstuvwxyz012345';
		$record = array(
			'hash'    => hash( 'sha256', $random ),
			'expires' => 2000,
			'tries'   => 500,
			'used'    => 0,
		);

		$this->assertSame( '', Ask::check( $record, $random, 1000 ) );
		$this->assertSame( 'wrong', Ask::check( $record, 'zzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzz', 1000 ) );
	}
}
