<?php
/**
 * Syncing dates can carry the event's timezone, so the two are saved together.
 *
 * Changing the timezone moves every timestamp. Saving one without the other
 * leaves the event showing the wrong local times.
 *
 * @package Simple_Events
 */
class EventDatesSyncTimezoneTest extends WP_UnitTestCase {

	/**
	 * The event under test, starting in Europe/Paris.
	 *
	 * @var integer
	 */
	private $event_id;

	/**
	 * Create the event, logged in as someone who may edit it.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$this->event_id = $this->factory->post->create(
			array(
				'post_type'    => 'se-event',
				'post_content' => '<!-- wp:simple-events/event-info /-->',
			)
		);
		update_post_meta( $this->event_id, 'se_event_timezone', 'Europe/Paris' );
	}

	/**
	 * Sync one new date, with any extra request parameters.
	 *
	 * @param array $params Extra parameters.
	 *
	 * @return WP_REST_Response
	 */
	private function sync( array $params = array() ) {
		$request = new WP_REST_Request( 'POST', '/simple-events/event-dates/' . $this->event_id . '/sync' );
		$request->set_body_params(
			array_merge(
				array(
					'event_id' => $this->event_id,
					'nonce'    => wp_create_nonce( 'se_event_nonce' ),
					'dates'    => array(
						array(
							'start_date'         => '1907575200',
							'end_date'           => '1907578800',
							'all_day'            => false,
							'hide_from_calendar' => false,
							'hide_from_feed'     => false,
						),
					),
				),
				$params
			)
		);

		return ( new SE_Event_Dates() )->sync_event_dates( $request );
	}

	/**
	 * A timezone sent with the dates is saved.
	 *
	 * @return void
	 */
	public function test_timezone_is_saved_with_the_dates() {
		$this->assertSame( 200, $this->sync( array( 'timezone' => 'America/New_York' ) )->get_status() );
		$this->assertSame( 'America/New_York', get_post_meta( $this->event_id, 'se_event_timezone', true ) );
	}

	/**
	 * An empty timezone puts the event back on the site's own.
	 *
	 * @return void
	 */
	public function test_empty_timezone_means_same_as_site() {
		$this->assertSame( 200, $this->sync( array( 'timezone' => '' ) )->get_status() );
		$this->assertSame( '', get_post_meta( $this->event_id, 'se_event_timezone', true ) );
	}

	/**
	 * Leaving the timezone out leaves it alone.
	 *
	 * @return void
	 */
	public function test_timezone_is_untouched_when_not_sent() {
		$this->assertSame( 200, $this->sync()->get_status() );
		$this->assertSame( 'Europe/Paris', get_post_meta( $this->event_id, 'se_event_timezone', true ) );
	}

	/**
	 * An unknown timezone is refused before anything is written.
	 *
	 * @return void
	 */
	public function test_unknown_timezone_is_refused() {
		$this->assertSame( 400, $this->sync( array( 'timezone' => 'Not/AZone' ) )->get_status() );
		$this->assertSame( 'Europe/Paris', get_post_meta( $this->event_id, 'se_event_timezone', true ) );
		$this->assertCount( 0, se_event_get_event_dates( $this->event_id ) );
	}
}
