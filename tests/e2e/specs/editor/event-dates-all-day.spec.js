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
