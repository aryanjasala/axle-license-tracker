<?php
/**
 * Whether a product is still used on the site, shown where its renewal is decided.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Three facts per product: whether it is active and since when (recorded as
 * it is activated and deactivated), how many posts hold one of its shortcodes
 * or blocks, and the renewal cost. "Let it lapse" ignores the license with a
 * note, and can be undone.
 *
 * The shortcodes and blocks of a plugin are the ones registered by code in its
 * own folder, read while it is active and kept with the record, so they are
 * still known after it is turned off. Counting is one query per product, cached.
 */
class Usage implements Service {

	public const ACTIVITY = '_axle_license_activity';
	public const MAP      = '_axle_license_usage_map';
	public const LAPSE    = 'axle_license_tracker_let_lapse';
	public const UNLAPSE  = 'axle_license_tracker_unlapse';
	public const LAPSED   = '_axle_license_lapsed';

	/**
	 * Rows.
	 *
	 * @var Tracker
	 */
	private Tracker $tracker;

	/**
	 * Per-component records.
	 *
	 * @var Licenses
	 */
	private Licenses $licenses;

	/**
	 * Sets up the service.
	 *
	 * @param Tracker  $tracker  Rows.
	 * @param Licenses $licenses Per-component records.
	 */
	public function __construct( Tracker $tracker, Licenses $licenses ) {
		$this->tracker  = $tracker;
		$this->licenses = $licenses;
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'activated_plugin', array( $this, 'activated' ) );
		add_action( 'deactivated_plugin', array( $this, 'deactivated' ) );
		add_action( 'axle_license_tracker_detected', array( $this, 'detected' ) );
		add_action( 'axle_license_tracker_detected', array( $this, 'count_in_background' ), 20 );
		add_action( 'axle_license_tracker_ignored', array( $this, 'forget_lapse' ) );
		add_filter( 'axle_license_tracker_renewal_lines', array( $this, 'renewal_lines' ), 10, 2 );
		add_action( 'axle_license_tracker_edit_cards', array( $this, 'card' ) );
		add_action( 'admin_post_' . self::LAPSE, array( $this, 'handle_lapse' ) );
		add_action( 'admin_post_' . self::UNLAPSE, array( $this, 'handle_unlapse' ) );
	}

	/**
	 * A plugin was activated.
	 *
	 * @param string $file Plugin file.
	 */
	public function activated( $file ): void {
		$this->note( 'plugin:' . (string) $file, true );
	}

	/**
	 * A plugin was deactivated.
	 *
	 * @param string $file Plugin file.
	 */
	public function deactivated( $file ): void {
		$this->note( 'plugin:' . (string) $file, false );
	}

	/**
	 * After a detection run: record what the rows say, for what happened while the plugin was not watching.
	 *
	 * @param mixed $rows Rows.
	 */
	public function detected( $rows ): void {
		foreach ( (array) $rows as $id => $row ) {
			if ( is_array( $row ) && $row['tracked'] ) {
				$this->note( (string) $id, (bool) $row['active'], true );
			}
		}
	}

	/**
	 * After a detection run from cron or WP-CLI: count the content of every active plugin, so no screen has to.
	 *
	 * @param mixed $rows Rows.
	 */
	public function count_in_background( $rows ): void {
		$cron = function_exists( 'wp_doing_cron' ) && wp_doing_cron();
		if ( ! $cron && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		foreach ( (array) $rows as $row ) {
			if ( is_array( $row ) && $row['tracked'] && 'plugin' === $row['kind'] && $row['active'] ) {
				$this->warm( $row );
			}
		}
	}

	/**
	 * Counts the content of a product in the background, so the edit screen and the reminder find a warm number.
	 *
	 * @param array $row Row.
	 */
	protected function warm( array $row ): void {
		$map     = $this->map( $row );
		$needles = self::needles( $map );
		if ( $map['known'] && $needles ) {
			// Kept longer than a day, so every screen until the next run finds it.
			self::count_posts( $needles, (string) $row['id'] . '@' . $row['version'], true, 36 * HOUR_IN_SECONDS );
		}
	}

	/**
	 * Records that a component is active or not, when that is news.
	 *
	 * @param string $id     Component id.
	 * @param bool   $active Active now.
	 * @param bool   $create Create the record when missing.
	 */
	private function note( string $id, bool $active, bool $create = false ): void {
		if ( ! $create && ! $this->licenses->find( $id ) ) {
			return;
		}
		$known = self::activity( $this->licenses->meta( $id, self::ACTIVITY, array() ) );
		if ( $known && $known['active'] === $active ) {
			return;
		}
		$this->licenses->set_meta(
			$id,
			self::ACTIVITY,
			array(
				'active' => $active,
				'since'  => time(),
				// A first sighting is not a switch: the real date is not known.
				'exact'  => (bool) $known,
			)
		);
	}

	/**
	 * A stored activity record, cleaned.
	 *
	 * @param mixed $raw Meta value.
	 * @return array{active: bool, since: int, exact: bool}|null
	 */
	public static function activity( $raw ): ?array {
		if ( ! is_array( $raw ) || ! isset( $raw['since'] ) ) {
			return null;
		}

		return array(
			'active' => ! empty( $raw['active'] ),
			'since'  => (int) $raw['since'],
			'exact'  => ! empty( $raw['exact'] ),
		);
	}

	/**
	 * The shortcodes and blocks the code of a plugin registers, read from what is registered now.
	 *
	 * @param string $file Plugin file, such as folder/file.php.
	 * @return array{shortcodes: string[], blocks: string[]}
	 */
	public static function owned( string $file ): array {
		$dir    = false !== strpos( $file, '/' ) ? trailingslashit( wp_normalize_path( WP_PLUGIN_DIR . '/' . dirname( $file ) ) ) : '';
		$result = array(
			'shortcodes' => array(),
			'blocks'     => array(),
		);
		if ( '' === $dir ) {
			return $result;
		}

		global $shortcode_tags;
		foreach ( is_array( $shortcode_tags ) ? $shortcode_tags : array() as $tag => $callback ) {
			if ( self::is_inside( $callback, $dir ) ) {
				$result['shortcodes'][] = (string) $tag;
			}
		}

		if ( class_exists( 'WP_Block_Type_Registry' ) ) {
			$slug = basename( dirname( $file ) );
			foreach ( \WP_Block_Type_Registry::get_instance()->get_all_registered() as $name => $type ) {
				if ( self::is_inside( $type->render_callback, $dir ) || 0 === strpos( (string) $name, $slug . '/' ) ) {
					$result['blocks'][] = (string) $name;
				}
			}
		}

		return $result;
	}

	/**
	 * Whether the code of a callback is in a folder.
	 *
	 * @param mixed  $callback Callback.
	 * @param string $dir      Folder, with a trailing slash.
	 * @return bool
	 */
	private static function is_inside( $callback, string $dir ): bool {
		try {
			if ( is_array( $callback ) && 2 === count( $callback ) ) {
				$reflection = new \ReflectionMethod( $callback[0], (string) $callback[1] );
			} elseif ( is_object( $callback ) && ! ( $callback instanceof \Closure ) && method_exists( $callback, '__invoke' ) ) {
				$reflection = new \ReflectionMethod( $callback, '__invoke' );
			} elseif ( is_string( $callback ) && false !== strpos( $callback, '::' ) ) {
				$reflection = new \ReflectionMethod( $callback );
			} elseif ( is_string( $callback ) || $callback instanceof \Closure ) {
				$reflection = new \ReflectionFunction( $callback );
			} else {
				return false;
			}
		} catch ( \ReflectionException $e ) {
			return false;
		}
		$path = $reflection->getFileName();

		return is_string( $path ) && 0 === strpos( wp_normalize_path( $path ), $dir );
	}

	/**
	 * The search terms that find a plugin's shortcodes and blocks in post content.
	 *
	 * @param array{shortcodes: string[], blocks: string[]} $map Owned shortcodes and blocks.
	 * @return string[] Text each post content is searched for.
	 */
	public static function needles( array $map ): array {
		$needles = array();
		foreach ( $map['shortcodes'] as $tag ) {
			$needles[] = '[' . $tag;
		}
		foreach ( $map['blocks'] as $name ) {
			$needles[] = '<!-- wp:' . $name;
		}

		/**
		 * Filters the most search terms used to count a product's content. More products and terms cost one longer query.
		 *
		 * @param int $limit Default 20, from 1 to 100.
		 */
		$limit = max( 1, min( 100, (int) apply_filters( 'axle_license_tracker_usage_terms', 20 ) ) );

		return array_slice( array_values( array_unique( $needles ) ), 0, $limit );
	}

	/**
	 * The shortcodes and blocks of a component: read now when it is active, else the ones kept.
	 *
	 * @param array $row Row.
	 * @return array{shortcodes: string[], blocks: string[], known: bool}
	 */
	public function map( array $row ): array {
		$id     = (string) $row['id'];
		$kept   = $this->licenses->meta( $id, self::MAP, array() );
		$kept   = is_array( $kept ) ? $kept : array();
		$result = array(
			'shortcodes' => array_map( 'strval', (array) ( $kept['shortcodes'] ?? array() ) ),
			'blocks'     => array_map( 'strval', (array) ( $kept['blocks'] ?? array() ) ),
		);
		$known  = isset( $kept['version'] );

		if ( 'plugin' === $row['kind'] && $row['active'] ) {
			$now = self::owned( (string) $row['file'] );
			// A plugin that registers shortcodes on the front end only shows none in wp-admin, cron and WP-CLI. Within one version, what was seen before still counts.
			if ( $known && (string) $kept['version'] === (string) $row['version'] ) {
				$now = array(
					'shortcodes' => array_values( array_unique( array_merge( $result['shortcodes'], $now['shortcodes'] ) ) ),
					'blocks'     => array_values( array_unique( array_merge( $result['blocks'], $now['blocks'] ) ) ),
				);
			}
			if ( ! $known || $now !== $result || (string) $kept['version'] !== (string) $row['version'] ) {
				$this->licenses->set_meta(
					$id,
					self::MAP,
					array(
						'version'    => (string) $row['version'],
						'shortcodes' => $now['shortcodes'],
						'blocks'     => $now['blocks'],
					)
				);
			}
			$result = $now;
			$known  = true;
		}
		$result['known'] = $known;

		return $result;
	}

	/**
	 * What each search term is matched as, so a tag does not match a longer one.
	 *
	 * A shortcode `[form` is looked for as `[form `, `[form]` and `[form/`, not `[formidable`.
	 * A block `<!-- wp:acme/hero` is followed by a space in every form of the comment.
	 *
	 * @param string[] $needles Terms from needles().
	 * @return string[]
	 */
	public static function patterns( array $needles ): array {
		$patterns = array();
		foreach ( $needles as $needle ) {
			if ( '' !== $needle && '[' === $needle[0] ) {
				array_push( $patterns, $needle . ' ', $needle . ']', $needle . '/' );
			} else {
				$patterns[] = $needle . ' ';
			}
		}

		return $patterns;
	}

	/**
	 * How many posts hold one of a product's shortcodes or blocks.
	 *
	 * @param string[] $needles Search terms.
	 * @param string   $cache   Cache key: component and version.
	 * @param bool     $refresh Count again even when a number is cached.
	 * @param int      $min_seconds The least time the number is kept.
	 * @return int
	 */
	public static function count_posts( array $needles, string $cache, bool $refresh = false, int $min_seconds = 0 ): int {
		if ( ! $needles ) {
			return 0;
		}
		$key    = 'axle_license_tracker_usage_' . md5( $cache . '|' . implode( '|', $needles ) );
		$cached = $refresh ? false : get_transient( $key );
		if ( is_numeric( $cached ) ) {
			return (int) $cached;
		}

		global $wpdb;
		$like = array();
		foreach ( self::patterns( $needles ) as $pattern ) {
			$like[] = $wpdb->prepare( 'post_content LIKE %s', '%' . $wpdb->esc_like( $pattern ) . '%' );
		}

		/**
		 * Filters the post statuses searched when counting a product's content.
		 *
		 * @param string[] $statuses Default publish, future and private.
		 */
		$statuses = array_values( array_filter( array_map( 'sanitize_key', (array) apply_filters( 'axle_license_tracker_usage_statuses', array( 'publish', 'future', 'private' ) ) ) ) );
		$statuses = $statuses ? $statuses : array( 'publish' );
		$in       = $wpdb->prepare( 'post_status IN (' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ')', $statuses ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are built here.
		$where    = '(' . implode( ' OR ', $like ) . ')';

		// Every part of the query was prepared above: the statuses and each search term.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One counted query, cached below.
		$count = (int) $wpdb->get_var( "SELECT COUNT(ID) FROM {$wpdb->posts} WHERE {$in} AND post_type NOT IN ('revision', 'nav_menu_item', 'axle_license_record') AND {$where}" );

		/**
		 * Filters how long a product's content count is kept, in seconds.
		 *
		 * @param int $seconds Default 12 hours.
		 */
		set_transient( $key, $count, max( 60, $min_seconds, (int) apply_filters( 'axle_license_tracker_usage_cache', 12 * HOUR_IN_SECONDS ) ) );

		return $count;
	}

	/**
	 * What is known about a product's use.
	 *
	 * @param array $row Row.
	 * @return array{active: bool, since: int, exact: bool, posts: int|null, shortcodes: int, blocks: int, data: bool, verdict: string}
	 *         verdict is in-use, quiet (active, nothing in content), unseen (active, its use cannot be seen in content) or inactive.
	 */
	public function summary( array $row ): array {
		$id       = (string) $row['id'];
		$activity = self::activity( $this->licenses->meta( $id, self::ACTIVITY, array() ) );
		$map      = $this->map( $row );
		$needles  = self::needles( $map );
		$posts    = $map['known'] && $needles ? self::count_posts( $needles, $id . '@' . $row['version'] ) : null;

		return self::verdict(
			array(
				'active'     => (bool) $row['active'],
				'since'      => $activity ? $activity['since'] : 0,
				'exact'      => $activity ? $activity['exact'] : false,
				'posts'      => $posts,
				'shortcodes' => count( $map['shortcodes'] ),
				'blocks'     => count( $map['blocks'] ),
				'data'       => 'plugin' === $row['kind'] && self::data_driven( (string) $row['file'] ),
			)
		);
	}

	/**
	 * Whether a plugin keeps its data in fields, forms or settings, so its content count says little.
	 *
	 * @param string $file Plugin file, such as folder/file.php.
	 * @return bool
	 */
	public static function data_driven( string $file ): bool {
		/**
		 * Filters the plugin folders whose use cannot be judged from shortcodes and blocks in content.
		 * Their verdict is never "no post uses it", and the reminder does not suggest letting them lapse.
		 *
		 * @param string[] $folders Default fields, form and builder plugins.
		 */
		$folders = (array) apply_filters(
			'axle_license_tracker_usage_data_driven',
			array( 'advanced-custom-fields-pro', 'elementor-pro', 'gravityforms', 'wpforms', 'ninja-forms', 'formidable-pro', 'jet-engine', 'pods', 'beaver-builder', 'bb-plugin' )
		);

		return in_array( dirname( $file ), array_map( 'strval', $folders ), true );
	}

	/**
	 * Adds the verdict to the facts.
	 *
	 * @param array $facts active, since, exact, posts, shortcodes, blocks.
	 * @return array
	 */
	public static function verdict( array $facts ): array {
		if ( ! $facts['active'] ) {
			$facts['verdict'] = 'inactive';
		} elseif ( null === $facts['posts'] ) {
			$facts['verdict'] = 'unseen';
		} elseif ( $facts['posts'] > 0 ) {
			$facts['verdict'] = 'in-use';
		} else {
			// A plugin that keeps its data in fields or forms is not unused because no post holds its shortcode.
			$facts['verdict'] = ! empty( $facts['data'] ) ? 'unseen' : 'quiet';
		}

		return $facts;
	}

	/**
	 * One sentence on whether a product is still used.
	 *
	 * @param array  $facts Result of summary().
	 * @param string $name  Product name.
	 * @return string
	 */
	public static function sentence( array $facts, string $name ): string {
		$since = $facts['since'] ? Format::day( (int) $facts['since'] ) : '';
		switch ( $facts['verdict'] ) {
			case 'inactive':
				return '' !== $since
					/* translators: 1: plugin or theme name, 2: date. */
					? sprintf( $facts['exact'] ? __( '%1$s has been switched off since %2$s.', 'axle-license-tracker' ) : __( '%1$s is switched off (first seen so on %2$s).', 'axle-license-tracker' ), $name, $since )
					/* translators: %s: plugin or theme name. */
					: sprintf( __( '%s is switched off.', 'axle-license-tracker' ), $name );
			case 'in-use':
				/* translators: 1: plugin or theme name, 2: number of posts. */
				return sprintf( _n( '%1$s is active and %2$d post uses its shortcodes or blocks.', '%1$s is active and %2$d posts use its shortcodes or blocks.', (int) $facts['posts'], 'axle-license-tracker' ), $name, (int) $facts['posts'] );
			case 'quiet':
				/* translators: %s: plugin or theme name. */
				return sprintf( __( '%s is active, but no post uses its shortcodes or blocks.', 'axle-license-tracker' ), $name );
			default:
				if ( ! empty( $facts['data'] ) ) {
					/* translators: %s: plugin or theme name. */
					return sprintf( __( '%s is active. It keeps its data in fields, forms or settings, so its use cannot be fully seen in the content.', 'axle-license-tracker' ), $name );
				}
				/* translators: %s: plugin or theme name. */
				return sprintf( __( '%s is active. It has no shortcode or block, so its use cannot be seen in the content.', 'axle-license-tracker' ), $name );
		}
	}

	/**
	 * Adds the "still worth renewing" line to a renewal reminder.
	 *
	 * @param mixed $lines Lines of the email.
	 * @param mixed $row   Row.
	 * @return array
	 */
	public function renewal_lines( $lines, $row ): array {
		$lines = (array) $lines;
		if ( ! is_array( $row ) ) {
			return $lines;
		}
		$facts   = $this->summary( $row );
		$lines[] = __( 'Still worth renewing?', 'axle-license-tracker' ) . ' ' . self::sentence( $facts, (string) $row['name'] );
		if ( ! $row['ignored'] && ( empty( $facts['data'] ) || ! $facts['active'] ) ) {
			$lines[] = __( 'To let it lapse, open the license on this site and choose "Let it lapse". It can be undone.', 'axle-license-tracker' );
		}

		return $lines;
	}

	/**
	 * Lets a license lapse on purpose: it is ignored, with a note.
	 *
	 * A license that is ignored already is left alone, so its own note and
	 * author stay and Undo cannot un-ignore it.
	 *
	 * @param array $row     Row.
	 * @param int   $user_id Who.
	 * @return bool False when the license was ignored already.
	 */
	public function lapse( array $row, int $user_id ): bool {
		if ( ! empty( $row['ignored'] ) ) {
			return false;
		}
		$this->tracker->ignore(
			(string) $row['id'],
			true,
			/* translators: %s: date. */
			sprintf( __( 'Let it lapse (%s).', 'axle-license-tracker' ), Format::day( time() ) ),
			$user_id
		);
		$this->licenses->set_meta( (string) $row['id'], self::LAPSED, 1 );

		/**
		 * Fires when a person lets a license lapse on purpose.
		 *
		 * @param array $row     Component row before it was ignored.
		 * @param int   $user_id Who.
		 */
		do_action( 'axle_license_tracker_let_lapse', $row, $user_id );

		return true;
	}

	/**
	 * Undoes "Let it lapse": the license is tracked again.
	 *
	 * @param array $row     Row.
	 * @param int   $user_id Who.
	 * @return bool False when this license was not let lapse, so nothing changed.
	 */
	public function unlapse( array $row, int $user_id ): bool {
		$id = (string) $row['id'];
		if ( empty( $row['ignored'] ) || ! $this->licenses->meta( $id, self::LAPSED, false ) ) {
			return false;
		}
		$this->tracker->ignore( $id, false, '', $user_id );

		return true;
	}

	/**
	 * Any change to the ignore state ends a "let it lapse" mark. lapse() sets it again after.
	 *
	 * @param mixed $id Component id.
	 */
	public function forget_lapse( $id ): void {
		$id = (string) $id;
		if ( $this->licenses->find( $id ) ) {
			$this->licenses->set_meta( $id, self::LAPSED, null );
		}
	}

	/**
	 * The URL of "Let it lapse" or its Undo.
	 *
	 * @param string $id   Component id.
	 * @param bool   $undo Whether this is the Undo.
	 * @return string Not escaped.
	 */
	public static function url( string $id, bool $undo = false ): string {
		$action = $undo ? self::UNLAPSE : self::LAPSE;

		return wp_nonce_url(
			add_query_arg(
				array(
					'action'    => $action,
					'component' => $id,
				),
				admin_url( 'admin-post.php' )
			),
			$action
		);
	}

	/**
	 * Handles "Let it lapse".
	 */
	public function handle_lapse(): void {
		check_admin_referer( self::LAPSE );
		Admin\Parts::require_capability();
		$id  = isset( $_REQUEST['component'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['component'] ) ) : '';
		$row = '' !== $id ? $this->tracker->row( $id ) : null;
		if ( ! $row ) {
			Admin\Parts::redirect( array(), 'error', Messages::get( 'not_found' ) );
			return;
		}
		if ( ! $this->lapse( $row, get_current_user_id() ) ) {
			/* translators: %s: plugin or theme name. */
			Admin\Parts::redirect( array(), 'error', sprintf( __( '%s is ignored already, so it was left as it is.', 'axle-license-tracker' ), $row['name'] ) );
			return;
		}
		Admin\Parts::redirect(
			array(),
			'success',
			/* translators: %s: plugin or theme name. */
			sprintf( __( '%s will lapse: it is ignored, with no reminders and no place in the totals.', 'axle-license-tracker' ), $row['name'] ),
			self::url( $id, true )
		);
	}

	/**
	 * Handles Undo of "Let it lapse".
	 */
	public function handle_unlapse(): void {
		check_admin_referer( self::UNLAPSE );
		Admin\Parts::require_capability();
		$id  = isset( $_GET['component'] ) ? sanitize_text_field( wp_unslash( $_GET['component'] ) ) : '';
		$row = '' !== $id ? $this->tracker->row( $id ) : null;
		if ( ! $row ) {
			Admin\Parts::redirect( array(), 'error', Messages::get( 'not_found' ) );
			return;
		}
		if ( ! $this->unlapse( $row, get_current_user_id() ) ) {
			/* translators: %s: plugin or theme name. */
			Admin\Parts::redirect( array(), 'error', sprintf( __( '%s was not let lapse here, so it was left as it is.', 'axle-license-tracker' ), $row['name'] ) );
			return;
		}
		/* translators: %s: plugin or theme name. */
		Admin\Parts::redirect( array(), 'success', sprintf( __( '%s is tracked again.', 'axle-license-tracker' ), $row['name'] ) );
	}

	/**
	 * The "Still worth renewing?" card of the edit screen.
	 *
	 * @param mixed $row Row.
	 */
	public function card( $row ): void {
		if ( ! is_array( $row ) || ! $row['tracked'] ) {
			return;
		}
		$facts = $this->summary( $row );
		echo '<section class="axle-card axle-license-usage" aria-labelledby="axle-license-usage"><h2 class="axle-card__title" id="axle-license-usage">' . esc_html__( 'Still worth renewing?', 'axle-license-tracker' ) . '</h2>';
		echo '<p>' . esc_html( self::sentence( $facts, (string) $row['name'] ) ) . '</p>';
		if ( null !== $row['cost'] && '' !== $row['currency'] ) {
			/* translators: 1: amount, 2: currency code. */
			echo '<p>' . esc_html( sprintf( __( 'Renewal cost: %1$s %2$s.', 'axle-license-tracker' ), Details::from_minor( (int) $row['cost'], (string) $row['currency'] ), (string) $row['currency'] ) ) . '</p>';
		}
		if ( $row['ignored'] ) {
			echo '<p class="description">' . esc_html__( 'This license is ignored: no reminders, not in the totals.', 'axle-license-tracker' ) . '</p></section>';
			return;
		}
		echo '<p class="description">' . esc_html__( 'Usage is read from the content and from when the plugin was switched on or off. Settings changes are not tracked.', 'axle-license-tracker' ) . '</p>';
		printf( '<p><a class="button" href="%1$s">%2$s</a></p>', esc_url( self::url( (string) $row['id'] ) ), esc_html__( 'Let it lapse', 'axle-license-tracker' ) );
		echo '</section>';
	}
}
