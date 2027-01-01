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
 * Read an event and its dates from the server.
 *
 * @param {import('@playwright/test').Page} page
 */
async function readPost( page ) {
	const { postId } = await readEditorState( page );
	const post = await page.evaluate(
		( id ) =>
			window.wp.apiFetch( {
				path: `/wp/v2/se-event/${ id }?context=edit`,
			} ),
		postId
	);
	const { dates } = await fetchChildDates( page, postId );

	return { ...post, dates };
}

/**
 * The IDs of the dates stored in the Event Information block's own markup.
 *
 * @param {string} content Raw post content.
 */
function datesInContent( content ) {
	const [ , attributes ] = content.match(
		/wp:simple-events\/event-info (\{.*?\}) \/-->/
	);
	return JSON.parse( attributes )
		.eventDates.map( ( { id } ) => id )
		.sort();
}

const isSync = ( url ) =>
	/event-dates\/\d+\/sync/.test( decodeURIComponent( url.href ) );

const failSync = ( route ) =>
	route.fulfill( {
		status: 500,
		json: { code: 'server_error', message: 'No.' },
	} );

/**
 * @param {import('@playwright/test').Page} page
 */
async function saveDraft( page ) {
	await page.locator( '.editor-post-save-draft' ).click();
	await waitForSaveQuiet( page, 1500 );
}

/**
 * @param {import('@playwright/test').Page} page
 */
async function autosave( page ) {
	await page.evaluate( () =>
		window.wp.data.dispatch( 'core/editor' ).autosave()
	);
	await waitForSaveQuiet( page, 1500 );
}

/**
 * Choose the event's timezone in the block's settings.
 *
 * @param {import('@playwright/test').Page} page
 * @param {string}                          name
 */
