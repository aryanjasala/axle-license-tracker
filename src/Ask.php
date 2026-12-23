<?php
/**
 * Asking the owner of a license whether to renew it.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker;

defined( 'ABSPATH' ) || exit;

/**
 * For a license with an owner email, switched on by a person, the owner gets
 * one email when the renewal is close, with a link. The link opens a page
 * with two buttons, Renew and Let it lapse. The answer is recorded on the
 * license, and "Let it lapse" uses the existing ignore with a note, so a
 * person here can undo it.
 *
 * The link is the only credential, so it is built to be safe to hand out:
 *
 * - It holds the record id and 32 random characters. Only a hash of those
 *   characters is stored, with an expiry.
 * - Opening it changes nothing. The answer needs a button press, which is a
 *   POST, so a mail scanner that fetches every link cannot answer.
 * - Five wrong guesses lock the record's link until the next email.
 * - The page shows the product name, the renewal date and the cost, nothing else.
 * - It records an answer and, for Let it lapse, ignores the row. It never
 *   touches a license, a key or the vendor.
 */
class Ask implements Service {

	public const OPT_IN = '_axle_license_ask';
	public const TOKEN  = '_axle_license_ask_token';
	public const ANSWER = '_axle_license_answer';
	public const ACTION = 'axle_license_tracker_answer';
	public const TOGGLE = 'axle_license_tracker_ask_toggle';
	public const CLEAR  = 'axle_license_tracker_ask_clear';
	public const SEND   = 'axle_license_tracker_ask_send';

	/**
	 * Wrong guesses before a link is locked.
	 */
	public const MAX_TRIES = 5;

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
	 * Let it lapse.
	 *
	 * @var Usage
	 */
	private Usage $usage;

