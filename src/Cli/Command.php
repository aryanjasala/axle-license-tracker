<?php
/**
 * `wp axle-license-tracker` commands.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker\Cli;

use AryanX\Axle\LicenseTracker\Ask;
use AryanX\Axle\LicenseTracker\Details;
use AryanX\Axle\LicenseTracker\Export;
use AryanX\Axle\LicenseTracker\Forecast;
use AryanX\Axle\LicenseTracker\Copies;
use AryanX\Axle\LicenseTracker\Hub\Hub;
use AryanX\Axle\LicenseTracker\KeyHistory;
use AryanX\Axle\LicenseTracker\Keeper;
use AryanX\Axle\LicenseTracker\MarkRenewed;
use AryanX\Axle\LicenseTracker\Readiness;
use AryanX\Axle\LicenseTracker\Reminders;
use AryanX\Axle\LicenseTracker\Report;
use AryanX\Axle\LicenseTracker\Tracker;
use AryanX\Axle\LicenseTracker\Usage;

defined( 'ABSPATH' ) || exit;

/**
 * Lists, checks and annotates premium plugin and theme licenses.
 */
final class Command {

	/**
	 * Columns in `list`.
	 */
	private const COLUMNS = array( 'id', 'name', 'version', 'type', 'vendor', 'state', 'expires', 'risk', 'renewal', 'cost', 'currency', 'owner', 'read_from' );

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
	 * Reminders.
	 *
	 * @var Reminders
	 */
	private Reminders $reminders;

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
	 * "Mark as renewed".
	 *
	 * @var MarkRenewed|null
	 */
	private ?MarkRenewed $mark;

	/**
	 * Copies of the site.
	 *
	 * @var Copies|null
	 */
	private ?Copies $copies;

	/**
	 * Key changes.
	 *
	 * @var KeyHistory|null
	 */
	private ?KeyHistory $keys;

	/**
	 * Usage at renewal time.
	 *
	 * @var Usage|null
	 */
	private ?Usage $usage;

	/**
	 * Kept packages.
	 *
	 * @var Keeper|null
	 */
	private ?Keeper $keeper;

	/**
	 * Asking the owner.
	 *
	 * @var Ask|null
	 */
	private ?Ask $ask;

	/**
	 * The upgrade check.
	 *
	 * @var Readiness|null
	 */
	private ?Readiness $readiness;

	/**
	 * Sets up the command.
	 *
	 * @param Tracker          $tracker   Rows.
	 * @param Details          $details   Manual details.
	 * @param Reminders        $reminders Reminders.
	 * @param Export           $export    Exports.
	 * @param Hub              $hub       The hub.
	 * @param MarkRenewed|null $mark      "Mark as renewed".
	 * @param Copies|null      $copies    Copies of the site.
	 * @param KeyHistory|null  $keys      Key changes.
	 * @param Usage|null       $usage     Usage at renewal time.
	 * @param Keeper|null      $keeper    Kept packages.
	 * @param Ask|null         $ask       Asking the owner.
	 * @param Readiness|null   $readiness The upgrade check.
	 */
	public function __construct( Tracker $tracker, Details $details, Reminders $reminders, Export $export, Hub $hub, ?MarkRenewed $mark = null, ?Copies $copies = null, ?KeyHistory $keys = null, ?Usage $usage = null, ?Keeper $keeper = null, ?Ask $ask = null, ?Readiness $readiness = null ) {
		$this->tracker   = $tracker;
		$this->details   = $details;
		$this->reminders = $reminders;
		$this->export    = $export;
		$this->hub       = $hub;
		$this->mark      = $mark;
		$this->copies    = $copies;
		$this->keys      = $keys;
		$this->usage     = $usage;
		$this->keeper    = $keeper;
		$this->ask       = $ask;
		$this->readiness = $readiness;
	}

