<?php
/**
 * Tests for keeping the update a license paid for.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker\Tests\Unit;

use AryanX\Axle\LicenseTracker\Keeper;
use Brain\Monkey\Filters;

/**
 * Covers the rules of Keeper.
 */
final class KeeperTest extends LicenseTestCase {

	/**
	 * Files to remove after a test.
	 *
	 * @var string[]
	 */
	private $files = array();

	protected function tearDown(): void {
		foreach ( $this->files as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file );
			}
		}
		parent::tearDown();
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
				'kind'      => 'plugin',
				'ignored'   => false,
				'cycle'     => 'yearly',
				'days_left' => 10,
			),
			$extra
		);
	}

	/**
	 * A zip with a plugin main file.
	 *
	 * @param array<string, string> $entries Name => content.
	 * @return string Path.
	 */
	private function zip( array $entries ): string {
		$path = tempnam( sys_get_temp_dir(), 'alck' );
		$zip  = new \ZipArchive();
		$zip->open( $path, \ZipArchive::OVERWRITE );
		foreach ( $entries as $name => $content ) {
			$zip->addFromString( $name, $content );
		}
		$zip->close();
		$this->files[] = $path;

		return $path;
	}

	public function test_eligibility_matrix(): void {
		$newer = array(
			'from'         => '2.9.3',
			'to'           => '2.9.4',
			'downloadable' => true,
		);

		$this->assertSame( '', Keeper::eligible( $this->row(), $newer, null, true, 30 ) );
		$this->assertSame( 'off', Keeper::eligible( $this->row(), $newer, null, false, 30 ) );
		$this->assertSame( 'theme', Keeper::eligible( $this->row( array( 'kind' => 'theme' ) ), $newer, null, true, 30 ) );
		$this->assertSame( 'ignored', Keeper::eligible( $this->row( array( 'ignored' => true ) ), $newer, null, true, 30 ) );
		$this->assertSame( 'no-update', Keeper::eligible( $this->row(), null, null, true, 30 ) );
		$this->assertSame( 'blocked', Keeper::eligible( $this->row(), array_merge( $newer, array( 'downloadable' => false ) ), null, true, 30 ) );
		$this->assertSame( 'lifetime', Keeper::eligible( $this->row( array( 'cycle' => 'lifetime' ) ), $newer, null, true, 30 ) );
		$this->assertSame( 'no-date', Keeper::eligible( $this->row( array( 'days_left' => null ) ), $newer, null, true, 30 ) );
		$this->assertSame( 'no-date', Keeper::eligible( $this->row( array( 'days_left' => -2 ) ), $newer, null, true, 30 ) );
		$this->assertSame( 'far', Keeper::eligible( $this->row( array( 'days_left' => 90 ) ), $newer, null, true, 30 ) );
	}

	public function test_a_version_already_kept_is_not_fetched_again(): void {
		$newer = array(
			'from'         => '2.9.3',
			'to'           => '2.9.4',
			'downloadable' => true,
		);
		$kept  = array(
			'version' => '2.9.4',
			'path'    => 'a/b.zip',
			'size'    => 1,
			'at'      => 1,
			'sha'     => 'x',
		);

		$this->assertSame( 'kept', Keeper::eligible( $this->row(), $newer, $kept, true, 30 ) );
		$this->assertSame( '', Keeper::eligible( $this->row(), array_merge( $newer, array( 'to' => '2.9.5' ) ), $kept, true, 30 ) );
	}

	public function test_a_good_package_passes(): void {
		$path = $this->zip(
			array(
				'forms/forms.php' => "<?php\n/**\n * Plugin Name: Forms\n * Version: 2.9.4\n */\n",
				'forms/readme.txt' => 'x',
			)
		);

		$this->assertSame( '', Keeper::validate( $path, 'forms/forms.php', '2.9.4' ) );
	}

	public function test_a_package_with_another_version_or_no_main_file_is_refused(): void {
		$wrong = $this->zip( array( 'forms/forms.php' => "<?php\n/* Version: 2.9.3 */\n" ) );
		$none  = $this->zip( array( 'forms/other.php' => "<?php\n/* Version: 2.9.4 */\n" ) );

		$this->assertSame( 'version', Keeper::validate( $wrong, 'forms/forms.php', '2.9.4' ) );
		$this->assertSame( 'no-main', Keeper::validate( $none, 'forms/forms.php', '2.9.4' ) );
	}

	public function test_a_package_with_unsafe_paths_is_refused(): void {
		$path = $this->zip(
			array(
				'forms/forms.php'     => "<?php\n/* Version: 2.9.4 */\n",
				'forms/../../evil.php' => '<?php',
			)
		);

		$this->assertSame( 'unsafe', Keeper::validate( $path, 'forms/forms.php', '2.9.4' ) );
	}

	public function test_something_that_is_not_a_zip_is_refused(): void {
		$path = tempnam( sys_get_temp_dir(), 'alck' );
		file_put_contents( $path, 'not a zip' );
		$this->files[] = $path;

		$this->assertSame( 'unreadable', Keeper::validate( $path, 'forms/forms.php', '2.9.4' ) );
	}

	public function test_an_unpacked_size_over_the_limit_is_refused(): void {
		Filters\expectApplied( 'axle_license_tracker_keep_unpacked_bytes' )->andReturn( 10 );
		$path = $this->zip( array( 'forms/forms.php' => "<?php\n/* Version: 2.9.4 */\n" ) );

		$this->assertSame( 'too-big', Keeper::validate( $path, 'forms/forms.php', '2.9.4' ) );
	}

	public function test_header_version_reads_common_header_styles(): void {
		$this->assertSame( '1.2.3', Keeper::header_version( "<?php\n/**\n * Version:     1.2.3\n */" ) );
		$this->assertSame( '1.2.3', Keeper::header_version( "<?php\n/* Plugin Name: X\nVersion: 1.2.3 */" ) );
		$this->assertSame( '', Keeper::header_version( '<?php echo 1;' ) );
	}

	public function test_limits_have_filters_and_floors(): void {
		Filters\expectApplied( 'axle_license_tracker_keep_window_days' )->andReturn( 9999 );
		$this->assertSame( 120, Keeper::window_days() );

		Filters\expectApplied( 'axle_license_tracker_keep_max_bytes' )->andReturn( 5 );
		$this->assertSame( 1048576, Keeper::max_bytes() );
	}

	public function test_a_stored_record_is_read_back_cleaned(): void {
		$this->assertNull( Keeper::read( array( 'version' => '1' ) ) );
		$this->assertSame( 'a/b.zip', Keeper::read( array( 'version' => '2.0', 'path' => 'a/b.zip' ) )['path'] );
	}

	public function test_every_reason_has_words(): void {
		foreach ( array( 'off', 'theme', 'ignored', 'no-update', 'blocked', 'lifetime', 'no-date', 'far', 'kept', 'no-zip', 'unreadable', 'unsafe', 'too-big', 'no-main', 'version', 'download', 'budget', 'disk' ) as $reason ) {
			$this->assertNotSame( '', Keeper::reason_text( $reason ), $reason );
		}
	}

	public function test_the_install_moves_the_old_folder_to_core_backup(): void {
		defined( 'WP_PLUGIN_DIR' ) || define( 'WP_PLUGIN_DIR', '/var/www/wp-content/plugins' );

		$args = Keeper::upgrade_args( 'forms/forms.php', 'marker' );

		$this->assertSame( 'marker', $args['package'] );
		$this->assertTrue( $args['clear_destination'] );
		$this->assertSame( array( 'slug' => 'forms', 'src' => WP_PLUGIN_DIR, 'dir' => 'plugins' ), $args['hook_extra']['temp_backup'] );
		$this->assertSame( 'forms/forms.php', $args['hook_extra']['plugin'] );
	}

	public function test_a_single_file_plugin_has_no_backup_folder(): void {
		defined( 'WP_PLUGIN_DIR' ) || define( 'WP_PLUGIN_DIR', '/var/www/wp-content/plugins' );

		$this->assertArrayNotHasKey( 'temp_backup', Keeper::upgrade_args( 'hello.php', 'marker' )['hook_extra'] );
	}
}
