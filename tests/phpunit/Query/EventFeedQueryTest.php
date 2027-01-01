<?php
/**
 * Which events the Events Feed block and the events Query Loop list.
 *
 * @package Simple_Events
 */
class EventFeedQueryTest extends WP_UnitTestCase {

	/**
	 * Create a published event with two-hour dates.
	 *
	 * @param string   $title The event title.
	 * @param string[] $dates Start times, in the site's timezone.
	 *
	 * @return integer
	 */
	private function make_event( string $title, array $dates ): int {
		$event_id = $this->factory->post->create(
			array(
				'post_type'   => 'se-event',
				'post_status' => 'publish',
				'post_title'  => $title,
			)
		);
		foreach ( $dates as $date ) {
			$start = ( new DateTime( $date, wp_timezone() ) )->getTimestamp();
			se_event_create_event_date(
				$event_id,
				array(
					'start_date' => $start,
					'end_date'   => $start + 2 * HOUR_IN_SECONDS,
				)
			);
		}

		return $event_id;
	}

	/**
	 * The titles the Events Feed block lists, in order.
	 *
	 * @param array $attributes Block attributes.
	 *
	 * @return string[]
	 */
	private function feed( array $attributes ): array {
		$titles = array();
		add_filter(
			'se_upcoming_events_render',
			function ( $output, $query ) use ( &$titles ) {
				foreach ( $query->posts as $post ) {
					$titles[] = get_post( $post->post_parent ? $post->post_parent : $post->ID )->post_title;
				}
				return $output;
			},
			10,
			2
		);
		SE_Blocks::upcoming_events_render(
			$attributes + array(
				'count'            => 10,
				'feedOrder'        => 'ASC',
				'showYearDividers' => false,
				'layout'           => 'list',
				'columns'          => 1,
				'align'            => '',
			)
		);

		return $titles;
	}

	/**
	 * A past feed lists every event with a past date, whatever its order.
	 *
	 * @return void
	 */
	public function test_past_feed_keeps_events_that_also_have_a_future_date() {
		$this->make_event( 'Past and future', array( '-5 days', '+5 days' ) );
		$this->make_event( 'Past only', array( '-10 days' ) );
		$this->make_event( 'Future only', array( '+10 days' ) );

		$this->assertSame(
			array( 'Past and future', 'Past only' ),
			$this->feed(
				array(
					'feedType'  => 'past',
					'feedOrder' => 'DESC',
				)
			)
		);
		$this->assertSame( array( 'Past only', 'Past and future' ), $this->feed( array( 'feedType' => 'past' ) ) );
	}

	/**
	 * A range includes the whole of its first and last days, and any event with a date inside it.
	 *
	 * @dataProvider range_orders
	 *
	 * @param string   $order    The feed order.
	 * @param string[] $expected The expected titles.
	 *
	 * @return void
	 */
	public function test_range_feed_lists_every_event_in_the_range( string $order, array $expected ) {
		update_option( 'timezone_string', 'America/New_York' );
		$this->make_event( 'Day before', array( '2026-05-31 21:00' ) );
		$this->make_event( 'First day', array( '2026-06-01 09:00' ) );
		$this->make_event( 'Repeats', array( '2026-01-15 10:00', '2026-06-15 10:00', '2026-12-15 10:00' ) );
		$this->make_event( 'Last evening', array( '2026-06-30 20:00' ) );
		$this->make_event( 'Day after', array( '2026-07-01 00:30' ) );

		$this->assertSame(
			$expected,
			$this->feed(
				array(
					'feedType'  => 'range',
					'feedOrder' => $order,
					'dateRange' => array(
						'from' => '2026-06-01T15:00:00',
						'to'   => '2026-06-30T00:00:00',
					),
				)
			)
		);
	}

	/**
	 * Feed orders and the titles they give.
	 *
	 * @return array<string, array{0: string, 1: string[]}>
	 */
	public function range_orders(): array {
		return array(
			'oldest first' => array( 'ASC', array( 'First day', 'Repeats', 'Last evening' ) ),
			'newest first' => array( 'DESC', array( 'Last evening', 'Repeats', 'First day' ) ),
		);
	}

