<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Calendar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The calendar and the activity timeline: two screens that draw three modules' records.

 * Neither owns a table, so neither module owns anything but these words. See Modules/Calendar/Module.php
 * for why that is a module at all rather than a dump into Core.
 *
 * These are the strings the React admin renders. The client calls t( key, fallback ) and
 * uses the fallback when a key is missing -- which reads correctly in English and therefore
 * hides the fact that the string was never translatable at all. Every key the client uses
 * is listed here, so make-pot can see it and a translator can reach it.
 *
 * GENERATED from the t() calls in the React source. Do not hand-edit: regenerate.
 */
final class Strings {

	/**
	 * @return array<string, string>
	 */
	public static function all(): array {
		return array(
			'activities'                                            => __( 'Activities', 'plugixa-crm' ),
			'calendar_save_failed'                                  => __( 'That change could not be saved, so it has been put back.', 'plugixa-crm' ),
			'calendar_truncated'                                    => __( 'Only the first 200 activities in this range are shown. Switch to a shorter range to see the rest.', 'plugixa-crm' ),
			'cannot_change_activity_type'                           => __( 'An activity cannot be changed into another type here.', 'plugixa-crm' ),
			'delete_activity_confirm'                               => __( 'Move this to the trash?', 'plugixa-crm' ),
			'log_activity'                                          => __( 'Log activity', 'plugixa-crm' ),
			'log_x'                                                 => __( 'Log {name}', 'plugixa-crm' ),
			'mark_done'                                             => __( 'Mark done', 'plugixa-crm' ),
			'no_activities'                                         => __( 'Nothing logged against this record yet.', 'plugixa-crm' ),
			'open_record'                                           => __( 'Open record', 'plugixa-crm' ),
			'sched_agenda'                                          => __( 'Agenda', 'plugixa-crm' ),
			'sched_all_day'                                         => __( 'All day', 'plugixa-crm' ),
			'sched_all_day_label'                                   => __( 'All Day', 'plugixa-crm' ),
			'sched_am_pm_12h'                                       => __( '12-hour (1:00PM)', 'plugixa-crm' ),
			'sched_calendar_content_aria_label'                     => __( 'Calendar content', 'plugixa-crm' ),
			'sched_close_button_aria_label'                         => __( 'Close', 'plugixa-crm' ),
			'sched_close_button_label'                              => __( 'Close', 'plugixa-crm' ),
			'sched_close_side_panel'                                => __( 'Close side panel', 'plugixa-crm' ),
			'sched_color_picker_label'                              => __( 'Event color', 'plugixa-crm' ),
			'sched_date_time_section_label'                         => __( 'Date & time', 'plugixa-crm' ),
			'sched_day'                                             => __( 'Day', 'plugixa-crm' ),
			'sched_days'                                            => __( 'Days', 'plugixa-crm' ),
			'sched_delete_event'                                    => __( 'Delete event', 'plugixa-crm' ),
			'sched_description_label'                               => __( 'Description', 'plugixa-crm' ),
			'sched_end_date_label'                                  => __( 'End date', 'plugixa-crm' ),
			'sched_end_time_label'                                  => __( 'End time', 'plugixa-crm' ),
			'sched_event_item_multi_day_label'                      => __( 'Ends {end}', 'plugixa-crm' ),
			'sched_event_title_aria_label'                          => __( 'Event title', 'plugixa-crm' ),
			'sched_general_tab_label'                               => __( 'General', 'plugixa-crm' ),
			'sched_hidden_events'                                   => __( '{count} more..', 'plugixa-crm' ),
			'sched_hour_24h'                                        => __( '24-hour (13:00)', 'plugixa-crm' ),
			'sched_label_invalid_resource'                          => __( 'Invalid resource', 'plugixa-crm' ),
			'sched_label_no_resource'                               => __( 'No resource', 'plugixa-crm' ),
			'sched_mini_calendar_go_to_next_month'                  => __( 'Show next month in calendar', 'plugixa-crm' ),
			'sched_mini_calendar_go_to_previous_month'              => __( 'Show previous month in calendar', 'plugixa-crm' ),
			'sched_mini_calendar_label'                             => __( 'Calendar', 'plugixa-crm' ),
			'sched_month'                                           => __( 'Month', 'plugixa-crm' ),
			'sched_months'                                          => __( 'Months', 'plugixa-crm' ),
			'sched_next_time_span'                                  => __( 'Next {view}', 'plugixa-crm' ),
			'sched_no_resource_aria_label'                          => __( 'No specific resource', 'plugixa-crm' ),
			'sched_open_side_panel'                                 => __( 'Open side panel', 'plugixa-crm' ),
			'sched_other'                                           => __( 'Other', 'plugixa-crm' ),
			'sched_preferences_menu'                                => __( 'Settings', 'plugixa-crm' ),
			'sched_previous_time_span'                              => __( 'Previous {view}', 'plugixa-crm' ),
			'sched_recurrence_custom_repeat'                        => __( 'Custom repeat rule', 'plugixa-crm' ),
			'sched_recurrence_daily_frequency_label'                => __( 'days', 'plugixa-crm' ),
			'sched_recurrence_daily_preset_label'                   => __( 'Repeats daily', 'plugixa-crm' ),
			'sched_recurrence_ends_after_label'                     => __( 'After', 'plugixa-crm' ),
			'sched_recurrence_ends_label'                           => __( 'Ends', 'plugixa-crm' ),
			'sched_recurrence_ends_never_label'                     => __( 'Never', 'plugixa-crm' ),
			'sched_recurrence_ends_times_label'                     => __( 'times', 'plugixa-crm' ),
			'sched_recurrence_ends_until_label'                     => __( 'Until', 'plugixa-crm' ),
			'sched_recurrence_every_label'                          => __( 'Every', 'plugixa-crm' ),
			'sched_recurrence_label'                                => __( 'Recurrence', 'plugixa-crm' ),
			'sched_recurrence_main_select_custom_label'             => __( 'Recurrence', 'plugixa-crm' ),
			'sched_recurrence_monthly_day_of_month_label'           => __( 'Day {day}', 'plugixa-crm' ),
			'sched_recurrence_monthly_frequency_label'              => __( 'months', 'plugixa-crm' ),
			'sched_recurrence_monthly_last_week_aria_label'         => __( '{weekday} of the last week of the month', 'plugixa-crm' ),
			'sched_recurrence_monthly_last_week_label'              => __( '{weekday} last week', 'plugixa-crm' ),
			'sched_recurrence_monthly_preset_label'                 => __( 'Repeats monthly on day {day}', 'plugixa-crm' ),
			'sched_recurrence_monthly_week_number_aria_label'       => __( '{weekday} week {ord} of the month', 'plugixa-crm' ),
			'sched_recurrence_monthly_week_number_label'            => __( '{weekday} week {ord}', 'plugixa-crm' ),
			'sched_recurrence_repeat_label'                         => __( 'Repeat', 'plugixa-crm' ),
			'sched_recurrence_tab_label'                            => __( 'Recurrence', 'plugixa-crm' ),
			'sched_recurrence_weekly_frequency_label'               => __( 'weeks', 'plugixa-crm' ),
			'sched_recurrence_weekly_monthly_specific_inputs_label' => __( 'On', 'plugixa-crm' ),
			'sched_recurrence_weekly_preset_label'                  => __( 'Repeats weekly on {weekday}', 'plugixa-crm' ),
			'sched_recurrence_yearly_frequency_label'               => __( 'years', 'plugixa-crm' ),
			'sched_recurrence_yearly_preset_label'                  => __( 'Repeats annually on {date}', 'plugixa-crm' ),
			'sched_required_resource_error'                         => __( 'A resource is required.', 'plugixa-crm' ),
			'sched_resource_aria_label'                             => __( 'Resource: {name}', 'plugixa-crm' ),
			'sched_resource_color_section_label'                    => __( 'Resource & color', 'plugixa-crm' ),
			'sched_resource_label'                                  => __( 'Resource', 'plugixa-crm' ),
			'sched_resources_label'                                 => __( 'Resources', 'plugixa-crm' ),
			'sched_save_changes'                                    => __( 'Save', 'plugixa-crm' ),
			'sched_scope_all'                                       => __( 'All events', 'plugixa-crm' ),
			'sched_scope_cancel'                                    => __( 'Cancel', 'plugixa-crm' ),
			'sched_scope_confirm'                                   => __( 'Confirm', 'plugixa-crm' ),
			'sched_scope_only_this'                                 => __( 'Only this event', 'plugixa-crm' ),
			'sched_scope_radio_group_aria_label'                    => __( 'Editing recurring events scope', 'plugixa-crm' ),
			'sched_scope_this_and_following'                        => __( 'This and following events', 'plugixa-crm' ),
			'sched_scope_title'                                     => __( 'Apply this change to:', 'plugixa-crm' ),
			'sched_select_color_aria_label'                         => __( 'Select {color} as event color', 'plugixa-crm' ),
			'sched_show_empty_days_in_agenda'                       => __( 'Show empty days', 'plugixa-crm' ),
			'sched_show_week_number'                                => __( 'Show week number', 'plugixa-crm' ),
			'sched_show_weekends'                                   => __( 'Show weekends', 'plugixa-crm' ),
			'sched_start_date_after_end_date_error'                 => __( 'Start date/time must be before end date/time.', 'plugixa-crm' ),
			'sched_start_date_label'                                => __( 'Start date', 'plugixa-crm' ),
			'sched_start_time_label'                                => __( 'Start time', 'plugixa-crm' ),
			'sched_start_week_on'                                   => __( 'Start week on', 'plugixa-crm' ),
			'sched_time'                                            => __( 'Time', 'plugixa-crm' ),
			'sched_time_format'                                     => __( 'Time format', 'plugixa-crm' ),
			'sched_timeline_resource_title_header'                  => __( 'Resource title', 'plugixa-crm' ),
			'sched_today'                                           => __( 'Today', 'plugixa-crm' ),
			'sched_view_agenda'                                     => __( 'agenda', 'plugixa-crm' ),
			'sched_view_day'                                        => __( 'day', 'plugixa-crm' ),
			'sched_view_month'                                      => __( 'month', 'plugixa-crm' ),
			'sched_view_specific_options'                           => __( '{view} view options', 'plugixa-crm' ),
			'sched_view_week'                                       => __( 'week', 'plugixa-crm' ),
			'sched_week'                                            => __( 'Week', 'plugixa-crm' ),
			'sched_week_abbreviation'                               => __( 'W', 'plugixa-crm' ),
			'sched_week_number_aria_label'                          => __( 'Week {week}', 'plugixa-crm' ),
			'sched_weekday_monday'                                  => __( 'Monday', 'plugixa-crm' ),
			'sched_weekday_saturday'                                => __( 'Saturday', 'plugixa-crm' ),
			'sched_weekday_sunday'                                  => __( 'Sunday', 'plugixa-crm' ),
			'sched_weeks'                                           => __( 'Weeks', 'plugixa-crm' ),
			'sched_years'                                           => __( 'Years', 'plugixa-crm' ),
			'sched_…'                                             => __( '…', 'plugixa-crm' ),
		);
	}
}
