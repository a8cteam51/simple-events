<?php
/**
 * All-day dates belong to the days they cover in the event's own timezone.
 *
 * @package Simple_Events
 */
class AllDayEventTest extends WP_UnitTestCase {

	/**
	 * Create a published event with one all-day date.
	 *
	 * @param string $first    First day, as Y-m-d.
	 * @param string $last     Last day, as Y-m-d.
	 * @param string $timezone The event's timezone. Empty means the site's.
	 * @param string $title    The event's title.
	 *
	 * @return integer The event ID.
	 */
	private function make_event( string $first, string $last, string $timezone = '', string $title = 'All day' ): int {
		$event_id = $this->factory->post->create(
			array(
				'post_type'    => 'se-event',
				'post_status'  => 'publish',
				'post_title'   => $title,
				'post_excerpt' => "Bring the kids' coats & boots",
				'meta_input'   => array( 'se_event_timezone' => $timezone ),
			)
		);
		$tz       = '' === $timezone ? wp_timezone() : new DateTimeZone( $timezone );
		se_event_create_event_date(
			$event_id,
			array(
				'start_date' => ( new DateTime( $first . ' 00:00:00', $tz ) )->getTimestamp(),
				'end_date'   => ( new DateTime( $last . ' 23:59:59', $tz ) )->getTimestamp(),
				'all_day'    => true,
			)
		);

		return $event_id;
	}

	/**
	 * Timezones for the site and the event.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function timezones(): array {
		return array(
			'site in UTC'                      => array( 'UTC', '' ),
			'site ahead of UTC'                => array( 'Australia/Sydney', '' ),
			'site behind UTC'                  => array( 'America/New_York', '' ),
			'event ahead of its site'          => array( 'Europe/London', 'Asia/Tokyo' ),
			'event behind its site'            => array( 'Europe/London', 'America/Los_Angeles' ),
		);
	}

	/**
	 * The calendar export for an event.
	 *
	 * @param integer $event_id The event.
	 *
	 * @return string
	 */
	private function export( int $event_id ): string {
		$exported = null;
		// The export ends the request, so stop it before it prints anything.
		add_filter(
			'se_calendar_export_calendar',
			function ( $calendar ) use ( &$exported ) {
				$exported = (string) ( new \Eluceo\iCal\Presentation\Factory\CalendarFactory() )->createCalendar( $calendar );
				throw new RuntimeException( 'Stopped before output.' );
			}
		);

		$_REQUEST['id'] = $event_id;
		try {
			SE_Calendar_Export::icalendar();
		} catch ( RuntimeException $e ) {
			unset( $_REQUEST['id'] );
		}
		remove_all_filters( 'se_calendar_export_calendar' );

		return str_replace( "\r\n", "\n", $exported );
	}

	/**
	 * The export gives the same days. DTEND is the day after the last one.
	 *
	 * @dataProvider timezones
	 *
	 * @param string $site  The site's timezone.
	 * @param string $event The event's timezone.
	 *
	 * @return void
	 */
	public function test_export_keeps_the_days( string $site, string $event ) {
		update_option( 'timezone_string', $site );

		$one_day = $this->export( $this->make_event( '2026-03-10', '2026-03-10', $event ) );
		$this->assertStringContainsString( "DTSTART;VALUE=DATE:20260310\n", $one_day );
		$this->assertStringNotContainsString( 'DTEND', $one_day );

		$three_days = $this->export( $this->make_event( '2026-03-10', '2026-03-12', $event ) );
		$this->assertStringContainsString( "DTSTART;VALUE=DATE:20260310\n", $three_days );
		$this->assertStringContainsString( "DTEND;VALUE=DATE:20260313\n", $three_days );
	}

