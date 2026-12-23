// Fixture plugins, theme and data for the end-to-end tests, the screenshots and the demo.
// Every fixture is plain GPL code written for these tests, mimicking where one vendor stores its state.
const { wp, wpEval } = require( './utils' );

const SRC = 'WP_PLUGIN_DIR . "/axle-license-tracker/tests/e2e/fixtures"';
const PLUGINS = [ 'alc-freemius-fixture', 'alc-edd-fixture', 'alc-blocked-fixture', 'alc-silent-fixture', 'alc-bundled-fixture' ];
const OPTIONS = [
	'axle_license_tracker_settings',
	'axle_license_tracker_detection',
	'alc_fixture_mail',
	'alc_fixture_fail_install',
	'alc_fixture_allow_private',
	'axle_license_tracker_hub_sites',
	'axle_license_tracker_feed',
	'fs_accounts',
	'alc_edd_fixture_license_key',
	'alc_edd_fixture_license_status',
];

// Keys the tests look for in every output. Neither may ever show up.
const KEYS = {
	edd: 'ALCEDDKEY-1f2e3d4c5b6a79880011',
	freemius: 'sk_ALCFREEMIUSSECRET9a8b7c6d5e4f',
};

const COPY = `
	$copy = function ( $from, $to ) use ( &$copy ) {
		wp_mkdir_p( $to );
		foreach ( scandir( $from ) as $name ) {
			if ( "." === $name || ".." === $name ) { continue; }
			is_dir( "$from/$name" ) ? $copy( "$from/$name", "$to/$name" ) : copy( "$from/$name", "$to/$name" );
		}
	};`;

/** Copies the fixture plugins, theme and must-use plugin into the site, and activates the plugins. */
function installFixtures() {
	wpEval(
		`${ COPY }
		foreach ( ${ JSON.stringify( PLUGINS ) } as $plugin ) { $copy( ${ SRC } . "/plugins/$plugin", WP_PLUGIN_DIR . "/$plugin" ); }
		$copy( ${ SRC } . "/themes/alc-fixture-theme", get_theme_root() . "/alc-fixture-theme" );
		wp_mkdir_p( WPMU_PLUGIN_DIR );
		copy( ${ SRC } . "/alc-e2e-fixture.php", WPMU_PLUGIN_DIR . "/alc-e2e-fixture.php" );`
	);
	wp( 'plugin', 'activate', ...PLUGINS );
}

/** Removes everything installFixtures() added, and the plugin's data. */
function removeFixtures() {
	try {
		wp( 'plugin', 'deactivate', ...PLUGINS );
	} catch ( error ) {
		// Not active.
	}
	wpEval(
		`foreach ( ${ JSON.stringify( PLUGINS ) } as $plugin ) { $plugin && is_dir( WP_PLUGIN_DIR . "/$plugin" ) && ( new WP_Filesystem_Direct( null ) )->rmdir( WP_PLUGIN_DIR . "/$plugin", true ); }
		( new WP_Filesystem_Direct( null ) )->rmdir( get_theme_root() . "/alc-fixture-theme", true );
		@unlink( WPMU_PLUGIN_DIR . "/alc-e2e-fixture.php" );`.replace( /^/, 'require_once ABSPATH . "wp-admin/includes/class-wp-filesystem-base.php"; require_once ABSPATH . "wp-admin/includes/class-wp-filesystem-direct.php"; ' )
	);
	resetData();
}

/** Clears the plugin's records, settings and the fixtures' vendor options. */
function resetData() {
	for ( const option of OPTIONS ) {
		try {
			wp( 'option', 'delete', option );
		} catch ( error ) {
			// Not set.
		}
	}
	wpEval( 'foreach ( get_posts( array( "post_type" => "axle_license_record", "post_status" => "any", "numberposts" => -1, "fields" => "ids" ) ) as $id ) { wp_delete_post( $id, true ); }' );
	wpEval( 'delete_site_transient( "update_plugins" ); delete_site_transient( "update_themes" );' );
	// What the hub fetched from each remote site: one option per site.
	wpEval( 'global $wpdb; $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( "axle_license_tracker_hub_data_" ) . "%" ) );' );
	wpEval( 'wp_clear_scheduled_hook( "axle_license_tracker_hub_sync" ); delete_metadata( "user", 0, "axle_license_tracker_steps_dismissed", "", true );' );
}

