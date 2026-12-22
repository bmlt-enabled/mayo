<?php

namespace BmltEnabled\Mayo\Rest;

if ( ! defined( 'ABSPATH' ) ) exit;

use DateTime;
use DateInterval;
use BmltEnabled\Mayo\Announcement;
use BmltEnabled\Mayo\Rest\Helpers\DescriptionLinkifier;
use BmltEnabled\Mayo\Rest\Helpers\TaxonomyQuery;
use BmltEnabled\Mayo\Rest\Helpers\FileUpload;
use BmltEnabled\Mayo\Rest\Helpers\EmailNotification;
use BmltEnabled\Mayo\Rest\Helpers\ParallelHttp;
use BmltEnabled\Mayo\Rest\Helpers\ServiceBodyLookup;
use BmltEnabled\Mayo\Rest\Helpers\SubmissionGuard;

/**
 * REST API controller for events
 */
class EventsController {

    /**
     * Canonical set of event types. This is a fixed enumeration (not data-derived),
     * so the filter facet always offers the full set regardless of which events are
     * currently scheduled. Keep in sync with the JS dropdowns that submit/edit events:
     *   assets/js/src/components/public/EventForm.js
     *   assets/js/src/components/admin/Settings.js
     *   assets/js/src/components/admin/EventBlockEditorSidebar.js
     *
     * @var string[]
     */
    const EVENT_TYPES = ['Service', 'Activity', 'Celebration'];

