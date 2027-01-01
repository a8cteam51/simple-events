<?php
/**
 * A password-protected event keeps its title and dates public, and nothing else.
 *
 * @package Simple_Events
 */
class PasswordProtectedEventTest extends WP_UnitTestCase {

	/**
	 * The protected event.
	 *
	 * @var integer
	 */
	private $event_id;

	/**
	 * Create a protected event with every detail filled in.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );

		$this->event_id = $this->factory->post->create(
			array(
				'post_type'     => 'se-event',
				'post_status'   => 'publish',
				'post_title'    => 'Members evening',
				'post_excerpt'  => 'Hidden excerpt',
				'post_password' => 'letmein',
				'meta_input'    => array(
					'se_event_location'            => 'Hidden location',
					'se_event_venue'               => 'Hidden venue',
					'se_event_external_link'       => 'https://example.org/hidden-link',
					'se_event_external_link_label' => 'Hidden label',
					'se_open_external_link'        => true,
					'se_event_modal_access'        => true,
					'se_show_modal_title'          => true,
					'se_show_modal_excerpt'        => true,
				),
			)
		);
		set_post_thumbnail( $this->event_id, $this->factory->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' ) );

		$start = ( new DateTime( '2026-06-15 12:00:00', wp_timezone() ) )->getTimestamp();
		se_event_create_event_date(
			$this->event_id,
			array(
				'start_date' => $start,
				'end_date'   => $start + HOUR_IN_SECONDS,
			)
		);

		wp_set_current_user( 0 );
	}

	/**
	 * Reset the REST server and the password cookie.
	 *
	 * @return void
	 */
	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		unset( $_COOKIE[ 'wp-postpass_' . COOKIEHASH ] );

