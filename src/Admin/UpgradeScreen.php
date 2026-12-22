<?php
/**
 * Plugins > Licenses > Upgrade: which premium plugins cannot follow a PHP or WordPress upgrade.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker\Admin;

use AryanX\Axle\LicenseTracker\Download;
use AryanX\Axle\LicenseTracker\Readiness;
use AryanX\Axle\LicenseTracker\Request;
use AryanX\Axle\LicenseTracker\Service;

defined( 'ABSPATH' ) || exit;

/**
 * The upgrade tab: pick the PHP and WordPress version you are moving to, see
 * the premium plugins whose license has lapsed and whether they look able to
 * run there, and download the list as CSV for a client.
 */
class UpgradeScreen implements Service {

	public const EXPORT = 'axle_license_tracker_upgrade_export';

	/**
	 * The check.
	 *
	 * @var Readiness
	 */
	private Readiness $readiness;

	/**
	 * Sets up the tab.
	 *
	 * @param Readiness $readiness The check.
	 */
	public function __construct( Readiness $readiness ) {
		$this->readiness = $readiness;
	}

	/**
	 * Adds the handler.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::EXPORT, array( $this, 'handle_export' ) );
	}

	/**
	 * The targets chosen in the request.
	 *
	 * @return array{php: string, wp: string}
	 */
	private function targets(): array {
		return Readiness::targets( Request::text( 'php' ), Request::text( 'wp' ) );
	}

