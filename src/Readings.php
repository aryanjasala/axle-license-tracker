<?php
/**
 * What an adapter says now, and the last good reading when it says nothing.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker;

use AryanX\Axle\LicenseTracker\Adapters\Adapter;
use AryanX\Axle\LicenseTracker\Adapters\LicenseState;

defined( 'ABSPATH' ) || exit;

/**
 * Some vendors keep their license data in a transient that lives a day. The
 * last good reading stays in the component's record, so a transient that is
 * gone reads as "not checked lately" and never as expired.
 */
final class Readings {

	public const META = '_axle_license_reading';

	/**
	 * Per-component records.
	 *
	 * @var Licenses
	 */
	private Licenses $licenses;

	/**
	 * Good readings of this request, waiting to be saved.
	 *
	 * @var array<string, array>
	 */
	private array $fresh = array();

	/**
	 * Components already reported as unreadable.
	 *
	 * @var array<string, bool>
	 */
	private array $reported = array();

	/**
	 * Sets up the reader.
	 *
	 * @param Licenses $licenses Per-component records.
	 */
	public function __construct( Licenses $licenses ) {
		$this->licenses = $licenses;
	}

	/**
	 * Reads one component with its adapter.
	 *
	 * @param Adapter $adapter   Adapter.
	 * @param array   $component Component.
	 * @return array License state as an array.
	 */
	public function read( Adapter $adapter, array $component ): array {
		$id      = (string) $component['id'];
		$license = $adapter->read( $component )->to_array();

		unset( $this->fresh[ $id ] );
		if ( $license['unreadable'] ) {
			if ( ! isset( $this->reported[ $id ] ) ) {
				$this->reported[ $id ] = true;

				/**
				 * Fires when a vendor's stored license data has a shape the reader does not know.
				 *
				 * @param string $adapter_id Adapter id.
				 * @param array  $component  Component.
				 */
				do_action( 'axle_license_tracker_reading_unreadable', $adapter->id(), $component );
			}
		} elseif ( $license['recall'] ) {
			$license = $this->recall( $adapter, $id, $license );
		} elseif ( 'unknown' !== $license['state'] || '' !== $license['expires'] ) {
			$this->fresh[ $id ] = array(
				'adapter'      => $adapter->id(),
				'state'        => $license['state'],
				'expires'      => $license['expires'],
				'auto_renew'   => $license['auto_renew'],
				'latest'       => $license['latest'],
				'fingerprint'  => $license['fingerprint'],
				'plan'         => $license['plan'],
				'subscription' => $license['subscription'],
				'at'           => time(),
			);
		}

		/**
		 * Filters what an adapter read, before it is used. The answer is checked
		 * again: an unknown state reads as unknown, and a fingerprint that is
		 * not one is dropped.
		 *
		 * @param array  $state      state, expires, checked, stale, fingerprint, latest, auto_renew, seats, seats_used, note, plan, unreadable, recall, subscription.
		 * @param array  $component  Component.
		 * @param string $adapter_id Adapter id.
		 */
		$filtered = array_merge( $license, (array) apply_filters( 'axle_license_tracker_reading', $license, $component, $adapter->id() ) );
		if ( '' !== $filtered['fingerprint'] && ! Fingerprint::is_valid( (string) $filtered['fingerprint'] ) ) {
			$filtered['fingerprint'] = '';
		}

		return ( new LicenseState( $filtered ) )->to_array();
	}

	/**
	 * Saves the good reading of a component, if this request made one.
	 *
	 * @param string $id Component id.
	 */
	public function remember( string $id ): void {
		if ( isset( $this->fresh[ $id ] ) ) {
			$this->licenses->set_meta( $id, self::META, $this->fresh[ $id ] );
			unset( $this->fresh[ $id ] );
		}
	}

	/**
	 * The last good reading in place of "nothing to say".
	 *
	 * @param Adapter $adapter Adapter.
	 * @param string  $id      Component id.
	 * @param array   $license What the adapter said now.
	 * @return array
	 */
	private function recall( Adapter $adapter, string $id, array $license ): array {
		$last = $this->licenses->meta( $id, self::META, null );
		if ( ! is_array( $last ) || ( $last['adapter'] ?? '' ) !== $adapter->id() || ! is_int( $last['at'] ?? null ) ) {
			return $license;
		}

		foreach ( array( 'state', 'expires', 'auto_renew', 'latest', 'plan', 'subscription' ) as $field ) {
			$license[ $field ] = (string) ( $last[ $field ] ?? '' );
		}
		if ( '' === $license['fingerprint'] ) {
			$license['fingerprint'] = (string) ( $last['fingerprint'] ?? '' );
		}
		$license['checked'] = $last['at'];
		$license['stale']   = true;

		// A date that passed after the reading says nothing about today: the license may have renewed.
		if ( 'valid' === $license['state'] && LicenseState::is_past( $license['expires'] ) ) {
			$license['state'] = 'unknown';
			$license['note'] .= ' ' . __( 'The expiry date it gave has passed since.', 'axle-license-tracker' );
		}

		return $license;
	}
}