	/**
	 * Titles and excerpts are exported as plain text.
	 *
	 * @return void
	 */
	public function test_export_has_no_html_codes() {
		$event_id = $this->make_event( '2026-03-10', '2026-03-10', '', "Tom's <em>big</em> day & night" );
		update_post_meta( $event_id, 'se_event_location', 'Main <em>Hall</em> &amp; garden<br />London' );
		$export = $this->export( $event_id );

		$this->assertStringContainsString( 'SUMMARY:Tom’s big day & night', $export );
		$this->assertStringContainsString( 'LOCATION:Main Hall & garden\nLondon', $export );
		$this->assertStringContainsString( "DESCRIPTION:Bring the kids' coats & boots", $export );
	}

	/**
	 * The calendar shows the same days.
	 *
	 * @dataProvider timezones
	 *
	 * @param string $site  The site's timezone.
	 * @param string $event The event's timezone.
	 *
	 * @return void
	 */
	public function test_calendar_keeps_the_days( string $site, string $event ) {
		update_option( 'timezone_string', $site );
		$this->make_event( '2026-03-10', '2026-03-12', $event );

		$days = array();
		foreach ( SE_Calendar::get_instance()->get_month_days( '2026-03-01' )['days'] as $day ) {
			foreach ( $day['events'] as $shown ) {
				$days[ $day['date_formatted'] ] = $shown->event_start_date->format( 'H:i' ) . '-' . $shown->event_end_date->format( 'H:i' );
			}
		}

		$this->assertSame(
			array(
				'2026-03-10' => '00:00-23:59',
				'2026-03-11' => '00:00-23:59',
				'2026-03-12' => '00:00-23:59',
			),
			$days
		);
	}

	/**
	 * An all-day event expires after its last day.
	 *
	 * @return void
	 */
	public function test_event_expires_after_its_last_day() {
		$day = function ( string $offset ): string {
			return ( new DateTime( $offset, wp_timezone() ) )->format( 'Y-m-d' );
		};

		$this->assertFalse( se_event_is_expired( $this->make_event( $day( '-2 days' ), $day( '+2 days' ) ) ), 'Still running' );
		$this->assertFalse( se_event_is_expired( $this->make_event( $day( 'today' ), $day( 'today' ) ) ), 'Today' );
		$this->assertTrue( se_event_is_expired( $this->make_event( $day( '-3 days' ), $day( '-1 day' ) ) ), 'Finished yesterday' );
	}

	/**
	 * Earlier versions saved the site's day for an event in another timezone. It is still one day.
	 *
	 * @dataProvider timezones
	 *
	 * @param string $site  The site's timezone.
	 * @param string $event The event's timezone.
	 *
	 * @return void
	 */
	public function test_days_saved_by_earlier_versions_are_kept( string $site, string $event ) {
		update_option( 'timezone_string', $site );
		$event_id = $this->make_event( '2026-03-10', '2026-03-10' );
		update_post_meta( $event_id, 'se_event_timezone', $event );

		$days = array();
		foreach ( SE_Calendar::get_instance()->get_month_days( '2026-03-01' )['days'] as $day ) {
			if ( ! empty( $day['events'] ) ) {
				$days[] = $day['date_formatted'];
			}
		}
		$this->assertSame( array( '2026-03-10' ), $days );

		$export = $this->export( $event_id );
		$this->assertStringContainsString( 'DTSTART;VALUE=DATE:20260310', $export );
		$this->assertStringNotContainsString( '20260309', $export );
		$this->assertStringNotContainsString( '20260312', $export );
	}

