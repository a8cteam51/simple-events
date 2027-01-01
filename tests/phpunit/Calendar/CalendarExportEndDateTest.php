<?php
/**
 * A date with no usable end is exported on its start, where the calendar shows it.
 *
 * @package Simple_Events
 */
class CalendarExportEndDateTest extends WP_UnitTestCase {

	/**
	 * Ends the export cannot use. Null leaves the end out when the date is created.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public function unusable_ends(): array {
		return array(
			'never set'        => array( null ),
			'empty'            => array( '' ),
			'text'             => array( 'late' ),
			'before the start' => array( '1781524000' ),
		);
	}

	/**
	 * The exported event ends when it starts.
	 *
	 * @dataProvider unusable_ends
	 *
	 * @param mixed $end The stored end.
	 *
	 * @return void
	 */
	public function test_unusable_end_exports_as_the_start( $end ) {
		$event_id = $this->factory->post->create(
			array(
				'post_type'   => 'se-event',
				'post_status' => 'publish',
			)
		);
		$date     = se_event_create_event_date( $event_id, array( 'start_date' => 1781524800 ) );
		if ( null !== $end ) {
			update_post_meta( $date->ID, 'se_event_date_end', $end );
		}

		$occurrence = null;
		add_filter(
			'se_calendar_export_event',
			function ( $event ) use ( &$occurrence ) {
				$occurrence = $event->getOccurrence();
				return $event;
			}
		);
		// The export ends the request, so stop it before it prints anything.
		add_filter(
			'se_calendar_export_calendar',
			function () {
				throw new RuntimeException( 'Stopped before output.' );
			}
		);

		$_REQUEST['id'] = $event_id;
		try {
			SE_Calendar_Export::icalendar();
		} catch ( RuntimeException $e ) {
			unset( $_REQUEST['id'] );
		}

		$this->assertNotNull( $occurrence, 'The date was not exported.' );
		$this->assertSame( 1781524800, $occurrence->getBegin()->getDateTime()->getTimestamp() );
		$this->assertSame( 1781524800, $occurrence->getEnd()->getDateTime()->getTimestamp() );
	}
}
