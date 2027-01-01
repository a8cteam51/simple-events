<?php

/**
 * Class Calendar
 */
class SE_Calendar {

	public const BASE_PATH           = 'simple-events';
	public const REST_ROUTE_CALENDAR = 'calendar';

	/**
	 * Singleton instance.
	 *
	 * @var null
	 */
	private static $instance = null;

	/**
	 * Singleton instance constructor.
	 *
	 * @return void
	 */
	private function __construct() {    }

	/**
	 * Get singleton instance.
	 *
	 * @return SE_Calendar|null
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new SE_Calendar();
		}

		return self::$instance;
	}

	/**
	 * Register Calenar rest routes
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			self::BASE_PATH,
			self::REST_ROUTE_CALENDAR,
			array(
				'methods'             => array( 'POST' ),
				'callback'            => array( $this, 'api_get_month_days' ),
				'permission_callback' => function () {
					return true;
				},
				'args'                => array(
					'date'       => array(
						'type' => array( 'string', 'null' ),
					),
					'attributes' => array(
						'type' => array( 'object', 'null' ),
					),
				),
			)
		);
	}

	/**
	 * Return an array with the days of the week, numbered with respect to the start_of_week WP option
	 *
	 * @param string $format The display format for the days of the week.
	 *
	 * @return array Days of the week.
	 * *@category Events
	 */
	public function simple_events_get_days_of_week( $format = null ) {
		global $wp_locale;

		for ( $i = 0; $i <= 6; $i++ ) {
			$day                       = $wp_locale->get_weekday( $i );
			$weekdays['full'][ $i ]    = $day;
			$weekdays['short'][ $i ]   = $wp_locale->get_weekday_abbrev( $day );
			$weekdays['initial'][ $i ] = $wp_locale->get_weekday_initial( $day );
		}

		switch ( $format ) {
			case 'min':
				$days_of_week = $weekdays['initial'];
				break;

			case 'short':
				$days_of_week = $weekdays['short'];
				break;

			default:
				$days_of_week = $weekdays['full'];
				break;
		}

		$start_of_week = get_option( 'start_of_week', 0 );
		for ( $i = 0; $i < $start_of_week; $i++ ) {
			$day = $days_of_week[ $i ];
			unset( $days_of_week[ $i ] );
			$days_of_week[ $i ] = $day;
		}

		return apply_filters( 'simple_events_get_days_of_week', $days_of_week );
	}


	/**
	 * A function to create a DateTime object with an optional timezone.
	 *
	 * @param mixed       $date_time The date and time to create the object from.
	 * @param string|null $timezone  The optional timezone to use for the object. If null, the site timezone is used.
	 *
	 * @return DateTime The created DateTime object.
	 */
	public function create_date_time( $date_time, $timezone = null ): DateTime {
		/**
		 * If no timezone is passed, use the site timezone
		 */
		if ( null === $timezone ) {
			$timezone = wp_timezone_string();
		}

		try {
			$date_time_object = new DateTime( $date_time, new DateTimeZone( $timezone ) );
		} catch ( Exception $e ) {
			$date_time_object = new DateTime();
			// todo handle exception
		}

		return $date_time_object;
	}


