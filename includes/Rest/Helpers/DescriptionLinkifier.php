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
     * Matches everything in HTML that is not text: comments, elements whose
     * content is raw text, and tags.
     *
     * Follows the HTML spec's rules for where a tag ends, so quotes, "<" and
     * ">" inside attribute values are never mistaken for text. Anything left
     * unterminated runs to the end of the input, as it does in a browser.
     */
    private const MARKUP = '~
        (?(DEFINE)
            (?<ws>[ \t\n\f\r])
            (?<attr>
                [^ \t\n\f\r/>][^ \t\n\f\r/>=]*+
                (?:(?&ws)*+=(?&ws)*+
                    (?:"[^"]*+(?:"|\z)|\'[^\']*+(?:\'|\z)|[^ \t\n\f\r"\'>][^ \t\n\f\r>]*+)?+
                )?+
            )
            (?<rest>(?:(?&ws)++|/|(?&attr))*+(?:>|\z))
        )
        <!--(?:-?>|.*?(?:--!?>|\z))
        |<(?<raw>script|style|textarea|title|xmp|iframe|noembed|noframes|noscript)(?=[ \t\n\f\r/>])(?&rest)
            .*?(?:(?=</\k<raw>[ \t\n\f\r/>])|\z)
        |<(?<close>/?)(?<name>[a-z][^ \t\n\f\r/>]*+)(?&rest)
        |<[!?/][^>]*+(?:>|\z)
    ~xis';

    /** Elements whose text is never linked. */
    private const NO_LINK_ELEMENTS = ['a', 'button', 'code', 'pre'];

    /**
     * Characters that end a URL but that make_clickable() would include in it:
     * non-breaking spaces, typographic quotes, ellipses, em dashes, encoded
     * < > ", and a "]" with no matching "[" (so "?ids[]=1" stays whole). A
     * straight quote is listed so that a URL right after one is linked too.
     */
    private const URL_BOUNDARY = '~\[[^\[\]\s/]*+\](*SKIP)(*FAIL)|(
        ["\]]|
        &(?:nbsp|lt|gt|quot|hellip|mdash|ldquo|rdquo|lsquo|laquo|raquo);
        |&\#0*(?:34|60|62|160|171|187|8212|8216|8220|8221|8230);
        |&\#x0*(?:22|3c|3e|a0|ab|bb|2014|2018|201c|201d|2026);
        |\xC2[\xA0\xAB\xBB]
        |\xE2\x80[\x94\x98\x9C\x9D\xA6\xAF]
        |(?:&rsquo;|&\#0*8217;|&\#x0*2019;|\xE2\x80\x99)(?!\w)
    )~xi';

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
     * Convert plain-text URLs to links.
     *
     * Only text is ever changed. Tags (including their attributes), comments,
     * shortcodes with their contents, and text already inside a link are
     * copied through as they are.
     *
     * @param string $html HTML or plain text
     * @return string
     */
    public static function linkify($html) {
        if (!is_string($html) || $html === '') {
            return $html;
        }

        $flags = PREG_SET_ORDER | PREG_OFFSET_CAPTURE;
        if (
            preg_match_all(self::MARKUP, $html, $markup, $flags) === false
            || preg_match_all('/' . get_shortcode_regex() . '/s', $html, $shortcodes, $flags) === false
        ) {
            return $html; // Regex limit hit: show the description unlinked.
        }

        // Byte ranges to copy unchanged, as [start, end].
        $skip = [];
        foreach ($shortcodes as $match) {
            $skip[] = [$match[0][1], $match[0][1] + strlen($match[0][0])];
        }
        $open = []; // Start of each no-link element that is still open.
        foreach ($markup as $match) {
            $start = $match[0][1];
            $end = $start + strlen($match[0][0]);
            $skip[] = [$start, $end];

            $name = strtolower($match['name'][0] ?? '');
            if (!in_array($name, self::NO_LINK_ELEMENTS, true)) {
                continue;
            }
            if ($match['close'][0] === '') {
                $open[$name] = $open[$name] ?? $start;
            } elseif (isset($open[$name])) {
                $skip[] = [$open[$name], $end];
                unset($open[$name]);
            }
        }
        foreach ($open as $start) {
            $skip[] = [$start, strlen($html)];
        }
        sort($skip);

        $result = '';
        $position = 0;
        foreach ($skip as [$start, $end]) {
            if ($start > $position) {
                $result .= self::linkify_text(substr($html, $position, $start - $position));
                $position = $start;
            }
            if ($end > $position) {
                $result .= substr($html, $position, $end - $position);
                $position = $end;
            }
        }

        return $result . self::linkify_text(substr($html, $position));
    }

    /**
     * Link the URLs in a run of text that contains no markup.
     *
     * @param string $text
     * @return string
     */
    private static function linkify_text($text) {
        $parts = preg_split(self::URL_BOUNDARY, $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return $text;
        }

        // Odd entries are the boundaries themselves.
        foreach ($parts as $i => $part) {
            if ($i % 2 === 0 && trim($part) !== '') {
                $parts[$i] = make_clickable($part);
            }
        }

        return implode('', $parts);
    }
}
