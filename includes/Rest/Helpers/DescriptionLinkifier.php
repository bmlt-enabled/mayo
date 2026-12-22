<?php

namespace BmltEnabled\Mayo\Rest\Helpers;

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Renders event descriptions with plain-text URLs turned into links.
 *
 * Linking happens at render time, so stored content is never changed and
 * events that already exist benefit too.
 */
class DescriptionLinkifier {

    /**
     * Run content through the_content, linking plain-text URLs on the way.
     *
     * Priority 9 is deliberate: it is after oEmbed (8) and do_blocks (9, added
     * earlier by core), so embeds still see their bare URL, and before
     * wptexturize (10), which would otherwise rewrite characters such as "--"
     * inside the URL.
     *
     * @param string $content Raw post content
     * @return string Rendered HTML
     */
    public static function render($content) {
        add_filter('the_content', [self::class, 'linkify'], 9);

        try {
            return apply_filters('the_content', $content);
        } finally {
            remove_filter('the_content', [self::class, 'linkify'], 9);
        }
    }

    /**
     * Convert plain-text URLs to links, leaving existing links and shortcodes alone.
     *
     * make_clickable() only recognizes an existing link when the URL is its
     * entire text, so `<a><strong>https://…</strong></a>` would get a nested
     * link, and it would insert markup into shortcode attributes. Both are
     * swapped for HTML comments, which it skips, and restored afterwards.
     *
     * @param string $html HTML or plain text
     * @return string
     */
    public static function linkify($html) {
        if (!is_string($html) || $html === '') {
            return $html;
        }

        $protected = [];
        $protect = function ($matches) use (&$protected) {
            $token = '<!--mayo-linkify-' . count($protected) . '-->';
            $protected[$token] = $matches[0];
            return $token;
        };

        $patterns = [
            '~<a\s[^>]*>.*?</a\s*>~is',
            '/' . get_shortcode_regex() . '/s',
        ];

        $result = $html;
        foreach ($patterns as $pattern) {
            $result = preg_replace_callback($pattern, $protect, $result);
            if ($result === null) {
                return $html; // Regex limit hit: show the description unlinked.
            }
        }

        $result = make_clickable($result);

        // Newest first: a protected shortcode can itself contain a protected link.
        foreach (array_reverse($protected, true) as $token => $original) {
            $result = str_replace($token, $original, $result);
        }

        return $result;
    }
}
