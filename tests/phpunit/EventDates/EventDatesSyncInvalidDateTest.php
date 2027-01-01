<?php
/**
 * The sync route only stores dates it can later show.
 *
 * @package Simple_Events
 */
class EventDatesSyncInvalidDateTest extends WP_UnitTestCase {

	/**
	 * Start a REST server and sign in as an author.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'author' ) ) );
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
	 * Sync dates to an event.
	 *
	 * @param integer $event_id The event.
	 * @param array   $dates    The dates to send.
	 *
	 * @return WP_REST_Response
	 */
	private function sync( int $event_id, array $dates ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/simple-events/event-dates/' . $event_id . '/sync' );
		$request->set_param( 'nonce', wp_create_nonce( 'se_event_nonce' ) );
		$request->set_param( 'dates', $dates );

		return rest_do_request( $request );
	}

	/**
	 * A date as the editor sends it.
	 *
	 * @param array $overrides Values to change.
	 *
	 * @return array
	 */
	private function date( array $overrides = array() ): array {
		return array_merge(
			array(
				'start_date'         => '1781524800',
				'end_date'           => '1781528400',
				'all_day'            => false,
				'hide_from_calendar' => false,
				'hide_from_feed'     => false,
			),
			$overrides
		);
	}

	/**
	 * Dates that cannot be shown.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public function invalid_dates(): array {
		return array(
			'start is text'  => array( array( 'start_date' => 'next week' ) ),
			'start is empty' => array( array( 'start_date' => '' ) ),
			'start is a list' => array( array( 'start_date' => array( '1781524800' ) ) ),
			'end is text'    => array( array( 'end_date' => 'next month' ) ),
			'end is a list'  => array( array( 'end_date' => array( '1781528400' ) ) ),
			'end is an empty list' => array( array( 'end_date' => array() ) ),
			'start is true'  => array( array( 'start_date' => true ) ),
			'not a date'     => array( 'text' ),
		);
	}

	/**
	 * One bad date refuses the whole request, and leaves the saved dates as they were.
	 *
	 * @dataProvider invalid_dates
	 *
	 * @param mixed $invalid Values to change in a valid date, or what to send in its place.
	 *
	 * @return void
	 */
	public function test_invalid_date_is_refused_before_anything_is_saved( $invalid ) {
		$event_id = $this->factory->post->create(
			array(
				'post_type'   => 'se-event',
				'post_author' => get_current_user_id(),
			)
		);
		$this->assertSame( 200, $this->sync( $event_id, array( $this->date() ) )->get_status() );
		$saved = se_event_get_event_dates( $event_id );

		$response = $this->sync(
			$event_id,
			array(
				$this->date( array( 'start_date' => '1781500000' ) ),
				is_array( $invalid ) ? $this->date( array( 'id' => $saved[0]['id'] ) + $invalid ) : $invalid,
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'invalid_date', $response->get_data()['code'] );
		$this->assertSame( $saved, se_event_get_event_dates( $event_id ) );
	}

	/**
	 * Older events can have a date without an end, which must still save.
	 *
	 * @return void
	 */
	public function test_date_without_an_end_still_saves() {
		$event_id = $this->factory->post->create(
			array(
				'post_type'   => 'se-event',
				'post_author' => get_current_user_id(),
			)
		);

		$this->assertSame( 200, $this->sync( $event_id, array( $this->date( array( 'end_date' => '' ) ) ) )->get_status() );
	}
}
