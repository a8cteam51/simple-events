<?php
/**
 * Event Date Class.
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Event Date Class.
 */
class SE_Event_Dates {


	/**
	 * Endpoint namespace.
	 *
	 * @var string
	 */
	protected $namespace = 'simple-events';

	/**
	 * The dates rest base.
	 *
	 * @var string
	 */
	protected $rest_base_dates = 'event-dates';

	/**
	 * Initialize the class.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function init(): void {
		$instance = new self();

		add_action( 'rest_api_init', array( $instance, 'register_rest_routes' ) );
	}

	/**
	 * Registers all rest routes.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function register_rest_routes(): void {
		// Get event dates.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base_dates . '/(?P<event_id>[\d]+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_event_dates' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base_dates . '/(?P<event_id>[\d]+)/sync',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'sync_event_dates' ),
				'permission_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
				'args'                => array(
					'dates' => array(
						'required'    => true,
						'type'        => 'array',
						'description' => 'Array of date objects from dateManager',
					),
				),
			)
		);
	}

	/**
	 * Get event dates.
	 *
	 * @param WP_REST_Request $request The request object.
	 *
	 * @return WP_REST_Response
	 */
	public function get_event_dates( WP_REST_Request $request ): WP_REST_Response {
		// If we dont have an event ID, return an error.
		$event_id = $request->get_param( 'event_id' );
		if ( empty( $event_id ) || ! is_numeric( $event_id ) ) {
			return new WP_REST_Response(
				array(
					'code'    => 'invalid_event_id',
					'message' => __( 'Invalid event ID provided.', 'simple-events' ),
				),
				400
			);
		}

		// Check if we have a valid event.
		$event = get_post( $event_id );
		if ( ! $event || 'se-event' !== $event->post_type ) {
			return new WP_REST_Response(
				array(
					'code'    => 'invalid_event',
					'message' => __( 'Invalid event provided.', 'simple-events' ),
				),
				404
			);
		}

		// The route is public, and se_event_get_event_dates() returns every status,
		// so gate it here: anyone may read a published event, only an editor of the
		// event may read one that is not.
		if ( 'publish' !== $event->post_status && ! current_user_can( 'edit_post', $event_id ) ) {
			return new WP_REST_Response(
				array(
					'code'    => 'invalid_event',
					'message' => __( 'Invalid event provided.', 'simple-events' ),
				),
				404
			);
		}

		try {
			$dates = se_event_get_event_dates( $event_id );
		} catch ( \Throwable $th ) {
			return new WP_REST_Response(
				array(
					'code'    => 'server_error',
					'message' => __( 'An error occurred while fetching event dates.', 'simple-events' ),
				),
				500
			);
		}

		// Create the return.
		$data = array(
			'event_id' => $event_id,
			'dates'    => $dates,
			'timezone' => get_post_meta( $event_id, 'se_event_timezone', true ) ?: wp_timezone_string(), // phpcs:ignore
		);

		// Return the response.
		return new WP_REST_Response(
			$data,
			200
		);
	}

