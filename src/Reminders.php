<?php
/**
 * Renewal reminders, alerts and the monthly digest.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Runs daily. Sends one email per component and reminder day (30, 14, 7 and 1
 * days before the renewal date by default), one alert when a license is newly
 * expired or its updates are blocked or at risk, and a monthly digest when it
 * is turned on. What was sent is kept in the component's record, so a cron
 * hiccup or a second run sends nothing twice.
 */
class Reminders implements Service {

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
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Detection store (the digest month).
	 *
	 * @var Store
	 */
	private Store $store;

	/**
	 * Updates around a renewal, for the "take it before the date" line.
	 *
	 * @var Renewal|null
	 */
	private ?Renewal $renewal;

	/**
	 * Sets up reminders.
	 *
	 * @param Tracker      $tracker  Rows.
	 * @param Licenses     $licenses Per-component records.
	 * @param Settings     $settings Settings.
	 * @param Store        $store    Detection store.
	 * @param Renewal|null $renewal  Updates around a renewal.
	 */
	public function __construct( Tracker $tracker, Licenses $licenses, Settings $settings, Store $store, ?Renewal $renewal = null ) {
		$this->tracker  = $tracker;
		$this->licenses = $licenses;
		$this->settings = $settings;
		$this->store    = $store;
		$this->renewal  = $renewal;
	}

	/**
	 * Hooks the daily run.
	 */
	public function register(): void {
		add_action( Lifecycle::DAILY, array( $this, 'cron' ) );
		add_action( 'admin_init', array( Lifecycle::class, 'schedule' ) );
		add_action( 'axle_license_tracker_renewed', array( $this, 'send_renewed' ), 10, 3 );
	}

	/**
	 * The cron event.
	 */
	public function cron(): void {
		$this->daily();
	}

	/**
	 * The daily run: sync, then send what is due.
	 *
	 * @return array[] What was sent.
	 */
	public function daily(): array {
		$this->tracker->flush();
		$this->tracker->sync();

		return $this->run( false );
	}

	/**
	 * Works out what is due and sends it.
	 *
	 * @param bool $dry_run Only list what would be sent.
	 * @return array[] Each: component, kind (renewal, alert, digest), threshold, subject, recipients.
	 */
	public function run( bool $dry_run ): array {
		$planned = array();
		$alerts  = (bool) $this->settings->get( 'alerts' );

		foreach ( $this->tracker->tracked() as $id => $row ) {
			if ( $row['ignored'] ) {
				continue;
			}

			// Renewal reminders: the tightest reminder day the date is within, once.
			$days = $this->tracker->reminder_days( (string) $row['cycle'] );
			/**
			 * Filters whether the renewal reminders of a license stop for now, for example because its owner answered.
			 *
			 * @param bool  $skip Default false.
			 * @param array $row  Component row.
			 */
			$paused = (bool) apply_filters( 'axle_license_tracker_skip_reminder', false, $row );
			if ( ! $paused && null !== $row['days_left'] && $row['days_left'] >= 0 && 'lifetime' !== $row['cycle'] ) {
				$due = null;
				foreach ( $days as $threshold ) {
					if ( $row['days_left'] <= $threshold ) {
						$due = $threshold;
					}
				}
				$sent = $this->sent( $id );
				$key  = 'renewal:' . $row['renewal'] . ':' . $due;
				if ( null !== $due && ! in_array( $key, $sent, true ) ) {
					$planned[] = $this->message( $row, 'renewal', $due );
					if ( ! $dry_run ) {
						// Every wider reminder day is covered by this one too.
						foreach ( $days as $threshold ) {
							if ( $threshold >= $due ) {
								$sent[] = 'renewal:' . $row['renewal'] . ':' . $threshold;
							}
						}
						$this->deliver( end( $planned ), $row );
						$this->licenses->set_meta( $id, '_axle_license_reminders_sent', array_values( array_unique( $sent ) ) );

						/**
						 * Fires when a renewal reminder goes out.
						 *
						 * @param array $row  Component row.
						 * @param int   $days Days left until the renewal date.
						 */
						do_action( 'axle_license_tracker_license_expiring', $row, (int) $row['days_left'] );
					}
				}
			}

			// Alerts: newly expired, blocked, at risk or with a new vulnerability flag, once per incident.
			if ( $alerts ) {
				$planned = array_merge( $planned, $this->alerts( (string) $id, $row, $dry_run ) );
			}
		}

		$digest = $this->digest( $dry_run );
		if ( $digest ) {
			$planned[] = $digest;
		}

		return $planned;
	}

