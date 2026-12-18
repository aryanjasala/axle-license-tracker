<?php
/**
 * Who changed each license key, and when.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Listens to the options where vendors keep their license key and records, for
 * each change, the person, the time and the fingerprints before and after.
 * A key set by a constant has no option to listen to: a changed fingerprint
 * seen on a detection run is recorded as "detected", with no person.
 *
 * Only fingerprints are kept, never a key.
 */
class KeyHistory implements Service {

	public const META = '_axle_license_key_history';

	/**
	 * Rows.
	 *
	 * @var Tracker
	 */
	private Tracker $tracker;

	/**
	 * Per-component records.
	 *
	 * @var Licenses
	 */
	private Licenses $licenses;

	/**
	 * Sets up the service.
	 *
	 * @param Tracker  $tracker  Rows.
	 * @param Licenses $licenses Per-component records.
	 */
	public function __construct( Tracker $tracker, Licenses $licenses ) {
		$this->tracker  = $tracker;
		$this->licenses = $licenses;
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		foreach ( array_keys( self::options() ) as $option ) {
			add_action( 'add_option_' . $option, array( $this, 'added' ), 10, 2 );
			add_action( 'update_option_' . $option, array( $this, 'updated' ), 10, 3 );
			add_action( 'delete_option_' . $option, array( $this, 'deleted' ) );
			if ( is_multisite() ) {
				add_action( 'add_site_option_' . $option, array( $this, 'added_network' ), 10, 3 );
				add_action( 'update_site_option_' . $option, array( $this, 'updated_network' ), 10, 4 );
			}
		}
		add_action( 'axle_license_tracker_key_seen', array( $this, 'seen' ), 10, 3 );
		add_action( 'axle_license_tracker_edit_cards', array( $this, 'card' ) );
	}

	/**
	 * The options that hold a license key, and the component each one belongs to.
	 *
	 * @return array<string, array{component: string, decode: string}> Option name => component id and how the stored value turns into the key: plain or acf.
	 */
	public static function options(): array {
		$map = array(
			'elementor_pro_license_key' => array(
				'component' => 'plugin:elementor-pro/elementor-pro.php',
				'decode'    => 'plain',
			),
			'acf_pro_license'           => array(
				'component' => 'plugin:advanced-custom-fields-pro/acf.php',
				'decode'    => 'acf',
			),
		);

		/**
		 * Filters the options that hold a license key, so a key change is recorded.
		 *
		 * @param array<string, array<string, string>> $map Option name => component (id) and decode (plain or acf).
		 */
		$map = (array) apply_filters( 'axle_license_tracker_key_options', $map );

		$clean = array();
		foreach ( $map as $option => $entry ) {
			$entry = (array) $entry;
			if ( '' !== (string) $option && ! empty( $entry['component'] ) ) {
				$clean[ (string) $option ] = array(
					'component' => (string) $entry['component'],
					'decode'    => isset( $entry['decode'] ) && 'acf' === $entry['decode'] ? 'acf' : 'plain',
				);
			}
		}

		return $clean;
	}

	/**
	 * The fingerprint of a stored option value.
	 *
	 * @param mixed  $value  Stored value.
	 * @param string $decode plain or acf.
	 * @return string '' when there is no key.
	 */
	public static function fingerprint( $value, string $decode = 'plain' ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$value = (string) $value;
		if ( 'acf' === $decode ) {
			$decoded = base64_decode( $value, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- ACF stores the option base64-encoded.
			$value   = false !== $decoded && preg_match( '/s:3:"key";s:\d+:"([^"]*)"/', $decoded, $match ) ? $match[1] : '';
		}

		return Fingerprint::of( $value );
	}

	/**
	 * How a change reached the site.
	 *
	 * @return string user, cli, cron, request or detected.
	 */
	public static function source(): string {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return 'cli';
		}
		if ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
			return 'cron';
		}

