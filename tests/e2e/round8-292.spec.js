// A kept version whose copy fails: the old folder comes back and the plugin stays on.
const { test, expect, wp } = require( './utils' );
const seed = require( './seed' );

const EDD = 'plugin:alc-edd-fixture/alc-edd-fixture.php';
const EDIT = `/wp-admin/plugins.php?page=axle-license-tracker&edit=${ encodeURIComponent( EDD ) }`;

const field = ( name ) => wp( 'plugin', 'get', 'alc-edd-fixture', `--field=${ name }` );

test.describe( 'A failed install of the kept version', () => {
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
		wp( 'option', 'delete', 'alc_fixture_fail_install' );
		seed.clearKept();
		seed.removeFixtures();
	} );

	test( 'the old folder is restored and the plugin is active again', async ( { page } ) => {
		seed.seedKept( '1.4.3' );
		wp( 'option', 'update', 'alc_fixture_fail_install', '1' );
		await page.goto( EDIT );
		await page.getByRole( 'button', { name: 'Install kept 1.4.3' } ).click();
		await page.locator( '#axle-license-install-kept' ).getByRole( 'button', { name: 'Install the kept version' } ).click();
		await expect( page.locator( '.axle-license-notice' ) ).toContainText( 'The fixture stopped the copy' );

		// The restore and the activation run as the request shuts down.
		await expect.poll( () => field( 'status' ) ).toBe( 'active' );
		expect( field( 'version' ) ).toBe( '1.4.2' );
	} );
} );
