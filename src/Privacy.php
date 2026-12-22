<?php
/**
 * Personal data export, erase and the privacy policy text.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker;

defined( 'ABSPATH' ) || exit;

/**
 * License details can hold an owner email and an account email, and record
 * who saved them. The exporter lists the records that hold a person's email
 * or were saved by them; the eraser blanks those emails and forgets who saved.
 */
class Privacy implements Service {

	public const ID = 'axle-license-tracker';

	/**
	 * Per-component records.
	 *
	 * @var Licenses
	 */
	private Licenses $licenses;

	/**
	 * Sets up the privacy tools.
	 *
	 * @param Licenses $licenses Per-component records.
	 */
	public function __construct( Licenses $licenses ) {
		$this->licenses = $licenses;
	}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'add_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'add_eraser' ) );
		add_action( 'admin_init', array( $this, 'policy_text' ) );
	}

	/**
	 * Registers the exporter.
	 *
	 * @param array $exporters Exporters.
	 * @return array
	 */
	public function add_exporter( $exporters ): array {
		$exporters             = (array) $exporters;
		$exporters[ self::ID ] = array(
			'exporter_friendly_name' => __( 'License details', 'axle-license-tracker' ),
			'callback'               => array( $this, 'export' ),
		);

		return $exporters;
	}

	/**
	 * Registers the eraser.
	 *
	 * @param array $erasers Erasers.
	 * @return array
	 */
	public function add_eraser( $erasers ): array {
		$erasers             = (array) $erasers;
		$erasers[ self::ID ] = array(
			'eraser_friendly_name' => __( 'License details', 'axle-license-tracker' ),
			'callback'             => array( $this, 'erase' ),
		);

		return $erasers;
	}

	/**
	 * Exports the records that mention an email address.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page, from 1. Every record fits on one page.
	 * @return array{data: array, done: bool}
	 */
	public function export( $email, $page = 1 ): array {
		unset( $page );
		$data = array();
		foreach ( $this->matches( (string) $email ) as $component => $fields ) {
			$items = array(
				array(
					'name'  => __( 'Component', 'axle-license-tracker' ),
					'value' => $component,
				),
			);
			$names = array(
				'saved_by'       => __( 'Details saved by', 'axle-license-tracker' ),
				'marked_by'      => __( 'Marked as renewed by', 'axle-license-tracker' ),
				'key_changed_by' => __( 'Changed a license key', 'axle-license-tracker' ),
				'owner_email'    => __( 'Owner email', 'axle-license-tracker' ),
				'account_email'  => __( 'Account email', 'axle-license-tracker' ),
			);
			foreach ( $fields as $field ) {
				$items[] = array(
					'name'  => $names[ $field ] ?? $field,
					'value' => in_array( $field, array( 'saved_by', 'marked_by', 'key_changed_by' ), true ) ? (string) $email : (string) $this->licenses->meta( $component, '_axle_license_' . $field, '' ),
				);
			}
			$data[] = array(
				'group_id'    => 'axle-license-tracker',
				'group_label' => __( 'License details', 'axle-license-tracker' ),
				'item_id'     => 'axle-license-' . md5( $component ),
				'data'        => $items,
			);
		}

		return array(
			'data' => $data,
			'done' => true,
		);
	}

	/**
	 * Blanks an email address in license details, and forgets who saved them.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page, from 1.
	 * @return array{items_removed: bool, items_retained: bool, messages: array, done: bool}
	 */
	public function erase( $email, $page = 1 ): array {
		unset( $page );
		$removed = false;
		$user    = get_user_by( 'email', strtolower( trim( (string) $email ) ) );
		foreach ( $this->matches( (string) $email ) as $component => $fields ) {
			foreach ( $fields as $field ) {
				if ( 'key_changed_by' === $field && $user ) {
					// Keep the history of key changes, forget who made them.
					$history = KeyHistory::read( $this->licenses->meta( $component, KeyHistory::META, array() ) );
					foreach ( $history as $index => $entry ) {
						if ( $entry['by'] === (int) $user->ID ) {
							$history[ $index ]['by'] = 0;
						}
					}
					$this->licenses->set_meta( $component, KeyHistory::META, $history );
				} elseif ( 'marked_by' === $field ) {
					// Keep the renewal, forget who marked it.
					$record = MarkRenewed::read( $this->licenses->meta( $component, MarkRenewed::META, null ) );
					if ( $record ) {
						$record['by'] = 0;
						$this->licenses->set_meta( $component, MarkRenewed::META, $record );
					}
				} else {
					$this->licenses->set_meta( $component, '_axle_license_' . $field, null );
				}
				$removed = true;
			}
		}

		return array(
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}

	/**
	 * Records that hold an email, and which fields.
	 *
	 * @param string $email Email address.
	 * @return array<string, string[]> Fields keyed by component id.
	 */
	private function matches( string $email ): array {
		$email   = strtolower( trim( $email ) );
		$user    = '' !== $email ? get_user_by( 'email', $email ) : false;
		$matches = array();
		if ( '' === $email ) {
			return $matches;
		}
		foreach ( array_keys( $this->licenses->all() ) as $component ) {
			$fields = array();
			foreach ( array( 'owner_email', 'account_email' ) as $field ) {
				if ( strtolower( (string) $this->licenses->meta( $component, '_axle_license_' . $field, '' ) ) === $email ) {
					$fields[] = $field;
				}
			}
			if ( $user && (int) $this->licenses->meta( $component, '_axle_license_saved_by', 0 ) === (int) $user->ID ) {
				$fields[] = 'saved_by';
			}
			$marked = $user ? MarkRenewed::read( $this->licenses->meta( $component, MarkRenewed::META, null ) ) : null;
			if ( $user && $marked && $marked['by'] === (int) $user->ID ) {
				$fields[] = 'marked_by';
			}
			if ( $user ) {
				foreach ( KeyHistory::read( $this->licenses->meta( $component, KeyHistory::META, array() ) ) as $entry ) {
					if ( $entry['by'] === (int) $user->ID ) {
						$fields[] = 'key_changed_by';
						break;
					}
				}
			}
			if ( $fields ) {
				$matches[ (string) $component ] = $fields;
			}
		}

		return $matches;
	}

	/**
	 * Suggested text for Settings > Privacy.
	 */
	public function policy_text(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		wp_add_privacy_policy_content(
			'Axle License Tracker',
			wp_kses_post(
				'<p>' . __( 'Administrators can note who owns each premium plugin or theme license, with an owner email and the email of the vendor account. These are kept with the license details on this site, together with the user who last saved them, the user who marked a license as renewed, and the user who changed a license key and when (as key fingerprints, never the key), and are used to send renewal reminders. License keys are never stored, only a short fingerprint.', 'axle-license-tracker' ) . '</p><p>' . __( 'If you turn on the hub, this site fetches the license report of each site you add, once a day, with the application password you gave it. The report holds product names, license states, renewal dates, costs and key fingerprints, and no email addresses. Passwords are stored encrypted on this site. If you turn on the calendar feed, anyone who has its secret link can read renewal dates and costs. Nothing else is sent to other services.', 'axle-license-tracker' ) . '</p>'
			)
		);

		wp_add_privacy_policy_content(
			'Axle License Tracker',
			wp_kses_post( '<p>' . __( 'If an administrator turns on "Ask the owner" for a license, the owner email entered for it receives one email before the renewal, with a private link that works once. The answer, to renew or to let it lapse, is saved with the license together with its date, and not the address it came from.', 'axle-license-tracker' ) . '</p>' )
		);
	}
}
