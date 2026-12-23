<?php
/**
 * Keeping the version a license paid for.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker;

defined( 'ABSPATH' ) || exit;

/**
 * For a plugin a person opts in, while its license is still good and its
 * renewal is close, the package the vendor's own updater already offers is
 * saved on this site, so the last version the license paid for stays
 * installable after the license lapses.
 *
 * - Nothing is asked of the vendor that WordPress would not ask: the package
 *   address comes from the update data, and the download uses the same safe
 *   HTTP function as core.
 * - The zip is checked before it is kept: it opens, holds the plugin's main
 *   file, that file's Version header is the version offered, and it is under
 *   a size cap.
 * - It is stored under uploads/axle-license-tracker/ in a folder and a file
 *   with random names, with deny files for Apache and IIS. On a server that
 *   ignores those, the random names are the protection, and the file is only
 *   ever served through admin-post for people who may update plugins.
 * - "Install" runs core's upgrader on the local zip.
 *
 * Plugins only; a theme package is not kept.
 */
class Keeper implements Service {

	public const OPT_IN  = '_axle_license_keep';
	public const KEPT    = '_axle_license_kept';
	public const TOGGLE  = 'axle_license_tracker_keep';
	public const FETCH   = 'axle_license_tracker_keep_now';
	public const INSTALL = 'axle_license_tracker_install_kept';
	public const GET     = 'axle_license_tracker_download_kept';
	public const TRIED   = '_axle_license_keep_tried';
	public const JOB     = 'axle_license_tracker_keep_job';
	public const FOLDER  = 'axle-license-tracker';

	/**
	 * Rows.
	 *
	 * @var Tracker
	 */
	private Tracker $tracker;

	/**
	 * Update transient reader.
	 *
	 * @var Updates
	 */
	private Updates $updates;

	/**
	 * Per-component records.
	 *
	 * @var Licenses
	 */
	private Licenses $licenses;

	/**
	 * Updates around a renewal.
	 *
	 * @var Renewal
	 */
	private Renewal $renewal;

