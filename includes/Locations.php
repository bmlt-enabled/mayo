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
 * Everything here is admin-side only: the public event form stays free text and saved locations are never exposed
 * through the REST API.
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
        add_action('save_post_mayo_event', [__CLASS__, 'save_event_location'], 10, 2);

        // Deleting a location keeps the copied text on events and drops the link
        add_action('before_delete_post', [__CLASS__, 'handle_location_deleted']);

        // "Save as location" button on the event screen
        add_action('admin_post_mayo_save_location', [__CLASS__, 'handle_save_as_location']);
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

    /* ------------------------------------------------------------------
     * Matching helpers
     * ---------------------------------------------------------------- */

    /**
     * Normalize an address to "house-number [direction] street-word" for near-match checks,
     * e.g. "245 Maple Street #5, Manchester" => "245 maple".
     *
     * @param string $address Typed address.
     * @return string Key, or an empty string when the address has no leading house number.
     */
    public static function address_key($address) {
        $a = strtolower(wp_strip_all_tags((string) $address));
        $a = preg_replace('/[^a-z0-9\s]/', ' ', $a);
        $a = preg_replace('/\s+/', ' ', trim($a));
        if (!preg_match('/^(\d+)\s+((?:n|s|e|w|north|south|east|west)\s+)?([a-z0-9]+)/', $a, $m)) {
            return '';
        }
        $dir = !empty($m[2]) ? trim($m[2])[0] : ''; // "N" and "North" are alike
        return $m[1] . ' ' . ($dir ? $dir . ' ' : '') . $m[3];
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
     * Saved locations that look like the typed venue: same house number + street name, or the same name.
     *
     * @param string $name Typed venue name.
     * @param string $address Typed venue address.
     * @return \WP_Post[]
     */
    public static function find_suggestions($name, $address) {
        $key = self::address_key($address);
        $name = strtolower(trim((string) $name));
        $matches = [];
        foreach (self::get_locations() as $location) {
            $location_key = self::address_key(get_post_meta($location->ID, self::ADDRESS_META, true));
            $same_address = $key !== '' && $location_key !== '' && $key === $location_key;
            $same_name = $name !== '' && strtolower($location->post_title) === $name;
            if ($same_address || $same_name) {
                $matches[] = $location;
            }
        }
        return $matches;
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
        foreach (self::get_locations() as $location) {
            if (strcasecmp(trim((string) get_post_meta($location->ID, self::ADDRESS_META, true)), $address) === 0) {
                return (int) $location->ID;
            }
        }
        return 0;
    }

    /* ------------------------------------------------------------------
     * Linked events
     * ---------------------------------------------------------------- */

    /**
     * IDs of the events linked to a saved location.
     *
     * @param int $location_id Location ID.
     * @return int[]
     */
    public static function get_linked_event_ids($location_id) {
        return get_posts([
            'post_type' => 'mayo_event',
            'post_status' => 'any',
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
        update_post_meta($event_id, 'location_name', get_the_title($location_id));
        update_post_meta($event_id, 'location_address', get_post_meta($location_id, self::ADDRESS_META, true));
        update_post_meta($event_id, 'location_details', get_post_meta($location_id, self::DETAILS_META, true));
    }

    /**
     * Push a saved location to its linked events.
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
        foreach (self::get_linked_event_ids($post_id) as $event_id) {
            delete_post_meta($event_id, self::LINK_META);
        }
    }

    /**
     * Create a saved location from an event's typed venue, or reuse the one with the same address.
     *
     * @param int $event_id Event ID.
     * @return array|\WP_Error [location ID, 'new'|'existing'] and the event is linked to it.
     */
    public static function save_event_as_location($event_id) {
        $name = trim((string) get_post_meta($event_id, 'location_name', true));
        $address = trim((string) get_post_meta($event_id, 'location_address', true));
        $details = (string) get_post_meta($event_id, 'location_details', true);

        if ($name === '' && $address === '') {
            return new \WP_Error('mayo_location_empty', __('This event has no venue to save.', 'mayo-events-manager'));
        }

        $location_id = self::find_by_address($address);
        $result = 'existing';
        if (!$location_id) {
            $location_id = wp_insert_post([
                'post_type' => self::POST_TYPE,
                'post_status' => 'publish',
                'post_title' => $name !== '' ? $name : $address,
            ]);
            if (is_wp_error($location_id) || !$location_id) {
                return new \WP_Error('mayo_location_failed', __('Could not create the location.', 'mayo-events-manager'));
            }
            update_post_meta($location_id, self::ADDRESS_META, $address);
            update_post_meta($location_id, self::DETAILS_META, $details);
            $result = 'new';
        }

        update_post_meta($event_id, self::LINK_META, (int) $location_id);
        return [(int) $location_id, $result];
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
        add_meta_box(
            'mayo_event_location_picker',
            __('Saved location', 'mayo-events-manager'),
            [__CLASS__, 'render_location_picker'],
            'mayo_event',
            'side'
        );
    }

    /**
     * Fingerprint of a location's content, used to tell whether it was actually edited.
     */
    private static function content_hash($name, $address, $details) {
        return md5(wp_json_encode([(string) $name, (string) $address, (string) $details]));
    }

    public static function render_location_fields($post) {
        wp_nonce_field('mayo_save_location', 'mayo_location_nonce');
        $address = get_post_meta($post->ID, self::ADDRESS_META, true);
        $details = get_post_meta($post->ID, self::DETAILS_META, true);
        ?>
        <input type="hidden" name="mayo_location_hash" value="<?php echo esc_attr(self::content_hash($post->post_title, $address, $details)); ?>">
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
        <p><strong><?php echo esc_html__('If you change this location, update:', 'mayo-events-manager'); ?></strong></p>
        <p>
            <label><input type="radio" name="mayo_location_scope" value="upcoming" checked>
                <?php echo esc_html__('Upcoming and recurring events only', 'mayo-events-manager'); ?></label><br>
            <span class="description"><?php echo esc_html__('Past events keep the venue they used.', 'mayo-events-manager'); ?></span><br>
            <label><input type="radio" name="mayo_location_scope" value="all">
                <?php echo esc_html__('All linked events, including past ones', 'mayo-events-manager'); ?></label><br>
            <label><input type="radio" name="mayo_location_scope" value="none">
                <?php echo esc_html__('None (change the saved location only)', 'mayo-events-manager'); ?></label>
        </p>
        <p class="description"><?php echo esc_html__('Location fields edited on an updated event are overwritten.', 'mayo-events-manager'); ?></p>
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

    public static function render_location_picker($post) {
        wp_nonce_field('mayo_pick_location', 'mayo_location_pick_nonce');
        $selected = (int) get_post_meta($post->ID, self::LINK_META, true);
        ?>
        <p><?php echo esc_html__('Copies the name, address and details into the event fields when you save.', 'mayo-events-manager'); ?></p>
        <select name="mayo_location_id" style="width:100%">
            <option value=""><?php echo esc_html__('— None (use the event fields) —', 'mayo-events-manager'); ?></option>
            <?php foreach (self::get_locations() as $location) : ?>
                <option value="<?php echo esc_attr($location->ID); ?>"<?php selected($selected, $location->ID); ?>><?php echo esc_html($location->post_title); ?></option>
            <?php endforeach; ?>
        </select>
        <?php

        $name = get_post_meta($post->ID, 'location_name', true);
        $address = get_post_meta($post->ID, 'location_address', true);
        if ($selected || ($name === '' && $address === '') || $post->post_status === 'auto-draft') {
            self::render_saved_notice();
            return;
        }

        $suggestions = self::find_suggestions($name, $address);
        if (!empty($suggestions)) {
            ?>
            <div style="margin-top:12px;padding:8px;background:#fff8e5;border-left:4px solid #dba617">
                <strong><?php echo esc_html__('Possible match:', 'mayo-events-manager'); ?></strong><br>
                <?php foreach ($suggestions as $location) : ?>
                    <?php echo esc_html($location->post_title); ?>
                    <a href="#" class="mayo-use-location" data-id="<?php echo esc_attr($location->ID); ?>"><?php echo esc_html__('Use this', 'mayo-events-manager'); ?></a><br>
                <?php endforeach; ?>
            </div>
            <script>
            document.querySelectorAll('.mayo-use-location').forEach(function (link) {
                link.addEventListener('click', function (e) {
                    e.preventDefault();
                    var select = document.querySelector('select[name=mayo_location_id]');
                    select.value = link.dataset.id;
                    select.dispatchEvent(new Event('change', { bubbles: true }));
                    link.textContent = <?php echo wp_json_encode(__('Selected. Now update the event.', 'mayo-events-manager')); ?>;
                });
            });
            </script>
            <?php
        }

        $url = wp_nonce_url(
            admin_url('admin-post.php?action=mayo_save_location&event=' . (int) $post->ID),
            'mayo_save_location_' . $post->ID
        );
        ?>
        <p style="margin-top:12px"><a class="button" href="<?php echo esc_url($url); ?>"><?php echo esc_html__('Save as location', 'mayo-events-manager'); ?></a></p>
        <p class="description"><?php echo esc_html__('Adds this venue to Locations (or reuses the one with the same address) and links the event to it. Uses the last saved event fields, so update the event first.', 'mayo-events-manager'); ?></p>
        <?php
        self::render_saved_notice();
    }

    private static function render_saved_notice() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only
        $saved = isset($_GET['mayo_location_saved']) ? sanitize_key(wp_unslash($_GET['mayo_location_saved'])) : '';
        if ($saved === 'existing') {
            echo '<p style="color:#007017"><strong>' . esc_html__('Linked to an existing saved location.', 'mayo-events-manager') . '</strong></p>';
        } elseif ($saved === 'new') {
            echo '<p style="color:#007017"><strong>' . esc_html__('Saved to Locations.', 'mayo-events-manager') . '</strong></p>';
        }
    }

    /* ------------------------------------------------------------------
     * Saving
     * ---------------------------------------------------------------- */

    /**
     * Save a location's fields and, if it was edited, update linked events as chosen.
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
        update_post_meta($post_id, self::ADDRESS_META, $address);
        update_post_meta($post_id, self::DETAILS_META, $details);

        // Only offer the update to events when the location actually changed.
        $before = sanitize_text_field(wp_unslash($_POST['mayo_location_hash'] ?? ''));
        if ($before === self::content_hash(get_the_title($post_id), $address, $details)) {
            return;
        }

        $scope = sanitize_key(wp_unslash($_POST['mayo_location_scope'] ?? 'upcoming'));
        if (!in_array($scope, ['upcoming', 'all', 'none'], true)) {
            $scope = 'upcoming';
        }
        self::sync_to_events($post_id, $scope);
    }

    /**
     * Store the event's saved-location link. Picking a different location copies it into the event's own fields.
     */
    public static function save_event_location($post_id, $post = null) {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }
        if (wp_is_post_revision($post_id)) {
            return;
        }
        if (!isset($_POST['mayo_location_pick_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['mayo_location_pick_nonce'])), 'mayo_pick_location')) {
            return;
        }
        if (!current_user_can('edit_post', $post_id)) {
            return;
        }

        $location_id = absint(wp_unslash($_POST['mayo_location_id'] ?? 0));
        if ($location_id && get_post_type($location_id) !== self::POST_TYPE) {
            $location_id = 0;
        }

        $previous = (int) get_post_meta($post_id, self::LINK_META, true);
        if (!$location_id) {
            delete_post_meta($post_id, self::LINK_META);
            return;
        }

        update_post_meta($post_id, self::LINK_META, $location_id);
        // Copy only when the selection changes, so per-event tweaks aren't overwritten on every save.
        if ($location_id !== $previous) {
            self::copy_to_event($post_id, $location_id);
        }
    }

    /**
     * "Save as location" button handler.
     */
    public static function handle_save_as_location() {
        $event_id = isset($_GET['event']) ? absint($_GET['event']) : 0;
        check_admin_referer('mayo_save_location_' . $event_id);

        if (!$event_id || get_post_type($event_id) !== 'mayo_event'
            || !current_user_can('edit_post', $event_id) || !current_user_can('edit_posts')
        ) {
            wp_die(esc_html__('You are not allowed to do that.', 'mayo-events-manager'), '', ['response' => 403]);
        }

        $result = self::save_event_as_location($event_id);
        if (is_wp_error($result)) {
            wp_die(esc_html($result->get_error_message()));
        }

        wp_safe_redirect(add_query_arg('mayo_location_saved', $result[1], get_edit_post_link($event_id, 'url')));
        exit;
    }
}
