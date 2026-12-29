<?php

namespace BmltEnabled\Mayo;

if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly

/**
 * Saved locations.
 *
 * A strictly non-public post type (`mayo_location`) managed from Mayo > Locations. Events keep their own copy of the
 * location in the existing `location_name`, `location_address` and `location_details` meta, so the REST API, RSS,
 * iCal and external feeds are unaffected. Linking an event to a saved location also stores a hidden `_mayo_location_id`
 * reference on the event, which lets edits to a location be offered to the events that use it.
 *
 * Saved locations are only available in wp-admin to users who can edit posts: the public event form stays free text
 * and there is no REST route for them. The picker lives in the event's block editor sidebar (LocationPicker.js), so it
 * changes the same meta the editor saves.
 */
class Locations {
    const POST_TYPE = 'mayo_location';
    const LINK_META = '_mayo_location_id';
    const ADDRESS_META = '_mayo_location_address';
    const DETAILS_META = '_mayo_location_details';

    public static function init() {
        add_action('init', [__CLASS__, 'register_post_type'], 0);

        // Locations list screen
        add_filter('manage_' . self::POST_TYPE . '_posts_columns', [__CLASS__, 'set_custom_columns']);
        add_action('manage_' . self::POST_TYPE . '_posts_custom_column', [__CLASS__, 'render_custom_columns'], 10, 2);

        // Meta boxes
        add_action('add_meta_boxes', [__CLASS__, 'add_meta_boxes']);
        add_action('save_post_' . self::POST_TYPE, [__CLASS__, 'save_location'], 10, 2);
        // Quick Edit can rename a location without asking about linked events
        add_filter('post_row_actions', [__CLASS__, 'remove_quick_edit'], 10, 2);

        // Picker in the event's block editor sidebar
        add_action('init', [__CLASS__, 'register_link_meta']);
        add_action('enqueue_block_editor_assets', [__CLASS__, 'localize_editor_data'], 20);

        // Deleting a location keeps the copied text on events and drops the link
        add_action('before_delete_post', [__CLASS__, 'handle_location_deleted']);

        // "Save as location" button in the event sidebar
        add_action('wp_ajax_mayo_save_location', [__CLASS__, 'handle_save_as_location']);
    }

    /**
     * Strictly non-public: no front end, no REST, no search, no archive.
     */
    public static function register_post_type() {
        register_post_type(self::POST_TYPE, [
            'labels' => [
                'name' => __('Locations', 'mayo-events-manager'),
                'singular_name' => __('Location', 'mayo-events-manager'),
                'add_new' => __('Add New Location', 'mayo-events-manager'),
                'add_new_item' => __('Add New Location', 'mayo-events-manager'),
                'edit_item' => __('Edit Location', 'mayo-events-manager'),
                'search_items' => __('Search Locations', 'mayo-events-manager'),
                'not_found' => __('No locations found.', 'mayo-events-manager'),
                'all_items' => __('Locations', 'mayo-events-manager'),
            ],
            'public' => false,
            'publicly_queryable' => false,
            'exclude_from_search' => true,
            'has_archive' => false,
            'rewrite' => false,
            'query_var' => false,
            'show_in_rest' => false,
            'show_in_nav_menus' => false,
            'show_ui' => true,
            'show_in_menu' => 'mayo-events',
            'supports' => ['title'],
            'capability_type' => 'post',
        ]);
    }

    /**
     * The event's link to a saved location. The editor needs it over REST; everyone else reads 0.
     */
    public static function register_link_meta() {
        register_post_meta('mayo_event', self::LINK_META, [
            'single' => true,
            'type' => 'integer',
            'default' => 0,
            'sanitize_callback' => 'absint',
            'auth_callback' => function () {
                return current_user_can('edit_posts');
            },
            'show_in_rest' => [
                'prepare_callback' => [__CLASS__, 'prepare_link_meta'],
            ],
        ]);
    }

    public static function prepare_link_meta($value) {
        return current_user_can('edit_posts') ? (int) $value : 0;
    }

    /**
     * A location's name as typed. get_the_title() would texturize quotes and dashes into HTML entities.
     *
     * @param int $location_id Location ID.
     * @return string
     */
    public static function get_name($location_id) {
        return html_entity_decode((string) get_post_field('post_title', $location_id, 'raw'), ENT_QUOTES, 'UTF-8');
    }

    /**
     * A location as the editor needs it.
     *
     * @param int $location_id Location ID.
     * @return array{id:int,name:string,address:string,details:string}
     */
    public static function to_array($location_id) {
        return [
            'id' => (int) $location_id,
            'name' => self::get_name($location_id),
            'address' => (string) get_post_meta($location_id, self::ADDRESS_META, true),
            'details' => (string) get_post_meta($location_id, self::DETAILS_META, true),
        ];
    }