	/**
	 * The arrows lead to the month that shows the event, and never to the month on screen.
	 *
	 * @return void
	 */
	public function test_arrows_lead_to_the_month_of_the_event() {
		update_option( 'timezone_string', 'America/New_York' );
		$this->make_event( '2026-02-10', '2026-02-10' );
		$this->make_event( '2026-03-01', '2026-03-01', 'Europe/London' );
		$calendar = SE_Calendar::get_instance();
		$month    = function ( string $date ) use ( $calendar ) {
			return $calendar->create_date_time( $date );
		};

		$this->assertSame( '2026-03', $calendar->get_previous_month_with_events( $month( '2026-04-01' ) )->format( 'Y-m' ) );
		$this->assertSame( '2026-02', $calendar->get_previous_month_with_events( $month( '2026-03-01' ) )->format( 'Y-m' ) );

		wp_delete_post( get_posts( array( 'post_type' => 'se-event', 'order' => 'ASC', 'orderby' => 'ID' ) )[0]->ID, true );
		$this->assertSame( '2026-03', $calendar->get_next_month_with_events( $month( '2026-01-01' ) )->format( 'Y-m' ) );

		// The last day of February in Pago Pago starts in March in Auckland.
		update_option( 'timezone_string', 'Pacific/Auckland' );
		$this->make_event( '2027-02-28', '2027-02-28', 'Pacific/Pago_Pago' );
		$this->make_event( '2027-04-10', '2027-04-10' );
		$this->assertSame( '2027-04', $calendar->get_next_month_with_events( $month( '2027-02-01' ) )->format( 'Y-m' ) );

		// The last event runs on into May, and no further.
		$this->make_event( '2027-04-29', '2027-05-01' );
		$this->assertSame( '2027-05', $calendar->get_next_month_with_events( $month( '2027-04-01' ) )->format( 'Y-m' ) );
		$this->assertNull( $calendar->get_next_month_with_events( $month( '2027-05-01' ) ) );
	}

	/**
	 * The arrows stop at each month that an event runs into.
	 *
	 * @return void
	 */
	public function test_arrows_do_not_skip_a_month_that_an_event_runs_into() {
		$this->make_event( '2027-06-29', '2027-08-02' );
		$this->make_event( '2027-07-10', '2027-07-10' );
		$this->make_event( '2027-11-10', '2027-11-10' );

		$calendar = SE_Calendar::get_instance();
		$months   = array( '2027-06', '2027-07', '2027-08', '2027-11' );
		foreach ( $months as $index => $month ) {
			$date_time = new DateTime( $month . '-01', wp_timezone() );
			$previous  = $calendar->get_previous_month_with_events( $date_time );
			$next      = $calendar->get_next_month_with_events( $date_time );

			$this->assertSame( $months[ $index - 1 ] ?? null, $previous ? $previous->format( 'Y-m' ) : null );
			$this->assertSame( $months[ $index + 1 ] ?? null, $next ? $next->format( 'Y-m' ) : null );
		}
	}

	/**
	 * The arrows lead to a month that shows the event, whatever its end and timezone.
	 *
	 * @return void
	 */
	public function test_arrows_follow_the_days_that_the_calendar_shows() {
		update_option( 'timezone_string', 'Pacific/Auckland' );
		$calendar = SE_Calendar::get_instance();
		$month    = fn( string $day ) => new DateTime( $day, wp_timezone() );

		// In Auckland, 28 February in Pago Pago starts in March.
		$this->make_event( '2027-02-28', '2027-03-02', 'Pacific/Pago_Pago' );
		$this->assertSame( '2027-03', $calendar->get_next_month_with_events( $month( '2027-02-01' ) )->format( 'Y-m' ) );

		$event_id = $this->make_event( '2027-05-10', '2027-05-10' );
		update_post_meta( se_event_get_event_dates( $event_id )[0]['id'], 'se_event_date_end', '0' );
		$this->assertSame( '2027-05', $calendar->get_previous_month_with_events( $month( '2027-06-01' ) )->format( 'Y-m' ) );
	}

	/**
	 * An event on the first or last cell of the grid shows, however far its timezone is from the site's.
	 *
	 * @return void
	 */
	public function test_event_at_the_edge_of_the_grid_shows() {
		update_option( 'timezone_string', 'Pacific/Auckland' );
		update_option( 'start_of_week', 1 );
		$this->make_event( '2027-02-28', '2027-02-28', 'Pacific/Pago_Pago' );

		$days = array_column( SE_Calendar::get_instance()->get_month_days( '2027-02-01' )['days'], 'events', 'date_formatted' );
		$this->assertCount( 1, $days['2027-02-28'] );
	}
}
