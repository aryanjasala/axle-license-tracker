<?php
/**
 * Spotting a copy of the site before a vendor counts it as another seat.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Records the address a license key was first seen on. When the same key shows
 * up on another address, or the site says it is a staging copy, the license
 * screens say "Copy of example.com" and give each vendor's own fix.
 *
 * Nothing here reads, changes or sends a key, and nothing calls a vendor.
 */
class Copies implements Service {

	public const META    = '_axle_license_home';
	public const ACCEPT  = 'axle_license_tracker_accept_home';
	public const DISMISS = 'axle_license_tracker_dismiss_copy';
	public const OPTION  = 'axle_license_tracker_home';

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
		// Priority 1: before a vendor's own admin_init check can use the key.
		add_action( 'admin_init', array( $this, 'watch' ), 1 );
		add_action( 'axle_license_tracker_detected', array( $this, 'detected' ) );
		add_action( 'admin_post_' . self::ACCEPT, array( $this, 'handle_accept' ) );
		add_action( 'admin_post_' . self::DISMISS, array( $this, 'handle_dismiss' ) );
		add_action( 'admin_notices', array( $this, 'notices' ) );
		add_action( 'axle_license_tracker_edit_cards', array( $this, 'card' ) );
	}

	/**
	 * The address of this site: host and path, lower case, without "www." or a trailing slash.
	 *
	 * The default is the stored home address, not home_url(): a multilingual or
	 * domain-mapping plugin changes home_url() with the language of the request,
	 * and every license would look like a copy.
	 *
	 * @param string|null $url Address; the site's own address when null.
	 * @return string
	 */
	public static function host( ?string $url = null ): string {
		if ( null === $url ) {
			/**
			 * Filters the address that stands for this site when a copy is looked for.
			 *
			 * @param string $address The home address from Settings > General (or WP_HOME), as a full URL.
			 */
			$url = (string) apply_filters( 'axle_license_tracker_site_address', (string) get_option( 'home', '' ) );
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}
		$host = strtolower( (string) $parts['host'] );
		if ( 0 === strpos( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}
		$path = isset( $parts['path'] ) ? rtrim( strtolower( (string) $parts['path'] ), '/' ) : '';

		return $host . $path;
	}

	/**
	 * The environment of this site: production, staging, development or local.
	 * It is the family answer, so Axle Staging Guard's verdict counts when it is active.
	 *
	 * @return string
	 */
	public static function environment(): string {
		$type = Admin\AxleUi::environment_type();

		/**
		 * Filters what this site says it is, for finding a copy.
		 *
		 * @param string $type production, staging, development or local. Default the answer of the Axle family.
		 */
		$type = (string) apply_filters( 'axle_license_tracker_environment', $type );

		return in_array( $type, array( 'production', 'staging', 'development', 'local' ), true ) ? $type : 'production';
	}

	/**
	 * Whether a row's key is on a copy.
	 *
	 * @param array  $row     Row: fingerprint, adapter, vendor, name.
	 * @param array  $home    Record: fp, host, at. Empty when none is stored.
	 * @param string $current Address of this site now.
	 * @param string $env     Environment of this site.
	 * @return array{kind: string, origin: string, steps: string[]}|null Null when this is not a copy.
	 */
	public static function detect( array $row, array $home, string $current, string $env ): ?array {
		if ( '' === (string) $row['fingerprint'] || '' === $current ) {
			return null;
		}

		$kind   = '';
		$origin = '';
		if ( ! empty( $home['host'] ) && (string) ( $home['fp'] ?? '' ) === (string) $row['fingerprint'] && (string) $home['host'] !== $current ) {
			$kind   = 'moved';
			$origin = (string) $home['host'];
		} elseif ( in_array( $env, array( 'staging', 'development', 'local' ), true ) ) {
			$kind = 'environment';
		}

		if ( '' === $kind ) {
			return null;
		}

		return array(
			'kind'   => $kind,
			'origin' => $origin,
			'steps'  => self::steps( $row ),
		);
	}

	/**
	 * Each vendor's own fix for a copy, in plain steps.
	 *
	 * @param array $row Row.
	 * @return string[]
	 */
	public static function steps( array $row ): array {
		$name  = strtolower( (string) $row['vendor'] . ' ' . (string) $row['name'] );
		$steps = array();

		if ( false !== strpos( $name, 'elementor' ) ) {
			$steps = array(
				__( 'Give the copy a development address, such as a staging or dev subdomain, which Elementor does not count as a site.', 'axle-license-tracker' ),
				__( 'If this copy already took the license, open Elementor > License, disconnect it here, and connect it again on the live site.', 'axle-license-tracker' ),
			);
		} elseif ( false !== strpos( $name, 'rocket' ) ) {
			$steps = array(
				__( 'Keep WP_ROCKET_EMAIL and WP_ROCKET_KEY out of this copy\'s wp-config.php, and do not save the WP Rocket license screen here.', 'axle-license-tracker' ),
				__( 'If WP Rocket already took this address, remove it from the websites list of your WP Rocket account.', 'axle-license-tracker' ),
			);
		} elseif ( false !== strpos( $name, 'advanced custom fields' ) || false !== strpos( $name, 'acf' ) ) {
			$steps = array(
				__( 'Define ACF_PRO_LICENSE only in the live site\'s wp-config.php, and leave the license empty on this copy.', 'axle-license-tracker' ),
				__( 'If ACF says the site address does not match, activate the license again on the live site.', 'axle-license-tracker' ),
			);
		} elseif ( false !== strpos( $name, 'gravity' ) ) {
			$steps = array(
				__( 'Set GF_LICENSE_KEY only in the live site\'s wp-config.php, and remove the key on this copy.', 'axle-license-tracker' ),
				__( 'If this copy already registered, release the site from your Gravity Forms account.', 'axle-license-tracker' ),
			);
		} else {
			$steps = array(
				__( 'Remove the license key from this copy, or do not activate it here.', 'axle-license-tracker' ),
				__( 'Look in the vendor\'s account for a list of sites that use the license, and remove this address.', 'axle-license-tracker' ),
			);
		}

		/**
		 * Filters the steps shown for a copy of the site.
		 *
		 * @param string[] $steps Plain sentences.
		 * @param array    $row   Component row.
		 */
		$steps = (array) apply_filters( 'axle_license_tracker_copy_steps', $steps, $row );

		return array_values(
			array_filter(
				array_map( 'strval', $steps ),
				static function ( string $step ): bool {
					return '' !== $step;
				}
			)
		);
	}

	/**
	 * Whether a row is on a copy, for a build of rows.
	 *
	 * @param array $row  Row without the copy field.
	 * @param array $home Stored record.
	 * @return array|null
	 */
	public static function for_row( array $row, array $home ): ?array {
		$copy = self::detect( $row, $home, self::host(), self::environment() );

		/**
		 * Filters whether a license is on a copy of the site.
		 *
		 * @param array|null $copy kind (moved or environment), origin and steps, or null for not a copy.
		 * @param array      $row  Component row.
		 */
		$copy = apply_filters( 'axle_license_tracker_copy', $copy, $row );

		return is_array( $copy ) && isset( $copy['kind'] ) ? array(
			'kind'   => (string) $copy['kind'],
			'origin' => (string) ( $copy['origin'] ?? '' ),
			'steps'  => isset( $copy['steps'] ) ? array_map( 'strval', (array) $copy['steps'] ) : array(),
		) : null;
	}

	/**
	 * The stored record of a component.
	 *
	 * @param Licenses $licenses Records.
	 * @param string   $id       Component id.
	 * @return array{fp: string, host: string, at: int}|array{}
	 */
	public static function stored( Licenses $licenses, string $id ): array {
		$home = $licenses->meta( $id, self::META, array() );

		return is_array( $home ) && isset( $home['fp'], $home['host'] ) ? array(
			'fp'   => (string) $home['fp'],
			'host' => (string) $home['host'],
			'at'   => (int) ( $home['at'] ?? 0 ),
		) : array();
	}

	/**
	 * Early check, before any vendor's own admin check can use the key.
	 * It only notices: the screens do the rest.
	 */
	public function watch(): void {
		$current = self::host();
		$known   = (string) get_option( self::OPTION, '' );
		if ( '' === $current ) {
			return;
		}
		if ( '' === $known ) {
			update_option( self::OPTION, $current, false );
			return;
		}
		if ( $known === $current ) {
			return;
		}

		/**
		 * Fires in wp-admin the first time this site runs on another address than the one it was recorded on.
		 *
		 * @param string $current Address now.
		 * @param string $known   Address recorded before.
		 */
		do_action( 'axle_license_tracker_copy_detected', $current, $known );
	}

	/**
	 * After a detection run: remember where each key was first seen.
	 *
	 * @param mixed $rows Rows.
	 */
	public function detected( $rows ): void {
		$current = self::host();
		if ( '' === $current ) {
			return;
		}
		if ( '' === (string) get_option( self::OPTION, '' ) ) {
			update_option( self::OPTION, $current, false );
		}
		foreach ( (array) $rows as $id => $row ) {
			if ( ! is_array( $row ) || ! $row['tracked'] || '' === (string) $row['fingerprint'] ) {
				continue;
			}
			$home = self::stored( $this->licenses, (string) $id );
			if ( $home && $home['fp'] === $row['fingerprint'] ) {
				continue;
			}
			// A key seen for the first time, or a new key: this address is where it started.
			$this->licenses->set_meta(
				(string) $id,
				self::META,
				array(
					'fp'   => (string) $row['fingerprint'],
					'host' => $current,
					'at'   => time(),
				)
			);
		}
	}

	/**
	 * Rows on a copy that are not ignored.
	 *
	 * @return array[]
	 */
	public function rows(): array {
		return array_values(
			array_filter(
				$this->tracker->tracked(),
				static function ( array $row ): bool {
					return ! $row['ignored'] && ! empty( $row['copy'] );
				}
			)
		);
	}

	/**
	 * Says this address is where the site lives now: every key's record moves here.
	 *
	 * @param int $user_id Who.
	 * @return int How many keys moved.
	 */
	public function accept( int $user_id ): int {
		$current = self::host();
		$moved   = 0;
		foreach ( array_keys( $this->licenses->all() ) as $id ) {
			$home = self::stored( $this->licenses, (string) $id );
			if ( $home && $home['host'] !== $current ) {
				$home['host'] = $current;
				$home['at']   = time();
				$this->licenses->set_meta( (string) $id, self::META, $home );
				++$moved;
			}
		}
		update_option( self::OPTION, $current, false );
		$this->tracker->flush();

		/**
		 * Fires when a person says this address is the site's real home.
		 *
		 * @param string $current Address.
		 * @param int    $moved   How many key records moved here.
		 * @param int    $user_id Who.
		 */
		do_action( 'axle_license_tracker_home_accepted', $current, $moved, $user_id );

		return $moved;
	}

	/**
	 * The URL of "This is the real address".
	 *
	 * @return string Not escaped.
	 */
	public static function accept_url(): string {
		return wp_nonce_url( add_query_arg( 'action', self::ACCEPT, admin_url( 'admin-post.php' ) ), self::ACCEPT );
	}

	/**
	 * Handles "This is the real address".
	 */
	public function handle_accept(): void {
		check_admin_referer( self::ACCEPT );
		Admin\Parts::require_capability();
		$moved = $this->accept( get_current_user_id() );
		Admin\Parts::redirect(
			array(),
			'success',
			/* translators: %s: site address. */
			sprintf( __( '%s is now recorded as the real address of this site. Licenses are no longer flagged as a copy.', 'axle-license-tracker' ), self::host() ) . ( $moved ? '' : ' ' . __( 'No key was recorded on another address.', 'axle-license-tracker' ) )
		);
	}

	/**
	 * Dismisses the copy notice for this address, for the current person.
	 */
	public function handle_dismiss(): void {
		check_admin_referer( self::DISMISS );
		Admin\Parts::require_capability();
		update_user_meta( get_current_user_id(), 'axle_license_tracker_copy_dismissed', self::host() );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : Admin\Page::url() );
		exit;
	}

	/**
	 * The copy notice: only on Plugins > Licenses, dismissible.
	 */
	public function notices(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'plugins_page_' . Admin\Page::SLUG !== $screen->id || ! Capability::can_manage() || '' !== Request::text( 'edit' ) ) {
			return;
		}
		$rows = $this->rows();
		if ( ! $rows || get_user_meta( get_current_user_id(), 'axle_license_tracker_copy_dismissed', true ) === self::host() ) {
			return;
		}

		$dismiss = wp_nonce_url( add_query_arg( 'action', self::DISMISS, admin_url( 'admin-post.php' ) ), self::DISMISS );
		$names   = implode( ', ', array_map( 'strval', wp_list_pluck( $rows, 'name' ) ) );
		$moved   = array_filter(
			$rows,
			static function ( array $row ): bool {
				return 'moved' === $row['copy']['kind'];
			}
		);
		$origin  = $moved ? (string) reset( $moved )['copy']['origin'] : '';

		printf(
			'<div class="notice notice-warning is-dismissible axle-license-copy-notice" data-axle-license-dismiss="%1$s"><p><strong>%2$s</strong></p><p>%3$s</p><p>%4$s <a class="hide-if-js" href="%1$s">%5$s</a></p></div>',
			esc_url( $dismiss ),
			esc_html(
				'' !== $origin
					/* translators: %s: site address the keys were first seen on. */
					? sprintf( __( 'This site looks like a copy of %s.', 'axle-license-tracker' ), $origin )
					: __( 'This site says it is a staging or development copy.', 'axle-license-tracker' )
			),
			esc_html(
				/* translators: %s: plugin and theme names. */
				sprintf( __( 'A vendor may count it as one more site for: %s. Each product below has its own fix on its Edit details screen.', 'axle-license-tracker' ), $names )
			),
			sprintf(
				'<a class="button button-small" href="%1$s">%2$s</a>',
				esc_url( self::accept_url() ),
				esc_html__( 'This is the real address', 'axle-license-tracker' )
			),
			esc_html__( 'Dismiss', 'axle-license-tracker' )
		);
	}

	/**
	 * The "Copy of this site" card on the edit screen.
	 *
	 * @param mixed $row Row.
	 */
	public function card( $row ): void {
		if ( ! is_array( $row ) || empty( $row['copy'] ) ) {
			return;
		}
		$copy = $row['copy'];
		echo '<section class="axle-card axle-license-copy" aria-labelledby="axle-license-copy"><h2 class="axle-card__title" id="axle-license-copy">' . esc_html__( 'A copy of the site', 'axle-license-tracker' ) . '</h2>';
		echo '<p>' . esc_html(
			'' !== $copy['origin']
				/* translators: 1: plugin or theme name, 2: site address the key was first seen on, 3: address of this site. */
				? sprintf( __( 'The key of %1$s was first seen on %2$s. This site runs on %3$s.', 'axle-license-tracker' ), $row['name'], $copy['origin'], self::host() )
				/* translators: %s: plugin or theme name. */
				: sprintf( __( 'This site says it is a staging or development copy, and %s has a license key.', 'axle-license-tracker' ), $row['name'] )
		) . '</p>';
		if ( $copy['steps'] ) {
			echo '<ul class="ul-disc">';
			foreach ( $copy['steps'] as $step ) {
				echo '<li>' . esc_html( $step ) . '</li>';
			}
			echo '</ul>';
		}
		if ( class_exists( '\\AryanX\\Axle\\StagingGuard\\Plugin', false ) ) {
			printf(
				'<p><a href="%1$s">%2$s</a></p>',
				esc_url( admin_url( 'tools.php?page=axle-staging-guard' ) ),
				esc_html__( 'Open Axle Staging Guard to hold this copy\'s outgoing license checks, with Undo.', 'axle-license-tracker' )
			);
		}
		printf( '<p><a class="button" href="%1$s">%2$s</a></p>', esc_url( self::accept_url() ), esc_html__( 'This is the real address', 'axle-license-tracker' ) );
		echo '</section>';
	}
}
