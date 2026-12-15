<?php

namespace BmltEnabled\Mayo;

if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly

use BmltEnabled\Mayo\Rest\Helpers\PlainTitle;
use BmltEnabled\Mayo\Rest\Helpers\PublicDescription;

class Admin {
    /** The submitter's contact details, which only editors of the event may see. */
    private const CONTACT_FIELDS = ['contact_name', 'email', 'phone'];

    /**
     * Capability for the Mayo menu and the pages content editors use.
     *
     * Matches the default capability of the mayo_event and mayo_announcement
     * post types (capability_type 'post'), so anyone who can edit posts
     * (Editors, Authors, Contributors) can reach the Mayo menu and the Events
     * list. WordPress still applies edit_others_posts / publish_posts per event.
     */
    const CONTENT_CAPABILITY = 'edit_posts';

    /**
     * Capability for plugin-wide configuration (Settings, Subscribers, API).
     */
    const SETTINGS_CAPABILITY = 'manage_options';

    public static function init() {
        // Register post type on init
        add_action('init', [__CLASS__, 'register_post_type'], 0); // Priority 0 to ensure it runs early
        add_action('init', [__CLASS__, 'register_meta_fields']);
        
        // Admin menu and scripts
        add_action('admin_menu', [__CLASS__, 'add_menu']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue_scripts']);
        
        // Custom columns
        add_filter('manage_mayo_event_posts_columns', [__CLASS__, 'set_custom_columns']);
        add_action('manage_mayo_event_posts_custom_column', [__CLASS__, 'render_custom_columns'], 10, 2);
        add_filter('manage_edit-mayo_event_sortable_columns', [__CLASS__, 'set_sortable_columns']);
        add_filter('posts_orderby', [__CLASS__, 'handle_custom_orderby'], 10, 2);
        
        // Row actions
        add_filter('post_row_actions', [__CLASS__, 'add_row_actions'], 10, 2);

        // Custom filters
        add_action('restrict_manage_posts', [__CLASS__, 'add_event_date_filter']);
        add_filter('pre_get_posts', [__CLASS__, 'filter_events_by_date']);

        // AJAX handlers
        add_action('wp_ajax_copy_event', [__CLASS__, 'handle_copy_event']);
        
        // Post status transition hook for event publish notifications
        add_action('transition_post_status', [__CLASS__, 'handle_event_status_transition'], 10, 3);

        PublicDescription::init();
        add_filter('rest_prepare_mayo_event', [__CLASS__, 'hide_contact_details'], 10, 2);
        add_filter('block_bindings_source_value', [__CLASS__, 'hide_bound_contact_details'], 10, 4);
    }

    /**
     * Leave the submitter's contact details out of core REST responses, unless
     * the user can edit the event. The block editor needs them; nobody else does.
     *
     * @param \WP_REST_Response $response
     * @param \WP_Post $post
     * @return \WP_REST_Response
     */
    public static function hide_contact_details($response, $post) {
        if (current_user_can('edit_post', $post->ID)) {
            return $response;
        }

        $data = $response->get_data();
        if (isset($data['meta']) && is_array($data['meta'])) {
            $data['meta'] = array_diff_key($data['meta'], array_flip(self::CONTACT_FIELDS));
            $response->set_data($data);
        }
        return $response;
    }

    /**
     * The same rule for blocks bound to an event's fields: they can show any
     * field that is in the REST API.
     */
    public static function hide_bound_contact_details($value, $source, $args, $block) {
        $post_id = (int) ($block->context['postId'] ?? 0);
        if ($source === 'core/post-meta' && in_array($args['key'] ?? '', self::CONTACT_FIELDS, true)
            && get_post_type($post_id) === 'mayo_event' && !current_user_can('edit_post', $post_id)) {
            return '';
        }
        return $value;
    }

    public static function register_post_type() {
            register_post_type('mayo_event', [
                'labels' => [
                    'name' => __('Events', 'mayo-events-manager'),
                    'singular_name' => __('Event', 'mayo-events-manager'),
                    'add_new' => __('Add New Event', 'mayo-events-manager'),
                    'add_new_item' => __('Add New Event', 'mayo-events-manager'),
                    'edit_item' => __('Edit Event', 'mayo-events-manager'),
                    'view_item' => __('View Event', 'mayo-events-manager'),
                ],
                'public' => true,
                'show_in_menu' => 'mayo-events',
                'supports' => ['title', 'editor', 'thumbnail', 'custom-fields', 'categories', 'tags'],
                'taxonomies' => ['category', 'post_tag'],
                'has_archive' => true,
                'publicly_queryable' => true,
                'rewrite' => [
                    'slug' => 'mayo',
                    'with_front' => true,
                ],
                'menu_icon' => 'dashicons-calendar',
                'show_in_rest' => true, // Enable Gutenberg editor
            ]);
        }

    /**
     * Register the Mayo admin menu.
     *
     * The Events and Announcements list screens hang off this top-level menu
     * (show_in_menu => 'mayo-events'). WordPress marks every screen under a
     * top-level menu as forbidden when the user lacks that menu's capability,
     * so the top-level menu must use CONTENT_CAPABILITY or Editors get
     * "Sorry, you are not allowed to access this page." on the Events list
     * (#355). Each submenu page is gated on its own capability.
     */
    public static function add_menu() {
        add_menu_page(
            __('Mayo', 'mayo-events-manager'),
            __('Mayo', 'mayo-events-manager'),
            self::CONTENT_CAPABILITY,
            'mayo-events',
            [__CLASS__, 'render_admin_page'],
            'dashicons-calendar',
            58 // Position above Appearance (60)
        );

        // Subscribers submenu - positioned right after Announcements post type
        add_submenu_page(
            'mayo-events',
            __('Subscribers', 'mayo-events-manager'),
            __('Subscribers', 'mayo-events-manager'),
            self::SETTINGS_CAPABILITY,
            'mayo-subscribers',
            [__CLASS__, 'render_subscribers_page'],
            11 // Right after Announcements (which is around position 10)
        );

        add_submenu_page(
            'mayo-events',
            __('Shortcodes', 'mayo-events-manager'),
            __('Shortcodes', 'mayo-events-manager'),
            self::CONTENT_CAPABILITY,
            'mayo-shortcodes',
            [__CLASS__, 'render_shortcodes_page']
        );

        add_submenu_page(
            'mayo-events',
            __('Mayo Settings', 'mayo-events-manager'),
            __('Settings', 'mayo-events-manager'),
            self::SETTINGS_CAPABILITY,
            'mayo-settings',
            [__CLASS__, 'render_settings_page']
        );

        add_submenu_page(
            'mayo-events',
            __('CSS Classes', 'mayo-events-manager'),
            __('CSS Classes', 'mayo-events-manager'),
            self::CONTENT_CAPABILITY,
            'mayo-css-classes',
            [__CLASS__, 'render_css_classes_page']
        );

        add_submenu_page(
            'mayo-events',
            __('API Documentation', 'mayo-events-manager'),
            __('API', 'mayo-events-manager'),
            self::SETTINGS_CAPABILITY,
            'mayo-api-docs',
            [__CLASS__, 'render_api_docs_page']
        );
    }

    public static function render_admin_page() {
        echo '<div id="mayo-admin"></div>';
    }

    public static function enqueue_scripts($hook) {
        global $post_type;

        // Check if we're on an announcement edit page
        $is_announcement_edit = ($hook === 'post.php' || $hook === 'post-new.php') && $post_type === 'mayo_announcement';

        if (!in_array($hook, ['toplevel_page_mayo-events', 'mayo_page_mayo-shortcodes', 'mayo_page_mayo-settings', 'mayo_page_mayo-css-classes', 'mayo_page_mayo-api-docs', 'mayo_page_mayo-subscribers', 'edit.php']) && !$is_announcement_edit) {
            return;
        }

        // Register and enqueue the script
        wp_register_script(
            'mayo-admin',
            plugin_dir_url(__DIR__) . 'assets/js/dist/admin.bundle.js',
            [
                'wp-element',
                'wp-components',
                'wp-api-fetch',
                'wp-plugins',
                'wp-edit-post',
                'wp-editor',
                'wp-i18n',
                'wp-data',
                'wp-block-editor',
                'wp-blocks'
            ],
            defined('MAYO_VERSION') ? MAYO_VERSION : '1.0',
            true
        );

        // Enqueue styles
        wp_enqueue_style('wp-components');
        wp_enqueue_style(
            'mayo-admin',
            plugin_dir_url(__DIR__) . 'assets/css/admin.css',
            [],
            defined('MAYO_VERSION') ? MAYO_VERSION : '1.0'
        );
        
        // Add the REST API nonce for our plugin
        wp_localize_script(
            'mayo-admin',
            'mayoApiSettings',
            [
                'root' => esc_url_raw(rest_url()),
                'nonce' => wp_create_nonce('wp_rest'),
                'namespace' => 'event-manager/v1',
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'ajaxNonce' => wp_create_nonce('mayo_admin_nonce')
            ]
        );
        
        // Set up translations for the script
        wp_set_script_translations(
            'mayo-admin',
            'mayo-events-manager',
            plugin_dir_path(__DIR__) . 'languages'
        );

        // Now enqueue the script after localization
        wp_enqueue_script('mayo-admin');

        // Add inline script for admin list functionality
        if ($hook === 'edit.php' && isset($_GET['post_type']) && $_GET['post_type'] === 'mayo_event') {
            $confirm_copy = wp_json_encode(__('Are you sure you want to copy this event?', 'mayo-events-manager'));
            $copy_failed = wp_json_encode(__('Failed to copy event. Please try again.', 'mayo-events-manager'));
            wp_add_inline_script('mayo-admin', '
                jQuery(document).ready(function($) {
                    // Handle copy event links
                    $(document).on("click", "a[href*=\'action=copy_event\']", function(e) {
                        e.preventDefault();
                        var href = $(this).attr("href");
                        var postId = href.match(/post=(\d+)/)[1];

                        if (confirm(' . $confirm_copy . ')) {
                            $.post(mayoApiSettings.ajaxUrl, {
                                action: "copy_event",
                                post_id: postId,
                                _ajax_nonce: mayoApiSettings.ajaxNonce
                            }, function(response) {
                                location.reload();
                            }).fail(function() {
                                alert(' . $copy_failed . ');
                            });
                        }
                    });
                });
            ');
        }
    }

    public static function set_custom_columns($columns) {
        return [
            'cb' => $columns['cb'],
            'title' => __('Event Name', 'mayo-events-manager'),
            'event_type' => __('Type', 'mayo-events-manager'),
            'event_datetime' => __('Date & Time', 'mayo-events-manager'),
            'attachments' => __('Attachments', 'mayo-events-manager'),
            'status' => __('Status', 'mayo-events-manager'),
            'service_body' => __('Service Body', 'mayo-events-manager'),
            'date' => $columns['date']
        ];
    }

    private static $service_body_map = null;

    public static function get_service_body_map() {
        if (self::$service_body_map !== null) {
            return self::$service_body_map;
        }

        $cached = get_transient('mayo_service_body_map');
        if ($cached !== false) {
            self::$service_body_map = $cached;
            return self::$service_body_map;
        }

        $map = [];
        $settings = get_option('mayo_settings', []);
        $bmlt_root_server = $settings['bmlt_root_server'] ?? '';

        if (!empty($bmlt_root_server)) {
            $response = wp_remote_get($bmlt_root_server . '/client_interface/json/?switcher=GetServiceBodies');

            if (!is_wp_error($response)) {
                $service_bodies = json_decode(wp_remote_retrieve_body($response), true);

                if (is_array($service_bodies)) {
                    foreach ($service_bodies as $body) {
                        $map[$body['id']] = $body['name'];
                    }
                }
            }
        }

        set_transient('mayo_service_body_map', $map, 600);
        self::$service_body_map = $map;
        return self::$service_body_map;
    }

    public static function render_custom_columns($column, $post_id) {
        switch ($column) {
            case 'event_type':
                echo esc_html(get_post_meta($post_id, 'event_type', true));
                break;
            case 'service_body':
                $service_body_id = get_post_meta($post_id, 'service_body', true);
                if ($service_body_id === '0') {
                    echo esc_html__('Unaffiliated (0)', 'mayo-events-manager');
                } elseif (empty($service_body_id)) {
                    echo esc_html('—');
                } else {
                    $map = self::get_service_body_map();
                    if (isset($map[$service_body_id])) {
                        echo esc_html($map[$service_body_id] . ' (' . $service_body_id . ')');
                    } else {
                        /* translators: %s: service body ID */
                        echo esc_html(sprintf(__('Service Body (%s)', 'mayo-events-manager'), $service_body_id));
                    }
                }
                break;
            case 'event_datetime':
                try {
                    self::render_datetime_column($post_id);
                } catch (\Throwable $e) {
                    // Without this, one unreadable date stops the whole list.
                    esc_html_e('Invalid date', 'mayo-events-manager');
                }
                break;
            case 'status':
                echo esc_html(get_post_status($post_id));
                break;
            case 'attachments':
                // Check for featured image (flyer)
                if (has_post_thumbnail($post_id)) {
                    $thumb_url = get_the_post_thumbnail_url($post_id, 'thumbnail');
                    echo '<img src="' . esc_url($thumb_url) . '" width="50" height="50" style="margin-right: 10px;" />';
                }

                break;
        }
    }

    private static function render_datetime_column($post_id) {
        $start_date = get_post_meta($post_id, 'event_start_date', true);
        $end_date = get_post_meta($post_id, 'event_end_date', true);
        $start_time = get_post_meta($post_id, 'event_start_time', true);
        $end_time = get_post_meta($post_id, 'event_end_time', true);
        $timezone = get_post_meta($post_id, 'timezone', true);
        $recurring_pattern = get_post_meta($post_id, 'recurring_pattern', true);
        $skipped_occurrences = get_post_meta($post_id, 'skipped_occurrences', true) ?: [];
        
        // Create a DateTimeZone object from the stored timezone
        $tz = !empty($timezone) ? new \DateTimeZone($timezone) : wp_timezone();
        
        // Get timezone abbreviation to display
        $timezone_abbr = '';
        if (!empty($timezone)) {
            // Create a datetime in the event's timezone to get its abbreviation
            $dt_for_tz = new \DateTime('now', $tz);
            $timezone_abbr = $dt_for_tz->format('T'); // Gets timezone abbreviation (like EDT, PST)
        }
        
        // Format start date/time
        if ($start_date) {
            // Create DateTime object with the event's timezone
            $start_dt = new \DateTime($start_date . ' ' . ($start_time ?: '00:00:00'), $tz);
            $start_formatted = $start_dt->format('M j, Y');
            if ($start_time) {
                $start_formatted .= ' ' . $start_dt->format('g:i A');
            }
        }
        
        // Format end date/time
        if ($end_date || $end_time) {
            $end_formatted = '';
            if ($end_date) {
                // Create DateTime object with the event's timezone
                $end_dt = new \DateTime($end_date . ' ' . ($end_time ?: '00:00:00'), $tz);
                $end_formatted = $end_dt->format('M j, Y');
            } else if ($start_date) {
                // Use start date with end time
                $end_dt = new \DateTime($start_date . ' ' . ($end_time ?: '00:00:00'), $tz);
                $end_formatted = $end_dt->format('M j, Y');
            }
            
            if ($end_time) {
                if (isset($end_dt)) {
                    $end_formatted .= ' ' . $end_dt->format('g:i A');
                }
            }
            
            if ($start_formatted && $end_formatted) {
                $display = "$start_formatted - $end_formatted";
                if (!empty($timezone_abbr)) {
                    $display .= " ($timezone_abbr)";
                }
                echo esc_html($display);
            } else {
                $display = $start_formatted ?: $end_formatted;
                if (!empty($timezone_abbr) && !empty($display)) {
                    $display .= " ($timezone_abbr)";
                }
                echo esc_html($display);
            }
        } else {
            $display = $start_formatted ?? '';
            if (!empty($timezone_abbr) && !empty($display)) {
                $display .= " ($timezone_abbr)";
            }
            echo esc_html($display);
        }
        
        // Add recurring information below the date/time
        if ($recurring_pattern && $recurring_pattern['type'] !== 'none') {
            echo '<br><small class="recurring-indicator">';
            echo '🔄 ' . esc_html__('Recurring', 'mayo-events-manager');

            // Add skipped count if any
            if (!empty($skipped_occurrences)) {
                echo ' • ' . esc_html(sprintf(
                    /* translators: %d: number of skipped occurrences */
                    _n('%d skipped', '%d skipped', count($skipped_occurrences), 'mayo-events-manager'),
                    count($skipped_occurrences)
                ));
            }
            echo '</small>';
        }
    }

    public static function register_meta_fields() {
        register_post_meta('mayo_event', 'event_type', [
            'show_in_rest' => true,
            'single' => true,
            'type' => 'string',
            'default' => '',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback' => function() { 
                return current_user_can('edit_posts'); 
            }
        ]);

        register_post_meta('mayo_event', 'service_body', [
            'show_in_rest' => true,
            'single' => true,
            'type' => 'string',
            'default' => '',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback' => function() { 
                return current_user_can('edit_posts'); 
            }
        ]);

        register_post_meta('mayo_event', 'event_start_date', [
            'show_in_rest' => true,
            'single' => true,
            'type' => 'string',
            'default' => '',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback' => function() { 
                return current_user_can('edit_posts'); 
            }
        ]);