		parent::tear_down();
	}

	/**
	 * Act as a visitor who has entered the password.
	 *
	 * @return void
	 */
	private function enter_password(): void {
		require_once ABSPATH . WPINC . '/class-phpass.php';
		$_COOKIE[ 'wp-postpass_' . COOKIEHASH ] = ( new PasswordHash( 8, true ) )->HashPassword( 'letmein' );
	}

	/**
	 * The calendar for the event's month, with every hover modal option on.
	 *
	 * @return string
	 */
	private function calendar_html(): string {
		$defaults = WP_Block_Type_Registry::get_instance()->get_registered( 'simple-events/calendar' )->prepare_attributes_for_render( array() );
		$request  = new WP_REST_Request( 'POST', '/simple-events/calendar' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'date'       => '2026-06-01',
					'attributes' => array(
						'eventModalAccess'          => true,
						'showModalTitle'            => true,
						'showModalExcerpt'          => true,
						'showModalWhenNoThumbnails' => true,
					) + $defaults,
				)
			)
		);

		return rest_do_request( $request )->get_data()['html'];
	}

	/**
	 * Run a render callback for the event.
	 *
	 * @param callable $callback   The render callback.
	 * @param array    $attributes Block attributes.
	 *
	 * @return string
	 */
	private function render( callable $callback, array $attributes ): string {
		$this->go_to( get_permalink( $this->event_id ) );
		$attributes += array(
			'thePostId' => $this->event_id,
			'textAlign' => '',
		);

		return (string) $callback( $attributes, '', (object) array( 'context' => array( 'postId' => $this->event_id ) ) );
	}

	/**
	 * The calendar shows the title and links to the event, where the password is asked for.
	 *
	 * @return void
	 */
	public function test_calendar_shows_only_title_and_date() {
		$html = $this->calendar_html();

		$this->assertStringContainsString( 'Members evening', $html );
		$this->assertStringContainsString( esc_url( get_permalink( $this->event_id ) ), $html );
		$this->assertStringNotContainsString( 'Hidden excerpt', $html );
		$this->assertStringNotContainsString( 'hidden-link', $html );
		$this->assertStringNotContainsString( '<img', $html );
	}

	/**
	 * Entering the password brings the details back.
	 *
	 * @return void
	 */
	public function test_calendar_shows_details_once_password_is_entered() {
		$this->enter_password();
		$html = $this->calendar_html();

		$this->assertStringContainsString( 'Hidden excerpt', $html );
		$this->assertStringContainsString( 'hidden-link', $html );
		$this->assertStringContainsString( '<img', $html );
	}

	/**
	 * The event's details in the REST API, as core treats the content.
	 *
	 * @return void
	 */
	public function test_rest_api_hides_details_without_the_password() {
		$request = new WP_REST_Request( 'GET', '/wp/v2/se-event/' . $this->event_id );
		$data    = rest_do_request( $request )->get_data();
		$this->assertStringNotContainsStringIgnoringCase( 'hidden', wp_json_encode( $data['meta'] ) );

		$list = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/se-event' ) )->get_data();
		$this->assertCount( 1, $list );
		$this->assertStringNotContainsStringIgnoringCase( 'hidden', wp_json_encode( $list[0]['meta'] ) );

		$request->set_param( 'password', 'wrong' );
		$this->assertSame( 403, rest_do_request( $request )->get_status() );

		$request->set_param( 'password', 'letmein' );
		$this->assertSame( 'Hidden location', rest_do_request( $request )->get_data()['meta']['se_event_location'] );
	}

	/**
	 * The editor still loads, and can save, every detail.
	 *
	 * @return void
	 */
	public function test_rest_api_keeps_details_for_the_editor() {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'editor' ) ) );
		$request = new WP_REST_Request( 'GET', '/wp/v2/se-event/' . $this->event_id );
		$request->set_param( 'context', 'edit' );
		$meta = rest_do_request( $request )->get_data()['meta'];

		$this->assertSame( 'Hidden location', $meta['se_event_location'] );
		$this->assertSame( 'Hidden venue', $meta['se_event_venue'] );
		$this->assertSame( 'https://example.org/hidden-link', $meta['se_event_external_link'] );
		$this->assertSame( 'Hidden label', $meta['se_event_external_link_label'] );
	}

	/**
	 * The event as it is about to be written to the calendar export.
	 *
	 * @return \Eluceo\iCal\Domain\Entity\Event
	 */
	private function exported_event() {
		$exported = null;
		add_filter(
			'se_calendar_export_event',
			function ( $event ) use ( &$exported ) {
				$exported = $event;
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

		$_REQUEST['id'] = $this->event_id;
		try {
			SE_Calendar_Export::icalendar();
		} catch ( RuntimeException $e ) {
			unset( $_REQUEST['id'] );
		}

		return $exported;
	}

	/**
	 * The calendar export leaves out the location and the excerpt.
	 *
	 * @return void
	 */
	public function test_calendar_export_hides_details_without_the_password() {
		$event = $this->exported_event();
		$this->assertStringContainsString( 'Members evening', $event->getSummary() );
		$this->assertFalse( $event->hasLocation() );
		$this->assertStringNotContainsString( 'Hidden', $event->getDescription() );

		$this->enter_password();
		$event = $this->exported_event();
		$this->assertTrue( $event->hasLocation() );
		$this->assertStringContainsString( 'Hidden excerpt', $event->getDescription() );
	}

	/**
	 * The blocks and the archive template, which all sit outside the protected content.
	 *
	 * @return void
	 */
	public function test_blocks_and_archive_hide_details_without_the_password() {
		$outputs = function (): array {
			$this->go_to( get_permalink( $this->event_id ) );
			the_post();
			ob_start();
			se_template_event_location();
			$archive = ob_get_clean();
			ob_start();
			se_template_event_thumbnail();
			$image = ob_get_clean();

			return array(
				'location' => $this->render( array( 'SE_Blocks', 'loop_event_info_render' ), array( 'metaName' => 'location' ) ),
				'venue'    => $this->render( array( 'SE_Blocks', 'loop_event_info_render' ), array( 'metaName' => 'venue' ) ),
				'link'     => $this->render( array( 'SE_Blocks', 'loop_event_external_link_render' ), array() ),
				'info'     => $this->render( array( 'SE_Blocks', 'event_info_render' ), array( 'showOnFrontEnd' => true ) ),
				'archive'  => $archive,
				'image'    => str_replace( '<img', 'hidden image', $image ),
			);
		};

		foreach ( $outputs() as $name => $html ) {
			$this->assertStringNotContainsStringIgnoringCase( 'hidden', $html, $name );
		}

		$this->enter_password();
		foreach ( $outputs() as $name => $html ) {
			$this->assertStringContainsStringIgnoringCase( 'hidden', $html, $name );
		}
	}

	/**
	 * Ticket prices and stock come from the protected content, so they are not looked up.
	 *
	 * @return void
	 */
	public function test_archive_does_not_look_up_tickets_without_the_password() {
		wp_update_post(
			array(
				'ID'           => $this->event_id,
				'post_content' => '<!-- wp:simple-events/event-tickets {"selected":[123]} /-->',
			)
		);
		$this->go_to( get_permalink( $this->event_id ) );
		the_post();

		// Looking them up calls WooCommerce functions, which do not exist here.
		ob_start();
		try {
			se_template_event_price();
			se_template_event_ticket_stock();
		} finally {
			$output = ob_get_clean();
		}

		$this->assertSame( '', $output );
	}
}