/**
 * Stores a Freemius account for the fixture, the way the SDK does: serialized
 * FS_Site and FS_Plugin_License objects whose classes are not loaded.
 *
 * @param {number} expiresInDays Days until the license expires; negative is in the past.
 */
function setFreemius( expiresInDays ) {
	wpEval( `
		$site = new stdClass(); $site->id = 501; $site->plugin_id = 9001; $site->license_id = 7001; $site->is_premium = true; $site->version = "3.1.0";
		$license = new stdClass(); $license->id = 7001; $license->plugin_id = 9001; $license->quota = 1; $license->activated = 1;
		$license->expiration = gmdate( "Y-m-d H:i:s", time() + ( ${ Number( expiresInDays ) } * DAY_IN_SECONDS ) ); $license->secret_key = "${ KEYS.freemius }"; $license->is_cancelled = false;
		$raw = serialize( array(
			"sites"         => array( "alc-freemius-fixture" => $site ),
			"all_licenses"  => array( 9001 => array( $license ) ),
			"file_slug_map" => array( "alc-freemius-fixture/alc-freemius-fixture.php" => "alc-freemius-fixture" ),
		) );
		$raw = str_replace( array( 'O:8:"stdClass":6', 'O:8:"stdClass":8' ), array( 'O:7:"FS_Site":6', 'O:17:"FS_Plugin_License":8' ), $raw );
		update_option( "fs_accounts", unserialize( $raw ) );` );
}

/** Stores the EDD fixture's key and status. */
function setEdd( status = 'valid' ) {
	wp( 'option', 'update', 'alc_edd_fixture_license_key', KEYS.edd );
	wp( 'option', 'update', 'alc_edd_fixture_license_status', status );
}

/** Pretends the silent fixture's updater last answered some days ago. */
function setLastSeen( component, daysAgo ) {
	wpEval( `$d = get_option( "axle_license_tracker_detection", array() ); $d["seen"][ ${ JSON.stringify( component ) } ] = time() - ${ Number( daysAgo ) } * DAY_IN_SECONDS; update_option( "axle_license_tracker_detection", $d, false );` );
}

/** Rows from WP-CLI, keyed by component id. */
function rows( all = true ) {
	const list = JSON.parse( wp( 'axle-license-tracker', 'list', ...( all ? [ '--all' ] : [] ), '--format=json', '--fields=id,name,type,vendor,sdk,state,expires,risk,renewal,cost,currency,owner' ) );
	return Object.fromEntries( list.map( ( row ) => [ row.id, row ] ) );
}

/** Everything the screenshots and demo need: fixtures, a fresh scan, and some details. */
function seedDemo() {
	installFixtures();
	setFreemius( -1 );
	setEdd( 'valid' );
	try {
		wp( 'axle-license-tracker', 'scan' );
	} catch ( error ) {
		// Exits 1: something is expired or at risk, which is the point.
	}
	setLastSeen( 'plugin:alc-silent-fixture/alc-silent-fixture.php', 40 );
	const date = ( days ) => new Date( Date.now() + days * 86400000 ).toISOString().slice( 0, 10 );
	wp( 'axle-license-tracker', 'set', 'plugin:alc-edd-fixture/alc-edd-fixture.php', `--renewal=${ date( 12 ) }`, '--cost=199', '--currency=USD', '--cycle=yearly', '--owner=Bean There', '--seats=3', '--auto-renew=no' );
	wp( 'axle-license-tracker', 'set', 'plugin:alc-freemius-fixture/alc-freemius-fixture.php', '--cost=79', '--currency=EUR', '--cycle=yearly', '--owner=Agency' );
	wp( 'axle-license-tracker', 'set', 'plugin:alc-blocked-fixture/alc-blocked-fixture.php', `--renewal=${ date( -3 ) }`, '--cost=12', '--currency=USD', '--cycle=monthly', '--auto-renew=yes', '--owner=Bean There', '--purchase-source=gpl-club' );
	wp( 'axle-license-tracker', 'set', 'plugin:alc-silent-fixture/alc-silent-fixture.php', `--renewal=${ date( 45 ) }`, '--cost=49', '--currency=USD', '--cycle=yearly', '--owner=Agency' );
}

