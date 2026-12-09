<?php
/**
 * Tests for "Mark as renewed" and "renewed, but the site did not notice".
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
use AryanX\Axle\LicenseTracker\MarkRenewed;
use AryanX\Axle\LicenseTracker\Registry;
use AryanX\Axle\LicenseTracker\Reminders;
use AryanX\Axle\LicenseTracker\Scanner;
use AryanX\Axle\LicenseTracker\Settings;
use AryanX\Axle\LicenseTracker\Store;
use AryanX\Axle\LicenseTracker\Tracker;
use AryanX\Axle\LicenseTracker\Updates;
use AryanX\Axle\LicenseTracker\Vendors;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mockery;

/**
 * Covers MarkRenewed and the rows, alerts and notices around it.
 */
final class MarkRenewedTest extends LicenseTestCase {

	private const PRO    = 'plugin:pro/pro.php';
	private const GOOD   = 'plugin:good/good.php';
	private const LAPSED = 'plugin:lapsed/lapsed.php';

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
		Functions\when( 'add_query_arg' )->alias(
			static function ( $args, $url ) {
				return $url . '?' . http_build_query( $args );
			}
		);
		Functions\when( 'wp_nonce_url' )->alias(
			static function ( $url ) {
				return $url . '&_wpnonce=abc';
			}
		);

		foreach ( array( 'pro/pro.php' => array( 'update_uri' => 'https://vendor.example/pro' ), 'good/good.php' => array(), 'lapsed/lapsed.php' => array() ) as $file => $extra ) {
			$component                            = $this->plugin( $file, $extra );
			$this->components[ $component['id'] ] = $component;
		}
		$this->options['admin_email']           = 'admin@example.com';
		$this->options['date_format']           = 'j F Y';
		$this->options['good_license_key']      = 'GOOD-KEY-1234567890';
		$this->options['good_license_status']   = 'valid';
		$this->options['lapsed_license_key']    = 'LAPSED-KEY-0987654321';
		$this->options['lapsed_license_status'] = 'expired';
		$this->site_transients['update_plugins'] = (object) array(
			'last_checked' => time() - 5 * DAY_IN_SECONDS,
			'no_update'    => array( 'hello.php' => (object) array( 'id' => 'w.org/plugins/hello-dolly' ) ),
			'response'     => array(),
		);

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
	 * A day relative to today, Y-m-d.
	 *
	 * @param int $offset Days.
	 * @return string
	 */
	private static function day( int $offset ): string {
		return gmdate( 'Y-m-d', (int) strtotime( gmdate( 'Y-m-d' ) . ' 00:00:00 UTC' ) + $offset * DAY_IN_SECONDS );
	}

	/**
	 * Saves details by hand.
	 *
	 * @param Tracker $tracker Tracker.
	 * @param string  $id      Component id.
	 * @param array   $input   Details.
	 * @return array The row after.
	 */
	private function save( Tracker $tracker, string $id, array $input ): array {
		$this->assertSame( array(), ( new Details( $this->licenses ) )->save( (array) $tracker->row( $id ), $input, 1 ) );
		$tracker->flush();

		return (array) $tracker->row( $id );
	}

	/**
	 * Moves a record's time back, as if it was marked some days ago.
	 *
	 * @param string $id   Component id.
	 * @param int    $days Days.
	 */
	private function age( string $id, int $days ): void {
		$record       = MarkRenewed::read( $this->licenses->meta( $id, MarkRenewed::META, null ) );
		$record['at'] = time() - $days * DAY_IN_SECONDS;
		$this->licenses->set_meta( $id, MarkRenewed::META, $record );
	}