	/**
	 * Retrieves the days of the month and related event information.
	 *
	 * @param mixed $date The date to retrieve month information for.
	 *
	 * @return array The array containing month and event information.
	 */
	public function get_month_days( $date ): array {
		$start_of_week            = get_option( 'start_of_week', 0 );
		$current_date             = $this->create_date_time( $date );
		$current_day              = $this->create_date_time( 'now' )->setTime( 0, 0, 0 );
		$current_day_formatted    = $current_day->format( 'Y-m-d' );
		$current_month            = $current_date->format( 'Y-m' );
		$data                     = array();
		$data['month_has_events'] = false;

		$start_day = $this->get_start_day( $current_date, $start_of_week );
		$end_day   = $this->get_end_day( $current_date, $start_of_week );

		// Fetch the whole visible grid in a single query, bucketed per day,
		// instead of one query per calendar cell (the old N+1 hot spot).
		// A day more on each side, as an all-day event in another timezone can start or end there.
		$range_events = $this->bucket_event_dates_by_day(
			SE_Event_Query_Utils::get_event_dates_for_range( $start_day->getTimestamp() - DAY_IN_SECONDS, $end_day->getTimestamp() + DAY_IN_SECONDS ),
			$start_day,
			$end_day
		);

		$period = new DatePeriod( $start_day, new DateInterval( 'P1D' ), $end_day );

		foreach ( $period as $day ) {
			$day->setTime( 0, 0, 0 );
			$day_formatted = $day->format( 'Y-m-d' );
			$day_month     = $day->format( 'Y-m' );
			$events        = $this->get_events_by_date( $day, $range_events[ $day_formatted ] ?? array() );

			if ( ! $data['month_has_events'] && ! empty( $events ) && $day_month === $current_month ) {
				$data['month_has_events'] = true;
			}

			$data['days'][] = array(
				'date'              => $day,
				'date_formatted'    => $day_formatted,
				'events'            => $events,
				'is_other_month'    => $day_month !== $current_month,
				'is_previous_month' => $day_month < $current_month,
				'is_next_month'     => $day_month > $current_month,
				'is_past'           => $day < $current_day,
				'is_today'          => $day_formatted === $current_day_formatted,
			);
		}
		return $data;
	}



	/**
	 * Get month days from the API request.
	 *
	 * @param WP_REST_Request $request The REST request object.
	 *
	 * @return WP_REST_Response
	 */
	public function api_get_month_days( WP_REST_Request $request ) {
		// Check if the request has a date.
		$request_date = $request->get_param( 'date' );

		if ( ! $request_date ) {
			$request_date = 'now';
		}

		$request_attributes = (array) $request->get_param( 'attributes' );
		$sequential_months  = isset( $request_attributes['sequentialMonths'] ) ? (bool) $request_attributes['sequentialMonths'] : false;
		$request_date_time  = $this->create_date_time( $request_date );
		$previous_date_time = self::get_instance()->get_previous_month_with_events( $request_date_time, $sequential_months );
		$next_date_time     = self::get_instance()->get_next_month_with_events( $request_date_time, $sequential_months );

		if ( ! $request_attributes ) {
			$request_attributes = array( 'align' => 'wide' );
		}

		// Drop values of the wrong type and fill in the defaults, as WordPress does when it renders the block.
		$block_type = WP_Block_Type_Registry::get_instance()->get_registered( 'simple-events/calendar' );
		if ( $block_type ) {
			$request_attributes = $block_type->prepare_attributes_for_render( $request_attributes );
		}

		$month_data = $this->get_month_days( $request_date );

		$output = SE_Template_Loader::get_template_part(
			'calendar/calendar',
			'main',
			true,
			array(
				'attributes'       => $request_attributes,
				'current_date'     => $request_date_time->format( 'Y-m-01' ),
				'days'             => $month_data['days'],
				'month_has_events' => $month_data['month_has_events'],
				'previous_date'    => $previous_date_time?->format( 'Y-m-01' ),
				'next_date'        => $next_date_time?->format( 'Y-m-01' ),
			),
			true
		);

		$output = apply_filters( 'simple_events_api_calendar_render', $output );

		$response_data = array(
			'html' => $output,
		);

		$response = new WP_REST_Response( $response_data );

		$response->set_status( 200 );

		return $response;
	}

