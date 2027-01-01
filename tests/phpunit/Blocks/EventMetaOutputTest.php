<?php
/**
 * Event meta must be escaped where the event blocks print it.
 *
 * Location and venue may hold basic post HTML; the external link label is plain
 * text. The values are written straight to the database, so these tests cover
 * the output and not the sanitize callbacks, which cannot clean existing rows.
 *
 * @package Simple_Events
 */
class EventMetaOutputTest extends WP_UnitTestCase {

	/**
	 * Markup with an allowed tag and an attribute that is never allowed.
	 *
	 * @var string
	 */
	private $markup = '<strong onclick="x()">Main Hall</strong>';

	/**
	 * The event under test.
	 *
	 * @var integer
	 */
	private $event_id = 0;

	/**
	 * An event with one date, which the Event Information block needs to render.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		$this->event_id = $this->factory->post->create(
			array(
				'post_type'    => 'se-event',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:simple-events/event-info /-->',
			)
		);

		$start = strtotime( '2030-06-15 10:00:00' );
		$date  = se_event_create_event_date(
			$this->event_id,
			array(
				'start_date' => $start,
				'end_date'   => $start + 3600,
				'all_day'    => false,
			)
		);

		$this->assertNotNull( $date, 'Fixture event-date should have been created.' );

		update_post_meta( $this->event_id, 'se_event_external_link', 'https://example.com/tickets' );
	}

	/**
	 * Store a meta value without running its sanitize callback.
	 *
	 * @param string $key   The meta key.
	 * @param string $value The value to store.
	 *
	 * @return void
	 */
	private function store_raw_meta( $key, $value ) {
		global $wpdb;

		delete_post_meta( $this->event_id, $key );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->postmeta,
			array(
				'post_id'    => $this->event_id,
				'meta_key'   => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		wp_cache_delete( $this->event_id, 'post_meta' );

		$this->assertSame( $value, get_post_meta( $this->event_id, $key, true ), 'Fixture meta should be stored as given.' );
	}

	/**
	 * Render a block in the context of the event.
	 *
	 * @param string $name       The block name.
	 * @param array  $attributes The block attributes.
	 *
	 * @return string
	 */
	private function render( $name, $attributes = array() ) {
		// The Event Information block reads the global post, not the block context.
		$GLOBALS['post'] = get_post( $this->event_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $GLOBALS['post'] );

		$block = new WP_Block(
			array(
				'blockName'    => $name,
				'attrs'        => $attributes,
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			),
			array( 'postId' => $this->event_id )
		);

		return $block->render();
	}

	/**
	 * The label is plain text, so markup in it is shown and not parsed.
	 *
	 * @return void
	 */
	public function test_event_info_escapes_the_external_link_label() {
		$this->store_raw_meta( 'se_event_external_link_label', $this->markup );

		$output = $this->render( 'simple-events/event-info' );

		$this->assertStringContainsString( esc_html( $this->markup ), $output );
		$this->assertStringNotContainsString( '<strong', $output );
	}

	/**
	 * The label filter's result is escaped too.
	 *
	 * @return void
	 */
	public function test_event_info_escapes_the_filtered_external_link_label() {
		$filter = function () {
			return $this->markup;
		};

		add_filter( 'se_event_external_link_text', $filter );
		$output = $this->render( 'simple-events/event-info' );
		remove_filter( 'se_event_external_link_text', $filter );

		$this->assertStringContainsString( esc_html( $this->markup ), $output );
		$this->assertStringNotContainsString( '<strong', $output );
	}

	/**
	 * Location and venue keep post HTML and lose everything else.
	 *
	 * @dataProvider data_location_and_venue
	 *
	 * @param string $meta_name The loop block's metaName attribute.
	 * @param string $meta_key  The meta key behind it.
	 *
	 * @return void
	 */
	public function test_blocks_filter_location_and_venue( $meta_name, $meta_key ) {
		$this->store_raw_meta( $meta_key, $this->markup );

		$outputs = array(
			$this->render( 'simple-events/loop-event-info', array( 'metaName' => $meta_name ) ),
			$this->render( 'simple-events/event-info' ),
		);

		foreach ( $outputs as $output ) {
			$this->assertStringContainsString( '<strong>Main Hall</strong>', $output );
			$this->assertStringNotContainsString( 'onclick', $output );
		}
	}

	/**
	 * Data provider for test_blocks_filter_location_and_venue().
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function data_location_and_venue() {
		return array(
			'location' => array( 'location', 'se_event_location' ),
			'venue'    => array( 'venue', 'se_event_venue' ),
		);
	}

	/**
	 * Saving keeps a valid link intact and reduces the label to text.
	 *
	 * @return void
	 */
	public function test_external_link_meta_is_sanitized_on_save() {
		$url = 'https://example.com/a%20b?x=1&y=2';

		update_post_meta( $this->event_id, 'se_event_external_link', $url );
		update_post_meta( $this->event_id, 'se_event_external_link_label', $this->markup );

		$this->assertSame( $url, get_post_meta( $this->event_id, 'se_event_external_link', true ) );
		$this->assertSame( 'Main Hall', get_post_meta( $this->event_id, 'se_event_external_link_label', true ) );
	}
}
