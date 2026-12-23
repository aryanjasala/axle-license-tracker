<?php
/**
 * Tests for asking the owner of a license.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker\Tests\Unit;

use AryanX\Axle\LicenseTracker\Ask;
use AryanX\Axle\LicenseTracker\Licenses;
use AryanX\Axle\LicenseTracker\Tracker;
use AryanX\Axle\LicenseTracker\Usage;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mockery;

/**
 * The link, the rules for sending, and what an answer does.
 */
final class AskTest extends LicenseTestCase {

	private const ID = 'plugin:wp-rocket/wp-rocket.php';

	/**
	 * Records.
	 *
	 * @var Licenses
	 */
	private $licenses;

	protected function setUp(): void {
		parent::setUp();
		$this->licenses = new Licenses();
		Functions\when( 'wp_generate_password' )->justReturn( 'abcdefghijklmnopqrstuvwxyz012345' );
	}

	/**
	 * A row.
	 *
	 * @param array $extra Fields to change.
	 * @return array
	 */
	private function row( array $extra = array() ): array {
		return array_merge(
			array(
				'id'          => self::ID,
				'name'        => 'WP Rocket',
				'tracked'     => true,
				'ignored'     => false,
				'owner_email' => 'owner@example.com',
				'cycle'       => 'yearly',
				'days_left'   => 20,
				'renewal'     => '2027-01-20',
			),
			$extra
		);
	}

	public function test_a_link_holds_the_record_id_and_only_a_hash_is_kept(): void {
		$made = Ask::make_token( 42 );

		$this->assertSame( '42.abcdefghijklmnopqrstuvwxyz012345', $made['token'] );
		$this->assertSame( hash( 'sha256', 'abcdefghijklmnopqrstuvwxyz012345' ), $made['hash'] );
		$this->assertStringNotContainsString( 'abcdefghijklmnop', $made['hash'] );
	}

	public function test_only_a_well_formed_link_is_split(): void {
		$this->assertSame( array( 42, 'abcdefghijklmnopqrstuvwxyz012345' ), Ask::split_token( '42.abcdefghijklmnopqrstuvwxyz012345' ) );
		foreach ( array( '', '42', '42.short', '0.abcdefghijklmnopqrstuvwxyz012345', '-1.abcdefghijklmnopqrstuvwxyz012345', '4x.abcdefghijklmnopqrstuvwxyz012345', "42.abcdefghijklmnopqrstuvwxyz01234\n" ) as $bad ) {
			$this->assertNull( Ask::split_token( $bad ), $bad );
		}
	}

	public function test_a_link_works_once_before_it_expires_and_never_after_too_many_guesses(): void {
		$random = 'abcdefghijklmnopqrstuvwxyz012345';
		$record = array(
			'hash'    => hash( 'sha256', $random ),
			'expires' => 2000,
			'tries'   => 0,
			'used'    => 0,
		);

		$this->assertSame( '', Ask::check( $record, $random, 1000 ) );
		$this->assertSame( 'none', Ask::check( null, $random, 1000 ) );
		$this->assertSame( 'wrong', Ask::check( $record, 'zzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzz', 1000 ) );
		$this->assertSame( 'expired', Ask::check( $record, $random, 2001 ) );
		$this->assertSame( 'used', Ask::check( array_merge( $record, array( 'used' => 5 ) ), $random, 1000 ) );
		$this->assertSame( 'locked', Ask::check( array_merge( $record, array( 'tries' => Ask::MAX_TRIES ) ), $random, 1000 ), 'The right link is locked too, after five wrong guesses.' );
	}

	public function test_the_rules_for_sending(): void {
		$window = 30;

		$this->assertSame( '', Ask::due( $this->row(), null, true, $window ) );
		$this->assertSame( 'off', Ask::due( $this->row(), null, false, $window ) );
		$this->assertSame( 'ignored', Ask::due( $this->row( array( 'ignored' => true ) ), null, true, $window ) );
		$this->assertSame( 'ignored', Ask::due( $this->row( array( 'tracked' => false ) ), null, true, $window ) );
		$this->assertSame( 'no-owner', Ask::due( $this->row( array( 'owner_email' => '' ) ), null, true, $window ) );
		$this->assertSame( 'no-date', Ask::due( $this->row( array( 'days_left' => null ) ), null, true, $window ) );
		$this->assertSame( 'no-date', Ask::due( $this->row( array( 'days_left' => -2 ) ), null, true, $window ) );
		$this->assertSame( 'no-date', Ask::due( $this->row( array( 'cycle' => 'lifetime' ) ), null, true, $window ) );
		$this->assertSame( 'far', Ask::due( $this->row( array( 'days_left' => 31 ) ), null, true, $window ) );
		$this->assertSame( 'asked', Ask::due( $this->row(), array( 'renewal' => '2027-01-20' ), true, $window ), 'One email for each renewal date.' );
		$this->assertSame( '', Ask::due( $this->row( array( 'renewal' => '2028-01-20' ) ), array( 'renewal' => '2027-01-20' ), true, $window ), 'The next renewal is a new question.' );
	}

	public function test_the_window_has_a_filter_with_limits(): void {
		$this->assertSame( 30, Ask::window_days() );
		Filters\expectApplied( 'axle_license_tracker_ask_days' )->andReturn( 9999 );
		$this->assertSame( 120, Ask::window_days() );
	}

