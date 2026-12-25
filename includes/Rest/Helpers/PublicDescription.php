<?php

namespace BmltEnabled\Mayo\Rest\Helpers;

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Descriptions sent through the public submission forms.
 *
 * Post content runs shortcodes when it is displayed, and these descriptions
 * come from anyone, so shortcodes never run in a submitted post. That holds
 * for its whole life, not just when it is created: the visual editor turns
 * the entity that sanitize() stores back into a real "[".
 *
 * Displaying a post also adds text that was never in its content, such as an
 * embedded page or the title in a Query Loop, so that is covered as well.
 */
class PublicDescription {

    /** Private post meta that marks a post as publicly submitted. */
    const SUBMITTED_META = '_mayo_submitted';

    /**
     * How "[" is written. The zero matters: do_shortcode() turns "&#91;" back
     * into "[" when it is done, and it can run again on the result, after an
     * [embed] for example.
     */
    private const BRACKET = '&#091;';

    private const POST_TYPES = ['mayo_event', 'mayo_announcement'];

    /** WordPress restores a trashed post as a draft. */
    private const UNAPPROVED = ['pending', 'draft'];

    /** @var int[] Posts whose content is being displayed, outermost first. */
    private static $displaying = [];

    /** @var array Global posts to put back after an excerpt. */
    private static $outer_posts = [];

    public static function init() {
        add_filter('wp_insert_post_data', [__CLASS__, 'disable_on_save'], 10, 2);
        add_action('transition_post_status', [__CLASS__, 'mark_on_approval'], 5, 3);

        // Loops inside the content change the global post, so remember it first.
        // Then act after embeds (8) and blocks (9), before shortcodes run (11).
        add_filter('the_content', [__CLASS__, 'start_display'], PHP_INT_MIN);
        add_filter('the_content', [__CLASS__, 'disable_on_display'], 10);
        add_filter('embed_oembed_html', [__CLASS__, 'disable_in_embed']);
        add_filter('the_title', [__CLASS__, 'disable_in_title'], 10, 2);
        add_filter('block_bindings_source_value', [__CLASS__, 'disable_in_bound_field'], 10, 4);

        // Excerpts are made from the content around priority 10.
        add_filter('get_the_excerpt', [__CLASS__, 'start_excerpt'], 9, 2);
        add_filter('get_the_excerpt', [__CLASS__, 'end_excerpt'], 11);
    }

    /**
     * Run a post's content through the_content.
     *
     * Use this instead of the bare filter, which only knows the global post.
     *
     * @param \WP_Post $post
     * @return string Rendered HTML
     */
    public static function render($post) {
        $outer_post = $GLOBALS['post'] ?? null;
        $GLOBALS['post'] = $post;
        try {
            return apply_filters('the_content', $post->post_content);
        } finally {
            $GLOBALS['post'] = $outer_post;
        }
    }

    public static function start_display($content) {
        self::$displaying[] = (int) ($GLOBALS['post']->ID ?? 0);
        return $content;
    }

    public static function disable_on_display($content) {
        $post_id = array_pop(self::$displaying);
        return self::is_submitted($post_id) ? self::encode_all($content) : $content;
    }

    /**
     * Embedding a post puts its title in the frame's title attribute, where
     * WordPress decodes it again. Links to submissions can be embedded in any
     * post, also through a redirect, so this applies to every embed.
     */
    public static function disable_in_embed($html) {
        return preg_replace_callback('~<iframe\b[^>]*~i', function ($match) {
            return self::encode_all($match[0]);
        }, str_replace('&#91;', self::BRACKET, (string) $html)) ?? '';
    }

    public static function disable_in_title($title, $post_id = 0) {
        return self::disable_in_text($title, $post_id);
    }

    public static function disable_in_bound_field($value, $source = '', $args = [], $block = null) {
        return self::disable_in_text($value, $block->context['postId'] ?? 0);
    }

    private static function disable_in_text($text, $post_id) {
        if (!is_string($text) || !preg_match('~\[|&#91;~', $text) || !self::is_submitted((int) $post_id)) {
            return $text;
        }
        return self::encode_all($text);
    }

    private static function encode_all($text) {
        return str_replace(['[', '&#91;'], self::BRACKET, (string) $text);
    }

    /** An excerpt can be of another post than the global one. */
    public static function start_excerpt($excerpt, $post = null) {
        self::$outer_posts[] = $GLOBALS['post'] ?? null;
        if ($post) {
            $GLOBALS['post'] = $post;
        }
        return $excerpt;
    }

