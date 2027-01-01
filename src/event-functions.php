<?php

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Get tickets attached to event.
 *
 * @param integer $event_id Event id.
 *
 * @return array|void
 */
function se_event_get_tickets( $event_id ) {
	$event = get_post( $event_id );

	if ( ! $event ) {
		return;
	}

	$products = array();

	// Parse blocks and get selected tickets.
	$blocks = parse_blocks( $event->post_content );

	foreach ( $blocks as $block ) {
		if ( 'simple-events/event-tickets' === $block['blockName'] ) {
			if ( ! empty( $block['attrs'] ) && ! empty( $block['attrs']['selected'] ) ) {
				$products = $block['attrs']['selected'];
				break;
			}
		}
	}

	// Validate ids.
	foreach ( $products as $key => $product ) {
		if ( ! wc_box_office_is_product_ticket( $product ) ) {
			unset( $products[ $key ] );
		}
	}

	return $products;
}

/**
 * Get tickets attached to event.
 *
 * @param integer $event_id Event id.
 *
 * @return mixed
 */
function se_event_get_ticket_prices( $event_id ) {
	$prices = array();

	$tickets = se_event_get_tickets( $event_id );

	if ( ! empty( $tickets ) ) {
		// Get prices.
		foreach ( $tickets as $ticket ) {
			$ticket = wc_get_product( $ticket );

			if ( ! $ticket ) {
				continue;
			}

			$prices[] = $ticket->get_price();
		}
	}

	// Sort prices.
	sort( $prices );

	if ( ! empty( $prices ) ) {
		return $prices;
	}

	return false;
}

/**
 * Get ticket stock for an event.
 *
 * @param integer $event_id Event id.
 *
 * @return mixed
 */
function se_event_get_tickets_stock( $event_id ) {
	$stock_total = 0;

	// Get ticket products.
	$tickets = se_event_get_tickets( $event_id );

	if ( ! empty( $tickets ) ) {
		foreach ( $tickets as $ticket ) {
			$ticket = wc_get_product( $ticket );

			if ( ! $ticket ) {
				continue;
			}

			$stock = ( $ticket->managing_stock() ? $ticket->get_stock_quantity() : false );

			if ( $stock && $stock > 0 ) {
				$stock_total += $stock;
			}
		}
	}

	if ( $stock_total < 1 ) {
		return false;
	}

	return $stock_total;
}

/**
 * Get event dates.
 *
 * @param integer $event_id    Event id.
 * @param array   $event_dates Event dates, not used.
 *
 * @deprecated 2.0.0 Please use the new se_event_get_event_dates() instead.
 *
 * @return array<int, array{datetime_start:int, datetime_end:int, all_day:boolean}> Event dates.
 */
function se_event_get_dates( $event_id, $event_dates = null ) { // phpcs:ignore

	// Get dates in new format.
	$dates = se_event_get_event_dates( $event_id );

	// Map to old format.
	$dates = array_map(
		function ( $date ) {
			return array(
				'datetime_start' => $date['start_date'],
				'datetime_end'   => $date['end_date'],
				'all_day'        => $date['all_day'],
			);
		},
		$dates
	);

	return apply_filters(
		'se_event_get_dates',
		$dates,
		$event_id
	);
}

/**
 * Gets only the future event dates in a formatted string.
 *
 * Please note in the original function we never actually used the time_only and date_only parameters.
 * The inner call chain was as both to null.
 *
 * @param integer      $event_id      Event id.
 * @param integer|null $event_date_id Event date id.
 * @param boolean      $date_only     Whether to return only the date.
 * @param boolean      $time_only     Whether to return only the time.
 * @param array        $event_dates   Event dates.
 * @param string       $date_format   Optional date format override. Empty string uses the site default.
 * @param string       $time_format   Optional time format override. Empty string uses the site default.
 *
 * @return string
 */
