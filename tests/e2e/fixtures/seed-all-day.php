<?php
/**
 * Seeder for the All day checkbox e2e spec.
 *
 * Run via: wp eval-file tests/e2e/fixtures/seed-all-day.php [<timezone>]
 *
 * Sets the site's timezone and creates a published event, dated half a year from
 * now so that it is on the other side of a daylight saving change. Echoes its ID.
 * Without a timezone it only restores the default, which is an empty option.
 *
 * @package Simple_Events
 */

update_option( 'timezone_string', $args[0] ?? '' );

if ( empty( $args[0] ) ) {
	return;
}

$event_id = wp_insert_post(
	array(
		'post_type'    => 'se-event',
		'post_status'  => 'publish',
		'post_title'   => 'E2E All Day Same As Site',
		'post_content' => '<!-- wp:simple-events/event-info /-->',
	)
);
$start    = new DateTime( '+182 days 12:00', wp_timezone() );
se_event_create_event_date(
	$event_id,
	array(
		'start_date' => $start->getTimestamp(),
		'end_date'   => $start->getTimestamp() + 3600,
	)
);

echo (int) $event_id;
