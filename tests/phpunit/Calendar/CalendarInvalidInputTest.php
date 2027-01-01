<?php
/**
 * Bad stored values and bad requests must not break the calendar or the archive.
 *
 * @package Simple_Events
 */
class CalendarInvalidInputTest extends WP_UnitTestCase {

	/**
	 * Start a REST server with the plugin's routes.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
	}

	/**
	 * Reset the REST server.
	 *
	 * @return void
	 */
	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;

		parent::tear_down();
	}

	/**
	 * Create a published event on 15 June 2026.
	 *
	 * @param string $title The event title.
	 *
	 * @return array{event_id: int, date_id: int, start: int}
	 */
	private function make_event( string $title ): array {
		$event_id = $this->factory->post->create(
			array(
				'post_type'   => 'se-event',
				'post_status' => 'publish',
				'post_title'  => $title,
			)
		);
		$start    = ( new DateTime( '2026-06-15 12:00:00', wp_timezone() ) )->getTimestamp();
		$date     = se_event_create_event_date(
			$event_id,
			array(
				'start_date' => $start,
				'end_date'   => $start + HOUR_IN_SECONDS,
			)
		);

		return array(
			'event_id' => $event_id,
			'date_id'  => $date->ID,
			'start'    => $start,
		);
	}

	/**
	 * Post a raw body to the calendar route.
	 *
	 * @param string $body The request body.
	 *
	 * @return WP_REST_Response
	 */
	private function post_calendar( string $body ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/simple-events/calendar' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( $body );

		return rest_do_request( $request );
	}

	/**
	 * An unknown timezone falls back to the site's, as an empty one does.
	 *
	 * @return void
	 */
	public function test_unknown_timezone_uses_the_sites() {
		$event    = $this->make_event( 'Summer fair' );
		$expected = se_event_get_formatted_dates( $event['event_id'] );
		update_post_meta( $event['event_id'], 'se_event_timezone', 'Not/AZone' );

		$this->assertSame( $expected, se_event_get_formatted_dates( $event['event_id'] ) );

		$posts = SE_Event_Query_Utils::modify_event_posts(
			array( get_post( $event['date_id'] ) ),
			new WP_Query( array( 'post_type' => 'se-event-date' ) )
		);
		$this->assertCount( 1, $posts );
	}

	/**
	 * A start date that is not a timestamp leaves that date out and keeps the rest.
	 *
	 * @return void
	 */
	public function test_calendar_skips_a_start_date_that_is_not_a_timestamp() {
		$bad = $this->make_event( 'Broken event' );
		$this->make_event( 'Summer fair' );
		update_post_meta( $bad['date_id'], 'se_event_date_start', 'next week' );
		update_post_meta( $bad['date_id'], 'se_event_date_end', 'next month' );

		$response = $this->post_calendar( '{"date":"2026-06-01"}' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertStringContainsString( 'Summer fair', $response->get_data()['html'] );
		$this->assertStringNotContainsString( 'Broken event', $response->get_data()['html'] );
	}

	/**
	 * A missing end date shows the event on its start day.
	 *
	 * @return void
	 */
	public function test_calendar_shows_an_event_whose_end_date_is_not_a_timestamp() {
		$event = $this->make_event( 'Open ended' );
		update_post_meta( $event['date_id'], 'se_event_date_end', 'late' );

		$days = array();
		foreach ( SE_Calendar::get_instance()->get_month_days( '2026-06-01' )['days'] as $day ) {
			if ( ! empty( $day['events'] ) ) {
				$days[] = $day['date_formatted'];
			}
		}

		$this->assertSame( array( '2026-06-15' ), $days );
	}

	/**
	 * Requests the calendar script never sends.
	 *
	 * @return array<string, array{0: string, 1: int}>
	 */
	public function malformed_requests(): array {
		return array(
			'date is a list'              => array( '{"date":["2026-06-01"]}', 400 ),
			'date is an object'           => array( '{"date":{"a":"b"}}', 400 ),
			'attributes is text'          => array( '{"date":"2026-06-01","attributes":"text"}', 400 ),
			'attributes is a number'      => array( '{"date":"2026-06-01","attributes":5}', 400 ),
			'an attribute has a bad type' => array( '{"date":"2026-06-01","attributes":{"modalBgColor":["#fff"],"arrowPosition":{"a":1},"showDot":"maybe"}}', 200 ),
			'body is empty'               => array( '', 200 ),
			'date is not a date'          => array( '{"date":"soon-ish"}', 200 ),
		);
	}

	/**
	 * They get an answer, not a server error.
	 *
	 * @dataProvider malformed_requests
	 *
	 * @param string  $body   The request body.
	 * @param integer $status The expected status.
	 *
	 * @return void
	 */
	public function test_malformed_request_is_handled( string $body, int $status ) {
		$this->assertSame( $status, $this->post_calendar( $body )->get_status() );
	}

	/**
	 * The calendar's settings survive the trip through its HTML attribute.
	 *
	 * @return void
	 */
	public function test_settings_attribute_keeps_entities_and_quotes() {
		$class = 'say &quot;hi&quot; a&amp;b "c" <d>';
		$html  = do_blocks( '<!-- wp:simple-events/calendar ' . serialize_block_attributes( array( 'className' => $class ) ) . ' /-->' );

		$document = new DOMDocument();
		$document->loadHTML( $html, LIBXML_NOERROR );
		$settings = ( new DOMXPath( $document ) )->evaluate( 'string(//@data-attributes)' );

		$this->assertSame( $class, json_decode( $settings, true )['className'] );
	}
}
