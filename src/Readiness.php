<?php
/**
 * Which premium plugins are stuck on their version, and whether they can follow a PHP or WordPress upgrade.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Before the host drops a PHP version or a client asks for a WordPress
 * update, this answers one question: which premium plugins cannot be updated
 * because their license lapsed, and which of those look unable to run on the
 * new version.
 *
 * Three things are read, none of them run:
 *
 * - what the plugin declares: Requires PHP, Requires at least and Tested up to
 *   from its header and from the vendor's update data;
 * - a token scan of its PHP files for functions and syntax removed or
 *   deprecated in the target PHP, with the same depth and size limits as the
 *   fingerprint scan and a time limit;
 * - the license state: a plugin that cannot get updates is "stuck".
 *
 * Stuck and not ready is the list that matters.
 */
class Readiness {

	/**
	 * Component rows.
	 *
	 * @var Tracker
	 */
	private Tracker $tracker;

	/**
	 * File lister shared with the fingerprint scan.
	 *
	 * @var Scanner
	 */
	private Scanner $scanner;

	/**
	 * Sets up the check.
	 *
	 * @param Tracker $tracker Component rows.
	 * @param Scanner $scanner File lister.
	 */
	public function __construct( Tracker $tracker, Scanner $scanner ) {
		$this->tracker = $tracker;
		$this->scanner = $scanner;
	}

	/**
	 * Functions and syntax each PHP version removed or deprecated.
	 *
	 * @return array<string, array{since: string, kind: string}> Name => the version it came in and removed or deprecated.
	 */
	public static function rules(): array {
		$rules = array(
			'create_function'          => array( '8.0', 'removed' ),
			'each'                     => array( '8.0', 'removed' ),
			'money_format'             => array( '8.0', 'removed' ),
			'get_magic_quotes_gpc'     => array( '8.0', 'removed' ),
			'get_magic_quotes_runtime' => array( '8.0', 'removed' ),
			'fgetss'                   => array( '8.0', 'removed' ),
			'hebrevc'                  => array( '8.0', 'removed' ),
			'convert_cyr_string'       => array( '8.0', 'removed' ),
			'restore_include_path'     => array( '8.0', 'removed' ),
			'strftime'                 => array( '8.1', 'deprecated' ),
			'gmstrftime'               => array( '8.1', 'deprecated' ),
			'date_sunrise'             => array( '8.1', 'deprecated' ),
			'date_sunset'              => array( '8.1', 'deprecated' ),
			'mhash'                    => array( '8.1', 'deprecated' ),
			'utf8_encode'              => array( '8.2', 'deprecated' ),
			'utf8_decode'              => array( '8.2', 'deprecated' ),
			'FILTER_SANITIZE_STRING'   => array( '8.1', 'deprecated' ),
			'FILTER_SANITIZE_STRIPPED' => array( '8.1', 'deprecated' ),
			'mcrypt_*'                 => array( '7.2', 'removed' ),
			'mysql_*'                  => array( '7.0', 'removed' ),
			'ereg*'                    => array( '7.0', 'removed' ),
			'split'                    => array( '7.0', 'removed' ),
			'curly offset'             => array( '8.0', 'removed' ),
			'${var} in strings'        => array( '8.2', 'deprecated' ),
		);

		$clean = array();
		foreach ( $rules as $name => $rule ) {
			$clean[ $name ] = array(
				'since' => $rule[0],
				'kind'  => $rule[1],
			);
		}

		/**
		 * Filters what the check looks for in plugin code.
		 *
		 * @param array<string, mixed> $rules Name (a trailing * matches a prefix) => `since` PHP version and `kind`, removed or deprecated. "curly offset" and "${var} in strings" are syntax checks.
		 */
		$filtered = apply_filters( 'axle_license_tracker_upgrade_rules', $clean );
		$out      = array();
		foreach ( (array) $filtered as $name => $rule ) {
			if ( is_array( $rule ) && isset( $rule['since'] ) && preg_match( '/^\d+\.\d+$/', (string) $rule['since'] ) ) {
				$out[ (string) $name ] = array(
					'since' => (string) $rule['since'],
					'kind'  => 'removed' === ( $rule['kind'] ?? '' ) ? 'removed' : 'deprecated',
				);
			}
		}

		return $out;
	}