	/**
	 * A Query Loop for a category lists that category's events, even if there are none.
	 *
	 * @return void
	 */
	public function test_query_loop_category_without_events_lists_none() {
		$empty = $this->factory->term->create( array( 'taxonomy' => 'se-event-category' ) );
		$used  = $this->factory->term->create( array( 'taxonomy' => 'se-event-category' ) );
		$event = $this->make_event( 'In the category', array( '+5 days' ) );
		$this->make_event( 'In no category', array( '+6 days' ) );
		wp_set_object_terms( $event, $used, 'se-event-category' );

		$found = function ( int $term ): array {
			$request = new WP_REST_Request( 'GET', '/wp/v2/se-event' );
			$request->set_param( 'feedType', 'default' );
			$request->set_param( 'order', 'asc' );
			$args = ( new SE_Block_Variations() )->set_admin_query(
				array(
					'post_type' => 'se-event',
					'tax_query' => array(
						array(
							'taxonomy' => 'se-event-category',
							'terms'    => $term,
						),
					),
				),
				$request
			);
			$ids = wp_list_pluck( ( new WP_Query( $args ) )->posts, 'ID' );
			SE_Event_Query_Utils::remove_event_query_filters();

			return $ids;
		};

		$this->assertSame( array( $event ), $found( $used ) );
		$this->assertSame( array(), $found( $empty ) );
	}

	/**
	 * A Query Loop that inherits its taxonomy lists every event on the archive of an unrelated taxonomy.
	 *
	 * @return void
	 */
	public function test_query_loop_on_an_unrelated_archive_lists_every_event() {
		register_taxonomy( 'se_test_brand', 'post', array( 'public' => true ) );
		$brand = $this->factory->term->create( array( 'taxonomy' => 'se_test_brand' ) );
		wp_set_object_terms( $this->factory->post->create(), $brand, 'se_test_brand' );
		$this->make_event( 'An event', array( '+5 days' ) );

		$this->go_to( get_term_link( $brand ) );
		$this->assertTrue( is_tax( 'se_test_brand' ) );

		$html = do_blocks(
			'<!-- wp:query {"query":{"perPage":10,"postType":"se-event","order":"asc","orderBy":"date","inherit":false,"inheritTaxQuery":true,"feedType":"default"},"namespace":"se-events/query-loop-events"} --><div class="wp-block-query"><!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template --></div><!-- /wp:query -->'
		);
		SE_Event_Query_Utils::remove_event_query_filters();
		unregister_taxonomy( 'se_test_brand' );

		$this->assertStringContainsString( 'An event', $html );
	}

	/**
	 * Custom code can ask for events that match either of two dates.
	 *
	 * @return void
	 */
	public function test_either_of_two_date_conditions_can_match() {
		$this->make_event( 'Running now', array( '-1 hour' ) );
		$this->make_event( 'Past', array( '-5 days' ) );
		$this->make_event( 'Past and future', array( '-6 days', '+6 days' ) );

		$now   = array(
			'value'   => time(),
			'compare' => '>=',
		);
		$query = array(
			'post_type'  => 'se-event-date',
			'meta_query' => array(
				'relation' => 'OR',
				array( 'key' => 'se_event_date_start' ) + $now,
				array( 'key' => 'se_event_date_end' ) + $now,
			),
			'unique_parents' => true,
			'feed_order'     => 'ASC',
		);
		add_filter( 'posts_where', array( 'SE_Event_Query_Utils', 'filter_event_dates_where' ), 10, 2 );
		$posts = ( new WP_Query( $query ) )->posts;
		SE_Event_Query_Utils::remove_event_query_filters();

		$this->assertEqualsCanonicalizing( array( 'Running now', 'Past and future' ), array_map( fn( $post ) => get_the_title( $post->post_parent ), $posts ) );
	}
}