	/**
	 * The alerts due for one row.
	 *
	 * Each problem is a condition: expired, blocked, at-risk, a renewal the site
	 * did not notice, and one per vulnerability flag. A condition alerts once
	 * while it lasts. When it ends it is forgotten, so the next time it comes
	 * back is a new incident.
	 *
	 * @param string $id      Component id.
	 * @param array  $row     Component row.
	 * @param bool   $dry_run Only list what would be sent.
	 * @return array[] Messages.
	 */
	private function alerts( string $id, array $row, bool $dry_run ): array {
		$conditions = array();
		if ( 'expired' === $row['state'] ) {
			$conditions[] = 'expired';
		}
		if ( in_array( $row['risk'], array( 'blocked', 'at-risk' ), true ) ) {
			$conditions[] = $row['risk'];
		}
		if ( '' !== ( $row['unnoticed'] ?? '' ) && is_array( $row['marked'] ?? null ) ) {
			$conditions[] = 'unnoticed:' . (int) $row['marked']['at'];
		}
		$flags = array();
		foreach ( (array) ( $row['risk_flags'] ?? array() ) as $flag ) {
			$flags[ 'flag:' . md5( (string) $flag ) ] = (string) $flag;
		}

		$stored  = $this->licenses->meta( $id, '_axle_license_alerts_sent', array() );
		$stored  = is_array( $stored ) ? array_values( array_map( 'strval', $stored ) ) : array();
		$alerted = array_values( array_intersect( $stored, array_merge( $conditions, array_keys( $flags ) ) ) );
		if ( ! $dry_run && $alerted !== $stored ) {
			$this->licenses->set_meta( $id, '_axle_license_alerts_sent', $alerted ? $alerted : null );
		}

		$planned = array();
		$send    = function ( array $message, array $keys ) use ( $id, $row, $dry_run, &$alerted, &$planned ): void {
			$planned[] = $message;
			if ( $dry_run ) {
				return;
			}
			$alerted = array_values( array_unique( array_merge( $alerted, $keys ) ) );
			$this->deliver( $message, $row );
			$this->licenses->set_meta( $id, '_axle_license_alerts_sent', $alerted );
		};

		foreach ( $conditions as $condition ) {
			if ( in_array( $condition, $alerted, true ) ) {
				continue;
			}
			if ( 0 === strpos( $condition, 'unnoticed:' ) ) {
				$send( $this->message( $row, 'alert', 'unnoticed' ), array( $condition ) );
				continue;
			}
			// A blocked or at-risk alert lists every signal, flags included.
			$send( $this->message( $row, 'alert', $condition ), 'expired' === $condition ? array( $condition ) : array_merge( array( $condition ), array_keys( $flags ) ) );
		}

		$new = array_diff_key( $flags, array_flip( $alerted ) );
		if ( $new ) {
			$send( $this->message( $row, 'alert', 'flagged', array_values( $new ) ), array_keys( $new ) );
		}

		return $planned;
	}

	/**
	 * Recipients for a row: the site admin email unless turned off, the extra
	 * recipients in settings and the row's owner email, filtered.
	 *
	 * @param array|null $row  Component row, null for the digest.
	 * @param string     $kind renewal, alert or digest.
	 * @return string[]
	 */
	public function recipients( ?array $row, string $kind ): array {
		$list = $this->settings->get( 'send_admin' ) ? array( (string) get_option( 'admin_email' ) ) : array();
		$list = array_merge( $list, (array) $this->settings->get( 'recipients' ) );
		if ( $row && '' !== $row['owner_email'] ) {
			$list[] = $row['owner_email'];
		}

		/**
		 * Filters who gets a reminder, alert or digest.
		 *
		 * @param string[]   $recipients Email addresses.
		 * @param array|null $row        Component row; null for the digest.
		 * @param string     $kind       renewal, alert or digest.
		 */
		$list = (array) apply_filters( 'axle_license_tracker_reminder_recipients', $list, $row, $kind );

		return array_values( array_unique( array_filter( array_map( 'sanitize_email', array_map( 'strval', $list ) ), 'is_email' ) ) );
	}

