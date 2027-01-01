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
		$export = $this->export( $this->make_event( '2026-03-10', '2026-03-10', '', "Tom's <em>big</em> day & night" ) );

		$this->assertStringContainsString( 'SUMMARY:Tom’s big day & night', $export );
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
}