	/**
	 * Lists premium plugins and themes with their license state and update risk.
	 *
	 * ## OPTIONS
	 *
	 * [--state=<state>]
	 * : Only this license state: valid, expiring, expired, invalid, missing, unknown or not-applicable.
	 *
	 * [--risk=<risk>]
	 * : Only this update risk: ok, watch, at-risk or blocked.
	 *
	 * [--vendor=<vendor>]
	 * : Only this vendor (case-insensitive).
	 *
	 * [--all]
	 * : Every installed plugin and theme, directory ones too.
	 *
	 * [--fields=<fields>]
	 * : Comma-separated fields to show.
	 *
	 * [--format=<format>]
	 * : table, csv, json, yaml, ids or count. Default table.
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-license-tracker list --risk=at-risk
	 *     wp axle-license-tracker list --all --format=json
	 *
	 * @subcommand list
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function list_( $args, $assoc_args ): void {
		unset( $args );
		$rows = \WP_CLI\Utils\get_flag_value( $assoc_args, 'all', false ) ? $this->tracker->rows() : $this->tracker->tracked();
		$rows = self::filter( $rows, $assoc_args );

		$this->output( array_values( array_map( array( self::class, 'flat' ), $rows ) ), $assoc_args );
	}

	/**
	 * Shows everything known about one plugin or theme.
	 *
	 * ## OPTIONS
	 *
	 * <component>
	 * : Component id, such as plugin:folder/file.php or theme:folder.
	 *
	 * [--format=<format>]
	 * : table, json or yaml. Default table.
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-license-tracker show plugin:elementor-pro/elementor-pro.php
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function show( $args, $assoc_args ): void {
		$row = $this->row( (string) $args[0] );
		$out = Report::component( $row, true );
		if ( is_array( $row['marked'] ) ) {
			$out['marked_renewed'] = gmdate( 'c', (int) $row['marked']['at'] );
		}
		if ( '' !== $row['unnoticed'] ) {
			$out['not_noticed'] = $row['unnoticed_why'] . ' ' . $row['unnoticed_fix'];
		}
		$fmt = (string) ( $assoc_args['format'] ?? 'table' );
		if ( 'table' === $fmt ) {
			$items = array();
			foreach ( $out as $field => $value ) {
				$items[] = array(
					'field' => $field,
					'value' => is_array( $value ) ? (string) wp_json_encode( $value ) : ( is_bool( $value ) ? ( $value ? 'yes' : 'no' ) : (string) $value ),
				);
			}
			\WP_CLI\Utils\format_items( 'table', $items, array( 'field', 'value' ) );
			return;
		}
		\WP_CLI::print_value( $out, array( 'format' => $fmt ) );
	}

	/**
	 * Runs detection again and prints a summary.
	 *
	 * Asks WordPress for updates, reads every vendor's stored license data
	 * again and runs the fingerprint scan. Exits with 1 when a license is
	 * expired or an update is blocked or at risk, for monitoring.
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-license-tracker scan || echo "Something needs a look"
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function scan( $args, $assoc_args ): void {
		unset( $args, $assoc_args );
		$rows   = $this->tracker->recheck();
		$totals = Tracker::totals( $rows );

		\WP_CLI::log(
			sprintf(
				'%d premium: %d expired, %d expiring, %d missing a key, %d not getting updates (%d blocked).',
				$totals['premium'],
				$totals['expired'],
				$totals['expiring'],
				$totals['missing'],
				$totals['at_risk'],
				$totals['blocked']
			)
		);

		$problems = array_filter(
			$rows,
			static function ( array $row ): bool {
				return $row['tracked'] && ! $row['ignored'] && ( 'expired' === $row['state'] || in_array( $row['risk'], array( 'at-risk', 'blocked' ), true ) );
			}
		);
		foreach ( $problems as $row ) {
			\WP_CLI::log( sprintf( '- %s: %s, %s', $row['name'], $row['state'], '' !== $row['risk'] ? $row['risk'] : 'no risk data' ) );
		}

		if ( $problems ) {
			\WP_CLI::halt( 1 );
		}
		\WP_CLI::success( 'No expired licenses and no blocked updates.' );
	}

	/**
	 * Lists licenses that renew within some days, and expired ones.
	 *
	 * ## OPTIONS
	 *
	 * [--days=<days>]
	 * : Days ahead. Default 30.
	 *
	 * [--format=<format>]
	 * : table, csv, json, yaml or count. Default table.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function expiring( $args, $assoc_args ): void {
		unset( $args );
		$list = Report::expiring( $this->tracker->tracked(), (int) ( $assoc_args['days'] ?? 30 ) );
		$this->output(
			array_map(
				static function ( array $entry ): array {
					return self::flat( $entry );
				},
				$list
			),
			$assoc_args,
			array( 'id', 'name', 'state', 'renewal', 'days_left', 'cost', 'currency', 'owner' )
		);
	}

	/**
	 * What the next months of renewals will cost, per month, vendor and currency.
	 *
	 * One-off and lifetime items, items without a cost and items without a
	 * usable renewal date are listed apart. Currencies are never converted.
	 *
	 * ## OPTIONS
	 *
	 * [--months=<months>]
	 * : Months ahead, 1 to 24. Default 12.
	 *
	 * [--sites]
	 * : Also count the remote sites of the hub.
	 *
	 * [--format=<format>]
	 * : table, csv, json or yaml. Default table.
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-license-tracker costs --format=csv > renewals.csv
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function costs( $args, $assoc_args ): void {
		unset( $args );
		$remote   = ! empty( $assoc_args['sites'] ) && $this->hub->enabled();
		$forecast = Forecast::build( Hub::billable( $this->hub->rows( $remote ) ), Forecast::today(), (int) ( $assoc_args['months'] ?? 12 ) );
		$format   = (string) ( $assoc_args['format'] ?? 'table' );

		if ( 'csv' === $format ) {
			\WP_CLI::line( rtrim( Forecast::csv( $forecast ) ) );
			return;
		}
		if ( 'json' === $format || 'yaml' === $format ) {
			\WP_CLI::print_value( $forecast, array( 'format' => $format ) );
			return;
		}

		$items = array();
		foreach ( $forecast['months'] as $month => $data ) {
			foreach ( $data['totals'] as $currency => $minor ) {
				$items[] = array(
					'month'    => $month,
					'currency' => $currency,
					'amount'   => Details::from_minor( (int) $minor, (string) $currency ),
					'charges'  => count( $data['items'] ),
				);
			}
		}
		\WP_CLI\Utils\format_items( 'table', $items, array( 'month', 'currency', 'amount', 'charges' ) );
		\WP_CLI::log( sprintf( 'Not counted: %d one-off or lifetime, %d without a cost, %d without a usable renewal date.', count( $forecast['one_off'] ), count( $forecast['unknown_cost'] ), count( $forecast['no_date'] ) ) );
	}

	/**
	 * Sets license details detection cannot know.
	 *
	 * ## OPTIONS
	 *
	 * <component>
	 * : Component id.
	 *
	 * [--renewal=<date>]
	 * : Renewal date, YYYY-MM-DD.
	 *
	 * [--cost=<amount>]
	 * : Cost per cycle, such as 199.00. Needs --currency.
	 *
	 * [--currency=<code>]
	 * : Currency code, such as USD.
	 *
	 * [--cycle=<cycle>]
	 * : yearly, monthly, lifetime or one-off.
	 *
	 * [--owner=<owner>]
	 * : Who owns the license: the agency or the client.
	 *
	 * [--owner-email=<email>]
	 * : Who gets reminders for it, besides the site admin.
	 *
	 * [--seats=<seats>]
	 * : Seats bought.
	 *
	 * [--auto-renew=<yes-or-no>]
	 * : Whether it renews on its own.
	 *
	 * [--vendor=<vendor>]
	 * : Vendor name.
	 *
	 * [--plan=<plan>]
	 * : Plan name.
	 *
	 * [--purchase-source=<source>]
	 * : vendor, envato, reseller or gpl-club.
	 *
	 * [--account-url=<url>]
	 * : Where the license is managed.
	 *
	 * [--account-email=<email>]
	 * : The vendor account's email.
	 *
	 * [--invoice-url=<url>]
	 * : Link to the invoice.
	 *
	 * [--notes=<notes>]
	 * : Notes.
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-license-tracker set plugin:elementor-pro/elementor-pro.php --renewal=2027-03-01 --cost=59 --currency=USD --cycle=yearly --owner="Bean There"
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function set( $args, $assoc_args ): void {
		$row   = $this->row( (string) $args[0] );
		$input = array();
		foreach ( array_keys( Details::fields() ) as $field ) {
			$flag = str_replace( '_', '-', $field );
			if ( 'renewal' === $field && isset( $assoc_args['renewal'] ) ) {
				$input['renewal'] = $assoc_args['renewal'];
			} elseif ( isset( $assoc_args[ $flag ] ) ) {
				$input[ $field ] = $assoc_args[ $flag ];
			}
		}
		if ( ! $input ) {
			\WP_CLI::error( 'Nothing to set. Pass at least one field, such as --renewal=2027-03-01.' );
		}
		if ( isset( $input['cost'] ) && ! isset( $input['currency'] ) && '' !== $row['currency'] ) {
			$input['currency'] = $row['currency'];
		}

		$errors = $this->details->save( $row, $input, get_current_user_id() );
		if ( $errors ) {
			foreach ( $errors as $field => $message ) {
				\WP_CLI::warning( $field . ': ' . $message );
			}
			\WP_CLI::error( 'Nothing was saved.' );
		}

		$this->tracker->flush();
		$this->tracker->sync();
		\WP_CLI::success( sprintf( 'Saved details for %s.', $row['name'] ) );
	}

	/**
	 * Marks a license as renewed. A renewal date entered by hand moves on by one
	 * cycle. If the site still sees the license as expired or blocked two days
	 * later, `show` and the Licenses screen say why.
	 *
	 * ## OPTIONS
	 *
	 * <component>
	 * : Component id.
	 *
	 * [--undo]
	 * : Take the last mark back, with the renewal date it moved.
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-license-tracker renewed plugin:gravityforms/gravityforms.php
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function renewed( $args, $assoc_args ): void {
		$row = $this->row( (string) $args[0] );
		if ( ! $this->mark ) {
			\WP_CLI::error( 'Not available.' );
		}
		if ( \WP_CLI\Utils\get_flag_value( $assoc_args, 'undo', false ) ) {
			$record = is_array( $row['marked'] ) ? $row['marked'] : null;
			if ( ! $record || ! $this->mark->undo( $row['id'], (int) $record['at'] ) ) {
				\WP_CLI::error( sprintf( '%s is not marked as renewed.', $row['name'] ) );
			}
			\WP_CLI::success( sprintf( '%s is no longer marked as renewed.', $row['name'] ) );
			return;
		}

		$record = $this->mark->mark( $row, get_current_user_id() );
		if ( ! $record ) {
			\WP_CLI::error( sprintf( '%s cannot be marked as renewed now: nothing is due, or an earlier mark is still waiting.', $row['name'] ) );
		}
		$this->tracker->sync();
		\WP_CLI::success( '' !== $record['to'] ? sprintf( 'Marked %1$s as renewed. Next renewal: %2$s.', $row['name'], $record['to'] ) : sprintf( 'Marked %s as renewed.', $row['name'] ) );
	}

	/**
	 * Ignores a plugin or theme: no reminders, not in the totals.
	 *
	 * ## OPTIONS
	 *
	 * <component>
	 * : Component id.
	 *
	 * [--note=<note>]
	 * : Why.
	 *
	 * [--undo]
	 * : Track it again.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function ignore( $args, $assoc_args ): void {
		$row  = $this->row( (string) $args[0] );
		$undo = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'undo', false );
		$this->tracker->ignore( $row['id'], ! $undo, (string) ( $assoc_args['note'] ?? '' ), get_current_user_id() );
		\WP_CLI::success( $undo ? sprintf( 'Tracking %s again.', $row['name'] ) : sprintf( 'Ignoring %s.', $row['name'] ) );
	}

	/**
	 * Exports the license table. Never includes license keys.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : csv or json. Default csv.
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-license-tracker export --format=json > licenses.json
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function export( $args, $assoc_args ): void {
		unset( $args );
		$format = 'json' === ( $assoc_args['format'] ?? 'csv' ) ? 'json' : 'csv';
		\WP_CLI::line( rtrim( $this->export->render( $format ) ) );
	}

	/**
	 * Sends the renewal reminders, alerts and digest that are due, or shows them.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Show what the daily run would send, and send nothing.
	 *
	 * [--format=<format>]
	 * : table, json or count. Default table.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function remind( $args, $assoc_args ): void {
		unset( $args );
		$dry = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );
		if ( $dry ) {
			$this->tracker->flush();
			$this->tracker->sync();
			$planned = $this->reminders->run( true );
		} else {
			$planned = $this->reminders->daily();
		}

		$items  = array_map(
			static function ( array $message ): array {
				return array(
					'component'  => $message['component'],
					'kind'       => $message['kind'],
					'threshold'  => (string) $message['threshold'],
					'subject'    => $message['subject'],
					'recipients' => implode( ', ', $message['recipients'] ),
				);
			},
			$planned
		);
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		if ( 'table' === $format && ! $items ) {
			\WP_CLI::log( $dry ? 'Nothing is due.' : 'Nothing was due, so nothing was sent.' );
			return;
		}
		\WP_CLI\Utils\format_items( $format, $items, array( 'component', 'kind', 'threshold', 'subject', 'recipients' ) );
	}

	/**
	 * Lists licenses that look like they are on a copy of the site, with each vendor's own fix.
	 *
	 * ## OPTIONS
	 *
	 * [--accept]
	 * : Say this address is the site's real home: every key's record moves here.
	 *
	 * [--format=<format>]
	 * : table, csv, json, yaml or count. Default table.
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-license-tracker copies
	 *     wp axle-license-tracker copies --accept
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function copies( $args, $assoc_args ): void {
		unset( $args );
		if ( ! $this->copies ) {
			\WP_CLI::error( 'Not available.' );
		}
		if ( \WP_CLI\Utils\get_flag_value( $assoc_args, 'accept', false ) ) {
			$moved = $this->copies->accept( 0 );
			\WP_CLI::success( sprintf( '%1$s is the real address. %2$d key record(s) moved here.', Copies::host(), $moved ) );
			return;
		}
		$this->tracker->flush();
		$items = array();
		foreach ( $this->copies->rows() as $row ) {
			$items[] = array(
				'component' => $row['id'],
				'name'      => $row['name'],
				'kind'      => $row['copy']['kind'],
				'origin'    => $row['copy']['origin'],
				'fix'       => implode( ' ', $row['copy']['steps'] ),
			);
		}
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		if ( 'table' === $format && ! $items ) {
			\WP_CLI::success( 'No license looks like it is on a copy of the site.' );
			return;
		}
		\WP_CLI\Utils\format_items( $format, $items, array( 'component', 'name', 'kind', 'origin', 'fix' ) );
	}

	/**
	 * Shows who changed a license key, and when. Only fingerprints, never a key.
	 *
	 * ## OPTIONS
	 *
	 * <component>
	 * : Component id.
	 *
	 * [--format=<format>]
	 * : table, csv, json or yaml. Default table.
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-license-tracker keys plugin:elementor-pro/elementor-pro.php
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function keys( $args, $assoc_args ): void {
		$row = $this->row( (string) $args[0] );
		if ( ! $this->keys ) {
			\WP_CLI::error( 'Not available.' );
		}
		$items = array();
		foreach ( array_reverse( $this->keys->history( $row['id'] ) ) as $entry ) {
			$items[] = array(
				'when'   => gmdate( 'c', $entry['at'] ),
				'who'    => KeyHistory::who( $entry ),
				'via'    => $entry['via'],
				'change' => KeyHistory::change_text( $entry ),
			);
		}
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		if ( 'table' === $format && ! $items ) {
			\WP_CLI::log( sprintf( 'No key change recorded for %s yet.', $row['name'] ) );
			return;
		}
		\WP_CLI\Utils\format_items( $format, $items, array( 'when', 'who', 'via', 'change' ) );
	}

	/**
	 * Says whether a product is still used, before its renewal.
	 *
	 * ## OPTIONS
	 *
	 * <component>
	 * : Component id.
	 *
	 * [--lapse]
	 * : Let it lapse: ignore the license with a note.
	 *
	 * [--undo]
	 * : Track it again after "--lapse".
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-license-tracker usage plugin:wp-rocket/wp-rocket.php
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function usage( $args, $assoc_args ): void {
		$row = $this->row( (string) $args[0] );
		if ( ! $this->usage ) {
			\WP_CLI::error( 'Not available.' );
		}
		if ( \WP_CLI\Utils\get_flag_value( $assoc_args, 'lapse', false ) ) {
			if ( ! $this->usage->lapse( $row, get_current_user_id() ) ) {
				\WP_CLI::error( sprintf( '%s is ignored already, so it was left as it is.', $row['name'] ) );
			}
			\WP_CLI::success( sprintf( '%s will lapse: it is ignored. Undo with --undo.', $row['name'] ) );
			return;
		}
		if ( \WP_CLI\Utils\get_flag_value( $assoc_args, 'undo', false ) ) {
			if ( ! $this->usage->unlapse( $row, get_current_user_id() ) ) {
				\WP_CLI::error( sprintf( '%s was not let lapse, so it was left as it is.', $row['name'] ) );
			}
			\WP_CLI::success( sprintf( 'Tracking %s again.', $row['name'] ) );
			return;
		}
		$facts = $this->usage->summary( $row );
		\WP_CLI::log( Usage::sentence( $facts, $row['name'] ) );
		\WP_CLI::log( sprintf( 'verdict: %1$s, posts: %2$s, shortcodes: %3$d, blocks: %4$d', $facts['verdict'], null === $facts['posts'] ? 'unknown' : (string) $facts['posts'], $facts['shortcodes'], $facts['blocks'] ) );
	}

	/**
	 * Asks the owner of a license whether to renew it.
	 *
	 * ## OPTIONS
	 *
	 * <component>
	 * : Component id.
	 *
	 * [--on]
	 * : Ask the owner in the last days before the renewal.
	 *
	 * [--off]
	 * : Stop asking.
	 *
	 * [--send]
	 * : Email the owner now.
	 *
	 * [--clear]
	 * : Clear the owner's answer.
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-license-tracker ask plugin:wp-rocket/wp-rocket.php --on
	 *     wp axle-license-tracker ask plugin:wp-rocket/wp-rocket.php --send
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function ask( $args, $assoc_args ): void {
		$row = $this->row( (string) $args[0] );
		if ( ! $this->ask ) {
			\WP_CLI::error( 'Not available.' );
		}
		if ( \WP_CLI\Utils\get_flag_value( $assoc_args, 'off', false ) ) {
			$this->ask->set_enabled( $row['id'], false );
			\WP_CLI::success( sprintf( 'The owner of %s is not asked.', $row['name'] ) );
			return;
		}
		if ( \WP_CLI\Utils\get_flag_value( $assoc_args, 'on', false ) ) {
			$this->ask->set_enabled( $row['id'], true );
			$row = $this->row( $row['id'] );
			\WP_CLI::log( sprintf( 'The owner of %s will be asked in the last days before the renewal.', $row['name'] ) );
		}
		if ( \WP_CLI\Utils\get_flag_value( $assoc_args, 'clear', false ) ) {
			$this->ask->clear( $row['id'] );
			\WP_CLI::success( 'The answer is cleared.' );
			return;
		}
		if ( \WP_CLI\Utils\get_flag_value( $assoc_args, 'send', false ) ) {
			if ( ! $this->ask->enabled( $row['id'] ) ) {
				\WP_CLI::error( Ask::reason_text( 'off' ) );
			}
			if ( ! $this->ask->send( $row ) ) {
				\WP_CLI::error( 'The email could not be sent. Check that the license has an owner email.' );
			}
			\WP_CLI::success( 'The owner was emailed.' );
			return;
		}
		$answer = $this->ask->answer( $row['id'] );
		\WP_CLI::log( $answer ? sprintf( 'The owner answered: %1$s, %2$s.', $answer['answer'], gmdate( 'c', $answer['at'] ) ) : 'No answer yet.' );
		$reason = $this->ask->why_not( $row );
		if ( '' !== $reason ) {
			\WP_CLI::log( Ask::reason_text( $reason ) );
		}
	}

	/**
	 * Lists the premium plugins that are stuck on their version and whether they can follow an upgrade.
	 *
	 * ## OPTIONS
	 *
	 * [--php=<version>]
	 * : PHP version you are moving to, such as 8.4. Default 8.4.
	 *
	 * [--wp=<version>]
	 * : WordPress version you are moving to. Default the installed one.
	 *
	 * [--format=<format>]
	 * : table, csv, json or yaml. Default table.
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-license-tracker upgrade --php=8.4 --format=csv > upgrade-check.csv
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function upgrade( $args, $assoc_args ): void {
		unset( $args );
		if ( ! $this->readiness ) {
			\WP_CLI::error( 'Not available.' );
		}
		$target = Readiness::targets( (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'php', '' ), (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'wp', '' ) );
		$result = $this->readiness->build( $target['php'], $target['wp'] );
		$rows   = array();
		foreach ( $result['rows'] as $row ) {
			$row['problems'] = implode( ' ', $row['signals'] );
			$rows[]          = $row;
		}
		\WP_CLI\Utils\format_items( (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'format', 'table' ), $rows, array( 'name', 'version', 'state', 'verdict', 'problems' ) );
		if ( $result['unscanned'] > 0 ) {
			\WP_CLI::warning( sprintf( '%d plugin(s) were not read in time. Run it again to read them.', $result['unscanned'] ) );
		}
	}

	/**
	 * Keeps the newest version a license can download, for after the license lapses.
	 *
	 * ## OPTIONS
	 *
	 * <component>
	 * : Component id of a plugin.
	 *
	 * [--on]
	 * : Keep the newest version in the last days before the license ends.
	 *
	 * [--off]
	 * : Stop keeping, and delete the saved package.
	 *
	 * [--now]
	 * : Fetch the package now, whatever the date.
	 *
	 * [--install]
	 * : Install the kept version over the installed one.
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-license-tracker keep plugin:gravityforms/gravityforms.php --on
	 *     wp axle-license-tracker keep plugin:gravityforms/gravityforms.php --install
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function keep( $args, $assoc_args ): void {
		$row = $this->row( (string) $args[0] );
		if ( ! $this->keeper ) {
			\WP_CLI::error( 'Not available.' );
		}
		if ( 'plugin' !== $row['kind'] ) {
			\WP_CLI::error( 'Only plugins can be kept.' );
		}
		if ( \WP_CLI\Utils\get_flag_value( $assoc_args, 'off', false ) ) {
			$this->keeper->set_enabled( $row['id'], false );
			\WP_CLI::success( sprintf( 'Keeping is off for %s, and the saved package was deleted.', $row['name'] ) );
			return;
		}
		if ( \WP_CLI\Utils\get_flag_value( $assoc_args, 'on', false ) ) {
			$this->keeper->set_enabled( $row['id'], true );
			$row = $this->row( $row['id'] );
			\WP_CLI::log( sprintf( 'Keeping is on for %s.', $row['name'] ) );
		}
		if ( \WP_CLI\Utils\get_flag_value( $assoc_args, 'now', false ) ) {
			$reason = $this->keeper->keep( $row );
			if ( '' !== $reason ) {
				\WP_CLI::error( Keeper::reason_text( $reason ) );
			}
			\WP_CLI::success( 'The newest version is kept.' );
		}
		if ( \WP_CLI\Utils\get_flag_value( $assoc_args, 'install', false ) ) {
			$error = $this->keeper->install( $row );
			if ( '' !== $error ) {
				\WP_CLI::error( $error );
			}
			\WP_CLI::success( 'The kept version is installed.' );
			return;
		}
		$kept = $this->keeper->kept( $row['id'] );
		\WP_CLI::log( $kept ? sprintf( 'Kept: version %1$s (%2$d bytes), saved %3$s.', $kept['version'], $kept['size'], gmdate( 'c', $kept['at'] ) ) : 'Nothing is kept yet.' );
		$reason = $this->keeper->why_not( $row );
		if ( '' !== $reason ) {
			\WP_CLI::log( Keeper::reason_text( $reason ) );
		}
	}

	/**
	 * A row, or an error when the component is not installed.
	 *
	 * @param string $id Component id.
	 * @return array
	 */
	private function row( string $id ): array {
		$row = $this->tracker->row( $id );
		if ( ! $row ) {
			\WP_CLI::error( sprintf( 'No plugin or theme "%s" is installed. Ids look like plugin:folder/file.php or theme:folder; `wp axle-license-tracker list --all --fields=id` lists them.', $id ) );
		}

		return (array) $row;
	}

