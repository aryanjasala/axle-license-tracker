// "Mark as renewed", its Undo, and a renewal the site did not notice.
const { test, expect, wp, wpEval } = require( './utils' );
const seed = require( './seed' );

const SCREEN = '/wp-admin/plugins.php?page=axle-license-tracker';
const EDD = 'plugin:alc-edd-fixture/alc-edd-fixture.php';
const SILENT = 'plugin:alc-silent-fixture/alc-silent-fixture.php';
const BLOCKED = 'plugin:alc-blocked-fixture/alc-blocked-fixture.php';

const day = ( offset ) => wpEval( `echo gmdate( "Y-m-d", strtotime( current_time( "Y-m-d" ) . " 00:00:00 UTC" ) + ( ${ Number( offset ) } * DAY_IN_SECONDS ) );` );

const mails = () => {
	try {
		return JSON.parse( wp( 'option', 'get', 'alc_fixture_mail', '--format=json' ) );
	} catch ( error ) {
		return [];
	}
};

/** A meta value of a component's record, decoded, or null. */
const meta = ( id, key ) =>
	JSON.parse(
		wpEval(
			`$p = get_posts( array( "post_type" => "axle_license_record", "post_status" => "any", "numberposts" => 1, "fields" => "ids", "meta_key" => "_axle_license_component", "meta_value" => ${ JSON.stringify( id ) } ) );
			echo $p && metadata_exists( "post", $p[0], ${ JSON.stringify( key ) } ) ? wp_json_encode( get_post_meta( $p[0], ${ JSON.stringify( key ) }, true ) ) : "null";`
		)
	);

/** Moves a "Mark as renewed" back in time, as if it happened some days ago. */
const ageMark = ( id, days ) =>
	wpEval(
		`$p = get_posts( array( "post_type" => "axle_license_record", "post_status" => "any", "numberposts" => 1, "fields" => "ids", "meta_key" => "_axle_license_component", "meta_value" => ${ JSON.stringify( id ) } ) );
		$r = get_post_meta( $p[0], "_axle_license_marked_renewed", true ); $r["at"] = time() - ${ Number( days ) } * DAY_IN_SECONDS; update_post_meta( $p[0], "_axle_license_marked_renewed", $r );`
	);

const row = ( page, id ) => page.locator( `.axle-license-table tr[data-component="${ id }"]` );

