<?php
/**
 * Template for displaying mayo event details
 */

if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly

get_header();

// Pass the event's ID to the details app so it can load the event without
// parsing a /mayo/<slug>/ path. Previews of Pending Review and Draft events
// use URLs like ?post_type=mayo_event&p=<id>&preview=true, which have no slug.
$mayo_event_id = get_queried_object_id();
$mayo_is_preview = is_preview() || get_post_status($mayo_event_id) !== 'publish';
?>

<div id="mayo-details-root"
    data-event-id="<?php echo esc_attr($mayo_event_id); ?>"
    data-preview="<?php echo $mayo_is_preview ? '1' : '0'; ?>">Loading...</div>

<?php 
wp_enqueue_script('mayo-public');
wp_enqueue_style('mayo-public');

get_footer(); 
?> 