    public static function end_excerpt($excerpt) {
        $GLOBALS['post'] = array_pop(self::$outer_posts);
        return $excerpt;
    }

    /**
     * Submitted tags become site-wide terms, so brackets are removed from them.
     *
     * @param mixed $tags Comma-separated names, or a list of names.
     * @return string|array
     */
    public static function sanitize_tags($tags) {
        if (!is_array($tags)) {
            return str_replace(['[', ']'], '', (string) $tags);
        }
        // WordPress reads integers as term IDs and strings as names.
        return array_map(function ($tag) {
            return is_int($tag) ? $tag : str_replace(['[', ']'], '', (string) $tag);
        }, array_filter($tags, 'is_scalar'));
    }

    /** Some approvals, such as wp_publish_post(), don't go through a save. */
    public static function mark_on_approval($new_status, $old_status, $post) {
        if (in_array($old_status, self::UNAPPROVED, true) && self::is_unmarked_submission($post)) {
            self::mark_submitted($post->ID);
        }
    }

    /**
     * Sanitize a submitted description for storage as post content.
     *
     * @param mixed $description
     * @return string
     */
    public static function sanitize($description) {
        return self::disable_shortcodes(sanitize_textarea_field(is_scalar($description) ? (string) $description : ''));
    }

    /**
     * Mark a post as publicly submitted.
     *
     * @param int $post_id
     */
    private static function mark_submitted($post_id) {
        add_post_meta($post_id, self::SUBMITTED_META, 1, true);
    }

    /**
     * Disable shortcodes whenever a submitted post is saved.
     *
     * @param array $data Slashed post data about to be saved.
     * @param array $postarr Data passed to wp_insert_post().
     * @return array
     */
    public static function disable_on_save($data, $postarr) {
        // Autosaves are what a preview shows, and they belong to the parent.
        $is_revision = ($data['post_type'] ?? '') === 'revision';
        $post_id = (int) ($is_revision ? ($data['post_parent'] ?? 0) : ($postarr['ID'] ?? 0));

        // A new submission has no ID yet, but it is created with the mark.
        $is_submitted = !empty($postarr['meta_input'][self::SUBMITTED_META]) || self::is_submitted($post_id);
        if ($is_submitted && !empty($data['post_content'])) {
            $data['post_content'] = self::disable_shortcodes($data['post_content']);
        }
        return $data;
    }

    /**
     * @param int $post_id
     * @return bool
     */
    public static function is_submitted($post_id) {
        if (!$post_id) {
            return false;
        }
        if (get_post_meta($post_id, self::SUBMITTED_META, true)) {
            return true;
        }

        // Submissions from before the mark existed: still waiting for approval
        // and without an author. Mark them, since approving may set an author.
        $post = get_post($post_id);
        if ($post && in_array($post->post_status, self::UNAPPROVED, true) && self::is_unmarked_submission($post)) {
            self::mark_submitted($post_id);
            return true;
        }
        return false;
    }

    private static function is_unmarked_submission($post) {
        return in_array($post->post_type, self::POST_TYPES, true) && (int) $post->post_author === 0;
    }

    /**
     * Write "[" as an entity: it looks the same but can't start a shortcode.
     *
     * "[]" is never a shortcode and is left alone so that links such as
     * "?ids[]=1" keep working.
     *
     * @param string $content
     * @return string
     */
    public static function disable_shortcodes($content) {
        return preg_replace_callback('~<!--\s+/?wp:.*?-->|\[(?!\])~s', function ($match) {
            return $match[0] === '[' ? self::BRACKET : self::disable_in_block_settings($match[0]);
        }, str_replace('&#91;', self::BRACKET, $content)) ?? self::encode_all($content);
    }

    /**
     * Block settings are JSON in a comment, and blocks may print their text.
     * Brackets that open a JSON list have to stay.
     *
     * @param string $delimiter Block delimiter, slashed or not.
     * @return string
     */
    private static function disable_in_block_settings($delimiter) {
        $scalar = '(?:-?\d[\d.eE+-]*|true|false|null)\s*[,\]]';
        return preg_replace('~\\\\+u005b|\[(?!\s*(?:[\[\]{]|\\\\*"|' . $scalar . '))~i', self::BRACKET, $delimiter)
            ?? self::encode_all($delimiter);
    }
}