function se_event_get_future_dates( $event_id, $event_date_id = null, $date_only = false, $time_only = false, $event_dates = null, $date_format = '', $time_format = '' ) {
	$date_display_formatter = new SE_Date_Display_Formatter( $event_id );
	$now                    = SE_Calendar::get_instance()->create_date_time( 'now' )->format( 'U' );

	// If dateonly is true, we need to return the date only.
	if ( $date_only ) {
		$date_display_formatter->set_date_only( true );
	} elseif ( $time_only ) {
		$date_display_formatter->set_time_only( true );
	}

	if ( '' !== $date_format ) {
		$date_display_formatter->set_date_format( $date_format );
	}
	if ( '' !== $time_format ) {
		$date_display_formatter->set_time_format( $time_format );
	}

	// If we dont have any dates.
	if ( ! $event_dates ) {
		$event_dates = se_event_get_event_dates( $event_id );
	}

	// Filter out only the current event date, if set.
	if ( se_event_treat_each_date_as_own_event() && $event_date_id ) {
		$event_dates = array_filter(
			$event_dates,
			function ( $date ) use ( $event_date_id ) {
				return $date['id'] === $event_date_id;
			}
		);
	}

	// Filter out dates that have fully passed.
	// Use end_date if it exists and hasn't passed, otherwise fall back to start_date.
	$event_dates = array_filter(
		$event_dates,
		function ( $date ) use ( $now ) {
			$compare_date = ! empty( $date['end_date'] ) ? $date['end_date'] : $date['start_date'];
			return $compare_date > $now;
		}
	);

	// If we have no dates, return an empty string.
	if ( empty( $event_dates ) ) {
		return '';
	}

	return $date_display_formatter->format_dates( $event_dates );
}

/**
 * Gets only the past event dates in a formatted string.
 *
 * @param integer      $event_id      Event id.
 * @param integer|null $event_date_id Event date id.
 * @param boolean      $date_only     Whether to return only the date.
 * @param boolean      $time_only     Whether to return only the time.
 * @param array        $event_dates   Event dates.
 * @param string       $date_format   Optional date format override. Empty string uses the site default.
 * @param string       $time_format   Optional time format override. Empty string uses the site default.
 *
 * @return string
 */
function se_event_get_past_dates( $event_id, $event_date_id = null, $date_only = false, $time_only = false, $event_dates = null, $date_format = '', $time_format = '' ) {

	// Match the se_event_get_future_dates but for past dates
	$date_display_formatter = new SE_Date_Display_Formatter( $event_id );
	$now                    = SE_Calendar::get_instance()->create_date_time( 'now' )->format( 'U' );

	if ( $date_only ) {
		$date_display_formatter->set_date_only( true );
	} elseif ( $time_only ) {
		$date_display_formatter->set_time_only( true );
	}

	if ( '' !== $date_format ) {
		$date_display_formatter->set_date_format( $date_format );
	}
	if ( '' !== $time_format ) {
		$date_display_formatter->set_time_format( $time_format );
	}

	// If we dont have any dates.
	if ( ! $event_dates ) {
		$event_dates = se_event_get_event_dates( $event_id );
	}

	// Filter out only the current event date, if set.
	if ( se_event_treat_each_date_as_own_event() && $event_date_id ) {
		$event_dates = array_filter(
			$event_dates,
			function ( $date ) use ( $event_date_id ) {
				return $date['id'] === $event_date_id;
			}
		);
	}

	// Filter out any dates that are in the past. (start and end)
	$event_dates = array_filter(
		$event_dates,
		function ( $date ) use ( $now ) {
			return $date['start_date'] < $now && $date['end_date'] < $now;
		}
	);

	// If we have no dates, return an empty string.
	if ( empty( $event_dates ) ) {
		return '';
	}

	return $date_display_formatter->format_dates( $event_dates );
}

/**
 * Get the event dates in a formatted string.
 *
 * @param integer      $event_id      Event id.
 * @param integer|null $event_date_id Event date id.
 * @param boolean      $date_only     Whether to return only the date.
 * @param boolean      $time_only     Whether to return only the time.
 * @param array        $event_dates   Event dates.
 * @param string       $date_format   Optional date format override. Empty string uses the site default.
 * @param string       $time_format   Optional time format override. Empty string uses the site default.
 *
 * @return string
 */