	/**
	 * Reminder keys already sent for a component.
	 *
	 * @param string $id Component id.
	 * @return string[]
	 */
	private function sent( string $id ): array {
		$sent = $this->licenses->meta( $id, '_axle_license_reminders_sent', array() );

		return is_array( $sent ) ? array_map( 'strval', $sent ) : array();
	}

	/**
	 * Builds one message.
	 *
	 * @param array      $row       Component row.
	 * @param string     $kind      renewal or alert.
	 * @param int|string $threshold Reminder day, or the alert condition.
	 * @param string[]   $flags     For a `flagged` alert: the new vulnerability flags.
	 * @return array
	 */
	private function message( array $row, string $kind, $threshold, array $flags = array() ): array {
		$site   = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$link   = admin_url( 'plugins.php?page=' . Admin\Page::SLUG . '&edit=' . rawurlencode( $row['id'] ) );
		$action = false;

		if ( 'renewal' === $kind ) {
			$subject = sprintf(
				/* translators: 1: site name, 2: plugin or theme name, 3: number of days. */
				_n( '[%1$s] %2$s renews in %3$d day', '[%1$s] %2$s renews in %3$d days', (int) $row['days_left'], 'axle-license-tracker' ),
				$site,
				$row['name'],
				(int) $row['days_left']
			);
			$lines = array(
				/* translators: 1: plugin or theme name, 2: date. */
				sprintf( __( 'The license for %1$s renews on %2$s.', 'axle-license-tracker' ), $row['name'], Format::date( $row['renewal'] ) ),
			);
			/**
			 * Filters how many days before a renewal the "available now, not after the date" line appears.
			 *
			 * @param int $days Default 14, so the 14, 7 and 1 day reminders carry it and the 30 day one does not.
			 */
			$last_chance_days = (int) apply_filters( 'axle_license_tracker_last_chance_days', 14 );
			$last_chance      = $this->renewal && (int) $threshold <= $last_chance_days ? $this->renewal->last_chance_line( $row ) : '';
			if ( '' !== $last_chance ) {
				$lines[] = $last_chance;
				$action  = true;
			}
			if ( null !== $row['cost'] && '' !== $row['currency'] ) {
				/* translators: 1: amount, 2: currency code. */
				$lines[] = sprintf( __( 'Cost: %1$s %2$s.', 'axle-license-tracker' ), Details::from_minor( (int) $row['cost'], $row['currency'] ), $row['currency'] );
			}
			if ( '' !== $row['auto_renew'] ) {
				$lines[] = 'yes' === $row['auto_renew'] ? __( 'Auto-renew is on.', 'axle-license-tracker' ) : __( 'Auto-renew is off. Renew it by hand or it lapses.', 'axle-license-tracker' );
			}

			/**
			 * Filters the lines of a renewal reminder.
			 *
			 * @param string[] $lines     Lines, one per sentence.
			 * @param array    $row       Component row.
			 * @param int      $threshold Reminder day.
			 */
			$lines = array_map( 'strval', (array) apply_filters( 'axle_license_tracker_renewal_lines', $lines, $row, $threshold ) );
		} elseif ( 'unnoticed' === $threshold ) {
			$subject = sprintf(
				/* translators: 1: site name, 2: plugin or theme name, 3: what happened. */
				__( '[%1$s] %2$s: %3$s', 'axle-license-tracker' ),
				$site,
				$row['name'],
				__( 'renewed, but the site has not noticed', 'axle-license-tracker' )
			);
			$lines = array( MarkRenewed::headline( $row ), $row['unnoticed_why'], $row['unnoticed_fix'] );
			if ( '' !== $row['license_url'] ) {
				/* translators: %s: link to the vendor's license screen. */
				$lines[] = sprintf( __( 'License screen: %s', 'axle-license-tracker' ), $row['license_url'] );
			}
		} elseif ( 'flagged' === $threshold ) {
			$subject = sprintf(
				/* translators: 1: site name, 2: plugin or theme name, 3: what happened. */
				__( '[%1$s] %2$s: %3$s', 'axle-license-tracker' ),
				$site,
				$row['name'],
				__( 'New vulnerability flag', 'axle-license-tracker' )
			);
			$lines = array_merge(
				/* translators: %s: plugin or theme name. */
				array( sprintf( _n( '%s has a new vulnerability flag:', '%s has new vulnerability flags:', count( $flags ), 'axle-license-tracker' ), $row['name'] ) ),
				$flags
			);
		} else {
			$labels  = array(
				/* translators: %s: plugin or theme name. */
				'expired' => __( 'The license for %s has expired.', 'axle-license-tracker' ),
				/* translators: %s: plugin or theme name. */
				'blocked' => __( 'A newer version of %s is out, but this site cannot download it.', 'axle-license-tracker' ),
				/* translators: %s: plugin or theme name. */
				'at-risk' => __( '%s is not getting updates.', 'axle-license-tracker' ),
			);
			$subject = sprintf(
				/* translators: 1: site name, 2: plugin or theme name, 3: what happened. */
				__( '[%1$s] %2$s: %3$s', 'axle-license-tracker' ),
				$site,
				$row['name'],
				'expired' === $threshold ? Messages::get( 'state_expired' ) : Messages::get( 'risk_' . $threshold )
			);
			$lines = array_merge( array( sprintf( $labels[ $threshold ] ?? '%s', $row['name'] ) ), 'expired' === $threshold && '' !== $row['state_note'] ? array( $row['state_note'] ) : array(), $row['risk_signals'] );
		}

		if ( '' !== $row['owner'] ) {
			/* translators: %s: owner name. */
			$lines[] = sprintf( __( 'Owner: %s.', 'axle-license-tracker' ), $row['owner'] );
		}
		/* translators: %s: link to the license screen. */
		$lines[] = sprintf( __( 'Details: %s', 'axle-license-tracker' ), $link );

		$email = array(
			'subject' => $subject,
			'body'    => implode( "\n\n", $lines ),
		);

		/**
		 * Filters a reminder or alert email.
		 *
		 * @param array      $email     subject and body.
		 * @param array      $row       Component row.
		 * @param int|string $threshold Reminder day, or expired, blocked, at-risk, flagged (a new vulnerability flag) or unnoticed (renewed, but the site still sees it lapsed) for an alert.
		 * @param string     $kind      renewal or alert.
		 */
		$filtered = (array) apply_filters( 'axle_license_tracker_reminder_email', $email, $row, $threshold, $kind );
		if ( ! empty( $filtered['subject'] ) && isset( $filtered['body'] ) ) {
			$email = array(
				'subject' => (string) $filtered['subject'],
				'body'    => (string) $filtered['body'],
			);
		}

		return array(
			'component'  => $row['id'],
			'name'       => $row['name'],
			'kind'       => $kind,
			'threshold'  => $threshold,
			'subject'    => $email['subject'],
			'body'       => $email['body'],
			'recipients' => $this->recipients( $row, $kind ),
			'row'        => $action ? $row : null,
		);
	}