	public function test_a_date_by_hand_moves_on_by_one_cycle_and_undo_puts_it_back(): void {
		$tracker = $this->tracker();
		$mark    = new MarkRenewed( $tracker, $this->licenses );
		$set     = self::day( -8 );
		$row     = $this->save( $tracker, self::PRO, array( 'renewal' => $set, 'cycle' => 'yearly', 'auto_renew' => 'no' ) );
		$this->assertSame( 'expired', $row['state'] );
		$this->assertTrue( $row['can_mark'] );

		$to = Forecast::add_months( (int) substr( $set, 0, 4 ), (int) substr( $set, 5, 2 ), (int) substr( $set, 8, 2 ), 12 );
		Actions\expectDone( 'axle_license_tracker_marked_renewed' )->once();
		$record = $mark->mark( $row, 3 );
		$this->assertSame( array( $set, $to, 3, 'expired' ), array( $record['from'], $record['to'], $record['by'], $record['state'] ) );

		$after = $tracker->row( self::PRO );
		$this->assertSame( $to, $after['renewal'] );
		$this->assertSame( 'unknown', $after['state'], 'No longer lapsed.' );
		$this->assertFalse( $after['can_mark'], 'A year out: nothing to mark.' );
		$this->assertTrue( MarkRenewed::undoable( $after, $after['marked'] ) );

		// An Undo link from an earlier mark does nothing.
		$this->assertFalse( $mark->undo( self::PRO, $record['at'] - 1 ) );
		Actions\expectDone( 'axle_license_tracker_renewed_undone' )->once();
		$this->assertTrue( $mark->undo( self::PRO, $record['at'] ) );
		$back = $tracker->row( self::PRO );
		$this->assertSame( $set, $back['renewal'] );
		$this->assertSame( 'expired', $back['state'] );
		$this->assertNull( $back['marked'] );
	}

	public function test_undo_keeps_a_date_changed_since_the_mark(): void {
		$tracker = $this->tracker();
		$mark    = new MarkRenewed( $tracker, $this->licenses );
		$row     = $this->save( $tracker, self::PRO, array( 'renewal' => self::day( 5 ), 'cycle' => 'yearly' ) );
		$this->assertTrue( $row['can_mark'], 'Renewing early, inside the reminder window.' );
		$record = $mark->mark( $row, 1 );

		$this->save( $tracker, self::PRO, array( 'renewal' => self::day( 200 ) ) );
		$this->assertFalse( MarkRenewed::undoable( (array) $tracker->row( self::PRO ), $record ) );
		$this->assertTrue( $mark->undo( self::PRO, $record['at'] ) );
		$this->assertSame( self::day( 200 ), $tracker->row( self::PRO )['renewal'] );
	}

	public function test_the_next_date_follows_the_date_as_entered(): void {
		$row = array(
			'sources'     => array( 'renewal' => 'manual' ),
			'cycle'       => 'monthly',
			'renewal_set' => '2026-01-31',
			'renewal'     => '2026-02-28',
		);
		$this->assertSame( '2026-03-31', MarkRenewed::next_date( $row, '2026-02-20' ), 'The 31st stays the last day of the month.' );
		$this->assertSame( '2027-01-31', MarkRenewed::next_date( array_merge( $row, array( 'cycle' => 'yearly', 'renewal' => '2026-01-31' ) ), '2026-01-20' ) );
		// Lapsed for a while: the first date after today.
		$this->assertSame( '2026-12-31', MarkRenewed::next_date( array_merge( $row, array( 'renewal' => '2026-01-31' ) ), '2026-12-09' ) );
		$this->assertSame( '', MarkRenewed::next_date( array_merge( $row, array( 'sources' => array( 'renewal' => 'detected' ) ) ), '2026-02-20' ) );
		$this->assertSame( '', MarkRenewed::next_date( array_merge( $row, array( 'cycle' => 'one-off' ) ), '2026-02-20' ) );
	}