/** Offers the EDD fixture a newer version with a download, or without one. */
function offerEddUpdate( withPackage = true ) {
	wpEval( `
		$t = get_site_transient( "update_plugins" );
		if ( ! is_object( $t ) ) { $t = new stdClass(); $t->last_checked = time(); }
		$t->response = isset( $t->response ) && is_array( $t->response ) ? $t->response : array();
		$t->response["alc-edd-fixture/alc-edd-fixture.php"] = (object) array( "id" => "vendor.example/edd", "slug" => "alc-edd-fixture", "plugin" => "alc-edd-fixture/alc-edd-fixture.php", "new_version" => "9.9.9", "url" => "https://vendor.example/", "package" => ${ withPackage ? '"https://vendor.example/edd.zip"' : '""' } );
		set_site_transient( "update_plugins", $t );` );
}

/** The EDD fixture was expired, got renewed, and the site is behind: the Plugins notice shows. */
function seedRenewed() {
	setEdd( 'expired' );
	wp( 'axle-license-tracker', 'remind', '--dry-run' );
	offerEddUpdate( true );
	setEdd( 'valid' );
	wp( 'axle-license-tracker', 'remind', '--dry-run' );
}

/** The EDD fixture was marked as renewed some days ago, and its vendor still has it expired. */
function seedUnnoticed( daysAgo = 3 ) {
	setEdd( 'expired' );
	wp( 'axle-license-tracker', 'remind', '--dry-run' );
	wp( 'axle-license-tracker', 'renewed', 'plugin:alc-edd-fixture/alc-edd-fixture.php' );
	wpEval(
		`$p = get_posts( array( "post_type" => "axle_license_record", "post_status" => "any", "numberposts" => 1, "fields" => "ids", "meta_key" => "_axle_license_component", "meta_value" => "plugin:alc-edd-fixture/alc-edd-fixture.php" ) );
		$r = get_post_meta( $p[0], "_axle_license_marked_renewed", true ); $r["at"] = time() - ${ Number( daysAgo ) } * DAY_IN_SECONDS; update_post_meta( $p[0], "_axle_license_marked_renewed", $r );`
	);
}

/** Undoes seedRenewed. */
function clearRenewed() {
	wpEval( '$t = get_site_transient( "update_plugins" ); if ( is_object( $t ) && isset( $t->response["alc-edd-fixture/alc-edd-fixture.php"] ) ) { unset( $t->response["alc-edd-fixture/alc-edd-fixture.php"] ); set_site_transient( "update_plugins", $t ); }' );
	wp( 'axle-license-tracker', 'remind', '--dry-run' );
}

/** Marks a hub site as failing, as three failed syncs in a row would. */
function failSite( label ) {
	wpEval(
		`$sites = get_option( "axle_license_tracker_hub_sites", array() );
		foreach ( $sites as $id => $site ) {
			if ( ${ JSON.stringify( label ) } === $site["label"] ) {
				$sites[ $id ]["fails"] = 3;
				$sites[ $id ]["tried"] = time() - 600;
				$sites[ $id ]["error"] = "The site could not be reached: Connection refused. Check the address and that the site is online.";
			}
		}
		update_option( "axle_license_tracker_hub_sites", $sites, false );`
	);
}

/** Removes every site from the hub, with its data. */
function removeSites() {
	wpEval( 'foreach ( array_keys( (array) get_option( "axle_license_tracker_hub_sites", array() ) ) as $id ) { delete_option( "axle_license_tracker_hub_data_" . $id ); } delete_option( "axle_license_tracker_hub_sites" );' );
}

