// Round 7: installing the kept version, and the fixes around kept packages.
const { test, expect, wp } = require( './utils' );
const seed = require( './seed' );

const SCREEN = '/wp-admin/plugins.php?page=axle-license-tracker';
const EDD = 'plugin:alc-edd-fixture/alc-edd-fixture.php';
const EDIT = `${ SCREEN }&edit=${ encodeURIComponent( EDD ) }`;

const installedVersion = () => wp( 'plugin', 'get', 'alc-edd-fixture', '--field=version' );

test.describe( 'Install the kept version', () => {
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
		seed.clearKept();
		seed.removeFixtures();
	} );

	test( 'a kept file that was changed is refused and the installed plugin stays as it was', async ( { page } ) => {
		seed.seedKept( '1.4.3', true );
		await page.goto( EDIT );
		await page.getByRole( 'button', { name: 'Install kept 1.4.3' } ).click();
		await page.locator( '#axle-license-install-kept' ).getByRole( 'button', { name: 'Install the kept version' } ).click();
		await expect( page.locator( '.axle-license-notice' ) ).toContainText( 'missing or was changed' );
		expect( installedVersion() ).toBe( '1.4.2' );
		expect( wp( 'plugin', 'get', 'alc-edd-fixture', '--field=status' ) ).toBe( 'active' );
	} );

	test( 'a kept version installs through the upgrader, the plugin stays active and no backup is left behind', async ( { page } ) => {
		seed.seedKept( '1.4.3' );
		await page.goto( EDIT );
		await page.getByRole( 'button', { name: 'Install kept 1.4.3' } ).click();
		await page.locator( '#axle-license-install-kept' ).getByRole( 'button', { name: 'Install the kept version' } ).click();
		await expect( page.locator( '.axle-license-notice' ) ).toContainText( 'is installed' );
		expect( installedVersion() ).toBe( '1.4.3' );
		expect( wp( 'plugin', 'get', 'alc-edd-fixture', '--field=status' ) ).toBe( 'active' );
		expect( wp( 'eval', 'echo is_dir( WP_CONTENT_DIR . "/upgrade-temp-backup/plugins/alc-edd-fixture" ) ? "left" : "clean";' ) ).toBe( 'clean' );
	} );
} );