	public function test_what_can_be_marked(): void {
		$tracker = $this->tracker();
		$this->assertTrue( $tracker->row( self::LAPSED )['can_mark'], 'The vendor says expired.' );
		$this->assertFalse( $tracker->row( self::GOOD )['can_mark'], 'Valid, no date.' );
		$this->assertFalse( $tracker->row( self::PRO )['can_mark'], 'No date, nothing lapsed.' );

		$this->assertFalse( $this->save( $tracker, self::PRO, array( 'renewal' => self::day( 90 ) ) )['can_mark'] );
		$this->assertTrue( $this->save( $tracker, self::PRO, array( 'renewal' => self::day( 20 ) ) )['can_mark'] );
		$this->assertFalse( $this->save( $tracker, self::PRO, array( 'cycle' => 'lifetime' ) )['can_mark'] );
		$this->assertTrue( $this->save( $tracker, self::GOOD, array( 'renewal' => self::day( -3 ) ) )['can_mark'], 'The vendor says valid, the date by hand passed.' );

		$tracker->ignore( self::LAPSED, true, '', 1 );
		$this->assertFalse( $tracker->row( self::LAPSED )['can_mark'] );
	}

	public function test_a_renewal_the_vendor_has_not_picked_up_is_explained_and_emailed_once(): void {
		$tracker   = $this->tracker();
		$mark      = new MarkRenewed( $tracker, $this->licenses );
		$reminders = new Reminders( $tracker, $this->licenses, $this->settings, $this->store );
		$mark->mark( (array) $tracker->row( self::LAPSED ), 1 );
		$this->assertNull( $mark->mark( (array) $tracker->row( self::LAPSED ), 1 ), 'Not twice while it waits.' );

		// Right after the mark: too soon to say.
		$row = $tracker->row( self::LAPSED );
		$this->assertSame( '', $row['unnoticed'] );
		$this->assertTrue( MarkRenewed::open( $row['marked'] ) );

		$this->age( self::LAPSED, 3 );
		$tracker->flush();
		$row = $tracker->row( self::LAPSED );
		$this->assertSame( 'license', $row['unnoticed'] );
		$this->assertStringContainsString( 'does not store when it last checked', $row['unnoticed_why'] );
		$this->assertStringContainsString( 'activate the key again', $row['unnoticed_fix'], 'The EDD updater\'s own step.' );
		$this->assertStringStartsWith( 'Test lapsed/lapsed.php was marked as renewed on ', MarkRenewed::headline( $row ) );
		$this->assertStringEndsWith( 'still sees the license as Expired.', MarkRenewed::headline( $row ) );
		$this->assertSame( array( self::LAPSED ), array_column( $mark->unnoticed_rows(), 'id' ) );

		$sent = array();
		Functions\when( 'wp_mail' )->alias(
			static function ( $to, $subject, $body ) use ( &$sent ) {
				$sent[] = array( $subject, $body );
				return true;
			}
		);
		$this->settings->update( array( 'reminder_days' => '' ) );
		$reminders->run( false );
		$reminders->run( false );
		$unnoticed = array_values(
			array_filter(
				$sent,
				static function ( array $mail ): bool {
					return false !== strpos( $mail[0], 'renewed, but the site has not noticed' );
				}
			)
		);
		$this->assertCount( 1, $unnoticed );
		$this->assertStringContainsString( 'activate the key again', $unnoticed[0][1] );

		// The vendor stores the renewal: the site noticed, the notice goes away.
		$this->options['lapsed_license_status'] = 'valid';
		Actions\expectDone( 'axle_license_tracker_renewal_noticed' )->once();
		$tracker->flush();
		$mark->detected( $tracker->rows() );
		$tracker->flush();
		$row = $tracker->row( self::LAPSED );
		$this->assertSame( '', $row['unnoticed'] );
		$this->assertGreaterThan( 0, $row['marked']['noticed'] );
		$this->assertSame( array(), $mark->unnoticed_rows() );
	}

	public function test_a_vendor_that_checked_after_the_renewal_points_at_the_key(): void {
		Filters\expectApplied( 'axle_license_tracker_license_state' )->andReturnUsing(
			static function ( $state ) {
				return $state;
			}
		);
		$tracker = $this->tracker();
		$mark    = new MarkRenewed( $tracker, $this->licenses );
		$mark->mark( (array) $tracker->row( self::LAPSED ), 1 );
		$this->age( self::LAPSED, 3 );

		$explain = static function ( int $checked ) use ( $tracker ): array {
			$row = array_merge(
				(array) $tracker->row( self::LAPSED ),
				array(
					'as_of'        => $checked,
					'as_of_source' => 'vendor',
				)
			);
			return MarkRenewed::explain( $row, $row['marked'], 'license', 0 );
		};
		$this->assertStringContainsString( 'before the renewal', $explain( time() - 10 * DAY_IN_SECONDS )['why'] );
		$after = $explain( time() - DAY_IN_SECONDS );
		$this->assertStringContainsString( 'checked the license after the renewal and still says Expired', $after['why'] );
		$this->assertStringContainsString( 'ends in 4321', $after['why'] );
	}

