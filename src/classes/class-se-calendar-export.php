<?php
/**
 * Template Loader.
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Eluceo\iCal\Domain\Entity\Event;
use Eluceo\iCal\Domain\Entity\Calendar;
use Eluceo\iCal\Domain\Entity\TimeZone;
use Eluceo\iCal\Domain\ValueObject\Date;
use Eluceo\iCal\Domain\ValueObject\Location;
use Eluceo\iCal\Domain\ValueObject\MultiDay;
use Eluceo\iCal\Domain\ValueObject\TimeSpan;
use Eluceo\iCal\Domain\ValueObject\SingleDay;
use Eluceo\iCal\Domain\ValueObject\UniqueIdentifier;
use Eluceo\iCal\Presentation\Factory\CalendarFactory;
use Eluceo\iCal\Domain\ValueObject\DateTime as ICalDateTime;


/**
 * Template Loader Class.
 */
class SE_Calendar_Export {

	/**
	 * Initialize.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'add_feed' ) );
	}

	/**
	 * Add custom feeds.
	 *
	 * @return void
	 */
	public static function add_feed() {
		$options = get_option( 'se_options' );

		// Bail if the download calendar is disabled.
		if ( isset( $options['disable_download_calendar'] ) ) {
			return;
		}

		$ep = isset( $options['cal_download_endpoint'] ) ? $options['cal_download_endpoint'] : 'calendar';
		add_feed( $ep, array( __CLASS__, 'icalendar' ) );
	}

	/**
	 * Turn HTML into the plain text that calendar apps show.
	 *
	 * @since 2.4.3
	 *
	 * @param string $html The HTML.
	 *
	 * @return string
	 */
	private static function plain_text( string $html ): string {
		$html = preg_replace( '#\s*<br\s*/?>\s*#i', "\n", $html );

		return html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * Build iCal output.
	 *
	 * @return void
	 */
	public static function icalendar() {
		$events   = array();
		$post_id  = false;
		$v_events = array();

		if ( ! empty( $_REQUEST['id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$post_id = intval( $_REQUEST['id'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}

		if ( ! empty( $post_id ) ) {
			// A specific event was asked for. Export it only if it is a published
			// event, and never fall back to exporting every event instead.
			$requested_event = get_post( $post_id );

			if ( $requested_event
				&& SE_Event_Post_Type::$post_type === $requested_event->post_type
				&& 'publish' === $requested_event->post_status
			) {
				$events[] = $post_id;
			}
		} else {
			// No specific event requested, so export the most recent published ones.
			$events_query_args = array(
				'post_type'      => SE_Event_Post_Type::$post_type,
				'post_status'    => 'publish',
				'posts_per_page' => 10,
				'fields'         => 'ids',
			);

			$events = get_posts( apply_filters( 'se_calendar_export_query_args', $events_query_args ) );
		}

		// Get dates.
		if ( ! empty( $events ) ) {
			foreach ( $events as $event_id ) {
				$event_dates = se_event_get_event_dates( $event_id );

				foreach ( $event_dates as $event_date ) {
					// If the date is hidden from the calendar, skip it.
					if ( true === (bool) $event_date['hide_from_calendar'] ) {
						continue;
					}

					if ( empty( $event_date['start_date'] ) || ! is_numeric( $event_date['start_date'] ) ) {
						continue;
					}

					// Without a usable end, use the start, as the calendar does.
					$start_timestamp = (int) $event_date['start_date'];
					$end_timestamp   = is_numeric( $event_date['end_date'] ) ? max( $start_timestamp, (int) $event_date['end_date'] ) : $start_timestamp;

					// Timed events are exported in UTC, so this only decides the days of an all-day event.
					$timezone   = se_get_all_day_timezone( $event_id, $start_timestamp );
					$date_start = ( new \DateTimeImmutable( 'now', $timezone ) )->setTimestamp( $start_timestamp );
					$date_end   = ( new \DateTimeImmutable( 'now', $timezone ) )->setTimestamp( $end_timestamp );

					// Set the start and end as UTC.
					$start_utc = $date_start->setTimezone( new \DateTimeZone( 'UTC' ) );
					$end_utc   = $date_end->setTimezone( new \DateTimeZone( 'UTC' ) );

					// Build the occurrence to match old semantics:
					$same_day   = $date_start->format( 'Y-m-d' ) === $date_end->format( 'Y-m-d' );
					$is_all_day = filter_var( $event_date['all_day'], FILTER_VALIDATE_BOOLEAN );

					if ( ! $is_all_day ) {
						$occurrence = new TimeSpan(
							new ICalDateTime( $start_utc, true ),
							new ICalDateTime( $end_utc, true )
						);
					} elseif ( $same_day ) {
						$occurrence = new SingleDay( new Date( $date_start ) );
					} else {
						// The last day is included: the library adds the extra day that the format needs.
						$occurrence = new MultiDay( new Date( $date_start ), new Date( $date_end ) );
					}

					// Create the event, with a unique but reproducible ID.
					$uid   = md5( get_site_url() . '_' . $event_id . '_' . $event_date['start_date'] . '_' . $event_date['end_date'] );
					$event = ( new Event( new UniqueIdentifier( $uid ) ) )
						->setOccurrence( $occurrence )
						->setSummary( self::plain_text( get_the_title( $event_id ) ) )
						->setDescription( self::plain_text( get_the_excerpt( $event_id ) ) );

					// Ensure we're working with a boolean.
					$event_date['all_day'] = filter_var( $event_date['all_day'], FILTER_VALIDATE_BOOLEAN );

					// Get the event location from the post meta.
					$location = get_post_meta( $event_id, 'se_event_location', true );
					if ( ! empty( $location ) && ! post_password_required( $event_id ) ) {
						$location_object = new Location( self::plain_text( $location ) );
						$location_object = apply_filters( 'se_calendar_export_event_location', $location_object, $event_id, $event_date );
						$event->setLocation( $location_object );
					}

					// Allow 3rd parties to modify the event.
					$event = apply_filters( 'se_calendar_export_event', $event, $event_id, $event_date );

					$v_events[] = $event;
				}
			}
		}
		// Create the calendar.
		$calendar = new Calendar( $v_events );
		$calendar->addTimeZone( new TimeZone( 'UTC' ) );

		// Allow 3rd parties to modify the calendar.
		$calendar = apply_filters( 'se_calendar_export_calendar', $calendar );

		// Create the presenter.
		$calendar_presenter = new CalendarFactory();

		header( 'Content-Type: text/calendar; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="cal.ics"' );

		$renderable = (string) $calendar_presenter->createCalendar( $calendar );

		// Allow 3rd parties to modify the output.
		$renderable = apply_filters( 'se_calendar_export_rendered', $renderable );

		echo $renderable; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}
}

SE_Calendar_Export::init();
