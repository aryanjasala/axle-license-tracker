<?php
/**
 * Tests for the key change history.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker\Tests\Unit;

use AryanX\Axle\LicenseTracker\Fingerprint;
use AryanX\Axle\LicenseTracker\KeyHistory;
use AryanX\Axle\LicenseTracker\Licenses;
use AryanX\Axle\LicenseTracker\Tracker;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mockery;

/**
 * Covers KeyHistory.
 */
final class KeyHistoryTest extends LicenseTestCase {

	private const ID = 'plugin:elementor-pro/elementor-pro.php';

	/**
	 * Service under test.
	 *
	 * @var KeyHistory
	 */
	private $keys;

	/**
	 * Records.
	 *
	 * @var Licenses
	 */
	private $licenses;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		$tracker = Mockery::mock( Tracker::class );
		$tracker->shouldReceive( 'flush' );
		$this->licenses = new Licenses();
		$this->keys     = new KeyHistory( $tracker, $this->licenses );
	}

	public function test_a_key_change_is_recorded_with_the_person_and_fingerprints_only(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Actions\expectDone( 'axle_license_tracker_key_changed' )->once();

		$this->keys->updated( 'OLD-KEY-0123456789', 'NEW-KEY-9876543210', 'elementor_pro_license_key' );

		$history = $this->keys->history( self::ID );
		$this->assertCount( 1, $history );
		$this->assertSame( 5, $history[0]['by'] );
		$this->assertSame( 'user', $history[0]['via'] );
		$this->assertSame( Fingerprint::of( 'OLD-KEY-0123456789' ), $history[0]['from'] );
		$this->assertSame( Fingerprint::of( 'NEW-KEY-9876543210' ), $history[0]['to'] );
		$this->assertStringNotContainsString( 'NEW-KEY', (string) wp_json_encode( $this->meta ) );
	}

	public function test_an_unchanged_key_records_nothing(): void {
		$this->keys->updated( 'SAME-KEY-0123456789', 'SAME-KEY-0123456789 ', 'elementor_pro_license_key' );

		$this->assertSame( array(), $this->keys->history( self::ID ) );
	}

	public function test_a_key_added_and_then_deleted(): void {
		$this->keys->added( 'elementor_pro_license_key', 'FIRST-KEY-0123456789' );
		$this->keys->deleted( 'elementor_pro_license_key' );

		$history = $this->keys->history( self::ID );
		$this->assertCount( 2, $history );
		$this->assertSame( '', $history[0]['from'] );
		$this->assertSame( '', $history[1]['to'] );
		$this->assertSame( $history[0]['to'], $history[1]['from'] );
	}

	public function test_a_scheduled_change_says_so(): void {
		Functions\when( 'wp_doing_cron' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'get_userdata' )->justReturn( false );
		$this->keys->added( 'elementor_pro_license_key', 'CRON-KEY-0123456789' );

		$entry = $this->keys->history( self::ID )[0];
		$this->assertSame( 'cron', $entry['via'] );
		$this->assertSame( 'A scheduled task', KeyHistory::who( $entry ) );
	}

	public function test_a_key_seen_on_a_check_is_recorded_with_no_person_but_the_first_read_is_not(): void {
		$this->keys->seen( self::ID, '', 'aaaaaaaaaaaa-1234' );
		$this->assertSame( array(), $this->keys->history( self::ID ) );

		$this->keys->seen( self::ID, 'aaaaaaaaaaaa-1234', 'bbbbbbbbbbbb-5678' );
		$entry = $this->keys->history( self::ID )[0];
		$this->assertSame( 'detected', $entry['via'] );
		$this->assertSame( 0, $entry['by'] );
		Functions\when( 'get_userdata' )->justReturn( false );
		$this->assertStringContainsString( 'Not known', KeyHistory::who( $entry ) );
	}

	public function test_history_keeps_only_the_newest_entries(): void {
		Filters\expectApplied( 'axle_license_tracker_key_history_limit' )->andReturn( 3 );
		$history = array();
		for ( $i = 1; $i <= 5; $i++ ) {
			$history = KeyHistory::append(
				$history,
				array(
					'at'   => $i,
					'by'   => 1,
					'via'  => 'user',
					'from' => 'f' . $i,
					'to'   => 'f' . ( $i + 1 ),
				)
			);
		}

		$this->assertSame( array( 3, 4, 5 ), array_column( $history, 'at' ) );
	}

	public function test_acf_keys_are_read_through_their_encoding(): void {
		$stored = base64_encode( 's:3:"key";s:12:"ACF-KEY-1234";s:3:"url";s:4:"http";' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

		$this->assertSame( Fingerprint::of( 'ACF-KEY-1234' ), KeyHistory::fingerprint( $stored, 'acf' ) );
		$this->assertSame( '', KeyHistory::fingerprint( array( 'x' ), 'plain' ) );
	}

	public function test_a_key_that_one_site_alone_uses_is_odd(): void {
		$rows = array();
		foreach ( array( 'a', 'b', 'c' ) as $site ) {
			$rows[] = array(
				'name'        => 'Elementor Pro',
				'site'        => $site,
				'site_label'  => strtoupper( $site ),
				'fingerprint' => 'usualusualus-1111',
			);
		}
		$rows[] = array(
			'name'        => 'Elementor Pro',
			'site'        => 'd',
			'site_label'  => 'D',
			'fingerprint' => 'freelancerkey-2222',
		);
		// Another product where every site has its own key: nothing is usual, nothing is odd.
		foreach ( array( 'a', 'b' ) as $site ) {
			$rows[] = array(
				'name'        => 'Other',
				'site'        => $site,
				'site_label'  => strtoupper( $site ),
				'fingerprint' => 'own-' . $site,
			);
		}

		$odd = KeyHistory::odd_keys( $rows );

		$this->assertCount( 1, $odd );
		$this->assertSame( 'D', $odd[0]['site_label'] );
		$this->assertSame( 3, $odd[0]['sites'] );
	}

	public function test_change_text_covers_set_removed_and_changed(): void {
		$this->assertStringContainsString( 'set', KeyHistory::change_text( array( 'from' => '', 'to' => 'x' ) ) );
		$this->assertStringContainsString( 'removed', KeyHistory::change_text( array( 'from' => 'x', 'to' => '' ) ) );
		$this->assertStringContainsString( 'x to y', KeyHistory::change_text( array( 'from' => 'x', 'to' => 'y' ) ) );
	}
}
