// Before an upgrade: which premium plugins are stuck on their version and whether they can follow.
const { test, expect, wp } = require( './utils' );
const seed = require( './seed' );

const UPGRADE = '/wp-admin/plugins.php?page=axle-license-tracker&tab=upgrade';
const EDD = 'plugin:alc-edd-fixture/alc-edd-fixture.php';

const scan = () => {
	try {
		wp( 'axle-license-tracker', 'scan' );
	} catch ( error ) {
		// Exits 1 while a fixture license is expired; the check itself ran.
	}
};

test.describe( 'Before an upgrade', () => {
	test.beforeAll( () => {
		seed.removeFixtures();
		seed.installFixtures();
	} );

	test.afterAll( () => {
		seed.removeFixtures();
	} );

	test( 'a plugin with a valid license can be updated, one with an expired license is stuck', async ( { page } ) => {
		seed.setEdd( 'valid' );
		scan();
		await page.goto( UPGRADE );
		const row = page.locator( '.axle-license-upgrade-table tbody tr', { hasText: 'EDD' } ).first();
		await expect( row.locator( '.axle-badge' ) ).toHaveText( 'Can be updated' );

		seed.setEdd( 'expired' );
		scan();
		await page.goto( UPGRADE );
		await expect( page.locator( '.axle-license-upgrade-table tbody tr', { hasText: 'EDD' } ).first().locator( '.axle-badge' ) ).toHaveText( /Stuck/ );
	} );

	test( 'the target versions are kept in the form, and a bad one falls back', async ( { page } ) => {
		await page.goto( UPGRADE + '&php=8.3&wp=7.3' );
		await expect( page.locator( '#axle-license-upgrade-php' ) ).toHaveValue( '8.3' );
		await expect( page.locator( '#axle-license-upgrade-wp' ) ).toHaveValue( '7.3' );

		await page.goto( UPGRADE + '&php=soon' );
		await expect( page.locator( '#axle-license-upgrade-php' ) ).toHaveValue( '8.4' );
	} );

	test( 'the list downloads as CSV and from WP-CLI', async ( { page } ) => {
		seed.setEdd( 'expired' );
		scan();
		await page.goto( UPGRADE );
		const [ download ] = await Promise.all( [
			page.waitForEvent( 'download' ),
			page.getByRole( 'link', { name: 'Download CSV' } ).click(),
		] );
		expect( download.suggestedFilename() ).toMatch( /^upgrade-check-.*\.csv$/ );

		const rows = JSON.parse( wp( 'axle-license-tracker', 'upgrade', '--php=8.4', '--format=json' ) );
		const edd = rows.find( ( row ) => row.name.includes( 'EDD' ) );
		expect( edd ).toBeTruthy();
		expect( [ 'stuck', 'not-ready' ] ).toContain( edd.verdict );
	} );

	test( 'the CSV link needs its nonce', async ( { request } ) => {
		const response = await request.get( '/wp-admin/admin-post.php?action=axle_license_tracker_upgrade_export' );
		expect( response.status() ).not.toBe( 200 );
	} );
} );