	/**
	 * Sync event dates.
	 *
	 * @param WP_REST_Request $request The request object.
	 *
	 * @return WP_REST_Response
	 */
	public function sync_event_dates( WP_REST_Request $request ): WP_REST_Response {
		$event_id = $request->get_param( 'event_id' );
		$dates    = $request->get_param( 'dates' );
		$timezone = $request->get_param( 'timezone' );

		// Check we have a valid event.
		$event = get_post( $event_id );
		if ( ! $event || 'se-event' !== $event->post_type ) {
			return new WP_REST_Response(
				array(
					'code'    => 'invalid_event',
					'message' => __( 'Invalid event provided.', 'simple-events' ),
				),
				404
			);
		}

		// The REST API has checked its own nonce. Check that this user may edit this event.
		if ( ! current_user_can( 'edit_post', $event_id ) ) {
			return new WP_REST_Response(
				array(
					'code'    => 'forbidden',
					'message' => __( 'You are not allowed to edit this event.', 'simple-events' ),
				),
				403
			);
		}

		// WordPress does not autosave to a post that someone else has taken over.
		if ( $request->get_param( 'is_autosave' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
			if ( wp_check_post_lock( $event_id ) ) {
				return new WP_REST_Response(
					array(
						'code'    => 'post_locked',
						'message' => __( 'Someone else is editing this event.', 'simple-events' ),
					),
					409
				);
			}
		}

		// Optional: sent when it changed along with the dates. An empty string means the site's timezone.
		if ( null !== $timezone && '' !== $timezone && ! in_array( $timezone, timezone_identifiers_list( DateTimeZone::ALL_WITH_BC ), true ) ) {
			return new WP_REST_Response(
				array(
					'code'    => 'invalid_timezone',
					'message' => __( 'Invalid timezone provided.', 'simple-events' ),
				),
				400
			);
		}

		$is_timestamp = static function ( $value ): bool {
			return is_numeric( $value ) && false !== filter_var( $value, FILTER_VALIDATE_INT );
		};

		// Check every date before saving any of them. An older event may have a date without an end.
		foreach ( $dates as $date ) {
			if (
				! is_array( $date )
				|| ! $is_timestamp( $date['start_date'] ?? '' )
				|| ( ! in_array( $date['end_date'] ?? '', array( '', false ), true ) && ! $is_timestamp( $date['end_date'] ) )
			) {
				return new WP_REST_Response(
					array(
						'code'    => 'invalid_date',
						'message' => __( 'Invalid event date provided.', 'simple-events' ),
					),
					400
				);
			}
		}

		// Get the existing dates. Cast, because a client may send its IDs as
		// strings and a strict comparison would read every date as missing.
		$existing_date_ids = array_map(
			function ( $date ) {
				return absint( $date['id'] );
			},
			se_event_get_event_dates( $event_id )
		);

		$submitted_date_ids = array_map( 'absint', array_filter( array_column( $dates, 'id' ) ) );

		// An ID we do not recognise is not ours to act on. Reject before deleting
		// anything, rather than treating the whole set as missing.
		foreach ( $submitted_date_ids as $submitted_date_id ) {
			if ( ! in_array( $submitted_date_id, $existing_date_ids, true ) ) {
				return new WP_REST_Response(
					array(
						'code'    => 'invalid_date',
						'message' => __( 'Invalid event date provided.', 'simple-events' ),
					),
					400
				);
			}
		}

		// Create and update first, delete afterwards, so a failure part way through
		// cannot leave the event stripped of dates it still needs.
		$kept_date_ids = array();

		// Iterate over the dates and update the event dates.
		foreach ( $dates as $date ) {
			// If we dont have a date ID, create a new date. empty() rather than
			// isset(), so a client sending 0 or '' for a new date creates one
			// instead of falling between the two branches.
			if ( empty( $date['id'] ) ) {
				$event_date = se_event_create_event_date( $event_id, $date );
				// If we dont have a WP_Post object, return an error.
				if ( ! $event_date ) {
					return new WP_REST_Response(
						array(
							'code'    => 'server_error',
							'message' => __( 'An error occurred while creating the event date.', 'simple-events' ),
						),
						500
					);
				}
				$date['id'] = $event_date->ID;
			}

			// Update the even dates meta.
			$event_date_id   = absint( $date['id'] );
			$kept_date_ids[] = $event_date_id;
			update_post_meta( $event_date_id, 'se_event_date_start', esc_attr( $date['start_date'] ) );
			update_post_meta( $event_date_id, 'se_event_date_end', esc_attr( $date['end_date'] ) );
			update_post_meta( $event_date_id, 'se_event_all_day', boolval( $date['all_day'] ) );
			update_post_meta( $event_date_id, 'se_event_hide_from_calendar', boolval( $date['hide_from_calendar'] ) );
			update_post_meta( $event_date_id, 'se_event_hide_from_feed', boolval( $date['hide_from_feed'] ) );
		}

		// Delete any of this event's dates that were not in the payload.
		foreach ( $existing_date_ids as $existing_date_id ) {
			if ( ! in_array( $existing_date_id, $kept_date_ids, true ) ) {
				wp_delete_post( $existing_date_id, true );
			}
		}

		// The timestamps above were worked out in this timezone, so save them together.
		if ( null !== $timezone ) {
			update_post_meta( $event_id, 'se_event_timezone', $timezone );
		}

		// Update the event version.
		update_post_meta( $event_id, 'se_event_version', SE_MIGRATION_VERSION );

		// Re fetch the event dates.
		try {
			$dates = se_event_get_event_dates( $event_id );
		} catch ( \Throwable $th ) {
			return new WP_REST_Response(
				array(
					'code'    => 'server_error',
					'message' => __( 'An error occurred while fetching event dates.', 'simple-events' ),
				),
				500
			);
		}

		// Update all legacy meta values.
		self::update_legacy_meta_values( $event_id, $dates );

		// Return the response.
		return new WP_REST_Response(
			array(
				'code'    => 'success',
				'message' => __( 'Event dates synced successfully.', 'simple-events' ),
				'dates'   => $dates,
			),
			200
		);
	}

	/**
	 * Update all legacy meta values.
	 *
	 * @param integer $event_id The event ID.
	 * @param array   $dates    The dates.
	 *
	 * @return void
	 */
	public static function update_legacy_meta_values( $event_id, $dates ): void {
		// Create the legacy date array.
		$legacy_dates = array_map(
			function ( $date ) {
				return array(
					'datetime_start' => $date['start_date'],
					'datetime_end'   => $date['end_date'],
					'all_day'        => $date['all_day'],
				);
			},
			$dates
		);

		// Update the legacy meta values.
		update_post_meta( $event_id, 'se_event_dates', $legacy_dates );

		se_event_update_event_query_dates( $event_id );
	}

	/**
	 * Find event dates.
	 *
	 * @deprecated 2.2.0 Use SE_Event_Query_Utils::get_event_dates_for_range() instead.
	 *
	 * @param string  $start_date         The start date as a timestamp.
	 * @param string  $end_date           The end date as a timestamp.
	 * @param boolean $hide_from_calendar Legacy, no longer used.
	 * @param boolean $hide_from_feed     Legacy, no longer used.
	 *
	 * @return array
	 */
	public static function find_event_dates( $start_date, $end_date, $hide_from_calendar, $hide_from_feed ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		_deprecated_function( __METHOD__, '2.2.0', 'SE_Event_Query_Utils::get_event_dates_for_range()' );

		$results = SE_Event_Query_Utils::get_event_dates_for_range( (int) $start_date, (int) $end_date );

		// Remove the event dates that are hidden from the calendar or feed.
		return array_filter(
			$results,
			function ( $event_date ) use ( $hide_from_calendar, $hide_from_feed ) {
				return ! $event_date['event_hide_from_calendar'] && ! $event_date['event_hide_from_feed'];
			}
		);
	}

	/**
	 * Get the events dates for a given date.
	 *
	 * @deprecated 2.2.0 Use SE_Event_Query_Utils::get_event_dates_for_range() instead (Returns all results, doesnt exclude hidden events).
	 *
	 * @param string  $date               The date to get the events for.
	 * @param boolean $hide_from_calendar Legacy flag, no longer used in replacement function.
	 * @param boolean $hide_from_feed     Legacy flag, no longer used in replacement function.
	 *
	 * @return array
	 */
	public static function get_event_dates_for_date( $date, $hide_from_calendar = false, $hide_from_feed = false ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		_deprecated_function( __METHOD__, '2.2.0', 'SE_Event_Query_Utils::get_event_dates_for_range()' );

		$date_time = DateTime::createFromFormat( 'Y-m-d H:i:s', $date . ' 00:00:00', wp_timezone() );
		if ( false === $date_time ) {
			return array();
		}
		$results = SE_Event_Query_Utils::get_event_dates_for_range(
			$date_time->setTime( 0, 0, 0 )->getTimestamp(),
			$date_time->setTime( 23, 59, 59 )->getTimestamp()
		);

		// Remove the event dates that are hidden from the calendar or feed.
		return array_filter(
			$results,
			function ( $event_date ) use ( $hide_from_calendar, $hide_from_feed ) {
				return ! $event_date['event_hide_from_calendar'] && ! $event_date['event_hide_from_feed'];
			}
		);
	}

	/**
	 * Map the events dates to the event dates.
	 *
	 * @deprecated 2.2.0 Use SE_Event_Query_Utils::map_events_dates_to_event_dates() instead.
	 *
	 * @param array $events_dates The events dates.
	 *
	 * @return array{event_id: int, event_date_id: int, event_start_date: string, event_end_date: string, event_all_day: bool, event_hide_from_calendar: bool, event_hide_from_feed: bool}
	 */
	public static function map_events_dates_to_event_dates( $events_dates ): array {
		_deprecated_function( __METHOD__, '2.2.0', 'SE_Event_Query_Utils::map_events_dates_to_event_dates()' );
		return SE_Event_Query_Utils::map_events_dates_to_event_dates( $events_dates );
	}

	/**
	 * Delete all event dates for a given event.
	 *
	 * @param integer $event_id The event ID.
	 *
	 * @return void
	 */
	public static function delete_all_event_dates( $event_id ): void {
		// Queried directly rather than via se_event_get_event_dates() so trashed
		// dates are removed too, leaving nothing orphaned behind the event.
		$event_dates = get_posts(
			array(
				'post_type'      => SE_Event_Post_Type::$event_date_post_type,
				'post_status'    => SE_Event_Post_Type::child_date_statuses(),
				'post_parent'    => $event_id,
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		);

		// Iterate over the event dates and delete them.
		foreach ( $event_dates as $event_date_id ) {
			wp_delete_post( $event_date_id, true );
		}
	}

	/**
	 * Clear the event-level date meta.
	 *
	 * Only for callers discarding an event's dates for good. The migration
	 * rebuilds children from se_event_dates, so it must not lose it.
	 *
	 * @param integer $event_id The event ID.
	 *
	 * @return void
	 */
	public static function delete_event_date_meta( $event_id ): void {
		delete_post_meta( $event_id, 'se_event_dates' );
		delete_post_meta( $event_id, 'se_event_date_start' );
		delete_post_meta( $event_id, 'se_event_date_end' );
	}

	/**
	 * Delete a single event date.
	 *
	 * @param integer $event_date_id The event date ID.
	 *
	 * @return void
	 */
	public static function delete_event_date( $event_date_id ): void {
		wp_delete_post( $event_date_id, true );
	}
}
SE_Event_Dates::init();
