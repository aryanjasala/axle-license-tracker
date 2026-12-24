<?php
/**
 * Plugin bootstrap.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker;

use AryanX\Axle\LicenseTracker\Admin\CostsScreen;
use AryanX\Axle\LicenseTracker\Admin\UpgradeScreen;
use AryanX\Axle\LicenseTracker\Admin\DashboardWidget;
use AryanX\Axle\LicenseTracker\Admin\HubScreen;
use AryanX\Axle\LicenseTracker\Admin\Page;
use AryanX\Axle\LicenseTracker\Admin\PluginsScreen;
use AryanX\Axle\LicenseTracker\Admin\FamilyLine;
use AryanX\Axle\LicenseTracker\Cli\Command;
use AryanX\Axle\LicenseTracker\Cli\FeedCommand;
use AryanX\Axle\LicenseTracker\Cli\HubCommand;
use AryanX\Axle\LicenseTracker\Health\SiteHealth;
use AryanX\Axle\LicenseTracker\Hub\Hub;
use AryanX\Axle\LicenseTracker\Hub\Remote;
use AryanX\Axle\LicenseTracker\Hub\Sites;
use AryanX\Axle\LicenseTracker\Rest\ReportController;

defined( 'ABSPATH' ) || exit;

/**
 * Creates the shared objects once and registers their hooks.
 */
final class Plugin {

	/**
	 * The running instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Detection store.
	 *
	 * @var Store
	 */
	private Store $store;

	/**
	 * Installed components.
	 *
	 * @var Inventory
	 */
	private Inventory $inventory;

	/**
	 * Update transient reader.
	 *
	 * @var Updates
	 */
	private Updates $updates;

	/**
	 * Fingerprint scan.
	 *
	 * @var Scanner
	 */
	private Scanner $scanner;

	/**
	 * Per-component records.
	 *
	 * @var Licenses
	 */
	private Licenses $licenses;

	/**
	 * Manual details.
	 *
	 * @var Details
	 */
	private Details $details;

	/**
	 * Rows.
	 *
	 * @var Tracker
	 */
	private Tracker $tracker;

	/**
	 * The report.
	 *
	 * @var Report
	 */
	private Report $report;

	/**
	 * Reminders.
	 *
	 * @var Reminders
	 */
	private Reminders $reminders;

	/**
	 * Updates around a renewal.
	 *
	 * @var Renewal
	 */
	private Renewal $renewal;

	/**
	 * Exports.
	 *
	 * @var Export
	 */
	private Export $export;

	/**
	 * "Mark as renewed".
	 *
	 * @var MarkRenewed
	 */
	private MarkRenewed $mark;

	/**
	 * Copies of the site.
	 *
	 * @var Copies
	 */
	private Copies $copies;

	/**
	 * Key changes.
	 *
	 * @var KeyHistory
	 */
	private KeyHistory $keys;

	/**
	 * Usage at renewal time.
	 *
	 * @var Usage
	 */
	private Usage $usage;

	/**
	 * Kept packages.
	 *
	 * @var Keeper
	 */
	private Keeper $keeper;

	/**
	 * Asking the owner of a license.
	 *
	 * @var Ask
	 */
	private Ask $ask;

	/**
	 * The upgrade check.
	 *
	 * @var Readiness
	 */
	private Readiness $readiness;

	/**
	 * The hub.
	 *
	 * @var Hub
	 */
	private Hub $hub;

	/**
	 * The calendar feed.
	 *
	 * @var Calendar
	 */
	private Calendar $calendar;

