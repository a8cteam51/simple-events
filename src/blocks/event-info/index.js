/* global lodash, ajaxurl */
/**
 * Event Info Block
 *
 * Gutenberg block for managing event date, time, location, and venue information.
 * Provides an interface for adding multiple event dates with timezone support,
 * venue and location details, external links, and calendar integration options.
 *
 * @package SimpleEvents
 * @since   1.0.0
 */

import './editor.scss';

import moment from 'moment';
import { clone, cloneDeep, isEqual, sortBy, head, last, pull } from 'lodash';
import { __ } from '@wordpress/i18n';
import { registerBlockType } from '@wordpress/blocks';
import { Fragment, useState, useEffect } from '@wordpress/element';
import {
	PanelRow,
	Placeholder,

	Button,
	TextControl,
	Toolbar,
	Disabled,
	Notice,
	CheckboxControl,
	ComboboxControl,
	PanelBody,
	ToggleControl,
} from '@wordpress/components';
import ServerSideRender from '@wordpress/server-side-render';
import { getSettings } from '@wordpress/date';
import {
	BlockControls,
	InspectorControls,
	useBlockProps,
} from '@wordpress/block-editor';
import { useEntityProp } from '@wordpress/core-data';
import { addFilter, applyFiltersAsync } from '@wordpress/hooks';

// Import date utilities
import {

	TIMEZONE,
	TIMEZONE_NAME,
	TIMEZONES,

} from './date-utils';

import apiFetch from '@wordpress/api-fetch';

import { dateManager, isSameDate } from './event-manager';

// Import the new DateTimeGroup component as DateTimeGroupNew
import DateTimeGroupNew from './components/DateTimeGroup';

const DATE_SETTINGS = getSettings(); // Still needed for timeFormat

/**
 * Fetches event dates from the custom REST API endpoint.
 *
 * Retrieves all event dates associated with the current post via the
 * Simple Events REST API. Returns an empty array if no post ID is found.
 *
 * @since 2.0.0
 *
 * @return {Promise<Array>} Promise that resolves to an array of event date objects.
 */
export const getEventDatePosts = () => {
	// Get the current post id.
	const postId = window?.wp?.data?.select('core/editor')?.getCurrentPostId();
	if (!postId) {
		// Return an empty array if no post id is found.
		return Promise.resolve([]);
	}

	// simple-events/event-dates/{event}
	// Let the rejection through. Returning [] here made a failed read
	// indistinguishable from an event that genuinely has no dates.
	return apiFetch({ path: '/simple-events/event-dates/' + postId }).catch((error) => {
		// Spell out what came back — logging the object alone prints "Object".
		console.error(
			'Simple Events: could not load event dates for post ' + postId + ' — ' +
			[error?.data?.status, error?.code, error?.message]
				.filter(Boolean)
				.join(' | ')
		);
		throw error;
	});

};

/**
 * Saves event dates to the custom REST API endpoint.
 *
 * Sends event dates to the server for persistence via the Simple Events
 * REST API sync endpoint. Displays success/error notifications and optionally
 * refreshes the date manager instance with updated data.
 *
 * @since 2.0.0
 *
 * @param {Array}       dates               Array of event date objects to save.
 * @param {Object|null} dateManagerInstance Optional date manager instance to refresh after save.
 * @param {string}      [timezone]          The event's timezone, when it has changed.
 * @param {boolean}     isAutosave          Whether this is part of an autosave.
 * @return {Promise<Object>} Promise that resolves to the API response object.
 */
export const saveEventDates = (dates, dateManagerInstance = null, timezone = undefined, isAutosave = false) => {
	// Get the current post id.
	const postId = window?.wp?.data?.select('core/editor')?.getCurrentPostId();
	if (!postId) {
		return Promise.reject(new Error('No post ID found'));
	}

	// simple-events/event-dates/{event}
	return apiFetch({
		path: '/simple-events/event-dates/' + postId + '/sync',
		method: 'POST',
		data: {
			dates: dates,
			event_id: postId,
			timezone,
			is_autosave: isAutosave
		}
	}).then((response) => {
		// Show notification message if available
		if (response.message) {
			// Show success notification in bottom left
			window.wp.data.dispatch('core/notices').createSuccessNotice(
				response.message,
				{
					type: 'snackbar',
					isDismissible: true,
					id: 'event-dates-saved'
				}
			);
		}

		// Refresh dateManager with new dates if available and dateManager instance is provided
		if (response.dates && dateManagerInstance && dateManagerInstance.refreshWithNewDates) {
			dateManagerInstance.refreshWithNewDates(response.dates);
		}



		return response;
	}).catch((error) => {
		// Someone else has taken over the event. The editor tells the user.
		if ('post_locked' === error?.code) {
			throw error;
		}

		console.error('Error saving event dates:', error);

		// Show error notification
		window.wp.data.dispatch('core/notices').createErrorNotice(
			__('Failed to save event dates. Please try again.', 'simple-events'),
			{
				type: 'snackbar',
				isDismissible: true,
				id: 'event-dates-error'
			}
		);

		throw error;
	});
};

