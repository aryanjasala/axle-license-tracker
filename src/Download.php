<?php
/**
 * File downloads that are not HTML.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Sends the body of a CSV or iCalendar file as it is. HTML escaping would
 * corrupt these formats, so each one is escaped for its own format where it
 * is built (Export::line() for CSV, Calendar::render() for RFC 5545), and the
 * caller has already sent its own Content-Type. This adds nosniff, so a
 * browser never reads the file as HTML.
 */
final class Download {

	/**
	 * Writes a file body to the response.
	 *
	 * @param string $body The file, already escaped for its format.
	 */
	public static function send( string $body ): void {
		if ( ! headers_sent() ) {
			header( 'X-Content-Type-Options: nosniff' );
		}
		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents -- php://output is the response, not a file on disk.
		file_put_contents( 'php://output', $body );
	}

	/**
	 * Whether the server compresses the response, which makes a Content-Length header wrong.
	 *
	 * @return bool
	 */
	public static function compressing(): bool {
		$value = strtolower( (string) ini_get( 'zlib.output_compression' ) );

		return '' !== $value && ! in_array( $value, array( '0', 'off', 'false', 'no' ), true );
	}

	/**
	 * Drops output buffers other code opened, so a big file is streamed as it is.
	 */
	public static function prepare_stream(): void {
		while ( ob_get_level() > 0 && @ob_end_clean() ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Same loop as core's export: a buffer that refuses to close ends it.
			continue;
		}
	}

	/**
	 * Streams a file on disk to the response, without reading it into memory.
	 *
	 * @param string $path File.
	 */
	public static function send_file( string $path ): void {
		if ( ! headers_sent() ) {
			header( 'X-Content-Type-Options: nosniff' );
		}
		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_copy, WordPress.WP.AlternativeFunctions.file_system_operations_copy -- php://output is the response.
		copy( $path, 'php://output' );
	}
}