	public function test_a_stored_answer_is_read_back_cleaned(): void {
		$this->assertNull( Ask::read_answer( null ) );
		$this->assertNull( Ask::read_answer( array( 'answer' => 'maybe' ) ) );
		$this->assertSame( array( 'answer' => 'lapse', 'at' => 5, 'renewal' => '2027-01-20' ), Ask::read_answer( array( 'answer' => 'lapse', 'at' => '5', 'renewal' => '2027-01-20', 'extra' => 1 ) ) );
	}

	public function test_renew_is_recorded_and_changes_nothing_else(): void {
		$tracker = Mockery::mock( Tracker::class );
		$tracker->shouldNotReceive( 'ignore' );
		$ask = new Ask( $tracker, $this->licenses, new Usage( $tracker, $this->licenses ) );
		Actions\expectDone( 'axle_license_tracker_answered' )->once()->with( $this->row(), 'renew' );

		$ask->record_answer( $this->row(), 'renew' );

		$this->assertSame( 'renew', $ask->answer( self::ID )['answer'] );
		$this->assertSame( '2027-01-20', $ask->answer( self::ID )['renewal'] );
	}

	public function test_let_it_lapse_ignores_the_license_through_the_existing_path(): void {
		$tracker = Mockery::mock( Tracker::class );
		$tracker->shouldReceive( 'ignore' )->once()->with( self::ID, true, Mockery::on( static function ( $note ) {
			return false !== strpos( $note, 'Let it lapse' );
		} ), 0 );
		$ask = new Ask( $tracker, $this->licenses, new Usage( $tracker, $this->licenses ) );

		$ask->record_answer( $this->row(), 'lapse' );

		$this->assertSame( 'lapse', $ask->answer( self::ID )['answer'] );
	}

	public function test_reminders_stop_for_an_answered_renewal_only(): void {
		$tracker = Mockery::mock( Tracker::class );
		$tracker->shouldReceive( 'ignore' );
		$ask = new Ask( $tracker, $this->licenses, new Usage( $tracker, $this->licenses ) );

		$this->assertFalse( $ask->skip_reminder( false, $this->row() ) );

		$ask->record_answer( $this->row(), 'renew' );
		$this->assertTrue( $ask->skip_reminder( false, $this->row() ) );
		$this->assertFalse( $ask->skip_reminder( false, $this->row( array( 'renewal' => '2028-01-20' ) ) ), 'The next renewal is asked again.' );
		$this->assertTrue( $ask->skip_reminder( true, $this->row( array( 'renewal' => '2028-01-20' ) ) ), 'A skip set elsewhere stays.' );

		$ask->clear( self::ID );
		$this->assertFalse( $ask->skip_reminder( false, $this->row() ) );
	}

	public function test_every_reason_has_words(): void {
		foreach ( array( 'off', 'ignored', 'no-owner', 'no-date', 'far', 'asked' ) as $reason ) {
			$this->assertNotSame( '', Ask::reason_text( $reason ), $reason );
		}
	}

	/**
	 * Stubs what send() calls, with the mail result.
	 *
	 * @param bool $result What wp_mail() answers.
	 */
	private function mailer( bool $result ): void {
		Functions\when( 'get_bloginfo' )->justReturn( 'Example' );
		Functions\when( 'add_query_arg' )->alias(
			static function ( $args, $url ) {
				return $url . '?' . http_build_query( $args );
			}
		);
		Functions\when( 'get_post_type' )->justReturn( Licenses::POST_TYPE );
		Functions\when( 'wp_mail' )->justReturn( $result );
	}

	public function test_a_failed_email_does_not_count_as_asked(): void {
		$this->mailer( false );
		$tracker = Mockery::mock( Tracker::class );
		$ask     = new Ask( $tracker, $this->licenses, new Usage( $tracker, $this->licenses ) );
		$row     = $this->row( array( 'cost' => null, 'currency' => 'USD' ) );

		$this->assertFalse( $ask->send( $row ) );

		$ask->set_enabled( self::ID, true );
		$this->assertSame( '', $ask->why_not( $row ), 'The next run asks again.' );
	}

	public function test_a_successful_email_counts_as_asked(): void {
		$this->mailer( true );
		$tracker = Mockery::mock( Tracker::class );
		$ask     = new Ask( $tracker, $this->licenses, new Usage( $tracker, $this->licenses ) );
		$row     = $this->row( array( 'cost' => null, 'currency' => 'USD' ) );

		$this->assertTrue( $ask->send( $row ) );

		$ask->set_enabled( self::ID, true );
		$this->assertSame( 'asked', $ask->why_not( $row ) );
	}

	public function test_stopping_ends_a_link_that_is_out(): void {
		$this->mailer( true );
		$tracker = Mockery::mock( Tracker::class );
		$ask     = new Ask( $tracker, $this->licenses, new Usage( $tracker, $this->licenses ) );
		$row     = $this->row( array( 'cost' => null, 'currency' => 'USD' ) );
		$ask->set_enabled( self::ID, true );
		$ask->send( $row );

		$ask->set_enabled( self::ID, false );
		$ask->set_enabled( self::ID, true );

		$this->assertSame( '', $ask->why_not( $row ), 'A new link can be sent, the old one is gone.' );
	}
}