/**
 * Auto-saves event dates when they change.
 *
 * Wrapper function for saveEventDates that handles automatic saving
 * of event dates during user interactions.
 *
 * @since 2.0.0
 *
 * @param {Array}       dates               Array of event date objects to auto-save.
 * @param {Object|null} dateManagerInstance Optional date manager instance to refresh.
 * @return {Promise<Object>} Promise that resolves to the saved event dates response.
 */
export const autoSaveEventDates = async (dates, dateManagerInstance = null) => {
	try {
		// Save to REST API
		const savedDates = await saveEventDates(dates, dateManagerInstance);

		return savedDates;
	} catch (error) {
		console.error('Error auto-saving event dates:', error);
		throw error;
	}
};

/**
 * Saves event dates as part of a user-initiated save.
 *
 * Thin wrapper around `saveEventDates`; `syncDatesBeforeSave()` handles the
 * attribute write.
 *
 * @since 2.0.0
 *
 * @param {Array}       dates               Array of event date objects to save.
 * @param {Object|null} dateManagerInstance Optional date manager instance to refresh.
 * @return {Promise<Object>} Promise that resolves to the saved event dates response.
 */
export const saveEventDatesOnPostSave = async (dates, dateManagerInstance = null) => {
	return saveEventDates(dates, dateManagerInstance);
};


/**
 * Whether an autosave would write to the post itself.
 *
 * WordPress autosaves a user's own draft straight into the post, and keeps any
 * other autosave as a separate revision that must not change the live dates.
 *
 * @since 2.4.3
 *
 * @return {boolean} True if the next autosave updates the post.
 */
const autosaveUpdatesPost = () => {
	const post = window.wp.data.select('core/editor').getCurrentPost();
	const user = window.wp.data.select('core').getCurrentUser();

	return ['auto-draft', 'draft'].includes(post.status) && post.author === user?.id;
};

// Initialize date manager instance outside the component
let dateManagerInstance = null;
let dateManagerPostId = null;
// The block's copy of the dates, which the event page shows, if it did not match the
// saved dates when the editor opened. Earlier versions could save one without the
// other. Kept until the user chooses which to use.
let eventPageDates = null;
let gettingDates = false;

/**
 * Finds the Event Information block, whether or not it is on screen.
 *
 * @since 2.4.3
 *
 * @return {string|undefined} The block's client ID.
 */
const getEventInfoClientId = () =>
	window.wp.data.select('core/block-editor').getBlocksByName('simple-events/event-info')[0];

/**
 * Copies dates into the block and the post content.
 *
 * Kept out of the undo history, because undo cannot change the date manager.
 *
 * @since 2.4.3
 *
 * @param {Array} dates Array of event date objects.
 * @return {string} The post content, including the dates.
 */
const writeDatesToContent = (dates) => {
	const { select, dispatch } = window.wp.data;
	const clientId = getEventInfoClientId();

	if (clientId) {
		dispatch('core/block-editor').__unstableMarkNextChangeAsNotPersistent();
		dispatch('core/block-editor').updateBlockAttributes(clientId, { eventDates: cloneDeep(dates) });
	}

	// The editor compares this with the saved content to tell whether the post
	// has unsaved changes. A change outside the undo history does not set it.
	const content = select('core/editor').getEditedPostContent();
	dispatch('core/editor').editPost({ content }, { undoIgnore: true });

	return content;
};

/**
 * Whether the block holds different dates from the saved ones.
 *
 * Undoing another change can bring back a copy from before the last save.
 *
 * @since 2.4.3
 *
 * @param {Array} dates The saved event date objects.
 * @return {boolean} True if the block's copy is out of date.
 */
const isBlockOutOfDate = (dates) => {
	const clientId = getEventInfoClientId();
	const copy = clientId && window.wp.data.select('core/block-editor').getBlockAttributes(clientId)?.eventDates;

	// No copy means the block reads the saved dates itself.
	if (!copy || !dates.length) {
		return false;
	}

	return copy.length !== dates.length || !copy.every((item) =>
		dates.some((date) => Number(date.id) === Number(item.id) && isSameDate(date, item))
	);
};