function se_event_get_formatted_dates( $event_id, $event_date_id = null, $date_only = false, $time_only = false, $event_dates = null, $date_format = '', $time_format = '' ) {

	$date_display_formatter = new SE_Date_Display_Formatter( $event_id );

	// if we dont have any dates.
	if ( ! $event_dates ) {
		$event_dates = se_event_get_event_dates( $event_id );
	}
	// Filter out only the current event date, if set.
	if ( se_event_treat_each_date_as_own_event() && $event_date_id ) {
		$event_dates = array_filter(
			$event_dates,
			function ( $date ) use ( $event_date_id ) {
				return $date['id'] === $event_date_id;
			}
		);
	}

	if ( ! $event_dates ) {
		return '';
	}

	if ( $date_only ) {
		$date_display_formatter->set_date_only( true );
	} elseif ( $time_only ) {
		$date_display_formatter->set_time_only( true );
	}

	if ( '' !== $date_format ) {
		$date_display_formatter->set_date_format( $date_format );
	}
	if ( '' !== $time_format ) {
		$date_display_formatter->set_time_format( $time_format );
	}

	return $date_display_formatter->format_dates( $event_dates );
}

/**
 * Formats the dates for the event.
 *
 * @param array<int, array{start_date: integer, end_date: integer, all_day:boolean}> $event_dates      Event dates.
 * @param string                                                                     $timezone         Timezone.
 * @param mixed                                                                      $hide_end_time    If we should hide the end time.
 * @param mixed                                                                      $hide_start_time  If we should hide the start time.
 * @param mixed                                                                      $display_timezone If we should display the timezone.
 * @param mixed                                                                      $date_only        If we should only show the date.
 * @param mixed                                                                      $time_only        If we should only show the time.
 *
 * @return string
 *
 * @deprecated 2.0.0
 */