	/**
	 * Sends the "renewed, rehearse the jump" email.
	 *
	 * @param array  $row  Component row.
	 * @param string $from Installed version.
	 * @param string $to   Newest version known.
	 */
	public function send_renewed( array $row, string $from, string $to ): void {
		if ( ! $this->settings->get( 'alerts' ) ) {
			return;
		}
		$site  = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$lines = array(
			/* translators: 1: plugin or theme name. */
			sprintf( __( 'The license for %1$s is valid again.', 'axle-license-tracker' ), $row['name'] ),
			sprintf(
				/* translators: 1: installed version, 2: newest version. */
				__( 'Renewed. Rehearse the jump from %1$s to %2$s first, then update.', 'axle-license-tracker' ),
				(string) $from,
				(string) $to
			),
		);
		if ( '' !== $row['owner'] ) {
			/* translators: %s: owner name. */
			$lines[] = sprintf( __( 'Owner: %s.', 'axle-license-tracker' ), $row['owner'] );
		}
		/* translators: %s: link to the license screen. */
		$lines[] = sprintf( __( 'Details: %s', 'axle-license-tracker' ), admin_url( 'plugins.php?page=' . Admin\Page::SLUG . '&edit=' . rawurlencode( $row['id'] ) ) );

		$email = array(
			/* translators: 1: site name, 2: plugin or theme name. */
			'subject' => sprintf( __( '[%1$s] %2$s renewed: rehearse the update first', 'axle-license-tracker' ), $site, $row['name'] ),
			'body'    => implode( "\n\n", $lines ),
		);

		/**
		 * Filters the email sent when a renewed license leaves the site behind a newer version.
		 *
		 * @param array  $email subject and body.
		 * @param array  $row   Component row.
		 * @param string $from  Installed version.
		 * @param string $to    Newest version known.
		 */
		$filtered = (array) apply_filters( 'axle_license_tracker_renewed_email', $email, $row, (string) $from, (string) $to );
		if ( ! empty( $filtered['subject'] ) && isset( $filtered['body'] ) ) {
			$email = array(
				'subject' => (string) $filtered['subject'],
				'body'    => (string) $filtered['body'],
			);
		}

		$this->deliver(
			array(
				'component'  => $row['id'],
				'name'       => $row['name'],
				'kind'       => 'renewed',
				'threshold'  => 'renewed',
				'subject'    => $email['subject'],
				'body'       => $email['body'],
				'recipients' => $this->recipients( $row, 'renewed' ),
				'row'        => $row,
			),
			$row
		);
	}