		return get_current_user_id() > 0 ? 'user' : 'request';
	}

	/**
	 * Adds an entry to a history and keeps the newest ones.
	 *
	 * @param array[] $history Entries, oldest first.
	 * @param array   $entry   at, by, via, from, to.
	 * @return array[]
	 */
	public static function append( array $history, array $entry ): array {
		$history[] = array(
			'at'   => (int) $entry['at'],
			'by'   => (int) $entry['by'],
			'via'  => (string) $entry['via'],
			'from' => (string) $entry['from'],
			'to'   => (string) $entry['to'],
		);

		/**
		 * Filters how many key changes are kept for each license.
		 *
		 * @param int $limit Default 20, from 1 to 100.
		 */
		$limit = max( 1, min( 100, (int) apply_filters( 'axle_license_tracker_key_history_limit', 20 ) ) );

		return array_slice( $history, -$limit );
	}

	/**
	 * A stored history, cleaned.
	 *
	 * @param mixed $raw Meta value.
	 * @return array[] at, by, via, from, to; newest last.
	 */
	public static function read( $raw ): array {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $entry ) {
			if ( is_array( $entry ) && ! empty( $entry['at'] ) ) {
				$out[] = array(
					'at'   => (int) $entry['at'],
					'by'   => (int) ( $entry['by'] ?? 0 ),
					'via'  => (string) ( $entry['via'] ?? 'request' ),
					'from' => (string) ( $entry['from'] ?? '' ),
					'to'   => (string) ( $entry['to'] ?? '' ),
				);
			}
		}

		return $out;
	}

	/**
	 * The history of a component, oldest first.
	 *
	 * @param string $id Component id.
	 * @return array[]
	 */
	public function history( string $id ): array {
		return self::read( $this->licenses->meta( $id, self::META, array() ) );
	}

	/**
	 * Records one change.
	 *
	 * @param string $id   Component id.
	 * @param string $from Fingerprint before, '' for none.
	 * @param string $to   Fingerprint after, '' for removed.
	 * @param string $via  How it was changed.
	 * @param int    $by   Person, 0 when unknown.
	 * @return bool Whether an entry was added.
	 */
	public function record( string $id, string $from, string $to, string $via, int $by ): bool {
		if ( $from === $to ) {
			return false;
		}
		$entry   = array(
			'at'   => time(),
			'by'   => $by,
			'via'  => $via,
			'from' => $from,
			'to'   => $to,
		);
		$history = self::append( $this->history( $id ), $entry );
		$this->licenses->set_meta( $id, self::META, $history );
		$this->licenses->set_meta( $id, '_axle_license_key_fp', '' !== $to ? $to : null );
		$this->tracker->flush();

		/**
		 * Fires when a license key changes, was set or was removed. Only fingerprints are passed, never a key.
		 *
		 * @param string $id    Component id.
		 * @param array  $entry at, by (user id, 0 when unknown), via (user, cli, cron, request or detected), from and to (fingerprints).
		 */
		do_action( 'axle_license_tracker_key_changed', $id, $entry );

		return true;
	}

	/**
	 * A key option was added.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  Value.
	 */
	public function added( $option, $value ): void {
		$this->change( (string) $option, '', $value );
	}

	/**
	 * A key option was updated.
	 *
	 * @param mixed  $old    Old value.
	 * @param mixed  $value  New value.
	 * @param string $option Option name.
	 */
	public function updated( $old, $value, $option ): void {
		$this->change( (string) $option, $old, $value );
	}

	/**
	 * A key option was deleted.
	 *
	 * @param string $option Option name.
	 */
	public function deleted( $option ): void {
		$this->change( (string) $option, null, '' );
	}

	/**
	 * A network option was added.
	 *
	 * @param string $option  Option name.
	 * @param mixed  $value   Value.
	 * @param int    $network Network id.
	 */
	public function added_network( $option, $value, $network = 0 ): void {
		unset( $network );
		$this->change( (string) $option, '', $value );
	}

	/**
	 * A network option was updated.
	 *
	 * @param string $option  Option name.
	 * @param mixed  $value   New value.
	 * @param mixed  $old     Old value.
	 * @param int    $network Network id.
	 */
	public function updated_network( $option, $value, $old, $network = 0 ): void {
		unset( $network );
		$this->change( (string) $option, $old, $value );
	}

	/**
	 * Records a change of a key option. A null old value means the current record is the "before".
	 *
	 * @param string $option Option name.
	 * @param mixed  $old    Value before; null reads it from the record.
	 * @param mixed  $value  Value after.
	 */
	private function change( string $option, $old, $value ): void {
		$map = self::options();
		if ( ! isset( $map[ $option ] ) ) {
			return;
		}
		$decode = $map[ $option ]['decode'];
		$id     = $map[ $option ]['component'];
		$to     = self::fingerprint( $value, $decode );
		$from   = null === $old ? (string) $this->licenses->meta( $id, '_axle_license_key_fp', '' ) : self::fingerprint( $old, $decode );

		$this->record( $id, $from, $to, self::source(), get_current_user_id() );
	}

	/**
	 * A detection run saw a different fingerprint than the one on record: a key set by a constant or any other route.
	 *
	 * @param string $id   Component id.
	 * @param string $from Fingerprint on record, '' for none.
	 * @param string $to   Fingerprint now.
	 */
	public function seen( $id, $from, $to ): void {
		if ( '' === (string) $from ) {
			// The first read is not a change.
			return;
		}
		$this->record( (string) $id, (string) $from, (string) $to, 'detected', 0 );
	}

	/**
	 * Keys used on one site only, among sites that otherwise share a key for the same product.
	 *
	 * @param array[] $rows Combined hub rows: name, site, site_label, fingerprint.
	 * @return array<int, array{name: string, site: string, site_label: string, fingerprint: string, usual: string, sites: int}>
	 */
	public static function odd_keys( array $rows ): array {
		$by_name = array();
		foreach ( $rows as $row ) {
			if ( '' === (string) $row['fingerprint'] ) {
				continue;
			}
			$by_name[ (string) $row['name'] ][ (string) $row['fingerprint'] ][ (string) $row['site'] ] = (string) $row['site_label'];
		}

		/**
		 * Filters how many sites must share one key for the product before a different key counts as odd.
		 *
		 * @param int $sites Default 2, at least 2.
		 */
		$usual_at = max( 2, (int) apply_filters( 'axle_license_tracker_odd_key_sites', 2 ) );

		$odd = array();
		foreach ( $by_name as $name => $keys ) {
			if ( count( $keys ) < 2 ) {
				continue;
			}
			uasort(
				$keys,
				static function ( array $a, array $b ): int {
					return count( $b ) <=> count( $a );
				}
			);
			$usual = (string) array_key_first( $keys );
			if ( count( $keys[ $usual ] ) < $usual_at ) {
				continue;
			}
			foreach ( $keys as $fingerprint => $sites ) {
				if ( (string) $fingerprint === $usual || count( $sites ) >= $usual_at ) {
					continue;
				}
				foreach ( $sites as $site => $label ) {
					$odd[] = array(
						'name'        => (string) $name,
						'site'        => (string) $site,
						'site_label'  => $label,
						'fingerprint' => (string) $fingerprint,
						'usual'       => $usual,
						'sites'       => count( $keys[ $usual ] ),
					);
				}
			}
		}

		return $odd;
	}

	/**
	 * The "Key history" card of the edit screen.
	 *
	 * @param mixed $row Row.
	 */
	public function card( $row ): void {
		if ( ! is_array( $row ) || ! $row['tracked'] ) {
			return;
		}
		$history = array_reverse( $this->history( (string) $row['id'] ) );
		if ( ! $history && '' === (string) $row['fingerprint'] ) {
			return;
		}

		echo '<section class="axle-card axle-license-keys" aria-labelledby="axle-license-keys"><h2 class="axle-card__title" id="axle-license-keys">' . esc_html__( 'Whose key is this?', 'axle-license-tracker' ) . '</h2>';
		if ( '' !== (string) $row['account_email'] || '' !== (string) $row['account_url'] ) {
			echo '<p>' . esc_html(
				'' !== (string) $row['account_email']
					/* translators: %s: email address of the vendor account. */
					? sprintf( __( 'Vendor account: %s.', 'axle-license-tracker' ), $row['account_email'] )
					: __( 'A vendor account link is saved with the details.', 'axle-license-tracker' )
			) . '</p>';
		} else {
			echo '<p class="description">' . esc_html__( 'Add the vendor account email under More details, so everyone knows whose key this is.', 'axle-license-tracker' ) . '</p>';
		}
		if ( ! $history ) {
			echo '<p>' . esc_html__( 'No key change seen yet. A change made from now on is recorded here, with who made it.', 'axle-license-tracker' ) . '</p></section>';
			return;
		}

		echo '<table class="widefat striped axle-license-key-history"><caption class="screen-reader-text">' . esc_html__( 'Key changes, newest first', 'axle-license-tracker' ) . '</caption><thead><tr><th scope="col">' . esc_html__( 'When', 'axle-license-tracker' ) . '</th><th scope="col">' . esc_html__( 'Who', 'axle-license-tracker' ) . '</th><th scope="col">' . esc_html__( 'Change', 'axle-license-tracker' ) . '</th></tr></thead><tbody>';
		foreach ( $history as $entry ) {
			echo '<tr><td>' . esc_html( Format::day( $entry['at'] ) ) . '</td><td>' . esc_html( self::who( $entry ) ) . '</td><td>' . esc_html( self::change_text( $entry ) ) . '</td></tr>';
		}
		echo '</tbody></table></section>';
	}

	/**
	 * Who made a change, in words.
	 *
	 * @param array $entry Entry.
	 * @return string
	 */
	public static function who( array $entry ): string {
		$user = $entry['by'] > 0 ? get_userdata( (int) $entry['by'] ) : false;
		if ( $user ) {
			return (string) $user->display_name;
		}
		if ( 'detected' === $entry['via'] ) {
			return __( 'Not known: found on a check', 'axle-license-tracker' );
		}
		if ( 'cli' === $entry['via'] ) {
			return __( 'WP-CLI', 'axle-license-tracker' );
		}
		if ( 'cron' === $entry['via'] ) {
			return __( 'A scheduled task', 'axle-license-tracker' );
		}

		return $entry['by'] > 0 ? __( 'A removed user', 'axle-license-tracker' ) : __( 'Not known', 'axle-license-tracker' );
	}

	/**
	 * What a change did, in words.
	 *
	 * @param array $entry Entry.
	 * @return string
	 */
	public static function change_text( array $entry ): string {
		if ( '' === $entry['from'] ) {
			/* translators: %s: key fingerprint. */
			return sprintf( __( 'Key set: %s', 'axle-license-tracker' ), $entry['to'] );
		}
		if ( '' === $entry['to'] ) {
			return __( 'Key removed', 'axle-license-tracker' );
		}

		/* translators: 1: key fingerprint before, 2: key fingerprint after. */
		return sprintf( __( 'Key changed: %1$s to %2$s', 'axle-license-tracker' ), $entry['from'], $entry['to'] );
	}
}
