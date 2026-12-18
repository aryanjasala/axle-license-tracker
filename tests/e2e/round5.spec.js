// Copies of the site, key history, "still worth renewing?" and keeping the version a license paid for.
const { test, expect, wp, wpEval } = require( './utils' );
const seed = require( './seed' );

const SCREEN = '/wp-admin/plugins.php?page=axle-license-tracker';
const EDD = 'plugin:alc-edd-fixture/alc-edd-fixture.php';
const EDIT = `${ SCREEN }&edit=${ encodeURIComponent( EDD ) }`;

/** A meta value of a component's record, decoded, or null. */
const meta = ( id, key ) =>
	JSON.parse(
		wpEval(
			`$p = get_posts( array( "post_type" => "axle_license_record", "post_status" => "any", "numberposts" => 1, "fields" => "ids", "meta_key" => "_axle_license_component", "meta_value" => ${ JSON.stringify( id ) } ) );
			echo $p && metadata_exists( "post", $p[0], ${ JSON.stringify( key ) } ) ? wp_json_encode( get_post_meta( $p[0], ${ JSON.stringify( key ) }, true ) ) : "null";`
		)
	);

test.describe( 'Copies, key history, usage and kept versions', () => {
	test.beforeAll( () => {
		seed.removeFixtures();
		seed.installFixtures();
		seed.setEdd( 'valid' );
		try {
			wp( 'axle-license-tracker', 'scan' );
		} catch ( error ) {
			// Exits 1 while a fixture license is expired; the check itself ran.
		}
	} );

	test.afterAll( () => {
		seed.clearCopy();
		seed.removeFixtures();
	} );

	test( 'a key first seen on another address is flagged as a copy, with the vendor fix, and one click accepts the address', async ( { page } ) => {
		seed.seedCopy();

		await page.goto( SCREEN );
		const notice = page.locator( '.axle-license-copy-notice' );
		await expect( notice ).toContainText( 'This site looks like a copy of live.example.org.' );
		await expect( page.locator( 'tr[data-component="' + EDD + '"] .axle-license-copy-flag' ) ).toContainText( 'Copy of live.example.org' );

		// The notice stays on the plugin's own screen.
		await page.goto( '/wp-admin/plugins.php' );
		await expect( page.locator( '.axle-license-copy-notice' ) ).toHaveCount( 0 );

		expect( wp( 'axle-license-tracker', 'copies', '--format=json' ) ).toContain( 'live.example.org' );

		await page.goto( EDIT );
		await expect( page.locator( '.axle-license-copy' ) ).toContainText( 'first seen on live.example.org' );
		await page.locator( '.axle-license-copy' ).getByRole( 'link', { name: 'This is the real address' } ).click();
		await expect( page.locator( '.axle-license-notice' ) ).toContainText( 'is now recorded as the real address of this site' );
		await expect( page.locator( '.axle-license-copy-notice' ) ).toHaveCount( 0 );
		expect( wp( 'axle-license-tracker', 'copies', '--format=count' ).trim() ).toBe( '0' );
	} );

	test( 'a changed key is recorded and shown with who made it', async ( { page } ) => {
		seed.seedCopy();
		await page.goto( EDIT );
		const card = page.locator( '.axle-license-keys' );
		await expect( card ).toContainText( 'Whose key is this?' );
		await expect( card.locator( '.axle-license-key-history tbody tr' ) ).toHaveCount( 1 );
		await expect( card ).toContainText( 'Key set:' );

		// A key changed outside any screen shows up on the next check, with no person.
		wp( 'option', 'update', 'alc_edd_fixture_license_key', 'ALCEDDKEY-changed-0000000000' );
		try {
			wp( 'axle-license-tracker', 'scan' );
		} catch ( error ) {
			// Exit code only.
		}
		expect( wp( 'axle-license-tracker', 'keys', EDD, '--format=json' ) ).toContain( 'detected' );
		await page.goto( EDIT );
		await expect( card.locator( '.axle-license-key-history tbody tr' ) ).toHaveCount( 2 );
		await expect( card ).toContainText( 'Not known: found on a check' );
		// Only fingerprints are shown, never a key.
		await expect( page.locator( 'body' ) ).not.toContainText( 'ALCEDDKEY-changed' );
		wp( 'option', 'update', 'alc_edd_fixture_license_key', seed.KEYS.edd );
	} );

	test( '"Still worth renewing?" says what is known, and "Let it lapse" can be undone', async ( { page } ) => {
		await page.goto( EDIT );
		const card = page.locator( '.axle-license-usage' );
		await expect( card ).toContainText( 'Still worth renewing?' );
		await expect( card ).toContainText( 'ALC EDD Fixture is active' );

		await card.getByRole( 'link', { name: 'Let it lapse' } ).click();
		const notice = page.locator( '.axle-license-notice' );
		await expect( notice ).toContainText( 'will lapse' );
		expect( meta( EDD, '_axle_license_ignored' ) ).toMatchObject( { by: 1 } );

		await notice.locator( '.axle-license-undo' ).click();
		await expect( page.locator( '.axle-license-notice' ) ).toContainText( 'is tracked again' );
		expect( meta( EDD, '_axle_license_ignored' ) ).toBeNull();

		expect( wp( 'axle-license-tracker', 'usage', EDD ) ).toContain( 'verdict:' );
	} );

	test( 'keeping can be turned on and off, and says why nothing is kept yet', async ( { page } ) => {
		seed.clearCopy();
		await page.goto( EDIT );
		const card = page.locator( '.axle-license-keep' );
		await card.getByRole( 'button', { name: 'Keep the newest version' } ).click();
		await expect( page.locator( '.axle-license-notice' ) ).toContainText( 'Keeping is on for' );
		expect( String( meta( EDD, '_axle_license_keep' ) ) ).toBe( '1' );
		await expect( page.locator( '.axle-license-keep .description' ).first() ).toContainText( 'Nothing to keep yet' );

		expect( wp( 'axle-license-tracker', 'keep', EDD ) ).toContain( 'Nothing is kept yet.' );

		await card.getByRole( 'button', { name: 'Stop keeping' } ).click();
		await expect( page.locator( '.axle-license-notice' ) ).toContainText( 'Keeping is off for' );
		expect( meta( EDD, '_axle_license_keep' ) ).toBeNull();
	} );
} );