	/**
	 * Sets up the service.
	 *
	 * @param Tracker  $tracker  Rows.
	 * @param Licenses $licenses Per-component records.
	 * @param Usage    $usage    Let it lapse.
	 */
	public function __construct( Tracker $tracker, Licenses $licenses, Usage $usage ) {
		$this->tracker  = $tracker;
		$this->licenses = $licenses;
		$this->usage    = $usage;
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'axle_license_tracker_detected', array( $this, 'detected' ), 30 );
		add_filter( 'axle_license_tracker_skip_reminder', array( $this, 'skip_reminder' ), 10, 2 );
		add_action( 'axle_license_tracker_edit_cards', array( $this, 'card' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( $this, 'handle_answer' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_answer' ) );
		add_action( 'admin_post_' . self::TOGGLE, array( $this, 'handle_toggle' ) );
		add_action( 'admin_post_' . self::CLEAR, array( $this, 'handle_clear' ) );
		add_action( 'admin_post_' . self::SEND, array( $this, 'handle_send' ) );
	}

	/**
	 * Days before the renewal when the owner is asked.
	 *
	 * @return int
	 */
	public static function window_days(): int {
		/**
		 * Filters how many days before a renewal the owner is asked.
		 *
		 * @param int $days Default 30, from 1 to 120.
		 */
		return max( 1, min( 120, (int) apply_filters( 'axle_license_tracker_ask_days', 30 ) ) );
	}

	/**
	 * Whether asking the owner is on for a component.
	 *
	 * @param string $id Component id.
	 * @return bool
	 */
	public function enabled( string $id ): bool {
		return (bool) $this->licenses->meta( $id, self::OPT_IN, false );
	}

	/**
	 * Turns asking on or off for a component.
	 *
	 * @param string $id Component id.
	 * @param bool   $on On or off.
	 */
	public function set_enabled( string $id, bool $on ): void {
		$this->licenses->set_meta( $id, self::OPT_IN, $on ? 1 : null );
		if ( ! $on ) {
			// Stop asking also ends a link that is out already.
			$this->licenses->set_meta( $id, self::TOKEN, null );
		}
	}

	/**
	 * Clears the owner's answer.
	 *
	 * @param string $id Component id.
	 */
	public function clear( string $id ): void {
		$this->licenses->set_meta( $id, self::ANSWER, null );
	}

	/**
	 * Makes a link credential.
	 *
	 * @param int $post_id Record id.
	 * @return array{token: string, hash: string} The text in the link, and what is stored.
	 */
	public static function make_token( int $post_id ): array {
		$random = wp_generate_password( 32, false );

		return array(
			'token' => $post_id . '.' . $random,
			'hash'  => hash( 'sha256', $random ),
		);
	}

	/**
	 * Splits the text of a link.
	 *
	 * @param string $token Text from the link.
	 * @return array{0: int, 1: string}|null Record id and random part; null when it cannot be one of ours.
	 */
	public static function split_token( string $token ): ?array {
		if ( ! preg_match( '/^([1-9][0-9]{0,11})\.([A-Za-z0-9]{32})$/', $token, $match ) ) {
			return null;
		}

		return array( (int) $match[1], $match[2] );
	}

	/**
	 * Whether a link can be used.
	 *
	 * @param array|null $record The stored record of the link.
	 * @param string     $random The random part from the link.
	 * @param int        $now    Current time.
	 * @return string '' when it works; else none, locked, expired, used or wrong.
	 */
	public static function check( ?array $record, string $random, int $now ): string {
		if ( ! $record || empty( $record['hash'] ) ) {
			return 'none';
		}
		if ( (int) ( $record['tries'] ?? 0 ) >= self::MAX_TRIES ) {
			return 'locked';
		}
		if ( ! hash_equals( (string) $record['hash'], hash( 'sha256', $random ) ) ) {
			return 'wrong';
		}
		if ( (int) ( $record['used'] ?? 0 ) > 0 ) {
			return 'used';
		}

		return (int) ( $record['expires'] ?? 0 ) >= $now ? '' : 'expired';
	}

	/**
	 * Whether a row is due its email.
	 *
	 * @param array      $row    Row.
	 * @param array|null $record Stored link record.
	 * @param bool       $opt_in Whether asking is on.
	 * @param int        $window Days before the renewal.
	 * @return string '' when it is due; else a reason code.
	 */
	public static function due( array $row, ?array $record, bool $opt_in, int $window ): string {
		if ( ! $opt_in ) {
			return 'off';
		}
		if ( ! $row['tracked'] || $row['ignored'] ) {
			return 'ignored';
		}
		if ( ! is_email( (string) $row['owner_email'] ) ) {
			return 'no-owner';
		}
		if ( 'lifetime' === $row['cycle'] || null === $row['days_left'] || $row['days_left'] < 0 ) {
			return 'no-date';
		}
		if ( $row['days_left'] > $window ) {
			return 'far';
		}
		if ( $record && (string) ( $record['renewal'] ?? '' ) === (string) $row['renewal'] ) {
			return 'asked';
		}

		return '';
	}

	/**
	 * The answer stored for a component.
	 *
	 * @param string $id Component id.
	 * @return array{answer: string, at: int, renewal: string}|null
	 */
	public function answer( string $id ): ?array {
		return self::read_answer( $this->licenses->meta( $id, self::ANSWER, null ) );
	}

	/**
	 * A stored answer, cleaned.
	 *
	 * @param mixed $raw Meta value.
	 * @return array{answer: string, at: int, renewal: string}|null
	 */
	public static function read_answer( $raw ): ?array {
		if ( ! is_array( $raw ) || ! in_array( $raw['answer'] ?? '', array( 'renew', 'lapse' ), true ) ) {
			return null;
		}

		return array(
			'answer'  => (string) $raw['answer'],
			'at'      => (int) ( $raw['at'] ?? 0 ),
			'renewal' => (string) ( $raw['renewal'] ?? '' ),
		);
	}

	/**
	 * The stored link record of a component.
	 *
	 * @param int $post_id Record id.
	 * @return array|null
	 */
	private function record( int $post_id ): ?array {
		if ( Licenses::POST_TYPE !== get_post_type( $post_id ) ) {
			return null;
		}
		$raw = get_post_meta( $post_id, self::TOKEN, true );

		return is_array( $raw ) ? $raw : null;
	}

	/**
	 * After a detection run, from cron or WP-CLI: send what is due.
	 *
	 * @param mixed $rows Rows.
	 */
	public function detected( $rows ): void {
		$cron = function_exists( 'wp_doing_cron' ) && wp_doing_cron();
		if ( ! $cron && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		$sent = 0;
		foreach ( (array) $rows as $id => $row ) {
			if ( ! is_array( $row ) || ! $this->enabled( (string) $id ) ) {
				continue;
			}
			if ( $sent >= 20 ) {
				break;
			}
			if ( '' === $this->why_not( $row ) && $this->send( $row ) ) {
				++$sent;
			}
		}
	}

	/**
	 * Why a row is not asked now.
	 *
	 * @param array $row Row.
	 * @return string See due().
	 */
	public function why_not( array $row ): string {
		$id      = (string) $row['id'];
		$post_id = $this->licenses->find( $id );

		return self::due( $row, $post_id ? $this->record( $post_id ) : null, $this->enabled( $id ), self::window_days() );
	}

	/**
	 * Sends the email with the link.
	 *
	 * @param array $row Row.
	 * @return bool Whether it was sent.
	 */
	public function send( array $row ): bool {
		$id      = (string) $row['id'];
		$post_id = $this->licenses->ensure( $id );
		if ( ! $post_id || ! is_email( (string) $row['owner_email'] ) ) {
			return false;
		}

		$made = self::make_token( $post_id );
		/**
		 * Filters how long after the renewal date the link still works, in days.
		 *
		 * @param int $days Default 3, from 0 to 30.
		 */
		$after = max( 0, min( 30, (int) apply_filters( 'axle_license_tracker_ask_grace_days', 3 ) ) );
		update_post_meta(
			$post_id,
			self::TOKEN,
			array(
				'hash'    => $made['hash'],
				'expires' => time() + ( max( 0, (int) $row['days_left'] ) + $after ) * DAY_IN_SECONDS,
				'renewal' => (string) $row['renewal'],
				'tries'   => 0,
				'used'    => 0,
				'sent'    => time(),
			)
		);

		$url   = add_query_arg(
			array(
				'action' => self::ACTION,
				't'      => $made['token'],
			),
			admin_url( 'admin-post.php' )
		);
		$site  = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$cost  = Admin\Display::money( null === $row['cost'] ? null : (int) $row['cost'], (string) $row['currency'] );
		$lines = array(
			/* translators: 1: plugin or theme name, 2: renewal date, 3: site name. */
			sprintf( __( '%1$s renews on %2$s on %3$s.', 'axle-license-tracker' ), $row['name'], Format::day( (int) strtotime( (string) $row['renewal'] . ' 12:00:00 UTC' ) ), $site ),
		);
		if ( '' !== $cost ) {
			/* translators: %s: amount and currency. */
			$lines[] = sprintf( __( 'The renewal costs %s.', 'axle-license-tracker' ), $cost );
		}
		$lines[] = __( 'Please tell us whether to renew it. Open this link and press one of the two buttons. Opening it changes nothing.', 'axle-license-tracker' );
		$lines[] = $url;
		$lines[] = __( 'The link works once. If you do not answer, nothing happens and you can reply to this email.', 'axle-license-tracker' );

		$email = array(
			/* translators: 1: site name, 2: plugin or theme name. */
			'subject' => sprintf( __( '[%1$s] Renew %2$s?', 'axle-license-tracker' ), $site, $row['name'] ),
			'body'    => implode( "\n\n", $lines ),
		);

		/**
		 * Filters the email that asks the owner.
		 *
		 * @param array $email subject and body. The body holds the private link.
		 * @param array $row   Component row.
		 */
		$filtered = (array) apply_filters( 'axle_license_tracker_ask_email', $email, $row );
		if ( ! empty( $filtered['subject'] ) && isset( $filtered['body'] ) ) {
			$email = array(
				'subject' => (string) $filtered['subject'],
				'body'    => (string) $filtered['body'],
			);
		}

		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_mail_wp_mail -- One email to the license owner a person entered, once for each renewal date.
		$ok = wp_mail( (string) $row['owner_email'], $email['subject'], $email['body'] );
		if ( ! $ok ) {
			// A link nobody received must not count as asked: the next run tries again.
			delete_post_meta( $post_id, self::TOKEN );
		}

		/**
		 * Fires after the owner was asked.
		 *
		 * @param array $row Component row.
		 * @param bool  $ok  Whether the email was handed to the mailer.
		 */
		do_action( 'axle_license_tracker_ask_sent', $row, (bool) $ok );

		return (bool) $ok;
	}

	/**
	 * Reminders stop for a renewal the owner answered.
	 *
	 * @param mixed $skip Whether to skip.
	 * @param mixed $row  Row.
	 * @return bool
	 */
	public function skip_reminder( $skip, $row ): bool {
		if ( $skip || ! is_array( $row ) ) {
			return (bool) $skip;
		}
		$answer = $this->answer( (string) $row['id'] );

		return $answer && $answer['renewal'] === (string) $row['renewal'];
	}

	/**
	 * Records an answer and acts on it.
	 *
	 * @param array  $row    Row.
	 * @param string $answer renew or lapse.
	 */
	public function record_answer( array $row, string $answer ): void {
		$id = (string) $row['id'];
		$this->licenses->set_meta(
			$id,
			self::ANSWER,
			array(
				'answer'  => $answer,
				'at'      => time(),
				'renewal' => (string) $row['renewal'],
			)
		);
		if ( 'lapse' === $answer && ! $row['ignored'] ) {
			$this->usage->lapse( $row, 0 );
		}

		/**
		 * Fires when the owner answers.
		 *
		 * @param array  $row    Component row before the answer.
		 * @param string $answer renew or lapse.
		 */
		do_action( 'axle_license_tracker_answered', $row, $answer );
	}

	/**
	 * Shows the page behind the link, and records the answer.
	 */
	public function handle_answer(): void {
		// phpcs:ignore WordPress.Security.NonceVerification -- No login, no nonce: the private link is the credential and is checked below.
		$post   = isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'];
		$source = $post ? $_POST : $_GET; // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- Each value is read through sanitize_text_field() below.
		$text   = isset( $source['t'] ) && is_string( $source['t'] ) ? sanitize_text_field( wp_unslash( $source['t'] ) ) : '';
		$choice = $post && isset( $source['choice'] ) && is_string( $source['choice'] ) ? sanitize_key( wp_unslash( $source['choice'] ) ) : '';

		$parts   = self::split_token( $text );
		$post_id = $parts ? $parts[0] : 0;
		$record  = $post_id ? $this->record( $post_id ) : null;
		$state   = $parts ? self::check( $record, $parts[1], time() ) : 'none';

		if ( 'wrong' === $state && $record ) {
			$record['tries'] = (int) ( $record['tries'] ?? 0 ) + 1;
			update_post_meta( $post_id, self::TOKEN, $record );
		}
		$id  = $post_id ? array_search( $post_id, $this->licenses->all(), true ) : false;
		$row = false !== $id ? $this->tracker->row( (string) $id ) : null;
		if ( '' !== $state || ! $row || '' !== $this->why_not_answer( $row ) ) {
			$this->page(
				array(
					'title'  => __( 'This link does not work', 'axle-license-tracker' ),
					'error'  => esc_html__( 'This link does not work any more. It may have been used already, or it may have expired.', 'axle-license-tracker' ),
					'status' => 404,
				)
			);
			return;
		}

		$name = esc_html( (string) $row['name'] );
		$cost = Admin\Display::money( null === $row['cost'] ? null : (int) $row['cost'], (string) $row['currency'] );
		if ( ! in_array( $choice, array( 'renew', 'lapse' ), true ) ) {
			$body = '<p>' . sprintf(
				/* translators: 1: plugin or theme name, 2: renewal date. */
				esc_html__( '%1$s renews on %2$s.', 'axle-license-tracker' ),
				'<strong>' . $name . '</strong>',
				esc_html( Format::day( (int) strtotime( (string) $row['renewal'] . ' 12:00:00 UTC' ) ) )
			) . ( '' !== $cost ? ' ' . sprintf(
				/* translators: %s: amount and currency. */
				esc_html__( 'The renewal costs %s.', 'axle-license-tracker' ),
				esc_html( $cost )
			) : '' ) . '</p>';
			$body .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="t" value="' . esc_attr( $text ) . '">';
			$body .= '<p><button type="submit" name="choice" value="renew" class="button button-primary button-large">' . esc_html__( 'Renew it', 'axle-license-tracker' ) . '</button> ';
			$body .= '<button type="submit" name="choice" value="lapse" class="button button-large">' . esc_html__( 'Let it lapse', 'axle-license-tracker' ) . '</button></p></form>';
			$this->page(
				array(
					'title' => __( 'Renew?', 'axle-license-tracker' ),
					'body'  => $body,
				)
			);
			return;
		}

		// One use: mark the link used before anything else happens.
		$record['used'] = time();
		update_post_meta( $post_id, self::TOKEN, $record );
		$this->record_answer( (array) $row, $choice );

		$this->page(
			array(
				'title'   => __( 'Thank you', 'axle-license-tracker' ),
				'message' => 'renew' === $choice
					? esc_html__( 'Thank you. You said to renew it.', 'axle-license-tracker' )
					: esc_html__( 'Thank you. You said to let it lapse.', 'axle-license-tracker' ),
			)
		);
	}

	/**
	 * Whether a row can still be answered: '' when it can.
	 *
	 * @param array $row Row.
	 * @return string
	 */
	private function why_not_answer( array $row ): string {
		return $row['tracked'] && ! $row['ignored'] ? '' : 'ignored';
	}

	/**
	 * Prints a guest page and stops.
	 *
	 * @param array<string, mixed> $args Parts for AxleUi::guest_page().
	 */
	private function page( array $args ): void {
		Admin\AxleUi::guest_page( $args );
		exit;
	}

	/**
	 * Words for a reason a row is not asked.
	 *
	 * @param string $reason Code from due().
	 * @return string
	 */
	public static function reason_text( string $reason ): string {
		$texts = array(
			'off'      => __( 'Not asking: this is off for the license.', 'axle-license-tracker' ),
			'ignored'  => __( 'Not asking: the license is ignored.', 'axle-license-tracker' ),
			'no-owner' => __( 'Not asking: add the owner email to the license.', 'axle-license-tracker' ),
			'no-date'  => __( 'Not asking: no renewal date is known, or the license does not renew.', 'axle-license-tracker' ),
			'far'      => __( 'Waiting: the owner is asked in the last days before the renewal.', 'axle-license-tracker' ),
			'asked'    => __( 'The owner was asked for this renewal.', 'axle-license-tracker' ),
		);

		return $texts[ $reason ] ?? '';
	}

	/**
	 * The "Ask the owner" card of the edit screen.
	 *
	 * @param mixed $row Row.
	 */
	public function card( $row ): void {
		if ( ! is_array( $row ) || ! $row['tracked'] ) {
			return;
		}
		$id      = (string) $row['id'];
		$enabled = $this->enabled( $id );
		$answer  = $this->answer( $id );

		echo '<section class="axle-card axle-license-ask" aria-labelledby="axle-license-ask"><h2 class="axle-card__title" id="axle-license-ask">' . esc_html__( 'Ask the owner', 'axle-license-tracker' ) . '</h2>';
		echo '<p>' . esc_html__( 'In the last days before the renewal, email the owner of this license a private link with two buttons, Renew it and Let it lapse. The answer is saved here. Let it lapse ignores the license, and you can undo that. The link works once, opening it changes nothing, and it never touches the license itself.', 'axle-license-tracker' ) . '</p>';

		printf( '<form method="post" action="%s"><input type="hidden" name="action" value="%s"><input type="hidden" name="component" value="%s"><input type="hidden" name="on" value="%d">', esc_url( Admin\Parts::post_url() ), esc_attr( self::TOGGLE ), esc_attr( $id ), $enabled ? 0 : 1 );
		Admin\Parts::nonce( self::TOGGLE );
		submit_button( $enabled ? __( 'Stop asking the owner', 'axle-license-tracker' ) : __( 'Ask the owner', 'axle-license-tracker' ), 'secondary', 'axle-license-ask-toggle', false );
		echo '</form>';

		if ( $enabled ) {
			$reason = $this->why_not( $row );
			if ( '' !== $reason ) {
				echo '<p class="description">' . esc_html( self::reason_text( $reason ) ) . '</p>';
			}
			if ( is_email( (string) $row['owner_email'] ) ) {
				printf( '<form method="post" action="%s"><input type="hidden" name="action" value="%s"><input type="hidden" name="component" value="%s">', esc_url( Admin\Parts::post_url() ), esc_attr( self::SEND ), esc_attr( $id ) );
				Admin\Parts::nonce( self::SEND );
				submit_button( __( 'Email the owner now', 'axle-license-tracker' ), 'secondary', 'axle-license-ask-send', false );
				echo '</form>';
			}
		}
		if ( $answer ) {
			$what = 'renew' === $answer['answer'] ? __( 'Renew it', 'axle-license-tracker' ) : __( 'Let it lapse', 'axle-license-tracker' );
			/* translators: 1: the answer, 2: date. */
			echo '<p><strong>' . esc_html( sprintf( __( 'The owner answered: %1$s, on %2$s.', 'axle-license-tracker' ), $what, Format::day( $answer['at'] ) ) ) . '</strong></p>';
			if ( 'lapse' === $answer['answer'] ) {
				echo '<p class="description">' . esc_html__( 'To track the license again, use Undo on the notice, or stop ignoring it.', 'axle-license-tracker' ) . '</p>';
			}
			printf( '<form method="post" action="%s"><input type="hidden" name="action" value="%s"><input type="hidden" name="component" value="%s">', esc_url( Admin\Parts::post_url() ), esc_attr( self::CLEAR ), esc_attr( $id ) );
			Admin\Parts::nonce( self::CLEAR );
			submit_button( __( 'Clear the answer', 'axle-license-tracker' ), 'secondary', 'axle-license-ask-clear', false );
			echo '</form>';
		}
		echo '</section>';
	}

	/**
	 * A row for a handler, after the nonce and capability checks.
	 *
	 * @return array Row.
	 */
	private function row_for_post(): array {
		Admin\Parts::require_capability();
		$id  = isset( $_POST['component'] ) ? sanitize_text_field( wp_unslash( $_POST['component'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Every handler checks its nonce before it calls this.
		$row = '' !== $id ? $this->tracker->row( $id ) : null;
		if ( ! $row ) {
			Admin\Parts::redirect( array(), 'error', Messages::get( 'not_found' ) );
		}

		return (array) $row;
	}

	/**
	 * Handles turning asking on or off.
	 */
	public function handle_toggle(): void {
		check_admin_referer( self::TOGGLE );
		$row = $this->row_for_post();
		$on  = ! empty( $_POST['on'] );
		$this->set_enabled( (string) $row['id'], $on );
		$back = array( 'edit' => $row['id'] );
		if ( $on ) {
			/* translators: %s: plugin or theme name. */
			Admin\Parts::redirect( $back, 'success', sprintf( __( 'The owner of %s will be asked in the last days before the renewal.', 'axle-license-tracker' ), $row['name'] ) );
		}
		/* translators: %s: plugin or theme name. */
		Admin\Parts::redirect( $back, 'success', sprintf( __( 'The owner of %s is not asked.', 'axle-license-tracker' ), $row['name'] ) );
	}

	/**
	 * Handles clearing an answer.
	 */
	public function handle_clear(): void {
		check_admin_referer( self::CLEAR );
		$row = $this->row_for_post();
		$this->clear( (string) $row['id'] );

		/**
		 * Fires when a person clears the owner's answer.
		 *
		 * @param array $row Component row.
		 */
		do_action( 'axle_license_tracker_answer_cleared', $row );
		Admin\Parts::redirect( array( 'edit' => $row['id'] ), 'success', __( 'The answer is cleared.', 'axle-license-tracker' ) );
	}

	/**
	 * Handles sending the email now.
	 */
	public function handle_send(): void {
		check_admin_referer( self::SEND );
		$row    = $this->row_for_post();
		$reason = $this->why_not( $row );
		$back   = array( 'edit' => $row['id'] );
		if ( '' !== $reason && 'far' !== $reason && 'asked' !== $reason ) {
			Admin\Parts::redirect( $back, 'error', self::reason_text( $reason ) );
		}
		$ok = $this->send( $row );
		Admin\Parts::redirect( $back, $ok ? 'success' : 'error', $ok ? __( 'The owner was emailed.', 'axle-license-tracker' ) : __( 'The email could not be sent.', 'axle-license-tracker' ) );
	}
}