	public function test_a_blocked_update_after_a_renewal_says_whether_wordpress_asked_since(): void {
		$this->site_transients['update_plugins']->response = array(
			'good/good.php' => (object) array(
				'id'          => 'vendor.example/good',
				'new_version' => '2.0.0',
				'package'     => '',
				'url'         => 'https://vendor.example/',
			),
		);
		$tracker = $this->tracker();
		$mark    = new MarkRenewed( $tracker, $this->licenses );
		$row     = $tracker->row( self::GOOD );
		$this->assertSame( array( 'valid', 'blocked', true ), array( $row['state'], $row['risk'], $row['can_mark'] ) );
		$mark->mark( $row, 1 );
		$this->age( self::GOOD, 3 );
		$tracker->flush();

		$row = $tracker->row( self::GOOD );
		$this->assertSame( 'updates', $row['unnoticed'] );
		$this->assertStringContainsString( 'WordPress last checked for updates on', $row['unnoticed_why'] );
		$this->assertStringContainsString( 'Check again', $row['unnoticed_fix'] );
		$this->assertStringContainsString( 'its update is still blocked', MarkRenewed::headline( $row ) );

		$this->site_transients['update_plugins']->last_checked = time();
		$tracker->flush();
		$this->assertStringContainsString( 'still offers Test good/good.php without a download', $tracker->row( self::GOOD )['unnoticed_why'] );

		Filters\expectApplied( 'axle_license_tracker_unnoticed_help' )->andReturn( array( 'why' => 'Custom why.' ) );
		$tracker->flush();
		$this->assertSame( 'Custom why.', $tracker->row( self::GOOD )['unnoticed_why'] );
	}

	public function test_the_notice_is_escaped_and_dismissible_without_javascript(): void {
		$this->components[ self::LAPSED ]['name'] = 'Pro <b>Tools</b>';
		$tracker = $this->tracker();
		$mark    = new MarkRenewed( $tracker, $this->licenses );
		$mark->mark( (array) $tracker->row( self::LAPSED ), 1 );
		$this->age( self::LAPSED, 3 );
		$tracker->flush();

		$html = MarkRenewed::notice( (array) $tracker->row( self::LAPSED ) );
		$this->assertStringContainsString( 'is-dismissible', $html );
		$this->assertStringContainsString( 'data-axle-license-dismiss="https://example.com/wp-admin/admin-post.php?action=axle_license_tracker_dismiss_unnoticed', $html );
		$this->assertStringContainsString( 'class="hide-if-js"', $html );
		$this->assertStringNotContainsString( '<b>', $html );
	}
	public function test_privacy_export_and_erase_cover_who_marked_a_renewal(): void {
		$tracker = $this->tracker();
		( new MarkRenewed( $tracker, $this->licenses ) )->mark( (array) $tracker->row( self::LAPSED ), 7 );
		Functions\when( 'get_user_by' )->justReturn( (object) array( 'ID' => 7 ) );
		$privacy = new \AryanX\Axle\LicenseTracker\Privacy( $this->licenses );

		$export = $privacy->export( 'marker@example.com' );
		$this->assertSame( array( 'name' => 'Marked as renewed by', 'value' => 'marker@example.com' ), $export['data'][0]['data'][1] );

		$this->assertTrue( $privacy->erase( 'marker@example.com' )['items_removed'] );
		$record = MarkRenewed::read( $this->licenses->meta( self::LAPSED, MarkRenewed::META, null ) );
		$this->assertSame( 0, $record['by'], 'The renewal stays, who marked it goes.' );
	}
}
