<?php

namespace BmltEnabled\Mayo\Rest\Helpers;

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Dates, times and timezones sent through the public submission forms.
 *
 * PHP throws on values it can't read, so one bad value could otherwise stop a
 * whole list of events or announcements from showing.
 */
class SubmittedDates {

    /**
     * Check that dates and times can be read. Empty ones are fine.
     *
     * @param array    $params Request parameters.
     * @param string[] $dates  Names of the date fields.
     * @param string[] $times  Names of the time fields.
     * @return \WP_Error|null
     */
    public static function check($params, $dates, $times) {
        foreach (array_merge($dates, $times) as $field) {
            $value = sanitize_text_field($params[$field] ?? '');
            if ($value !== '' && !self::is_valid($value, in_array($field, $dates, true))) {
                return new \WP_Error(
                    'invalid_date',
                    /* translators: %s: the date or time that was sent */
                    sprintf(__('"%s" is not a valid date or time.', 'mayo-events-manager'), $value),
                    ['status' => 400]
                );
            }
        }
        return null;
    }

    /**
     * @param mixed $timezone
     * @return string The timezone, or '' (the site's timezone) if it isn't a named one.
     */
    public static function timezone($timezone) {
        $timezone = sanitize_text_field($timezone);
        return in_array($timezone, timezone_identifiers_list(\DateTimeZone::ALL_WITH_BC), true) ? $timezone : '';
    }

    /** Dates and times are joined later, so each may only hold its own part. */
    private static function is_valid($value, $is_date) {
        $parts = date_parse($value);
        if ($parts['error_count'] || strpos($value, "\0") !== false || isset($parts['relative']) || $parts['is_localtime']) {
            return false;
        }
        $has_date = $parts['year'] && $parts['month'] && $parts['day'];
        $has_time = $parts['hour'] !== false;
        return $is_date ? $has_date && !$has_time : $has_time && $parts['year'] === false;
    }
}