	/**
	 * Sends one message.
	 *
	 * @param array      $message Message.
	 * @param array|null $row     Component row, null for the digest.
	 */
	private function deliver( array $message, ?array $row ): void {
		if ( ! $message['recipients'] ) {
			return;
		}
		// One email per person, so nobody sees who else gets it.
		foreach ( $message['recipients'] as $recipient ) {
			$body = $message['body'];
			if ( ! empty( $message['row'] ) ) {
				// Each person gets the link they can use: Update Rehearsal, a plain update link, or none.
				$link  = UpdateLinks::for_email( $message['row'], $recipient );
				$body .= $link ? "\n\n" . $link['label'] . ': ' . $link['url'] : '';
			}
			// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_mail_wp_mail -- One email per person for each license and reminder day, to the site's own people.
			wp_mail( $recipient, $message['subject'], $body );
		}

		/**
		 * Fires after a reminder, alert or digest was sent.
		 *
		 * @param array|null $row        Component row; null for the digest.
		 * @param int|string $threshold  Reminder day, alert condition, or `digest`.
		 * @param string[]   $recipients Who got it.
		 */
		do_action( 'axle_license_tracker_reminder_sent', $row, $message['threshold'], $message['recipients'] );
	}

	/**
	 * The monthly digest, once per calendar month when turned on.
	 *
	 * @param bool $dry_run Only build it.
	 * @return array|null The digest, or null when none is due.
	 */
	private function digest( bool $dry_run ): ?array {
		/**
		 * Filters whether the monthly digest is sent.
		 *
		 * @param bool $enabled Default the setting, off.
		 */
		if ( ! apply_filters( 'axle_license_tracker_digest_enabled', (bool) $this->settings->get( 'digest' ) ) ) {
			return null;
		}
		$month = current_time( 'Y-m' );
		if ( $this->store->get( 'digest' ) === $month ) {
			return null;
		}

		$rows   = $this->tracker->tracked();
		$totals = Tracker::totals( $rows );
		$lines  = array(
			/* translators: 1: premium count, 2: expired count, 3: expiring count, 4: at-risk count. */
			sprintf( __( '%1$d premium components: %2$d expired, %3$d expiring, %4$d not getting updates.', 'axle-license-tracker' ), $totals['premium'], $totals['expired'], $totals['expiring'], $totals['at_risk'] ),
		);
		foreach ( $rows as $row ) {
			if ( $row['ignored'] ) {
				continue;
			}
			$lines[] = sprintf( '- %1$s: %2$s%3$s', $row['name'], Messages::get( 'state_' . $row['state'] ), '' !== $row['renewal'] ? ', ' . Format::date( $row['renewal'] ) : '' );
		}

		$message = array(
			'component'  => '',
			'name'       => '',
			'kind'       => 'digest',
			'threshold'  => 'digest',
			/* translators: %s: site name. */
			'subject'    => sprintf( __( '[%s] Monthly license digest', 'axle-license-tracker' ), wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) ),
			'body'       => implode( "\n", $lines ),
			'recipients' => $this->recipients( null, 'digest' ),
		);
		if ( ! $dry_run ) {
			$this->deliver( $message, null );
			$this->store->set( 'digest', $month );
		}

		return $message;
	}
}