function se_event_format_dates( $event_dates, $timezone, $hide_end_time, $hide_start_time, $display_timezone, $date_only, $time_only ) {
	// Add _deprecated_function, suggest they use the new dateFormatter class instead.
	_deprecated_function( __FUNCTION__, 'Please use the new dateFormatter class instead.', '2.0.0' );

	// Attempt to get the event date id from url.
	$event_date_id = se_template_get_event_date_id();

	$dates_count = is_array( $event_dates ) ? count( $event_dates ) : 1;

	if ( ! empty( $event_timezone ) ) {
		$timezone = new DateTimeZone( $event_timezone );
	} else {
		$timezone = wp_timezone();
	}

	$timezone_date = new DateTime( '', $timezone );
	$timezone_abbr = $timezone_date->format( 'T' );

	// Begin output as a list if the count is more than 1.
	$dates_output = ( $dates_count > 1 ) ? '<ul>' : '';

	// Get the start and end times from the first date.
	// Assume all start and end times are the same until proven otherwise.
	$event_time_start = wp_date( get_option( 'time_format' ), $event_dates[0]['start_date'], $timezone );
	$event_time_end   = wp_date( get_option( 'time_format' ), $event_dates[0]['end_date'], $timezone );
	$same_times       = ( 1 < $dates_count ) ? true : false;

	// Loop over each available event date.
	foreach ( $event_dates as $date ) {
		$opening_li = $date['id'] === $event_date_id ? '<li class="active" style="text-decoration: underline;">' : '<li>';

		// Check if start and end times are on the same day.
		$same_day = wp_date( 'Y-m-d', $date['start_date'], $timezone ) === wp_date( 'Y-m-d', $date['end_date'], $timezone );

		// Get start and end times.
		$time_start = ( $hide_start_time ) ? '' : wp_date( get_option( 'time_format' ), $date['start_date'], $timezone );
		$time_end   = ( $hide_end_time ) ? '' : wp_date( get_option( 'time_format' ), $date['end_date'], $timezone );

		$time_separator = ( 1 === (int) $hide_start_time ) ? '' : '&ndash;';

		// Invalidate same times if the start or end times don't match.
		if ( $same_times && ( $time_start !== $event_time_start || $time_end !== $event_time_end ) ) {
			$same_times = false;
		}

		// Ensure we're working with a boolean.
		$date['all_day'] = array_key_exists( 'all_day', $date ) ? filter_var( $date['all_day'], FILTER_VALIDATE_BOOLEAN ) : false;

		// Start the output string.
		$single_date_output = wp_date( get_option( 'date_format' ), $date['start_date'], $timezone );

		// Return early if we only want the date.
		if ( $date_only ) {
			$end_date         = wp_date( get_option( 'date_format' ), $date['end_date'], $timezone );
			$date_only_output = ( $same_day ) ? $single_date_output : $single_date_output . ' &ndash; ' . $end_date;
			$dates_output    .= ( $dates_count > 1 ) ? $opening_li . $date_only_output . '</li>' : $date_only_output;
			continue;
		}

		// Return early if we only want the time.
		if ( $time_only ) {
			$time          = sprintf( '%s %s %s', $time_start, $time_separator, $time_end );
			$dates_output .= ( $dates_count > 1 ) ? $opening_li . $time . '</li>' : $time;
			continue;
		}

		if ( ! $same_day ) {

			// If the event doesn't start and finish on the same day.
			$single_date_output .= sprintf(
				' %s &ndash; %s %s',
				$time_start,
				wp_date( get_option( 'date_format' ), $date['end_date'], $timezone ),
				$time_end
			);
		} elseif ( false === $date['all_day'] && $time_start !== $time_end ) {

			// Else if the event isn't all day, and the start and end times are different.
			$single_date_output .= sprintf( ' %s %s %s', $time_start, $time_separator, $time_end );
		}

		// Display timezone only after the first date.
		if ( $display_timezone && $date === $event_dates[0] ) {
			$single_date_output .= ' (' . $timezone_abbr . ')';
		}

		// Return output for this date.
		$dates_output .= ( $dates_count > 1 ) ? $opening_li . $single_date_output . '</li>' : $single_date_output;
	}

	// Overwrite output if all start and end times are the same and "Group event dates with matching times" otpion is selected.
	$display_grouped = filter_var( get_post_meta( get_the_ID(), 'se_event_display_grouped', true ), FILTER_VALIDATE_BOOLEAN );

	if ( $same_times && $display_grouped ) {
		$event_date_start = wp_date( get_option( 'date_format' ), $event_dates[0]['datetime_start'], $timezone );
		$event_date_end   = wp_date( get_option( 'date_format' ), $event_dates[ $dates_count - 1 ]['datetime_start'], $timezone );

		$dates_output = ( $dates_count > 1 ) ? '<ul><li>' : '';

		$event_time_end = ( $hide_end_time ) ? '' : ' &ndash; ' . $event_time_end;

		// Don't display time if it's an all day event.
		if ( $date['all_day'] ) {
			$dates_output .= sprintf( ' %s &ndash; %s', $event_date_start, $event_date_end );
		} else {
			$dates_output .= sprintf( ' %s &ndash; %s %s %s', $event_date_start, $event_date_end, $event_time_start, $event_time_end );
		}

		if ( $display_timezone ) {
			$dates_output .= ' (' . $timezone_abbr . ')';
		}

		$dates_output .= ( $dates_count > 1 ) ? '</li>' : '';
	}

	$dates_output .= ( $dates_count > 1 ) ? '</ul>' : '';

	return $dates_output;
}

/**
 * Get event title.
 *
 * @param integer $event_id Event id.
 *
 * @return mixed
 */
function se_event_get_title( $event_id ) {
	return get_the_title( $event_id );
}

/**
 * Get event location.
 *
 * @param integer $event_id Event id.
 *
 * @return mixed
 */
function se_event_get_location( $event_id ) {
	$event_location = get_post_meta( $event_id, 'se_event_location', true );

	if ( ! empty( $event_location ) ) {
		return $event_location;
	}

	return false;
}

/**
 * Get event venue.
 *
 * @param integer $event_id Event id.
 *
 * @return mixed
 */
function se_event_get_venue( $event_id ) {
	$event_venue = get_post_meta( $event_id, 'se_event_venue', true );

	if ( ! empty( $event_venue ) ) {
		return $event_venue;
	}

	return false;
}

/**
 * Whether or not an event is past its date.
 *
 * @param integer $event_id Event id.
 *
 * @return boolean
 */