/** Makes the EDD fixture's key look like it was first seen on another address, and gives it a key history and keeping turned on. */
function seedCopy() {
	try {
		// Exits 1 while a fixture license is expired; the check itself ran.
		wp( 'axle-license-tracker', 'scan' );
	} catch ( error ) {
		// Expected.
	}
	wpEval( `
		$id   = "plugin:alc-edd-fixture/alc-edd-fixture.php";
		$post = get_posts( array( "post_type" => "axle_license_record", "post_status" => "any", "numberposts" => 1, "fields" => "ids", "meta_key" => "_axle_license_component", "meta_value" => $id ) );
		if ( $post ) {
			$fp = get_post_meta( $post[0], "_axle_license_key_fp", true );
			update_post_meta( $post[0], "_axle_license_home", array( "fp" => $fp, "host" => "live.example.org", "at" => time() - DAY_IN_SECONDS ) );
			update_post_meta( $post[0], "_axle_license_key_history", array( array( "at" => time() - 3600, "by" => 1, "via" => "user", "from" => "", "to" => $fp ) ) );
			update_post_meta( $post[0], "_axle_license_keep", 1 );
		}` );
}

/** Takes seedCopy() back. */
function clearCopy() {
	wpEval( `
		$post = get_posts( array( "post_type" => "axle_license_record", "post_status" => "any", "numberposts" => 1, "fields" => "ids", "meta_key" => "_axle_license_component", "meta_value" => "plugin:alc-edd-fixture/alc-edd-fixture.php" ) );
		if ( $post ) {
			foreach ( array( "_axle_license_home", "_axle_license_key_history", "_axle_license_keep", "_axle_license_activity", "_axle_license_usage_map" ) as $key ) {
				delete_post_meta( $post[0], $key );
			}
		}
		delete_option( "axle_license_tracker_home" );` );
}

/**
 * Stores a zip of the EDD fixture at a newer version as the kept package, as if Keeper had saved it.
 *
 * @param {string}  version Version inside the zip.
 * @param {boolean} tamper  Record a wrong checksum, so the install must refuse the file.
 */
function seedKept( version = '1.4.3', tamper = false ) {
	wpEval( `
		$id   = "plugin:alc-edd-fixture/alc-edd-fixture.php";
		$base = wp_upload_dir( null, false )["basedir"] . "/axle-license-tracker";
		wp_mkdir_p( $base . "/e2ekeptdir" );
		$zip_path = $base . "/e2ekeptdir/kept.zip";
		@unlink( $zip_path );
		$zip = new ZipArchive();
		$zip->open( $zip_path, ZipArchive::CREATE );
		$src = file_get_contents( WP_PLUGIN_DIR . "/alc-edd-fixture/alc-edd-fixture.php" );
		$zip->addFromString( "alc-edd-fixture/alc-edd-fixture.php", preg_replace( "/Version: [0-9.]+/", "Version: ${ version }", $src, 1 ) );
		$zip->close();
		$post = get_posts( array( "post_type" => "axle_license_record", "post_status" => "any", "numberposts" => 1, "fields" => "ids", "meta_key" => "_axle_license_component", "meta_value" => $id ) );
		update_post_meta( $post[0], "_axle_license_kept", array( "version" => "${ version }", "path" => "e2ekeptdir/kept.zip", "size" => filesize( $zip_path ), "at" => time(), "sha" => ${ tamper ? '"0000"' : 'hash_file( "sha256", $zip_path )' } ) );` );
}

/** Takes seedKept() back: the record and the file. */
function clearKept() {
	wpEval( `
		$base = wp_upload_dir( null, false )["basedir"] . "/axle-license-tracker";
		@unlink( $base . "/e2ekeptdir/kept.zip" );
		@rmdir( $base . "/e2ekeptdir" );
		$post = get_posts( array( "post_type" => "axle_license_record", "post_status" => "any", "numberposts" => 1, "fields" => "ids", "meta_key" => "_axle_license_component", "meta_value" => "plugin:alc-edd-fixture/alc-edd-fixture.php" ) );
		if ( $post ) { delete_post_meta( $post[0], "_axle_license_kept" ); }` );
}

module.exports = { seedKept, clearKept, seedCopy, clearCopy, offerEddUpdate, seedRenewed, seedUnnoticed, clearRenewed, failSite, removeSites, KEYS, PLUGINS, installFixtures, removeFixtures, resetData, setFreemius, setEdd, setLastSeen, rows, seedDemo };