    /**
     * Give the event editor the saved locations. Printed only for users who can edit posts.
     */
    public static function localize_editor_data() {
        $screen = get_current_screen();
        if (!$screen || $screen->post_type !== 'mayo_event' || !current_user_can('edit_posts')) {
            return;
        }
        wp_localize_script('admin-bundle', 'mayoLocations', [
            'locations' => array_map(function ($location) {
                return self::to_array($location->ID);
            }, self::get_locations()),
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('mayo_save_location_ajax'),
        ]);
    }

    /**
     * All saved locations, by name.
     *
     * @return \WP_Post[]
     */
    public static function get_locations() {
        return get_posts([
            'post_type' => self::POST_TYPE,
            'post_status' => 'any',
            'numberposts' => -1,
            'orderby' => 'title',
            'order' => 'ASC',
        ]);
    }

    /**
     * A saved location with exactly this name (case-insensitive), or 0.
     *
     * @param string $name Name to look for.
     * @return int Location ID.
     */
    public static function find_by_name($name) {
        foreach (self::get_locations() as $location) {
            if (strcasecmp(trim(self::get_name($location->ID)), trim((string) $name)) === 0) {
                return (int) $location->ID;
            }
        }
        return 0;
    }

    /**
     * A saved location with exactly this address (case-insensitive), or 0.
     *
     * @param string $address Address to look for.
     * @return int Location ID.
     */
    public static function find_by_address($address) {
        $address = trim((string) $address);
        if ($address === '') {
            return 0;
        }
        $address = self::single_line($address);
        foreach (self::get_locations() as $location) {
            if (strcasecmp(self::single_line(get_post_meta($location->ID, self::ADDRESS_META, true)), $address) === 0) {
                return (int) $location->ID;
            }
        }
        return 0;
    }

    /**
     * An address on one line, as events store it. Saved locations may use several.
     */
    private static function single_line($address) {
        return trim(preg_replace('/\s+/', ' ', (string) $address));
    }

    /* ------------------------------------------------------------------
     * Linked events
     * ---------------------------------------------------------------- */

    /**
     * IDs of the events linked to a saved location.
     *
     * @param int $location_id Location ID.
     * @param string|string[] $post_status Statuses to include. 'any' leaves out the Trash.
     * @return int[]
     */
    public static function get_linked_event_ids($location_id, $post_status = 'any') {
        return get_posts([
            'post_type' => 'mayo_event',
            'post_status' => $post_status,
            'numberposts' => -1,
            'fields' => 'ids',
            'meta_key' => self::LINK_META,
            'meta_value' => (int) $location_id,
        ]);
    }

    /**
     * Whether an event is still current: a one-off that has not ended yet, or a recurring series that has not ended.
     *
     * @param int $event_id Event ID.
     * @return bool
     */
    public static function is_event_current($event_id) {
        $today = current_time('Y-m-d');
        $pattern = get_post_meta($event_id, 'recurring_pattern', true);
        if (is_array($pattern) && !empty($pattern['type']) && $pattern['type'] !== 'none') {
            $end = $pattern['endDate'] ?? ($pattern['end_date'] ?? '');
            return empty($end) || $end >= $today;
        }
        $date = get_post_meta($event_id, 'event_end_date', true);
        if (empty($date)) {
            $date = get_post_meta($event_id, 'event_start_date', true);
        }
        return empty($date) || $date >= $today;
    }

    /**
     * Copy a saved location's name, address and details into an event's own location meta.
     *
     * @param int $event_id Event ID.
     * @param int $location_id Location ID.
     */
    public static function copy_to_event($event_id, $location_id) {
        // update_post_meta() unslashes, so slash first to keep backslashes.
        update_post_meta($event_id, 'location_name', wp_slash(self::get_name($location_id)));
        update_post_meta($event_id, 'location_address', wp_slash(get_post_meta($location_id, self::ADDRESS_META, true)));
        update_post_meta($event_id, 'location_details', wp_slash(get_post_meta($location_id, self::DETAILS_META, true)));
    }

    /**
     * Push a saved location to the linked events the current user can edit.
     *
     * @param int $location_id Location ID.
     * @param string $scope 'upcoming' (upcoming and recurring events only), 'all' or 'none'.
     * @return int Number of events updated.
     */
    public static function sync_to_events($location_id, $scope = 'upcoming') {
        if (!in_array($scope, ['upcoming', 'all'], true)) {
            return 0;
        }
        $updated = 0;
        foreach (self::get_linked_event_ids($location_id) as $event_id) {
            if (!current_user_can('edit_post', $event_id)) {
                continue;
            }
            if ($scope === 'upcoming' && !self::is_event_current($event_id)) {
                continue;
            }
            self::copy_to_event($event_id, $location_id);
            $updated++;
        }
        return $updated;
    }