function se_event_is_expired( $event_id ) {
	$event_dates = se_event_get_event_dates( $event_id );

	$latest_date = null;
	foreach ( $event_dates as $date ) {
		// Get the end date.
		$end_date = $date['end_date'];

		// An all-day event lasts until the end of its last day.
		if ( $date['all_day'] ) {
			$last_day = se_create_date_time_from_timestamp( max( (int) $date['start_date'], (int) $end_date ), se_get_all_day_timezone( $event_id, $date['start_date'] ) );
			$end_date = $last_day->setTime( 23, 59, 59 )->getTimestamp();
		}

		// If the end date is greater than the latest date, set it.
		if ( $end_date > $latest_date ) {
			$latest_date = $end_date;
		}
	}

	if ( null === $latest_date ) {
		return false;
	}

	return $latest_date < SE_Calendar::get_instance()->create_date_time( 'now' )->format( 'U' );
}

/**
 * Gets the calendar event link.
 *
 * @param integer      $event_id      Event id.
 * @param integer|null $event_date_id Event date id.
 *
 * @return string
 */
function se_event_get_calendar_link( $event_id, $event_date_id = null ) {
	// Set the link.
	$external_link      = esc_url( get_post_meta( $event_id, 'se_event_external_link', true ) );
	$open_external_link = (bool) get_post_meta( $event_id, 'se_open_external_link', true );

	// A protected event always links to its own page, which asks for the password.
	if ( $external_link && $open_external_link && ! post_password_required( $event_id ) ) {
		return $external_link;
	}

	$permalink = get_the_permalink( $event_id );

	// Either add ?se-date=7424 or append &se-date=7424 if permalink has ?
	if ( $event_date_id ) {
		$permalink .= sprintf(
			'%sse-date=%s',
			( strpos( $permalink, '?' ) !== false ) ? '&' : '?',
			esc_attr( $event_date_id )
		);
	}

	return $permalink;
}

/**
 * Checks if the next and previous links should be shown.
 *
 * @return boolean
 */
function se_event_show_next_previous(): bool {
	$options = (array) get_option( 'se_options', array() );

	// If is not set, return as false.
	if ( ! array_key_exists( 'show_next_prev_links', $options ) ) {
		return false;
	}

	return 'on' === $options['show_next_prev_links'];
}

/**
 * Gets the link to the calendar page if set.
 *
 * @return string|null
 */
function se_event_get_calendar_page_link(): ?string {
	$options = (array) get_option( 'se_options', array() );

	// If is not set, return as false.
	if ( ! array_key_exists( 'calendar_page', $options ) ) {
		return null;
	}

	return get_permalink( $options['calendar_page'] ) ?: null; //phpcs:ignore Universal.Operators.DisallowShortTernary.Found
}

/**
 * Checks if the event links are shown above or below the content.
 *
 * After is the default.
 *
 * @return boolean
 */
function se_event_show_links_above_content(): bool {
	$options = (array) get_option( 'se_options', array() );

	// If is not set, return as false.
	if ( ! array_key_exists( 'show_links_above_content', $options ) ) {
		return false;
	}

	return 'after' === $options['show_links_above_content'];
}

/**
 * Updates an event start and end meta dates.
 * This will ensure that the start and end dates will not be in the past.
 *
 * This is for legacy reasons only.
 *
 * @param integer $event_id Event id.
 *
 * @return void
 */
function se_event_update_event_query_dates( $event_id ) {
	$now         = SE_Calendar::get_instance()->create_date_time( 'now' )->format( 'U' );
	$event_dates = get_post_meta( $event_id, 'se_event_dates', true );

	$start_date = null;
	$end_date   = null;

	foreach ( $event_dates as $key => $date ) {
		// If the end date has passed, continue.
		if ( $date['datetime_end'] < $now ) {
			continue;
		}

		// If we have no start date, or this date is later, set it.
		if ( null === $start_date || $date['datetime_start'] < $start_date ) {
			$start_date = $date['datetime_start'];
		}
		// If we have no end date, or this date is later, set it.
		if ( null === $end_date || $date['datetime_end'] > $end_date ) {
			$end_date = $date['datetime_end'];
		}
	}

	// If we have no start date, but we have dates, set to the earliest.
	if ( null === $start_date && ! empty( $event_dates ) ) {
		$all_start_dates = wp_list_pluck( $event_dates, 'datetime_start' );
		$start_date      = max( $all_start_dates );
	}
	// If we have no end date, but we have dates, set to the latest.
	if ( null === $end_date && ! empty( $event_dates ) ) {
		// Get the latest end date.
		$all_end_dates = wp_list_pluck( $event_dates, 'datetime_end' );
		$end_date      = max( $all_end_dates ); // latest end
	}

	// If we have a start date, set it.
	if ( null !== $start_date ) {
		update_post_meta( $event_id, 'se_event_date_start', esc_attr( $start_date ) );
	}

	// If we have an end date, set it.
	if ( null !== $end_date ) {
		update_post_meta( $event_id, 'se_event_date_end', esc_attr( $end_date ) );
	}
}

	/**
	 * Create event date.
	 *
	 * @param integer                                                                                                                  $event_id    Event id.
	 * @param array{ start_date: integer, end_date: integer, all_day: boolean, hide_from_calendar: boolean, hide_from_feed: boolean, } $event_dates Event dates.
	 *
	 * @return \WP_Post|null
	 */