/**
 * Whether two sets of dates look the same on the event page.
 *
 * @since 2.4.4
 *
 * @param {Array} a First event date objects.
 * @param {Array} b Second event date objects.
 * @return {boolean} True if they do.
 */
const looksTheSame = (a, b) => {
	const shown = (dates) => dates
		.map((date) => [Number(date.start_date), Number(date.end_date), Boolean(date.all_day)].join())
		.sort();

	return isEqual(shown(a), shown(b));
};

/**
 * Makes sure the post is saved with the timezone its dates were worked out in.
 *
 * Undo can bring back an earlier timezone, but cannot move the dates with it.
 *
 * @since 2.4.3
 *
 * @param {Object} edits    The edits the editor is about to save.
 * @param {string} timezone The date manager's timezone.
 * @return {Object} The edits, with the timezone corrected if needed.
 */
const withMatchingTimezone = (edits, timezone) => {
	const edited = edits.meta?.se_event_timezone;

	// Both an empty value and the site's own name mean "same as site".
	if (edited === undefined || (edited || TIMEZONE) === (timezone || TIMEZONE)) {
		return edits;
	}

	const meta = { ...edits.meta, se_event_timezone: timezone };
	window.wp.data.dispatch('core/editor').editPost({ meta }, { undoIgnore: true });

	return { ...edits, meta };
};

/**
 * Saves changed dates as part of every post save, whatever started it: the
 * Publish panel, Save draft, a keyboard shortcut, a preview or the Code editor.
 *
 * It runs before the post is sent, because the saved dates go in its content.
 *
 * @since 2.4.3
 *
 * @param {Object} edits   The edits the editor is about to save.
 * @param {Object} options The editor's save options.
 * @return {Promise<Object>} The edits to save.
 */
const syncDatesBeforeSave = async (edits, options) => {
	const manager = dateManagerInstance;
	if (!manager || edits.id !== dateManagerPostId) {
		return edits;
	}

	const isAutosave = Boolean(options?.isAutosave);
	const { dates, timezone, isDirty } = manager.getCurrentDates();

	// Autosaves do not save a draft's meta.
	if (!isAutosave) {
		edits = withMatchingTimezone(edits, timezone);
	}

	if (!isDirty) {
		return !isAutosave && !eventPageDates && isBlockOutOfDate(dates)
			? { ...edits, content: writeDatesToContent(dates) }
			: edits;
	}

	if (isAutosave && !autosaveUpdatesPost()) {
		return edits;
	}

	const submitted = cloneDeep(dates);
	let response;
	try {
		response = await saveEventDates(
			submitted,
			null,
			timezone === manager.originalTimezone ? undefined : timezone,
			isAutosave
		);
	} catch (error) {
		// WordPress keeps this autosave as a separate revision.
		if ('post_locked' === error?.code) {
			return edits;
		}

		// Any save the user asked for stops here, and the editor reports the error.
		if (!isAutosave) {
			throw error;
		}

		// An autosave still has to back up the text. Send it with the last saved
		// dates, then put the unsaved ones back so the post stays unsaved.
		const content = writeDatesToContent(eventPageDates || manager.originalDates);
		writeDatesToContent(manager.getCurrentDates().dates);
		return { ...edits, content };
	}

	if (!response?.dates) {
		return edits;
	}

	manager.applySavedDates(submitted, timezone, response.dates);
	eventPageDates = null;

	const current = manager.getCurrentDates();
	if (current.isDirty) {
		// Changed while saving: keep the change in the block for the next save.
		writeDatesToContent(current.dates);
		return edits;
	}

	// The content in `edits` was read before the dates were saved.
	return { ...edits, content: writeDatesToContent(current.dates) };
};

// Registered here rather than in the block, which is not loaded in the Code editor.
addFilter('editor.preSavePost', 'simple-events/sync-event-dates', syncDatesBeforeSave);

// That filter is new in WordPress 6.7. An automatic update can install the plugin on an older version.
const unsupportedNotice = applyFiltersAsync ? null : (
	<Notice status="error" isDismissible={false}>
		{__('Changes to event dates cannot be saved on this version of WordPress. Update to WordPress 6.7 or later.', 'simple-events')}
	</Notice>
);