	/**
	 * Get first previous event with events.
	 *
	 * @param DateTime $current_date Current date.
	 * @param boolean  $sequential   When true, returns the previous calendar month regardless of events.
	 *
	 * @return DateTime|null
	 */
	public function get_previous_month_with_events( $current_date, $sequential = false ) {
		global $wpdb;

		if ( $sequential ) {
			$previous_date_time = clone $current_date;
			$previous_date_time->modify( 'first day of this month' );
			$previous_date_time->modify( '-1 month' );
			$previous_date_time->setTime( 0, 0, 0 );

			return $previous_date_time;
		}

		$previous_date_time = clone $current_date;
		$previous_date_time->modify( 'first day of this month' );
		$previous_date_time->settime( 0, 0, 0 );

		$args = array(
			'post_type'      => SE_Event_Post_Type::$event_date_post_type,
			'post_status'    => 'publish',
			// More than one, as an all-day event in another timezone can belong to the month on screen.
			'posts_per_page' => 10,
			'no_found_rows'  => true,
			'meta_query'     => array(
				'relation'     => 'AND',
				'start_clause' => array(
					'key'     => 'se_event_date_start',
					'value'   => $previous_date_time->getTimestamp(),
					'compare' => '<',
				),
				array(
					'relation' => 'OR',
					array(
						'key'     => 'se_event_hide_from_calendar',
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'     => 'se_event_hide_from_calendar',
						'value'   => '1',
						'compare' => '!=',
					),
				),
			),
			'orderby'        => array( 'start_clause' => 'DESC' ),
		);

		// Only consider dates whose parent event is published (same guard the grid uses).
		add_filter( 'posts_where', array( 'SE_Event_Query_Utils', 'filter_event_dates_where' ), 10, 2 );
		try {
			$query = new WP_Query( $args );
		} finally {
			remove_filter( 'posts_where', array( 'SE_Event_Query_Utils', 'filter_event_dates_where' ), 10 );
		}

		if ( $query->have_posts() ) {
			foreach ( $query->posts as $previous_event ) {
				$day = $this->get_shown_day( $previous_event );
				if ( $day && $day < $previous_date_time ) {
					return $day;
				}
			}
		}

		return null;
	}

	/**
	 * Get the first or last day that a date is shown on.
	 *
	 * @since 2.4.3
	 *
	 * @param WP_Post $date     The event date post.
	 * @param string  $meta_key The start or the end of the date.
	 *
	 * @return DateTime|null
	 */
	private function get_shown_day( WP_Post $date, string $meta_key = 'se_event_date_start' ): ?DateTime {
		$start     = get_post_meta( $date->ID, 'se_event_date_start', true );
		$timestamp = get_post_meta( $date->ID, $meta_key, true );
		if ( ! is_numeric( $start ) || ! is_numeric( $timestamp ) ) {
			return null;
		}

		$timezone = get_post_meta( $date->ID, 'se_event_all_day', true )
			? se_get_all_day_timezone( $date->post_parent, $start )
			: wp_timezone();

		return $this->create_date_time( se_create_date_time_from_timestamp( $timestamp, $timezone )->format( 'Y-m-d' ) );
	}

	/**
	 * Get first next event with events.
	 *
	 * @param DateTime $current_date Current date.
	 * @param boolean  $sequential   When true, returns the next calendar month regardless of events.
	 *
	 * @return DateTime|null
	 */
	public function get_next_month_with_events( $current_date, $sequential = false ) {
		if ( $sequential ) {
			$next_date_time = clone $current_date;
			$next_date_time->modify( 'first day of this month' );
			$next_date_time->modify( '+1 month' );
			$next_date_time->setTime( 0, 0, 0 );

			return $next_date_time;
		}

		/**
		 * Compile a shared set of query args.
		 *
		 * @var string $meta_key The meta key to use for the query.
		 * @var DateTime $next_date_time The end of the month on screen.
		 *
		 * @return array The query arguments.
		 */
		$next_date_time = clone $current_date;
		$next_date_time->modify( 'last day of this month' );
		$next_date_time->settime( 23, 59, 59 );

		$query_args = function ( string $meta_key ) use ( $next_date_time ) {
			return array(
				'post_type'      => SE_Event_Post_Type::$event_date_post_type,
				'post_status'    => 'publish',
				// More than one, as in get_previous_month_with_events().
				'posts_per_page' => 10,
				'no_found_rows'  => true,
				'meta_query'     => array(
					'relation'    => 'AND',
					'date_clause' => array(
						'key'     => $meta_key,
						'value'   => $next_date_time->getTimestamp(),
						'compare' => '>',
					),
					array(
						'relation' => 'OR',
						array(
							'key'     => 'se_event_hide_from_calendar',
							'compare' => 'NOT EXISTS',
						),
						array(
							'key'     => 'se_event_hide_from_calendar',
							'value'   => '1',
							'compare' => '!=',
						),
					),
				),
				'orderby'        => array( 'date_clause' => 'ASC' ),
			);
		};

		$next_event = null;

		// Only consider dates whose parent event is published (same guard the grid uses).
		add_filter( 'posts_where', array( 'SE_Event_Query_Utils', 'filter_event_dates_where' ), 10, 2 );
		try {
			// At first try to get the next event with the start date.
			$query = new WP_Query( $query_args( 'se_event_date_start' ) );
			foreach ( $query->posts as $date ) {
				if ( $this->get_shown_day( $date ) > $next_date_time ) {
					$next_event = $date;
					break;
				}
			}

			if ( ! $next_event ) {
				// If we don't have a next event with the start date, an event may still run on into the next month.
				$query = new WP_Query( $query_args( 'se_event_date_end' ) );
				foreach ( $query->posts as $date ) {
					if ( $this->get_shown_day( $date, 'se_event_date_end' ) > $next_date_time ) {
						return ( clone $next_date_time )->modify( '+1 day' )->setTime( 0, 0, 0 );
					}
				}
			}
		} finally {
			remove_filter( 'posts_where', array( 'SE_Event_Query_Utils', 'filter_event_dates_where' ), 10 );
		}

		if ( empty( $next_event ) ) {
			return null;
		}

		return $this->get_shown_day( $next_event );
	}