function se_event_create_event_date( $event_id, $event_dates ) {
	$default_args = array(
		'start_date'         => 0,
		'end_date'           => 0,
		'all_day'            => false,
		'hide_from_calendar' => false,
		'hide_from_feed'     => false,
	);
	// Merge the default args with the provided event dates.
	$event_dates = wp_parse_args( $event_dates, $default_args );
	// Validate the event dates, start date should be a timestamp and end date should be a timestamp.
	if ( ! is_numeric( $event_dates['start_date'] ) ) {
		return null;
	}

	// Validate parent event exists
	if ( ! get_post( $event_id ) ) {
		return null;
	}

	// Dates mirror their event's status, so a draft or private event never has
	// publicly published dates. auto-draft is not a status a date should hold,
	// and WordPress would publish a scheduled date at once.
	$event_status = get_post_status( $event_id );
	if ( ! $event_status || in_array( $event_status, array( 'auto-draft', 'future' ), true ) ) {
		$event_status = 'draft';
	}

	// Create the event date post.
	$event_date_post = array(
		'post_title'   => sprintf(
			// translators: 1: Event title, 2: Formatted date
			__( '%1$s - %2$s', 'simple-events' ),
			get_the_title( $event_id ),
			wp_date( get_option( 'date_format' ), $event_dates['start_date'] )
		),
		'post_content' => '',
		'post_status'  => $event_status,
		'post_type'    => SE_Event_Post_Type::$event_date_post_type,
		'post_parent'  => $event_id,
	);

	// Insert the post into the database.
	$event_date_id = wp_insert_post( $event_date_post );

	if ( is_wp_error( $event_date_id ) || ! $event_date_id ) {
		return null; // Failed to create the event date.
	}

	// Update the post meta for the event date.
	update_post_meta( $event_date_id, 'se_event_date_start', esc_attr( $event_dates['start_date'] ) );
	update_post_meta( $event_date_id, 'se_event_date_end', esc_attr( $event_dates['end_date'] ) );
	update_post_meta( $event_date_id, 'se_event_all_day', boolval( $event_dates['all_day'] ) );
	update_post_meta( $event_date_id, 'se_event_hide_from_calendar', boolval( $event_dates['hide_from_calendar'] ) );
	update_post_meta( $event_date_id, 'se_event_hide_from_feed', boolval( $event_dates['hide_from_feed'] ) );

	return get_post( $event_date_id );
}

/**
 * Get the dates for an event.
 *
 * @param integer $event_id Event id.
 *
 * @return array{
 *  start_date: integer,
 *  end_date: integer,
 * all_day: boolean,
 * hide_from_calendar: boolean,
 * hide_from_feed: boolean,
 * }[]
 *
 * @throws \Exception If the event ID is invalid or if the event dates cannot be retrieved.
 *
 * @since 2.0.0
 */