	/**
	 * Sets up the service.
	 *
	 * @param Tracker  $tracker  Rows.
	 * @param Updates  $updates  Update transient reader.
	 * @param Licenses $licenses Per-component records.
	 * @param Renewal  $renewal  Updates around a renewal.
	 */
	public function __construct( Tracker $tracker, Updates $updates, Licenses $licenses, Renewal $renewal ) {
		$this->tracker  = $tracker;
		$this->updates  = $updates;
		$this->licenses = $licenses;
		$this->renewal  = $renewal;
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'axle_license_tracker_detected', array( $this, 'detected' ) );
		add_action( 'deleted_plugin', array( $this, 'deleted' ), 10, 2 );
		add_action( self::JOB, array( $this, 'run_job' ) );
		add_action( 'axle_license_tracker_edit_cards', array( $this, 'card' ) );
		add_action( 'admin_post_' . self::TOGGLE, array( $this, 'handle_toggle' ) );
		add_action( 'admin_post_' . self::FETCH, array( $this, 'handle_fetch' ) );
		add_action( 'admin_post_' . self::INSTALL, array( $this, 'handle_install' ) );
		add_action( 'admin_post_' . self::GET, array( $this, 'handle_download' ) );
	}

	/**
	 * The capability needed to download or install a kept version.
	 *
	 * @return string
	 */
	public static function capability(): string {
		/**
		 * Filters the capability needed to download or install a kept version.
		 *
		 * @param string $capability Default update_plugins.
		 */
		$capability = (string) apply_filters( 'axle_license_tracker_keep_capability', 'update_plugins' );

		return '' !== $capability ? $capability : 'update_plugins';
	}

	/**
	 * Days before the end of a license when its package is kept.
	 *
	 * @return int
	 */
	public static function window_days(): int {
		/**
		 * Filters how many days before a renewal or expiry a package is kept.
		 *
		 * @param int $days Default 30, from 1 to 120. Signed package links expire, so the copy has to be taken while the license is good.
		 */
		return max( 1, min( 120, (int) apply_filters( 'axle_license_tracker_keep_window_days', 30 ) ) );
	}

	/**
	 * The largest package that is kept.
	 *
	 * @return int Bytes.
	 */
	public static function max_bytes(): int {
		/**
		 * Filters the largest package that is kept, in bytes.
		 *
		 * @param int $bytes Default 50 MB.
		 */
		return max( 1024 * 1024, (int) apply_filters( 'axle_license_tracker_keep_max_bytes', 50 * MB_IN_BYTES ) );
	}

	/**
	 * The most disk space all kept packages may use together.
	 *
	 * @return int Bytes.
	 */
	public static function budget_bytes(): int {
		/**
		 * Filters the disk space all kept packages may use together, in bytes.
		 *
		 * @param int $bytes Default 250 MB.
		 */
		return max( 1024 * 1024, (int) apply_filters( 'axle_license_tracker_keep_budget_bytes', 250 * MB_IN_BYTES ) );
	}

	/**
	 * Whether a person asked for a component's package to be kept.
	 *
	 * @param string $id Component id.
	 * @return bool
	 */
	public function enabled( string $id ): bool {
		return (bool) $this->licenses->meta( $id, self::OPT_IN, false );
	}

	/**
	 * What is kept for a component.
	 *
	 * @param string $id Component id.
	 * @return array{version: string, path: string, size: int, at: int, sha: string}|null
	 */
	public function kept( string $id ): ?array {
		return self::read( $this->licenses->meta( $id, self::KEPT, null ) );
	}

	/**
	 * A stored record, cleaned.
	 *
	 * @param mixed $raw Meta value.
	 * @return array{version: string, path: string, size: int, at: int, sha: string}|null
	 */
	public static function read( $raw ): ?array {
		if ( ! is_array( $raw ) || empty( $raw['version'] ) || empty( $raw['path'] ) ) {
			return null;
		}

		return array(
			'version' => (string) $raw['version'],
			'path'    => (string) $raw['path'],
			'size'    => (int) ( $raw['size'] ?? 0 ),
			'at'      => (int) ( $raw['at'] ?? 0 ),
			'sha'     => (string) ( $raw['sha'] ?? '' ),
		);
	}

	/**
	 * Whether a package should be fetched for a row now, and if not, why.
	 *
	 * @param array      $row    Row.
	 * @param array|null $newer  Result of Renewal::newer().
	 * @param array|null $kept   What is kept already.
	 * @param bool       $opt_in Whether a person asked for it.
	 * @param int        $window Days before the end.
	 * @return string '' when it should be fetched; else off, theme, ignored, no-update, blocked, no-date, far, lifetime or kept.
	 */
	public static function eligible( array $row, ?array $newer, ?array $kept, bool $opt_in, int $window ): string {
		if ( ! $opt_in ) {
			return 'off';
		}
		if ( 'plugin' !== $row['kind'] ) {
			return 'theme';
		}
		if ( $row['ignored'] ) {
			return 'ignored';
		}
		if ( ! $newer ) {
			return 'no-update';
		}
		if ( ! $newer['downloadable'] ) {
			return 'blocked';
		}
		if ( 'lifetime' === $row['cycle'] ) {
			return 'lifetime';
		}
		if ( null === $row['days_left'] || $row['days_left'] < 0 ) {
			return 'no-date';
		}
		if ( $row['days_left'] > $window ) {
			return 'far';
		}
		if ( $kept && version_compare( $kept['version'], $newer['to'], '>=' ) ) {
			return 'kept';
		}

		return '';
	}

	/**
	 * After a detection run, from cron or WP-CLI only: queue what is due.
	 *
	 * The download does not run here. This runs inside the daily job that also
	 * sends the renewal reminders, so a slow vendor must not be able to stop
	 * them. Each package gets its own single event instead.
	 *
	 * @param mixed $rows Rows.
	 */
	public function detected( $rows ): void {
		$cron = function_exists( 'wp_doing_cron' ) && wp_doing_cron();
		$cli  = defined( 'WP_CLI' ) && WP_CLI;
		if ( ! $cron && ! $cli ) {
			return;
		}
		$this->prune( (array) $rows );
		$queued = 0;
		foreach ( (array) $rows as $id => $row ) {
			if ( ! is_array( $row ) || ! $this->enabled( (string) $id ) ) {
				continue;
			}
			// A few downloads in one run: a site with many opted-in plugins catches up over the next days.
			if ( $queued >= 3 ) {
				break;
			}
			$id = (string) $id;
			if ( '' !== $this->why_not( $row ) || wp_next_scheduled( self::JOB, array( $id ) ) ) {
				continue;
			}
			if ( self::wait_seconds( $this->tried( $id ), time() ) > 0 ) {
				continue;
			}
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::JOB, array( $id ) );
			++$queued;
		}
	}

	/**
	 * A plugin was deleted: its kept package goes with it.
	 *
	 * @param mixed $file    Plugin file.
	 * @param mixed $deleted Whether the delete worked.
	 */
	public function deleted( $file, $deleted = true ): void {
		if ( ! $deleted || ! is_string( $file ) || '' === $file ) {
			return;
		}
		if ( $this->licenses->find( 'plugin:' . $file ) ) {
			$this->discard( 'plugin:' . $file );
		}
	}

	/**
	 * Deletes the kept packages of plugins that are no longer installed.
	 * Catches deletes made by hand, over FTP, or on another site of a network.
	 *
	 * @param array $rows Every installed component, by id. An empty list means the scan failed, so nothing is pruned.
	 */
	private function prune( array $rows ): void {
		if ( ! $rows ) {
			return;
		}
		foreach ( array_keys( $this->licenses->all() ) as $id ) {
			$id = (string) $id;
			if ( 0 === strpos( $id, 'plugin:' ) && ! isset( $rows[ $id ] ) ) {
				$this->discard( $id );
			}
		}
	}

	/**
	 * The single event: keeps one package.
	 *
	 * @param mixed $id Component id.
	 */
	public function run_job( $id ): void {
		$id  = (string) $id;
		$row = '' !== $id ? $this->tracker->row( $id ) : null;
		if ( ! $row || ! $this->enabled( $id ) || '' !== $this->why_not( (array) $row ) ) {
			return;
		}
		$this->keep( (array) $row );
	}

	/**
	 * What the last failed try left behind.
	 *
	 * @param string $id Component id.
	 * @return array{at: int, reason: string, fails: int}|null
	 */
	public function tried( string $id ): ?array {
		$raw = $this->licenses->meta( $id, self::TRIED, null );
		if ( ! is_array( $raw ) || empty( $raw['reason'] ) ) {
			return null;
		}

		return array(
			'at'     => (int) ( $raw['at'] ?? 0 ),
			'reason' => (string) $raw['reason'],
			'fails'  => max( 1, (int) ( $raw['fails'] ?? 1 ) ),
		);
	}

	/**
	 * Seconds to wait before a failed package is fetched again.
	 *
	 * @param array{at: int, reason: string, fails: int}|null $tried What the last try left behind.
	 * @param int                                             $now   Current time.
	 * @return int 0 when it may be tried now.
	 */
	public static function wait_seconds( ?array $tried, int $now ): int {
		if ( ! $tried ) {
			return 0;
		}
		/**
		 * Filters the days to wait after the first, second and later failed tries of a package.
		 *
		 * @param int[] $days Default 1, 3 and 7. Zero entries are dropped.
		 */
		$days = array_values( array_filter( array_map( 'absint', (array) apply_filters( 'axle_license_tracker_keep_backoff_days', array( 1, 3, 7 ) ) ) ) );
		if ( ! $days ) {
			$days = array( 1, 3, 7 );
		}
		$wait = $days[ min( $tried['fails'], count( $days ) ) - 1 ];

		return max( 0, $tried['at'] + $wait * DAY_IN_SECONDS - $now );
	}

	/**
	 * Why a row is not fetched now.
	 *
	 * @param array $row Row.
	 * @return string See eligible().
	 */
	public function why_not( array $row ): string {
		$id = (string) $row['id'];

		return self::eligible( $row, $this->renewal->newer( $row ), $this->kept( $id ), $this->enabled( $id ), self::window_days() );
	}

	/**
	 * The folder for kept packages.
	 *
	 * @return string Absolute path, no trailing slash. '' when uploads are not usable.
	 */
	public static function base_dir(): string {
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return '';
		}

		return rtrim( (string) $uploads['basedir'], '/\\' ) . '/' . self::FOLDER;
	}

	/**
	 * Checks a package: it opens, holds the plugin's main file, and that file has the expected version.
	 *
	 * @param string $path    Zip on disk.
	 * @param string $file    Plugin file, such as folder/file.php.
	 * @param string $version Expected version.
	 * @return string '' when the package is good; else a reason code: no-zip, unreadable, unsafe, too-big, no-main or version.
	 */
	public static function validate( string $path, string $file, string $version ): string {
		if ( ! class_exists( '\ZipArchive' ) ) {
			return 'no-zip';
		}
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $path ) ) {
			return 'unreadable';
		}

		$main     = '';
		$expected = false !== strpos( $file, '/' ) ? $file : basename( $file );
		$total    = 0;
		$count    = $zip->count();
		for ( $i = 0; $i < $count; $i++ ) {
			$stat = $zip->statIndex( $i );
			if ( ! is_array( $stat ) ) {
				continue;
			}
			$name = str_replace( '\\', '/', (string) $stat['name'] );
			if ( '' === $name || '/' === $name[0] || preg_match( '#(^|/)\.\.(/|$)#', $name ) || preg_match( '#^[A-Za-z]:#', $name ) ) {
				$zip->close();
				return 'unsafe';
			}
			$total += (int) $stat['size'];
			if ( $name === $expected ) {
				$main = $name;
			}
		}

		/**
		 * Filters the most a kept package may unpack to, in bytes.
		 *
		 * @param int $bytes Default ten times the size cap.
		 */
		if ( $total > (int) apply_filters( 'axle_license_tracker_keep_unpacked_bytes', 10 * self::max_bytes() ) ) {
			$zip->close();
			return 'too-big';
		}
		if ( '' === $main ) {
			$zip->close();
			return 'no-main';
		}
		$head = $zip->getFromName( $main, 8192 );
		$zip->close();

		return is_string( $head ) && self::header_version( $head ) === $version ? '' : 'version';
	}

	/**
	 * The Version header of a plugin file.
	 *
	 * @param string $head Start of the file.
	 * @return string
	 */
	public static function header_version( string $head ): string {
		return preg_match( '/^[ \t\/*#@]*Version:[ \t]*(\S[^\r\n]*?)[ \t]*(?:\*\/)?\r?$/mi', str_replace( "\r", "\n", $head ), $match ) ? trim( $match[1] ) : '';
	}

	/**
	 * Total size of every kept package.
	 *
	 * @param string $except Component whose package is about to be replaced.
	 * @return int Bytes.
	 */
	public function used_bytes( string $except = '' ): int {
		$total = 0;
		foreach ( array_keys( $this->licenses->all() ) as $id ) {
			$kept   = (string) $id !== $except ? $this->kept( (string) $id ) : null;
			$total += $kept ? $kept['size'] : 0;
		}

		return $total;
	}

	/**
	 * Fetches, checks and stores the package of a row.
	 *
	 * @param array $row Row.
	 * @return string '' when it is kept; else a reason code from eligible() or validate(), or download, budget, disk.
	 */
	public function keep( array $row ): string {
		$id    = (string) $row['id'];
		$newer = $this->renewal->newer( $row );
		$entry = $this->updates->entry( $row );
		if ( ! $newer || ! $entry || '' === $entry['package'] || 0 !== strpos( $entry['package'], 'http' ) ) {
			return 'no-update';
		}
		$base = self::base_dir();
		if ( '' === $base ) {
			return 'disk';
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		$tmp = download_url( $entry['package'], 300 );
		if ( is_wp_error( $tmp ) ) {
			$this->record_try( $id, 'download' );
			return 'download';
		}

		$reason = filesize( $tmp ) > self::max_bytes() ? 'too-big' : self::validate( $tmp, (string) $row['file'], $newer['to'] );
		$size   = (int) filesize( $tmp );
		if ( '' === $reason && $this->used_bytes( $id ) + $size > self::budget_bytes() ) {
			$reason = 'budget';
		}
		$old = $this->kept( $id );
		if ( '' === $reason ) {
			$reason = $this->store( $tmp, $id, $newer['to'], $size );
		}
		wp_delete_file( $tmp );

		$this->record_try( $id, $reason );

		if ( '' === $reason ) {
			if ( $old ) {
				self::delete_file( $old['path'] );
			}
			$this->tracker->flush();

			/**
			 * Fires when the package of a version is kept.
			 *
			 * @param array  $row     Component row.
			 * @param string $version The version kept.
			 * @param int    $size    Size in bytes.
			 */
			do_action( 'axle_license_tracker_package_kept', $row, $newer['to'], $size );
		}

		return $reason;
	}

	/**
	 * Remembers how a try ended, so a failure is not repeated every day.
	 *
	 * @param string $id     Component id.
	 * @param string $reason '' for success, else a reason code.
	 */
	private function record_try( string $id, string $reason ): void {
		if ( '' === $reason ) {
			$this->licenses->set_meta( $id, self::TRIED, null );
			return;
		}
		$before = $this->tried( $id );
		$this->licenses->set_meta(
			$id,
			self::TRIED,
			array(
				'at'     => time(),
				'reason' => $reason,
				'fails'  => $before ? $before['fails'] + 1 : 1,
			)
		);
	}

	/**
	 * Moves a checked package into the private folder and records it.
	 *
	 * @param string $tmp     Checked zip.
	 * @param string $id      Component id.
	 * @param string $version Version.
	 * @param int    $size    Bytes.
	 * @return string '' on success, else disk.
	 */
	private function store( string $tmp, string $id, string $version, int $size ): string {
		$base = self::base_dir();
		if ( '' === $base || ! wp_mkdir_p( $base ) ) {
			return 'disk';
		}
		self::protect( $base );

		$relative = wp_generate_password( 24, false ) . '/' . wp_generate_password( 24, false ) . '.zip';
		$target   = $base . '/' . $relative;
		if ( ! wp_mkdir_p( dirname( $target ) ) ) {
			return 'disk';
		}
		self::protect( dirname( $target ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_copy -- Inside uploads/axle-license-tracker, a folder this plugin owns.
		if ( ! copy( $tmp, $target ) ) {
			return 'disk';
		}

		$this->licenses->set_meta(
			$id,
			self::KEPT,
			array(
				'version' => $version,
				'path'    => $relative,
				'size'    => $size,
				'at'      => time(),
				'sha'     => (string) hash_file( 'sha256', $target ),
			)
		);

		return '';
	}

	/**
	 * Puts files in a folder that stop it from being listed or read on Apache and IIS, and from being listed anywhere.
	 *
	 * @param string $dir Folder.
	 */
	private static function protect( string $dir ): void {
		$files = array(
			'index.php'  => "<?php\n// Silence is golden.\n",
			'.htaccess'  => "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
		);
		foreach ( $files as $name => $body ) {
			if ( ! file_exists( $dir . '/' . $name ) ) {
				// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents -- Inside uploads/axle-license-tracker, a folder this plugin owns.
				file_put_contents( $dir . '/' . $name, $body );
			}
		}
	}

	/**
	 * Deletes a kept file and its random folder.
	 *
	 * @param string $relative Path under the kept folder.
	 */
	public static function delete_file( string $relative ): void {
		$base = self::base_dir();
		if ( '' === $base || '' === $relative || false !== strpos( $relative, '..' ) ) {
			return;
		}
		$path = $base . '/' . $relative;
		if ( is_file( $path ) ) {
			wp_delete_file( $path );
		}
		foreach ( array( 'index.php', '.htaccess', 'web.config' ) as $name ) {
			if ( is_file( dirname( $path ) . '/' . $name ) ) {
				wp_delete_file( dirname( $path ) . '/' . $name );
			}
		}
		if ( dirname( $path ) !== $base && is_dir( dirname( $path ) ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
			( new \WP_Filesystem_Direct( null ) )->rmdir( dirname( $path ) );
		}
	}

	/**
	 * Turns keeping on or off for a component. Turning it off deletes what is kept.
	 *
	 * @param string $id Component id.
	 * @param bool   $on On or off.
	 */
	public function set_enabled( string $id, bool $on ): void {
		$this->licenses->set_meta( $id, self::OPT_IN, $on ? 1 : null );
		if ( ! $on ) {
			$this->discard( $id );
		}
		$this->tracker->flush();
	}

	/**
	 * Deletes the kept package of a component.
	 *
	 * @param string $id Component id.
	 * @return bool Whether something was deleted.
	 */
	public function discard( string $id ): bool {
		$kept = $this->kept( $id );
		if ( ! $kept ) {
			return false;
		}
		self::delete_file( $kept['path'] );
		$this->licenses->set_meta( $id, self::KEPT, null );

		/**
		 * Fires when a kept package is deleted.
		 *
		 * @param string $id   Component id.
		 * @param array  $kept version, size and at of what was deleted.
		 */
		do_action( 'axle_license_tracker_package_removed', $id, $kept );

		return true;
	}

	/**
	 * The path of a kept file, when it is still there and unchanged.
	 *
	 * @param array $kept Kept record.
	 * @return string '' when it is missing or does not match its checksum.
	 */
	public static function file_of( array $kept ): string {
		$base = self::base_dir();
		if ( '' === $base || false !== strpos( $kept['path'], '..' ) ) {
			return '';
		}
		$path = $base . '/' . $kept['path'];

		return is_file( $path ) && '' !== $kept['sha'] && hash_equals( $kept['sha'], (string) hash_file( 'sha256', $path ) ) ? $path : '';
	}

	/**
	 * Installs the kept version over the installed one, with core's upgrader.
	 *
	 * @param array $row Row.
	 * @return string '' on success, else a message for people.
	 */
	public function install( array $row ): string {
		$id   = (string) $row['id'];
		$kept = $this->kept( $id );
		if ( ! $kept ) {
			return __( 'Nothing is kept for this plugin.', 'axle-license-tracker' );
		}
		if ( version_compare( $kept['version'], (string) $row['version'], '<=' ) ) {
			return __( 'The installed version is the kept version or newer.', 'axle-license-tracker' );
		}
		$path = self::file_of( $kept );
		if ( '' === $path || '' !== self::validate( $path, (string) $row['file'], $kept['version'] ) ) {
			return __( 'The kept file is missing or was changed, so it was not installed.', 'axle-license-tracker' );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$copy = wp_tempnam( 'axle-kept.zip' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_copy -- A working copy in the temporary folder, which the upgrader deletes.
		if ( ! $copy || ! copy( $path, $copy ) ) {
			return __( 'The kept file could not be copied to the temporary folder.', 'axle-license-tracker' );
		}

		$marker = 'axle-license-tracker-kept://' . $id;
		$filter = static function ( $reply, $package ) use ( $marker, $copy ) {
			return $package === $marker ? $copy : $reply;
		};
		add_filter( 'upgrader_pre_download', $filter, 10, 2 );

		$file    = (string) $row['file'];
		$active  = is_plugin_active( $file );
		$network = is_plugin_active_for_network( $file );

		$upgrader = new \Plugin_Upgrader( new \Automatic_Upgrader_Skin() );
		$upgrader->init();
		$upgrader->upgrade_strings();

		// The same hooks Plugin_Upgrader::upgrade() sets, so the plugin is switched off while its files change and back on after.
		add_filter( 'upgrader_pre_install', array( $upgrader, 'deactivate_plugin_before_upgrade' ), 10, 2 );
		add_filter( 'upgrader_pre_install', array( $upgrader, 'active_before' ), 10, 2 );
		add_filter( 'upgrader_clear_destination', array( $upgrader, 'delete_old_plugin' ), 10, 4 );
		add_filter( 'upgrader_post_install', array( $upgrader, 'active_after' ), 10, 2 );

		$result = $upgrader->run( self::upgrade_args( $file, $marker ) );

		remove_filter( 'upgrader_pre_install', array( $upgrader, 'deactivate_plugin_before_upgrade' ), 10 );
		remove_filter( 'upgrader_pre_install', array( $upgrader, 'active_before' ), 10 );
		remove_filter( 'upgrader_clear_destination', array( $upgrader, 'delete_old_plugin' ), 10 );
		remove_filter( 'upgrader_post_install', array( $upgrader, 'active_after' ), 10 );
		remove_filter( 'upgrader_pre_download', $filter, 10 );

		$activation = $active ? self::reactivate( $file, $network, is_wp_error( $result ) || ! $result ) : null;
		if ( is_file( $copy ) ) {
			wp_delete_file( $copy );
		}
		wp_clean_plugins_cache( true );
		$this->tracker->flush();

		if ( is_wp_error( $result ) ) {
			return $result->get_error_message();
		}
		if ( ! $result ) {
			return __( 'WordPress could not install the kept version. It may need file access details.', 'axle-license-tracker' );
		}

		/**
		 * Fires after a kept version was installed.
		 *
		 * @param array  $row     Component row before the install.
		 * @param string $version The version installed.
		 */
		do_action( 'axle_license_tracker_kept_installed', $row, $kept['version'] );

		if ( is_wp_error( $activation ) ) {
			return sprintf(
				/* translators: %s: error message from WordPress */
				__( 'The kept version is installed, but the plugin could not be switched back on: %s', 'axle-license-tracker' ),
				$activation->get_error_message()
			);
		}

		return '';
	}

	/**
	 * Turns a plugin that was active back on. Core's update screen does this from its skin; this skin does not.
	 *
	 * After a failed copy the old folder is only put back when the request shuts down, so activating now
	 * would find no file. It waits until just after core's restore.
	 *
	 * @param string $file    Plugin file.
	 * @param bool   $network Whether it was active for the network.
	 * @param bool   $failed  Whether the install failed.
	 * @return \WP_Error|null The activation error, when it ran now.
	 */
	public static function reactivate( string $file, bool $network, bool $failed ): ?\WP_Error {
		$activate = static function () use ( $file, $network ): ?\WP_Error {
			wp_clean_plugins_cache( false );
			$error = is_plugin_active( $file ) ? null : activate_plugin( $file, '', $network );

			return is_wp_error( $error ) ? $error : null;
		};

		if ( ! $failed ) {
			return $activate();
		}

		// Core's restore runs on this action at priority 10.
		add_action(
			'shutdown',
			static function () use ( $activate ): void {
				$activate();
			},
			20,
			0
		);

		return null;
	}

	/**
	 * Arguments for the upgrader run that installs a kept package.
	 *
	 * Like core's own plugin update, the old folder is moved to the temporary backup first, so a failed copy puts it back.
	 *
	 * @param string $file    Plugin file, such as folder/file.php.
	 * @param string $package Package address the pre-download filter answers.
	 * @return array
	 */
	public static function upgrade_args( string $file, string $package ): array {
		$extra = array(
			'plugin' => $file,
			'type'   => 'plugin',
			'action' => 'update',
		);
		if ( false !== strpos( $file, '/' ) ) {
			$extra['temp_backup'] = array(
				'slug' => dirname( $file ),
				'src'  => WP_PLUGIN_DIR,
				'dir'  => 'plugins',
			);
		}

		return array(
			'package'           => $package,
			'destination'       => WP_PLUGIN_DIR,
			'clear_destination' => true,
			'clear_working'     => true,
			'hook_extra'        => $extra,
		);
	}

	/**
	 * Words for a reason code.
	 *
	 * @param string $reason Code from eligible(), keep() or validate().
	 * @return string
	 */
	public static function reason_text( string $reason ): string {
		$texts = array(
			'off'        => __( 'Not kept: keeping is off for this plugin.', 'axle-license-tracker' ),
			'theme'      => __( 'Not kept: only plugins can be kept, not themes.', 'axle-license-tracker' ),
			'ignored'    => __( 'Not kept: this license is ignored.', 'axle-license-tracker' ),
			'no-update'  => __( 'Nothing to keep yet: the vendor offers no newer version with a download.', 'axle-license-tracker' ),
			'blocked'    => __( 'Cannot be kept: the vendor offers a newer version, but this site cannot download it.', 'axle-license-tracker' ),
			'lifetime'   => __( 'Nothing to keep for: a lifetime license does not lapse.', 'axle-license-tracker' ),
			'no-date'    => __( 'Not kept yet: no renewal or expiry date is known. Add the renewal date, so the copy is taken before it passes.', 'axle-license-tracker' ),
			'far'        => __( 'Waiting: the copy is taken in the last days before the license ends.', 'axle-license-tracker' ),
			'kept'       => __( 'The newest version is kept.', 'axle-license-tracker' ),
			'no-zip'     => __( 'Not kept: the PHP zip extension is missing on this server.', 'axle-license-tracker' ),
			'unreadable' => __( 'Not kept: the download was not a readable zip file.', 'axle-license-tracker' ),
			'unsafe'     => __( 'Not kept: the zip file holds paths that are not safe.', 'axle-license-tracker' ),
			'too-big'    => __( 'Not kept: the package is bigger than the size limit.', 'axle-license-tracker' ),
			'no-main'    => __( 'Not kept: the zip file does not hold the plugin\'s main file.', 'axle-license-tracker' ),
			'version'    => __( 'Not kept: the version inside the zip file is not the version the vendor offered.', 'axle-license-tracker' ),
			'download'   => __( 'Not kept: the download failed. It is tried again later, after a wait that grows from one day to a week.', 'axle-license-tracker' ),
			'budget'     => __( 'Not kept: the disk space set aside for kept packages is used up.', 'axle-license-tracker' ),
			'disk'       => __( 'Not kept: this site cannot write to the uploads folder.', 'axle-license-tracker' ),
		);

		return $texts[ $reason ] ?? '';
	}

	/**
	 * The "Keep the update the license paid for" card of the edit screen.
	 *
	 * @param mixed $row Row.
	 */
	public function card( $row ): void {
		if ( ! is_array( $row ) || ! $row['tracked'] || 'plugin' !== $row['kind'] ) {
			return;
		}
		$id      = (string) $row['id'];
		$enabled = $this->enabled( $id );
		$kept    = $this->kept( $id );

		echo '<section class="axle-card axle-license-keep" aria-labelledby="axle-license-keep"><h2 class="axle-card__title" id="axle-license-keep">' . esc_html__( 'Keep the update the license paid for', 'axle-license-tracker' ) . '</h2>';
		echo '<p>' . esc_html__( 'In the last days before the license ends, save the newest version the vendor offers on this site. If the license lapses, that version can still be installed. The file is private: only people who can update plugins can download or install it.', 'axle-license-tracker' ) . '</p>';

		printf( '<form method="post" action="%s"><input type="hidden" name="action" value="%s"><input type="hidden" name="component" value="%s"><input type="hidden" name="on" value="%d">', esc_url( Admin\Parts::post_url() ), esc_attr( self::TOGGLE ), esc_attr( $id ), $enabled ? 0 : 1 );
		Admin\Parts::nonce( self::TOGGLE );
		submit_button( $enabled ? __( 'Stop keeping', 'axle-license-tracker' ) : __( 'Keep the newest version', 'axle-license-tracker' ), 'secondary', 'axle-license-keep-toggle', false );
		echo '</form>';

		if ( $enabled ) {
			$reason = $this->why_not( $row );
			if ( '' !== $reason && ! ( 'kept' === $reason && $kept ) ) {
				echo '<p class="description">' . esc_html( self::reason_text( $reason ) ) . '</p>';
			}
			if ( in_array( $reason, array( '', 'far', 'no-date' ), true ) ) {
				printf( '<form method="post" action="%s"><input type="hidden" name="action" value="%s"><input type="hidden" name="component" value="%s">', esc_url( Admin\Parts::post_url() ), esc_attr( self::FETCH ), esc_attr( $id ) );
				Admin\Parts::nonce( self::FETCH );
				submit_button( __( 'Keep it now', 'axle-license-tracker' ), 'secondary', 'axle-license-keep-now', false );
				echo '</form>';
			}
		}

		if ( $kept ) {
			$newer_installed = version_compare( $kept['version'], (string) $row['version'], '>' );
			/* translators: 1: version, 2: size, 3: date. */
			echo '<p><strong>' . esc_html( sprintf( __( 'Kept: version %1$s (%2$s), saved on %3$s.', 'axle-license-tracker' ), $kept['version'], size_format( $kept['size'] ), Format::day( $kept['at'] ) ) ) . '</strong></p>';
			if ( current_user_can( self::capability() ) ) {
				$download = wp_nonce_url(
					add_query_arg(
						array(
							'action'    => self::GET,
							'component' => $id,
						),
						admin_url( 'admin-post.php' ) 
					),
					self::GET 
				);
				printf( '<p><a class="button" href="%1$s">%2$s</a></p>', esc_url( $download ), esc_html__( 'Download the kept zip file', 'axle-license-tracker' ) );
				if ( $newer_installed ) {
					Admin\Parts::confirm(
						'axle-license-install-kept',
						/* translators: %s: version. */
						sprintf( __( 'Install kept %s', 'axle-license-tracker' ), $kept['version'] ),
						/* translators: %s: version. */
						sprintf( __( 'Install version %s?', 'axle-license-tracker' ), $kept['version'] ),
						__( 'It replaces the installed plugin files with the kept ones, the way an update does. Rehearse the update first if you can, and take a backup.', 'axle-license-tracker' ),
						self::INSTALL,
						array( 'component' => $id ),
						__( 'Install the kept version', 'axle-license-tracker' )
					);
				} else {
					echo '<p class="description">' . esc_html__( 'The installed version is already this one or newer.', 'axle-license-tracker' ) . '</p>';
				}
			}
		}
		echo '</section>';
	}

	/**
	 * Common checks of a handler, after its nonce: the capability and a plugin row.
	 *
	 * @param bool $management Whether the person must manage licenses too.
	 * @return array Row.
	 */
	private function row_for( bool $management ): array {
		if ( $management ) {
			Admin\Parts::require_capability();
		}
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to keep or install plugin updates.', 'axle-license-tracker' ), 403 );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Every handler checks its nonce before it calls this.
		$id  = isset( $_REQUEST['component'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['component'] ) ) : '';
		$row = '' !== $id ? $this->tracker->row( $id ) : null;
		if ( ! $row || 'plugin' !== $row['kind'] || ! current_user_can( 'update_plugins' ) ) {
			Admin\Parts::redirect( array(), 'error', Messages::get( 'not_found' ) );
		}

		return (array) $row;
	}

	/**
	 * Handles Keep and Stop keeping.
	 */
	public function handle_toggle(): void {
		check_admin_referer( self::TOGGLE );
		$row = $this->row_for( true );
		$on  = ! empty( $_POST['on'] );
		$this->set_enabled( (string) $row['id'], $on );
		$back = array( 'edit' => $row['id'] );
		if ( $on ) {
			/* translators: %s: plugin name. */
			Admin\Parts::redirect( $back, 'success', sprintf( __( 'Keeping is on for %s. The package is saved in the last days before its license ends.', 'axle-license-tracker' ), $row['name'] ) );
		}
		/* translators: %s: plugin name. */
		Admin\Parts::redirect( $back, 'success', sprintf( __( 'Keeping is off for %s, and the saved package was deleted.', 'axle-license-tracker' ), $row['name'] ) );
	}

	/**
	 * Handles "Keep it now": fetches the package at once.
	 */
	public function handle_fetch(): void {
		check_admin_referer( self::FETCH );
		$row    = $this->row_for( true );
		$reason = $this->keep( $row );
		Admin\Parts::redirect( array( 'edit' => $row['id'] ), '' === $reason ? 'success' : 'error', '' === $reason ? __( 'The newest version is kept.', 'axle-license-tracker' ) : self::reason_text( $reason ) );
	}

	/**
	 * Handles the install of a kept version.
	 */
	public function handle_install(): void {
		check_admin_referer( self::INSTALL );
		$row   = $this->row_for( true );
		$error = $this->install( $row );
		$back  = array( 'edit' => $row['id'] );
		if ( '' !== $error ) {
			Admin\Parts::redirect( $back, 'error', $error );
		}
		/* translators: %s: plugin name. */
		Admin\Parts::redirect( $back, 'success', sprintf( __( 'The kept version of %s is installed.', 'axle-license-tracker' ), $row['name'] ) );
	}

	/**
	 * Sends a kept zip file.
	 */
	public function handle_download(): void {
		check_admin_referer( self::GET );
		$row  = $this->row_for( false );
		$kept = $this->kept( (string) $row['id'] );
		$path = $kept ? self::file_of( $kept ) : '';
		if ( ! $kept || '' === $path ) {
			wp_die( esc_html__( 'The kept file is missing or was changed.', 'axle-license-tracker' ), 404 );
		}

		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( (string) $row['slug'] . '-' . $kept['version'] . '.zip' ) . '"' );
		Download::prepare_stream();
		if ( ! Download::compressing() ) {
			header( 'Content-Length: ' . (int) filesize( $path ) );
		}
		Download::send_file( $path );
		exit;
	}
}