    /**
     * Deleting a saved location leaves the events' copied text alone and only drops the link.
     *
     * @param int $post_id Post being deleted.
     */
    public static function handle_location_deleted($post_id) {
        if (get_post_type($post_id) !== self::POST_TYPE) {
            return;
        }
        // Every status, so an event restored from the Trash is not left with a dead link.
        foreach (self::get_linked_event_ids($post_id, array_values(get_post_stati())) as $event_id) {
            delete_post_meta($event_id, self::LINK_META);
        }
    }

    /**
     * Create a saved location from a typed venue, or reuse the one with the same address
     * (or the same name when there is no address).
     *
     * @param string $name Venue name.
     * @param string $address Venue address.
     * @param string $details Venue details.
     * @return array|\WP_Error [location ID, 'new'|'existing'].
     */
    public static function find_or_create($name, $address, $details) {
        $name = trim((string) $name);
        $address = trim((string) $address);

        if ($name === '' && $address === '') {
            return new \WP_Error('mayo_location_empty', __('This event has no venue to save.', 'mayo-events-manager'));
        }

        $location_id = $address !== '' ? self::find_by_address($address) : self::find_by_name($name);
        if ($location_id) {
            return [$location_id, 'existing'];
        }

        $location_id = wp_insert_post([
            'post_type' => self::POST_TYPE,
            'post_status' => current_user_can('publish_posts') ? 'publish' : 'pending',
            'post_title' => wp_slash($name !== '' ? $name : $address),
        ]);
        if (is_wp_error($location_id) || !$location_id) {
            return new \WP_Error('mayo_location_failed', __('Could not create the location.', 'mayo-events-manager'));
        }
        update_post_meta($location_id, self::ADDRESS_META, wp_slash($address));
        update_post_meta($location_id, self::DETAILS_META, wp_slash((string) $details));

        return [(int) $location_id, 'new'];
    }

    /* ------------------------------------------------------------------
     * Admin screens
     * ---------------------------------------------------------------- */

    public static function set_custom_columns($columns) {
        return [
            'cb' => $columns['cb'] ?? '<input type="checkbox" />',
            'title' => __('Name', 'mayo-events-manager'),
            'location_address' => __('Address', 'mayo-events-manager'),
            'linked_events' => __('Events', 'mayo-events-manager'),
        ];
    }

    public static function render_custom_columns($column, $post_id) {
        if ($column === 'location_address') {
            echo esc_html((string) get_post_meta($post_id, self::ADDRESS_META, true));
        } elseif ($column === 'linked_events') {
            echo esc_html((string) count(self::get_linked_event_ids($post_id)));
        }
    }

    /**
     * Locations are renamed on their edit screen, where linked events can be updated.
     *
     * @param array $actions Row actions.
     * @param \WP_Post $post The row's post.
     * @return array
     */
    public static function remove_quick_edit($actions, $post) {
        if ($post->post_type === self::POST_TYPE) {
            unset($actions['inline hide-if-no-js']);
        }
        return $actions;
    }

    public static function add_meta_boxes() {
        add_meta_box(
            'mayo_location_fields',
            __('Location details', 'mayo-events-manager'),
            [__CLASS__, 'render_location_fields'],
            self::POST_TYPE,
            'normal',
            'high'
        );
        add_meta_box(
            'mayo_location_linked_events',
            __('Linked events', 'mayo-events-manager'),
            [__CLASS__, 'render_linked_events'],
            self::POST_TYPE,
            'side'
        );
    }

    /**
     * Fingerprint of a location's content, used to tell whether it was actually edited.
     */
    private static function content_hash($name, $address, $details) {
        // Browsers submit textareas with CRLF line endings.
        return md5(wp_json_encode(str_replace("\r\n", "\n", [(string) $name, (string) $address, (string) $details])));
    }

    public static function render_location_fields($post) {
        wp_nonce_field('mayo_save_location', 'mayo_location_nonce');
        // The meta box $post is escaped for editing, so read the stored name.
        $name = self::get_name($post->ID);
        $address = get_post_meta($post->ID, self::ADDRESS_META, true);
        $details = get_post_meta($post->ID, self::DETAILS_META, true);
        ?>
        <input type="hidden" name="mayo_location_hash" value="<?php echo esc_attr(self::content_hash($name, $address, $details)); ?>">
        <p>
            <label for="mayo_location_address"><strong><?php echo esc_html__('Address', 'mayo-events-manager'); ?></strong></label><br>
            <textarea id="mayo_location_address" name="mayo_location_address" rows="2" style="width:100%"><?php echo esc_textarea($address); ?></textarea>
        </p>
        <p>
            <label for="mayo_location_details"><strong><?php echo esc_html__('Details', 'mayo-events-manager'); ?></strong></label><br>
            <textarea id="mayo_location_details" name="mayo_location_details" rows="4" style="width:100%"><?php echo esc_textarea($details); ?></textarea>
            <span class="description"><?php echo esc_html__('Room, entrance, parking, Zoom info, etc.', 'mayo-events-manager'); ?></span>
        </p>
        <?php
    }

