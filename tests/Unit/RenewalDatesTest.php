<?php
/**
 * Tests for renewal dates entered by hand: rolling forward and lapsing.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker\Tests\Unit;

use AryanX\Axle\LicenseTracker\Bundles;
use AryanX\Axle\LicenseTracker\Classifier;
use AryanX\Axle\LicenseTracker\Details;
use AryanX\Axle\LicenseTracker\Forecast;
use AryanX\Axle\LicenseTracker\Inventory;
use AryanX\Axle\LicenseTracker\Licenses;
use AryanX\Axle\LicenseTracker\Registry;
use AryanX\Axle\LicenseTracker\Reminders;
use AryanX\Axle\LicenseTracker\Scanner;
use AryanX\Axle\LicenseTracker\Settings;
use AryanX\Axle\LicenseTracker\Store;
use AryanX\Axle\LicenseTracker\Tracker;
use AryanX\Axle\LicenseTracker\Updates;
use AryanX\Axle\LicenseTracker\Vendors;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Mockery;

/**
 * Covers how Tracker treats a renewal date once it has passed.
 */
final class RenewalDatesTest extends LicenseTestCase {

	private const PRO  = 'plugin:pro/pro.php';
	private const GOOD = 'plugin:good/good.php';

	/**
	 * Installed components.
	 *
	 * @var array<string, array>
	 */
	private $components = array();

	/**
	 * Per-component records.
	 *
	 * @var Licenses
	 */
	private $licenses;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Detection store.
	 *
	 * @var Store
	 */
	private $store;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_get_theme' )->justReturn( null );

		// A premium plugin no adapter reads (most vendors), and an EDD plugin with a valid key.
		$pro  = $this->plugin( 'pro/pro.php', array( 'update_uri' => 'https://vendor.example/pro' ) );
		$good = $this->plugin( 'good/good.php' );

		$this->components                     = array(
			$pro['id']  => $pro,
			$good['id'] => $good,
		);
		$this->options['good_license_key']    = 'GOOD-KEY-1234567890';
		$this->options['good_license_status'] = 'valid';
		$this->options['admin_email']         = 'admin@example.com';

