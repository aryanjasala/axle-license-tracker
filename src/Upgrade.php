<?php
/**
 * One-time moves of stored data.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker;

defined( 'ABSPATH' ) || exit;

/**
 * One-time steps, once per site, recorded as a version number:
 *
 * 1. Before WordPress.org review, the per-component records were
 *    `alc_license` posts with `_alc_` meta. This moves them to the
 *    `axle_license_record` post type and the `_axle_license_` meta prefix.
 *    The move can be repeated safely: it only touches posts of the old type
 *    and their old meta keys, and the version is written only when no old
 *    post is left.
 * 2. Network activation added the License reporter role to the main site
 *    only. Each site of a network adds it on its first load.
 */
final class Upgrade {

	public const VERSION_OPTION = 'axle_license_tracker_db_version';
	public const VERSION        = 2;

	public const OLD_POST_TYPE   = 'alc_license';
	public const OLD_META_PREFIX = '_alc_';
	public const NEW_META_PREFIX = '_axle_license_';

	/**
	 * Old posts moved per request.
	 */
	private const BATCH = 500;

	/**
	 * Runs the moves when the stored version is behind.
	 */
	public static function maybe_run(): void {
		$version = (int) get_option( self::VERSION_OPTION, 0 );
		if ( $version >= self::VERSION ) {
			return;
		}

		if ( $version < 1 && ! self::move_records() ) {
			return;
		}
		// Version 2.
		if ( is_multisite() ) {
			Lifecycle::add_role();
		}
		update_option( self::VERSION_OPTION, self::VERSION, true );
	}

	/**
	 * Moves a batch of old records to the new post type and meta prefix.
	 *
	 * @return bool Whether no old record is left.
	 */
	public static function move_records(): bool {
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off migration of this plugin's own rows.
		$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s ORDER BY ID ASC LIMIT %d", self::OLD_POST_TYPE, self::BATCH ) ) );
		if ( ! $ids ) {
			return true;
		}

		$in = implode( ',', $ids );

		// Meta first: a post is only moved once its keys carry the new prefix.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One-off migration; $in is a list of integers.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->postmeta} SET meta_key = CONCAT( %s, SUBSTRING( meta_key, %d ) ) WHERE post_id IN ( {$in} ) AND meta_key LIKE %s",
				self::NEW_META_PREFIX,
				strlen( self::OLD_META_PREFIX ) + 1,
				$wpdb->esc_like( self::OLD_META_PREFIX ) . '%'
			)
		);
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_type = %s WHERE ID IN ( {$in} )", Licenses::POST_TYPE ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		foreach ( $ids as $id ) {
			clean_post_cache( $id );
		}

		return count( $ids ) < self::BATCH;
	}
}