	/**
	 * Filters rows by state, risk and vendor.
	 *
	 * @param array<string, array> $rows       Rows.
	 * @param array                $assoc_args Named arguments.
	 * @return array<string, array>
	 */
	public static function filter( array $rows, array $assoc_args ): array {
		return array_filter(
			$rows,
			static function ( array $row ) use ( $assoc_args ): bool {
				if ( isset( $assoc_args['state'] ) && $row['state'] !== $assoc_args['state'] ) {
					return false;
				}
				if ( isset( $assoc_args['risk'] ) && $row['risk'] !== $assoc_args['risk'] ) {
					return false;
				}
				if ( isset( $assoc_args['vendor'] ) && 0 !== strcasecmp( $row['vendor'], (string) $assoc_args['vendor'] ) ) {
					return false;
				}
				return true;
			}
		);
	}

	/**
	 * A row with scalar values, for format_items.
	 *
	 * @param array $row Row or report entry.
	 * @return array
	 */
	public static function flat( array $row ): array {
		$flat = array();
		foreach ( $row as $key => $value ) {
			if ( 'cost' === $key && null !== $value ) {
				$value = Details::from_minor( (int) $value, (string) ( $row['currency'] ?? '' ) );
			}
			if ( 'copy' === $key ) {
				// Nested: the kind and where the key was first seen is enough for a table.
				$value = is_array( $value ) ? trim( $value['kind'] . ' ' . $value['origin'] ) : '';
			}
			$flat[ $key ] = is_array( $value ) ? implode( '; ', array_map( 'strval', $value ) ) : ( is_bool( $value ) ? ( $value ? 'yes' : 'no' ) : $value );
		}

		return $flat;
	}

	/**
	 * Prints items.
	 *
	 * @param array[]  $items      Items.
	 * @param array    $assoc_args Named arguments.
	 * @param string[] $columns    Default columns.
	 */
	private function output( array $items, array $assoc_args, array $columns = self::COLUMNS ): void {
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		$fields = isset( $assoc_args['fields'] ) ? array_map( 'trim', explode( ',', (string) $assoc_args['fields'] ) ) : $columns;
		if ( 'ids' === $format ) {
			\WP_CLI::line( implode( ' ', wp_list_pluck( $items, 'id' ) ) );
			return;
		}
		\WP_CLI\Utils\format_items( $format, $items, $fields );
	}
}