async function chooseTimezone( page, name ) {
	await page.evaluate( () => {
		const [ id ] = window.wp.data
			.select( 'core/block-editor' )
			.getBlocksByName( 'simple-events/event-info' );
		window.wp.data.dispatch( 'core/block-editor' ).selectBlock( id );
		window.wp.data
			.dispatch( 'core/edit-post' )
			.openGeneralSidebar( 'edit-post/block' );
	} );
	const timezone = page.locator( '.se-timezone-label input' );
	await timezone.click();
	await timezone.pressSequentially( name );
	await page.getByRole( 'option', { name, exact: true } ).click();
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

	test( 'an autosave keeps a changed timezone and its dates together', async ( {
		page,
	} ) => {
		await openNewEvent( page );
		await setTitle( page, 'E2E Autosave Timezone' );
		await clickAddDate( page );
		await saveDraft( page );
		const before = ( await readPost( page ) ).dates[ 0 ];

		await chooseTimezone( page, 'Asia/Tokyo' );
		await autosave( page );

		const after = await readPost( page );
		expect( after.dates[ 0 ].start_date ).not.toBe( before.start_date );
		expect( after.meta.se_event_timezone ).toBe( 'Asia/Tokyo' );
	} );

	test( 'a date added while a save is running is kept for the next save', async ( {
		page,
	} ) => {
		await openNewEvent( page );
		await setTitle( page, 'E2E Change During Save' );
		await clickAddDate( page );

		let release;
		const held = new Promise( ( resolve ) => ( release = resolve ) );
		await page.route( isSync, async ( route ) => {
			await held;
			await route.continue();
		} );
		const sent = page.waitForRequest( ( request ) =>
			isSync( new URL( request.url() ) )
		);
		await page.locator( '.editor-post-save-draft' ).click();
		await sent;
		await clickAddDate( page );
		release();
		await waitForSaveQuiet( page, 1500 );

		const first = await readPost( page );
		expect( first.dates ).toHaveLength( 1 );
		const state = await readEditorState( page );
		expect( state.isDirty ).toBe( true );
		expect( state.eventDates ).toHaveLength( 2 );

		await saveDraft( page );
		const second = await readPost( page );
		expect( second.dates ).toHaveLength( 2 );
		expect( second.dates.map( ( { id } ) => id ) ).toContain(
			first.dates[ 0 ].id
		);
		expect( ( await readEditorState( page ) ).isDirty ).toBe( false );
	} );

	test( 'an autosave still backs up the text when its dates cannot be saved', async ( {
		page,
	} ) => {
		await openNewEvent( page );
		await setTitle( page, 'E2E Before' );
		await saveDraft( page );

		await page.route( isSync, failSync );
		await setTitle( page, 'E2E After' );
		await clickAddDate( page );
		await autosave( page );

		const backedUp = await readPost( page );
		expect( backedUp.title.raw ).toBe( 'E2E After' );
		expect( backedUp.dates ).toHaveLength( 0 );
		expect( ( await readEditorState( page ) ).isDirty ).toBe( true );

		await page.unroute( isSync );
		await saveDraft( page );
		expect( ( await readPost( page ) ).dates ).toHaveLength( 1 );
	} );

	test( 'undo after a save cannot bring old dates back into the content', async ( {
		page,
	} ) => {
		await openNewEvent( page );
		await setTitle( page, 'E2E Undo' );
		await clickAddDate( page );
		await saveDraft( page );

		// Reload, so the undo step below starts from a block holding one date.
		const { postId } = await readEditorState( page );
		await page.goto( `/wp-admin/post.php?post=${ postId }&action=edit` );
		await page.waitForFunction(
			() =>
				window.wp?.data
					?.select( 'core/block-editor' )
					.getBlocksByName( 'simple-events/event-info' ).length
		);
		await page.evaluate( () => {
			const [ id ] = window.wp.data
				.select( 'core/block-editor' )
				.getBlocksByName( 'simple-events/event-info' );
			window.wp.data
				.dispatch( 'core/block-editor' )
				.updateBlockAttributes( id, { editMode: true } );
		} );

		// An ordinary undo step taken before the next date change.
		await page.evaluate( () =>
			window.wp.data.dispatch( 'core/block-editor' ).insertBlock(
				window.wp.blocks.createBlock( 'core/paragraph', {
					content: 'Undo me',
				} )
			)
		);
		await clickAddDate( page );
		await saveDraft( page );
		await page.evaluate( () =>
			window.wp.data.dispatch( 'core/editor' ).undo()
		);
		await setTitle( page, 'E2E Undo – saved again' );
		await saveDraft( page );

		const { content, dates } = await readPost( page );
		expect( content.raw ).not.toContain( 'Undo me' );
		expect( dates ).toHaveLength( 2 );
		expect( datesInContent( content.raw ) ).toEqual(
			dates.map( ( { id } ) => id ).sort()
		);
	} );

	test( 'undo after a save cannot bring back a timezone the dates no longer use', async ( {
		page,
	} ) => {
		await openNewEvent( page );
		await setTitle( page, 'E2E Undo Timezone' );
		await clickAddDate( page );
		await saveDraft( page );
		await chooseTimezone( page, 'Asia/Tokyo' );
		await saveDraft( page );
		const before = await readPost( page );
		expect( before.meta.se_event_timezone ).toBe( 'Asia/Tokyo' );

		await page.evaluate( () =>
			window.wp.data.dispatch( 'core/editor' ).undo()
		);
		// Guard against a false green: the undo must have touched the timezone.
		expect(
			await page.evaluate(
				() =>
					window.wp.data
						.select( 'core/editor' )
						.getEditedPostAttribute( 'meta' ).se_event_timezone
			)
		).not.toBe( 'Asia/Tokyo' );
		await setTitle( page, 'E2E Undo Timezone – saved again' );
		await saveDraft( page );

		const after = await readPost( page );
		expect( after.dates ).toEqual( before.dates );
		expect( after.meta.se_event_timezone ).toBe( 'Asia/Tokyo' );
		expect( ( await readEditorState( page ) ).isDirty ).toBe( false );
	} );

	test( 'saving from the Code editor saves the dates and the typed text', async ( {
		page,
	} ) => {
		await openNewEvent( page );
		await setTitle( page, 'E2E Code Editor' );
		await clickAddDate( page );
		await page.evaluate( () =>
			window.wp.data.dispatch( 'core/editor' ).switchEditorMode( 'text' )
		);
		const text = page.locator( '.editor-post-text-editor' );
		await text.fill(
			( await text.inputValue() ) +
				'\n\n<!-- wp:paragraph -->\n<p>Typed by hand</p>\n<!-- /wp:paragraph -->'
		);
		await saveDraft( page );

		const { content, dates } = await readPost( page );
		expect( dates ).toHaveLength( 1 );
		expect( content.raw ).toContain( 'Typed by hand' );
		expect( datesInContent( content.raw ) ).toEqual( [ dates[ 0 ].id ] );
		expect( ( await readEditorState( page ) ).isDirty ).toBe( false );
	} );

	test( 'an autosave does not close an open date picker', async ( {
		page,
	} ) => {
		await openNewEvent( page );
		await setTitle( page, 'E2E Open Picker' );
		await clickAddDate( page );
		await canvas( page )
			.locator( '.se-datetime-popover__button' )
			.first()
			.click();
		const picker = page.locator( '.se-datetime-popover__set-datetime' );
		await expect( picker ).toBeVisible();

		await autosave( page );

		expect( ( await readPost( page ) ).dates ).toHaveLength( 1 );
		await expect( picker ).toBeVisible();
	} );
} );