		$this->licenses = new Licenses();
		$this->settings = new Settings();
		$this->store    = new Store();
	}

	/**
	 * A tracker over the test components.
	 *
	 * @return Tracker
	 */
	private function tracker(): Tracker {
		$inventory = Mockery::mock( Inventory::class );
		$inventory->shouldReceive( 'all' )->andReturn( $this->components );
		$inventory->shouldReceive( 'flush' );
		$bundles = Mockery::mock( Bundles::class );
		$bundles->shouldReceive( 'plugins' )->andReturn( array() );
		$bundles->shouldReceive( 'theme_name' )->andReturn( '' );

		$updates  = new Updates( $this->store );
		$scanner  = new Scanner( $this->store, $inventory );
		$registry = new Registry();
		$vendors  = new Vendors();

		return new Tracker( $inventory, $this->store, $updates, $scanner, new Classifier( $updates, $scanner, $vendors, $registry ), $registry, $vendors, $this->licenses, $bundles, $this->settings );
	}

	/**
	 * Saves details by hand and returns the row read again.
	 *
	 * @param Tracker $tracker Tracker.
	 * @param string  $id      Component id.
	 * @param array   $input   Details.
	 * @return array
	 */
	private function save( Tracker $tracker, string $id, array $input ): array {
		$this->assertSame( array(), ( new Details( $this->licenses ) )->save( (array) $tracker->row( $id ), $input, 1 ) );
		$tracker->flush();

		return (array) $tracker->row( $id );
	}

	/**
	 * A day relative to today, Y-m-d.
	 *
	 * @param int $offset Days.
	 * @return string
	 */
	private static function day( int $offset ): string {
		return gmdate( 'Y-m-d', (int) strtotime( gmdate( 'Y-m-d' ) . ' 00:00:00 UTC' ) + $offset * DAY_IN_SECONDS );
	}

	/**
	 * A date some months after another.
	 *
	 * @param string $date   Y-m-d.
	 * @param int    $months Months.
	 * @return string
	 */
	private static function months( string $date, int $months ): string {
		list( $y, $m, $d ) = array_map( 'intval', explode( '-', $date ) );

		return Forecast::add_months( $y, $m, $d, $months );
	}

	public function test_a_date_by_hand_that_renews_by_itself_moves_to_the_next_cycle(): void {
		$tracker = $this->tracker();
		$this->assertSame( 'unknown', $tracker->row( self::PRO )['state'], 'No adapter reads this vendor.' );

		$set = self::day( -8 );
		$row = $this->save( $tracker, self::PRO, array( 'renewal' => $set, 'cycle' => 'yearly', 'auto_renew' => 'yes' ) );

		$this->assertSame( self::months( $set, 12 ), $row['renewal'], 'The next renewal, not last week.' );
		$this->assertSame( $set, $row['renewal_set'], 'The date as entered stays the anchor.' );
		$this->assertTrue( $row['renewal_rolled'] );
		$this->assertGreaterThan( 300, $row['days_left'] );
		$this->assertSame( 'unknown', $row['state'] );

		// Monthly: the next date on or after today, from the same day of the month.
		$set = self::day( -40 );
		$row = $this->save( $tracker, self::PRO, array( 'renewal' => $set, 'cycle' => 'monthly' ) );
		$next = 1;
		while ( self::months( $set, $next ) < self::day( 0 ) ) {
			++$next;
		}
		$this->assertSame( self::months( $set, $next ), $row['renewal'] );
		$this->assertLessThanOrEqual( 31, $row['days_left'] );
	}

	public function test_a_date_by_hand_that_does_not_renew_by_itself_lapses_and_alerts(): void {
		$tracker = $this->tracker();
		$set     = self::day( -8 );
		$row     = $this->save( $tracker, self::PRO, array( 'renewal' => $set, 'cycle' => 'yearly', 'auto_renew' => 'no' ) );

		$this->assertSame( 'expired', $row['state'] );
		$this->assertTrue( $row['lapsed'] );
		$this->assertSame( $set, $row['renewal'] );
		$this->assertSame( -8, $row['days_left'] );
		$this->assertSame( 1, Tracker::totals( $tracker->tracked() )['expired'] );

		// An unknown auto-renew is not "renews by itself" either.
		$row = $this->save( $tracker, self::PRO, array( 'auto_renew' => '' ) );
		$this->assertSame( 'expired', $row['state'] );

		Actions\expectDone( 'axle_license_tracker_license_expired' )->once();
		$tracker->sync();

		$sent = array();
		Functions\when( 'wp_mail' )->alias(
			static function ( $to, $subject ) use ( &$sent ) {
				$sent[] = $subject;
				return true;
			}
		);
		( new Reminders( $tracker, $this->licenses, $this->settings, $this->store ) )->run( false );
		$this->assertContains( '[Example] Test pro/pro.php: Expired', $sent );
	}

	public function test_a_vendor_that_says_valid_is_not_overruled_by_a_passed_date(): void {
		$tracker = $this->tracker();
		$row     = $this->save( $tracker, self::GOOD, array( 'renewal' => self::day( -3 ), 'cycle' => 'yearly' ) );

		$this->assertSame( 'valid', $row['state'] );
		$this->assertFalse( $row['lapsed'] );
		$this->assertTrue( $row['renewal_passed'], 'The screen says the date passed and offers to move it.' );
	}

	public function test_lifetime_and_one_off_dates_never_roll_and_lifetime_never_lapses(): void {
		$tracker = $this->tracker();
		$row     = $this->save( $tracker, self::PRO, array( 'renewal' => self::day( -8 ), 'cycle' => 'lifetime', 'auto_renew' => 'yes' ) );
		$this->assertSame( self::day( -8 ), $row['renewal'] );
		$this->assertSame( 'unknown', $row['state'] );

		$row = $this->save( $tracker, self::PRO, array( 'cycle' => 'one-off', 'auto_renew' => 'no' ) );
		$this->assertSame( self::day( -8 ), $row['renewal'] );
		$this->assertSame( 'expired', $row['state'], 'Updates paid once ran out on that date.' );
	}

	public function test_reminders_come_back_every_cycle(): void {
		$tracker = $this->tracker();
		$sent    = array();
		Functions\when( 'wp_mail' )->alias(
			static function ( $to, $subject ) use ( &$sent ) {
				$sent[] = $subject;
				return true;
			}
		);
		$reminders = new Reminders( $tracker, $this->licenses, $this->settings, $this->store );

		// Last year's date, auto-renewing: the reminder for next week's renewal goes out.
		$this->save( $tracker, self::PRO, array( 'renewal' => self::months( self::day( 7 ), -12 ), 'cycle' => 'yearly', 'auto_renew' => 'yes' ) );
		$reminders->run( false );
		$this->assertSame( array( '[Example] Test pro/pro.php renews in 7 days' ), $sent );

		// Monthly: a 30-day reminder would land right after the last charge, so it is skipped.
		$sent = array();
		$this->save( $tracker, self::PRO, array( 'renewal' => self::months( self::day( 20 ), -3 ), 'cycle' => 'monthly' ) );
		$this->assertSame( 'unknown', $tracker->row( self::PRO )['state'], 'Not "expiring" 20 days out on a monthly plan.' );
		$reminders->run( false );
		$this->assertSame( array(), $sent );

		$this->save( $tracker, self::PRO, array( 'renewal' => self::months( self::day( 6 ), -3 ) ) );
		$this->assertSame( 'expiring', $tracker->row( self::PRO )['state'] );
		$reminders->run( false );
		$this->assertSame( array( '[Example] Test pro/pro.php renews in 6 days' ), $sent );
	}
}
