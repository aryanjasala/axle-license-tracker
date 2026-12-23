// Ask the owner: a private link with two buttons, answered without a login.
const { test, expect, wp } = require( './utils' );
const seed = require( './seed' );

const SCREEN = '/wp-admin/plugins.php?page=axle-license-tracker';
const EDD = 'plugin:alc-edd-fixture/alc-edd-fixture.php';
const EDIT = `${ SCREEN }&edit=${ encodeURIComponent( EDD ) }`;
const MAIL = '/tmp/alc-ask-mail.txt';

const date = ( days ) => new Date( Date.now() + days * 86400000 ).toISOString().slice( 0, 10 );

/** Sends the owner email from WP-CLI and returns the token of its link. */
const sendAndCapture = () => {
	wp(
		`--exec=WP_CLI::add_wp_hook( 'axle_license_tracker_ask_email', function ( $e ) { file_put_contents( '${ MAIL }', $e['body'] ); return $e; } );`,
		'axle-license-tracker',
		'ask',
		EDD,
		'--send'
	);
	const body = wp( 'eval', `echo file_get_contents( '${ MAIL }' );` );
	const match = body.match( /[?&]t=([0-9]+\.[A-Za-z0-9]{32})/ );
	expect( match ).toBeTruthy();
	return match[ 1 ];
};

const link = ( token ) => `/wp-admin/admin-post.php?action=axle_license_tracker_answer&t=${ token }`;

test.describe( 'Ask the owner', () => {
	test.beforeAll( () => {
		seed.removeFixtures();
		seed.installFixtures();
		seed.setEdd( 'valid' );
		try {
			wp( 'axle-license-tracker', 'scan' );
		} catch ( error ) {
			// Exits 1 while a fixture license is expired; the check itself ran.
		}
		wp( 'axle-license-tracker', 'set', EDD, `--renewal=${ date( 10 ) }`, '--cost=199', '--currency=USD', '--cycle=yearly', '--owner=Bean There', '--owner-email=owner@example.com' );
	} );

	test.afterAll( () => {
		wp( 'axle-license-tracker', 'ask', EDD, '--off' );
		seed.removeFixtures();
	} );

	test( 'a person turns asking on from the edit screen', async ( { page } ) => {
		await page.goto( EDIT );
		const card = page.locator( '.axle-license-ask' );
		await expect( card ).toContainText( 'Ask the owner' );
		await card.getByRole( 'button', { name: 'Ask the owner' } ).click();
		await expect( page.locator( '.axle-license-notice' ) ).toContainText( 'will be asked' );
		await expect( page.locator( '.axle-license-ask' ).getByRole( 'button', { name: 'Stop asking the owner' } ) ).toBeVisible();
	} );

	test.describe( 'with no login', () => {
		test.use( { storageState: { cookies: [], origins: [] } } );

		test( 'opening the link changes nothing, and a button press records the answer once', async ( { page } ) => {
			const token = sendAndCapture();

			await page.goto( link( token ) );
			await expect( page.getByRole( 'button', { name: 'Renew it' } ) ).toBeVisible();
			await expect( page.locator( 'body' ) ).toContainText( 'ALC EDD Fixture' );
			await expect( page.locator( 'body' ) ).toContainText( '199' );
			expect( wp( 'axle-license-tracker', 'ask', EDD ) ).toContain( 'No answer yet' );

			// A second visit with no press, such as a mail scanner, still changes nothing.
			await page.goto( link( token ) );
			expect( wp( 'axle-license-tracker', 'ask', EDD ) ).toContain( 'No answer yet' );

			await page.getByRole( 'button', { name: 'Let it lapse' } ).click();
			await expect( page.locator( 'body' ) ).toContainText( 'You said to let it lapse' );
			expect( wp( 'axle-license-tracker', 'ask', EDD ) ).toContain( 'lapse' );

			// The link works once.
			await page.goto( link( token ) );
			await expect( page.locator( 'body' ) ).toContainText( 'This link does not work any more' );
		} );

		test( 'a wrong link shows the same page and five wrong guesses lock the real one', async ( { page } ) => {
			wp( 'axle-license-tracker', 'ask', EDD, '--clear' );
			wp( 'axle-license-tracker', 'ignore', EDD, '--undo' );
			const token = sendAndCapture();
			const [ id ] = token.split( '.' );

			for ( let i = 0; i < 5; i++ ) {
				await page.goto( link( `${ id }.${ 'x'.repeat( 31 ) }${ i }` ) );
				await expect( page.locator( 'body' ) ).toContainText( 'This link does not work any more' );
			}
			await page.goto( link( token ) );
			await expect( page.locator( 'body' ) ).toContainText( 'This link does not work any more' );

			await page.goto( link( 'nonsense' ) );
			await expect( page.locator( 'body' ) ).toContainText( 'This link does not work any more' );
		} );
	} );

	test( 'the answer shows on the edit screen, reminders stop, and a person can clear it', async ( { page } ) => {
		wp( 'axle-license-tracker', 'ignore', EDD, '--undo' );
		wp( 'axle-license-tracker', 'ask', EDD, '--on' );
		const token = sendAndCapture();
		const browser = page.context().browser();
		const guest = await browser.newContext();
		const guestPage = await guest.newPage();
		await page.goto( SCREEN );
		const base = new URL( page.url() ).origin;
		await guestPage.goto( base + link( token ) );
		await guestPage.getByRole( 'button', { name: 'Renew it' } ).click();
		await expect( guestPage.locator( 'body' ) ).toContainText( 'You said to renew it' );
		await guest.close();

		await page.goto( EDIT );
		await expect( page.locator( '.axle-license-ask' ) ).toContainText( 'The owner answered: Renew it' );
		const plan = wp( 'axle-license-tracker', 'remind', '--dry-run', '--format=json' );
		expect( plan ).not.toContain( 'alc-edd-fixture' );

		await page.locator( '.axle-license-ask' ).getByRole( 'button', { name: 'Clear the answer' } ).click();
		await expect( page.locator( '.axle-license-notice' ) ).toContainText( 'The answer is cleared' );
		expect( wp( 'axle-license-tracker', 'ask', EDD ) ).toContain( 'No answer yet' );
	} );
} );
