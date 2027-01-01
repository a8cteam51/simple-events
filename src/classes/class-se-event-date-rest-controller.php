<?php
/**
 * REST API: event dates.
 *
 * @package Simple_Events
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Shows a date only to users who can read its event.
 *
 * The status of the date is not enough: earlier versions published the dates of events that were not.
 *
 * @since 2.4.3
 */
class SE_Event_Date_REST_Controller extends WP_REST_Posts_Controller {

	/**
	 * Get a list of dates.
	 *
	 * Visitors' queries leave the other dates out, so that the totals do not count them.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_items( $request ) {
		if ( current_user_can( 'edit_posts' ) ) {
			return parent::get_items( $request );
		}

		$filter = array( 'SE_Event_Query_Utils', 'filter_event_dates_where' );
		add_filter( 'posts_where', $filter, 10, 2 );
		try {
			return parent::get_items( $request );
		} finally {
			remove_filter( 'posts_where', $filter, 10 );
		}
	}

	/**
	 * Check if a date can be read.
	 *
	 * @param WP_Post $post The date.
	 *
	 * @return boolean
	 */
	public function check_read_permission( $post ) {
		$event = $post->post_parent ? get_post( $post->post_parent ) : null;

		return $event && parent::check_read_permission( $post ) && parent::check_read_permission( $event );
	}
}
