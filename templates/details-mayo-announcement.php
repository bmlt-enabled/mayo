<?php
/**
 * Template for displaying mayo announcement details
 */

if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly

wp_enqueue_script('mayo-public');
wp_enqueue_style('mayo-public');

// Wrap the page in the theme's header and footer: get_header()/get_footer()
// on classic themes, the theme's block template parts on block themes (#371).
\BmltEnabled\Mayo\ThemeLayout::render(
    sprintf(
        '<div id="mayo-announcement-details-root">%s</div>',
        esc_html__('Loading...', 'mayo-events-manager')
    )
);