    public static function render_linked_events($post) {
        $event_ids = self::get_linked_event_ids($post->ID);
        if (empty($event_ids)) {
            echo '<p>' . esc_html__('No events use this location yet.', 'mayo-events-manager') . '</p>';
            return;
        }
        ?>
        <p><strong><?php echo esc_html__('Update linked events:', 'mayo-events-manager'); ?></strong></p>
        <p class="description"><?php echo esc_html__('If you change this location and choose nothing, upcoming and recurring events are updated. Choose an option to update events even without a change.', 'mayo-events-manager'); ?></p>
        <p>
            <label><input type="radio" name="mayo_location_scope" value="upcoming">
                <?php echo esc_html__('Upcoming and recurring events only', 'mayo-events-manager'); ?></label><br>
            <span class="description"><?php echo esc_html__('Past events keep the venue they used.', 'mayo-events-manager'); ?></span><br>
            <label><input type="radio" name="mayo_location_scope" value="all">
                <?php echo esc_html__('All linked events, including past ones', 'mayo-events-manager'); ?></label><br>
            <label><input type="radio" name="mayo_location_scope" value="none">
                <?php echo esc_html__('None (change the saved location only)', 'mayo-events-manager'); ?></label>
        </p>
        <p class="description"><?php echo esc_html__('Only events you can edit are updated, and location fields edited on an updated event are overwritten.', 'mayo-events-manager'); ?></p>
        <ul style="list-style:disc;margin-left:1.2em">
            <?php foreach ($event_ids as $event_id) : ?>
                <li>
                    <a href="<?php echo esc_url(get_edit_post_link($event_id)); ?>"><?php echo esc_html(get_the_title($event_id)); ?></a>
                    &mdash; <?php echo esc_html(self::is_event_current($event_id) ? __('upcoming/recurring', 'mayo-events-manager') : __('past', 'mayo-events-manager')); ?>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php
    }

    /* ------------------------------------------------------------------
     * Saving
     * ---------------------------------------------------------------- */

    /**
     * Save a location's fields, then update linked events: as chosen, or the upcoming ones if it was edited.
     */
    public static function save_location($post_id, $post = null) {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }
        if (wp_is_post_revision($post_id)) {
            return;
        }
        if (!isset($_POST['mayo_location_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['mayo_location_nonce'])), 'mayo_save_location')) {
            return;
        }
        if (!current_user_can('edit_post', $post_id)) {
            return;
        }

        $address = sanitize_textarea_field(wp_unslash($_POST['mayo_location_address'] ?? ''));
        $details = sanitize_textarea_field(wp_unslash($_POST['mayo_location_details'] ?? ''));
        update_post_meta($post_id, self::ADDRESS_META, wp_slash($address));
        update_post_meta($post_id, self::DETAILS_META, wp_slash($details));

        $scope = sanitize_key(wp_unslash($_POST['mayo_location_scope'] ?? ''));
        if (!in_array($scope, ['upcoming', 'all', 'none'], true)) {
            // Nothing chosen: only update events when the location actually changed.
            $before = sanitize_text_field(wp_unslash($_POST['mayo_location_hash'] ?? ''));
            if ($before === self::content_hash(self::get_name($post_id), $address, $details)) {
                return;
            }
            $scope = 'upcoming';
        }
        self::sync_to_events($post_id, $scope);
    }

    /**
     * "Save as location" AJAX handler. Takes the venue as currently typed in the editor.
     */
    public static function handle_save_as_location() {
        check_ajax_referer('mayo_save_location_ajax');

        $event_id = isset($_POST['event']) ? absint($_POST['event']) : 0;
        if (!$event_id || get_post_type($event_id) !== 'mayo_event'
            || !current_user_can('edit_post', $event_id) || !current_user_can('edit_posts')
        ) {
            wp_send_json_error(['message' => __('You are not allowed to do that.', 'mayo-events-manager')], 403);
        }

        $result = self::find_or_create(
            sanitize_text_field(wp_unslash($_POST['name'] ?? '')),
            sanitize_text_field(wp_unslash($_POST['address'] ?? '')),
            sanitize_text_field(wp_unslash($_POST['details'] ?? ''))
        );
        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()], 400);
        }

        wp_send_json_success([
            'location' => self::to_array($result[0]),
            'existing' => $result[1] === 'existing',
        ]);
    }
}
