const { test, expect } = require( '@playwright/test' );
const {
	openNewEvent,
	setTitle,
	canvas,
	chooseTimezone,
	clickAddDate,
	waitForSaveQuiet,
	readEditorState,
	fetchChildDates,
} = require( '../../fixtures' );

/**
 * Undo, Revert Changes and dates that an earlier version did not save.
 */

/**
 * Create a draft event with saved dates and open it again.
 *
 * @param {import('@playwright/test').Page} page
 * @param {string}                          title
 * @param {number}                          count How many dates.
 * @return {Promise<number>} The event's ID.
 */
async function openSavedEvent( page, title, count = 1 ) {
	await openNewEvent( page );
	await setTitle( page, title );
	for ( let i = 0; i < count; i++ ) {
		await clickAddDate( page );
	}
	await page.locator( '.editor-post-save-draft' ).click();
	await waitForSaveQuiet( page, 1500 );

	const { postId } = await readEditorState( page );
	await page.goto( `/wp-admin/post.php?post=${ postId }&action=edit` );
	await expect(
		canvas( page ).locator( '[data-type="simple-events/event-info"]' )
	).toContainText( /20\d\d/ );
	return postId;
}

/**
 * Show the date fields of a saved event, which opens with a preview.
 *
 * @param {import('@playwright/test').Page} page
 */
async function editDates( page ) {
	await canvas( page )
		.locator( '[data-type="simple-events/event-info"]' )
		.click( { position: { x: 5, y: 5 } } );
	await page
		.getByRole( 'button', { name: 'Edit', exact: true } )
		.first()
		.click();
	await expect(
		canvas( page ).locator( '.se-add-date-button' )
	).toBeVisible();
}

/**
 * Save in the way a user would.
 *
 * @param {import('@playwright/test').Page} page
 */
async function save( page ) {
	await page.keyboard.press( 'ControlOrMeta+s' );
	await waitForSaveQuiet( page, 1500 );
}

test( 'undo does not stop a changed date from being saved', async ( {
	page,
} ) => {
	const postId = await openSavedEvent( page, 'E2E Undo Before Save' );
	await editDates( page );
	await setTitle( page, 'E2E Undo Before Save, Changed' );
	await clickAddDate( page );
	await page.evaluate( async () => {
		const { select, dispatch } = window.wp.data;
		while ( select( 'core/editor' ).hasEditorUndo() ) {
			await dispatch( 'core/editor' ).undo();
		}
	} );

	await expect
		.poll( () =>
			page.evaluate( () =>
				window.wp.data.select( 'core/editor' ).isEditedPostDirty()
			)
		)
		.toBe( true );
	await save( page );
	expect( ( await fetchChildDates( page, postId ) ).dates ).toHaveLength( 2 );
} );

test( 'Revert Changes keeps the saved timezone', async ( { page } ) => {
	const setSiteTimezone = ( timezone ) =>
		page.evaluate(
			( value ) =>
				window.wp.apiFetch( {
					path: '/wp/v2/settings',
					method: 'POST',
					data: { timezone: value },
				} ),
			timezone
		);

	await openNewEvent( page );
	await setSiteTimezone( 'Europe/London' );
	try {
		const postId = await openSavedEvent( page, 'E2E Revert Same As Site' );
		await editDates( page );
		const addAndRevert = async () => {
			await clickAddDate( page );
			await canvas( page ).locator( '.se-revert-changes-button' ).click();
			await save( page );

			const { meta } = await page.evaluate(
				( id ) =>
					window.wp.apiFetch( {
						path: `/wp/v2/se-event/${ id }?context=edit`,
					} ),
				postId
			);
			return meta.se_event_timezone;
		};
		expect( await addAndRevert() ).toBe( '' );

		// The site's own timezone, chosen by name.
		await chooseTimezone( page, 'Europe/London' );
		await save( page );
		expect( await addAndRevert() ).toBe( 'Europe/London' );
	} finally {
		await setSiteTimezone( '' );
	}
} );

test( 'undo in the Code editor does not stop a changed date from being saved', async ( {
	page,
} ) => {
	const postId = await openSavedEvent( page, 'E2E Undo In Code Editor' );
	await editDates( page );
	await setTitle( page, 'E2E Undo In Code Editor, Changed' );
	await clickAddDate( page );
	const switchTo = ( mode ) =>
		page.evaluate(
			( value ) =>
				window.wp.data.dispatch( 'core/editor' ).switchEditorMode( value ),
			mode
		);

	await switchTo( 'text' );
	await page.evaluate( async () => {
		const { select, dispatch } = window.wp.data;
		while ( select( 'core/editor' ).hasEditorUndo() ) {
			await dispatch( 'core/editor' ).undo();
		}
	} );
	await switchTo( 'visual' );

	await expect.poll( () => pageDates( page ) ).toBe( 2 );
	await save( page );
	expect( ( await fetchChildDates( page, postId ) ).dates ).toHaveLength( 2 );
} );

