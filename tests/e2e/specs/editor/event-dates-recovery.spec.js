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
 * Undo, Revert Changes and dates that an earlier version did not save.
 */

/**
 * Create a draft event with one saved date and open it again.
 *
 * @param {import('@playwright/test').Page} page
 * @param {string}                          title
 * @return {Promise<number>} The event's ID.
 */
async function openSavedEvent( page, title ) {
	await openNewEvent( page );
	await setTitle( page, title );
	await clickAddDate( page );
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

test( 'Revert Changes keeps "Same as site"', async ( { page } ) => {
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
		await clickAddDate( page );
		await canvas( page ).locator( '.se-revert-changes-button' ).click();
		await save( page );

		const meta = await page.evaluate(
			async ( id ) =>
				(
					await window.wp.apiFetch( {
						path: `/wp/v2/se-event/${ id }?context=edit`,
					} )
				 ).meta,
			postId
		);
		expect( meta.se_event_timezone ).toBe( '' );
	} finally {
		await setSiteTimezone( '' );
	}
} );

test( 'dates that only the event page has can be saved', async ( { page } ) => {
	const postId = await openSavedEvent( page, 'E2E Event Page Dates' );
	const notice = canvas( page ).getByText(
		'The event page shows different dates'
	);
	await expect( notice ).toHaveCount( 0 );

	// As an earlier version left it: the dates are gone, and the content still has them.
	await page.evaluate(
		( id ) =>
			window.wp.apiFetch( {
				path: `/simple-events/event-dates/${ id }/sync`,
				method: 'POST',
				data: { dates: [] },
			} ),
		postId
	);
	await page.reload();
	await expect( notice ).toBeVisible();

	await canvas( page )
		.getByRole( 'button', { name: "Use the event page's dates" } )
		.click();
	await expect( notice ).toHaveCount( 0 );
	expect( ( await fetchChildDates( page, postId ) ).dates ).toHaveLength( 0 );

	await save( page );
	expect( ( await fetchChildDates( page, postId ) ).dates ).toHaveLength( 1 );
} );