/**
 * Initializes the date manager with resolved event date posts.
 *
 * Creates and configures a date manager instance with event dates fetched
 * from the REST API. Handles post meta synchronization and timezone settings.
 * Uses singleton pattern to avoid multiple initializations.
 *
 * @since 2.0.0
 *
 * @return {Promise<Object|null>} Promise that resolves to the date manager instance or null on error.
 */
const initializeDateManager = async () => {
	if (gettingDates || dateManagerInstance) {
		return dateManagerInstance;
	}

	gettingDates = true;
	try {
		const eventDatePosts = await getEventDatePosts();

		// Get current post meta to pass to dateManager for sync
		const currentPostId = window?.wp?.data?.select('core/editor')?.getCurrentPostId();
		const currentMeta = currentPostId ? window?.wp?.data?.select('core/editor')?.getEditedPostAttribute('meta') : {};
		const currentTimezone = currentMeta?.se_event_timezone || '';

		// Create meta sync object
		const metaSync = {
			meta: currentMeta,
			setMeta: (updates) => {
				window.wp.data.dispatch('core/editor').editPost({
					meta: updates
				});
			}
		};

		dateManagerInstance = dateManager(eventDatePosts, currentTimezone, metaSync);
		dateManagerPostId = currentPostId;

		const block = window.wp.data.select('core/block-editor').getBlockAttributes(getEventInfoClientId());
		const copy = (block?.eventDates || []).filter((date) => Number(date?.start_date));
		if (copy.length && !looksTheSame(copy, dateManagerInstance.getCurrentDates().dates)) {
			eventPageDates = copy;
		}

		return dateManagerInstance;
	} catch (error) {
		// Already logged with detail by getEventDatePosts.
		throw error;
	} finally {
		gettingDates = false;
	}
};

/**
 * Registers the Event Info Gutenberg block.
 *
 * Creates a custom block for event information management including dates,
 * times, locations, venues, and related settings. The block provides both
 * edit and preview modes with extensive customization options.
 *
 * @since 1.0.0
 *
 * @see https://wordpress.org/gutenberg/handbook/block-api/
 */