/**
 * How many dates the event page would show: the block's own copy.
 *
 * @param {import('@playwright/test').Page} page
 */
function pageDates( page ) {
	return page.evaluate( () => {
		const { getBlocksByName, getBlockAttributes } =
			window.wp.data.select( 'core/block-editor' );
		const [ id ] = getBlocksByName( 'simple-events/event-info' );
		return getBlockAttributes( id )?.eventDates?.length;
	} );
}

test.describe( 'The event page has other dates than the calendar', () => {
	const notice = ( page ) =>
		canvas( page ).getByText( 'The event page shows different dates' );
	const button = ( page, name ) =>
		canvas( page ).getByRole( 'button', { name, exact: true } );

	/**
	 * Open an event as an earlier version left it: the content has two dates,
	 * and fewer are saved.
	 *
	 * @param {import('@playwright/test').Page} page
	 * @param {string}                          title
	 * @param {number}                          saved How many dates are saved.
	 */
	async function openMismatch( page, title, saved ) {
		const postId = await openSavedEvent( page, title, 2 );
		await expect( notice( page ) ).toHaveCount( 0 );

		const { dates } = await fetchChildDates( page, postId );
		await page.evaluate(
			( [ id, kept ] ) =>
				window.wp.apiFetch( {
					path: `/simple-events/event-dates/${ id }/sync`,
					method: 'POST',
					data: { dates: kept },
				} ),
			[ postId, dates.slice( 0, saved ) ]
		);
		await page.reload();
		await expect( notice( page ) ).toBeVisible();
		return postId;
	}

	test( 'dates that only the event page has can be saved', async ( {
		page,
	} ) => {
		const postId = await openMismatch( page, 'E2E Event Page Dates', 0 );
		await expect( button( page, "Use the calendar's dates" ) ).toHaveCount( 0 );

		await button( page, "Use the event page's dates" ).click();
		await expect( notice( page ) ).toHaveCount( 0 );
		expect( ( await fetchChildDates( page, postId ) ).dates ).toHaveLength( 0 );

		await save( page );
		expect( ( await fetchChildDates( page, postId ) ).dates ).toHaveLength( 2 );
	} );

	test( 'Done and Revert Changes keep the choice open', async ( { page } ) => {
		await openMismatch( page, 'E2E Event Page Dates Kept', 0 );

		// Changing a date or the timezone would overwrite the event page's dates.
		const disabled = ( scope, selector ) =>
			scope.locator( `[inert] ${ selector }` );
		await canvas( page )
			.locator( '[data-type="simple-events/event-info"]' )
			.click( { position: { x: 5, y: 5 } } );
		await expect(
			disabled( canvas( page ), '.se-add-date-button' )
		).toHaveCount( 1 );
		await expect( disabled( page, '.se-timezone-label' ) ).not.toHaveCount( 0 );

		await canvas( page ).getByRole( 'button', { name: 'Done' } ).click();
		await expect( notice( page ) ).toBeVisible();
		expect( await pageDates( page ) ).toBe( 2 );

		await button( page, "Use the event page's dates" ).click();
		await expect( notice( page ) ).toHaveCount( 0 );
		await expect( disabled( page, '.se-timezone-label' ) ).toHaveCount( 0 );
		await canvas( page ).locator( '.se-revert-changes-button' ).click();
		await expect( notice( page ) ).toBeVisible();
		expect( await pageDates( page ) ).toBe( 2 );
	} );

	test( 'saving something else leaves both, and the calendar can be chosen', async ( {
		page,
	} ) => {
		const postId = await openMismatch( page, 'E2E Calendar Dates', 1 );
		// The preview shows what the event page shows.
		const block = canvas( page ).locator(
			'[data-type="simple-events/event-info"]'
		);
		await expect( block ).toContainText( /20\d\d[^]*20\d\d/ );

		await setTitle( page, 'E2E Calendar Dates, Changed' );
		await save( page );
		await page.reload();
		await expect( notice( page ) ).toBeVisible();
		expect( await pageDates( page ) ).toBe( 2 );
		expect( ( await fetchChildDates( page, postId ) ).dates ).toHaveLength( 1 );

		await button( page, "Use the calendar's dates" ).click();
		await expect( notice( page ) ).toHaveCount( 0 );
		await expect( block ).not.toContainText( /20\d\d[^]*20\d\d/ );
		await save( page );
		await page.reload();
		await expect.poll( () => pageDates( page ) ).toBe( 1 );
		await expect( notice( page ) ).toHaveCount( 0 );
		expect( ( await fetchChildDates( page, postId ) ).dates ).toHaveLength( 1 );
	} );
} );
