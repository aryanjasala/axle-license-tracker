<?php
/**
 * Tests for the upgrade check.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker\Tests\Unit;

use AryanX\Axle\LicenseTracker\Readiness;
use Brain\Monkey\Filters;

/**
 * What a plugin declares, what its code uses and whether it can still be updated.
 */
final class ReadinessTest extends LicenseTestCase {

	/**
	 * A row.
	 *
	 * @param array $extra Fields to change.
	 * @return array
	 */
	private function row( array $extra = array() ): array {
		return array_merge(
			array(
				'state' => 'expired',
				'risk'  => 'ok',
			),
			$extra
		);
	}

	public function test_code_that_php_removed_is_found(): void {
		$code = "<?php\n\$f = create_function('', 'return 1;');\nwhile ( list( \$k, \$v ) = each( \$a ) ) {}\n\$s = \$str{0};\nmysql_connect();\n";

		$this->assertSame(
			array(
				'create_function' => 'removed',
				'curly offset'    => 'removed',
				'each'            => 'removed',
				'mysql_*'         => 'removed',
			),
			Readiness::find_in_code( $code, '8.4' )
		);
	}

	public function test_a_rule_only_counts_from_its_php_version(): void {
		$code = '<?php echo strftime( "%Y" ); echo utf8_encode( "x" ); $a = FILTER_SANITIZE_STRING;';

		$this->assertSame( array(), Readiness::find_in_code( $code, '7.4' ) );
		$this->assertSame( array( 'FILTER_SANITIZE_STRING' => 'deprecated', 'strftime' => 'deprecated' ), Readiness::find_in_code( $code, '8.1' ) );
		$this->assertArrayHasKey( 'utf8_encode', Readiness::find_in_code( $code, '8.2' ) );
	}

	public function test_methods_declarations_and_strings_are_not_calls(): void {
		$code = "<?php\nclass A { function each() {} function run() { \$this->each(); self::split(); return 'create_function(x)'; } }\n// each( \$x )\nfunction mysql_helper() {}\n";

		$this->assertSame( array(), Readiness::find_in_code( $code, '8.4' ) );
	}

	public function test_a_file_that_does_not_parse_is_skipped(): void {
		$this->assertSame( array(), Readiness::find_in_code( '<?php "unterminated', '8.4' ) );
	}

	public function test_the_rules_have_a_filter_and_ignore_bad_entries(): void {
		Filters\expectApplied( 'axle_license_tracker_upgrade_rules' )->andReturn(
			array(
				'old_thing' => array( 'since' => '8.3', 'kind' => 'removed' ),
				'bad'       => array( 'since' => 'soon' ),
				'worse'     => 'x',
			)
		);

		$this->assertSame( array( 'old_thing' => array( 'since' => '8.3', 'kind' => 'removed' ) ), Readiness::rules() );
	}

	public function test_header_requirements_are_read(): void {
		$head = "<?php\n/**\n * Plugin Name: X\n * Requires at least: 6.2\n * Requires PHP: 7.4\n * Tested up to: 6.8\n */\n";

		$this->assertSame( array( 'php' => '7.4', 'wp' => '6.2', 'tested' => '6.8' ), Readiness::header_requirements( $head ) );
		$this->assertSame( array( 'php' => '', 'wp' => '', 'tested' => '' ), Readiness::header_requirements( "<?php\n/* Plugin Name: Y */" ) );
	}

	public function test_a_plugin_is_stuck_when_the_license_or_the_download_fails(): void {
		$this->assertSame( 'expired', Readiness::stuck( $this->row() ) );
		$this->assertSame( 'invalid', Readiness::stuck( $this->row( array( 'state' => 'invalid' ) ) ) );
		$this->assertSame( 'blocked', Readiness::stuck( $this->row( array( 'state' => 'valid', 'risk' => 'blocked' ) ) ) );
		$this->assertSame( '', Readiness::stuck( $this->row( array( 'state' => 'valid' ) ) ) );
		$this->assertSame( '', Readiness::stuck( $this->row( array( 'state' => 'expiring' ) ) ) );
	}

	public function test_stuck_and_not_ready_is_the_list_that_matters(): void {
		$none = array( 'php' => '', 'wp' => '', 'tested' => '' );

		$this->assertSame( 'ready', Readiness::judge( $this->row( array( 'state' => 'valid' ) ), $none, array( 'each' => 'removed' ), '8.4', '7.2' )['verdict'] );
		$this->assertSame( 'stuck', Readiness::judge( $this->row(), $none, array(), '8.4', '7.2' )['verdict'] );

		$bad = Readiness::judge( $this->row(), $none, array( 'each' => 'removed' ), '8.4', '7.2' );
		$this->assertSame( 'not-ready', $bad['verdict'] );
		$this->assertStringContainsString( 'each, removed in PHP 8.0', $bad['signals'][0] );
	}

	public function test_declared_requirements_count_against_the_target(): void {
		$declared = array( 'php' => '8.5', 'wp' => '7.3', 'tested' => '6.4' );
		$judged   = Readiness::judge( $this->row(), $declared, array(), '8.4', '7.2.1' );

		$this->assertSame( 'not-ready', $judged['verdict'] );
		$this->assertCount( 3, $judged['signals'] );

		// Tested up to 7.2 is enough for 7.2.1.
		$this->assertSame( array(), Readiness::judge( $this->row(), array( 'php' => '', 'wp' => '', 'tested' => '7.2' ), array(), '8.4', '7.2.1' )['signals'] );
		// An unknown WordPress target makes no WordPress claim.
		$this->assertSame( array(), Readiness::judge( $this->row(), array( 'php' => '', 'wp' => '9.0', 'tested' => '1.0' ), array(), '8.4', '0' )['signals'] );
	}

	public function test_targets_fall_back_to_safe_defaults(): void {
		$GLOBALS['wp_version'] = '7.2';

		$this->assertSame( array( 'php' => '8.4', 'wp' => '7.2' ), Readiness::targets() );
		$this->assertSame( array( 'php' => '8.3', 'wp' => '7.3' ), Readiness::targets( '8.3', '7.3' ) );
		$this->assertSame( array( 'php' => '8.4', 'wp' => '7.2' ), Readiness::targets( 'eight', 'next' ) );
	}

	public function test_the_csv_lists_every_plugin_and_guards_formulas(): void {
		$csv = Readiness::csv(
			array(
				'rows' => array(
					array(
						'name'    => '=Evil',
						'version' => '1.0',
						'state'   => 'expired',
						'stuck'   => 'expired',
						'php'     => '7.4',
						'wp'      => '',
						'tested'  => '6.8',
						'verdict' => 'not-ready',
						'signals' => array( 'Uses each, removed in PHP 8.0.' ),
						'kept'    => '1.0',
						'renewal' => '2026-01-01',
					),
				),
			)
		);

		$lines = explode( "\r\n", trim( $csv ) );
		$this->assertCount( 2, $lines );
		$this->assertStringStartsWith( '"plugin","version"', $lines[0] );
		$this->assertStringContainsString( "\"'=Evil\"", $lines[1] );
		$this->assertStringContainsString( 'not-ready', $lines[1] );
	}
}