function se_event_get_event_dates( $event_id ): array {
	if ( ! is_numeric( $event_id ) || $event_id <= 0 ) {
		throw new \Exception( esc_html( __( 'Invalid event ID provided.', 'simple-events' ) ) );
	}

	// Dates mirror their event's status, so returning every status here returns
	// the event's own dates — a draft event in the editor included. Public
	// visibility is the caller's job, not this function's.
	$event_dates = get_posts(
		array(
			'post_type'      => SE_Event_Post_Type::$event_date_post_type,
			'post_status'    => array( 'publish', 'pending', 'draft', 'future', 'private' ),
			'posts_per_page' => -1,
			'post_parent'    => $event_id,
			'fields'         => 'ids',
		)
	);

	// One query for every date's meta, rather than one per date below.
	if ( ! empty( $event_dates ) ) {
		update_meta_cache( 'post', $event_dates );
	}

	// Map with meta.
	$dates = array_map(
		function ( $date_id ) {
			$start_date         = get_post_meta( $date_id, 'se_event_date_start', true );
			$end_date           = get_post_meta( $date_id, 'se_event_date_end', true );
			$all_day            = get_post_meta( $date_id, 'se_event_all_day', true );
			$hide_from_calendar = get_post_meta( $date_id, 'se_event_hide_from_calendar', true );
			$hide_from_feed     = get_post_meta( $date_id, 'se_event_hide_from_feed', true );

			return array(
				'id'                 => $date_id,
				'start_date'         => esc_attr( $start_date ),
				'end_date'           => esc_attr( $end_date ),
				'all_day'            => boolval( $all_day ),
				'hide_from_calendar' => '' === $hide_from_calendar ? false : boolval( $hide_from_calendar ),
				'hide_from_feed'     => '' === $hide_from_feed ? false : boolval( $hide_from_feed ),
			);
		},
		$event_dates
	);

	return apply_filters( 'se_event_get_event_dates', $dates, $event_id );
}

/**
 * Create a DateTime object from a timestamp, with an optional timezone.
 *
 * @param mixed       $timestamp The Unix timestamp to create the DateTime object from.
 * @param string|null $timezone  The timezone to be used, or null to use the site timezone.
 *
 * @return DateTime The created DateTime object.
 */
function se_create_date_time_from_timestamp( $timestamp, $timezone = null ): DateTime {
	// If we have a timezone instance, get its name.
	if ( $timezone instanceof DateTimeZone ) {
		$timezone = $timezone->getName();
	}

	// If we still dont have a string or its empty, use the site timezone.
	if ( ! is_string( $timezone ) || empty( $timezone ) ) {
		$timezone = null;
	}

	/**
	 * If no timezone is passed, use the site timezone
	 */
	if ( null === $timezone ) {
		$timezone = wp_timezone_string();
	}

	try {
		$date_time_object = new DateTime( 'now', new DateTimeZone( $timezone ) );
	} catch ( Exception $e ) {
		$date_time_object = new DateTime();
		// todo handle exception
	}

	return $date_time_object->setTimestamp( (int) $timestamp );
}

/**
 * Get a timezone object, falling back to the site's timezone if the name is empty or unknown.
 *
 * @since 2.4.3
 *
 * @param mixed $timezone The timezone name.
 *
 * @return DateTimeZone
 */
function se_get_timezone( $timezone ): DateTimeZone {
	if ( ! is_string( $timezone ) || '' === $timezone ) {
		return wp_timezone();
	}

	try {
		return new DateTimeZone( $timezone );
	} catch ( Throwable $e ) {
		return wp_timezone();
	}
}

/**
 * Get the timezone whose days an all-day date covers.
 *
 * This is the event's timezone. Before 2.4.3 the editor saved the site's days
 * for every event, so a date that only starts at midnight there uses the site's.
 *
 * @since 2.4.3
 *
 * @param integer $event_id   The event.
 * @param mixed   $start_date The start of the date, as a timestamp.
 *
 * @return DateTimeZone
 */
function se_get_all_day_timezone( $event_id, $start_date ): DateTimeZone {
	$timezone           = se_get_timezone( get_post_meta( $event_id, 'se_event_timezone', true ) );
	$starts_at_midnight = static function ( DateTimeZone $zone ) use ( $start_date ): bool {
		return '00:00:00' === wp_date( 'H:i:s', (int) $start_date, $zone );
	};

	return ! $starts_at_midnight( $timezone ) && $starts_at_midnight( wp_timezone() ) ? wp_timezone() : $timezone;
}

/**
 * Checks if the settings are defined to treat each date as an own event.
 *
 * @return boolean
 */
function se_event_treat_each_date_as_own_event(): bool {
	$settings = get_option( 'se_options' );
	return is_array( $settings )
		&& array_key_exists( 'treat_each_date_as_own_event', $settings )
		&& 'on' === $settings['treat_each_date_as_own_event'];
}