    /**
     * Register REST API routes for events
     */
    public static function register_routes() {
        register_rest_route('event-manager/v1', '/submit-event', [
            'methods' => 'POST',
            'callback' => [__CLASS__, 'submit_event'],
            'permission_callback' => function($request) {
                return SubmissionGuard::check($request, 'event');
            },
        ]);

        register_rest_route('event-manager/v1', '/events', [
            'methods' => 'GET',
            'callback' => [__CLASS__, 'get_events'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('event-manager/v1', '/events/facets', [
            'methods' => 'GET',
            'callback' => [__CLASS__, 'get_events_facets'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('event-manager/v1', '/event/(?P<slug>[a-zA-Z0-9-]+)', [
            'methods' => 'GET',
            'callback' => [__CLASS__, 'get_event_details'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('event-manager/v1', '/event-by-id/(?P<id>\d+)', [
            'methods' => 'GET',
            'callback' => [__CLASS__, 'get_event_details_by_id'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('event-manager/v1', '/events/search', [
            'methods' => 'GET',
            'callback' => [__CLASS__, 'search_events'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('event-manager/v1', '/events/search-all', [
            'methods' => 'GET',
            'callback' => [__CLASS__, 'search_all_events'],
            'permission_callback' => function() {
                return current_user_can('edit_posts');
            },
        ]);

        register_rest_route('event-manager/v1', '/events/(?P<id>\d+)', [
            'methods' => 'GET',
            'callback' => [__CLASS__, 'get_event_by_id'],
            'permission_callback' => '__return_true',
        ]);
    }

    /**
     * Submit a new event
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response
     */
    public static function submit_event($request) {
        $params = $request->get_params();

        // Create the post first
        $post_data = [
            'post_title'   => sanitize_text_field($params['event_name']),
            'post_content' => sanitize_textarea_field($params['description'] ?? ''),
            'post_status'  => 'pending',
            'post_type'    => 'mayo_event'
        ];

        $post_id = wp_insert_post($post_data);

        if (is_wp_error($post_id)) {
            return new \WP_REST_Response([
                'success' => false,
                'message' => $post_id->get_error_message()
            ], 400);
        }

        // Add all event metadata
        add_post_meta($post_id, 'event_type', sanitize_text_field($params['event_type']));
        add_post_meta($post_id, 'event_start_date', sanitize_text_field($params['event_start_date']));
        add_post_meta($post_id, 'event_end_date', sanitize_text_field($params['event_end_date']));
        add_post_meta($post_id, 'event_start_time', sanitize_text_field($params['event_start_time']));
        add_post_meta($post_id, 'event_end_time', sanitize_text_field($params['event_end_time']));
        add_post_meta($post_id, 'timezone', sanitize_text_field($params['timezone']));
        add_post_meta($post_id, 'service_body', sanitize_text_field($params['service_body']));
        add_post_meta($post_id, 'email', sanitize_email($params['email']));
        add_post_meta($post_id, 'contact_name', sanitize_text_field($params['contact_name']));
        add_post_meta($post_id, 'phone', sanitize_text_field($params['phone'] ?? ''));

        // Add recurring pattern metadata if provided
        if (!empty($params['recurring_pattern'])) {
            $recurring_pattern = is_string($params['recurring_pattern'])
                ? json_decode($params['recurring_pattern'], true)
                : $params['recurring_pattern'];

            if (!is_array($recurring_pattern)) {
                $recurring_pattern = [];
            }

            $sanitized_pattern = [
                'type' => isset($recurring_pattern['type']) ? sanitize_text_field($recurring_pattern['type']) : 'none',
                'interval' => isset($recurring_pattern['interval']) ? intval($recurring_pattern['interval']) : 1,
                'endDate' => isset($recurring_pattern['endDate']) ? sanitize_text_field($recurring_pattern['endDate']) : null
            ];

            if (isset($recurring_pattern['type']) && $recurring_pattern['type'] === 'weekly' && !empty($recurring_pattern['weekdays']) && is_array($recurring_pattern['weekdays'])) {
                $sanitized_pattern['weekdays'] = array_map('intval', $recurring_pattern['weekdays']);
            } elseif (isset($recurring_pattern['type']) && $recurring_pattern['type'] === 'monthly') {
                $sanitized_pattern['monthlyType'] = isset($recurring_pattern['monthlyType']) ? sanitize_text_field($recurring_pattern['monthlyType']) : 'date';
                if ($sanitized_pattern['monthlyType'] === 'date' && isset($recurring_pattern['monthlyDate'])) {
                    $sanitized_pattern['monthlyDate'] = intval($recurring_pattern['monthlyDate']);
                } elseif ($sanitized_pattern['monthlyType'] === 'relative') {
                    // Anchor (e.g. "3,2" = 3rd Tuesday) kept as text; offset lands on a target weekday.
                    if (isset($recurring_pattern['monthlyWeekday'])) {
                        $sanitized_pattern['monthlyWeekday'] = sanitize_text_field($recurring_pattern['monthlyWeekday']);
                    }
                    $sanitized_pattern['relativeOffsetWeekday'] = isset($recurring_pattern['relativeOffsetWeekday'])
                        ? max(0, min(6, intval($recurring_pattern['relativeOffsetWeekday'])))
                        : 1;
                    $direction = isset($recurring_pattern['relativeOffsetDirection'])
                        ? sanitize_text_field($recurring_pattern['relativeOffsetDirection'])
                        : 'before';
                    $sanitized_pattern['relativeOffsetDirection'] = in_array($direction, ['before', 'after'], true) ? $direction : 'before';
                } elseif (isset($recurring_pattern['monthlyWeekday'])) {
                    $sanitized_pattern['monthlyWeekday'] = sanitize_text_field($recurring_pattern['monthlyWeekday']);
                }
            }

            add_post_meta($post_id, 'recurring_pattern', $sanitized_pattern);
        }

        // Add location metadata
        if (!empty($params['location_name'])) {
            add_post_meta($post_id, 'location_name', sanitize_text_field($params['location_name']));
        }
        if (!empty($params['location_address'])) {
            add_post_meta($post_id, 'location_address', sanitize_text_field($params['location_address']));
        }
        if (!empty($params['location_details'])) {
            add_post_meta($post_id, 'location_details', sanitize_text_field($params['location_details']));
        }

        // Handle categories and tags
        if (!empty($params['categories'])) {
            $categories_array = explode(',', $params['categories']);
            wp_set_post_categories($post_id, $categories_array);
        }
        if (!empty($params['tags'])) {
            wp_set_post_tags($post_id, $params['tags']);
        }

        // Handle file uploads using helper
        FileUpload::process_uploads($post_id);

        // Send email notification
        self::send_event_submission_email($post_id, $params);

        // Format response data
        $formatted_event = self::format_event($post_id);

        return new \WP_REST_Response($formatted_event, 200);
    }

    /**
     * Get events list with filtering
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response
     */
    public static function get_events() {
        $previous_error_reporting = error_reporting();
        error_reporting(E_ERROR | E_PARSE);

        $include_debug = (isset($_GET['debug']) && $_GET['debug'] === '1')
            || (isset($_REQUEST['debug']) && $_REQUEST['debug'] === '1');
        if ($include_debug) {
            $t_total = microtime(true);
            $debug = ['external_sources' => []];
        }

        $events = [];
        $sources = [];

        // Pagination parameters
        $page = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
        $per_page = isset($_GET['per_page']) ? max(1, intval($_GET['per_page'])) : 10;

        // Get source IDs from request
        $sourceIds = isset($_GET['source_ids']) ?
            array_map('trim', array_filter(explode(',', $_GET['source_ids']))) :
            [];

        // Get local events by default unless source_ids is explicitly set and doesn't include 'local'
        if (empty($sourceIds) || in_array('local', $sourceIds)) {
            if ($include_debug) {
                $t0 = microtime(true);
            }
            $local_events = self::get_local_events($_GET);
            if ($include_debug) {
                $debug['local_events'] = [
                    'duration_ms' => round((microtime(true) - $t0) * 1000),
                    'count' => count($local_events),
                ];
            }

            // Add local source to sources array
            $sources['local'] = [
                'id' => 'local',
                'name' => 'Local Events',
                'url' => get_site_url()
            ];

            $events = array_merge($events, array_map(function($event) {
                $event['source_id'] = 'local';
                $event['source'] = [
                    'type' => 'local',
                    'id' => 'local',
                    'name' => 'Local',
                ];
                return $event;
            }, $local_events));
        }

        // Get external events from specified sources
        if (!empty($sourceIds)) {
            $external_sources = get_option('mayo_external_sources', []);
            $enabled_sources = [];

            foreach ($external_sources as $source) {
                if (in_array($source['id'], $sourceIds) && $source['enabled']) {
                    $enabled_sources[] = $source;
                }
            }

            if (!empty($enabled_sources)) {
                $external_result = self::fetch_all_external_events($enabled_sources, $include_debug);
                $events = array_merge($events, $external_result['events']);
                foreach ($external_result['sources'] as $id => $source_info) {
                    $sources[$id] = $source_info;
                }
                if ($include_debug) {
                    $debug['external_sources'] = $external_result['_debug'];
                }
            }
        }

        if ($include_debug) {
            $t_sort = microtime(true);
        }

        // Get sort order from request
        $order = isset($_GET['order']) ? strtoupper(sanitize_text_field($_GET['order'])) : 'ASC';
        if ($order !== 'ASC' && $order !== 'DESC') {
            $order = 'ASC';
        }

        // Sort all events by date
        usort($events, function($a, $b) use ($order) {
            if (!isset($a['meta']['event_start_date'])) {
                return 1;
            }
            if (!isset($b['meta']['event_start_date'])) {
                return -1;
            }

            $dateA = $a['meta']['event_start_date'] . ' ' . (isset($a['meta']['event_start_time']) ? $a['meta']['event_start_time'] : '00:00:00');
            $dateB = $b['meta']['event_start_date'] . ' ' . (isset($b['meta']['event_start_time']) ? $b['meta']['event_start_time'] : '00:00:00');

            $timeA = strtotime($dateA);
            $timeB = strtotime($dateB);

            if ($timeA === false && $timeB === false) {
                return 0;
            } elseif ($timeA === false) {
                return 1;
            } elseif ($timeB === false) {
                return -1;
            }

            if ($order === 'DESC') {
                return $timeB - $timeA;
            }
            return $timeA - $timeB;
        });

        // Apply pagination
        $total_events = count($events);
        $total_pages = ceil($total_events / $per_page);
        $page = min($page, max(1, $total_pages));
        $offset = ($page - 1) * $per_page;
        $paginated_events = array_slice($events, $offset, $per_page);

        if ($include_debug) {
            $debug['sorting_pagination_ms'] = round((microtime(true) - $t_sort) * 1000);
            $debug['total_events_before_pagination'] = $total_events;
            $debug['total_duration_ms'] = round((microtime(true) - $t_total) * 1000);
        }

        error_reporting($previous_error_reporting);

        $response_data = [
            'events' => $paginated_events,
            'sources' => array_values($sources),
            'pagination' => [
                'total' => $total_events,
                'per_page' => $per_page,
                'current_page' => $page,
                'total_pages' => $total_pages
            ]
        ];

        if ($include_debug) {
            $response_data['_debug'] = $debug;
        }

        return new \WP_REST_Response($response_data);
    }

    /**
     * Get distinct filter facet values across the full (unpaginated) result set.
     *
     * Accepts the same scope parameters as get_events (event_type, service_body,
     * categories, tags, source_ids, status, date range). Returns distinct values
     * for the four display filters so the frontend filter bar can populate its
     * dropdowns from the actual data — including service bodies surfaced by
     * external feeds.
     *
     * @return \WP_REST_Response
     */
    public static function get_events_facets() {
        $previous_error_reporting = error_reporting();
        error_reporting(E_ERROR | E_PARSE);

        $events = [];
        $sources = [];

        $sourceIds = isset($_GET['source_ids']) ?
            array_map('trim', array_filter(explode(',', sanitize_text_field(wp_unslash($_GET['source_ids']))))) :
            [];

        if (empty($sourceIds) || in_array('local', $sourceIds)) {
            $local_events = self::get_local_events($_GET);
            $sources['local'] = [
                'id' => 'local',
                'name' => 'Local Events',
                'url' => get_site_url(),
                'service_bodies' => self::get_local_service_bodies(),
            ];
            $events = array_merge($events, array_map(function ($event) {
                $event['source_id'] = 'local';
                return $event;
            }, $local_events));
        }

        if (!empty($sourceIds)) {
            $external_sources = get_option('mayo_external_sources', []);
            $enabled_sources = [];
            foreach ($external_sources as $source) {
                if (in_array($source['id'], $sourceIds) && !empty($source['enabled'])) {
                    $enabled_sources[] = $source;
                }
            }
            if (!empty($enabled_sources)) {
                $external_result = self::fetch_all_external_events($enabled_sources, false);
                $events = array_merge($events, $external_result['events']);
                foreach ($external_result['sources'] as $id => $source_info) {
                    $sources[$id] = $source_info;
                }
            }
        }

        // Event type is a fixed enumeration, so the facet is always the canonical
        // list (not scanned from event meta) — otherwise types with no scheduled
        // events would silently drop out of the filter. service_body / categories /
        // tags below remain legitimately data-derived.
        $event_types = self::EVENT_TYPES;
        $service_bodies = [];
        $service_body_seen = [];
        $categories = [];
        $category_seen = [];
        $tags = [];
        $tag_seen = [];

        foreach ($events as $event) {
            $service_body_id = isset($event['meta']['service_body']) ? trim((string) $event['meta']['service_body']) : '';
            if ($service_body_id !== '') {
                $source_id = isset($event['source_id']) ? (string) $event['source_id'] : 'local';
                $key = $source_id . ':' . $service_body_id;
                if (!isset($service_body_seen[$key])) {
                    $service_body_seen[$key] = true;
                    $service_bodies[] = [
                        'id' => $service_body_id,
                        'name' => self::resolve_service_body_name($service_body_id, $source_id, $sources),
                        'source_id' => $source_id,
                    ];
                }
            }

            if (!empty($event['categories']) && is_array($event['categories'])) {
                foreach ($event['categories'] as $term) {
                    $slug = isset($term['slug']) ? (string) $term['slug'] : '';
                    if ($slug === '' || isset($category_seen[$slug])) {
                        continue;
                    }
                    $category_seen[$slug] = true;
                    $categories[] = [
                        'slug' => $slug,
                        'name' => html_entity_decode(isset($term['name']) ? (string) $term['name'] : $slug, ENT_QUOTES, 'UTF-8'),
                    ];
                }
            }

            if (!empty($event['tags']) && is_array($event['tags'])) {
                foreach ($event['tags'] as $term) {
                    $slug = isset($term['slug']) ? (string) $term['slug'] : '';
                    if ($slug === '' || isset($tag_seen[$slug])) {
                        continue;
                    }
                    $tag_seen[$slug] = true;
                    $tags[] = [
                        'slug' => $slug,
                        'name' => html_entity_decode(isset($term['name']) ? (string) $term['name'] : $slug, ENT_QUOTES, 'UTF-8'),
                    ];
                }
            }
        }

        sort($event_types);
        usort($service_bodies, function ($a, $b) {
            return strcasecmp($a['name'], $b['name']);
        });
        usort($categories, function ($a, $b) {
            return strcasecmp($a['name'], $b['name']);
        });
        usort($tags, function ($a, $b) {
            return strcasecmp($a['name'], $b['name']);
        });

        error_reporting($previous_error_reporting);

        return new \WP_REST_Response([
            'event_types' => $event_types,
            'service_bodies' => $service_bodies,
            'categories' => $categories,
            'tags' => $tags,
        ]);
    }

    /**
     * Look up the human-readable name for a service body, given its source.
     *
     * Local service bodies come from the configured BMLT root server; external
     * ones come from the per-source service_bodies array populated by
     * fetch_all_external_events().
     *
     * @param string $id Service body ID
     * @param string $source_id Source ID ('local' or external source id)
     * @param array  $sources Sources array keyed by source id
     * @return string Resolved name (defaults to the ID when not found)
     */
    private static function resolve_service_body_name($id, $source_id, $sources) {
        if (isset($sources[$source_id]['service_bodies']) && is_array($sources[$source_id]['service_bodies'])) {
            foreach ($sources[$source_id]['service_bodies'] as $body) {
                if (isset($body['id']) && (string) $body['id'] === (string) $id) {
                    return html_entity_decode((string) ($body['name'] ?? $id), ENT_QUOTES, 'UTF-8');
                }
            }
        }
        return (string) $id;
    }

    /**
     * Fetch local service bodies from the configured BMLT root server.
     *
     * Mirrors the per-source service body list that external sources publish so
     * the facets endpoint can resolve local service body IDs to names.
     *
     * @return array
     */
    private static function get_local_service_bodies() {
        $settings = get_option('mayo_settings', []);
        $root = isset($settings['bmlt_root_server']) ? trim((string) $settings['bmlt_root_server']) : '';
        if ($root === '') {
            return [];
        }
        $url = rtrim($root, '/') . '/client_interface/json/?switcher=GetServiceBodies';
        $response = wp_remote_get($url, ['timeout' => 5]);
        if (is_wp_error($response)) {
            return [];
        }
        $body = wp_remote_retrieve_body($response);
        $decoded = json_decode($body, true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Get event details by slug
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public static function get_event_details($request) {
        $slug = $request['slug'];
        $query = new \WP_Query([
            'post_type' => 'mayo_event',
            'name' => $slug,
            'posts_per_page' => 1,
        ]);

        if ($query->have_posts()) {
            $query->the_post();
            $post = get_post();
            $event = self::format_event($post);
            wp_reset_postdata();

            return rest_ensure_response(self::apply_requested_occurrence($post, $event, $request));
        }

        return new \WP_Error('no_event', 'Event not found', ['status' => 404]);
    }

    /**
     * Get event details by post ID.
     *
     * Used by the event details page, including previews of unpublished
     * (Pending Review, Draft, Scheduled) events, whose URLs have no
     * `/mayo/<slug>/` path. Published events are returned to anyone, the
     * same as the slug endpoint. Any other status is returned only to a
     * user who can edit the event; everyone else gets the same 404 as a
     * missing event, so unpublished events are never exposed.
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public static function get_event_details_by_id($request) {
        $id = intval($request['id']);
        $post = $id > 0 ? get_post($id) : null;

        if (!$post || $post->post_type !== 'mayo_event' || !self::current_user_can_view_event($post)) {
            return new \WP_Error('no_event', 'Event not found', ['status' => 404]);
        }

        return rest_ensure_response(self::apply_requested_occurrence($post, self::format_event($post), $request));
    }

    /**
     * Show the occurrence a details request asks for. [#351]
     *
     * Recurring events get the occurrence starting on the request's
     * `date` (YYYY-MM-DD) parameter, or the next upcoming one.
     *
     * @param \WP_Post        $post    Event post.
     * @param array           $event   Formatted event (from format_event).
     * @param \WP_REST_Request $request Details request.
     * @return array
     */
    private static function apply_requested_occurrence($post, $event, $request) {
        $requested = isset($request['date']) && is_string($request['date'])
            ? sanitize_text_field($request['date'])
            : '';
        return self::apply_occurrence($post, $event, $requested, new DateTime('now', wp_timezone()));
    }

    /**
     * Whether the current user may see an event's details.
     *
     * @param \WP_Post $post
     * @return bool
     */
    private static function current_user_can_view_event($post) {
        if ($post->post_status === 'publish') {
            return true;
        }

        if (in_array($post->post_status, ['trash', 'auto-draft', 'inherit'], true)) {
            return false;
        }

        return current_user_can('edit_post', $post->ID);
    }

    /**
     * Swap a recurring event's stored start/end dates for those of one occurrence.
     *
     * Picks the occurrence starting on $requested_date if it exists, otherwise the
     * first occurrence that has not ended by $now (so a multi-day occurrence in
     * progress still counts, and today's occurrence moves on once its end time
     * has passed). Skipped occurrences, including a skipped series start date, and
     * dates after the recurrence end date are never returned. If no occurrence
     * qualifies, the event is returned as stored. Non-recurring events are
     * returned unchanged.
     *
     * @param \WP_Post           $post           Event post
     * @param array              $event          Formatted event (from format_event)
     * @param string             $requested_date Requested occurrence start date (Y-m-d) or ''
     * @param \DateTimeInterface $now            Current time
     * @return array
     */
    public static function apply_occurrence($post, $event, $requested_date, $now) {
        $pattern = get_post_meta($post->ID, 'recurring_pattern', true);
        if (empty($pattern) || !is_array($pattern) || empty($pattern['type']) || $pattern['type'] === 'none') {
            return $event;
        }

        $stored_start = get_post_meta($post->ID, 'event_start_date', true);
        if (empty($stored_start)) {
            return $event;
        }

        try {
            $occurrences = self::generate_recurring_events($post, $pattern);
        } catch (\Exception $e) {
            return $event;
        }

        // The series start date is itself the first occurrence, unless it was skipped.
        $skipped = get_post_meta($post->ID, 'skipped_occurrences', true);
        if (!is_array($skipped) || !in_array($stored_start, $skipped, true)) {
            $first = $event;
            $first['recurring'] = true;
            array_unshift($occurrences, $first);
        }

        $valid_request = preg_match('/^\d{4}-\d{2}-\d{2}$/', $requested_date) === 1;
        $next = null;
        foreach ($occurrences as $occurrence) {
            $start = $occurrence['meta']['event_start_date'] ?? '';
            if ($valid_request && $start === $requested_date) {
                return $occurrence;
            }
            if ($next === null && !self::occurrence_has_ended($occurrence, $now)) {
                $next = $occurrence;
                if (!$valid_request) {
                    break;
                }
            }
        }

        return $next ?? $event;
    }

    /**
     * Whether an occurrence's end (date and time, in the event's timezone) is before $now.
     *
     * Matches the event list: with no end time, the occurrence lasts until the end of its last day.
     *
     * @param array              $occurrence Formatted occurrence
     * @param \DateTimeInterface $now        Current time
     * @return bool
     */
    private static function occurrence_has_ended($occurrence, $now) {
        $meta = $occurrence['meta'] ?? [];
        $start = $meta['event_start_date'] ?? '';
        $end = $meta['event_end_date'] ?? '';
        if ($end === '' || $end < $start) {
            $end = $start;
        }
        if ($end === '') {
            return true;
        }

        try {
            $tz = !empty($meta['timezone']) ? new \DateTimeZone($meta['timezone']) : wp_timezone();
        } catch (\Exception $e) {
            $tz = wp_timezone();
        }

        $end_time = !empty($meta['event_end_time']) ? $meta['event_end_time'] : '23:59:59';
        $parts = explode(':', $end_time);

        try {
            $ends_at = new DateTime($end, $tz);
        } catch (\Exception $e) {
            return true;
        }
        $ends_at->setTime((int)($parts[0] ?? 23), (int)($parts[1] ?? 59), (int)($parts[2] ?? 59));

        return $ends_at < $now;
    }

    /**
     * Search events (local only)
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response
     */
    public static function search_events($request) {
        $search = isset($request['search']) ? sanitize_text_field($request['search']) : '';
        $limit = isset($request['limit']) ? intval($request['limit']) : 20;
        $include = isset($request['include']) ? sanitize_text_field($request['include']) : '';

        $args = [
            'post_type' => 'mayo_event',
            'post_status' => 'publish',
            'posts_per_page' => $limit,
            'orderby' => 'meta_value',
            'meta_key' => 'event_start_date',
            'order' => 'ASC',
        ];

        if (!empty($include)) {
            $ids = array_map('intval', explode(',', $include));
            $args['post__in'] = $ids;
            $args['posts_per_page'] = count($ids);
        } elseif (!empty($search)) {
            $args['s'] = $search;
        }

        $posts = get_posts($args);

        $events = [];
        foreach ($posts as $post) {
            $events[] = [
                'id' => $post->ID,
                'title' => html_entity_decode($post->post_title, ENT_QUOTES, 'UTF-8'),
                'start_date' => get_post_meta($post->ID, 'event_start_date', true),
                'permalink' => get_permalink($post->ID),
                'edit_link' => get_edit_post_link($post->ID, 'raw'),
            ];
        }

        return new \WP_REST_Response([
            'events' => $events
        ]);
    }

    /**
     * Search all events (local + external)
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response
     */
    public static function search_all_events($request) {
        $search = isset($request['search']) ? sanitize_text_field($request['search']) : '';
        $per_page = isset($request['per_page']) ? intval($request['per_page']) : 20;
        $page = isset($request['page']) ? max(1, intval($request['page'])) : 1;
        $hide_past = isset($request['hide_past']) ? filter_var($request['hide_past'], FILTER_VALIDATE_BOOLEAN) : true;

        if (isset($request['limit']) && !isset($request['per_page'])) {
            $per_page = intval($request['limit']);
        }

        $today = wp_date('Y-m-d');
        $all_events = [];

        // Search local events
        $local_args = [
            'post_type' => 'mayo_event',
            'post_status' => 'publish',
            'posts_per_page' => -1,
            'orderby' => 'meta_value',
            'meta_key' => 'event_start_date',
            'order' => 'ASC',
        ];

        if (!empty($search)) {
            $local_args['s'] = $search;
        }

        if ($hide_past) {
            $local_args['meta_query'] = [
                [
                    'key' => 'event_start_date',
                    'value' => $today,
                    'compare' => '>=',
                    'type' => 'DATE',
                ],
            ];
        }

        $local_posts = get_posts($local_args);

        foreach ($local_posts as $post) {
            $all_events[] = [
                'id' => $post->ID,
                'title' => html_entity_decode($post->post_title, ENT_QUOTES, 'UTF-8'),
                'slug' => $post->post_name,
                'start_date' => get_post_meta($post->ID, 'event_start_date', true),
                'permalink' => get_permalink($post->ID),
                'source' => [
                    'type' => 'local',
                    'id' => 'local',
                    'name' => 'Local',
                ],
            ];
        }

        // Search external sources
        $external_sources = get_option('mayo_external_sources', []);

        foreach ($external_sources as $source) {
            if (empty($source['enabled']) || empty($source['url'])) {
                continue;
            }

            try {
                $params = ['per_page' => 100];
                if (!empty($search)) {
                    $params['search'] = $search;
                }

                $url = add_query_arg($params, trailingslashit($source['url']) . 'wp-json/event-manager/v1/events');

                $response = wp_remote_get($url, [
                    'timeout' => 10,
                    'sslverify' => true
                ]);

                if (is_wp_error($response)) {
                    continue;
                }

                $body = wp_remote_retrieve_body($response);
                $data = json_decode($body, true);

                $events = isset($data['events']) ? $data['events'] : $data;

                if (!is_array($events)) {
                    continue;
                }

                $source_name = $source['name'] ?? parse_url($source['url'], PHP_URL_HOST);
                $source_host = parse_url($source['url'], PHP_URL_HOST);

                foreach ($events as $event) {
                    $title = $event['title'] ?? 'Untitled Event';
                    if (is_array($title) && isset($title['rendered'])) {
                        $title = $title['rendered'];
                    }
                    $title = html_entity_decode($title, ENT_QUOTES, 'UTF-8');

                    if (!empty($search)) {
                        if (stripos($title, $search) === false) {
                            continue;
                        }
                    }

                    $start_date = $event['meta']['event_start_date'] ?? ($event['start_date'] ?? '');

                    if ($hide_past && !empty($start_date) && $start_date < $today) {
                        continue;
                    }

                    $permalink = $event['link'] ?? $event['permalink'] ?? (trailingslashit($source['url']) . 'event/' . ($event['slug'] ?? $event['id']));

                    $all_events[] = [
                        'id' => $event['id'] ?? 0,
                        'title' => $title,
                        'slug' => $event['slug'] ?? '',
                        'start_date' => $start_date,
                        'permalink' => $permalink,
                        'source' => [
                            'type' => 'external',
                            'id' => $source['id'],
                            'name' => $source_name,
                            'url' => $source_host,
                        ],
                    ];
                }
            } catch (\Exception $e) {
                error_log('Error searching external source ' . $source['url'] . ': ' . $e->getMessage());
                continue;
            }
        }

        // Sort all events by start_date
        usort($all_events, function($a, $b) {
            $dateA = $a['start_date'] ?? '';
            $dateB = $b['start_date'] ?? '';
            return strcmp($dateA, $dateB);
        });

        // Calculate pagination
        $total = count($all_events);
        $total_pages = ceil($total / $per_page);
        $offset = ($page - 1) * $per_page;

        $paginated_events = array_slice($all_events, $offset, $per_page);

        return new \WP_REST_Response([
            'events' => $paginated_events,
            'total' => $total,
            'total_pages' => $total_pages,
            'page' => $page,
            'per_page' => $per_page,
        ]);
    }

    /**
     * Get event by ID
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public static function get_event_by_id($request) {
        $id = intval($request['id']);
        $post = get_post($id);

        if (!$post || $post->post_type !== 'mayo_event' || $post->post_status !== 'publish') {
            return new \WP_Error('not_found', 'Event not found', ['status' => 404]);
        }

        return new \WP_REST_Response([
            'id' => $post->ID,
            'title' => html_entity_decode($post->post_title, ENT_QUOTES, 'UTF-8'),
            'start_date' => get_post_meta($post->ID, 'event_start_date', true),
            'end_date' => get_post_meta($post->ID, 'event_end_date', true),
            'start_time' => get_post_meta($post->ID, 'event_start_time', true),
            'end_time' => get_post_meta($post->ID, 'event_end_time', true),
            'permalink' => get_permalink($post->ID),
            'edit_link' => get_edit_post_link($post->ID, 'raw'),
        ]);
    }

    /**
     * Format event data for API response
     *
     * @param int|\WP_Post $post_id Post ID or post object
     * @return array|null
     */
    public static function format_event($post_id) {
        $post = get_post($post_id);

        if (!$post) {
            return null;
        }

        $data = [
            'id' => $post->ID,
            'title' => [
                'rendered' => html_entity_decode(get_the_title($post), ENT_QUOTES, 'UTF-8')
            ],
            'content' => [
                'rendered' => DescriptionLinkifier::render($post->post_content)
            ],
            'link' => get_permalink($post),
            'meta' => [
                'event_start_date' => '',
                'event_end_date' => '',
                'event_start_time' => '',
                'event_end_time' => '',
                'timezone' => '',
                'event_type' => '',
                'service_body' => '',
                'location_name' => '',
                'location_address' => '',
                'location_details' => '',
            ]
        ];

        // Get featured image
        if (has_post_thumbnail($post)) {
            $data['featured_image'] = get_the_post_thumbnail_url($post, 'large');
        }

        // Get event meta fields
        $meta_fields = [
            'event_type',
            'event_start_date',
            'event_end_date',
            'event_start_time',
            'event_end_time',
            'timezone',
            'recurring_pattern',
            'location_name',
            'location_address',
            'location_details',
            'service_body',
        ];

        foreach ($meta_fields as $field) {
            $value = get_post_meta($post->ID, $field, true);
            if ($value) {
                $data['meta'][$field] = $value;
            }
        }

        // Get categories and tags
        $data['categories'] = TaxonomyQuery::get_terms($post, 'category');
        $data['tags'] = TaxonomyQuery::get_terms($post, 'post_tag');

        // Get linked announcements
        $data['linked_announcements'] = Announcement::get_announcements_for_event($post->ID);

        return $data;
    }

    /**
     * Build email content for event notifications
     *
     * @param array $params Event parameters
     * @param string $subject_template Subject template with %s placeholders
     * @param string $view_url URL for viewing the event
     * @return array Array with 'subject' and 'message' keys
     */
    public static function build_event_email_content($params, $subject_template, $view_url) {
        // Get service body name using helper
        $service_body_id = sanitize_text_field($params['service_body']);
        $service_body_name = ServiceBodyLookup::get_name($service_body_id);

        // Format recurring pattern information
        $recurring_info = '';
        if (!empty($params['recurring_pattern'])) {
            $recurring_pattern = is_string($params['recurring_pattern'])
                ? json_decode($params['recurring_pattern'], true)
                : $params['recurring_pattern'];

            if (is_array($recurring_pattern) && isset($recurring_pattern['type']) && $recurring_pattern['type'] !== 'none') {
                $recurring_info = "\n" . __('Recurring Pattern:', 'mayo-events-manager') . ' ';
                switch ($recurring_pattern['type']) {
                    case 'daily':
                        $recurring_info .= __('Daily', 'mayo-events-manager');
                        if (isset($recurring_pattern['interval']) && $recurring_pattern['interval'] > 1) {
                            /* translators: %d: interval days */
                            $recurring_info .= ' ' . sprintf(__('(every %d days)', 'mayo-events-manager'), $recurring_pattern['interval']);
                        }
                        break;
                    case 'weekly':
                        $recurring_info .= __('Weekly', 'mayo-events-manager');
                        if (isset($recurring_pattern['interval']) && $recurring_pattern['interval'] > 1) {
                            /* translators: %d: interval weeks */
                            $recurring_info .= ' ' . sprintf(__('(every %d weeks)', 'mayo-events-manager'), $recurring_pattern['interval']);
                        }
                        if (!empty($recurring_pattern['weekdays'])) {
                            $weekdays = [
                                __('Sunday', 'mayo-events-manager'),
                                __('Monday', 'mayo-events-manager'),
                                __('Tuesday', 'mayo-events-manager'),
                                __('Wednesday', 'mayo-events-manager'),
                                __('Thursday', 'mayo-events-manager'),
                                __('Friday', 'mayo-events-manager'),
                                __('Saturday', 'mayo-events-manager'),
                            ];
                            $selected_days = array_map(function($day) use ($weekdays) {
                                return $weekdays[$day] ?? '';
                            }, $recurring_pattern['weekdays']);
                            /* translators: %s: comma-separated list of weekdays */
                            $recurring_info .= ' ' . sprintf(__('on %s', 'mayo-events-manager'), implode(', ', array_filter($selected_days)));
                        }
                        break;
                    case 'monthly':
                        $recurring_info .= __('Monthly', 'mayo-events-manager');
                        if (isset($recurring_pattern['interval']) && $recurring_pattern['interval'] > 1) {
                            /* translators: %d: interval months */
                            $recurring_info .= ' ' . sprintf(__('(every %d months)', 'mayo-events-manager'), $recurring_pattern['interval']);
                        }
                        if (isset($recurring_pattern['monthlyType']) && $recurring_pattern['monthlyType'] === 'date' && isset($recurring_pattern['monthlyDate'])) {
                            /* translators: %s: day of the month */
                            $recurring_info .= ' ' . sprintf(__('on day %s', 'mayo-events-manager'), $recurring_pattern['monthlyDate']);
                        } elseif (isset($recurring_pattern['monthlyType']) && $recurring_pattern['monthlyType'] === 'relative' && isset($recurring_pattern['monthlyWeekday'])) {
                            $day_names = [
                                __('Sunday', 'mayo-events-manager'),
                                __('Monday', 'mayo-events-manager'),
                                __('Tuesday', 'mayo-events-manager'),
                                __('Wednesday', 'mayo-events-manager'),
                                __('Thursday', 'mayo-events-manager'),
                                __('Friday', 'mayo-events-manager'),
                                __('Saturday', 'mayo-events-manager'),
                            ];
                            $week_ordinals = [
                                1 => __('first', 'mayo-events-manager'),
                                2 => __('second', 'mayo-events-manager'),
                                3 => __('third', 'mayo-events-manager'),
                                4 => __('fourth', 'mayo-events-manager'),
                                5 => __('fifth', 'mayo-events-manager'),
                            ];
                            list($anchor_week, $anchor_weekday) = array_map('intval', explode(',', $recurring_pattern['monthlyWeekday']));
                            $week_text = $anchor_week > 0
                                ? ($week_ordinals[$anchor_week] ?? $anchor_week)
                                : __('last', 'mayo-events-manager');
                            $anchor_day_name = $day_names[$anchor_weekday] ?? '';
                            $target_day_name = $day_names[max(0, min(6, (int)($recurring_pattern['relativeOffsetWeekday'] ?? 1)))] ?? '';
                            $direction = (isset($recurring_pattern['relativeOffsetDirection']) && $recurring_pattern['relativeOffsetDirection'] === 'after')
                                ? __('after', 'mayo-events-manager')
                                : __('before', 'mayo-events-manager');
                            /* translators: 1: target weekday (e.g. "Monday"), 2: "before"/"after", 3: ordinal week (e.g. "third"), 4: anchor weekday (e.g. "Tuesday") */
                            $recurring_info .= ' ' . sprintf(__('on the %1$s %2$s the %3$s %4$s', 'mayo-events-manager'), $target_day_name, $direction, $week_text, $anchor_day_name);
                        } elseif (isset($recurring_pattern['monthlyWeekday'])) {
                            /* translators: %s: ordinal weekday description, e.g. "first Monday" */
                            $recurring_info .= ' ' . sprintf(__('on %s', 'mayo-events-manager'), $recurring_pattern['monthlyWeekday']);
                        }
                        break;
                    case 'yearly':
                        $recurring_info .= __('Annually', 'mayo-events-manager');
                        if (isset($recurring_pattern['interval']) && $recurring_pattern['interval'] > 1) {
                            /* translators: %d: interval years */
                            $recurring_info .= ' ' . sprintf(__('(every %d years)', 'mayo-events-manager'), $recurring_pattern['interval']);
                        }
                        break;
                }

                if (!empty($recurring_pattern['endDate'])) {
                    /* translators: %s: end date */
                    $recurring_info .= ' ' . sprintf(__('until %s', 'mayo-events-manager'), $recurring_pattern['endDate']);
                }
            }
        }

        // Format location information
        $location_info = '';
        if (!empty($params['location_name']) || !empty($params['location_address']) || !empty($params['location_details'])) {
            $location_info = "\n" . __('Location:', 'mayo-events-manager');
            if (!empty($params['location_name'])) {
                $location_info .= "\n  " . __('Name:', 'mayo-events-manager') . ' ' . sanitize_text_field($params['location_name']);
            }
            if (!empty($params['location_address'])) {
                $location_info .= "\n  " . __('Address:', 'mayo-events-manager') . ' ' . sanitize_text_field($params['location_address']);
            }
            if (!empty($params['location_details'])) {
                $location_info .= "\n  " . __('Details:', 'mayo-events-manager') . ' ' . sanitize_text_field($params['location_details']);
            }
        }

        // Format categories and tags
        $categories_info = '';
        if (!empty($params['categories'])) {
            $categories_info = "\n" . __('Categories:', 'mayo-events-manager') . ' ' . sanitize_text_field($params['categories']);
        }

        $tags_info = '';
        if (!empty($params['tags'])) {
            $tags_info = "\n" . __('Tags:', 'mayo-events-manager') . ' ' . sanitize_text_field($params['tags']);
        }

        // Check for file attachments
        $file_names = FileUpload::get_uploaded_file_names();
        $attachments_info = '';
        if (!empty($file_names)) {
            $attachments_info = "\n" . __('Attachments:', 'mayo-events-manager') . ' ' . implode(', ', $file_names);
        }

        // Build subject and message
        $subject = sprintf($subject_template, sanitize_text_field($params['event_name']));

        $lines = [];
        /* translators: %s: event name */
        $lines[] = sprintf(__('Event Name: %s', 'mayo-events-manager'), sanitize_text_field($params['event_name']));
        /* translators: %s: event type */
        $lines[] = sprintf(__('Event Type: %s', 'mayo-events-manager'), sanitize_text_field($params['event_type']));
        /* translators: 1: service body name, 2: service body ID */
        $lines[] = sprintf(__('Service Body: %1$s (ID: %2$s)', 'mayo-events-manager'), $service_body_name, $service_body_id);
        /* translators: %s: start date */
        $lines[] = sprintf(__('Start Date: %s', 'mayo-events-manager'), sanitize_text_field($params['event_start_date']));
        /* translators: %s: start time */
        $lines[] = sprintf(__('Start Time: %s', 'mayo-events-manager'), sanitize_text_field($params['event_start_time']));
        /* translators: %s: end date */
        $lines[] = sprintf(__('End Date: %s', 'mayo-events-manager'), sanitize_text_field($params['event_end_date']));
        /* translators: %s: end time */
        $lines[] = sprintf(__('End Time: %s', 'mayo-events-manager'), sanitize_text_field($params['event_end_time']));
        /* translators: %s: timezone */
        $lines[] = sprintf(__('Timezone: %s', 'mayo-events-manager'), sanitize_text_field($params['timezone']));
        /* translators: %s: contact name */
        $lines[] = sprintf(__('Contact Name: %s', 'mayo-events-manager'), sanitize_text_field($params['contact_name']));
        /* translators: %s: contact email */
        $lines[] = sprintf(__('Contact Email: %s', 'mayo-events-manager'), sanitize_email($params['email']));
        /* translators: %s: contact phone */
        $lines[] = sprintf(__('Contact Phone: %s', 'mayo-events-manager'), sanitize_text_field($params['phone'] ?? ''));

        $message = implode("\n", $lines)
            . $recurring_info
            . $location_info
            . $categories_info
            . $tags_info
            . $attachments_info
            . "\n\n"
            . __('Description:', 'mayo-events-manager') . "\n"
            . sanitize_textarea_field($params['description'] ?? '') . "\n\n"
            /* translators: %s: URL to view the event */
            . sprintf(__('View the event: %s', 'mayo-events-manager'), $view_url);

        return [
            'subject' => $subject,
            'message' => $message
        ];
    }

    /**
     * Send event submission email notification
     *
     * @param int $post_id Post ID
     * @param array $params Event parameters
     */
    private static function send_event_submission_email($post_id, $params) {
        $to = EmailNotification::get_notification_recipients();

        /* translators: %s: event name */
        $subject_template = __('New Event Submission: %s', 'mayo-events-manager');
        $view_url = admin_url('post.php?post=' . $post_id . '&action=edit');

        $email_content = self::build_event_email_content($params, $subject_template, $view_url);

        wp_mail($to, $email_content['subject'], $email_content['message']);
    }

    /**
     * Canonical post_status string for event queries.
     *
     * Comma-separated values are trimmed and lowercased. Characters that are
     * not part of a status slug are removed. An empty result means published
     * events.
     *
     * @param mixed $status Raw status value.
     * @return string
     */
    public static function normalize_status_param($status) {
        if (!is_string($status)) {
            return 'publish';
        }

        $parts = [];
        foreach (explode(',', strtolower($status)) as $part) {
            $part = preg_replace('/[^a-z0-9_-]/', '', trim($part));
            if (is_string($part) && $part !== '') {
                $parts[] = $part;
            }
        }

        $parts = array_values(array_unique($parts));
        if (empty($parts) || $parts === ['publish']) {
            return 'publish';
        }

        return implode(',', $parts);
    }

    /**
     * Token for a non-published status configured on the event-list shortcode.
     *
     * The token is derived from the site auth salt so a configured list can
     * request that status, including from a cached page. It matches only the
     * exact status string it was created for.
     *
     * @param string $status Status the shortcode is allowed to request.
     * @return string
     */
    public static function create_status_token($status) {
        $status = self::normalize_status_param($status);
        return hash_hmac('sha256', 'mayo_event_list_status:' . $status, wp_salt('auth'));
    }

    /**
     * Decide which post_status a public events query may use.
     *
     * Requests use published events unless the current user can edit posts,
     * or the request includes the token issued for that exact status.
     *
     * @param array $params Request parameters.
     * @return string
     */
    private static function resolve_query_status($params) {
        $raw = (isset($params['status']) && is_string($params['status'])) ? $params['status'] : 'publish';
        $status = self::normalize_status_param(sanitize_text_field(wp_unslash($raw)));

        if ($status === 'publish' || current_user_can('edit_posts')) {
            return $status;
        }

        $token = (isset($params['status_token']) && is_string($params['status_token']))
            ? sanitize_text_field(wp_unslash($params['status_token']))
            : '';

        if (self::status_token_is_valid($status, $token)) {
            return $status;
        }

        return 'publish';
    }

    /**
     * Whether a status token was issued for this exact status.
     *
     * @param string $status Normalized status.
     * @param string $token  Token from the request.
     * @return bool
     */
    private static function status_token_is_valid($status, $token) {
        $token = trim((string) $token);
        if ($token === '') {
            return false;
        }

        return hash_equals(self::create_status_token($status), $token);
    }

    /**
     * Get local events with filtering
     *
     * @param array $params Query parameters
     * @return array
     */
    private static function get_local_events($params) {
        $is_archive = false;

        if (isset($params['archive'])) {
            $archive = sanitize_text_field(wp_unslash($params['archive']));
            if ($archive === 'true') {
                $is_archive = true;
            }
        }

        $status = self::resolve_query_status($params);
        $eventType = isset($params['event_type']) ? sanitize_text_field(wp_unslash($params['event_type'])) : '';
        $serviceBody = isset($params['service_body']) ? sanitize_text_field(wp_unslash($params['service_body'])) : '';
        $relation = isset($params['relation']) ? sanitize_text_field(wp_unslash($params['relation'])) : 'AND';
        $categories = isset($params['categories']) ? sanitize_text_field(wp_unslash($params['categories'])) : '';
        $categoryRelation = isset($params['category_relation']) ? strtoupper(sanitize_text_field(wp_unslash($params['category_relation']))) : 'OR';
        $tags = isset($params['tags']) ? sanitize_text_field(wp_unslash($params['tags'])) : '';
        $timezone = isset($params['timezone']) ? urldecode(sanitize_text_field(wp_unslash($params['timezone']))) : wp_timezone_string();
        $current_time = isset($params['current_time']) ? sanitize_text_field(wp_unslash($params['current_time'])) : null;

        $range_start = isset($params['start_date']) ? sanitize_text_field(wp_unslash($params['start_date'])) : null;
        $range_end = isset($params['end_date']) ? sanitize_text_field(wp_unslash($params['end_date'])) : null;
        $has_date_range = !empty($range_start) && !empty($range_end);

        // Use the browser's current time if provided, otherwise fall back to server time
        if ($current_time) {
            $today = new DateTime($current_time);
            $today->setTimezone(new \DateTimeZone($timezone));
        } else {
            $today = new DateTime('now', new \DateTimeZone($timezone));
        }
        // Keep the actual current time - don't reset to midnight

        $events = [];

        // Get non-recurring events
        $non_recurring_events = self::query_events($status, $eventType, $serviceBody, $relation, $categories, $categoryRelation, $tags, null);
        $events = array_merge($events, $non_recurring_events);

        // Get recurring events
        $recurring_meta_query = [
            [
                'key' => 'recurring_pattern',
                'compare' => 'EXISTS'
            ],
            [
                'key' => 'recurring_pattern',
                'value' => 'none',
                'compare' => '!='
            ]
        ];

        foreach (self::build_event_type_meta_query($eventType) as $row) {
            $recurring_meta_query[] = $row;
        }

        if (!empty($serviceBody)) {
            $service_bodies = array_map('trim', explode(',', $serviceBody));
            $recurring_meta_query[] = [
                'key' => 'service_body',
                'value' => $service_bodies,
                'compare' => 'IN'
            ];
        }

        $recurring_meta_query['relation'] = 'AND';

        $args = [
            'post_type' => 'mayo_event',
            'posts_per_page' => -1,
            'post_status' => $status,
            'meta_query' => $recurring_meta_query,
        ];

        $taxonomy_args = TaxonomyQuery::build_taxonomy_args($categories, $categoryRelation, $tags);
        $args = array_merge($args, $taxonomy_args);

        $recurring_posts = get_posts($args);

        foreach ($recurring_posts as $post) {
            try {
                $recurring_pattern = get_post_meta($post->ID, 'recurring_pattern', true);
                $start_date = get_post_meta($post->ID, 'event_start_date', true);

                if (!$recurring_pattern || !$start_date || $recurring_pattern['type'] === 'none') {
                    continue;
                }

                $recurring_events = self::generate_recurring_events($post, $recurring_pattern);

                $filter_range_start = $has_date_range ? new DateTime($range_start) : null;
                $filter_range_end = $has_date_range ? new DateTime($range_end) : null;
                if ($filter_range_start) $filter_range_start->setTime(0, 0, 0);
                if ($filter_range_end) $filter_range_end->setTime(23, 59, 59);

                $filtered_recurring_events = array_filter($recurring_events, function($event) use ($today, $is_archive, $has_date_range, $filter_range_start, $filter_range_end, $timezone) {
                    if (!isset($event['meta']['event_start_date']) || empty($event['meta']['event_start_date'])) {
                        return false;
                    }

                    try {
                        $tz = new \DateTimeZone($timezone);
                        $start_date_str = $event['meta']['event_start_date'];
                        $start_date = new DateTime($start_date_str, $tz);
                        $start_date->setTime(0, 0, 0);

                        $end_date_str = isset($event['meta']['event_end_date']) && !empty($event['meta']['event_end_date'])
                            ? $event['meta']['event_end_date']
                            : $start_date_str;
                        $end_date = new DateTime($end_date_str, $tz);

                        // Use actual event_end_time if available, otherwise default to end of day
                        $end_time_str = isset($event['meta']['event_end_time']) && !empty($event['meta']['event_end_time'])
                            ? $event['meta']['event_end_time']
                            : '23:59:59';
                        $end_time_parts = explode(':', $end_time_str);
                        $end_date->setTime(
                            (int)($end_time_parts[0] ?? 23),
                            (int)($end_time_parts[1] ?? 59),
                            (int)($end_time_parts[2] ?? 59)
                        );

                        if ($has_date_range) {
                            return $start_date <= $filter_range_end && $end_date >= $filter_range_start;
                        }

                        if ($is_archive) {
                            return $start_date < $today && $end_date < $today;
                        } else {
                            return $start_date >= $today || $end_date >= $today;
                        }
                    } catch (\Exception $e) {
                        return false;
                    }
                });

                if (count($filtered_recurring_events) > 0) {
                    $events = array_merge($events, $filtered_recurring_events);
                }
            } catch (\Exception $e) {
                error_log('Mayo Events API: Error processing recurring event: ' . $e->getMessage());
            }
        }

        // Apply date filtering
        $range_start_dt = $has_date_range ? new DateTime($range_start) : null;
        $range_end_dt = $has_date_range ? new DateTime($range_end) : null;
        if ($range_start_dt) $range_start_dt->setTime(0, 0, 0);
        if ($range_end_dt) $range_end_dt->setTime(23, 59, 59);

        $events = array_filter($events, function($event) use ($today, $is_archive, $has_date_range, $range_start_dt, $range_end_dt, $timezone) {
            if (!isset($event['meta']['event_start_date']) || empty($event['meta']['event_start_date'])) {
                return false;
            }

            try {
                $tz = new \DateTimeZone($timezone);
                $start_date_str = $event['meta']['event_start_date'];
                $start_date = new DateTime($start_date_str, $tz);
                $start_date->setTime(0, 0, 0);

                $end_date_str = isset($event['meta']['event_end_date']) && !empty($event['meta']['event_end_date'])
                    ? $event['meta']['event_end_date']
                    : $start_date_str;
                $end_date = new DateTime($end_date_str, $tz);

                // Use actual event_end_time if available, otherwise default to end of day
                $end_time_str = isset($event['meta']['event_end_time']) && !empty($event['meta']['event_end_time'])
                    ? $event['meta']['event_end_time']
                    : '23:59:59';
                $end_time_parts = explode(':', $end_time_str);
                $end_date->setTime(
                    (int)($end_time_parts[0] ?? 23),
                    (int)($end_time_parts[1] ?? 59),
                    (int)($end_time_parts[2] ?? 59)
                );

                if ($has_date_range) {
                    return $start_date <= $range_end_dt && $end_date >= $range_start_dt;
                }

                if ($is_archive) {
                    return $start_date < $today && $end_date < $today;
                } else {
                    return $start_date >= $today || $end_date >= $today;
                }
            } catch (\Exception $e) {
                return false;
            }
        });

        return $events;
    }

    /**
     * Build the meta_query row(s) for an event_type filter string.
     *
     * Supports three token forms (comma-separated, in any combination):
     *  - a bare type ("Service")            → include via '=' / 'IN'
     *  - a dash-prefixed type ("-Celebration") → exclude via 'NOT IN'
     * Include and exclude tokens may be mixed ("Service,-Celebration"); the
     * resulting rows are AND-ed together by the caller's meta_query relation.
     *
     * @param string $eventType Raw event_type filter value.
     * @return array List of meta_query rows (0, 1, or 2 entries).
     */
    private static function build_event_type_meta_query($eventType) {
        $eventType = trim((string) $eventType);
        if ($eventType === '') {
            return [];
        }

        $includes = [];
        $excludes = [];
        foreach (array_map('trim', explode(',', $eventType)) as $token) {
            if ($token === '') {
                continue;
            }
            if (str_starts_with($token, '-')) {
                $name = trim(substr($token, 1));
                if ($name !== '') {
                    $excludes[] = $name;
                }
            } else {
                $includes[] = $token;
            }
        }

        $rows = [];
        if (!empty($includes)) {
            $rows[] = count($includes) === 1
                ? ['key' => 'event_type', 'value' => $includes[0], 'compare' => '=']
                : ['key' => 'event_type', 'value' => $includes, 'compare' => 'IN'];
        }
        if (!empty($excludes)) {
            $rows[] = ['key' => 'event_type', 'value' => $excludes, 'compare' => 'NOT IN'];
        }

        return $rows;
    }

    /**
     * Test whether a single event's type satisfies an event_type filter string.
     *
     * Uses the same token grammar as build_event_type_meta_query (comma-separated
     * includes, "-" prefixed excludes), but evaluates it in PHP against an
     * already-fetched event rather than building a WP meta_query. Used to
     * re-enforce the filter on external-feed events, whose remote may not honor
     * the forwarded param.
     *
     * @param string $eventType The event's own type (e.g. 'Service').
     * @param string $filter     Raw event_type filter value (e.g. 'Service,-Celebration').
     * @return bool True when the event should be kept.
     */
    private static function event_matches_event_type_filter($eventType, $filter) {
        $filter = trim((string) $filter);
        if ($filter === '') {
            return true;
        }

        $includes = [];
        $excludes = [];
        foreach (array_map('trim', explode(',', $filter)) as $token) {
            if ($token === '') {
                continue;
            }
            if (str_starts_with($token, '-')) {
                $name = trim(substr($token, 1));
                if ($name !== '') {
                    $excludes[] = $name;
                }
            } else {
                $includes[] = $token;
            }
        }

        $type = trim((string) $eventType);
        if (!empty($excludes) && in_array($type, $excludes, true)) {
            return false;
        }
        if (!empty($includes) && !in_array($type, $includes, true)) {
            return false;
        }
        return true;
    }

    /**
     * Test whether a single event's service body satisfies a service_body filter.
     *
     * Uses comma-separated IDs (OR within the facet), matching the local
     * meta_query IN semantics. Used to re-enforce the filter on external-feed
     * events whose remote may not honor the forwarded param.
     *
     * @param string $eventServiceBody The event's service body ID.
     * @param string $filter           Comma-separated service body IDs.
     * @return bool True when the event should be kept.
     */
    private static function event_matches_service_body_filter($eventServiceBody, $filter) {
        $filter = trim((string) $filter);
        if ($filter === '') {
            return true;
        }

        $allowed = array_filter(array_map('trim', explode(',', $filter)), function ($id) {
            return $id !== '';
        });

        if (empty($allowed)) {
            return true;
        }

        $id = trim((string) $eventServiceBody);
        return in_array($id, $allowed, true);
    }

    /**
     * Query events with given parameters
     *
     * @param string $status Post status
     * @param string $eventType Event type filter
     * @param string $serviceBody Service body filter
     * @param string $relation Meta query relation
     * @param string $categories Category filter
     * @param string $categoryRelation Category relation
     * @param string $tags Tags filter
     * @param string|null $min_date Minimum date filter
     * @return array
     */
    private static function query_events($status, $eventType, $serviceBody, $relation, $categories, $categoryRelation, $tags, $min_date = null) {
        $meta_query = [];

        foreach (self::build_event_type_meta_query($eventType) as $row) {
            $meta_query[] = $row;
        }

        if (!empty($serviceBody)) {
            $service_bodies = array_map('trim', explode(',', $serviceBody));
            $meta_query[] = [
                'key' => 'service_body',
                'value' => $service_bodies,
                'compare' => 'IN'
            ];
        }

        if (!is_null($min_date)) {
            $meta_query[] = [
                'key' => 'event_start_date',
                'value' => $min_date,
                'compare' => '>=',
                'type' => 'DATE'
            ];
        }

        if (count($meta_query) > 0) {
            $meta_query['relation'] = $relation;
        }

        $args = [
            'post_type' => 'mayo_event',
            'posts_per_page' => -1,
            'post_status' => $status,
            'meta_query' => $meta_query,
        ];

        $taxonomy_args = TaxonomyQuery::build_taxonomy_args($categories, $categoryRelation, $tags);
        $args = array_merge($args, $taxonomy_args);

        $posts = get_posts($args);
        $events = [];

        foreach ($posts as $post) {
            try {
                $events[] = self::format_event($post);
            } catch (\Exception $e) {
                error_log('Mayo Events API: Error formatting event: ' . $e->getMessage());
            }
        }

        if (!is_null($min_date)) {
            $today = new DateTime($min_date);
            $today->setTime(0, 0, 0);

            $events = array_filter($events, function($event) use ($today) {
                if (!isset($event['meta']['event_start_date']) || empty($event['meta']['event_start_date'])) {
                    return false;
                }

                try {
                    $start_date_str = $event['meta']['event_start_date'];
                    $start_date = new DateTime($start_date_str);
                    $start_date->setTime(0, 0, 0);

                    if ($start_date >= $today) {
                        return true;
                    }

                    if (isset($event['meta']['event_end_date']) && !empty($event['meta']['event_end_date'])) {
                        $end_date_str = $event['meta']['event_end_date'];
                        $end_date = new DateTime($end_date_str);
                        $end_date->setTime(23, 59, 59);
                        return $end_date >= $today;
                    }

                    return false;
                } catch (\Exception $e) {
                    return false;
                }
            });
        }

        return $events;
    }

    /**
     * Fetch events from all external sources in parallel.
     *
     * Phase 1: Fire events + settings fetches for all sources in parallel.
     * Phase 2: Parse settings to get BMLT URLs, fire BMLT fetches in parallel.
     * Phase 3: Assemble results.
     *
     * @param array $sources   Array of enabled source configurations
     * @param bool  $include_debug Whether to include debug timing info
     * @return array ['events' => [...], 'sources' => [...], '_debug' => [...]]
     */
    private static function fetch_all_external_events(array $sources, bool $include_debug): array
    {
        $all_events    = [];
        $all_sources   = [];
        $all_debug     = [];

        // --- Phase 1: Build events + settings URLs, fire in parallel ---
        $phase1_requests = [];
        $source_map      = []; // keyed by source id for quick lookup

        foreach ($sources as $source) {
            $sid = $source['id'];
            $source_map[$sid] = $source;

            // Events URL (same logic as fetch_external_events)
            $params = self::build_external_filter_params($source);
            if (isset($_GET['archive'])) {
                $params['archive'] = $_GET['archive'];
            }
            if (isset($_GET['timezone'])) {
                $params['timezone'] = $_GET['timezone'];
            }
            $params['per_page'] = 100;

            $events_url   = add_query_arg($params, trailingslashit($source['url']) . 'wp-json/event-manager/v1/events');
            $settings_url = trailingslashit($source['url']) . 'wp-json/event-manager/v1/settings';

            $phase1_requests["{$sid}:events"]   = $events_url;
            $phase1_requests["{$sid}:settings"] = $settings_url;
        }

        $phase1_results = ParallelHttp::get_multiple($phase1_requests);

        // --- Phase 2: Parse settings responses, build BMLT URLs, fire in parallel ---
        $phase2_requests = [];

        foreach ($sources as $source) {
            $sid        = $source['id'];
            $settings_r = $phase1_results["{$sid}:settings"];

            if ($settings_r['error'] !== null || $settings_r['status'] !== 200) {
                continue;
            }

            $settings = json_decode($settings_r['body'], true);
            if (empty($settings['bmlt_root_server'])) {
                continue;
            }

            $bmlt_url = add_query_arg(
                'switcher',
                'GetServiceBodies',
                trailingslashit($settings['bmlt_root_server']) . 'client_interface/json/'
            );
            $phase2_requests["{$sid}:bmlt"] = $bmlt_url;
        }

        $phase2_results = !empty($phase2_requests) ? ParallelHttp::get_multiple($phase2_requests) : [];

        // --- Phase 3: Assemble results ---
        foreach ($sources as $source) {
            $sid         = $source['id'];
            $source_debug = [];

            if ($include_debug) {
                $source_debug['source_id']  = $sid;
                $source_debug['source_url'] = $source['url'];
                $source_debug['calls']      = [];
            }

            // Parse events response
            $events_r = $phase1_results["{$sid}:events"];

            if ($include_debug) {
                $source_debug['calls']['events_fetch'] = [
                    'url'        => $phase1_requests["{$sid}:events"],
                    'duration_ms' => $events_r['duration_ms'],
                    'status'     => $events_r['error'] ?? $events_r['status'],
                    'size_bytes' => $events_r['size_bytes'],
                ];
            }

            $events = [];
            if ($events_r['error'] === null && $events_r['status'] === 200) {
                $data   = json_decode($events_r['body'], true);
                $events = isset($data['events']) ? $data['events'] : $data;
                if (!is_array($events)) {
                    $events = [];
                }
            } else {
                error_log('External Events Error for source ' . $source['url'] . ': ' . ($events_r['error'] ?? 'HTTP ' . $events_r['status']));
            }

            // Parse settings + BMLT response for service bodies
            $service_bodies = [];
            $settings_r     = $phase1_results["{$sid}:settings"];

            if ($include_debug) {
                $source_debug['calls']['service_bodies_fetch'] = [
                    'calls' => [],
                ];

                $source_debug['calls']['service_bodies_fetch']['calls']['settings_fetch'] = [
                    'url'        => $phase1_requests["{$sid}:settings"],
                    'duration_ms' => $settings_r['duration_ms'],
                    'status'     => $settings_r['error'] ?? $settings_r['status'],
                    'size_bytes' => $settings_r['size_bytes'],
                ];
            }

            if (isset($phase2_results["{$sid}:bmlt"])) {
                $bmlt_r = $phase2_results["{$sid}:bmlt"];

                if ($include_debug) {
                    $source_debug['calls']['service_bodies_fetch']['calls']['bmlt_fetch'] = [
                        'url'        => $phase2_requests["{$sid}:bmlt"],
                        'duration_ms' => $bmlt_r['duration_ms'],
                        'status'     => $bmlt_r['error'] ?? $bmlt_r['status'],
                        'size_bytes' => $bmlt_r['size_bytes'],
                    ];
                }

                if ($bmlt_r['error'] === null && $bmlt_r['status'] === 200) {
                    $decoded = json_decode($bmlt_r['body'], true);
                    if (is_array($decoded)) {
                        $service_bodies = $decoded;
                    }
                }
            }

            if ($include_debug) {
                $source_debug['calls']['service_bodies_fetch']['duration_ms'] =
                    ($settings_r['duration_ms'] ?? 0)
                    + (isset($phase2_results["{$sid}:bmlt"]) ? $phase2_results["{$sid}:bmlt"]['duration_ms'] : 0);
            }

            // Build source info
            $source_name = $source['name'] ?? parse_url($source['url'], PHP_URL_HOST);
            $source_info = [
                'id'             => $sid,
                'url'            => parse_url($source['url'], PHP_URL_HOST),
                'name'           => $source_name,
                'service_bodies' => $service_bodies,
            ];

            // Enforce the source's category filter locally. The param is also
            // forwarded to the remote, but a remote on an older Mayo, a non-Mayo
            // feed, or one using different category slugs may ignore it and
            // return everything; re-applying it here makes the configured
            // category authoritative. Empty filter = no constraint (no leak, no
            // default category injected).
            $effective_categories = self::effective_source_filter($source, 'categories');
            if ($effective_categories !== '') {
                $cat_relation = self::effective_source_filter($source, 'category_relation') ?: 'OR';
                $events = array_values(array_filter($events, function ($event) use ($effective_categories, $cat_relation) {
                    return TaxonomyQuery::event_matches_category_filter(
                        $event['categories'] ?? [],
                        $effective_categories,
                        $cat_relation
                    );
                }));
            }

            // Enforce the event_type filter locally for the same reason as the
            // category filter above: the param is forwarded to the remote, but a
            // remote on an older Mayo (before event_type filtering existed) or a
            // non-Mayo feed may ignore it and return every type. Re-applying it
            // here makes the visitor's Service/Activity selection authoritative.
            // Empty filter = no constraint.
            $effective_event_type = self::effective_source_filter($source, 'event_type');
            if ($effective_event_type !== '') {
                $events = array_values(array_filter($events, function ($event) use ($effective_event_type) {
                    $type = isset($event['meta']['event_type']) ? $event['meta']['event_type'] : '';
                    return self::event_matches_event_type_filter($type, $effective_event_type);
                }));
            }

            // Enforce the service_body filter locally for the same reason as the
            // category and event_type filters above.
            $effective_service_body = self::effective_source_filter($source, 'service_body');
            if ($effective_service_body !== '') {
                $events = array_values(array_filter($events, function ($event) use ($effective_service_body) {
                    $sb = isset($event['meta']['service_body']) ? $event['meta']['service_body'] : '';
                    return self::event_matches_service_body_filter($sb, $effective_service_body);
                }));
            }

            // Enforce the tags filter locally for the same reason as categories.
            $effective_tags = self::effective_source_filter($source, 'tags');
            if ($effective_tags !== '') {
                $events = array_values(array_filter($events, function ($event) use ($effective_tags) {
                    return TaxonomyQuery::event_matches_tag_filter(
                        $event['tags'] ?? [],
                        $effective_tags
                    );
                }));
            }

            // Tag events with source info
            foreach ($events as &$event) {
                $event['source_id'] = $sid;
                $event['source']    = [
                    'type' => 'external',
                    'id'   => $sid,
                    'name' => $source_name,
                ];
            }
            unset($event);

            if ($include_debug) {
                $source_debug['event_count'] = count($events);
            }

            $all_events  = array_merge($all_events, $events);
            $all_sources[$sid] = $source_info;

            if ($include_debug) {
                $all_debug[] = $source_debug;
            }
        }

        return [
            'events'  => $all_events,
            'sources' => $all_sources,
            '_debug'  => $all_debug,
        ];
    }

    /**
     * Resolve the effective value for an external-feed filter facet.
     *
     * The visitor's live $_GET selection wins over the source's admin-configured
     * default; the source default applies only when the visitor has not set that
     * filter. Shared by build_external_filter_params (what we ask the remote for)
     * and the local post-fetch enforcement (what we actually keep) so the two
     * never drift apart.
     *
     * @param array  $source Source configuration entry
     * @param string $key    Facet key (e.g. 'categories', 'category_relation')
     * @return string Effective value ('' when neither visitor nor source set it)
     */
    private static function effective_source_filter($source, $key) {
        $user_value = isset($_GET[$key]) ? sanitize_text_field(wp_unslash($_GET[$key])) : '';
        if ($user_value !== '') {
            return $user_value;
        }
        return (string) ($source[$key] ?? '');
    }

    /**
     * Build the filter params for an external feed request.
     *
     * The visitor's live $_GET selection wins over the source's admin-configured
     * default for each facet. Source defaults apply only when the visitor has
     * not set that filter. `source_ids` is intentionally not forwarded — it is
     * a local-only facet that selects which sources to query.
     *
     * @param array $source Source configuration entry
     * @return array Associative array of filter params (only set keys are returned)
     */
    private static function build_external_filter_params($source) {
        $keys = ['event_type', 'service_body', 'relation', 'categories', 'category_relation', 'tags'];

        $params = [];
        foreach ($keys as $key) {
            $value = self::effective_source_filter($source, $key);
            if ($value !== '') {
                $params[$key] = $value;
            }
        }
        return $params;
    }

    /**
     * Fetch events from external source
     *
     * @param array $source External source configuration
     * @return array Array with 'events' and 'source' keys
     */
    private static function fetch_external_events($source, $include_debug = false) {
        $debug = ['calls' => []];
        try {
            $params = self::build_external_filter_params($source);

            if (isset($_GET['archive'])) $params['archive'] = $_GET['archive'];
            if (isset($_GET['timezone'])) $params['timezone'] = $_GET['timezone'];

            $params['per_page'] = 100;

            $url = add_query_arg($params, trailingslashit($source['url']) . 'wp-json/event-manager/v1/events');

            if ($include_debug) {
                $t0 = microtime(true);
            }
            $response = wp_remote_get($url, [
                'timeout' => 15,
                'sslverify' => true
            ]);
            if ($include_debug) {
                $events_body_raw = is_wp_error($response) ? '' : wp_remote_retrieve_body($response);
                $debug['calls']['events_fetch'] = [
                    'url' => $url,
                    'duration_ms' => round((microtime(true) - $t0) * 1000),
                    'status' => is_wp_error($response) ? $response->get_error_message() : wp_remote_retrieve_response_code($response),
                    'size_bytes' => strlen($events_body_raw),
                ];
            }

            if (is_wp_error($response)) {
                error_log('External Events Error: ' . $response->get_error_message());
                return ['events' => [], 'source' => null, '_debug' => $include_debug ? $debug : null];
            }

            $body = wp_remote_retrieve_body($response);
            $data = json_decode($body, true);

            $events = isset($data['events']) ? $data['events'] : $data;

            if (!is_array($events)) return ['events' => [], 'source' => null, '_debug' => $include_debug ? $debug : null];

            // Fetch service bodies once for this source
            if ($include_debug) {
                $t0 = microtime(true);
            }
            $sb_result = self::fetch_external_service_bodies($source, $include_debug);
            if ($include_debug) {
                $service_bodies = $sb_result['data'];
                $debug['calls']['service_bodies_fetch'] = [
                    'duration_ms' => round((microtime(true) - $t0) * 1000),
                    'calls' => $sb_result['_debug'],
                ];
            } else {
                $service_bodies = $sb_result;
            }

            // Build source info (with service bodies at source level, not per-event)
            $source_info = [
                'id' => $source['id'],
                'url' => parse_url($source['url'], PHP_URL_HOST),
                'name' => $source['name'] ?? parse_url($source['url'], PHP_URL_HOST),
                'service_bodies' => $service_bodies
            ];

            // Enforce the source's category filter locally (see fetch_all_external_events).
            $effective_categories = self::effective_source_filter($source, 'categories');
            if ($effective_categories !== '') {
                $cat_relation = self::effective_source_filter($source, 'category_relation') ?: 'OR';
                $events = array_values(array_filter($events, function ($event) use ($effective_categories, $cat_relation) {
                    return TaxonomyQuery::event_matches_category_filter(
                        $event['categories'] ?? [],
                        $effective_categories,
                        $cat_relation
                    );
                }));
            }

            // Enforce the event_type filter locally for the same reason as the
            // category filter above: the param is forwarded to the remote, but a
            // remote on an older Mayo (before event_type filtering existed) or a
            // non-Mayo feed may ignore it and return every type. Re-applying it
            // here makes the visitor's Service/Activity selection authoritative.
            // Empty filter = no constraint.
            $effective_event_type = self::effective_source_filter($source, 'event_type');
            if ($effective_event_type !== '') {
                $events = array_values(array_filter($events, function ($event) use ($effective_event_type) {
                    $type = isset($event['meta']['event_type']) ? $event['meta']['event_type'] : '';
                    return self::event_matches_event_type_filter($type, $effective_event_type);
                }));
            }

            // Enforce the service_body filter locally (see fetch_all_external_events).
            $effective_service_body = self::effective_source_filter($source, 'service_body');
            if ($effective_service_body !== '') {
                $events = array_values(array_filter($events, function ($event) use ($effective_service_body) {
                    $sb = isset($event['meta']['service_body']) ? $event['meta']['service_body'] : '';
                    return self::event_matches_service_body_filter($sb, $effective_service_body);
                }));
            }

            // Enforce the tags filter locally (see fetch_all_external_events).
            $effective_tags = self::effective_source_filter($source, 'tags');
            if ($effective_tags !== '') {
                $events = array_values(array_filter($events, function ($event) use ($effective_tags) {
                    return TaxonomyQuery::event_matches_tag_filter(
                        $event['tags'] ?? [],
                        $effective_tags
                    );
                }));
            }

            // Attach source info to each event (service bodies are in the sources array)
            foreach ($events as &$event) {
                $event['source_id'] = $source['id'];
                $event['source'] = [
                    'type' => 'external',
                    'id' => $source['id'],
                    'name' => $source['name'] ?? parse_url($source['url'], PHP_URL_HOST),
                ];
            }

            if ($include_debug) {
                $debug['event_count'] = count($events);
            }

            return [
                'events' => $events,
                'source' => $source_info,
                '_debug' => $include_debug ? $debug : null,
            ];
        } catch (\Exception $e) {
            error_log('External Events Error: ' . $e->getMessage());
            return ['events' => [], 'source' => null, '_debug' => $include_debug ? $debug : null];
        }
    }

    /**
     * Fetch service bodies from external source
     *
     * @param array $source External source configuration
     * @return array
     */
    private static function fetch_external_service_bodies($source, $include_debug = false) {
        $debug = [];
        try {
            $settings_url = trailingslashit($source['url']) . 'wp-json/event-manager/v1/settings';

            if ($include_debug) {
                $t0 = microtime(true);
            }
            $settings_response = wp_remote_get($settings_url, [
                'timeout' => 15,
                'sslverify' => true
            ]);
            if ($include_debug) {
                $settings_body_raw = is_wp_error($settings_response) ? '' : wp_remote_retrieve_body($settings_response);
                $debug['settings_fetch'] = [
                    'url' => $settings_url,
                    'duration_ms' => round((microtime(true) - $t0) * 1000),
                    'status' => is_wp_error($settings_response) ? $settings_response->get_error_message() : wp_remote_retrieve_response_code($settings_response),
                    'size_bytes' => strlen($settings_body_raw),
                ];
            }

            if (is_wp_error($settings_response)) {
                return $include_debug ? ['data' => [], '_debug' => $debug] : [];
            }

            $settings_body = wp_remote_retrieve_body($settings_response);
            $settings = json_decode($settings_body, true);

            if (empty($settings['bmlt_root_server'])) {
                return $include_debug ? ['data' => [], '_debug' => $debug] : [];
            }

            $bmlt_url = add_query_arg('switcher', 'GetServiceBodies', trailingslashit($settings['bmlt_root_server']) . 'client_interface/json/');

            if ($include_debug) {
                $t0 = microtime(true);
            }
            $bmlt_response = wp_remote_get($bmlt_url, [
                'timeout' => 15,
                'sslverify' => true
            ]);
            if ($include_debug) {
                $bmlt_body_raw = is_wp_error($bmlt_response) ? '' : wp_remote_retrieve_body($bmlt_response);
                $debug['bmlt_fetch'] = [
                    'url' => $bmlt_url,
                    'duration_ms' => round((microtime(true) - $t0) * 1000),
                    'status' => is_wp_error($bmlt_response) ? $bmlt_response->get_error_message() : wp_remote_retrieve_response_code($bmlt_response),
                    'size_bytes' => strlen($bmlt_body_raw),
                ];
            }

            if (is_wp_error($bmlt_response)) {
                return $include_debug ? ['data' => [], '_debug' => $debug] : [];
            }

            $bmlt_body = wp_remote_retrieve_body($bmlt_response);
            $service_bodies = json_decode($bmlt_body, true);

            if (!is_array($service_bodies)) {
                return $include_debug ? ['data' => [], '_debug' => $debug] : [];
            }

            return $include_debug ? ['data' => $service_bodies, '_debug' => $debug] : $service_bodies;
        } catch (\Exception $e) {
            return $include_debug ? ['data' => [], '_debug' => $debug] : [];
        }
    }

    /**
     * Generate recurring event instances
     *
     * @param \WP_Post $post Post object
     * @param array $pattern Recurring pattern
     * @return array
     */
    private static function generate_recurring_events($post, $pattern) {
        $weekdays = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
        $events = [];
        $start = new DateTime(get_post_meta($post->ID, 'event_start_date', true));
        $end = !empty($pattern['endDate']) ? new DateTime($pattern['endDate']) : null;

        $skipped_occurrences = get_post_meta($post->ID, 'skipped_occurrences', true) ?: [];

        $max_events = 0;
        if ($pattern['type'] === 'daily') {
            $max_events = 365 * 5;
        } elseif ($pattern['type'] === 'weekly') {
            $max_events = 52 * 5;
        } elseif ($pattern['type'] === 'monthly') {
            $max_events = 12 * 5;
        } elseif ($pattern['type'] === 'yearly') {
            // Annual events are often set up once and left running, so look further ahead.
            $max_events = 10;
        }

        if ($pattern['type'] === 'monthly') {
            $current = clone $start;
            $interval = $pattern['interval'];
            $current->modify('first day of +' . $interval . ' month');

            while (($end === null || $current <= $end) && count($events) < $max_events) {
                $current_year = (int)$current->format('Y');
                $current_month = (int)$current->format('m');

                if (isset($pattern['monthlyType']) && $pattern['monthlyType'] === 'date') {
                    $day = (int)$pattern['monthlyDate'];
                    $days_in_month = (int)$current->format('t');
                    if ($day > $days_in_month) {
                        $current->modify('first day of +' . $interval . ' month');
                        continue;
                    }
                    $current->setDate($current_year, $current_month, $day);
                } else {
                    if (!isset($pattern['monthlyWeekday'])) {
                        $current->modify('first day of +' . $interval . ' month');
                        continue;
                    }

                    list($week, $weekday) = explode(',', $pattern['monthlyWeekday']);
                    $week = (int)$week;
                    $weekday = (int)$weekday;

                    $current->setDate($current_year, $current_month, 1);

                    if ($week > 0) {
                        $current->modify('first ' . $weekdays[$weekday] . ' of this month');
                        if ($week > 1) {
                            $current->modify('+' . ($week - 1) . ' weeks');
                        }
                    } else {
                        $current->modify('last ' . $weekdays[$weekday] . ' of this month');
                    }
                }

                // For the "relative to a monthly day" pattern, $current now holds the
                // anchor date (e.g. the 3rd Tuesday). Step to the nearest target weekday
                // strictly before/after it. The offset date is what we emit and test.
                $occurrence = clone $current;
                if (isset($pattern['monthlyType']) && $pattern['monthlyType'] === 'relative') {
                    $anchor_dow = (int)$current->format('w');
                    $target_dow = max(0, min(6, (int)($pattern['relativeOffsetWeekday'] ?? 1)));
                    $direction = (isset($pattern['relativeOffsetDirection']) && $pattern['relativeOffsetDirection'] === 'after')
                        ? 'after'
                        : 'before';

                    if ($direction === 'before') {
                        $days = ($anchor_dow - $target_dow + 7) % 7;
                        if ($days === 0) {
                            $days = 7;
                        }
                        $occurrence->modify('-' . $days . ' day');
                    } else {
                        $days = ($target_dow - $anchor_dow + 7) % 7;
                        if ($days === 0) {
                            $days = 7;
                        }
                        $occurrence->modify('+' . $days . ' day');
                    }
                }

                if ($occurrence <= $end || $end === null) {
                    $occurrence_date = $occurrence->format('Y-m-d');
                    if (!in_array($occurrence_date, $skipped_occurrences)) {
                        $events[] = self::format_recurring_event($post, clone $occurrence);
                    }
                }

                $current->setDate($current_year, $current_month, 1);
                $current->modify('+' . $interval . ' month');
            }
        } elseif ($pattern['type'] === 'yearly') {
            foreach (self::yearly_occurrence_dates($start, $pattern, $end, $max_events) as $occurrence) {
                if (!in_array($occurrence->format('Y-m-d'), $skipped_occurrences)) {
                    $events[] = self::format_recurring_event($post, $occurrence);
                }
            }
        } else {
            $interval = new DateInterval('P' . $pattern['interval'] .
                ($pattern['type'] === 'daily' ? 'D' :
                    ($pattern['type'] === 'weekly' ? 'W' : 'M')));

            $current = clone $start;
            $current->add($interval);

            while (($end === null || $current <= $end) && count($events) < $max_events) {
                if ($pattern['type'] === 'weekly' && !empty($pattern['weekdays'])) {
                    $interval_start = clone $current;
                    $interval_end = clone $current;
                    $interval_end->add($interval);

                    while ($interval_start < $interval_end && count($events) < $max_events) {
                        $current_day = $interval_start->format('w');

                        if (in_array($current_day, $pattern['weekdays'])) {
                            $current_date = $interval_start->format('Y-m-d');
                            if (!in_array($current_date, $skipped_occurrences)) {
                                $events[] = self::format_recurring_event($post, clone $interval_start);
                            }
                        }

                        $interval_start->modify('+1 day');
                    }
                } else {
                    $current_date = $current->format('Y-m-d');
                    if (!in_array($current_date, $skipped_occurrences)) {
                        $events[] = self::format_recurring_event($post, $current);
                    }
                }

                $current->add($interval);
            }
        }

        return $events;
    }

    /**
     * Dates of an annual recurrence after the first occurrence.
     *
     * Each occurrence falls on the start date's month and day, every `interval`
     * years. A Feb 29 start only recurs in leap years, matching RFC 5545
     * FREQ=YEARLY so the calendar feed and the site agree.
     *
     * @param DateTime      $start   First occurrence.
     * @param array         $pattern Recurring pattern (uses `interval`).
     * @param DateTime|null $end     Last date an occurrence may fall on, or null.
     * @param int           $limit   Maximum number of dates to return.
     * @return DateTime[]
     */
    private static function yearly_occurrence_dates($start, $pattern, $end, $limit) {
        $interval = max(1, intval($pattern['interval'] ?? 1));
        $year = (int)$start->format('Y');
        $month = (int)$start->format('n');
        $day = (int)$start->format('j');
        $dates = [];

        while (count($dates) < $limit) {
            $year += $interval;
            if ($year > 9999) {
                break;
            }
            if (!checkdate($month, $day, $year)) {
                continue;
            }
            $occurrence = clone $start;
            $occurrence->setDate($year, $month, $day);
            if ($end !== null && $occurrence > $end) {
                break;
            }
            $dates[] = $occurrence;
        }

        return $dates;
    }

    /**
     * Format a recurring event instance
     *
     * @param \WP_Post $post Post object
     * @param DateTime $date Event date
     * @return array
     */
    private static function format_recurring_event($post, $date) {
        $event = self::format_event($post);
        $event['meta']['event_start_date'] = $date->format('Y-m-d');

        $original_start_date = get_post_meta($post->ID, 'event_start_date', true);
        $original_end_date = get_post_meta($post->ID, 'event_end_date', true);

        if ($original_start_date && $original_end_date) {
            $original_start = new DateTime($original_start_date);
            $original_end = new DateTime($original_end_date);
            $duration = $original_start->diff($original_end);

            $new_end_date = clone $date;
            $new_end_date->add($duration);
            $event['meta']['event_end_date'] = $new_end_date->format('Y-m-d');
        } else {
            $event['meta']['event_end_date'] = $date->format('Y-m-d');
        }

        $event['recurring'] = true;
        return $event;
    }
}