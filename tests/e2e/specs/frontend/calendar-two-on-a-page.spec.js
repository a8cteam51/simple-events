const { test, expect } = require( '@playwright/test' );
const { execSync } = require( 'child_process' );

const BASE_URL = process.env.WP_BASE_URL || 'http://localhost:8888';

/**
 * Two calendars on one page each keep their own settings and navigation.
 */
test.describe( 'two calendars on one page', () => {
	let pageId;

	test.beforeAll( () => {
		const out = execSync(
			`npx wp-env run cli --env-cwd='wp-content/plugins/simple-events' -- wp eval-file tests/e2e/fixtures/seed-calendar.php 1 two`,
			{ encoding: 'utf8' }
		);
		const match = out.match( /(\d+)\s*$/m );
		if ( ! match ) {
			throw new Error( 'Seeder did not return a page ID:\n' + out );
		}
		pageId = match[ 1 ];
	} );

	test( 'each one navigates with its own settings', async ( { page } ) => {
		const errors = [];
		page.on( 'pageerror', ( error ) => errors.push( error.message ) );
		await page.goto( `${ BASE_URL }/?page_id=${ pageId }` );

		const calendars = page.locator( '.simple-events-calendar' );
		await expect( calendars ).toHaveCount( 2 );

		for ( const [ index, arrowPosition ] of [
			'top',
			'bottom',
		].entries() ) {
			const calendar = calendars.nth( index );
			const [ request ] = await Promise.all( [
				page.waitForRequest(
					( sent ) =>
						/simple-events(\/|%2F)calendar/.test( sent.url() ) &&
						sent.method() === 'POST'
				),
				calendar
					.locator( '.simple-events-top-bar__today-button' )
					.first()
					.click(),
			] );

			expect( request.postDataJSON().attributes.arrowPosition ).toBe(
				arrowPosition
			);
			await expect(
				calendar.locator( '[data-js="simple-events-calendar-content"]' )
			).not.toHaveClass( /simple-events-calendar-content--hidden/ );
			await expect(
				calendar.locator( '.simple-events-calendar-month' )
			).toBeVisible();
		}

		expect( errors ).toEqual( [] );
	} );
} );
