<?php
/**
 * Dates that an earlier version stored, or that a block supplies, print safely.
 *
 * @package Simple_Events
 */
class UnusableDateTest extends WP_UnitTestCase {

	/**
	 * List dates as HTML.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		update_option( 'se_options', array( 'use_html_in_date_output' => 'on' ) );
	}

	/**
	 * Create an event with two dates.
	 *
	 * @return array{0: integer, 1: array} The event and its dates.
	 */
	private function make_event(): array {
		$event_id = $this->factory->post->create(
			array(
				'post_type'   => 'se-event',
				'post_status' => 'publish',
			)
		);
		foreach ( array( 1900000000, 1900090000 ) as $start ) {
			se_event_create_event_date(
				$event_id,
				array(
					'start_date' => $start,
					'end_date'   => $start + 3600,
				)
			);
		}

		return array( $event_id, se_event_get_event_dates( $event_id ) );
	}

	/**
	 * A stored start that is not a timestamp does not stop the page.
	 *
	 * @return void
	 */
	public function test_stored_text_start_does_not_stop_the_page() {
		list( $event_id, $dates ) = $this->make_event();
		update_post_meta( $dates[0]['id'], 'se_event_date_start', 'NaN' );
		update_post_meta( $event_id, 'se_event_date_start', 'NaN' );

		$this->assertStringContainsString( '2030', se_event_get_formatted_dates( $event_id ) );
		$this->assertStringContainsString( '2030', se_event_get_future_dates( $event_id ) );
		$this->assertSame(
			array(
				'output'       => '',
				'current_year' => '2030',
			),
			SE_Blocks::get_year_divider( $event_id, '2030' )
		);
	}

	/**
	 * A date ID from the block cannot add attributes to the list item.
	 *
	 * @return void
	 */
	public function test_date_id_from_the_block_is_escaped() {
		list( $event_id ) = $this->make_event();
		$this->go_to( get_permalink( $event_id ) );
		the_post();

		$date = array(
			'id'         => 'x" onmouseover="alert(1)',
			'start_date' => 1900000000,
			'end_date'   => 1900003600,
			'all_day'    => false,
		);
		$html = do_blocks( '<!-- wp:simple-events/event-info ' . wp_json_encode( array( 'eventDates' => array( $date, array( 'start_date' => 1900090000 ) + $date ) ) ) . ' /-->' );

		$this->assertStringContainsString( 'se-event-date-list-item-x', $html );
		$this->assertStringNotContainsString( '" onmouseover="', $html );
	}
}
