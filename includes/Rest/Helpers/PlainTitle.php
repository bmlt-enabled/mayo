<?php

namespace BmltEnabled\Mayo\Rest\Helpers;

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Turns a stored or remote title into plain text.
 *
 * Titles are stored with entities ("Q&amp;A"), so they have to be decoded
 * before they are sent to the front end as text. Decoding can also turn
 * harmless entities into real tags, so tags are removed afterwards. Other
 * sites read these titles through the API, so the result has to be safe even
 * for a client that decodes it again or inserts it as HTML.
 */
class PlainTitle {

    /** Titles that take more rounds than this are not legitimate. */
    private const MAX_DECODES = 5;

    /**
     * @param mixed $title Title that may contain entities or markup.
     * @return string Plain text.
     */
    public static function from($title) {
        $title = is_scalar($title) ? (string) $title : '';

        // Removing a tag can join the text around it into a new entity, so
        // both steps repeat until neither finds anything.
        for ($i = 0; $i < self::MAX_DECODES; $i++) {
            $plain = self::strip_tags(html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($plain === $title) {
                return $title;
            }
            $title = $plain;
        }
        return self::strip_tags(str_replace('&', '', $title));
    }

    private static function strip_tags($title) {
        // Not strip_tags(), which would also eat text such as "<3 Valentine's".
        $title = preg_replace('~<[a-z/!?][^>]*>~i', '', $title) ?? '';

        // Whatever still looks like the start of a tag loses its bracket.
        return preg_replace('~<+(?=[a-z/!?])~i', '', $title) ?? '';
    }
}
