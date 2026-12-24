// The Yoast SEO, WPForms, WP Rocket and Brainstorm Force readers, against stored values
// written in each vendor's own shape. Empty plugins stand in for the paid ones.
const { test, expect, wp, wpEval } = require( './utils' );
const seed = require( './seed' );

const SCREEN = '/wp-admin/plugins.php?page=axle-license-tracker';
const PLUGINS = {
	'wordpress-seo-premium/wp-seo-premium.php': 'Yoast SEO Premium',
	'wpforms/wpforms.php': 'WPForms Pro',
	'wp-rocket/wp-rocket.php': 'WP Rocket',
	'astra-addon/astra-addon.php': 'Astra Pro',
};
const KEYS = [ 'wpforms-E2EKEY-0123456789abcdef', 'e2ec0de1', 'E2EBSFKEY0123456789abcdef0123456' ];
const YOAST = 'plugin:wordpress-seo-premium/wp-seo-premium.php';
const row = ( page, id ) => page.locator( `.axle-license-row[data-component="${ id }"]` );

const scan = () => {
	try {
		wp( 'axle-license-tracker', 'scan' );
	} catch ( error ) {
		// Exits 1 while a license is expired; the check itself ran.
	}
};

const install = () =>
	wpEval(
		Object.entries( PLUGINS )
			.map(
				( [ file, name ] ) =>
					`wp_mkdir_p( dirname( WP_PLUGIN_DIR . "/${ file }" ) ); file_put_contents( WP_PLUGIN_DIR . "/${ file }", "<?php\\n/**\\n * Plugin Name: ${ name }\\n * Version: 1.0.0\\n */\\n" );`
			)
			.join( '' )
	);

const stored = () =>
	wpEval( `
		set_transient( "wpseo_site_information", (object) array( "url" => home_url(), "subscriptions" => array( (object) array(
			"renewal_url" => "https://my.yoast.com/subscriptions/", "expiry_date" => "2099-03-04T00:00:00.000Z",
			"product" => (object) array( "version" => "1.0.0", "name" => "Yoast SEO Premium", "slug" => "yoast-seo-wordpress-premium" ) ) ) ), DAY_IN_SECONDS );
		update_option( "wpforms_license", array( "key" => "${ KEYS[ 0 ] }", "type" => "pro", "is_expired" => true, "is_disabled" => false, "is_invalid" => false ) );
		update_option( "wp_rocket_settings", array( "consumer_key" => "${ KEYS[ 1 ] }", "consumer_email" => "owner@example.com" ) );
		set_transient( "wp_rocket_customer_data", (object) array( "licence_account" => 1, "licence_expiration" => gmmktime( 12, 0, 0, 5, 6, 2099 ), "has_auto_renew" => true ), DAY_IN_SECONDS );
		set_transient( "wp_rocket_licence_rejected", 1, DAY_IN_SECONDS );
		update_option( "brainstrom_products", array( "plugins" => array( "astra-addon" => array(
			"template" => "astra-addon/astra-addon.php", "type" => "plugin", "id" => "astra-addon", "status" => "not-registered", "purchase_key" => "" ) ), "themes" => array() ) );
	` );

const cleanUp = () => {
	wpEval(
		`require_once ABSPATH . "wp-admin/includes/class-wp-filesystem-base.php"; require_once ABSPATH . "wp-admin/includes/class-wp-filesystem-direct.php";
		foreach ( ${ JSON.stringify( Object.keys( PLUGINS ) ) } as $file ) { ( new WP_Filesystem_Direct( null ) )->rmdir( dirname( WP_PLUGIN_DIR . "/$file" ), true ); }
		foreach ( array( "wpforms_license", "wp_rocket_settings", "brainstrom_products" ) as $option ) { delete_option( $option ); }
		foreach ( array( "wpseo_site_information", "wp_rocket_customer_data", "wp_rocket_licence_rejected" ) as $name ) { delete_transient( $name ); }`
	);
	seed.resetData();
};

test.describe( 'Readers for Yoast SEO, WPForms, WP Rocket and Brainstorm Force', () => {
	test.beforeAll( () => {
		cleanUp();
		install();
		stored();
		scan();
	} );

	test.afterAll( () => {
		cleanUp();
	} );

	test( 'each vendor shows its own state, and no key', async ( { page } ) => {
		await page.goto( SCREEN );
		await expect( row( page, YOAST ).locator( '.axle-license-state-valid' ) ).toBeVisible();
		await expect( row( page, YOAST ) ).toContainText( 'Read from Yoast SEO' );
		await expect( row( page, 'plugin:wpforms/wpforms.php' ).locator( '.axle-license-state-expired' ) ).toBeVisible();
		await expect( row( page, 'plugin:wp-rocket/wp-rocket.php' ).locator( '.axle-license-state-invalid' ) ).toBeVisible();
		await expect( row( page, 'plugin:wp-rocket/wp-rocket.php' ) ).toContainText( 'disagrees' );
		await expect( row( page, 'plugin:astra-addon/astra-addon.php' ).locator( '.axle-license-state-missing' ) ).toBeVisible();
		await expect( page.locator( '.axle-license-read-count' ) ).toHaveText( 'Read automatically: 4 of 4' );

		const html = await page.content();
		for ( const key of KEYS ) {
			expect( html ).not.toContain( key );
		}
		const list = wp( 'axle-license-tracker', 'list', '--format=json', '--fields=id,read_from,fingerprint' );
		expect( list ).toContain( 'Read from WP Rocket' );
		for ( const key of KEYS ) {
			expect( list ).not.toContain( key );
		}
	} );

	test( 'a gone transient keeps the last reading, and a new shape says it could not be read', async ( { page } ) => {
		wp( 'transient', 'delete', 'wpseo_site_information' );
		await page.goto( SCREEN );
		await expect( row( page, YOAST ).locator( '.axle-license-state-valid' ) ).toBeVisible();
		await expect( row( page, YOAST ) ).toContainText( 'has not checked this license lately' );

		wpEval( 'set_transient( "wpseo_site_information", "a new way", DAY_IN_SECONDS );' );
		await page.goto( SCREEN );
		await expect( row( page, YOAST ).locator( '.axle-license-state-unknown' ) ).toBeVisible();
		await expect( row( page, YOAST ) ).toContainText( 'Could not read' );
		await expect( row( page, YOAST ) ).not.toContainText( '2099' );
	} );
} );
