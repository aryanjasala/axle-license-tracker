<?php
/**
 * "Mark as renewed", and noticing when the site did not pick the renewal up.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker;

defined( 'ABSPATH' ) || exit;

/**
 * A person says a license was renewed. For a renewal date entered by hand,
 * the date moves on by one cycle. For every license, the renewal is kept as a
 * record, so that when the site still says expired or blocked some days later
 * the screen can say so, why, and which vendor screen checks it again.
 *
 * Nothing here asks a vendor anything. "Why" comes from what the site already
 * holds: when the vendor last stored the license status, and when WordPress
 * last checked for updates, compared with the moment of the renewal.
 */
class MarkRenewed implements Service {

	public const META = '_axle_license_marked_renewed';

	public const MARK    = 'axle_license_tracker_mark_renewed';
	public const UNDO    = 'axle_license_tracker_undo_renewed';
	public const DISMISS = 'axle_license_tracker_dismiss_unnoticed';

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
		add_action( 'axle_license_tracker_detected', array( $this, 'detected' ) );
		add_action( 'admin_post_' . self::MARK, array( $this, 'handle_mark' ) );
		add_action( 'admin_post_' . self::UNDO, array( $this, 'handle_undo' ) );
		add_action( 'admin_post_' . self::DISMISS, array( $this, 'handle_dismiss' ) );
		add_action( 'admin_notices', array( $this, 'notices' ) );
	}

	/**
	 * Days the site gets to notice a renewal before the screen and an email say it did not.
	 *
	 * @return int
	 */
	public static function grace_days(): int {
		/**
		 * Filters how many days after "Mark as renewed" the site may still say
		 * expired or blocked before it counts as not noticed.
		 *
		 * @param int $days Default 2, from 0 to 30. Vendors keep a license status for up to a day.
		 */
		return max( 0, min( 30, (int) apply_filters( 'axle_license_tracker_unnoticed_days', 2 ) ) );
	}

	/**
	 * A stored record, cleaned.
	 *
	 * @param mixed $raw Meta value.
	 * @return array{at: int, by: int, from: string, to: string, state: string, noticed: int, dismissed: bool}|null
	 */
	public static function read( $raw ): ?array {
		if ( ! is_array( $raw ) || empty( $raw['at'] ) ) {
			return null;
		}

		return array(
			'at'        => (int) $raw['at'],
			'by'        => (int) ( $raw['by'] ?? 0 ),
			'from'      => (string) ( $raw['from'] ?? '' ),
			'to'        => (string) ( $raw['to'] ?? '' ),
			'state'     => (string) ( $raw['state'] ?? '' ),
			'noticed'   => (int) ( $raw['noticed'] ?? 0 ),
			'dismissed' => ! empty( $raw['dismissed'] ),
		);
	}

	/**
	 * Whether the site still has the license as lapsed: expired, invalid or an update blocked.
	 *
	 * @param array $row Row.
	 * @return bool
	 */
	public static function lapsed( array $row ): bool {
		return in_array( $row['state'], array( 'expired', 'invalid' ), true ) || 'blocked' === $row['risk'];
	}

	/**
	 * Whether a renewal is still being watched: marked, not dismissed, and not noticed yet.
	 *
	 * @param array|null $record Record.
	 * @return bool
	 */
	public static function open( ?array $record ): bool {
		return null !== $record && ! $record['noticed'] && ! $record['dismissed'];
	}

	/**
	 * The date a renewal by hand moves to: the next cycle after the current
	 * renewal date, and not before today. Counted from the date as entered, so
	 * a monthly date on the 31st stays on the last day of shorter months.
	 *
	 * @param array  $row   Row.
	 * @param string $today Y-m-d.
	 * @return string Y-m-d, or '' when the date does not move (detected, one-off, lifetime or none).
	 */
	public static function next_date( array $row, string $today ): string {
		$anchor = (string) $row['renewal_set'];
		if ( 'manual' !== ( $row['sources']['renewal'] ?? '' ) || ! in_array( $row['cycle'], array( 'yearly', 'monthly', '' ), true ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $anchor, $m ) ) {
			return '';
		}

		$step    = 'monthly' === $row['cycle'] ? 1 : 12;
		$current = '' !== (string) $row['renewal'] ? (string) $row['renewal'] : $anchor;
		$moved   = 0;
		do {
			$moved += $step;
			$next   = Forecast::add_months( (int) $m[1], (int) $m[2], (int) $m[3], $moved );
		} while ( ( $next <= $current || $next < $today ) && $moved < 1200 );

		return $next;
	}

	/**
	 * Whether a row can be marked as renewed now.
	 *
	 * Offered for a recurring license with a renewal date by hand that is
	 * within the reminder window or has passed, and for one the site sees as
	 * expired, invalid or blocked. Not while an earlier mark is still waiting.
	 *
	 * @param array $row    Row.
	 * @param int   $window Days before a renewal that count as soon, for the row's cycle.
	 * @return bool
	 */
	public static function can_mark( array $row, int $window ): bool {
		if ( ! $row['tracked'] || $row['ignored'] || in_array( $row['cycle'], array( 'lifetime', 'one-off' ), true ) || self::open( $row['marked'] ?? null ) ) {
			return false;
		}
		$soon = 'manual' === ( $row['sources']['renewal'] ?? '' ) && null !== $row['days_left'] && $row['days_left'] <= max( 0, $window );

		return $soon || self::lapsed( $row );
	}

	/**
	 * Whether the site has not noticed a renewal: marked more than the grace
	 * days ago and still expired, invalid or blocked.
	 *
	 * @param array      $row    Row, without the unnoticed fields.
	 * @param array|null $record Record.
	 * @param int        $now    Now.
	 * @return string '' when it noticed or it is too soon to say, license when the license still looks lapsed, updates when only the update is still blocked.
	 */
	public static function unnoticed( array $row, ?array $record, int $now ): string {
		if ( ! self::open( $record ) || ! self::lapsed( $row ) || $now - (int) $record['at'] < self::grace_days() * DAY_IN_SECONDS ) {
			return '';
		}

		return in_array( $row['state'], array( 'expired', 'invalid' ), true ) ? 'license' : 'updates';
	}

	/**
	 * Why the site did not notice, and what to do, in plain words.
	 *
	 * @param array  $row             Row.
	 * @param array  $record          Record.
	 * @param string $reason          license or updates.
	 * @param int    $updates_checked When WordPress last checked for updates of this kind, 0 for never.
	 * @return array{why: string, fix: string}
	 */
	public static function explain( array $row, array $record, string $reason, int $updates_checked ): array {
		$vendor = '' !== $row['vendor'] ? $row['vendor'] : __( 'The vendor', 'axle-license-tracker' );
		$fix    = self::vendor_fix( $row );

		if ( 'updates' === $reason ) {
			if ( $updates_checked < $record['at'] ) {
				$help = array(
					/* translators: %s: date. */
					'why' => $updates_checked ? sprintf( __( 'WordPress last checked for updates on %s, before the renewal.', 'axle-license-tracker' ), Format::day( $updates_checked ) ) : __( 'WordPress has not checked for updates since the renewal.', 'axle-license-tracker' ),
					'fix' => __( 'Use Check again on the Licenses screen to have WordPress ask now.', 'axle-license-tracker' ),
				);
			} else {
				$help = array(
					/* translators: %s: plugin or theme name. */
					'why' => sprintf( __( 'WordPress checked for updates after the renewal, and the vendor still offers %s without a download.', 'axle-license-tracker' ), $row['name'] ),
					'fix' => $fix,
				);
			}
		} elseif ( 'vendor' === $row['as_of_source'] && (int) $row['as_of'] < $record['at'] ) {
			$help = array(
				/* translators: 1: vendor name, 2: date. */
				'why' => sprintf( __( '%1$s stored the license status on %2$s, before the renewal, and has not checked it since.', 'axle-license-tracker' ), $vendor, Format::day( (int) $row['as_of'] ) ),
				'fix' => $fix,
			);
		} elseif ( 'vendor' === $row['as_of_source'] ) {
			$key  = '' !== $row['fingerprint'] ? substr( (string) $row['fingerprint'], -4 ) : '';
			$help = array(
				'why' => '' !== $key
					/* translators: 1: vendor name, 2: license state, 3: last four characters of the key. */
					? sprintf( __( '%1$s checked the license after the renewal and still says %2$s. The renewal may be on another key or account: the key on this site ends in %3$s.', 'axle-license-tracker' ), $vendor, Messages::get( 'state_' . $row['state'] ), $key )
					/* translators: 1: vendor name, 2: license state. */
					: sprintf( __( '%1$s checked the license after the renewal and still says %2$s. The renewal may be on another key or account.', 'axle-license-tracker' ), $vendor, Messages::get( 'state_' . $row['state'] ) ),
				'fix' => __( 'Check that the key on this site is the one you renewed, in your account on the vendor\'s site.', 'axle-license-tracker' ),
			);
		} else {
			$help = array(
				/* translators: %s: vendor name. */
				'why' => sprintf( __( '%s does not store when it last checked the license, so the status on this site may be from before the renewal.', 'axle-license-tracker' ), $vendor ),
				'fix' => $fix,
			);
		}

		/**
		 * Filters why a site did not notice a renewal and what to do about it.
		 *
		 * @param array  $help   why and fix, plain text.
		 * @param array  $row    Component row.
		 * @param string $reason license (it still looks expired or invalid) or updates (an update is still blocked).
		 */
		$filtered = (array) apply_filters( 'axle_license_tracker_unnoticed_help', $help, $row, $reason );

		return array(
			'why' => isset( $filtered['why'] ) && is_scalar( $filtered['why'] ) ? (string) $filtered['why'] : $help['why'],
			'fix' => isset( $filtered['fix'] ) && is_scalar( $filtered['fix'] ) ? (string) $filtered['fix'] : $help['fix'],
		);
	}

	/**
	 * How to have the vendor's own code read the license again.
	 *
	 * @param array $row Row.
	 * @return string
	 */
	private static function vendor_fix( array $row ): string {
		switch ( $row['adapter'] ) {
			case 'elementor-pro':
				return __( 'Open Elementor > License and reconnect or refresh the license there. Elementor otherwise keeps the status it read for up to 12 hours.', 'axle-license-tracker' );
			case 'gravityforms':
				return __( 'Open Forms > Settings and save the license key again, so Gravity Forms checks it now instead of at its next check.', 'axle-license-tracker' );
			case 'acf-pro':
				return __( 'Open ACF > Updates and check the license again, so ACF stores the new status.', 'axle-license-tracker' );
			case 'freemius':
				return __( 'Open the plugin\'s Account screen and sync the license, so Freemius stores the new status.', 'axle-license-tracker' );
			case 'woocommerce':
				return __( 'Open WooCommerce > Extensions > My subscriptions and refresh it, so WooCommerce reads the renewed subscription.', 'axle-license-tracker' );
			case 'yoast':
				return __( 'Open the Plugins screen, which makes Yoast SEO ask MyYoast again, so it stores the new date.', 'axle-license-tracker' );
			case 'wpforms':
				return __( 'Open WPForms > Settings and refresh the license key there, so WPForms stores the new status.', 'axle-license-tracker' );
			case 'wp-rocket':
				return __( 'Open Settings > WP Rocket and refresh the account there, so WP Rocket stores the new date.', 'axle-license-tracker' );
			case 'brainstorm':
				return __( 'Open the Brainstorm Force license screen and activate the key again, so it stores the new status.', 'axle-license-tracker' );
			case 'edd-sl':
				return __( 'Open the plugin\'s license screen and activate the key again, so its updater stores the new status.', 'axle-license-tracker' );
			default:
				return __( 'Open the vendor\'s license screen and check that the key on this site is the one you renewed.', 'axle-license-tracker' );
		}
	}

	/**
	 * Marks a license as renewed: moves a renewal date by hand on by one cycle and keeps a record.
	 *
	 * @param array $row     Row.
	 * @param int   $user_id Who.
	 * @return array|null The record, or null when the row cannot be marked.
	 */
	public function mark( array $row, int $user_id ): ?array {
		if ( ! self::can_mark( $row, $this->tracker->window( (string) $row['cycle'] ) ) ) {
			return null;
		}

		$id     = (string) $row['id'];
		$to     = self::next_date( $row, Forecast::today() );
		$record = array(
			'at'        => time(),
			'by'        => $user_id,
			'from'      => '' !== $to ? (string) $row['renewal_set'] : '',
			'to'        => $to,
			'state'     => (string) $row['state'],
			'noticed'   => 0,
			'dismissed' => false,
		);
		if ( '' !== $to ) {
			$this->licenses->set_meta( $id, '_axle_license_renewal', $to );
		}
		$this->licenses->set_meta( $id, self::META, $record );
		$this->tracker->flush();

		/**
		 * Fires when a license was marked as renewed.
		 *
		 * @param array $row     Component row before the change.
		 * @param array $record  at, by, from and to (the renewal date by hand before and after, '' when it did not move), state.
		 * @param int   $user_id Who.
		 */
		do_action( 'axle_license_tracker_marked_renewed', $row, $record, $user_id );

		return $record;
	}

	/**
	 * Takes a "Mark as renewed" back: the renewal date returns, unless it was changed since.
	 *
	 * @param string $id Component id.
	 * @param int    $at When it was marked, so an old Undo link cannot undo a later mark.
	 * @return bool Whether it was undone.
	 */
	public function undo( string $id, int $at ): bool {
		$record = self::read( $this->licenses->meta( $id, self::META, null ) );
		if ( ! $record || $record['at'] !== $at ) {
			return false;
		}
		if ( '' !== $record['to'] && (string) $this->licenses->meta( $id, '_axle_license_renewal', '' ) === $record['to'] ) {
			$this->licenses->set_meta( $id, '_axle_license_renewal', '' !== $record['from'] ? $record['from'] : null );
		}
		$this->licenses->set_meta( $id, self::META, null );
		$this->tracker->flush();

		/**
		 * Fires when "Mark as renewed" was undone.
		 *
		 * @param string $id     Component id.
		 * @param array  $record The record that was taken back.
		 */
		do_action( 'axle_license_tracker_renewed_undone', $id, $record );

		return true;
	}

	/**
	 * Whether Undo still restores what the mark changed.
	 *
	 * @param array      $row    Row.
	 * @param array|null $record Record.
	 * @return bool
	 */
	public static function undoable( array $row, ?array $record ): bool {
		if ( ! $record ) {
			return false;
		}

		return '' !== $record['to'] ? $row['renewal_set'] === $record['to'] : self::open( $record );
	}

	/**
	 * After a detection run: a renewal the site now shows is noticed.
	 *
	 * @param array<string, array> $rows Rows.
	 */
	public function detected( $rows ): void {
		foreach ( (array) $rows as $id => $row ) {
			$record = isset( $row['marked'] ) && is_array( $row['marked'] ) ? $row['marked'] : null;
			if ( ! self::open( $record ) || self::lapsed( $row ) ) {
				continue;
			}
			$record['noticed'] = time();
			$this->licenses->set_meta( (string) $id, self::META, $record );

			/**
			 * Fires when the site shows a renewal that was marked by hand.
			 *
			 * @param array $row    Component row.
			 * @param array $record The record.
			 */
			do_action( 'axle_license_tracker_renewal_noticed', $row, $record );
		}
	}

	/**
	 * The URL of a "Mark as renewed" link.
	 *
	 * @param string $id   Component id.
	 * @param string $back licenses or edit: where to go after.
	 * @return string Not escaped.
	 */
	public static function mark_url( string $id, string $back = 'licenses' ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'    => self::MARK,
					'component' => $id,
					'back'      => $back,
				),
				admin_url( 'admin-post.php' )
			),
			self::MARK
		);
	}

	/**
	 * The URL of an Undo link.
	 *
	 * @param string $id Component id.
	 * @param int    $at When it was marked.
	 * @return string Not escaped.
	 */
	public static function undo_url( string $id, int $at ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'    => self::UNDO,
					'component' => $id,
					'at'        => $at,
				),
				admin_url( 'admin-post.php' )
			),
			self::UNDO
		);
	}

	/**
	 * The URL that dismisses the "did not notice" notice of one license.
	 *
	 * @param string $id Component id.
	 * @return string Not escaped.
	 */
	public static function dismiss_url( string $id ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'    => self::DISMISS,
					'component' => $id,
				),
				admin_url( 'admin-post.php' )
			),
			self::DISMISS
		);
	}

	/**
	 * Handles "Mark as renewed".
	 */
	public function handle_mark(): void {
		check_admin_referer( self::MARK );
		Admin\Parts::require_capability();
		$id   = isset( $_REQUEST['component'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['component'] ) ) : '';
		$back = isset( $_REQUEST['back'] ) && 'edit' === sanitize_key( wp_unslash( $_REQUEST['back'] ) ) ? array( 'edit' => $id ) : array();
		$row  = '' !== $id ? $this->tracker->row( $id ) : null;
		if ( ! $row ) {
			Admin\Parts::redirect( array(), 'error', Messages::get( 'not_found' ) );
			return;
		}

		$record = $this->mark( $row, get_current_user_id() );
		if ( ! $record ) {
			/* translators: %s: plugin or theme name. */
			Admin\Parts::redirect( $back, 'error', sprintf( __( '%s cannot be marked as renewed now: nothing is due, or an earlier mark is still waiting.', 'axle-license-tracker' ), $row['name'] ) );
			return;
		}

		$text = '' !== $record['to']
			/* translators: 1: plugin or theme name, 2: date. */
			? sprintf( __( '%1$s is marked as renewed. Next renewal: %2$s.', 'axle-license-tracker' ), $row['name'], Format::date( $record['to'] ) )
			/* translators: %s: plugin or theme name. */
			: sprintf( __( '%s is marked as renewed.', 'axle-license-tracker' ), $row['name'] );
		if ( self::lapsed( $row ) ) {
			/* translators: %d: number of days. */
			$text .= ' ' . sprintf( _n( 'If the site still sees it as lapsed in %d day, this screen says why and what to do.', 'If the site still sees it as lapsed in %d days, this screen says why and what to do.', self::grace_days(), 'axle-license-tracker' ), self::grace_days() );
		}
		Admin\Parts::redirect( $back, 'success', $text, self::undo_url( $id, $record['at'] ) );
	}

	/**
	 * Handles Undo.
	 */
	public function handle_undo(): void {
		check_admin_referer( self::UNDO );
		Admin\Parts::require_capability();
		$id  = isset( $_GET['component'] ) ? sanitize_text_field( wp_unslash( $_GET['component'] ) ) : '';
		$at  = isset( $_GET['at'] ) ? absint( wp_unslash( $_GET['at'] ) ) : 0;
		$row = '' !== $id ? $this->tracker->row( $id ) : null;
		if ( ! $row || ! $this->undo( $id, $at ) ) {
			Admin\Parts::redirect( array(), 'error', __( 'Nothing to undo: the license was marked again or changed since.', 'axle-license-tracker' ) );
			return;
		}

		/* translators: %s: plugin or theme name. */
		Admin\Parts::redirect( array(), 'success', sprintf( __( '%s is no longer marked as renewed. Its renewal date is back to what it was.', 'axle-license-tracker' ), $row['name'] ) );
	}

	/**
	 * Dismisses the "did not notice" notice of one license.
	 */
	public function handle_dismiss(): void {
		check_admin_referer( self::DISMISS );
		Admin\Parts::require_capability();
		$id     = isset( $_GET['component'] ) ? sanitize_text_field( wp_unslash( $_GET['component'] ) ) : '';
		$record = '' !== $id ? self::read( $this->licenses->meta( $id, self::META, null ) ) : null;
		if ( $record ) {
			$record['dismissed'] = true;
			$this->licenses->set_meta( $id, self::META, $record );
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : Admin\Page::url() );
		exit;
	}

	/**
	 * Rows whose renewal the site did not notice.
	 *
	 * @return array[]
	 */
	public function unnoticed_rows(): array {
		return array_values(
			array_filter(
				$this->tracker->tracked(),
				static function ( array $row ): bool {
					return ! $row['ignored'] && '' !== $row['unnoticed'];
				}
			)
		);
	}

	/**
	 * The "did not notice" notices, only on the plugin's own screen (Plugins > Licenses).
	 */
	public function notices(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'plugins_page_' . Admin\Page::SLUG !== $screen->id || ! Capability::can_manage() || '' !== Request::text( 'edit' ) ) {
			return;
		}

		foreach ( $this->unnoticed_rows() as $row ) {
			echo wp_kses( self::notice( $row ), self::allowed_html() );
		}
	}

	/**
	 * One "did not notice" notice.
	 *
	 * @param array $row Row.
	 * @return string HTML, escaped.
	 */
	public static function notice( array $row ): string {
		$dismiss = self::dismiss_url( (string) $row['id'] );
		$open    = '' !== $row['license_url'] ? sprintf(
			' <a class="button button-small axle-license-unnoticed-open" href="%1$s"%2$s>%3$s</a>',
			esc_url( $row['license_url'] ),
			0 !== strpos( $row['license_url'], admin_url() ) ? ' target="_blank" rel="noopener noreferrer"' : '',
			esc_html__( 'Open the license screen', 'axle-license-tracker' )
		) : '';

		return sprintf(
			'<div class="notice notice-warning is-dismissible axle-license-unnoticed-notice" data-component="%1$s" data-axle-license-dismiss="%2$s"><p><strong>%3$s</strong></p><p>%4$s %5$s%6$s <a class="hide-if-js" href="%2$s">%7$s</a></p></div>',
			esc_attr( $row['id'] ),
			esc_url( $dismiss ),
			esc_html( self::headline( $row ) ),
			esc_html( $row['unnoticed_why'] ),
			esc_html( $row['unnoticed_fix'] ),
			$open,
			esc_html__( 'Dismiss', 'axle-license-tracker' )
		);
	}

	/**
	 * "Gravity Forms was marked as renewed on 3 December, but this site still sees the license as Expired."
	 *
	 * @param array $row Row.
	 * @return string Plain text.
	 */
	public static function headline( array $row ): string {
		$at = (int) ( $row['marked']['at'] ?? 0 );
		if ( 'updates' === $row['unnoticed'] ) {
			/* translators: 1: plugin or theme name, 2: date. */
			return sprintf( __( '%1$s was marked as renewed on %2$s, but its update is still blocked on this site.', 'axle-license-tracker' ), $row['name'], Format::day( $at ) );
		}

		/* translators: 1: plugin or theme name, 2: date, 3: license state such as Expired. */
		return sprintf( __( '%1$s was marked as renewed on %2$s, but this site still sees the license as %3$s.', 'axle-license-tracker' ), $row['name'], Format::day( $at ), Messages::get( 'state_' . $row['state'] ) );
	}

	/**
	 * Markup the notice may hold.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed_html(): array {
		return array(
			'div'    => array(
				'class'                     => true,
				'data-component'            => true,
				'data-axle-license-dismiss' => true,
			),
			'p'      => array(),
			'strong' => array(),
			'a'      => array(
				'class'  => true,
				'href'   => true,
				'target' => true,
				'rel'    => true,
			),
		);
	}
}
