const { test, expect } = require( '@playwright/test' );
const { execSync } = require( 'child_process' );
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
 * The time in Tokyo, which has no daylight saving.
 *
 * @param {string|number} timestamp Unix timestamp.
 */
const tokyoTime = ( timestamp ) =>
	new Date( ( Number( timestamp ) + 9 * 3600 ) * 1000 )
		.toISOString()
		.slice( 0, 19 );

test( 'All day covers the day in the event timezone, not the site timezone', async ( {
	page,
} ) => {
	await openNewEvent( page );
	await setTitle( page, 'E2E All Day Timezone' );
	await chooseTimezone( page, 'Asia/Tokyo' );
	await clickAddDate( page );

	const allDay = canvas( page ).locator( '.se-all-day-checkbox input' );
	const save = async () => {
		await page.locator( '.editor-post-save-draft' ).click();
		await waitForSaveQuiet( page, 1500 );
		const { postId } = await readEditorState( page );
		return ( await fetchChildDates( page, postId ) ).dates[ 0 ];
	};

	const timed = await save();
	const day = tokyoTime( timed.start_date ).slice( 0, 10 );

	await allDay.check();
	const whole = await save();
	expect( whole.all_day ).toBe( true );
	expect( tokyoTime( whole.start_date ) ).toBe( `${ day }T00:00:00` );
	expect( tokyoTime( whole.end_date ) ).toBe( `${ day }T23:59:59` );

	await allDay.uncheck();
	const back = await save();
	expect( tokyoTime( back.start_date ).slice( 0, 16 ) ).toBe(
		`${ day }T09:00`
	);
	expect( tokyoTime( back.end_date ).slice( 0, 16 ) ).toBe(
		`${ day }T10:00`
	);
} );

test.describe( 'on a site with daylight saving', () => {
	const seed = ( timezone ) =>
		execSync(
			`npx wp-env run cli --env-cwd='wp-content/plugins/simple-events' -- wp eval-file tests/e2e/fixtures/seed-all-day.php ${ timezone }`,
			{ encoding: 'utf8' }
		);

	test.afterAll( () => seed( '' ) );

	test( 'All day covers the day after switching back to Same as site', async ( {
		page,
	} ) => {
		const [ , eventId ] = seed( 'America/New_York' ).match( /(\d+)\s*$/m );
		const newYorkTime = ( timestamp ) =>
			new Date( Number( timestamp ) * 1000 ).toLocaleTimeString(
				'en-GB',
				{
					timeZone: 'America/New_York',
				}
			);

		await page.goto( `/wp-admin/post.php?post=${ eventId }&action=edit` );
		const allDay = canvas( page ).locator( '.se-all-day-checkbox input' );
		await page.waitForFunction( () =>
			window.wp?.data
				?.select( 'core/block-editor' )
				?.getBlocks()
				.some( ( b ) => b.name === 'simple-events/event-info' )
		);
		await page.evaluate( () => {
			const { select, dispatch } = window.wp.data;
			dispatch( 'core/preferences' ).set(
				'core/edit-post',
				'welcomeGuide',
				false
			);
			const { clientId } = select( 'core/block-editor' )
				.getBlocks()
				.find( ( b ) => b.name === 'simple-events/event-info' );
			dispatch( 'core/block-editor' ).updateBlockAttributes( clientId, {
				editMode: true,
			} );
			dispatch( 'core/block-editor' ).selectBlock( clientId );
			dispatch( 'core/edit-post' ).openGeneralSidebar(
				'edit-post/block'
			);
		} );
		await expect( allDay ).toBeVisible();

		await chooseTimezone( page, 'Asia/Tokyo' );
		await chooseTimezone( page, 'Same as site' );
		await expect(
			canvas( page )
				.getByText( /12:00 pm/i )
				.first()
		).toBeVisible();
		await allDay.check();
		await page.locator( '.editor-post-publish-button' ).click();
		await waitForSaveQuiet( page, 1500 );

		const { dates } = await fetchChildDates( page, eventId );
		expect( dates[ 0 ].all_day ).toBe( true );
		expect( newYorkTime( dates[ 0 ].start_date ) ).toBe( '00:00:00' );
		expect( newYorkTime( dates[ 0 ].end_date ) ).toBe( '23:59:59' );
	} );
} );
