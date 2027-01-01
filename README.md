# Simple Events

A simple Gutenberg-first event management plugin that integrates with WooCommerce Box Office.

**If you want to install this plugin**, DON'T DOWNLOAD THIS REPO. You can download the latest stable version from the [releases page](https://github.com/a8cteam51/simple-events/releases)
or just click [here](https://github.com/a8cteam51/simple-events/releases/latest/download/simple-events.zip).

## Dependencies

Simple Events uses [Composer](https://getcomposer.org), a dependency manager for PHP. Visit the official Composer [download instructions](https://getcomposer.org/download/) to install Composer.

Then, run:

```
composer install
```

## Building

Run `npm install` to install all the Node.js dependencies.

Below you will find some information on how to run scripts.

### `npm start`
- Use to compile and run the block in development mode.
- Watches for any changes and reports back any errors in your code.

### `npm run build`
- Use to build production code for your block inside `build` folder.
- Runs once and reports back the gzip file sizes of the produced code.

## Testing

Tests run inside a Dockerized WordPress environment powered by [`@wordpress/env`](https://developer.wordpress.org/block-editor/reference-guides/packages/packages-env/).

### Prerequisites

- Docker must be running
- Dependencies installed (`composer install` && `npm install`)

### Start the test environment

```
npx wp-env start
```

### Run PHP integration tests

```
npm run test:php
```

This executes PHPUnit inside the `tests` WordPress container. Tests live in `tests/phpunit/` and must extend `WP_UnitTestCase`. Test files should end in `Test.php`.

### Stop the test environment

```
npx wp-env stop
```

## Hooks

### Next & Previous Links

**This must be enabled in the `settings` before they are shown.**

> Change the previous link text (defaults to `<< {Event Title}`)
```php
add_filter('se_event_previous_link_text', function( string $link_text, WP_Post $event ) {
	return "Previous Event ({$event->post_title})";
}, 10, 2);
```

> Change the next link text (defaults to `{Event Title} >>`)
```php	
add_filter('se_event_next_link_text', function( string $link_text, WP_Post $event ) {
	return "Next Event ({$event->post_title})";
}, 10, 2);
```

> Change the link text to the calendar if page set in settings, if not set in settings will not show. (defaults to `View Full Calendar`)
```php
add_filter('se_event_calendar_link_text', function( string $link_text ) {
	return "View Full Calendar";
}, 10, 1);
```

### Calendar Rendering

#### Filter day events before calendar markup is built
```php
add_filter( 'simple_events_calendar_day_events', function( array $day_events, DateTime $date, int $start_timestamp, int $end_timestamp ) {
	$unique_events = array();
	$seen_keys     = array();

	foreach ( $day_events as $event ) {
		if ( ! is_object( $event ) || ! isset( $event->ID, $event->event_start_date, $event->event_end_date ) ) {
			$unique_events[] = $event;
			continue;
		}

		$key = implode(
			'|',
			array(
				(string) $event->ID,
				$event->event_start_date instanceof DateTime ? $event->event_start_date->format( 'U' ) : '',
				$event->event_end_date instanceof DateTime ? $event->event_end_date->format( 'U' ) : '',
			)
		);

		if ( isset( $seen_keys[ $key ] ) ) {
			continue;
		}

		$seen_keys[ $key ] = true;
		$unique_events[]   = $event;
	}

	return $unique_events;
}, 10, 4 );
```

### Cron Tasks for Event Start Date

> When the cron task runs to update the event start date to a future date if its passed and future dates exist.

#### How often to check events.
```php
add_filter('se_event_update_query_dates_interval', function( int $interval ) {
	return 'hourly'; // Please use the WP Cron intervals: https://developer.wordpress.org/reference/functions/wp_get_schedules/
}, 10, 1);
```

#### Age of events to check
```php
add_filter('se_event_update_dates_search_range', function( int $age ) {
	return 48 * HOUR_IN_SECONDS; // The number of days to check for events that are older than this.
}, 10, 1);
```

#### Skip event
It is possible to skip and event from being updated by adding a filter to the event.
```php
add_filter('se_event_update_query_dates_skip', function( bool $skip, intget $event ) {
	// Skip the event if it is a specific event.
	if ( $event === 1234 ) {
		return true;
	}

	return $skip;
}, 10, 2);
```

#### Post Update
When an event has been updated, the `se_event_updated_query_dates` is fired.
```php
add_action('se_event_updated_query_dates', function( int $event_id ) {
	// Do something with the event.
}, 10, 2);
```

### Calendar Export

#### Modify export query arguments
```php
add_filter('se_calendar_export_query_args', function( array $args ) {
	// Modify the query arguments for calendar export
	$args['posts_per_page'] = 50; // Export more events
	return $args;
}, 10, 1);
```

#### Modify event location for iCal
```php
add_filter('se_calendar_export_event_location', function( $location_object, int $event_id, array $event_date ) {
	// Modify the location object in iCal export
	// $location_object is an Eluceo\iCal\Domain\ValueObject\Location object
	
	// You can create a new Location object with additional details
	$venue = get_post_meta( $event_id, 'se_event_venue', true );
	$full_address = $location_object->getValue();
	if ( ! empty( $venue ) ) {
		$full_address = $venue . ', ' . $full_address;
	}
	
	return new \Eluceo\iCal\Domain\ValueObject\Location( $full_address );
}, 10, 3);
```

#### Modify individual event in export
```php
add_filter('se_calendar_export_event', function( $event, int $event_id, array $event_date ) {
	// Modify individual event before adding to calendar
	// $event is an Eluceo\iCal\Domain\Entity\Event object
	return $event;
}, 10, 3);
```

#### Modify the calendar object
```php
add_filter('se_calendar_export_calendar', function( $calendar, array $events ) {
	// Modify the calendar object before rendering
	// $calendar is an Eluceo\iCal\Domain\Entity\Calendar object
	return $calendar;
}, 10, 2);
```

#### Modify the raw iCal output
```php
add_filter('se_calendar_export_rendered', function( string $ical_content ) {
	// Modify the final iCal text output before sending
	return $ical_content;
}, 10, 1);
```

### Event Tickets Block

#### Limit the ticket product picker list
The `simple-events/tickets/all` route returns all published ticket products for the block's picker, capped so the cached payload stays a sane size.
```php
add_filter('se_ticket_products_all_limit', function( int $limit ) {
	return 5000; // Default 2000.
}, 10, 1);
```

#### Filter the ticket product picker query
The `WP_Query` arguments behind that route, for sites that need to narrow *which* ticket products the picker offers rather than just how many. Unfiltered, the arguments are unchanged.
```php
add_filter('se_ticket_products_all_query_args', function( array $args ) {
	$args['post__not_in'] = array( 123, 456 );

	return $args;
}, 10, 1);
```
The result is cached site-wide in the `se_ticket_products_all` transient for up to an hour, so a callback whose output varies per user or per request will have one editor's list served to all the others. Overriding `posts_per_page` here defeats the payload bound that `se_ticket_products_all_limit` enforces.

## Extensions

### Featured image with Focal Point
Simple plugin to add a focal point control to the featured post image.

**If you want to use this plugin extension**, you can find it at https://github.com/a8cteam51/bamberg-ua/tree/trunk/mu-plugins/team51-focal-point

Copy the `team51-focal-point` folder to your `mu-plugins` directory.

## Changelog

### 2.4.3

This version needs WordPress 6.7 or later. On an older version, changes to event dates cannot be saved.

- **Security:** the event link label, location, venue and date list are now escaped in block output. A password-protected event shows only its title and dates in the calendar, the calendar export, the REST API, event blocks and the archive until the password is entered. When an event is scheduled, its dates stay hidden until it is published; events scheduled before this update are not changed. Unknown timezones, dates that are not timestamps and malformed calendar requests are handled safely. Sites should update.
- **Saving dates:** changed dates are now saved by every way of saving an event, including Save draft, the keyboard shortcut, autosaves of your own draft and the Code editor, and after logging in again. Saving dates no longer changes the event's status, so private events stay private and contributors can submit events for review. An Event Information block inside another block no longer loses its dates.
- **All-day events:** the All day checkbox uses the event's timezone, all-day events keep their days in the calendar and the calendar export, and multi-day ones expire after their last day.
- **Editor:** times follow daylight saving after switching an event back to "Same as site", and the preview loads for events with many dates.
- **Calendar export:** titles, excerpts and locations are exported as plain text, and a date without an end is exported on its start.
- **Event feeds:** past feeds and date ranges list every event with a matching date, a range includes the whole of its first and last days, and a Query Loop for a category with no events lists none.
- **Calendar block:** month navigation works when a page has more than one calendar, and the next arrow no longer returns to the month on screen.
- **Tickets:** "Empty cart before adding tickets" only empties the cart when the ticket can be added. It now runs after every other check, so a plugin that limits the cart sees it before it is emptied.
- **Updates:** the release zip now contains the plugin's folder, so updating on WordPress 7.2 no longer leaves the plugin inactive.

### 2.4.2

- **Calendar block:** fixed month navigation re-binding its click listeners after a failed request, which doubled the number of requests sent by every further click and stopped day selection working on mobile until the page was reloaded. Each click now sends a single request, however many requests have failed.

### 2.4.1

- **Event Tickets block:** added the `se_ticket_products_all_query_args` filter, so a site can modify the query behind the picker's ticket list and narrow which products are offered rather than only capping how many.

### 2.4.0

- **Event Tickets block:** the "Add existing tickets" picker now loads the whole ticket catalogue in a single request to a new lightweight `simple-events/tickets/all` REST route instead of one request per 25 products, and searching filters client-side with no further requests. Results are cached in a transient that is flushed whenever a product is saved, trashed or deleted, so newly created tickets appear in the picker immediately. Also fixes the picker never including tickets already attached to the event.

### 2.3.0

- **Security:** the `migrate-all-events` REST route, both settings-page ajax handlers and the event-dates sync and read routes now check an appropriate capability, and the ajax handlers check a nonce. Previously they could be reached without one. Sites should update.
- **Event dates:** removing the Event Info block, migrating, or syncing dates no longer destroys data — the 1.0.0 to 2.0.0 migration is idempotent, dates mirror their event's status, and a sync creates and updates before deleting.
- **Archives and calendar:** fixed category filtering and the event-date query cost on archives, incorrect header dates, month flags at year boundaries, date grouping, mobile navigation labels, and events spanning midnight or enclosing the visible grid. Calendar event details are now keyboard accessible.
- **Editor:** fixed changing the timezone discarding every other event setting, "Revert Changes" leaving the wrong timestamps, a failed date fetch silently showing no dates, the Migrate Events button failing on plain permalinks, and lost focus while typing in ticket fields.
- **Internationalisation:** the plugin now loads its text domain and ships a translation template.

### 2.2.0 
- Improves the calendar event query process to reduce the number of queries and improve performance on sites with large numbers of events. Adds customisable colours to the calendars loading skeleton. Fixes a bug where events which are not published can still leak into calendar or next/previous queries.

### 2.1.3

- **Calendar grid alignment:** fixed month grid date placement when WordPress **Week Starts On** is set to Sunday (or any `start_of_week` other than Monday). Dates and events now appear under the correct weekday column.

### 2.1.2

- **Calendar loading UX:** added a loading skeleton while calendar month requests are in flight.
- **Calendar mobile interaction:** fixed day selection logic on mobile breakpoints when themes customize hidden/mobile display rules.
- **Calendar navigation:** added a "Show Months in Order" option for sequential month navigation (defaults to off for existing blocks).

### 2.1.1

- **Loop Event Info block:** added a configurable HTML wrapper element (`div`/`p`/`h1`–`h6`), per-block date and time format overrides, and a query offset control.
- **Query Loop Events:** the block-editor preview now matches the published front-end for every feed order. Previously, with "Newest to Oldest" the editor preview showed the oldest events while the front-end showed the newest.
- Removed a redundant query cache-buster that wrote a timestamp into post content on every change.
- Added Playwright end-to-end tests (run in CI) covering the event-dates save flow, the Query Loop editor/front-end parity, and the Loop Event Info rendering options.