	/**
	 * What PHP code uses that the target PHP removed or deprecated.
	 *
	 * @param string $code   PHP source.
	 * @param string $target Target PHP version, such as 8.4.
	 * @return array<string, string> Rule name => removed or deprecated.
	 */
	public static function find_in_code( string $code, string $target ): array {
		$rules = array();
		foreach ( self::rules() as $name => $rule ) {
			if ( version_compare( $target, $rule['since'], '>=' ) ) {
				$rules[ $name ] = $rule['kind'];
			}
		}
		if ( ! $rules ) {
			return array();
		}

		$tokens = @token_get_all( $code ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A file that does not parse is skipped.
		$found  = array();
		$count  = count( $tokens );
		for ( $i = 0; $i < $count; $i++ ) {
			$token = $tokens[ $i ];
			if ( ! is_array( $token ) ) {
				continue;
			}
			if ( T_DOLLAR_OPEN_CURLY_BRACES === $token[0] && isset( $rules['${var} in strings'] ) ) {
				$found['${var} in strings'] = $rules['${var} in strings'];
				continue;
			}
			if ( T_VARIABLE === $token[0] && isset( $rules['curly offset'] ) && isset( $tokens[ $i + 1 ] ) && '{' === $tokens[ $i + 1 ] ) {
				$found['curly offset'] = $rules['curly offset'];
				continue;
			}
			if ( T_STRING !== $token[0] ) {
				continue;
			}
			$name = (string) $token[1];
			$rule = self::match_name( $name, $rules );
			if ( '' === $rule ) {
				continue;
			}
			$next = self::next_significant( $tokens, $i + 1 );
			$prev = self::previous_significant( $tokens, $i - 1 );
			// A call or a constant, not a method, a property, a class constant or a declaration.
			if ( is_array( $prev ) && in_array( $prev[0], array( T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_CONST, T_NEW, T_CLASS, T_NAMESPACE, T_USE ), true ) ) {
				continue;
			}
			$is_constant = strtoupper( $name ) === $name;
			if ( $is_constant ? '(' === $next : '(' !== $next ) {
				continue;
			}
			$found[ $rule ] = $rules[ $rule ];
		}

		ksort( $found );

		return $found;
	}

	/**
	 * The rule a name falls under, '' for none.
	 *
	 * @param string                $name  Function or constant name.
	 * @param array<string, string> $rules Rules in force.
	 * @return string
	 */
	private static function match_name( string $name, array $rules ): string {
		if ( isset( $rules[ $name ] ) ) {
			return $name;
		}
		$lower = strtolower( $name );
		if ( isset( $rules[ $lower ] ) ) {
			return $lower;
		}
		foreach ( array_keys( $rules ) as $rule ) {
			if ( '*' === substr( $rule, -1 ) && 0 === strpos( $lower, substr( $rule, 0, -1 ) ) ) {
				return $rule;
			}
		}

		return '';
	}

	/**
	 * The next token that is not whitespace or a comment.
	 *
	 * @param array $tokens Tokens.
	 * @param int   $from   Index.
	 * @return array|string|null
	 */
	private static function next_significant( array $tokens, int $from ) {
		$count = count( $tokens );
		for ( $i = $from; $i < $count; $i++ ) {
			if ( is_array( $tokens[ $i ] ) && in_array( $tokens[ $i ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}

			return $tokens[ $i ];
		}

		return null;
	}

	/**
	 * The previous token that is not whitespace or a comment.
	 *
	 * @param array $tokens Tokens.
	 * @param int   $from   Index.
	 * @return array|string|null
	 */
	private static function previous_significant( array $tokens, int $from ) {
		for ( $i = $from; $i >= 0; $i-- ) {
			if ( is_array( $tokens[ $i ] ) && in_array( $tokens[ $i ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}

			return $tokens[ $i ];
		}

		return null;
	}

	/**
	 * Reads the requirements a plugin header declares.
	 *
	 * @param string $head Start of the main file.
	 * @return array{php: string, wp: string, tested: string}
	 */
	public static function header_requirements( string $head ): array {
		$out = array(
			'php'    => '',
			'wp'     => '',
			'tested' => '',
		);
		foreach ( array(
			'php'    => 'Requires PHP',
			'wp'     => 'Requires at least',
			'tested' => 'Tested up to',
		) as $key => $label ) {
			if ( preg_match( '/^[ \t\/*#@]*' . preg_quote( $label, '/' ) . ':[ \t]*([0-9][0-9.]*)/mi', str_replace( "\r", "\n", $head ), $match ) ) {
				$out[ $key ] = $match[1];
			}
		}

		return $out;
	}

	/**
	 * What the vendor's update data says, which can be newer than the installed header.
	 *
	 * @param string $file Plugin file.
	 * @return array{php: string, wp: string, tested: string}
	 */
	public static function update_requirements( string $file ): array {
		$out       = array(
			'php'    => '',
			'wp'     => '',
			'tested' => '',
		);
		$transient = get_site_transient( 'update_plugins' );
		if ( ! is_object( $transient ) ) {
			return $out;
		}
		foreach ( array( 'response', 'no_update' ) as $list ) {
			$items = isset( $transient->{$list} ) && is_array( $transient->{$list} ) ? $transient->{$list} : array();
			if ( ! isset( $items[ $file ] ) ) {
				continue;
			}
			$entry = is_object( $items[ $file ] ) ? get_object_vars( $items[ $file ] ) : (array) $items[ $file ];
			foreach ( array(
				'php'    => 'requires_php',
				'wp'     => 'requires',
				'tested' => 'tested',
			) as $key => $field ) {
				$value = isset( $entry[ $field ] ) && is_scalar( $entry[ $field ] ) ? (string) $entry[ $field ] : '';
				if ( preg_match( '/^[0-9][0-9.]*$/', $value ) ) {
					$out[ $key ] = $value;
				}
			}
			break;
		}

		return $out;
	}

	/**
	 * Whether a plugin cannot get updates now.
	 *
	 * @param array $row Component row.
	 * @return string '' when it can; else expired, invalid or blocked.
	 */
	public static function stuck( array $row ): string {
		if ( in_array( $row['state'], array( 'expired', 'invalid' ), true ) ) {
			return (string) $row['state'];
		}
		if ( 'blocked' === $row['risk'] ) {
			return 'blocked';
		}

		return '';
	}

	/**
	 * Judges one plugin.
	 *
	 * @param array  $row      Component row.
	 * @param array  $declared Header and vendor data merged: php, wp, tested.
	 * @param array  $code     Result of find_in_code(), or null when the files were not read.
	 * @param string $php      Target PHP version.
	 * @param string $wp       Target WordPress version.
	 * @return array{stuck: string, signals: string[], verdict: string}
	 *         verdict is ready (it can still be updated), stuck (stuck, nothing found) or not-ready (stuck, with a problem).
	 */
	public static function judge( array $row, array $declared, ?array $code, string $php, string $wp ): array {
		$stuck    = self::stuck( $row );
		$signals  = array();
		$wp_known = '0' !== $wp;
		$wp_minor = implode( '.', array_slice( explode( '.', $wp ), 0, 2 ) );
		if ( $wp_known && '' !== $declared['wp'] && version_compare( $declared['wp'], $wp, '>' ) ) {
			/* translators: %s: WordPress version. */
			$signals[] = sprintf( __( 'Needs WordPress %s or later.', 'axle-license-tracker' ), $declared['wp'] );
		}
		if ( $wp_known && '' !== $declared['tested'] && version_compare( $declared['tested'], $wp_minor, '<' ) ) {
			/* translators: %s: WordPress version. */
			$signals[] = sprintf( __( 'Only tested up to WordPress %s.', 'axle-license-tracker' ), $declared['tested'] );
		}
		if ( '' !== $declared['php'] && version_compare( $declared['php'], $php, '>' ) ) {
			/* translators: %s: PHP version. */
			$signals[] = sprintf( __( 'Needs PHP %s or later.', 'axle-license-tracker' ), $declared['php'] );
		}
		foreach ( (array) $code as $name => $kind ) {
			$signals[] = 'removed' === $kind
				/* translators: 1: function or syntax, 2: PHP version. */
				? sprintf( __( 'Uses %1$s, removed in PHP %2$s.', 'axle-license-tracker' ), $name, (string) self::rules()[ $name ]['since'] )
				/* translators: 1: function or syntax, 2: PHP version. */
				: sprintf( __( 'Uses %1$s, deprecated in PHP %2$s.', 'axle-license-tracker' ), $name, (string) self::rules()[ $name ]['since'] );
		}

		if ( '' === $stuck ) {
			$verdict = 'ready';
		} else {
			$verdict = $signals ? 'not-ready' : 'stuck';
		}

		return array(
			'stuck'   => $stuck,
			'signals' => $signals,
			'verdict' => $verdict,
		);
	}

	/**
	 * Target PHP and WordPress versions, from the request or the defaults.
	 *
	 * @param string $php Wanted PHP version, or ''.
	 * @param string $wp  Wanted WordPress version, or ''.
	 * @return array{php: string, wp: string}
	 */
	public static function targets( string $php = '', string $wp = '' ): array {
		/**
		 * Filters the PHP version the check looks ahead to when none is chosen.
		 *
		 * @param string $version Default 8.4.
		 */
		$default_php = (string) apply_filters( 'axle_license_tracker_upgrade_php', '8.4' );
		$default_php = preg_match( '/^\d+\.\d+$/', $default_php ) ? $default_php : '8.4';

		$current_wp = isset( $GLOBALS['wp_version'] ) ? (string) $GLOBALS['wp_version'] : '';
		/**
		 * Filters the WordPress version the check looks ahead to when none is chosen.
		 *
		 * @param string $version Default the installed version.
		 */
		$default_wp = (string) apply_filters( 'axle_license_tracker_upgrade_wp', $current_wp );

		return array(
			'php' => preg_match( '/^\d+\.\d+(\.\d+)?$/', $php ) ? $php : $default_php,
			'wp'  => preg_match( '/^\d+\.\d+(\.\d+)?$/', $wp ) ? $wp : ( preg_match( '/^\d+\.\d+(\.\d+)?$/', $default_wp ) ? $default_wp : '0' ),
		);
	}

	/**
	 * The check.
	 *
	 * @param string $php Target PHP version.
	 * @param string $wp  Target WordPress version.
	 * @return array{php: string, wp: string, rows: array[], unscanned: int}
	 */
	public function build( string $php, string $wp ): array {
		/**
		 * Filters the seconds one check may spend reading plugin files. A plugin not read in time shows as not scanned and is read on the next run.
		 *
		 * @param int $seconds Default 15, from 1 to 120.
		 */
		$budget    = max( 1, min( 120, (int) apply_filters( 'axle_license_tracker_upgrade_scan_seconds', 15 ) ) );
		$start     = time();
		$rows      = array();
		$unscanned = 0;
		foreach ( $this->tracker->rows() as $row ) {
			if ( 'plugin' !== $row['kind'] || ! $row['tracked'] || $row['ignored'] || 'premium' !== $row['type'] ) {
				continue;
			}
			$code = null;
			if ( '' !== self::stuck( $row ) ) {
				$code = $this->scan( $row, $php, $start + $budget );
				if ( null === $code ) {
					++$unscanned;
				}
			}
			$declared = $this->declared( $row );
			$judged   = self::judge( $row, $declared, $code, $php, $wp );
			$rows[]   = array(
				'id'      => (string) $row['id'],
				'name'    => (string) $row['name'],
				'version' => (string) $row['version'],
				'state'   => (string) $row['state'],
				'stuck'   => $judged['stuck'],
				'php'     => $declared['php'],
				'wp'      => $declared['wp'],
				'tested'  => $declared['tested'],
				'signals' => $judged['signals'],
				'verdict' => $judged['verdict'],
				'scanned' => null !== $code || '' === $judged['stuck'],
				'kept'    => (string) ( $row['kept'] ?? '' ),
				'renewal' => (string) $row['renewal'],
			);
		}

		$order = array(
			'not-ready' => 0,
			'stuck'     => 1,
			'ready'     => 2,
		);
		usort(
			$rows,
			static function ( array $a, array $b ) use ( $order ): int {
				return array( $order[ $a['verdict'] ], $a['name'] ) <=> array( $order[ $b['verdict'] ], $b['name'] );
			}
		);

		/**
		 * Filters the rows of the upgrade check.
		 *
		 * @param array[] $rows One per premium plugin: id, name, version, state, stuck, php, wp, tested, signals, verdict, scanned, kept, renewal.
		 * @param string  $php  Target PHP version.
		 * @param string  $wp   Target WordPress version.
		 */
		$rows = (array) apply_filters( 'axle_license_tracker_upgrade_rows', $rows, $php, $wp );

		/**
		 * Fires after the upgrade check ran.
		 *
		 * @param array[] $rows Rows.
		 * @param string  $php  Target PHP version.
		 * @param string  $wp   Target WordPress version.
		 */
		do_action( 'axle_license_tracker_upgrade_checked', $rows, $php, $wp );

		return array(
			'php'       => $php,
			'wp'        => $wp,
			'rows'      => $rows,
			'unscanned' => $unscanned,
		);
	}

	/**
	 * What a plugin declares: the vendor's update data wins over the installed header.
	 *
	 * @param array $row Component row.
	 * @return array{php: string, wp: string, tested: string}
	 */
	private function declared( array $row ): array {
		$head = '';
		$main = WP_PLUGIN_DIR . '/' . $row['file'];
		if ( is_readable( $main ) ) {
			$head = (string) file_get_contents( $main, false, null, 0, 8192 ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- A local plugin file; only its header is read.
		}
		$header = self::header_requirements( $head );
		$vendor = self::update_requirements( (string) $row['file'] );

		return array(
			'php'    => '' !== $vendor['php'] ? $vendor['php'] : $header['php'],
			'wp'     => '' !== $vendor['wp'] ? $vendor['wp'] : $header['wp'],
			'tested' => '' !== $vendor['tested'] ? $vendor['tested'] : $header['tested'],
		);
	}

	/**
	 * Reads a plugin's files for removed or deprecated code, once per version and target.
	 *
	 * @param array  $row      Component row.
	 * @param string $php      Target PHP.
	 * @param int    $deadline Time after which no new plugin is read.
	 * @return array<string, string>|null Null when there was no time.
	 */
	private function scan( array $row, string $php, int $deadline ): ?array {
		$key    = 'axle_license_tracker_upgrade_' . md5( $row['id'] . '|' . $row['version'] . '|' . $php );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		if ( time() >= $deadline ) {
			return null;
		}

		$dir   = dirname( (string) $row['file'] );
		$path  = '.' === $dir ? WP_PLUGIN_DIR . '/' . $row['file'] : WP_PLUGIN_DIR . '/' . $dir;
		$found = array();
		foreach ( $this->scanner->files( $path ) as $absolute ) {
			if ( '' === $absolute || ! is_readable( $absolute ) ) {
				continue;
			}
			$code  = (string) file_get_contents( $absolute ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- A local plugin file, tokenised and never run.
			$found = array_merge( $found, self::find_in_code( $code, $php ) );
		}
		ksort( $found );
		set_transient( $key, $found, DAY_IN_SECONDS );

		return $found;
	}

	/**
	 * The check as CSV, for a client.
	 *
	 * @param array $result Result of build().
	 * @return string
	 */
	public static function csv( array $result ): string {
		$lines = array( Export::line( array( 'plugin', 'version', 'license', 'stuck', 'requires_php', 'requires_wp', 'tested_up_to', 'verdict', 'problems', 'kept_version', 'renewal' ) ) );
		foreach ( $result['rows'] as $row ) {
			$lines[] = Export::line(
				array(
					$row['name'],
					$row['version'],
					$row['state'],
					$row['stuck'],
					$row['php'],
					$row['wp'],
					$row['tested'],
					$row['verdict'],
					implode( ' ', $row['signals'] ),
					$row['kept'],
					$row['renewal'],
				)
			);
		}

		return implode( "\r\n", $lines ) . "\r\n";
	}

	/**
	 * Words for a verdict.
	 *
	 * @param string $verdict ready, stuck or not-ready.
	 * @return string
	 */
	public static function verdict_text( string $verdict ): string {
		$texts = array(
			'ready'     => __( 'Can be updated', 'axle-license-tracker' ),
			'stuck'     => __( 'Stuck, nothing found', 'axle-license-tracker' ),
			'not-ready' => __( 'Stuck and not ready', 'axle-license-tracker' ),
		);

		return $texts[ $verdict ] ?? '';
	}
}