	/**
	 * Build the display events for a single calendar day from its bucketed dates.
	 *
	 * @param mixed $date   The day being rendered.
	 * @param array $events Pre-bucketed event dates for this day (from get_month_days()).
	 *
	 * @return array The enriched events for the day.
	 */
	private function get_events_by_date( $date, array $events ): array {
		$day_events      = array();
		$start_timestamp = ( clone $date )->setTime( 0, 0, 0 )->getTimestamp();
		$end_timestamp   = ( clone $date )->setTime( 23, 59, 59 )->getTimestamp();

		// If we have dates.
		if ( ! empty( $events ) ) {
			foreach ( $events as $event ) {

				// The calendar hides dates flagged hide_from_calendar; feed hiding
				// is the feed's concern, so a feed-only-hidden date still shows here.
				if ( ! empty( $event['event_hide_from_calendar'] ) ) {
					continue;
				}

				// Get the parent post.
				$parent_post = get_post( $event['event_id'] );
				if ( ! $parent_post ) {
					continue;
				}

				// Until the password is entered, only the title and dates are public.
				$is_protected = post_password_required( $parent_post );

				$event['ID']            = $parent_post->ID;
				$event['post_title']    = $parent_post->post_title;
				$event['post_content']  = $is_protected ? '' : $parent_post->post_content;
				$event['post_excerpt']  = $is_protected ? '' : $parent_post->post_excerpt;
				$event['post_date']     = $parent_post->post_date;
				$event['post_date_gmt'] = $parent_post->post_date_gmt;
				$event['post_modified'] = $parent_post->post_modified;
				// Add the meta.
				$timezone                    = self::get_display_timezone( $event );
				$event['event_start_date']   = se_create_date_time_from_timestamp( $event['event_start_date'], $timezone );
				$event['event_end_date']     = se_create_date_time_from_timestamp( $event['event_end_date'], $timezone );
				$event['hide_start_time']    = '1' === get_post_meta( $parent_post->ID, 'se_event_hide_start_time', true );
				$event['hide_end_time']      = '1' === get_post_meta( $parent_post->ID, 'se_event_hide_end_time', true );
				$event['open_in_new_window'] = (bool) get_post_meta( $parent_post->ID, 'se_event_open_in_new_window', true );

				$day_events[] = (object) $event;
			}
		}

		/**
		 * Filter the events shown on a single calendar day before rendering.
		 *
		 * Useful for deduping event-date rows that map to the same visible event entry.
		 *
		 * @param array    $day_events       Events prepared for this calendar day.
		 * @param DateTime $date             Day being rendered.
		 * @param int      $start_timestamp  Start of day timestamp in site timezone.
		 * @param int      $end_timestamp    End of day timestamp in site timezone.
		 */
		$day_events = apply_filters(
			'simple_events_calendar_day_events',
			$day_events,
			$date,
			$start_timestamp,
			$end_timestamp
		);

		return is_array( $day_events ) ? $day_events : array();
	}



	/**
	 * Get the timezone to show a date in: the event's own for an all-day date, otherwise the site's.
	 *
	 * @since 2.4.3
	 *
	 * @param array $event_date A date from SE_Event_Query_Utils::get_event_dates_for_range().
	 *
	 * @return DateTimeZone
	 */
	private static function get_display_timezone( array $event_date ): DateTimeZone {
		return empty( $event_date['event_all_day'] )
			? wp_timezone()
			: se_get_all_day_timezone( $event_date['event_id'], $event_date['event_start_date'] );
	}