registerBlockType('simple-events/event-info', {
	/**
	 * Block edit function.
	 *
	 * Defines the structure and behavior of the Event Info block in the editor.
	 * Manages event dates through a date manager instance, handles post meta
	 * synchronization, and provides interfaces for editing event information
	 * including dates, times, locations, venues, and display options.
	 *
	 * @since 1.0.0
	 *
	 * @param {Object} props               Block properties.
	 * @param {Object} props.attributes    Block attributes including editMode and showOnFrontEnd.
	 * @param {Function} props.setAttributes Function to update block attributes.
	 * @return {JSX.Element} The block editor interface.
	 */
	edit: (props) => {
		const { attributes, setAttributes } = props;
		const { editMode, showOnFrontEnd } = attributes;

		const [meta, setMeta] = useEntityProp(
			'postType',
			'se-event',
			'meta'
		);

		// Add state for loading indication
		const [isGettingDates, setIsGettingDates] = useState(false);
		const [dateManagerReady, setDateManagerReady] = useState(false);
		const [dateManagerState, setDateManagerState] = useState(null);
		// Set when the dates could not be read at all, which is not the same as
		// the event having none.
		const [datesLoadFailed, setDatesLoadFailed] = useState(false);
		// Add refresh counter to force re-renders when dateManager state changes
		const [refreshCounter, setRefreshCounter] = useState(0);

		// Check if we should be in edit mode based on missing data
		useEffect(() => {
			// Only check after dateManager is ready to avoid premature decisions
			if (dateManagerReady && dateManagerState) {
				const hasDates = dateManagerState?.getCurrentDates()?.dates &&
					dateManagerState.getCurrentDates().dates.length > 0;

				// Enter edit mode if we don't have either location/venue AND dates
				const shouldBeInEditMode =  !hasDates;

				if (shouldBeInEditMode && !editMode) {
					setAttributes({ editMode: true });
				}
			}
		}, [dateManagerReady, dateManagerState, meta?.se_event_location, meta?.se_event_venue, editMode, setAttributes]);

		// Undo restores the block from before a date change, but not the date manager.
		// Put the unsaved dates back, or the editor sees nothing to save.
		useEffect(() => {
			const { dates, isDirty } = dateManagerState?.getCurrentDates() || {};
			if (isDirty && !isEqual(attributes.eventDates, dates)) {
				writeDatesToContent(dates);
			}
		}, [attributes.eventDates, dateManagerState]);

		// Initialize date manager on component mount
		useEffect(() => {
			const initManager = async () => {
				setIsGettingDates(true);
				try {
					const manager = await initializeDateManager();
					setDateManagerReady(true);
					setDateManagerState(manager);
				} catch (error) {
					// Mark ready anyway. Leaving it false re-triggers this effect
					// forever, and we do not retry a failed read.
					setDateManagerReady(true);
					setDatesLoadFailed(true);
				} finally {
					setIsGettingDates(false);
				}
			};

			if (!dateManagerReady && !isGettingDates) {
				initManager();
			}
		}, [dateManagerReady, isGettingDates]);

		/**
		 * Handles the Done button click event.
		 *
		 * Exits edit mode by setting the editMode attribute to false.
		 *
		 * @since 1.0.0
		 */
		const onDone = () => {
			setAttributes({ editMode: false });

			// Update the date attributes from dateManagerState, unless the user still has to
			// choose between them and the event page's dates.
			const { dates, isDirty } = dateManagerState?.getCurrentDates() || {};
			if (dates && (isDirty || !eventPageDates)) {
				setAttributes({ eventDates: dates });
			}
		};

		/**
		 * Handles event location input changes.
		 *
		 * Updates the se_event_location meta field when the location input changes.
		 *
		 * @since 1.0.0
		 *
		 * @param {string} value The new location value.
		 */
		const onChangeEventLocation = (value) => {
			setMeta({
				...meta,
				se_event_location: value,
			});
		};

		/**
		 * Renders the block toolbar controls.
		 *
		 * Creates the edit and visibility toggle buttons that appear in the
		 * block toolbar when the block is selected.
		 *
		 * @since 1.0.0
		 *
		 * @return {JSX.Element} The BlockControls component with toolbar buttons.
		 */
		const getBlockControls = () => (
			<BlockControls>
				<Toolbar
					controls={[
						{
							icon: 'edit',
							title: __('Edit', 'simple-events'),
							onClick: () =>
								setAttributes({ editMode: !editMode }),
							isActive: editMode,
						},
						{
							icon: showOnFrontEnd ? 'visibility' : 'hidden',
							title: __('Show on Front-End?', 'simple-events'),
							onClick: () => {
								setAttributes({
									showOnFrontEnd: !showOnFrontEnd,
								});
								setMeta({
									se_event_show_on_frontend: !showOnFrontEnd,
								});
							},
							isActive: showOnFrontEnd,
						},
					]}
				/>
			</BlockControls>
		);

		/**
		 * Re-renders the block after a date change and marks the post as unsaved.
		 *
		 * The dates live outside the editor's own state, so without the attribute
		 * update the editor sees nothing to save.
		 *
		 * @since 2.4.3
		 */
		const onDatesChanged = () => {
			const { dates, isDirty } = dateManagerState.getCurrentDates();
			// Reverting brings back the event page's own dates, if it had others.
			writeDatesToContent(isDirty ? dates : eventPageDates || dates);
			setRefreshCounter(prev => prev + 1);
		};

		// Wrapper functions to trigger re-renders when dateManager state changes
		/**
		 * Handles adding a new date to the event.
		 *
		 * Calls the date manager's addDate method and triggers a re-render
		 * by incrementing the refresh counter.
		 *
		 * @since 2.0.0
		 */
		const handleAddDate = () => {
			if (dateManagerState?.addDate) {
				dateManagerState.addDate();
				onDatesChanged();
			}
		};

		/**
		 * Handles reverting date changes.
		 *
		 * Calls the date manager's revertDates method and triggers a re-render
		 * by incrementing the refresh counter.
		 *
		 * @since 2.0.0
		 */
		const handleRevertDates = () => {
			if (dateManagerState?.revertDates) {
				dateManagerState.revertDates();
				onDatesChanged();
			}
		};

		// Changing either set of dates would overwrite the other, so the user has to choose first.
		const isChoicePending = Boolean(
			eventPageDates && attributes.eventDates?.length &&
			dateManagerState && !dateManagerState.getCurrentDates().isDirty
		);

		/**
		 * Renders a notice when the event page shows other dates than the saved ones.
		 *
		 * @since 2.4.4
		 *
		 * @return {JSX.Element|null} The notice, or null if the dates match.
		 */
		const getEventPageDatesNotice = () => {
			if (!isChoicePending) {
				return null;
			}

			const { dates } = dateManagerState.getCurrentDates();

			const actions = [{
				label: __('Use the event page\'s dates', 'simple-events'),
				onClick: () => {
					dateManagerState.replaceDates(eventPageDates);
					onDatesChanged();
				},
			}];
			if (dates.length) {
				actions.push({
					label: __('Use the calendar\'s dates', 'simple-events'),
					onClick: () => {
						eventPageDates = null;
						onDatesChanged();
					},
				});
			}

			return (
				<Notice
					status="warning"
					isDismissible={false}
					actions={actions}
				>
					{__('The event page shows different dates from the calendar and feeds. Select the dates to use everywhere, then check them and save.', 'simple-events')}
				</Notice>
			);
		};

		// Create enhanced dateManagerInstance that triggers re-renders
		const enhancedDateManagerInstance = dateManagerState ? {
			...dateManagerState,
			upsertDate: (date) => {
				const result = dateManagerState.upsertDate(date);
				onDatesChanged();
				return result;
			},
			removeDate: (date) => {
				const result = dateManagerState.removeDate(date);
				onDatesChanged();
				return result;
			},
			addDate: () => {
				const result = dateManagerState.addDate();
				onDatesChanged();
				return result;
			},
			revertDates: () => {
				const result = dateManagerState.revertDates();
				onDatesChanged();
				return result;
			},
			refreshWithNewDates: (newDates) => {
				if (dateManagerState.refreshWithNewDates) {
					dateManagerState.refreshWithNewDates(newDates);
					setRefreshCounter(prev => prev + 1);
				}
			},
			updateTimezone: (newTimezone) => {
				const result = dateManagerState.updateTimezone(newTimezone);
				onDatesChanged();
				return result;
			}
		} : null;

		/**
		 * Renders the unsaved changes warning component.
		 *
		 * Displays a warning message when the date manager has unsaved changes,
		 * informing the user that they need to save the post to persist changes.
		 *
		 * @since 2.0.0
		 *
		 * @return {JSX.Element|null} Warning component or null if no unsaved changes.
		 */
		const UnsavedChangesWarning = () => {
			const isDirty = dateManagerState?.getCurrentDates()?.isDirty;

			if (!isDirty) {
				return null;
			}

			return (
				<div className="se-unsaved-changes-message" style={{
					background: '#fff3cd',
					border: '1px solid #ffeaa7',
					borderRadius: '4px',
					padding: '12px 16px',
					margin: '0 0 20px 0',
					display: 'flex',
					alignItems: 'center',
					gap: '8px',
					color: '#856404',
					width: 'fit-content'
				}}>
					<span className="dashicons dashicons-warning" style={{
						fontSize: '16px',
						color: '#f39c12'
					}}></span>
					<div>
						<strong>{__('Unsaved Changes', 'simple-events')}</strong>
						<br />
						<span style={{ fontSize: '13px' }}>
							{__('You have unsaved date and timezone changes. Save the post to persist these changes.', 'simple-events')}
						</span>
					</div>
				</div>
			);
		};

		/**
		 * Renders the event date/time component.
		 *
		 * Creates a list of DateTimeGroupNew components for each event date,
		 * sorted by start date. Each component allows editing of individual
		 * date and time information.
		 *
		 * @since 2.0.0
		 *
		 * @param {Object} props              Component properties.
		 * @param {Array}  props.dates        Array of event date objects to render.
		 * @param {number} props.refreshCounter Counter to force component re-renders.
		 * @return {JSX.Element} Fragment containing the event dates interface.
		 */
		const EventDateTime = ({ dates, refreshCounter }) => {

			const datesOutput = [];

			sortBy(dates, 'start_date').forEach((date, index) => {
				datesOutput.push(
					<DateTimeGroupNew
						key={`${index}-${refreshCounter}`}
						eventDateTime={date}
						removeDate={null}
						hasMultipleDates={dates.length > 1}
						currentTimezone={(dateManagerState?.getCurrentDates()?.timezone ?? meta?.se_event_timezone) || TIMEZONE}
						dateManagerInstance={enhancedDateManagerInstance}
					/>
				);
			});

			return (
				<Fragment>
					<span className="se-datetimegroup-controls-label">
						{__('Event Dates', 'simple-events')}
					</span>
					{datesOutput}

				</Fragment>
			);
		};

		/**
		 * Renders the block preview mode.
		 *
		 * Displays the front-end representation of the block using ServerSideRender
		 * with the current event data. Includes block controls and unsaved changes warning.
		 *
		 * @since 1.0.0
		 *
		 * @return {JSX.Element} The preview component with ServerSideRender.
		 */
		const renderPreview = () => {
			const attributes = {
				eventVenue: meta?.se_event_venue,
				eventLocation: meta?.se_event_location,
				eventDates: isChoicePending ? eventPageDates : dateManagerState?.getCurrentDates()?.dates,
				eventTimezone: dateManagerState?.getCurrentDates()?.timezone ?? meta?.se_event_timezone,
				externalLink: meta?.se_event_external_link,
				externalLinkLabel: meta?.se_event_external_link_label,
				addCalendarLinks: meta?.se_event_add_calendar_links,
			};

			return (
				<div {...useBlockProps()}>
					{getBlockControls()}
					{unsupportedNotice}
					{getEventPageDatesNotice()}
					<UnsavedChangesWarning />
					<Disabled>
						<ServerSideRender
							block="simple-events/event-info"
							httpMethod="POST"
							additionalQueryArgs={{
								context: 'edit'
							}}
							attributes={attributes}
						/>
					</Disabled>
				</div>
			);
		};

		if (!editMode) {
			return renderPreview();
		}

		return (
			<div {...useBlockProps()}>
				{getBlockControls()}
				<Placeholder
					label={__('Event Information', 'simple-events')}
					icon="calendar"
					isColumnLayout
					className={props.className}
				>
					{unsupportedNotice}
					{getEventPageDatesNotice()}
					<UnsavedChangesWarning />

					{datesLoadFailed ? (
						// Showing an empty list here would claim the event has no
						// dates, when in fact we could not read them.
						<div className="se-dates-load-error" style={{
							background: '#fcf0f1',
							border: '1px solid #f0b3b8',
							borderRadius: '4px',
							padding: '12px 16px',
							margin: '0 0 20px 0',
							color: '#8a1f28'
						}}>
							<strong>{__('Event dates could not be loaded', 'simple-events')}</strong>
							<br />
							<span style={{ fontSize: '13px' }}>
								{__('The existing dates are unchanged. Reload the page to try again — editing them is disabled until they load.', 'simple-events')}
							</span>
						</div>
					) : (
						<Disabled isDisabled={isChoicePending} style={isChoicePending ? { opacity: 0.6 } : undefined}>
							{/* Called, not rendered as a component: it is redefined on every render, which would close an open date picker. */}
							{EventDateTime({
								dates: dateManagerState?.getCurrentDates()?.dates,
								refreshCounter,
							})}
							{/* Button container with 50/50 layout */}
							<div style={{
								display: 'flex',
								gap: '12px',
								width: '100%',
								marginBottom: '16px'
							}}>
								<Button
									className="se-add-date-button"
									variant="primary"
									onClick={handleAddDate}
									text={__('Add Date', 'simple-events')}
									style={{ flex: 1 }}
								/>
								<Button
									className="se-revert-changes-button"
									variant="secondary"
									onClick={handleRevertDates}
									disabled={!dateManagerState?.getCurrentDates()?.isDirty}
									text={__('Revert Changes', 'simple-events')}
									style={{ flex: 1 }}
								/>
							</div>
						</Disabled>
					)}
					<TextControl
						className="se-location-label"
						label={__('Venue', 'simple-events')}
						value={meta?.se_event_venue}
						onChange={(value) => setMeta({ ...meta, se_event_venue: value })}
						type="text"
					/>
					<TextControl
						className="se-location-label"
						label={__('Location', 'simple-events')}
						value={meta?.se_event_location}
						onChange={onChangeEventLocation}
						type="text"
					/>
					<TextControl
						className="se-location-label"
						label={__('External Link', 'simple-events')}
						value={meta?.se_event_external_link}
						onChange={(url) =>
							setMeta({ ...meta, se_event_external_link: url })
						}
						type="url"
					/>
					{meta?.se_event_external_link && (
						<>
							<TextControl
								className="se-location-label"
								label={__('External Link Label', 'simple-events')}
								value={meta?.se_event_external_link_label}
								onChange={(value) =>
									setMeta({
										...meta,
										se_event_external_link_label: value,
									})
								}
								type="text"
							/>
							<CheckboxControl
								label={__(
									'Open external link from calendar',
									'simple-events'
								)}
								checked={meta?.se_open_external_link ?? false}
								onChange={(value) => {
									setMeta({
										...meta,
										se_open_external_link: value,
									});
								}}
							/>
						</>

					)}

					<Button
						className="se__button-done"
						variant="primary"
						onClick={onDone}
						text={__('Done', 'simple-events')}
					/>
				</Placeholder>
				<InspectorControls>
					<PanelBody title={__('Settings', 'simple-events')}>
						<PanelRow className="se-site-timezone-label">
							{__('Site TimeZone', 'simple-events')}:{' '}
							<strong>{TIMEZONE_NAME}</strong>{' '}
							<a
								target="_blank"
								href={ajaxurl.replace(
									'admin-ajax.php',
									'options-general.php#timezone_string'
								)}
								rel="noreferrer"
							>
								({__('Change', 'simple-events')})
							</a>
						</PanelRow>
						<Disabled isDisabled={isChoicePending} style={isChoicePending ? { opacity: 0.6 } : undefined}>
							<ComboboxControl
								className="se-timezone-label"
								label={__('Time Zone', 'simple-events')}
								help={__(
									"Events default to the site's time zone as configured in the WordPress settings. If this event is happening in a different region, manually set the time zone here.",
									'simple-events'
								)}
								value={dateManagerState?.getCurrentDates()?.timezone ?? meta?.se_event_timezone ?? TIMEZONE}
								options={TIMEZONES}
								onChange={(value) => {
									if (enhancedDateManagerInstance?.updateTimezone) {
										enhancedDateManagerInstance.updateTimezone(value);
										setRefreshCounter(prev => prev + 1);
									}
								}}
							/>
						</Disabled>
						<ToggleControl
							label={__(
								'Display Time Zone in Front-end',
								'simple-events'
							)}
							checked={meta?.se_event_display_timezone ?? false}
							onChange={(value) =>
								setMeta({
									...meta,
									se_event_display_timezone: value,
								})
							}
						/>
						<ToggleControl
							label={__(
								'Group event dates with matching times',
								'simple-events'
							)}
							checked={meta?.se_event_display_grouped ?? false}
							onChange={(value) =>
								setMeta({
									...meta,
									se_event_display_grouped: value,
								})
							}
						/>
						<ToggleControl
							label={__('Hide Start Time', 'simple-events')}
							help={__(
								'Hides the Start Time on the Front-end'
							)}
							checked={meta?.se_event_hide_start_time ?? false}
							onChange={(value) =>
								setMeta({
									...meta,
									se_event_hide_start_time: value,
								})
							}
						/>
						<ToggleControl
							label={__('Hide End Time', 'simple-events')}
							help={__('Hides the End Time on the Front-end')}
							checked={meta?.se_event_hide_end_time ?? false}
							onChange={(value) =>
								setMeta({
									...meta,
									se_event_hide_end_time: value,
								})
							}
						/>
						<ToggleControl
							label={__('Show "Add to calendar" links', 'simple-events')}
							help={__('Shows the "Add to calendar" links on the Front-end', 'simple-events')}
							checked={meta?.se_event_add_calendar_links ?? false}
							onChange={(value) =>
								setMeta({
									...meta,
									se_event_add_calendar_links: value,
								})
							}
						/>
						<ToggleControl
							label={__(
								'Open event in new window',
								'simple-events'
							)}
							help={__(
								'Open the event in new window from calender',
								'simple-events'
							)}
							checked={
								meta?.se_event_open_in_new_window ?? false
							}
							onChange={(value) =>
								setMeta({
									...meta,
									se_event_open_in_new_window: value,
								})
							}
						/>
					</PanelBody>
					<PanelBody title={__('Calendar Modal Configuration', 'simple-events')}>
						<ToggleControl
							label={__('Enable Event Modal', 'simple-events')}
							help={__(
								'Enable modal for this event.',
								'simple-events'
							)}
							checked={meta?.se_event_modal_access ?? true}
							onChange={(value) => setMeta({ ...meta, se_event_modal_access: value })}
						/>
						<ToggleControl
							label={__('Show Event Title in Modal', 'simple-events')}
							help={__(
								'Toggle to show/hide the title of the event in the modal.',
								'simple-events'
							)}
							checked={meta?.se_show_modal_title ?? true}
							onChange={(value) => setMeta({ ...meta, se_show_modal_title: value })}
						/>
						<ToggleControl
							label={__('Show Event Excerpt in Modal', 'simple-events')}
							help={__(
								'Toggle to show/hide the excerpt of the event in the modal.',
								'simple-events'
							)}
							checked={meta?.se_show_modal_excerpt ?? true}
							onChange={(value) => setMeta({ ...meta, se_show_modal_excerpt: value })}
						/>
					</PanelBody>
				</InspectorControls>
			</div>
		);
	},

	/**
	 * Block save function.
	 *
	 * Defines how the block content is saved to the database. This block
	 * uses dynamic rendering (ServerSideRender), so the save function
	 * returns null and all content is generated server-side via PHP.
	 *
	 * @since 1.0.0
	 *
	 * @return {null} Returns null as this is a dynamic block.
	 */
	save: () => {
		return null;
	},
});
