<?php
/**
 * The license report: one JSON shape for WP-CLI and exports, and a smaller one for REST.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the report. It never contains a license key, only fingerprints, and
 * leaves email addresses out unless asked (the admin's own export).
 */
class Report {

	/**
	 * Fields of each component in the report.
	 */
	public const FIELDS = array( 'id', 'kind', 'name', 'version', 'active', 'type', 'vendor', 'sdk', 'source', 'state', 'state_note', 'as_of', 'stale', 'expires', 'latest', 'risk', 'risk_signals', 'renewal', 'days_left', 'cycle', 'cost', 'currency', 'auto_renew', 'seats', 'seats_used', 'plan', 'purchase_source', 'owner', 'fingerprint', 'ignored', 'sources', 'cost_shared' );

	/**
	 * Fields of each component a hub may read over REST: what the license is, its
	 * state, renewal date, cost and key fingerprint. Never a key, a person, a note
	 * or a server detail.
	 */
	public const REMOTE_FIELDS = array( 'id', 'kind', 'name', 'version', 'type', 'vendor', 'state', 'risk', 'expires', 'renewal', 'days_left', 'cycle', 'cost', 'currency', 'auto_renew', 'seats', 'seats_used', 'fingerprint', 'ignored', 'cost_shared' );

	/**
	 * Extra fields in the admin's own export.
	 */
	public const PRIVATE_FIELDS = array( 'owner_email', 'account_url', 'account_email', 'invoice_url', 'notes', 'ignore_note' );

	/**
	 * Rows and totals.
	 *
	 * @var Tracker
	 */
	private Tracker $tracker;

	/**
	 * Sets up the report.
	 *
	 * @param Tracker $tracker Rows and totals.
	 */
	public function __construct( Tracker $tracker ) {
		$this->tracker = $tracker;
	}

	/**
	 * The report.
	 *
	 * @param bool $all     Every component, not only tracked ones.
	 * @param bool $full Include emails, URLs and notes (the admin's own export).
	 * @return array
	 */
	public function build( bool $all = false, bool $full = false ): array {
		$rows   = $all ? $this->tracker->rows() : $this->tracker->tracked();
		$totals = Tracker::totals( $rows );

		$report = array(
			'site'       => home_url( '/' ),
			'name'       => get_bloginfo( 'name' ),
			'generated'  => gmdate( 'c' ),
			'plugin'     => VERSION,
			'totals'     => $totals,
			'components' => array_values(
				array_map(
					static function ( array $row ) use ( $full ): array {
						return self::component( $row, $full );
					},
					$rows
				)
			),
		);

		/**
		 * Filters the license report before it is served or exported.
		 *
		 * @param array $report  site, name, generated, plugin, totals and components.
		 * @param bool  $full Whether emails, URLs and notes are included.
		 */
		return (array) apply_filters( 'axle_license_tracker_report', $report, $full );
	}

	/**
	 * The report a hub reads over REST: the same totals, and only REMOTE_FIELDS
	 * for each component. The fields are cut after the report filter runs, so a
	 * filter cannot add anything else to this answer.
	 *
	 * @return array site, name, generated, plugin, totals and components.
	 */
	public function remote(): array {
		$report     = $this->build();
		$components = array();
		foreach ( (array) ( $report['components'] ?? array() ) as $component ) {
			if ( is_array( $component ) ) {
				$components[] = array_intersect_key( $component, array_flip( self::REMOTE_FIELDS ) );
			}
		}

		return array(
			'site'       => (string) ( $report['site'] ?? '' ),
			'name'       => (string) ( $report['name'] ?? '' ),
			'generated'  => (string) ( $report['generated'] ?? '' ),
			'plugin'     => (string) ( $report['plugin'] ?? '' ),
			'totals'     => (array) ( $report['totals'] ?? array() ),
			'components' => $components,
		);
	}

	/**
	 * One row as a report entry.
	 *
	 * @param array $row     Row.
	 * @param bool  $full Include emails, URLs and notes.
	 * @return array
	 */
	public static function component( array $row, bool $full = false ): array {
		$entry = array();
		foreach ( $full ? array_merge( self::FIELDS, self::PRIVATE_FIELDS ) : self::FIELDS as $field ) {
			$entry[ $field ] = $row[ $field ] ?? null;
		}
		$entry['as_of'] = gmdate( 'c', (int) $row['as_of'] );

		if ( ! $full ) {
			$entry = self::redact( $entry );
		}

		return $entry;
	}

	/**
	 * Rows that renew within some days, or are already expired, soonest first.
	 *
	 * @param array<string, array> $rows Rows.
	 * @param int                  $days Days ahead.
	 * @return array[] Report entries.
	 */
	public static function expiring( array $rows, int $days ): array {
		$days = max( 0, min( 365, $days ) );
		$list = array_filter(
			$rows,
			static function ( array $row ) use ( $days ): bool {
				return ! $row['ignored'] && ( 'expired' === $row['state'] || ( null !== $row['days_left'] && $row['days_left'] >= 0 && $row['days_left'] <= $days ) );
			}
		);
		usort(
			$list,
			static function ( array $a, array $b ): int {
				return ( $a['days_left'] ?? -1 ) <=> ( $b['days_left'] ?? -1 );
			}
		);

		return array_map( array( self::class, 'component' ), $list );
	}

	/**
	 * Takes out of a report entry what a License reporter must not see: an email
	 * address in a free-text field, and any server path or address inside a note.
	 *
	 * @param array $entry Report entry.
	 * @return array
	 */
	public static function redact( array $entry ): array {
		foreach ( array( 'owner', 'plan', 'purchase_source', 'vendor', 'state_note' ) as $field ) {
			if ( ! isset( $entry[ $field ] ) || ! is_string( $entry[ $field ] ) ) {
				continue;
			}
			$text            = preg_replace( '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', '', $entry[ $field ] );
			$text            = preg_replace( '#(?:[A-Za-z]:)?[\\/](?:[\w.\-]+[\\/])+[\w.\-]*#', '', (string) $text );
			$entry[ $field ] = substr( trim( (string) $text ), 0, 300 );
		}

		return $entry;
	}
}