	/**
	 * Prints the tab.
	 */
	public function render(): void {
		$target = $this->targets();
		$result = $this->readiness->build( $target['php'], $target['wp'] );

		echo '<p class="axle-intro">' . esc_html__( 'Before you move to a newer PHP or WordPress, see which premium plugins are stuck on their version because the license lapsed, and which of those look unable to run on the new one. Plugins with a valid license can still be updated, so they are listed last.', 'axle-license-tracker' ) . '</p>';

		echo '<section class="axle-card axle-license-upgrade"><h2 class="axle-card__title">' . esc_html__( 'Moving to', 'axle-license-tracker' ) . '</h2>';
		printf( '<form method="get" class="axle-license-upgrade-form"><input type="hidden" name="page" value="%s"><input type="hidden" name="tab" value="upgrade">', esc_attr( Page::SLUG ) );
		printf( '<label for="axle-license-upgrade-php">%s</label> <input type="text" id="axle-license-upgrade-php" name="php" value="%s" class="small-text" inputmode="decimal" pattern="[0-9]+\.[0-9]+"> ', esc_html__( 'PHP', 'axle-license-tracker' ), esc_attr( $target['php'] ) );
		printf( '<label for="axle-license-upgrade-wp">%s</label> <input type="text" id="axle-license-upgrade-wp" name="wp" value="%s" class="small-text" inputmode="decimal"> ', esc_html__( 'WordPress', 'axle-license-tracker' ), esc_attr( '0' === $target['wp'] ? '' : $target['wp'] ) );
		printf( '<button type="submit" class="button">%s</button> ', esc_html__( 'Check', 'axle-license-tracker' ) );
		$url = wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::EXPORT,
					'php'    => $target['php'],
					'wp'     => $target['wp'],
				),
				admin_url( 'admin-post.php' )
			),
			self::EXPORT
		);
		printf( '<a class="button" href="%s">%s</a></form>', esc_url( $url ), esc_html__( 'Download CSV', 'axle-license-tracker' ) );
		echo '</section>';

		if ( ! $result['rows'] ) {
			echo '<div class="axle-empty axle-license-empty"><p>' . esc_html__( 'No premium plugins to check.', 'axle-license-tracker' ) . '</p></div>';
			return;
		}
		if ( $result['unscanned'] > 0 ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html(
				sprintf(
					/* translators: %d: number of plugins. */
					_n( '%d plugin was not read in time. Reload this page to read it.', '%d plugins were not read in time. Reload this page to read them.', $result['unscanned'], 'axle-license-tracker' ),
					$result['unscanned']
				)
			) . '</p></div>';
		}

		echo '<div class="axle-scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'Premium plugins and whether they can follow the upgrade', 'axle-license-tracker' ) . '"><table class="widefat striped axle-license-upgrade-table"><caption class="screen-reader-text">' . esc_html__( 'Premium plugins and whether they can follow the upgrade', 'axle-license-tracker' ) . '</caption><thead><tr>';
		foreach ( array( __( 'Plugin', 'axle-license-tracker' ), __( 'License', 'axle-license-tracker' ), __( 'Declares', 'axle-license-tracker' ), __( 'What was found', 'axle-license-tracker' ), __( 'Verdict', 'axle-license-tracker' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $result['rows'] as $row ) {
			$tone = array(
				'not-ready' => 'error',
				'stuck'     => 'warning',
				'ready'     => 'good',
			)[ $row['verdict'] ] ?? 'neutral';
			$says = array();
			if ( '' !== $row['php'] ) {
				/* translators: %s: PHP version. */
				$says[] = sprintf( __( 'Requires PHP %s', 'axle-license-tracker' ), $row['php'] );
			}
			if ( '' !== $row['wp'] ) {
				/* translators: %s: WordPress version. */
				$says[] = sprintf( __( 'Requires WordPress %s', 'axle-license-tracker' ), $row['wp'] );
			}
			if ( '' !== $row['tested'] ) {
				/* translators: %s: WordPress version. */
				$says[] = sprintf( __( 'Tested up to %s', 'axle-license-tracker' ), $row['tested'] );
			}
			echo '<tr><th scope="row"><a href="' . esc_url( Page::url( array( 'edit' => $row['id'] ) ) ) . '">' . esc_html( $row['name'] ) . '</a> <span class="description">' . esc_html( $row['version'] ) . '</span></th>';
			echo '<td>' . esc_html( '' === $row['stuck'] ? __( 'Active', 'axle-license-tracker' ) : self::stuck_text( $row['stuck'] ) ) . '</td>';
			echo '<td>' . ( $says ? esc_html( implode( '. ', $says ) ) : '<span class="description">' . esc_html__( 'Nothing declared', 'axle-license-tracker' ) . '</span>' ) . '</td>';
			echo '<td>';
			if ( ! $row['scanned'] ) {
				echo '<span class="description">' . esc_html__( 'Not read yet', 'axle-license-tracker' ) . '</span>';
			} elseif ( $row['signals'] ) {
				echo '<ul class="ul-disc">';
				foreach ( $row['signals'] as $signal ) {
					echo '<li>' . esc_html( $signal ) . '</li>';
				}
				echo '</ul>';
			} else {
				echo '<span class="description">' . esc_html__( 'Nothing found', 'axle-license-tracker' ) . '</span>';
			}
			echo '</td>';
			echo '<td><span class="axle-badge axle-badge--' . esc_attr( $tone ) . '">' . esc_html( Readiness::verdict_text( $row['verdict'] ) ) . '</span></td></tr>';
		}
		echo '</tbody></table></div>';
		echo '<p class="description">' . esc_html__( 'The code check reads each plugin\'s PHP files for functions and syntax that newer PHP removed or deprecated. It finds signs, not proof: it does not run anything, and it cannot see problems that only show at run time.', 'axle-license-tracker' ) . '</p>';
	}

	/**
	 * Why a plugin is stuck, in words.
	 *
	 * @param string $stuck expired, invalid or blocked.
	 * @return string
	 */
	public static function stuck_text( string $stuck ): string {
		$texts = array(
			'expired' => __( 'Expired', 'axle-license-tracker' ),
			'invalid' => __( 'Not valid', 'axle-license-tracker' ),
			'blocked' => __( 'Update blocked', 'axle-license-tracker' ),
		);

		return $texts[ $stuck ] ?? '';
	}

	/**
	 * The CSV download.
	 */
	public function handle_export(): void {
		Parts::require_capability();
		check_admin_referer( self::EXPORT );

		$target = $this->targets();
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="upgrade-check-' . sanitize_title( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) . '-' . gmdate( 'Y-m-d' ) . '.csv"' );
		Download::send( Readiness::csv( $this->readiness->build( $target['php'], $target['wp'] ) ) );
		exit;
	}
}
