<?php

namespace BmltEnabled\Mayo;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Wraps Mayo's front-end page templates (event details, event archive,
 * announcement details) in the active theme's layout.
 *
 * Classic themes get get_header() / get_footer() as before. Block themes
 * (Twenty Twenty-Two and later, and most new themes) have no header.php or
 * footer.php, so get_header() falls back to WordPress's deprecated
 * theme-compat header and the page loses the theme's header, footer and
 * styling (#371). For those themes the page is rendered the way WordPress
 * renders a block template: a full HTML document whose .wp-site-blocks
 * wrapper holds the theme's "header" and "footer" template parts (including
 * any changes made in the Site Editor) around Mayo's content.
 */
class ThemeLayout
{
    /**
     * Whether the page should be rendered with block template parts.
     *
     * @return bool
     */
    public static function uses_block_layout()
    {
        $is_block_theme = function_exists('wp_is_block_theme') && wp_is_block_theme();

        /**
         * Filters whether Mayo renders its pages with the theme's block
         * template parts (true) or with get_header() / get_footer() (false).
         *
         * @param bool $is_block_theme Whether the active theme is a block theme.
         */
        return (bool) apply_filters('mayo_use_block_theme_layout', $is_block_theme);
    }

    /**
     * Render one of the active theme's template parts (e.g. "header").
     *
     * @param string $slug Template part slug.
     *
     * @return string Rendered HTML, or '' when the theme has no such part.
     */
    public static function render_template_part($slug)
    {
        $attributes = [
            'slug' => $slug,
            'theme' => get_stylesheet(),
        ];

        return do_blocks(
            '<!-- wp:template-part ' . wp_json_encode($attributes) . ' /-->'
        );
    }

    /**
     * Output a full page: the theme's header, the given content, then the
     * theme's footer.
     *
     * @param string $content Already-escaped HTML for the page body.
     *
     * @return void
     */
    public static function render($content)
    {
        if (!self::uses_block_layout()) {
            get_header();
            echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the template.
            get_footer();
            return;
        }

        // Build the page body before wp_head() so the styles the theme's
        // template-part blocks enqueue are printed in <head>, as core's
        // template-canvas.php does for block templates.
        $site_blocks = self::site_blocks_html($content);
        ?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo('charset'); ?>" />
        <?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
        <?php
        wp_body_open();
        echo $site_blocks; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- rendered block markup.
        wp_footer();
        ?>
</body>
</html>
        <?php
    }

    /**
     * Build the .wp-site-blocks wrapper: theme header, Mayo's content in
     * <main>, theme footer.
     *
     * @param string $content Already-escaped HTML for the page body.
     *
     * @return string
     */
    public static function site_blocks_html($content)
    {
        $html = '<div class="wp-site-blocks">'
            . self::render_template_part('header')
            . '<main class="wp-block-group mayo-main">' . $content . '</main>'
            . self::render_template_part('footer')
            . '</div>';

        // WordPress 7.0+ adds the "Skip to content" link server-side while
        // rendering a block template, which this page bypasses. Older
        // versions inject it with a footer script that already finds our
        // <main>, so only call the helper where it exists.
        if (function_exists('_block_template_add_skip_link')) {
            $html = _block_template_add_skip_link($html);
        }

        return $html;
    }
}
