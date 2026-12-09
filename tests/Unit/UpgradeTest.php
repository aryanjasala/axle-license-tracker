<?php
/**
 * Tests for the one-time move of stored data.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker\Tests\Unit;

use AryanX\Axle\LicenseTracker\Licenses;
use AryanX\Axle\LicenseTracker\Upgrade;
use Brain\Monkey\Functions;

/**
 * Covers Upgrade.
 */
final class UpgradeTest extends TestCase {

	/**
	 * The database before the test.
	 *
	 * @var mixed
	 */
	private $saved_wpdb;

	/**
	 * Post ids whose cache was cleaned.
	 *
	 * @var int[]
	 */
	private array $cleaned = array();

	protected function setUp(): void {
		parent::setUp();
		$this->saved_wpdb = $GLOBALS['wpdb'] ?? null;
		$this->cleaned    = array();
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'clean_post_cache' )->alias(
			function ( $id ) {
				$this->cleaned[] = (int) $id;
			}
		);
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->saved_wpdb;
		parent::tearDown();
	}

	/**
	 * A database with old records: post id => post type, and meta rows.
	 *
	 * @param array<int, string>     $posts Post types by id.
	 * @param array<int, array>      $meta  Rows of post_id and meta_key.
	 * @return object
	 */
	private function wpdb( array $posts, array $meta ) {
		return new class( $posts, $meta ) {

			/**
			 * Posts table name.
			 *
			 * @var string
			 */
			public $posts = 'wp_posts';

			/**
			 * Postmeta table name.
			 *
			 * @var string
			 */
			public $postmeta = 'wp_postmeta';

			/**
			 * Post types by id.
			 *
			 * @var array<int, string>
			 */
			public $types;

			/**
			 * Meta rows.
			 *
			 * @var array<int, array>
			 */
			public $meta;

			/**
			 * Sets up the rows.
			 *
			 * @param array<int, string> $types Post types by id.
			 * @param array<int, array>  $meta  Meta rows.
			 */
			public function __construct( array $types, array $meta ) {
				$this->types = $types;
				$this->meta  = $meta;
			}

			/**
			 * Escapes LIKE wildcards.
			 *
			 * @param string $text Text.
			 * @return string
			 */
			public function esc_like( $text ) {
				return addcslashes( $text, '_%\\' );
			}

			/**
			 * Keeps the query and its arguments together.
			 *
			 * @param string $query Query.
			 * @param mixed  ...$args Arguments.
			 * @return array
			 */
			public function prepare( $query, ...$args ) {
				return array( $query, $args );
			}

			/**
			 * The ids of posts of a type.
			 *
			 * @param array $prepared Query and arguments.
			 * @return int[]
			 */
			public function get_col( $prepared ) {
				list( $type, $limit ) = $prepared[1];

				return array_slice( array_keys( array_filter( $this->types, static fn( $t ) => $t === $type ) ), 0, $limit );
			}

			/**
			 * Runs one of the two updates.
			 *
			 * @param array $prepared Query and arguments.
			 * @return int
			 */
			public function query( $prepared ) {
				preg_match( '/IN \( ([\d,]+) \)/', $prepared[0], $match );
				$ids = array_map( 'intval', explode( ',', $match[1] ) );
				if ( false !== strpos( $prepared[0], 'postmeta' ) ) {
					list( $prefix, $from ) = $prepared[1];
					foreach ( $this->meta as $i => $row ) {
						if ( in_array( $row['post_id'], $ids, true ) && 0 === strpos( $row['meta_key'], '_alc_' ) ) {
							$this->meta[ $i ]['meta_key'] = $prefix . substr( $row['meta_key'], $from - 1 );
						}
					}
					return 1;
				}
				foreach ( $ids as $id ) {
					$this->types[ $id ] = $prepared[1][0];
				}
				return count( $ids );
			}
		};
	}

	public function test_old_records_move_to_the_new_post_type_and_meta_prefix_once(): void {
		$GLOBALS['wpdb'] = $this->wpdb(
			array(
				3 => 'alc_license',
				4 => 'post',
				7 => 'alc_license',
			),
			array(
				array(
					'post_id'  => 3,
					'meta_key' => '_alc_component',
				),
				array(
					'post_id'  => 3,
					'meta_key' => '_alc_key_fp',
				),
				array(
					'post_id'  => 4,
					'meta_key' => '_alc_other',
				),
				array(
					'post_id'  => 7,
					'meta_key' => '_edit_lock',
				),
			)
		);

		Upgrade::maybe_run();

		$db = $GLOBALS['wpdb'];
		$this->assertSame(
			array(
				3 => Licenses::POST_TYPE,
				4 => 'post',
				7 => Licenses::POST_TYPE,
			),
			$db->types
		);
		$this->assertSame( array( '_axle_license_component', '_axle_license_key_fp', '_alc_other', '_edit_lock' ), array_column( $db->meta, 'meta_key' ), 'Only the old records\' keys move.' );
		$this->assertSame( array( 3, 7 ), $this->cleaned );
		$this->assertSame( Upgrade::VERSION, $this->options[ Upgrade::VERSION_OPTION ] );

		// Done: a second load does nothing.
		$GLOBALS['wpdb'] = null;
		Upgrade::maybe_run();
		$this->assertSame( array( 3, 7 ), $this->cleaned );
	}

	public function test_a_site_without_old_records_is_marked_done(): void {
		$GLOBALS['wpdb'] = $this->wpdb( array( 1 => 'post' ), array() );

		Upgrade::maybe_run();

		$this->assertSame( Upgrade::VERSION, $this->options[ Upgrade::VERSION_OPTION ] );
		$this->assertSame( array(), $this->cleaned );
	}

	public function test_the_new_names_are_long_enough_for_wordpress(): void {
		$this->assertLessThanOrEqual( 20, strlen( Licenses::POST_TYPE ), 'Post type names are at most 20 characters.' );
		$this->assertStringStartsWith( 'axle_license_', Licenses::POST_TYPE );
	}
	public function test_every_site_of_a_network_gets_the_reporter_role_once(): void {
		$GLOBALS['wpdb'] = $this->wpdb( array(), array() );
		Functions\when( 'is_multisite' )->justReturn( true );
		$roles = array();
		Functions\when( 'get_role' )->alias(
			static function ( $role ) use ( &$roles ) {
				return $roles[ $role ] ?? null;
			}
		);
		Functions\expect( 'add_role' )->once()->andReturnUsing(
			static function ( $role ) use ( &$roles ) {
				$roles[ $role ] = (object) array( 'name' => $role );
				return $roles[ $role ];
			}
		);

		// A subsite of a network-activated plugin, on its first load or after this update.
		$this->options[ Upgrade::VERSION_OPTION ] = 1;
		Upgrade::maybe_run();
		$this->assertArrayHasKey( 'axle_license_reporter', $roles );
		$this->assertSame( Upgrade::VERSION, $this->options[ Upgrade::VERSION_OPTION ] );

		// Done once: a role an admin removes later stays removed.
		$roles = array();
		Upgrade::maybe_run();
		$this->assertSame( array(), $roles );
	}

	public function test_a_new_site_in_a_network_where_the_plugin_is_network_active_gets_the_role(): void {
		Functions\when( 'plugin_basename' )->justReturn( 'axle-license-tracker/axle-license-tracker.php' );
		Functions\when( 'get_site_option' )->justReturn( array( 'axle-license-tracker/axle-license-tracker.php' => time() ) );
		Functions\expect( 'switch_to_blog' )->once()->with( 12 );
		Functions\expect( 'restore_current_blog' )->once();
		Functions\when( 'get_role' )->justReturn( null );
		Functions\expect( 'add_role' )->once();

		\AryanX\Axle\LicenseTracker\Lifecycle::initialize_site( (object) array( 'blog_id' => 12 ) );
	}
}
