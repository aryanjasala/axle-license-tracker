<?php
/**
 * Plugins > Licenses.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker\Admin;

use AryanX\Axle\LicenseTracker\Capability;
use AryanX\Axle\LicenseTracker\Details;
use AryanX\Axle\LicenseTracker\Download;
use AryanX\Axle\LicenseTracker\Export;
use AryanX\Axle\LicenseTracker\Forecast;
use AryanX\Axle\LicenseTracker\Format;
use AryanX\Axle\LicenseTracker\Hub\Hub;
use AryanX\Axle\LicenseTracker\MarkRenewed;
use AryanX\Axle\LicenseTracker\Messages;
use AryanX\Axle\LicenseTracker\Request;
use AryanX\Axle\LicenseTracker\Service;
use AryanX\Axle\LicenseTracker\Settings;
use AryanX\Axle\LicenseTracker\Tracker;

use const AryanX\Axle\LicenseTracker\PLUGIN_FILE;
use const AryanX\Axle\LicenseTracker\VERSION;

defined( 'ABSPATH' ) || exit;

/**
 * The license screen: summary tiles, the table with filters and row actions,
 * the edit details panel and the settings tab. Every change goes through
 * admin-post.php with a nonce and the capability check.
 */
class Page implements Service {

	public const SLUG = 'axle-license-tracker';

	public const STEPS_META = 'axle_license_tracker_steps_dismissed';

	/**
	 * Rows.
	 *
	 * @var Tracker
	 */
	private Tracker $tracker;

	/**
	 * Manual details.
	 *
	 * @var Details
	 */
	private Details $details;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Exports.
	 *
	 * @var Export
	 */
	private Export $export;

	/**
	 * The hub.
	 *
	 * @var Hub
	 */
	private Hub $hub;

	/**
	 * The Sites tab.
	 *
	 * @var HubScreen
	 */
	private HubScreen $hub_screen;

	/**
	 * The Costs tab.
	 *
	 * @var CostsScreen
	 */
	private CostsScreen $costs_screen;

	/**
	 * The Upgrade tab.
	 *
	 * @var UpgradeScreen|null
	 */
	private ?UpgradeScreen $upgrade_screen;

	/**
	 * Sets up the screen.
	 *
	 * @param Tracker            $tracker      Rows.
	 * @param Details            $details      Manual details.
	 * @param Settings           $settings     Settings.
	 * @param Export             $export       Exports.
	 * @param Hub                $hub          The hub.
	 * @param HubScreen          $hub_screen   The Sites tab.
	 * @param CostsScreen        $costs_screen The Costs tab.
	 * @param UpgradeScreen|null $upgrade_screen The Upgrade tab.
	 */
	public function __construct( Tracker $tracker, Details $details, Settings $settings, Export $export, Hub $hub, HubScreen $hub_screen, CostsScreen $costs_screen, ?UpgradeScreen $upgrade_screen = null ) {
		$this->tracker        = $tracker;
		$this->details        = $details;
		$this->settings       = $settings;
		$this->export         = $export;
		$this->hub            = $hub;
		$this->hub_screen     = $hub_screen;
		$this->costs_screen   = $costs_screen;
		$this->upgrade_screen = $upgrade_screen;
	}

