<?php
/**
 * Read-only query arguments of a screen.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Reads query arguments that only choose what a screen shows: the tab, the
 * filters, the page number, which notice to print. They never change data, so
 * they carry no nonce. Every handler that changes data checks its own nonce
 * with check_admin_referer() and the capability instead, and does not use this.
 */
final class Request {

	/**
	 * A query argument as plain text, unslashed and sanitized.
	 *
	 * @param string $key Argument name.
	 * @return string An empty string when it is missing or not a string.
	 */
	public static function text( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view state, see the class comment.
		if ( ! isset( $_GET[ $key ] ) || ! is_string( $_GET[ $key ] ) ) {
			return '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view state, see the class comment.
		return sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
	}

	/**
	 * A query argument as a key: lowercase letters, digits, dashes and underscores.
	 *
	 * @param string $key Argument name.
	 * @return string
	 */
	public static function key( string $key ): string {
		return sanitize_key( self::text( $key ) );
	}
}