        register_post_meta('mayo_event', 'event_end_date', [
            'show_in_rest' => true,
            'single' => true,
            'type' => 'string',
            'default' => '',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback' => function() { 
                return current_user_can('edit_posts'); 
            }
        ]);

        register_post_meta('mayo_event', 'event_start_time', [
            'show_in_rest' => true,
            'single' => true,
            'type' => 'string',
            'default' => '',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback' => function() { 
                return current_user_can('edit_posts'); 
            }
        ]);

        register_post_meta('mayo_event', 'event_end_time', [
            'show_in_rest' => true,
            'single' => true,
            'type' => 'string',
            'default' => '',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback' => function() { 
                return current_user_can('edit_posts'); 
            }
        ]);

        register_post_meta('mayo_event', 'timezone', [
            'show_in_rest' => true,
            'single' => true,
            'type' => 'string',
            'default' => '',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback' => function() { 
                return current_user_can('edit_posts'); 
            }
        ]);

        register_post_meta('mayo_event', 'flyer_id', [
            'show_in_rest' => true,
            'single' => true,
            'type' => 'string',
            'default' => '',
            'auth_callback' => function() { 
                return current_user_can('edit_posts'); 
            }
        ]);

        register_post_meta('mayo_event', 'location_name', [
            'show_in_rest' => true,
            'single' => true,
            'type' => 'string',
            'default' => '',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback' => function() { 
                return current_user_can('edit_posts'); 
            }
        ]);

        register_post_meta('mayo_event', 'location_address', [
            'show_in_rest' => true,
            'single' => true,
            'type' => 'string',
            'default' => '',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback' => function() { 
                return current_user_can('edit_posts'); 
            }
        ]);

        register_post_meta('mayo_event', 'location_details', [
            'show_in_rest' => true,
            'single' => true,
            'type' => 'string',
            'default' => '',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback' => function() { 
                return current_user_can('edit_posts'); 
            }
        ]);

        register_post_meta('mayo_event', 'recurring_pattern', [
            'show_in_rest' => [
                'schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'type'         => ['type' => 'string'],
                        'interval'     => ['type' => 'integer'],
                        'weekdays'     => ['type' => 'array', 'items' => ['type' => 'integer']],
                        'monthlyType'  => ['type' => 'string'],
                        'monthlyDate'  => ['type' => 'string'],
                        'monthlyWeekday' => ['type' => 'string'],
                        'relativeOffsetWeekday' => ['type' => 'integer'],
                        'relativeOffsetDirection' => ['type' => 'string'],
                        'endDate'      => ['type' => 'string']
                    ]
                ]
            ],
            'single' => true,
            'type' => 'object',
            'default' => [
                'type' => 'none',
                'interval' => 1,
                'weekdays' => [],
                'monthlyType' => 'date',
                'monthlyDate' => '',
                'monthlyWeekday' => '',
                'relativeOffsetWeekday' => 1,
                'relativeOffsetDirection' => 'before',
                'endDate' => ''
            ],
            'auth_callback' => function() { 
                return current_user_can('edit_posts'); 
            }
        ]);

        register_post_meta('mayo_event', 'skipped_occurrences', [
            'show_in_rest' => [
                'schema' => [
                    'type' => 'array',
                    'items' => ['type' => 'string']
                ]
            ],
            'single' => true,
            'type' => 'array',
            'default' => [],
            'auth_callback' => function() { 
                return current_user_can('edit_posts'); 
            }
        ]);

        register_post_meta('mayo_event', 'contact_name', [
            'show_in_rest' => true,
            'single' => true,
            'type' => 'string',
            'default' => '',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback' => function() { 
                return current_user_can('edit_posts'); 
            }
        ]);

        register_post_meta('mayo_event', 'email', [
            'show_in_rest' => true,
            'single' => true,
            'type' => 'string',
            'default' => '',
            'sanitize_callback' => 'sanitize_email',
            'auth_callback' => function() {
                return current_user_can('edit_posts');
            }
        ]);

        register_post_meta('mayo_event', 'phone', [
            'show_in_rest' => true,
            'single' => true,
            'type' => 'string',
            'default' => '',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback' => function() {
                return current_user_can('edit_posts');
            }
        ]);
    }

    public static function render_shortcodes_page() {
        echo '<div id="mayo-shortcode-root" class="wrap"></div>';
    }

    public static function render_settings_page() {
        // Output a container div for React to render into
        echo '<div id="mayo-settings-root"></div>';
    }

    public static function render_css_classes_page() {
        // Output a container div for React to render into
        echo '<div id="mayo-css-classes-root" class="wrap"></div>';
    }

    public static function render_api_docs_page() {
        // Output a container div for React to render into
        echo '<div id="mayo-api-docs-root" class="wrap"></div>';
    }

    public static function render_subscribers_page() {
        // Output a container div for React to render into
        echo '<div id="mayo-subscribers-root" class="wrap"></div>';
    }

    public static function add_row_actions($actions, $post) {
        if ($post->post_type === 'mayo_event' && current_user_can('edit_post', $post->ID)) {
            $actions['copy'] = '<a href="' . esc_url(admin_url('admin-ajax.php?action=copy_event&post=' . $post->ID)) . '">' . esc_html__('Copy', 'mayo-events-manager') . '</a>';
        }
        return $actions;
    }

    public static function handle_copy_event() {
        // Verify nonce
        if (!wp_verify_nonce($_POST['_ajax_nonce'], 'mayo_admin_nonce')) {
            wp_die(esc_html__('Security check failed', 'mayo-events-manager'));
        }

        $post_id = isset($_POST['post_id']) ? intval($_POST['post_id']) : 0;
        if ($post_id > 0 && current_user_can('edit_posts') && current_user_can('edit_post', $post_id)) {
            $original_post = get_post($post_id);
            if (!$original_post || $original_post->post_type !== 'mayo_event') {
                wp_send_json_error(__('Invalid event', 'mayo-events-manager'));
                return;
            }

            $new_post = [
                /* translators: %s: original event title */
                'post_title' => sprintf(__('%s (Copy)', 'mayo-events-manager'), $original_post->post_title),
                'post_content' => $original_post->post_content,
                'post_status' => 'draft',
                'post_type' => 'mayo_event',
                'post_author' => get_current_user_id(),
            ];
            if (PublicDescription::is_submitted($post_id)) {
                $new_post['meta_input'] = [PublicDescription::SUBMITTED_META => 1];
            }

            $new_post_id = wp_insert_post($new_post);
            if ($new_post_id && !is_wp_error($new_post_id)) {
                // Copy all meta fields
                $meta_fields = [
                    'event_type',
                    'service_body',
                    'event_start_date',
                    'event_end_date',
                    'event_start_time',
                    'event_end_time',
                    'timezone',
                    'location_name',
                    'location_address',
                    'location_details',
                    Locations::LINK_META,
                    'recurring_pattern',
                    'contact_name',
                    'email',
                    'phone'
                ];

                foreach ($meta_fields as $meta_field) {
                    $value = get_post_meta($post_id, $meta_field, true);
                    if ($value !== '') {
                        update_post_meta($new_post_id, $meta_field, $value);
                    }
                }
                
                // Copy featured image if exists
                if (has_post_thumbnail($post_id)) {
                    $thumbnail_id = get_post_thumbnail_id($post_id);
                    set_post_thumbnail($new_post_id, $thumbnail_id);
                }
                
                // Copy categories and tags
                $categories = wp_get_post_categories($post_id);
                if (!empty($categories)) {
                    wp_set_post_categories($new_post_id, $categories);
                }
                
                $tags = wp_get_post_tags($post_id, ['fields' => 'names']);
                if (!empty($tags)) {
                    wp_set_post_tags($new_post_id, $tags);
                }
                
                wp_send_json_success([
                    'message' => __('Event copied successfully', 'mayo-events-manager'),
                    'new_post_id' => $new_post_id,
                    'edit_url' => get_edit_post_link($new_post_id, 'raw')
                ]);
            } else {
                wp_send_json_error(__('Failed to create copy', 'mayo-events-manager'));
            }
        } else {
            wp_send_json_error(__('Invalid post ID or insufficient permissions', 'mayo-events-manager'));
        }
    }
    
    /**
     * Handle post status transitions for mayo_event posts
     * Sends notification emails to event submitters when their events are published
     * 
     * @param string $new_status The new post status
     * @param string $old_status The old post status
     * @param WP_Post $post The post object
     */
    public static function handle_event_status_transition($new_status, $old_status, $post) {
        // Only handle mayo_event post type
        if ($post->post_type !== 'mayo_event') {
            return;
        }
        
        // Only send notification when status changes from pending to publish
        if ($old_status === 'pending' && $new_status === 'publish') {
            self::send_event_published_notification($post);
        }
    }
    
    /**
     * Send notification email to event submitter when their event is published
     * 
     * @param WP_Post $post The published event post
     */
    private static function send_event_published_notification($post) {
        // Get submitter email from post meta
        $submitter_email = get_post_meta($post->ID, 'email', true);
        $contact_name = get_post_meta($post->ID, 'contact_name', true);
        $phone = get_post_meta($post->ID, 'phone', true);
        
        // If no email found, don't send notification
        if (empty($submitter_email) || !is_email($submitter_email)) {
            error_log('Mayo Events: No valid submitter email found for event ID ' . $post->ID);
            return;
        }
        
        // Get event metadata
        $event_type = get_post_meta($post->ID, 'event_type', true);
        $event_start_date = get_post_meta($post->ID, 'event_start_date', true);
        $event_end_date = get_post_meta($post->ID, 'event_end_date', true);
        $event_start_time = get_post_meta($post->ID, 'event_start_time', true);
        $event_end_time = get_post_meta($post->ID, 'event_end_time', true);
        $timezone = get_post_meta($post->ID, 'timezone', true);
        $service_body = get_post_meta($post->ID, 'service_body', true);
        $location_name = get_post_meta($post->ID, 'location_name', true);
        $location_address = get_post_meta($post->ID, 'location_address', true);
        $location_details = get_post_meta($post->ID, 'location_details', true);
        $recurring_pattern = get_post_meta($post->ID, 'recurring_pattern', true);
        
        // Get categories and tags
        $categories = wp_get_post_categories($post->ID, ['fields' => 'names']);
        $tags = wp_get_post_tags($post->ID, ['fields' => 'names']);
        
        // Build params array for email content
        $params = [
            'event_name' => PlainTitle::from(get_the_title($post)),
            'event_type' => $event_type,
            'event_start_date' => $event_start_date,
            'event_end_date' => $event_end_date,
            'event_start_time' => $event_start_time,
            'event_end_time' => $event_end_time,
            'timezone' => $timezone,
            'service_body' => $service_body,
            'contact_name' => $contact_name,
            'email' => $submitter_email,
            'phone' => $phone,
            // Plain text email: show the brackets PublicDescription encoded.
            'description' => preg_replace('~&#0*91;~', '[', $post->post_content),
            'location_name' => $location_name,
            'location_address' => $location_address,
            'location_details' => $location_details,
            'recurring_pattern' => $recurring_pattern,
            'categories' => !empty($categories) ? implode(', ', $categories) : '',
            'tags' => !empty($tags) ? implode(', ', $tags) : ''
        ];
        
        // Build email content using shared method from Rest class
        /* translators: %s: event name */
        $subject_template = __('Your Event Has Been Published: %s', 'mayo-events-manager');
        $view_url = get_permalink($post->ID);
        
        $email_content = \BmltEnabled\Mayo\Rest::build_event_email_content($params, $subject_template, $view_url);
        
        // Send email
        $headers = ['Content-Type: text/plain; charset=UTF-8'];
        $sent = wp_mail($submitter_email, $email_content['subject'], $email_content['message'], $headers);
        
        if (!$sent) {
            error_log('Mayo Events: Failed to send event published notification to ' . $submitter_email . ' for event ID ' . $post->ID);
        }
    }

    public static function set_sortable_columns($columns) {
        $columns['event_type'] = 'event_type';
        $columns['event_datetime'] = 'event_start_date';
        $columns['service_body'] = 'service_body';
        $columns['status'] = 'post_status';
        return $columns;
    }

    public static function handle_custom_orderby($orderby, $query) {
        if (!is_admin() || !$query->is_main_query()) {
            return $orderby;
        }

        $orderby_param = $query->get('orderby');
        $order = $query->get('order', 'ASC');

        global $wpdb;

        switch ($orderby_param) {
            case 'event_type':
                $orderby = "(SELECT meta_value FROM $wpdb->postmeta WHERE post_id = $wpdb->posts.ID AND meta_key = 'event_type') $order";
                break;
            case 'event_start_date':
                $orderby = "(SELECT meta_value FROM $wpdb->postmeta WHERE post_id = $wpdb->posts.ID AND meta_key = 'event_start_date') $order";
                break;
            case 'service_body':
                $orderby = "(SELECT meta_value FROM $wpdb->postmeta WHERE post_id = $wpdb->posts.ID AND meta_key = 'service_body') $order";
                break;
            case 'post_status':
                $orderby = "$wpdb->posts.post_status $order";
                break;
        }

        return $orderby;
    }

    /**
     * Add custom dropdown filter for event dates in admin list
     *
     * @param string $post_type The current post type
     */
    public static function add_event_date_filter($post_type) {
        if ($post_type !== 'mayo_event') {
            return;
        }

        $selected = isset($_GET['event_date_filter']) ? sanitize_text_field($_GET['event_date_filter']) : '';

        ?>
        <select name="event_date_filter">
            <option value=""><?php echo esc_html__('All events', 'mayo-events-manager'); ?></option>
            <option value="upcoming" <?php selected($selected, 'upcoming'); ?>><?php echo esc_html__('Upcoming events', 'mayo-events-manager'); ?></option>
            <option value="past" <?php selected($selected, 'past'); ?>><?php echo esc_html__('Past events', 'mayo-events-manager'); ?></option>
            <option value="recurring" <?php selected($selected, 'recurring'); ?>><?php echo esc_html__('Recurring events', 'mayo-events-manager'); ?></option>
        </select>
        <?php
    }

    /**
     * Filter events by date based on the dropdown selection
     *
     * @param WP_Query $query The WordPress query object
     */
    public static function filter_events_by_date($query) {
        global $pagenow;

        // Only modify the query on the edit.php admin page for mayo_event post type
        if (!is_admin() || $pagenow !== 'edit.php' || !$query->is_main_query()) {
            return;
        }

        if (!isset($_GET['post_type']) || $_GET['post_type'] !== 'mayo_event') {
            return;
        }

        if (!isset($_GET['event_date_filter']) || empty($_GET['event_date_filter'])) {
            return;
        }

        $filter = sanitize_text_field($_GET['event_date_filter']);
        $today = current_time('Y-m-d');

        // Get existing meta query or initialize empty array
        $meta_query = $query->get('meta_query') ?: [];

        switch ($filter) {
            case 'upcoming':
                // Upcoming non-recurring events only
                // An event is upcoming if either:
                // 1. It has an end_date that is >= today
                // 2. It has no end_date but start_date >= today
                // Recurring events are excluded from this filter

                $meta_query['relation'] = 'AND';

                // Exclude recurring events
                add_filter('posts_where', function($where) {
                    global $wpdb;

                    // Exclude all recurring events from upcoming filter
                    // WordPress stores recurring_pattern as serialized PHP array
                    $exclude_recurring = " AND NOT EXISTS (
                        SELECT 1 FROM {$wpdb->postmeta} pm1
                        WHERE pm1.post_id = {$wpdb->posts}.ID
                        AND pm1.meta_key = 'recurring_pattern'
                        AND (
                            pm1.meta_value LIKE '%s:4:\"type\";s:5:\"daily\"%'
                            OR pm1.meta_value LIKE '%s:4:\"type\";s:6:\"weekly\"%'
                            OR pm1.meta_value LIKE '%s:4:\"type\";s:7:\"monthly\"%'
                        )
                    )";

                    return $where . $exclude_recurring;
                }, 10, 1);

                // Set up OR relation for the two conditions below
                $meta_query[] = [
                    'relation' => 'OR',
                    // Non-recurring events with end_date >= today
                    [
                        'key' => 'event_end_date',
                        'value' => $today,
                        'compare' => '>=',
                        'type' => 'DATE'
                    ],
                    // Non-recurring events with no end_date but start_date >= today
                    [
                        'relation' => 'AND',
                        [
                            'relation' => 'OR',
                            [
                                'key' => 'event_end_date',
                                'compare' => 'NOT EXISTS'
                            ],
                            [
                                'key' => 'event_end_date',
                                'value' => '',
                                'compare' => '='
                            ]
                        ],
                        [
                            'key' => 'event_start_date',
                            'value' => $today,
                            'compare' => '>=',
                            'type' => 'DATE'
                        ]
                    ]
                ];

                break;

            case 'past':
                // Past non-recurring events only
                // An event is past if:
                // 1. It has an end_date that is < today
                // 2. It has no end_date but start_date < today
                // Recurring events are excluded from this filter

                $meta_query['relation'] = 'AND';

                // Exclude recurring events
                add_filter('posts_where', function($where) {
                    global $wpdb;

                    // Exclude all recurring events from past filter
                    // WordPress stores recurring_pattern as serialized PHP array
                    $exclude_recurring = " AND NOT EXISTS (
                        SELECT 1 FROM {$wpdb->postmeta} pm1
                        WHERE pm1.post_id = {$wpdb->posts}.ID
                        AND pm1.meta_key = 'recurring_pattern'
                        AND (
                            pm1.meta_value LIKE '%s:4:\"type\";s:5:\"daily\"%'
                            OR pm1.meta_value LIKE '%s:4:\"type\";s:6:\"weekly\"%'
                            OR pm1.meta_value LIKE '%s:4:\"type\";s:7:\"monthly\"%'
                        )
                    )";

                    return $where . $exclude_recurring;
                }, 10, 1);

                // Set up OR relation for the two conditions below
                $meta_query[] = [
                    'relation' => 'OR',
                    // Non-recurring events with end_date < today
                    [
                        'relation' => 'AND',
                        [
                            'key' => 'event_end_date',
                            'value' => $today,
                            'compare' => '<',
                            'type' => 'DATE'
                        ],
                        [
                            'key' => 'event_end_date',
                            'compare' => 'EXISTS'
                        ],
                        [
                            'key' => 'event_end_date',
                            'value' => '',
                            'compare' => '!='
                        ]
                    ],
                    // Non-recurring events with no end_date but start_date < today
                    [
                        'relation' => 'AND',
                        [
                            'relation' => 'OR',
                            [
                                'key' => 'event_end_date',
                                'compare' => 'NOT EXISTS'
                            ],
                            [
                                'key' => 'event_end_date',
                                'value' => '',
                                'compare' => '='
                            ]
                        ],
                        [
                            'key' => 'event_start_date',
                            'value' => $today,
                            'compare' => '<',
                            'type' => 'DATE'
                        ]
                    ]
                ];

                break;

            case 'recurring':
                // Show only recurring events
                add_filter('posts_where', function($where) {
                    global $wpdb;

                    // Include only recurring events
                    // WordPress stores recurring_pattern as serialized PHP array
                    $include_recurring = " AND EXISTS (
                        SELECT 1 FROM {$wpdb->postmeta} pm1
                        WHERE pm1.post_id = {$wpdb->posts}.ID
                        AND pm1.meta_key = 'recurring_pattern'
                        AND (
                            pm1.meta_value LIKE '%s:4:\"type\";s:5:\"daily\"%'
                            OR pm1.meta_value LIKE '%s:4:\"type\";s:6:\"weekly\"%'
                            OR pm1.meta_value LIKE '%s:4:\"type\";s:7:\"monthly\"%'
                        )
                    )";

                    return $where . $include_recurring;
                }, 10, 1);

                break;
        }

        $query->set('meta_query', $meta_query);
    }
}