	/**
	 * Group event dates by the calendar day they render on ('Y-m-d' => dates).
	 *
	 * A date lands on every day it spans, from its start day to its end day.
	 *
	 * @param array<int, array{event_id: int, event_date_id: int, event_start_date: string, event_end_date: string, event_all_day: bool, event_hide_from_calendar: bool, event_hide_from_feed: bool}> $event_dates Mapped dates from SE_Event_Query_Utils::get_event_dates_for_range().
	 * @param DateTimeInterface                                                                                                                                                                       $range_start First cell on the grid.
	 * @param DateTimeInterface                                                                                                                                                                       $range_end   Last cell on the grid.
	 *
	 * @return array<string, array<int, array>> Map of 'Y-m-d' day => event dates.
	 */
	private function bucket_event_dates_by_day( array $event_dates, DateTimeInterface $range_start, DateTimeInterface $range_end ): array {
		$buckets = array();

		$first_cell = ( new DateTime( '@' . $range_start->getTimestamp() ) )->setTimezone( $range_start->getTimezone() )->setTime( 0, 0, 0 );
		$last_cell  = ( new DateTime( '@' . $range_end->getTimestamp() ) )->setTimezone( $range_end->getTimezone() )->setTime( 0, 0, 0 );

		foreach ( $event_dates as $event_date ) {
			$timezone = self::get_display_timezone( $event_date );

			// The day in that timezone, as a cell on the grid.
			$day      = $this->create_date_time( se_create_date_time_from_timestamp( $event_date['event_start_date'], $timezone )->format( 'Y-m-d' ) );
			$last_day = $this->create_date_time( se_create_date_time_from_timestamp( $event_date['event_end_date'], $timezone )->format( 'Y-m-d' ) );

			// An end before its start is bad data; place it on the start day alone.
			if ( $last_day < $day ) {
				$last_day = clone $day;
			}

			// Clamped to the visible grid, so a long span costs only the cells shown.
			if ( $day < $first_cell ) {
				$day = clone $first_cell;
			}
			if ( $last_day > $last_cell ) {
				$last_day = clone $last_cell;
			}

			while ( $day <= $last_day ) {
				$buckets[ $day->format( 'Y-m-d' ) ][] = $event_date;
				$day                                  = ( clone $day )->modify( '+1 day' );
			}
		}

		return $buckets;
	}

	/**
	 * Get the first calendar cell for the month (weeks align to WordPress start of week).
	 *
	 * @param mixed   $date          First day of the month to display.
	 * @param integer $start_of_week Attribute `start_of_week` option: 0 = Sunday through 6 = Saturday.
	 *
	 * @return DateTime First grid day at 00:00:00.
	 */
	private function get_start_day( $date, $start_of_week ) {
		$start_date = clone $date;
		$start_date->setTime( 0, 0, 0 );

		$w                = (int) $start_date->format( 'w' );
		$days_back_to_sow = ( $w - (int) $start_of_week + 7 ) % 7;

		return 0 === $days_back_to_sow
			? $start_date
			: $start_date->sub( new DateInterval( 'P' . $days_back_to_sow . 'D' ) );
	}


	/**
	 * Get the last day shown in the grid for the month (inclusive), at 23:59:59.
	 *
	 * @param mixed   $date          Any day in the month (used to find last day of month).
	 * @param integer $start_of_week Attribute `start_of_week` option: 0 = Sunday through 6 = Saturday.
	 *
	 * @return DateTime End boundary for the period.
	 */
	private function get_end_day( $date, $start_of_week ) {
		$end_date = clone $date;
		$end_date->modify( 'last day of this month' );
		$end_date->setTime( 0, 0, 0 );

		$w             = (int) $end_date->format( 'w' );
		$offset_in_row = ( $w - (int) $start_of_week + 7 ) % 7;
		$days_to_add   = 6 - $offset_in_row;

		if ( $days_to_add > 0 ) {
			$end_date->add( new DateInterval( 'P' . $days_to_add . 'D' ) );
		}
		$end_date->setTime( 23, 59, 59 );

		return $end_date;
	}
}