test.describe( 'Mark as renewed', () => {
	test.beforeAll( () => {
		seed.removeFixtures();
		seed.installFixtures();
		seed.setFreemius( 300 );
		seed.setEdd( 'valid' );
		try {
			wp( 'axle-license-tracker', 'scan' );
		} catch ( error ) {
			// Exits 1 while something is blocked or at risk.
		}
	} );

	test.afterAll( () => {
		seed.removeFixtures();
	} );

	test( 'a lapsed date entered by hand moves on by a year, and Undo puts it back', async ( { page } ) => {
		const lapsed = day( -8 );
		wp( 'axle-license-tracker', 'set', SILENT, `--renewal=${ lapsed }`, '--cycle=yearly', '--auto-renew=no' );
		expect( seed.rows()[ SILENT ].state ).toBe( 'expired' );

		await page.goto( SCREEN );
		await row( page, SILENT ).hover();
		await row( page, SILENT ).locator( 'a[data-action="renewed"]' ).click();
		const notice = page.locator( '.axle-license-notice' );
		await expect( notice ).toContainText( 'ALC Silent Fixture is marked as renewed. Next renewal:' );
		const next = seed.rows()[ SILENT ];
		expect( next.state ).not.toBe( 'expired' );
		expect( next.renewal > day( 300 ) ).toBe( true );
		expect( meta( SILENT, '_axle_license_marked_renewed' ) ).toMatchObject( { from: lapsed, to: next.renewal, by: 1 } );
		// Nothing left to mark: the next renewal is a year away.
		await expect( row( page, SILENT ).locator( 'a[data-action="renewed"]' ) ).toHaveCount( 0 );

		await notice.locator( '.axle-license-undo' ).click();
		await expect( page.locator( '.axle-license-notice' ) ).toContainText( 'is no longer marked as renewed' );
		expect( seed.rows()[ SILENT ] ).toMatchObject( { state: 'expired', renewal: lapsed } );
		expect( meta( SILENT, '_axle_license_marked_renewed' ) ).toBeNull();

		wp( 'axle-license-tracker', 'set', SILENT, '--renewal=', '--cycle=', '--auto-renew=' );
	} );

	test( 'a renewal the site did not notice says why, links to the vendor screen, and emails once', async ( { page } ) => {
		seed.setEdd( 'expired' );
		wp( 'axle-license-tracker', 'remind', '--dry-run' );

		// From the edit screen: the Renewal card offers the mark.
		await page.goto( `${ SCREEN }&edit=${ encodeURIComponent( EDD ) }` );
		const card = page.locator( '.axle-license-renewal' );
		await expect( card ).toContainText( 'Renewed it with the vendor? Mark it as renewed.' );
		await card.getByRole( 'button', { name: 'Mark as renewed' } ).click();
		await expect( page.locator( '.axle-license-notice' ) ).toContainText( 'ALC EDD Fixture is marked as renewed. If the site still sees it as lapsed in 2 days' );
		await expect( page.locator( '.axle-license-renewal' ) ).toContainText( 'Marked as renewed on' );
		await expect( page.locator( '.axle-license-renewal' ) ).toContainText( 'This site still sees it as lapsed.' );

		// Too soon to say anything on the list.
		await page.goto( SCREEN );
		await expect( page.locator( '.axle-license-unnoticed-notice' ) ).toHaveCount( 0 );
		await expect( row( page, EDD ).locator( '.axle-license-marked' ) ).toContainText( 'Marked as renewed on' );

		// Three days on, the vendor still has the old status.
		ageMark( EDD, 3 );
		await page.goto( SCREEN );
		const notice = page.locator( '.axle-license-unnoticed-notice' );
		await expect( notice ).toHaveCount( 1 );
		await expect( notice ).toContainText( 'ALC EDD Fixture was marked as renewed on' );
		await expect( notice ).toContainText( 'still sees the license as Expired.' );
		await expect( notice ).toContainText( 'does not store when it last checked' );
		await expect( notice ).toContainText( 'activate the key again' );
		await expect( row( page, EDD ).locator( '.axle-license-unnoticed' ) ).toHaveText( 'Renewed, but the site has not noticed' );
		// Notices stay on the plugin's own screen.
		await page.goto( '/wp-admin/plugins.php' );
		await expect( page.locator( '.axle-license-unnoticed-notice' ) ).toHaveCount( 0 );

		wp( 'option', 'delete', 'alc_fixture_mail' );
		wp( 'cron', 'event', 'run', 'axle_license_tracker_daily' );
		wp( 'cron', 'event', 'run', 'axle_license_tracker_daily' );
		const sent = mails().filter( ( mail ) => mail.subject.includes( 'ALC EDD Fixture: renewed, but the site has not noticed' ) );
		expect( sent ).toHaveLength( 1 );
		expect( sent[ 0 ].message ).toContain( 'activate the key again' );

		// The close button remembers it.
		await page.goto( SCREEN );
		await page.locator( '.axle-license-unnoticed-notice .notice-dismiss' ).click();
		await expect.poll( () => meta( EDD, '_axle_license_marked_renewed' ).dismissed ).toBe( true );
		await page.goto( SCREEN );
		await expect( page.locator( '.axle-license-unnoticed-notice' ) ).toHaveCount( 0 );

		seed.setEdd( 'valid' );
		wp( 'axle-license-tracker', 'remind', '--dry-run' );
	} );

	test( 'when the vendor stores the renewal the site notices it, and WP-CLI can mark and undo', async () => {
		seed.setEdd( 'expired' );
		wp( 'axle-license-tracker', 'remind', '--dry-run' );
		expect( wp( 'axle-license-tracker', 'renewed', EDD ) ).toContain( 'Marked ALC EDD Fixture as renewed.' );
		ageMark( EDD, 3 );
		expect( wp( 'axle-license-tracker', 'show', EDD, '--format=json' ) ).toContain( 'not_noticed' );

		seed.setEdd( 'valid' );
		wp( 'axle-license-tracker', 'remind', '--dry-run' );
		const record = meta( EDD, '_axle_license_marked_renewed' );
		expect( record.noticed ).toBeGreaterThan( 0 );
		expect( wp( 'axle-license-tracker', 'show', EDD, '--format=json' ) ).not.toContain( 'not_noticed' );

		// A blocked update can be marked too, and taken back.
		expect( seed.rows()[ BLOCKED ].risk ).toBe( 'blocked' );
		wp( 'axle-license-tracker', 'renewed', BLOCKED );
		expect( meta( BLOCKED, '_axle_license_marked_renewed' ) ).toMatchObject( { to: '', from: '' } );
		expect( wp( 'axle-license-tracker', 'renewed', BLOCKED, '--undo' ) ).toContain( 'no longer marked as renewed' );
		expect( meta( BLOCKED, '_axle_license_marked_renewed' ) ).toBeNull();
	} );
} );
