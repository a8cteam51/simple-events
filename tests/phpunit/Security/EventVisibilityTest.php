<?php
/**
 * Visitors only see events that are published.
 *
 * @package Simple_Events
 */
class EventVisibilityTest extends WP_UnitTestCase {

	/**
	 * Start a REST server as a visitor.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );

		wp_set_current_user( 0 );
	}

	/**
	 * Reset the REST server and the filters that an archive query leaves behind.
	 *
	 * @return void
	 */
	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;

		SE_Event_Query_Utils::remove_event_query_filters();
		delete_option( 'se_options' );

		parent::tear_down();
	}

	/**
	 * Create an event with one date in 2030.
	 *
	 * @param array $args Post fields to change.
	 *
	 * @return integer
	 */
	private function make_event( array $args = array() ): int {
		$event_id = $this->factory->post->create(
			$args + array(
				'post_type'   => 'se-event',
				'post_status' => 'publish',
				'post_title'  => 'Launch party',
				'post_content' => '<!-- wp:simple-events/event-info /-->',
				'meta_input'  => array(
					'se_event_location'      => 'Hidden location',
					'se_event_external_link' => 'https://example.org/hidden-link',
				),
			)
		);
		se_event_create_event_date(
			$event_id,
			array(
				'start_date' => 1900000000,
				'end_date'   => 1900003600,
			)
		);

		return $event_id;
	}

	/**
	 * The fields that schedule a post for 2030.
	 *
	 * @return array
	 */
	private function scheduled(): array {
		return array(
			'post_status'   => 'future',
			'post_date'     => '2030-01-01 10:00:00',
			'post_date_gmt' => '2030-01-01 10:00:00',
		);
	}

	/**
	 * How many dates a visitor gets from the REST API.
	 *
	 * @return integer
	 */
	private function public_dates(): int {
		return count( rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/se-event-date' ) )->get_data() );
	}

	/**
	 * A date added to a scheduled event stays hidden until the event is published.
	 *
	 * @return void
	 */
	public function test_dates_of_a_scheduled_event_are_hidden_until_it_is_published() {
		$event_id = $this->make_event( $this->scheduled() );
		$this->assertSame( 0, $this->public_dates() );
		$this->assertCount( 1, se_event_get_event_dates( $event_id ) );

		wp_publish_post( $event_id );
		$this->assertSame( 1, $this->public_dates() );
	}

	/**
	 * Scheduling a draft keeps the dates it already has hidden.
	 *
	 * @return void
	 */
	public function test_scheduling_a_draft_keeps_its_dates_hidden() {
		$event_id = $this->make_event( array( 'post_status' => 'draft' ) );

		wp_update_post(
			array(
				'ID'        => $event_id,
				'edit_date' => true,
			) + $this->scheduled()
		);
		$this->assertSame( 0, $this->public_dates() );
	}

	/**
	 * The statuses of an event that visitors cannot see.
	 *
	 * @return array
	 */
	public function hidden_statuses(): array {
		return array(
			'scheduled' => array( 'future' ),
			'draft'     => array( 'draft' ),
			'private'   => array( 'private' ),
		);
	}

	/**
	 * A published date of an event that is not published, as an earlier version left it, stays out of the REST API.
	 *
	 * @dataProvider hidden_statuses
	 *
	 * @param string $status The status of the event.
	 *
	 * @return void
	 */
	public function test_rest_api_hides_a_published_date_of_a_hidden_event( string $status ) {
		global $wpdb;

		$public = $this->make_event( array( 'post_title' => 'Open day' ) );
		$hidden = $this->make_event();
		$wpdb->update( $wpdb->posts, array( 'post_status' => $status ), array( 'ID' => $hidden ) );
		clean_post_cache( $hidden );

		$list = new WP_REST_Request( 'GET', '/wp/v2/se-event-date' );
		$date = new WP_REST_Request( 'GET', '/wp/v2/se-event-date/' . se_event_get_event_dates( $hidden )[0]['id'] );

		$this->assertSame( array( se_event_get_event_dates( $public )[0]['id'] ), array_column( rest_do_request( $list )->get_data(), 'id' ) );
		$this->assertSame( 401, rest_do_request( $date )->get_status() );

		// The total must not confirm a guessed title.
		$list->set_param( 'search', 'Launch' );
		$this->assertSame( 0, (int) rest_do_request( $list )->get_headers()['X-WP-Total'] );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'editor' ) ) );
		$this->assertCount( 1, rest_do_request( $list )->get_data() );
		$this->assertSame( 200, rest_do_request( $date )->get_status() );
	}

	/**
	 * With each date as its own event, feeds leave out a date whose event is not published.
	 *
	 * @dataProvider hidden_statuses
	 *
	 * @param string $status The status of the event.
	 *
	 * @return void
	 */
	public function test_feeds_of_separate_dates_leave_out_unpublished_events( string $status ) {
		global $wpdb;

		update_option( 'se_options', array( 'treat_each_date_as_own_event' => 'on' ) );
		$this->make_event( array( 'post_title' => 'Open day' ) );
		$hidden = $this->make_event();
		// As an earlier version left it: the date is published and the event is not.
		$wpdb->update( $wpdb->posts, array( 'post_status' => $status ), array( 'ID' => $hidden ) );
		clean_post_cache( $hidden );

		$feed = do_blocks( '<!-- wp:simple-events/upcoming-events /-->' );
		$this->assertStringContainsString( 'Open day', $feed );
		$this->assertStringNotContainsString( 'Launch party', $feed );

		$this->go_to( '/?post_type=se-event' );
		$this->assertSame( array( 'Open day' ), wp_list_pluck( $GLOBALS['wp_query']->posts, 'post_title' ) );
	}

	/**
	 * Render a block that names an event, as placed in another post.
	 *
	 * @param string  $name     The block.
	 * @param integer $event_id The event it names.
	 * @param string  $meta     The detail to show.
	 *
	 * @return string
	 */
	private function render_for_event( string $name, int $event_id, string $meta ): string {
		return ( new WP_Block(
			array(
				'blockName' => $name,
				'attrs'     => array(
					'thePostId' => $event_id,
					'metaName'  => $meta,
				),
			),
			array( 'postId' => $this->factory->post->create() )
		) )->render();
	}

	/**
	 * A block cannot show an event that the visitor could not open.
	 *
	 * @return void
	 */
	public function test_block_does_not_show_a_private_event_by_id() {
		$private = $this->make_event( array( 'post_status' => 'private' ) );
		$public  = $this->make_event();

		foreach ( array( 'location' => 'Hidden location', 'dates' => '2030' ) as $meta => $value ) {
			$this->assertStringNotContainsString( $value, $this->render_for_event( 'simple-events/loop-event-info', $private, $meta ) );
			$this->assertStringContainsString( $value, $this->render_for_event( 'simple-events/loop-event-info', $public, $meta ) );
		}
		$this->assertStringNotContainsString( 'hidden-link', $this->render_for_event( 'simple-events/external-link', $private, '' ) );
		$this->assertStringContainsString( 'hidden-link', $this->render_for_event( 'simple-events/external-link', $public, '' ) );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'editor' ) ) );
		$this->assertStringContainsString( 'Hidden location', $this->render_for_event( 'simple-events/loop-event-info', $private, 'location' ) );
	}
}
