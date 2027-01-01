<?php
/**
 * An autosave cannot change the dates of an event that someone else has taken over.
 *
 * @package Simple_Events
 */
class EventDatesSyncLockTest extends WP_UnitTestCase {

	/**
	 * Sync an empty list of dates to an event with one date.
	 *
	 * @param integer $event_id    The event.
	 * @param boolean $is_autosave Whether the request is part of an autosave.
	 *
	 * @return integer The HTTP status.
	 */
	private function sync( int $event_id, bool $is_autosave ): int {
		$request = new WP_REST_Request( 'POST', '/simple-events/event-dates/' . $event_id . '/sync' );
		$request->set_body_params(
			array(
				'event_id'    => $event_id,
				'dates'       => array(),
				'is_autosave' => $is_autosave,
			)
		);

		return ( new SE_Event_Dates() )->sync_event_dates( $request )->get_status();
	}

	/**
	 * Only an autosave by the user who lost the lock is refused.
	 *
	 * @return void
	 */
	public function test_autosave_leaves_the_dates_of_a_locked_event_alone() {
		$author = $this->factory->user->create( array( 'role' => 'administrator' ) );
		$other  = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $author );

		$event_id = $this->factory->post->create(
			array(
				'post_type'    => 'se-event',
				'post_status'  => 'draft',
				'post_content' => '<!-- wp:simple-events/event-info /-->',
			)
		);
		se_event_create_event_date(
			$event_id,
			array(
				'start_date' => 1900000000,
				'end_date'   => 1900003600,
			)
		);

		update_post_meta( $event_id, '_edit_lock', time() . ':' . $other );
		$this->assertSame( 409, $this->sync( $event_id, true ) );
		$this->assertCount( 1, se_event_get_event_dates( $event_id ) );

		update_post_meta( $event_id, '_edit_lock', time() . ':' . $author );
		$this->assertSame( 200, $this->sync( $event_id, true ) );
		$this->assertCount( 0, se_event_get_event_dates( $event_id ) );
	}
}