	/**
	 * Starts the plugin. Runs on `plugins_loaded`.
	 */
	public static function boot(): void {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->register();
		}
	}

	/**
	 * The running instance.
	 *
	 * @return Plugin|null
	 */
	public static function instance(): ?Plugin {
		return self::$instance;
	}

	/**
	 * Builds the shared objects.
	 */
	private function __construct() {
		$this->settings  = new Settings();
		$this->store     = new Store();
		$this->inventory = new Inventory();
		$this->updates   = new Updates( $this->store );
		$this->scanner   = new Scanner( $this->store, $this->inventory );
		$this->licenses  = new Licenses();
		$this->details   = new Details( $this->licenses );
		$registry        = new Registry();
		$vendors         = new Vendors();
		$this->tracker   = new Tracker(
			$this->inventory,
			$this->store,
			$this->updates,
			$this->scanner,
			new Classifier( $this->updates, $this->scanner, $vendors, $registry ),
			$registry,
			$vendors,
			$this->licenses,
			new Bundles( $this->store ),
			$this->settings
		);
		$this->report    = new Report( $this->tracker );
		$this->renewal   = new Renewal( $this->tracker, $this->updates, $this->licenses );
		$this->reminders = new Reminders( $this->tracker, $this->licenses, $this->settings, $this->store, $this->renewal );
		$this->export    = new Export( $this->report );
		$this->mark      = new MarkRenewed( $this->tracker, $this->licenses );
		$this->copies    = new Copies( $this->tracker, $this->licenses );
		$this->keys      = new KeyHistory( $this->tracker, $this->licenses );
		$this->usage     = new Usage( $this->tracker, $this->licenses );
		$this->keeper    = new Keeper( $this->tracker, $this->updates, $this->licenses, $this->renewal );
		$this->ask       = new Ask( $this->tracker, $this->licenses, $this->usage );
		$this->readiness = new Readiness( $this->tracker, $this->scanner );
		$sites           = new Sites();
		$this->hub       = new Hub( $this->settings, $sites, new Remote( $sites ), $this->tracker );
		$this->calendar  = new Calendar( $this->tracker, $this->hub );
	}

	/**
	 * The rows, for other plugins.
	 *
	 * @return Tracker
	 */
	public function tracker(): Tracker {
		return $this->tracker;
	}

	/**
	 * The report, for other plugins.
	 *
	 * @return Report
	 */
	public function report(): Report {
		return $this->report;
	}

	/**
	 * The kept packages, for other plugins.
	 *
	 * @return Keeper
	 */
	public function keeper(): Keeper {
		return $this->keeper;
	}

	/**
	 * The hub, for other plugins.
	 *
	 * @return Hub
	 */
	public function hub(): Hub {
		return $this->hub;
	}

	/**
	 * Registers the services.
	 */
	private function register(): void {
		Upgrade::maybe_run();

		$hub_screen   = new HubScreen( $this->hub );
		$costs_screen = new CostsScreen( $this->hub, $this->calendar );
		$upgrade      = new UpgradeScreen( $this->readiness );
		$services     = array(
			$this->inventory,
			$this->updates,
			$this->scanner,
			$this->licenses,
			$this->reminders,
			$this->renewal,
			$this->mark,
			$this->copies,
			$this->keys,
			$this->usage,
			$this->keeper,
			$this->ask,
			new Privacy( $this->licenses ),
			$this->hub,
			$this->calendar,
			$hub_screen,
			$costs_screen,
			$upgrade,
			new Page( $this->tracker, $this->details, $this->settings, $this->export, $this->hub, $hub_screen, $costs_screen, $upgrade ),
			new PluginsScreen( $this->tracker ),
			new DashboardWidget( $this->tracker ),
			new SiteHealth( $this->tracker, $this->hub ),
			new ReportController( $this->report ),
			new FamilyLine(),
		);

		foreach ( $services as $service ) {
			$service->register();
		}

		// A new site of a network gets the License reporter role when the plugin is network-active.
		add_action( 'wp_initialize_site', array( Lifecycle::class, 'initialize_site' ), 200 );

		// A new plugin or a new version gets its fingerprint scan in the background.
		add_action( 'upgrader_process_complete', array( $this->scanner, 'schedule' ) );
		add_action( 'activated_plugin', array( $this->scanner, 'schedule' ) );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'axle-license-tracker', new Command( $this->tracker, $this->details, $this->reminders, $this->export, $this->hub, $this->mark, $this->copies, $this->keys, $this->usage, $this->keeper, $this->ask, $this->readiness ) );
			\WP_CLI::add_command( 'axle-license-tracker hub', new HubCommand( $this->hub ) );
			\WP_CLI::add_command( 'axle-license-tracker feed', new FeedCommand( $this->calendar ) );
		}
	}
}