	/**
	 * Adds the menu, the handlers and the assets.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_post_axle_license_tracker_recheck', array( $this, 'handle_recheck' ) );
		add_action( 'admin_post_axle_license_tracker_save', array( $this, 'handle_save' ) );
		add_action( 'admin_post_axle_license_tracker_ignore', array( $this, 'handle_ignore' ) );
		add_action( 'admin_post_axle_license_tracker_settings', array( $this, 'handle_settings' ) );
		add_action( 'admin_post_axle_license_tracker_export', array( $this, 'handle_export' ) );
		add_action( 'admin_post_axle_license_tracker_dismiss_steps', array( $this, 'handle_dismiss_steps' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( PLUGIN_FILE ), array( $this, 'action_links' ) );
	}

	/**
	 * URL of the screen.
	 *
	 * @param array $args Extra query arguments.
	 * @return string
	 */
	public static function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'plugins.php' ) );
	}

	/**
	 * Adds Plugins > Licenses.
	 */
	public function menu(): void {
		$hook = add_plugins_page(
			__( 'Licenses', 'axle-license-tracker' ),
			__( 'Licenses', 'axle-license-tracker' ),
			Capability::manage(),
			self::SLUG,
			array( $this, 'render' )
		);
		if ( $hook ) {
			add_action( 'load-' . $hook, array( $this, 'help' ) );
		}
	}

	/**
	 * The Help tab: an Overview, and one short tab for each job of the screen that is showing.
	 */
	public function help(): void {
		$tab  = Request::key( 'tab' );
		$edit = '' !== Request::text( 'edit' );

		$tabs = array(
			array(
				'id'      => 'overview',
				'title'   => __( 'Overview', 'axle-license-tracker' ),
				'content' => '<p>' . esc_html__( 'This screen shows which premium plugins and themes need a license, what state each license is in, and when each one renews. It reads the license data your plugins already store. It never sends a license key anywhere and never uses a seat.', 'axle-license-tracker' ) . '</p><p>' . esc_html__( 'Use the tabs for the cost of the next 12 months, for the licenses of other sites, and for reminder settings.', 'axle-license-tracker' ) . '</p>',
			),
		);

		if ( $edit ) {
			$tabs[] = array(
				'id'      => 'details',
				'title'   => __( 'Editing details', 'axle-license-tracker' ),
				'content' => '<p>' . esc_html__( 'Add what detection cannot know: the renewal date, the cost, who owns the license and who gets reminders. What you enter wins over what was detected. Leave a field empty to use the detected value.', 'axle-license-tracker' ) . '</p><p>' . esc_html__( 'Costs are saved in the currency you choose and are never converted.', 'axle-license-tracker' ) . '</p><p>' . esc_html__( 'After you renew, use Mark as renewed. A renewal date you entered moves on by one cycle, and Undo puts it back. If the site still sees the license as expired or its update as blocked two days later, this screen says why and which vendor screen checks it again.', 'axle-license-tracker' ) . '</p>',
			);
		} elseif ( 'costs' === $tab ) {
			$tabs[] = array(
				'id'      => 'costs',
				'title'   => __( 'Twelve-month costs', 'axle-license-tracker' ),
				'content' => '<p>' . esc_html__( 'Each license with a renewal date, a cost and a currency is placed in the month it renews. A monthly license counts every month. Totals are kept per currency and are never converted.', 'axle-license-tracker' ) . '</p><p>' . esc_html__( 'Items that cannot be added up, such as one without a cost, are listed under the table so nothing is hidden.', 'axle-license-tracker' ) . '</p>',
			);
			$tabs[] = array(
				'id'      => 'calendar',
				'title'   => __( 'Calendar feed', 'axle-license-tracker' ),
				'content' => '<p>' . esc_html__( 'The feed is a private link your calendar app can subscribe to. It lists renewal dates with the product, vendor and cost. It never contains keys or fingerprints.', 'axle-license-tracker' ) . '</p><p>' . esc_html__( 'Anyone with the link can read it. If the link leaks, make a new one: the old one stops working at once.', 'axle-license-tracker' ) . '</p>',
			);
		} elseif ( 'upgrade' === $tab ) {
			$tabs[] = array(
				'id'      => 'upgrade',
				'title'   => __( 'Before an upgrade', 'axle-license-tracker' ),
				'content' => '<p>' . esc_html__( 'Choose the PHP and WordPress version you are moving to. The list shows premium plugins whose license is expired, not valid or whose update is blocked: they cannot get a fix. Of those, the ones that declare a newer requirement or use code the new PHP removed are marked "Stuck and not ready".', 'axle-license-tracker' ) . '</p><p>' . esc_html__( 'The code check only reads files. It never runs a plugin.', 'axle-license-tracker' ) . '</p>',
			);
		} elseif ( 'sites' === $tab ) {
			$tabs[] = array(
				'id'      => 'hub',
				'title'   => __( 'The hub', 'axle-license-tracker' ),
				'content' => '<p>' . esc_html__( 'The hub reads the license report of each site you add, about once a day, and shows everything together. It only reads. It never changes anything on those sites.', 'axle-license-tracker' ) . '</p><p>' . esc_html__( 'A site that cannot be reached is tried again later and later. Its row says why, and what to do.', 'axle-license-tracker' ) . '</p>',
			);
			$tabs[] = array(
				'id'      => 'logins',
				'title'   => __( 'Logins and safety', 'axle-license-tracker' ),
				'content' => '<p>' . esc_html__( 'Each site needs a user with the License reporter role and an application password. The role can read the report and nothing else.', 'axle-license-tracker' ) . '</p><p>' . esc_html__( 'Passwords are stored encrypted with a key made from this site\'s salts and are never shown again. Only https addresses are allowed, and not addresses inside a private network.', 'axle-license-tracker' ) . '</p>',
			);
		} elseif ( 'settings' === $tab ) {
			$tabs[] = array(
				'id'      => 'reminders',
				'title'   => __( 'Reminders', 'axle-license-tracker' ),
				'content' => '<p>' . esc_html__( 'Choose how many days before a renewal an email goes out. Each reminder is sent once. Leave the days empty to send no renewal reminders.', 'axle-license-tracker' ) . '</p><p>' . esc_html__( 'Each person gets their own email. The owner email of a license gets the emails for that license. On a client\'s site, turn off the site admin copy so the client does not get every cost.', 'axle-license-tracker' ) . '</p><p>' . esc_html__( 'You can also be emailed when a license expires or an update is blocked, and get a monthly digest.', 'axle-license-tracker' ) . '</p>',
			);
		} else {
			$tabs[] = array(
				'id'      => 'states',
				'title'   => __( 'License states', 'axle-license-tracker' ),
				'content' => '<p>' . esc_html__( 'Valid means the vendor says the license is active. Expiring means it renews within your reminder window. Expired, invalid and no key mean updates are probably not arriving.', 'axle-license-tracker' ) . '</p><p>' . esc_html__( 'Each state says how old that information is. Unknown means no reader knows that vendor, so add the renewal date by hand.', 'axle-license-tracker' ) . '</p>',
			);
			$tabs[] = array(
				'id'      => 'risk',
				'title'   => __( 'Update risk', 'axle-license-tracker' ),
				'content' => '<p>' . esc_html__( 'Update blocked means a newer version exists but this site cannot download it. At risk means the vendor knows a newer version the site is not offered, or the updater has been silent for 30 days. Watch means the version has not changed for 180 days.', 'axle-license-tracker' ) . '</p>',
			);
			$tabs[] = array(
				'id'      => 'export',
				'title'   => __( 'Export and ignore', 'axle-license-tracker' ),
				'content' => '<p>' . esc_html__( 'Download the list as CSV or JSON. License keys are never included, only a fingerprint.', 'axle-license-tracker' ) . '</p><p>' . esc_html__( 'Ignore a component that needs no license. It stays in the list but gets no reminders and does not count in the totals. You can stop ignoring it at any time.', 'axle-license-tracker' ) . '</p>',
			);
		}

		AxleUi::help_tabs( $tabs );
	}

	/**
	 * Adds a Licenses link on the Plugins screen.
	 *
	 * @param array $links Action links.
	 * @return array
	 */
	public function action_links( $links ): array {
		$links = (array) $links;
		if ( Capability::can_manage() ) {
			array_unshift( $links, sprintf( '<a href="%s">%s</a>', esc_url( self::url() ), esc_html__( 'Licenses', 'axle-license-tracker' ) ) );
		}

		return $links;
	}

	/**
	 * Loads the screen's CSS and JavaScript, and the pill styles on Plugins, Themes and the Dashboard.
	 *
	 * @param string $hook Screen hook.
	 */
	public function assets( $hook ): void {
		$hook = (string) $hook;
		if ( ! in_array( $hook, array( 'plugins_page_' . self::SLUG, 'plugins.php', 'themes.php', 'index.php' ), true ) ) {
			return;
		}

		$url = plugins_url( 'assets/', PLUGIN_FILE );
		AxleUi::enqueue();
		wp_enqueue_style( 'axle-license-tracker', $url . 'admin.css', array( AxleUi::HANDLE ), VERSION );
		if ( 'plugins_page_' . self::SLUG !== $hook ) {
			return;
		}

		wp_enqueue_script( 'axle-license-tracker', $url . 'admin.js', array( 'wp-hooks', 'wp-a11y' ), VERSION, true );
		$saved = null;
		if ( 'saved' === Request::key( 'axle_license_notice' ) && '' !== Request::text( 'edit' ) ) {
			$component = Request::text( 'edit' );
			$row       = $this->tracker->row( $component );
			if ( $row ) {
				$saved = array(
					'component' => $component,
					'fields'    => \AryanX\Axle\LicenseTracker\Report::component( $row ),
				);
			}
		}
		wp_localize_script(
			'axle-license-tracker',
			'axleLicenseTracker',
			array(
				'saved'  => $saved,
				'locale' => str_replace( '_', '-', get_user_locale() ),
				'i18n'   => array(
					'copied'     => __( 'Link copied.', 'axle-license-tracker' ),
					'copyFailed' => __( 'Could not copy. Select the link and copy it by hand.', 'axle-license-tracker' ),
				),
			)
		);
	}

	/**
	 * Prints the screen.
	 */
	public function render(): void {
		if ( ! Capability::can_manage() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to see licenses.', 'axle-license-tracker' ), 403 );
		}

		$tab  = Request::key( 'tab' );
		$edit = Request::text( 'edit' );

		echo '<div class="wrap axle-ui axle-license-wrap">';
		if ( '' !== $edit ) {
			$this->render_edit( $edit );
		} elseif ( 'settings' === $tab ) {
			$this->render_header( 'settings' );
			$this->render_settings();
		} elseif ( 'costs' === $tab ) {
			$this->render_header( 'costs' );
			$this->costs_screen->render();
		} elseif ( 'upgrade' === $tab && $this->upgrade_screen ) {
			$this->render_header( 'upgrade' );
			$this->upgrade_screen->render();
		} elseif ( 'sites' === $tab ) {
			$this->render_header( 'sites' );
			$this->hub_screen->render();
		} else {
			// Records and the stored state follow what is installed now.
			$this->tracker->sync();
			$this->render_header( 'licenses' );
			$this->render_list();
		}
		AxleUi::footer();
		echo '</div>';
	}

	/**
	 * Title, notice and tabs.
	 *
	 * @param string $current licenses, costs, upgrade, sites or settings.
	 */
	private function render_header( string $current ): void {
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Licenses', 'axle-license-tracker' ) . '</h1>';
		if ( 'licenses' === $current ) {
			$totals = Tracker::totals( $this->tracker->tracked() );
			$alerts = (int) $totals['expired'] + (int) $totals['at_risk'] + (int) $totals['missing'];
			if ( $alerts > 0 ) {
				/* translators: %d: number of licenses that need a look. */
				echo '<span class="axle-status"><span class="axle-badge axle-badge--' . ( $totals['expired'] > 0 ? 'error' : 'warning' ) . '">' . esc_html( sprintf( _n( '%d needs a look', '%d need a look', $alerts, 'axle-license-tracker' ), $alerts ) ) . '</span></span>';
			} elseif ( $totals['premium'] > 0 ) {
				echo '<span class="axle-status"><span class="axle-badge axle-badge--good">' . esc_html__( 'All licenses fine', 'axle-license-tracker' ) . '</span></span>';
			}
			printf( '<form method="post" action="%s" class="axle-license-inline-form"><input type="hidden" name="action" value="axle_license_tracker_recheck">', esc_url( admin_url( 'admin-post.php' ) ) );
			Parts::nonce( 'axle_license_tracker_recheck' );
			printf( '<button type="submit" class="page-title-action">%s</button></form>', esc_html__( 'Check again', 'axle-license-tracker' ) );
		}
		echo '<hr class="wp-header-end">';
		$this->render_notice();

		echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__( 'License screens', 'axle-license-tracker' ) . '">';
		foreach ( array(
			'licenses' => array( __( 'Licenses', 'axle-license-tracker' ), self::url() ),
			'costs'    => array( __( 'Costs', 'axle-license-tracker' ), self::url( array( 'tab' => 'costs' ) ) ),
			'upgrade'  => array( __( 'Upgrade', 'axle-license-tracker' ), self::url( array( 'tab' => 'upgrade' ) ) ),
			'sites'    => array( __( 'Sites', 'axle-license-tracker' ), self::url( array( 'tab' => 'sites' ) ) ),
			'settings' => array( __( 'Settings', 'axle-license-tracker' ), self::url( array( 'tab' => 'settings' ) ) ),
		) as $key => $tab ) {
			printf(
				'<a href="%1$s" class="nav-tab%2$s"%3$s>%4$s</a>',
				esc_url( $tab[1] ),
				$key === $current ? ' nav-tab-active' : '',
				$key === $current ? ' aria-current="page"' : '',
				esc_html( $tab[0] )
			);
		}
		echo '</nav>';
		if ( 'licenses' === $current ) {
			echo '<p class="axle-intro">' . esc_html__( 'Shows which premium plugins and themes need a license, when each one renews, and whether updates are still arriving.', 'axle-license-tracker' ) . '</p>';
		} elseif ( 'settings' === $current ) {
			echo '<p class="axle-intro">' . esc_html__( 'Choose when renewal reminders go out and who gets them, and whether this site is a hub for other sites.', 'axle-license-tracker' ) . '</p>';
		}
	}

	/**
	 * The notice after an action.
	 */
	private function render_notice(): void {
		$notice = Request::key( 'axle_license_notice' );
		$undo   = '';
		if ( 'custom' === $notice ) {
			$custom = Parts::pull_notice();
			if ( ! $custom ) {
				return;
			}
			$type = $custom['type'];
			$text = $custom['text'];
			$undo = $custom['undo'];
		} elseif ( in_array( $notice, array( 'saved', 'rechecked', 'ignored', 'unignored', 'settings', 'invalid', 'not_found' ), true ) ) {
			$type = in_array( $notice, array( 'invalid', 'not_found' ), true ) ? 'error' : 'success';
			$text = Messages::get( $notice );
			// Ignoring can be undone from the notice.
			$component = 'ignored' === $notice ? Request::text( 'axle_license_ignored' ) : '';
			if ( '' !== $component && $this->tracker->row( $component ) ) {
				$undo = wp_nonce_url(
					add_query_arg(
						array(
							'action'    => 'axle_license_tracker_ignore',
							'component' => $component,
							'ignore'    => 0,
						),
						admin_url( 'admin-post.php' ) 
					),
					'axle_license_tracker_ignore' 
				);
			}
		} else {
			return;
		}

		printf( '<div class="notice notice-%1$s is-dismissible axle-license-notice" role="status"><p>%2$s%3$s</p></div>', esc_attr( $type ), esc_html( $text ), '' !== $undo ? ' <a href="' . esc_url( $undo ) . '" class="axle-license-undo">' . esc_html__( 'Undo', 'axle-license-tracker' ) . '</a>' : '' );
	}

	/**
	 * The tiles, filters and table.
	 */
	private function render_list(): void {
		$view    = 'all' === Request::key( 'view' ) ? 'all' : 'premium';
		$filters = array();
		foreach ( array( 'state', 'risk', 'vendor', 'owner' ) as $key ) {
			$filters[ $key ] = Request::text( $key );
		}

		$all     = $this->tracker->rows();
		$tracked = $this->tracker->tracked();
		$totals  = Tracker::totals( $tracked );
		$window  = max( 0, $this->tracker->window() );

		$this->render_steps( $tracked );
		$this->render_tiles( $totals, $window );

		$rows = 'all' === $view ? $all : $tracked;
		$rows = array_filter(
			$rows,
			static function ( array $row ) use ( $filters ): bool {
				return ( '' === $filters['state'] || $row['state'] === $filters['state'] )
					&& ( '' === $filters['risk'] || $row['risk'] === $filters['risk'] )
					&& ( '' === $filters['vendor'] || $row['vendor'] === $filters['vendor'] )
					&& ( '' === $filters['owner'] || $row['owner'] === $filters['owner'] );
			}
		);
		// Ignored rows go last.
		uasort(
			$rows,
			static function ( array $a, array $b ): int {
				$ignored = (int) $a['ignored'] <=> (int) $b['ignored'];
				return 0 !== $ignored ? $ignored : strcasecmp( $a['name'], $b['name'] );
			}
		);

		echo '<ul class="subsubsub">';
		printf(
			'<li><a href="%1$s"%2$s>%3$s <span class="count">(%4$d)</span></a> |</li> <li><a href="%5$s"%6$s>%7$s <span class="count">(%8$d)</span></a></li>',
			esc_url( self::url() ),
			'premium' === $view ? ' class="current" aria-current="page"' : '',
			esc_html__( 'Premium', 'axle-license-tracker' ),
			count( $tracked ),
			esc_url( self::url( array( 'view' => 'all' ) ) ),
			'all' === $view ? ' class="current" aria-current="page"' : '',
			esc_html__( 'All plugins and themes', 'axle-license-tracker' ),
			count( $all )
		);
		echo '</ul>';

		$this->render_filters( 'all' === $view ? $all : $tracked, $filters, $view );
		self::render_read_count( $tracked );

		if ( ! $rows ) {
			echo '<div class="axle-empty axle-license-empty"><p>' . esc_html( array_filter( $filters ) ? __( 'Nothing matches these filters. Clear them to see every license.', 'axle-license-tracker' ) : Messages::get( 'no_premium' ) ) . '</p>';
			if ( array_filter( $filters ) ) {
				printf( '<a class="button" href="%s">%s</a>', esc_url( self::url( 'all' === $view ? array( 'view' => 'all' ) : array() ) ), esc_html__( 'Clear the filters', 'axle-license-tracker' ) );
			} elseif ( 'all' !== $view ) {
				printf( '<a class="button" href="%s">%s</a>', esc_url( self::url( array( 'view' => 'all' ) ) ), esc_html__( 'Show all plugins and themes', 'axle-license-tracker' ) );
			}
			echo '</div>';
			$this->render_exports();
			return;
		}

		// Core's list-table markup: below 783 px each row becomes a card with a toggle for the details.
		echo '<table class="wp-list-table widefat fixed striped axle-license-table"><caption class="screen-reader-text">' . esc_html__( 'Plugins and themes with their license state and update risk', 'axle-license-tracker' ) . '</caption><thead><tr>';
		foreach ( self::columns() as $key => $heading ) {
			printf( '<th scope="col" class="manage-column column-%1$s%2$s">%3$s</th>', esc_attr( $key ), 'name' === $key ? ' column-primary' : '', esc_html( $heading ) );
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$this->render_row( $row );
		}
		echo '</tbody></table>';

		$this->render_exports();
	}

	/**
	 * How many premium plugins and themes were read without typing.
	 *
	 * @param array<string, array> $tracked Tracked rows.
	 */
	private static function render_read_count( array $tracked ): void {
		$premium = array_filter(
			$tracked,
			static function ( array $row ): bool {
				return 'premium' === $row['type'] && ! $row['ignored'];
			}
		);
		if ( ! $premium ) {
			return;
		}

		printf(
			'<p class="axle-license-read-count">%s</p>',
			/* translators: 1: number read by itself, 2: number of premium plugins and themes. */
			esc_html( sprintf( __( 'Read automatically: %1$d of %2$d', 'axle-license-tracker' ), count( array_filter( array_column( $premium, 'auto_read' ) ) ), count( $premium ) ) )
		);
	}

	/**
	 * The "Get started" card: shown until every step is done or a person dismisses it.
	 *
	 * @param array<string, array> $tracked Tracked rows.
	 */
	private function render_steps( array $tracked ): void {
		$user = get_current_user_id();
		if ( get_user_meta( $user, self::STEPS_META, true ) ) {
			return;
		}

		$first_open = '';
		$has_dates  = false;
		foreach ( $tracked as $row ) {
			if ( ! $row['ignored'] && '' === $row['renewal'] && '' === $first_open ) {
				$first_open = (string) $row['id'];
			}
			if ( 'manual' === ( $row['sources']['renewal'] ?? '' ) || null !== $row['cost'] ) {
				$has_dates = true;
			}
		}
		$steps = array(
			array(
				__( 'Check what was found', 'axle-license-tracker' ),
				__( 'Premium plugins and themes are found from their updaters. Look at the list, and at all plugins and themes if one is missing.', 'axle-license-tracker' ),
				(bool) $tracked,
				self::url( array( 'view' => 'all' ) ),
				__( 'Show all plugins and themes', 'axle-license-tracker' ),
			),
			array(
				__( 'Add renewal dates and costs', 'axle-license-tracker' ),
				__( 'Most vendors do not say when a license renews. Add the date and cost once, and you get reminders and a cost forecast.', 'axle-license-tracker' ),
				$has_dates,
				'' !== $first_open ? self::url( array( 'edit' => $first_open ) ) : self::url(),
				__( 'Add details', 'axle-license-tracker' ),
			),
			array(
				__( 'Choose who gets reminders', 'axle-license-tracker' ),
				__( 'Reminders go to the site admin by default. Add the people who pay for renewals, or stop the site admin copy on a client\'s site.', 'axle-license-tracker' ),
				null !== get_option( Settings::OPTION, null ),
				self::url( array( 'tab' => 'settings' ) ),
				__( 'Open settings', 'axle-license-tracker' ),
			),
			array(
				__( 'Look after more than one site?', 'axle-license-tracker' ),
				__( 'Turn on the hub to see the licenses, renewals and costs of all your sites here. Skip this if you only have one site.', 'axle-license-tracker' ),
				$this->hub->enabled(),
				self::url( array( 'tab' => 'sites' ) ),
				__( 'Set up the hub', 'axle-license-tracker' ),
			),
		);
		$open  = array_filter(
			$steps,
			static function ( array $step ): bool {
				return ! $step[2];
			}
		);
		if ( ! $open ) {
			return;
		}

		echo '<section class="axle-card axle-card--dismissible axle-license-steps" aria-labelledby="axle-license-steps-title"><h2 class="axle-card__title" id="axle-license-steps-title">' . esc_html__( 'Get started', 'axle-license-tracker' ) . '</h2>';
		printf( '<form method="post" action="%s" class="axle-license-steps-dismiss"><input type="hidden" name="action" value="axle_license_tracker_dismiss_steps">', esc_url( Parts::post_url() ) );
		Parts::nonce( 'axle_license_tracker_dismiss_steps' );
		AxleUi::dismiss_button();
		echo '</form><ol class="axle-steps">';
		foreach ( $steps as $step ) {
			printf( '<li class="axle-step"><div class="axle-step__body"><strong class="axle-step__title">%1$s</strong><p>%2$s</p></div>', esc_html( $step[0] ), esc_html( $step[1] ) );
			if ( $step[2] ) {
				echo '<span class="axle-badge axle-badge--good">' . esc_html__( 'Done', 'axle-license-tracker' ) . '</span>';
			} else {
				printf( '<a class="button" href="%1$s">%2$s</a>', esc_url( $step[3] ), esc_html( $step[4] ) );
			}
			echo '</li>';
		}
		echo '</ol></section>';
	}

	/**
	 * Hides the "Get started" card for the current user.
	 */
	public function handle_dismiss_steps(): void {
		Parts::require_capability();
		check_admin_referer( 'axle_license_tracker_dismiss_steps' );
		update_user_meta( get_current_user_id(), self::STEPS_META, 1 );
		Parts::redirect( array(), 'success', Messages::get( 'steps_dismissed' ) );
	}

	/**
	 * Summary tiles.
	 *
	 * @param array $totals Totals.
	 * @param int   $window Reminder window in days.
	 */
	private function render_tiles( array $totals, int $window ): void {
		$costs = array();
		foreach ( $totals['costs'] as $currency => $minor ) {
			$costs[] = Display::cost( (int) $minor, (string) $currency );
		}

		$tiles = array(
			array( 'expired', (int) $totals['expired'], __( 'Expired', 'axle-license-tracker' ), 'error' ),
			/* translators: %d: number of days. */
			array( 'expiring', (int) $totals['expiring'], sprintf( _n( 'Renew within %d day', 'Renew within %d days', $window, 'axle-license-tracker' ), $window ), 'warning' ),
			array( 'at-risk', (int) $totals['at_risk'], __( 'Not getting updates', 'axle-license-tracker' ), 'warning' ),
		);

		echo '<div class="axle-stats" role="group" aria-label="' . esc_attr__( 'Summary', 'axle-license-tracker' ) . '">';
		foreach ( $tiles as $tile ) {
			printf(
				'<div class="axle-stat%4$s axle-license-tile axle-license-tile-%1$s"><span class="axle-stat__value axle-license-tile-number">%2$d</span><span class="axle-stat__label axle-license-tile-label">%3$s</span></div>',
				esc_attr( $tile[0] ),
				(int) $tile[1],
				esc_html( $tile[2] ),
				$tile[1] > 0 ? ' axle-stat--' . esc_attr( $tile[3] ) : ''
			);
		}
		printf(
			'<div class="axle-stat axle-license-tile axle-license-tile-cost"><span class="axle-stat__value axle-license-tile-number">%1$s</span><span class="axle-stat__label axle-license-tile-label">%2$s</span></div>',
			wp_kses( $costs ? implode( '<br>', $costs ) : '0', Parts::allowed_html() ),
			esc_html__( 'Yearly cost, per currency', 'axle-license-tracker' )
		);
		echo '</div>';
	}

	/**
	 * The filter form.
	 *
	 * @param array<string, array> $rows    Rows the filters choose from.
	 * @param array                $filters Current filters.
	 * @param string               $view    premium or all.
	 */
	private function render_filters( array $rows, array $filters, string $view ): void {
		$options = array(
			'state'  => array(
				'label'  => __( 'License state', 'axle-license-tracker' ),
				'all'    => __( 'All states', 'axle-license-tracker' ),
				'values' => array(),
			),
			'risk'   => array(
				'label'  => __( 'Update risk', 'axle-license-tracker' ),
				'all'    => __( 'All risks', 'axle-license-tracker' ),
				'values' => array(),
			),
			'vendor' => array(
				'label'  => __( 'Vendor', 'axle-license-tracker' ),
				'all'    => __( 'All vendors', 'axle-license-tracker' ),
				'values' => array(),
			),
			'owner'  => array(
				'label'  => __( 'Owner', 'axle-license-tracker' ),
				'all'    => __( 'All owners', 'axle-license-tracker' ),
				'values' => array(),
			),
		);
		foreach ( Tracker::STATES as $state ) {
			$options['state']['values'][ $state ] = Messages::get( 'state_' . $state );
		}
		foreach ( array( 'ok', 'watch', 'at-risk', 'blocked' ) as $risk ) {
			$options['risk']['values'][ $risk ] = Messages::get( 'risk_' . $risk );
		}
		foreach ( $rows as $row ) {
			if ( '' !== $row['vendor'] ) {
				$options['vendor']['values'][ $row['vendor'] ] = $row['vendor'];
			}
			if ( '' !== $row['owner'] ) {
				$options['owner']['values'][ $row['owner'] ] = $row['owner'];
			}
		}

		echo '<form method="get" class="axle-toolbar axle-license-filters"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">';
		if ( 'all' === $view ) {
			echo '<input type="hidden" name="view" value="all">';
		}
		foreach ( $options as $key => $option ) {
			asort( $option['values'] );
			printf( '<label for="axle-license-filter-%1$s" class="screen-reader-text">%2$s</label><select id="axle-license-filter-%1$s" name="%1$s"><option value="">%3$s</option>', esc_attr( $key ), esc_html( $option['label'] ), esc_html( $option['all'] ) );
			foreach ( $option['values'] as $value => $label ) {
				printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( (string) $value ), selected( $filters[ $key ], (string) $value, false ), esc_html( (string) $label ) );
			}
			echo '</select>';
		}
		// The Filter button follows the selects, as in core's tablenav.
		echo '<button type="submit" class="button">' . esc_html__( 'Filter', 'axle-license-tracker' ) . '</button></form>';
	}

	/**
	 * The table's columns.
	 *
	 * @return array<string, string> Key => heading.
	 */
	private static function columns(): array {
		return array(
			'name'    => __( 'Plugin or theme', 'axle-license-tracker' ),
			'vendor'  => __( 'Vendor', 'axle-license-tracker' ),
			'license' => __( 'License', 'axle-license-tracker' ),
			'updates' => __( 'Updates', 'axle-license-tracker' ),
			'renews'  => __( 'Renews', 'axle-license-tracker' ),
			'cost'    => __( 'Cost', 'axle-license-tracker' ),
		);
	}

	/**
	 * One table row.
	 *
	 * @param array $row Row.
	 */
	private function render_row( array $row ): void {
		$recheck = wp_nonce_url( add_query_arg( 'action', 'axle_license_tracker_recheck', admin_url( 'admin-post.php' ) ), 'axle_license_tracker_recheck' );
		// The keys are the data-action names the axleLicenseTracker.rowActions filter sees; the
		// span classes are prefixed, so none is one of core's ("edit", "delete", "filter").
		$actions = array(
			'edit' => array( __( 'Edit details', 'axle-license-tracker' ), self::url( array( 'edit' => $row['id'] ) ) ), // axle: key is not a class.
		);
		if ( $row['can_mark'] ) {
			$actions['renewed'] = array( __( 'Mark as renewed', 'axle-license-tracker' ), MarkRenewed::mark_url( (string) $row['id'] ) );
		}
		$actions += array(
			'recheck' => array( __( 'Check again', 'axle-license-tracker' ), $recheck ),
			'ignore'  => array( $row['ignored'] ? __( 'Stop ignoring', 'axle-license-tracker' ) : __( 'Ignore', 'axle-license-tracker' ), self::url( array( 'edit' => $row['id'] ) ) . '#axle-license-ignore' ),
		);
		if ( '' !== $row['license_url'] ) {
			$actions['vendor'] = array( __( 'Open license page', 'axle-license-tracker' ), $row['license_url'] );
		}

		printf(
			'<tr class="axle-license-row%1$s" data-component="%2$s" data-state="%3$s" data-risk="%4$s" data-vendor="%5$s">',
			$row['ignored'] ? ' axle-license-ignored' : '',
			esc_attr( $row['id'] ),
			esc_attr( $row['state'] ),
			esc_attr( $row['risk'] ),
			esc_attr( $row['vendor'] )
		);

		$columns = self::columns();

		// Name, with type and owner underneath and the row actions.
		echo '<td class="column-name column-primary has-row-actions"><strong>' . esc_html( $row['name'] ) . '</strong> <span class="axle-license-muted">' . esc_html( $row['version'] ) . '</span>';
		if ( $row['ignored'] ) {
			echo ' <span class="axle-badge axle-badge--neutral axle-license-tag">' . esc_html__( 'Ignored', 'axle-license-tracker' ) . '</span>';
		}
		$meta = Messages::get( 'type_' . $row['type'] ) . ' ' . ( 'theme' === $row['kind'] ? __( 'theme', 'axle-license-tracker' ) : __( 'plugin', 'axle-license-tracker' ) );
		if ( 'bundled' === $row['type'] ) {
			/* translators: %s: theme name. */
			$meta .= ', ' . sprintf( __( 'with %s', 'axle-license-tracker' ), $row['bundled_by'] );
		}
		if ( '' !== $row['owner'] ) {
			/* translators: %s: owner name. */
			$meta .= ' · ' . sprintf( __( 'Owner: %s', 'axle-license-tracker' ), $row['owner'] );
		}
		if ( $row['seats'] && $row['seats_used'] ) {
			/* translators: 1: seats in use, 2: seats bought. */
			$meta .= ' · ' . sprintf( __( 'Seats: %1$d of %2$d used', 'axle-license-tracker' ), $row['seats_used'], $row['seats'] );
		} elseif ( $row['seats'] ) {
			/* translators: %d: seats bought. */
			$meta .= ' · ' . sprintf( _n( '%d seat', '%d seats', $row['seats'], 'axle-license-tracker' ), $row['seats'] );
		}
		echo '<br><span class="axle-license-muted axle-license-meta">' . esc_html( $meta ) . '</span>';
		if ( ! empty( $row['copy'] ) ) {
			printf(
				'<br><a class="axle-license-warn axle-license-copy-flag" href="%1$s">%2$s</a>',
				esc_url( self::url( array( 'edit' => $row['id'] ) ) . '#axle-license-copy' ),
				esc_html(
					'' !== $row['copy']['origin']
						/* translators: %s: site address. */
						? sprintf( __( 'Copy of %s', 'axle-license-tracker' ), $row['copy']['origin'] )
						: __( 'Staging copy', 'axle-license-tracker' )
				)
			);
		}
		echo '<div class="row-actions axle-license-row-actions">';
		$first = true;
		foreach ( $actions as $key => $action ) {
			if ( ! $first ) {
				echo ' | ';
			}
			$first = false;
			printf(
				'<span class="axle-license-action-%1$s"><a href="%2$s" data-action="%1$s"%4$s>%3$s<span class="screen-reader-text"> %5$s</span></a></span>',
				esc_attr( $key ),
				esc_url( $action[1] ),
				esc_html( $action[0] ),
				'vendor' === $key && 0 !== strpos( $action[1], admin_url() ) ? ' target="_blank" rel="noopener noreferrer"' : '',
				/* translators: %s: plugin or theme name. */
				esc_html( sprintf( __( 'for %s', 'axle-license-tracker' ), $row['name'] ) )
			);
		}
		echo '</div><button type="button" class="toggle-row"><span class="screen-reader-text">' . esc_html__( 'Show more details', 'axle-license-tracker' ) . '</span></button></td>';

		// Vendor.
		echo '<td class="column-vendor" data-colname="' . esc_attr( $columns['vendor'] ) . '">' . esc_html( $row['vendor'] ) . wp_kses( Display::source( $row, 'vendor' ), Parts::allowed_html() );
		if ( '' !== $row['sdk'] && $row['sdk'] !== $row['vendor'] ) {
			echo '<br><span class="axle-license-muted">' . esc_html( $row['sdk'] ) . '</span>';
		}
		if ( $row['purchase_flag'] ) {
			echo '<br><span class="axle-license-warn">' . esc_html( Messages::get( 'gpl_club' ) ) . '</span>';
		}
		echo '</td>';

		// License.
		echo '<td class="column-license" data-colname="' . esc_attr( $columns['license'] ) . '">' . wp_kses( Display::state( $row['state'] ), Parts::allowed_html() );
		if ( 'not-applicable' !== $row['state'] ) {
			echo '<br><span class="axle-license-muted axle-license-age">' . wp_kses( Display::age( $row ), Parts::allowed_html() ) . '</span>';
		}
		if ( '' !== $row['expires'] ) {
			/* translators: %s: when, such as "in 3 weeks", or "never (lifetime)". */
			echo '<br><span class="axle-license-muted">' . sprintf( esc_html__( 'Expires %s', 'axle-license-tracker' ), 'lifetime' === $row['expires'] ? esc_html__( 'never (lifetime)', 'axle-license-tracker' ) : wp_kses( Parts::date( $row['expires'] ), Parts::allowed_html() ) ) . '</span>';
		}
		if ( '' !== $row['state_note'] ) {
			echo '<br><span class="axle-license-muted">' . esc_html( $row['state_note'] ) . '</span>';
		}
		if ( $row['auto_read'] ) {
			echo '<br><span class="axle-license-muted axle-license-read-from">' . esc_html( $row['read_from'] ) . '</span>';
		}
		if ( '' !== $row['fingerprint'] ) {
			/* translators: %s: key fingerprint. */
			echo '<br><span class="axle-license-muted axle-license-fp">' . esc_html( sprintf( __( 'Key: %s', 'axle-license-tracker' ), Display::fingerprint( $row['fingerprint'] ) ) ) . '</span>';
		}
		echo '</td>';

		// Updates.
		echo '<td class="column-updates" data-colname="' . esc_attr( $columns['updates'] ) . '">' . wp_kses( Display::risk( $row['risk'] ), Parts::allowed_html() );
		foreach ( $row['risk_signals'] as $signal ) {
			echo '<br><span class="axle-license-muted">' . esc_html( $signal ) . '</span>';
		}
		echo '</td>';

		// Renews.
		echo '<td class="column-renews" data-colname="' . esc_attr( $columns['renews'] ) . '">';
		if ( '' !== $row['renewal'] ) {
			echo wp_kses( Parts::date( $row['renewal'] ), Parts::allowed_html() );
			if ( '' !== $row['typed_by'] ) {
				/* translators: %s: person's name. */
				echo ' <span class="axle-license-src">' . esc_html( sprintf( __( 'Typed by %s', 'axle-license-tracker' ), $row['typed_by'] ) ) . '</span>';
			} else {
				echo wp_kses( Display::source( $row, 'renewal' ), Parts::allowed_html() );
			}
		} elseif ( 'lifetime' === $row['cycle'] ) {
			echo esc_html__( 'Lifetime', 'axle-license-tracker' );
		}
		if ( '' !== $row['auto_renew'] ) {
			echo '<br><span class="axle-license-muted">' . esc_html( 'yes' === $row['auto_renew'] ? __( 'Auto-renews', 'axle-license-tracker' ) : __( 'Manual renewal', 'axle-license-tracker' ) ) . '</span>';
		}
		if ( '' !== $row['unnoticed'] ) {
			printf( '<br><a class="axle-license-warn axle-license-unnoticed" href="%1$s">%2$s</a>', esc_url( self::url( array( 'edit' => $row['id'] ) ) . '#axle-license-renewal' ), esc_html__( 'Renewed, but the site has not noticed', 'axle-license-tracker' ) );
		} elseif ( MarkRenewed::open( $row['marked'] ) ) {
			/* translators: %s: date. */
			echo '<br><span class="axle-license-muted axle-license-marked">' . esc_html( sprintf( __( 'Marked as renewed on %s', 'axle-license-tracker' ), Format::day( (int) $row['marked']['at'] ) ) ) . '</span>';
		}
		echo '</td>';

		// Cost.
		$cycles = self::cycles();
		echo '<td class="column-cost" data-colname="' . esc_attr( $columns['cost'] ) . '">' . wp_kses( Display::cost( $row['cost'], $row['currency'], '' !== $row['cycle'] ? '/ ' . ( $cycles[ $row['cycle'] ] ?? $row['cycle'] ) : '' ), Parts::allowed_html() );
		if ( $row['cost_shared'] ) {
			/* translators: %s: plugin name. */
			echo '<br><span class="axle-license-muted axle-license-shared">' . esc_html( sprintf( __( 'Same subscription as %s, counted once', 'axle-license-tracker' ), $row['shared_with'] ) ) . '</span>';
		}
		echo '</td></tr>';
	}

	/**
	 * Export links.
	 */
	private function render_exports(): void {
		$base = add_query_arg( 'action', 'axle_license_tracker_export', admin_url( 'admin-post.php' ) );
		printf(
			'<p class="axle-license-exports">%1$s <a href="%2$s">CSV</a> | <a href="%3$s">JSON</a> <span class="axle-license-muted">%4$s</span></p>',
			esc_html__( 'Export:', 'axle-license-tracker' ),
			esc_url( wp_nonce_url( add_query_arg( 'format', 'csv', $base ), 'axle_license_tracker_export' ) ),
			esc_url( wp_nonce_url( add_query_arg( 'format', 'json', $base ), 'axle_license_tracker_export' ) ),
			esc_html__( 'License keys are never included, only fingerprints.', 'axle-license-tracker' )
		);
	}

	/**
	 * Billing cycle labels.
	 *
	 * @return array<string, string>
	 */
	public static function cycles(): array {
		return array(
			'yearly'   => __( 'year', 'axle-license-tracker' ),
			'monthly'  => __( 'month', 'axle-license-tracker' ),
			'lifetime' => __( 'lifetime', 'axle-license-tracker' ),
			'one-off'  => __( 'one-off', 'axle-license-tracker' ),
		);
	}

	/**
	 * The edit details panel.
	 *
	 * @param string $id Component id.
	 */
	private function render_edit( string $id ): void {
		$row = $this->tracker->row( $id );
		echo '<h1>' . esc_html__( 'Edit license details', 'axle-license-tracker' ) . '</h1><hr class="wp-header-end">';
		echo '<p><a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Back to Licenses', 'axle-license-tracker' ) . '</a></p>';
		if ( ! $row ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( Messages::get( 'not_found' ) ) . '</p></div>';
			return;
		}
		$this->render_notice();

		$user    = get_current_user_id();
		$pending = get_transient( 'axle_license_tracker_form_' . $user );
		delete_transient( 'axle_license_tracker_form_' . $user );
		$errors = is_array( $pending ) && ( $pending['component'] ?? '' ) === $id ? (array) $pending['errors'] : array();
		$input  = is_array( $pending ) && ( $pending['component'] ?? '' ) === $id ? (array) $pending['input'] : array();

		echo '<p class="axle-intro">' . esc_html__( 'Details you enter here win over what was detected. Leave a field empty to use the detected value.', 'axle-license-tracker' ) . '</p>';

		// What detection found.
		echo '<section class="axle-card"><h2 class="axle-card__title">' . esc_html( $row['name'] ) . ' <span class="axle-license-muted">' . esc_html( $row['version'] ) . '</span></h2>';
		echo '<dl class="axle-facts axle-license-detected">';
		$facts = array(
			__( 'Type', 'axle-license-tracker' )    => esc_html( Messages::get( 'type_' . $row['type'] ) ),
			__( 'Vendor', 'axle-license-tracker' )  => esc_html( '' !== $row['vendor'] ? $row['vendor'] : __( 'Not detected', 'axle-license-tracker' ) ),
			__( 'Updater', 'axle-license-tracker' ) => esc_html( '' !== $row['sdk'] ? $row['sdk'] : ( '' !== $row['source'] ? $row['source'] : __( 'None found', 'axle-license-tracker' ) ) ),
			__( 'License', 'axle-license-tracker' ) => esc_html( Messages::get( 'state_' . $row['state'] ) ) . ( 'not-applicable' !== $row['state'] ? ', ' . Display::age( $row ) : '' ),
			__( 'Expires', 'axle-license-tracker' ) => '' !== $row['expires'] ? ( 'lifetime' === $row['expires'] ? esc_html__( 'Never (lifetime)', 'axle-license-tracker' ) : Parts::date( $row['expires'] ) ) : esc_html__( 'Not stored by the vendor', 'axle-license-tracker' ),
			__( 'Updates', 'axle-license-tracker' ) => esc_html( '' !== $row['risk'] ? Messages::get( 'risk_' . $row['risk'] ) . ( $row['risk_signals'] ? ': ' . implode( ' ', $row['risk_signals'] ) : '' ) : __( 'Not tracked', 'axle-license-tracker' ) ),
		);
		if ( '' !== $row['fingerprint'] ) {
			$facts[ __( 'Key fingerprint', 'axle-license-tracker' ) ] = esc_html( Display::fingerprint( $row['fingerprint'] ) );
		}
		foreach ( $facts as $label => $value ) {
			echo '<dt>' . esc_html( $label ) . '</dt><dd>' . wp_kses( $value, Parts::allowed_html() ) . '</dd>';
		}
		echo '</dl></section>';

		$this->render_renewal( $row );

		/**
		 * Fires on the edit screen after the renewal card, so a feature can add its own card.
		 *
		 * @param array $row Component row. Print escaped markup only.
		 */
		do_action( 'axle_license_tracker_edit_cards', $row );

		$value = static function ( string $field ) use ( $row, $input ) {
			if ( array_key_exists( $field, $input ) ) {
				return (string) $input[ $field ];
			}
			// Fields detection can fill show only what was entered by hand.
			if ( in_array( $field, array( 'vendor', 'renewal', 'auto_renew', 'seats', 'plan' ), true ) && 'manual' !== ( $row['sources'][ $field ] ?? '' ) ) {
				return '';
			}
			if ( 'cost' === $field ) {
				return null === $row['cost'] ? '' : Details::from_minor( (int) $row['cost'], $row['currency'] );
			}
			if ( 'renewal' === $field ) {
				return (string) $row['renewal_set'];
			}
			return is_scalar( $row[ $field ] ?? '' ) ? (string) ( $row[ $field ] ?? '' ) : '';
		};

		printf( '<form method="post" action="%s" class="axle-license-edit" novalidate>', esc_url( admin_url( 'admin-post.php' ) ) );
		echo '<input type="hidden" name="action" value="axle_license_tracker_save"><input type="hidden" name="component" value="' . esc_attr( $id ) . '">';
		wp_nonce_field( 'axle_license_tracker_save' );
		echo '<section class="axle-card"><h2 class="axle-card__title">' . esc_html__( 'Details', 'axle-license-tracker' ) . '</h2>';

		$labels  = array(
			'vendor'          => __( 'Vendor', 'axle-license-tracker' ),
			'plan'            => __( 'Plan', 'axle-license-tracker' ),
			'purchase_source' => __( 'Bought from', 'axle-license-tracker' ),
			'owner'           => __( 'Owner', 'axle-license-tracker' ),
			'owner_email'     => __( 'Owner email', 'axle-license-tracker' ),
			'renewal'         => __( 'Renewal date', 'axle-license-tracker' ),
			'cycle'           => __( 'Billing cycle', 'axle-license-tracker' ),
			'cost'            => __( 'Cost per cycle', 'axle-license-tracker' ),
			'currency'        => __( 'Currency', 'axle-license-tracker' ),
			'auto_renew'      => __( 'Auto-renew', 'axle-license-tracker' ),
			'seats'           => __( 'Seats bought', 'axle-license-tracker' ),
			'account_url'     => __( 'License managed at', 'axle-license-tracker' ),
			'account_email'   => __( 'Account email', 'axle-license-tracker' ),
			'invoice_url'     => __( 'Invoice link', 'axle-license-tracker' ),
			'notes'           => __( 'Notes', 'axle-license-tracker' ),
		);
		$help    = array(
			'owner'       => __( 'The agency or the client, whoever pays for it.', 'axle-license-tracker' ),
			'owner_email' => __( 'Also gets the renewal reminders.', 'axle-license-tracker' ),
			'renewal'     => $row['renewal_rolled']
				/* translators: %s: date. */
				? sprintf( __( 'The date the card is charged or the license runs out. It renews by itself, so the next renewal is %s.', 'axle-license-tracker' ), Format::date( $row['renewal'] ) )
				: __( 'The date the card is charged or the license runs out. A date that passes moves on by a cycle when the license renews by itself, and counts as expired when it does not.', 'axle-license-tracker' ),
			'cost'        => __( 'Such as 199.00.', 'axle-license-tracker' ),
			'currency'    => __( 'Three letters, such as USD or EUR. Totals are kept per currency, never converted.', 'axle-license-tracker' ),
		);
		$detects = array(
			'vendor'     => 'detected' === ( $row['sources']['vendor'] ?? '' ) ? $row['vendor'] : '',
			'renewal'    => 'detected' === ( $row['sources']['renewal'] ?? '' ) ? $row['renewal'] : '',
			'auto_renew' => 'detected' === ( $row['sources']['auto_renew'] ?? '' ) ? $row['auto_renew'] : '',
			'seats'      => 'detected' === ( $row['sources']['seats'] ?? '' ) ? (string) $row['seats'] : '',
			'plan'       => 'detected' === ( $row['sources']['plan'] ?? '' ) ? $row['plan'] : '',
		);

		$field_row = function ( string $field, string $kind ) use ( $errors, $labels, $help, $detects, $value ): void {
			$name     = 'details[' . $field . ']';
			$field_id = 'axle-license-' . str_replace( '_', '-', $field );
			$describe = array();
			if ( isset( $help[ $field ] ) ) {
				$describe[] = $field_id . '-help';
			}
			if ( '' !== ( $detects[ $field ] ?? '' ) ) {
				$describe[] = $field_id . '-detected';
			}
			if ( isset( $errors[ $field ] ) ) {
				$describe[] = $field_id . '-error';
			}
			$invalid    = isset( $errors[ $field ] );
			$print_aria = static function () use ( $describe, $invalid ): void {
				if ( $describe ) {
					echo ' aria-describedby="' . esc_attr( implode( ' ', $describe ) ) . '"';
				}
				if ( $invalid ) {
					echo ' aria-invalid="true"';
				}
			};

			echo '<tr><th scope="row"><label for="' . esc_attr( $field_id ) . '">' . esc_html( $labels[ $field ] ) . '</label></th><td>';
			$current = $value( $field );
			if ( in_array( $kind, array( 'source', 'cycle', 'yesno' ), true ) ) {
				$choices = array( '' => __( 'Not set', 'axle-license-tracker' ) );
				if ( 'source' === $kind ) {
					foreach ( Details::purchase_sources() as $key => $source ) {
						$choices[ $key ] = $source['label'];
					}
				} elseif ( 'cycle' === $kind ) {
					$choices += array(
						'yearly'   => __( 'Yearly', 'axle-license-tracker' ),
						'monthly'  => __( 'Monthly', 'axle-license-tracker' ),
						'lifetime' => __( 'Lifetime', 'axle-license-tracker' ),
						'one-off'  => __( 'One-off', 'axle-license-tracker' ),
					);
				} else {
					$choices += array(
						'yes' => __( 'Yes', 'axle-license-tracker' ),
						'no'  => __( 'No', 'axle-license-tracker' ),
					);
				}
				echo '<select id="' . esc_attr( $field_id ) . '" name="' . esc_attr( $name ) . '"';
				$print_aria();
				echo '>';
				foreach ( $choices as $key => $label ) {
					printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( (string) $key ), selected( $current, (string) $key, false ), esc_html( $label ) );
				}
				echo '</select>';
			} elseif ( 'textarea' === $kind ) {
				echo '<textarea id="' . esc_attr( $field_id ) . '" name="' . esc_attr( $name ) . '" rows="3" class="large-text"';
				$print_aria();
				echo '>' . esc_textarea( $current ) . '</textarea>';
			} else {
				$types = array(
					'email'    => 'email',
					'url'      => 'url',
					'date'     => 'date',
					'int'      => 'number',
					'money'    => 'text',
					'currency' => 'text',
				);
				printf(
					'<input type="%1$s" id="%2$s" name="%3$s" value="%4$s" class="%5$s"',
					esc_attr( $types[ $kind ] ?? 'text' ),
					esc_attr( $field_id ),
					esc_attr( $name ),
					esc_attr( $current ),
					esc_attr( in_array( $kind, array( 'int', 'currency' ), true ) ? 'small-text' : ( in_array( $kind, array( 'money', 'date' ), true ) ? 'axle-license-short' : 'regular-text' ) )
				);
				if ( 'int' === $kind ) {
					echo ' min="0" step="1"';
				} elseif ( 'money' === $kind ) {
					echo ' inputmode="decimal"';
				} elseif ( 'currency' === $kind ) {
					echo ' maxlength="3" size="4"';
				}
				$print_aria();
				echo '>';
			}
			if ( isset( $errors[ $field ] ) ) {
				echo '<p class="axle-license-error" id="' . esc_attr( $field_id . '-error' ) . '">' . esc_html( $errors[ $field ] ) . '</p>';
			}
			if ( '' !== ( $detects[ $field ] ?? '' ) ) {
				/* translators: %s: detected value. */
				echo '<p class="description" id="' . esc_attr( $field_id . '-detected' ) . '">' . esc_html( sprintf( __( 'Detected: %s', 'axle-license-tracker' ), $detects[ $field ] ) ) . '</p>';
			}
			if ( isset( $help[ $field ] ) ) {
				echo '<p class="description" id="' . esc_attr( $field_id . '-help' ) . '">' . esc_html( $help[ $field ] ) . '</p>';
			}
			echo '</td></tr>';
		};

		// What the renewal reminders need comes first; the rest sits under "More details".
		$first = (array) apply_filters( 'axle_license_tracker_edit_first_fields', array( 'renewal', 'cost', 'currency', 'cycle', 'owner', 'owner_email' ) );
		$first = array_values( array_intersect( $first, array_keys( Details::fields() ) ) );
		$rest  = array_values( array_diff( array_keys( Details::fields() ), $first ) );

		echo '<table class="form-table axle-license-first" role="presentation"><tbody>';
		foreach ( $first as $field ) {
			$field_row( $field, Details::fields()[ $field ] );
		}
		echo '</tbody></table>';

		if ( $rest ) {
			// Open it when a field inside has an error, so the message is not hidden.
			printf( '<details class="axle-license-more"%s><summary>%s</summary>', array_intersect( $rest, array_keys( $errors ) ) ? ' open' : '', esc_html__( 'More details', 'axle-license-tracker' ) );
			echo '<table class="form-table" role="presentation"><tbody>';
			foreach ( $rest as $field ) {
				$field_row( $field, Details::fields()[ $field ] );
			}
			echo '</tbody></table></details>';
		}
		echo '</section>';
		submit_button( __( 'Save details', 'axle-license-tracker' ) );
		echo '</form>';

		// Ignore.
		printf( '<form method="post" action="%s" class="axle-card axle-license-ignore-form">', esc_url( admin_url( 'admin-post.php' ) ) );
		echo '<h2 class="axle-card__title" id="axle-license-ignore">' . esc_html__( 'Ignore', 'axle-license-tracker' ) . '</h2>';
		echo '<input type="hidden" name="action" value="axle_license_tracker_ignore"><input type="hidden" name="component" value="' . esc_attr( $id ) . '">';
		wp_nonce_field( 'axle_license_tracker_ignore' );
		if ( $row['ignored'] ) {
			echo '<p>' . esc_html__( 'This component is ignored: no reminders, not in the totals.', 'axle-license-tracker' ) . '</p>';
			if ( '' !== $row['ignore_note'] ) {
				/* translators: %s: note. */
				echo '<p>' . esc_html( sprintf( __( 'Note: %s', 'axle-license-tracker' ), $row['ignore_note'] ) ) . '</p>';
			}
			echo '<input type="hidden" name="ignore" value="0">';
			submit_button( __( 'Stop ignoring', 'axle-license-tracker' ), 'secondary', 'axle-license-ignore-submit', false );
		} else {
			echo '<p>' . esc_html__( 'Ignore a component that needs no license, such as one you no longer pay for on purpose. It stays in the list but gets no reminders and does not count in the totals.', 'axle-license-tracker' ) . '</p>';
			echo '<p><label for="axle-license-ignore-note">' . esc_html__( 'Why (optional)', 'axle-license-tracker' ) . '</label><br><textarea id="axle-license-ignore-note" name="note" rows="2" class="large-text"></textarea></p>';
			echo '<input type="hidden" name="ignore" value="1">';
			submit_button( __( 'Ignore this component', 'axle-license-tracker' ), 'secondary', 'axle-license-ignore-submit', false );
		}
		echo '</form>';
	}

	/**
	 * The "Mark as renewed" card of the edit screen, with what happened since.
	 *
	 * @param array $row Row.
	 */
	private function render_renewal( array $row ): void {
		$record = is_array( $row['marked'] ) ? $row['marked'] : null;
		if ( ! $row['can_mark'] && ! $record ) {
			return;
		}

		echo '<section class="axle-card axle-license-renewal" aria-labelledby="axle-license-renewal"><h2 class="axle-card__title" id="axle-license-renewal">' . esc_html__( 'Renewal', 'axle-license-tracker' ) . '</h2>';
		if ( $record ) {
			$user = $record['by'] ? get_userdata( $record['by'] ) : false;
			echo '<p>' . esc_html(
				$user
					/* translators: 1: date, 2: person's name. */
					? sprintf( __( 'Marked as renewed on %1$s by %2$s.', 'axle-license-tracker' ), Format::day( $record['at'] ), $user->display_name )
					/* translators: %s: date. */
					: sprintf( __( 'Marked as renewed on %s.', 'axle-license-tracker' ), Format::day( $record['at'] ) )
			);
			if ( '' !== $record['to'] ) {
				/* translators: 1: date before, 2: date after. */
				echo ' ' . esc_html( sprintf( __( 'The renewal date moved from %1$s to %2$s.', 'axle-license-tracker' ), Format::date( $record['from'] ), Format::date( $record['to'] ) ) );
			}
			if ( MarkRenewed::undoable( $row, $record ) ) {
				printf( ' <a class="axle-license-undo" href="%1$s">%2$s</a>', esc_url( MarkRenewed::undo_url( (string) $row['id'], $record['at'] ) ), esc_html__( 'Undo', 'axle-license-tracker' ) );
			}
			echo '</p>';

			if ( '' !== $row['unnoticed'] ) {
				printf(
					'<div class="notice notice-warning inline axle-license-unnoticed-box"><p><strong>%1$s</strong></p><p>%2$s %3$s</p>%4$s</div>',
					esc_html( MarkRenewed::headline( $row ) ),
					esc_html( $row['unnoticed_why'] ),
					esc_html( $row['unnoticed_fix'] ),
					'' !== $row['license_url'] ? sprintf(
						'<p><a class="button" href="%1$s"%2$s>%3$s</a></p>',
						esc_url( $row['license_url'] ),
						0 !== strpos( $row['license_url'], admin_url() ) ? ' target="_blank" rel="noopener noreferrer"' : '',
						esc_html__( 'Open the license screen', 'axle-license-tracker' )
					) : ''
				);
			} elseif ( MarkRenewed::open( $record ) && MarkRenewed::lapsed( $row ) ) {
				/* translators: %d: number of days. */
				echo '<p class="description">' . esc_html( sprintf( _n( 'This site still sees it as lapsed. Vendors can keep the old status for up to a day; if it is still so after %d day, this screen says why.', 'This site still sees it as lapsed. Vendors can keep the old status for up to a day; if it is still so after %d days, this screen says why.', MarkRenewed::grace_days(), 'axle-license-tracker' ), MarkRenewed::grace_days() ) ) . '</p>';
			} elseif ( $record['noticed'] ) {
				/* translators: %s: date. */
				echo '<p class="description">' . esc_html( sprintf( __( 'The site showed the renewal on %s.', 'axle-license-tracker' ), Format::day( $record['noticed'] ) ) ) . '</p>';
			}
		}

		if ( $row['can_mark'] ) {
			$next = MarkRenewed::next_date( $row, Forecast::today() );
			echo '<p>' . esc_html(
				'' !== $next
					/* translators: 1: date before, 2: date after. */
					? sprintf( __( 'Renewed it? Mark it as renewed and the renewal date moves from %1$s to %2$s. You can undo it.', 'axle-license-tracker' ), Format::date( $row['renewal_set'] ), Format::date( $next ) )
					/* translators: %d: number of days. */
					: sprintf( _n( 'Renewed it with the vendor? Mark it as renewed. If this site still sees it as lapsed %d day later, this screen says why and what to do.', 'Renewed it with the vendor? Mark it as renewed. If this site still sees it as lapsed %d days later, this screen says why and what to do.', MarkRenewed::grace_days(), 'axle-license-tracker' ), MarkRenewed::grace_days() )
			) . '</p>';
			printf( '<form method="post" action="%s"><input type="hidden" name="action" value="%s"><input type="hidden" name="component" value="%s"><input type="hidden" name="back" value="edit">', esc_url( Parts::post_url() ), esc_attr( MarkRenewed::MARK ), esc_attr( (string) $row['id'] ) );
			Parts::nonce( MarkRenewed::MARK );
			submit_button( __( 'Mark as renewed', 'axle-license-tracker' ), 'secondary', 'axle-license-mark-renewed', false );
			echo '</form>';
		}
		echo '</section>';
	}

	/**
	 * The reminders tab.
	 */
	private function render_settings(): void {
		$settings = $this->settings->all();
		printf( '<form method="post" action="%s" class="axle-license-settings">', esc_url( admin_url( 'admin-post.php' ) ) );
		echo '<input type="hidden" name="action" value="axle_license_tracker_settings">';
		Parts::nonce( 'axle_license_tracker_settings' );
		echo '<section class="axle-card"><h2 class="axle-card__title">' . esc_html__( 'Renewal reminders', 'axle-license-tracker' ) . '</h2>';
		echo '<table class="form-table" role="presentation"><tbody>';

		printf(
			'<tr><th scope="row"><label for="axle-license-reminder-days">%1$s</label></th><td><input type="text" id="axle-license-reminder-days" name="reminder_days" value="%2$s" class="regular-text" aria-describedby="axle-license-reminder-days-help"><p class="description" id="axle-license-reminder-days-help">%3$s</p></td></tr>',
			esc_html__( 'Remind before renewal', 'axle-license-tracker' ),
			esc_attr( implode( ', ', $settings['reminder_days'] ) ),
			esc_html__( 'Days before a renewal date when a reminder goes out, separated by commas. Each one is sent once. Leave it empty to send no renewal reminders.', 'axle-license-tracker' )
		);
		printf(
			'<tr><th scope="row"><label for="axle-license-recipients">%1$s</label></th><td><input type="text" id="axle-license-recipients" name="recipients" value="%2$s" class="regular-text" aria-describedby="axle-license-recipients-help"><p class="description" id="axle-license-recipients-help">%3$s</p></td></tr>',
			esc_html__( 'Also send to', 'axle-license-tracker' ),
			esc_attr( implode( ', ', $settings['recipients'] ) ),
			esc_html__( 'Email addresses separated by commas. Each person gets their own email, so nobody sees the other addresses. Each license\'s owner email also gets the emails for that license.', 'axle-license-tracker' )
		);
		printf(
			'<tr><th scope="row">%1$s</th><td><fieldset><legend class="screen-reader-text">%1$s</legend><label for="axle-license-send-admin"><input type="checkbox" id="axle-license-send-admin" name="send_admin" value="1"%2$s aria-describedby="axle-license-send-admin-help"> %3$s</label><p class="description" id="axle-license-send-admin-help">%4$s</p></fieldset></td></tr>',
			esc_html__( 'Site admin', 'axle-license-tracker' ),
			checked( $settings['send_admin'], true, false ),
			/* translators: %s: admin email address. */
			esc_html( sprintf( __( 'Send to the site admin (%s)', 'axle-license-tracker' ), (string) get_option( 'admin_email' ) ) ),
			esc_html__( 'Turn this off on a client\'s site when the admin email is the client\'s: the emails show what each license costs.', 'axle-license-tracker' )
		);
		echo '<tr><th scope="row">' . esc_html__( 'Emails', 'axle-license-tracker' ) . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html__( 'Emails', 'axle-license-tracker' ) . '</legend>';
		printf( '<label for="axle-license-alerts"><input type="checkbox" id="axle-license-alerts" name="alerts" value="1"%1$s> %2$s</label><br>', checked( $settings['alerts'], true, false ), esc_html__( 'Email when a license expires or a plugin stops getting updates', 'axle-license-tracker' ) );
		printf( '<label for="axle-license-digest"><input type="checkbox" id="axle-license-digest" name="digest" value="1"%1$s> %2$s</label>', checked( $settings['digest'], true, false ), esc_html__( 'Send a monthly digest of every license', 'axle-license-tracker' ) );
		echo '</fieldset></td></tr>';
		echo '</tbody></table></section>';
		echo '<section class="axle-card"><h2 class="axle-card__title">' . esc_html__( 'Hub', 'axle-license-tracker' ) . '</h2><table class="form-table" role="presentation"><tbody>';
		printf(
			'<tr><th scope="row">%1$s</th><td><fieldset><legend class="screen-reader-text">%1$s</legend><label for="axle-license-hub"><input type="checkbox" id="axle-license-hub" name="hub" value="1"%2$s aria-describedby="axle-license-hub-help"> %3$s</label><p class="description" id="axle-license-hub-help">%4$s</p></fieldset></td></tr>',
			esc_html__( 'Other sites', 'axle-license-tracker' ),
			checked( $settings['hub'], true, false ),
			esc_html__( 'Use this site as a hub for the licenses of other sites', 'axle-license-tracker' ),
			esc_html__( 'Adds a Sites tab. Each site is read once a day over https with an application password. The hub never changes anything on those sites.', 'axle-license-tracker' )
		);
		echo '</tbody></table></section>';
		submit_button( __( 'Save settings', 'axle-license-tracker' ) );
		echo '</form>';
	}



	/**
	 * Redirects back to the screen with a notice.
	 *
	 * @param string $notice Notice key.
	 * @param array  $args   Extra query arguments.
	 */
	private function back( string $notice, array $args = array() ): void {
		wp_safe_redirect( self::url( array_merge( $args, array( 'axle_license_notice' => $notice ) ) ) );
		exit;
	}

	/**
	 * Handles Check again.
	 */
	public function handle_recheck(): void {
		Parts::require_capability();
		check_admin_referer( 'axle_license_tracker_recheck' );
		$this->tracker->recheck();
		$this->back( 'rechecked' );
	}

	/**
	 * Handles Save details.
	 */
	public function handle_save(): void {
		Parts::require_capability();
		check_admin_referer( 'axle_license_tracker_save' );
		$id  = isset( $_REQUEST['component'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['component'] ) ) : '';
		$row = $this->tracker->row( $id );
		if ( ! $row ) {
			$this->back( 'not_found' );
			return;
		}

		$input = isset( $_POST['details'] ) && is_array( $_POST['details'] ) ? map_deep( wp_unslash( $_POST['details'] ), 'sanitize_textarea_field' ) : array();
		$input = array_intersect_key( $input, Details::fields() );

		$errors = $this->details->save( $row, $input, get_current_user_id() );
		if ( $errors ) {
			set_transient(
				'axle_license_tracker_form_' . get_current_user_id(),
				array(
					'component' => $id,
					'errors'    => $errors,
					'input'     => $input,
				),
				5 * MINUTE_IN_SECONDS
			);
			$this->back( 'invalid', array( 'edit' => $id ) );
			return;
		}

		$this->tracker->flush();
		$this->tracker->sync();
		$this->back( 'saved', array( 'edit' => $id ) );
	}

	/**
	 * Handles Ignore and Stop ignoring.
	 */
	public function handle_ignore(): void {
		Parts::require_capability();
		check_admin_referer( 'axle_license_tracker_ignore' );
		$id  = isset( $_REQUEST['component'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['component'] ) ) : '';
		$row = $this->tracker->row( $id );
		if ( ! $row ) {
			$this->back( 'not_found' );
			return;
		}

		$ignore = ! empty( $_REQUEST['ignore'] );
		$note   = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';

		$this->tracker->ignore( $id, $ignore, $note, get_current_user_id() );
		$this->back( $ignore ? 'ignored' : 'unignored', $ignore ? array( 'axle_license_ignored' => $id ) : array() );
	}

	/**
	 * Handles the settings form.
	 */
	public function handle_settings(): void {
		Parts::require_capability();
		check_admin_referer( 'axle_license_tracker_settings' );

		$this->settings->update(
			array(
				'reminder_days' => isset( $_POST['reminder_days'] ) ? sanitize_text_field( wp_unslash( $_POST['reminder_days'] ) ) : '',
				'recipients'    => isset( $_POST['recipients'] ) ? sanitize_text_field( wp_unslash( $_POST['recipients'] ) ) : '',
				'send_admin'    => ! empty( $_POST['send_admin'] ),
				'alerts'        => ! empty( $_POST['alerts'] ),
				'digest'        => ! empty( $_POST['digest'] ),
			)
		);
		// The hub goes through its own switch, which schedules the sync and fires the action.
		$this->hub->set_enabled( ! empty( $_POST['hub'] ) );

		$this->back( 'settings', array( 'tab' => 'settings' ) );
	}

	/**
	 * Handles an export download.
	 */
	public function handle_export(): void {
		Parts::require_capability();
		check_admin_referer( 'axle_license_tracker_export' );
		$format = isset( $_GET['format'] ) && 'json' === sanitize_key( wp_unslash( $_GET['format'] ) ) ? 'json' : 'csv';

		nocache_headers();
		header( 'Content-Type: ' . ( 'json' === $format ? 'application/json' : 'text/csv' ) . '; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: attachment; filename="' . Export::filename( $format ) . '"' );
		if ( 'json' === $format ) {
			echo wp_json_encode( $this->export->data(), Export::JSON_FLAGS );
			exit;
		}
		Download::send( $this->export->render( 'csv' ) );
		exit;
	}
}
