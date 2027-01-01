const { test, expect } = require( '@playwright/test' );
const {
	openNewEvent,
	setTitle,
	canvas,
	clickAddDate,
	waitForSaveQuiet,
	readEditorState,
	fetchChildDates,
} = require( '../../fixtures' );

/**
 * A changed date must be saved by every route that saves the post, and saving
 * it must not change the status the user chose.
 */

const CONTRIBUTOR = {
	username: 'e2e-contributor',
	password: 'e2e-contributor-pass',
};

/**
 * Read an event's saved status and date count from the server.
 *
 * @param {import('@playwright/test').Page} page
 */
async function readSaved( page ) {
	const { postId } = await readEditorState( page );
	const status = await page.evaluate( async ( id ) => {
		const post = await window.wp.apiFetch( {
			path: `/wp/v2/se-event/${ id }?context=edit`,
		} );
		return post.status;
	}, postId );
	const { dates } = await fetchChildDates( page, postId );

	return { postId, status, dates: dates.length };
}

/**
 * Open the publish panel and return its confirm button.
 *
 * @param {import('@playwright/test').Page} page
 */
async function openPublishPanel( page ) {
	await page.locator( '.editor-post-publish-panel__toggle' ).click();
	const confirm = page.locator(
		'.editor-post-publish-panel .editor-post-publish-button'
	);
	await expect( confirm ).toBeVisible();
	return confirm;
}

/**
 * Publish a new event with one date, then return to editing its dates.
 *
 * @param {import('@playwright/test').Page} page
 * @param {string}                          title
 */
async function publishWithOneDate( page, title ) {
	await openNewEvent( page );
	await setTitle( page, title );
	await clickAddDate( page );
	await ( await openPublishPanel( page ) ).click();
	await waitForSaveQuiet( page, 1500 );
	expect( await readSaved( page ) ).toMatchObject( {
		status: 'publish',
		dates: 1,
	} );
	await page.getByRole( 'button', { name: 'Close panel' } ).click();
}

test.describe( 'Event dates – every way of saving', () => {
	test( 'an event set to Private in the publish panel stays private', async ( {
		page,
	} ) => {
		await openNewEvent( page );
		await setTitle( page, 'E2E Private With Date' );
		await clickAddDate( page );

		const confirm = await openPublishPanel( page );
		const panel = page.locator( '.editor-post-publish-panel' );
		await panel.getByRole( 'button', { name: /^visibility/i } ).click();
		await panel.getByRole( 'radio', { name: /^private/i } ).click();
		await confirm.click();
		await waitForSaveQuiet( page, 1500 );

		expect( await readSaved( page ) ).toMatchObject( {
			status: 'private',
			dates: 1,
		} );
	} );

	test( 'a contributor can submit an event with a date for review', async ( {
		page,
		browser,
		baseURL,
	} ) => {
		await page.goto( '/wp-admin/' );
		await page.evaluate( async ( user ) => {
			const found = await window.wp.apiFetch( {
				path: `/wp/v2/users?context=edit&search=${ user.username }`,
			} );
			if ( ! found.length ) {
				await window.wp.apiFetch( {
					path: '/wp/v2/users',
					method: 'POST',
					data: {
						...user,
						email: `${ user.username }@example.com`,
						roles: [ 'contributor' ],
					},
				} );
			}
		}, CONTRIBUTOR );

		const context = await browser.newContext( {
			baseURL,
			storageState: { cookies: [], origins: [] },
		} );
		const contributor = await context.newPage();
		await contributor.goto( '/wp-login.php' );
		await contributor.locator( '#user_login' ).fill( CONTRIBUTOR.username );
		await contributor.locator( '#user_pass' ).fill( CONTRIBUTOR.password );
		await contributor.locator( '#wp-submit' ).click();
		await contributor.waitForURL( /wp-admin/ );

		await openNewEvent( contributor );
		await setTitle( contributor, 'E2E Contributor With Date' );
		await clickAddDate( contributor );
		await ( await openPublishPanel( contributor ) ).click();
		await waitForSaveQuiet( contributor, 1500 );

		expect( await readSaved( contributor ) ).toMatchObject( {
			status: 'pending',
			dates: 1,
		} );
		await context.close();
	} );

	test( 'Save draft saves a changed date', async ( { page } ) => {
		await openNewEvent( page );
		await setTitle( page, 'E2E Draft With Date' );
		await clickAddDate( page );
		await page.locator( '.editor-post-save-draft' ).click();
		await waitForSaveQuiet( page, 1500 );

		expect( await readSaved( page ) ).toMatchObject( {
			status: 'draft',
			dates: 1,
		} );
		expect( ( await readEditorState( page ) ).isDirty ).toBe( false );

		// A date change alone must be enough to make the draft saveable again.
		await clickAddDate( page );
		await page.locator( '.editor-post-save-draft' ).click();
		await waitForSaveQuiet( page, 1500 );

		expect( await readSaved( page ) ).toMatchObject( {
			status: 'draft',
			dates: 2,
		} );
		await expect(
			canvas( page ).locator( '.se-unsaved-changes-message' )
		).toHaveCount( 0 );
	} );

	test( 'the keyboard shortcut saves a changed date on a published event', async ( {
		page,
	} ) => {
		await publishWithOneDate( page, 'E2E Shortcut With Date' );

		await clickAddDate( page );
		await page.keyboard.press( 'ControlOrMeta+s' );
		await waitForSaveQuiet( page, 1500 );

		expect( await readSaved( page ) ).toMatchObject( {
			status: 'publish',
			dates: 2,
		} );
		expect( ( await readEditorState( page ) ).isDirty ).toBe( false );
	} );

	test( 'an autosave leaves the dates of a published event alone', async ( {
		page,
	} ) => {
		await publishWithOneDate( page, 'E2E Autosave Published' );

		await clickAddDate( page );
		await page.evaluate( () =>
			window.wp.data.dispatch( 'core/editor' ).autosave()
		);
		await waitForSaveQuiet( page, 1500 );

		expect( await readSaved( page ) ).toMatchObject( {
			status: 'publish',
			dates: 1,
		} );
		expect( ( await readEditorState( page ) ).isDirty ).toBe( true );
	} );

	test( 'an autosave of your own draft includes its dates', async ( {
		page,
	} ) => {
		await openNewEvent( page );
		await setTitle( page, 'E2E Autosave Draft' );
		await page.locator( '.editor-post-save-draft' ).click();
		await waitForSaveQuiet( page, 1500 );

		await clickAddDate( page );
		await page.evaluate( () =>
			window.wp.data.dispatch( 'core/editor' ).autosave()
		);
		await waitForSaveQuiet( page, 1500 );

		expect( await readSaved( page ) ).toMatchObject( {
			status: 'draft',
			dates: 1,
		} );
	} );

	test( 'the post is not saved when its dates cannot be', async ( {
		page,
	} ) => {
		await openNewEvent( page );
		await setTitle( page, 'E2E Failed Date Save' );
		await clickAddDate( page );
		await page.route(
			( url ) =>
				/event-dates\/\d+\/sync/.test( decodeURIComponent( url.href ) ),
			( route ) =>
				route.fulfill( {
					status: 500,
					json: { code: 'server_error', message: 'No.' },
				} )
		);

		await ( await openPublishPanel( page ) ).click();
		await waitForSaveQuiet( page, 1500 );

		expect( ( await readSaved( page ) ).status ).not.toBe( 'publish' );
		await expect(
			page
				.locator( '.components-snackbar, .components-notice' )
				.filter( { hasText: 'Failed to save event dates' } )
				.first()
		).toBeVisible();
	} );
} );
